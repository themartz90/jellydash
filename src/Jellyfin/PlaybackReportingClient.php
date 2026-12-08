<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

/**
 * Playback Reporting plugin HTTP API (custom query, presence, compatibility).
 */
class PlaybackReportingClient
{
    public const CHUNK_SIZE = 500;

    private const QUERY_PATH = '/user_usage_stats/submit_custom_query';
    private const ACTIVITY_COLUMNS = 'DateCreated, UserId, ItemId, ItemType, ItemName, PlaybackMethod, ClientName, DeviceName, PlayDuration';

    private JellyfinClient $jellyfin;

    private ?bool $pauseDurationAvailable = null;

    public function __construct(?JellyfinClient $jellyfin = null)
    {
        $this->jellyfin = $jellyfin ?? new JellyfinClient();
    }

    /**
     * One page of PlaybackActivity rows, already mapped to play_history fields.
     *
     * @return array{rows: list<array<string, mixed>>, fetched: int}
     */
    public function activityChunk(PlaybackReportingParser $parser, int $offset, int $limit = self::CHUNK_SIZE): array
    {
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $columns = self::ACTIVITY_COLUMNS;
        if ($this->hasPauseDuration()) {
            $columns .= ', PauseDuration';
        }

        $sql = 'SELECT ' . $columns
            . ' FROM PlaybackActivity ORDER BY DateCreated, rowid LIMIT ' . $limit . ' OFFSET ' . $offset;

        $payload = $this->customQuery($sql, 60);

        return [
            'rows' => $parser->parseApiResults($payload['columns'], $payload['results']),
            'fetched' => count($payload['results']),
        ];
    }

    /** @return array{count: int, lastRowId: int} */
    public function activityBoundary(): array
    {
        $payload = $this->customQuery('SELECT COUNT(*), COALESCE(MAX(rowid), 0) FROM PlaybackActivity', 30);
        $values = $payload['results'][0] ?? null;
        if (!is_array($values) || count($values) !== 2 || !is_numeric($values[0]) || !is_numeric($values[1])) {
            throw new \RuntimeException('Playback Reporting returned an invalid import boundary.');
        }

        return ['count' => max(0, (int) $values[0]), 'lastRowId' => max(0, (int) $values[1])];
    }

    /**
     * Keyset pages do not shift when the plugin prunes earlier records. The
     * captured upper rowid excludes ordinary new inserts during this import.
     * This is a bounded traversal, not a transaction on the remote database.
     *
     * @return array{rows: list<array<string, mixed>>, fetched: int, cursor: int}
     */
    public function activityPage(PlaybackReportingParser $parser, int $afterRowId, int $lastRowId, int $limit = self::CHUNK_SIZE): array
    {
        $columns = self::ACTIVITY_COLUMNS . ($this->hasPauseDuration() ? ', PauseDuration' : '');
        $payload = $this->customQuery(
            'SELECT rowid AS jellydash_row_id, ' . $columns . ' FROM PlaybackActivity WHERE rowid > '
            . max(0, $afterRowId) . ' AND rowid <= ' . max(0, $lastRowId)
            . ' ORDER BY rowid LIMIT ' . max(1, $limit),
            60,
        );
        $cursor = $afterRowId;
        foreach ($payload['results'] as $row) {
            if (!is_array($row) || !isset($row[0]) || !is_numeric($row[0]) || (int) $row[0] <= $cursor || (int) $row[0] > $lastRowId) {
                throw new \RuntimeException('Playback Reporting returned an invalid page cursor.');
            }
            $cursor = (int) $row[0];
        }

        return [
            'rows' => $parser->parseApiResults($payload['columns'], $payload['results']),
            'fetched' => count($payload['results']),
            'cursor' => $cursor,
        ];
    }

    /**
     * Number of PlaybackActivity rows the plugin can see. Used for the
     * confirmation dialog; the actual import still maps each row.
     */
    public function count(): int
    {
        $payload = $this->customQuery(
            'SELECT COUNT(*) FROM PlaybackActivity',
            30,
        );

        $first = $payload['results'][0] ?? null;
        if (!is_array($first) || $first === []) {
            throw new \RuntimeException('Playback Reporting returned an invalid count.');
        }

        return max(0, (int) reset($first));
    }

    /**
     * Cheap probe: the Playback Reporting plugin is installed and answering.
     */
    public function available(): bool
    {
        try {
            $payload = $this->jellyfin->verifiedRead()->getJson('/user_usage_stats/type_filter_list', 4);

            return is_array($payload);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Plugin presence plus whether CustomQuery can actually run.
     * v17 on Jellyfin 10.11.9+ is a known broken combo; HTTP 500 is the fallback.
     *
     * @return array{available: bool, importable: bool, broken: bool, help_url: ?string}
     */
    public function status(bool $probeQuery = false): array
    {
        $available = $this->available();
        $jellyfinVersion = $available ? $this->jellyfinVersion() : null;
        $pluginVersion = $available ? $this->pluginVersion() : null;
        $customQueryOk = null;
        if ($available && $probeQuery) {
            $customQueryOk = $this->customQueryAlive();
        }

        $state = PlaybackReportingCompatibility::importState(
            $available,
            $jellyfinVersion,
            $pluginVersion,
            $customQueryOk,
        );

        return [
            'available' => $available,
            'importable' => $state['importable'],
            'broken' => $state['broken'],
            'help_url' => $state['broken'] ? PlaybackReportingCompatibility::HELP_URL : null,
        ];
    }

    /**
     * @return array{columns: array<int, mixed>, results: array<int, mixed>}
     */
    protected function customQuery(string $sql, int $timeout): array
    {
        try {
            $payload = $this->jellyfin->verifiedRead()->postJson(
                self::QUERY_PATH,
                [
                    'CustomQueryString' => $sql,
                    'ReplaceUserId' => false,
                ],
                $timeout,
            );
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->queryErrorMessage($e->getMessage()), previous: $e);
        }

        if (!is_array($payload)) {
            throw new \RuntimeException('Playback Reporting returned an invalid payload.');
        }

        $message = strtolower((string) ($payload['message'] ?? ''));
        if ($message !== '' && !str_contains($message, 'query executed')) {
            throw new \RuntimeException('Playback Reporting query failed: ' . (string) $payload['message']);
        }

        $columns = $payload['colums'] ?? $payload['columns'] ?? [];
        $results = $payload['results'] ?? [];
        if (!is_array($columns) || !is_array($results)) {
            throw new \RuntimeException('Playback Reporting returned an invalid payload.');
        }

        return [
            'columns' => $columns,
            'results' => $results,
        ];
    }

    private function hasPauseDuration(): bool
    {
        if ($this->pauseDurationAvailable !== null) {
            return $this->pauseDurationAvailable;
        }

        try {
            $payload = $this->customQuery('PRAGMA table_info(PlaybackActivity)', 15);
        } catch (\Throwable) {
            return $this->pauseDurationAvailable = false;
        }

        $nameIndex = null;
        foreach ($payload['columns'] as $index => $column) {
            if (strcasecmp((string) $column, 'name') === 0) {
                $nameIndex = (int) $index;
                break;
            }
        }

        foreach ($payload['results'] as $row) {
            if (!is_array($row)) {
                continue;
            }

            $name = $nameIndex !== null
                ? (string) ($row[$nameIndex] ?? '')
                : (string) ($row[1] ?? '');
            if (strcasecmp($name, 'PauseDuration') === 0) {
                return $this->pauseDurationAvailable = true;
            }
        }

        return $this->pauseDurationAvailable = false;
    }

    private function queryErrorMessage(string $message): string
    {
        if (str_contains($message, 'HTTP 500')) {
            return 'Playback Reporting API is incompatible with this Jellyfin (needs plugin v18+ on 10.11.9+). Drop a TSV backup instead.';
        }

        if (str_contains($message, 'HTTP 404')) {
            return 'Jellyfin request failed with HTTP 404. Is the Playback Reporting plugin installed?';
        }

        return $message;
    }

    private function jellyfinVersion(): ?string
    {
        try {
            $payload = $this->jellyfin->getJson('/System/Info/Public', 4);
            if (!is_array($payload)) {
                return null;
            }
            $version = PlaybackReportingCompatibility::normalizeVersion((string) ($payload['Version'] ?? ''));

            return $version !== '' ? $version : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function pluginVersion(): ?string
    {
        try {
            $payload = $this->jellyfin->getJson('/Plugins', 4);
            if (!is_array($payload)) {
                return null;
            }

            $guid = strtolower(str_replace('-', '', PlaybackReportingCompatibility::PLUGIN_GUID));
            foreach ($payload as $plugin) {
                if (!is_array($plugin)) {
                    continue;
                }
                $id = strtolower(str_replace('-', '', (string) ($plugin['Id'] ?? '')));
                $name = strtolower(trim((string) ($plugin['Name'] ?? '')));
                if ($id !== $guid && $name !== 'playback reporting') {
                    continue;
                }
                $version = PlaybackReportingCompatibility::normalizeVersion((string) ($plugin['Version'] ?? ''));
                if ($version !== '') {
                    return $version;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * true = CustomQuery ran, false = known 500 incompatibility, null = other failure.
     */
    private function customQueryAlive(): ?bool
    {
        try {
            $this->customQuery('SELECT DateCreated FROM PlaybackActivity LIMIT 1', 8);

            return true;
        } catch (\Throwable $e) {
            return PlaybackReportingCompatibility::isCustomQueryBrokenMessage($e->getMessage()) ? false : null;
        }
    }
}
