<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\Translator;
use Mk\Framework\I18n\YearInReviewPresentation;
use Mk\Framework\Jellyfin\HistoryFilters;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\YearInReviewService;
use PHPUnit\Framework\TestCase;

final class YearInReviewTest extends TestCase
{
    private Database $database;
    private PlayHistoryRepository $repo;
    private string $session;
    private string $dir;

    protected function setUp(): void
    {
        $this->database = Container::db();
        $this->repo = new PlayHistoryRepository($this->database);
        $this->session = 'year-review-' . bin2hex(random_bytes(5));
        $this->dir = sys_get_temp_dir() . '/' . $this->session;
    }

    protected function tearDown(): void
    {
        $this->database->getDibi()->delete('play_history')->where('session_key LIKE %s', $this->session . '-%')->execute();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testCalendarYearHasLeapDayExactViewerAndHonestEstimates(): void
    {
        $this->play('2091-12-31 23:59:59', 'Old', 600);
        $this->play('2092-01-01 00:00:00', 'Film', 200);
        $this->play('2092-02-29 20:30:00', 'A', 1800, '01', 'TV', 'Series A');
        $this->play('2092-02-29 20:55:00', 'B', 1200, '01', 'TV', 'Series A', true);
        $this->play('2092-03-04 08:00:00', 'C', 3600, '1');
        $this->play('2092-12-31 23:59:59', 'Film', 60, '01', 'TV');
        $this->play('2093-01-01 00:00:00', 'New', 7200);
        $service = new YearInReviewService($this->repo);
        $now = new DateTimeImmutable('2093-04-04');
        $data = $service->data('2092', '01', $now);
        $recap = $data['recap'];
        self::assertSame('01', $data['viewer']);
        self::assertContains('1', $data['viewerOptions']);
        self::assertContains('2091', $data['years']);
        self::assertSame(4, $recap['plays']);
        self::assertSame(3260, $recap['totalSeconds']);
        self::assertSame(1200, $recap['estimatedSeconds']);
        self::assertSame(3, $recap['activeDays']);
        self::assertCount(366, $recap['days']);
        self::assertSame('2092-02-29', $recap['bestDate']);
        self::assertSame(3000, $recap['bestSeconds']);
        self::assertSame('2092-02', $recap['bestMonth']);
        self::assertSame(20, $recap['peakHour']);
        self::assertSame((int) (new DateTimeImmutable('2092-02-29'))->format('N'), $recap['peakWeekday']);
        self::assertSame('TV', $recap['topClient']);
        self::assertSame('Series A', $recap['series'][0]['title']);
        self::assertSame(2, $recap['series'][0]['plays']);
        self::assertSame(260, $recap['movies'][0]['seconds']);
        self::assertFalse($recap['yearToDate']);
        self::assertFalse($recap['lateStart']);
        self::assertSame(5, $service->data('2092', '', $now)['recap']['plays']);
        self::assertSame('2093', $service->data('2098', '', $now)['recap']['year']);
        self::assertSame('2093', $service->data('bad', '', $now)['recap']['year']);
        self::assertSame('/statistics/year?year=2092&viewer=01', LocalePreference::returnPath('statistics-year', 'year=2092&viewer=01'));
    }

    public function testCurrentYearStopsTodayAndUsesOnlyVisibleHistoryForCoverageAndDrilldowns(): void
    {
        $this->database = Database::sqlite(':memory:');
        $this->repo = new PlayHistoryRepository($this->database);
        $this->play('2026-03-27 21:00:00', 'First', 61);
        $this->play('2026-03-29 14:06:00', 'Second', 122);
        $this->play('2026-04-12 08:00:00', 'Future', 7200);
        $now = new DateTimeImmutable('2026-03-29 15:00:00');
        $service = new YearInReviewService($this->repo);
        $snapshot = $service->cachedData(null, '01', $now, $this->dir);
        $r = $snapshot['recap'];
        self::assertTrue($r['lateStart']);
        self::assertTrue($r['yearToDate']);
        self::assertSame('2026-03-27', $r['firstRecorded']);
        self::assertSame(2, $r['plays']);
        self::assertSame(365, count($r['days']));
        self::assertTrue($r['days'][88]['future']);
        self::assertFalse($r['days'][87]['future']);
        self::assertSame($snapshot, $service->cachedData(null, '01', $now, $this->dir));
        $catalog = new Catalog(ROOT_DIR . '/locales');
        foreach (['en', 'cs', 'de', 'es', 'es-ar', 'fr', 'it'] as $locale) {
            $translator = new Translator($catalog, $locale, 'Europe/Prague');
            $view = (new YearInReviewPresentation($translator))->page($snapshot);
            $recap = $view['recap'];
            self::assertSame('01', $recap['scopeLabel']);
            self::assertSame($translator->duration(183), $recap['export']['watch']);
            self::assertSame('Second', $recap['export']['titles'][0]['title']);
            self::assertSame('jellydash-year-2026.png', $recap['export']['file']);
            self::assertCount(12, $recap['calendar']);
            $day = $recap['calendar'][2]['days'][28];
            parse_str((string) parse_url($day['href'], PHP_URL_QUERY), $query);
            self::assertSame('2026-03-29', $query['start']);
            self::assertSame('2026-03-30', $query['end']);
            self::assertSame('01', $query['user']);
            self::assertSame(1, $this->repo->historyTotal(HistoryFilters::fromQuery($query)));
        }
        $this->play('2026-02-10 20:21:02', 'Imported', 202);
        self::assertSame(3, $service->cachedData(null, '01', $now, $this->dir)['recap']['plays']);
        self::assertFalse($service->cachedData(null, '01', $now->modify('+1 day'), $this->dir)['recap']['days'][88]['future']);
    }

    public function testMeasurementRepairInvalidatesEarlierYearCacheEvenWithANewerRow(): void
    {
        $this->play('2091-02-01 12:00:00', 'Older', 3600, estimate: true);
        $this->play('2091-04-04 10:00:00', 'Newer', 2400);
        $service = new YearInReviewService($this->repo);
        $now = new DateTimeImmutable('2092-04-04');
        $read = fn () => $service->cachedData('2091', '01', $now, $this->dir)['recap'];
        self::assertSame(3600, $read()['estimatedSeconds']);
        $this->database->getDibi()->update('play_history', ['watch_duration_sec' => 1800])
            ->where('session_key LIKE %s AND item_id = %s', $this->session . '-%', 'Older')->execute();
        self::assertSame(0, $read()['estimatedSeconds']);
        self::assertSame(4200, $read()['totalSeconds']);
    }

    public function testCalendarLinksMatchTheExactStoredViewer(): void
    {
        foreach ([' Felix ', 'Felix', ' '] as $name) {
            $this->play('2091-02-01 12:00:00', 'Film', 2400, $name);
        }
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'Europe/Prague');
        foreach ([' Felix ', 'Felix', ' '] as $name) {
            $snapshot = (new YearInReviewService($this->repo))->data('2091', $name, new DateTimeImmutable('2092-01-02'));
            $month = (new YearInReviewPresentation($translator))->page($snapshot)['recap']['calendar'][1];
            foreach ([$month['href'], $month['days'][0]['href']] as $path) {
                parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
                $matches = $this->repo->historyRows(HistoryFilters::fromQuery($query));
                self::assertCount(1, $matches);
                self::assertSame($name, $matches[0]['user_name']);
            }
        }
    }

    public function testNoHistoryDoesNotGenerateArtificialHighlights(): void
    {
        $service = new YearInReviewService(new PlayHistoryRepository(Database::sqlite(':memory:')));
        $snapshot = $service->data(null, '', new DateTimeImmutable('2026-12-24'));
        self::assertSame(['2026'], $snapshot['years']);
        self::assertTrue($snapshot['recap']['empty']);
        self::assertNull($snapshot['recap']['bestDate']);
        self::assertNull($snapshot['recap']['bestMonth']);
        self::assertNull($snapshot['recap']['peakHour']);
        self::assertNull($snapshot['recap']['peakWeekday']);
        self::assertNull($snapshot['recap']['topClient']);
    }

    private function play(string $start, string $title, int $seconds, string $name = '01', string $client = 'Web', string $series = '', bool $estimate = false): void
    {
        $this->database->getDibi()->insert('play_history', [
            'session_key' => $this->session . '-' . bin2hex(random_bytes(5)), 'user_name' => $name, 'user_id' => 'user-' . $name,
            'item_id' => $title, 'item_type' => $series !== '' ? 'Episode' : 'Movie', 'item_name' => $title,
            'series_name' => $series, 'library' => 'Video', 'library_resolved_at' => $start,
            'client' => $client, 'play_method' => 'DirectPlay', 'watched_sec' => $seconds,
            'watch_duration_sec' => $estimate ? null : $seconds, 'runtime_sec' => $seconds,
            'started_at' => $start, 'updated_at' => $start, 'is_finished' => 1, 'notified' => 1,
        ])->execute();
    }
}
