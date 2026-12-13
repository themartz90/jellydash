<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Database;
use Mk\Framework\SchemaReadyCache;
use Mk\Framework\Integrations\CredentialStore;

/**
 * @phpstan-type ConnectionRow array{endpoint:?string,link_url:?string,credential_envelope:?string,verify_tls:bool,verified_server_id:?string,storage_scope:string,config_revision:int,display_name:string}
 * @phpstan-type SecondaryRow array{id:string,display_name:string,endpoint:string,link_url:?string,credential_envelope:string,verify_tls:bool,verified_server_id:string,storage_scope:string,config_revision:int,enabled:bool}
 */
final class JellyfinConnectionRepository
{
    private readonly \Dibi\Connection $db;
    /** @var \WeakMap<\Dibi\Connection, true>|null */
    private static ?\WeakMap $schemaConnections = null;

    public function __construct(
        private readonly Database $database,
        private readonly CredentialStore $credentials = new CredentialStore(),
        bool $initializeSchema = true,
    ) {
        $this->db = $database->getDibi();
        if ($initializeSchema) {
            self::ensureSchema($this->database);
        }
    }

    public static function ensureSchema(Database $database): void
    {
        $db = $database->getDibi();
        self::$schemaConnections ??= new \WeakMap();
        if (isset(self::$schemaConnections[$db])) {
            return;
        }

        $platform = $database->getPlatform();
        SchemaReadyCache::ensure($platform, 'jellyfin_connections', static function () use ($platform): void {
            $platform->createTable(
                'CREATE TABLE IF NOT EXISTS `jellyfin_connection` (
                    `id` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                    `endpoint` varchar(2048) DEFAULT NULL,
                    `link_url` varchar(2048) DEFAULT NULL,
                    `credential_envelope` mediumtext DEFAULT NULL,
                    `verify_tls` tinyint NOT NULL,
                    `verified_server_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                    `display_name` varchar(80) DEFAULT NULL,
                    `storage_scope` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    `config_revision` bigint NOT NULL,
                    CHECK (`id` = \'jellyfin-primary\')
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS `jellyfin_connection` (
                    `id` TEXT NOT NULL PRIMARY KEY CHECK (`id` = \'jellyfin-primary\'),
                    `endpoint` TEXT DEFAULT NULL,
                    `link_url` TEXT DEFAULT NULL,
                    `credential_envelope` TEXT DEFAULT NULL,
                    `verify_tls` INTEGER NOT NULL,
                    `verified_server_id` TEXT DEFAULT NULL,
                    `display_name` TEXT DEFAULT NULL,
                    `storage_scope` TEXT NOT NULL,
                    `config_revision` INTEGER NOT NULL
                )'
            );
            if (!$platform->columnExists('jellyfin_connection', 'display_name')) {
                try {
                    $platform->addColumn('jellyfin_connection', 'display_name varchar(80) DEFAULT NULL', 'display_name TEXT DEFAULT NULL');
                } catch (\Dibi\DriverException $error) {
                    if (!$platform->columnExists('jellyfin_connection', 'display_name')) {
                        throw $error;
                    }
                }
            }
            $platform->createTable(
                'CREATE TABLE IF NOT EXISTS jellyfin_secondary_connections (
                    id char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                    display_name varchar(80) NOT NULL, endpoint varchar(2048) NOT NULL, link_url varchar(2048) DEFAULT NULL,
                    credential_envelope mediumtext NOT NULL, verify_tls tinyint NOT NULL, enabled tinyint NOT NULL,
                    verified_server_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                    storage_scope char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE, config_revision bigint NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS jellyfin_secondary_connections (
                    id TEXT NOT NULL PRIMARY KEY, display_name TEXT NOT NULL, endpoint TEXT NOT NULL, link_url TEXT DEFAULT NULL,
                    credential_envelope TEXT NOT NULL, verify_tls INTEGER NOT NULL, enabled INTEGER NOT NULL,
                    verified_server_id TEXT NOT NULL UNIQUE, storage_scope TEXT NOT NULL UNIQUE, config_revision INTEGER NOT NULL
                )',
            );
        });
        self::$schemaConnections[$db] = true;
    }

    /** @return ConnectionRow|null */
    public function read(): ?array
    {
        $row = $this->db->select('*')->from('jellyfin_connection')
            ->where('id = %s', JellyfinConnection::PRIMARY_ID)->fetch();
        if (!$row instanceof \Dibi\Row) {
            return null;
        }
        $data = $row->toArray();

        return [
            'endpoint' => $data['endpoint'] !== null ? (string) $data['endpoint'] : null,
            'link_url' => $data['link_url'] !== null ? (string) $data['link_url'] : null,
            'credential_envelope' => $data['credential_envelope'] !== null ? (string) $data['credential_envelope'] : null,
            'verify_tls' => (bool) $data['verify_tls'],
            'verified_server_id' => $data['verified_server_id'] !== null ? (string) $data['verified_server_id'] : null,
            'storage_scope' => (string) $data['storage_scope'],
            'config_revision' => (int) $data['config_revision'],
            'display_name' => (string) ($data['display_name'] ?? ''),
        ];
    }

    /** @return SecondaryRow|null */
    public function readSecondary(string $id): ?array
    {
        $row = $this->db->select('*')->from('jellyfin_secondary_connections')->where('id = %s', $id)->fetch();
        return $row instanceof \Dibi\Row ? self::secondaryData($row) : null;
    }

    /** @return list<SecondaryRow> */
    public function secondaryRows(): array
    {
        $result = [];
        foreach ($this->db->select('*')->from('jellyfin_secondary_connections')->orderBy('display_name')->orderBy('id')->fetchAll() as $row) {
            $result[] = self::secondaryData($row);
        }
        return $result;
    }

    /** @return SecondaryRow */
    private static function secondaryData(\Dibi\Row $row): array
    {
        $data = $row->toArray();
        return [
            'id' => (string) $data['id'], 'display_name' => (string) $data['display_name'],
            'endpoint' => (string) $data['endpoint'], 'link_url' => $data['link_url'] !== null ? (string) $data['link_url'] : null,
            'credential_envelope' => (string) $data['credential_envelope'], 'verify_tls' => (bool) $data['verify_tls'],
            'verified_server_id' => (string) $data['verified_server_id'], 'storage_scope' => (string) $data['storage_scope'],
            'config_revision' => (int) $data['config_revision'], 'enabled' => (bool) $data['enabled'],
        ];
    }

    /** @param ConnectionRow|SecondaryRow $row */
    public function apiKey(#[\SensitiveParameter] array $row, string $id = JellyfinConnection::PRIMARY_ID): string
    {
        if ($row['endpoint'] === null || $row['credential_envelope'] === null) {
            return '';
        }

        try {
            return $this->credentials->decode(
                $row['credential_envelope'],
                self::credentialContext($row['endpoint'], $row['verify_tls'], $id),
            );
        } catch (\RuntimeException|\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * Run the revision and History checks with the write. Probe the network before entering.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function change(callable $operation, ?string $secondaryId = null): mixed
    {
        try {
            $write = fn (): mixed => (new HistoryWriteGuard($this->database))->run(function () use ($operation): mixed {
                if ($this->database->getPlatform()->isSqlite()) {
                    $this->db->query('BEGIN IMMEDIATE');
                } else {
                    $this->db->begin();
                }

                try {
                    $result = $operation();
                    $this->db->commit();
                    JellyfinRuntime::invalidate($this->db);
                    return $result;
                } catch (\Throwable $e) {
                    $this->db->rollback();
                    throw $e;
                }
            });
            return $secondaryId === null
                ? $write()
                : (new JellyfinSecondaryActivity($this->database, $secondaryId))->run($write);
        } catch (HistoryWriteBusyException) {
            throw new JellyfinConnectionException('history_busy');
        } catch (\Dibi\Exception $error) {
            throw $this->databaseFailure($error);
        }
    }

    public function hasHistory(): bool
    {
        return $this->database->getPlatform()->tableExists('play_history')
            && $this->db->select('1')->from('play_history')->limit(1)->fetchSingle() !== null;
    }

    public function hasPendingSamples(string $scope): bool
    {
        return HistorySampleQueue::forDatabase($this->database, $scope)->hasPendingSamples();
    }

    /**
     * A nonempty identity recorded by a legacy collector can prove continuity.
     * Conflicting evidence takes precedence over any matching row.
     */
    public function recordedIdentityMatches(string $scope, string $serverId): ?bool
    {
        $matches = null;
        foreach ($this->recordedServerIds($scope) as $recorded) {
            if (ThemePlaybackExclusions::canonicalItemId($recorded) !== $serverId) {
                return false;
            }
            $matches = true;
        }

        return $this->capturedSessionIdentityMatches($scope, $serverId) ?? $matches;
    }

    /** @return iterable<string> */
    private function recordedServerIds(string $scope): iterable
    {
        $platform = $this->database->getPlatform();
        if ($platform->tableExists('artwork_sources')) {
            $id = $this->db->select('server_id')->from('artwork_sources')
                ->where('source_key = %s', $scope)->fetchSingle();
            if (is_string($id) && $id !== '') {
                yield $id;
            }
        }

        foreach (['movie_identity_state', 'movie_identity_items'] as $table) {
            if (!$platform->tableExists($table)) {
                continue;
            }
            $server = $this->jsonString('data_json', 'serverId');
            $ids = $this->db->select("DISTINCT {$server} AS jellyfin_server")->from($table)
                ->where('server_key = %s', $scope)->fetchPairs(null, 'jellyfin_server');
            foreach ($ids as $id) {
                if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1) {
                    yield $id;
                }
            }
        }

        if (!$platform->tableExists('play_history') || !$platform->columnExists('play_history', 'artwork_observation')) {
            return;
        }
        $source = $this->jsonString('artwork_observation', 'source');
        $server = $this->jsonString('artwork_observation', 'server');
        $ids = $this->db->select("DISTINCT {$server} AS jellyfin_server")->from('play_history')
            ->where("{$source} = %s", $scope)->fetchPairs(null, 'jellyfin_server');
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1) {
                yield $id;
            }
        }
    }

    private function jsonString(string $column, string $field): string
    {
        $document = "CASE WHEN JSON_VALID({$column}) THEN {$column} ELSE '{}' END";
        $path = "'$.{$field}'";
        $value = "JSON_EXTRACT({$document}, {$path})";
        if ($this->database->getPlatform()->isSqlite()) {
            return "CASE WHEN JSON_TYPE({$document}, {$path}) = 'text' THEN {$value} END COLLATE BINARY";
        }

        return "CAST(CASE WHEN JSON_TYPE({$value}) = BINARY 'STRING' THEN JSON_UNQUOTE({$value}) END AS BINARY)";
    }

    private function capturedSessionIdentityMatches(string $scope, string $serverId): ?bool
    {
        $platform = $this->database->getPlatform();
        if (!$platform->tableExists('history_playback_sessions')) {
            return null;
        }

        $representations = [$serverId];
        if (preg_match('/^[0-9a-f]{32}$/D', $serverId) === 1) {
            $dashed = substr($serverId, 0, 8) . '-' . substr($serverId, 8, 4) . '-' . substr($serverId, 12, 4)
                . '-' . substr($serverId, 16, 4) . '-' . substr($serverId, 20);
            $representations[] = $dashed;
            $representations[] = strtoupper($serverId);
            $representations[] = strtoupper($dashed);
        }
        $knownHashes = array_map(static fn (string $id): string => hash('sha256', $id), $representations);
        $fields = ['server_key'];
        if ($platform->columnExists('history_playback_sessions', 'pending_server_key')) {
            $fields[] = 'pending_server_key';
        }
        $matches = null;
        foreach ($fields as $field) {
            $hashes = $this->db->select('DISTINCT %n AS server_hash', $field)->from('history_playback_sessions')
                ->where('source_key = %s AND %n <> %s', $scope, $field, hash('sha256', ''))
                ->limit(count($knownHashes) + 1)->fetchPairs(null, 'server_hash');
            foreach ($hashes as $hash) {
                if (!in_array($hash, $knownHashes, true)) {
                    return false;
                }
                $matches = true;
            }
        }

        return $matches;
    }

    public function write(JellyfinConnection $connection): void
    {
        $override = $connection->source === 'database';
        $row = [
            'endpoint' => $override ? $connection->endpoint : null,
            'link_url' => $override ? $connection->linkUrl : null,
            'credential_envelope' => $override ? $this->credentials->encode(
                $connection->apiKey(),
                self::credentialContext($connection->endpoint, $connection->verifyTls),
            ) : null,
            'verify_tls' => $connection->verifyTls ? 1 : 0,
            'verified_server_id' => $connection->boundServerId,
            'storage_scope' => $connection->storageScope,
            'config_revision' => $connection->revision,
            'display_name' => $connection->name !== '' ? $connection->name : null,
        ];

        try {
            if ($connection->revision === 1) {
                $this->db->insert('jellyfin_connection', ['id' => $connection->id] + $row)->execute();
            } else {
                $this->db->update('jellyfin_connection', $row)->where('id = %s', $connection->id)->execute();
            }
        } catch (\Dibi\Exception $error) {
            // Driver exceptions can carry SQL containing the credential envelope.
            throw $this->databaseFailure($error);
        }
    }

    public function assertRemoteAvailable(string $serverId, string $exceptId): void
    {
        if ($this->database->getPlatform()->tableExists('jellyfin_secondary_connections')
            && $this->db->select('1')->from('jellyfin_secondary_connections')
                ->where('verified_server_id = %s AND id <> %s', $serverId, $exceptId)->fetchSingle() !== null) {
            throw new JellyfinConnectionException('duplicate_server');
        }
    }

    /** Call under change() after the revision and verified identity have been checked. */
    public function writeSecondary(JellyfinConnection $connection): void
    {
        $row = [
            'display_name' => $connection->name, 'endpoint' => $connection->endpoint,
            'link_url' => $connection->linkUrl, 'verify_tls' => (int) $connection->verifyTls,
            'enabled' => (int) $connection->enabled, 'verified_server_id' => $connection->boundServerId,
            'storage_scope' => $connection->storageScope, 'config_revision' => $connection->revision,
            'credential_envelope' => $this->credentials->encode(
                $connection->apiKey(), self::credentialContext($connection->endpoint, $connection->verifyTls, $connection->id),
            ),
        ];
        try {
            if ($connection->revision === 1) {
                $this->db->insert('jellyfin_secondary_connections', ['id' => $connection->id] + $row)->execute();
            } else {
                $this->db->update('jellyfin_secondary_connections', $row)->where('id = %s', $connection->id)->execute();
            }
        } catch (\Dibi\Exception $error) {
            throw $this->databaseFailure($error);
        }
    }

    public function disableSecondary(string $id, int $revision): void
    {
        $this->db->update('jellyfin_secondary_connections', ['enabled' => 0, 'config_revision' => $revision + 1])
            ->where('id = %s AND config_revision = %i', $id, $revision)->execute();
    }

    private static function credentialContext(string $endpoint, bool $verifyTls, string $id = JellyfinConnection::PRIMARY_ID): string
    {
        return 'jellyfin:' . $id . ':' . (int) $verifyTls . ':' . $endpoint;
    }

    private function databaseFailure(\Dibi\Exception $error): JellyfinConnectionException
    {
        $code = (int) $error->getCode();
        $locked = $this->database->getPlatform()->isSqlite()
            ? in_array($code & 255, [5, 6], true)
            : in_array($code, [1205, 1213], true);
        return new JellyfinConnectionException($locked ? 'history_busy' : 'storage_failed');
    }
}
