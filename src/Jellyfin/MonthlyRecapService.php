<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Cache\AtomicJsonFile;

final class MonthlyRecapService
{
    private const MAX_MONTH_OPTIONS = 240;
    private const CACHE_SCHEMA_VERSION = 2;
    public const DAY_PAGE_SIZE = 50;

    private readonly RecapSummary $summary;

    public function __construct(
        private ?PlayHistoryRepository $repository = null,
        ?JellyfinClient $client = null,
        ?JellyfinUserAvatars $avatars = null,
        private readonly ?JellyfinReadContext $source = null,
    ) {
        $this->summary = new RecapSummary($client, $avatars, $source);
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
        if ($data['recap']['unconfirmedRanking']) {
            return $data;
        }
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
            'excludedLibraries' => $this->summary->excludedLibraries(),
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
            'recap' => $this->summary->build($rows, $start, $viewer, $timezone),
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
            $entries[] = $this->summary->dayEntry(
                $row,
                $rawName,
                trim((string) ($row['user_id'] ?? '')),
                $this->summary->viewingSeconds($row),
            );
        }

        return [
            'day' => $dayNumber,
            'date' => $dayStart->format('Y-m-d'),
            'label' => $dayStart->format('l j F'),
            'plays' => $totals['plays'],
            'seconds' => $totals['watch_sec'],
            'duration' => $this->summary->duration($totals['watch_sec']),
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
}
