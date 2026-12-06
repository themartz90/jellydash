<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\DatabasePlatform;

/**
 * Owns play_history table creation, additive column migrations, and indexes
 * for both MariaDB and SQLite.
 */
final class PlayHistorySchema
{
    /** @var list<string> */
    public const LONG_TEXT_COLUMNS = ['user_name', 'series_name', 'item_name', 'library', 'client', 'device'];

    public static function ensure(\Dibi\Connection $db, DatabasePlatform $platform): void
    {
        $platform->createTable(
            'CREATE TABLE IF NOT EXISTS `play_history` (
                `id` bigint NOT NULL AUTO_INCREMENT,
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
                `last_sample_position_sec` int DEFAULT NULL,
                `last_sample_paused` tinyint(1) DEFAULT NULL,
                `last_sample_rate` decimal(6,3) DEFAULT NULL,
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
                UNIQUE KEY `uniq_session_item` (`session_key`, `item_id`),
                KEY `idx_started_at` (`started_at`),
                KEY `idx_user_name` (`user_name`(128)),
                KEY `idx_library` (`library`(64))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS `play_history` (
                `id` INTEGER PRIMARY KEY AUTOINCREMENT,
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
                `last_sample_position_sec` INTEGER DEFAULT NULL,
                `last_sample_paused` INTEGER DEFAULT NULL,
                `last_sample_rate` REAL DEFAULT NULL,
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
                UNIQUE (`session_key`, `item_id`)
            )'
        );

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
        self::ensureColumn($platform, 'last_sample_position_sec', '`last_sample_position_sec` int DEFAULT NULL', '`last_sample_position_sec` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_sample_paused', '`last_sample_paused` tinyint(1) DEFAULT NULL', '`last_sample_paused` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'last_sample_rate', '`last_sample_rate` decimal(6,3) DEFAULT NULL', '`last_sample_rate` REAL DEFAULT NULL');
        foreach (['started_at', 'updated_at', 'ended_at', 'library_resolved_at'] as $timestamp) {
            $column = $timestamp . '_epoch';
            self::ensureColumn($platform, $column, '`' . $column . '` bigint DEFAULT NULL', '`' . $column . '` INTEGER DEFAULT NULL');
        }

        // Playback-notification flag. On an existing install, backfill every row
        // to "already notified" so adding the column never fires a burst of
        // alerts for historical plays.
        if (!$platform->columnExists('play_history', 'notified')) {
            $platform->addColumn(
                'play_history',
                '`notified` tinyint(1) NOT NULL DEFAULT 0 AFTER `is_finished`',
                '`notified` INTEGER NOT NULL DEFAULT 0',
            );
            $db->query('UPDATE `play_history` SET `notified` = 1');
        }
        self::ensureColumn($platform, 'notification_attempts', '`notification_attempts` tinyint NOT NULL DEFAULT 0 AFTER `notified`', '`notification_attempts` INTEGER NOT NULL DEFAULT 0');
        self::ensureColumn($platform, 'notification_claim_token', '`notification_claim_token` varchar(64) DEFAULT NULL AFTER `notification_attempts`', '`notification_claim_token` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'notification_claimed_at_epoch', '`notification_claimed_at_epoch` bigint DEFAULT NULL AFTER `notification_claim_token`', '`notification_claimed_at_epoch` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'notification_next_attempt_at_epoch', '`notification_next_attempt_at_epoch` bigint DEFAULT NULL AFTER `notification_claimed_at_epoch`', '`notification_next_attempt_at_epoch` INTEGER DEFAULT NULL');
        self::ensureColumn($platform, 'artwork_observation', '`artwork_observation` text DEFAULT NULL', '`artwork_observation` TEXT DEFAULT NULL');
        self::ensureColumn($platform, 'artwork_observed_at', '`artwork_observed_at` bigint DEFAULT NULL', '`artwork_observed_at` INTEGER DEFAULT NULL');

        self::ensureMetadataTextColumns($db, $platform);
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
