<?php

declare(strict_types=1);

namespace Mk\Framework\Health;

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Jellyfin\HistoryPollDeferredException;
use Mk\Framework\Jellyfin\HistoryWriteBusyException;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinSecondaryActivity;
use Mk\Framework\Notifications\AvailabilityNotice;
use Mk\Framework\SchemaReadyCache;

final class WorkerStatusRepository
{
    /** @var list<string> */
    private const COMPONENTS = [
        'history',
        'jellyseerr',
        'playback_notifications',
        'request_notifications',
        'playback_delivery',
        'request_delivery',
        'libraries',
        'downloads',
    ];

    /** @var list<string> */
    private const ERROR_CODES = [
        'request_failed',
        'delivery_failed',
        'timeout',
        'authentication_failed',
        'database_failed',
        'jellyfin_unavailable',
    ];

    private readonly Database $database;
    private readonly \Dibi\Connection $connection;
    /** @var \WeakMap<\Dibi\Connection, true>|null */
    private static ?\WeakMap $schemaConnections = null;

    public function __construct(?Database $database = null)
    {
        $this->database = $database ?? Container::db();
        $this->connection = $this->database->getDibi();
        self::ensureSchemaOnce($this->database);
    }

    public static function ensureSchemaOnce(Database $database): void
    {
        $db = $database->getDibi();
        self::$schemaConnections ??= new \WeakMap();
        if (isset(self::$schemaConnections[$db])) {
            return;
        }

        self::runSchema($database, false);
        self::$schemaConnections[$db] = true;
    }

    public static function ensureSchema(Database $database): void
    {
        self::runSchema($database, true);
        self::$schemaConnections ??= new \WeakMap();
        self::$schemaConnections[$database->getDibi()] = true;
    }

    private static function runSchema(Database $database, bool $forceRefresh): void
    {
        $platform = $database->getPlatform();
        SchemaReadyCache::ensure($platform, 'worker_status', static function () use ($platform): void {
            $platform->createTable(
                'CREATE TABLE IF NOT EXISTS `system_status` (
                    `source_id` varchar(64) NOT NULL,
                    `component` varchar(64) NOT NULL,
                    `attempt_sequence` bigint NOT NULL DEFAULT 0,
                    `attempt_token` char(64) DEFAULT NULL,
                    `status` varchar(16) NOT NULL,
                    `error_code` varchar(64) DEFAULT NULL,
                    `last_started_at` bigint DEFAULT NULL,
                    `last_finished_at` bigint DEFAULT NULL,
                    `last_success_at` bigint DEFAULT NULL,
                    `history_collection` TEXT DEFAULT NULL,
                    `availability_notice` TEXT DEFAULT NULL,
                    PRIMARY KEY (`source_id`, `component`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE IF NOT EXISTS `system_status` (
                    `source_id` TEXT NOT NULL,
                    `component` TEXT NOT NULL,
                    `attempt_sequence` INTEGER NOT NULL DEFAULT 0,
                    `attempt_token` TEXT DEFAULT NULL,
                    `status` TEXT NOT NULL,
                    `error_code` TEXT DEFAULT NULL,
                    `last_started_at` INTEGER DEFAULT NULL,
                    `last_finished_at` INTEGER DEFAULT NULL,
                    `last_success_at` INTEGER DEFAULT NULL,
                    `history_collection` TEXT DEFAULT NULL,
                    `availability_notice` TEXT DEFAULT NULL,
                    PRIMARY KEY (`source_id`, `component`)
                )'
            );

            $columns = [
                'history_collection' => ['`history_collection` TEXT DEFAULT NULL', '`history_collection` TEXT DEFAULT NULL'],
                'availability_notice' => ['`availability_notice` TEXT DEFAULT NULL', '`availability_notice` TEXT DEFAULT NULL'],
                'attempt_sequence' => ['`attempt_sequence` bigint NOT NULL DEFAULT 0', '`attempt_sequence` INTEGER NOT NULL DEFAULT 0'],
                'attempt_token' => ['`attempt_token` char(64) DEFAULT NULL', '`attempt_token` TEXT DEFAULT NULL'],
                'status' => ['`status` varchar(16) NOT NULL DEFAULT \'failed\'', '`status` TEXT NOT NULL DEFAULT \'failed\''],
                'error_code' => ['`error_code` varchar(64) DEFAULT NULL', '`error_code` TEXT DEFAULT NULL'],
                'last_started_at' => ['`last_started_at` bigint DEFAULT NULL', '`last_started_at` INTEGER DEFAULT NULL'],
                'last_finished_at' => ['`last_finished_at` bigint DEFAULT NULL', '`last_finished_at` INTEGER DEFAULT NULL'],
                'last_success_at' => ['`last_success_at` bigint DEFAULT NULL', '`last_success_at` INTEGER DEFAULT NULL'],
            ];
            foreach ($columns as $name => [$mariaDb, $sqlite]) {
                if (!$platform->columnExists('system_status', $name)) {
                    try {
                        $platform->addColumn('system_status', $mariaDb, $sqlite);
                    } catch (\Dibi\Exception $e) {
                        // Another request may have completed the same lazy schema
                        // upgrade after our existence check.
                        if (!$platform->columnExists('system_status', $name)) {
                            throw $e;
                        }
                    }
                }
            }
        }, $forceRefresh);
    }

    public function start(string $component, string $source = 'default', ?int $now = null): string
    {
        $this->assertComponent($component);
        $source = $this->normalizeSource($source);
        $now ??= time();
        $token = bin2hex(random_bytes(32));

        try {
            $this->connection->insert('system_status', [
                'source_id' => $source,
                'component' => $component,
                'attempt_sequence' => 1,
                'attempt_token' => $token,
                'status' => 'running',
                'error_code' => null,
                'last_started_at' => $now,
                'last_finished_at' => null,
                'last_success_at' => null,
            ])->execute();

            return $token;
        } catch (\Throwable $error) {
            if (!$this->rowExists($component, $source)) {
                throw $error;
            }
        }

        $this->connection->query(
            'UPDATE `system_status` SET `attempt_sequence` = `attempt_sequence` + 1, `attempt_token` = %s, `status` = %s, `error_code` = NULL, `last_started_at` = %i, `last_finished_at` = NULL WHERE `source_id` = %s AND `component` = %s AND (`last_started_at` IS NULL OR `last_started_at` <= %i)',
            $token,
            'running',
            $now,
            $source,
            $component,
            $now,
        );

        return $token;
    }

    public function succeed(string $component, string $token, string $source = 'default', ?int $now = null): void
    {
        $this->complete($component, $token, $source, 'success', null, $now);
    }

    public function deferHistory(string $token, string $reason, string $source = 'default', ?int $now = null): void
    {
        $this->complete('history', $token, $source, 'deferred', $reason, $now);
    }

    public function fail(string $component, string $token, string $errorCode = 'request_failed', string $source = 'default', ?int $now = null): void
    {
        $errorCode = in_array($errorCode, self::ERROR_CODES, true) ? $errorCode : 'request_failed';
        $this->complete($component, $token, $source, 'failed', $errorCode, $now);
    }

    /** @return array<string, array{component:string,status:string,error_code:?string,last_started_at:?int,last_finished_at:?int,last_success_at:?int}> */
    public function all(string $source = 'default'): array
    {
        $rows = $this->connection->select('component, status, error_code, last_started_at, last_finished_at, last_success_at')
            ->from('system_status')->where('source_id = %s', $this->normalizeSource($source))->fetchAll();
        $result = [];
        foreach ($rows as $row) {
            $data = $row->toArray();
            foreach (['last_started_at', 'last_finished_at', 'last_success_at'] as $field) {
                $data[$field] = $data[$field] === null ? null : (int) $data[$field];
            }
            $result[(string) $data['component']] = $data;
        }

        return $result;
    }

    /** Order completion and delivery against a secondary being edited or disabled mid-poll. */
    public function withCurrentServer(JellyfinConnection $server, string $token, int $now, callable $finish): void
    {
        if ($server->id === JellyfinConnection::PRIMARY_ID) {
            $finish();
            return;
        }
        $activity = new JellyfinSecondaryActivity($this->database, $server->id);
        try {
            $activity->run(static function () use ($activity, $server, $finish): void {
                $activity->assertCurrent($server);
                $finish();
            });
        } catch (HistoryWriteBusyException) {
            $this->deferHistory($token, 'history_busy', $server->id, $now);
        } catch (JellyfinConnectionException $error) {
            if ($error->reason !== 'stale_connection') {
                throw $error;
            }
            $this->deferHistory($token, 'stale_connection', $server->id, $now);
        }
    }

    public function collectionLog(JellyfinConnection $server): HistoryCollectionLog
    {
        $raw = $this->connection->select('history_collection')->from('system_status')
            ->where('source_id = %s AND component = %s', HistoryCollectionLog::source($server), 'history')->fetchSingle();
        return HistoryCollectionLog::restore($server, is_string($raw) ? $raw : null);
    }

    /**
     * The same winning poll commits the worker status, the log and any new
     * alert together. Notification delivery runs outside the write transaction.
     */
    public function finishHistory(
        JellyfinConnection $server,
        string $token,
        string $status,
        ?string $code,
        int $delay,
        int $now,
    ): ?string {
        $source = HistoryCollectionLog::source($server);
        $row = $this->connection->select('history_collection, availability_notice')->from('system_status')
            ->where('source_id = %s AND component = %s AND attempt_token = %s', $source, 'history', $token)->fetch();
        if (!$row) {
            return null;
        }
        $log = HistoryCollectionLog::restore($server, $row['history_collection']);
        $cause = match (true) {
            $status === 'success', $code === HistoryPollDeferredException::DRAIN, $code === HistoryPollDeferredException::CLASSIFICATION => null,
            $code === 'jellyfin_unavailable' => 'unavailable',
            $code === 'authentication_failed' => 'authentication',
            $status === 'deferred' => 'busy',
            default => 'failed',
        };
        $sameSource = $log->initialized();
        $event = $log->record($now, $cause, HistoryCollectionLog::interval(), $delay);
        $extra = ['history_collection' => $log->encode()];
        $pending = $row['availability_notice'];
        if ($event !== null) {
            $pending = $extra['availability_notice'] = AvailabilityNotice::create($event, $now)->encode();
        } elseif ($pending !== null) {
            $notice = AvailabilityNotice::read($pending);
            if (!$sameSource || $notice === null || ($notice->event === 'unavailable' ? $cause !== 'unavailable' : $cause !== null)) {
                $pending = $extra['availability_notice'] = null;
            }
        }
        return $this->complete('history', $token, $source, $status, $code, $now, $extra) ? $pending : null;
    }

    public function replaceNotice(JellyfinConnection $server, string $expected, ?string $replacement): bool
    {
        $this->connection->update('system_status', ['availability_notice' => $replacement])
            ->where('source_id = %s AND component = %s AND availability_notice = %s', HistoryCollectionLog::source($server), 'history', $expected)
            ->execute();
        return $this->connection->getAffectedRows() === 1;
    }

    /** @param array<string, ?string> $extra */
    private function complete(
        string $component,
        string $token,
        string $source,
        string $status,
        ?string $errorCode,
        ?int $now,
        array $extra = [],
    ): bool {
        $this->assertComponent($component);
        $now ??= time();
        $values = ['status' => $status, 'error_code' => $errorCode, 'last_finished_at' => $now, 'attempt_token' => null];
        if ($status === 'success') {
            $values['last_success_at'] = $now;
        }
        $this->connection->update('system_status', $values + $extra)
            ->where('source_id = %s AND component = %s AND attempt_token = %s', $this->normalizeSource($source), $component, $token)
            ->execute();
        return $this->connection->getAffectedRows() === 1;
    }

    private function rowExists(string $component, string $source): bool
    {
        return (bool) $this->connection->select('1')->from('system_status')
            ->where('source_id = %s AND component = %s', $source, $component)->fetchSingle();
    }

    private function assertComponent(string $component): void
    {
        if (!in_array($component, self::COMPONENTS, true)) {
            throw new \InvalidArgumentException('Unknown worker status component.');
        }
    }

    private function normalizeSource(string $source): string
    {
        $source = trim($source);
        if ($source === '' || strlen($source) > 64) {
            throw new \InvalidArgumentException('Invalid worker status source.');
        }

        return $source;
    }
}
