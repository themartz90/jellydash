<?php

declare(strict_types=1);

namespace Mk\Framework\Health;

use Mk\Framework\AppSettings;
use Mk\Framework\Container;
use Mk\Framework\Jellyfin\JellyfinReadContext;
use Mk\Framework\Jellyfin\JellyfinRuntime;

/** Check the selected server after reading the shared statistics or recap cache. */
final readonly class HistoryCoverage
{
    public const NOTICE_MINUTES = [0, 1, 2, 5, 10, 15, 30, 60];

    /** @param list<string> $completed Opaque IDs for dismissible interruptions in this report. */
    public function __construct(
        public bool $interrupted = false,
        public bool $ongoing = false,
        public array $completed = [],
        private string $scope = '',
    ) {
    }

    /** @param array<string, mixed>|null $account */
    public function dismissalScope(?array $account): string
    {
        return hash('sha256', json_encode([$this->scope, $account['id'] ?? null, $account['username'] ?? null], JSON_THROW_ON_ERROR));
    }

    public static function noticeMinutes(): int
    {
        return self::parseMinutes(AppSettings::get('collection_notice_minutes')) ?? 5;
    }

    public static function parseMinutes(mixed $value): ?int
    {
        return is_string($value) && in_array($value, array_map('strval', self::NOTICE_MINUTES), true)
            ? (int) $value : null;
    }

    public static function interrupted(
        ?JellyfinReadContext $source,
        ?\DateTimeImmutable $start,
        \DateTimeImmutable $until,
        ?int $now = null,
    ): bool {
        return self::report($source, $start, $until, $now)->interrupted;
    }

    public static function report(
        ?JellyfinReadContext $source,
        ?\DateTimeImmutable $start,
        \DateTimeImmutable $until,
        ?int $now = null,
    ): self {
        try {
            $database = $source->database ?? Container::db();
            $server = $source->connection ?? JellyfinRuntime::connection($database);
            $log = (new WorkerStatusRepository($database))->collectionLog($server);
            return $log->coverage(
                $start?->getTimestamp() ?? 0,
                $until->getTimestamp(),
                $now ?? time(),
                HistoryCollectionLog::interval(),
                $server->enabled && $server->configured(),
                self::noticeMinutes(),
            );
        } catch (\Throwable) {
            // Diagnostics may be unavailable even when a cached report is readable.
            return new self();
        }
    }
}
