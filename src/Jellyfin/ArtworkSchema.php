<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\DatabasePlatform;

/**
 * Owns schema creation, additive column migrations, and indexes for all
 * artwork_* tables across MariaDB and SQLite.
 */
final class ArtworkSchema
{
    public static function ensure(DatabasePlatform $platform): void
    {
        $definitions = [
            'artwork_external_searches' => 'source_key varchar(64) NOT NULL, query_key varchar(64) NOT NULL, server_id varchar(64) NOT NULL, config_revision bigint NOT NULL, kind varchar(16) NOT NULL, query_title text NOT NULL, acquired_at bigint NOT NULL, expires_at bigint NOT NULL, candidates_json text NOT NULL, last_error varchar(32) DEFAULT NULL, revision bigint NOT NULL DEFAULT 1, PRIMARY KEY(source_key, query_key)',
            'artwork_external_bindings' => "source_key varchar(64) NOT NULL, item_id varchar(64) NOT NULL, identity_key varchar(64) NOT NULL, kind varchar(16) NOT NULL, verified_id varchar(24) DEFAULT NULL, identity_conflict int NOT NULL DEFAULT 0, tmdb_id varchar(24) DEFAULT NULL, poster_path varchar(160) DEFAULT NULL, selected_title text NOT NULL DEFAULT '', selected_year int DEFAULT NULL, asset_key varchar(64) DEFAULT NULL, presence int NOT NULL DEFAULT -1, state varchar(24) NOT NULL DEFAULT 'review', origin varchar(16) NOT NULL DEFAULT 'automatic', suppressed int NOT NULL DEFAULT 0, suppressed_by varchar(16) NOT NULL DEFAULT '', snoozed_until bigint NOT NULL DEFAULT 0, revision bigint NOT NULL DEFAULT 1, next_attempt bigint NOT NULL DEFAULT 0, attempts int NOT NULL DEFAULT 0, last_error varchar(32) DEFAULT NULL, PRIMARY KEY(source_key, item_id)",
            'artwork_external_assets' => "source_key varchar(64) NOT NULL, asset_key varchar(64) NOT NULL, revision bigint NOT NULL DEFAULT 1, kind varchar(16) NOT NULL, provider_id varchar(24) NOT NULL, poster_path varchar(160) NOT NULL, title text NOT NULL, year int DEFAULT NULL, requested_language varchar(32) NOT NULL DEFAULT 'server-default', image_language varchar(32) DEFAULT NULL, body_size int NOT NULL, content_type varchar(32) NOT NULL, sha256 varchar(64) NOT NULL, saved_at bigint NOT NULL, PRIMARY KEY(source_key, asset_key)",
            'artwork_external_bodies' => 'source_key varchar(64) NOT NULL, asset_key varchar(64) NOT NULL, body MEDIUMBLOB NOT NULL, PRIMARY KEY(source_key, asset_key)',
            'artwork_sources' => "source_key varchar(64) NOT NULL PRIMARY KEY, server_id varchar(64) NOT NULL DEFAULT '', blocked int NOT NULL DEFAULT 0, lease_token varchar(64) DEFAULT NULL, lease_until bigint NOT NULL DEFAULT 0, used_bytes bigint NOT NULL DEFAULT 0, backfill_cursor bigint NOT NULL DEFAULT 0, legacy_confirmed int NOT NULL DEFAULT 0, next_attempt bigint NOT NULL DEFAULT 0, last_error varchar(32) DEFAULT NULL, anchored_at bigint NOT NULL DEFAULT 0, fresh_cursor bigint NOT NULL DEFAULT 0",
            'artwork_items' => "source_key varchar(64) NOT NULL, item_id varchar(64) NOT NULL, item_type varchar(16) NOT NULL, title text NOT NULL, series_name text NOT NULL, library text NOT NULL DEFAULT '', poster_id varchar(64) DEFAULT NULL, observed_at bigint NOT NULL DEFAULT 0, evidence varchar(16) NOT NULL, status varchar(24) NOT NULL, next_attempt bigint NOT NULL DEFAULT 0, PRIMARY KEY(source_key, item_id)",
            'artwork_posters' => "source_key varchar(64) NOT NULL, poster_id varchar(64) NOT NULL, kind varchar(16) NOT NULL, provider_tmdb_id varchar(24) DEFAULT NULL, provider_title text NOT NULL DEFAULT '', provider_year int DEFAULT NULL, provider_conflict int NOT NULL DEFAULT 0, presence int NOT NULL DEFAULT -1, presence_checked bigint NOT NULL DEFAULT 0, requested_tag varchar(255) DEFAULT NULL, observed_at bigint NOT NULL DEFAULT 0, revision bigint NOT NULL DEFAULT 1, attempts int NOT NULL DEFAULT 0, next_attempt bigint NOT NULL DEFAULT 0, last_checked bigint NOT NULL DEFAULT 0, suppressed int NOT NULL DEFAULT 0, last_error varchar(32) DEFAULT NULL, PRIMARY KEY(source_key, poster_id)",
            'artwork_images' => 'source_key varchar(64) NOT NULL, poster_id varchar(64) NOT NULL, body MEDIUMBLOB NOT NULL, content_type varchar(32) NOT NULL, tag varchar(255) DEFAULT NULL, body_size int NOT NULL, sha256 varchar(64) NOT NULL, saved_at bigint NOT NULL, PRIMARY KEY(source_key, poster_id)',
        ];
        foreach ($definitions as $table => $columns) {
            $sqlite = preg_replace('/varchar\([0-9]+\)|MEDIUMBLOB/i', 'TEXT', $columns);
            $sqlite = str_replace('body TEXT NOT NULL', 'body BLOB NOT NULL', (string) $sqlite);
            $platform->createTable(
                'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . $columns . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
                'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . $sqlite . ')'
            );
        }
        foreach ([
            'artwork_external_bindings' => [
                'discovery_after' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'selected_title' => ["text NOT NULL DEFAULT ''", "TEXT NOT NULL DEFAULT ''"],
                'selected_year' => ['int DEFAULT NULL', 'INTEGER DEFAULT NULL'],
                'suppressed_by' => ["varchar(16) NOT NULL DEFAULT ''", "TEXT NOT NULL DEFAULT ''"],
                'expires_at' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
            ],
            'artwork_external_assets' => [
                'revision' => ['bigint NOT NULL DEFAULT 1', 'INTEGER NOT NULL DEFAULT 1'],
                'expires_at' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
            ],
            'artwork_posters' => [
                'provider_tmdb_id' => ['varchar(24) DEFAULT NULL', 'TEXT DEFAULT NULL'],
                'provider_title' => ["text NOT NULL DEFAULT ''", "TEXT NOT NULL DEFAULT ''"],
                'provider_year' => ['int DEFAULT NULL', 'INTEGER DEFAULT NULL'],
                'provider_conflict' => ['int NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'presence' => ['int NOT NULL DEFAULT -1', 'INTEGER NOT NULL DEFAULT -1'],
                'presence_checked' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
            ],
            'artwork_sources' => [
                'external_preference' => ['int NOT NULL DEFAULT -1', 'INTEGER NOT NULL DEFAULT -1'],
                'external_discovery_after' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'external_revision' => ['bigint NOT NULL DEFAULT 1', 'INTEGER NOT NULL DEFAULT 1'],
                'external_next_attempt' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'external_last_error' => ['varchar(32) DEFAULT NULL', 'TEXT DEFAULT NULL'],
                'legacy_confirmed' => ['int NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'next_attempt' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'anchored_at' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'fresh_cursor' => ['bigint NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0'],
                'last_error' => ['varchar(32) DEFAULT NULL', 'TEXT DEFAULT NULL'],
            ],
            'artwork_items' => [
                'library' => ["text NOT NULL DEFAULT ''", "TEXT NOT NULL DEFAULT ''"],
            ],
        ] as $table => $fields) {
            foreach ($fields as $column => [$maria, $sqlite]) {
                self::ensureColumn($platform, $table, $column, $maria, $sqlite);
            }
        }
        $platform->createIndexIfMissing('idx_artwork_due', 'artwork_posters', ['source_key', 'suppressed', 'next_attempt']);
        $platform->createIndexIfMissing('idx_artwork_item_status', 'artwork_items', ['source_key', 'status']);
        $platform->createIndexIfMissing('idx_artwork_external_asset', 'artwork_external_bindings', ['source_key', 'asset_key']);
        $platform->createIndexIfMissing('idx_artwork_external_due', 'artwork_external_bindings', ['source_key', 'suppressed', 'next_attempt']);
    }

    private static function ensureColumn(DatabasePlatform $platform, string $table, string $column, string $maria, string $sqlite): void
    {
        if (!$platform->columnExists($table, $column)) {
            try {
                $platform->addColumn($table, $column . ' ' . $maria, $column . ' ' . $sqlite);
            } catch (\Dibi\Exception $error) {
                if (!$platform->columnExists($table, $column)) {
                    throw $error;
                }
            }
        }
    }
}
