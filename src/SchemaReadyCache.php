<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\Cache\AtomicJsonFile;

/**
 * Skips redundant per-request DDL and schema introspection once a database has
 * already been verified for the current schema revision and live schema
 * fingerprint.
 *
 * File stamps live under var/cache/schema/ (never in the database), so no
 * extra tables or app_settings rows are added. Any DDL change (upgrade,
 * backup restore, dropped table, or altered column) changes the live
 * fingerprint and automatically re-runs the component initializer.
 */
final class SchemaReadyCache
{
    /**
     * Bump whenever any repository adds or alters a table, column, or index so
     * existing deployments re-verify their schema on the first request after
     * upgrading.
     */
    public const SCHEMA_REVISION = 1;

    private static ?string $directoryOverride = null;

    /**
     * Per-connection cache of the live schema fingerprint and loaded stamp file
     * so multiple repositories on the same request share one fingerprint query
     * and one file read.
     *
     * @var \WeakMap<\Dibi\Connection, array{key: string, fingerprint: string, fileComponents: array<string, true>, verifiedOnConnection: array<string, true>}>|null
     */
    private static ?\WeakMap $connectionState = null;

    /**
     * Run $initializer unless this database has already been verified for
     * $component at the current schema revision and live DB fingerprint.
     *
     * @param callable(): void $initializer
     */
    public static function ensure(
        DatabasePlatform $platform,
        string $component,
        callable $initializer,
        bool $forceRefresh = false,
    ): void {
        $key = self::databaseCacheKey($platform);
        if ($key === null) {
            if ($forceRefresh) {
                $platform->clearMetadataCache();
            }
            $initializer();

            return;
        }

        if ($forceRefresh) {
            $platform->clearMetadataCache();
            if (self::$connectionState !== null) {
                unset(self::$connectionState[$platform->connection()]);
            }
        }

        $state = self::stateFor($platform, $key);
        if (isset($state['fileComponents'][$component]) || isset($state['verifiedOnConnection'][$component])) {
            $state['verifiedOnConnection'][$component] = true;
            self::$connectionState ??= new \WeakMap();
            self::$connectionState[$platform->connection()] = $state;

            return;
        }

        $initializer();
        $platform->clearMetadataCache();

        $verifiedOnConnection = $state['verifiedOnConnection'];
        $verifiedOnConnection[$component] = true;

        $newFingerprint = self::computeFingerprint($platform);
        $updatedComponents = self::recordReady($key, $newFingerprint, array_keys($verifiedOnConnection));

        self::$connectionState ??= new \WeakMap();
        self::$connectionState[$platform->connection()] = [
            'key' => $key,
            'fingerprint' => $newFingerprint,
            'fileComponents' => $updatedComponents,
            'verifiedOnConnection' => $verifiedOnConnection,
        ];
    }

    /**
     * Forget per-connection cached fingerprints (used by tests that run manual
     * DDL directly on an existing connection).
     */
    public static function reset(): void
    {
        self::$connectionState = null;
    }

    /**
     * Override the cache directory (for isolated tests). Pass null to restore
     * the default var/cache/schema path.
     */
    public static function setDirectory(?string $directory): void
    {
        self::$directoryOverride = $directory;
        self::$connectionState = null;
    }

    /**
     * @return array{key: string, fingerprint: string, fileComponents: array<string, true>, verifiedOnConnection: array<string, true>}
     */
    private static function stateFor(DatabasePlatform $platform, string $key): array
    {
        $connection = $platform->connection();
        self::$connectionState ??= new \WeakMap();
        if (isset(self::$connectionState[$connection])) {
            return self::$connectionState[$connection];
        }

        $fingerprint = self::computeFingerprint($platform);
        $components = self::readMatchingComponents($key, $fingerprint);

        $state = [
            'key' => $key,
            'fingerprint' => $fingerprint,
            'fileComponents' => $components,
            'verifiedOnConnection' => [],
        ];
        self::$connectionState[$connection] = $state;

        return $state;
    }

    private static function databaseCacheKey(DatabasePlatform $platform): ?string
    {
        if (self::cacheDirectory() === '') {
            return null;
        }

        $connection = $platform->connection();
        if ($platform->isSqlite()) {
            $path = trim((string) ($connection->getConfig('database') ?? ''));
            if ($path === '' || $path === ':memory:' || str_starts_with($path, 'file::memory:')) {
                return null;
            }
            $resolved = realpath($path);
            $identity = 'sqlite3|' . ($resolved !== false ? $resolved : $path);

            return hash('sha256', $identity);
        }

        $databaseName = trim((string) ($connection->getConfig('database') ?? ''));
        if ($databaseName === '') {
            try {
                $databaseName = trim((string) $connection->query('SELECT DATABASE()')->fetchSingle());
            } catch (\Throwable) {
                return null;
            }
        }
        if ($databaseName === '') {
            return null;
        }

        $host = strtolower(trim((string) ($connection->getConfig('host') ?? 'localhost')));
        $port = (string) ($connection->getConfig('port') ?? '');

        return hash('sha256', 'mariadb|' . $host . '|' . $port . '|' . $databaseName);
    }

    private static function computeFingerprint(DatabasePlatform $platform): string
    {
        $connection = $platform->connection();
        if ($platform->isSqlite()) {
            $schemaVersion = (int) $connection->query('PRAGMA schema_version')->fetchSingle();
            $summary = (string) $connection->query(
                "SELECT COUNT(*) || ':' || COALESCE(SUM(LENGTH(sql)), 0) || ':' || COALESCE(SUM(LENGTH(name)), 0) FROM sqlite_master WHERE sql IS NOT NULL"
            )->fetchSingle();

            return 'sqlite:' . $schemaVersion . ':' . $summary;
        }

        $row = $connection->query(
            "SELECT
                (SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COALESCE(COLUMN_DEFAULT, '')))), 0))
                 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()) AS cols,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE))), 0))
                 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()) AS idxs"
        )->fetch();

        return 'mariadb:' . (string) ($row['cols'] ?? '') . '|' . (string) ($row['idxs'] ?? '');
    }

    /** @return array<string, true> */
    private static function readMatchingComponents(string $key, string $fingerprint): array
    {
        $path = self::stampPath($key);
        if ($path === null) {
            return [];
        }

        $payload = (new AtomicJsonFile($path))->read();
        if (!is_array($payload)
            || ($payload['revision'] ?? null) !== self::SCHEMA_REVISION
            || ($payload['fingerprint'] ?? null) !== $fingerprint
            || !is_array($payload['components'] ?? null)) {
            return [];
        }

        $components = [];
        foreach ($payload['components'] as $name => $ready) {
            if (is_string($name) && $ready === true) {
                $components[$name] = true;
            }
        }

        return $components;
    }

    /**
     * @param list<string> $verifiedComponents
     * @return array<string, true>
     */
    private static function recordReady(string $key, string $fingerprint, array $verifiedComponents): array
    {
        $fallback = array_fill_keys($verifiedComponents, true);
        $path = self::stampPath($key);
        if ($path === null) {
            return $fallback;
        }

        $file = new AtomicJsonFile($path);
        try {
            return $file->withExclusiveLock(static function () use ($file, $fingerprint, $verifiedComponents): array {
                $existing = $file->read();
                $components = [];
                if (is_array($existing)
                    && ($existing['revision'] ?? null) === self::SCHEMA_REVISION
                    && ($existing['fingerprint'] ?? null) === $fingerprint
                    && is_array($existing['components'] ?? null)) {
                    foreach ($existing['components'] as $name => $ready) {
                        if (is_string($name) && $ready === true) {
                            $components[$name] = true;
                        }
                    }
                }
                foreach ($verifiedComponents as $verified) {
                    $components[$verified] = true;
                }

                $file->write([
                    'revision' => self::SCHEMA_REVISION,
                    'fingerprint' => $fingerprint,
                    'components' => $components,
                ]);

                return $components;
            }, blocking: false);
        } catch (\Throwable) {
            // A read-only cache directory or busy lock must never fail schema init.
            return $fallback;
        }
    }

    private static function stampPath(string $key): ?string
    {
        $directory = self::cacheDirectory();
        if ($directory === '') {
            return null;
        }

        return $directory . '/' . $key . '.json';
    }

    private static function cacheDirectory(): string
    {
        if (self::$directoryOverride !== null) {
            return rtrim(self::$directoryOverride, '/\\');
        }

        return dirname(__DIR__) . '/var/cache/schema';
    }
}
