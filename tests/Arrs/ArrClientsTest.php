<?php

declare(strict_types=1);

use Mk\Framework\Arrs\ArrApiException;
use Mk\Framework\Arrs\ArrHttpRequest;
use Mk\Framework\Arrs\ArrHttpResponse;
use Mk\Framework\Arrs\ArrTransport;
use Mk\Framework\Arrs\BaseArrClient;
use Mk\Framework\Arrs\RadarrClient;
use Mk\Framework\Arrs\SonarrClient;
use PHPUnit\Framework\TestCase;

final class ArrClientsTest extends TestCase
{
    public function testSearchChecksCurrentItemAndQueueBeforeSendingAnyCommand(): void
    {
        $transport = new class () implements ArrTransport {
            public array $item = [];
            public array $rows = [];

            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $data = match (parse_url($request->url, PHP_URL_PATH)) {
                    '/api/v3/episode/7', '/api/v3/movie/7' => $this->item,
                    '/api/v3/queue' => ['totalRecords' => count($this->rows), 'records' => $this->rows],
                    default => throw new LogicException('Unexpected command'),
                };

                return new ArrHttpResponse(200, json_encode($data, JSON_THROW_ON_ERROR));
            }
        };
        $sonarr = new SonarrClient('http://tv', 'k', true, $transport);
        $radarr = new RadarrClient('http://movies', 'k', true, $transport);
        $base = ['id' => 7, 'hasFile' => false, 'monitored' => true, 'airDateUtc' => '2020-05-04T20:00:00Z'];
        foreach ([
            [$sonarr, ['airDateUtc' => '2099-05-04T20:00:00Z'], []],
            [$sonarr, ['hasFile' => true], []],
            [$sonarr, ['monitored' => false], []],
            [$sonarr, [], [['id' => 10, 'episodeId' => 7]]],
            [$radarr, ['isAvailable' => false], []],
            [$radarr, ['isAvailable' => true], [['id' => 10, 'movieId' => 7]]],
        ] as [$client, $changes, $queue]) {
            $transport->item = $changes + $base;
            $transport->rows = $queue;
            try {
                $client->assertMissing(7);
                self::fail('Search should have been rejected.');
            } catch (ArrApiException $error) {
                self::assertSame(ArrApiException::REASON_CONFLICT, $error->reason);
            }
        }
        $transport->rows = [];
        $sonarr->assertMissing(7);
        $radarr->assertMissing(7);
    }

    public function testOverlappingQueuePagesAreIncomplete(): void
    {
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $data = ['totalRecords' => 2, 'records' => [['id' => 44, 'movieId' => 3]]];

                return new ArrHttpResponse(200, json_encode($data, JSON_THROW_ON_ERROR));
            }
        };
        $snapshot = (new RadarrClient('http://movies', 'k', true, $transport))->queueSnapshot();
        self::assertFalse($snapshot['complete']);
        self::assertCount(1, $snapshot['records']);
    }

    public function testSonarrTestConnectionRejectsRadarrMismatch(): void
    {
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                return new ArrHttpResponse(200, json_encode(['appName' => 'Radarr', 'version' => '5.10.0'], JSON_THROW_ON_ERROR));
            }
        };

        $client = new SonarrClient('http://radarr:7878', 'k', true, $transport);
        $this->expectException(ArrApiException::class);
        $client->testConnection();
    }

    public function testSonarrParsesCalendarQueueSummaryAndWanted(): void
    {
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $path = parse_url($request->url, PHP_URL_PATH);
                $body = match ($path) {
                    '/api/v3/calendar' => [[
                        'id' => 101,
                        'seriesId' => 7,
                        'title' => 'Pilot',
                        'seasonNumber' => 1,
                        'episodeNumber' => 1,
                        'airDateUtc' => '2026-12-30T20:00:00Z',
                        'hasFile' => false,
                        'monitored' => true,
                        'series' => [
                            'title' => 'Starward',
                            'titleSlug' => 'starward',
                            'images' => [['coverType' => 'poster', 'url' => '/MediaCover/7/poster.jpg?lastWrite=123']],
                        ],
                    ]],
                    '/api/v3/queue' => [
                        'totalRecords' => 1,
                        'records' => [[
                            'id' => 9,
                            'episodeId' => 101,
                            'title' => 'Starward.S01E01.1080p',
                            'status' => 'completed',
                            'trackedDownloadState' => 'importBlocked',
                            'trackedDownloadStatus' => 'warning',
                            'statusMessages' => [['title' => 'Blocked', 'messages' => ['Unable to parse file']]],
                            'size' => 1000,
                            'sizeleft' => 0,
                            'quality' => ['quality' => ['name' => 'WEBDL-1080p']],
                            'series' => ['title' => 'Starward', 'titleSlug' => 'starward'],
                            'episode' => ['id' => 101, 'seasonNumber' => 1, 'episodeNumber' => 1],
                        ]],
                    ],
                    '/api/v3/series' => [
                        ['monitored' => true, 'status' => 'continuing', 'statistics' => ['episodeCount' => 10, 'episodeFileCount' => 10, 'sizeOnDisk' => 5000]],
                        ['monitored' => true, 'status' => 'ended', 'statistics' => ['episodeCount' => 8, 'episodeFileCount' => 6, 'sizeOnDisk' => 3000]],
                    ],
                    '/api/v3/wanted/missing' => [
                        'page' => 1,
                        'pageSize' => 15,
                        'totalRecords' => 2,
                        'records' => [[
                            'id' => 102,
                            'title' => 'Missing Ep',
                            'seasonNumber' => 2,
                            'episodeNumber' => 3,
                            'airDateUtc' => '2026-12-20T20:00:00Z',
                            'series' => ['title' => 'Starward', 'titleSlug' => 'starward', 'images' => []],
                        ]],
                    ],
                    default => [],
                };

                return new ArrHttpResponse(200, json_encode($body, JSON_THROW_ON_ERROR));
            }
        };

        $client = new SonarrClient('http://sonarr:8989', 'key', true, $transport);
        $now = new DateTimeImmutable('2026-12-30T00:00:00Z');
        $cal = $client->calendar($now, $now->modify('+7 days'));
        self::assertCount(1, $cal);
        self::assertSame('S01E01', $cal[0]['episodeLabel']);
        self::assertSame('/MediaCover/7/poster.jpg', $cal[0]['posterPath']);

        $queue = $client->queue();
        self::assertSame('warning', $queue['records'][0]['severity']);
        self::assertSame(['Unable to parse file'], $queue['records'][0]['statusMessages']);

        $summary = $client->librarySummary();
        self::assertSame(2, $summary['total']);
        self::assertSame(1, $summary['complete']);
        self::assertSame(2, $summary['missingEpisodes']);

        $wanted = $client->wantedMissing();
        self::assertSame(2, $wanted['totalRecords']);
        self::assertSame('S02E03', $wanted['records'][0]['episodeLabel']);
    }

    public function testRadarrSummaryHandlesTimeoutGracefullyAndPosterPathSanitizesTraversal(): void
    {
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                throw new ArrApiException(ArrApiException::REASON_TIMEOUT);
            }
        };
        $radarr = new RadarrClient('http://radarr:7878', 'key', true, $transport);
        self::assertSame(['unavailable' => true], $radarr->librarySummary());

        self::assertNull(BaseArrClient::sanitizePosterPath('/MediaCover/../secret.jpg'));
        self::assertNull(BaseArrClient::sanitizePosterPath('https://evil.example.com/foo.jpg'));
        self::assertSame('/MediaCover/12/poster.png', BaseArrClient::sanitizePosterPath('/MediaCover/12/poster.png?lastWrite=9'));
    }
}
