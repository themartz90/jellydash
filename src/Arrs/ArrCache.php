<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

use Mk\Framework\Cache\AtomicJsonFile;

final class ArrCache
{
    public const TTL_QUEUE = 15;
    public const TTL_CALENDAR = 180;
    public const TTL_WANTED = 180;
    public const TTL_HEALTH = 180;
    public const TTL_DISK = 300;
    public const TTL_SUMMARY = 300;

    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = rtrim($directory ?? (dirname(__DIR__, 2) . '/var/cache/arrs'), '/\\');
    }

    /**
     * @template T
     * @param callable(): T $loader
     * @return T
     */
    public function remember(ArrConnection $connection, string $slice, int $ttlSeconds, callable $loader, bool $forceRefresh = false): mixed
    {
        if ($this->directory === '') {
            return $loader();
        }

        $path = $this->slicePath($connection, $slice);
        $file = new AtomicJsonFile($path);
        $now = time();

        if (!$forceRefresh) {
            $cached = $file->read();
            if (is_array($cached)
                && ($cached['revision'] ?? null) === $connection->configRevision
                && is_int($cached['expires_at'] ?? null)
                && $cached['expires_at'] > $now
                && array_key_exists('data', $cached)) {
                /** @var T */
                return $cached['data'];
            }
        }

        $data = $loader();
        try {
            $file->write([
                'connection_id' => $connection->id,
                'revision' => $connection->configRevision,
                'cached_at' => $now,
                'expires_at' => $now + max(1, $ttlSeconds),
                'data' => $data,
            ]);
        } catch (\Throwable) {
            // Read-only cache storage must never break live responses.
        }

        return $data;
    }

    public function invalidateConnection(string $connectionId): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }
        $prefix = hash('sha256', $connectionId) . '-';
        foreach (glob($this->directory . '/' . $prefix . '*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function invalidateConnectionSlice(string $connectionId, string $slice): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }
        $prefix = hash('sha256', $connectionId) . '-' . hash('sha256', $slice) . '.json';
        $path = $this->directory . '/' . $prefix;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function invalidateQueueAndWanted(string $connectionId): void
    {
        $this->invalidateConnectionSlice($connectionId, 'queue');
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }
        // Wanted pages & calendars may carry page/range suffixes, so clear matching connection entries safely.
        $this->invalidateConnection($connectionId);
    }

    public function slicePath(ArrConnection $connection, string $slice): string
    {
        return $this->directory . '/' . hash('sha256', $connection->id) . '-' . hash('sha256', $slice) . '.json';
    }
}
