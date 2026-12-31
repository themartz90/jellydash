<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Jellyfin\MonthlyRecapService;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\StatisticsPayloadCache;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

final class QueryAndCacheOptimizationTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The sqlite3 extension is not available.');
        }

        $this->tempDir = sys_get_temp_dir() . '/jellydash-opt-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        Container::reset();
        $this->removeDirectory($this->tempDir);
    }

    public function testPlayHistoryCompositeIndexesExistAndUpgradeExistingTable(): void
    {
        $db = Database::sqlite(':memory:');
        new PlayHistoryRepository($db);

        $dibi = $db->getDibi();
        $indexes = [];
        foreach ($dibi->query('PRAGMA index_list(play_history)')->fetchAll() as $row) {
            $indexes[(string) $row['name']] = array_map(
                'strval',
                $dibi->query('PRAGMA index_info(%s)', (string) $row['name'])->fetchPairs(null, 'name')
            );
        }

        self::assertSame(['server_id', 'notified', 'started_at'], $indexes['idx_server_notified'] ?? null);
        self::assertSame(['server_id', 'started_at', 'id'], $indexes['idx_server_started'] ?? null);

        $plan = array_map(
            static fn (\Dibi\Row $row): string => (string) ($row['detail'] ?? ''),
            $dibi->query(
                "EXPLAIN QUERY PLAN SELECT * FROM play_history WHERE server_id = 'jellyfin-primary' AND notified = 0 AND started_at >= '2026-12-01 00:00:00'"
            )->fetchAll(),
        );
        self::assertStringContainsString('idx_server_notified', implode(' | ', $plan));
    }

    public function testWatchTimeTodaySummaryRunsInSingleQuery(): void
    {
        $db = Database::sqlite(':memory:');
        $repo = new PlayHistoryRepository($db);
        $now = new DateTimeImmutable('2026-12-10 15:00:00');
        $db->getDibi()->insert('play_history', [
            'server_id' => 'jellyfin-primary',
            'session_key' => 'today-1',
            'item_id' => 'item-1',
            'item_type' => 'Movie',
            'item_name' => 'Dune',
            'play_method' => 'DirectPlay',
            'user_name' => 'Alice',
            'watched_sec' => 900,
            'watch_duration_sec' => 900,
            'runtime_sec' => 3600,
            'started_at' => '2026-12-10 10:00:00',
            'updated_at' => '2026-12-10 10:15:00',
            'notified' => 1,
        ])->execute();
        $db->getDibi()->insert('play_history', [
            'server_id' => 'jellyfin-primary',
            'session_key' => 'today-2',
            'item_id' => 'item-2',
            'item_type' => 'Movie',
            'item_name' => 'Arrival',
            'play_method' => 'DirectPlay',
            'user_name' => 'Bob',
            'watched_sec' => 600,
            'watch_duration_sec' => null,
            'runtime_sec' => 3600,
            'started_at' => '2026-12-10 12:00:00',
            'updated_at' => '2026-12-10 12:10:00',
            'notified' => 1,
        ])->execute();

        // Warm exclusions once so only the summary query is counted.
        $repo->exclusions();

        $queries = [];
        $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$queries): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0) {
                $queries[] = $event->sql;
            }
        };

        $summary = $repo->watchTimeTodaySummary($now);

        self::assertSame(['seconds' => 1500, 'estimated' => true], $summary);
        self::assertCount(1, $queries);
    }

    public function testTitleRankingsChooseFromAllEligibleTitlesBeforeTakingSix(): void
    {
        $db = Database::sqlite(':memory:');
        Container::set('db', $db);
        $repo = new PlayHistoryRepository($db);
        $cache = new StatisticsPayloadCache($this->tempDir . '/stats', 120);
        $service = new PlaybackStatisticsService($repo, null, $cache);
        $now = new DateTimeImmutable('2026-12-10 12:00:00');
        $id = 0;
        $add = static function (string $title, int $seconds, string $user = 'Alice', bool $estimate = false, bool $oldEpisode = false) use ($db, &$id): void {
            $date = $oldEpisode ? '2025-01-10 10:00:00' : '2026-12-09 10:00:00';
            $db->getDibi()->insert('play_history', [
                'server_id' => 'jellyfin-primary',
                'session_key' => 'rank-' . ++$id,
                'item_id' => $oldEpisode ? 'episode-' . $id : $title,
                'item_type' => $oldEpisode ? 'Episode' : 'Movie',
                'item_name' => $title,
                'series_name' => $oldEpisode ? $title : null,
                'library' => $oldEpisode ? 'Shows' : 'Movies',
                'library_resolved_at' => $date,
                'play_method' => 'DirectPlay',
                'user_name' => $user,
                'watched_sec' => $estimate ? $seconds : 9000,
                'watch_duration_sec' => $estimate ? null : $seconds,
                'runtime_sec' => 10000,
                'started_at' => $date,
                'updated_at' => $date,
                'notified' => 1,
            ])->execute();
        };
        for ($i = 1; $i <= 6; ++$i) {
            $add('Short ' . $i, 60);
            $add('Short ' . $i, 60);
        }
        $add('Popular', 30);
        $add('Popular', 30, 'Bob');
        $add('Long', 7200, estimate: true);
        $add('Old show', 60, oldEpisode: true);
        $add('Old show', 60, oldEpisode: true);
        $add('Old special', 3000, oldEpisode: true);

        $stats = $service->cachedData('week', $now);
        self::assertCount(6, $stats['mostWatched']['movies']);
        self::assertNotContains('Long', array_column($stats['mostWatched']['movies'], 'title'));
        self::assertNotContains('Long', array_column($stats['trending'], 'title'));
        self::assertSame('Popular', $stats['trending'][0]['title']);
        self::assertSame('Popular', $stats['trendingByTime'][0]['title']);
        self::assertSame(60, $stats['trendingByTime'][0]['watchedSeconds']);
        self::assertFalse($stats['trendingByTime'][0]['watchTimeEstimated']);
        self::assertSame('Long', $stats['trendingByTime'][1]['title']);
        self::assertStringContainsString('range=custom', $stats['trendingByTime'][1]['href']);
        self::assertCount(6, $stats['mostWatchedByTime']['movies']);
        $winner = $stats['mostWatchedByTime']['movies'][0];
        self::assertSame('Long', $winner['title']);
        self::assertSame(7200, $winner['watchedSeconds']);
        self::assertTrue($winner['watchTimeEstimated']);
        self::assertStringContainsString('range=all', $winner['href']);
        self::assertArrayNotHasKey('_library', $winner);
        self::assertSame('Old show', $stats['mostWatched']['series'][0]['title']);
        self::assertSame('Old special', $stats['mostWatchedByTime']['series'][0]['title']);
        self::assertSame(120, $stats['mostWatchedByTime']['series'][1]['watchedSeconds']);

        $translator = new \Mk\Framework\I18n\Translator(new \Mk\Framework\I18n\Catalog(ROOT_DIR . '/locales'), 'de', 'UTC');
        $localized = (new \Mk\Framework\I18n\StatisticsPresentation($translator))->overview($stats);
        $viewer = $translator->text('statistics.viewer_count', ['count' => 1]);
        self::assertSame([$translator->duration(7200), $viewer], $localized['trendingByTime'][1]['metaLines']);
        self::assertSame([$translator->duration(7200), $viewer], $localized['mostWatchedByTime']['movies'][0]['metaLines']);
        self::assertSame('2 Wiedergaben', $localized['trending'][0]['metaLines'][0]);

        $hit = $service->cachedData('week', $now);
        self::assertSame($stats['trendingByTime'], $hit['trendingByTime']);
        $all = $service->cachedData('all', $now);
        self::assertSame($stats['mostWatchedByTime'], $all['mostWatchedByTime']);
        $past = $service->historicalData('week', $now->modify('-2 weeks'), $now);
        self::assertSame([], $past['trendingByTime']);
        self::assertSame($stats['mostWatchedByTime'], $past['mostWatchedByTime']);
    }

    public function testStatisticsWeekCacheMissReusesCachedMostWatched(): void
    {
        $db = Database::sqlite(':memory:');
        Container::set('db', $db);
        $repo = new PlayHistoryRepository($db);

        $db->getDibi()->insert('play_history', [
            'server_id' => 'jellyfin-primary',
            'session_key' => 'old-1',
            'item_id' => 'movie-old',
            'item_type' => 'Movie',
            'item_name' => 'Old Favorite',
            'library' => 'Movies',
            'library_resolved_at' => '2025-01-10 10:00:00',
            'play_method' => 'DirectPlay',
            'user_name' => 'Alice',
            'watched_sec' => 5400,
            'watch_duration_sec' => 5400,
            'runtime_sec' => 5400,
            'started_at' => '2025-01-10 10:00:00',
            'updated_at' => '2025-01-10 11:30:00',
            'notified' => 1,
        ])->execute();

        $cache = new StatisticsPayloadCache($this->tempDir . '/stats', 120);
        $service = new PlaybackStatisticsService($repo, null, $cache);
        $t0 = new DateTimeImmutable('2026-12-10 12:00:00');
        $first = $service->cachedData('week', $t0);
        self::assertSame('Old Favorite', $first['mostWatched']['movies'][0]['title'] ?? null);

        // Advance past the 120s range TTL, still well within the 600s Most Watched TTL.
        $allTimeScans = 0;
        $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$allTimeScans): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0
                && str_contains($event->sql, 'FROM [play_history]')
                && !str_contains($event->sql, 'started_at >=')) {
                ++$allTimeScans;
            }
        };

        $second = $service->cachedData('week', $t0->modify('+180 seconds'));
        self::assertSame('Old Favorite', $second['mostWatched']['movies'][0]['title'] ?? null);
        self::assertSame(5400, $second['mostWatchedByTime']['movies'][0]['watchedSeconds']);
        self::assertSame(0, $allTimeScans);
    }

    public function testMonthlyRecapCacheHitsAndInvalidatesOnNewImport(): void
    {
        $db = Database::sqlite(':memory:');
        Container::set('db', $db);
        $repo = new PlayHistoryRepository($db);

        $db->getDibi()->insert('play_history', [
            'server_id' => 'jellyfin-primary',
            'session_key' => 'nov-1',
            'item_id' => 'movie-nov-1',
            'item_type' => 'Movie',
            'item_name' => 'November Film',
            'library' => 'Movies',
            'library_resolved_at' => '2026-11-15 20:00:00',
            'play_method' => 'DirectPlay',
            'user_name' => 'Alice',
            'watched_sec' => 3600,
            'watch_duration_sec' => 3600,
            'runtime_sec' => 3600,
            'started_at' => '2026-11-15 20:00:00',
            'updated_at' => '2026-11-15 21:00:00',
            'notified' => 1,
        ])->execute();

        $service = new MonthlyRecapService($repo);
        $now = new DateTimeImmutable('2026-12-10 12:00:00');
        $cacheDir = $this->tempDir . '/recap';

        $first = $service->cachedData('2026-11', '', $now, $cacheDir);
        self::assertSame(1, $first['recap']['plays']);

        $rowFetches = 0;
        $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$rowFetches): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0 && str_contains($event->sql, 'ORDER BY [started_at]')) {
                ++$rowFetches;
            }
        };

        $second = $service->cachedData('2026-11', '', $now, $cacheDir);
        self::assertEquals($first, $second);
        self::assertSame(0, $rowFetches);

        // Importing another row into November invalidates the cached recap immediately.
        $db->getDibi()->insert('play_history', [
            'server_id' => 'jellyfin-primary',
            'session_key' => 'nov-2',
            'item_id' => 'movie-nov-2',
            'item_type' => 'Movie',
            'item_name' => 'Imported Film',
            'library' => 'Movies',
            'library_resolved_at' => '2026-11-20 20:00:00',
            'play_method' => 'DirectPlay',
            'user_name' => 'Alice',
            'watched_sec' => 1800,
            'watch_duration_sec' => 1800,
            'runtime_sec' => 1800,
            'started_at' => '2026-11-20 20:00:00',
            'updated_at' => '2026-12-10 12:05:00',
            'notified' => 1,
        ])->execute();

        $third = $service->cachedData('2026-11', '', $now, $cacheDir);
        self::assertSame(2, $third['recap']['plays']);
        self::assertSame(1, $rowFetches);
    }

    public function testApplicationLoggerUsesRotatingFileHandler(): void
    {
        Container::reset();
        $logger = Container::logger();

        self::assertInstanceOf(Logger::class, $logger);
        $handlers = $logger->getHandlers();
        self::assertCount(1, $handlers);
        self::assertInstanceOf(RotatingFileHandler::class, $handlers[0]);
    }

    private function removeDirectory(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $target = $path . '/' . $entry;
            if (is_dir($target)) {
                $this->removeDirectory($target);
            } else {
                @unlink($target);
            }
        }
        @rmdir($path);
    }
}
