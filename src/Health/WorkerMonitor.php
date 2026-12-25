<?php

declare(strict_types=1);

namespace Mk\Framework\Health;

use Mk\Framework\Jellyfin\HistoryPollDeferredException;
use Mk\Framework\Jellyfin\HistoryWriteBusyException;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinSessionUnavailable;
use Mk\Framework\Log;
use Mk\Framework\Notifications\AvailabilityNotifier;
use Mk\Framework\Notifications\NotificationRouting;

final class WorkerMonitor
{
    private ?WorkerStatusRepository $repository;
    private readonly \Closure $repositoryFactory;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        ?WorkerStatusRepository $repository = null,
        ?\Closure $repositoryFactory = null,
        private readonly ?AvailabilityNotifier $availability = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->repository = $repository;
        $this->repositoryFactory = $repositoryFactory ?? static fn (): WorkerStatusRepository => new WorkerStatusRepository();
    }

    /** Only pollers with a known server can record interruptions or send availability alerts. */
    public function collect(JellyfinConnection $server, callable $worker): mixed
    {
        $source = HistoryCollectionLog::source($server);
        if (!$server->enabled || !$server->configured()) {
            return $this->run('history', $worker, $source);
        }
        $token = $this->safeStart('history', $source);
        try {
            $result = $worker();
        } catch (\Throwable $error) {
            $this->finishCollection($server, $token, $error);
            throw $error;
        }
        $this->finishCollection($server, $token, null);
        return $result;
    }

    private function finishCollection(JellyfinConnection $server, ?string $token, ?\Throwable $error): void
    {
        if ($token === null || $this->repository === null) {
            return;
        }
        try {
            $status = 'success';
            $code = null;
            if ($error instanceof HistoryWriteBusyException) {
                $status = 'deferred';
                $code = $error instanceof HistoryPollDeferredException ? $error->reason : 'history_busy';
            } elseif ($error !== null) {
                $status = 'failed';
                $code = $error instanceof JellyfinSessionUnavailable ? 'jellyfin_unavailable' : $this->errorCode($error);
            }
            $now = $this->clock !== null ? ($this->clock)() : time();
            $workers = $this->repository;
            $workers->withCurrentServer($server, $token, $now, function () use ($workers, $server, $token, $status, $code, $now): void {
                $routing = NotificationRouting::current();
                $pending = $workers->finishHistory($server, $token, $status, $code, $routing->availabilityDelay, $now);
                if ($pending !== null) {
                    ($this->availability ?? new AvailabilityNotifier())->dispatch($workers, $server, $routing, $pending, $now);
                }
            });
        } catch (\Throwable $statusError) {
            $this->safeLog($statusError);
        }
    }

    public function run(string $component, callable $worker, string $source = 'default'): mixed
    {
        $token = $this->safeStart($component, $source);
        try {
            $result = $worker();
        } catch (HistoryWriteBusyException $error) {
            if ($component === 'history' && $token !== null) {
                try {
                    $reason = $error instanceof HistoryPollDeferredException ? $error->reason : 'history_busy';
                    $this->repository?->deferHistory($token, $reason, $source);
                } catch (\Throwable $statusError) {
                    $this->safeLog($statusError);
                }
            } else {
                $this->safeFail($component, $token, $this->errorCode($error), $source);
            }
            throw $error;
        } catch (\Throwable $error) {
            $this->safeFail($component, $token, $this->errorCode($error), $source);
            throw $error;
        }
        $this->safeSucceed($component, $token, $source);

        return $result;
    }

    public function observe(string $component, callable $worker, string $errorCode = 'delivery_failed', string $source = 'default'): mixed
    {
        $token = $this->safeStart($component, $source);
        try {
            $result = $worker();
        } catch (\Throwable $error) {
            $this->safeFail($component, $token, $this->errorCode($error), $source);
            throw $error;
        }
        if ($result === false) {
            $this->safeFail($component, $token, $errorCode, $source);
        } else {
            $this->safeSucceed($component, $token, $source);
        }

        return $result;
    }

    private function safeStart(string $component, string $source): ?string
    {
        try {
            $repository = $this->repository ?? ($this->repositoryFactory)();
            $token = $repository->start($component, $source, $this->clock !== null ? ($this->clock)() : null);
            $this->repository = $repository;

            return $token;
        } catch (\Throwable $error) {
            $this->safeLog($error);
            return null;
        }
    }

    private function safeSucceed(string $component, ?string $token, string $source): void
    {
        if ($token === null) {
            return;
        }
        try {
            $this->repository?->succeed($component, $token, $source);
        } catch (\Throwable $error) {
            $this->safeLog($error);
        }
    }

    private function safeFail(string $component, ?string $token, string $errorCode, string $source): void
    {
        if ($token === null) {
            return;
        }
        try {
            $this->repository?->fail($component, $token, $errorCode, $source);
        } catch (\Throwable $error) {
            $this->safeLog($error);
        }
    }

    private function safeLog(\Throwable $error): void
    {
        try {
            Log::logException($error);
        } catch (\Throwable) {
        }
    }

    private function errorCode(\Throwable $error): string
    {
        $message = strtolower($error->getMessage());
        if (str_contains($message, 'timed out') || str_contains($message, 'timeout')) {
            return 'timeout';
        }
        if (preg_match('/(?:^|\D)(401|403)(?:\D|$)/', $message) === 1) {
            return 'authentication_failed';
        }
        if ($error instanceof \Dibi\Exception || $error instanceof \PDOException) {
            return 'database_failed';
        }

        return 'request_failed';
    }
}
