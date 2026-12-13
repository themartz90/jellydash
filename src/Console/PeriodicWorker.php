<?php

declare(strict_types=1);

namespace Mk\Framework\Console;

/**
 * Persistent background worker loop with interruptible sleep, signal handling,
 * database-error connection resets, and optional active/idle cadence switching.
 */
final class PeriodicWorker
{
    private bool $stopRequested = false;

    /**
     * @param \Closure(): bool           $runOnce          Returns true for active cadence, false for idle cadence.
     * @param \Closure(int): void        $sleep            Sleeps for the requested number of seconds.
     * @param \Closure(\Throwable): void $logException
     * @param \Closure(): void           $resetConnections Resets database connections after a database error.
     */
    public function __construct(
        private \Closure $runOnce,
        private \Closure $sleep,
        private \Closure $logException,
        private \Closure $resetConnections,
        private readonly int $activeInterval,
        private readonly ?int $idleInterval = null,
        private readonly ?int $maxIterations = null,
    ) {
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
        $active = max(1, $this->activeInterval);
        $idle = max(1, $this->idleInterval ?? $active);
        $iterations = 0;

        while (!$this->stopRequested) {
            $isActive = false;
            try {
                $isActive = ($this->runOnce)();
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
