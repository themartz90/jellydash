<?php

declare(strict_types=1);

use Mk\Framework\Arrs\ArrApiException;
use Mk\Framework\Arrs\ArrCache;
use Mk\Framework\Arrs\ArrConnection;
use Mk\Framework\Arrs\ArrConnectionInput;
use Mk\Framework\Arrs\ArrConnectionRepository;
use Mk\Framework\Arrs\ArrHttpRequest;
use Mk\Framework\Arrs\ArrHttpResponse;
use Mk\Framework\Arrs\ArrOverviewService;
use Mk\Framework\Arrs\ArrTransport;
use Mk\Framework\Arrs\BaseArrClient;
use Mk\Framework\Arrs\RadarrClient;
use Mk\Framework\Arrs\SonarrClient;
use Mk\Framework\Database;
use Mk\Framework\DatabaseSchemaInitializer;
use PHPUnit\Framework\TestCase;

final class ArrOverviewServiceTest extends TestCase
{
    public function testLocalWeekAndIndependentWantedPagesSurviveHealthOutage(): void
    {
        $db = Database::sqlite(':memory:');
        DatabaseSchemaInitializer::initialize($db);
        $repo = new ArrConnectionRepository($db);
        $a = $repo->create(ArrConnectionInput::validate('sonarr', 'A', 'http://home', '', true, true, 'k'));
        $repo->create(ArrConnectionInput::validate('sonarr', 'B', 'http://anime', '', true, true, 'k'));
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);
                $data = match (parse_url($request->url, PHP_URL_PATH)) {
                    '/api/v3/health' => throw new ArrApiException(ArrApiException::REASON_TIMEOUT),
                    '/api/v3/queue' => ['totalRecords' => 101, 'records' => $query['page'] === '1'
                        ? array_map(static fn ($id) => ['id' => $id, 'episodeId' => 55], range(1, 100))
                        : [['id' => 101, 'episodeId' => 2, 'trackedDownloadStatus' => 'warning']]],
                    '/api/v3/calendar' => array_map(static fn ($date, $id) => [
                        'series' => ['title' => 'Test'], 'id' => $id, 'monitored' => true, 'airDateUtc' => $date,
                    ], ['2026-03-27T22:59:59Z', '2026-03-27T23:00:00Z', '2026-03-28T01:00:00Z',
                        '2026-04-03T21:59:59Z', '2026-04-03T22:00:00Z'], [0, 1, 2, 3, 4]),
                    '/api/v3/wanted/missing' => ['page' => (int) $query['page'], 'pageSize' => 15,
                        'totalRecords' => parse_url($request->url, PHP_URL_HOST) === 'home' ? 17 : 4,
                        'records' => [['id' => 2, 'series' => ['title' => 'Test']]]],
                    default => [],
                };

                return new ArrHttpResponse(200, json_encode($data, JSON_THROW_ON_ERROR));
            }
        };
        $service = new ArrOverviewService($repo, new ArrCache(''), static fn (ArrConnection $c) =>
            new SonarrClient($c->endpoint, 'k', true, $transport));
        $now = new DateTimeImmutable('2026-03-28 03:30', new DateTimeZone('Europe/Prague'));
        $result = $service->build(['range' => 7, 'wanted_pages' => [$a->id => 3]], $now);
        self::assertSame([1, 1, 2, 2, 3, 3], array_column($result['calendar'], 'id'));
        self::assertSame('2026-03-28', $result['calendar'][0]['day']);
        self::assertSame([true, true, false, false, false, false], array_column($result['calendar'], 'searchable'));
        self::assertSame('queued', $result['calendar'][2]['status']);
        self::assertTrue($result['unavailable']['health']);
        self::assertSame(202, array_column($result['metrics'], 'value', 'key')['queue']);
        self::assertSame(2, $result['tabs']['badges']['sonarr']['warnings']);
        self::assertSame(21, $result['wanted']['totalRecords']);
        self::assertSame(['A' => 2, 'B' => 1], array_column($result['wanted']['groups'], 'page', 'instanceName'));
    }

    public function testMovieReleaseDayIsIndependentOfTimeZoneAndMissingQueueBlocksSearch(): void
    {
        $db = Database::sqlite(':memory:');
        DatabaseSchemaInitializer::initialize($db);
        $repo = new ArrConnectionRepository($db);
        $repo->create(ArrConnectionInput::validate('radarr', 'Films', 'http://films', '', true, true, 'k'));
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $data = match (parse_url($request->url, PHP_URL_PATH)) {
                    '/api/v3/calendar' => [
                        ['id' => 1, 'title' => 'Today', 'digitalRelease' => '2026-04-04', 'isAvailable' => true],
                        ['id' => 2, 'title' => 'Tomorrow', 'digitalRelease' => '2026-04-05T00:00:00Z'],
                    ],
                    '/api/v3/queue', '/api/v3/wanted/missing' => throw new ArrApiException(ArrApiException::REASON_TIMEOUT),
                    default => [],
                };

                return new ArrHttpResponse(200, json_encode($data, JSON_THROW_ON_ERROR));
            }
        };
        $service = new ArrOverviewService($repo, new ArrCache(''), static fn (ArrConnection $c) =>
            new RadarrClient($c->endpoint, 'k', true, $transport));
        $now = new DateTimeImmutable('2026-04-04 23:30', new DateTimeZone('America/Los_Angeles'));
        $result = $service->build([], $now);
        self::assertSame(['2026-04-04', '2026-04-05'], array_column($result['calendar'], 'day'));
        self::assertSame(['missing', 'upcoming'], array_column($result['calendar'], 'status'));
        self::assertSame([false, false], array_column($result['calendar'], 'searchable'));
        self::assertTrue($result['wanted']['groups'][0]['unavailable']);
        self::assertNull(array_column($result['metrics'], 'value', 'key')['queue']);
        self::assertSame(1, $result['tabs']['badges']['radarr']['errors']);
    }

    public function testSingleInstanceHidesTabsAndDualHandlesPartialOutage(): void
    {
        $db = Database::sqlite(':memory:');
        DatabaseSchemaInitializer::initialize($db);
        $repo = new ArrConnectionRepository($db);
        $cacheDir = sys_get_temp_dir() . '/jellydash-arr-cache-' . bin2hex(random_bytes(4));
        $cache = new ArrCache($cacheDir);

        $repo->create(ArrConnectionInput::validate('sonarr', 'Sonarr', 'http://sonarr:8989', '', true, true, 's-key'));

        $okTransport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $path = parse_url($request->url, PHP_URL_PATH);
                $data = match ($path) {
                    '/api/v3/queue' => ['totalRecords' => 0, 'records' => []],
                    '/api/v3/health' => [],
                    '/api/v3/calendar' => [],
                    '/api/v3/series' => [],
                    '/api/v3/diskspace' => [],
                    '/api/v3/wanted/missing' => ['page' => 1, 'pageSize' => 15, 'totalRecords' => 0, 'records' => []],
                    default => [],
                };

                return new ArrHttpResponse(200, json_encode($data, JSON_THROW_ON_ERROR));
            }
        };
        $failTransport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                throw new ArrApiException(ArrApiException::REASON_UNREACHABLE);
            }
        };

        $service = new ArrOverviewService($repo, $cache, static fn (ArrConnection $conn): BaseArrClient =>
            $conn->serviceType === 'sonarr'
                ? new SonarrClient($conn->endpoint, 'k', true, $okTransport)
                : new RadarrClient($conn->endpoint, 'k', true, $failTransport));

        $single = $service->build();
        self::assertTrue($single['configured']);
        self::assertFalse($single['tabs']['showTabs']);
        self::assertSame('sonarr', $single['tabs']['activeTab']);
        self::assertSame([], $single['errors']);

        // Add unreachable Radarr -> tabs appear and Overview still renders with partial outage banner.
        $repo->create(ArrConnectionInput::validate('radarr', 'Radarr', 'http://radarr:7878', '', true, true, 'r-key'));
        $dual = $service->build(['tab' => 'overview']);
        self::assertTrue($dual['tabs']['showTabs']);
        self::assertSame('overview', $dual['tabs']['activeTab']);
        self::assertCount(1, $dual['errors']);
        self::assertNull(array_column($dual['metrics'], 'value', 'key')['health']);
        self::assertTrue($dual['unavailable']['queue']);
        self::assertSame('unreachable', $dual['errors'][0]['reason']);

        foreach (glob($cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($cacheDir);
    }
}
