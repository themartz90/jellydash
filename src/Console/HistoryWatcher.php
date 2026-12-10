<?php

declare(strict_types=1);

namespace Mk\Framework\Console;

/**
 * Persistent single-server history watcher with adaptive cadence:
 * polls faster while playback is active (or waiting to close) and slows down
 * to the configured idle interval when nothing is playing.
 */
final class HistoryWatcher
{
    public const DEFAULT_IDLE_INTERVAL = 10;
    public const DEFAULT_ACTIVE_INTERVAL = 5;

    private bool $stopRequested = false;

    /**
     * @param \Closure(): bool           $pollOnce         Returns true when playback is active or sessions remain open.
     * @param \Closure(): bool           $shouldYield      Returns true when control should hand off (for example secondary servers enabled).
     * @param \Closure(int): void        $sleep            Sleeps for the requested number of seconds.
     * @param \Closure(\Throwable): void $logException
     * @param \Closure(): void           $resetConnections Resets database connections after a database error.
     */
    public function __construct(
        private \Closure $pollOnce,
        private \Closure $shouldYield,
        private \Closure $sleep,
        private \Closure $logException,
        private \Closure $resetConnections,
        private readonly int $idleInterval = self::DEFAULT_IDLE_INTERVAL,
        private readonly ?int $maxIterations = null,
    ) {
    }

    public static function activeInterval(int $idleInterval): int
    {
        return max(1, min(self::DEFAULT_ACTIVE_INTERVAL, $idleInterval));
    }

    public function requestStop(): void
    {
        $this->stopRequested = true;
    }

    public function stopped(): bool
    {
        return $this->stopRequested;
    }

    public function run(): void
    {
        $this->installSignalHandlers();
        $idle = max(1, $this->idleInterval);
        $active = self::activeInterval($idle);
        $iterations = 0;

        while (!$this->stopRequested) {
            if (($this->shouldYield)()) {
                return;
            }

            $isActive = false;
            try {
                $isActive = ($this->pollOnce)();
            } catch (\Throwable $error) {
                ($this->logException)($error);
                if ($error instanceof \Dibi\Exception || $error instanceof \PDOException) {
                    ($this->resetConnections)();
                }
            }

            $iterations++;
            if ($iterations % 60 === 0) {
                gc_collect_cycles();
            }
            if ($this->stopRequested || ($this->maxIterations !== null && $iterations >= $this->maxIterations)) {
                return;
            }

            $this->sleepInterruptibly($isActive ? $active : $idle);
        }
    }

    private function sleepInterruptibly(int $seconds): void
    {
        $remaining = max(1, $seconds);
        while ($remaining > 0 && !$this->stopRequested) {
            ($this->sleep)(1);
            $remaining--;
        }
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $stop = $this->requestStop(...);
        if (defined('SIGTERM')) {
            @pcntl_signal(SIGTERM, $stop);
        }
        if (defined('SIGINT')) {
            @pcntl_signal(SIGINT, $stop);
        }
    }
}
