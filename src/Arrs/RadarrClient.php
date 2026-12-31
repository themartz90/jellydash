<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

use DateTimeImmutable;
use DateTimeZone;

final class RadarrClient extends BaseArrClient
{
    protected function expectedServiceType(): string
    {
        return ArrConnection::SERVICE_RADARR;
    }

    /** @return list<array<string, mixed>> */
    public function calendar(DateTimeImmutable $startUtc, DateTimeImmutable $endUtc): array
    {
        $utc = new DateTimeZone('UTC');
        $start = $startUtc->setTimezone($utc);
        $end = $endUtc->setTimezone($utc);
        $data = $this->getJson('/api/v3/calendar', [
            'start' => $start->format('Y-m-d\TH:i:s\Z'),
            'end' => $end->format('Y-m-d\TH:i:s\Z'),
            'unmonitored' => 'false',
        ]);
        if (!is_array($data) || !array_is_list($data)) {
            throw new ArrApiException();
        }

        $items = [];
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $inCinemas = self::normalizeUtcDate($row['inCinemas'] ?? null);
            $digitalRelease = self::normalizeUtcDate($row['digitalRelease'] ?? null);
            $physicalRelease = self::normalizeUtcDate($row['physicalRelease'] ?? null);

            [$releaseType, $releaseDateUtc] = self::pickReleaseDate($inCinemas, $digitalRelease, $physicalRelease, $start, $end);
            if ($releaseDateUtc === null) {
                continue;
            }

            $hasFile = (bool) ($row['hasFile'] ?? false);
            $movieId = (int) ($row['id'] ?? 0);
            $tmdbId = (int) ($row['tmdbId'] ?? 0);
            $slug = trim((string) ($row['titleSlug'] ?? ''));
            if ($slug === '' && $tmdbId > 0) {
                $slug = (string) $tmdbId;
            }
            $items[] = [
                'id' => $movieId,
                'title' => $title,
                'slug' => $slug,
                'year' => (int) ($row['year'] ?? 0),
                'inCinemas' => $inCinemas,
                'digitalRelease' => $digitalRelease,
                'physicalRelease' => $physicalRelease,
                'releaseType' => $releaseType,
                'releaseDateUtc' => $releaseDateUtc,
                'hasFile' => $hasFile,
                'monitored' => (bool) ($row['monitored'] ?? true),
                'movieStatus' => strtolower(trim((string) ($row['status'] ?? ''))),
                'isAvailable' => (bool) ($row['isAvailable'] ?? false),
                'posterPath' => self::extractPosterPath($row['images'] ?? [], $movieId),
                'status' => $hasFile ? 'downloaded' : 'waiting',
            ];
        }

        return $items;
    }

    /** @return array{totalRecords: int, records: list<array<string, mixed>>} */
    public function queue(int $page = 1, int $pageSize = 50): array
    {
        $data = $this->getJson('/api/v3/queue', [
            'page' => max(1, $page),
            'pageSize' => max(1, min(100, $pageSize)),
            'includeUnknownMovieItems' => 'true',
            'includeMovie' => 'true',
        ]);
        if (!is_array($data['records'] ?? null) || !array_is_list($data['records']) || !is_int($data['totalRecords'] ?? null)) {
            throw new ArrApiException();
        }

        $records = [];
        $rows = $data['records'];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $movie = is_array($row['movie'] ?? null) ? $row['movie'] : [];
            $size = max(0.0, (float) ($row['size'] ?? 0));
            $sizeleft = max(0.0, (float) ($row['sizeleft'] ?? 0));
            $progress = $size > 0 ? round(min(100.0, max(0.0, (($size - $sizeleft) / $size) * 100.0)), 1) : 0.0;

            $status = (string) ($row['status'] ?? '');
            $trackedState = (string) ($row['trackedDownloadState'] ?? '');
            $trackedStatus = strtolower((string) ($row['trackedDownloadStatus'] ?? 'ok'));
            if (!in_array($trackedStatus, ['ok', 'warning', 'error'], true)) {
                $trackedStatus = 'ok';
            }

            $quality = is_array($row['quality'] ?? null) && is_array($row['quality']['quality'] ?? null)
                ? trim((string) ($row['quality']['quality']['name'] ?? ''))
                : '';

            $year = (int) ($movie['year'] ?? 0);
            $tmdbId = (int) ($movie['tmdbId'] ?? 0);
            $slug = trim((string) ($movie['titleSlug'] ?? ''));
            if ($slug === '' && $tmdbId > 0) {
                $slug = (string) $tmdbId;
            }
            $records[] = [
                'id' => (int) ($row['id'] ?? 0),
                'title' => trim((string) ($row['title'] ?? '')),
                'mediaTitle' => trim((string) ($movie['title'] ?? '')),
                'episodeLabel' => $year > 0 ? (string) $year : '',
                'slug' => $slug,
                'itemId' => (int) ($row['movieId'] ?? ($movie['id'] ?? 0)),
                'status' => $status,
                'trackedDownloadState' => $trackedState,
                'trackedDownloadStatus' => $trackedStatus,
                'statusMessages' => self::extractStatusMessages($row['statusMessages'] ?? []),
                'size' => (int) round($size),
                'sizeleft' => (int) round($sizeleft),
                'progressPct' => $progress,
                'timeleft' => trim((string) ($row['timeleft'] ?? '')),
                'protocol' => strtolower(trim((string) ($row['protocol'] ?? ''))),
                'downloadClient' => trim((string) ($row['downloadClient'] ?? '')),
                'quality' => $quality,
                'severity' => self::queueSeverity($trackedStatus, $trackedState, $status),
            ];
        }

        return [
            'totalRecords' => max(count($records), (int) ($data['totalRecords'] ?? count($records))),
            'records' => $records,
        ];
    }

    /** @return array{page: int, pageSize: int, totalRecords: int, records: list<array<string, mixed>>} */
    public function wantedMissing(int $page = 1, int $pageSize = 20): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(50, $pageSize));
        try {
            $data = $this->getJson('/api/v3/wanted/missing', [
                'page' => $page,
                'pageSize' => $pageSize,
                'sortKey' => 'digitalRelease',
                'sortDirection' => 'descending',
            ]);
        } catch (ArrApiException $e) {
            if ($e->statusCode >= 400 && $e->statusCode < 500 && $e->statusCode !== 401 && $e->statusCode !== 403) {
                $data = $this->getJson('/api/v3/wanted/missing', [
                    'page' => $page,
                    'pageSize' => $pageSize,
                ]);
            } else {
                throw $e;
            }
        }
        if (!is_array($data['records'] ?? null) || !array_is_list($data['records']) || !is_int($data['totalRecords'] ?? null)) {
            throw new ArrApiException();
        }

        $records = [];
        $rows = $data['records'];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $dateUtc = self::normalizeUtcDate($row['digitalRelease'] ?? $row['physicalRelease'] ?? $row['inCinemas'] ?? null);
            $year = (int) ($row['year'] ?? 0);
            $movieId = (int) ($row['id'] ?? 0);
            $tmdbId = (int) ($row['tmdbId'] ?? 0);
            $slug = trim((string) ($row['titleSlug'] ?? ''));
            if ($slug === '' && $tmdbId > 0) {
                $slug = (string) $tmdbId;
            }
            $records[] = [
                'id' => $movieId,
                'title' => trim((string) ($row['title'] ?? '')),
                'subtitle' => $year > 0 ? (string) $year : '',
                'episodeLabel' => '',
                'slug' => $slug,
                'dateUtc' => $dateUtc,
                'posterPath' => self::extractPosterPath($row['images'] ?? [], $movieId),
                'monitored' => (bool) ($row['monitored'] ?? true),
            ];
        }

        return [
            'page' => (int) ($data['page'] ?? $page),
            'pageSize' => (int) ($data['pageSize'] ?? $pageSize),
            'totalRecords' => max(count($records), (int) ($data['totalRecords'] ?? count($records))),
            'records' => $records,
        ];
    }

    /** @return array<string, mixed> */
    public function librarySummary(): array
    {
        try {
            $data = $this->getJson('/api/v3/movie', timeoutMs: 12000, maxBytes: self::SUMMARY_MAX_BYTES);
        } catch (ArrApiException $e) {
            if (in_array($e->reason, [ArrApiException::REASON_TIMEOUT, ArrApiException::REASON_RESPONSE_TOO_LARGE], true)) {
                return ['unavailable' => true];
            }
            throw $e;
        }
        if (!is_array($data) || !array_is_list($data)) {
            return ['unavailable' => true];
        }

        $total = 0;
        $monitored = 0;
        $unmonitored = 0;
        $downloaded = 0;
        $missing = 0;
        $inCinemas = 0;
        $announced = 0;
        $sizeOnDisk = 0;

        foreach ($data as $movie) {
            if (!is_array($movie)) {
                continue;
            }
            $total++;
            $isMonitored = (bool) ($movie['monitored'] ?? false);
            if ($isMonitored) {
                $monitored++;
            } else {
                $unmonitored++;
            }

            $hasFile = (bool) ($movie['hasFile'] ?? false);
            $isAvailable = (bool) ($movie['isAvailable'] ?? false);
            $status = strtolower(trim((string) ($movie['status'] ?? '')));
            $sizeOnDisk += max(0, (int) ($movie['sizeOnDisk'] ?? 0));

            if ($hasFile) {
                $downloaded++;
            } elseif ($status === 'incinemas') {
                $inCinemas++;
            } elseif ($status === 'announced' || $status === 'tba') {
                $announced++;
            } elseif ($isMonitored && $isAvailable) {
                $missing++;
            } elseif ($isMonitored) {
                $announced++;
            }
        }

        return [
            'unavailable' => false,
            'total' => $total,
            'monitored' => $monitored,
            'unmonitored' => $unmonitored,
            'downloaded' => $downloaded,
            'missing' => $missing,
            'inCinemas' => $inCinemas,
            'announced' => $announced,
            'sizeOnDisk' => $sizeOnDisk,
        ];
    }

    public function searchMissingItem(int $itemId): void
    {
        if ($itemId <= 0) {
            throw new ArrApiException(ArrApiException::REASON_API_ERROR);
        }
        $this->postJson('/api/v3/command', [
            'name' => 'MoviesSearch',
            'movieIds' => [$itemId],
        ]);
    }

    /** @return array{0: string, 1: ?string} */
    private static function pickReleaseDate(
        ?string $inCinemas,
        ?string $digital,
        ?string $physical,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
    ): array {
        $candidates = [
            ['digital', $digital],
            ['physical', $physical],
            ['inCinemas', $inCinemas],
        ];
        // Prefer a release date that actually falls inside the requested window.
        foreach ($candidates as [$type, $iso]) {
            if ($iso === null) {
                continue;
            }
            $dt = new DateTimeImmutable($iso);
            if ($dt >= $windowStart && $dt <= $windowEnd) {
                return [$type, $iso];
            }
        }
        foreach ($candidates as [$type, $iso]) {
            if ($iso !== null) {
                return [$type, $iso];
            }
        }

        return ['digital', null];
    }
}
