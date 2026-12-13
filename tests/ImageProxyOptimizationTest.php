<?php

declare(strict_types=1);

use Mk\Framework\Database;
use Mk\Framework\Jellyfin\ArtworkRepository;
use Mk\Framework\Jellyfin\ArtworkResolver;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use PHPUnit\Framework\TestCase;

final class ImageProxyOptimizationTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The sqlite3 extension is not available.');
        }

        $this->tempDir = sys_get_temp_dir() . '/jellydash-img-opt-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testRetainedJellyfinPosterConditionalCheckSkipsBlobRead(): void
    {
        $db = Database::sqlite(':memory:');
        $scope = str_repeat('a', 64);
        $artwork = new ArtworkRepository($db, $scope);
        $artwork->anchor('server-one');

        $body = 'fake-retained-jpeg-payload-bytes';
        $sha = hash('sha256', $body);
        $db->getDibi()->insert('artwork_items', [
            'source_key' => $scope,
            'item_id' => 'movie-1',
            'item_type' => 'Movie',
            'title' => 'Dune',
            'series_name' => '',
            'library' => 'Movies',
            'poster_id' => 'movie-1',
            'observed_at' => 1000,
            'evidence' => 'observed',
            'status' => 'ready',
            'next_attempt' => 0,
        ])->execute();
        $db->getDibi()->insert('artwork_posters', [
            'source_key' => $scope,
            'poster_id' => 'movie-1',
            'kind' => 'Movie',
            'presence' => 1,
            'suppressed' => 0,
        ])->execute();
        $db->getDibi()->insert('artwork_images', [
            'source_key' => $scope,
            'poster_id' => 'movie-1',
            'body' => $body,
            'content_type' => 'image/jpeg',
            'tag' => 'tag-1',
            'body_size' => strlen($body),
            'sha256' => $sha,
            'saved_at' => 1000,
        ])->execute();

        $resolver = new ArtworkResolver($db, $artwork);

        $queries = [];
        $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$queries): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0) {
                $queries[] = $event->sql;
            }
        };

        $hit = $resolver->image('movie-1', false, false, 'W/"' . $sha . '"');
        self::assertIsArray($hit);
        self::assertTrue($hit['not_modified'] ?? false);
        self::assertSame('"' . $sha . '"', $hit['etag']);

        foreach ($queries as $sql) {
            if (stripos($sql, 'artwork_images') !== false) {
                self::assertStringNotContainsString('SELECT *', strtoupper($sql));
                self::assertStringNotContainsString('BODY,', strtoupper($sql));
            }
        }

        // Stale ETag falls through and returns the actual image body.
        $miss = $resolver->image('movie-1', false, false, '"stale-etag"');
        self::assertIsArray($miss);
        self::assertArrayNotHasKey('not_modified', $miss);
        self::assertSame($body, $miss['body']);
        self::assertSame($sha, $miss['sha256']);
    }

    public function testRetainedExternalPosterConditionalCheckSkipsBodiesTable(): void
    {
        $db = Database::sqlite(':memory:');
        $scope = str_repeat('b', 64);
        $artwork = new ArtworkRepository($db, $scope);
        $artwork->anchor('server-ext');

        $body = 'fake-external-webp-bytes';
        $sha = hash('sha256', $body);
        $item = [
            'source_key' => $scope,
            'item_id' => 'movie-ext',
            'item_type' => 'Movie',
            'title' => 'Arrival',
            'series_name' => '',
            'library' => 'Movies',
            'poster_id' => 'movie-ext',
            'observed_at' => 1000,
            'evidence' => 'observed',
            'status' => 'review',
            'next_attempt' => 0,
        ];
        $db->getDibi()->insert('artwork_items', $item)->execute();
        $db->getDibi()->insert('artwork_posters', [
            'source_key' => $scope,
            'poster_id' => 'movie-ext',
            'kind' => 'Movie',
            'presence' => 0,
            'suppressed' => 0,
        ])->execute();
        $identityMethod = new \ReflectionMethod(ArtworkRepository::class, 'externalIdentityKey');
        $identityKey = (string) $identityMethod->invoke(null, $item);
        $db->getDibi()->insert('artwork_external_bindings', [
            'source_key' => $scope,
            'item_id' => 'movie-ext',
            'identity_key' => $identityKey,
            'kind' => 'movie',
            'verified_id' => '329865',
            'identity_conflict' => 0,
            'tmdb_id' => '329865',
            'poster_path' => '/arrival.jpg',
            'selected_title' => 'Arrival',
            'selected_year' => 2016,
            'asset_key' => 'asset-1',
            'presence' => 0,
            'state' => 'saved',
            'origin' => 'automatic',
            'suppressed' => 0,
            'suppressed_by' => '',
            'snoozed_until' => 0,
            'revision' => 1,
            'next_attempt' => 0,
            'attempts' => 0,
            'expires_at' => time() + 86400,
        ])->execute();
        $db->getDibi()->insert('artwork_external_assets', [
            'source_key' => $scope,
            'asset_key' => 'asset-1',
            'revision' => 1,
            'kind' => 'movie',
            'provider_id' => '329865',
            'poster_path' => '/arrival.jpg',
            'title' => 'Arrival',
            'year' => 2016,
            'body_size' => strlen($body),
            'content_type' => 'image/webp',
            'sha256' => $sha,
            'saved_at' => time(),
            'expires_at' => time() + 86400,
        ])->execute();
        $db->getDibi()->insert('artwork_external_bodies', [
            'source_key' => $scope,
            'asset_key' => 'asset-1',
            'body' => $body,
        ])->execute();

        $resolver = new ArtworkResolver($db, $artwork);

        $queries = [];
        $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$queries): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0) {
                $queries[] = $event->sql;
            }
        };

        $hit = $resolver->image('movie-ext', false, false, '"other", "' . $sha . '"');
        self::assertIsArray($hit);
        self::assertTrue($hit['not_modified'] ?? false);
        self::assertSame('"' . $sha . '"', $hit['etag']);

        foreach ($queries as $sql) {
            self::assertStringNotContainsString('artwork_external_bodies', strtolower($sql));
        }

        $miss = $resolver->image('movie-ext', false, false, '"different"');
        self::assertIsArray($miss);
        self::assertSame($body, $miss['body']);
    }

    public function testVerifyBoundIdentityCachedReusesRecentResultAndNeverCachesMismatch(): void
    {
        $calls = 0;
        $returnedServerId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $requester = static function (string $url) use (&$calls, &$returnedServerId): array {
            ++$calls;
            self::assertStringEndsWith('/System/Info', $url);

            return ['Id' => $returnedServerId];
        };

        $connection = new JellyfinConnection(
            source: 'database',
            endpoint: 'https://jf.example.test',
            key: 'secret-token',
            verifyTls: true,
            revision: 1,
            storageScope: str_repeat('c', 64),
            boundServerId: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            linkUrl: null,
            id: JellyfinConnection::PRIMARY_ID,
            name: 'Primary',
            enabled: true,
        );

        $client = new JellyfinClient(requester: $requester, connection: $connection);
        $cacheDir = $this->tempDir . '/identity';

        $client->verifyBoundIdentityCached(60, $cacheDir, 1_800_000_000);
        self::assertSame(1, $calls);

        // Within TTL: zero upstream /System/Info calls.
        $client->verifyBoundIdentityCached(60, $cacheDir, 1_800_000_030);
        self::assertSame(1, $calls);

        // Past TTL: verifies live again.
        $client->verifyBoundIdentityCached(60, $cacheDir, 1_800_000_065);
        self::assertSame(2, $calls);

        // Revision change invalidates cache immediately.
        $updated = new JellyfinConnection(
            source: 'database',
            endpoint: 'https://jf.example.test',
            key: 'secret-token',
            verifyTls: true,
            revision: 2,
            storageScope: str_repeat('c', 64),
            boundServerId: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            linkUrl: null,
            id: JellyfinConnection::PRIMARY_ID,
            name: 'Primary',
            enabled: true,
        );
        $updatedClient = new JellyfinClient(requester: $requester, connection: $updated);
        $returnedServerId = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

        try {
            $updatedClient->verifyBoundIdentityCached(60, $cacheDir, 1_800_000_066);
            self::fail('Expected different_server exception.');
        } catch (JellyfinConnectionException $error) {
            self::assertSame('different_server', $error->reason);
        }
        self::assertSame(3, $calls);

        // Mismatch was not cached; next call verifies again.
        $returnedServerId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $updatedClient->verifyBoundIdentityCached(60, $cacheDir, 1_800_000_067);
        self::assertSame(4, $calls);
    }

    private function removeDirectory(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $target = $path . '/' . $entry;
            if (is_dir($target)) {
                $this->removeDirectory($target);
            } else {
                @unlink($target);
            }
        }
        @rmdir($path);
    }
}
