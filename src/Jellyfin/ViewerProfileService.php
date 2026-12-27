<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;
use Mk\Framework\ExclusionList;

final class ViewerProfileService
{
    private const RANGES = [
        'week' => ['label' => '7 days', 'sub' => 'Last 7 days'],
        'month' => ['label' => '30 days', 'sub' => 'Last 30 days'],
        'year' => ['label' => '12 months', 'sub' => 'Last 12 months'],
        'all' => ['label' => 'All time', 'sub' => 'All recorded history'],
    ];

    private const COLORS = ['#7c5cff', '#34d8a6', '#3b9eff', '#f7b955', '#ff6b9d', '#f0913a', '#6f7bff', '#c44fff'];

    private ?JellyfinUserAvatars $avatars = null;

    public function __construct(
        private ?PlayHistoryRepository $repository = null,
        private ?JellyfinClient $client = null,
        private readonly ?JellyfinReadContext $source = null,
    ) {
    }

    /**
     * Build a language-independent viewer profile payload for the selected
     * viewer, range, and optional historical anchor date.
     *
     * @return array<string, mixed>
     */
    public function data(
        ?string $requestedUser,
        string $range,
        ?\DateTimeImmutable $now = null,
        bool $past = false,
        ?\DateTimeImmutable $through = null,
    ): array {
        $range = StatisticsPeriod::normalizeRange($range);
        $now ??= new \DateTimeImmutable('now');
        $anchor = ($past && $through !== null) ? $through : $now;
        $throughParam = ($past && $range !== 'all') ? $anchor->format('Y-m-d') : null;

        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();
        $viewerOptions = $this->viewerOptions($repository);

        $periodStart = StatisticsPeriod::currentStart($range, $anchor);
        $periodEnd = $periodStart === null ? null : $anchor->setTime(0, 0)->modify('+1 day');
        $serverRows = $repository->statisticsRowsForPeriod($periodStart, $periodEnd, includeConversion: true, includeDevice: true);

        $viewerName = $this->resolveViewer($requestedUser, $viewerOptions, $serverRows);
        $viewerRows = $viewerName === ''
            ? []
            : array_values(array_filter(
                $serverRows,
                static fn (\Dibi\Row $row): bool => (string) ($row['user_name'] ?? '') === $viewerName,
            ));

        $previousRows = [];
        $previousPeriod = $viewerName === '' ? null : StatisticsPeriod::previous($range, $anchor);
        if ($previousPeriod !== null) {
            $allPrevious = $repository->statisticsRowsForPeriod($previousPeriod['start'], $previousPeriod['end']);
            $previousRows = array_values(array_filter(
                $allPrevious,
                static fn (\Dibi\Row $row): bool => (string) ($row['user_name'] ?? '') === $viewerName,
            ));
        }

        $serverWatchSeconds = $this->sumViewingSeconds($serverRows);
        $watchSeconds = $this->sumViewingSeconds($viewerRows);
        $previousWatchSeconds = $this->sumViewingSeconds($previousRows);
        $watchTimeEstimated = $this->hasEstimatedViewingTime($viewerRows);
        $plays = count($viewerRows);
        $previousPlays = count($previousRows);
        $avgSeconds = $plays > 0 ? (int) round(($watchSeconds / $plays) / 60) * 60 : 0;
        $activeDays = $this->activeDays($viewerRows);

        $directness = $this->directness($viewerRows);
        $previousDirectness = $this->directness($previousRows);
        $transcodeRate = PlaybackStatisticsService::standalonePercentage($directness['transcode_count'], $plays);
        $previousTranscodeRate = $previousPlays > 0
            ? PlaybackStatisticsService::standalonePercentage($previousDirectness['transcode_count'], $previousPlays)
            : null;

        foreach ($directness['legend'] as $index => $item) {
            $directness['legend'][$index]['href'] = $this->historyUrl(
                $range,
                $periodStart,
                $periodEnd,
                user: $viewerName,
                method: (string) $item['method'],
            );
        }

        $breakdown = TranscodeBreakdown::summarize($viewerRows);
        $reasonSessions = $breakdown['covered'];
        $reasons = $this->bars($breakdown['counts'], 'Other reasons', $breakdown['members']);
        foreach ($reasons as &$reason) {
            $reason['href'] = $this->historyUrl(
                $range,
                $periodStart,
                $periodEnd,
                user: $viewerName,
                method: 'transcode',
                reasons: $reason['members'],
            );
        }
        unset($reason);

        $clients = $this->clients($viewerRows, $range, $periodStart, $periodEnd, $viewerName);
        $devices = $this->devices($viewerRows, $range, $periodStart, $periodEnd, $viewerName);
        $topTitles = $this->topTitles($viewerRows, $range, $periodStart, $periodEnd, $viewerName);

        $lifetime = $viewerName !== ''
            ? $repository->viewerLifetimeSummary($viewerName)
            : ['first_started_at' => null, 'last_started_at' => null, 'plays' => 0, 'watch_seconds' => 0];

        $userId = $this->resolveUserId($viewerRows);
        $shareOfServerRaw = $serverWatchSeconds > 0
            ? PlaybackStatisticsService::standalonePercentage($watchSeconds, $serverWatchSeconds)
            : 0;
        $viewerIndex = array_search($viewerName, $viewerOptions, true);
        $color = self::COLORS[(is_int($viewerIndex) ? $viewerIndex : 0) % count(self::COLORS)];

        $historyHref = $viewerName === ''
            ? ($this->source?->path('/history') ?? '/history')
            : $this->historyUrl($range, $periodStart, $periodEnd, user: $viewerName);
        $recapHref = $viewerName === ''
            ? ($this->source?->path('/statistics/recap') ?? '/statistics/recap')
            : $this->scopedPath('/statistics/recap', ['viewer' => $viewerName]);
        $yearHref = $viewerName === ''
            ? ($this->source?->path('/statistics/year') ?? '/statistics/year')
            : $this->scopedPath('/statistics/year', ['viewer' => $viewerName]);

        return [
            'hasViewers' => $viewerOptions !== [],
            'viewerOptions' => $viewerOptions,
            'viewer' => [
                'name' => $viewerName,
                'initials' => $this->initials($viewerName),
                'avatarBg' => 'linear-gradient(135deg,' . $color . ',#3b9eff)',
                'avatarUrl' => $userId !== '' ? ($this->avatars()->url($userId) ?? '') : '',
                'color' => $color,
                'firstSeenDate' => $this->extractDate($lifetime['first_started_at']),
                'lastSeenDate' => $this->extractDate($lifetime['last_started_at']),
                'lifetimePlaysRaw' => $lifetime['plays'],
                'lifetimeWatchSeconds' => $lifetime['watch_seconds'],
                'shareOfServerRaw' => $shareOfServerRaw,
            ],
            'range' => $range,
            'periodStart' => $periodStart?->format('Y-m-d'),
            'periodLastDay' => $anchor->format('Y-m-d'),
            'rangeLabel' => self::RANGES[$range]['label'],
            'ranges' => $this->ranges($range, $viewerName, $throughParam),
            'subLabel' => ($periodStart === null
                ? self::RANGES[$range]['sub']
                : $periodStart->format('j M Y') . ' to ' . $anchor->format('j M Y')) . ' - all libraries',
            'isEmpty' => $plays === 0,
            'watchSeconds' => $watchSeconds,
            'playsRaw' => $plays,
            'avgSeconds' => $avgSeconds,
            'activeDaysRaw' => $activeDays,
            'transcodeRateRaw' => $transcodeRate,
            'transcodeCount' => $directness['transcode_count'],
            'reasonCovered' => $reasonSessions,
            'watchTimeEstimated' => $watchTimeEstimated,
            'totalWatch' => PlaybackStatisticsService::formatDuration($watchSeconds),
            'totalWatchHref' => $historyHref,
            'historyHref' => $historyHref,
            'recapHref' => $recapHref,
            'yearHref' => $yearHref,
            'kpis' => [
                $this->kpi(
                    'watch_time',
                    $watchTimeEstimated ? 'Estimated Watch Time' : 'Total Watch Time',
                    '#7c5cff',
                    PlaybackStatisticsService::formatDuration($watchSeconds),
                    $this->delta($watchSeconds, $previousWatchSeconds, $range, 'watch time'),
                    $historyHref,
                ),
                $this->kpi(
                    'total_plays',
                    'Total Plays',
                    '#3b9eff',
                    number_format($plays),
                    $this->delta($plays, $previousPlays, $range, 'plays'),
                    $historyHref,
                ),
                $this->kpi(
                    'average_play',
                    'Average Play',
                    '#34d8a6',
                    PlaybackStatisticsService::formatDuration($avgSeconds),
                    ['text' => $activeDays . ($activeDays === 1 ? ' active day' : ' active days'), 'key' => 'active_days_count', 'color' => 'rgba(255,255,255,0.42)'],
                ),
                $this->kpi(
                    'transcode_rate',
                    'Transcode Rate',
                    '#f7b955',
                    $transcodeRate . '%',
                    $this->rateDelta($transcodeRate, $previousTranscodeRate, $range),
                    $this->historyUrl($range, $periodStart, $periodEnd, user: $viewerName, method: 'transcode'),
                    isTranscodeRate: true,
                ),
            ],
            'trend' => $this->trend($viewerRows, $range, $anchor, $viewerName),
            'trendUnit' => $this->trendUnit($range),
            'activityHeatmap' => $this->activityHeatmap($viewerRows),
            'topTitles' => $topTitles,
            'hasTopTitles' => $topTitles['series'] !== [] || $topTitles['movies'] !== [],
            'directnessConic' => $directness['conic'],
            'directVal' => $directness['direct_pct'] . '%',
            'directnessLegend' => $directness['legend'],
            'reasons' => $reasons,
            'hasReasonData' => $reasons !== [],
            'reasonCoverage' => $this->reasonCoverage($reasonSessions, $directness['transcode_count']),
            'clients' => $clients,
            'devices' => $devices,
        ];
    }

    /**
     * @return list<string>
     */
    private function viewerOptions(PlayHistoryRepository $repository): array
    {
        $names = [];
        foreach ($repository->users() as $name) {
            $trimmed = (string) $name;
            if ($trimmed !== '') {
                $names[$trimmed] = $trimmed;
            }
        }
        $list = array_values($names);
        usort($list, static fn (string $a, string $b): int => strnatcasecmp($a, $b));

        return $list;
    }

    /**
     * @param list<string> $viewerOptions
     * @param array<int, \Dibi\Row> $serverRows
     */
    private function resolveViewer(?string $requestedUser, array $viewerOptions, array $serverRows): string
    {
        if ($viewerOptions === []) {
            return '';
        }
        if ($requestedUser !== null && $requestedUser !== '' && in_array($requestedUser, $viewerOptions, true)) {
            return $requestedUser;
        }

        $watchByUser = [];
        foreach ($serverRows as $row) {
            $name = (string) ($row['user_name'] ?? '');
            if ($name === '' || !in_array($name, $viewerOptions, true)) {
                continue;
            }
            $watchByUser[$name] = ($watchByUser[$name] ?? 0) + $this->viewingSeconds($row);
        }
        if ($watchByUser !== []) {
            arsort($watchByUser);
            return (string) array_key_first($watchByUser);
        }

        return $viewerOptions[0];
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     */
    private function resolveUserId(array $rows): string
    {
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            $id = trim((string) ($rows[$i]['user_id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return '';
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array{series: list<array<string, mixed>>, movies: list<array<string, mixed>>}
     */
    private function topTitles(
        array $rows,
        string $range,
        ?\DateTimeImmutable $periodStart,
        ?\DateTimeImmutable $periodEnd,
        string $viewerName,
    ): array {
        $filtered = $this->withoutExcludedLibraries($rows);
        $groups = $this->groupTitles($filtered);

        $series = [];
        $movies = [];
        foreach ($groups as $group) {
            $plays = (int) $group['plays'];
            $watched = (int) $group['watched'];
            $item = [
                'title' => (string) $group['title'],
                'missingTitle' => (bool) $group['missingTitle'],
                'itemId' => (string) $group['itemId'],
                'plays' => $plays,
                'watchedSeconds' => $watched,
                'users' => 1,
                'multi' => false,
                'meta' => $plays . ($plays === 1 ? ' play' : ' plays')
                    . ' · ' . PlaybackStatisticsService::formatDuration($watched),
                'poster' => $this->poster((string) $group['itemId'], (bool) $group['isEpisode']),
            ];

            if ((bool) $group['isEpisode'] && (bool) $group['libraryConfirmed']) {
                $item['href'] = $this->historyUrl(
                    $range,
                    $periodStart,
                    $periodEnd,
                    user: $viewerName,
                    mediaType: 'series',
                    mediaTitle: (string) $group['title'],
                    mediaLibrary: (string) $group['library'],
                );
            } elseif (!(bool) $group['isEpisode'] && trim((string) $group['itemId']) !== '') {
                $item['href'] = $this->historyUrl(
                    $range,
                    $periodStart,
                    $periodEnd,
                    user: $viewerName,
                    mediaType: 'item',
                    mediaId: (string) $group['itemId'],
                    mediaItemType: (string) $group['type'],
                    mediaTitle: (string) $group['title'],
                );
            }

            if ((bool) $group['isEpisode']) {
                $series[] = $item;
            } elseif ((string) $group['type'] === 'Movie') {
                $movies[] = $item;
            }
        }

        $sorter = static fn (array $a, array $b): int => [$b['watchedSeconds'], $b['plays']] <=> [$a['watchedSeconds'], $a['plays']];
        usort($series, $sorter);
        usort($movies, $sorter);

        return [
            'series' => array_slice($series, 0, 6),
            'movies' => array_slice($movies, 0, 6),
        ];
    }

    /**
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
                $canonicalId = ThemePlaybackExclusions::canonicalItemId($itemId);
                $candidates = $episodeLibraries[$canonicalId] ?? $seriesLibraries[$series] ?? [];
                if (count($candidates) === 1) {
                    $library = array_values($candidates)[0];
                    $libraryConfirmed = true;
                }
            }
            if ($isEpisode) {
                $key = 'series:' . ($libraryConfirmed ? $library . ':' : '') . $series;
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
                    'watched' => 0,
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
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, \Dibi\Row>
     */
    private function withoutExcludedLibraries(array $rows): array
    {
        $excluded = $this->excludedLibraries();
        if ($excluded === [] || $rows === []) {
            return $rows;
        }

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
                $loaded = ($this->source?->verifiedClient() ?? $this->client ?? new JellyfinClient())
                    ->verifiedRead()->itemImportMeta(array_values($unresolvedIds));
                foreach ($loaded as $itemId => $itemMeta) {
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
                if (!in_array(mb_strtolower($library, 'UTF-8'), $excluded, true)) {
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
            if ($itemMeta !== null && !in_array(mb_strtolower(trim($itemMeta['library']), 'UTF-8'), $excluded, true)) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * @return list<string>
     */
    private function excludedLibraries(): array
    {
        if ($this->source?->isSecondary() === true) {
            return array_map(mb_strtolower(...), $this->source->history()->secondaryExclusions()['ranking_libraries']);
        }
        $raw = AppSettings::get('trending_exclude_libraries')
            ?? (string) Config::get('TRENDING_EXCLUDE_LIBRARIES', '');

        return array_map(
            static fn (string $name): string => mb_strtolower($name, 'UTF-8'),
            ExclusionList::parse($raw),
        );
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return list<array<string, mixed>>
     */
    private function clients(
        array $rows,
        string $range,
        ?\DateTimeImmutable $periodStart,
        ?\DateTimeImmutable $periodEnd,
        string $viewerName,
    ): array {
        $clients = [];
        foreach ($rows as $row) {
            $name = (string) ($row['client'] ?? '');
            $key = $name !== '' ? $name : 'Unknown client';
            $clients[$key] ??= ['name' => $key, 'sessions' => 0, 'transcodes' => 0, 'sec' => 0, 'missingName' => true];
            $clients[$key]['missingName'] = $clients[$key]['missingName'] && $name === '';
            $clients[$key]['sessions']++;
            $clients[$key]['sec'] += $this->viewingSeconds($row);
            if ((string) ($row['play_method'] ?? '') === 'Transcode') {
                $clients[$key]['transcodes']++;
            }
        }

        uasort($clients, static fn (array $a, array $b): int => [$b['sec'], $b['sessions']] <=> [$a['sec'], $a['sessions']]);
        $maxSessions = max([1, ...array_map(static fn (array $c): int => (int) $c['sessions'], $clients)]);
        $items = [];
        $index = 0;
        foreach (array_slice($clients, 0, 8, true) as $client) {
            $sessions = (int) $client['sessions'];
            $transcodePct = PlaybackStatisticsService::standalonePercentage((int) $client['transcodes'], $sessions);
            $color = self::COLORS[$index % count(self::COLORS)];
            $entry = [
                'name' => (string) $client['name'],
                'missingName' => (bool) $client['missingName'],
                'color' => $color,
                'sessionsRaw' => $sessions,
                'sessions' => number_format($sessions),
                'watchSeconds' => (int) $client['sec'],
                'watch' => PlaybackStatisticsService::formatDuration((int) $client['sec']),
                'w' => (int) round(($sessions / $maxSessions) * 100) . '%',
                'transcodePercent' => $transcodePct,
                'directPct' => (100 - $transcodePct) . '%',
                'transcodePctStr' => $transcodePct . '%',
                'transcodeVal' => $transcodePct . '% transcoded',
            ];
            if (!(bool) $client['missingName']) {
                $clientName = (string) $client['name'];
                $entry['href'] = $this->historyUrl($range, $periodStart, $periodEnd, user: $viewerName, client: $clientName);
                $entry['directHref'] = $this->historyUrl($range, $periodStart, $periodEnd, user: $viewerName, client: $clientName, method: 'direct');
                $entry['transcodeHref'] = $this->historyUrl($range, $periodStart, $periodEnd, user: $viewerName, client: $clientName, method: 'transcode');
            }
            $items[] = $entry;
            $index++;
        }

        return $items;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return list<array<string, mixed>>
     */
    private function devices(
        array $rows,
        string $range,
        ?\DateTimeImmutable $periodStart,
        ?\DateTimeImmutable $periodEnd,
        string $viewerName,
    ): array {
        $devices = [];
        foreach ($rows as $row) {
            $device = trim((string) ($row['device'] ?? ''));
            $client = trim((string) ($row['client'] ?? ''));
            $rawDevice = (string) ($row['device'] ?? '');
            $rawClient = (string) ($row['client'] ?? '');
            $key = $rawClient . "\0" . $rawDevice;
            $devices[$key] ??= [
                'device' => $device,
                'rawDevice' => $rawDevice,
                'client' => $client,
                'rawClient' => $rawClient,
                'missingDevice' => $device === '',
                'missingClient' => $client === '',
                'sessions' => 0,
                'sec' => 0,
            ];
            $devices[$key]['sessions']++;
            $devices[$key]['sec'] += $this->viewingSeconds($row);
        }

        uasort($devices, static fn (array $a, array $b): int => [$b['sec'], $b['sessions']] <=> [$a['sec'], $a['sessions']]);
        $maxSec = max([1, ...array_map(static fn (array $d): int => (int) $d['sec'], $devices)]);
        $items = [];
        $index = 0;
        foreach (array_slice($devices, 0, 8, true) as $entry) {
            $item = [
                'device' => $entry['device'],
                'client' => $entry['client'],
                'missingDevice' => (bool) $entry['missingDevice'],
                'missingClient' => (bool) $entry['missingClient'],
                'sessionsRaw' => (int) $entry['sessions'],
                'sessions' => number_format((int) $entry['sessions']),
                'watchSeconds' => (int) $entry['sec'],
                'watch' => PlaybackStatisticsService::formatDuration((int) $entry['sec']),
                'w' => (int) round(((int) $entry['sec'] / $maxSec) * 100) . '%',
                'color' => self::COLORS[$index % count(self::COLORS)],
            ];
            if (!(bool) $entry['missingDevice']) {
                $item['href'] = $this->historyUrl(
                    $range,
                    $periodStart,
                    $periodEnd,
                    user: $viewerName,
                    client: !(bool) $entry['missingClient'] ? $entry['rawClient'] : null,
                    device: $entry['rawDevice'],
                );
            }
            $items[] = $item;
            $index++;
        }

        return $items;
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
            $method = (string) ($row['play_method'] ?? '');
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

        return [
            'direct_pct' => $percentages['direct'],
            'transcode_count' => $transcode,
            'conic' => $sessionCount > 0
                ? $this->conic([
                    ['pct' => $percentages['direct'], 'color' => '#34d8a6'],
                    ['pct' => $percentages['stream'], 'color' => '#3b9eff'],
                    ['pct' => $percentages['transcode'], 'color' => '#f7b955'],
                ])
                : 'conic-gradient(rgba(255,255,255,.08) 0% 100%)',
            'legend' => [
                ['label' => 'Direct Play', 'method' => 'direct-play', 'color' => '#34d8a6', 'pct' => $percentages['direct'] . '%'],
                ['label' => 'Direct Stream', 'method' => 'direct-stream', 'color' => '#3b9eff', 'pct' => $percentages['stream'] . '%'],
                ['label' => 'Transcode', 'method' => 'transcode', 'color' => '#f7b955', 'pct' => $percentages['transcode'] . '%'],
            ],
        ];
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, list<string>> $members
     * @return list<array{name: string, color: string, pct: string, w: string, count: int, members: list<string>, grouped: bool}>
     */
    private function bars(array $counts, string $otherLabel, array $members): array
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
     * @return list<array<string, int|string>>
     */
    private function trend(array $rows, string $range, \DateTimeImmutable $anchor, string $viewerName): array
    {
        if ($range === 'year') {
            $buckets = [];
            $monthAnchor = $anchor->setTime(0, 0)->modify('first day of this month');
            for ($i = 11; $i >= 0; $i--) {
                $month = $monthAnchor->modify('-' . $i . ' months');
                $end = min($month->modify('+1 month'), $anchor->setTime(0, 0)->modify('+1 day'));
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
            return $this->trendBars($buckets, $viewerName);
        }

        if ($range === 'all') {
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
            return $this->trendBars($buckets, $viewerName);
        }

        $days = $range === 'week' ? 7 : 30;
        $buckets = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $anchor->setTime(0, 0)->modify('-' . $i . ' days');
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

        return $this->trendBars($buckets, $viewerName);
    }

    /**
     * @param array<int|string, array{label: string, periodLabel: string, start: string, end: string, sec: int}> $buckets
     * @return list<array<string, int|string>>
     */
    private function trendBars(array $buckets, string $viewerName): array
    {
        $max = max([1, ...array_values(array_map(static fn (array $b): int => $b['sec'], $buckets))]);

        return array_values(array_map(fn (array $bucket): array => [
            'label' => $bucket['label'],
            'date' => $bucket['start'],
            'seconds' => $bucket['sec'],
            'h' => $bucket['sec'] > 0 ? max(4, (int) round(($bucket['sec'] / $max) * 100)) . '%' : '0%',
            'value' => PlaybackStatisticsService::formatDuration($bucket['sec']),
            'periodLabel' => $bucket['periodLabel'],
            'href' => $viewerName === ''
                ? '#'
                : $this->historyUrl('custom', new \DateTimeImmutable($bucket['start']), new \DateTimeImmutable($bucket['end']), user: $viewerName),
        ], $buckets));
    }

    /**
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
            $counts[(int) $startedAt->format('N')][(int) $startedAt->format('G')]++;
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
                $cells[] = ['hour' => $hour, 'count' => $value, 'level' => $level];
            }
            $gridRows[] = ['dayIso' => $day, 'cells' => $cells];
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
     * @param array<int, \Dibi\Row> $rows
     */
    private function activeDays(array $rows): int
    {
        $days = [];
        foreach ($rows as $row) {
            $startedRaw = trim((string) ($row['started_at'] ?? ''));
            if ($startedRaw !== '') {
                $days[substr($startedRaw, 0, 10)] = true;
            }
        }

        return count($days);
    }

    /**
     * @return list<array{key: string, label: string, href: string, active: bool}>
     */
    private function ranges(string $active, string $viewerName, ?string $through): array
    {
        $ranges = [];
        foreach (self::RANGES as $key => $range) {
            $query = ['range' => $key];
            if ($viewerName !== '') {
                $query['user'] = $viewerName;
            }
            if ($through !== null && $key !== 'all') {
                $query['through'] = $through;
            }
            $ranges[] = [
                'key' => $key,
                'label' => $range['label'],
                'href' => $this->scopedPath('/statistics/user', $query),
                'active' => $key === $active,
            ];
        }

        return $ranges;
    }

    /**
     * @param list<string> $reasons
     */
    private function historyUrl(
        string $range,
        ?\DateTimeImmutable $start,
        ?\DateTimeImmutable $end,
        string $user = '',
        ?string $client = null,
        ?string $device = null,
        ?string $method = null,
        ?string $mediaType = null,
        ?string $mediaId = null,
        ?string $mediaItemType = null,
        ?string $mediaTitle = null,
        ?string $mediaLibrary = null,
        array $reasons = [],
    ): string {
        $query = [];
        if ($user !== '') {
            $query['user'] = $user;
        }
        if ($client !== null) {
            $query['client'] = $client;
        }
        if ($device !== null) {
            $query['device'] = $device;
        }
        if ($method !== null) {
            $query['method'] = $method;
        }
        if ($reasons !== []) {
            $query['reason'] = $reasons;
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

        return $this->scopedPath('/history', $query);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function scopedPath(string $basePath, array $query): string
    {
        $path = $basePath . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        return $this->source?->path($path) ?? $path;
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
        $period = self::RANGES[$range]['label'];

        return ['text' => ($pct >= 0 ? '+' : '') . $pct . '% vs previous ' . strtolower($period), 'key' => 'versus_previous', 'change' => $pct, 'color' => $pct >= 0 ? '#46e0b0' : '#f7b955'];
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
    private function kpi(string $metric, string $label, string $color, string $value, array $delta, ?string $href = null, bool $isTranscodeRate = false): array
    {
        $kpi = [
            'metric' => $metric,
            'label' => $label,
            'color' => $color,
            'value' => $value,
            'delta' => $delta['text'],
            'deltaColor' => $delta['color'],
            'deltaKey' => $delta['key'] ?? 'active_days_count',
            'deltaChange' => $delta['change'] ?? null,
            'isTranscodeRate' => $isTranscodeRate,
        ];
        if ($href !== null) {
            $kpi['href'] = $href;
        }

        return $kpi;
    }

    private function reasonCoverage(int $covered, int $total): string
    {
        if ($total <= 0) {
            return 'no transcodes';
        }

        return $covered . ' of ' . $total . ' ' . ($total === 1 ? 'transcode' : 'transcodes') . ' with reason data';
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
     * @param list<array{pct: int|float, color: string}> $segments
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

    /**
     * @param array<int, \Dibi\Row> $rows
     */
    private function hasEstimatedViewingTime(array $rows): bool
    {
        foreach ($rows as $row) {
            if (($row->toArray()['watch_duration_sec'] ?? null) === null) {
                return true;
            }
        }

        return false;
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

    private function normalizedItemId(string $itemId): string
    {
        return strtolower(str_replace('-', '', trim($itemId)));
    }

    private function extractDate(?string $timestamp): ?string
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($timestamp))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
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
