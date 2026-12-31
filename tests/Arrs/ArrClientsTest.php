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
        self::assertNull(BaseArrClient::sanitizePosterPath('/MediaCover//12/poster.jpg'));
        self::assertNull(BaseArrClient::sanitizePosterPath('/MediaCover/12/poster.svg'));
        self::assertNull(BaseArrClient::sanitizePosterPath('https://evil.example.com/foo.jpg'));
        self::assertNull(BaseArrClient::sanitizePosterPath('https://artworks.thetvdb.com/banners/posters/123.jpg'));
        self::assertSame('/MediaCover/12/poster.png', BaseArrClient::sanitizePosterPath('/MediaCover/12/poster.png?lastWrite=9'));
        self::assertSame('/MediaCover/7/poster.jpg', BaseArrClient::sanitizePosterPath('/sonarr/MediaCover/7/poster.jpg?lastWrite=1'));
        self::assertSame('/api/v3/mediacover/9/poster-500.jpg', BaseArrClient::sanitizePosterPath('/radarr/api/v3/mediacover/9/poster-500.jpg?apikey=secret'));
    }

    public function testSonarrV4RemoteUrlOnlySynthesizesMediacoverPathAndRadarrFallsBackToTmdbId(): void
    {
        $transport = new class () implements ArrTransport {
            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $path = parse_url($request->url, PHP_URL_PATH);
                $body = match ($path) {
                    '/api/v3/calendar' => str_contains($request->url, 'sonarr')
                        ? [[
                            'id' => 201,
                            'seriesId' => 42,
                            'title' => 'Episode One',
                            'seasonNumber' => 1,
                            'episodeNumber' => 1,
                            'airDateUtc' => '2026-12-31T20:00:00Z',
                            'series' => [
                                'id' => 42,
                                'title' => 'Show V4',
                                'titleSlug' => 'show-v4',
                                'images' => [['coverType' => 'poster', 'remoteUrl' => 'https://artworks.thetvdb.com/banners/42.jpg']],
                            ],
                        ]]
                        : [[
                            'id' => 88,
                            'tmdbId' => 55099,
                            'title' => 'Untitled Slug Film',
                            'titleSlug' => '',
                            'digitalRelease' => '2027-01-05',
                            'images' => [['coverType' => 'poster', 'remoteUrl' => 'https://image.tmdb.org/t/p/original/abc.jpg']],
                        ]],
                    '/api/v3/wanted/missing' => [
                        'page' => 1,
                        'pageSize' => 15,
                        'totalRecords' => 1,
                        'records' => [[
                            'id' => 301,
                            'seriesId' => 55,
                            'title' => 'Wanted Ep',
                            'seasonNumber' => 1,
                            'episodeNumber' => 2,
                            'airDateUtc' => '2026-12-20T20:00:00Z',
                            'series' => [
                                'id' => 55,
                                'title' => 'Wanted V4',
                                'titleSlug' => 'wanted-v4',
                                'images' => [['coverType' => 'poster', 'remoteUrl' => 'https://artworks.thetvdb.com/banners/55.jpg']],
                            ],
                        ]],
                    ],
                    '/api/v3/queue' => [
                        'totalRecords' => 1,
                        'records' => [[
                            'id' => 77,
                            'movieId' => 88,
                            'title' => 'Film.Release.1080p',
                            'movie' => ['id' => 88, 'title' => 'Untitled Slug Film', 'titleSlug' => '', 'tmdbId' => 55099],
                        ]],
                    ],
                    default => [],
                };

                return new ArrHttpResponse(200, json_encode($body, JSON_THROW_ON_ERROR));
            }
        };

        $now = new DateTimeImmutable('2026-12-31T00:00:00Z');
        $sonarr = new SonarrClient('http://sonarr:8989', 'key', true, $transport);
        self::assertSame('/api/v3/mediacover/42/poster-500.jpg', $sonarr->calendar($now, $now->modify('+7 days'))[0]['posterPath']);
        self::assertSame('/api/v3/mediacover/55/poster-500.jpg', $sonarr->wantedMissing()['records'][0]['posterPath']);

        $radarr = new RadarrClient('http://radarr:7878', 'key', true, $transport);
        $movieCal = $radarr->calendar($now, $now->modify('+14 days'));
        self::assertSame('/api/v3/mediacover/88/poster-500.jpg', $movieCal[0]['posterPath']);
        self::assertSame('55099', $movieCal[0]['slug']);
        self::assertSame('55099', $radarr->queue()['records'][0]['slug']);
    }

    public function testFetchPosterPrefersMediacoverFallbacksAndSniffsMagicBytes(): void
    {
        $jpeg = "\xFF\xD8\xFF\xE0FAKEJPEGDATA";
        $transport = new class ($jpeg) implements ArrTransport {
            /** @var list<string> */
            public array $requested = [];
            /** @var array<string, ArrHttpResponse> */
            public array $responses = [];

            public function __construct(private readonly string $jpeg)
            {
            }

            public function request(ArrHttpRequest $request): ArrHttpResponse
            {
                $path = (string) parse_url($request->url, PHP_URL_PATH);
                $this->requested[] = $path;

                return $this->responses[$path] ?? new ArrHttpResponse(404, '');
            }

            public function jpeg(): string
            {
                return $this->jpeg;
            }
        };

        // Case 1: poster-500.jpg 404s -> falls back to full poster.jpg with octet-stream JPEG sniffing.
        $transport->responses = [
            '/api/v3/mediacover/42/poster-500.jpg' => new ArrHttpResponse(404, ''),
            '/api/v3/mediacover/42/poster.jpg' => new ArrHttpResponse(200, $transport->jpeg(), ['content-type' => ['application/octet-stream']]),
        ];
        $client = new SonarrClient('http://sonarr:8989', 'key', true, $transport);
        $poster = $client->fetchPoster('/MediaCover/42/poster-500.jpg');
        self::assertNotNull($poster);
        self::assertSame('image/jpeg', $poster['contentType']);
        self::assertSame(['/api/v3/mediacover/42/poster-500.jpg', '/api/v3/mediacover/42/poster.jpg'], $transport->requested);

        // Case 2: legacy /MediaCover fallback when /api/v3/mediacover returns 404.
        $transport->requested = [];
        $transport->responses = [
            '/MediaCover/12/poster.png' => new ArrHttpResponse(200, "\x89PNG\r\n\x1A\nFAKE", ['content-type' => ['image/png; charset=binary']]),
        ];
        $poster = $client->fetchPoster('/MediaCover/12/poster.png');
        self::assertNotNull($poster);
        self::assertSame('image/png', $poster['contentType']);
        self::assertSame(['/api/v3/mediacover/12/poster.png', '/MediaCover/12/poster.png'], $transport->requested);

        // Case 3: 401 from /api/v3/mediacover stops early without hitting legacy /MediaCover.
        $transport->requested = [];
        $transport->responses = [
            '/api/v3/mediacover/7/poster-500.jpg' => new ArrHttpResponse(401, 'Unauthorized'),
        ];
        self::assertNull($client->fetchPoster('/api/v3/mediacover/7/poster-500.jpg'));
        self::assertSame(['/api/v3/mediacover/7/poster-500.jpg'], $transport->requested);

        // Case 4: HTML login pages are rejected even on HTTP 200.
        $transport->requested = [];
        $transport->responses = [
            '/api/v3/mediacover/8/poster.jpg' => new ArrHttpResponse(200, '<html>login</html>', ['content-type' => ['text/html']]),
            '/MediaCover/8/poster.jpg' => new ArrHttpResponse(200, '<html>login</html>', ['content-type' => ['text/html']]),
        ];
        self::assertNull($client->fetchPoster('/api/v3/mediacover/8/poster.jpg'));
    }
}
