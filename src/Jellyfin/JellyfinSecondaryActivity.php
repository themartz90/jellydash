<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Database;

/** Orders a secondary's durable playback side effects against registry changes. */
final class JellyfinSecondaryActivity
{
    public function __construct(private readonly Database $database, private readonly string $serverId)
    {
    }

    public function assertCurrent(JellyfinConnection $connection): void
    {
        $row = $this->database->getDibi()->select('config_revision, enabled')->from('jellyfin_secondary_connections')
            ->where('id = %s', $this->serverId)->fetch();
        if (!$row || !$connection->enabled || !(bool) $row['enabled']
            || (int) $row['config_revision'] !== $connection->revision) {
            throw new JellyfinConnectionException('stale_connection');
        }
    }

    /**
     * The caller may use this during delivery. SQLite's file lock and MariaDB's
     * advisory lock are independent of SQL transactions and other sources.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        if ($this->database->getPlatform()->isSqlite()) {
            return HistorySampleQueue::forDatabase($this->database, $this->serverId)->withActivityLock($operation);
        }

        $db = $this->database->getDibi();
        $key = 'jellydash:source:' . substr(hash('sha256', (string) $db->getConfig('database') . ':' . $this->serverId), 0, 46);
        if ((int) $db->query('SELECT GET_LOCK(%s, %i)', $key, 5)->fetchSingle() !== 1) {
            throw new HistoryWriteBusyException('Playback for this Jellyfin server is being updated.');
        }
        try {
            return $operation();
        } finally {
            $db->query('SELECT RELEASE_LOCK(%s)', $key);
        }
    }
}
