<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Cache\AtomicJsonFile;
use Mk\Framework\Config;
use Mk\Framework\Log;

final class LibraryOverviewService
{
    /** @var array<string, array<string, string>> */
    private const TARGETS = [
        'TV Shows' => ['display' => 'TV Shows', 'kind' => 'tv', 'accent' => '#f7b955', 'glyph' => 'TV'],
        'Movies' => ['display' => 'Movies', 'kind' => 'movies', 'accent' => '#46e0b0', 'glyph' => 'M'],
        'Stand-Up Comedy' => ['display' => 'Stand-Up', 'kind' => 'standup', 'accent' => '#f0913a', 'glyph' => 'SU'],
        'Anime' => ['display' => 'Anime', 'kind' => 'anime', 'accent' => '#c8a2ff', 'glyph' => 'A'],
        'PPV & Events' => ['display' => 'PPV & Events', 'kind' => 'events', 'accent' => '#ff8fc4', 'glyph' => 'PPV'],
    ];

    /** @var array<string, string> */
    private const BANNERS = [
        'movies' => 'radial-gradient(130% 120% at 30% 12%, #1f6e5f 0%, #123c38 50%, #0a1a1b 100%)',
        'tv' => 'radial-gradient(130% 120% at 70% 10%, #6e4a1e 0%, #3a2812 52%, #160e07 100%)',
        'standup' => 'radial-gradient(130% 120% at 25% 12%, #6e351f 0%, #351a12 52%, #150a07 100%)',
        'anime' => 'radial-gradient(130% 120% at 25% 12%, #5a2a6e 0%, #2e1640 52%, #140a1c 100%)',
        'events' => 'radial-gradient(130% 120% at 50% 10%, #5a2a55 0%, #2e1430 52%, #140a16 100%)',
        'music' => 'radial-gradient(130% 120% at 30% 12%, #3a2a6e 0%, #1e1640 52%, #0c0a1c 100%)',
        'videos' => 'radial-gradient(130% 120% at 70% 10%, #2a4a6e 0%, #16283a 52%, #0a0f1c 100%)',
        'mixed' => 'radial-gradient(130% 120% at 40% 12%, #2a5a55 0%, #16302e 52%, #0a1614 100%)',
    ];

    /** @var array<int, string> accent palette for auto-discovered libraries */
    private const ACCENTS = ['#7c5cff', '#46e0b0', '#3b9eff', '#f7b955', '#ff6b9d', '#f0913a', '#6f7bff', '#c8a2ff', '#ff8fc4'];

    // Jellyfin collection types that aren't shown as library stat cards.
    private const SKIP_COLLECTION_TYPES = ['playlists', 'boxsets', 'books', 'livetv'];

    public function __construct(
        private ?LibraryOverviewClient $client = null,
        private ?LibraryHistorySource $history = null,
        private ?string $cachePath = null,
        private ?MonitoringExclusions $exclusions = null,
        private ?\Closure $clock = null,
        private int $failureBackoff = 30,
        private readonly ?JellyfinReadContext $source = null,
    ) {
        $this->failureBackoff = max(1, $this->failureBackoff);
    }

    /**
     * @return array{summary: array<int, array<string, mixed>>, libraries: array<int, array<string, mixed>>, refreshedLabel: string, refreshStatus: string, complete: bool, historyAvailable: bool}
     */
    public function data(): array
    {
        try {
            $client = $this->source?->verifiedClient() ?? $this->client ?? new JellyfinClient();
            if ($client instanceof JellyfinClient) {
                $client->verifiedRead();
            }
            $folders = $this->targetFolders($client->mediaFolders());
        } catch (\Throwable) {
            return [
                'summary' => $this->summary([]),
                'libraries' => [],
                'refreshedLabel' => 'Jellyfin unavailable',
                'refreshStatus' => 'jellyfin_unavailable',
                'complete' => false,
                'historyAvailable' => false,
            ];
        }

        $history = $this->historySnapshot();
        $historyRows = $history['rows'];
        $historyAvailable = $history['available'];
        $libraries = [];
        $complete = $historyAvailable;

        foreach ($folders as $folder) {
            try {
                $meta = is_array($folder['DashboardMeta'] ?? null) ? $folder['DashboardMeta'] : [];
                $id = (string) ($folder['Id'] ?? '');
                $kind = (string) ($meta['kind'] ?? 'mixed');
                $counts = $this->countSnapshot($client, $id, $kind, (string) ($meta['accent'] ?? '#7c5cff'));
                $libraries[] = $this->libraryCard($folder, $counts, $historyRows, $historyAvailable);
            } catch (\Throwable $e) {
                $complete = false;
                $name = (string) ($folder['DashboardName'] ?? $folder['Name'] ?? 'Unknown library');
                Log::logException(new \RuntimeException(
                    'Could not load Jellyfin library "' . $name . '": ' . $e->getMessage(),
                    previous: $e,
                ));
                $libraries[] = $this->unavailableLibraryCard($folder, $historyRows, $historyAvailable);
            }
        }

        $refreshedLabel = $complete ? 'Live from Jellyfin' : 'Some library details unavailable';
        if (!$historyAvailable) {
            $refreshedLabel = 'Playback history unavailable';
        }

        return [
            'summary' => $this->summary($libraries),
            'libraries' => $libraries,
            'refreshedLabel' => $refreshedLabel,
            'refreshStatus' => !$historyAvailable ? 'history_unavailable_short' : ($complete ? 'live' : 'partial'),
            'complete' => $complete,
            'historyAvailable' => $historyAvailable,
        ];
    }

    /**
     * Library overview with file caching (TTL via LIBRARIES_CACHE_TTL). Returns
     * the cached payload while fresh, otherwise regenerates it. If a refresh
     * fails but a stale cache exists, the stale copy is served.
     *
     * @return array<string, mixed>
     */
    public function cachedPayload(): array
    {
        $cached = $this->readCache();
        if ($this->source !== null && !$this->source->connection->enabled) {
            if ($cached !== null) {
                return $this->stalePayload($cached);
            }
            throw new \RuntimeException('Jellyfin unavailable; no library cache is available.');
        }

        if ($cached !== null && ($this->now() - (int) ($cached['generated_at'] ?? 0)) < $this->ttl()) {
            $cached['cached'] = true;

            return $cached;
        }

        $backoff = $this->backoffPayload($cached);
        if ($backoff !== null) {
            return $backoff;
        }

        try {
            return $this->cache()->withExclusiveLock(function (): array {
                $cached = $this->readCache();
                if ($cached !== null && ($this->now() - (int) ($cached['generated_at'] ?? 0)) < $this->ttl()) {
                    $cached['cached'] = true;

                    return $cached;
                }

                $backoff = $this->backoffPayload($cached);
                if ($backoff !== null) {
                    return $backoff;
                }

                return $this->rebuildCachedPayload($cached);
            });
        } catch (\Throwable $e) {
            if ($cached !== null) {
                return $this->stalePayload($cached);
            }

            throw $e;
        }
    }

    /** @param array<string, mixed>|null $cached @return array<string, mixed> */
    private function rebuildCachedPayload(?array $cached): array
    {
        $data = $this->data();
        if ($data['refreshStatus'] === 'jellyfin_unavailable') {
            $this->rememberFailure(null, 'Jellyfin unavailable; no library cache is available.');
            if ($cached === null) {
                throw new \RuntimeException('Jellyfin unavailable; no library cache is available.');
            }

            return $this->retryingPayload($this->stalePayload($cached));
        }

        if (!$data['complete']) {
            $partial = $this->payload($data);
            if ($cached !== null && $this->cacheCoversLibraries($cached, $data)) {
                $this->rememberFailure(null, 'The library refresh was incomplete.');

                return $this->retryingPayload($this->stalePayload($cached, 'cached_incomplete'));
            }

            $this->rememberFailure($partial, 'The library refresh was incomplete.');

            return $partial;
        }

        $payload = $this->payload($data);
        $this->writeCache($payload);
        $this->clearFailure();

        return $payload;
    }

    /**
     * Force a fresh scan and write it to the cache. Used by the background
     * warmer (bin/console.php libraries:warm) so a visitor never triggers a cold
     * scan inside their request. Throws (leaving any existing cache intact) when
     * Jellyfin is unavailable, so a transient outage never overwrites good data.
     *
     * @return array<string, mixed>
     */
    public function refreshCache(): array
    {
        return $this->cache()->withExclusiveLock(fn (): array => $this->refreshCacheUnlocked());
    }

    /** @return array<string, mixed> */
    private function refreshCacheUnlocked(): array
    {
        $data = $this->data();

        if ($data['refreshStatus'] === 'jellyfin_unavailable' || !$data['complete']) {
            $this->rememberFailure(null, 'One or more library details are unavailable.');
            throw new \RuntimeException('One or more Jellyfin libraries are unavailable; keeping the existing library cache.');
        }

        $payload = $this->payload($data);

        $this->writeCache($payload);
        $this->clearFailure();

        return $payload;
    }

    /**
     * @param array{summary: array<int, array<string, mixed>>, libraries: array<int, array<string, mixed>>, refreshedLabel: string, refreshStatus: string, complete: bool} $data
     * @return array<string, mixed>
     */
    private function payload(array $data): array
    {
        return [
            'summary' => $data['summary'],
            'libraries' => $data['libraries'],
            'refreshedLabel' => $data['refreshedLabel'],
            'refreshStatus' => $data['refreshStatus'],
            'generated_at' => $this->now(),
            'cached' => false,
            'partial' => !$data['complete'],
            'monitoring_context' => $this->monitoringExclusions()->fingerprint(),
            'theme_classification_context' => $this->themeClassificationContext(),
            'minimum_viewing_seconds' => MinimumViewingTime::seconds(),
        ];
    }

    /**
     * @param array<string, mixed> $cached
     * @return array<string, mixed>
     */
    private function stalePayload(array $cached, string $status = 'showing_cached'): array
    {
        $cached['cached'] = true;
        $cached['stale'] = true;
        $cached['refreshedLabel'] = match ($status) {
            'cached_incomplete' => 'Showing cached stats after an incomplete refresh',
            'cached_retrying' => 'Showing cached stats while refresh waits to retry',
            default => 'Showing cached library stats',
        };
        $cached['refreshStatus'] = $status;

        return $cached;
    }

    /** @param array<string, mixed>|null $cached @return array<string, mixed>|null */
    private function backoffPayload(?array $cached): ?array
    {
        $failure = $this->readFailure();
        if ($failure === null || (int) ($failure['retry_after'] ?? 0) <= $this->now()) {
            return null;
        }

        if ($cached !== null) {
            return $this->retryingPayload($this->stalePayload($cached, 'cached_retrying'));
        }

        if (is_array($failure['payload'] ?? null)) {
            $payload = $failure['payload'];
            $payload['cached'] = true;

            return $this->retryingPayload($payload);
        }

        throw new \RuntimeException((string) ($failure['message'] ?? 'Library refresh is waiting to retry.'));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function retryingPayload(array $payload): array
    {
        $payload['retrying'] = true;

        return $payload;
    }

    /** @param array<string, mixed>|null $payload */
    private function rememberFailure(?array $payload, string $message): void
    {
        try {
            $this->failureCache()->write([
                'retry_after' => $this->now() + $this->failureBackoff,
                'monitoring_context' => $this->monitoringExclusions()->fingerprint(),
                'theme_classification_context' => $this->themeClassificationContext(),
                'minimum_viewing_seconds' => MinimumViewingTime::seconds(),
                'message' => $message,
                'payload' => $payload,
            ]);
        } catch (\Throwable) {
            // A failed retry marker must never hide the usable partial or stale response.
        }
    }

    /** @return array<string, mixed>|null */
    private function readFailure(): ?array
    {
        $failure = $this->failureCache()->read();
        if ($failure === null) {
            return null;
        }

        $context = (string) ($failure['monitoring_context'] ?? '');
        $expected = $this->monitoringExclusions()->fingerprint();
        $themeContext = $this->themeClassificationContext();

        return $context !== ''
            && hash_equals($expected, $context)
            && ($failure['minimum_viewing_seconds'] ?? 0) === MinimumViewingTime::seconds()
            && $themeContext !== null
            && ($themeContext === '' || (
                is_string($failure['theme_classification_context'] ?? null)
                && hash_equals($themeContext, $failure['theme_classification_context'])
            ))
                ? $failure
                : null;
    }

    private function clearFailure(): void
    {
        @unlink($this->cacheFile() . '.retry');
    }

    private function failureCache(): AtomicJsonFile
    {
        return new AtomicJsonFile($this->cacheFile() . '.retry');
    }

    private function now(): int
    {
        return ($this->clock ?? static fn (): int => time())();
    }

    /**
     * A cache created before partial refreshes were tracked may already be
     * missing libraries. Only use it as a fallback when it covers every
     * library Jellyfin returned during the current refresh.
     *
     * @param array<string, mixed> $cached
     * @param array{libraries: array<int, array<string, mixed>>} $data
     */
    private function cacheCoversLibraries(array $cached, array $data): bool
    {
        $cachedLibraries = is_array($cached['libraries'] ?? null) ? $cached['libraries'] : [];
        $cachedNames = [];
        foreach ($cachedLibraries as $library) {
            if (is_array($library)) {
                $cachedNames[] = mb_strtolower((string) ($library['name'] ?? ''));
            }
        }

        foreach ($data['libraries'] as $library) {
            $name = mb_strtolower((string) ($library['name'] ?? ''));
            if ($name !== '' && !in_array($name, $cachedNames, true)) {
                return false;
            }
        }

        return $data['libraries'] !== [];
    }

    private function ttl(): int
    {
        return max(30, (int) (Config::get('LIBRARIES_CACHE_TTL', '300') ?? '300'));
    }

    private function cacheFile(): string
    {
        $name = $this->source === null ? 'libraries.json' : 'libraries-' . $this->source->cacheKey() . '.json';
        return $this->cachePath ?? dirname(__DIR__, 2) . '/var/cache/' . $name;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCache(): ?array
    {
        $cached = $this->cache()->read();
        $policy = $this->monitoringExclusions();
        // Old cache files predate monitoring exclusions and represent an empty
        // rule set. Never reuse their viewing summaries with active exclusions.
        $context = $cached['monitoring_context'] ?? (new MonitoringExclusions([]))->fingerprint();
        $themeContext = $this->themeClassificationContext();

        return $context === $policy->fingerprint()
            && ($cached['minimum_viewing_seconds'] ?? 0) === MinimumViewingTime::seconds()
            && $themeContext !== null
            && ($themeContext === '' || (
                is_string($cached['theme_classification_context'] ?? null)
                && hash_equals($themeContext, $cached['theme_classification_context'])
            ))
                ? $cached
                : null;
    }

    private function themeClassificationContext(): ?string
    {
        try {
            $history = $this->source?->history() ?? $this->history ?? new PlayHistoryRepository();
            if ($history instanceof PlayHistoryRepository) {
                return $history->themePlaybackExclusions()->fingerprint();
            }
        } catch (\Throwable) {
            return null;
        }

        return '';
    }

    private function monitoringExclusions(): MonitoringExclusions
    {
        return $this->exclusions ?? $this->source?->history()->exclusions() ?? new MonitoringExclusions();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeCache(array $payload): void
    {
        $this->cache()->write($payload);
    }

    private function cache(): AtomicJsonFile
    {
        return new AtomicJsonFile($this->cacheFile());
    }

    /**
     * @param array<int, array<string, mixed>> $folders
     * @return array<int, array<string, mixed>>
     */
    private function targetFolders(array $folders): array
    {
        $result = [];
        foreach ($folders as $folder) {
            $name = (string) ($folder['Name'] ?? '');
            if ($name === '') {
                continue;
            }
            $collectionType = strtolower((string) ($folder['CollectionType'] ?? ''));
            if (in_array($collectionType, self::SKIP_COLLECTION_TYPES, true)) {
                continue;
            }

            $result[] = array_merge($folder, [
                'DashboardMeta' => $this->metaFor($name, $collectionType),
                'DashboardName' => $name,
            ]);
        }

        return $result;
    }

    /**
     * Curated metadata for a known library, or derived metadata (kind from the
     * collection type, an accent from the palette, a glyph from the name) for
     * any other library, so new Jellyfin libraries appear automatically.
     *
     * @return array<string, string>
     */
    private function metaFor(string $name, string $collectionType): array
    {
        if (isset(self::TARGETS[$name])) {
            return self::TARGETS[$name];
        }

        return [
            'display' => $name,
            'kind' => $this->deriveKind($collectionType),
            'accent' => self::ACCENTS[abs(crc32($name)) % count(self::ACCENTS)],
            'glyph' => $this->glyphFor($name),
        ];
    }

    private function deriveKind(string $collectionType): string
    {
        return match ($collectionType) {
            'tvshows' => 'tv',
            'movies' => 'movies',
            'music' => 'music',
            'homevideos', 'photos' => 'videos',
            default => 'mixed',
        };
    }

    private function glyphFor(string $name): string
    {
        $letters = '';
        foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
            if ($part !== '') {
                $letters .= mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8');
            }
        }

        return mb_substr($letters !== '' ? $letters : mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8'), 0, 3, 'UTF-8');
    }

    /** @return array{rows: array<int, \Dibi\Row>, available: bool} */
    private function historySnapshot(): array
    {
        try {
            return [
                'rows' => ($this->source?->history() ?? $this->history ?? new PlayHistoryRepository())->itemPlaySummaries(),
                'available' => true,
            ];
        } catch (\Throwable $e) {
            Log::logException(new \RuntimeException('Could not read library playback history.', previous: $e));

            return ['rows' => [], 'available' => false];
        }
    }

    /**
     * @param array<string, mixed> $folder
     * @param array<int, \Dibi\Row> $historyRows
     * @return array<string, mixed>
     */
    private function libraryCard(array $folder, array $counts, array $historyRows, bool $historyAvailable): array
    {
        /** @var array<string, string> $meta */
        $meta = $folder['DashboardMeta'];
        $id = (string) ($folder['Id'] ?? '');
        $name = (string) $meta['display'];
        $kind = (string) $meta['kind'];
        $accent = (string) $meta['accent'];
        $actualName = (string) ($folder['DashboardName'] ?? $name);
        $libraryHistory = $historyAvailable
            ? $this->libraryHistory($historyRows, $name, $actualName)
            : $this->unavailableHistory();
        $totalFiles = (int) ($counts['total'] ?? 0);

        return [
            'name' => $name,
            'originalName' => $actualName,
            'type' => $this->typeLabel($kind),
            'kind' => $kind,
            'glyph' => (string) $meta['glyph'],
            'accent' => $accent,
            'chipBg' => $this->alpha($accent, .15),
            'chipBorder' => $this->alpha($accent, .3),
            'banner' => $this->banner($id, $kind),
            'totalFiles' => $this->comma($totalFiles),
            'totalFilesRaw' => $totalFiles,
            'totalPlays' => $historyAvailable ? $this->comma((int) $libraryHistory['plays']) : 'Unavailable',
            'totalPlaysRaw' => (int) $libraryHistory['plays'],
            'playback' => $historyAvailable ? $this->longDuration((int) $libraryHistory['watch_sec']) : 'Unavailable',
            'playbackRaw' => (int) $libraryHistory['watch_sec'],
            'playbackEstimated' => $libraryHistory['estimated'],
            'playbackAvailable' => $historyAvailable,
            'lastActivity' => (string) $libraryHistory['last_activity'],
            'lastPlayedAt' => $libraryHistory['last_played_at'],
            'lastTitleDefault' => $libraryHistory['last_title_default'],
            'lastUserDefault' => $libraryHistory['last_user_default'],
            'lastPlayed' => (string) $libraryHistory['last_played'],
            'lastUser' => (string) $libraryHistory['last_user'],
            'breakdown' => $counts['breakdown'] ?? [],
            'available' => true,
            'isMovies' => $kind === 'movies' || $kind === 'standup' || $kind === 'events',
            'isTv' => $kind === 'tv',
            'isAnime' => $kind === 'anime',
            'isEvent' => $kind === 'events',
        ];
    }

    /**
     * @param array<string, mixed> $folder
     * @param array<int, \Dibi\Row> $historyRows
     * @return array<string, mixed>
     */
    private function unavailableLibraryCard(array $folder, array $historyRows, bool $historyAvailable): array
    {
        /** @var array<string, string> $meta */
        $meta = is_array($folder['DashboardMeta'] ?? null) ? $folder['DashboardMeta'] : $this->metaFor(
            (string) ($folder['Name'] ?? 'Library'),
            strtolower((string) ($folder['CollectionType'] ?? '')),
        );
        $id = (string) ($folder['Id'] ?? '');
        $name = (string) ($meta['display'] ?? $folder['Name'] ?? 'Library');
        $kind = (string) ($meta['kind'] ?? 'mixed');
        $accent = (string) ($meta['accent'] ?? '#7c5cff');
        $actualName = (string) ($folder['DashboardName'] ?? $folder['Name'] ?? $name);
        $libraryHistory = $historyAvailable
            ? $this->libraryHistory($historyRows, $name, $actualName)
            : $this->unavailableHistory();

        return [
            'name' => $name,
            'originalName' => $actualName,
            'type' => $this->typeLabel($kind),
            'kind' => $kind,
            'glyph' => (string) ($meta['glyph'] ?? $this->glyphFor($name)),
            'accent' => $accent,
            'chipBg' => $this->alpha($accent, .15),
            'chipBorder' => $this->alpha($accent, .3),
            'banner' => $this->banner($id, $kind),
            'totalFiles' => 'Unavailable',
            'totalFilesRaw' => 0,
            'totalPlays' => $historyAvailable ? $this->comma((int) $libraryHistory['plays']) : 'Unavailable',
            'totalPlaysRaw' => (int) $libraryHistory['plays'],
            'playback' => $historyAvailable ? $this->longDuration((int) $libraryHistory['watch_sec']) : 'Unavailable',
            'playbackRaw' => (int) $libraryHistory['watch_sec'],
            'playbackEstimated' => $libraryHistory['estimated'],
            'playbackAvailable' => $historyAvailable,
            'lastActivity' => (string) $libraryHistory['last_activity'],
            'lastPlayedAt' => $libraryHistory['last_played_at'],
            'lastTitleDefault' => $libraryHistory['last_title_default'],
            'lastUserDefault' => $libraryHistory['last_user_default'],
            'lastPlayed' => (string) $libraryHistory['last_played'],
            'lastUser' => (string) $libraryHistory['last_user'],
            'breakdown' => [],
            'available' => false,
            'isMovies' => $kind === 'movies' || $kind === 'standup' || $kind === 'events',
            'isTv' => $kind === 'tv',
            'isAnime' => $kind === 'anime',
            'isEvent' => $kind === 'events',
        ];
    }

    /**
     * @return array{total: int, breakdown: list<array{key: string, raw: int, value: string, label: string, color: string}>}
     */
    private function countSnapshot(LibraryOverviewClient $client, string $parentId, string $kind, string $accent): array
    {
        if (in_array($kind, ['tv', 'anime'], true)) {
            $series = $this->countItems($client, $parentId, 'Series');
            $seasons = $this->countItems($client, $parentId, 'Season');
            $episodes = $this->countItems($client, $parentId, 'Episode');

            return [
                'total' => $episodes,
                'breakdown' => [
                    $this->breakdown($series, 'series', 'Series', $accent),
                    $this->breakdown($seasons, 'seasons', 'Seasons', '#f0c46b'),
                    $this->breakdown($episodes, 'episodes', 'Episodes', '#3b9eff'),
                ],
            ];
        }

        if ($kind === 'music') {
            $artists = $this->countItems($client, $parentId, 'MusicArtist');
            $albums = $this->countItems($client, $parentId, 'MusicAlbum');
            $songs = $this->countItems($client, $parentId, 'Audio');

            return [
                'total' => $songs,
                'breakdown' => [
                    $this->breakdown($artists, 'artists', 'Artists', $accent),
                    $this->breakdown($albums, 'albums', 'Albums', '#f0c46b'),
                    $this->breakdown($songs, 'songs', 'Songs', '#3b9eff'),
                ],
            ];
        }

        if ($kind === 'videos') {
            $videos = $this->countItems($client, $parentId, 'Video');

            return [
                'total' => $videos,
                'breakdown' => [
                    $this->breakdown($videos, 'videos', 'Videos', $accent),
                ],
            ];
        }

        if ($kind === 'mixed') {
            $movies = $this->countItems($client, $parentId, 'Movie');
            $series = $this->countItems($client, $parentId, 'Series');
            $videos = $this->countItems($client, $parentId, 'Video');
            $episodes = $this->countItems($client, $parentId, 'Episode');

            return [
                'total' => $movies + $videos + $episodes,
                'breakdown' => [
                    $this->breakdown($movies, 'movies', 'Movies', $accent),
                    $this->breakdown($series, 'series', 'Series', '#f0c46b'),
                    $this->breakdown($videos, 'videos', 'Videos', '#6fb6ff'),
                    $this->breakdown($episodes, 'episodes', 'Episodes', '#3b9eff'),
                ],
            ];
        }

        $label = match ($kind) {
            'standup' => 'Specials',
            'events' => 'Events',
            default => 'Movies',
        };

        $movies = $this->countItems($client, $parentId, 'Movie');
        $videos = $this->countItems($client, $parentId, 'Video');

        return [
            'total' => $movies + $videos,
            'breakdown' => [
                $this->breakdown($movies, strtolower($label), $label, $accent),
                $this->breakdown($videos, 'videos', 'Videos', '#6fb6ff'),
            ],
        ];
    }

    /** @return array{key: string, raw: int, value: string, label: string, color: string} */
    private function breakdown(int $count, string $key, string $label, string $color): array
    {
        return ['key' => $key, 'raw' => $count, 'value' => $this->comma($count), 'label' => $label, 'color' => $color];
    }

    private function countItems(LibraryOverviewClient $client, string $parentId, string $types): int
    {
        $query = [
            'ParentId' => $parentId,
            'Recursive' => 'true',
            'IncludeItemTypes' => $types,
        ];
        if ($types === 'Episode') {
            $query['ExcludeLocationTypes'] = 'Virtual';
        }

        return $client->itemCount($query);
    }

    /**
     * Plays whose stored real library name matches this library.
     * $rows are per-item summaries (plays / watch_sec) from itemPlaySummaries().
     *
     * @param array<int, \Dibi\Row|array<string, mixed>> $rows
     * @return array{plays: int, watch_sec: int, estimated: bool, last_activity: string, last_played: string, last_user: string, last_played_at: int|null, last_title_default: bool, last_user_default: bool}
     */
    private function libraryHistory(array $rows, string $displayName, string $actualName): array
    {
        $plays = 0;
        $watchSec = 0;
        $estimated = false;
        $last = null;
        $wanted = array_map(
            static fn (string $name): string => mb_strtolower($name),
            array_values(array_filter([$displayName, $actualName], static fn (string $name): bool => $name !== ''))
        );

        foreach ($rows as $row) {
            $resolved = (string) ($row['library'] ?? '');
            if (!in_array(mb_strtolower($resolved), $wanted, true)) {
                continue;
            }

            $plays += (int) ($row['plays'] ?? 1);
            $watchSec += (int) ($row['watch_sec'] ?? $row['watched_sec'] ?? 0);
            $estimated = $estimated || (int) ($row['estimated_plays'] ?? 1) > 0;
            if ($last === null || (string) $row['started_at'] > (string) $last['started_at']) {
                $last = $row;
            }
        }

        if ($last === null) {
            return [
                'plays' => 0,
                'watch_sec' => 0,
                'estimated' => false,
                'last_activity' => 'No plays yet',
                'last_played' => 'No playback recorded',
                'last_user' => 'Unknown user',
                'last_played_at' => null,
                'last_title_default' => true,
                'last_user_default' => true,
            ];
        }

        $series = (string) ($last['series_name'] ?? '');
        $item = (string) ($last['item_name'] ?? '');
        $season = (string) ($last['season_ep'] ?? '');
        $lastDate = new \DateTimeImmutable((string) $last['started_at']);
        $title = $series !== '' ? $series : ($item !== '' ? $item : 'Unknown title');
        $episode = $series !== '' ? ($season !== '' ? $season . ' - ' : '') . $item : '';

        return [
            'plays' => $plays,
            'watch_sec' => $watchSec,
            'estimated' => $estimated,
            'last_activity' => $this->relativeTime($lastDate),
            'last_played' => $episode !== '' ? $title . ' - ' . $episode : $title,
            'last_user' => (string) ($last['user_name'] ?? 'Unknown user'),
            'last_played_at' => $lastDate->getTimestamp(),
            'last_title_default' => $series === '' && $item === '',
            'last_user_default' => !isset($last['user_name']),
        ];
    }

    /** @return array{plays: int, watch_sec: int, estimated: bool, last_activity: string, last_played: string, last_user: string, last_played_at: null, last_title_default: bool, last_user_default: bool} */
    private function unavailableHistory(): array
    {
        return [
            'plays' => 0,
            'watch_sec' => 0,
            'estimated' => false,
            'last_activity' => 'History unavailable',
            'last_played' => 'Playback history could not be read',
            'last_user' => 'Unavailable',
            'last_played_at' => null,
            'last_title_default' => false,
            'last_user_default' => false,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $libraries
     * @return array<int, array<string, mixed>>
     */
    private function summary(array $libraries): array
    {
        $items = 0;
        $plays = 0;
        $playback = 0;
        $estimated = false;
        $complete = true;
        $historyAvailable = true;

        foreach ($libraries as $library) {
            $items += (int) ($library['totalFilesRaw'] ?? 0);
            $plays += (int) ($library['totalPlaysRaw'] ?? 0);
            $playback += (int) ($library['playbackRaw'] ?? 0);
            $estimated = $estimated || ($library['playbackEstimated'] ?? false);
            $complete = $complete && ($library['available'] ?? true) === true;
            $historyAvailable = $historyAvailable && ($library['playbackAvailable'] ?? true) === true;
        }

        return [
            ['key' => 'title', 'subKey' => 'selected_libraries', 'raw' => count($libraries),
                'label' => 'Libraries', 'color' => '#7c5cff', 'value' => $this->comma(count($libraries)), 'sub' => 'selected media libraries'],
            ['key' => 'total_items', 'subKey' => $complete ? 'item_types' : 'counts_partial', 'raw' => $complete ? $items : null,
                'label' => 'Total Items', 'color' => '#3b9eff', 'value' => $complete ? $this->comma($items) : 'Unavailable', 'sub' => $complete ? 'movies - episodes - songs - videos' : 'one or more libraries could not be counted'],
            ['key' => $estimated ? 'estimated_playback' : 'total_playback', 'subKey' => $historyAvailable ? 'recorded_by_dashboard' : 'history_read_error',
                'raw' => $historyAvailable ? $playback : null, 'duration' => true,
                'label' => $estimated ? 'Estimated Playback' : 'Total Playback', 'color' => '#f7b955', 'value' => $historyAvailable ? $this->longDuration($playback) : 'Unavailable', 'sub' => $historyAvailable ? 'recorded by dashboard' : 'playback history could not be read'],
            ['key' => 'total_plays', 'subKey' => $historyAvailable ? 'recorded_by_dashboard' : 'history_read_error', 'raw' => $historyAvailable ? $plays : null,
                'label' => 'Total Plays', 'color' => '#34d8a6', 'value' => $historyAvailable ? $this->comma($plays) : 'Unavailable', 'sub' => $historyAvailable ? 'recorded by dashboard' : 'playback history could not be read'],
        ];
    }

    private function banner(string $id, string $kind): string
    {
        $fallback = self::BANNERS[$kind] ?? self::BANNERS['movies'];

        if ($id === '') {
            return $fallback;
        }

        $url = '/api/image.php?item=' . rawurlencode($id) . '&type=Primary&maxWidth=900';
        return 'url("' . ($this->source?->path($url) ?? $url) . '"), ' . $fallback;
    }

    private function typeLabel(string $kind): string
    {
        return match ($kind) {
            'tv' => 'TV',
            'anime' => 'Anime',
            'standup' => 'Stand-Up',
            'events' => 'Events',
            'music' => 'Music',
            'videos' => 'Videos',
            'mixed' => 'Library',
            default => 'Movies',
        };
    }

    private function longDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0m';
        }

        $hours = intdiv($seconds, 3600);
        $days = intdiv($hours, 24);
        $months = intdiv($days, 30);
        $years = intdiv($months, 12);

        if ($years > 0) {
            return $years . 'y ' . ($months % 12) . 'mo';
        }

        if ($months > 0) {
            return $months . 'mo ' . ($days % 30) . 'd';
        }

        if ($days > 0) {
            return $days . 'd ' . ($hours % 24) . 'h';
        }

        return $hours > 0 ? $hours . 'h ' . intdiv($seconds % 3600, 60) . 'm' : intdiv($seconds, 60) . 'm';
    }

    private function relativeTime(\DateTimeImmutable $date): string
    {
        $diff = max(0, $this->now() - $date->getTimestamp());
        if ($diff < 3600) {
            $minutes = max(1, intdiv($diff, 60));

            return $minutes . ' minute' . ($minutes === 1 ? '' : 's') . ' ago';
        }
        if ($diff < 86400) {
            $hours = intdiv($diff, 3600);
            return $hours . ($hours === 1 ? ' hour ago' : ' hours ago');
        }

        $days = intdiv($diff, 86400);
        return $days . ($days === 1 ? ' day ago' : ' days ago');
    }

    private function alpha(string $hex, float $alpha): string
    {
        $hex = ltrim($hex, '#');
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        return 'rgba(' . $r . ',' . $g . ',' . $b . ',' . $alpha . ')';
    }

    private function comma(int $value): string
    {
        return number_format($value);
    }

}
