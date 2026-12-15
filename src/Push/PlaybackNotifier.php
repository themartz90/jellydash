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

/**
 * Turns freshly-started plays into notifications ("Sarah started watching...").
 * Driven by the background poller after it records active streams; delivery
 * goes through the dispatcher to every configured channel.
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
     * Detect new plays and notify every configured channel. Returns the number
     * of plays that reached at least one channel.
     */
    public function dispatch(): int
    {
        if (!NotificationPreferences::envMasterEnabled()) {
            return 0;
        }

        $now = $this->clock !== null ? ($this->clock)() : null;
        $suppress = !NotificationPreferences::playbackToggle()
            || NotificationPreferences::suppressesPlayback($now);

        $dispatcher = $this->dispatcher ?? new NotificationDispatcher();
        if (!$suppress && !$dispatcher->hasAnyChannel()) {
            return 0;
        }

        $serverId = $this->connection->id ?? JellyfinConnection::PRIMARY_ID;
        $primary = $serverId === JellyfinConnection::PRIMARY_ID;
        $history = $this->history ?? new PlayHistoryRepository(connection: $this->connection);
        if (!$primary) {
            return $this->dispatchSecondary($history, $dispatcher, $serverId, $suppress);
        }
        $plays = $history->claimUnnotifiedPlays(
            $this->ignoredUsers(),
            self::FRESH_WINDOW_SECONDS,
            null,
            NotificationLibraryExclusions::names(true),
        );
        if ($plays === []) {
            return 0;
        }

        if ($suppress) {
            foreach ($plays as $play) {
                $history->acknowledgeNotificationClaim((int) $play['id'], (string) $play['notification_claim_token']);
            }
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

    private function dispatchSecondary(PlayHistoryRepository $history, NotificationDispatcher $dispatcher, string $serverId, bool $suppress = false): int
    {
        $notified = 0;
        if ($suppress) {
            for ($i = 0; $i < 20; ++$i) {
                try {
                    $handled = $history->withCurrentPlayback(static function () use ($history): bool {
                        $rules = $history->secondaryExclusions();
                        $plays = $history->claimUnnotifiedPlays($rules['notification_users'], self::FRESH_WINDOW_SECONDS,
                            ignoreLibraries: $rules['notification_libraries'], claimLimit: 1);
                        if ($plays === []) {
                            return false;
                        }
                        $history->acknowledgeNotificationClaim((int) $plays[0]['id'], (string) $plays[0]['notification_claim_token']);
                        return true;
                    });
                } catch (JellyfinConnectionException $error) {
                    if ($error->reason !== 'stale_connection') {
                        throw $error;
                    }
                    break;
                }
                if (!$handled) {
                    break;
                }
            }
            return 0;
        }
        ($this->monitor ?? new WorkerMonitor())->observe('playback_delivery', function () use ($history, $dispatcher, &$notified): bool {
            $allDelivered = true;
            for ($i = 0; $i < 20; ++$i) {
                try {
                    $sent = $history->withCurrentPlayback(function () use ($history, $dispatcher): ?bool {
                        $rules = $history->secondaryExclusions();
                        $plays = $history->claimUnnotifiedPlays($rules['notification_users'], self::FRESH_WINDOW_SECONDS,
                            ignoreLibraries: $rules['notification_libraries'], claimLimit: 1);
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
            static function () use ($history, $id, $token): void {
                $history->failNotificationClaim($id, $token);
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
