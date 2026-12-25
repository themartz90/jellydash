<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Database;
use Mk\Framework\DatabasePlatform;

/**
 * Owns play_history table creation, additive column migrations, and indexes
 * for both MariaDB and SQLite.
 */
final class PlayHistorySchema
{
    /** @var list<string> */
    public const LONG_TEXT_COLUMNS = ['user_name', 'series_name', 'item_name', 'library', 'client', 'device'];

    public static function ensure(Database $database): void
    {
        $db = $database->getDibi();
        $platform = $database->getPlatform();
        $platform->createTable(
            'CREATE TABLE IF NOT EXISTS `play_history` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `server_id` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'jellyfin-primary\',
                `session_key` varchar(128) NOT NULL,
                `user_id` varchar(64) DEFAULT NULL,
                `user_name` text DEFAULT NULL,
                `item_id` varchar(64) NOT NULL,
                `item_type` varchar(16) NOT NULL,
                `series_name` text DEFAULT NULL,
                `item_name` text DEFAULT NULL,
                `season_ep` varchar(32) DEFAULT NULL,
                `library` text DEFAULT NULL,
                `library_resolved_at` datetime DEFAULT NULL,
                `play_method` varchar(32) NOT NULL,
                `play_method_detail` varchar(64) DEFAULT NULL,
                `client` text DEFAULT NULL,
                `device` text DEFAULT NULL,
                `source_video_codec` varchar(64) DEFAULT NULL,
                `source_audio_codec` varchar(64) DEFAULT NULL,
                `source_container` varchar(64) DEFAULT NULL,
                `target_video_codec` varchar(64) DEFAULT NULL,
                `target_audio_codec` varchar(64) DEFAULT NULL,
                `target_container` varchar(64) DEFAULT NULL,
                `is_video_direct` tinyint(1) DEFAULT NULL,
                `is_audio_direct` tinyint(1) DEFAULT NULL,
                `transcode_reasons` text DEFAULT NULL,
                `watched_sec` int NOT NULL DEFAULT 0,
                `watch_duration_sec` int DEFAULT NULL,
                `last_sample_epoch` bigint DEFAULT NULL,
                `first_sample_position_sec` int DEFAULT NULL,
                `last_sample_position_sec` int DEFAULT NULL,
                `last_sample_paused` tinyint(1) DEFAULT NULL,
                `last_sample_rate` decimal(6,3) DEFAULT NULL,
                `last_position_epoch` bigint DEFAULT NULL,
                `last_checkin_epoch` bigint DEFAULT NULL,
                `artwork_observation` text DEFAULT NULL,
                `artwork_observed_at` bigint DEFAULT NULL,
                `runtime_sec` int NOT NULL DEFAULT 0,
                `started_at` datetime NOT NULL,
                `updated_at` datetime NOT NULL,
                `ended_at` datetime DEFAULT NULL,
                `is_finished` tinyint(1) NOT NULL DEFAULT 0,
                `notified` tinyint(1) NOT NULL DEFAULT 0,
                `notification_attempts` tinyint NOT NULL DEFAULT 0,
                `notification_claim_token` varchar(64) DEFAULT NULL,
                `notification_claimed_at_epoch` bigint DEFAULT NULL,
                `notification_next_attempt_at_epoch` bigint DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_server_session_item` (`server_id`, `session_key`, `item_id`),
                KEY `idx_started_at` (`started_at`),
                KEY `idx_user_name` (`user_name`(128)),
                KEY `idx_library` (`library`(64)),
                KEY `idx_server_notified` (`server_id`, `notified`, `started_at`),
                KEY `idx_server_started` (`server_id`, `started_at`, `id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS `play_history` (
                `id` INTEGER PRIMARY KEY AUTOINCREMENT,
                `server_id` TEXT NOT NULL DEFAULT \'jellyfin-primary\',
                `session_key` TEXT NOT NULL,
                `user_id` TEXT DEFAULT NULL,
                `user_name` TEXT DEFAULT NULL,
                `item_id` TEXT NOT NULL,
                `item_type` TEXT NOT NULL,
                `series_name` TEXT DEFAULT NULL,
                `item_name` TEXT DEFAULT NULL,
                `season_ep` TEXT DEFAULT NULL,
                `library` TEXT DEFAULT NULL,
                `library_resolved_at` TEXT DEFAULT NULL,
                `play_method` TEXT NOT NULL,
                `play_method_detail` TEXT DEFAULT NULL,
                `client` TEXT DEFAULT NULL,
                `device` TEXT DEFAULT NULL,
                `source_video_codec` TEXT DEFAULT NULL,
                `source_audio_codec` TEXT DEFAULT NULL,
                `source_container` TEXT DEFAULT NULL,
                `target_video_codec` TEXT DEFAULT NULL,
                `target_audio_codec` TEXT DEFAULT NULL,
                `target_container` TEXT DEFAULT NULL,
                `is_video_direct` INTEGER DEFAULT NULL,
                `is_audio_direct` INTEGER DEFAULT NULL,
                `transcode_reasons` TEXT DEFAULT NULL,
                `watched_sec` INTEGER NOT NULL DEFAULT 0,
                `watch_duration_sec` INTEGER DEFAULT NULL,
                `last_sample_epoch` INTEGER DEFAULT NULL,
                `first_sample_position_sec` INTEGER DEFAULT NULL,
                `last_sample_position_sec` INTEGER DEFAULT NULL,
                `last_sample_paused` INTEGER DEFAULT NULL,
                `last_sample_rate` REAL DEFAULT NULL,
                `last_position_epoch` INTEGER DEFAULT NULL,
                `last_checkin_epoch` INTEGER DEFAULT NULL,
                `artwork_observation` TEXT DEFAULT NULL,
                `artwork_observed_at` INTEGER DEFAULT NULL,
                `runtime_sec` INTEGER NOT NULL DEFAULT 0,
                `started_at` TEXT NOT NULL,
                `updated_at` TEXT NOT NULL,
                `ended_at` TEXT DEFAULT NULL,
                `is_finished` INTEGER NOT NULL DEFAULT 0,
                `notified` INTEGER NOT NULL DEFAULT 0,
                `notification_attempts` INTEGER NOT NULL DEFAULT 0,
                `notification_claim_token` TEXT DEFAULT NULL,
                `notification_claimed_at_epoch` INTEGER DEFAULT NULL,
                `notification_next_attempt_at_epoch` INTEGER DEFAULT NULL,
                UNIQUE (`server_id`, `session_key`, `item_id`)
            )'
        );

        if ($platform->isSqlite()) {
            self::upgradeSqliteIdentity($db, $platform);
            $platform->clearMetadataCache();
        }
        $platform->createSqliteIndex('idx_started_at', 'play_history', ['started_at']);
        $platform->createSqliteIndex('idx_user_name', 'play_history', ['user_name']);
        $platform->createSqliteIndex('idx_library', 'play_history', ['library']);

        self::ensureColumn($platform, 'library_resolved_at', '`library_resolved_at` datetime DEFAULT NULL AFTER `library`', '`library_resolved_at` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'play_method_detail', '`play_method_detail` varchar(64) DEFAULT NULL AFTER `play_method`', '`play_method_detail` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'source_video_codec', '`source_video_codec` varchar(64) DEFAULT NULL AFTER `device`', '`source_video_codec` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'source_audio_codec', '`source_audio_codec` varchar(64) DEFAULT NULL AFTER `source_video_codec`', '`source_audio_codec` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'source_container', '`source_container` varchar(64) DEFAULT NULL AFTER `source_audio_codec`', '`source_container` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'target_video_codec', '`target_video_codec` varchar(64) DEFAULT NULL AFTER `source_container`', '`target_video_codec` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'target_audio_codec', '`target_audio_codec` varchar(64) DEFAULT NULL AFTER `target_video_codec`', '`target_audio_codec` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'target_container', '`target_container` varchar(64) DEFAULT NULL AFTER `target_audio_codec`', '`target_container` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'is_video_direct', '`is_video_direct` tinyint(1) DEFAULT NULL AFTER `target_container`', '`is_video_direct` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'is_audio_direct', '`is_audio_direct` tinyint(1) DEFAULT NULL AFTER `is_video_direct`', '`is_audio_direct` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'transcode_reasons', '`transcode_reasons` text DEFAULT NULL AFTER `is_audio_direct`', '`transcode_reasons` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'watch_duration_sec', '`watch_duration_sec` int DEFAULT NULL', '`watch_duration_sec` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_sample_epoch', '`last_sample_epoch` bigint DEFAULT NULL', '`last_sample_epoch` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'first_sample_position_sec', '`first_sample_position_sec` int DEFAULT NULL', '`first_sample_position_sec` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_sample_position_sec', '`last_sample_position_sec` int DEFAULT NULL', '`last_sample_position_sec` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_sample_paused', '`last_sample_paused` tinyint(1) DEFAULT NULL', '`last_sample_paused` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_sample_rate', '`last_sample_rate` decimal(6,3) DEFAULT NULL', '`last_sample_rate` REAL DEFAULT NULL');
        self::ensureColumn($platform, 'last_position_epoch', '`last_position_epoch` bigint DEFAULT NULL', '`last_position_epoch` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_checkin_epoch', '`last_checkin_epoch` bigint DEFAULT NULL', '`last_checkin_epoch` INTEGER DEFAULT NULL');
        foreach (['started_at', 'updated_at', 'ended_at', 'library_resolved_at'] as $timestamp) {
            $column = $timestamp . '_epoch';
            self::ensureColumn($platform, $column, '`' . $column . '` bigint DEFAULT NULL', '`' . $column . '` INTEGER DEFAULT NULL');
        }

        self::upgradeNotificationFlag($database);
        self::ensureColumn($platform, 'notification_attempts', '`notification_attempts` tinyint NOT NULL DEFAULT 0 AFTER `notified`', '`notification_attempts` INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn($platform, 'notification_claim_token', '`notification_claim_token` varchar(64) DEFAULT NULL AFTER `notification_attempts`', '`notification_claim_token` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'notification_claimed_at_epoch', '`notification_claimed_at_epoch` bigint DEFAULT NULL AFTER `notification_claim_token`', '`notification_claimed_at_epoch` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'notification_next_attempt_at_epoch', '`notification_next_attempt_at_epoch` bigint DEFAULT NULL AFTER `notification_claimed_at_epoch`', '`notification_next_attempt_at_epoch` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'artwork_observation', '`artwork_observation` text DEFAULT NULL', '`artwork_observation` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'artwork_observed_at', '`artwork_observed_at` bigint DEFAULT NULL', '`artwork_observed_at` INTEGER DEFAULT NULL');

        self::ensureMetadataTextColumns($db, $platform);
        if (!$platform->isSqlite() && self::mariaDbIdentityChanges($db, $platform) !== []) {
            (new HistoryWriteGuard($database))->run(static function () use ($db, $platform): void {
                $changes = self::mariaDbIdentityChanges($db, $platform);
                if ($changes !== []) {
                    $db->query('ALTER TABLE play_history ' . implode(', ', $changes));
                    $platform->clearMetadataCache();
                }
            });
        }

        $platform->createIndexIfMissing('idx_server_notified', 'play_history', ['server_id', 'notified', 'started_at']);
        $platform->createIndexIfMissing('idx_server_started', 'play_history', ['server_id', 'started_at', 'id']);
    }

    private static function upgradeNotificationFlag(Database $database): void
    {
        $db = $database->getDibi();
        $platform = $database->getPlatform();
        if ($platform->isSqlite()) {
            if ($platform->columnExists('play_history', 'notified')) {
                return;
            }
            $db->query('BEGIN IMMEDIATE');
            try {
                if (!$platform->columnExists('play_history', 'notified')) {
                    $db->query('ALTER TABLE play_history ADD COLUMN notified INTEGER NOT NULL DEFAULT 0');
                    $db->query('UPDATE play_history SET notified = 1');
                    $platform->clearMetadataCache();
                }
                $db->commit();
            } catch (\Throwable $error) {
                $db->rollback();
                throw $error;
            }
            return;
        }

        $column = $db->query("SHOW COLUMNS FROM play_history LIKE 'notified'")->fetch();
        if ($column instanceof \Dibi\Row && (string) $column['Default'] === '0') {
            return;
        }
        (new HistoryWriteGuard($database))->run(static function () use ($db, $platform): void {
            $column = $db->query("SHOW COLUMNS FROM play_history LIKE 'notified'")->fetch();
            if ($column === null) {
                // MariaDB DDL commits implicitly. Materialize the historical
                // value as the first step, then change the default for new rows.
                $db->query('ALTER TABLE play_history ADD COLUMN notified tinyint(1) NOT NULL DEFAULT 1 AFTER is_finished');
                $platform->clearMetadataCache();
            }
            if ($column === null || (string) $column['Default'] !== '0') {
                $db->query('ALTER TABLE play_history ALTER COLUMN notified SET DEFAULT 0');
            }
        });
    }

    /** @return list<string> */
    private static function mariaDbIdentityChanges(\Dibi\Connection $db, DatabasePlatform $platform): array
    {
        $indexes = [];
        foreach ($db->query('SHOW INDEX FROM play_history WHERE Non_unique = 0')->fetchAll() as $row) {
            $indexes[(string) $row['Key_name']][(int) $row['Seq_in_index']] = (string) $row['Column_name'];
        }
        $changes = [];
        $hasServerIndex = false;
        foreach ($indexes as $name => $columns) {
            ksort($columns);
            $columns = array_values($columns);
            if ($columns === ['session_key', 'item_id']) {
                $changes[] = $db->translate('DROP INDEX %n', $name);
            }
            $hasServerIndex = $hasServerIndex || $columns === ['server_id', 'session_key', 'item_id'];
        }
        if (!$platform->columnExists('play_history', 'server_id')) {
            $changes[] = $db->translate('ADD COLUMN server_id varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT %s', JellyfinConnection::PRIMARY_ID);
        }
        if (!$hasServerIndex) {
            $changes[] = 'ADD UNIQUE INDEX uniq_server_session_item (server_id, session_key, item_id)';
        }
        return $changes;
    }

    private static function upgradeSqliteIdentity(\Dibi\Connection $db, DatabasePlatform $platform): void
    {
        if (self::sqliteIdentityReady($db, $platform)) {
            return;
        }
        $foreignKeys = (bool) $db->query('PRAGMA foreign_keys')->fetchSingle();
        $legacyAlter = (bool) $db->query('PRAGMA legacy_alter_table')->fetchSingle();
        $db->query('PRAGMA foreign_keys = OFF');
        $db->query('PRAGMA legacy_alter_table = ON');
        try {
            $db->query('BEGIN IMMEDIATE');
            try {
                if (!self::sqliteIdentityReady($db, $platform)) {
                    self::rebuildSqliteHistory($db);
                    self::validateSqliteHistoryReferences($db);
                }
                $db->commit();
            } catch (\Throwable $error) {
                $db->rollback();
                throw $error;
            }
        } finally {
            $db->query('PRAGMA legacy_alter_table = %i', (int) $legacyAlter);
            $db->query('PRAGMA foreign_keys = %i', (int) $foreignKeys);
        }
    }

    /** @phpstan-impure */
    private static function sqliteIdentityReady(\Dibi\Connection $db, DatabasePlatform $platform): bool
    {
        if (!$platform->columnExists('play_history', 'server_id')) {
            return false;
        }
        $ready = false;
        foreach (self::sqliteUniqueIndexes($db) as $columns) {
            if ($columns === ['session_key', 'item_id']) {
                return false;
            }
            $ready = $ready || $columns === ['server_id', 'session_key', 'item_id'];
        }
        return $ready;
    }

    /** @return array<string,list<string>> */
    private static function sqliteUniqueIndexes(\Dibi\Connection $db): array
    {
        $indexes = [];
        foreach ($db->query('PRAGMA index_list(play_history)')->fetchAll() as $index) {
            if ((int) $index['unique'] === 1 && (int) $index['partial'] === 0) {
                $name = (string) $index['name'];
                $indexes[$name] = array_map('strval', $db->query('PRAGMA index_info(%s)', $name)->fetchPairs(null, 'name'));
            }
        }
        return $indexes;
    }

    private static function rebuildSqliteHistory(\Dibi\Connection $db): void
    {
        $schema = (string) $db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'play_history'")->fetchSingle();
        $objects = $db->query("SELECT name, sql FROM sqlite_master WHERE tbl_name = 'play_history' AND type IN ('index', 'trigger') AND sql IS NOT NULL")->fetchPairs('name', 'sql');
        $legacyInlineIndex = false;
        foreach (self::sqliteUniqueIndexes($db) as $name => $columns) {
            if ($columns === ['session_key', 'item_id']) {
                $legacyInlineIndex = $legacyInlineIndex || !isset($objects[$name]);
                unset($objects[$name]);
            }
        }
        $sequence = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'")->fetchSingle() !== null
            ? $db->query("SELECT seq FROM sqlite_sequence WHERE name = 'play_history'")->fetchSingle() : null;
        $columns = $db->query('PRAGMA table_xinfo(play_history)')->fetchAll();
        $copied = [];
        foreach ($columns as $column) {
            if ((int) $column['hidden'] === 0) {
                $copied[] = (string) $column['name'];
            }
        }
        $serverColumn = in_array('server_id', $copied, true) ? '' : "server_id TEXT NOT NULL DEFAULT 'jellyfin-primary', ";
        $rebuilt = preg_replace('/^CREATE TABLE (?:IF NOT EXISTS )?["\x60\[]?play_history["\x60\]]?\s*\(/i', 'CREATE TABLE play_history_server_upgrade (' . $serverColumn, $schema, 1, $tableReplaced);
        if ($rebuilt === null || $tableReplaced !== 1) {
            throw new \RuntimeException('Could not recognize the SQLite History table definition.');
        }
        if ($legacyInlineIndex) {
            $rebuilt = preg_replace('/UNIQUE\s*\(\s*["\x60\[]?session_key["\x60\]]?\s*,\s*["\x60\[]?item_id["\x60\]]?\s*\)/i', 'UNIQUE (server_id, session_key, item_id)', $rebuilt, 1, $uniqueReplaced);
            if ($rebuilt === null || $uniqueReplaced !== 1) {
                throw new \RuntimeException('Could not recognize the legacy SQLite History uniqueness constraint.');
            }
        }
        $db->nativeQuery($rebuilt);
        $db->query('INSERT INTO play_history_server_upgrade (%n) SELECT %n FROM play_history', $copied, $copied);
        $db->query('DROP TABLE play_history');
        $db->query('ALTER TABLE play_history_server_upgrade RENAME TO play_history');
        if (!$legacyInlineIndex) {
            $objects['uniq_server_session_item'] = 'CREATE UNIQUE INDEX uniq_server_session_item ON play_history (server_id, session_key, item_id)';
        }
        foreach ($objects as $sql) {
            $db->nativeQuery((string) $sql);
        }
        if ($sequence !== null) {
            $db->query("DELETE FROM sqlite_sequence WHERE name = 'play_history'");
            $db->query("INSERT INTO sqlite_sequence (name, seq) VALUES ('play_history', %i)", (int) $sequence);
        }
    }

    private static function validateSqliteHistoryReferences(\Dibi\Connection $db): void
    {
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT GLOB 'sqlite_*'")->fetchPairs(null, 'name');
        foreach ($tables as $table) {
            $name = (string) $table;
            $references = $db->query('PRAGMA foreign_key_list(%s)', $name)->fetchPairs(null, 'table');
            if (!in_array('play_history', array_map('strtolower', array_map('strval', $references)), true)) {
                continue;
            }
            try {
                if ($db->query('PRAGMA foreign_key_check(%s)', $name)->fetch() === null) {
                    continue;
                }
            } catch (\Dibi\Exception $error) {
                throw new \RuntimeException('SQLite History upgrade cannot preserve a foreign key in ' . $name . '. Review dependencies on the old History key before upgrading.', previous: $error);
            }
            throw new \RuntimeException('SQLite History upgrade would break a foreign key in ' . $name . '. Review dependencies on the old History key before upgrading.');
        }
    }

    private static function ensureMetadataTextColumns(\Dibi\Connection $db, DatabasePlatform $platform): void
    {
        if ($platform->isSqlite()) {
            return;
        }
        $columns = $db->query('SHOW COLUMNS FROM `play_history`')->fetchPairs('Field', 'Type');
        $changes = [];
        foreach (self::LONG_TEXT_COLUMNS as $column) {
            if (!in_array(strtolower((string) ($columns[$column] ?? '')), ['text', 'mediumtext', 'longtext'], true)) {
                $changes[] = $db->translate('MODIFY COLUMN %n TEXT DEFAULT NULL', $column);
                if ($column === 'user_name' || $column === 'library') {
                    $index = $column === 'user_name' ? 'idx_user_name' : 'idx_library';
                    $prefix = $column === 'user_name' ? 128 : 64;
                    $indexes = $db->query('SHOW INDEX FROM `play_history`')->fetchPairs(null, 'Key_name');
                    if (in_array($index, $indexes, true)) {
                        $changes[] = $db->translate('DROP INDEX %n', $index);
                    }
                    $changes[] = $db->translate('ADD INDEX %n (%n(%i))', $index, $column, $prefix);
                }
            }
        }
        if ($changes !== []) {
            // Change the columns and their prefix indexes in one atomic DDL statement.
            $db->query('ALTER TABLE `play_history` ' . implode(', ', $changes));
            $platform->clearMetadataCache();
        }
    }

    private static function ensureColumn(DatabasePlatform $platform, string $column, string $mariaDbDefinition, string $sqliteDefinition): void
    {
        if (!$platform->columnExists('play_history', $column)) {
            try {
                $platform->addColumn('play_history', $mariaDbDefinition, $sqliteDefinition);
            } catch (\Dibi\Exception $e) {
                if (!$platform->columnExists('play_history', $column)) {
                    throw $e;
                }
            }
        }
    }
}
