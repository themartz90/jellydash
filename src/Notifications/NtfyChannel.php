<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

final class NtfyChannel extends JsonNotificationChannel
{
    public function name(): string
    {
        return 'ntfy';
    }

    protected function configurationKeys(): array
    {
        return ['NTFY_URL', 'NTFY_TOPIC', 'NTFY_TOKEN'];
    }

    public function isConfigured(): bool
    {
        $cfg = $this->resolvedConfig();
        if (!$cfg['enabled']) {
            return false;
        }
        $topic = $cfg['fields']['topic'] ?? '';

        return NotificationEndpoint::baseUrl($cfg['fields']['url'] ?? '') !== null
            && preg_match('/\A[-_A-Za-z0-9]{1,64}\z/', $topic) === 1
            && !in_array($topic, ['docs', 'static', 'file', 'app', 'metrics', 'account', 'settings', 'signup', 'login', 'v1'], true)
            && NotificationEndpoint::validToken($cfg['secret']);
    }

    public function send(array $notification): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        $cfg = $this->resolvedConfig();
        $payload = [
            'topic' => $cfg['fields']['topic'] ?? '',
            'title' => NotificationEndpoint::text((string) ($notification['title'] ?? ''), 1024),
            'message' => NotificationEndpoint::text((string) ($notification['body'] ?? '') ?: 'Jellydash notification', 4096),
        ];
        $link = (string) ($notification['absolute_url'] ?? '');
        if (NotificationEndpoint::validUrl($link)) {
            $payload['click'] = $link;
        }
        $token = $cfg['secret'];

        return $this->deliver(
            (string) NotificationEndpoint::baseUrl($cfg['fields']['url'] ?? ''),
            $payload,
            $token === '' ? [] : ['Authorization' => 'Bearer ' . $token],
            static fn (array $data): bool => is_string($data['id'] ?? null) && $data['id'] !== '' && ($data['event'] ?? null) === 'message',
        );
    }
}
