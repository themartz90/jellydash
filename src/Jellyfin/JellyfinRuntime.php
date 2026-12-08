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
                $result->name,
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

    public static function find(string $id, ?Database $database = null): ?JellyfinConnection
    {
        if ($id === JellyfinConnection::PRIMARY_ID) {
            return self::connection($database);
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            return null;
        }
        $database ??= Container::db();
        if (!$database->getPlatform()->tableExists('jellyfin_secondary_connections')) {
            return null;
        }
        return (new JellyfinConnectionService(new JellyfinConnectionRepository($database, initializeSchema: false)))->find($id);
    }

    /** @return list<JellyfinConnection> */
    public static function connections(Database $database): array
    {
        if (!$database->getPlatform()->tableExists('jellyfin_secondary_connections')) {
            return [self::connection($database)];
        }
        return (new JellyfinConnectionService(new JellyfinConnectionRepository($database, initializeSchema: false)))->connections();
    }

    public static function hasEnabledSecondary(Database $database): bool
    {
        if (!$database->getPlatform()->tableExists('jellyfin_secondary_connections')) {
            return false;
        }
        foreach (self::connections($database) as $connection) {
            if ($connection->id !== JellyfinConnection::PRIMARY_ID && $connection->enabled && $connection->configured()) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    public static function enabledIds(Database $database): array
    {
        $ids = [];
        foreach (self::connections($database) as $connection) {
            if ($connection->enabled && $connection->configured()) {
                $ids[] = $connection->id;
            }
        }
        return $ids;
    }
}
