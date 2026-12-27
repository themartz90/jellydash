<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Container;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinSessionMapper;
use Mk\Framework\Jellyfin\NetworkLocation;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\StatisticsPayloadCache;
use PHPUnit\Framework\TestCase;

final class PhaseSixPolishTest extends TestCase
{
    public function testNetworkLocationClassifiesPrivateAndPublicEndpointsWithoutRawLeak(): void
    {
        // LAN / private / loopback / link-local / CGNAT / Tailscale
        self::assertSame('lan', NetworkLocation::classify('192.168.1.42:8096'));
        self::assertSame('lan', NetworkLocation::classify('10.0.0.5'));
        self::assertSame('lan', NetworkLocation::classify('172.16.10.2:12345'));
        self::assertSame('lan', NetworkLocation::classify('127.0.0.1:8096'));
        self::assertSame('lan', NetworkLocation::classify('169.254.1.2'));
        self::assertSame('lan', NetworkLocation::classify('100.64.5.10'));
        self::assertSame('lan', NetworkLocation::classify('[::1]:8096'));
        self::assertSame('lan', NetworkLocation::classify('[fe80::1%eth0]:8096'));
        self::assertSame('lan', NetworkLocation::classify('fd12:3456:789a::1'));
        self::assertSame('lan', NetworkLocation::classify('::ffff:192.168.1.10'));

        // Remote / public
        self::assertSame('remote', NetworkLocation::classify('8.8.8.8:443'));
        self::assertSame('remote', NetworkLocation::classify('203.0.113.10'));
        self::assertSame('remote', NetworkLocation::classify('[2001:4860:4860::8888]:443'));
        self::assertSame('remote', NetworkLocation::classify('::ffff:198.51.100.5'));

        // Unknown / invalid
        self::assertSame('', NetworkLocation::classify(null));
        self::assertSame('', NetworkLocation::classify(''));
        self::assertSame('', NetworkLocation::classify('not-an-ip'));

        // Mapper sets networkType and omits raw RemoteEndPoint IP.
        $mapper = new JellyfinSessionMapper();
        $mapped = $mapper->map([
            [
                'Id' => 'sess-net-1',
                'UserId' => 'u-1',
                'UserName' => 'Maya',
                'DeviceId' => 'd-1',
                'DeviceName' => 'TV',
                'Client' => 'Infuse',
                'RemoteEndPoint' => '203.0.113.77:54321',
                'NowPlayingItem' => [
                    'Id' => 'm-1',
                    'Name' => 'Arrival',
                    'Type' => 'Movie',
                    'RunTimeTicks' => 60000000000,
                ],
                'PlayState' => [
                    'PositionTicks' => 1000000000,
                    'IsPaused' => false,
                    'PlayMethod' => 'DirectPlay',
                ],
            ],
        ]);
        self::assertCount(1, $mapped['streams']);
        self::assertSame('remote', $mapped['streams'][0]['networkType']);
        self::assertStringNotContainsString('203.0.113.77', json_encode($mapped['streams'][0], JSON_THROW_ON_ERROR));
    }

    public function testDeletePlayByIdRemovesOnlyTargetedRowOnActiveBackend(): void
    {
        $db = Container::db();
        $dibi = $db->getDibi();
        $repo = new PlayHistoryRepository($db);
        $dibi->delete('play_history')->where('session_key LIKE %s', 'p6-del-%')->execute();

        $dibi->insert('play_history', [
            'server_id' => JellyfinConnection::PRIMARY_ID,
            'session_key' => 'p6-del-1',
            'item_id' => 'm-1',
            'item_type' => 'Movie',
            'item_name' => 'Delete Me',
            'user_name' => 'Maya',
            'play_method' => 'DirectPlay',
            'watched_sec' => 900,
            'started_at' => '2026-12-27 10:00:00',
            'updated_at' => '2026-12-27 10:00:00',
            'is_finished' => 0,
            'notified' => 1,
        ])->execute();
        $id1 = (int) $dibi->getInsertId();

        $dibi->insert('play_history', [
            'server_id' => JellyfinConnection::PRIMARY_ID,
            'session_key' => 'p6-del-2',
            'item_id' => 'm-2',
            'item_type' => 'Movie',
            'item_name' => 'Keep Me',
            'user_name' => 'Maya',
            'play_method' => 'DirectPlay',
            'watched_sec' => 900,
            'started_at' => '2026-12-27 11:00:00',
            'updated_at' => '2026-12-27 11:00:00',
            'is_finished' => 0,
            'notified' => 1,
        ])->execute();
        $id2 = (int) $dibi->getInsertId();

        self::assertTrue($repo->deletePlayById($id1));
        self::assertFalse($repo->deletePlayById($id1));
        self::assertFalse($repo->deletePlayById(0));
        self::assertNull($dibi->select('id')->from('play_history')->where('id = %i', $id1)->fetchSingle() ?: null);
        self::assertSame($id2, (int) $dibi->select('id')->from('play_history')->where('id = %i', $id2)->fetchSingle());

        $dibi->delete('play_history')->where('session_key LIKE %s', 'p6-del-%')->execute();
    }

    public function testStatisticsPayloadCacheInvalidateAllRemovesJsonFiles(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jd-p6-cache-' . bin2hex(random_bytes(4));
        mkdir($root . '/statistics', 0775, true);
        mkdir($root . '/recap', 0775, true);
        $statFile = $root . '/statistics/statistics-week.json';
        $recapFile = $root . '/recap/recap-2026-11.json';
        file_put_contents($statFile, '{}');
        file_put_contents($recapFile, '{}');

        StatisticsPayloadCache::invalidateAll($root);
        self::assertFileDoesNotExist($statFile);
        self::assertFileDoesNotExist($recapFile);

        @rmdir($root . '/statistics');
        @rmdir($root . '/recap');
        @rmdir($root);
    }

    public function testTaskControlsDefaultOffPerModeAndReadmeUsesRegularBanner(): void
    {
        $openKey = AppSettings::taskControlsKey(false);
        $authKey = AppSettings::taskControlsKey(true);
        $oldOpen = AppSettings::get($openKey);
        $oldAuth = AppSettings::get($authKey);
        try {
            AppSettings::set($openKey, null);
            AppSettings::set($authKey, null);
            self::assertFalse(AppSettings::taskControls(false));
            self::assertFalse(AppSettings::taskControls(true));

            AppSettings::set($openKey, '1');
            self::assertTrue(AppSettings::taskControls(false));
            self::assertFalse(AppSettings::taskControls(true));
        } finally {
            AppSettings::set($openKey, $oldOpen);
            AppSettings::set($authKey, $oldAuth);
        }

        $readme = (string) file_get_contents(ROOT_DIR . '/README.md');
        self::assertStringContainsString('docs/assets/banner-dark.png', $readme);
        self::assertStringContainsString('docs/assets/banner-light.png', $readme);
        self::assertStringNotContainsString('banner-christmas-', $readme);
    }
}
