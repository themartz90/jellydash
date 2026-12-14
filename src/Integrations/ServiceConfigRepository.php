<?php

declare(strict_types=1);

namespace Mk\Framework\Integrations;

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\SchemaReadyCache;

/**
 * Stores optional service integrations (Seerr and HTTP notification channels)
 * in the existing application database. Secrets are stored via CredentialStore
 * and never returned to the browser.
 *
 * @phpstan-type ServiceRow array{
 *   service_key: string,
 *   enabled: bool,
 *   settings: array<string, mixed>,
 *   has_secret: bool,
 *   credential_envelope: ?string,
 *   config_revision: int,
 *   updated_at_epoch: int,
 * }
 */
final class ServiceConfigRepository
{
    private readonly Database $database;
    private readonly \Dibi\Connection $db;
    private readonly CredentialStore $store;

    /** @var \WeakMap<\Dibi\Connection, true>|null */
    private static ?\WeakMap $schemaConnections = null;
    /** @var \WeakMap<\Dibi\Connection, \ArrayObject<string, mixed>>|null */
    private static ?\WeakMap $rowCache = null;

    public function __construct(
        ?Database $database = null,
        ?CredentialStore $store = null,
        bool $initializeSchema = true,
    ) {
        $this->database = $database ?? Container::db();
        $this->db = $this->database->getDibi();
        $this->store = $store ?? new CredentialStore();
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
        SchemaReadyCache::ensure($platform, 'service_integrations', static function () use ($platform): void {
            $platform->createTable(
                'CREATE TABLE IF NOT EXISTS `service_integrations` (
                    `service_key` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                    `enabled` tinyint(1) NOT NULL DEFAULT 1,
                    `settings_json` mediumtext NOT NULL,
                    `credential_envelope` mediumtext DEFAULT NULL,
                    `config_revision` bigint NOT NULL DEFAULT 1,
                    `updated_at_epoch` bigint NOT NULL DEFAULT 0
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS `service_integrations` (
                    `service_key` TEXT NOT NULL PRIMARY KEY COLLATE BINARY,
                    `enabled` INTEGER NOT NULL DEFAULT 1,
                    `settings_json` TEXT NOT NULL,
                    `credential_envelope` TEXT DEFAULT NULL,
                    `config_revision` INTEGER NOT NULL DEFAULT 1,
                    `updated_at_epoch` INTEGER NOT NULL DEFAULT 0
                )'
            );
        });
        self::$schemaConnections[$db] = true;
    }

    public static function invalidateCache(?\Dibi\Connection $connection = null): void
    {
        if (self::$rowCache === null) {
            return;
        }
        if ($connection === null) {
            self::$rowCache = null;
            return;
        }
        unset(self::$rowCache[$connection]);
    }

    /** @return ServiceRow|null */
    public function find(string $serviceKey): ?array
    {
        self::$rowCache ??= new \WeakMap();
        if (!isset(self::$rowCache[$this->db])) {
            /** @var \ArrayObject<string, mixed> $bucket */
            $bucket = new \ArrayObject();
            self::$rowCache[$this->db] = $bucket;
        }
        $bucket = self::$rowCache[$this->db];
        if ($bucket->offsetExists($serviceKey)) {
            /** @var ServiceRow|null $cached */
            $cached = $bucket[$serviceKey];
            return $cached;
        }

        $row = $this->db->select('*')->from('service_integrations')
            ->where('service_key = %s', $serviceKey)->fetch();
        $hydrated = $row instanceof \Dibi\Row ? $this->hydrate($row) : null;
        $bucket[$serviceKey] = $hydrated;

        return $hydrated;
    }

    /** @param ServiceRow $row */
    public function decodeSecret(#[\SensitiveParameter] array $row): string
    {
        $envelope = $row['credential_envelope'];
        if ($envelope === null || $envelope === '') {
            return '';
        }

        try {
            return $this->store->decode($envelope, self::credentialContext($row['service_key']));
        } catch (\RuntimeException|\InvalidArgumentException) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @param (callable(): void)|null $beforeWrite
     * @return ServiceRow
     */
    public function save(
        string $serviceKey,
        bool $enabled,
        array $settings,
        #[\SensitiveParameter] ?string $newSecret,
        bool $clearSecret,
        int $expectedRevision,
        ?callable $beforeWrite = null,
    ): array {
        $settingsJson = json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = time();

        $this->beginWrite();
        try {
            if ($beforeWrite !== null) {
                $beforeWrite();
            }

            $existingRow = $this->db->select('*')->from('service_integrations')
                ->where('service_key = %s', $serviceKey)->fetch();
            $existing = $existingRow instanceof \Dibi\Row ? $this->hydrate($existingRow) : null;

            if ($existing === null) {
                if ($expectedRevision !== 0) {
                    throw new ServiceConfigException('conflict');
                }
                $revision = 1;
                $envelope = ($newSecret !== null && $newSecret !== '')
                    ? $this->store->encode($newSecret, self::credentialContext($serviceKey))
                    : null;
                $this->db->insert('service_integrations', [
                    'service_key' => $serviceKey,
                    'enabled' => $enabled ? 1 : 0,
                    'settings_json' => $settingsJson,
                    'credential_envelope' => $envelope,
                    'config_revision' => $revision,
                    'updated_at_epoch' => $now,
                ])->execute();
            } else {
                if ($existing['config_revision'] !== $expectedRevision) {
                    throw new ServiceConfigException('conflict');
                }
                $revision = $expectedRevision + 1;
                if ($newSecret !== null && $newSecret !== '') {
                    $envelope = $this->store->encode($newSecret, self::credentialContext($serviceKey));
                } elseif ($clearSecret) {
                    $envelope = null;
                } else {
                    $envelope = $existing['credential_envelope'];
                }
                $this->db->update('service_integrations', [
                    'enabled' => $enabled ? 1 : 0,
                    'settings_json' => $settingsJson,
                    'credential_envelope' => $envelope,
                    'config_revision' => $revision,
                    'updated_at_epoch' => $now,
                ])->where('service_key = %s AND config_revision = %i', $serviceKey, $expectedRevision)->execute();
                if ($this->db->getAffectedRows() !== 1) {
                    throw new ServiceConfigException('conflict');
                }
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            try {
                $this->db->rollback();
            } catch (\Throwable) {
            }
            if ($e instanceof ServiceConfigException) {
                throw $e;
            }
            throw new ServiceConfigException('database_failed', previous: $e);
        }

        self::invalidateCache($this->db);

        return [
            'service_key' => $serviceKey,
            'enabled' => $enabled,
            'settings' => $settings,
            'has_secret' => $envelope !== null && $envelope !== '',
            'credential_envelope' => $envelope,
            'config_revision' => $revision,
            'updated_at_epoch' => $now,
        ];
    }

    /** @param (callable(): void)|null $beforeWrite */
    public function delete(string $serviceKey, int $expectedRevision, ?callable $beforeWrite = null): void
    {
        $this->beginWrite();
        try {
            if ($beforeWrite !== null) {
                $beforeWrite();
            }

            $existingRow = $this->db->select('config_revision')->from('service_integrations')
                ->where('service_key = %s', $serviceKey)->fetch();
            if (!$existingRow instanceof \Dibi\Row) {
                if ($expectedRevision !== 0) {
                    throw new ServiceConfigException('conflict');
                }
                $this->db->commit();
                self::invalidateCache($this->db);
                return;
            }

            if ((int) $existingRow['config_revision'] !== $expectedRevision) {
                throw new ServiceConfigException('conflict');
            }

            $this->db->delete('service_integrations')
                ->where('service_key = %s AND config_revision = %i', $serviceKey, $expectedRevision)
                ->execute();
            if ($this->db->getAffectedRows() !== 1) {
                throw new ServiceConfigException('conflict');
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            try {
                $this->db->rollback();
            } catch (\Throwable) {
            }
            if ($e instanceof ServiceConfigException) {
                throw $e;
            }
            throw new ServiceConfigException('database_failed', previous: $e);
        }

        self::invalidateCache($this->db);
    }

    private function beginWrite(): void
    {
        if ($this->database->getPlatform()->isSqlite()) {
            $this->db->query('BEGIN IMMEDIATE');
            return;
        }
        $this->db->begin();
    }

    /** @return ServiceRow */
    private function hydrate(\Dibi\Row $row): array
    {
        $data = $row->toArray();
        $decoded = [];
        $rawSettings = (string) ($data['settings_json'] ?? '');
        if ($rawSettings !== '') {
            try {
                $parsed = json_decode($rawSettings, true, 16, JSON_THROW_ON_ERROR);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            } catch (\JsonException) {
            }
        }
        $envelope = $data['credential_envelope'] !== null ? (string) $data['credential_envelope'] : null;

        return [
            'service_key' => (string) $data['service_key'],
            'enabled' => (bool) $data['enabled'],
            'settings' => $decoded,
            'has_secret' => $envelope !== null && $envelope !== '',
            'credential_envelope' => $envelope,
            'config_revision' => (int) $data['config_revision'],
            'updated_at_epoch' => (int) ($data['updated_at_epoch'] ?? 0),
        ];
    }

    private static function credentialContext(string $serviceKey): string
    {
        return 'service_integration:' . $serviceKey;
    }
}
