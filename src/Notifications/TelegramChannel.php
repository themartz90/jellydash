<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Log;

/**
 * Telegram bot channel. Config: TELEGRAM_BOT_TOKEN (from @BotFather) and
 * TELEGRAM_CHAT_ID (the chat/group the bot posts to).
 */
final class TelegramChannel implements NotificationChannel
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
        return 'telegram';
    }

    public function isConfigured(): bool
    {
        $cfg = $this->resolvedConfig();

        return $cfg['enabled'] && $cfg['secret'] !== '' && ($cfg['fields']['chat_id'] ?? '') !== '';
    }

    public function send(array $notification): bool
    {
        $cfg = $this->resolvedConfig();
        if (!$cfg['enabled'] || $cfg['secret'] === '' || ($cfg['fields']['chat_id'] ?? '') === '') {
            return false;
        }
        $token = $cfg['secret'];

        $text = trim((string) ($notification['title'] ?? ''));
        $body = trim((string) ($notification['body'] ?? ''));
        if ($body !== '') {
            $text .= "\n" . $body;
        }
        $absolute = trim((string) ($notification['absolute_url'] ?? ''));
        if (NotificationEndpoint::validUrl($absolute) && mb_strlen($absolute) < 4096) {
            $text = NotificationEndpoint::characters($text, 4096 - mb_strlen($absolute) - 1) . "\n" . $absolute;
        }
        $text = NotificationEndpoint::characters($text, 4096);

        // Plain text on purpose: titles can contain characters that Markdown
        // parse modes would reject.
        $result = ($this->sender ?? HttpSender::postForm(...))('https://api.telegram.org/bot' . $token . '/sendMessage', [
            'chat_id' => $cfg['fields']['chat_id'],
            'text' => $text,
            'disable_web_page_preview' => 'true',
        ]);

        if ($result['status'] !== 200) {
            Log::logErrorMessage('Telegram notification failed (HTTP ' . $result['status'] . '). Check the channel settings.', $this);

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
