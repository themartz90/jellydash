<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

use DateTimeImmutable;
use DateTimeZone;
use Mk\Framework\Config;

final class ArrOverviewService
{
    public const DEFAULT_RANGE_OVERVIEW = 14;
    public const DEFAULT_RANGE_SONARR = 14;
    public const DEFAULT_RANGE_RADARR = 30;
    public const VALID_RANGES = [7, 14, 30];
    public const VALID_CALENDAR_FILTERS = ['all', 'waiting', 'downloaded'];
    public const VALID_TYPE_FILTERS = ['all', 'sonarr', 'radarr'];
    public const WANTED_PAGE_SIZE = 15;

    /** @var callable(ArrConnection): BaseArrClient */
    private $clientFactory;

    /** @param (callable(ArrConnection): BaseArrClient)|null $clientFactory */
    public function __construct(
        private readonly ArrConnectionRepository $repository = new ArrConnectionRepository(),
        private readonly ArrCache $cache = new ArrCache(),
        ?callable $clientFactory = null,
    ) {
        $service = new ArrConnectionService($this->repository, $this->cache);
        $this->clientFactory = $clientFactory ?? static fn (ArrConnection $connection): BaseArrClient =>
            $service->clientFor($connection);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function build(array $options = [], ?DateTimeImmutable $now = null): array
    {
        $enabled = $this->repository->enabled();
        $availableTypes = array_values(array_intersect(ArrConnection::SERVICE_TYPES, array_column($enabled, 'serviceType')));
        $now ??= new DateTimeImmutable('now', new DateTimeZone(Config::timezone()));
        $utc = new DateTimeZone('UTC');
        $nowUtc = $now->setTimezone($utc);

        if ($enabled === []) {
            return [
                'configured' => false,
                'generatedAtUtc' => $nowUtc->format('Y-m-d\TH:i:s\Z'),
                'tabs' => [
                    'showTabs' => false,
                    'availableTypes' => [],
                    'activeTab' => 'overview',
                    'badges' => [],
                ],
                'instances' => [],
                'activeInstance' => '',
                'filters' => [
                    'range' => self::DEFAULT_RANGE_OVERVIEW,
                    'calendarFilter' => 'all',
                    'typeFilter' => 'all',
                ],
                'metrics' => [],
                'calendar' => [],
                'queue' => [],
                'health' => [],
                'diskSpace' => [],
                'summary' => null,
                'wanted' => null,
                'errors' => [],
                'externalLinks' => [],
            ];
        }

        $showTabs = count($availableTypes) > 1;
        $requestedTab = strtolower(trim((string) ($options['tab'] ?? '')));
        if (!$showTabs) {
            $activeTab = $availableTypes[0];
        } elseif (in_array($requestedTab, ['overview', ArrConnection::SERVICE_SONARR, ArrConnection::SERVICE_RADARR], true)) {
            $activeTab = $requestedTab;
        } else {
            $activeTab = 'overview';
        }

        $rangeDefault = $activeTab === ArrConnection::SERVICE_RADARR ? self::DEFAULT_RANGE_RADARR : self::DEFAULT_RANGE_SONARR;
        $rangeRaw = (int) ($options['range'] ?? 0);
        $range = in_array($rangeRaw, self::VALID_RANGES, true) ? $rangeRaw : $rangeDefault;

        $calendarFilter = strtolower(trim((string) ($options['calendar_filter'] ?? 'all')));
        if (!in_array($calendarFilter, self::VALID_CALENDAR_FILTERS, true)) {
            $calendarFilter = 'all';
        }

        $typeFilter = strtolower(trim((string) ($options['type_filter'] ?? 'all')));
        if ($activeTab !== 'overview' || !in_array($typeFilter, self::VALID_TYPE_FILTERS, true)) {
            $typeFilter = 'all';
        }

        $wantedPage = max(1, (int) ($options['wanted_page'] ?? 1));
        $forceRefresh = (bool) ($options['refresh'] ?? false);

        // Candidate connections for this tab (used for instance filter pills).
        $tabConnections = $activeTab === 'overview'
            ? $enabled
            : array_values(array_filter($enabled, static fn (ArrConnection $c): bool => $c->serviceType === $activeTab));

        $requestedInstance = trim((string) ($options['instance'] ?? ''));
        $activeInstance = '';
        $selectedConnections = $tabConnections;
        if ($requestedInstance !== '') {
            foreach ($tabConnections as $conn) {
                if ($conn->id === $requestedInstance) {
                    $activeInstance = $conn->id;
                    $selectedConnections = [$conn];
                    break;
                }
            }
        }

        $windowStart = $now->setTime(0, 0);
        $windowEnd = $windowStart->modify('+' . $range . ' days')->modify('-1 second');
        // Radarr release dates refer to a day, independent of the viewer's time zone.
        $movieStart = new DateTimeImmutable($windowStart->format('Y-m-d'), $utc);
        $movieEnd = new DateTimeImmutable($windowEnd->format('Y-m-d 23:59:59'), $utc);
        $unavailable = array_fill_keys(['queue', 'health', 'calendar', 'summary', 'diskSpace', 'wanted'], false);
        $queueTotal = 0;
        $queuePartial = false;

        $allCalendar = [];
        $allQueue = [];
        $allHealth = [];
        $allDiskSpace = [];
        $errors = [];
        $tabBadges = [
            ArrConnection::SERVICE_SONARR => ['warnings' => 0, 'errors' => 0, 'queue' => 0],
            ArrConnection::SERVICE_RADARR => ['warnings' => 0, 'errors' => 0, 'queue' => 0],
        ];
        $queuedItemKeys = [];
        $externalLinks = [];

        $sonarrMissingTotal = 0;
        $radarrMissingTotal = 0;
        $sonarrSeriesTotal = 0;
        $radarrMoviesTotal = 0;
        $summaryList = [];
        $wantedResult = ['totalRecords' => 0, 'groups' => []];
        $pages = is_array($options['wanted_pages'] ?? null) ? $options['wanted_pages'] : [];

        $selectedIds = [];
        foreach ($selectedConnections as $c) {
            $selectedIds[$c->id] = true;
            $externalLinks[] = [
                'id' => $c->id,
                'serviceType' => $c->serviceType,
                'displayName' => $c->displayName,
                'url' => $c->browserBaseUrl(),
                'queueUrl' => $c->queueUrl(),
                'calendarUrl' => $c->calendarUrl(),
                'wantedUrl' => $c->wantedUrl(),
            ];
        }

        // Collect lightweight queue + health across enabled connections so tab warning dots stay accurate.
        foreach ($enabled as $connection) {
            $client = null;
            $getClient = function () use (&$client, $connection): BaseArrClient {
                if (!$client instanceof BaseArrClient) {
                    $client = ($this->clientFactory)($connection);
                }

                return $client;
            };

            $isSelected = isset($selectedIds[$connection->id]);
            $instanceErrors = [];
            $queueKnown = false;
            $badgeUnavailable = false;

            // Queue
            try {
                $queueData = $this->cache->remember(
                    $connection,
                    'queue-v2',
                    ArrCache::TTL_QUEUE,
                    static fn (): array => $getClient()->queueSnapshot(),
                    $forceRefresh && $isSelected,
                );
                $queueKnown = $queueData['complete'];
                $badgeUnavailable = !$queueKnown;
                if ($isSelected) {
                    $queueTotal += $queueData['totalRecords'];
                    $queuePartial = $queuePartial || !$queueKnown;
                }
                $tabBadges[$connection->serviceType]['queue'] += $queueData['totalRecords'];
                foreach ($queueData['records'] as $item) {
                    $severity = (string) ($item['severity'] ?? 'active');
                    if ($severity === 'error') {
                        $tabBadges[$connection->serviceType]['errors']++;
                    } elseif ($severity === 'warning') {
                        $tabBadges[$connection->serviceType]['warnings']++;
                    }
                    $itemId = (int) ($item['itemId'] ?? 0);
                    if ($itemId > 0) {
                        $queuedItemKeys[$connection->id . ':' . $itemId] = true;
                    }
                    if ($isSelected) {
                        $allQueue[] = $item + [
                            'connectionId' => $connection->id,
                            'instanceName' => $connection->displayName,
                            'serviceType' => $connection->serviceType,
                            'externalQueueUrl' => $connection->queueUrl(),
                            'externalItemUrl' => $connection->itemUrl((string) ($item['slug'] ?? '')),
                        ];
                    }
                }
            } catch (ArrApiException $e) {
                $badgeUnavailable = true;
                if ($isSelected) {
                    $unavailable['queue'] = true;
                    $instanceErrors[] = $e->reason;
                }
            }

            // Health
            try {
                /** @var list<array{source: string, type: string, message: string, wikiUrl: string}> $healthData */
                $healthData = $this->cache->remember(
                    $connection,
                    'health',
                    ArrCache::TTL_HEALTH,
                    static fn (): array => $getClient()->health(),
                    $forceRefresh && $isSelected,
                );
                foreach ($healthData as $notice) {
                    if ($notice['type'] === 'error') {
                        $tabBadges[$connection->serviceType]['errors']++;
                    } elseif ($notice['type'] === 'warning') {
                        $tabBadges[$connection->serviceType]['warnings']++;
                    }
                    if ($isSelected) {
                        $allHealth[] = $notice + [
                            'connectionId' => $connection->id,
                            'instanceName' => $connection->displayName,
                            'serviceType' => $connection->serviceType,
                            'externalUrl' => $connection->browserBaseUrl() . '/system/status',
                        ];
                    }
                }
            } catch (ArrApiException $e) {
                $badgeUnavailable = true;
                if ($isSelected) {
                    $unavailable['health'] = true;
                    $instanceErrors[] = $e->reason;
                }
            }

            if ($badgeUnavailable) {
                $tabBadges[$connection->serviceType]['errors']++;
            }
            if (!$isSelected) {
                continue;
            }

            // If both queue and health failed, surface error and skip further timeouts on this unreachable instance.
            if (count($instanceErrors) === 2 && in_array($instanceErrors[0], [ArrApiException::REASON_UNREACHABLE, ArrApiException::REASON_TIMEOUT, ArrApiException::REASON_UNAUTHORIZED], true)) {
                $unavailable = array_fill_keys(array_keys($unavailable), true);
                if ($activeTab !== 'overview') {
                    $wantedResult['groups'][] = [
                        'connectionId' => $connection->id,
                        'instanceName' => $connection->displayName,
                        'unavailable' => true,
                    ];
                }
                $errors[] = [
                    'connectionId' => $connection->id,
                    'instanceName' => $connection->displayName,
                    'serviceType' => $connection->serviceType,
                    'reason' => $instanceErrors[0],
                ];
                continue;
            }

            // Calendar
            try {
                [$start, $end] = $connection->serviceType === ArrConnection::SERVICE_RADARR
                    ? [$movieStart, $movieEnd]
                    : [$windowStart, $windowEnd];
                $calSlice = 'calendar-v2-' . $start->getTimestamp() . '-' . $end->getTimestamp();
                /** @var list<array<string, mixed>> $calData */
                $calData = $this->cache->remember(
                    $connection,
                    $calSlice,
                    ArrCache::TTL_CALENDAR,
                    static fn (): array => $getClient()->calendar($start, $end),
                    $forceRefresh,
                );
                foreach ($calData as $entry) {
                    $item = self::enrichCalendarItem($connection, $entry, $now, $queuedItemKeys, $queueKnown);
                    if ($item['day'] >= $windowStart->format('Y-m-d') && $item['day'] <= $windowEnd->format('Y-m-d')) {
                        $allCalendar[] = $item;
                    }
                }
            } catch (ArrApiException $e) {
                $unavailable['calendar'] = true;
                $instanceErrors[] = $e->reason;
            }

            // Summary counts (used for metrics on all tabs, full breakdown on Sonarr/Radarr tabs)
            try {
                /** @var array<string, mixed> $summary */
                $summary = $this->cache->remember(
                    $connection,
                    'summary',
                    ArrCache::TTL_SUMMARY,
                    static fn (): array => $getClient()->librarySummary(),
                    $forceRefresh,
                );
                $summaryList[] = $summary + ['serviceType' => $connection->serviceType, 'instanceName' => $connection->displayName];
                if ($summary['unavailable'] ?? false) {
                    $unavailable['summary'] = true;
                    $instanceErrors[] = ArrApiException::REASON_API_ERROR;
                } else {
                    if ($connection->serviceType === ArrConnection::SERVICE_SONARR) {
                        $sonarrSeriesTotal += (int) ($summary['total'] ?? 0);
                        $sonarrMissingTotal += (int) ($summary['missingEpisodes'] ?? 0);
                    } else {
                        $radarrMoviesTotal += (int) ($summary['total'] ?? 0);
                        $radarrMissingTotal += (int) ($summary['missing'] ?? 0);
                    }
                }
            } catch (ArrApiException $e) {
                $unavailable['summary'] = true;
                $instanceErrors[] = $e->reason;
                $summaryList[] = ['unavailable' => true, 'serviceType' => $connection->serviceType, 'instanceName' => $connection->displayName];
            }

            // Disk space & Wanted / Missing on dedicated app tabs
            if ($activeTab !== 'overview') {
                try {
                    /** @var list<array{path: string, label: string, freeSpace: int, totalSpace: int, usedPct: float}> $disks */
                    $disks = $this->cache->remember(
                        $connection,
                        'diskspace',
                        ArrCache::TTL_DISK,
                        static fn (): array => $getClient()->diskSpace(),
                        $forceRefresh,
                    );
                    foreach ($disks as $disk) {
                        $allDiskSpace[] = $disk + [
                            'connectionId' => $connection->id,
                            'instanceName' => $connection->displayName,
                        ];
                    }
                } catch (ArrApiException $e) {
                    $unavailable['diskSpace'] = true;
                    $instanceErrors[] = $e->reason;
                }

                $page = max(1, (int) ($pages[$connection->id] ?? $wantedPage));
                $group = ['connectionId' => $connection->id, 'instanceName' => $connection->displayName];
                try {
                    $fetchPage = fn (int $number): array => $this->cache->remember(
                        $connection,
                        'wanted-v2-p' . $number,
                        ArrCache::TTL_WANTED,
                        static fn (): array => $getClient()->wantedMissing($number, self::WANTED_PAGE_SIZE),
                        $forceRefresh,
                    );
                    $wanted = $fetchPage($page);
                    $lastPage = max(1, (int) ceil($wanted['totalRecords'] / max(1, $wanted['pageSize'])));
                    if ($page > $lastPage) {
                        $wanted = $fetchPage($lastPage);
                    }
                    $wantedResult['totalRecords'] += $wanted['totalRecords'];
                    $group['page'] = $wanted['page'];
                    $group['totalRecords'] = $wanted['totalRecords'];
                    $group['totalPages'] = max(1, (int) ceil($wanted['totalRecords'] / max(1, $wanted['pageSize'])));
                    $group['records'] = [];
                    foreach ($wanted['records'] as $rec) {
                        $posterPath = $rec['posterPath'] ?? null;
                        $id = (int) ($rec['id'] ?? 0);
                        $queued = isset($queuedItemKeys[$connection->id . ':' . $id]);
                        $group['records'][] = $rec + [
                            'connectionId' => $connection->id,
                            'revision' => $connection->configRevision,
                            'serviceType' => $connection->serviceType,
                            'posterUrl' => is_string($posterPath)
                                ? '/api/arrs-poster.php?connection=' . rawurlencode($connection->id) . '&path=' . rawurlencode($posterPath)
                                : null,
                            'externalItemUrl' => $connection->itemUrl((string) ($rec['slug'] ?? '')),
                            'queued' => $queued,
                            'searchable' => $queueKnown && !$queued && $id > 0 && ($rec['monitored'] ?? false),
                        ];
                    }
                } catch (ArrApiException $e) {
                    $group['unavailable'] = true;
                    $unavailable['wanted'] = true;
                    $instanceErrors[] = $e->reason;
                }
                $wantedResult['groups'][] = $group;
            }

            if ($instanceErrors !== []) {
                if (!$badgeUnavailable) {
                    $tabBadges[$connection->serviceType]['errors']++;
                }
                $errors[] = [
                    'connectionId' => $connection->id,
                    'instanceName' => $connection->displayName,
                    'serviceType' => $connection->serviceType,
                    'reason' => $instanceErrors[0],
                ];
            }
        }

        // Apply Overview typeFilter and calendarFilter
        $filteredCalendar = array_values(array_filter(
            $allCalendar,
            static function (array $item) use ($typeFilter, $calendarFilter): bool {
                if ($typeFilter !== 'all' && $item['serviceType'] !== $typeFilter) {
                    return false;
                }
                if ($calendarFilter === 'downloaded') {
                    return $item['status'] === 'downloaded';
                }
                if ($calendarFilter === 'waiting') {
                    return $item['status'] !== 'downloaded';
                }

                return true;
            },
        ));

        usort($filteredCalendar, static fn (array $a, array $b): int =>
            strcmp($a['day'], $b['day'])
            ?: strcmp((string) $a['dateUtc'], (string) $b['dateUtc'])
            ?: strcmp((string) $a['serviceType'], (string) $b['serviceType'])
            ?: strcasecmp((string) $a['title'], (string) $b['title']));

        // Sort queue: errors first, then warnings, then active transfers.
        $severityRank = ['error' => 0, 'warning' => 1, 'active' => 2];
        usort($allQueue, static fn (array $a, array $b): int =>
            ($severityRank[(string) $a['severity']] ?? 3) <=> ($severityRank[(string) $b['severity']] ?? 3)
            ?: strcasecmp((string) $a['title'], (string) $b['title']));

        // Build summary roll-up for active tab
        $aggregatedSummary = null;
        if ($activeTab === ArrConnection::SERVICE_SONARR) {
            $aggregatedSummary = self::mergeSonarrSummaries($summaryList);
        } elseif ($activeTab === ArrConnection::SERVICE_RADARR) {
            $aggregatedSummary = self::mergeRadarrSummaries($summaryList);
        }

        // Sort health: errors first, then warnings, then notices.
        $healthRank = ['error' => 0, 'warning' => 1, 'notice' => 2];
        usort($allHealth, static fn (array $a, array $b): int =>
            ($healthRank[$a['type']] ?? 3) <=> ($healthRank[$b['type']] ?? 3));

        $queueErrors = in_array('error', array_column($allQueue, 'severity'), true);
        $queueWarnings = in_array('warning', array_column($allQueue, 'severity'), true);
        $healthErrors = $errors !== [] || in_array('error', array_column($allHealth, 'type'), true);
        $healthIssueCount = count($allHealth) + count($errors);
        $missing = $sonarrMissingTotal + $radarrMissingTotal;
        $metrics = [];
        if ($activeTab !== 'overview') {
            $sonarr = $activeTab === ArrConnection::SERVICE_SONARR;
            $metrics[] = ['key' => $sonarr ? 'series' : 'movies', 'value' => $sonarrSeriesTotal + $radarrMoviesTotal, 'tone' => $sonarr ? 'blue' : 'amber'];
        }
        $metrics[] = ['key' => 'upcoming', 'value' => count($allCalendar), 'tone' => 'purple'];
        $queueMetric = ['key' => 'queue', 'value' => $queueTotal, 'tone' => $queueErrors ? 'red' : ($queueWarnings || $queuePartial ? 'amber' : 'blue')];
        $missingMetric = ['key' => 'missing', 'value' => $missing, 'tone' => $missing > 0 ? 'amber' : 'green'];
        if ($activeTab === 'overview') {
            $metrics[] = $queueMetric;
            $metrics[] = $missingMetric;
            $metrics[] = ['key' => 'health', 'value' => $healthIssueCount, 'tone' => $healthErrors ? 'red' : ($healthIssueCount > 0 ? 'amber' : 'green')];
        } else {
            $metrics[] = $missingMetric;
            $metrics[] = $queueMetric;
        }
        foreach ($metrics as $index => $metric) {
            $section = match ($metric['key']) {
                'upcoming' => 'calendar',
                'series', 'movies', 'missing' => 'summary',
                default => $metric['key'],
            };
            if ($unavailable[$section]) {
                $metrics[$index]['value'] = null;
                $metrics[$index]['tone'] = 'red';
            }
        }

        $instanceOptions = $activeTab === 'overview'
            ? []
            : array_map(static fn (ArrConnection $conn): array => [
                'id' => $conn->id,
                'displayName' => $conn->displayName,
                'serviceType' => $conn->serviceType,
            ], $tabConnections);

        return [
            'configured' => true,
            'today' => $now->format('Y-m-d'),
            'timezone' => $now->getTimezone()->getName(),
            'unavailable' => $unavailable,
            'queueTotal' => $queueTotal,
            'queuePartial' => $queuePartial,
            'generatedAtUtc' => $nowUtc->format('Y-m-d\TH:i:s\Z'),
            'tabs' => [
                'showTabs' => $showTabs,
                'availableTypes' => $availableTypes,
                'activeTab' => $activeTab,
                'badges' => $tabBadges,
            ],
            'instances' => $instanceOptions,
            'activeInstance' => $activeInstance,
            'filters' => [
                'range' => $range,
                'calendarFilter' => $calendarFilter,
                'typeFilter' => $typeFilter,
            ],
            'metrics' => $metrics,
            'calendar' => $filteredCalendar,
            'calendarTotal' => count($allCalendar),
            'queue' => $allQueue,
            'health' => $allHealth,
            'diskSpace' => $allDiskSpace,
            'summary' => $aggregatedSummary,
            'wanted' => $activeTab === 'overview' ? null : $wantedResult,
            'errors' => $errors,
            'externalLinks' => $externalLinks,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, true> $queuedItemKeys
     * @return array<string, mixed>
     */
    private static function enrichCalendarItem(
        ArrConnection $connection,
        array $entry,
        DateTimeImmutable $now,
        array $queuedItemKeys,
        bool $queueKnown,
    ): array {
        $isSonarr = $connection->serviceType === ArrConnection::SERVICE_SONARR;
        $itemId = (int) ($entry['id'] ?? 0);
        $dateUtc = (string) ($isSonarr ? ($entry['airDateUtc'] ?? '') : ($entry['releaseDateUtc'] ?? ''));
        $hasFile = (bool) ($entry['hasFile'] ?? false);
        $queued = $itemId > 0 && isset($queuedItemKeys[$connection->id . ':' . $itemId]);
        $date = new DateTimeImmutable($dateUtc);
        $day = ($isSonarr ? $date->setTimezone($now->getTimezone()) : $date)->format('Y-m-d');
        $today = $now->format('Y-m-d');
        $isPast = $isSonarr ? $date <= $now : $day <= $today;

        if ($hasFile) {
            $status = 'downloaded';
        } elseif ($queued) {
            $status = 'queued';
        } elseif ($isPast && ($isSonarr || (bool) ($entry['isAvailable'] ?? false))) {
            $status = 'missing';
        } elseif ($day === $today) {
            $status = 'airing';
        } else {
            $status = 'upcoming';
        }

        $posterPath = is_string($entry['posterPath'] ?? null) ? $entry['posterPath'] : null;
        $slug = (string) ($isSonarr ? ($entry['seriesSlug'] ?? '') : ($entry['slug'] ?? ''));

        return [
            'id' => $itemId,
            'day' => $day,
            'revision' => $connection->configRevision,
            'connectionId' => $connection->id,
            'instanceName' => $connection->displayName,
            'serviceType' => $connection->serviceType,
            'title' => (string) ($isSonarr ? ($entry['seriesTitle'] ?? '') : ($entry['title'] ?? '')),
            'subtitle' => (string) ($isSonarr ? ($entry['episodeTitle'] ?? '') : ((int) ($entry['year'] ?? 0) > 0 ? (string) $entry['year'] : '')),
            'episodeLabel' => $isSonarr ? (string) ($entry['episodeLabel'] ?? '') : '',
            'releaseType' => $isSonarr ? 'episode' : (string) ($entry['releaseType'] ?? 'digital'),
            'dateUtc' => $dateUtc,
            'status' => $status,
            'hasFile' => $hasFile,
            'queued' => $queued,
            'searchable' => $queueKnown && $status === 'missing' && $itemId > 0 && ($entry['monitored'] ?? false),
            'posterUrl' => $posterPath !== null
                ? '/api/arrs-poster.php?connection=' . rawurlencode($connection->id) . '&path=' . rawurlencode($posterPath)
                : null,
            'externalItemUrl' => $connection->itemUrl($slug),
        ];
    }

    /**
     * @param list<array<string, mixed>> $summaries
     * @return array<string, mixed>
     */
    private static function mergeSonarrSummaries(array $summaries): array
    {
        $available = array_filter($summaries, static fn (array $s): bool => !($s['unavailable'] ?? false));
        if ($available === []) {
            return ['serviceType' => 'sonarr', 'unavailable' => true];
        }

        $out = [
            'serviceType' => 'sonarr',
            'unavailable' => false,
            'total' => 0,
            'monitored' => 0,
            'unmonitored' => 0,
            'continuing' => 0,
            'ended' => 0,
            'upcoming' => 0,
            'complete' => 0,
            'missingSeries' => 0,
            'episodeCount' => 0,
            'episodeFileCount' => 0,
            'missingEpisodes' => 0,
            'sizeOnDisk' => 0,
        ];
        foreach ($available as $s) {
            foreach (['total', 'monitored', 'unmonitored', 'continuing', 'ended', 'upcoming', 'complete', 'missingSeries', 'episodeCount', 'episodeFileCount', 'missingEpisodes', 'sizeOnDisk'] as $field) {
                $out[$field] += (int) ($s[$field] ?? 0);
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $summaries
     * @return array<string, mixed>
     */
    private static function mergeRadarrSummaries(array $summaries): array
    {
        $available = array_filter($summaries, static fn (array $s): bool => !($s['unavailable'] ?? false));
        if ($available === []) {
            return ['serviceType' => 'radarr', 'unavailable' => true];
        }

        $out = [
            'serviceType' => 'radarr',
            'unavailable' => false,
            'total' => 0,
            'monitored' => 0,
            'unmonitored' => 0,
            'downloaded' => 0,
            'missing' => 0,
            'inCinemas' => 0,
            'announced' => 0,
            'sizeOnDisk' => 0,
        ];
        foreach ($available as $s) {
            foreach (['total', 'monitored', 'unmonitored', 'downloaded', 'missing', 'inCinemas', 'announced', 'sizeOnDisk'] as $field) {
                $out[$field] += (int) ($s[$field] ?? 0);
            }
        }

        return $out;
    }
}
