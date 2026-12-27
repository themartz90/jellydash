<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Log;

final class ScheduledAlertRunner
{
    public function __construct(
        private readonly ?NotificationDispatcher $dispatcher = null,
    ) {
    }

    /**
     * Evaluate all four opt-in scheduled alert triggers for one server.
     * Disabled events perform zero Jellyfin HTTP calls. Each trigger is
     * isolated so one failure never stops the others or the poller.
     *
     * @return array<string, int>
     */
    public function runForServer(
        JellyfinConnection $server,
        ?\DateTimeImmutable $now = null,
        ?JellyfinClient $client = null,
    ): array {
        $counts = [
            'recently_added' => 0,
            'high_load' => 0,
            'task_failed' => 0,
            'digest' => 0,
        ];
        if (!$server->enabled || !$server->configured() || !NotificationPreferences::envMasterEnabled()) {
            return $counts;
        }

        $rules = NotificationRouting::current();
        $now ??= new \DateTimeImmutable('now');

        if ($rules->hasAnyRoute('recently_added')) {
            try {
                $counts['recently_added'] = (new RecentlyAddedNotifier($server, $this->dispatcher, $client))->dispatch($now);
            } catch (\Throwable $error) {
                Log::logException($error);
            }
        }

        if ($rules->hasAnyRoute('high_load')) {
            try {
                $counts['high_load'] = (new HighLoadNotifier($server, $this->dispatcher, $client))->dispatch($now);
            } catch (\Throwable $error) {
                Log::logException($error);
            }
        }

        if ($rules->hasAnyRoute('task_failed')) {
            try {
                $counts['task_failed'] = (new TaskFailedNotifier($server, $this->dispatcher))->dispatch($now);
            } catch (\Throwable $error) {
                Log::logException($error);
            }
        }

        if ($rules->hasAnyRoute('digest')) {
            try {
                $counts['digest'] = (new DigestNotifier($server, $this->dispatcher))->dispatch($now);
            } catch (\Throwable $error) {
                Log::logException($error);
            }
        }

        return $counts;
    }
}
