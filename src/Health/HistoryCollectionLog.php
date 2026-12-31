<?php

declare(strict_types=1);

namespace Mk\Framework\Health;

use Mk\Framework\Config;
use Mk\Framework\Console\HistoryWatcher;
use Mk\Framework\Jellyfin\JellyfinConnection;

/**
 * One bounded log per History worker. A successful poll with no sessions is
 * evidence of collection. Silence between polls says nothing about Jellyfin.
 *
 * @phpstan-type Interruption array{start:int, end:?int, cause:string}
 */
final class HistoryCollectionLog
{
    private const LIMIT = 96;
    private const RETENTION = 400 * 86400;
    private const CAUSES = ['unavailable', 'authentication', 'busy', 'failed', 'worker'];

    /** @var list<Interruption> */
    private array $entries = [];
    private ?int $last = null;
    private ?int $confirmed = null;

    private function __construct(private readonly string $scope)
    {
    }

    public static function source(JellyfinConnection $server): string
    {
        return $server->id === JellyfinConnection::PRIMARY_ID ? 'default' : $server->id;
    }

    public static function interval(): int
    {
        return Config::interval('POLL_INTERVAL', HistoryWatcher::DEFAULT_IDLE_INTERVAL);
    }

    public static function restore(JellyfinConnection $server, ?string $raw): self
    {
        $scope = hash('sha256', $server->id . "\0" . $server->storageScope);
        $log = new self($scope);
        $data = $raw !== null ? json_decode($raw, true, 6) : null;
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['scope'] ?? null) !== $scope
            || !is_int($data['last'] ?? null) || $data['last'] < 1
            || !is_array($data['entries'] ?? null) || !array_is_list($data['entries']) || count($data['entries']) > self::LIMIT) {
            return $log;
        }
        $previous = 0;
        foreach ($data['entries'] as $entry) {
            if (!is_array($entry) || !in_array($entry['cause'] ?? null, self::CAUSES, true)
                || !is_int($entry['start'] ?? null) || $entry['start'] < $previous || $entry['start'] > $data['last']
                || !array_key_exists('end', $entry)
                || ($entry['end'] !== null && (!is_int($entry['end']) || $entry['end'] < $entry['start'] || $entry['end'] > $data['last']))) {
                return new self($scope);
            }
            $log->entries[] = ['start' => $entry['start'], 'end' => $entry['end'], 'cause' => $entry['cause']];
            $previous = $entry['end'] ?? PHP_INT_MAX;
        }
        $log->last = $data['last'];
        if (is_int($data['confirmed'] ?? null) && $data['confirmed'] > 0 && $data['confirmed'] <= $log->last && $log->open() !== null) {
            $log->confirmed = $data['confirmed'];
        }
        return $log;
    }

    public function encode(): string
    {
        return json_encode(['version' => 1, 'scope' => $this->scope, 'last' => $this->last,
            'confirmed' => $this->confirmed, 'entries' => $this->entries], JSON_THROW_ON_ERROR);
    }

    public function initialized(): bool
    {
        return $this->last !== null;
    }

    /** Returns an alert event only on a confirmed change of availability. */
    public function record(int $now, ?string $cause, int $interval, int $delay): ?string
    {
        if ($now < ($this->last ?? 0)) {
            return null;
        }
        $this->markSilence($now, $interval);
        $this->last = $now;
        $open = $this->open();
        $event = null;
        if ($cause === null) {
            $this->close($now);
            if ($this->confirmed !== null && $this->confirmed >= $now - self::RETENTION) {
                $event = 'recovered';
            }
            $this->confirmed = null;
        } elseif ($open === null || $open['cause'] !== $cause) {
            $this->close($now);
            $this->entries[] = ['start' => $now, 'end' => null, 'cause' => $cause];
        } elseif ($cause === 'unavailable' && $this->confirmed === null && $now - $open['start'] >= $delay) {
            $this->confirmed = $now;
            $event = 'unavailable';
        }
        $this->trim($now);
        return $event;
    }

    /** @return list<Interruption> Newest first, including any ongoing interruption. */
    public function entries(int $now, int $interval, bool $monitoring = true): array
    {
        $view = clone $this;
        if ($monitoring) {
            $view->markSilence($now, $interval);
        } elseif ($view->last !== null) {
            $view->close($view->last);
        }
        $view->trim($now);
        return array_reverse($view->entries);
    }

    public function overlaps(int $from, int $until, int $now, int $interval, bool $monitoring = true): bool
    {
        return $this->coverage($from, $until, $now, $interval, $monitoring, 0)->interrupted;
    }

    /** A change of cause can split an uninterrupted gap into several journal entries. */
    public function coverage(
        int $from,
        int $until,
        int $now,
        int $interval,
        bool $monitoring,
        int $minimumMinutes,
    ): HistoryCoverage {
        $gaps = [];
        foreach (array_reverse($this->entries($now, $interval, $monitoring)) as $entry) {
            $last = array_key_last($gaps);
            if ($last !== null && $gaps[$last]['end'] === $entry['start']) {
                $gaps[$last]['end'] = $entry['end'];
            } else {
                $gaps[] = $entry;
            }
        }

        $interrupted = false;
        $ongoing = false;
        $completed = [];
        foreach ($gaps as $gap) {
            $start = $gap['start'];
            $end = $gap['end'];
            // Test overlap with the report, but measure the whole gap even across midnight.
            if ($start >= $until || ($end ?? ($now + 1)) <= $from) {
                continue;
            }
            $interrupted = true;
            if (($end ?? $now) - $start < $minimumMinutes * 60) {
                continue;
            }
            if ($end === null) {
                $ongoing = true;
            } else {
                $completed[] = substr(hash('sha256', $this->scope . ':' . $start . ':' . $end), 0, 24);
            }
        }
        return new HistoryCoverage($interrupted, $ongoing, $completed, $this->scope);
    }

    private function markSilence(int $now, int $interval): void
    {
        if ($this->last === null || $now - $this->last <= max(90, 3 * $interval)) {
            return;
        }
        $start = $this->last + max(1, $interval);
        $this->close($start);
        $this->entries[] = ['start' => $start, 'end' => null, 'cause' => 'worker'];
    }

    /** @return Interruption|null */
    private function open(): ?array
    {
        $entry = $this->entries[array_key_last($this->entries)] ?? null;
        return $entry !== null && $entry['end'] === null ? $entry : null;
    }

    private function close(int $now): void
    {
        $index = array_key_last($this->entries);
        if ($index !== null && $this->entries[$index]['end'] === null) {
            $this->entries[$index]['end'] = $now;
        }
    }

    private function trim(int $now): void
    {
        $this->entries = array_values(array_filter(array_slice($this->entries, -self::LIMIT),
            static fn (array $entry): bool => ($entry['end'] ?? $now) >= $now - self::RETENTION));
    }
}
