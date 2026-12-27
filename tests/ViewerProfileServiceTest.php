<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\MonitoringExclusions;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\ViewerProfileService;
use PHPUnit\Framework\TestCase;

final class ViewerProfileServiceTest extends TestCase
{
    private PlayHistoryRepository $repository;
    private string $serverId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverId = JellyfinConnection::PRIMARY_ID;
        $db = Container::db();
        $this->repository = new PlayHistoryRepository(
            database: $db,
            monitoringExclusions: new MonitoringExclusions([], []),
        );
        $db->getDibi()->delete('play_history')->where('session_key LIKE %s', 'vp-%')->execute();
    }

    protected function tearDown(): void
    {
        Container::db()->getDibi()->delete('play_history')->where('session_key LIKE %s', 'vp-%')->execute();
        parent::tearDown();
    }

    public function testEmptyRepositoryReturnsEmptyViewerProfile(): void
    {
        $service = new ViewerProfileService($this->repository);
        $profile = $service->data(null, 'month', new DateTimeImmutable('2026-10-15 12:00:00'));

        self::assertFalse($profile['hasViewers']);
        self::assertSame([], $profile['viewerOptions']);
        self::assertSame('', $profile['viewer']['name']);
        self::assertTrue($profile['isEmpty']);
        self::assertSame(0, $profile['playsRaw']);
    }

    public function testViewerProfileComputesMetricsDrilldownsAndLifetimeBounds(): void
    {
        $db = Container::db()->getDibi();
        $now = new DateTimeImmutable('2026-10-15 18:00:00');

        $rows = [
            [
                'server_id' => $this->serverId,
                'session_key' => 'vp-1',
                'item_id' => 'movie-a',
                'item_type' => 'Movie',
                'item_name' => 'Arrival',
                'library' => 'Movies',
                'library_resolved_at' => '2026-10-14 20:00:00',
                'user_id' => 'u-maya',
                'user_name' => 'Maya',
                'client' => 'Jellyfin Web',
                'device' => 'Chrome Desktop',
                'play_method' => 'Transcode',
                'transcode_reasons' => json_encode(['AudioCodecNotSupported']),
                'watched_sec' => 3600,
                'watch_duration_sec' => 3600,
                'started_at' => '2026-10-14 20:00:00',
                'ended_at' => '2026-10-14 21:00:00',
                'updated_at' => '2026-10-14 21:00:00',
            ],
            [
                'server_id' => $this->serverId,
                'session_key' => 'vp-2',
                'item_id' => 'ep-1',
                'item_type' => 'Episode',
                'item_name' => 'Pilot',
                'series_name' => 'Severance',
                'library' => 'TV Shows',
                'library_resolved_at' => '2026-10-12 21:00:00',
                'user_id' => 'u-maya',
                'user_name' => 'Maya',
                'client' => 'Infuse',
                'device' => 'Living Room Apple TV',
                'play_method' => 'DirectPlay',
                'watched_sec' => 1800,
                'watch_duration_sec' => 1800,
                'started_at' => '2026-10-12 21:00:00',
                'ended_at' => '2026-10-12 21:30:00',
                'updated_at' => '2026-10-12 21:30:00',
            ],
            [
                'server_id' => $this->serverId,
                'session_key' => 'vp-old',
                'item_id' => 'movie-b',
                'item_type' => 'Movie',
                'item_name' => 'Dune',
                'library' => 'Movies',
                'library_resolved_at' => '2025-02-01 19:00:00',
                'user_id' => 'u-maya',
                'user_name' => 'Maya',
                'client' => 'Infuse',
                'device' => 'Living Room Apple TV',
                'play_method' => 'DirectPlay',
                'watched_sec' => 7200,
                'watch_duration_sec' => 7200,
                'started_at' => '2025-02-01 19:00:00',
                'ended_at' => '2025-02-01 21:00:00',
                'updated_at' => '2025-02-01 21:00:00',
            ],
            [
                'server_id' => $this->serverId,
                'session_key' => 'vp-other',
                'item_id' => 'movie-c',
                'item_type' => 'Movie',
                'item_name' => 'Interstellar',
                'library' => 'Movies',
                'library_resolved_at' => '2026-10-13 20:00:00',
                'user_id' => 'u-tomas',
                'user_name' => 'Tomas',
                'client' => 'Jellyfin Android',
                'device' => 'Pixel',
                'play_method' => 'DirectPlay',
                'watched_sec' => 5400,
                'watch_duration_sec' => 5400,
                'started_at' => '2026-10-13 20:00:00',
                'ended_at' => '2026-10-13 21:30:00',
                'updated_at' => '2026-10-13 21:30:00',
            ],
        ];
        foreach ($rows as $row) {
            $db->insert('play_history', $row)->execute();
        }

        // Auto-select top viewer in period (both Maya and Tomas have 5400s in week;
        // requesting Maya explicitly checks exact scope and drilldowns).
        $service = new ViewerProfileService($this->repository);
        $profile = $service->data('Maya', 'week', $now);

        self::assertTrue($profile['hasViewers']);
        self::assertSame(['Maya', 'Tomas'], $profile['viewerOptions']);
        self::assertSame('Maya', $profile['viewer']['name']);
        self::assertSame('2025-02-01', $profile['viewer']['firstSeenDate']);
        self::assertSame('2026-10-14', $profile['viewer']['lastSeenDate']);
        self::assertSame(3, $profile['viewer']['lifetimePlaysRaw']);
        self::assertSame(12600, $profile['viewer']['lifetimeWatchSeconds']);
        self::assertSame(50, $profile['viewer']['shareOfServerRaw']);

        self::assertSame(5400, $profile['watchSeconds']);
        self::assertSame(2, $profile['playsRaw']);
        self::assertSame(2, $profile['activeDaysRaw']);
        self::assertSame(50, $profile['transcodeRateRaw']);
        self::assertFalse($profile['isEmpty']);

        self::assertStringContainsString('user=Maya', $profile['historyHref']);
        self::assertSame('/statistics/recap?viewer=Maya', $profile['recapHref']);
        self::assertSame('/statistics/year?viewer=Maya', $profile['yearHref']);

        self::assertCount(1, $profile['topTitles']['movies']);
        self::assertSame('Arrival', $profile['topTitles']['movies'][0]['title']);
        self::assertStringContainsString('user=Maya', $profile['topTitles']['movies'][0]['href']);

        self::assertCount(1, $profile['topTitles']['series']);
        self::assertSame('Severance', $profile['topTitles']['series'][0]['title']);
        self::assertStringContainsString('user=Maya', $profile['topTitles']['series'][0]['href']);

        self::assertCount(2, $profile['devices']);
        self::assertSame('Chrome Desktop', $profile['devices'][0]['device']);
        self::assertStringContainsString('device=Chrome%20Desktop', $profile['devices'][0]['href']);
        self::assertStringContainsString('user=Maya', $profile['devices'][0]['href']);

        // Confirm Overview keeps user['href'] pointing to History and adds profileHref.
        $overview = (new PlaybackStatisticsService($this->repository))->data('week', $now);
        foreach ($overview['usersTable'] as $user) {
            self::assertStringStartsWith('/history?', $user['href']);
            self::assertStringStartsWith('/statistics/user?user=', $user['profileHref']);
        }
    }

    public function testUnknownViewerFallsBackToTopActiveViewer(): void
    {
        $db = Container::db()->getDibi();
        $db->insert('play_history', [
            'server_id' => $this->serverId,
            'session_key' => 'vp-fb-1',
            'item_id' => 'movie-x',
            'item_type' => 'Movie',
            'item_name' => 'Tenet',
            'user_id' => 'u-eva',
            'user_name' => 'Eva',
            'client' => 'Infuse',
            'device' => 'iPad',
            'play_method' => 'DirectPlay',
            'watched_sec' => 1200,
            'watch_duration_sec' => 1200,
            'started_at' => '2026-10-14 20:00:00',
            'ended_at' => '2026-10-14 20:20:00',
            'updated_at' => '2026-10-14 20:20:00',
        ])->execute();

        $profile = (new ViewerProfileService($this->repository))->data('NonExistent', 'week', new DateTimeImmutable('2026-10-15 12:00:00'));
        self::assertSame('Eva', $profile['viewer']['name']);
        self::assertSame(1, $profile['playsRaw']);
    }

    public function testViewerWithNoPlaysInPeriodShowsEmptyPeriodStateWithLifetimeTotals(): void
    {
        $db = Container::db()->getDibi();
        $db->insert('play_history', [
            'server_id' => $this->serverId,
            'session_key' => 'vp-old-only',
            'item_id' => 'movie-y',
            'item_type' => 'Movie',
            'item_name' => 'Blade Runner',
            'user_id' => 'u-leo',
            'user_name' => 'Leo',
            'client' => 'Jellyfin Web',
            'device' => 'Firefox',
            'play_method' => 'DirectPlay',
            'watched_sec' => 3000,
            'watch_duration_sec' => 3000,
            'started_at' => '2025-01-10 20:00:00',
            'ended_at' => '2025-01-10 20:50:00',
            'updated_at' => '2025-01-10 20:50:00',
        ])->execute();

        $profile = (new ViewerProfileService($this->repository))->data('Leo', 'week', new DateTimeImmutable('2026-10-15 12:00:00'));
        self::assertTrue($profile['hasViewers']);
        self::assertTrue($profile['isEmpty']);
        self::assertSame('Leo', $profile['viewer']['name']);
        self::assertSame(1, $profile['viewer']['lifetimePlaysRaw']);
        self::assertSame(3000, $profile['viewer']['lifetimeWatchSeconds']);
        self::assertSame('2025-01-10', $profile['viewer']['firstSeenDate']);
    }
}
