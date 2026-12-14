<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Log;

/**
 * Pushover channel. Config: PUSHOVER_APP_TOKEN (an application/API token from
 * pushover.net) and PUSHOVER_USER_KEY (your user key).
 */
final class PushoverChannel implements NotificationChannel
{
    /**
     * @param (\Closure(string, array<string, string>): array{status: int, body: string})|null $sender
     * @param array{fields: array<string, string>, secret: string, enabled?: bool}|null $overrideConfig
     */
    public function __construct(
        private ?\Closure $sender = null,
        private ?array $overrideConfig = null,
    ) {
    }

    public function name(): string
    {
        return 'pushover';
    }

    public function isConfigured(): bool
    {
        $cfg = $this->resolvedConfig();

        return $cfg['enabled'] && $cfg['secret'] !== '' && ($cfg['fields']['user_key'] ?? '') !== '';
    }

    public function send(array $notification): bool
    {
        $cfg = $this->resolvedConfig();
        if (!$cfg['enabled'] || $cfg['secret'] === '' || ($cfg['fields']['user_key'] ?? '') === '') {
            return false;
        }
        $fields = [
            'token' => $cfg['secret'],
            'user' => $cfg['fields']['user_key'],
            'title' => NotificationEndpoint::characters(trim((string) ($notification['title'] ?? 'Jellydash')), 250),
            'message' => NotificationEndpoint::characters(trim((string) ($notification['body'] ?? '')) ?: '...', 1024),
        ];

        $absolute = trim((string) ($notification['absolute_url'] ?? ''));
        if (NotificationEndpoint::validUrl($absolute) && mb_strlen($absolute) <= 512) {
            $fields['url'] = $absolute;
            $fields['url_title'] = 'Open Jellydash';
        }

        $result = ($this->sender ?? HttpSender::postForm(...))('https://api.pushover.net/1/messages.json', $fields);

        if ($result['status'] !== 200) {
            Log::logErrorMessage('Pushover notification failed (HTTP ' . $result['status'] . '). Check the channel settings.', $this);

            return false;
        }

        return true;
    }

    /** @return array{enabled: bool, fields: array<string, string>, secret: string} */
    private function resolvedConfig(): array
    {
        if ($this->overrideConfig !== null) {
            return [
                'enabled' => (bool) ($this->overrideConfig['enabled'] ?? true),
                'fields' => $this->overrideConfig['fields'],
                'secret' => $this->overrideConfig['secret'],
            ];
        }
        $runtime = NotificationChannelConfigService::runtimeChannel($this->name());

        return [
            'enabled' => $runtime['enabled'],
            'fields' => $runtime['fields'],
            'secret' => $runtime['secret'],
        ];
    }
}
