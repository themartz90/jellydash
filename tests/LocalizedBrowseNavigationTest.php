<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\LocaleRegistry;
use Mk\Framework\I18n\MonthlyRecapPresentation;
use Mk\Framework\I18n\StatisticsPresentation;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Database;
use Mk\Framework\Jellyfin\HistoryCsvExporter;
use Mk\Framework\Jellyfin\HistoryCsvParser;
use Mk\Framework\Jellyfin\ImportFailure;
use Mk\Framework\Jellyfin\ImportValidationException;
use Mk\Framework\Jellyfin\MonthlyRecapService;
use Mk\Framework\Jellyfin\PlaybackReportingParser;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use PHPUnit\Framework\TestCase;

final class LocalizedBrowseNavigationTest extends TestCase
{
    public function testLanguageSwitchKeepsFilterQueryOnAnAllowedPage(): void
    {
        self::assertSame(
            '/history?search=Custom+title&codec%5B0%5D=HEVC&range=30&p=2',
            LocalePreference::returnPath('history', 'search=Custom+title&codec[]=HEVC&range=30&p=2&auth=logout&req=language&page=login'),
        );
        self::assertSame('/now-playing', LocalePreference::returnPath('//outside.invalid', 'x=1'));
        self::assertSame('/history', LocalePreference::returnPath('history', str_repeat('x', 5000)));
        self::assertSame('/login?seerr_request=42', LocalePreference::returnPath('login', 'page=outside', 42));
        $server = str_repeat('a', 32);
        self::assertSame('/login?playback_server=' . $server, LocalePreference::returnPath('login', null, null, $server));
        self::assertSame('/login', LocalePreference::returnPath('login', null, null, '//other.example'));
        self::assertSame('/history?server=' . $server, LocalePreference::returnPath('history', 'server=' . $server));
        self::assertSame('/downloads', LocalePreference::returnPath('downloads', 'server=' . $server));
        $filters = ['reason' => array_map(static fn (int $i): string => str_repeat('Valid-transcode-reason-', 4) . $i, range(1, 56)), 'p' => 2];
        $encoded = http_build_query($filters);
        self::assertGreaterThan(4096, strlen($encoded));
        self::assertSame('/history?' . $encoded, LocalePreference::returnPath('history', $encoded . '&page=login'));
        self::assertSame('/statistics?range=year', LocalePreference::returnPath('statistics', 'range=year'));
        self::assertSame('/statistics/recap?month=2026-08&viewer=01', LocalePreference::returnPath('statistics-recap', 'month=2026-08&viewer=01'));
    }

    public function testTheSameSnapshotCanServeOppositeLocalesWithOneCookie(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech formatting requires native ICU.');
        }
        $database = Database::sqlite(':memory:');
        $repository = new PlayHistoryRepository($database);
        $now = new DateTimeImmutable('2026-09-10 12:00:00');
        $repository->logActiveStreams([[
            'id' => 'locale-recap', 'itemId' => 'film', 'itemType' => 'Movie', 'itemName' => 'Nezměněný Film',
            'user' => 'Unknown viewer', 'client' => '01', 'watchedSec' => 3720, 'playMethod' => 'Transcode',
            'transcodeReasons' => ['Audio codec not supported', 'AudioCodecNotSupported', 'Syntetický důvod'],
        ]], new DateTimeImmutable('2026-08-14 16:00:00'));
        $database->getDibi()->update('play_history', ['watch_duration_sec' => 3720])->execute();
        $recap = new MonthlyRecapService($repository);
        $snapshot = $recap->data('2026-08', 'Unknown viewer', $now);
        $day = $recap->dayHistory('2026-08', '14', 'Unknown viewer', '1', $now);

        $oldCookies = $_COOKIE;
        try {
            $_COOKIE[LocalePreference::COOKIE] = 'cs';
            $en = LocalePreference::translator('en');
            $cs = LocalePreference::translator('cs');
            self::assertSame('cs', LocalePreference::translator('qaa')->locale);
            $english = new MonthlyRecapPresentation($en);
            $czech = new MonthlyRecapPresentation($cs);
            $enPage = $english->page($snapshot);
            $csPage = $czech->page($snapshot);
            self::assertSame('August 2026', $enPage['recap']['label']);
            self::assertSame('srpen 2026', $csPage['recap']['label']);
            self::assertSame('Unknown viewer', $csPage['recap']['scopeLabel']);
            self::assertSame('Nezměněný Film', $csPage['recap']['export']['titles'][0]['title']);
            self::assertSame($enPage['recap']['export']['file'], $csPage['recap']['export']['file']);
            self::assertSame('1h 2m', $enPage['recap']['export']['watch']);
            self::assertSame('1 h 2 min', $csPage['recap']['export']['watch']);

            $enDay = $english->day($day);
            $csDay = $czech->day($day);
            self::assertSame(array_keys($enDay), array_keys($csDay));
            self::assertArrayNotHasKey('seconds', $csDay);
            self::assertSame('Movie', $enDay['entries'][0]['detail']);
            self::assertSame($cs->text('playback.kind_movie'), $csDay['entries'][0]['detail']);
            self::assertSame('Unknown viewer', $csDay['entries'][0]['user']);
            self::assertSame($enDay, $english->day($day));

            $stats = (new PlaybackStatisticsService($repository))->data('all', $now);
            $stats['usersTable'][0]['playsRaw'] = 1234;
            $stats['clientsRanked'][0]['sessionsRaw'] = 1234;
            $czStats = (new StatisticsPresentation($cs))->overview($stats);
            self::assertTrue($czStats['kpis'][3]['isTranscodeRate']);
            self::assertSame($cs->number(1234), $czStats['usersTable'][0]['plays']);
            self::assertSame($cs->number(1234), $czStats['clientsRanked'][0]['sessions']);
            self::assertSame('01', $czStats['clientsRanked'][0]['name']);
            self::assertSame($stats['clientsRanked'][0]['href'], $czStats['clientsRanked'][0]['href']);
            self::assertSame($stats['trend'][0]['href'], $czStats['trend'][0]['href']);
            self::assertSame('1', $stats['clientsRanked'][0]['sessions']);
            foreach ($stats['reasons'] as $i => $reason) {
                self::assertSame($reason['href'], $czStats['reasons'][$i]['href']);
                self::assertSame($reason['members'], $czStats['reasons'][$i]['members']);
            }
            self::assertSame(2, count(array_filter(
                array_column($czStats['reasons'], 'name'),
                static fn (string $name): bool => $name === $cs->text('playback.reason_audio_codec'),
            )));
            self::assertContains('Syntetický důvod', array_column($czStats['reasons'], 'name'));
            self::assertSame($cs->percent(100), $czStats['kpis'][3]['value']);
            self::assertSame('100%', $czStats['usersTable'][0]['share']);
            self::assertSame($cs->percent(100), $czStats['usersTable'][0]['shareLabel']);
        } finally {
            $_COOKIE = $oldCookies;
        }
    }

    public function testRecapEnglishDisplaysAuthoritativeCatalogWording(): void
    {
        $repository = new PlayHistoryRepository(Database::sqlite(':memory:'));
        $snapshot = (new MonthlyRecapService($repository))->data('2026-08', '', new DateTimeImmutable('2026-09-01'));
        $root = sys_get_temp_dir() . '/jellydash-catalog-' . bin2hex(random_bytes(6));
        mkdir($root . '/en', recursive: true);
        try {
            copy(ROOT_DIR . '/locales/en/playback.json', $root . '/en/playback.json');
            $catalog = json_decode((string) file_get_contents(ROOT_DIR . '/locales/en/recap.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($catalog as &$entry) {
                if ($entry['key'] === 'recap.coverage') {
                    $entry['text'] = 'Coverage for {month} from the active source catalog.';
                }
            }
            unset($entry);
            file_put_contents($root . '/en/recap.json', json_encode($catalog, JSON_THROW_ON_ERROR));
            $view = new MonthlyRecapPresentation(new Translator(new Catalog($root), 'en', 'UTC'));
            self::assertSame('Coverage for August 2026 from the active source catalog.', $view->page($snapshot)['recap']['coverageNote']);
        } finally {
            unlink($root . '/en/playback.json');
            unlink($root . '/en/recap.json');
            rmdir($root . '/en');
            rmdir($root);
        }
    }

    public function testPlaybackReportingSqliteMissingTableLocalizesAtImportBoundary(): void
    {
        if (!LocaleRegistry::localizationAvailable() || !class_exists(SQLite3::class)) {
            self::markTestSkipped('Requires native ICU and SQLite.');
        }
        $path = tempnam(sys_get_temp_dir(), 'recording-locale-');
        self::assertIsString($path);
        try {
            $database = new SQLite3($path);
            $database->exec('CREATE TABLE other (id INT)');
            $database->close();
            try {
                iterator_to_array((new PlaybackReportingParser())->iterateSqliteFile($path));
                self::fail('Expected file without PlaybackActivity to fail.');
            } catch (ImportValidationException $error) {
                $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
                self::assertSame('This SQLite file has no PlaybackActivity table.', $error->getMessage());
                self::assertSame($translator->text('history.plugin_missing_table'), ImportFailure::message($error, $translator));
            }
        } finally {
            unlink($path);
        }
    }

    public function testPlaybackReportingMetadataUsesLocalizedFieldWording(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech formatting requires native ICU.');
        }
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
        $oversized = str_repeat('T', PlayHistoryRepository::MAX_METADATA_CHARACTERS + 1);
        foreach ([
            ['item title', 'history.plugin_field_item_title', 4, 'Movie', $oversized],
            ['series title', 'history.plugin_field_series_title', 4, 'Episode', $oversized . ' - s01e02 - Episode'],
            ['client', 'history.client', 6, 'Movie', $oversized],
            ['device', 'history.device', 7, 'Movie', $oversized],
        ] as [$field, $key, $column, $type, $value]) {
            $row = ['2026-09-10 12:00:00', '1', '2', $type, 'Title', 'DirectPlay', 'Client', 'Device', '120'];
            $row[$column] = $value;
            try {
                (new PlaybackReportingParser())->parseTsv(implode("\t", $row));
                self::fail('Expected the oversized ' . $field . ' to fail.');
            } catch (ImportValidationException $error) {
                $message = ImportFailure::message($error, $translator);
                self::assertStringContainsString($field, $error->getMessage());
                self::assertStringContainsString($translator->text($key), $message);
                self::assertStringNotContainsString($field, $message);
            }
        }
    }

    public function testCivilDateStylesAndCompactDurationsUseSelectedLocale(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech formatting requires native ICU.');
        }
        $catalog = new Catalog(ROOT_DIR . '/locales');
        $en = new Translator($catalog, 'en', 'America/Ciudad_Juarez');
        $cs = new Translator($catalog, 'cs', 'America/Ciudad_Juarez');
        self::assertSame('Dec 1, 2026', $en->calendarDate('2026-12-01', 'medium'));
        self::assertStringContainsString('Tuesday', $en->calendarDate('2026-12-01', 'weekday'));
        self::assertStringContainsString('úterý', $cs->calendarDate('2026-12-01', 'weekday'));
        self::assertSame('1h 2m', $en->duration(3720));
        self::assertSame('1 h 2 min', $cs->duration(3720));
    }

    public function testCsvValidationKeepsItsRawMessageAndCanPresentTheRowNumberInCzech(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech formatting requires native ICU.');
        }
        $path = tempnam(sys_get_temp_dir(), 'jellydash-csv-locale-');
        self::assertIsString($path);
        try {
            file_put_contents($path, implode(',', HistoryCsvExporter::COLUMNS) . "\r\nwrong\r\n");
            try {
                iterator_to_array((new HistoryCsvParser())->iterateFile($path));
                self::fail('Expected the malformed row to fail validation.');
            } catch (ImportValidationException $error) {
                $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
                self::assertSame('CSV row 2 has the wrong number of columns.', $error->getMessage());
                self::assertSame(['row' => 2], $error->messageParams);
                self::assertSame($translator->text('history.csv_columns', ['row' => 2]), ImportFailure::message($error, $translator));
                self::assertNotSame($error->getMessage(), ImportFailure::message($error, $translator));
            }
        } finally {
            unlink($path);
        }
    }
}
