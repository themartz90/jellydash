<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Health\StatusService;
use Mk\Framework\Http\RemoteRequestException;
use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Integrations\ServiceConfigException;
use Mk\Framework\Integrations\ServiceConfigRepository;
use Mk\Framework\Jellyseerr\JellyseerrClient;
use Mk\Framework\Jellyseerr\SeerrConfigService;
use Mk\Framework\Notifications\DiscordChannel;
use Mk\Framework\Notifications\GotifyChannel;
use Mk\Framework\Notifications\NotificationChannelConfigService;
use Mk\Framework\Notifications\NotificationDispatcher;
use Mk\Framework\Notifications\NtfyChannel;
use Mk\Framework\Notifications\PushoverChannel;
use Mk\Framework\Notifications\TelegramChannel;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class ServiceIntegrationsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    /** @var list<string> */
    private const MANAGED_ENV_KEYS = [
        'JELLYSEER_URL',
        'JELLYSEER_API_TOKEN',
        'JELLYSEER_VERIFY_SSL',
        'TELEGRAM_BOT_TOKEN',
        'TELEGRAM_CHAT_ID',
        'PUSHOVER_APP_TOKEN',
        'PUSHOVER_USER_KEY',
        'DISCORD_WEBHOOK_URL',
        'NTFY_URL',
        'NTFY_TOPIC',
        'NTFY_TOKEN',
        'GOTIFY_URL',
        'GOTIFY_APP_TOKEN',
        'APP_URL',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::MANAGED_ENV_KEYS as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
            putenv($key);
        }
        $db = Container::db();
        ServiceConfigRepository::ensureSchema($db);
        $db->getDibi()->delete('service_integrations')->execute();
        ServiceConfigRepository::invalidateCache();
    }

    protected function tearDown(): void
    {
        try {
            $db = Container::db();
            ServiceConfigRepository::ensureSchema($db);
            $db->getDibi()->delete('service_integrations')->execute();
            ServiceConfigRepository::invalidateCache();
        } catch (\Throwable) {
        }
        foreach (self::MANAGED_ENV_KEYS as $key) {
            $value = $this->savedEnv[$key] ?? null;
            if ($value === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        parent::tearDown();
    }

    public function testSeerrEnvironmentFallbackOverrideDisableAndRestore(): void
    {
        $_ENV['JELLYSEER_URL'] = 'https://env-seerr.example.com';
        $_ENV['JELLYSEER_API_TOKEN'] = 'env-secret-token-123';
        $_ENV['JELLYSEER_VERIFY_SSL'] = 'true';

        $probed = [];
        $service = new SeerrConfigService(probe: static function (string $url, string $key, bool $verifySsl) use (&$probed): ?string {
            $probed[] = [$url, $key, $verifySsl];
            return '3.5.2';
        });

        // 1. Environment fallback works untouched and never leaks secret in present().
        $envPresented = $service->present();
        self::assertSame('environment', $envPresented['source']);
        self::assertSame('active', $envPresented['status']);
        self::assertTrue($envPresented['configured']);
        self::assertSame('https://env-seerr.example.com', $envPresented['url']);
        self::assertTrue($envPresented['has_secret']);
        self::assertFalse($envPresented['can_restore_environment']);
        self::assertStringNotContainsString('env-secret-token-123', json_encode($envPresented, JSON_THROW_ON_ERROR));

        $client = new JellyseerrClient();
        self::assertTrue($client->isConfigured());

        // 2. Testing same URL reuses .env secret; testing a different URL refuses to send .env secret.
        $testOk = $service->test('https://env-seerr.example.com', '', true, 0);
        self::assertSame('3.5.2', $testOk['version']);
        self::assertSame([['https://env-seerr.example.com', 'env-secret-token-123', true]], $probed);

        try {
            $service->test('https://other-host.example.com', '', true, 0);
            self::fail('Expected secret_required when testing a different URL without entering a key.');
        } catch (ServiceConfigException $e) {
            self::assertSame('secret_required', $e->reason);
        }

        // 3. First DB save refuses to silently import the .env secret.
        try {
            $service->save(true, 'https://db-seerr.example.com', '', true, 0);
            self::fail('Expected secret_required on first database save without explicit key.');
        } catch (ServiceConfigException $e) {
            self::assertSame('secret_required', $e->reason);
        }

        // 4. Explicit DB override wins over .env and keeps saved secret on subsequent edits.
        $saved = $service->save(true, 'https://db-seerr.example.com/', 'db-secret-key-456', false, 0);
        self::assertSame('database', $saved['source']);
        self::assertSame('active', $saved['status']);
        self::assertSame('https://db-seerr.example.com', $saved['url']);
        self::assertFalse($saved['verify_ssl']);
        self::assertTrue($saved['can_restore_environment']);
        self::assertSame(1, $saved['revision']);
        self::assertStringNotContainsString('db-secret-key-456', json_encode($saved, JSON_THROW_ON_ERROR));

        $runtime = SeerrConfigService::runtimeConfig();
        self::assertSame('https://db-seerr.example.com', $runtime['url']);
        self::assertSame('db-secret-key-456', $runtime['api_key']);
        self::assertFalse($runtime['verify_ssl']);

        // Updating without retyping secret preserves saved DB secret.
        $updated = $service->save(true, 'https://db-seerr.example.com', '', true, 1);
        self::assertSame(2, $updated['revision']);
        self::assertSame('db-secret-key-456', SeerrConfigService::runtimeConfig()['api_key']);
        self::assertTrue(SeerrConfigService::runtimeConfig()['verify_ssl']);

        // 5. Explicit disable overrides .env and hides Seerr from runtime client.
        $disabled = $service->save(false, 'https://db-seerr.example.com', '', true, 2);
        self::assertSame('disabled', $disabled['status']);
        self::assertFalse($disabled['configured']);
        self::assertFalse((new JellyseerrClient())->isConfigured());

        // 6. Optimistic revision mismatch fails cleanly.
        try {
            $service->remove(2);
            self::fail('Expected conflict for stale revision.');
        } catch (ServiceConfigException $e) {
            self::assertSame('conflict', $e->reason);
        }

        // 7. Removing override falls back to .env immediately.
        $restored = $service->remove(3);
        self::assertSame('environment', $restored['source']);
        self::assertTrue($restored['configured']);
        self::assertTrue((new JellyseerrClient())->isConfigured());
    }

    public function testSeerrProbeMapsAuthFailuresCleanly(): void
    {
        $service = new SeerrConfigService(probe: static function (): ?string {
            throw new RemoteRequestException('Unauthorized', 401);
        });

        try {
            $service->test('https://seerr.example.com', 'bad-key', true, 0);
            self::fail('Expected authentication_failed.');
        } catch (ServiceConfigException $e) {
            self::assertSame('authentication_failed', $e->reason);
        }
    }

    public function testNotificationChannelsPrecedenceDeliverySecretsAndAppUrl(): void
    {
        $_ENV['TELEGRAM_BOT_TOKEN'] = 'env-tg-token';
        $_ENV['TELEGRAM_CHAT_ID'] = '111222';
        $_ENV['DISCORD_WEBHOOK_URL'] = 'https://discord.com/api/webhooks/123/env-discord-secret';
        $_ENV['APP_URL'] = 'https://env-dash.example.com';

        $tested = [];
        $service = new NotificationChannelConfigService(
            testDeliverer: static function (string $channel, array $fields, string $secret, array $notification) use (&$tested): bool {
                $tested[] = [$channel, $fields, $secret, $notification['absolute_url'] ?? ''];
                return true;
            },
        );

        // 1. Environment channels are active, Discord secret is never exposed in presentAll().
        $all = $service->presentAll();
        self::assertSame(2, $all['active_count']);
        $jsonAll = json_encode($all, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('env-tg-token', $jsonAll);
        self::assertStringNotContainsString('env-discord-secret', $jsonAll);
        self::assertSame('environment', $all['app_url']['source']);
        self::assertSame('https://env-dash.example.com', $all['app_url']['url']);

        // 2. Database override for Telegram replaces .env and uses DB values in TelegramChannel::send().
        $tgSaved = $service->saveChannel('telegram', true, ['chat_id' => '999888'], 'db-tg-token', false, 0);
        self::assertSame('database', $tgSaved['source']);
        self::assertTrue($tgSaved['can_restore_environment']);

        $sentUrl = '';
        $sentForm = [];
        $tgChannel = new TelegramChannel(static function (string $url, array $form) use (&$sentUrl, &$sentForm): array {
            $sentUrl = $url;
            $sentForm = $form;
            return ['status' => 200, 'body' => '{"ok":true}'];
        });
        self::assertTrue($tgChannel->isConfigured());
        self::assertTrue($tgChannel->send(['title' => 'Hi', 'body' => 'Playing']));
        self::assertSame('https://api.telegram.org/botdb-tg-token/sendMessage', $sentUrl);
        self::assertSame('999888', $sentForm['chat_id']);

        // 3. Explicit disable on Discord turns off .env Discord channel.
        $service->saveChannel('discord', false, [], '', false, 0);
        self::assertFalse((new DiscordChannel())->isConfigured());

        // 4. ntfy supports optional token, clearing saved token, and blocks SSRF secret reuse on URL change.
        $ntfy = $service->saveChannel('ntfy', true, ['url' => 'https://ntfy.example.com', 'topic' => 'jellydash'], 'ntfy-secret-1', false, 0);
        self::assertTrue($ntfy['configured']);
        self::assertTrue($ntfy['has_secret']);
        self::assertTrue((new NtfyChannel())->isConfigured());

        // Test with same URL reuses saved DB token; test with changed URL does NOT send saved token.
        $service->testChannel('ntfy', ['url' => 'https://ntfy.example.com', 'topic' => 'jellydash'], '', false, 1);
        $service->testChannel('ntfy', ['url' => 'https://other-ntfy.example.com', 'topic' => 'jellydash'], '', false, 1);
        self::assertSame('ntfy-secret-1', $tested[0][2]);
        self::assertSame('', $tested[1][2]);
        self::assertSame('https://env-dash.example.com/settings?section=notifications#settings-notifications', $tested[0][3]);

        // Clearing optional ntfy token keeps ntfy active with empty secret.
        $ntfyCleared = $service->saveChannel('ntfy', true, ['url' => 'https://ntfy.example.com', 'topic' => 'jellydash'], '', true, 1);
        self::assertTrue($ntfyCleared['configured']);
        self::assertFalse($ntfyCleared['has_secret']);

        // 5. Gotify and Pushover save and resolve cleanly.
        $service->saveChannel('gotify', true, ['url' => 'https://gotify.example.com'], 'gotify-key', false, 0);
        self::assertTrue((new GotifyChannel())->isConfigured());
        $service->saveChannel('pushover', true, ['user_key' => 'u-key-1234'], 'p-app-token', false, 0);
        self::assertTrue((new PushoverChannel())->isConfigured());

        // 6. APP_URL DB override takes precedence in NotificationDispatcher::withAbsoluteUrl().
        $appSaved = $service->saveAppUrl('https://db-dash.example.com/', 0);
        self::assertSame('database', $appSaved['source']);
        self::assertSame('https://db-dash.example.com', $appSaved['url']);
        self::assertTrue($appSaved['can_restore_environment']);

        $capturedBody = '';
        $dispatcher = new NotificationDispatcher(
            channels: [
                new TelegramChannel(static function (string $url, array $form) use (&$capturedBody): array {
                    $capturedBody = (string) ($form['text'] ?? '');
                    return ['status' => 200, 'body' => '{"ok":true}'];
                }),
            ],
        );
        self::assertSame(1, $dispatcher->send(['title' => 'Now Playing', 'body' => 'Dune', 'url' => '/now-playing']));
        self::assertStringContainsString('https://db-dash.example.com/now-playing', $capturedBody);

        // 7. StatusService recognizes database-configured channels without false incomplete errors.
        $status = (new StatusService(
            readWorkers: static fn (): array => [],
            readQueue: static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0],
            countSubscriptions: static fn (): int => 0,
            readDownloads: static fn (): array => ['configured' => false, 'connections' => [], 'partial' => false],
        ))->snapshot();
        $playback = null;
        foreach ($status['components'] as $component) {
            if ($component['id'] === 'playback_notifications') {
                $playback = $component;
                break;
            }
        }
        self::assertNotNull($playback);
        self::assertNotSame('failed', $playback['state']);

        // 8. Removing APP_URL and Discord overrides restores .env cleanly.
        $appRestored = $service->removeAppUrl(1);
        self::assertSame('environment', $appRestored['source']);
        $discordRestored = $service->removeChannel('discord', 1);
        self::assertSame('environment', $discordRestored['source']);
        self::assertTrue((new DiscordChannel())->isConfigured());
    }

    public function testSettingsTemplatesRenderCleanlyWithoutExposingSecrets(): void
    {
        $seerrService = new SeerrConfigService();
        $seerrService->save(true, 'https://seerr.internal', 'super-secret-seerr-key', true, 0);

        $notifyService = new NotificationChannelConfigService();
        $notifyService->saveChannel('discord', true, [], 'https://discord.com/api/webhooks/1/super-secret-discord', false, 0);
        $notifyService->saveChannel('telegram', true, ['chat_id' => '555'], 'super-secret-telegram', false, 0);

        $catalog = new Catalog(ROOT_DIR . '/locales');
        $translator = new Translator($catalog, 'en', date_default_timezone_get());
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));

        $seerrHtml = $twig->render('settings/_seerr_connection.twig', [
            'ui_locale' => 'en',
            'csrf_token' => 'test-csrf',
            'seerr_connection' => $seerrService->present(),
            'seerr_management' => true,
            'seerr_file_removal' => false,
            'seerr_auth_enabled' => false,
        ]);
        self::assertStringContainsString('https://seerr.internal', $seerrHtml);
        self::assertStringContainsString('data-seerr-connection', $seerrHtml);
        self::assertStringNotContainsString('super-secret-seerr-key', $seerrHtml);

        $notifyHtml = $twig->render('settings/_notification_channels.twig', [
            'ui_locale' => 'en',
            'csrf_token' => 'test-csrf',
            'notification_channels' => $notifyService->presentAll(),
        ]);
        self::assertStringContainsString('data-notification-channels', $notifyHtml);
        self::assertStringContainsString('2 active', $notifyHtml);
        self::assertStringContainsString('Chat 555', $notifyHtml);
        self::assertStringNotContainsString('super-secret-discord', $notifyHtml);
        self::assertStringNotContainsString('super-secret-telegram', $notifyHtml);
    }
}
