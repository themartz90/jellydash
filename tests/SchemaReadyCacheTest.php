<?php

declare(strict_types=1);

use Mk\Framework\Database;
use Mk\Framework\DatabaseSchemaInitializer;
use Mk\Framework\Jellyfin\ArtworkRepository;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\SchemaReadyCache;
use PHPUnit\Framework\TestCase;

final class SchemaReadyCacheTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The sqlite3 extension is not available.');
        }

        $this->tempDir = sys_get_temp_dir() . '/jellydash-schema-cache-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/cache', 0775, true);
        SchemaReadyCache::setDirectory($this->tempDir . '/cache');
    }

    protected function tearDown(): void
    {
        SchemaReadyCache::setDirectory(null);
        $this->removeDirectory($this->tempDir);
    }

    public function testFreshConnectionSkipsDdlAfterInitialVerification(): void
    {
        $dbPath = $this->tempDir . '/app.sqlite';
        $first = Database::sqlite($dbPath);
        DatabaseSchemaInitializer::initialize($first);
        unset($first);

        // Simulate a brand-new HTTP request with a fresh connection to the same DB.
        SchemaReadyCache::reset();
        $second = Database::sqlite($dbPath);
        $queries = [];
        $second->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$queries): void {
            if (($event->type & \Dibi\Event::QUERY) !== 0) {
                $queries[] = preg_replace('/\s+/', ' ', trim($event->sql)) ?? $event->sql;
            }
        };

        $scope = str_repeat('a', 64);
        new PlayHistoryRepository($second);
        new ArtworkRepository($second, $scope);
        DatabaseSchemaInitializer::initialize($second);

        // Only the two lightweight SQLite fingerprint queries (PRAGMA schema_version + sqlite_master summary)
        // plus one runtime lookup for primary connection scope should run; zero CREATE/ALTER/PRAGMA table_info DDL.
        foreach ($queries as $sql) {
            self::assertStringNotContainsString('CREATE TABLE', strtoupper($sql));
            self::assertStringNotContainsString('CREATE INDEX', strtoupper($sql));
            self::assertStringNotContainsString('ALTER TABLE', strtoupper($sql));
            self::assertStringNotContainsString('PRAGMA TABLE_INFO', strtoupper($sql));
        }
        self::assertLessThanOrEqual(4, count($queries));
    }

    public function testExternalDdlInvalidatesStampAndRebuildsMissingSchema(): void
    {
        $dbPath = $this->tempDir . '/invalidated.sqlite';
        $first = Database::sqlite($dbPath);
        DatabaseSchemaInitializer::initialize($first);
        $first->getDibi()->query('DROP TABLE `seerr_requests`');
        unset($first);

        SchemaReadyCache::reset();
        $second = Database::sqlite($dbPath);
        self::assertFalse($second->getPlatform()->tableExists('seerr_requests'));

        DatabaseSchemaInitializer::initialize($second);
        self::assertTrue($second->getPlatform()->tableExists('seerr_requests'));
    }

    public function testSchemaRevisionMismatchTriggersReverification(): void
    {
        $dbPath = $this->tempDir . '/revision.sqlite';
        $first = Database::sqlite($dbPath);
        $runs = 0;
        SchemaReadyCache::ensure($first->getPlatform(), 'custom_component', static function () use (&$runs): void {
            ++$runs;
        });
        self::assertSame(1, $runs);

        // Tamper the cached stamp revision to simulate an app upgrade.
        foreach (glob($this->tempDir . '/cache/*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $data['revision'] = SchemaReadyCache::SCHEMA_REVISION - 1;
            file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
        }
        unset($first);

        SchemaReadyCache::reset();
        $second = Database::sqlite($dbPath);
        SchemaReadyCache::ensure($second->getPlatform(), 'custom_component', static function () use (&$runs): void {
            ++$runs;
        });
        self::assertSame(2, $runs);
    }

    public function testDatabasePlatformCachesColumnsAndInvalidatesOnAddColumn(): void
    {
        $db = Database::sqlite(':memory:');
        $platform = $db->getPlatform();
        $platform->createTable(
            'CREATE TABLE IF NOT EXISTS `sample` (`id` int PRIMARY KEY)',
            'CREATE TABLE IF NOT EXISTS `sample` (`id` INTEGER PRIMARY KEY)',
        );

        self::assertTrue($platform->columnExists('sample', 'id'));
        self::assertFalse($platform->columnExists('sample', 'extra'));

        $platform->addColumn('sample', '`extra` varchar(32) DEFAULT NULL', '`extra` TEXT DEFAULT NULL');
        self::assertTrue($platform->columnExists('sample', 'extra'));

        $platform->createIndexIfMissing('idx_sample_extra', 'sample', ['extra']);
        // Calling a second time hits the cached index list without failing.
        $platform->createIndexIfMissing('idx_sample_extra', 'sample', ['extra']);
    }

    public function testMemoryDatabaseWorksWithoutWritingStampFiles(): void
    {
        $db = Database::sqlite(':memory:');
        DatabaseSchemaInitializer::initialize($db);

        self::assertSame([], glob($this->tempDir . '/cache/*.json') ?: []);
        self::assertTrue($db->getPlatform()->tableExists('play_history'));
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
