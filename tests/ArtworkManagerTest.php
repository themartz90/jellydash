<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Jellyfin\ArtworkManager;
use Mk\Framework\Jellyfin\ArtworkRepository;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\ThemePlaybackExclusions;
use PHPUnit\Framework\TestCase;

final class ArtworkManagerTest extends TestCase
{
    public function testExplicitSeriesMatchIsReversibleAndCannotOverrideLiveConflictingIdentity(): void
    {
        $database = Container::db();
        $base = 'https://manager-' . bin2hex(random_bytes(8)) . '.invalid';
        $repository = new ArtworkRepository($database, ThemePlaybackExclusions::serverKey($base));
        $repository->anchor('server-one');
        $item = ['item_id' => 'gone-episode', 'item_type' => 'Episode', 'title' => 'Pilot',
            'series_name' => 'Custom Show', 'poster_id' => null, 'observed_at' => 0,
            'evidence' => 'legacy', 'status' => 'review', 'next_attempt' => 0];
        $repository->remember($item);
        $live = false;
        $incomplete = false;
        $client = new JellyfinClient($base, 'synthetic', true, static function (string $path) use (&$live, &$incomplete): array {
            if ($path === '/System/Info/Public') {
                return ['Id' => 'server-one'];
            }
            parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
            $items = ($query['Ids'] ?? '') === 'series-current'
                ? [['Id' => 'series-current', 'Type' => 'Series', 'Name' => 'Custom Show']]
                : ($live ? [['Id' => 'gone-episode', 'Type' => 'Episode', 'SeriesId' => 'other-series']] : []);
            return ['Items' => $items, 'TotalRecordCount' => $items === [] && $incomplete ? 1 : count($items)];
        });
        try {
            $manager = new ArtworkManager($database, $client, $repository);
            $group = $manager->status()['groups'][0];
            $manager->link($group['ids'], $group['fingerprint'], 'series-current');
            self::assertSame('series-current', $repository->item('gone-episode')['poster_id']);
            self::assertSame('manual', $repository->item('gone-episode')['evidence']);
            $rows = $repository->items(['gone-episode']);
            $repository->matchItems(['gone-episode'], null, ArtworkRepository::fingerprint($rows));
            self::assertNull($repository->item('gone-episode')['poster_id']);
            $orphan = $manager->status()['posters'][0];
            self::assertSame('Saved poster', $orphan['title']);
            self::assertTrue($orphan['missingTitle']);
            $repository->rememberWithPoster(array_replace($item, [
                'item_id' => 'titled-movie', 'item_type' => 'Movie', 'title' => 'Saved poster',
                'series_name' => '', 'poster_id' => 'titled-movie', 'evidence' => 'live', 'status' => 'resolved',
            ]));
            $byId = array_column($manager->status()['posters'], null, 'id');
            self::assertSame('Saved poster', $byId['titled-movie']['title']);
            self::assertFalse($byId['titled-movie']['missingTitle']);
            $repository->rememberWithPoster($item + []);
            self::assertSame('dismissed', $repository->item('gone-episode')['evidence']);
            $live = true;
            $group = $manager->status()['groups'][0];
            try {
                $manager->link($group['ids'], $group['fingerprint'], 'series-current');
                self::fail('A current conflicting episode must not be remapped.');
            } catch (RuntimeException) {
                self::assertNull($repository->item('gone-episode')['poster_id']);
            }
            $live = false;
            $incomplete = true;
            try {
                $manager->link($group['ids'], $group['fingerprint'], 'series-current');
                self::fail('Incomplete metadata must not establish absence.');
            } catch (RuntimeException) {
                self::assertNull($repository->item('gone-episode')['poster_id']);
            }
        } finally {
            foreach (['artwork_images', 'artwork_posters', 'artwork_items', 'artwork_sources'] as $table) {
                $database->getDibi()->delete($table)->where('source_key = %s', $repository->scope)->execute();
            }
        }
    }

    public function testStatusKeepsListTotalsSeparateFromSavedImagesOnEveryPage(): void
    {
        $database = Container::db();
        $base = 'https://manager-pages-' . bin2hex(random_bytes(8)) . '.invalid';
        $repository = new ArtworkRepository($database, ThemePlaybackExclusions::serverKey($base));
        $repository->anchor('server-pages');
        $manager = new ArtworkManager($database, new JellyfinClient($base, 'synthetic', true), $repository);
        try {
            for ($i = 1; $i <= 12; ++$i) {
                $item = [
                    'item_id' => 'review-' . $i, 'item_type' => 'Movie', 'title' => 'Title ' . $i,
                    'series_name' => '', 'library' => 'Movies', 'poster_id' => null, 'observed_at' => 0,
                    'evidence' => 'legacy', 'status' => 'review', 'next_attempt' => 0,
                ];
                $repository->remember($item);
                if ($i < 12) {
                    $repository->rememberWithPoster(array_replace($item, [
                        'item_id' => 'item-' . $i, 'poster_id' => 'poster-' . $i, 'status' => 'resolved', 'evidence' => 'live',
                    ]));
                }
            }
            foreach ([1, 2] as $page) {
                $status = $manager->status($page);
                self::assertSame(11, $status['posterCount']);
                self::assertSame(12, $status['groupCount']);
                self::assertSame(0, $status['summary']['saved']);
                self::assertCount($page === 1 ? 10 : 1, $status['posters']);
                self::assertCount($page === 1 ? 10 : 2, $status['groups']);
            }
        } finally {
            foreach (['artwork_images', 'artwork_posters', 'artwork_items', 'artwork_sources'] as $table) {
                $database->getDibi()->delete($table)->where('source_key = %s', $repository->scope)->execute();
            }
        }
    }

    public function testStatusGroupsCaseSensitivelyUnderOnlyFullGroupBy(): void
    {
        $database = Container::db();
        $dibi = $database->getDibi();
        $isSqlite = $database->getPlatform()->isSqlite();
        $previousMode = $isSqlite ? null : (string) $dibi->query('SELECT @@SESSION.sql_mode')->fetchSingle();
        $base = 'https://manager-strict-' . bin2hex(random_bytes(8)) . '.invalid';
        $repository = new ArtworkRepository($database, ThemePlaybackExclusions::serverKey($base));
        $repository->anchor('server-strict');
        foreach ([
            ['id' => 'strict-1', 'title' => 'Alien', 'library' => 'Movies'],
            ['id' => 'strict-2', 'title' => 'alien', 'library' => 'Movies'],
            ['id' => 'strict-3', 'title' => 'Alien', 'library' => 'movies'],
        ] as $row) {
            $repository->remember([
                'item_id' => $row['id'],
                'item_type' => 'Movie',
                'title' => $row['title'],
                'series_name' => '',
                'library' => $row['library'],
                'poster_id' => null,
                'observed_at' => 0,
                'evidence' => 'legacy',
                'status' => 'review',
                'next_attempt' => 0,
            ]);
        }

        try {
            if (!$isSqlite) {
                $dibi->query("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',ONLY_FULL_GROUP_BY')");
            }
            $manager = new ArtworkManager($database, new JellyfinClient($base, 'synthetic', true), $repository);
            $status = $manager->status();
            self::assertCount(3, $status['groups']);
        } finally {
            if ($previousMode !== null) {
                $dibi->query('SET SESSION sql_mode = %s', $previousMode);
            }
            foreach (['artwork_images', 'artwork_posters', 'artwork_items', 'artwork_sources'] as $table) {
                $dibi->delete($table)->where('source_key = %s', $repository->scope)->execute();
            }
        }
    }
}
