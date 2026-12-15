<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Integrations\ServiceConfigException;
use Mk\Framework\Integrations\ServiceConfigRepository;

/**
 * Resolves HTTP notification channel settings (Telegram, Pushover, Discord,
 * ntfy, Gotify) and optional APP_URL with database-first precedence and full
 * .env fallback.
 *
 * @phpstan-type ChannelRuntimeConfig array{
 *   channel: string,
 *   source: 'database'|'environment'|'unconfigured',
 *   configured: bool,
 *   enabled: bool,
 *   fields: array<string, string>,
 *   secret: string,
 *   has_secret: bool,
 *   revision: int,
 *   can_restore_environment: bool,
 *   env_has_any: bool,
 *   incomplete: bool,
 * }
 * @phpstan-type AppUrlRuntimeConfig array{
 *   source: 'database'|'environment'|'unconfigured',
 *   url: string,
 *   valid: bool,
 *   revision: int,
 *   can_restore_environment: bool,
 *   env_has_any: bool,
 * }
 */
final class NotificationChannelConfigService
{
    /** @var list<string> */
    public const CHANNELS = ['telegram', 'pushover', 'discord', 'ntfy', 'gotify'];
    public const APP_URL_KEY = 'notify_app_url';

    /** @var list<string> */
    private const RESERVED_NTFY_TOPICS = ['docs', 'static', 'file', 'app', 'metrics', 'account', 'settings', 'signup', 'login', 'v1'];

    private readonly ServiceConfigRepository $repository;
    /** @var (\Closure(string, array<string, string>, string, array<string, mixed>): bool)|null */
    private readonly ?\Closure $testDeliverer;

    /**
     * @param (\Closure(string, array<string, string>, string, array<string, mixed>): bool)|null $testDeliverer
     */
    public function __construct(
        ?Database $database = null,
        ?ServiceConfigRepository $repository = null,
        ?\Closure $testDeliverer = null,
    ) {
        $this->repository = $repository ?? new ServiceConfigRepository($database);
        $this->testDeliverer = $testDeliverer;
    }

    public static function serviceKey(string $channel): string
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new ServiceConfigException('invalid_channel');
        }

        return 'notify_' . $channel;
    }

    /**
     * Safe runtime lookup used by notification channels and StatusService.
     * Falls back cleanly to .env when no database is available.
     *
     * @return ChannelRuntimeConfig
     */
    public static function runtimeChannel(string $channel, ?Database $database = null): array
    {
        try {
            $repo = new ServiceConfigRepository($database ?? Container::db());
            return (new self(repository: $repo))->resolveChannel($channel);
        } catch (\Throwable) {
            return self::environmentChannel($channel);
        }
    }

    /** @return AppUrlRuntimeConfig */
    public static function runtimeAppUrl(?Database $database = null): array
    {
        try {
            $repo = new ServiceConfigRepository($database ?? Container::db());
            return (new self(repository: $repo))->resolveAppUrl();
        } catch (\Throwable) {
            return self::environmentAppUrl();
        }
    }

    /** @return ChannelRuntimeConfig */
    public function resolveChannel(string $channel): array
    {
        $serviceKey = self::serviceKey($channel);
        $env = self::environmentChannel($channel);
        $row = $this->repository->find($serviceKey);
        if ($row === null) {
            return $env;
        }

        $fields = self::extractFields($channel, $row['settings']);
        $secret = trim($this->repository->decodeSecret($row));
        $enabled = $row['enabled'];
        $valid = self::isValidConfiguration($channel, $fields, $secret);
        $configured = $enabled && $valid;

        return [
            'channel' => $channel,
            'source' => 'database',
            'configured' => $configured,
            'enabled' => $enabled,
            'fields' => $fields,
            'secret' => $secret,
            'has_secret' => $secret !== '',
            'revision' => $row['config_revision'],
            'can_restore_environment' => $env['env_has_any'],
            'env_has_any' => $env['env_has_any'],
            'incomplete' => $enabled && !$valid,
        ];
    }

    /** @return AppUrlRuntimeConfig */
    public function resolveAppUrl(): array
    {
        $env = self::environmentAppUrl();
        $row = $this->repository->find(self::APP_URL_KEY);
        if ($row === null) {
            return $env;
        }

        $url = trim((string) ($row['settings']['url'] ?? ''));
        $valid = $url !== '' && NotificationEndpoint::baseUrl($url) !== null;

        return [
            'source' => 'database',
            'url' => $url,
            'valid' => $valid,
            'revision' => $row['config_revision'],
            'can_restore_environment' => $env['env_has_any'],
            'env_has_any' => $env['env_has_any'],
        ];
    }

    /**
     * Browser-safe presentation for Settings > Connections > Notification channels.
     * Never returns any saved or environment secret.
     *
     * @return array{
     *   app_url: array{
     *     source: 'database'|'environment'|'unconfigured',
     *     url: string,
     *     revision: int,
     *     can_restore_environment: bool,
     *     can_remove: bool,
     *   },
     *   channels: list<array{
     *     channel: string,
     *     source: 'database'|'environment'|'unconfigured',
     *     status: 'active'|'disabled'|'incomplete'|'unconfigured',
     *     configured: bool,
     *     enabled: bool,
     *     fields: array<string, string>,
     *     has_secret: bool,
     *     secret_optional: bool,
     *     revision: int,
     *     can_restore_environment: bool,
     *     can_remove: bool,
     *     summary: string,
     *   }>,
     *   active_count: int,
     * }
     */
    public function presentAll(): array
    {
        $channels = [];
        $activeCount = 0;
        foreach (self::CHANNELS as $channel) {
            $item = $this->presentChannel($channel);
            if ($item['configured']) {
                $activeCount++;
            }
            $channels[] = $item;
        }

        return [
            'app_url' => $this->presentAppUrl(),
            'channels' => $channels,
            'active_count' => $activeCount,
        ];
    }

    /**
     * @return array{
     *   channel: string,
     *   source: 'database'|'environment'|'unconfigured',
     *   status: 'active'|'disabled'|'incomplete'|'unconfigured',
     *   configured: bool,
     *   enabled: bool,
     *   fields: array<string, string>,
     *   has_secret: bool,
     *   secret_optional: bool,
     *   revision: int,
     *   can_restore_environment: bool,
     *   can_remove: bool,
     *   summary: string,
     * }
     */
    public function presentChannel(string $channel): array
    {
        $config = $this->resolveChannel($channel);
        $status = $config['configured']
            ? 'active'
            : ($config['source'] === 'database' && !$config['enabled']
                ? 'disabled'
                : ($config['incomplete'] ? 'incomplete' : 'unconfigured'));

        return [
            'channel' => $channel,
            'source' => $config['source'],
            'status' => $status,
            'configured' => $config['configured'],
            'enabled' => $config['enabled'],
            'fields' => $config['fields'],
            'has_secret' => $config['has_secret'],
            'secret_optional' => $channel === 'ntfy',
            'revision' => $config['revision'],
            'can_restore_environment' => $config['can_restore_environment'],
            'can_remove' => $config['source'] === 'database' && !$config['can_restore_environment'],
            'summary' => self::safeSummary($channel, $config),
        ];
    }

    /**
     * @return array{
     *   source: 'database'|'environment'|'unconfigured',
     *   url: string,
     *   revision: int,
     *   can_restore_environment: bool,
     *   can_remove: bool,
     * }
     */
    public function presentAppUrl(): array
    {
        $config = $this->resolveAppUrl();

        return [
            'source' => $config['source'],
            'url' => $config['url'],
            'revision' => $config['revision'],
            'can_restore_environment' => $config['can_restore_environment'],
            'can_remove' => $config['source'] === 'database' && !$config['can_restore_environment'],
        ];
    }

    /**
     * @param array<string, mixed> $rawFields
     * @param (callable(): void)|null $beforeWrite
     * @return array<string, mixed>
     */
    public function saveChannel(
        string $channel,
        bool $enabled,
        array $rawFields,
        #[\SensitiveParameter] string $secret,
        bool $clearSecret,
        int $revision,
        ?callable $beforeWrite = null,
    ): array {
        $serviceKey = self::serviceKey($channel);
        $current = $this->resolveChannel($channel);
        if ($current['revision'] !== $revision) {
            throw new ServiceConfigException('conflict');
        }

        $fields = self::extractFields($channel, $rawFields);
        $trimmedSecret = trim($secret);
        $hasDbSecret = $current['source'] === 'database' && $current['has_secret'];

        $effectiveSecret = $trimmedSecret !== ''
            ? $trimmedSecret
            : ($clearSecret ? '' : ($hasDbSecret ? $current['secret'] : ''));

        if ($enabled) {
            self::validateChannelInput($channel, $fields, $effectiveSecret, $hasDbSecret && !$clearSecret);
        } else {
            // Even when disabled, reject malformed URLs or invalid tokens if supplied.
            self::validateOptionalValues($channel, $fields, $trimmedSecret);
        }

        $this->repository->save(
            $serviceKey,
            $enabled,
            $fields,
            $trimmedSecret !== '' ? $trimmedSecret : null,
            $clearSecret && $trimmedSecret === '',
            $revision,
            $beforeWrite,
        );

        return $this->presentChannel($channel);
    }

    /**
     * @param (callable(): void)|null $beforeWrite
     * @return array<string, mixed>
     */
    public function removeChannel(string $channel, int $revision, ?callable $beforeWrite = null): array
    {
        $serviceKey = self::serviceKey($channel);
        $this->repository->delete($serviceKey, $revision, $beforeWrite);

        return $this->presentChannel($channel);
    }

    /**
     * @param array<string, mixed> $rawFields
     */
    public function testChannel(
        string $channel,
        array $rawFields,
        #[\SensitiveParameter] string $secret,
        bool $clearSecret,
        int $revision,
    ): void {
        self::serviceKey($channel);
        $current = $this->resolveChannel($channel);
        if ($current['revision'] !== $revision) {
            throw new ServiceConfigException('conflict');
        }

        $fields = self::extractFields($channel, $rawFields);
        $trimmedSecret = trim($secret);

        if ($trimmedSecret !== '') {
            $resolvedSecret = $trimmedSecret;
        } elseif ($clearSecret) {
            $resolvedSecret = '';
        } elseif ($current['has_secret'] && self::canReuseSecretForTest($channel, $fields, $current['fields'])) {
            $resolvedSecret = $current['secret'];
        } else {
            $resolvedSecret = '';
        }

        self::validateChannelInput($channel, $fields, $resolvedSecret, false);

        $notification = [
            'title' => 'Jellydash test notification',
            'body' => 'Notifications are working.',
            'tag' => 'jellydash-test',
            'url' => '/settings?section=notifications#settings-notifications',
        ];
        $appUrl = self::runtimeAppUrl();
        $base = NotificationEndpoint::baseUrl($appUrl['url']);
        if ($base !== null) {
            $notification['absolute_url'] = rtrim($base, '/') . $notification['url'];
        }

        $ok = $this->testDeliverer !== null
            ? ($this->testDeliverer)($channel, $fields, $resolvedSecret, $notification)
            : $this->deliverSingleChannel($channel, $fields, $resolvedSecret, $notification);

        if (!$ok) {
            throw new ServiceConfigException('delivery_failed');
        }
    }

    /**
     * @param (callable(): void)|null $beforeWrite
     * @return array<string, mixed>
     */
    public function saveAppUrl(string $url, int $revision, ?callable $beforeWrite = null): array
    {
        $current = $this->resolveAppUrl();
        if ($current['revision'] !== $revision) {
            throw new ServiceConfigException('conflict');
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            if ($current['source'] === 'database') {
                $this->repository->delete(self::APP_URL_KEY, $revision, $beforeWrite);
                return $this->presentAppUrl();
            }
            // Explicitly override .env APP_URL with blank to disable external links.
            $this->repository->save(self::APP_URL_KEY, true, ['url' => ''], null, true, $revision, $beforeWrite);
            return $this->presentAppUrl();
        }

        $normalized = NotificationEndpoint::baseUrl($trimmed);
        if ($normalized === null) {
            throw new ServiceConfigException('invalid_url');
        }

        $this->repository->save(
            self::APP_URL_KEY,
            true,
            ['url' => rtrim($normalized, '/')],
            null,
            true,
            $revision,
            $beforeWrite,
        );

        return $this->presentAppUrl();
    }

    /**
     * @param (callable(): void)|null $beforeWrite
     * @return array<string, mixed>
     */
    public function removeAppUrl(int $revision, ?callable $beforeWrite = null): array
    {
        $this->repository->delete(self::APP_URL_KEY, $revision, $beforeWrite);

        return $this->presentAppUrl();
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, mixed> $notification
     */
    private function deliverSingleChannel(
        string $channel,
        array $fields,
        #[\SensitiveParameter] string $secret,
        array $notification,
    ): bool {
        $override = ['fields' => $fields, 'secret' => $secret, 'enabled' => true];
        $instance = match ($channel) {
            'telegram' => new TelegramChannel(overrideConfig: $override),
            'pushover' => new PushoverChannel(overrideConfig: $override),
            'discord' => new DiscordChannel(overrideConfig: $override),
            'ntfy' => new NtfyChannel(overrideConfig: $override),
            'gotify' => new GotifyChannel(overrideConfig: $override),
            default => throw new ServiceConfigException('invalid_channel'),
        };

        return $instance->send($notification);
    }

    /** @return ChannelRuntimeConfig */
    public static function environmentChannel(string $channel): array
    {
        [$fields, $secret, $envHasAny] = match ($channel) {
            'telegram' => [
                ['chat_id' => trim((string) Config::get('TELEGRAM_CHAT_ID', ''))],
                trim((string) Config::get('TELEGRAM_BOT_TOKEN', '')),
                Config::get('TELEGRAM_BOT_TOKEN') !== null || Config::get('TELEGRAM_CHAT_ID') !== null,
            ],
            'pushover' => [
                ['user_key' => trim((string) Config::get('PUSHOVER_USER_KEY', ''))],
                trim((string) Config::get('PUSHOVER_APP_TOKEN', '')),
                Config::get('PUSHOVER_APP_TOKEN') !== null || Config::get('PUSHOVER_USER_KEY') !== null,
            ],
            'discord' => [
                [],
                NotificationEndpoint::setting('DISCORD_WEBHOOK_URL'),
                Config::get('DISCORD_WEBHOOK_URL') !== null,
            ],
            'ntfy' => [
                [
                    'url' => NotificationEndpoint::setting('NTFY_URL'),
                    'topic' => NotificationEndpoint::setting('NTFY_TOPIC'),
                ],
                NotificationEndpoint::setting('NTFY_TOKEN'),
                NotificationEndpoint::setting('NTFY_URL') !== ''
                    || NotificationEndpoint::setting('NTFY_TOPIC') !== ''
                    || NotificationEndpoint::setting('NTFY_TOKEN') !== '',
            ],
            'gotify' => [
                ['url' => NotificationEndpoint::setting('GOTIFY_URL')],
                NotificationEndpoint::setting('GOTIFY_APP_TOKEN'),
                NotificationEndpoint::setting('GOTIFY_URL') !== ''
                    || NotificationEndpoint::setting('GOTIFY_APP_TOKEN') !== '',
            ],
            default => throw new ServiceConfigException('invalid_channel'),
        };

        $valid = self::isValidConfiguration($channel, $fields, $secret);

        return [
            'channel' => $channel,
            'source' => $envHasAny ? 'environment' : 'unconfigured',
            'configured' => $valid,
            'enabled' => true,
            'fields' => $fields,
            'secret' => $secret,
            'has_secret' => $secret !== '',
            'revision' => 0,
            'can_restore_environment' => false,
            'env_has_any' => $envHasAny,
            'incomplete' => $envHasAny && !$valid,
        ];
    }

    /** @return AppUrlRuntimeConfig */
    public static function environmentAppUrl(): array
    {
        $url = NotificationEndpoint::setting('APP_URL');
        $hasAny = $url !== '';

        return [
            'source' => $hasAny ? 'environment' : 'unconfigured',
            'url' => $url,
            'valid' => $hasAny && NotificationEndpoint::baseUrl($url) !== null,
            'revision' => 0,
            'can_restore_environment' => false,
            'env_has_any' => $hasAny,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    private static function extractFields(string $channel, array $raw): array
    {
        return match ($channel) {
            'telegram' => ['chat_id' => trim((string) ($raw['chat_id'] ?? ''))],
            'pushover' => ['user_key' => trim((string) ($raw['user_key'] ?? ''))],
            'discord' => [],
            'ntfy' => [
                'url' => trim((string) ($raw['url'] ?? '')),
                'topic' => trim((string) ($raw['topic'] ?? '')),
            ],
            'gotify' => ['url' => trim((string) ($raw['url'] ?? ''))],
            default => throw new ServiceConfigException('invalid_channel'),
        };
    }

    /** @param array<string, string> $fields */
    private static function isValidConfiguration(string $channel, array $fields, #[\SensitiveParameter] string $secret): bool
    {
        return match ($channel) {
            'telegram' => $secret !== '' && ($fields['chat_id'] ?? '') !== '' && NotificationEndpoint::validToken($secret),
            'pushover' => $secret !== '' && ($fields['user_key'] ?? '') !== '' && NotificationEndpoint::validToken($secret),
            'discord' => NotificationEndpoint::validUrl($secret),
            'ntfy' => NotificationEndpoint::baseUrl($fields['url'] ?? '') !== null
                && self::validNtfyTopic($fields['topic'] ?? '')
                && NotificationEndpoint::validToken($secret),
            'gotify' => NotificationEndpoint::baseUrl($fields['url'] ?? '') !== null
                && $secret !== ''
                && NotificationEndpoint::validToken($secret),
            default => false,
        };
    }

    /** @param array<string, string> $fields */
    private static function validateChannelInput(
        string $channel,
        array $fields,
        #[\SensitiveParameter] string $secret,
        bool $hasStoredSecret,
    ): void {
        match ($channel) {
            'telegram' => (static function () use ($fields, $secret, $hasStoredSecret): void {
                if (($fields['chat_id'] ?? '') === '' || strlen($fields['chat_id']) > 128) {
                    throw new ServiceConfigException('invalid_input');
                }
                if ($secret === '' && !$hasStoredSecret) {
                    throw new ServiceConfigException('secret_required');
                }
                if ($secret !== '' && !NotificationEndpoint::validToken($secret)) {
                    throw new ServiceConfigException('invalid_secret');
                }
            })(),
            'pushover' => (static function () use ($fields, $secret, $hasStoredSecret): void {
                if (($fields['user_key'] ?? '') === '' || strlen($fields['user_key']) > 128) {
                    throw new ServiceConfigException('invalid_input');
                }
                if ($secret === '' && !$hasStoredSecret) {
                    throw new ServiceConfigException('secret_required');
                }
                if ($secret !== '' && !NotificationEndpoint::validToken($secret)) {
                    throw new ServiceConfigException('invalid_secret');
                }
            })(),
            'discord' => (static function () use ($secret, $hasStoredSecret): void {
                if ($secret === '' && !$hasStoredSecret) {
                    throw new ServiceConfigException('secret_required');
                }
                if ($secret !== '' && !NotificationEndpoint::validUrl($secret)) {
                    throw new ServiceConfigException('invalid_url');
                }
            })(),
            'ntfy' => (static function () use ($fields, $secret): void {
                if (NotificationEndpoint::baseUrl($fields['url'] ?? '') === null) {
                    throw new ServiceConfigException('invalid_url');
                }
                if (!self::validNtfyTopic($fields['topic'] ?? '')) {
                    throw new ServiceConfigException('invalid_topic');
                }
                if ($secret !== '' && !NotificationEndpoint::validToken($secret)) {
                    throw new ServiceConfigException('invalid_secret');
                }
            })(),
            'gotify' => (static function () use ($fields, $secret, $hasStoredSecret): void {
                if (NotificationEndpoint::baseUrl($fields['url'] ?? '') === null) {
                    throw new ServiceConfigException('invalid_url');
                }
                if ($secret === '' && !$hasStoredSecret) {
                    throw new ServiceConfigException('secret_required');
                }
                if ($secret !== '' && !NotificationEndpoint::validToken($secret)) {
                    throw new ServiceConfigException('invalid_secret');
                }
            })(),
            default => throw new ServiceConfigException('invalid_channel'),
        };
    }

    /** @param array<string, string> $fields */
    private static function validateOptionalValues(string $channel, array $fields, #[\SensitiveParameter] string $secret): void
    {
        if (in_array($channel, ['ntfy', 'gotify'], true) && ($fields['url'] ?? '') !== '' && NotificationEndpoint::baseUrl($fields['url']) === null) {
            throw new ServiceConfigException('invalid_url');
        }
        if ($channel === 'ntfy' && ($fields['topic'] ?? '') !== '' && !self::validNtfyTopic($fields['topic'])) {
            throw new ServiceConfigException('invalid_topic');
        }
        if ($channel === 'discord' && $secret !== '' && !NotificationEndpoint::validUrl($secret)) {
            throw new ServiceConfigException('invalid_url');
        }
        if ($channel !== 'discord' && $secret !== '' && !NotificationEndpoint::validToken($secret)) {
            throw new ServiceConfigException('invalid_secret');
        }
    }

    /**
     * Prevents sending a stored/.env secret to a different server URL during a test.
     *
     * @param array<string, string> $candidateFields
     * @param array<string, string> $existingFields
     */
    private static function canReuseSecretForTest(string $channel, array $candidateFields, array $existingFields): bool
    {
        if (in_array($channel, ['ntfy', 'gotify'], true)) {
            $a = NotificationEndpoint::baseUrl($candidateFields['url'] ?? '');
            $b = NotificationEndpoint::baseUrl($existingFields['url'] ?? '');
            return $a !== null && $b !== null && $a === $b;
        }

        return true;
    }

    private static function validNtfyTopic(string $topic): bool
    {
        return preg_match('/\A[-_A-Za-z0-9]{1,64}\z/', $topic) === 1
            && !in_array($topic, self::RESERVED_NTFY_TOPICS, true);
    }

    /** @param ChannelRuntimeConfig $config */
    private static function safeSummary(string $channel, array $config): string
    {
        if ($config['source'] === 'unconfigured') {
            return '';
        }

        return match ($channel) {
            'telegram' => ($config['fields']['chat_id'] ?? '') !== '' ? 'Chat ' . $config['fields']['chat_id'] : '',
            'pushover' => ($config['fields']['user_key'] ?? '') !== '' ? substr($config['fields']['user_key'], 0, 4) . '••••' : '',
            'discord' => '',
            'ntfy' => self::hostAndTopic($config['fields']['url'] ?? '', $config['fields']['topic'] ?? ''),
            'gotify' => self::hostOnly($config['fields']['url'] ?? ''),
            default => '',
        };
    }

    private static function hostOnly(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? $host : '';
    }

    private static function hostAndTopic(string $url, string $topic): string
    {
        $host = self::hostOnly($url);
        if ($host !== '' && $topic !== '') {
            return $host . ' / ' . $topic;
        }

        return $host !== '' ? $host : $topic;
    }
}
