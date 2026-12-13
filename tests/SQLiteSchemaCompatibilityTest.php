<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Downloads\DownloadRepository;
use Mk\Framework\Health\WorkerStatusRepository;
use Mk\Framework\Integrations\ConnectionRepository;
use Mk\Framework\Jellyfin\MovieIdentityRepository;
use Mk\Framework\Jellyfin\MovieReplacements;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\ThemePlaybackExclusions;
use Mk\Framework\Jellyseerr\SeerrRequestRepository;
use Mk\Framework\Push\PushSubscriptionRepository;
use PHPUnit\Framework\TestCase;

final class SQLiteSchemaCompatibilityTest extends TestCase
{
    private \Dibi\Connection $dibi;
    private Database $database;

    protected function setUp(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The sqlite3 extension is not available.');
        }

        $this->dibi = new \Dibi\Connection([
            'driver' => 'sqlite3',
            'database' => ':memory:',
            'formatDate' => "'Y-m-d'",
            'formatDateTime' => "'Y-m-d H:i:s'",
        ]);
        $this->database = new Database($this->dibi);

        Container::reset();
        Container::set('db', $this->database);
        $this->resetSchemaState();
    }

    protected function tearDown(): void
    {
        Container::reset();
        $this->resetSchemaState();
    }

    public function testFreshDatabaseCreatesEveryOwnedTableAndIndex(): void
    {
        $this->initializeAllSchemas();

        $this->assertSame([
            'app_settings',
            'auth_remember_tokens',
            'download_completions',
            'download_connection_state',
            'history_capture_receipts',
            'history_playback_sessions',
            'integration_connections',
            'login_admissions',
            'login_attempts',
            'movie_identity_items',
            'movie_identity_state',
            'movie_replacements',
            'play_history',
            'push_subscriptions',
            'seerr_requests',
            'system_status',
            'theme_classification_state',
            'theme_item_classifications',
            'users',
        ], $this->tableNames());

        $this->assertSame([
            'idx_library',
            'idx_server_notified',
            'idx_server_started',
            'idx_started_at',
            'idx_user_name',
        ], $this->namedIndexes('play_history'));
        $this->assertSame(['idx_requested_at'], $this->namedIndexes('seerr_requests'));
        $this->assertSame(['idx_auth_remember_user'], $this->namedIndexes('auth_remember_tokens'));
        $this->assertSame(['idx_login_admissions_expiry', 'idx_login_admissions_source'], $this->namedIndexes('login_admissions'));
        $this->assertSame(['idx_theme_retry'], $this->namedIndexes('theme_item_classifications'));
        $this->assertSame(['idx_movie_replacement_target'], $this->namedIndexes('movie_replacements'));
        $this->assertSame(['idx_integration_connection_enabled'], $this->namedIndexes('integration_connections'));
        $this->assertSame(['idx_download_state_due'], $this->namedIndexes('download_connection_state'));
        $this->assertSame(['idx_download_completion_recent'], $this->namedIndexes('download_completions'));
    }

    public function testLegacyThemeObservationsGainVersionWithoutLosingClassification(): void
    {
        $this->dibi->query('CREATE TABLE theme_item_classifications (
            server_key TEXT NOT NULL, item_id TEXT NOT NULL, item_type TEXT NOT NULL,
            classification TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
            next_retry_epoch INTEGER DEFAULT NULL, updated_at_epoch INTEGER NOT NULL,
            PRIMARY KEY (server_key, item_id))');
        $this->dibi->insert('theme_item_classifications', [
            'server_key' => 'legacy-observation', 'item_id' => 'old-theme', 'item_type' => 'Audio',
            'classification' => 'theme', 'updated_at_epoch' => 1000,
        ])->execute();
        $themes = new ThemePlaybackExclusions($this->database, 'legacy-observation');
        $this->assertSame('theme', $themes->classification('old-theme'));
        $this->assertSame(0, (int) $this->dibi->select('observation_version')->from('theme_item_classifications')->fetchSingle());
        $themes->remember('old-theme', 'Audio', 'ordinary', 1100);
        $this->assertSame('ordinary', $themes->classification('old-theme'));
        $this->assertSame(1, (int) $this->dibi->select('observation_version')->from('theme_item_classifications')->fetchSingle());
    }

    public function testEnvironmentConnectionUsesSQLiteSafetySettings(): void
    {
        $databasePath = tempnam(sys_get_temp_dir(), 'jellydash_sqlite_');
        $this->assertNotFalse($databasePath);

        try {
            $result = $this->runConnectionProbe($databasePath);
            $this->assertSame(0, $result['exitCode'], $result['error'] . $result['output']);

            $data = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($data);
            $this->assertSame('sqlite3', $data['driver']);
            $this->assertSame('wal', strtolower((string) $data['journalMode']));
            $this->assertSame(5000, $data['busyTimeout']);
            $this->assertSame('2026-08-11 12:34:56', $data['dateTime']);
        } finally {
            @unlink($databasePath);
            @unlink($databasePath . '-shm');
            @unlink($databasePath . '-wal');
        }
    }

    public function testSchemaInitializationPreservesRowsAndUpgradesNotifiedColumn(): void
    {
        $this->initializeAllSchemas();
        $this->dibi->insert('movie_identity_items', [
            'server_key' => str_repeat('1', 64), 'item_id' => 'Identity-Movie ',
            'data_json' => '{"title":"Original movie","providers":{"Tmdb":"123"}}',
        ])->execute();
        $this->dibi->insert('movie_identity_state', [
            'server_key' => str_repeat('1', 64), 'data_json' => '{"scan":"running","offset":100}',
            'lease_token' => str_repeat('f', 64), 'lease_until_epoch' => 2000,
        ])->execute();
        $this->dibi->insert('movie_replacements', [
            'server_key' => str_repeat('1', 64),
            'item_id' => 'Old-Movie ',
            'replacement_id' => 'Current-Movie',
        ])->execute();
        $this->dibi->insert('users', [
            'username' => 'sqlite-schema-user',
            'password' => 'not-used',
            'name' => 'SQLite Schema User',
            'role' => 2,
        ])->execute();
        $userId = (int) $this->dibi->select('id')->from('users')->fetchSingle();
        $this->dibi->insert('auth_remember_tokens', [
            'user_id' => $userId,
            'selector' => str_repeat('c', 24),
            'validator_hash' => str_repeat('d', 64),
            'expires_at' => '2026-11-11 12:00:00',
            'created_at' => '2026-08-11 12:00:00',
            'last_used_at' => '2026-08-11 12:00:00',
        ])->execute();
        $this->dibi->insert('play_history', [
            'session_key' => 'sqlite-session',
            'item_id' => 'sqlite-item',
            'item_type' => 'Movie',
            'play_method' => 'DirectPlay',
            'watched_sec' => 300,
            'runtime_sec' => 3600,
            'started_at' => '2026-08-11 12:00:00',
            'updated_at' => '2026-08-11 12:05:00',
        ])->execute();
        $this->dibi->query('DROP INDEX `idx_server_notified`');
        $this->dibi->query('ALTER TABLE `play_history` DROP COLUMN `notified`');
        $this->dibi->query('ALTER TABLE `play_history` DROP COLUMN `library_resolved_at`');
        $this->dibi->query('ALTER TABLE `seerr_requests` DROP COLUMN `requested_at_epoch`');
        foreach (['notification_attempts', 'notification_claim_token', 'notification_claimed_at_epoch', 'notification_next_attempt_at_epoch'] as $column) {
            $this->dibi->query('ALTER TABLE `play_history` DROP COLUMN %n', $column);
            $this->dibi->query('ALTER TABLE `seerr_requests` DROP COLUMN %n', $column);
        }
        foreach (['auth_generation', 'previous_validator_hash', 'rotation_nonce', 'rotation_valid_until'] as $column) {
            $this->dibi->query('ALTER TABLE `auth_remember_tokens` DROP COLUMN %n', $column);
        }
        $this->dibi->query('ALTER TABLE `users` DROP COLUMN `auth_generation`');
        $this->dibi->query('ALTER TABLE `login_attempts` DROP COLUMN `window_started_at`');
        $this->dibi->query('DROP INDEX `idx_login_attempts_updated`');
        $this->dibi->query('DROP INDEX `idx_push_subscription_user`');

        $this->resetSchemaState();
        $this->initializeAllSchemas();

        $replacement = $this->dibi->select('server_key, item_id, replacement_id')->from('movie_replacements')->fetch();
        $this->assertNotFalse($replacement);
        $this->assertSame('Old-Movie ', (string) $replacement['item_id']);
        $this->assertSame('Current-Movie', (string) $replacement['replacement_id']);
        $identity = $this->dibi->select('item_id, data_json')->from('movie_identity_items')->fetch();
        $this->assertNotFalse($identity);
        $this->assertSame('Identity-Movie ', (string) $identity['item_id']);
        $this->assertSame('{"title":"Original movie","providers":{"Tmdb":"123"}}', (string) $identity['data_json']);
        $identityState = $this->dibi->select('data_json, lease_token, lease_until_epoch')->from('movie_identity_state')->fetch();
        $this->assertNotFalse($identityState);
        $this->assertSame('{"scan":"running","offset":100}', (string) $identityState['data_json']);
        $this->assertSame(str_repeat('f', 64), (string) $identityState['lease_token']);
        $this->assertSame(2000, (int) $identityState['lease_until_epoch']);
        $row = $this->dibi->select('watched_sec, notified, library_resolved_at, notification_attempts, notification_claim_token, notification_claimed_at_epoch, notification_next_attempt_at_epoch')->from('play_history')->fetch();
        $this->assertNotFalse($row);
        $this->assertSame(300, (int) $row['watched_sec']);
        $this->assertNull($this->dibi->select('window_started_at')->from('login_attempts')->fetchSingle());
        $this->assertArrayHasKey(
            'idx_login_attempts_updated',
            $this->dibi->getDatabaseInfo()->getTable('login_attempts')->getIndexes(),
        );
        $this->assertArrayHasKey(
            'idx_push_subscription_user',
            $this->dibi->getDatabaseInfo()->getTable('push_subscriptions')->getIndexes(),
        );
        $this->assertSame(1, (int) $row['notified']);
        $this->assertNull($row['library_resolved_at']);
        $this->assertSame(0, (int) $row['notification_attempts']);
        $this->assertNull($row['notification_claim_token']);
        $this->assertNull($row['notification_claimed_at_epoch']);
        $this->assertNull($row['notification_next_attempt_at_epoch']);
        $this->assertTrue($this->database->getPlatform()->columnExists('seerr_requests', 'requested_at_epoch'));
        foreach (['notification_attempts', 'notification_claim_token', 'notification_claimed_at_epoch', 'notification_next_attempt_at_epoch'] as $column) {
            $this->assertTrue($this->database->getPlatform()->columnExists('seerr_requests', $column));
        }
        $this->assertSame(0, (int) $this->dibi->select('auth_generation')->from('users')->fetchSingle());
        $remember = $this->dibi->select('auth_generation, previous_validator_hash, rotation_nonce, rotation_valid_until')
            ->from('auth_remember_tokens')->fetch();
        $this->assertNotFalse($remember);
        $this->assertSame(0, (int) $remember['auth_generation']);
        $this->assertNull($remember['previous_validator_hash']);
        $this->assertNull($remember['rotation_nonce']);
        $this->assertSame(0, (int) $remember['rotation_valid_until']);
    }

    public function testCoreWritesUseSQLiteConstraintAndAutoincrementSemantics(): void
    {
        $this->initializeAllSchemas();

        $userId = $this->database->addAuthUser('sqlite-user', 'password-123', 'SQLite User', Authorization::ROLE_ADMIN);
        $this->assertGreaterThan(0, $userId);

        AppSettings::set('sqlite_test', 'first');
        AppSettings::set('sqlite_test', 'updated');
        $this->assertSame('updated', AppSettings::get('sqlite_test'));

        $subscriptions = new PushSubscriptionRepository($this->database);
        $endpoint = 'https://updates.push.services.mozilla.com/wpush/v2/sqlite-fixture';
        $subscriptions->save($endpoint, $this->encodedBytes(65), $this->encodedBytes(16), 'First agent');
        $subscriptions->save($endpoint, $this->encodedBytes(65), $this->encodedBytes(16), 'Updated agent');
        $this->assertSame(1, $subscriptions->count());

        $requests = new SeerrRequestRepository($this->database);
        $now = (new DateTimeImmutable('now', new DateTimeZone(Config::timezone())))->format('Y-m-d H:i:s');
        $request = [
            'request_id' => 42,
            'media_type' => 'movie',
            'tmdb_id' => 84,
            'title' => 'SQLite Movie',
            'request_status' => 1,
            'media_status' => 2,
            'is_4k' => 0,
            'requested_at' => $now,
            'requested_at_epoch' => time(),
            'notified' => 0,
            'created_at' => $now,
        ];
        $requests->insert($request);
        $requests->insert($request);
        $this->assertSame(1, $requests->count());
        $this->assertCount(1, $requests->claimUnnotified());
        $this->assertSame([], $requests->claimUnnotified());
    }

    public function testRecentlyAddedPreferenceDefaultsOnAndCanBeToggled(): void
    {
        $previousValue = AppSettings::get('show_recently_added');

        try {
            AppSettings::set('show_recently_added', null);
            $this->assertTrue(AppSettings::bool('show_recently_added', true));

            AppSettings::set('show_recently_added', '0');
            $this->assertFalse(AppSettings::bool('show_recently_added', true));

            AppSettings::set('show_recently_added', '1');
            $this->assertTrue(AppSettings::bool('show_recently_added', true));
        } finally {
            AppSettings::set('show_recently_added', $previousValue);
        }
    }

    private function initializeAllSchemas(): void
    {
        $this->database->ensureAuthSchema();
        AppSettings::set('schema_test', 'ok');
        new PlayHistoryRepository($this->database);
        new ThemePlaybackExclusions($this->database);
        new MovieReplacements($this->database);
        new MovieIdentityRepository($this->database);
        new PushSubscriptionRepository($this->database);
        new SeerrRequestRepository($this->database);
        WorkerStatusRepository::ensureSchema($this->database);
        ConnectionRepository::ensureSchema($this->database);
        DownloadRepository::ensureSchema($this->database);
    }

    /** @return list<string> */
    private function tableNames(): array
    {
        $tables = $this->dibi->getDatabaseInfo()->getTableNames();
        $tables = array_values(array_filter($tables, static fn (string $table): bool => $table !== 'sqlite_sequence'));
        sort($tables);

        return $tables;
    }

    /** @return list<string> */
    private function namedIndexes(string $table): array
    {
        $names = [];
        foreach ($this->dibi->query('PRAGMA index_list(%n)', $table)->fetchAll() as $row) {
            $name = (string) $row['name'];
            if (!str_starts_with($name, 'sqlite_autoindex_')) {
                $names[] = $name;
            }
        }
        sort($names);

        return $names;
    }

    private function encodedBytes(int $length): string
    {
        return rtrim(strtr(base64_encode(str_repeat('a', $length)), '+/', '-_'), '=');
    }

    /** @return array{exitCode: int, output: string, error: string} */
    private function runConnectionProbe(string $databasePath): array
    {
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment = array_replace($environment, [
            'APP_ENV' => 'testing',
            'DB_DRIVER' => 'sqlite3',
            'DB_NAME' => $databasePath,
        ]);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, ROOT_DIR . '/tests/fixtures/sqlite-connection-probe.php'],
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            ROOT_DIR,
            $environment,
        );
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exitCode' => proc_close($process),
            'output' => trim((string) $output),
            'error' => trim((string) $error),
        ];
    }

    private function resetSchemaState(): void
    {
        $properties = [
            [AppSettings::class, 'cache', null],
            [AppSettings::class, 'schemaConnections', null],
            [Database::class, 'authSchemaConnections', null],
            [PlayHistoryRepository::class, 'schemaConnections', null],
            [\Mk\Framework\Jellyfin\ThemePlaybackExclusions::class, 'schemaConnections', null],
            [MovieReplacements::class, 'schemaConnections', null],
            [MovieIdentityRepository::class, 'schemaConnections', null],
            [PushSubscriptionRepository::class, 'schemaConnections', null],
            [SeerrRequestRepository::class, 'schemaConnections', null],
            [WorkerStatusRepository::class, 'schemaConnections', null],
            [\Mk\Framework\Jellyfin\JellyfinConnectionRepository::class, 'schemaConnections', null],
            [ConnectionRepository::class, 'schemaConnections', null],
            [DownloadRepository::class, 'schemaConnections', null],
        ];

        foreach ($properties as [$class, $property, $value]) {
            (new \ReflectionClass($class))->getProperty($property)->setValue(null, $value);
        }
        \Mk\Framework\SchemaReadyCache::reset();
        if (isset($this->database)) {
            $this->database->getPlatform()->clearMetadataCache();
        }
    }
}
