<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;
use Mk\Framework\ExclusionList;

/** @phpstan-import-type MostWatchedRankings from StatisticsPayloadCache */
final class PlaybackStatisticsService
{
    private const RANGES = [
        'week' => ['label' => '7 days', 'sub' => 'Last 7 days'],
        'month' => ['label' => '30 days', 'sub' => 'Last 30 days'],
        'year' => ['label' => '12 months', 'sub' => 'Last 12 months'],
        'all' => ['label' => 'All time', 'sub' => 'All recorded history'],
    ];

    private const COLORS = ['#7c5cff', '#34d8a6', '#3b9eff', '#f7b955', '#ff6b9d', '#f0913a', '#6f7bff', '#c44fff'];

    public function __construct(
        private ?PlayHistoryRepository $repository = null,
        private ?JellyfinClient $client = null,
        private ?StatisticsPayloadCache $payloadCache = null,
        private readonly ?JellyfinReadContext $source = null,
    ) {
    }

    private ?JellyfinUserAvatars $avatars = null;

    /**
     * Return the completed Statistics payload through its short per-range
     * cache. The calculation itself stays in data() so accuracy tests and
     * callers that need an explicit snapshot remain deterministic.
     *
     * @return array<string, mixed>
     */
    public function cachedData(string $range, ?\DateTimeImmutable $now = null): array
    {
        $range = StatisticsPeriod::normalizeRange($range);
        $now ??= new \DateTimeImmutable('now');

        $cacheDirectory = $this->source === null ? null : CACHE_DIR . '/statistics/' . $this->source->cacheKey();
        $cache = $this->payloadCache ?? new StatisticsPayloadCache($cacheDirectory);
        $fingerprint = $this->cacheContextFingerprint();

        return $cache->remember(
            $range,
            $now,
            $fingerprint,
            fn (): array => $this->buildData($range, $now, $cache, $fingerprint),
        );
    }

    /** Earlier windows share only the all-time rankings, on the real cache clock.
     * @return array<string, mixed>
     */
    public function historicalData(string $range, \DateTimeImmutable $through, \DateTimeImmutable $now): array
    {
        $directory = $this->source === null ? null : CACHE_DIR . '/statistics/' . $this->source->cacheKey();
        $cache = $this->payloadCache ?? new StatisticsPayloadCache($directory);

        return $this->buildData($range, $through, $cache, $this->cacheContextFingerprint(), $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function data(string $range, ?\DateTimeImmutable $now = null): array
    {
        return $this->buildData($range, $now, null, null);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildData(
        string $range,
        ?\DateTimeImmutable $now,
        ?StatisticsPayloadCache $mostWatchedCache,
        ?string $contextFingerprint,
        ?\DateTimeImmutable $cacheTime = null,
    ): array {
        $range = array_key_exists($range, self::RANGES) ? $range : 'week';
        $now ??= new \DateTimeImmutable('now');
        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();
        $periodStart = StatisticsPeriod::currentStart($range, $now);
        $periodEnd = $periodStart === null ? null : $now->setTime(0, 0)->modify('+1 day');
        $rows = $repository->statisticsRowsForPeriod($periodStart, $periodEnd, includeConversion: true);
        $previousRows = $this->previousRows($repository, $range, $now);

        $throughDate = $range !== 'all' && $cacheTime !== null && $now->setTime(0, 0) < $cacheTime->setTime(0, 0)
            ? $now->format('Y-m-d')
            : null;
        $users = array_map(function (array $user) use ($range, $periodStart, $periodEnd, $throughDate): array {
            if ((bool) $user['filterable']) {
                $user['href'] = $this->historyUrl($range, $periodStart, $periodEnd, (string) $user['user']);
                $user['profileHref'] = $this->viewerProfileUrl($range, (string) $user['user'], $throughDate);
            }

            unset($user['filterable']);

            return $user;
        }, $this->users($rows));
        $clients = $this->clientHistoryLinks(
            $this->clients($rows),
            $range,
            $periodStart,
            $periodEnd,
        );
        $directness = $this->directness($rows);
        foreach ($directness['legend'] as $index => $item) {
            $directness['legend'][$index]['href'] = $this->historyUrl(
                $range,
                $periodStart,
                $periodEnd,
                method: (string) $item['method'],
            );
        }
        $codecCounts = $this->counts($rows, 'source_video_codec');
        $breakdown = TranscodeBreakdown::summarize($rows);
        $reasonSessions = $breakdown['covered'];
        $conversions = [];
        foreach ($breakdown['types'] as $type => $count) {
            $conversions[] = [
                'type' => $type, 'count' => $count,
                'href' => $this->historyUrl($range, $periodStart, $periodEnd, method: 'transcode-' . $type),
            ];
        }
        $insights = $breakdown['insights'];
        foreach ($insights as &$insight) {
            $tokens = $breakdown['members'][$insight['name']];
            $insight['href'] = $this->historyUrl($range, $periodStart, $periodEnd, method: 'transcode', reasons: $tokens);
            $insight['clientHref'] = $this->historyUrl(
                $range, $periodStart, $periodEnd, client: $insight['client'], method: 'transcode', reasons: $tokens,
            );
        }
        unset($insight);
        $codecs = $this->bars($codecCounts, 'Other codecs', $this->codecMembers($rows));
        foreach ($codecs as &$codec) {
            $codec['href'] = $this->historyUrl($range, $periodStart, $periodEnd, codecs: $codec['members']);
        }
        unset($codec);
        $reasons = $this->bars($breakdown['counts'], 'Other reasons', $breakdown['members']);
        foreach ($reasons as &$reason) {
            $reason['href'] = $this->historyUrl($range, $periodStart, $periodEnd, method: 'transcode', reasons: $reason['members']);
        }
        unset($reason);
        $watchSeconds = $this->sumViewingSeconds($rows);
        $previousWatchSeconds = $this->sumViewingSeconds($previousRows);
        $watchTimeEstimated = $this->hasEstimatedViewingTime($rows);
        $plays = count($rows);
        $previousPlays = count($previousRows);
        $transcodeRate = self::standalonePercentage($directness['transcode_count'], $plays);
        $previousDirectness = $this->directness($previousRows);
        $previousTranscodeRate = count($previousRows) > 0
            ? self::standalonePercentage($previousDirectness['transcode_count'], count($previousRows))
            : null;
        $allTimeTitleGroups = $range === 'all'
            ? $this->groupTitles($this->titleRowsWithoutExcludedLibraries($rows))
            : null;
        $trending = $this->trending($rows, $range, $periodStart, $periodEnd, $allTimeTitleGroups);
        if ($mostWatchedCache !== null && $contextFingerprint !== null && $range !== 'all') {
            $mostWatched = $mostWatchedCache->rememberMostWatched(
                $cacheTime ?? $now,
                $contextFingerprint,
                fn (): array => $this->mostWatched($repository, $range, $rows, null),
            );
        } else {
            $mostWatched = $this->mostWatched($repository, $range, $rows, $allTimeTitleGroups);
            if ($mostWatchedCache !== null && $contextFingerprint !== null && $range === 'all') {
                $mostWatchedCache->storeMostWatched($now, $contextFingerprint, $mostWatched);
            }
        }

        return [
            'range' => $range,
            'periodStart' => $periodStart?->format('Y-m-d'),
            'periodLastDay' => $now->format('Y-m-d'),
            'watchSeconds' => $watchSeconds,
            'playsRaw' => $plays,
            'viewersRaw' => count($users),
            'transcodeRateRaw' => $transcodeRate,
            'codecCovered' => array_sum($codecCounts),
            'reasonCovered' => $reasonSessions,
            'transcodeCount' => $directness['transcode_count'],
            'rangeLabel' => self::RANGES[$range]['label'],
            'ranges' => $this->ranges($range),
            'subLabel' => ($periodStart === null
                ? self::RANGES[$range]['sub']
                : $periodStart->format('j M Y') . ' to ' . $now->format('j M Y')) . ' - all libraries',
            'trending' => $trending['plays'],
            'trendingByTime' => $trending['time'],
            'hasTrending' => $trending['plays'] !== [],
            'mostWatched' => $mostWatched['plays'],
            'mostWatchedByTime' => $mostWatched['time'],
            'hasMostWatched' => $mostWatched['plays']['series'] !== [] || $mostWatched['plays']['movies'] !== [],
            'kpis' => [
                $this->kpi(
                    $watchTimeEstimated ? 'Estimated Watch Time' : 'Total Watch Time',
                    '#7c5cff',
                    $this->duration($watchSeconds),
                    $this->delta($watchSeconds, $previousWatchSeconds, $range, 'watch time'),
                    $this->historyUrl($range, $periodStart, $periodEnd),
                ),
                $this->kpi(
                    'Total Plays',
                    '#3b9eff',
                    $this->comma($plays),
                    $this->delta($plays, $previousPlays, $range, 'plays'),
                    $this->historyUrl($range, $periodStart, $periodEnd),
                ),
                $this->kpi('Viewers', '#34d8a6', (string) count($users), ['text' => count($users) === 1 ? 'unique viewer' : 'unique viewers', 'color' => 'rgba(255,255,255,0.42)']),
                $this->kpi(
                    'Transcode Rate',
                    '#f7b955',
                    $transcodeRate . '%',
                    $this->rateDelta($transcodeRate, $previousTranscodeRate, $range),
                    $this->historyUrl($range, $periodStart, $periodEnd, method: 'transcode'),
                ),
            ],
            'totalWatch' => $this->duration($watchSeconds),
            'totalWatchHref' => $this->historyUrl($range, $periodStart, $periodEnd),
            'watchTimeEstimated' => $watchTimeEstimated,
            'totalWatchDelta' => $this->delta($watchSeconds, $previousWatchSeconds, $range, 'previous period')['text'],
            'totalWatchDeltaColor' => $this->delta($watchSeconds, $previousWatchSeconds, $range, 'previous period')['color'],
            'trend' => $this->trend($rows, $range, $now),
            'trendUnit' => $this->trendUnit($range),
            'activityHeatmap' => $this->activityHeatmap($rows),
            'peakConcurrent' => $this->peakConcurrent($rows),
            'topUsers' => array_slice($users, 0, 6),
            'directnessConic' => $directness['conic'],
            'directVal' => $directness['direct_pct'] . '%',
            'directnessLegend' => $directness['legend'],
            'codecs' => $codecs,
            'hasCodecData' => $codecs !== [],
            'codecCoverage' => $this->codecCoverage(array_sum($codecCounts), $plays),
            'reasons' => $reasons,
            'conversions' => $conversions,
            'reasonInsights' => $insights,
            'hasReasonData' => $reasons !== [],
            'reasonCoverage' => $this->reasonCoverage($reasonSessions, $directness['transcode_count']),
            'clientsConic' => $clients['conic'],
            'totalSessionsVal' => $this->comma($plays),
            'clientBreakdown' => $clients['breakdown'],
            'clientsRanked' => $clients['ranked'],
            'clientsTranscode' => $clients['transcode'],
            'clientsUsage' => $clients['usage'],
            'usersTable' => $users,
            'isEmpty' => $plays === 0,
        ];
    }

    /**
     * Trending always prioritizes distinct viewers in the selected period.
     * The selected metric breaks ties between titles with the same audience.
     *
     * @param array<int, \Dibi\Row> $rows
     * @param array<string, array<string, mixed>>|null $preparedGroups
     * @return array{plays: array<int, array<string, mixed>>, time: array<int, array<string, mixed>>}
     */
    private function trending(
        array $rows,
        string $range,
        ?\DateTimeImmutable $periodStart,
        ?\DateTimeImmutable $periodEnd,
        ?array $preparedGroups = null,
    ): array {
        $items = $this->titleCards(
            $preparedGroups ?? $this->groupTitles($this->titleRowsWithoutExcludedLibraries($rows)),
            $range,
            $periodStart,
            $periodEnd,
        );

        return [
            'plays' => $this->rankedTitles($items, 'users', 'plays'),
            'time' => $this->rankedTitles($items, 'users', 'watchedSeconds'),
        ];
    }

    /**
     * Most Watched ranks movies and series separately across all recorded history.
     *
     * @param array<int, \Dibi\Row> $rangeRows rows already fetched for the page's range
     * @param array<string, array<string, mixed>>|null $preparedAllTimeGroups
     * @return MostWatchedRankings
     */
    private function mostWatched(
        PlayHistoryRepository $repository,
        string $range,
        array $rangeRows,
        ?array $preparedAllTimeGroups = null,
    ): array {
        // The 'all' range already fetched the full table; don't fetch it twice.
        if ($preparedAllTimeGroups !== null) {
            $groups = $preparedAllTimeGroups;
        } else {
            $rows = $range === 'all' ? $rangeRows : $repository->statisticsRowsForPeriod(null, null);
            $groups = $this->groupTitles($this->titleRowsWithoutExcludedLibraries($rows));
        }

        $series = $this->titleCards(
            array_filter($groups, static fn (array $g): bool => (bool) $g['isEpisode']),
            'all',
        );
        $movies = $this->titleCards(
            array_filter(
                $groups,
                static fn (array $g): bool => !$g['isEpisode'] && (string) $g['type'] === 'Movie'
            ),
            'all',
        );

        return [
            'plays' => [
                'series' => $this->rankedTitles($series, 'plays', 'users'),
                'movies' => $this->rankedTitles($movies, 'plays', 'users'),
            ],
            'time' => [
                'series' => $this->rankedTitles($series, 'watchedSeconds', 'users'),
                'movies' => $this->rankedTitles($movies, 'watchedSeconds', 'users'),
            ],
        ];
    }

    /**
     * Group history rows by series (episodes) or title (everything else),
     * accumulating plays, distinct viewers, and the most recent item id for
     * representative artwork.
     *
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, array<string, mixed>>
     */
    private function groupTitles(array $rows): array
    {
        $seriesLibraries = [];
        $episodeLibraries = [];
        foreach ($rows as $row) {
            $library = trim((string) ($row['library'] ?? ''));
            if ((string) ($row['item_type'] ?? '') !== 'Episode'
                || $library === '' || trim((string) ($row['library_resolved_at'] ?? '')) === '') {
                continue;
            }
            $series = (string) ($row['series_name'] ?? '');
            $id = ThemePlaybackExclusions::canonicalItemId(trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? '')));
            if ($series !== '') {
                $seriesLibraries[$series][$library] = $library;
            }
            if ($id !== '') {
                $episodeLibraries[$id][$library] = $library;
            }
        }

        /** @var array<string, array<string, mixed>> $groups */
        $groups = [];

        foreach ($rows as $row) {
            $type = (string) $row['item_type'];

            // Live TV viewings count toward watch time and user stats, but a
            // channel isn't a title, so keep it out of Trending and Most Watched.
            if ($type === 'TvChannel') {
                continue;
            }

            $series = (string) ($row['series_name'] ?? '');
            $name = trim((string) ($row['item_name'] ?? ''));
            $isEpisode = $type === 'Episode' && $series !== '';
            $title = $isEpisode ? $series : ($name !== '' ? $name : 'Unknown title');
            $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
            $library = trim((string) ($row['library'] ?? ''));
            $resolvedAt = trim((string) ($row['library_resolved_at'] ?? ''));
            $libraryConfirmed = $library !== '' && $resolvedAt !== '';
            if ($isEpisode && !$libraryConfirmed) {
                // Adopt a confirmed library only when it uniquely identifies one
                // library. Same-named shows in different libraries stay separate.
                $canonicalId = ThemePlaybackExclusions::canonicalItemId($itemId);
                $candidates = $episodeLibraries[$canonicalId] ?? $seriesLibraries[$series] ?? [];
                if (count($candidates) === 1) {
                    $library = array_values($candidates)[0];
                    $libraryConfirmed = true;
                }
            }
            if ($isEpisode) {
                $libraryKey = $libraryConfirmed ? $library . ':' : '';
                $key = 'series:' . $libraryKey . $series;
            } else {
                $identity = $itemId !== ''
                    ? ($type === 'Movie' ? ThemePlaybackExclusions::canonicalItemId($itemId) : $itemId)
                    : 'title:' . $title;
                $key = 'item:' . $type . ':' . $identity;
            }

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'title' => $title,
                    'missingTitle' => !$isEpisode && $name === '',
                    'isEpisode' => $isEpisode,
                    'type' => $type,
                    'plays' => 0,
                    'users' => [],
                    'watched' => 0,
                    'estimated' => false,
                    'latest' => '',
                    'itemId' => '',
                    'library' => '',
                    'libraryConfirmed' => false,
                ];
            } elseif (!$isEpisode && (bool) $groups[$key]['missingTitle'] && $name !== '') {
                $groups[$key]['title'] = $name;
                $groups[$key]['missingTitle'] = false;
            }

            $groups[$key]['plays']++;
            $groups[$key]['watched'] += $this->viewingSeconds($row);
            if (($row['watch_duration_sec'] ?? null) === null) {
                $groups[$key]['estimated'] = true;
            }

            $user = (string) ($row['user_name'] ?? '');
            if ($user !== '') {
                $groups[$key]['users'][$user] = true;
            }

            // Representative artwork = the most recently played item in the group.
            $startedAt = (string) $row['started_at'];
            if ($startedAt > (string) $groups[$key]['latest']) {
                $groups[$key]['latest'] = $startedAt;
                $groups[$key]['itemId'] = $itemId;
                $groups[$key]['type'] = $type;
                $groups[$key]['library'] = $library;
                $groups[$key]['libraryConfirmed'] = $libraryConfirmed;
            }
        }

        return $groups;
    }

    /**
     * Build unranked strip cards from title groups; callers sort to taste.
     *
     * @param array<string, array<string, mixed>> $groups
     * @return array<int, array<string, mixed>>
     */
    private function titleCards(
        array $groups,
        string $range,
        ?\DateTimeImmutable $periodStart = null,
        ?\DateTimeImmutable $periodEnd = null,
    ): array {
        $items = [];

        foreach ($groups as $group) {
            /** @var array<string, bool> $groupUsers */
            $groupUsers = $group['users'];
            $userCount = count($groupUsers);
            $plays = (int) $group['plays'];

            $item = [
                'title' => (string) $group['title'],
                'missingTitle' => (bool) $group['missingTitle'],
                'itemId' => (string) $group['itemId'],
                'plays' => $plays,
                'watchedSeconds' => (int) $group['watched'],
                'watchTimeEstimated' => (bool) $group['estimated'],
                'users' => $userCount,
                'multi' => $userCount > 1,
                'meta' => $plays . ($plays === 1 ? ' play' : ' plays')
                    . ' · ' . $userCount . ($userCount === 1 ? ' viewer' : ' viewers'),
                'poster' => $this->poster((string) $group['itemId'], (bool) $group['isEpisode']),
                '_library' => (string) $group['library'],
                '_libraryConfirmed' => (bool) $group['libraryConfirmed'],
            ];

            if ((bool) $group['isEpisode'] && (bool) $group['libraryConfirmed']) {
                $item['href'] = $this->historyUrl(
                    $range,
                    $periodStart,
                    $periodEnd,
                    mediaType: 'series',
                    mediaTitle: (string) $group['title'],
                    mediaLibrary: (string) $group['library'],
                );
            } elseif (!(bool) $group['isEpisode'] && trim((string) $group['itemId']) !== '') {
                $item['href'] = $this->historyUrl(
                    $range,
                    $periodStart,
                    $periodEnd,
                    mediaType: 'item',
                    mediaId: (string) $group['itemId'],
                    mediaItemType: (string) $group['type'],
                    mediaTitle: (string) $group['title'],
                );
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Remove excluded and deleted title rows before grouping, so a blocked
     * play cannot contribute counts or representative metadata to an included
     * title. Confirmed History metadata avoids Jellyfin calls. Older rows use
     * batched item metadata to resolve their library before grouping.
     *
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, \Dibi\Row>
     */
    private function titleRowsWithoutExcludedLibraries(array $rows): array
    {
        $excluded = $this->excludedLibraries();
        if ($excluded === []) {
            return $rows;
        }

        return $this->withoutExcludedLibraryRows(
            $rows,
            $excluded,
            fn (array $itemIds): array => ($this->source?->verifiedClient() ?? $this->client ?? new JellyfinClient())
                ->verifiedRead()->itemImportMeta($itemIds),
        );
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @param array<int, string> $excluded lowercased library names
     * @param callable(array<int, string>): array<string, array{runtime_sec: int, library: string}> $loadMeta
     * @return array<int, \Dibi\Row>
     */
    private function withoutExcludedLibraryRows(
        array $rows,
        array $excluded,
        callable $loadMeta,
    ): array {
        $unresolvedIds = [];
        foreach ($rows as $row) {
            if (trim((string) ($row['library'] ?? '')) === ''
                || trim((string) ($row['library_resolved_at'] ?? '')) === '') {
                $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
                if ($itemId !== '') {
                    $unresolvedIds[$this->normalizedItemId($itemId)] = $itemId;
                }
            }
        }

        $meta = [];
        $lookupFailed = false;
        if ($unresolvedIds !== []) {
            try {
                foreach ($loadMeta(array_values($unresolvedIds)) as $itemId => $itemMeta) {
                    $normalized = $this->normalizedItemId((string) $itemId);
                    if ($normalized !== '') {
                        $meta[$normalized] = $itemMeta;
                    }
                }
            } catch (\Throwable) {
                $lookupFailed = true;
            }
        }

        $kept = [];
        foreach ($rows as $row) {
            $library = trim((string) ($row['library'] ?? ''));
            $libraryConfirmed = $library !== '' && trim((string) ($row['library_resolved_at'] ?? '')) !== '';
            if ($libraryConfirmed) {
                if (!in_array(mb_strtolower($library), $excluded, true)) {
                    $kept[] = $row;
                }
                continue;
            }

            if ($lookupFailed) {
                $kept[] = $row;
                continue;
            }
            $itemId = $this->normalizedItemId((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
            if ($itemId === '') {
                $kept[] = $row;
                continue;
            }
            $itemMeta = $meta[$itemId] ?? null;
            if ($itemMeta !== null
                && !in_array(mb_strtolower(trim($itemMeta['library'])), $excluded, true)) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    private function normalizedItemId(string $itemId): string
    {
        return strtolower(str_replace('-', '', trim($itemId)));
    }

    /**
     * Remove internal library metadata before cards reach the page payload.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function visibleTitleCard(array $item): array
    {
        unset($item['_library'], $item['_libraryConfirmed']);

        return $item;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function rankedTitles(array $items, string $first, string $second): array
    {
        usort($items, static fn (array $a, array $b): int =>
            $b[$first] <=> $a[$first] ?: $b[$second] <=> $a[$second] ?: $b['plays'] <=> $a['plays']);

        return array_map($this->visibleTitleCard(...), array_slice($items, 0, 6));
    }

    /**
     * @return array<int, string>
     */
    private function excludedLibraries(): array
    {
        if ($this->source?->isSecondary() === true) {
            return array_map(mb_strtolower(...), $this->source->history()->secondaryExclusions()['ranking_libraries']);
        }

        // Settings-page value wins; a never-saved setting falls back to the
        // legacy TRENDING_EXCLUDE_LIBRARIES env var.
        $raw = AppSettings::get('trending_exclude_libraries')
            ?? (string) Config::get('TRENDING_EXCLUDE_LIBRARIES', '');

        return array_map(
            static fn (string $name): string => mb_strtolower($name, 'UTF-8'),
            ExclusionList::parse($raw),
        );
    }

    private function cacheContextFingerprint(): string
    {
        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();
        $context = [
            'timezone' => date_default_timezone_get(),
            'minimumViewingSeconds' => MinimumViewingTime::seconds(),
            'excludedLibraries' => $this->excludedLibraries(),
            'excludedUsers' => $repository->exclusions()->fingerprint(),
            'themeClassificationContext' => $repository->themePlaybackExclusions()->fingerprint(),
            'movieReplacements' => $repository->movieReplacements()->fingerprint(),
        ];
        if ($this->source !== null) {
            $context['connectionRevision'] = $this->source->connection->revision;
        }
        return hash('sha256', json_encode($context, JSON_THROW_ON_ERROR));
    }

    private function poster(string $itemId, bool $isEpisode): string
    {
        $gradient = 'linear-gradient(160deg,#241b3d,#0c0b13)';

        if ($itemId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $itemId)) {
            return $gradient;
        }

        $url = '/api/image.php?item=' . rawurlencode($itemId) . '&type=Primary&maxWidth=320&retained=1';
        if ($isEpisode) {
            $url .= '&kind=series';
        }

        return 'url("' . ($this->source?->path($url) ?? $url) . '"), ' . $gradient;
    }

    /**
     * @return array<int, \Dibi\Row>
     */
    private function previousRows(PlayHistoryRepository $repository, string $range, \DateTimeImmutable $now): array
    {
        $period = StatisticsPeriod::previous($range, $now);
        if ($period === null) {
            return [];
        }

        return $repository->statisticsRowsForPeriod($period['start'], $period['end']);
    }

    /** @param list<string> $codecs
     * @param list<string> $reasons
     */
    private function historyUrl(
        string $range,
        ?\DateTimeImmutable $start,
        ?\DateTimeImmutable $end,
        ?string $user = null,
        ?string $search = null,
        ?string $client = null,
        ?string $method = null,
        ?string $mediaType = null,
        ?string $mediaId = null,
        ?string $mediaItemType = null,
        ?string $mediaTitle = null,
        ?string $mediaLibrary = null,
        array $codecs = [],
        array $reasons = [],
    ): string {
        $query = [];
        if ($codecs !== []) {
            $query['codec'] = $codecs;
        }
        if ($reasons !== []) {
            $query['reason'] = $reasons;
        }

        if ($search !== null) {
            $query['search'] = $search;
        }

        if ($user !== null) {
            $query['user'] = $user;
        }

        if ($client !== null) {
            $query['client'] = $client;
        }

        if ($method !== null) {
            $query['method'] = $method;
        }

        if ($mediaType !== null) {
            $query['media_type'] = $mediaType;
        }

        if ($mediaId !== null) {
            $query['media_id'] = $mediaId;
        }

        if ($mediaItemType !== null) {
            $query['media_item_type'] = $mediaItemType;
        }

        if ($mediaTitle !== null) {
            $query['media_title'] = $mediaTitle;
        }

        if ($mediaLibrary !== null) {
            $query['media_library'] = $mediaLibrary;
        }

        if ($range === 'all') {
            $query['range'] = 'all';
        } elseif ($start !== null && $end !== null) {
            $query['range'] = 'custom';
            $query['start'] = $start->format('Y-m-d');
            $query['end'] = $end->format('Y-m-d');
        }

        $path = '/history?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $this->source?->path($path) ?? $path;
    }

    private function viewerProfileUrl(string $range, string $user, ?string $through = null): string
    {
        $query = [
            'user' => $user,
            'range' => $range,
        ];
        if ($through !== null && $range !== 'all') {
            $query['through'] = $through;
        }
        $path = '/statistics/user?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->source?->path($path) ?? $path;
    }

    /**
     * @param array<string, mixed> $clients
     * @return array<string, mixed>
     */
    private function clientHistoryLinks(
        array $clients,
        string $range,
        ?\DateTimeImmutable $start,
        ?\DateTimeImmutable $end,
    ): array {
        foreach (['breakdown', 'ranked', 'usage'] as $group) {
            foreach ($clients[$group] as $index => $item) {
                $clients[$group][$index]['href'] = $this->historyUrl(
                    $range,
                    $start,
                    $end,
                    client: (string) $item['name'],
                );
            }
        }

        foreach ($clients['transcode'] as $index => $item) {
            $client = (string) $item['name'];
            $clients['transcode'][$index]['href'] = $this->historyUrl(
                $range,
                $start,
                $end,
                client: $client,
            );
            $clients['transcode'][$index]['directHref'] = $this->historyUrl(
                $range,
                $start,
                $end,
                client: $client,
                method: 'direct',
            );
            $clients['transcode'][$index]['transcodeHref'] = $this->historyUrl(
                $range,
                $start,
                $end,
                client: $client,
                method: 'transcode',
            );
        }

        return $clients;
    }

    /**
     * @return array<int, array{key: string, label: string, href: string, active: bool}>
     */
    private function ranges(string $active): array
    {
        $ranges = [];
        foreach (self::RANGES as $key => $range) {
            $path = '/statistics?range=' . $key;
            $ranges[] = [
                'key' => $key,
                'label' => (string) $range['label'],
                'href' => $this->source?->path($path) ?? $path,
                'active' => $key === $active,
            ];
        }

        return $ranges;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, mixed>>
     */
    private function users(array $rows): array
    {
        $users = [];

        foreach ($rows as $row) {
            $name = (string) ($row['user_name'] ?? '');
            $key = $name !== '' ? 'named:' . $name : 'anonymous:';
            $users[$key] ??= [
                'user' => $name !== '' ? $name : 'Unknown user',
                'user_id' => trim((string) ($row['user_id'] ?? '')),
                'sec' => 0,
                'plays' => 0,
                'filterable' => $name !== '',
            ];
            $users[$key]['filterable'] = (bool) $users[$key]['filterable'] && $name !== '';
            if ($users[$key]['user_id'] === '') {
                $users[$key]['user_id'] = trim((string) ($row['user_id'] ?? ''));
            }
            $users[$key]['sec'] += $this->viewingSeconds($row);
            $users[$key]['plays']++;
        }

        uasort($users, static fn (array $a, array $b): int => $b['sec'] <=> $a['sec']);
        $max = $this->maxInt(array_map(static fn (array $user): int => (int) $user['sec'], $users));
        $sharePercentages = $this->wholePercentages(array_map(
            static fn (array $user): int => (int) $user['sec'],
            $users,
        ));
        $index = 0;

        $result = [];
        foreach ($users as $groupKey => $user) {
            $color = self::COLORS[$index % count(self::COLORS)];
            $index++;
            $seconds = (int) $user['sec'];
            $avgMinutes = (int) round(($seconds / max(1, (int) $user['plays'])) / 60);
            $avatarBg = 'linear-gradient(135deg,' . $color . ',#3b9eff)';

            $result[] = [
                'user' => $user['user'],
                'initials' => $this->initials((string) $user['user']),
                'avatarBg' => $avatarBg,
                'avatarUrl' => $this->avatars()->url((string) $user['user_id']) ?? '',
                'color' => $color,
                'watch' => $this->duration($seconds),
                'watchSeconds' => $seconds,
                'plays' => $this->comma((int) $user['plays']),
                'playsRaw' => (int) $user['plays'],
                'avg' => $this->duration($avgMinutes * 60),
                'avgSeconds' => $avgMinutes * 60,
                'missingUser' => !$user['filterable'],
                'w' => (int) round(($seconds / $max) * 100) . '%',
                'share' => ($sharePercentages[$groupKey] ?? 0) . '%',
                'filterable' => (bool) $user['filterable'],
            ];
        }

        return $result;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, mixed>
     */
    private function clients(array $rows): array
    {
        $clients = [];

        foreach ($rows as $row) {
            $name = (string) ($row['client'] ?? '');
            $key = $name !== '' ? $name : 'Unknown client';
            $clients[$key] ??= ['name' => $key, 'sessions' => 0, 'transcodes' => 0, 'sec' => 0, 'missingName' => true];
            $clients[$key]['missingName'] = $clients[$key]['missingName'] && $name === '';
            $clients[$key]['sessions']++;
            $clients[$key]['sec'] += $this->viewingSeconds($row);
            if ((string) $row['play_method'] === 'Transcode') {
                $clients[$key]['transcodes']++;
            }
        }

        uasort($clients, static fn (array $a, array $b): int => $b['sessions'] <=> $a['sessions']);
        $maxSessions = $this->maxInt(array_map(static fn (array $client): int => (int) $client['sessions'], $clients));
        $maxSeconds = $this->maxInt(array_map(static fn (array $client): int => (int) $client['sec'], $clients));
        $sessionPercentages = $this->wholePercentages(array_map(
            static fn (array $client): int => (int) $client['sessions'],
            $clients,
        ));

        $breakdown = [];
        $ranked = [];
        $transcode = [];
        $usage = [];
        $conicSegments = [];
        $index = 0;

        foreach ($clients as $clientKey => $client) {
            $color = self::COLORS[$index % count(self::COLORS)];
            $sessions = (int) $client['sessions'];
            $transcodePct = self::standalonePercentage((int) $client['transcodes'], $sessions);
            $sharePct = $sessionPercentages[$clientKey] ?? 0;
            $conicSegments[] = ['pct' => $sharePct, 'color' => $color];

            $identity = ['name' => $client['name'], 'missingName' => $client['missingName'], 'color' => $color];
            $breakdown[] = $identity + ['pct' => $sharePct . '%', 'sessions' => $this->comma($sessions), 'sessionsRaw' => $sessions];
            $ranked[] = [
                'rank' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'sessions' => $this->comma($sessions),
                'sessionsRaw' => $sessions,
                'w' => (int) round(($sessions / $maxSessions) * 100) . '%',
            ] + $identity;
            $transcode[] = [
                'transcodeVal' => $transcodePct . '% transcoded',
                'transcodePercent' => $transcodePct,
                'directPct' => (100 - $transcodePct) . '%',
                'transcodePctStr' => $transcodePct . '%',
            ] + $identity;
            $usage[] = [
                'watch' => $this->duration((int) $client['sec']),
                'watchSeconds' => (int) $client['sec'],
                'w' => (int) round(((int) $client['sec'] / $maxSeconds) * 100) . '%',
            ] + $identity;
            $index++;
        }

        return [
            'conic' => $conicSegments === [] ? 'conic-gradient(rgba(255,255,255,.08) 0% 100%)' : $this->conic($conicSegments),
            'breakdown' => $breakdown,
            'ranked' => $ranked,
            'transcode' => $transcode,
            'usage' => $usage,
        ];
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, mixed>
     */
    private function directness(array $rows): array
    {
        $direct = 0;
        $stream = 0;
        $transcode = 0;

        foreach ($rows as $row) {
            $method = (string) $row['play_method'];
            if ($method === 'Transcode') {
                $transcode++;
            } elseif ($method === 'DirectStream') {
                $stream++;
            } else {
                $direct++;
            }
        }

        $sessionCount = $direct + $stream + $transcode;
        $percentages = $this->wholePercentages([
            'direct' => $direct,
            'stream' => $stream,
            'transcode' => $transcode,
        ]);
        $directPct = $percentages['direct'];
        $streamPct = $percentages['stream'];
        $transcodePct = $percentages['transcode'];

        return [
            'direct_pct' => $directPct,
            'transcode_count' => $transcode,
            'transcode_pct' => $transcodePct,
            'conic' => $sessionCount > 0
                ? $this->conic([
                    ['pct' => $directPct, 'color' => '#34d8a6'],
                    ['pct' => $streamPct, 'color' => '#3b9eff'],
                    ['pct' => $transcodePct, 'color' => '#f7b955'],
                ])
                : 'conic-gradient(rgba(255,255,255,.08) 0% 100%)',
            'legend' => [
                ['label' => 'Direct Play', 'method' => 'direct-play', 'color' => '#34d8a6', 'pct' => $directPct . '%'],
                ['label' => 'Direct Stream', 'method' => 'direct-stream', 'color' => '#3b9eff', 'pct' => $streamPct . '%'],
                ['label' => 'Transcode', 'method' => 'transcode', 'color' => '#f7b955', 'pct' => $transcodePct . '%'],
            ],
        ];
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, int>
     */
    private function counts(array $rows, string $column): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $value = trim((string) ($row[$column] ?? ''));
            if ($value === '') {
                continue;
            }
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        arsort($counts);

        return $counts;
    }

    /** @param array<int, \Dibi\Row> $rows
     * @return array<string, list<string>>
     */
    private function codecMembers(array $rows): array
    {
        $members = [];
        foreach ($rows as $row) {
            $raw = (string) ($row['source_video_codec'] ?? '');
            $name = trim($raw);
            if ($name !== '') {
                $members[$name][] = $raw;
            }
        }

        return array_map(static fn (array $values): array => array_values(array_unique($values)), $members);
    }

    private function codecCoverage(int $covered, int $total): string
    {
        if ($total <= 0) {
            return 'no session data';
        }

        return $covered . ' of ' . $total . ' ' . ($total === 1 ? 'session' : 'sessions') . ' with codec data';
    }

    private function reasonCoverage(int $covered, int $total): string
    {
        if ($total <= 0) {
            return 'no transcodes';
        }

        return $covered . ' of ' . $total . ' ' . ($total === 1 ? 'transcode' : 'transcodes') . ' with reason data';
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, list<string>> $members
     * @return array<int, array{name: string, color: string, pct: string, w: string, count: int, members: list<string>, grouped: bool}>
     */
    private function bars(array $counts, string $otherLabel = 'Other', array $members = []): array
    {
        $total = array_sum($counts);
        if ($total <= 0) {
            return [];
        }
        foreach ($counts as $name => $count) {
            $members[$name] ??= [(string) $name];
        }

        $grouped = count($counts) > 7;
        if ($grouped) {
            $visible = array_slice($counts, 0, 6, true);
            $other = array_sum(array_slice($counts, 6, null, true));
            $otherMembers = isset($visible[$otherLabel]) ? $members[$otherLabel] : [];
            foreach (array_keys(array_slice($counts, 6, null, true)) as $name) {
                $otherMembers = array_merge($otherMembers, $members[$name]);
            }
            $members[$otherLabel] = array_values(array_unique($otherMembers));
            $visible[$otherLabel] = ($visible[$otherLabel] ?? 0) + $other;
            $counts = $visible;
        }

        $percentages = $this->wholePercentages($counts);
        $max = max($counts);
        $bars = [];
        $index = 0;

        foreach ($counts as $name => $count) {
            $bars[] = [
                'name' => (string) $name,
                'grouped' => $grouped && $name === $otherLabel,
                'color' => self::COLORS[$index % count(self::COLORS)],
                'pct' => ($percentages[$name] ?? 0) . '%',
                'w' => (int) round(($count / $max) * 100) . '%',
                'count' => $count,
                'members' => $members[$name],
            ];
            $index++;
        }

        return $bars;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, int|string>>
     */
    private function trend(array $rows, string $range, \DateTimeImmutable $now): array
    {
        if ($range === 'year') {
            return $this->monthTrend($rows, $now);
        }

        if ($range === 'all') {
            return $this->yearTrend($rows);
        }

        return $this->dayTrend($rows, $range === 'week' ? 7 : 30, $now);
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, int|string>>
     */
    private function dayTrend(array $rows, int $days, \DateTimeImmutable $now): array
    {
        $buckets = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $now->setTime(0, 0)->modify('-' . $i . ' days');
            $buckets[$day->format('Y-m-d')] = [
                'label' => $days === 7 ? $day->format('D') : $day->format('M j'),
                'periodLabel' => $day->format('M j, Y'),
                'start' => $day->format('Y-m-d'),
                'end' => $day->modify('+1 day')->format('Y-m-d'),
                'sec' => 0,
            ];
        }

        foreach ($rows as $row) {
            $key = (new \DateTimeImmutable((string) $row['started_at']))->format('Y-m-d');
            if (isset($buckets[$key])) {
                $buckets[$key]['sec'] += $this->viewingSeconds($row);
            }
        }

        return $this->trendBars($buckets);
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, int|string>>
     */
    private function monthTrend(array $rows, \DateTimeImmutable $now): array
    {
        $buckets = [];
        $monthAnchor = $now->setTime(0, 0)->modify('first day of this month');
        for ($i = 11; $i >= 0; $i--) {
            $month = $monthAnchor->modify('-' . $i . ' months');
            $end = min($month->modify('+1 month'), $now->setTime(0, 0)->modify('+1 day'));
            $buckets[$month->format('Y-m')] = [
                'label' => $month->format('M'),
                'periodLabel' => $month->format('F Y'),
                'start' => $month->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'sec' => 0,
            ];
        }

        foreach ($rows as $row) {
            $key = (new \DateTimeImmutable((string) $row['started_at']))->format('Y-m');
            if (isset($buckets[$key])) {
                $buckets[$key]['sec'] += $this->viewingSeconds($row);
            }
        }

        return $this->trendBars($buckets);
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, int|string>>
     */
    private function yearTrend(array $rows): array
    {
        $buckets = [];

        foreach ($rows as $row) {
            $year = (new \DateTimeImmutable((string) $row['started_at']))->format('Y');
            $buckets[$year] ??= [
                'label' => $year,
                'periodLabel' => $year,
                'start' => $year . '-01-01',
                'end' => (new \DateTimeImmutable($year . '-01-01'))->modify('+1 year')->format('Y-m-d'),
                'sec' => 0,
            ];
            $buckets[$year]['sec'] += $this->viewingSeconds($row);
        }

        ksort($buckets);

        return $this->trendBars($buckets);
    }

    /**
     * @param array<int|string, array{label: string, periodLabel: string, start: string, end: string, sec: int}> $buckets
     * @return array<int, array<string, int|string>>
     */
    private function trendBars(array $buckets): array
    {
        $max = $this->maxInt(array_map(static fn (array $bucket): int => $bucket['sec'], $buckets));

        return array_values(array_map(fn (array $bucket): array => [
            'label' => $bucket['label'],
            'date' => $bucket['start'],
            'seconds' => $bucket['sec'],
            'h' => $bucket['sec'] > 0
                ? max(4, (int) round(($bucket['sec'] / $max) * 100)) . '%'
                : '0%',
            'value' => $this->duration($bucket['sec']),
            'periodLabel' => $bucket['periodLabel'],
            'href' => $this->historyUrl('custom', new \DateTimeImmutable($bucket['start']), new \DateTimeImmutable($bucket['end'])),
        ], $buckets));
    }

    /**
     * Build a 7x24 (ISO Monday..Sunday x 00..23) play-start activity grid.
     * Stored language-independently for shared caching and formatted at render time.
     *
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, mixed>
     */
    private function activityHeatmap(array $rows): array
    {
        $counts = [];
        for ($day = 1; $day <= 7; $day++) {
            $counts[$day] = array_fill(0, 24, 0);
        }

        $total = 0;
        foreach ($rows as $row) {
            $startedRaw = trim((string) ($row['started_at'] ?? ''));
            if ($startedRaw === '') {
                continue;
            }
            try {
                $startedAt = new \DateTimeImmutable($startedRaw);
            } catch (\Throwable) {
                continue;
            }
            $dayIso = (int) $startedAt->format('N');
            $hour = (int) $startedAt->format('G');
            $counts[$dayIso][$hour]++;
            $total++;
        }

        $maxCount = 0;
        $peakDayIso = null;
        $peakHour = null;
        for ($day = 1; $day <= 7; $day++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $value = $counts[$day][$hour];
                if ($value > $maxCount) {
                    $maxCount = $value;
                    $peakDayIso = $day;
                    $peakHour = $hour;
                }
            }
        }

        $gridRows = [];
        for ($day = 1; $day <= 7; $day++) {
            $cells = [];
            for ($hour = 0; $hour < 24; $hour++) {
                $value = $counts[$day][$hour];
                $level = $value === 0 || $maxCount === 0
                    ? 0
                    : min(4, max(1, (int) ceil(($value / $maxCount) * 4)));
                $cells[] = [
                    'hour' => $hour,
                    'count' => $value,
                    'level' => $level,
                ];
            }
            $gridRows[] = [
                'dayIso' => $day,
                'cells' => $cells,
            ];
        }

        return [
            'hasData' => $total > 0,
            'maxCount' => $maxCount,
            'peakDayIso' => $peakDayIso,
            'peakHour' => $peakHour,
            'peakCount' => $maxCount,
            'rows' => $gridRows,
        ];
    }

    /**
     * Exact half-open [start, end) sweep-line concurrency calculation over plays
     * with recorded end times. Legacy/imported rows without ended_at are excluded
     * rather than guessed, and coverage counts are exposed transparently.
     *
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, mixed>
     */
    private function peakConcurrent(array $rows): array
    {
        $events = [];
        $covered = 0;
        $excluded = 0;
        $maxSessionSeconds = 86400;

        foreach ($rows as $row) {
            $rowData = $row->toArray();
            $startedRaw = trim((string) ($rowData['started_at'] ?? ''));
            $endedRaw = trim((string) ($rowData['ended_at'] ?? ''));
            if ($startedRaw === '' || $endedRaw === '') {
                $excluded++;
                continue;
            }
            try {
                $startedAt = new \DateTimeImmutable($startedRaw);
                $endedAt = new \DateTimeImmutable($endedRaw);
            } catch (\Throwable) {
                $excluded++;
                continue;
            }

            $startEpoch = $startedAt->getTimestamp();
            $endEpoch = $endedAt->getTimestamp();
            if ($endEpoch <= $startEpoch) {
                $excluded++;
                continue;
            }
            if (($endEpoch - $startEpoch) > $maxSessionSeconds) {
                $endEpoch = $startEpoch + $maxSessionSeconds;
            }

            $covered++;
            $isTranscode = (string) ($rowData['play_method'] ?? '') === 'Transcode';
            $events[] = ['ts' => $startEpoch, 'delta' => 1, 'transcode' => $isTranscode ? 1 : 0];
            $events[] = ['ts' => $endEpoch, 'delta' => -1, 'transcode' => $isTranscode ? -1 : 0];
        }

        usort($events, static function (array $a, array $b): int {
            if ($a['ts'] !== $b['ts']) {
                return $a['ts'] <=> $b['ts'];
            }
            // Process ends (-1) before starts (+1) at the same timestamp so back-to-back
            // plays are never counted as overlapping.
            return $a['delta'] <=> $b['delta'];
        });

        $activeStreams = 0;
        $activeTranscodes = 0;
        $peakStreams = 0;
        $peakTranscodes = 0;
        $peakAtEpoch = null;

        foreach ($events as $event) {
            $activeStreams += $event['delta'];
            $activeTranscodes += $event['transcode'];
            if ($activeStreams > $peakStreams || ($activeStreams === $peakStreams && $peakStreams > 0 && $event['delta'] > 0)) {
                $peakStreams = $activeStreams;
                $peakAtEpoch = $event['ts'];
            }
            if ($activeTranscodes > $peakTranscodes) {
                $peakTranscodes = $activeTranscodes;
            }
        }

        $peakDate = null;
        $peakHref = '';
        if ($peakAtEpoch !== null) {
            $peakDay = (new \DateTimeImmutable('@' . $peakAtEpoch))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            $peakDate = $peakDay->format('Y-m-d');
            $dayStart = $peakDay->setTime(0, 0);
            $peakHref = $this->historyUrl('custom', $dayStart, $dayStart->modify('+1 day'));
        }

        return [
            'peakStreams' => $peakStreams,
            'peakTranscodes' => $peakTranscodes,
            'peakAtEpoch' => $peakAtEpoch,
            'peakDate' => $peakDate,
            'peakHref' => $peakHref,
            'coveredPlays' => $covered,
            'excludedPlays' => $excluded,
            'totalPlays' => count($rows),
        ];
    }

    private function trendUnit(string $range): string
    {
        return match ($range) {
            'month' => 'by day - last 30 days',
            'year' => 'by month - last 12 months',
            'all' => 'by year - all time',
            default => 'by day - last 7 days',
        };
    }

    /**
     * @param array<int|string, int> $values
     */
    private function maxInt(array $values): int
    {
        return max([1, ...array_values($values)]);
    }

    /**
     * Allocate rounded whole percentages without letting the displayed total
     * drift below or above 100.
     *
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function wholePercentages(array $counts): array
    {
        $total = array_sum($counts);
        if ($total <= 0) {
            return array_fill_keys(array_keys($counts), 0);
        }

        $percentages = [];
        $fractions = [];
        foreach ($counts as $key => $count) {
            $exact = (max(0, $count) / $total) * 100;
            $percentages[$key] = (int) floor($exact);
            $fractions[$key] = $exact - $percentages[$key];
        }

        arsort($fractions);
        $remaining = 100 - array_sum($percentages);
        foreach (array_keys($fractions) as $key) {
            if ($remaining <= 0) {
                break;
            }
            $percentages[$key]++;
            $remaining--;
        }

        return $percentages;
    }

    /**
     * @param array<int, array{pct: int|float, color: string}> $segments
     */
    private function conic(array $segments): string
    {
        $start = 0.0;
        $parts = [];

        foreach ($segments as $segment) {
            $end = $start + (float) $segment['pct'];
            $parts[] = $segment['color'] . ' ' . number_format($start, 2, '.', '') . '% ' . number_format($end, 2, '.', '') . '%';
            $start = $end;
        }

        return 'conic-gradient(' . implode(', ', $parts) . ')';
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     */
    private function sumViewingSeconds(array $rows): int
    {
        $sum = 0;
        foreach ($rows as $row) {
            $sum += $this->viewingSeconds($row);
        }

        return $sum;
    }

    private function viewingSeconds(\Dibi\Row $row): int
    {
        $data = $row->toArray();

        return max(0, (int) ($data['watch_duration_sec'] ?? $data['watched_sec'] ?? 0));
    }

    /** @param array<int, \Dibi\Row> $rows */
    private function hasEstimatedViewingTime(array $rows): bool
    {
        foreach ($rows as $row) {
            if (($row->toArray()['watch_duration_sec'] ?? null) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{text: string, color: string, key: string, change?: int}
     */
    private function delta(int $current, int $previous, string $range, string $label): array
    {
        if ($range === 'all') {
            return ['text' => $label === 'plays' ? 'lifetime sessions' : 'lifetime total', 'key' => $label === 'plays' ? 'lifetime_sessions' : 'lifetime_total', 'color' => 'rgba(255,255,255,0.42)'];
        }

        if ($current <= 0 && $previous <= 0) {
            return ['text' => 'no activity this period', 'key' => 'no_activity_period', 'color' => 'rgba(255,255,255,0.42)'];
        }

        if ($previous <= 0) {
            return ['text' => 'new this period', 'key' => 'new_period', 'color' => '#46e0b0'];
        }

        $pct = (int) round((($current - $previous) / $previous) * 100);
        $prefix = $pct >= 0 ? '+' : '';
        $period = self::RANGES[$range]['label'];

        return ['text' => $prefix . $pct . '% vs previous ' . strtolower((string) $period), 'key' => 'versus_previous', 'change' => $pct, 'color' => $pct >= 0 ? '#46e0b0' : '#f7b955'];
    }

    /**
     * @return array{text: string, color: string, key: string, change?: int}
     */
    private function rateDelta(int $current, ?int $previous, string $range): array
    {
        if ($range === 'all') {
            return ['text' => 'lifetime mix', 'key' => 'lifetime_mix', 'color' => 'rgba(255,255,255,0.42)'];
        }

        if ($previous === null) {
            return ['text' => 'no previous data', 'key' => 'no_previous', 'color' => 'rgba(255,255,255,0.42)'];
        }

        $diff = $current - $previous;
        if ($diff === 0) {
            return ['text' => 'unchanged', 'key' => 'unchanged', 'color' => 'rgba(255,255,255,0.42)'];
        }

        return ['text' => ($diff > 0 ? '+' : '') . $diff . ' pts vs previous', 'key' => 'points_previous', 'change' => $diff, 'color' => $diff <= 0 ? '#46e0b0' : '#f7b955'];
    }

    /**
     * @param array{text: string, color: string, key?: string, change?: int} $delta
     * @return array<string, mixed>
     */
    private function kpi(string $label, string $color, string $value, array $delta, ?string $href = null): array
    {
        $kpi = [
            'label' => $label,
            'color' => $color,
            'value' => $value,
            'delta' => $delta['text'],
            'deltaColor' => $delta['color'],
            'deltaKey' => $delta['key'] ?? 'unique_viewers_count',
            'deltaChange' => $delta['change'] ?? null,
            'isTranscodeRate' => $label === 'Transcode Rate',
        ];

        if ($href !== null) {
            $kpi['href'] = $href;
        }

        return $kpi;
    }

    public static function formatDuration(int $seconds): string
    {
        $minutes = (int) floor($seconds / 60);
        if ($minutes <= 0) {
            return $seconds > 0 ? '<1m' : '0m';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $hours > 0
            ? number_format($hours) . 'h ' . $remainingMinutes . 'm'
            : $remainingMinutes . 'm';
    }

    public static function standalonePercentage(int $part, int $total): int
    {
        return $total > 0 ? (int) round((max(0, $part) / $total) * 100) : 0;
    }

    private function duration(int $seconds): string
    {
        return self::formatDuration($seconds);
    }

    private function comma(int $value): string
    {
        return number_format($value);
    }

    private function avatars(): JellyfinUserAvatars
    {
        return $this->avatars ??= new JellyfinUserAvatars($this->source);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = '';

        foreach ($parts as $part) {
            if ($part !== '') {
                $letters .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }

        return mb_substr($letters !== '' ? $letters : 'U', 0, 2);
    }
}
