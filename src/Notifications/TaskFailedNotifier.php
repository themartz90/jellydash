<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\AppSettings;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinLinks;
use Mk\Framework\Jellyfin\ServerActivityClient;
use Mk\Framework\Jellyfin\ServerActivityService;

final class TaskFailedNotifier
{
    private const MAX_SEEN = 100;

    /** @var (\Closure(): list<array<string, mixed>>)|null */
    private readonly ?\Closure $taskLoader;

    /** @param (callable(): list<array<string, mixed>>)|null $taskLoader */
    public function __construct(
        private readonly JellyfinConnection $server,
        private readonly ?NotificationDispatcher $dispatcher = null,
        ?callable $taskLoader = null,
    ) {
        $this->taskLoader = $taskLoader !== null ? $taskLoader(...) : null;
    }

    public function dispatch(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now');
        if (!NotificationPreferences::envMasterEnabled()) {
            return 0;
        }
        $rules = NotificationRouting::current();
        $dispatcher = ($this->dispatcher ?? new NotificationDispatcher())->forEvent('task_failed', $rules);
        if (!$dispatcher->hasAnyChannel()) {
            return 0;
        }

        $recent = $this->loadRecentTasks();
        $failed = [];
        foreach ($recent as $task) {
            $status = (string) ($task['status'] ?? '');
            if ($status !== 'Failed' && $status !== 'Aborted') {
                continue;
            }
            $id = trim((string) ($task['id'] ?? ''));
            $endedAt = (int) ($task['ended_at'] ?? 0);
            if ($id === '' || $endedAt <= 0) {
                continue;
            }
            $failed[$id . ':' . $endedAt] = $task;
        }

        $stateKey = self::stateKey($this->server->id);
        $state = $this->readState($stateKey);

        // Baseline-safe: seed existing failed runs without sending historical noise.
        if (!$state['seeded']) {
            $this->writeState($stateKey, array_keys($failed));
            return 0;
        }
        if ($failed === []) {
            return 0;
        }

        $seenMap = array_fill_keys($state['seen'], true);
        $fresh = [];
        foreach ($failed as $key => $task) {
            if (!isset($seenMap[$key])) {
                $fresh[$key] = $task;
            }
        }
        if ($fresh === []) {
            return 0;
        }

        $merged = array_values(array_unique(array_merge(array_keys($fresh), $state['seen'])));
        $this->writeState($stateKey, array_slice($merged, 0, self::MAX_SEEN));

        if (NotificationPreferences::isQuietNow($now)) {
            return 0;
        }

        $translator = LocalePreference::translator();
        $serverName = $this->server->displayName($translator->text('playback.multi_primary'));
        $count = count($fresh);
        $values = array_values($fresh);
        if ($count === 1) {
            $taskName = trim((string) ($values[0]['name'] ?? 'Task'));
            $title = $translator->text('settings.notify_task_failed_single', ['server' => $serverName, 'task' => $taskName]);
            $body = $translator->text('settings.notify_task_failed_body_single', [
                'task' => $taskName,
                'status' => (string) ($values[0]['status'] ?? 'Failed'),
            ]);
        } else {
            $names = [];
            foreach (array_slice($values, 0, 3) as $task) {
                $name = trim((string) ($task['name'] ?? ''));
                if ($name !== '') {
                    $names[] = $name;
                }
            }
            $title = $translator->text('settings.notify_task_failed_batch', ['server' => $serverName, 'count' => $count]);
            $body = implode(', ', $names);
        }

        return $dispatcher->send([
            'title' => $title,
            'body' => $body,
            'tag' => 'jellydash-task-failed-' . $this->server->id,
            'url' => JellyfinLinks::scopedPath('/server-activity', $this->server->id, includePrimary: true),
        ]) > 0 ? 1 : 0;
    }

    public static function stateKey(string $serverId): string
    {
        return 'notify_tf_' . substr(hash('sha256', $serverId), 0, 16);
    }

    /** @return list<array<string, mixed>> */
    private function loadRecentTasks(): array
    {
        if ($this->taskLoader !== null) {
            return ($this->taskLoader)();
        }
        $overview = (new ServerActivityService(new ServerActivityClient(connection: $this->server)))->overview();
        $tasks = is_array($overview['tasks']['data'] ?? null) ? $overview['tasks']['data'] : [];

        return is_array($tasks['recent'] ?? null) ? array_values($tasks['recent']) : [];
    }

    /** @return array{seeded: bool, seen: list<string>} */
    private function readState(string $key): array
    {
        $raw = AppSettings::get($key);
        if ($raw === null || $raw === '') {
            return ['seeded' => false, 'seen' => []];
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && !empty($decoded['seeded']) && is_array($decoded['seen'] ?? null)) {
                $seen = [];
                foreach ($decoded['seen'] as $entry) {
                    if (is_string($entry) && $entry !== '') {
                        $seen[] = $entry;
                    }
                }
                return ['seeded' => true, 'seen' => $seen];
            }
        } catch (\Throwable) {
        }

        return ['seeded' => false, 'seen' => []];
    }

    /** @param list<string> $seen */
    private function writeState(string $key, array $seen): void
    {
        AppSettings::set($key, json_encode([
            'seeded' => true,
            'seen' => array_slice($seen, 0, self::MAX_SEEN),
        ], JSON_THROW_ON_ERROR));
    }
}
