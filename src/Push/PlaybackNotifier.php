<?php

declare(strict_types=1);

namespace Mk\Framework\Push;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;
use Mk\Framework\ExclusionList;
use Mk\Framework\Health\WorkerMonitor;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinLinks;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Notifications\ClaimedNotificationDelivery;
use Mk\Framework\Notifications\NotificationDispatcher;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Notifications\NotificationRouting;

/**
 * Turns freshly-started plays into notifications ("Sarah started watching...").
 * Driven by the background poller after it records active streams; delivery
 * goes through the dispatcher to the selected channels.
 */
final class PlaybackNotifier
{
    // Only alert on plays that started within this window, so a poller that was
    // offline for a while doesn't fire a batch of stale "started" alerts.
    private const FRESH_WINDOW_SECONDS = 600;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private ?PlayHistoryRepository $history = null,
        private ?NotificationDispatcher $dispatcher = null,
        private ?ClaimedNotificationDelivery $delivery = null,
        private ?WorkerMonitor $monitor = null,
        private ?JellyfinConnection $connection = null,
        private readonly bool $qualifyPrimary = false,
        private ?\Closure $clock = null,
    ) {
    }

    /**
     * Detect new plays and notify the selected channels. Returns the number
     * of plays that reached at least one channel.
     */
    public function dispatch(): int
    {
        $now = $this->clock !== null ? ($this->clock)() : null;
        $routes = NotificationRouting::current();
        $dispatcher = NotificationPreferences::playbackEnabled() && !NotificationPreferences::suppressesPlayback($now)
            ? ($this->dispatcher ?? new NotificationDispatcher())->forEvent('playback', $routes)
            : null;
        $serverId = $this->connection->id ?? JellyfinConnection::PRIMARY_ID;
        $history = $this->history ?? new PlayHistoryRepository(connection: $this->connection);
        if (!$dispatcher?->hasAnyChannel()) {
            try {
                $history->withCurrentPlayback(static fn () => $history->retirePlaybackNotifications($now?->getTimestamp()));
            } catch (JellyfinConnectionException $error) {
                if ($error->reason !== 'stale_connection') {
                    throw $error;
                }
            }
            return 0;
        }

        $delay = $routes->playbackDelay;
        if ($serverId !== JellyfinConnection::PRIMARY_ID) {
            return $this->dispatchSecondary($history, $dispatcher, $serverId, $delay, $now);
        }
        $plays = $history->claimUnnotifiedPlays(
            $this->ignoredUsers(),
            self::FRESH_WINDOW_SECONDS,
            $now,
            NotificationLibraryExclusions::names(true),
            minimumWatchSeconds: $delay,
        );
        if ($plays === []) {
            return 0;
        }

        $notified = 0;
        ($this->monitor ?? new WorkerMonitor())->observe('playback_delivery', function () use ($plays, $dispatcher, $history, &$notified): bool {
            $allDelivered = true;
            foreach ($plays as $play) {
                if ($this->deliver($history, $dispatcher, $play)) {
                    $notified++;
                } else {
                    $allDelivered = false;
                }
            }

            return $allDelivered;
        });

        return $notified;
    }

    private function dispatchSecondary(
        PlayHistoryRepository $history,
        NotificationDispatcher $dispatcher,
        string $serverId,
        int $delay,
        ?\DateTimeImmutable $now,
    ): int
    {
        $notified = 0;
        ($this->monitor ?? new WorkerMonitor())->observe('playback_delivery', function () use ($history, $dispatcher, $now, $delay, &$notified): bool {
            $allDelivered = true;
            for ($i = 0; $i < 20; ++$i) {
                try {
                    $sent = $history->withCurrentPlayback(function () use ($history, $dispatcher, $now, $delay): ?bool {
                        $rules = $history->secondaryExclusions();
                        $plays = $history->claimUnnotifiedPlays($rules['notification_users'], self::FRESH_WINDOW_SECONDS, $now,
                            ignoreLibraries: $rules['notification_libraries'], claimLimit: 1, minimumWatchSeconds: $delay);
                        return $plays === [] ? null : $this->deliver($history, $dispatcher, $plays[0]);
                    });
                } catch (JellyfinConnectionException $error) {
                    if ($error->reason !== 'stale_connection') {
                        throw $error;
                    }
                    break;
                }
                if ($sent === null) {
                    break;
                }
                if ($sent) {
                    ++$notified;
                } else {
                    $allDelivered = false;
                }
            }
            return $allDelivered;
        }, source: $serverId);
        return $notified;
    }

    private function deliver(PlayHistoryRepository $history, NotificationDispatcher $dispatcher, \Dibi\Row $play): bool
    {
        $id = (int) $play['id'];
        $token = (string) $play['notification_claim_token'];
        return ($this->delivery ?? new ClaimedNotificationDelivery())->deliver(
            fn (): int => $dispatcher->send($this->payloadFor($play)),
            static function () use ($history, $id, $token): void {
                $history->acknowledgeNotificationClaim($id, $token);
            },
            function () use ($history, $id, $token): void {
                $history->failNotificationClaim($id, $token, $this->clock !== null ? ($this->clock)()->getTimestamp() : null);
            },
        );
    }

    /**
     * Send a one-off test notification through every channel and report the
     * per-channel outcome.
     *
     * @return array<string, array<string, mixed>>
     */
    public function sendTest(): array
    {
        $dispatcher = $this->dispatcher ?? new NotificationDispatcher();

        return $dispatcher->test([
            'title' => '🔔 Jellydash notifications are on',
            'body' => "You'll get an alert when someone starts playing.",
            'tag' => 'jellydash-test',
            'url' => '/now-playing',
        ]);
    }

    /**
     * @param array{endpoint: string, p256dh: string, auth: string} $subscription
     * @return array{configured: bool, sent: int, failed: int, ineligible: int}
     */
    public function sendCurrentDeviceTest(array $subscription): array
    {
        return ($this->dispatcher ?? new NotificationDispatcher())->testCurrentWebPush($subscription, [
            'title' => '🔔 Jellydash notifications are on',
            'body' => "You'll get an alert when someone starts playing.",
            'tag' => 'jellydash-test',
            'url' => '/now-playing',
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function ignoredUsers(): array
    {
        // Settings-page value wins; a never-saved setting falls back to the
        // legacy PUSH_IGNORE_USERS env var.
        $raw = AppSettings::get('push_ignore_users')
            ?? (string) Config::get('PUSH_IGNORE_USERS', '');

        return ExclusionList::parse($raw);
    }

    /**
     * @param \Dibi\Row|array<string, mixed> $play
     * @return array<string, mixed>
     */
    private function payloadFor($play): array
    {
        $user = trim((string) ($play['user_name'] ?? '')) ?: 'Someone';
        $isAudio = strtolower((string) ($play['item_type'] ?? '')) === 'audio';
        $verb = $isAudio ? 'started listening' : 'started watching';
        $serverId = $this->connection->id ?? JellyfinConnection::PRIMARY_ID;
        $tagPrefix = $serverId === JellyfinConnection::PRIMARY_ID ? '' : $serverId . '-';
        $label = $serverId !== JellyfinConnection::PRIMARY_ID ? ($this->connection->name ?? '') : '';
        if ($this->qualifyPrimary && $serverId === JellyfinConnection::PRIMARY_ID) {
            $fallback = LocalePreference::translator()->text('playback.multi_primary');
            $label = $this->connection?->displayName($fallback) ?? $fallback;
        }

        return [
            'title' => '▶ ' . $user . ' ' . $verb,
            'body' => $this->describe($play) . ($label !== '' ? "\n" . $label : ''),
            'tag' => 'jellydash-play-' . $tagPrefix . (string) ($play['id'] ?? ''),
            'url' => JellyfinLinks::scopedPath('/now-playing', $serverId, includePrimary: $this->qualifyPrimary),
        ];
    }

    /**
     * @param \Dibi\Row|array<string, mixed> $play
     */
    private function describe($play): string
    {
        $series = trim((string) ($play['series_name'] ?? ''));
        $item = trim((string) ($play['item_name'] ?? ''));
        $seasonEp = trim((string) ($play['season_ep'] ?? ''));

        if ($series !== '') {
            $what = $seasonEp !== '' ? $series . ' · ' . $seasonEp : $series;
        } elseif ((string) ($play['item_type'] ?? '') === 'TvChannel') {
            $what = '📺 ' . ($item !== '' ? $item : 'Live TV') . ' (Live)';
        } else {
            $what = $item !== '' ? $item : 'Something';
        }

        $method = trim((string) ($play['play_method_detail'] ?? ''))
            ?: trim((string) ($play['play_method'] ?? ''));
        $where = trim((string) ($play['device'] ?? '')) ?: trim((string) ($play['client'] ?? ''));

        $meta = array_values(array_filter([$method, $where]));

        return $meta === [] ? $what : $what . "\n" . implode(' · ', $meta);
    }
}
