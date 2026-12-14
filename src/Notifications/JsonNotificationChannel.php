<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Log;

/** Bounded JSON delivery with sanitized failures for configurable servers. */
abstract class JsonNotificationChannel implements NotificationChannel
{
    /**
     * @param \Closure(string, array<string, mixed>, array<string, string>): array{status: int, body: string}|null $sender
     * @param array{fields: array<string, string>, secret: string, enabled?: bool}|null $overrideConfig
     */
    public function __construct(
        private ?\Closure $sender = null,
        protected ?array $overrideConfig = null,
    ) {
    }

    /** @return list<string> */
    abstract protected function configurationKeys(): array;

    /** True even for partial configuration, so health can report it. */
    public function hasConfiguration(): bool
    {
        $runtime = NotificationChannelConfigService::runtimeChannel($this->name());
        if ($runtime['source'] === 'database') {
            return $runtime['enabled'] && ($runtime['configured'] || $runtime['incomplete']);
        }
        foreach ($this->configurationKeys() as $key) {
            if (NotificationEndpoint::setting($key) !== '') {
                return true;
            }
        }

        return false;
    }

    /** @return array{enabled: bool, fields: array<string, string>, secret: string} */
    protected function resolvedConfig(): array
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

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @param \Closure(array<string, mixed>): bool $accepted
     */
    protected function deliver(string $url, array $payload, array $headers, \Closure $accepted): bool
    {
        try {
            $result = ($this->sender ?? HttpSender::postJson(...))($url, $payload, $headers);
            $data = json_decode($result['body'], true);
            if ($result['status'] === 200 && is_array($data) && $accepted($data)) {
                return true;
            }
            Log::logErrorMessage($this->name() . ' notification failed (HTTP ' . $result['status'] . '). Check the service and channel settings.', $this);
        } catch (\Throwable) {
            Log::logErrorMessage($this->name() . ' notification failed. Check the service and channel settings.', $this);
        }

        return false;
    }
}
