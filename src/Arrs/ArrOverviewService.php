<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

use DateTimeImmutable;
use DateTimeZone;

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
    public function build(array $options = []): array
    {
        $enabled = $this->repository->enabled();
        $availableTypes = $this->repository->enabledTypes();
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));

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
                    'wantedPage' => 1,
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

        // Start slightly behind "now" (start of yesterday UTC) so aired-today / missed-yesterday items stay visible.
        $windowStart = $nowUtc->setTime(0, 0)->modify('-1 day');
        $windowEnd = $nowUtc->setTime(23, 59, 59)->modify('+' . $range . ' days');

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
        $wantedResult = [
            'page' => $wantedPage,
            'pageSize' => self::WANTED_PAGE_SIZE,
            'totalRecords' => 0,
            'totalPages' => 1,
            'records' => [],
        ];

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

            // Queue
            try {
                /** @var array{totalRecords: int, records: list<array<string, mixed>>} $queueData */
                $queueData = $this->cache->remember(
                    $connection,
                    'queue',
                    ArrCache::TTL_QUEUE,
                    static fn (): array => $getClient()->queue(1, 50),
                    $forceRefresh && $isSelected,
                );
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
                if ($isSelected) {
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
                if ($isSelected && $instanceErrors === []) {
                    $instanceErrors[] = $e->reason;
                }
            }

            if (!$isSelected) {
                continue;
            }

            // If both queue and health failed, surface error and skip further timeouts on this unreachable instance.
            if (count($instanceErrors) > 0 && in_array($instanceErrors[0], [ArrApiException::REASON_UNREACHABLE, ArrApiException::REASON_TIMEOUT, ArrApiException::REASON_UNAUTHORIZED], true)) {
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
                $calSlice = 'calendar-' . $range . '-' . $windowStart->format('Ymd');
                /** @var list<array<string, mixed>> $calData */
                $calData = $this->cache->remember(
                    $connection,
                    $calSlice,
                    ArrCache::TTL_CALENDAR,
                    static fn (): array => $getClient()->calendar($windowStart, $windowEnd),
                    $forceRefresh,
                );
                foreach ($calData as $entry) {
                    $item = self::enrichCalendarItem($connection, $entry, $nowUtc, $queuedItemKeys);
                    $allCalendar[] = $item;
                }
            } catch (ArrApiException $e) {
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
                if (!($summary['unavailable'] ?? false)) {
                    if ($connection->serviceType === ArrConnection::SERVICE_SONARR) {
                        $sonarrSeriesTotal += (int) ($summary['total'] ?? 0);
                        $sonarrMissingTotal += (int) ($summary['missingEpisodes'] ?? 0);
                    } else {
                        $radarrMoviesTotal += (int) ($summary['total'] ?? 0);
                        $radarrMissingTotal += (int) ($summary['missing'] ?? 0);
                    }
                }
            } catch (ArrApiException) {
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
                } catch (ArrApiException) {
                    // Non-fatal
                }

                // Fetch wanted/missing for the first selected connection (or chosen instance)
                if ($wantedResult['totalRecords'] === 0 || count($selectedConnections) === 1) {
                    try {
                        $wantedSlice = 'wanted-p' . $wantedPage;
                        /** @var array{page: int, pageSize: int, totalRecords: int, records: list<array<string, mixed>>} $wanted */
                        $wanted = $this->cache->remember(
                            $connection,
                            $wantedSlice,
                            ArrCache::TTL_WANTED,
                            static fn (): array => $getClient()->wantedMissing($wantedPage, self::WANTED_PAGE_SIZE),
                            $forceRefresh,
                        );
                        $totalRecs = $wanted['totalRecords'];
                        $pageSize = max(1, $wanted['pageSize']);
                        $wantedResult['page'] = $wanted['page'];
                        $wantedResult['pageSize'] = $pageSize;
                        $wantedResult['totalRecords'] += $totalRecs;
                        foreach ($wanted['records'] as $rec) {
                            $posterPath = is_string($rec['posterPath'] ?? null) ? $rec['posterPath'] : null;
                            $wantedResult['records'][] = $rec + [
                                'connectionId' => $connection->id,
                                'instanceName' => $connection->displayName,
                                'serviceType' => $connection->serviceType,
                                'posterUrl' => $posterPath !== null
                                    ? '/api/arrs-poster.php?connection=' . rawurlencode($connection->id) . '&path=' . rawurlencode($posterPath)
                                    : null,
                                'externalItemUrl' => $connection->itemUrl((string) ($rec['slug'] ?? '')),
                                'queued' => isset($queuedItemKeys[$connection->id . ':' . (int) ($rec['id'] ?? 0)]),
                            ];
                        }
                    } catch (ArrApiException) {
                        // Non-fatal
                    }
                }
            }

            if ($instanceErrors !== []) {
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
            strcmp((string) $a['dateUtc'], (string) $b['dateUtc'])
            ?: strcmp((string) $a['serviceType'], (string) $b['serviceType'])
            ?: strcasecmp((string) $a['title'], (string) $b['title']));

        // Sort queue: errors first, then warnings, then active transfers.
        $severityRank = ['error' => 0, 'warning' => 1, 'active' => 2];
        usort($allQueue, static fn (array $a, array $b): int =>
            ($severityRank[(string) $a['severity']] ?? 3) <=> ($severityRank[(string) $b['severity']] ?? 3)
            ?: strcasecmp((string) $a['title'], (string) $b['title']));

        $wantedResult['totalPages'] = max(1, (int) ceil($wantedResult['totalRecords'] / max(1, $wantedResult['pageSize'])));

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

        $queueWarningCount = count(array_filter($allQueue, static fn (array $q): bool => $q['severity'] === 'error' || $q['severity'] === 'warning'));
        $healthIssueCount = count(array_filter($allHealth, static fn (array $h): bool => $h['type'] === 'error' || $h['type'] === 'warning'));

        $metrics = $activeTab === ArrConnection::SERVICE_SONARR
            ? [
                ['key' => 'series', 'value' => $sonarrSeriesTotal, 'tone' => 'blue'],
                ['key' => 'upcoming', 'value' => count($allCalendar), 'tone' => 'purple'],
                ['key' => 'missing', 'value' => $sonarrMissingTotal, 'tone' => $sonarrMissingTotal > 0 ? 'amber' : 'green'],
                ['key' => 'queue', 'value' => count($allQueue), 'tone' => $queueWarningCount > 0 ? 'red' : 'blue'],
            ]
            : ($activeTab === ArrConnection::SERVICE_RADARR
                ? [
                    ['key' => 'movies', 'value' => $radarrMoviesTotal, 'tone' => 'amber'],
                    ['key' => 'upcoming', 'value' => count($allCalendar), 'tone' => 'purple'],
                    ['key' => 'missing', 'value' => $radarrMissingTotal, 'tone' => $radarrMissingTotal > 0 ? 'amber' : 'green'],
                    ['key' => 'queue', 'value' => count($allQueue), 'tone' => $queueWarningCount > 0 ? 'red' : 'blue'],
                ]
                : [
                    ['key' => 'upcoming', 'value' => count($allCalendar), 'tone' => 'purple'],
                    ['key' => 'queue', 'value' => count($allQueue), 'tone' => $queueWarningCount > 0 ? 'red' : 'blue'],
                    ['key' => 'missing', 'value' => $sonarrMissingTotal + $radarrMissingTotal, 'tone' => ($sonarrMissingTotal + $radarrMissingTotal) > 0 ? 'amber' : 'green'],
                    ['key' => 'health', 'value' => $healthIssueCount, 'tone' => $healthIssueCount > 0 ? 'amber' : 'green'],
                ]);

        $instanceOptions = $activeTab === 'overview'
            ? []
            : array_map(static fn (ArrConnection $conn): array => [
                'id' => $conn->id,
                'displayName' => $conn->displayName,
                'serviceType' => $conn->serviceType,
            ], $tabConnections);

        return [
            'configured' => true,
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
                'wantedPage' => $wantedPage,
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
        DateTimeImmutable $nowUtc,
        array $queuedItemKeys,
    ): array {
        $isSonarr = $connection->serviceType === ArrConnection::SERVICE_SONARR;
        $itemId = (int) ($entry['id'] ?? 0);
        $dateUtc = (string) ($isSonarr ? ($entry['airDateUtc'] ?? '') : ($entry['releaseDateUtc'] ?? ''));
        $hasFile = (bool) ($entry['hasFile'] ?? false);
        $queued = $itemId > 0 && isset($queuedItemKeys[$connection->id . ':' . $itemId]);
        $isPast = false;
        $isTodayUtc = false;
        if ($dateUtc !== '') {
            try {
                $dt = new DateTimeImmutable($dateUtc);
                $isPast = $dt < $nowUtc;
                $isTodayUtc = $dt->format('Y-m-d') === $nowUtc->format('Y-m-d');
            } catch (\Throwable) {
                $isPast = false;
            }
        }

        if ($hasFile) {
            $status = 'downloaded';
        } elseif ($queued) {
            $status = 'queued';
        } elseif ($isPast && ($isSonarr || (bool) ($entry['isAvailable'] ?? false))) {
            $status = 'missing';
        } elseif ($isTodayUtc) {
            $status = 'airing';
        } else {
            $status = 'upcoming';
        }

        $posterPath = is_string($entry['posterPath'] ?? null) ? $entry['posterPath'] : null;
        $slug = (string) ($isSonarr ? ($entry['seriesSlug'] ?? '') : ($entry['slug'] ?? ''));

        return [
            'id' => $itemId,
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
            'searchable' => !$hasFile && !$queued && $itemId > 0,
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
