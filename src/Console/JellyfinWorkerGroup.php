<?php

declare(strict_types=1);

namespace Mk\Framework\Console;

/** Runs bounded per-server jobs without putting upstream waits in series. */
final class JellyfinWorkerGroup
{
    private const MAX_RUNNING = 4;
    private const WORKER_TIMEOUT_SECONDS = 25.0;
    /** @var array<string,array{process:resource,deadline:float}> */
    private array $running = [];

    /** @param list<string> $serverIds */
    public function run(string $command, array $serverIds): bool
    {
        $succeeded = true;
        try {
            while ($serverIds !== [] || $this->running !== []) {
                while ($serverIds !== [] && count($this->running) < self::MAX_RUNNING) {
                    $id = array_shift($serverIds);
                    $succeeded = $this->start($command, $id) && $succeeded;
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
     */
    public function watchHistory(callable $sources, int $interval): void
    {
        $due = [];
        $refreshAt = 0.0;
        try {
            do {
                $now = hrtime(true) / 1e9;
                if ($now >= $refreshAt) {
                    $active = array_fill_keys($sources(), $now);
                    $due = array_intersect_key($due, $active) + $active;
                    $refreshAt = $due === [] ? INF : $now + min(30, $interval);
                }
                $this->reap('history:poll');
                asort($due, SORT_NUMERIC);
                foreach ($due as $id => $at) {
                    if ($at > $now || count($this->running) >= self::MAX_RUNNING) {
                        break;
                    }
                    if (!isset($this->running[$id])) {
                        $this->start('history:poll', $id);
                        $due[$id] = $now + $interval;
                    }
                }
                if ($due !== [] || $this->running !== []) {
                    usleep(200_000);
                }
            } while ($due !== [] || $this->running !== []);
        } finally {
            $this->stop();
        }
    }

    private function start(string $command, string $id): bool
    {
        $process = proc_open([PHP_BINARY, ROOT_DIR . '/bin/console.php', $command, '--server=' . $id],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, ROOT_DIR);
        if ($process === false) {
            fwrite(STDERR, "Could not start {$command} for {$id}.\n");
            return false;
        }
        $this->running[$id] = ['process' => $process, 'deadline' => hrtime(true) / 1e9 + self::WORKER_TIMEOUT_SECONDS];
        return true;
    }

    private function reap(string $command): bool
    {
        $succeeded = true;
        foreach ($this->running as $id => $worker) {
            $status = proc_get_status($worker['process']);
            if ($status['running'] && hrtime(true) / 1e9 < $worker['deadline']) {
                continue;
            }
            if ($status['running']) {
                fwrite(STDERR, "{$command} timed out for {$id}.\n");
                proc_terminate($worker['process'], 9);
                $succeeded = false;
            }
            $exitCode = proc_close($worker['process']);
            $succeeded = $succeeded && ($status['exitcode'] === 0 || $exitCode === 0);
            unset($this->running[$id]);
        }
        return $succeeded;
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
