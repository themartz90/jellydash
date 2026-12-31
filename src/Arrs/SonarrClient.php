<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

use DateTimeImmutable;
use DateTimeZone;

final class SonarrClient extends BaseArrClient
{
    protected function expectedServiceType(): string
    {
        return ArrConnection::SERVICE_SONARR;
    }

    /** @return list<array<string, mixed>> */
    public function calendar(DateTimeImmutable $startUtc, DateTimeImmutable $endUtc): array
    {
        $utc = new DateTimeZone('UTC');
        $data = $this->getJson('/api/v3/calendar', [
            'start' => $startUtc->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'end' => $endUtc->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'unmonitored' => 'false',
            'includeSeries' => 'true',
        ]);
        if (!is_array($data) || !array_is_list($data)) {
            throw new ArrApiException();
        }

        $items = [];
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            $series = is_array($row['series'] ?? null) ? $row['series'] : [];
            $season = max(0, (int) ($row['seasonNumber'] ?? 0));
            $episode = max(0, (int) ($row['episodeNumber'] ?? 0));
            $hasFile = (bool) ($row['hasFile'] ?? false);
            $airDateUtc = self::normalizeUtcDate($row['airDateUtc'] ?? $row['airDate'] ?? null);
            $seriesTitle = trim((string) ($series['title'] ?? $row['seriesTitle'] ?? ''));
            if ($seriesTitle === '' || $airDateUtc === null) {
                continue;
            }

            $seriesId = (int) ($row['seriesId'] ?? ($series['id'] ?? 0));
            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'seriesId' => $seriesId,
                'seriesTitle' => $seriesTitle,
                'seriesSlug' => trim((string) ($series['titleSlug'] ?? '')),
                'episodeTitle' => trim((string) ($row['title'] ?? '')),
                'seasonNumber' => $season,
                'episodeNumber' => $episode,
                'episodeLabel' => sprintf('S%02dE%02d', $season, $episode),
                'airDateUtc' => $airDateUtc,
                'hasFile' => $hasFile,
                'monitored' => (bool) ($row['monitored'] ?? true),
                'posterPath' => self::extractPosterPath($series['images'] ?? [], $seriesId),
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
            'includeUnknownSeriesItems' => 'true',
            'includeSeries' => 'true',
            'includeEpisode' => 'true',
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
            $series = is_array($row['series'] ?? null) ? $row['series'] : [];
            $episode = is_array($row['episode'] ?? null) ? $row['episode'] : [];
            $size = max(0.0, (float) ($row['size'] ?? 0));
            $sizeleft = max(0.0, (float) ($row['sizeleft'] ?? 0));
            $progress = $size > 0 ? round(min(100.0, max(0.0, (($size - $sizeleft) / $size) * 100.0)), 1) : 0.0;

            $season = isset($episode['seasonNumber']) ? (int) $episode['seasonNumber'] : null;
            $epNum = isset($episode['episodeNumber']) ? (int) $episode['episodeNumber'] : null;
            $episodeLabel = ($season !== null && $epNum !== null) ? sprintf('S%02dE%02d', $season, $epNum) : '';

            $status = (string) ($row['status'] ?? '');
            $trackedState = (string) ($row['trackedDownloadState'] ?? '');
            $trackedStatus = strtolower((string) ($row['trackedDownloadStatus'] ?? 'ok'));
            if (!in_array($trackedStatus, ['ok', 'warning', 'error'], true)) {
                $trackedStatus = 'ok';
            }

            $quality = is_array($row['quality'] ?? null) && is_array($row['quality']['quality'] ?? null)
                ? trim((string) ($row['quality']['quality']['name'] ?? ''))
                : '';

            $records[] = [
                'id' => (int) ($row['id'] ?? 0),
                'title' => trim((string) ($row['title'] ?? '')),
                'mediaTitle' => trim((string) ($series['title'] ?? '')),
                'episodeLabel' => $episodeLabel,
                'slug' => trim((string) ($series['titleSlug'] ?? '')),
                'itemId' => (int) ($row['episodeId'] ?? ($episode['id'] ?? 0)),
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
        $data = $this->getJson('/api/v3/wanted/missing', [
            'page' => $page,
            'pageSize' => $pageSize,
            'sortKey' => 'airDateUtc',
            'sortDirection' => 'descending',
            'includeSeries' => 'true',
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
            $series = is_array($row['series'] ?? null) ? $row['series'] : [];
            $season = max(0, (int) ($row['seasonNumber'] ?? 0));
            $episode = max(0, (int) ($row['episodeNumber'] ?? 0));
            $seriesId = (int) ($row['seriesId'] ?? ($series['id'] ?? 0));
            $records[] = [
                'id' => (int) ($row['id'] ?? 0),
                'title' => trim((string) ($series['title'] ?? '')),
                'subtitle' => trim((string) ($row['title'] ?? '')),
                'episodeLabel' => sprintf('S%02dE%02d', $season, $episode),
                'slug' => trim((string) ($series['titleSlug'] ?? '')),
                'dateUtc' => self::normalizeUtcDate($row['airDateUtc'] ?? $row['airDate'] ?? null),
                'posterPath' => self::extractPosterPath($series['images'] ?? [], $seriesId),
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
            $data = $this->getJson('/api/v3/series', timeoutMs: 12000, maxBytes: self::SUMMARY_MAX_BYTES);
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
        $continuing = 0;
        $ended = 0;
        $upcoming = 0;
        $complete = 0;
        $missingSeries = 0;
        $episodeCount = 0;
        $episodeFileCount = 0;
        $sizeOnDisk = 0;

        foreach ($data as $series) {
            if (!is_array($series)) {
                continue;
            }
            $total++;
            $isMonitored = (bool) ($series['monitored'] ?? false);
            if ($isMonitored) {
                $monitored++;
            } else {
                $unmonitored++;
            }

            $status = strtolower(trim((string) ($series['status'] ?? '')));
            if ($status === 'continuing') {
                $continuing++;
            } elseif ($status === 'ended') {
                $ended++;
            } elseif ($status === 'upcoming') {
                $upcoming++;
            }

            $stats = is_array($series['statistics'] ?? null) ? $series['statistics'] : [];
            $eps = max(0, (int) ($stats['episodeCount'] ?? 0));
            $files = max(0, (int) ($stats['episodeFileCount'] ?? 0));
            $episodeCount += $eps;
            $episodeFileCount += $files;
            $sizeOnDisk += max(0, (int) ($stats['sizeOnDisk'] ?? 0));

            if ($isMonitored && $eps > 0) {
                if ($files >= $eps) {
                    $complete++;
                } else {
                    $missingSeries++;
                }
            }
        }

        return [
            'unavailable' => false,
            'total' => $total,
            'monitored' => $monitored,
            'unmonitored' => $unmonitored,
            'continuing' => $continuing,
            'ended' => $ended,
            'upcoming' => $upcoming,
            'complete' => $complete,
            'missingSeries' => $missingSeries,
            'episodeCount' => $episodeCount,
            'episodeFileCount' => $episodeFileCount,
            'missingEpisodes' => max(0, $episodeCount - $episodeFileCount),
            'sizeOnDisk' => $sizeOnDisk,
        ];
    }

    public function searchMissingItem(int $itemId): void
    {
        if ($itemId <= 0) {
            throw new ArrApiException(ArrApiException::REASON_API_ERROR);
        }
        $this->postJson('/api/v3/command', [
            'name' => 'EpisodeSearch',
            'episodeIds' => [$itemId],
        ]);
    }
}
