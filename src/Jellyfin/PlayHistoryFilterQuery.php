<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\DatabasePlatform;

/**
 * Translates HistoryFilters into MariaDB/SQLite Dibi predicates for play_history,
 * including movie-replacement alias expansion and JSON transcode-reason filters.
 */
final class PlayHistoryFilterQuery
{
    public function __construct(
        private \Dibi\Connection $db,
        private DatabasePlatform $platform,
        private MovieReplacements $movieReplacements,
    ) {
    }

    public function apply(\Dibi\Fluent $selection, HistoryFilters $filters, ?\DateTimeImmutable $now): \Dibi\Fluent
    {
        if ($filters->hasExactPeriod() && $filters->start !== null && $filters->end !== null) {
            $selection->where('started_at >= %s', $filters->start->format('Y-m-d H:i:s'));
            $selection->where('started_at < %s', $filters->end->format('Y-m-d H:i:s'));
        } elseif ($filters->range === 'month') {
            $start = ($now ?? new \DateTimeImmutable('now'))->modify('first day of this month')->setTime(0, 0);
            $selection->where('started_at >= %s AND started_at < %s', $start->format('Y-m-d H:i:s'), $start->modify('+1 month')->format('Y-m-d H:i:s'));
        } elseif (($rangeDays = $filters->rangeDays()) !== null) {
            $now ??= new \DateTimeImmutable('now');
            $since = $now->modify('-' . $rangeDays . ' days')->format('Y-m-d H:i:s');
            $selection->where('started_at >= %s', $since);
        }

        if ($filters->user !== '') {
            $selection->where($this->platform->isSqlite()
                ? 'user_name COLLATE BINARY = %s'
                : 'BINARY user_name = %s', $filters->user);
        }

        if ($filters->library !== '') {
            $selection->where($this->platform->isSqlite()
                ? 'library COLLATE BINARY = %s'
                : 'BINARY library = %s', $filters->library);
        }

        if ($filters->client !== '') {
            if ($filters->client === 'Unknown client') {
                $selection->where($this->platform->isSqlite()
                    ? '(client IS NULL OR client COLLATE BINARY = %s OR client COLLATE BINARY = %s)'
                    : '(client IS NULL OR BINARY client = %s OR BINARY client = %s)', '', 'Unknown client');
            } else {
                $selection->where($this->platform->isSqlite()
                    ? 'client COLLATE BINARY = %s'
                    : 'BINARY client = %s', $filters->client);
            }
        }

        if ($filters->device !== '') {
            $selection->where($this->platform->isSqlite()
                ? 'device COLLATE BINARY = %s'
                : 'BINARY device = %s', $filters->device);
        }

        if ($filters->method !== '') {
            $this->applyMethodFilter($selection, $filters->method);
        }

        if ($filters->codecs !== []) {
            $selection->where($this->platform->isSqlite()
                ? 'source_video_codec COLLATE BINARY IN %in'
                : 'BINARY source_video_codec IN %in', $filters->codecs);
        }

        if ($filters->reasons !== []) {
            $this->applyReasonFilter($selection, $filters->reasons);
        }

        if ($filters->hasMediaScope()) {
            $this->applyMediaFilter($selection, $filters);
        }

        if ($filters->search !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters->search) . '%';
            $selection->where(
                "(series_name LIKE %s ESCAPE '!' OR item_name LIKE %s ESCAPE '!' OR user_name LIKE %s ESCAPE '!' OR client LIKE %s ESCAPE '!' OR device LIKE %s ESCAPE '!')",
                $like,
                $like,
                $like,
                $like,
                $like
            );
        }

        return $selection;
    }

    /**
     * Only a full GUID can acquire an equivalent spelling. Conflicting alias
     * targets keep exact mapping behavior rather than choosing one implicitly.
     *
     * @param array<string, string> $replacements
     * @return array<string, string|null>
     */
    public static function canonicalMovieAliasTargets(array $replacements): array
    {
        $targets = [];
        foreach ($replacements as $source => $target) {
            $sourceKey = ThemePlaybackExclusions::canonicalItemId((string) $source);
            if (!self::isFullGuidKey($sourceKey)) {
                continue;
            }
            if (!array_key_exists($sourceKey, $targets)) {
                $targets[$sourceKey] = $target;
            } elseif ($targets[$sourceKey] !== null
                && ThemePlaybackExclusions::canonicalItemId($targets[$sourceKey]) !== ThemePlaybackExclusions::canonicalItemId($target)) {
                $targets[$sourceKey] = null;
            }
        }
        // A GUID used as a destination cannot also infer an onward alias from
        // another spelling. Exact aliases still apply without that fallback.
        foreach ($replacements as $target) {
            $targetKey = ThemePlaybackExclusions::canonicalItemId($target);
            if (isset($targets[$targetKey])
                && ThemePlaybackExclusions::canonicalItemId($targets[$targetKey]) !== $targetKey) {
                $targets[$targetKey] = null;
            }
        }

        return $targets;
    }

    /** @param array<string, string> $replacements @param array<string, string|null> $canonicalTargets */
    public static function resolvedMovieId(string $itemId, array $replacements, array $canonicalTargets): string
    {
        if (isset($replacements[$itemId])) {
            return $replacements[$itemId];
        }
        $key = ThemePlaybackExclusions::canonicalItemId($itemId);

        return $canonicalTargets[$key] ?? $itemId;
    }

    public static function isFullGuidKey(string $key): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $key) === 1;
    }

    /** @param list<string> $reasons */
    private function applyReasonFilter(\Dibi\Fluent $selection, array $reasons): void
    {
        $document = "CASE WHEN JSON_VALID(transcode_reasons) THEN transcode_reasons ELSE '[]' END";
        if ($this->platform->isSqlite()) {
            $selection->where('JSON_TYPE(' . $document . ') = %s', 'array');
            $selection->where('EXISTS (SELECT 1 FROM JSON_EACH(' . $document . ") AS reason WHERE reason.type = 'text' AND reason.value COLLATE BINARY IN %in)", $reasons);

            return;
        }

        $selection->where('JSON_TYPE(' . $document . ') = %s', 'ARRAY');
        $matches = [];
        $parameters = [];
        foreach ($reasons as $reason) {
            // Search returns JSON paths. Only "$[n]" identifies a top-level
            // string; nested arrays and objects must not become reason tokens.
            $matches[] = 'JSON_SEARCH(CONVERT(' . $document . " USING utf8mb4) COLLATE utf8mb4_bin, 'all', CONVERT(%s USING utf8mb4) COLLATE utf8mb4_bin, '!') REGEXP %s";
            $parameters[] = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $reason);
            $parameters[] = '"\\$\\[[0-9]+\\]"';
        }
        $selection->where('(' . implode(' OR ', $matches) . ')', ...$parameters);
    }

    private function applyMediaFilter(\Dibi\Fluent $selection, HistoryFilters $filters): void
    {
        if ($filters->mediaType === 'item') {
            if ($filters->mediaItemType === 'Movie') {
                $this->applyMovieMediaIdFilter($selection, $filters->mediaId);
            } else {
                $selection->where($this->platform->isSqlite()
                    ? 'item_id COLLATE BINARY = %s'
                    : 'BINARY item_id = %s', $filters->mediaId);
            }
            $selection->where($this->platform->isSqlite()
                ? 'item_type COLLATE BINARY = %s'
                : 'BINARY item_type = %s', $filters->mediaItemType);

            return;
        }

        $selection->where($this->platform->isSqlite()
            ? 'item_type COLLATE BINARY = %s'
            : 'BINARY item_type = %s', 'Episode');
        $selection->where($this->platform->isSqlite()
            ? 'series_name COLLATE BINARY = %s'
            : 'BINARY series_name = %s', $filters->mediaTitle);
        $selection->where($this->platform->isSqlite()
            ? 'library COLLATE BINARY = %s'
            : 'BINARY library = %s', $filters->mediaLibrary);
        $selection->where('library_resolved_at IS NOT NULL');
        if ($this->platform->isSqlite()) {
            $selection->where('library_resolved_at <> %s', '');
        }
    }

    private function applyMovieMediaIdFilter(\Dibi\Fluent $selection, string $itemId): void
    {
        $replacements = $this->movieReplacements->all();
        $canonicalTargets = self::canonicalMovieAliasTargets($replacements);
        $target = self::resolvedMovieId($itemId, $replacements, $canonicalTargets);
        $targetKey = ThemePlaybackExclusions::canonicalItemId($target);
        $members = [];
        if (ThemePlaybackExclusions::canonicalItemId($canonicalTargets[$targetKey] ?? $target) === $targetKey) {
            $members[$targetKey] = true;
        }
        foreach ($canonicalTargets as $sourceKey => $replacement) {
            if ($replacement !== null && ThemePlaybackExclusions::canonicalItemId($replacement) === $targetKey) {
                $members[$sourceKey] = true;
            }
        }
        // Exact aliases take precedence over GUID fallback, including when
        // several spellings have conflicting destinations.
        $exactMembers = [];
        $excludedMembers = [];
        foreach ($replacements as $source => $replacement) {
            if (ThemePlaybackExclusions::canonicalItemId($replacement) === $targetKey) {
                $exactMembers[] = (string) $source;
            } elseif (isset($members[ThemePlaybackExclusions::canonicalItemId((string) $source)])) {
                $excludedMembers[] = (string) $source;
            }
        }

        $predicates = [];
        $parameters = [];
        foreach ($members as $member => $_) {
            $member = (string) $member;
            if (self::isFullGuidKey($member)) {
                $dashed = substr($member, 0, 8) . '-' . substr($member, 8, 4) . '-'
                    . substr($member, 12, 4) . '-' . substr($member, 16, 4) . '-'
                    . substr($member, 20, 12);
                $predicates[] = '(LOWER(item_id) = %s OR LOWER(item_id) = %s)';
                $parameters[] = $member;
                $parameters[] = $dashed;
            } else {
                $predicates[] = $this->platform->isSqlite() ? 'item_id COLLATE BINARY = %s' : 'BINARY item_id = %s';
                $parameters[] = $member;
            }
        }
        if ($predicates !== []) {
            $predicates = ['(' . implode(' OR ', $predicates) . ')'];
            if ($excludedMembers !== []) {
                $predicates[0] .= $this->platform->isSqlite() ? ' AND item_id COLLATE BINARY NOT IN %in' : ' AND BINARY item_id NOT IN %in';
                $parameters[] = $excludedMembers;
            }
            $predicates[0] = '(' . $predicates[0] . ')';
        }
        if ($exactMembers !== []) {
            $predicates[] = $this->platform->isSqlite() ? 'item_id COLLATE BINARY IN %in' : 'BINARY item_id IN %in';
            $parameters[] = $exactMembers;
        }
        $selection->where('(' . implode(' OR ', $predicates) . ')', ...$parameters);
    }

    /** Shared by Statistics and its History links. Missing flags stay unclassified. */
    public static function conversionSql(): string
    {
        return "CASE
            WHEN is_audio_direct = 0 AND (item_type = 'Audio' OR is_video_direct = 1) THEN 'audio'
            WHEN is_video_direct = 0 AND item_type <> 'Audio' THEN 'video'
            WHEN is_video_direct = 1 AND is_audio_direct = 1 THEN 'remux'
            ELSE 'unknown' END";
    }

    private function applyMethodFilter(\Dibi\Fluent $selection, string $method): void
    {
        $exact = fn (string $value): string => $this->db->translate(
            $this->platform->isSqlite()
                ? 'play_method COLLATE BINARY = %s'
                : 'BINARY play_method = %s',
            $value,
        );
        $notExact = fn (string $value): string => $this->db->translate(
            $this->platform->isSqlite()
                ? 'play_method COLLATE BINARY <> %s'
                : 'BINARY play_method <> %s',
            $value,
        );

        if (str_starts_with($method, 'transcode-')) {
            $selection->where($exact('Transcode'));
            $selection->where(self::conversionSql() . ' = %s', substr($method, strlen('transcode-')));
        } elseif ($method === 'transcode') {
            $selection->where($exact('Transcode'));
        } elseif ($method === 'direct-stream') {
            $selection->where($exact('DirectStream'));
        } elseif ($method === 'direct') {
            $selection->where('(play_method IS NULL OR ' . $notExact('Transcode') . ')');
        } elseif ($method === 'direct-play') {
            $selection->where('(play_method IS NULL OR ('
                . $notExact('Transcode') . ' AND ' . $notExact('DirectStream') . '))');
        }
    }
}
