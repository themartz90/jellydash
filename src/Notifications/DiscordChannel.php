<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Log;

/**
 * Discord webhook channel. Config: DISCORD_WEBHOOK_URL (Server Settings >
 * Integrations > Webhooks > Copy Webhook URL). No bot registration needed.
 */
final class DiscordChannel implements NotificationChannel
{
    /**
     * @param (\Closure(string, array<string, mixed>): array{status: int, body: string})|null $sender
     * @param array{fields: array<string, string>, secret: string, enabled?: bool}|null $overrideConfig
     */
    public function __construct(
        private ?\Closure $sender = null,
        private ?array $overrideConfig = null,
    ) {
    }

    public function name(): string
    {
        return 'discord';
    }

    public function isConfigured(): bool
    {
        $cfg = $this->resolvedConfig();

        return $cfg['enabled'] && NotificationEndpoint::validUrl($cfg['secret']);
    }

    public function send(array $notification): bool
    {
        $cfg = $this->resolvedConfig();
        if (!$cfg['enabled'] || !NotificationEndpoint::validUrl($cfg['secret'])) {
            return false;
        }
        $embed = [
            'title' => NotificationEndpoint::characters(trim((string) ($notification['title'] ?? 'Jellydash')), 256),
            'description' => NotificationEndpoint::characters(trim((string) ($notification['body'] ?? '')), 4096),
            'color' => 0x7C5CFF,
        ];

        $absolute = trim((string) ($notification['absolute_url'] ?? ''));
        if (NotificationEndpoint::validUrl($absolute)) {
            $embed['url'] = $absolute;
        }

        $result = ($this->sender ?? HttpSender::postJson(...))($cfg['secret'], [
            'username' => 'Jellydash',
            'embeds' => [$embed],
        ]);

        // Discord answers 204 No Content on success.
        if ($result['status'] < 200 || $result['status'] >= 300) {
            Log::logErrorMessage('Discord notification failed (HTTP ' . $result['status'] . '). Check the channel settings.', $this);

            return false;
        }

        return true;
    }

    /** @return array{enabled: bool, secret: string} */
    private function resolvedConfig(): array
    {
        if ($this->overrideConfig !== null) {
            return [
                'enabled' => (bool) ($this->overrideConfig['enabled'] ?? true),
                'secret' => $this->overrideConfig['secret'],
            ];
        }
        $runtime = NotificationChannelConfigService::runtimeChannel($this->name());

        return [
            'enabled' => $runtime['enabled'],
            'secret' => $runtime['secret'],
        ];
    }
}
