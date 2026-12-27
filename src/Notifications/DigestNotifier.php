<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinLinks;
use Mk\Framework\Jellyfin\PlayHistoryRepository;

final class DigestNotifier
{
    /** @var (\Closure(string, \DateTimeImmutable): array{plays: int, watch_seconds: int, viewers: int, top_title: string, url: string})|null */
    private readonly ?\Closure $summaryLoader;

    /** @param (callable(string, \DateTimeImmutable): array{plays: int, watch_seconds: int, viewers: int, top_title: string, url: string})|null $summaryLoader */
    public function __construct(
        private readonly JellyfinConnection $server,
        private readonly ?NotificationDispatcher $dispatcher = null,
        ?callable $summaryLoader = null,
    ) {
        $this->summaryLoader = $summaryLoader !== null ? $summaryLoader(...) : null;
    }

    public function dispatch(?\DateTimeImmutable $now = null): int
    {
        if (!NotificationPreferences::envMasterEnabled()) {
            return 0;
        }
        $rules = NotificationRouting::current();
        $dispatcher = ($this->dispatcher ?? new NotificationDispatcher())->forEvent('digest', $rules);
        if (!$dispatcher->hasAnyChannel()) {
            return 0;
        }

        $tz = $this->timezone();
        $local = ($now ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);
        if (NotificationPreferences::isQuietNow($local)) {
            return 0;
        }

        $frequency = NotificationPreferences::digestFrequency();
        $digestHour = NotificationPreferences::digestHour();
        $hourNow = (int) $local->format('G');
        if ($hourNow < $digestHour) {
            return 0;
        }

        if ($frequency === 'monthly') {
            $periodKey = $local->modify('first day of last month')->format('Y-m');
            $periodLabel = $periodKey;
        } else {
            $digestDay = NotificationPreferences::digestDay();
            if ((int) $local->format('N') !== $digestDay) {
                return 0;
            }
            $periodKey = $local->modify('-7 days')->format('o-\WW');
            $periodLabel = $periodKey;
        }

        $stateKey = self::stateKey($this->server->id);
        $state = $this->readState($stateKey);
        if ($state['last_period'] === $periodKey) {
            return 0;
        }

        $summary = $this->loadSummary($frequency, $local);
        $plays = max(0, (int) $summary['plays']);
        if ($plays === 0) {
            $this->writeState($stateKey, $periodKey, $local->getTimestamp());
            return 0;
        }

        $translator = LocalePreference::translator();
        $serverName = $this->server->displayName($translator->text('playback.multi_primary'));
        $watchFormatted = $translator->duration((int) $summary['watch_seconds']);
        $topTitle = trim((string) $summary['top_title']);

        $title = $frequency === 'monthly'
            ? $translator->text('settings.notify_digest_monthly_title', ['server' => $serverName, 'period' => $periodLabel])
            : $translator->text('settings.notify_digest_weekly_title', ['server' => $serverName, 'period' => $periodLabel]);
        $body = $topTitle !== ''
            ? $translator->text('settings.notify_digest_body_top', [
                'plays' => $plays,
                'watch' => $watchFormatted,
                'viewers' => (int) $summary['viewers'],
                'title' => $topTitle,
            ])
            : $translator->text('settings.notify_digest_body', [
                'plays' => $plays,
                'watch' => $watchFormatted,
                'viewers' => (int) $summary['viewers'],
            ]);

        $sent = $dispatcher->send([
            'title' => $title,
            'body' => $body,
            'tag' => 'jellydash-digest-' . $this->server->id,
            'url' => (string) $summary['url'],
        ]) > 0;

        if ($sent) {
            $this->writeState($stateKey, $periodKey, $local->getTimestamp());
        }

        return $sent ? 1 : 0;
    }

    public static function stateKey(string $serverId): string
    {
        return 'notify_dg_' . substr(hash('sha256', $serverId), 0, 16);
    }

    /** @return array{plays: int, watch_seconds: int, viewers: int, top_title: string, url: string} */
    private function loadSummary(string $frequency, \DateTimeImmutable $local): array
    {
        if ($this->summaryLoader !== null) {
            return ($this->summaryLoader)($frequency, $local);
        }
        $repository = new PlayHistoryRepository(Container::db(), connection: $this->server);
        if ($frequency === 'monthly') {
            $start = $local->modify('first day of last month')->setTime(0, 0);
            $end = $local->modify('first day of this month')->setTime(0, 0);
            $rows = $repository->statisticsRowsForPeriod($start, $end);
            $url = JellyfinLinks::scopedPath('/statistics/recap?month=' . rawurlencode($start->format('Y-m')), $this->server->id, includePrimary: true);
        } else {
            $end = $local->setTime(0, 0);
            $start = $end->modify('-7 days');
            $rows = $repository->statisticsRowsForPeriod($start, $end);
            $url = JellyfinLinks::scopedPath('/statistics?range=week', $this->server->id, includePrimary: true);
        }

        $watchSeconds = 0;
        $viewers = [];
        $titles = [];
        foreach ($rows as $row) {
            $data = $row->toArray();
            $sec = max(0, (int) ($data['watch_duration_sec'] ?? $data['watched_sec'] ?? 0));
            $watchSeconds += $sec;
            $user = (string) ($data['user_name'] ?? '');
            if ($user !== '') {
                $viewers[$user] = true;
            }
            $type = (string) ($data['item_type'] ?? '');
            if ($type !== 'TvChannel') {
                $series = trim((string) ($data['series_name'] ?? ''));
                $name = trim((string) ($data['item_name'] ?? ''));
                $title = ($type === 'Episode' && $series !== '') ? $series : $name;
                if ($title !== '') {
                    $titles[$title] = ($titles[$title] ?? 0) + $sec;
                }
            }
        }
        arsort($titles);
        $topTitle = $titles !== [] ? (string) array_key_first($titles) : '';

        return [
            'plays' => count($rows),
            'watch_seconds' => $watchSeconds,
            'viewers' => count($viewers),
            'top_title' => $topTitle,
            'url' => $url,
        ];
    }

    /** @return array{last_period: string, sent_at: int} */
    private function readState(string $key): array
    {
        $raw = AppSettings::get($key);
        if ($raw === null || $raw === '') {
            return ['last_period' => '', 'sent_at' => 0];
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return [
                    'last_period' => (string) ($decoded['last_period'] ?? ''),
                    'sent_at' => max(0, (int) ($decoded['sent_at'] ?? 0)),
                ];
            }
        } catch (\Throwable) {
        }

        return ['last_period' => '', 'sent_at' => 0];
    }

    private function writeState(string $key, string $periodKey, int $sentAt): void
    {
        AppSettings::set($key, json_encode([
            'last_period' => $periodKey,
            'sent_at' => $sentAt,
        ], JSON_THROW_ON_ERROR));
    }

    private function timezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone(Config::timezone());
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }
}
