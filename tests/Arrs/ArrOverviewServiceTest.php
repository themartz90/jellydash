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
        self::assertSame('unreachable', $dual['errors'][0]['reason']);

        foreach (glob($cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($cacheDir);
    }
}
