<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\StatisticsPresentation;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class StatisticsInsightsTest extends TestCase
{
    public function testHeatmapAndPeakConcurrentHandleOverlapsBoundariesAndLegacyRows(): void
    {
        $service = new PlaybackStatisticsService();
        $heatmapMethod = new ReflectionMethod($service, 'activityHeatmap');
        $concurrentMethod = new ReflectionMethod($service, 'peakConcurrent');

        $rows = [
            // Saturday 2026-04-11 20:00 -> 21:30 (Transcode)
            $this->row('2026-04-11 20:00:00', '2026-04-11 21:30:00', 'Transcode'),
            // Saturday 2026-04-11 20:15 -> 21:00 (Transcode) -> overlaps #1 (2 streams, 2 transcodes)
            $this->row('2026-04-11 20:15:00', '2026-04-11 21:00:00', 'Transcode'),
            // Saturday 2026-04-11 20:30 -> 21:15 (DirectPlay) -> overlaps #1 & #2 (3 streams, 2 transcodes)
            $this->row('2026-04-11 20:30:00', '2026-04-11 21:15:00', 'DirectPlay'),
            // Back-to-back exact boundary: starts right when #2 ends (21:00:00) -> stays at 3, not 4!
            $this->row('2026-04-11 21:00:00', '2026-04-11 22:00:00', 'DirectPlay'),
            // Midnight-spanning play on Sunday 2026-04-12 23:30 -> Monday 00:30
            $this->row('2026-04-12 23:30:00', '2026-04-13 00:30:00', 'DirectPlay'),
            // Legacy row without ended_at -> counted in heatmap, excluded from concurrency sweep
            $this->row('2026-04-11 20:40:00', null, 'DirectPlay'),
        ];

        $heatmap = $heatmapMethod->invoke($service, $rows);
        self::assertTrue($heatmap['hasData']);
        self::assertSame(6, $heatmap['peakDayIso']); // ISO Saturday = 6
        self::assertSame(20, $heatmap['peakHour']);
        self::assertSame(4, $heatmap['peakCount']); // 20:00, 20:15, 20:30, 20:40
        self::assertCount(7, $heatmap['rows']);
        self::assertCount(24, $heatmap['rows'][5]['cells']);
        self::assertSame(4, $heatmap['rows'][5]['cells'][20]['level']);
        self::assertSame(1, $heatmap['rows'][6]['cells'][23]['count']); // Sunday 23:00

        $peak = $concurrentMethod->invoke($service, $rows);
        self::assertSame(3, $peak['peakStreams']);
        self::assertSame(2, $peak['peakTranscodes']);
        self::assertSame('2026-04-11', $peak['peakDate']);
        self::assertSame(5, $peak['coveredPlays']);
        self::assertSame(1, $peak['excludedPlays']);
        self::assertSame(6, $peak['totalPlays']);
        self::assertStringContainsString('start=2026-04-11', $peak['peakHref']);
        self::assertStringContainsString('end=2026-04-12', $peak['peakHref']);
    }

    public function testEmptyAndLegacyOnlyPeriodsDegradeCleanly(): void
    {
        $service = new PlaybackStatisticsService();
        $heatmapMethod = new ReflectionMethod($service, 'activityHeatmap');
        $concurrentMethod = new ReflectionMethod($service, 'peakConcurrent');

        $emptyHeatmap = $heatmapMethod->invoke($service, []);
        self::assertFalse($emptyHeatmap['hasData']);
        self::assertSame(0, $emptyHeatmap['maxCount']);

        $legacyOnlyPeak = $concurrentMethod->invoke($service, [
            $this->row('2026-04-11 20:00:00', null, 'DirectPlay'),
        ]);
        self::assertSame(0, $legacyOnlyPeak['peakStreams']);
        self::assertNull($legacyOnlyPeak['peakAtEpoch']);
        self::assertSame('', $legacyOnlyPeak['peakHref']);
        self::assertSame(0, $legacyOnlyPeak['coveredPlays']);
        self::assertSame(1, $legacyOnlyPeak['excludedPlays']);
    }

    public function testPresentationFormatsHeatmapAndConcurrencyInMultipleLocales(): void
    {
        $service = new PlaybackStatisticsService();
        $rows = [
            $this->row('2026-04-11 20:00:00', '2026-04-11 21:00:00', 'Transcode'),
            $this->row('2026-04-11 20:15:00', '2026-04-11 21:15:00', 'DirectPlay'),
        ];
        $rawHeatmap = (new ReflectionMethod($service, 'activityHeatmap'))->invoke($service, $rows);
        $rawPeak = (new ReflectionMethod($service, 'peakConcurrent'))->invoke($service, $rows);

        $baseStats = [
            'range' => 'week',
            'periodStart' => '2026-04-06',
            'periodLastDay' => '2026-04-12',
            'watchSeconds' => 7200,
            'playsRaw' => 2,
            'viewersRaw' => 2,
            'transcodeRateRaw' => 50,
            'codecCovered' => 0,
            'reasonCovered' => 0,
            'transcodeCount' => 1,
            'watchTimeEstimated' => false,
            'ranges' => [['key' => 'week', 'label' => '7 days', 'href' => '/statistics?range=week', 'active' => true]],
            'kpis' => [
                ['deltaKey' => 'no_previous', 'deltaChange' => null, 'color' => '#7c5cff', 'deltaColor' => '#fff'],
                ['deltaKey' => 'no_previous', 'deltaChange' => null, 'color' => '#3b9eff', 'deltaColor' => '#fff'],
                ['deltaKey' => 'unique_viewers_count', 'deltaChange' => null, 'color' => '#34d8a6', 'deltaColor' => '#fff'],
                ['deltaKey' => 'no_previous', 'deltaChange' => null, 'color' => '#f7b955', 'deltaColor' => '#fff'],
            ],
            'trend' => [],
            'directVal' => '50%',
            'directnessLegend' => [],
            'codecs' => [],
            'reasons' => [],
            'topUsers' => [],
            'usersTable' => [],
            'clientBreakdown' => [],
            'clientsRanked' => [],
            'clientsTranscode' => [],
            'clientsUsage' => [],
            'trending' => [],
            'mostWatched' => ['series' => [], 'movies' => []],
            'hasTrending' => false,
            'hasMostWatched' => false,
            'totalWatchHref' => '/history?range=all',
            'directnessConic' => '#6547d6',
            'clientsConic' => '#6547d6',
            'hasCodecData' => false,
            'hasReasonData' => false,
            'activityHeatmap' => $rawHeatmap,
            'peakConcurrent' => $rawPeak,
        ];

        $catalog = new Catalog(ROOT_DIR . '/locales');
        $enTranslator = new Translator($catalog, 'en', date_default_timezone_get());
        $en = (new StatisticsPresentation($enTranslator))->overview($baseStats);
        self::assertStringContainsString('20:00', $en['activityHeatmap']['peakLabel']);
        self::assertTrue($en['peakConcurrent']['hasData']);
        self::assertSame('2', $en['peakConcurrent']['streamsLabel']);
        self::assertSame('Peak transcodes: 1', $en['peakConcurrent']['transcodesLabel']);
        self::assertSame('Measured from exact session start and end times.', $en['peakConcurrent']['coverageNote']);

        $csTranslator = new Translator($catalog, 'cs', date_default_timezone_get());
        $cs = (new StatisticsPresentation($csTranslator))->overview($baseStats);
        self::assertStringStartsWith('Nejrušnější:', $cs['activityHeatmap']['peakLabel']);
        self::assertSame('Maximum překódování: 1', $cs['peakConcurrent']['transcodesLabel']);

        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', $enTranslator->text(...)));
        $twig->addFunction(new TwigFunction('locale_number', $enTranslator->number(...)));
        $html = $twig->load('statistics/index.twig')->renderBlock('dashboard_content', ['stats' => $en]);
        self::assertStringContainsString('stats-patterns-grid', $html);
        self::assertStringContainsString('data-stats-heatmap', $html);
        self::assertStringContainsString('data-heatmap-output', $html);
        self::assertStringContainsString('Peak concurrent streams', $html);
        self::assertStringContainsString('Inspect peak day in History', $html);
        $trendJs = (string) file_get_contents(ROOT_DIR . '/public/assets/js/statistics-trend.js');
        self::assertStringContainsString("querySelector('[data-heatmap-output]')", $trendJs);
    }

    private function row(string $startedAt, ?string $endedAt, string $playMethod): \Dibi\Row
    {
        return new \Dibi\Row([
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'play_method' => $playMethod,
        ]);
    }
}
