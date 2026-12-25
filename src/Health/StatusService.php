<?php

declare(strict_types=1);

namespace Mk\Framework\Health;

use Mk\Framework\Config;
use Mk\Framework\Downloads\Feature;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\HistoryPollDeferredException;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\Jellyseerr\SeerrConfigService;
use Mk\Framework\Notifications\NotificationChannelConfigService;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Notifications\NotificationRouting;
use Mk\Framework\Push\PushSubscriptionRepository;
use Mk\Framework\Push\WebPushSender;
use Mk\Framework\View;

/** Reads recorded worker outcomes without contacting any configured service. */
final class StatusService
{
    /**
     * @param \Closure(): array<string, array<string, mixed>>|null $readWorkers
     * @param \Closure(bool, bool, int): array{pending_retries: int, in_flight: int, stalled: int}|null $readQueue
     * @param \Closure(): int|null $countSubscriptions
     */
    public function __construct(
        private ?\Closure $readWorkers = null,
        private ?\Closure $readQueue = null,
        private ?\Closure $countSubscriptions = null,
        private ?\Closure $readDownloads = null,
        private ?Translator $translator = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function snapshot(?int $now = null): array
    {
        $now ??= time();
        $rows = ($this->readWorkers ?? static fn (): array => (new WorkerStatusRepository())->all())();
        $workersEnabled = Config::bool('POLLER_ENABLED', true);
        $historyInterval = Config::interval('POLL_INTERVAL', \Mk\Framework\Console\HistoryWatcher::DEFAULT_IDLE_INTERVAL);
        $requestInterval = Config::interval('SEERR_POLL_INTERVAL', 120);
        $connection = JellyfinRuntime::connection();
        $jellyfin = $this->configuration($connection->endpoint, $connection->apiKey());
        $seerrRuntime = SeerrConfigService::runtimeConfig();
        $jellyseerr = $seerrRuntime['configured']
            ? 'configured'
            : ($seerrRuntime['incomplete'] ? 'incomplete' : 'disabled');
        $components = [
            $this->worker('history', $this->text('worker_label_history', 'Jellyfin collection'), $rows, $jellyfin, $historyInterval, $workersEnabled, $now),
            $this->worker('jellyseerr', $this->text('worker_label_jellyseerr', 'Jellyseerr sync'), $rows, $jellyseerr, $requestInterval, $workersEnabled, $now),
            $this->worker('libraries', $this->text('worker_label_libraries', 'Library refresh'), $rows, $jellyfin, Config::interval('LIBRARIES_CACHE_TTL', 300), $workersEnabled, $now),
        ];
        if ($historyInterval >= 120 && $jellyfin === 'configured' && $components[0]['state'] !== 'disabled') {
            if ($components[0]['state'] === 'healthy') {
                $components[0]['state'] = 'delayed';
            }
            $components[0]['message'] .= ' ' . $this->text('worker_poll_interval', 'POLL_INTERVAL is 120 seconds or more, so measured watch time may miss playback between checks. Set it below 120 seconds.');
        }

        try {
            if (!Feature::enabled()) {
                if ((new \Mk\Framework\Integrations\ConnectionRepository())->all() !== []) {
                    $components[] = ['id' => 'downloads', 'label' => $this->text('worker_label_downloads', 'Downloads collection'), 'state' => 'disabled',
                        'message' => $this->text('worker_downloads_off', 'Downloads is turned off in Settings.'),
                        'last_attempt_at' => null, 'last_success_at' => null,
                        'interval_seconds' => \Mk\Framework\Downloads\Collector::INTERVAL];
                }
            } else {
                $downloads = ($this->readDownloads ?? static fn (): array => (new \Mk\Framework\Downloads\OverviewService(
                    new \Mk\Framework\Integrations\ConnectionRepository(),
                    new \Mk\Framework\Downloads\DownloadRepository(),
                ))->snapshot($now, true))();
                if ($downloads['configured'] ?? false) {
                    $enabledClients = array_values(array_filter($downloads['connections'], static fn (array $client): bool => $client['enabled']));
                    $component = $this->worker('downloads', $this->text('worker_label_downloads', 'Downloads collection'), $rows,
                        $enabledClients === [] ? 'disabled' : 'configured',
                        \Mk\Framework\Downloads\Collector::INTERVAL, $workersEnabled, $now);
                    $healthy = count(array_filter($enabledClients, static fn (array $client): bool => $client['status'] === 'connected'));
                    if ($enabledClients === []) {
                        $component['message'] = $this->text('worker_downloads_disabled', 'All download clients are disabled.');
                    } elseif ($healthy > 0 && $healthy < count($enabledClients)) {
                        $component['state'] = 'delayed';
                        $component['message'] = $this->text('worker_downloads_some_outdated', 'Some download clients have no current status. Open Downloads for details.');
                    } elseif ($healthy === count($enabledClients)) {
                        $component['state'] = $downloads['partial'] ? 'delayed' : 'healthy';
                        $component['message'] = $downloads['partial'] ? $this->text('worker_downloads_incomplete', 'Some current downloads may be missing. Open Downloads for details.') : $this->text('worker_downloads_healthy', 'All enabled download clients have current status.');
                    } elseif (array_intersect(array_column($enabledClients, 'status'), ['offline', 'stale']) !== []) {
                        $component['state'] = 'failed';
                        $component['message'] = $this->text('worker_downloads_outdated', 'Download clients have no current status. Open Downloads for details.');
                    } else {
                        $component['state'] = $workersEnabled ? 'unknown' : 'disabled';
                        $component['message'] = $this->text('worker_downloads_waiting', 'Waiting for the first download update. Check the collector schedule if this continues.');
                    }
                    $components[] = $component;
                }
            }
        } catch (\Throwable) {
            $components[] = ['id' => 'downloads', 'label' => $this->text('worker_label_downloads', 'Downloads collection'), 'state' => 'failed',
                'message' => $this->text('worker_downloads_read_failed', 'Download status could not be read from the database.'),
                'last_attempt_at' => null, 'last_success_at' => null, 'interval_seconds' => \Mk\Framework\Downloads\Collector::INTERVAL];
        }

        $routing = NotificationRouting::current();
        $available = [];
        $incomplete = [];
        foreach (['discord', 'ntfy', 'gotify', 'webpush', 'telegram', 'pushover'] as $channel) {
            $label = NotificationRouting::CHANNELS[$channel];
            if ($channel === 'webpush') {
                $configured = (new WebPushSender())->isConfigured();
                $partial = (Config::get('VAPID_PUBLIC_KEY') !== null) !== (Config::get('VAPID_PRIVATE_KEY') !== null);
            } else {
                $runtime = NotificationChannelConfigService::runtimeChannel($channel);
                $configured = $runtime['configured'];
                $partial = $runtime['incomplete'];
            }
            if ($configured) {
                $available[$channel] = $label;
            }
            if ($partial) {
                $incomplete[$channel] = $label;
            }
        }
        $appUrlRuntime = NotificationChannelConfigService::runtimeAppUrl();
        $notificationsEnabled = NotificationPreferences::envMasterEnabled();
        $hasDevices = null;
        foreach ([
            ['playback_notifications', $this->text('worker_label_playback_notifications', 'Playback notifications'), 'playback_delivery', $historyInterval, $jellyfin === 'configured' && NotificationPreferences::playbackToggle()],
            ['request_notifications', $this->text('worker_label_request_notifications', 'Request notifications'), 'request_delivery', $requestInterval, $jellyseerr === 'configured' && NotificationPreferences::seerrToggle()],
        ] as [$id, $label, $deliveryId, $interval, $sourceEnabled]) {
            $event = $id === 'playback_notifications' ? 'playback' : 'seerr';
            $selected = array_flip($routing->routes[$event]);
            $active = array_intersect_key($available, $selected);
            $incompleteNotifications = array_intersect_key($incomplete, $selected);
            if ($selected !== [] && $appUrlRuntime['url'] !== '' && !$appUrlRuntime['valid']) {
                $incompleteNotifications[] = 'APP_URL';
            }
            $enabled = $notificationsEnabled && $sourceEnabled && $active !== [];
            $webPushOnly = array_keys($active) === ['webpush'];
            if ($enabled && $webPushOnly && $hasDevices === null) {
                $hasDevices = ($this->countSubscriptions ?? static fn (): int => (new PushSubscriptionRepository())->count())() > 0;
            }
            $component = $this->worker($id, $label, $rows, $enabled ? 'configured' : 'disabled', $interval, $workersEnabled, $now);
            if (!$enabled) {
                $component['message'] = match (true) {
                    !$notificationsEnabled || !$sourceEnabled => $this->text('worker_source_disabled', 'Notifications are disabled for this source.'),
                    $selected === [] => $this->text('worker_no_destination', 'No destination is selected for this alert.'),
                    default => $this->text('worker_no_channel', 'None of the selected destinations are configured.'),
                };
            } elseif ($webPushOnly && !$hasDevices) {
                $component['state'] = 'unknown';
                $component['message'] = $this->text('worker_no_devices', 'Web Push is configured, but no devices are subscribed.');
            } else {
                $queue = ($this->readQueue ?? static fn (bool $plays, bool $requests, int $epoch): array => (new NotificationQueueStatus())->snapshot($plays, $requests, $epoch))(
                    $id === 'playback_notifications',
                    $id === 'request_notifications',
                    $now,
                );
                $delivery = $rows[$deliveryId] ?? [];
                if (($delivery['status'] ?? null) === 'failed') {
                    $component['state'] = 'failed';
                    $component['message'] = $this->text('worker_delivery_failed', 'The last delivery attempt failed. Check the configured channels.');
                } elseif ($queue['stalled'] > 0) {
                    $component['state'] = 'delayed';
                    $component['message'] = $this->text('worker_delivery_stalled', 'A delivery attempt stopped before finishing. The next worker run can recover it.');
                } elseif ($component['state'] === 'checking' && $queue['pending_retries'] > 0) {
                    $count = $queue['pending_retries'];
                    $component['message'] = $this->text('worker_delivery_retry_count',
                        'A delivery attempt is running. ' . $count . ($count === 1 ? ' retry is' : ' retries are') . ' queued.', ['count' => $count]);
                } elseif ($queue['pending_retries'] > 0 && !in_array($component['state'], ['failed', 'delayed'], true)) {
                    $component['state'] = 'delayed';
                    $component['message'] = $this->text('worker_delivery_waiting', 'Delivery retries are waiting for the next attempt.');
                } elseif ($component['state'] === 'healthy') {
                    $component['message'] = $this->text('worker_delivery_healthy', 'The notification worker is running. No delivery retries are waiting.');
                }
                $component['pending_retries'] = max(0, $queue['pending_retries']);
                $component['in_flight'] = max(0, $queue['in_flight']);
                $component['stalled'] = max(0, $queue['stalled']);
                $component['last_delivery_at'] = $this->epoch($delivery['last_finished_at'] ?? null);
            }
            if ($notificationsEnabled && $sourceEnabled && $routing->invalid) {
                $component['state'] = 'failed';
                $component['message'] = $this->translator?->text('settings.notify_routes_unreadable')
                    ?? 'Jellydash couldn’t read the saved destinations. Alerts are paused. Check your choices before saving.';
            } elseif ($notificationsEnabled && $sourceEnabled && $incompleteNotifications !== []) {
                $component['state'] = 'failed';
                $channels = implode(', ', $incompleteNotifications);
                $component['message'] = $this->text('worker_incomplete_channels',
                    'Incomplete or invalid notification settings: ' . $channels . '. Complete these settings or clear them if unused.', ['channels' => $channels]);
            }
            $components[] = $component;
        }

        $states = array_column($components, 'state');
        $state = array_intersect($states, ['failed', 'delayed']) !== [] ? 'attention'
            : (array_intersect($states, ['unknown', 'checking']) !== [] || !in_array('healthy', $states, true) ? 'unknown' : 'healthy');

        // Build the export from known fields only. Never serialize repository
        // rows, environment values, exceptions, or integration responses.
        $diagnostics = [
            'jellydash_version' => View::version(),
            'php_version' => PHP_VERSION,
            'database' => in_array(strtolower((string) Config::get('DB_DRIVER', 'mysqli')), ['sqlite', 'sqlite3'], true) ? 'SQLite' : 'MariaDB',
            'timezone' => Config::timezone(),
            'generated_at' => $now,
            'source' => 'default',
            'state' => $state,
            'components' => array_map(static fn (array $component): array => array_intersect_key($component, array_flip([
                'id', 'state', 'last_attempt_at', 'last_success_at', 'interval_seconds',
                'pending_retries', 'in_flight', 'stalled', 'last_delivery_at',
            ])), $components),
        ];

        return ['generated_at' => $now, 'state' => $state, 'components' => $components, 'diagnostics' => $diagnostics];
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function worker(string $id, string $label, array $rows, string $configured, int $interval, bool $enabled, int $now): array
    {
        $row = $rows[$id] ?? [];
        $started = $this->epoch($row['last_started_at'] ?? null);
        $finished = $this->epoch($row['last_finished_at'] ?? null);
        $success = $this->epoch($row['last_success_at'] ?? null);
        $state = 'unknown';
        $message = $this->text('worker_missing_check', 'No background check has been recorded yet. Check the worker schedule if this continues.');
        $delayAfter = max(90, $interval * 3);

        if ($configured !== 'configured') {
            $state = $configured === 'incomplete' ? 'failed' : 'disabled';
            $message = $configured === 'incomplete'
                ? $this->text('worker_missing_config', 'The service URL or API token is missing. Check the configuration.') : $this->text('worker_unconfigured', 'This service is not configured.');
        } elseif (!$enabled && $row === []) {
            $state = 'disabled';
            $message = $this->text('worker_disabled', 'Built-in workers are disabled. An external schedule can still run this check.');
        } elseif ($started !== null && $finished !== null && $finished < $started) {
            $message = $this->text('worker_time_inconsistent', 'Recorded times are inconsistent. Check the worker and server clocks.');
        } elseif (max($started ?? 0, $finished ?? 0, $success ?? 0) > $now + 60) {
            $message = $this->text('worker_time_future', 'The recorded time is ahead of this server. Check the worker and server clocks.');
        } elseif (($row['status'] ?? null) === 'running' && $started !== null) {
            $state = $now - $started > $delayAfter ? 'delayed' : 'checking';
            $message = $state === 'delayed' ? $this->text('worker_check_delayed', 'The last check has not finished. Check the background worker.') : $this->text('worker_check_running', 'A background check is running.');
        } elseif (($row['status'] ?? null) === 'failed') {
            $state = 'failed';
            $message = match ($row['error_code'] ?? null) {
                'authentication_failed' => $this->text('worker_service_denied', 'The service rejected access. Check its API token and permissions.'),
                'timeout' => $this->text('worker_service_timeout', 'The service did not respond in time. Check its connection and worker logs.'),
                'database_failed' => $this->text('worker_database_failed', 'The worker could not complete a database operation. Check the database and worker logs.'),
                default => $this->text('worker_service_failed', 'The last check failed. Check the service connection and worker logs.'),
            };
        } elseif ($finished !== null && $now - $finished > $delayAfter) {
            $state = 'delayed';
            $message = $this->text('worker_no_recent_check', 'No recent background check. Check that the worker is running on schedule.');
        } elseif (($row['status'] ?? null) === 'deferred') {
            $state = 'delayed';
            $message = match ($row['error_code'] ?? null) {
                HistoryPollDeferredException::CAPTURE => $this->text('worker_capture_deferred', 'History was busy before this check could capture playback. The next check will try again.'),
                HistoryPollDeferredException::DRAIN => $this->text('worker_drain_deferred', 'Playback was captured and is waiting to be recorded in History.'),
                HistoryPollDeferredException::CLASSIFICATION => $this->text('worker_classification_deferred', 'Playback was recorded in History. Theme classification was deferred.'),
                default => $this->text('worker_history_busy', 'History was busy during the last check. The next check will try again.'),
            };
        } elseif (($row['status'] ?? null) === 'success' && $finished !== null && $success !== null) {
            $state = 'healthy';
            $message = $id === 'history' ? $this->text('worker_collection_healthy', 'Jellyfin was reached and collection completed, including when nothing was playing.') : $this->text('worker_check_healthy', 'The last background check completed successfully.');
        }

        return [
            'id' => $id, 'label' => $label, 'state' => $state, 'message' => $message,
            'last_attempt_at' => $started, 'last_success_at' => $success, 'interval_seconds' => $interval,
        ];
    }

    /** @param array<string, mixed> $params */
    private function text(string $key, string $fallback, array $params = []): string
    {
        return $this->translator?->textOr('shell.' . $key, $fallback, $params) ?? $fallback;
    }

    private function configuration(?string $url, ?string $token): string
    {
        $urlSet = trim($url ?? '') !== '';
        $tokenSet = trim($token ?? '') !== '';

        return $urlSet && $tokenSet ? 'configured' : ($urlSet || $tokenSet ? 'incomplete' : 'disabled');
    }

    private function epoch(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
