<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Database;
use Mk\Framework\Integrations\CredentialStore;

/**
 * @phpstan-type ConnectionRow array{endpoint:?string,link_url:?string,credential_envelope:?string,verify_tls:bool,verified_server_id:?string,storage_scope:string,config_revision:int}
 */
final class JellyfinConnectionRepository
{
    private readonly \Dibi\Connection $db;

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
        $database->getPlatform()->createTable(
            'CREATE TABLE IF NOT EXISTS `jellyfin_connection` (
                `id` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                `endpoint` varchar(2048) DEFAULT NULL,
                `link_url` varchar(2048) DEFAULT NULL,
                `credential_envelope` mediumtext DEFAULT NULL,
                `verify_tls` tinyint NOT NULL,
                `verified_server_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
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
                `storage_scope` TEXT NOT NULL,
                `config_revision` INTEGER NOT NULL
            )'
        );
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
        ];
    }

    /** @param ConnectionRow $row */
    public function apiKey(#[\SensitiveParameter] array $row): string
    {
        if ($row['endpoint'] === null || $row['credential_envelope'] === null) {
            return '';
        }

        try {
            return $this->credentials->decode(
                $row['credential_envelope'],
                self::credentialContext($row['endpoint'], $row['verify_tls']),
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
    public function change(callable $operation): mixed
    {
        return (new HistoryWriteGuard($this->database))->run(function () use ($operation): mixed {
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
        ];

        try {
            if ($connection->revision === 1) {
                $this->db->insert('jellyfin_connection', ['id' => $connection->id] + $row)->execute();
            } else {
                $this->db->update('jellyfin_connection', $row)->where('id = %s', $connection->id)->execute();
            }
        } catch (\Dibi\Exception) {
            // Driver exceptions can carry SQL containing the credential envelope.
            throw new JellyfinConnectionException('storage_failed');
        }
    }

    private static function credentialContext(string $endpoint, bool $verifyTls): string
    {
        return 'jellyfin:' . JellyfinConnection::PRIMARY_ID . ':' . (int) $verifyTls . ':' . $endpoint;
    }
}
