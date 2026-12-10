<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class HistoryPresentationTest extends TestCase
{
    public function testFilteredEmptyHistoryOffersAnUnrestrictedPeriod(): void
    {
        $html = $this->twig()->render('history/_empty.twig', ['summary' => ['total' => 12]]);
        $xpath = $this->xpath($html);
        $links = $xpath->query('//a[normalize-space(.)="Clear filters"]');

        self::assertSame(1, $links->length);
        self::assertSame('/history?range=all', $links->item(0)->getAttribute('href'));
        self::assertStringContainsString('date range', $html);
        self::assertStringNotContainsString('Import existing history', $html);
    }

    public function testNewInstallationStillOffersHistoryImport(): void
    {
        $html = $this->twig()->render('history/_empty.twig', ['summary' => ['total' => 0]]);
        $xpath = $this->xpath($html);

        self::assertSame(1, $xpath->query('//a[@href="/settings?section=data#import-history"]')->length);
        self::assertStringContainsString('No plays yet', $html);
        self::assertStringNotContainsString('Clear filters', $html);
    }

    public function testSearchAndExportSelectExactDisplayNames(): void
    {
        if (!\Mk\Framework\I18n\LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech formatting requires native ICU.');
        }
        $context = [
            'filters' => ['user' => '01', 'library' => '01', 'client' => '01', 'range' => 'all'],
            'users' => ['01', '1'],
            'libraries' => ['01', '1'],
            'clients' => ['01', '1', 'Unknown client'],
            'summary' => ['total' => 1, 'filtered_total' => 1, 'shown' => 0],
        ];
        $twig = $this->twig('cs');
        $catalog = new \Mk\Framework\I18n\Translator(new \Mk\Framework\I18n\Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
        foreach ([
            $twig->load('history/index.twig')->renderBlock('dashboard_header', $context),
            $twig->render('history/_export_dialog.twig', $context),
        ] as $html) {
            $xpath = $this->xpath($html);
            foreach (['user', 'library', 'client'] as $name) {
                $selected = $xpath->query('//select[@name="' . $name . '"]/option[@selected]');
                self::assertSame(1, $selected->length);
                self::assertSame('01', $selected->item(0)->getAttribute('value'));
            }
            $unknown = $xpath->query('//select[@name="client"]/option[@value="Unknown client"]');
            self::assertSame($catalog->text('playback.unknown_client'), $unknown->item(0)->textContent);
        }
    }

    public function testHistoryRowRetainsEscapedPlaybackDetailsDirectly(): void
    {
        $play = [
            'time' => '20:45', 'initials' => 'MJ', 'avatarBg' => '#302040', 'avatarUrl' => '',
            'user' => 'Mártin & Jane', 'title' => 'An <unusually long> title', 'sub' => 'S1 E2',
            'poster' => 'none', 'library' => 'Movies & TV', 'client' => 'Web <client>',
            'device' => 'Living room & television', 'watchedLabel' => '2h 45m',
            'methodLabel' => 'Direct Stream', 'isTranscode' => false,
            'finished' => true, 'completionPct' => 100,
        ];
        $html = $this->twig()->render('history/_history_row.twig', ['play' => $play]);
        $xpath = $this->xpath($html);

        self::assertSame(0, $xpath->query('//details')->length);
        $deviceSummary = $xpath->query('//*[contains(@class, "history-device-summary")]')->item(0);
        self::assertInstanceOf(DOMElement::class, $deviceSummary);
        self::assertStringContainsString($play['client'], $deviceSummary->textContent);
        self::assertStringContainsString($play['device'], $deviceSummary->textContent);
        $rowText = $xpath->query('//article')->item(0)->textContent;
        foreach (['title', 'user', 'time', 'methodLabel', 'client', 'device', 'library'] as $field) {
            self::assertStringContainsString($play[$field], $rowText);
        }
        self::assertSame(0, $xpath->query('//unusually | //client')->length);
        self::assertStringContainsString('2h 45m', $html);
        self::assertStringNotContainsString('recorded', $html);
        self::assertStringNotContainsString('Watched</span>', $html);
        self::assertSame(1, $xpath->query('//*[@aria-label="Marked complete"]')->length);
    }

    public function testShortRecordedViewingCanShowFullPositionWithoutClaimingFullWatchTime(): void
    {
        $controller = (new ReflectionClass(Mk\Framework\Pages\HistoryController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'rowView');
        $row = new Dibi\Row(['item_type' => 'Movie', 'item_id' => 'synthetic-movie', 'play_method' => 'DirectPlay',
            'watched_sec' => 7200, 'watch_duration_sec' => 780, 'runtime_sec' => 7200, 'is_finished' => 1,
            'series_name' => null, 'item_name' => 'Synthetic movie', 'user_name' => 'Synthetic viewer',
            'user_id' => null, 'library' => '', 'client' => 'Findroid', 'device' => 'Synthetic phone']);
        $play = $method->invoke($controller, $row, new DateTimeImmutable('2000-01-01'), new Mk\Framework\Jellyfin\JellyfinUserAvatars());
        self::assertSame('13m', $play['watchedLabel']);
        self::assertSame(100, $play['completionPct']);
        self::assertTrue($play['finished']);
        $html = $this->twig()->render('history/_history_row.twig', ['play' => $play]);
        $xpath = $this->xpath($html);
        self::assertSame(1, $xpath->query('//*[@role="progressbar" and @aria-valuenow="100" and @aria-label="Furthest playback position"]')->length);
        self::assertStringContainsString('100%', $html);
        self::assertStringNotContainsString('recorded', $html);
        self::assertSame(1, $xpath->query('//*[@aria-label="Reached 90% of runtime"]')->length);
        $row['watch_duration_sec'] = null;
        $row['runtime_sec'] = 0;
        $legacy = $method->invoke($controller, $row, new DateTimeImmutable('2000-01-01'), new Mk\Framework\Jellyfin\JellyfinUserAvatars());
        self::assertStringEndsWith(' estimated', $legacy['watchedLabel']);
        $legacyHtml = $this->twig()->render('history/_history_row.twig', ['play' => $legacy]);
        self::assertStringContainsString('Position unavailable', $legacyHtml);
        self::assertSame(0, $this->xpath($legacyHtml)->query('//*[@role="progressbar"]')->length);
        $row['session_key'] = 'pr-v2-' . str_repeat('a', 40);
        $row['watch_duration_sec'] = 780;
        $row['watched_sec'] = 780;
        $row['runtime_sec'] = 7200;
        $imported = $method->invoke($controller, $row, new DateTimeImmutable('2000-01-01'), new Mk\Framework\Jellyfin\JellyfinUserAvatars());
        self::assertFalse($imported['positionKnown']);
        self::assertSame('Marked complete', $imported['finishedLabel']);
        self::assertSame('13m', $imported['watchedLabel']);
        self::assertStringContainsString('Position unavailable', $this->twig()->render('history/_history_row.twig', ['play' => $imported]));
        $row['session_key'] = 'synthetic-live';
        $row['runtime_sec'] = 10000;
        $row['watched_sec'] = 8960;
        $row['is_finished'] = 0;
        $belowThreshold = $method->invoke($controller, $row, new DateTimeImmutable('2000-01-01'), new Mk\Framework\Jellyfin\JellyfinUserAvatars());
        self::assertSame(90, $belowThreshold['completionPct']);
        self::assertFalse($belowThreshold['finished']);
        $row['watched_sec'] = 9000;
        $atThreshold = $method->invoke($controller, $row, new DateTimeImmutable('2000-01-01'), new Mk\Framework\Jellyfin\JellyfinUserAvatars());
        self::assertTrue($atThreshold['finished']);
        self::assertSame('Reached 90% of runtime', $atThreshold['finishedLabel']);
    }

    public function testEmptyItemNameTreatsMovieTitleAsMissingAndKeepsEpisodeSubtitleClean(): void
    {
        $controller = (new ReflectionClass(Mk\Framework\Pages\HistoryController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'rowView');
        $avatars = new Mk\Framework\Jellyfin\JellyfinUserAvatars();

        foreach (['', '   '] as $emptyName) {
            $movieRow = new Dibi\Row([
                'item_type' => 'Movie',
                'item_id' => 'empty-movie',
                'play_method' => 'DirectPlay',
                'watched_sec' => 600,
                'watch_duration_sec' => 600,
                'runtime_sec' => 3600,
                'is_finished' => 0,
                'series_name' => null,
                'item_name' => $emptyName,
                'user_name' => 'Synthetic viewer',
                'user_id' => null,
                'library' => 'Movies',
                'client' => 'Web',
                'device' => 'Browser',
            ]);
            $movie = $method->invoke($controller, $movieRow, new DateTimeImmutable('2026-08-22 12:00:00'), $avatars);
            self::assertSame('Unknown title', $movie['title']);
            self::assertTrue($movie['titleMissing']);
            self::assertSame('Movie', $movie['sub']);

            $html = $this->twig()->render('history/_history_row.twig', ['play' => $movie]);
            self::assertStringContainsString('Unknown title', $html);
        }

        $episodeRow = new Dibi\Row([
            'item_type' => 'Episode',
            'item_id' => 'empty-episode',
            'play_method' => 'DirectPlay',
            'watched_sec' => 600,
            'watch_duration_sec' => 600,
            'runtime_sec' => 1800,
            'is_finished' => 0,
            'series_name' => 'Severance',
            'season_ep' => 'S1 E2',
            'item_name' => '',
            'user_name' => 'Synthetic viewer',
            'user_id' => null,
            'library' => 'TV Shows',
            'client' => 'Web',
            'device' => 'Browser',
        ]);
        $episode = $method->invoke($controller, $episodeRow, new DateTimeImmutable('2026-08-22 12:00:00'), $avatars);
        self::assertSame('Severance', $episode['title']);
        self::assertFalse($episode['titleMissing']);
        self::assertSame('S1 E2', $episode['sub']);
    }

    private function twig(string $locale = 'en'): Environment
    {
        $translator = new \Mk\Framework\I18n\Translator(new \Mk\Framework\I18n\Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new TwigFunction('locale_duration', $translator->duration(...)));
        $twig->addFunction(new TwigFunction('locale_number', $translator->number(...)));
        $twig->addFunction(new TwigFunction('locale_calendar_date', $translator->calendarDate(...)));
        return $twig;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);

        return new DOMXPath($document);
    }
}
