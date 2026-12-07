<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Database;

final class JellyfinRuntime
{
    /** @var \WeakMap<\Dibi\Connection, JellyfinConnection>|null */
    private static ?\WeakMap $resolved = null;

    /**
     * Share a resolved configuration for this request or one-shot worker.
     * An unreadable database cannot establish that the environment is active.
     */
    public static function connection(?Database $database = null): JellyfinConnection
    {
        try {
            $database ??= Container::db();
            $db = $database->getDibi();
            self::$resolved ??= new \WeakMap();
            $result = self::$resolved[$db] ??= $database->getPlatform()->tableExists('jellyfin_connection')
                ? (new JellyfinConnectionService(new JellyfinConnectionRepository($database, initializeSchema: false)))->resolve()
                : JellyfinConnection::fromEnvironment();
            return $result->source === 'database' ? $result : JellyfinConnection::fromEnvironment(
                $result->revision > 0 ? $result->storageScope : null,
                $result->revision,
                $result->boundServerId,
            );
        } catch (\Dibi\Exception) {
            return new JellyfinConnection(
                'unavailable', '', '', true, 0,
                ThemePlaybackExclusions::serverKey((string) Config::get('JELLYFIN_URL', '')),
            );
        }
    }

    public static function invalidate(\Dibi\Connection $db): void
    {
        if (self::$resolved !== null) {
            unset(self::$resolved[$db]);
        }
    }
}
