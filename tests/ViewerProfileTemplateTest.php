<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\StatisticsPresentation;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;

final class ViewerProfileTemplateTest extends TestCase
{
    public function testViewerProfileRendersHeroQuickLinksAndLocalizedCzechCopy(): void
    {
        $database = \Mk\Framework\Database::sqlite(':memory:');
        $repository = new \Mk\Framework\Jellyfin\PlayHistoryRepository($database);
        $now = new DateTimeImmutable('2026-10-15 18:00:00');
        $database->getDibi()->insert('play_history', [
            'server_id' => \Mk\Framework\Jellyfin\JellyfinConnection::PRIMARY_ID,
            'session_key' => 'vt-1',
            'item_id' => 'movie-1',
            'item_type' => 'Movie',
            'item_name' => 'Arrival',
            'library' => 'Movies',
            'library_resolved_at' => '2026-10-14 20:00:00',
            'user_id' => 'u-maya',
            'user_name' => 'Maya & Co',
            'client' => 'Infuse',
            'device' => 'Apple TV',
            'play_method' => 'DirectPlay',
            'watched_sec' => 2400,
            'watch_duration_sec' => 2400,
            'started_at' => '2026-10-14 20:00:00',
            'ended_at' => '2026-10-14 20:40:00',
            'updated_at' => '2026-10-14 20:40:00',
        ])->execute();

        $profile = (new \Mk\Framework\Jellyfin\ViewerProfileService($repository))->data('Maya & Co', 'week', $now);

        foreach (['en', 'cs'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
            $presented = (new StatisticsPresentation($translator))->viewerProfile($profile);
            $twig = $this->twig($translator);
            $context = [
                'profile' => $presented,
                'past' => false,
                'previous_period' => '',
                'next_period' => '',
                'current_period' => '/statistics/user?user=Maya%20%26%20Co&range=week',
                'through_param' => '',
                'jellyfin_server_id' => '',
                'jellyfin_page_urls' => [],
                'history_interrupted' => false,
            ];

            $header = $twig->load('statistics/viewer.twig')->renderBlock('dashboard_header', $context);
            $content = $twig->load('statistics/viewer.twig')->renderBlock('dashboard_content', $context);

            self::assertStringContainsString('aria-current="page">' . $translator->text('statistics.viewer_profile'), $header);
            self::assertStringContainsString('Maya &amp; Co', $header);
            self::assertStringContainsString('data-viewer-picker', $header);
            self::assertStringContainsString('/statistics/recap?viewer=Maya%20%26%20Co', $content);
            self::assertStringContainsString('/statistics/year?viewer=Maya%20%26%20Co', $content);
            self::assertStringContainsString('Apple TV', $content);
            self::assertStringContainsString('Arrival', $content);
            self::assertStringContainsString($translator->text('statistics.viewer_active_days', ['count' => 1]), $content);
        }
    }

    public function testOverviewUserLinksPreferProfileHrefWhenPresent(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'UTC');
        $twig = $this->twig($translator);
        $user = [
            'user' => 'Maya',
            'watch' => '1h 0m',
            'plays' => '2',
            'avg' => '30m',
            'share' => '100%',
            'shareLabel' => '100%',
            'initials' => 'M',
            'avatarBg' => '#6547d6',
            'avatarUrl' => '',
            'w' => '100%',
            'color' => '#6547d6',
            'href' => '/history?user=Maya',
            'profileHref' => '/statistics/user?user=Maya&range=week',
        ];
        $stats = [
            'range' => 'week', 'hasTrending' => false, 'hasMostWatched' => false, 'kpis' => [],
            'totalWatchHref' => '/history?range=all', 'totalWatch' => '1h 0m', 'watchTimeEstimated' => false,
            'trendUnit' => 'by day', 'directnessConic' => '#6547d6', 'directVal' => '100%',
            'clientsConic' => '#6547d6', 'totalSessionsVal' => '2', 'hasCodecData' => false,
            'hasReasonData' => false, 'codecCoverage' => '0 of 2', 'reasonCoverage' => 'no transcodes',
            'topUsers' => [$user], 'usersTable' => [$user], 'directnessLegend' => [], 'clientBreakdown' => [],
            'clientsRanked' => [], 'clientsTranscode' => [], 'clientsUsage' => [], 'trend' => [],
        ];
        $content = $twig->load('statistics/index.twig')->renderBlock('dashboard_content', ['stats' => $stats]);
        self::assertStringContainsString('href="/statistics/user?user=Maya&amp;range=week"', $content);
        self::assertStringContainsString('Open Maya profile', $content);
    }

    private function twig(Translator $translator): \Twig\Environment
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(TEMPLATES_DIR), ['strict_variables' => true]);
        $twig->addFunction(new \Twig\TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new \Twig\TwigFunction('locale_number', $translator->number(...)));

        return $twig;
    }
}
