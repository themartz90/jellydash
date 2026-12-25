<?php

declare(strict_types=1);

namespace Mk\Framework\Health;

use Mk\Framework\Container;
use Mk\Framework\Jellyfin\JellyfinReadContext;
use Mk\Framework\Jellyfin\JellyfinRuntime;

/** Check the selected server after reading the shared statistics or recap cache. */
final class HistoryCoverage
{
    public static function interrupted(
        ?JellyfinReadContext $source,
        ?\DateTimeImmutable $start,
        \DateTimeImmutable $until,
        ?int $now = null,
    ): bool {
        try {
            $database = $source->database ?? Container::db();
            $server = $source->connection ?? JellyfinRuntime::connection($database);
            $log = (new WorkerStatusRepository($database))->collectionLog($server);
            return $log->overlaps($start?->getTimestamp() ?? 0, $until->getTimestamp(), $now ?? time(),
                HistoryCollectionLog::interval(), $server->enabled && $server->configured());
        } catch (\Throwable) {
            // Diagnostics may be unavailable even when a cached report is readable.
            return false;
        }
    }
}
