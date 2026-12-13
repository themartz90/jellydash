<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\AppSettings;
use Mk\Framework\Cache\AtomicJsonFile;
use Mk\Framework\Config;
use Mk\Framework\ExclusionList;

final class MonthlyRecapService
{
    private const MAX_MONTH_OPTIONS = 240;
    private const CACHE_SCHEMA_VERSION = 1;
    public const DAY_PAGE_SIZE = 50;

    public function __construct(
        private ?PlayHistoryRepository $repository = null,
        private ?JellyfinClient $client = null,
        private ?JellyfinUserAvatars $avatars = null,
        private readonly ?JellyfinReadContext $source = null,
    ) {
    }

    /**
     * Return a completed month's recap through a fingerprint-validated file
     * cache so repeat visits skip re-reading and grouping every row in the
     * month. Any import, edit, exclusion, or movie-replacement change updates
     * the fingerprint and rebuilds immediately.
     *
     * @return array{recap: array<string, mixed>, months: array<string, string>, viewer: string, viewerOptions: array<string, string>}
     */
    public function cachedData(
        ?string $month = null,
        ?string $viewer = null,
        ?\DateTimeImmutable $now = null,
        ?string $cacheDirectory = null,
    ): array {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $now = ($now ?? new \DateTimeImmutable('now', $timezone))->setTimezone($timezone);
        $currentMonth = $now->modify('first day of this month')->setTime(0, 0);
        $defaultMonth = $currentMonth->modify('-1 month');
        $start = $this->validCompletedMonth($month, $currentMonth) ?? $defaultMonth;
        $end = $start->modify('+1 month');
        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();

        $viewerOptions = ['' => 'All viewers'];
        foreach ($repository->users() as $name) {
            if ($name !== '') {
                $viewerOptions[$name] = $name;
            }
        }
        $normalizedViewer = ($viewer !== null && array_key_exists($viewer, $viewerOptions)) ? $viewer : '';

        $directory = rtrim($cacheDirectory ?? (CACHE_DIR . '/recap/' . ($this->source?->cacheKey() ?? 'default')), '/\\');
        $monthKey = $start->format('Y-m');
        $cachePath = $directory . DIRECTORY_SEPARATOR . 'recap-' . $monthKey . '-' . hash('sha256', $normalizedViewer) . '.json';
        $fingerprint = $this->cacheFingerprint($repository, $start, $end, $defaultMonth, $normalizedViewer, $viewerOptions);
        $file = new AtomicJsonFile($cachePath);

        $cached = $this->readCachedPayload($file, $fingerprint);
        if ($cached !== null) {
            return $cached;
        }

        $data = $this->data($monthKey, $normalizedViewer, $now);
        try {
            $file->write([
                'schema_version' => self::CACHE_SCHEMA_VERSION,
                'fingerprint' => $fingerprint,
                'data' => $data,
            ]);
        } catch (\Throwable) {
            // Recap data is still valid if the optional cache cannot be written.
        }

        return $data;
    }

    /**
     * @param array<string, string> $viewerOptions
     */
    private function cacheFingerprint(
        PlayHistoryRepository $repository,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        \DateTimeImmutable $defaultMonth,
        string $viewer,
        array $viewerOptions,
    ): string {
        $context = [
            'month' => $start->format('Y-m'),
            'defaultMonth' => $defaultMonth->format('Y-m'),
            'firstMonth' => $repository->firstStatisticsStartedAt()?->format('Y-m') ?? '',
            'viewer' => $viewer,
            'viewers' => array_keys($viewerOptions),
            'watermark' => $repository->periodWatermark($start, $end),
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

    /**
     * @return array{recap: array<string, mixed>, months: array<string, string>, viewer: string, viewerOptions: array<string, string>}|null
     */
    private function readCachedPayload(AtomicJsonFile $file, string $fingerprint): ?array
    {
        $payload = $file->read();
        if (!is_array($payload)
            || ($payload['schema_version'] ?? null) !== self::CACHE_SCHEMA_VERSION
            || !is_string($payload['fingerprint'] ?? null)
            || !hash_equals($fingerprint, $payload['fingerprint'])
            || !is_array($payload['data'] ?? null)) {
            return null;
        }

        $data = $payload['data'];
        if (!is_array($data['recap'] ?? null)
            || !is_array($data['months'] ?? null)
            || !is_string($data['viewer'] ?? null)
            || !is_array($data['viewerOptions'] ?? null)) {
            return null;
        }

        /** @var array{recap: array<string, mixed>, months: array<string, string>, viewer: string, viewerOptions: array<string, string>} $data */
        return $data;
    }

    /**
     * @return array{recap: array<string, mixed>, months: array<string, string>, viewer: string, viewerOptions: array<string, string>}
     */
    public function data(
        ?string $month = null,
        ?string $viewer = null,
        ?\DateTimeImmutable $now = null,
    ): array {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $now = ($now ?? new \DateTimeImmutable('now', $timezone))->setTimezone($timezone);
        $currentMonth = $now->modify('first day of this month')->setTime(0, 0);
        $defaultMonth = $currentMonth->modify('-1 month');
        $start = $this->validCompletedMonth($month, $currentMonth) ?? $defaultMonth;
        $end = $start->modify('+1 month');
        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();

        // Fetch the whole month before applying a viewer filter. This keeps the
        // available viewer choices stable while switching between accounts.
        $monthRows = $repository->statisticsRowsForPeriod($start, $end);
        $viewerOptions = ['' => 'All viewers'];
        foreach ($repository->users() as $name) {
            if ($name !== '') {
                $viewerOptions[$name] = $name;
            }
        }
        if ($viewer === null || !array_key_exists($viewer, $viewerOptions)) {
            $viewer = '';
        }
        $rows = $viewer === ''
            ? $monthRows
            : array_values(array_filter(
                $monthRows,
                static fn (\Dibi\Row $row): bool => (string) ($row['user_name'] ?? '') === $viewer,
            ));

        return [
            'recap' => $this->recap($rows, $start, $viewer, $timezone),
            'months' => $this->months($repository, $start, $defaultMonth),
            'viewer' => $viewer,
            'viewerOptions' => $viewerOptions,
        ];
    }

    /**
     * One page of a single day's plays for the Monthly recap, loaded only when
     * that day is selected so the recap page itself stays small.
     *
     * @return array{day: int, date: string, label: string, plays: int, seconds: int, duration: string, entries: list<array<string, mixed>>, page: int, hasMore: bool}
     */
    public function dayHistory(
        ?string $month,
        ?string $day,
        ?string $viewer,
        ?string $page = null,
        ?\DateTimeImmutable $now = null,
    ): array {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $now = ($now ?? new \DateTimeImmutable('now', $timezone))->setTimezone($timezone);
        $currentMonth = $now->modify('first day of this month')->setTime(0, 0);
        $start = $this->validCompletedMonth($month, $currentMonth);
        if ($start === null) {
            throw new \InvalidArgumentException('Choose a completed month.');
        }
        $dayNumber = $day !== null && preg_match('/^\d{1,2}$/D', $day) ? (int) $day : 0;
        if ($dayNumber < 1 || $dayNumber > (int) $start->format('t')) {
            throw new \InvalidArgumentException('Choose a day in the selected month.');
        }
        $pageNumber = $page === null || $page === '' ? 1 : (preg_match('/^\d{1,6}$/D', $page) ? (int) $page : 0);
        if ($pageNumber < 1) {
            throw new \InvalidArgumentException('Choose a valid page.');
        }

        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();
        $viewer = $viewer ?? '';
        $dayStart = $start->setDate((int) $start->format('Y'), (int) $start->format('m'), $dayNumber);
        $filters = new HistoryFilters(
            user: $viewer,
            range: 'custom',
            start: $dayStart,
            end: $dayStart->modify('+1 day'),
            limit: self::DAY_PAGE_SIZE,
            offset: ($pageNumber - 1) * self::DAY_PAGE_SIZE,
        );
        $totals = $repository->recapDayTotals($filters);
        if ($totals['plays'] === 0 && $viewer !== '' && !in_array($viewer, $repository->users(), true)) {
            throw new \InvalidArgumentException('Choose a valid viewer.');
        }
        $entries = [];
        foreach ($repository->historyRows($filters) as $row) {
            $rawName = (string) ($row['user_name'] ?? '');
            $entries[] = $this->dayEntry(
                $row,
                $rawName,
                trim((string) ($row['user_id'] ?? '')),
                $this->viewingSeconds($row),
            );
        }

        return [
            'day' => $dayNumber,
            'date' => $dayStart->format('Y-m-d'),
            'label' => $dayStart->format('l j F'),
            'plays' => $totals['plays'],
            'seconds' => $totals['watch_sec'],
            'duration' => $this->duration($totals['watch_sec']),
            'entries' => $entries,
            'page' => $pageNumber,
            'hasMore' => $totals['plays'] > $pageNumber * self::DAY_PAGE_SIZE,
        ];
    }

    private function validCompletedMonth(
        ?string $value,
        \DateTimeImmutable $currentMonth,
    ): ?\DateTimeImmutable {
        if ($value === null || !preg_match('/^(\d{4})-(\d{2})$/D', $value, $matches)) {
            return null;
        }
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        if ($year < 1 || !checkdate($month, 1, $year)) {
            return null;
        }

        $date = $currentMonth->setDate($year, $month, 1);

        return $date < $currentMonth ? $date : null;
    }

    /** @return array<string, string> */
    private function months(
        PlayHistoryRepository $repository,
        \DateTimeImmutable $selected,
        \DateTimeImmutable $latest,
    ): array {
        $first = $repository->firstStatisticsStartedAt()?->modify('first day of this month')->setTime(0, 0);
        $minimum = $latest->modify('-' . (self::MAX_MONTH_OPTIONS - 1) . ' months');
        if ($first !== null && $first <= $latest && $first > $minimum) {
            $minimum = $first;
        }
        if ($first === null || $first > $latest) {
            $minimum = $latest;
        }

        $months = [];
        for ($cursor = $latest; $cursor >= $minimum; $cursor = $cursor->modify('-1 month')) {
            $months[$cursor->format('Y-m')] = $cursor->format('F Y');
        }
        $selectedKey = $selected->format('Y-m');
        if (!isset($months[$selectedKey])) {
            $months[$selectedKey] = $selected->format('F Y');
        }

        return $months;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<string, mixed>
     */
    private function recap(
        array $rows,
        \DateTimeImmutable $start,
        string $viewer,
        \DateTimeZone $timezone,
    ): array {
        $days = [];
        $dayCount = (int) $start->format('t');
        for ($day = 1; $day <= $dayCount; ++$day) {
            $days[$day] = [
                'day' => $day,
                'label' => $start->setDate((int) $start->format('Y'), (int) $start->format('m'), $day)->format('l j F'),
                'minutes' => 0,
                'seconds' => 0,
                'height' => 0.0,
                'duration' => 'No recorded viewing',
                'known' => false,
                'plays' => 0,
            ];
        }

        $totalSeconds = 0;
        $estimatedSeconds = 0;
        $otherSeconds = 0;
        $otherPlays = 0;
        $viewers = [];
        foreach ($rows as $row) {
            $seconds = $this->viewingSeconds($row);
            $totalSeconds += $seconds;
            if ($row['watch_duration_sec'] === null) {
                $estimatedSeconds += $seconds;
            }

            $startedAt = (string) ($row['started_at'] ?? '');
            $day = (int) substr($startedAt, 8, 2);
            $rawName = (string) ($row['user_name'] ?? '');
            $missingName = trim($rawName) === '';
            $displayName = $missingName ? 'Unknown viewer' : $rawName;
            $userId = trim((string) ($row['user_id'] ?? ''));
            if (isset($days[$day])) {
                $days[$day]['seconds'] += $seconds;
                $days[$day]['known'] = true;
                ++$days[$day]['plays'];
            }

            $viewerKey = $missingName ? "missing\0" : "named\0" . $rawName;
            $viewers[$viewerKey] ??= [
                'name' => $displayName,
                'missingName' => $missingName,
                'initials' => $this->initials($displayName),
                'avatarUrl' => '',
                'seconds' => 0,
                'plays' => 0,
            ];
            if ($viewers[$viewerKey]['avatarUrl'] === '' && $userId !== '') {
                $viewers[$viewerKey]['avatarUrl'] = $this->avatars()->url($userId) ?? '';
            }
            $viewers[$viewerKey]['seconds'] += $seconds;
            ++$viewers[$viewerKey]['plays'];

            if (!$this->isMovieOrEpisode((string) ($row['item_type'] ?? ''))) {
                $otherSeconds += $seconds;
                ++$otherPlays;
            }
        }

        $peakSeconds = max(array_column($days, 'seconds'));
        $activeDays = 0;
        foreach ($days as &$day) {
            if ($day['known']) {
                ++$activeDays;
                $day['minutes'] = (int) round($day['seconds'] / 60);
                $day['duration'] = $this->duration((int) $day['seconds']);
                $day['height'] = $peakSeconds > 0
                    ? round(((int) $day['seconds'] / $peakSeconds) * 100, 2)
                    : 0.0;
            }
        }
        unset($day);

        $rankingRows = $this->rankingRows($rows);
        $groups = $this->titleGroups($rankingRows);
        $movies = array_values(array_filter($groups, static fn (array $group): bool => $group['type'] === 'Movie'));
        $series = array_values(array_filter($groups, static fn (array $group): bool => $group['type'] === 'Series'));

        $viewerRows = array_values($viewers);
        usort($viewerRows, $this->rankRows(...));
        foreach ($viewerRows as &$person) {
            $person['duration'] = $this->duration((int) $person['seconds']);
            $person['percent'] = $totalSeconds > 0
                ? (int) round(((int) $person['seconds'] / $totalSeconds) * 100)
                : 0;
        }
        unset($person);

        $bestDay = null;
        $bestDate = null;
        if ($peakSeconds > 0) {
            foreach ($days as $day) {
                if ($day['seconds'] === $peakSeconds) {
                    $date = $start->setDate(
                        (int) $start->format('Y'),
                        (int) $start->format('m'),
                        (int) $day['day'],
                    );
                    $bestDay = $date->format('j F');
                    $bestDate = $date->format('Y-m-d');
                    break;
                }
            }
        }

        $excludesRankedLibraries = $this->excludedLibraries() !== [];
        $rankingNote = $excludesRankedLibraries ? 'Movie and series rankings leave out libraries excluded in Statistics.' : '';
        if ($otherPlays > 0) {
            $rankingNote .= ($rankingNote === '' ? '' : ' ') . $this->duration($otherSeconds)
                . ' from music and other media is included in the totals, but not in these rankings.';
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->format('F Y'),
            'monthName' => $start->format('F'),
            'year' => $start->format('Y'),
            'days' => array_values($days),
            'totalSeconds' => $totalSeconds,
            'totalMinutes' => (int) round($totalSeconds / 60),
            'watch' => $this->duration($totalSeconds),
            'hasEstimates' => $estimatedSeconds > 0,
            'estimatedSeconds' => $estimatedSeconds,
            'estimated' => $this->duration($estimatedSeconds),
            'plays' => count($rows),
            'activeDays' => $activeDays,
            'titleCount' => count($groups),
            'movies' => $movies,
            'series' => $series,
            'featured' => array_slice($groups, 0, 3),
            'export' => [
                'file' => 'jellydash-recap-' . $start->format('Y-m') . ($viewer !== '' ? '-' . $this->fileSlug($viewer) : '') . '.png',
                'monthName' => $start->format('F'),
                'year' => $start->format('Y'),
                'scope' => $viewer !== '' ? $viewer : 'All viewers',
                'watch' => $this->duration($totalSeconds),
                'estimated' => $estimatedSeconds > 0 ? $this->duration($estimatedSeconds) : null,
                'plays' => count($rows),
                'titleCount' => count($groups),
                'activeDays' => $activeDays,
                'viewers' => array_map(static fn (array $person): array => [
                    'name' => $person['name'],
                    'initials' => $person['initials'],
                    'avatarUrl' => $person['avatarUrl'],
                    'duration' => $person['duration'],
                    'plays' => $person['plays'],
                    'percent' => $person['percent'],
                ], array_slice($viewerRows, 0, 3)),
                'titles' => array_map(static fn (array $title): array => [
                    'title' => $title['title'],
                    'type' => $title['type'],
                    'duration' => $title['duration'],
                    'plays' => $title['plays'],
                    'poster' => $title['poster'],
                ], array_slice($groups, 0, 3)),
            ],
            'viewers' => $viewerRows,
            'bestDay' => $bestDay,
            'bestDate' => $bestDate,
            'bestSeconds' => $peakSeconds,
            'bestDuration' => $this->duration($peakSeconds),
            'empty' => $rows === [],
            'scopeLabel' => $viewer !== '' ? $viewer : 'All viewers',
            'coverageNote' => 'Based on recorded plays in ' . $start->format('F Y')
                . '. Days without entries mean no recorded viewing; they do not prove that nothing was watched.',
            'rankingNote' => $rankingNote,
            'excludesRankedLibraries' => $excludesRankedLibraries,
            'timezone' => $timezone->getName(),
            'otherSeconds' => $otherSeconds,
            'otherWatch' => $this->duration($otherSeconds),
            'otherPlays' => $otherPlays,
            'hasOtherMedia' => $otherPlays > 0,
        ];
    }

    /** @return array<string, mixed> */
    private function dayEntry(\Dibi\Row $row, string $user, string $userId, int $seconds): array
    {
        $startedAt = (string) ($row['started_at'] ?? '');
        $type = (string) ($row['item_type'] ?? '');
        $missingUser = trim($user) === '';
        $user = $missingUser ? 'Unknown viewer' : $user;
        $isEpisode = strcasecmp($type, 'Episode') === 0;
        $itemName = trim((string) ($row['item_name'] ?? ''));
        $seriesName = trim((string) ($row['series_name'] ?? ''));
        $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
        $detail = match (true) {
            $isEpisode => implode(' · ', array_filter(
                [trim((string) ($row['season_ep'] ?? '')), $itemName],
                static fn (string $part): bool => $part !== '',
            )),
            strcasecmp($type, 'Movie') === 0 => 'Movie',
            $type === 'Audio' => 'Audio',
            $type === 'MusicVideo' => 'Music video',
            $type === 'TvChannel' => 'Live TV',
            default => $type !== '' ? $type : 'Video',
        };

        return [
            'time' => strlen($startedAt) >= 16 ? substr($startedAt, 11, 5) : '',
            'user' => $user,
            'missingUser' => $missingUser,
            'initials' => $this->initials($user),
            'avatarUrl' => $this->avatars()->url($userId) ?? '',
            'title' => $isEpisode && $seriesName !== '' ? $seriesName : ($itemName !== '' ? $itemName : 'Unknown title'),
            'missingTitle' => (!$isEpisode || $seriesName === '') && $itemName === '',
            'detail' => $detail,
            'type' => $type,
            'seconds' => $seconds,
            'duration' => $this->duration($seconds),
            'estimated' => $row['watch_duration_sec'] === null,
            'poster' => $this->isMovieOrEpisode($type) ? $this->poster($itemId, $isEpisode) : null,
        ];
    }

    private function fileSlug(string $value): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $value), '-'));

        return $slug !== '' ? substr($slug, 0, 40) : 'viewer';
    }

    private function avatars(): JellyfinUserAvatars
    {
        return $this->avatars ??= new JellyfinUserAvatars($this->source);
    }

    private function initials(string $name): string
    {
        $letters = '';
        foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
            if ($part !== '') {
                $letters .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }

        return mb_substr($letters !== '' ? $letters : 'U', 0, 2);
    }

    private function viewingSeconds(\Dibi\Row $row): int
    {
        return max(0, (int) ($row['watch_duration_sec'] ?? $row['watched_sec'] ?? 0));
    }

    private function isMovieOrEpisode(string $type): bool
    {
        return strcasecmp($type, 'Movie') === 0 || strcasecmp($type, 'Episode') === 0;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, \Dibi\Row>
     */
    private function rankingRows(array $rows): array
    {
        $rows = array_values(array_filter(
            $rows,
            fn (\Dibi\Row $row): bool => $this->isMovieOrEpisode((string) ($row['item_type'] ?? '')),
        ));
        $excluded = $this->excludedLibraries();
        if ($rows === [] || $excluded === []) {
            return $rows;
        }

        $unresolved = [];
        foreach ($rows as $row) {
            if (trim((string) ($row['library'] ?? '')) === ''
                || trim((string) ($row['library_resolved_at'] ?? '')) === '') {
                $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
                if ($itemId !== '') {
                    $unresolved[$this->normalizedItemId($itemId)] = $itemId;
                }
            }
        }

        $meta = [];
        $lookupFailed = false;
        if ($unresolved !== []) {
            try {
                $client = $this->source?->verifiedClient() ?? $this->client ?? new JellyfinClient();
                foreach ($client->verifiedRead()->itemImportMeta(array_values($unresolved)) as $itemId => $itemMeta) {
                    $meta[$this->normalizedItemId((string) $itemId)] = $itemMeta;
                }
            } catch (\Throwable) {
                $lookupFailed = true;
            }
        }

        return array_values(array_filter($rows, function (\Dibi\Row $row) use ($excluded, $meta, $lookupFailed): bool {
            $library = trim((string) ($row['library'] ?? ''));
            if ($library !== '' && trim((string) ($row['library_resolved_at'] ?? '')) !== '') {
                return !in_array(mb_strtolower($library), $excluded, true);
            }
            if ($lookupFailed) {
                return true;
            }
            $itemId = $this->normalizedItemId((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
            if ($itemId === '') {
                return true;
            }
            $itemMeta = $meta[$itemId] ?? null;

            return $itemMeta !== null
                && !in_array(mb_strtolower(trim($itemMeta['library'])), $excluded, true);
        }));
    }

    /** @return list<string> */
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

    private function normalizedItemId(string $itemId): string
    {
        return strtolower(str_replace('-', '', trim($itemId)));
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, mixed>>
     */
    private function titleGroups(array $rows): array
    {
        $seriesLibraries = [];
        $episodeLibraries = [];
        foreach ($rows as $row) {
            $library = trim((string) ($row['library'] ?? ''));
            if (strcasecmp((string) ($row['item_type'] ?? ''), 'Episode') !== 0
                || $library === '' || trim((string) ($row['library_resolved_at'] ?? '')) === '') {
                continue;
            }
            $name = trim((string) ($row['series_name'] ?? ''));
            $id = ThemePlaybackExclusions::canonicalItemId((string) ($row['item_id'] ?? ''));
            if ($name !== '') {
                $seriesLibraries[$name][$library] = $library;
            }
            if ($id !== '') {
                $episodeLibraries[$id][$library] = $library;
            }
        }

        $groups = [];
        foreach ($rows as $row) {
            $isEpisode = strcasecmp((string) ($row['item_type'] ?? ''), 'Episode') === 0;
            $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
            $library = trim((string) ($row['library'] ?? ''));
            $libraryConfirmed = $library !== '' && trim((string) ($row['library_resolved_at'] ?? '')) !== '';
            if ($isEpisode && !$libraryConfirmed) {
                // Use confirmed evidence only when it identifies one library.
                // Same-named shows in different libraries must stay separate.
                $id = ThemePlaybackExclusions::canonicalItemId($itemId);
                $name = trim((string) ($row['series_name'] ?? ''));
                $candidates = $episodeLibraries[$id] ?? $seriesLibraries[$name] ?? [];
                if (count($candidates) === 1) {
                    $library = array_values($candidates)[0];
                    $libraryConfirmed = true;
                }
            }
            $title = trim((string) ($isEpisode ? ($row['series_name'] ?? '') : ($row['item_name'] ?? '')));
            $missingTitle = $title === '';
            $title = $title !== '' ? $title : ($isEpisode ? 'Unknown series' : 'Untitled movie');
            $key = $isEpisode
                ? "series\0" . $title . "\0" . ($libraryConfirmed ? $library : '')
                : 'movie:' . ($itemId !== ''
                    ? ThemePlaybackExclusions::canonicalItemId($itemId)
                    : "title\0" . $title . "\0" . $library);
            if ($isEpisode && trim((string) ($row['series_name'] ?? '')) === '') {
                $key .= "\0" . ThemePlaybackExclusions::canonicalItemId($itemId);
            }

            $groups[$key] ??= [
                'title' => $title,
                'missingTitle' => $missingTitle,
                'year' => null,
                'plays' => 0,
                'seconds' => 0,
                'duration' => '0m',
                'poster' => $this->poster($itemId, $isEpisode),
                'type' => $isEpisode ? 'Series' : 'Movie',
                '_latest' => '',
                '_key' => $key,
            ];
            ++$groups[$key]['plays'];
            $groups[$key]['seconds'] += $this->viewingSeconds($row);
            $startedAt = (string) ($row['started_at'] ?? '');
            if ($startedAt > $groups[$key]['_latest']) {
                $groups[$key]['_latest'] = $startedAt;
                $groups[$key]['poster'] = $this->poster($itemId, $isEpisode);
            }
        }

        $groups = array_values($groups);
        usort($groups, $this->rankRows(...));
        foreach ($groups as &$group) {
            $group['duration'] = $this->duration((int) $group['seconds']);
            unset($group['_latest'], $group['_key']);
        }
        unset($group);

        return $groups;
    }

    /** @param array<string, mixed> $left @param array<string, mixed> $right */
    private function rankRows(array $left, array $right): int
    {
        return ((int) ($right['seconds'] ?? 0) <=> (int) ($left['seconds'] ?? 0))
            ?: ((int) ($right['plays'] ?? 0) <=> (int) ($left['plays'] ?? 0))
            ?: strcmp((string) ($left['title'] ?? $left['name'] ?? ''), (string) ($right['title'] ?? $right['name'] ?? ''))
            ?: strcmp((string) ($left['_key'] ?? ''), (string) ($right['_key'] ?? ''));
    }

    private function poster(string $itemId, bool $series): ?string
    {
        if ($itemId === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $itemId)) {
            return null;
        }
        $url = '/api/image.php?item=' . rawurlencode($itemId) . '&type=Primary&maxWidth=320&retained=1';

        if ($series) {
            $url .= '&kind=series';
        }
        return $this->source?->path($url) ?? $url;
    }

    private function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds > 0 && $seconds < 60) {
            return '<1m';
        }
        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return $hours > 0 ? $hours . 'h ' . $remaining . 'm' : $minutes . 'm';
    }
}
