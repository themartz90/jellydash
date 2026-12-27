<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\AppSettings;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinLinks;

final class HighLoadNotifier
{
    /** @var (\Closure(): array{streams: int, transcodes: int})|null */
    private readonly ?\Closure $loadReader;

    /** @param (callable(): array{streams: int, transcodes: int})|null $loadReader */
    public function __construct(
        private readonly JellyfinConnection $server,
        private readonly ?NotificationDispatcher $dispatcher = null,
        private readonly ?JellyfinClient $client = null,
        ?callable $loadReader = null,
    ) {
        $this->loadReader = $loadReader !== null ? $loadReader(...) : null;
    }

    public function dispatch(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now');
        if (!NotificationPreferences::envMasterEnabled()) {
            return 0;
        }
        $rules = NotificationRouting::current();
        $dispatcher = ($this->dispatcher ?? new NotificationDispatcher())->forEvent('high_load', $rules);
        if (!$dispatcher->hasAnyChannel()) {
            return 0;
        }

        $streamThreshold = NotificationPreferences::highLoadStreamsThreshold();
        $transcodeThreshold = NotificationPreferences::highLoadTranscodesThreshold();
        if ($streamThreshold <= 0 && $transcodeThreshold <= 0) {
            return 0;
        }

        $load = $this->readLoad();
        $streams = max(0, (int) $load['streams']);
        $transcodes = max(0, (int) $load['transcodes']);
        $breached = ($streamThreshold > 0 && $streams >= $streamThreshold)
            || ($transcodeThreshold > 0 && $transcodes >= $transcodeThreshold);

        $stateKey = self::stateKey($this->server->id);
        $state = $this->readState($stateKey);
        $nowEpoch = $now->getTimestamp();
        $cooldown = NotificationPreferences::highLoadCooldown();

        if (!$breached) {
            if ($state['active']) {
                $this->writeState($stateKey, false, $state['last_sent_at']);
            }
            return 0;
        }

        $cooldownElapsed = $state['last_sent_at'] <= 0 || ($nowEpoch - $state['last_sent_at']) >= $cooldown;
        if ($state['active'] && !$cooldownElapsed) {
            return 0;
        }

        if (NotificationPreferences::isQuietNow($now)) {
            $this->writeState($stateKey, true, $state['last_sent_at']);
            return 0;
        }

        if (!$cooldownElapsed) {
            $this->writeState($stateKey, true, $state['last_sent_at']);
            return 0;
        }

        $translator = LocalePreference::translator();
        $serverName = $this->server->displayName($translator->text('playback.multi_primary'));
        $sent = $dispatcher->send([
            'title' => $translator->text('settings.notify_high_load_title', ['server' => $serverName]),
            'body' => $translator->text('settings.notify_high_load_body', [
                'streams' => $streams,
                'transcodes' => $transcodes,
            ]),
            'tag' => 'jellydash-high-load-' . $this->server->id,
            'url' => JellyfinLinks::scopedPath('/now-playing', $this->server->id, includePrimary: true),
        ]) > 0;

        $this->writeState($stateKey, true, $sent ? $nowEpoch : $state['last_sent_at']);

        return $sent ? 1 : 0;
    }

    public static function stateKey(string $serverId): string
    {
        return 'notify_hl_' . substr(hash('sha256', $serverId), 0, 16);
    }

    /** @return array{streams: int, transcodes: int} */
    private function readLoad(): array
    {
        if ($this->loadReader !== null) {
            return ($this->loadReader)();
        }
        $client = $this->client ?? new JellyfinClient(connection: $this->server);
        $sessions = $client->sessions();
        $streams = 0;
        $transcodes = 0;
        foreach ($sessions as $session) {
            if (!is_array($session['NowPlayingItem'] ?? null)) {
                continue;
            }
            $streams++;
            $playState = is_array($session['PlayState'] ?? null) ? $session['PlayState'] : [];
            if ((string) ($playState['PlayMethod'] ?? '') === 'Transcode') {
                $transcodes++;
            }
        }

        return ['streams' => $streams, 'transcodes' => $transcodes];
    }

    /** @return array{active: bool, last_sent_at: int} */
    private function readState(string $key): array
    {
        $raw = AppSettings::get($key);
        if ($raw === null || $raw === '') {
            return ['active' => false, 'last_sent_at' => 0];
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return [
                    'active' => !empty($decoded['active']),
                    'last_sent_at' => max(0, (int) ($decoded['last_sent_at'] ?? 0)),
                ];
            }
        } catch (\Throwable) {
        }

        return ['active' => false, 'last_sent_at' => 0];
    }

    private function writeState(string $key, bool $active, int $lastSentAt): void
    {
        AppSettings::set($key, json_encode([
            'active' => $active,
            'last_sent_at' => $lastSentAt,
        ], JSON_THROW_ON_ERROR));
    }
}
