<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Jellyfin\HistoryLibraryBackfillService;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\MonitoringExclusions;
use Mk\Framework\Jellyfin\NowPlayingService;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\View;
use PHPUnit\Framework\TestCase;

final class PollingOptimizationTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The sqlite3 extension is not available.');
        }
        Container::reset();
        AppSettings::clearCache();
    }

    protected function tearDown(): void
    {
        Container::reset();
        AppSettings::clearCache();
    }

    public function testActiveStreamCountPayloadCountsActiveStreamsWithoutWritingHistory(): void
    {
        $db = Database::sqlite(':memory:');
        Container::set('db', $db);
        $history = new PlayHistoryRepository($db);

        $client = new JellyfinClient(
            baseUrl: 'https://jf.example.test',
            token: 'fixture-token',
            requester: static fn (): array => [
                [
                    'Id' => 'sess-1',
                    'UserName' => 'Alice',
                    'UserId' => 'u1',
                    'NowPlayingItem' => ['Id' => 'item-1', 'Type' => 'Movie', 'Name' => 'Dune'],
                    'PlayState' => ['PositionTicks' => 10_000_000],
                ],
                [
                    'Id' => 'sess-2',
                    'UserName' => 'IgnoredUser',
                    'UserId' => 'u2',
                    'NowPlayingItem' => ['Id' => 'item-2', 'Type' => 'Movie', 'Name' => 'Arrival'],
                    'PlayState' => ['PositionTicks' => 10_000_000],
                ],
                [
                    'Id' => 'sess-idle',
                    'UserName' => 'Bob',
                    'UserId' => 'u3',
                ],
            ],
        );

        $writes = 0;
        $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$writes): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0
                && preg_match('/^\s*(?:INSERT|UPDATE|DELETE)\b/i', $event->sql) === 1) {
                ++$writes;
            }
        };

        $service = new NowPlayingService(
            client: $client,
            history: $history,
            exclusions: new MonitoringExclusions(['IgnoredUser']),
        );

        $payload = $service->activeStreamCountPayload();

        self::assertSame(['stats' => ['active_streams' => 1]], $payload);
        self::assertSame(0, $writes);
        self::assertSame(0, (int) $db->getDibi()->select('COUNT(*)')->from('play_history')->fetchSingle());
    }

    public function testNavCountEndpointUsesSummaryModeAndMovieRecoverySkipsNowPlaying(): void
    {
        $navCount = (string) file_get_contents(ROOT_DIR . '/public/assets/js/nav-count.js');
        $movieRecovery = (string) file_get_contents(ROOT_DIR . '/public/assets/js/movie-recovery.js');
        $shell = (string) file_get_contents(TEMPLATES_DIR . '/_shell.twig');
        $downloadIndicator = (string) file_get_contents(ROOT_DIR . '/public/assets/js/download-indicator.js');

        self::assertStringContainsString('/api/now-playing.php?summary=1', $navCount);
        self::assertStringContainsString('(!panel && !notice)', $movieRecovery);
        self::assertStringNotContainsString("['settings', 'history', 'statistics', 'now-playing']", $shell);
        self::assertStringContainsString('schedule(isActive ? 5000 : 15000)', $downloadIndicator);
    }

    public function testShellOmitsHistoryUpgradeScriptWhenBackfillAlreadyComplete(): void
    {
        $db = Database::sqlite(':memory:');
        Container::set('db', $db);
        AppSettings::set(HistoryLibraryBackfillService::STATE_KEY, json_encode([
            'version' => 1,
            'state' => 'complete',
            'total' => 10,
            'processed' => 10,
        ], JSON_THROW_ON_ERROR));

        $view = new View();
        ob_start();
        $view->render('libraries/index', [
            'layout' => [
                'title' => 'Libraries',
                'title_key' => 'libraries.title',
                'page' => 'libraries',
            ],
        ]);
        $html = (string) ob_get_clean();

        self::assertStringNotContainsString('history-library-upgrade.js', $html);
        self::assertStringNotContainsString('data-history-library-upgrade', $html);
    }
}
