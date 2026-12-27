<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Cache\AtomicJsonFile;

/**
 * Small per-range cache for completed Statistics page payloads.
 *
 * The current request supplies the clock so a cache entry cannot survive a
 * calendar boundary merely because its TTL has not elapsed yet.
 */
final class StatisticsPayloadCache
{
    private const CACHE_SCHEMA_VERSION = 6;
    private const DEFAULT_TTL = 120;
    private const MOST_WATCHED_TTL = 600;

    private string $cacheDirectory;

    public function __construct(?string $cacheDirectory = null, private int $ttl = self::DEFAULT_TTL)
    {
        $this->cacheDirectory = rtrim($cacheDirectory ?? CACHE_DIR . '/statistics', '/\\');
        $this->ttl = max(1, $this->ttl);
    }

    /**
     * @param callable(): mixed $builder
     * @return array<string, mixed>
     */
    public function remember(
        string $range,
        \DateTimeImmutable $now,
        string $contextFingerprint,
        callable $builder,
    ): array {
        $range = StatisticsPeriod::normalizeRange($range);
        $cached = $this->freshStats($range, $now, $contextFingerprint);
        if ($cached !== null) {
            return $cached;
        }

        $lock = $this->openLock($range);
        if ($lock === null) {
            return $this->rebuild($range, $now, $contextFingerprint, $builder);
        }

        try {
            if (!@flock($lock, LOCK_EX)) {
                return $this->rebuild($range, $now, $contextFingerprint, $builder);
            }

            // Another request may have finished the payload while this request
            // was waiting for the per-range lock.
            $cached = $this->freshStats($range, $now, $contextFingerprint);
            if ($cached !== null) {
                return $cached;
            }

            return $this->rebuild($range, $now, $contextFingerprint, $builder);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * @param callable(): mixed $builder
     * @return array<string, mixed>
     */
    private function rebuild(
        string $range,
        \DateTimeImmutable $now,
        string $contextFingerprint,
        callable $builder,
    ): array {
        $stats = $builder();
        if (!is_array($stats)) {
            throw new \UnexpectedValueException('Statistics payload builders must return an array.');
        }

        $this->write($range, [
            'schema_version' => self::CACHE_SCHEMA_VERSION,
            'range' => $range,
            'context_fingerprint' => $contextFingerprint,
            'generated_at' => $now->getTimestamp(),
            'local_date' => $now->format('Y-m-d'),
            'stats' => $stats,
        ]);

        return $stats;
    }

    /**
     * Cache the all-time Most Watched card lists independently so shorter
     * range refreshes (week/month/year) do not scan the full play_history
     * table on every cache miss.
     *
     * @param callable(): array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>} $builder
     * @return array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>}
     */
    public function rememberMostWatched(
        \DateTimeImmutable $now,
        string $contextFingerprint,
        callable $builder,
        ?int $ttl = null,
    ): array {
        $effectiveTtl = max(1, $ttl ?? max($this->ttl, self::MOST_WATCHED_TTL));
        $cached = $this->freshEntry('most-watched', $now, $contextFingerprint, $effectiveTtl);
        if ($cached !== null) {
            /** @var array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>} $cached */
            return $cached;
        }

        $lock = $this->openLock('most-watched');
        if ($lock === null) {
            return $this->rebuildMostWatched($now, $contextFingerprint, $builder);
        }

        try {
            if (!@flock($lock, LOCK_EX)) {
                return $this->rebuildMostWatched($now, $contextFingerprint, $builder);
            }

            $cached = $this->freshEntry('most-watched', $now, $contextFingerprint, $effectiveTtl);
            if ($cached !== null) {
                /** @var array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>} $cached */
                return $cached;
            }

            return $this->rebuildMostWatched($now, $contextFingerprint, $builder);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * @param array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>} $mostWatched
     */
    public function storeMostWatched(
        \DateTimeImmutable $now,
        string $contextFingerprint,
        array $mostWatched,
    ): void {
        $this->write('most-watched', [
            'schema_version' => self::CACHE_SCHEMA_VERSION,
            'range' => 'most-watched',
            'context_fingerprint' => $contextFingerprint,
            'generated_at' => $now->getTimestamp(),
            'local_date' => $now->format('Y-m-d'),
            'stats' => $mostWatched,
        ]);
    }

    /**
     * @param callable(): array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>} $builder
     * @return array{series: array<int, array<string, mixed>>, movies: array<int, array<string, mixed>>}
     */
    private function rebuildMostWatched(
        \DateTimeImmutable $now,
        string $contextFingerprint,
        callable $builder,
    ): array {
        $mostWatched = $builder();
        $this->storeMostWatched($now, $contextFingerprint, $mostWatched);

        return $mostWatched;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function freshStats(string $range, \DateTimeImmutable $now, string $contextFingerprint): ?array
    {
        return $this->freshEntry($range, $now, $contextFingerprint, $this->ttl);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function freshEntry(string $key, \DateTimeImmutable $now, string $contextFingerprint, int $ttl): ?array
    {
        $payload = $this->read($key);
        if ($payload === null
            || ($payload['schema_version'] ?? null) !== self::CACHE_SCHEMA_VERSION
            || ($payload['range'] ?? null) !== $key
            || !is_string($payload['context_fingerprint'] ?? null)
            || !hash_equals($contextFingerprint, $payload['context_fingerprint'])
            || !is_int($payload['generated_at'] ?? null)
            || !is_string($payload['local_date'] ?? null)
            || !is_array($payload['stats'] ?? null)) {
            return null;
        }

        $generatedAt = $payload['generated_at'];
        if ($generatedAt > $now->getTimestamp()
            || ($now->getTimestamp() - $generatedAt) >= $ttl
            || $payload['local_date'] !== $now->format('Y-m-d')) {
            return null;
        }

        /** @var array<string, mixed> $stats */
        $stats = $payload['stats'];

        return $stats;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $range): ?array
    {
        return (new AtomicJsonFile($this->cacheFile($range)))->read();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function write(string $range, array $payload): void
    {
        if (!$this->ensureDirectory()) {
            return;
        }

        try {
            (new AtomicJsonFile($this->cacheFile($range)))->write($payload);
        } catch (\Throwable) {
            // The calculation is still useful if the optional cache cannot be written.
        }
    }

    /** @return resource|null */
    private function openLock(string $range)
    {
        if (!$this->ensureDirectory()) {
            return null;
        }

        $lock = @fopen($this->cacheFile($range) . '.lock', 'c+');

        return is_resource($lock) ? $lock : null;
    }

    private function ensureDirectory(): bool
    {
        return is_dir($this->cacheDirectory)
            || @mkdir($this->cacheDirectory, 0775, true)
            || is_dir($this->cacheDirectory);
    }

    private function cacheFile(string $range): string
    {
        return $this->cacheDirectory . DIRECTORY_SEPARATOR . 'statistics-' . $range . '.json';
    }

    /**
     * Best-effort removal of cached Statistics and Recap payloads after a
     * manual History edit or deletion.
     */
    public static function invalidateAll(?string $cacheRoot = null): void
    {
        $root = rtrim($cacheRoot ?? CACHE_DIR, '/\\');
        foreach ([$root . DIRECTORY_SEPARATOR . 'statistics', $root . DIRECTORY_SEPARATOR . 'recap'] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'json') {
                    @unlink($file->getPathname());
                }
            }
        }
    }
}
