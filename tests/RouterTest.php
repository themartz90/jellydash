<?php

use Mk\Framework\AppSettings;
use Mk\Framework\Push\NotificationLibraryExclusions;
use Mk\Framework\Router;
use Mk\Framework\View;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the router (Phase 6 / #12). The 404 path needs no database.
 */
final class RouterTest extends TestCase
{
    private string|false $previousAppDebug;

    private bool $hadAppDebugEnv;

    private ?string $previousAppDebugEnv;

    protected function setUp(): void
    {
        $this->previousAppDebug = getenv('APP_DEBUG');
        $this->hadAppDebugEnv = array_key_exists('APP_DEBUG', $_ENV);
        $this->previousAppDebugEnv = $this->hadAppDebugEnv ? (string) $_ENV['APP_DEBUG'] : null;
        putenv('APP_DEBUG=true');
        $_ENV['APP_DEBUG'] = 'true';
        http_response_code(200);
    }

    protected function tearDown(): void
    {
        if ($this->previousAppDebug === false) {
            putenv('APP_DEBUG');
        } else {
            putenv('APP_DEBUG=' . $this->previousAppDebug);
        }

        if ($this->hadAppDebugEnv) {
            $_ENV['APP_DEBUG'] = $this->previousAppDebugEnv;
        } else {
            unset($_ENV['APP_DEBUG']);
        }
    }

    public function testNowPlayingRouteRendersDashboardShell(): void
    {
        // A configured but unreachable server must not trigger first-run setup.
        $previousUrl = getenv('JELLYFIN_URL');
        $previousToken = getenv('JELLYFIN_API_TOKEN');
        putenv('JELLYFIN_URL=http://127.0.0.1:9');
        putenv('JELLYFIN_API_TOKEN=synthetic-key');
        try {
            ob_start();
            (new Router(new View()))->dispatch('now-playing', null);
            $output = (string) ob_get_clean();
        } finally {
            putenv($previousUrl === false ? 'JELLYFIN_URL' : 'JELLYFIN_URL=' . $previousUrl);
            putenv($previousToken === false ? 'JELLYFIN_API_TOKEN' : 'JELLYFIN_API_TOKEN=' . $previousToken);
        }

        $this->assertStringContainsString('Now Playing', $output);
        $this->assertStringContainsString('app-shell', $output);
        $this->assertStringContainsString('/assets/js/dashboard-scroll.js?v=', $output);
        $this->assertStringNotContainsString('history-import.js', $output);
        $this->assertStringNotContainsString('data-import-history-dialog', $output);
        $this->assertSame(200, http_response_code());
    }

    public function testHistoryRouteRendersDashboardShell(): void
    {
        ob_start();
        (new Router(new View()))->dispatch('history', null);
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('History', $output);
        $this->assertStringContainsString('filter-bar', $output);
        $this->assertStringNotContainsString('data-history-export-open', $output);
        $this->assertStringNotContainsString('data-import-history-dialog', $output);
        $this->assertStringNotContainsString('/assets/js/history-import.js', $output);
        $this->assertSame(200, http_response_code());
    }

    public function testStatisticsRouteRendersDashboardShell(): void
    {
        ob_start();
        (new Router(new View()))->dispatch('statistics', null);
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('Statistics', $output);
        $this->assertStringContainsString('stats-kpi-grid', $output);
        $this->assertStringContainsString('href="/statistics/recap"', $output);
        $this->assertSame(200, http_response_code());
    }

    public function testLibrariesRouteRendersDashboardShell(): void
    {
        ob_start();
        (new Router(new View()))->dispatch('libraries', null);
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('Libraries', $output);
        $this->assertStringContainsString('library-grid', $output);
        $this->assertSame(200, http_response_code());
    }

    public function testYearInReviewIsASeparateStatisticsView(): void
    {
        ob_start();
        (new Router(new View()))->dispatch('year', 'statistics');
        $output = (string) ob_get_clean();

        self::assertSame(200, http_response_code());
        self::assertStringContainsString('<h1>Year in Review</h1>', $output);
        self::assertStringContainsString('class="recap-page recap-year"', $output);
        self::assertStringContainsString('href="/statistics/year" aria-current="page"', $output);
        self::assertStringContainsString('/assets/js/recap-year.js?v=' . View::ASSET_REVISION, $output);
    }

    public function testMonthlyRecapRouteRendersWithoutSampleActivity(): void
    {
        ob_start();
        (new Router(new View()))->dispatch('recap', 'statistics');
        $output = (string) ob_get_clean();

        $this->assertSame(200, http_response_code());
        $this->assertStringContainsString('<h1>Monthly recap</h1>', $output);
        $this->assertStringContainsString('action="/statistics/recap"', $output);
        $this->assertStringContainsString('/assets/js/recap.js?v=' . View::ASSET_REVISION, $output);
        $this->assertStringNotContainsString('Sample activity', $output);
        $this->assertStringNotContainsString('Fictional', $output);
    }

    public function testSettingsRouteMakesExclusionsExplicit(): void
    {
        $previousDebug = $_ENV['APP_DEBUG'] ?? null;
        $_ENV['APP_DEBUG'] = 'true';

        try {
            ob_start();
            (new Router(new View()))->dispatch('settings', null);
            $output = (string) ob_get_clean();
        } finally {
            if ($previousDebug === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $previousDebug;
            }
        }

        $this->assertStringContainsString('Show server statistics', $output);
        $this->assertStringContainsString('<strong>Exclusions</strong>', $output);
        $this->assertStringContainsString('<legend>Statistics</legend>', $output);
        $this->assertStringContainsString('Selected libraries are hidden from Trending and Most Watched.', $output);
        $this->assertStringContainsString('<legend>Notifications</legend>', $output);
        $this->assertStringContainsString('Selected users never trigger playback alerts.', $output);
        $this->assertStringContainsString('name="push_ignore_library_extra"', $output);
        $this->assertStringContainsString('Selected libraries never trigger playback alerts.', $output);
        $this->assertStringContainsString('<legend>Monitoring</legend>', $output);
        $this->assertStringContainsString('name="monitoring_ignore_extra"', $output);
        $this->assertStringContainsString('/assets/js/server-stats.js?v=' . View::ASSET_REVISION, $output);
        $this->assertStringContainsString('/assets/js/nav-count.js?v=' . View::ASSET_REVISION, $output);
        $this->assertStringContainsString('data-update-status', $output);
        $this->assertStringContainsString('/assets/js/update-status.js?v=' . View::ASSET_REVISION, $output);
        $this->assertStringContainsString('data-release-changes', $output);
        $this->assertStringContainsString('data-release-dialog', $output);
        $this->assertStringContainsString('data-import-history-dialog', $output);
        $this->assertStringContainsString('id="import-history"', $output);
        $this->assertStringContainsString('/assets/js/history-library-upgrade.js?v=' . View::ASSET_REVISION, $output);
        $this->assertStringContainsString('/assets/js/release-highlights.js?v=' . View::ASSET_REVISION, $output);
        $this->assertStringContainsString('/assets/js/history-import.js?v=' . View::ASSET_REVISION, $output);
        $this->assertSame(200, http_response_code());
    }

    public function testSettingsRouteKeepsAStoredLibraryNameContainingACommaEditable(): void
    {
        AppSettings::set('push_ignore_libraries', NotificationLibraryExclusions::storedValue(['Music, Podcasts']));
        try {
            ob_start();
            (new Router(new View()))->dispatch('settings', null);
            $output = (string) ob_get_clean();

            $this->assertStringContainsString(
                'name="push_ignore_library_extra" value="&quot;Music, Podcasts&quot;"',
                $output
            );
        } finally {
            AppSettings::set('push_ignore_libraries', null);
        }
    }

    public function testUnknownRouteRendersNotFound(): void
    {
        ob_start();
        (new Router(new View()))->dispatch('definitely-not-a-route', null);
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('Page not found.', $output);
        $this->assertSame(404, http_response_code());
    }
}
