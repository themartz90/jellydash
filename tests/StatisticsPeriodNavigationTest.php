<?php

declare(strict_types=1);

use Mk\Framework\Database;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\StatisticsPayloadCache;
use Mk\Framework\Jellyfin\StatisticsPeriod;
use PHPUnit\Framework\TestCase;

final class StatisticsPeriodNavigationTest extends TestCase
{
    public function testPeriodsMeetAtMidnightAcrossDstAndLeapDayAndStopAtToday(): void
    {
        $zone = new DateTimeZone('Europe/Prague');
        $now = new DateTimeImmutable('2024-04-04 01:15', $zone);
        foreach ([
            ['week', null, '2024-04-04', '2024-03-28', null],
            ['week', '2024-03-28', '2024-03-28', '2024-03-21', '2024-04-04'],
            ['month', '2024-03-30', '2024-03-30', '2024-02-29', '2024-04-04'],
            ['year', null, '2024-04-04', '2023-04-30', null],
            ['year', '2023-04-30', '2023-04-30', '2022-04-30', '2024-04-04'],
            ['year', '2023-02-28', '2023-02-28', '2022-02-28', '2024-02-29'],
            ['all', '2023-02-28', '2024-04-04', null, null],
            ['week', '2024-04-31', '2024-04-04', '2024-03-28', null],
            ['week', '2025-03-01', '2024-04-04', '2024-03-28', null],
            ['week', ['2024-03-01'], '2024-04-04', '2024-03-28', null],
        ] as [$range, $through, $end, $prev, $next]) {
            $period = StatisticsPeriod::navigation($range, $through, $now);
            self::assertSame($end, $period['through']->format('Y-m-d'));
            self::assertSame($prev, $period['previous']?->format('Y-m-d'));
            self::assertSame($next, $period['next']?->format('Y-m-d'));
        }
        self::assertSame('/statistics?range=month&through=2024-02-29',
            LocalePreference::returnPath('statistics', 'range=month&through=2024-02-29&ignore=1'));
    }

    public function testEarlierWindowsDoNotReplaceCurrentPayloadAndDrillIntoExactDates(): void
    {
        $dir = sys_get_temp_dir() . '/jellydash-period-' . bin2hex(random_bytes(6));
        $repository = new PlayHistoryRepository(Database::sqlite(':memory:'));
        $service = new PlaybackStatisticsService($repository, payloadCache: new StatisticsPayloadCache($dir));
        $now = new DateTimeImmutable('2026-04-12 15:00:00');
        try {
            $current = $service->cachedData('week', $now);
            $file = $dir . '/statistics-week.json';
            $before = file_get_contents($file);
            $prior = $service->historicalData('week', $now->modify('-7 days'), $now);
            self::assertSame('2026-03-30', $prior['periodStart']);
            self::assertSame('2026-04-05', $prior['periodLastDay']);
            self::assertSame('/history?range=custom&start=2026-03-30&end=2026-04-06', $prior['totalWatchHref']);
            self::assertSame($before, file_get_contents($file));
            self::assertSame($current['periodStart'], $service->cachedData('week', $now)['periodStart']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }
}
