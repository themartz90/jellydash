<?php

declare(strict_types=1);

namespace Mk\Framework\Console;

/** Runs bounded per-server jobs without putting upstream waits in series. */
final class JellyfinWorkerGroup
{
    private const MAX_RUNNING = 4;
    private const WORKER_TIMEOUT_SECONDS = 25.0;
    private const TERMINATE_GRACE_SECONDS = 3.0;
    /** @var array<string,array{process:resource,deadline:float,killAt:?float}> */
    private array $running = [];
    private bool $stopRequested = false;

    public function __construct(private readonly float $graceSeconds = self::TERMINATE_GRACE_SECONDS)
    {
    }

    /** @param list<string> $serverIds */
    public function run(string $command, array $serverIds, float $timeoutSeconds = self::WORKER_TIMEOUT_SECONDS): bool
    {
        $succeeded = true;
        try {
            while ($serverIds !== [] || $this->running !== []) {
                while ($serverIds !== [] && count($this->running) < self::MAX_RUNNING) {
                    $id = array_shift($serverIds);
                    $succeeded = $this->start($command, $id, $timeoutSeconds) && $succeeded;
                }
                $succeeded = $this->reap($command) && $succeeded;
                if ($this->running !== []) {
                    usleep(20_000);
                }
            }
        } finally {
            $this->stop();
        }
        return $succeeded;
    }

    /**
     * Schedule each source independently until the installation returns to its single-server loop.
     * @param callable():list<string> $sources
     * @param (callable(string):bool)|null $isActive
     */
    public function watchHistory(callable $sources, int $interval, ?callable $isActive = null): void
    {
        $this->installSignalHandlers();
        $idleInterval = max(1, $interval);
        $activeInterval = max(1, min(5, $idleInterval));
        $due = [];
        $refreshAt = 0.0;
        try {
            do {
                $now = hrtime(true) / 1e9;
                if (!$this->stopRequested && $now >= $refreshAt) {
                    $active = array_fill_keys($sources(), $now);
                    $due = array_intersect_key($due, $active) + $active;
                    $refreshAt = $due === [] ? INF : $now + min(30, $idleInterval);
                }
                $completed = $this->reapWithFinished('history:poll');
                $afterReap = hrtime(true) / 1e9;
                foreach ($completed as $finishedId) {
                    if (isset($due[$finishedId])) {
                        $nextDelay = ($isActive !== null && $isActive($finishedId)) ? $activeInterval : $idleInterval;
                        $due[$finishedId] = $afterReap + $nextDelay;
                    }
                }
                if (!$this->stopRequested) {
                    asort($due, SORT_NUMERIC);
                    foreach ($due as $id => $at) {
                        if ($at > $now || count($this->running) >= self::MAX_RUNNING) {
                            break;
                        }
                        if (!isset($this->running[$id])) {
                            $this->start('history:poll', $id, self::WORKER_TIMEOUT_SECONDS);
                            $due[$id] = $now + $idleInterval;
                        }
                    }
                }
                if ((!$this->stopRequested && $due !== []) || $this->running !== []) {
                    usleep(200_000);
                }
            } while ((!$this->stopRequested && $due !== []) || $this->running !== []);
        } finally {
            $this->stop();
        }
    }

    public function stopped(): bool
    {
        return $this->stopRequested;
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $stop = function (): void {
            $this->stopRequested = true;
        };
        if (defined('SIGTERM')) {
            @pcntl_signal(SIGTERM, $stop);
        }
        if (defined('SIGINT')) {
            @pcntl_signal(SIGINT, $stop);
        }
    }

    private function start(string $command, string $id, float $timeoutSeconds): bool
    {
        $process = proc_open([PHP_BINARY, ROOT_DIR . '/bin/console.php', $command, '--server=' . $id],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, ROOT_DIR);
        if ($process === false) {
            fwrite(STDERR, "Could not start {$command} for {$id}.\n");
            return false;
        }
        $this->running[$id] = [
            'process' => $process,
            'deadline' => hrtime(true) / 1e9 + max(0.1, $timeoutSeconds),
            'killAt' => null,
        ];
        return true;
    }

    private function reap(string $command): bool
    {
        return $this->reapProcesses($command)['succeeded'];
    }

    /** @return list<string> */
    private function reapWithFinished(string $command): array
    {
        return $this->reapProcesses($command)['finished'];
    }

    /** @return array{succeeded: bool, finished: list<string>} */
    private function reapProcesses(string $command): array
    {
        $succeeded = true;
        $finished = [];
        $now = hrtime(true) / 1e9;
        foreach ($this->running as $id => $worker) {
            $status = proc_get_status($worker['process']);
            if ($status['running']) {
                if ($now < $worker['deadline']) {
                    continue;
                }
                if ($worker['killAt'] === null) {
                    fwrite(STDERR, "{$command} timed out for {$id}.\n");
                    proc_terminate($worker['process'], 15);
                    $this->running[$id]['killAt'] = $now + max(0.0, $this->graceSeconds);
                    continue;
                }
                if ($now < $worker['killAt']) {
                    continue;
                }
                proc_terminate($worker['process'], 9);
                $succeeded = false;
            } elseif ($worker['killAt'] !== null) {
                $succeeded = false;
            }
            $exitCode = proc_close($worker['process']);
            $succeeded = $succeeded && ($status['exitcode'] === 0 || $exitCode === 0);
            $finished[] = $id;
            unset($this->running[$id]);
        }
        return ['succeeded' => $succeeded, 'finished' => $finished];
    }

    private function stop(): void
    {
        foreach ($this->running as $worker) {
            proc_terminate($worker['process'], 9);
            proc_close($worker['process']);
        }
        $this->running = [];
    }
}
