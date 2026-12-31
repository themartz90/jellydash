<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Integrations\CredentialStore;
use Mk\Framework\SchemaReadyCache;

final class ArrConnectionRepository
{
    public const MAX_CONNECTIONS = 10;

    private readonly Database $database;
    private readonly \Dibi\Connection $db;
    private readonly CredentialStore $store;

    /** @var \WeakMap<\Dibi\Connection, true>|null */
    private static ?\WeakMap $schemaConnections = null;

    public function __construct(?Database $database = null, ?CredentialStore $store = null)
    {
        $this->database = $database ?? Container::db();
        $this->db = $this->database->getDibi();
        $this->store = $store ?? new CredentialStore();
        self::ensureSchema($this->database);
    }

    public static function ensureSchema(Database $database): void
    {
        $db = $database->getDibi();
        self::$schemaConnections ??= new \WeakMap();
        if (isset(self::$schemaConnections[$db])) {
            return;
        }

        $platform = $database->getPlatform();
        SchemaReadyCache::ensure($platform, 'arr_connections', static function () use ($platform): void {
            $platform->createTable(
                'CREATE TABLE IF NOT EXISTS `arr_connections` (
                    `id` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    `service_type` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    `display_name` varchar(128) NOT NULL,
                    `endpoint` varchar(2048) NOT NULL,
                    `endpoint_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    `external_url` varchar(2048) NOT NULL DEFAULT \'\',
                    `verify_tls` tinyint(1) NOT NULL DEFAULT 1,
                    `enabled` tinyint(1) NOT NULL DEFAULT 1,
                    `credential_envelope` mediumtext DEFAULT NULL,
                    `config_revision` bigint NOT NULL DEFAULT 1,
                    `created_at_epoch` bigint NOT NULL,
                    `updated_at_epoch` bigint NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uniq_arr_service_endpoint` (`service_type`, `endpoint_hash`),
                    KEY `idx_arr_connections_enabled` (`enabled`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS `arr_connections` (
                    `id` TEXT NOT NULL PRIMARY KEY COLLATE BINARY,
                    `service_type` TEXT NOT NULL COLLATE BINARY,
                    `display_name` TEXT NOT NULL,
                    `endpoint` TEXT NOT NULL,
                    `endpoint_hash` TEXT NOT NULL COLLATE BINARY,
                    `external_url` TEXT NOT NULL DEFAULT \'\',
                    `verify_tls` INTEGER NOT NULL DEFAULT 1,
                    `enabled` INTEGER NOT NULL DEFAULT 1,
                    `credential_envelope` TEXT DEFAULT NULL,
                    `config_revision` INTEGER NOT NULL DEFAULT 1,
                    `created_at_epoch` INTEGER NOT NULL,
                    `updated_at_epoch` INTEGER NOT NULL,
                    UNIQUE (`service_type`, `endpoint_hash`)
                )'
            );
            $platform->createSqliteIndex(
                'idx_arr_connections_enabled',
                'arr_connections',
                ['enabled'],
            );
        });
        self::$schemaConnections[$db] = true;
    }

    /** @return list<ArrConnection> */
    public function all(): array
    {
        $rows = $this->db->select('*')->from('arr_connections')->orderBy('service_type, display_name, id')->fetchAll();
        $items = array_map(fn (\Dibi\Row $row): ArrConnection => $this->hydrate($row->toArray()), $rows);

        usort($items, static fn (ArrConnection $a, ArrConnection $b): int =>
            strcmp($a->serviceType, $b->serviceType)
            ?: strcasecmp($a->displayName, $b->displayName)
            ?: strcmp($a->id, $b->id));

        return $items;
    }

    /** @return list<ArrConnection> */
    public function enabled(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (ArrConnection $connection): bool => $connection->enabled && $connection->hasSecret() && $connection->isValidServiceType(),
        ));
    }

    public function hasEnabled(): bool
    {
        return $this->enabled() !== [];
    }

    /** @return list<ArrConnection> */
    public function enabledByType(string $serviceType): array
    {
        $type = strtolower(trim($serviceType));

        return array_values(array_filter(
            $this->enabled(),
            static fn (ArrConnection $connection): bool => $connection->serviceType === $type,
        ));
    }

    /** @return list<string> */
    public function enabledTypes(): array
    {
        $types = [];
        foreach ($this->enabled() as $connection) {
            if (!in_array($connection->serviceType, $types, true)) {
                $types[] = $connection->serviceType;
            }
        }
        // Always order Sonarr before Radarr when both exist.
        usort($types, static fn (string $a, string $b): int =>
            array_search($a, ArrConnection::SERVICE_TYPES, true) <=> array_search($b, ArrConnection::SERVICE_TYPES, true));

        return $types;
    }

    public function find(string $id): ?ArrConnection
    {
        if (!self::isValidId($id)) {
            return null;
        }
        $row = $this->db->select('*')->from('arr_connections')->where('id = %s', $id)->fetch();

        return $row instanceof \Dibi\Row ? $this->hydrate($row->toArray()) : null;
    }

    public function create(ArrConnectionInput $input): ArrConnection
    {
        if ($input->apiKey === '') {
            throw new ArrApiException(ArrApiException::REASON_SECRET_REQUIRED);
        }

        $id = 'arr-' . bin2hex(random_bytes(8));
        $endpointHash = ArrConnectionInput::endpointHash($input->endpoint);
        $now = time();
        $envelope = $this->store->encode($input->apiKey, self::credentialContext($id));

        $this->beginWrite();
        try {
            $count = (int) $this->db->select('COUNT(*)')->from('arr_connections')->fetchSingle();
            if ($count >= self::MAX_CONNECTIONS) {
                throw new ArrApiException(ArrApiException::REASON_LIMIT_REACHED);
            }
            $duplicate = $this->db->select('id')->from('arr_connections')
                ->where('service_type = %s AND endpoint_hash = %s', $input->serviceType, $endpointHash)->fetchSingle();
            if ($duplicate !== null && $duplicate !== false) {
                throw new ArrApiException(ArrApiException::REASON_DUPLICATE);
            }

            try {
                $this->db->insert('arr_connections', [
                    'id' => $id,
                    'service_type' => $input->serviceType,
                    'display_name' => $input->displayName,
                    'endpoint' => $input->endpoint,
                    'endpoint_hash' => $endpointHash,
                    'external_url' => $input->externalUrl,
                    'verify_tls' => $input->verifyTls ? 1 : 0,
                    'enabled' => $input->enabled ? 1 : 0,
                    'credential_envelope' => $envelope,
                    'config_revision' => 1,
                    'created_at_epoch' => $now,
                    'updated_at_epoch' => $now,
                ])->execute();
            } catch (\Dibi\UniqueConstraintViolationException $e) {
                throw new ArrApiException(ArrApiException::REASON_DUPLICATE, previous: $e);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return new ArrConnection(
            $id,
            $input->serviceType,
            $input->displayName,
            $input->endpoint,
            $endpointHash,
            $input->externalUrl,
            $input->verifyTls,
            $input->enabled,
            $envelope,
            1,
            $now,
            $now,
        );
    }

    public function update(string $id, int $expectedRevision, ArrConnectionInput $input): ArrConnection
    {
        if (!self::isValidId($id)) {
            throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
        }

        $endpointHash = ArrConnectionInput::endpointHash($input->endpoint);
        $now = time();

        $this->beginWrite();
        try {
            $existing = $this->db->select('*')->from('arr_connections')->where('id = %s', $id)->fetch();
            if (!$existing instanceof \Dibi\Row) {
                throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
            }
            $row = $existing->toArray();
            if ((int) $row['config_revision'] !== $expectedRevision) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }
            if ((string) $row['service_type'] !== $input->serviceType) {
                throw new ArrApiException(ArrApiException::REASON_INVALID_SERVICE);
            }

            $duplicate = $this->db->select('id')->from('arr_connections')
                ->where('service_type = %s AND endpoint_hash = %s AND id != %s', $input->serviceType, $endpointHash, $id)
                ->fetchSingle();
            if ($duplicate !== null && $duplicate !== false) {
                throw new ArrApiException(ArrApiException::REASON_DUPLICATE);
            }

            if ($input->apiKey === '') {
                $this->hydrate($row)->assertSecretReusable($input);
            }
            $envelope = is_string($row['credential_envelope'] ?? null) ? $row['credential_envelope'] : null;
            if ($input->apiKey !== '') {
                $envelope = $this->store->encode($input->apiKey, self::credentialContext($id));
            }
            if ($envelope === null || $envelope === '') {
                throw new ArrApiException(ArrApiException::REASON_SECRET_REQUIRED);
            }

            $newRevision = $expectedRevision + 1;
            $this->db->update('arr_connections', [
                'display_name' => $input->displayName,
                'endpoint' => $input->endpoint,
                'endpoint_hash' => $endpointHash,
                'external_url' => $input->externalUrl,
                'verify_tls' => $input->verifyTls ? 1 : 0,
                'enabled' => $input->enabled ? 1 : 0,
                'credential_envelope' => $envelope,
                'config_revision' => $newRevision,
                'updated_at_epoch' => $now,
            ])->where('id = %s AND config_revision = %i', $id, $expectedRevision)->execute();

            if ($this->db->getAffectedRows() !== 1) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return new ArrConnection(
            $id,
            $input->serviceType,
            $input->displayName,
            $input->endpoint,
            $endpointHash,
            $input->externalUrl,
            $input->verifyTls,
            $input->enabled,
            $envelope,
            $newRevision,
            (int) $row['created_at_epoch'],
            $now,
        );
    }

    public function setEnabled(string $id, int $expectedRevision, bool $enabled): ArrConnection
    {
        if (!self::isValidId($id)) {
            throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
        }

        $now = time();
        $this->beginWrite();
        try {
            $existing = $this->db->select('*')->from('arr_connections')->where('id = %s', $id)->fetch();
            if (!$existing instanceof \Dibi\Row) {
                throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
            }
            $row = $existing->toArray();
            if ((int) $row['config_revision'] !== $expectedRevision) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }

            $newRevision = $expectedRevision + 1;
            $this->db->update('arr_connections', [
                'enabled' => $enabled ? 1 : 0,
                'config_revision' => $newRevision,
                'updated_at_epoch' => $now,
            ])->where('id = %s AND config_revision = %i', $id, $expectedRevision)->execute();

            if ($this->db->getAffectedRows() !== 1) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $row['enabled'] = $enabled ? 1 : 0;
        $row['config_revision'] = $newRevision;
        $row['updated_at_epoch'] = $now;

        return $this->hydrate($row);
    }

    public function delete(string $id, int $expectedRevision): void
    {
        if (!self::isValidId($id)) {
            throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
        }

        $this->beginWrite();
        try {
            $existing = $this->db->select('config_revision')->from('arr_connections')->where('id = %s', $id)->fetch();
            if (!$existing instanceof \Dibi\Row) {
                throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
            }
            if ((int) $existing['config_revision'] !== $expectedRevision) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }
            $this->db->delete('arr_connections')->where('id = %s AND config_revision = %i', $id, $expectedRevision)->execute();
            if ($this->db->getAffectedRows() !== 1) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function decodeApiKey(ArrConnection $connection): string
    {
        if (!$connection->hasSecret() || $connection->credentialEnvelope === null) {
            throw new ArrApiException(ArrApiException::REASON_SECRET_REQUIRED);
        }
        try {
            return $this->store->decode($connection->credentialEnvelope, self::credentialContext($connection->id));
        } catch (\Throwable $e) {
            throw new ArrApiException(ArrApiException::REASON_UNAUTHORIZED, previous: $e);
        }
    }

    public static function isValidId(string $id): bool
    {
        return preg_match('/\Aarr-[a-f0-9]{16}\z/', $id) === 1;
    }

    private static function credentialContext(string $id): string
    {
        return 'arr:' . $id;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): ArrConnection
    {
        return new ArrConnection(
            (string) $row['id'],
            (string) $row['service_type'],
            (string) $row['display_name'],
            (string) $row['endpoint'],
            (string) $row['endpoint_hash'],
            (string) ($row['external_url'] ?? ''),
            ((int) ($row['verify_tls'] ?? 1)) === 1,
            ((int) ($row['enabled'] ?? 1)) === 1,
            is_string($row['credential_envelope'] ?? null) ? $row['credential_envelope'] : null,
            (int) ($row['config_revision'] ?? 1),
            (int) ($row['created_at_epoch'] ?? 0),
            (int) ($row['updated_at_epoch'] ?? 0),
        );
    }

    private function beginWrite(): void
    {
        if ($this->database->getPlatform()->isSqlite()) {
            $this->db->query('BEGIN IMMEDIATE');
            return;
        }
        $this->db->begin();
    }
}
