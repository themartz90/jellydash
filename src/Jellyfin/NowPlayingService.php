<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Database;
use Mk\Framework\Log;

final class NowPlayingService
{
    public function __construct(
        private ?JellyfinClient $client = null,
        private ?JellyfinSessionMapper $mapper = null,
        private ?PlayHistoryRepository $history = null,
        private ?LiveLibraryResolver $libraryResolver = null,
        private ?MonitoringExclusions $exclusions = null,
        private ?\Closure $movieIdentityCapture = null,
    ) {
    }

    public static function forConnection(Database $database, JellyfinConnection $connection, ?PlayHistoryRepository $history = null): self
    {
        if (!$connection->enabled) {
            throw new JellyfinConnectionException('unconfigured');
        }
        $client = new JellyfinClient(connection: $connection);
        return new self(
            client: $client,
            mapper: self::mapperFor($client, $connection->id),
            history: $history ?? new PlayHistoryRepository($database, connection: $connection),
            movieIdentityCapture: static fn (array $sessions) => (new MovieRecoveryService(
                $database, $client, new MovieIdentityRepository($database, $connection->storageScope), serverId: $connection->id,
            ))->captureSessions($sessions),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $client = $this->client ?? new JellyfinClient();
        $mapper = $this->mapper ?? self::mapperFor($client);
        $history = null;
        try {
            $history = $this->history ?? new PlayHistoryRepository();
        } catch (\Throwable $e) {
            // Theme metadata and its local cache are optional to live playback.
            // If either is unavailable, unknown sessions remain visible.
            Log::logException($e);
        }
        $observation = $this->observe($client, $mapper, $history, true);
        $sessions = $observation['sessions'];
        $this->captureMovieIdentities($sessions, $client, $history);
        $mapped = $observation['mapped'];
        /** @var array<int, array<string, mixed>> $streams */
        $streams = $mapped['streams'];
        $cycle = [
            'streams' => $streams,
            'metadata_available' => false,
            'recording_available' => false,
            'watch_today' => null,
            'watch_today_available' => false,
            'watch_today_estimated' => true,
            'watch_today_estimate_available' => false,
        ];

        try {
            $history ??= $this->history ?? new PlayHistoryRepository();
            $watchTodaySummary = null;
            $readWatchTodaySummary = static function () use ($history, &$watchTodaySummary): array {
                return $watchTodaySummary ??= $history->watchTimeTodaySummary();
            };
            $cycle = $this->historyCycle(
                $streams,
                fn (array $activeStreams): array => $this->resolveLibraries($activeStreams, $client, $history),
                function () use ($history, $client, $observation): void {
                    if (!$observation['captured']) {
                        throw new HistoryWriteBusyException('This refresh could not capture playback History.');
                    }
                    $history->drainSnapshots(fn (array $pending): array => $this->enrichCaptured($pending, $client, $history));
                },
                static fn (): int => $readWatchTodaySummary()['seconds'],
                static fn (): bool => $readWatchTodaySummary()['estimated'],
            );
        } catch (\Throwable $e) {
            Log::logException($e);
        }
        $streams = $cycle['streams'];

        return [
            'streams' => $streams,
            'hidden_count' => $mapped['hidden_count'],
            'hidden_sources' => $mapped['hidden_sources'],
            'stats' => $this->stats(
                $streams,
                $cycle['watch_today'],
                $cycle['watch_today_estimated'],
                $cycle['watch_today_available'],
                $cycle['watch_today_estimate_available'],
                $cycle['recording_available'],
                $cycle['metadata_available'],
            ),
            'refreshed_at' => gmdate('c'),
        ];
    }

    /**
     * Lightweight read-only stream count for the sidebar badge on non-Now Playing
     * pages. Skips snapshot capture, history writes, movie identity recovery,
     * live library lookups, watch-time queries, and stream display formatting.
     *
     * @return array{stats: array{active_streams: int}}
     */
    public function activeStreamCountPayload(): array
    {
        $client = $this->client ?? new JellyfinClient();
        $mapper = $this->mapper ?? self::mapperFor($client);
        $history = null;
        try {
            $history = $this->history ?? new PlayHistoryRepository();
        } catch (\Throwable $e) {
            Log::logException($e);
        }

        $exclusions = $this->exclusions ?? $history?->exclusions() ?? new MonitoringExclusions();
        $sessions = $exclusions->filterSessions($client->sessions());
        if ($history !== null) {
            try {
                $sessions = $history->themePlaybackExclusions()->filterSessions($sessions, $client);
            } catch (\Throwable $e) {
                Log::logException($e);
            }
        }

        $active = 0;
        foreach ($sessions as $session) {
            if ($mapper->isActivePlayback($session)) {
                ++$active;
            }
        }

        return [
            'stats' => [
                'active_streams' => $active,
            ],
        ];
    }

    /**
     * Fetch the current sessions and persist any active plays, without building
     * the full display payload. Used by the background poller (bin/console.php
     * history:poll) so history is recorded even when no one has the dashboard
     * open. Returns the number of active streams seen.
     */
    public function recordActivePlays(): int
    {
        $client = $this->client ?? new JellyfinClient();
        $mapper = $this->mapper ?? self::mapperFor($client);
        $history = $this->history ?? new PlayHistoryRepository();
        try {
            $observation = $this->observe($client, $mapper, $history, false);
        } catch (HistoryWriteBusyException $error) {
            throw new HistoryPollDeferredException(HistoryPollDeferredException::CAPTURE, $error);
        }
        $sessions = $observation['sessions'];
        $this->captureMovieIdentities($sessions, $client, $history);
        /** @var array<int, array<string, mixed>> $streams */
        $streams = $observation['mapped']['streams'];
        try {
            $history->drainSnapshots(fn (array $pending): array => $this->enrichCaptured($pending, $client, $history));
        } catch (HistoryWriteBusyException $error) {
            throw new HistoryPollDeferredException(HistoryPollDeferredException::DRAIN, $error);
        }
        try {
            $history->themePlaybackExclusions()->classifyHistoryBatch($client);
        } catch (HistoryWriteBusyException $error) {
            throw new HistoryPollDeferredException(HistoryPollDeferredException::CLASSIFICATION, $error);
        }

        return count($streams);
    }

    private static function mapperFor(JellyfinClient $client, string $localId = JellyfinConnection::PRIMARY_ID): JellyfinSessionMapper
    {
        return new JellyfinSessionMapper($client->baseUrl(), $client->storageScope(), $localId, $client->linkUrl(), $client->boundServerId());
    }

    /** @return array<string, mixed> */
    private function observe(JellyfinClient $client, JellyfinSessionMapper $mapper, ?PlayHistoryRepository $history, bool $displayFallback): array
    {
        $exclusions = $this->exclusions ?? $history?->exclusions() ?? new MonitoringExclusions();
        $context = new class () {
            /** @var list<array<string, mixed>>|null */
            public ?array $raw = null;
            /** @var list<array<string, mixed>>|null */
            public ?array $filteredDisplay = null;
            public ?\Throwable $fetchError = null;
        };
        try {
            if ($history === null) {
                throw new HistoryWriteBusyException('History storage is unavailable.');
            }
            return $history->captureSnapshot($client->storageScope(), function () use ($client, $mapper, $history, $exclusions, $context): array {
                $history->assertPlaybackCurrent();
                try {
                    $all = $client->sessions();
                } catch (\Throwable $error) {
                    $context->fetchError = $error;
                    throw $error;
                }
                $history->assertPlaybackCurrent();
                $at = new \DateTimeImmutable('now');
                $counts = [];
                foreach ($all as $session) {
                    $id = trim((string) ($session['Id'] ?? ''));
                    if ($id !== '') {
                        $counts[$id] = ($counts[$id] ?? 0) + 1;
                    }
                }
                $ambiguous = array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));
                $context->raw = $exclusions->filterSessions($all);
                $sessions = $history->themePlaybackExclusions()->filterSessions($context->raw, $client);
                $context->filteredDisplay = $sessions;
                $mapped = $mapper->map($sessions);
                $ordinary = [];
                foreach ($mapped['streams'] as $stream) {
                    if ($history->themePlaybackExclusions()->classification((string) $stream['itemId']) === ThemePlaybackClassifier::ORDINARY) {
                        $ordinary[] = (string) $stream['itemId'];
                    }
                }
                $snapshot = PlaybackSnapshot::create($context->raw, $mapped['streams'], $ordinary, $ambiguous);
                return ['sessions' => $sessions, 'mapped' => $mapped, 'streams' => [...$snapshot['streams'], ...$history->themePlaybackExclusions()->observedThemeSamples()],
                    'connections' => $snapshot['connections'], 'at' => $at, 'captured' => true];
            });
        } catch (\Throwable $error) {
            if (!$displayFallback || $context->fetchError !== null || $error instanceof JellyfinConnectionException) {
                throw $error;
            }
            Log::logException($error);
            $context->raw ??= $exclusions->filterSessions($client->sessions());
            if ($context->filteredDisplay === null && $history !== null) {
                try {
                    $context->filteredDisplay = $history->themePlaybackExclusions()->filterSessions($context->raw, $client);
                } catch (\Throwable $filterError) {
                    Log::logException($filterError);
                }
            }
            $context->filteredDisplay ??= array_values(array_filter($context->raw, static fn (array $session): bool =>
                !is_array($session['NowPlayingItem'] ?? null) || (new ThemePlaybackClassifier())->classify($session['NowPlayingItem']) !== ThemePlaybackClassifier::THEME));
            return ['sessions' => $context->filteredDisplay, 'mapped' => $mapper->map($context->filteredDisplay), 'captured' => false];
        }
    }

    /** @param array<int, array<string, mixed>> $pending @return array<int, array<string, mixed>> */
    private function enrichCaptured(array $pending, JellyfinClient $client, PlayHistoryRepository $history): array
    {
        $themes = array_filter($pending, static fn (array $stream): bool => ($stream['themeClassification'] ?? null) === ThemePlaybackClassifier::THEME);
        $active = array_filter($pending, static fn (array $stream): bool => ($stream['themeClassification'] ?? null) !== ThemePlaybackClassifier::THEME);
        try {
            $active = $this->resolveLibraries($active, $client, $history);
        } catch (\Throwable $error) {
            Log::logException($error);
        }
        return [...$active, ...$themes];
    }

    /** @param array<int, array<string, mixed>> $sessions */
    private function captureMovieIdentities(array $sessions, JellyfinClient $client, ?PlayHistoryRepository $history): void
    {
        if ($sessions === [] || ($this->movieIdentityCapture === null && $client->baseUrl() === '')) {
            return;
        }
        try {
            if ($this->movieIdentityCapture !== null) {
                $capture = fn () => ($this->movieIdentityCapture)($sessions);
                if ($history !== null) {
                    $history->withCurrentPlayback($capture);
                } else {
                    $capture();
                }
            } else {
                (new MovieRecoveryService(client: $client))->captureSessions($sessions);
            }
        } catch (\Throwable $error) {
            // Identity enrichment must not prevent recording a real play.
            Log::logException($error);
        }
    }

    /**
     * Resolve each new active session once, then use its confirmed History row
     * as the lightweight cache for later five-second dashboard refreshes.
     *
     * @param array<int, array<string, mixed>> $streams
     * @return array<int, array<string, mixed>>
     */
    private function resolveLibraries(
        array $streams,
        JellyfinClient $client,
        PlayHistoryRepository $history,
    ): array {
        if ($streams === []) {
            return [];
        }

        $known = $history->resolvedLibrariesForStreams($streams);
        $resolver = $this->libraryResolver ?? new LiveLibraryResolver(
            static fn (array $ids): array => $client->itemImportMeta($ids),
        );

        return $resolver->resolve($streams, $known);
    }

    /**
     * Keep optional metadata, recording, and summary reads independent so one
     * failure cannot turn a different operation into a false success value.
     *
     * @param array<int, array<string, mixed>> $streams
     * @param callable(array<int, array<string, mixed>>): array<int, array<string, mixed>> $resolve
     * @param callable(array<int, array<string, mixed>>): void $record
     * @param callable(): int $readWatchTime
     * @param callable(): bool $readEstimated
     * @return array{
     *     streams: array<int, array<string, mixed>>,
     *     metadata_available: bool,
     *     recording_available: bool,
     *     watch_today: int|null,
     *     watch_today_available: bool,
     *     watch_today_estimated: bool,
     *     watch_today_estimate_available: bool
     * }
     */
    private function historyCycle(
        array $streams,
        callable $resolve,
        callable $record,
        callable $readWatchTime,
        callable $readEstimated,
    ): array {
        $metadataAvailable = true;
        try {
            $streams = $resolve($streams);
        } catch (\Throwable $e) {
            $metadataAvailable = false;
            Log::logException($e);
        }

        $recordingAvailable = true;
        try {
            $record($streams);
        } catch (\Throwable $e) {
            $recordingAvailable = false;
            Log::logException($e);
        }

        $watchToday = null;
        $watchTodayAvailable = false;
        try {
            $watchToday = $readWatchTime();
            $watchTodayAvailable = true;
        } catch (\Throwable $e) {
            Log::logException($e);
        }

        $watchTodayEstimated = true;
        $watchTodayEstimateAvailable = false;
        if ($watchTodayAvailable) {
            try {
                $watchTodayEstimated = $readEstimated();
                $watchTodayEstimateAvailable = true;
            } catch (\Throwable $e) {
                Log::logException($e);
            }
        }

        return [
            'streams' => $streams,
            'metadata_available' => $metadataAvailable,
            'recording_available' => $recordingAvailable,
            'watch_today' => $watchToday,
            'watch_today_available' => $watchTodayAvailable,
            'watch_today_estimated' => $watchTodayEstimated,
            'watch_today_estimate_available' => $watchTodayEstimateAvailable,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $streams
     * @return array<string, mixed>
     */
    private function stats(
        array $streams,
        ?int $watchToday,
        bool $watchTodayEstimated,
        bool $watchTodayAvailable = true,
        bool $watchTodayEstimateAvailable = true,
        bool $recordingAvailable = true,
        bool $metadataAvailable = true,
    ): array {
        $users = [];
        $bitrate = 0;
        $transcodes = 0;

        foreach ($streams as $stream) {
            $user = (string) ($stream['user'] ?? '');
            if ($user !== '') {
                $users[$user] = true;
            }
            $bitrate += (int) ($stream['bitrate'] ?? 0);
            if (($stream['isTranscode'] ?? false) === true) {
                $transcodes++;
            }
        }

        return [
            'watch_today' => $watchTodayAvailable
                ? (($watchTodayEstimated || !$watchTodayEstimateAvailable) ? 'about ' : '')
                    . PlaybackStatisticsService::formatDuration((int) $watchToday)
                : 'Unavailable',
            'watch_today_available' => $watchTodayAvailable,
            'watch_today_seconds' => $watchTodayAvailable ? $watchToday : null,
            'watch_today_estimated' => $watchTodayAvailable
                && ($watchTodayEstimated || !$watchTodayEstimateAvailable),
            'watch_today_estimate_available' => $watchTodayEstimateAvailable,
            'collection_status' => $recordingAvailable ? 'ok' : 'degraded',
            'recording_available' => $recordingAvailable,
            'metadata_available' => $metadataAvailable,
            'active_streams' => count($streams),
            'active_users' => count($users),
            'bandwidth_mbps' => number_format($bitrate / 1000000, 1, '.', ''),
            'transcodes' => $transcodes,
        ];
    }

}
