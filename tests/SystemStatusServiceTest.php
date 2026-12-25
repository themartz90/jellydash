<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Health\StatusService;
use Mk\Framework\Notifications\NotificationRouting;
use PHPUnit\Framework\TestCase;

final class SystemStatusServiceTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach ([
            'JELLYFIN_URL' => 'http://fixture.invalid', 'JELLYFIN_API_TOKEN' => 'private-token',
            'JELLYFIN_API_KEY' => '', 'JELLYSEER_URL' => '', 'JELLYSEER_API_TOKEN' => '',
            'VAPID_PUBLIC_KEY' => '', 'VAPID_PRIVATE_KEY' => '', 'TELEGRAM_BOT_TOKEN' => '',
            'TELEGRAM_CHAT_ID' => '', 'DISCORD_WEBHOOK_URL' => '', 'PUSHOVER_APP_TOKEN' => '',
            'PUSHOVER_USER_KEY' => '', 'PUSH_ENABLED' => 'true', 'SEERR_NOTIFY_ENABLED' => 'true',
            'POLLER_ENABLED' => 'true', 'POLL_INTERVAL' => '30', 'SEERR_POLL_INTERVAL' => '120',
            'LIBRARIES_CACHE_TTL' => '300',
            'NTFY_URL' => '', 'NTFY_TOPIC' => '', 'NTFY_TOKEN' => '',
            'GOTIFY_URL' => '', 'GOTIFY_APP_TOKEN' => '',
            'APP_URL' => '',
        ] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testIdleSuccessAndDisabledIntegrationsNeedNoNetworkOrQueueReads(): void
    {
        $service = new StatusService(
            fn (): array => ['history' => $this->success(), 'libraries' => $this->success()],
            static function (): never {
                throw new RuntimeException('Disabled queues must not be read.');
            },
            static function (): never {
                throw new RuntimeException('Disabled Web Push must not be read.');
            },
        );
        $result = $service->snapshot(1000);
        self::assertSame('healthy', $result['state']);
        self::assertSame('healthy', $result['components'][0]['state']);
        self::assertSame('disabled', $result['components'][1]['state']);
        self::assertSame(990, $result['components'][0]['last_success_at']);
    }

    public function testNeverRunIsUnknownAndPausedDockerWorkersAreDisabled(): void
    {
        self::assertSame('unknown', $this->history([])['state']);
        putenv('POLLER_ENABLED=false');
        self::assertSame('disabled', $this->history([])['state']);
        putenv('POLLER_ENABLED=invalid');
        self::assertSame('disabled', $this->history([])['state']);
        putenv('POLLER_ENABLED=1');
        self::assertSame('unknown', $this->history([])['state']);
        putenv('POLLER_ENABLED=false');
        self::assertSame('healthy', $this->history($this->success())['state'], 'External scheduling can still run workers.');
    }

    public function testFreshnessUsesTheConfiguredWorkerInterval(): void
    {
        $row = $this->success(800);
        self::assertSame('delayed', $this->history($row)['state']);
        putenv('POLL_INTERVAL=120');
        self::assertSame(120, $this->history($row)['interval_seconds']);
        self::assertStringContainsString('POLL_INTERVAL', $this->history($row)['message']);
        putenv('POLL_INTERVAL=0');
        self::assertSame('delayed', $this->history($row)['state']);
    }

    public function testAHealthyWorkerCannotClaimReliableMeasurementAtTheSampleGapLimit(): void
    {
        $healthy = $this->history($this->success());
        self::assertSame('healthy', $healthy['state']);
        putenv('POLL_INTERVAL=120');
        $warning = $this->history($this->success());
        self::assertSame('delayed', $warning['state']);
        self::assertSame(990, $warning['last_success_at']);
        self::assertStringContainsString('measured watch time', $warning['message']);
        self::assertStringNotContainsString('private-token', $warning['message']);
    }

    public function testRunningStalledFailedRecoveredAndFutureClockStates(): void
    {
        self::assertSame('checking', $this->history(['status' => 'running', 'last_started_at' => 990])['state']);
        self::assertSame('delayed', $this->history(['status' => 'running', 'last_started_at' => 800])['state']);
        self::assertSame('failed', $this->history(['status' => 'failed', 'last_finished_at' => 990, 'last_success_at' => 700])['state']);
        self::assertSame('healthy', $this->history($this->success())['state']);
        self::assertSame('unknown', $this->history($this->success(1200))['state']);
        self::assertSame('unknown', $this->history(['status' => 'success', 'last_started_at' => 990, 'last_finished_at' => 950, 'last_success_at' => 950])['state']);
    }

    public function testIncompleteServiceSetupDoesNotLookHealthy(): void
    {
        putenv('JELLYFIN_API_TOKEN=');
        self::assertSame('failed', $this->history($this->success())['state']);
        putenv('JELLYFIN_API_KEY=legacy-token');
        self::assertSame('healthy', $this->history($this->success())['state']);
    }

    public function testHistoryDeferralReportsEachKnownPhaseSeparately(): void
    {
        $row = ['status' => 'deferred', 'last_finished_at' => 990, 'last_success_at' => 700];
        $drain = $this->history($row + ['error_code' => 'history_drain_deferred']);
        self::assertSame('delayed', $drain['state']);
        self::assertStringContainsString('was captured', $drain['message']);
        self::assertSame(700, $drain['last_success_at']);
        $capture = $this->history($row + ['error_code' => 'history_capture_busy']);
        self::assertSame('delayed', $capture['state']);
        self::assertStringContainsString('before this check could capture', $capture['message']);
        $classification = $this->history($row + ['error_code' => 'history_classification_deferred']);
        self::assertSame('delayed', $classification['state']);
        self::assertSame('Playback was recorded in History. Theme classification was deferred.', $classification['message']);
        $unknown = $this->history($row + ['error_code' => 'history_busy']);
        self::assertSame('History was busy during the last check. The next check will try again.', $unknown['message']);
    }

    public function testRetryBackoffAndExpiredClaimsAreVisible(): void
    {
        putenv('DISCORD_WEBHOOK_URL=https://private.invalid/secret');
        foreach ([['pending_retries' => 2, 'in_flight' => 0, 'stalled' => 0], ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 1]] as $queue) {
            $service = new StatusService(fn (): array => ['playback_notifications' => $this->success()], static fn (): array => $queue);
            $result = $service->snapshot(1000);
            self::assertSame('attention', $result['state']);
            self::assertSame('delayed', $result['components'][3]['state']);
        }
    }

    public function testQueuedRetriesDoNotHideAnActiveDeliveryAttempt(): void
    {
        putenv('DISCORD_WEBHOOK_URL=https://private.invalid/secret');
        $rows = ['playback_notifications' => ['status' => 'running', 'last_started_at' => 990]];
        $service = new StatusService(
            static fn (): array => $rows,
            static fn (): array => ['pending_retries' => 2, 'in_flight' => 1, 'stalled' => 0],
        );

        $component = $service->snapshot(1000)['components'][3];
        self::assertSame('checking', $component['state']);
        self::assertSame('A delivery attempt is running. 2 retries are queued.', $component['message']);
        self::assertSame(2, $component['pending_retries']);
        self::assertSame(1, $component['in_flight']);
    }

    public function testLastDeliveryFailureSurvivesAnIdleWorkerCheck(): void
    {
        putenv('DISCORD_WEBHOOK_URL=https://private.invalid/secret');
        $rows = ['playback_notifications' => $this->success(), 'playback_delivery' => ['status' => 'failed', 'last_finished_at' => 700]];
        $service = new StatusService(static fn (): array => $rows, static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0]);
        self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
        $rows['playback_delivery'] = $this->success();
        $service = new StatusService(static fn (): array => $rows, static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0]);
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
    }

    public function testWebPushWithoutSubscribersDoesNotClaimDeliveryHealth(): void
    {
        putenv('VAPID_PUBLIC_KEY=fixture-public');
        putenv('VAPID_PRIVATE_KEY=fixture-private');
        $service = new StatusService(fn (): array => ['playback_notifications' => $this->success()], null, static fn (): int => 0);
        self::assertSame('unknown', $service->snapshot(1000)['components'][3]['state']);
    }

    public function testPartialNotificationSettingsNeedAttentionEvenWithAnotherConfiguredChannel(): void
    {
        putenv('TELEGRAM_BOT_TOKEN=fixture-token');
        $service = new StatusService(fn (): array => ['playback_notifications' => $this->success()], static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0]);
        self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
        putenv('DISCORD_WEBHOOK_URL=https://fixture.invalid/secret');
        self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
        putenv('TELEGRAM_CHAT_ID=fixture-chat');
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
    }

    public function testPlaybackHealthOnlyConsidersItsSelectedDestinations(): void
    {
        putenv('TELEGRAM_BOT_TOKEN=fixture-token');
        putenv('TELEGRAM_CHAT_ID=fixture-chat');
        putenv('DISCORD_WEBHOOK_URL=file:///invalid');
        $service = new StatusService(fn (): array => ['playback_notifications' => $this->success()],
            static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0]);
        $old = AppSettings::get(NotificationRouting::KEY);
        try {
            $set = static function (array $playback): void {
                AppSettings::set(NotificationRouting::KEY, NotificationRouting::fromForm([
                    'playback_delay' => '15', 'availability_delay' => '300', 'routing_complete' => '1',
                    'routes' => ['playback' => $playback, 'seerr' => ['discord']],
                ])->encode());
            };
            $set(['telegram']);
            self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
            $set(['discord']);
            $component = $service->snapshot(1000)['components'][3];
            self::assertSame('failed', $component['state']);
            self::assertStringContainsString('Discord', $component['message']);
            $set([]);
            $component = $service->snapshot(1000)['components'][3];
            self::assertSame('disabled', $component['state']);
            self::assertSame('No destination is selected for this alert.', $component['message']);
            $set(['ntfy']);
            $component = $service->snapshot(1000)['components'][3];
            self::assertSame('disabled', $component['state']);
            self::assertSame('None of the selected destinations are configured.', $component['message']);
            AppSettings::set(NotificationRouting::KEY, '{');
            self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
        } finally {
            AppSettings::set(NotificationRouting::KEY, $old);
        }
    }

    public function testConfigurationWarningNamesOnlyAffectedProvidersAndClearsWhenRemoved(): void
    {
        putenv('GOTIFY_URL=https://gotify.fixture.invalid');
        putenv('GOTIFY_APP_TOKEN=private-gotify-token');
        putenv('NTFY_TOKEN=leftover-private-token');
        $service = new StatusService(
            fn (): array => ['playback_notifications' => $this->success(), 'playback_delivery' => $this->success()],
            static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0],
        );
        $component = $service->snapshot(1000)['components'][3];
        self::assertSame('failed', $component['state']);
        self::assertSame(990, $component['last_success_at']);
        self::assertSame('Incomplete or invalid notification settings: ntfy. Complete these settings or clear them if unused.', $component['message']);

        putenv('TELEGRAM_BOT_TOKEN=private-telegram-token');
        putenv('PUSHOVER_USER_KEY=private-pushover-key');
        putenv('VAPID_PUBLIC_KEY=private-public-key');
        $result = $service->snapshot(1000);
        self::assertStringContainsString('ntfy, Web Push, Telegram, Pushover.', $result['components'][3]['message']);
        self::assertStringNotContainsString('private-', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('fixture.invalid', json_encode($result, JSON_THROW_ON_ERROR));
        foreach (['NTFY_TOKEN', 'TELEGRAM_BOT_TOKEN', 'PUSHOVER_USER_KEY', 'VAPID_PUBLIC_KEY'] as $key) {
            putenv($key . '=');
        }
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
    }

    public function testInvalidDiscordAndAppUrlAreNamedWithoutTheirValues(): void
    {
        putenv('DISCORD_WEBHOOK_URL=private-webhook.invalid/secret');
        putenv('APP_URL=private-dashboard.invalid');
        putenv('PUSHOVER_APP_TOKEN=private-app-token');
        putenv('PUSHOVER_USER_KEY=private-user-key');
        $service = new StatusService(
            fn (): array => ['playback_notifications' => $this->success()],
            static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0],
        );

        $component = $service->snapshot(1000)['components'][3];
        self::assertSame('failed', $component['state']);
        self::assertStringContainsString('Discord', $component['message']);
        self::assertStringContainsString('APP_URL', $component['message']);
        self::assertStringNotContainsString('private-', json_encode($service->snapshot(1000), JSON_THROW_ON_ERROR));

        putenv('DISCORD_WEBHOOK_URL=');
        putenv('APP_URL=');
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
    }

    public function testInvalidGotifySettingsAreNamedAlongsideWorkingNtfy(): void
    {
        putenv('NTFY_URL=https://ntfy.fixture.invalid');
        putenv('NTFY_TOPIC=fixture-topic');
        putenv('GOTIFY_APP_TOKEN=leftover-private-token');
        $service = new StatusService(
            fn (): array => ['playback_notifications' => $this->success()],
            static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0],
        );
        self::assertSame('Incomplete or invalid notification settings: Gotify. Complete these settings or clear them if unused.', $service->snapshot(1000)['components'][3]['message']);
    }

    public function testExportUsesAnAllowlistAndDoesNotExposeSecretsOrRawErrors(): void
    {
        $row = $this->success() + ['token' => 'lease-secret', 'error_code' => 'https://private.invalid/token', 'username' => 'private-person', 'item_title' => 'private-title'];
        $result = (new StatusService(static fn (): array => ['history' => $row, 'unknown-private-component' => $row]))->snapshot(1000);
        $json = json_encode($result, JSON_THROW_ON_ERROR);
        foreach (['fixture.invalid', 'private-token', 'lease-secret', 'private.invalid', 'private-person', 'private-title', 'unknown-private-component'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        self::assertSame(['id', 'state', 'last_attempt_at', 'last_success_at', 'interval_seconds'], array_keys($result['diagnostics']['components'][0]));
    }

    public function testSelfHostedChannelsAreRecognizedWithoutSubscriptionOrNetworkProbes(): void
    {
        $service = new StatusService(
            fn (): array => ['playback_notifications' => $this->success()],
            static fn (): array => ['pending_retries' => 0, 'in_flight' => 0, 'stalled' => 0],
            static function (): never {
                throw new RuntimeException('No Web Push subscription read expected.');
            },
        );
        putenv('NTFY_URL=https://private-notify.invalid');
        self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
        putenv('NTFY_TOPIC=private-topic');
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
        putenv('NTFY_TOKEN=private-token');
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
        putenv('GOTIFY_APP_TOKEN=private-app-token');
        self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
        putenv('GOTIFY_URL=http://gotify:80');
        self::assertSame('healthy', $service->snapshot(1000)['components'][3]['state']);
        foreach (['NTFY_URL', 'NTFY_TOPIC', 'NTFY_TOKEN'] as $key) {
            putenv($key . '=');
        }
        $result = $service->snapshot(1000);
        self::assertSame('healthy', $result['components'][3]['state']);
        self::assertStringNotContainsString('private-', json_encode($result));
        putenv('GOTIFY_URL=file:///tmp/no');
        self::assertSame('failed', $service->snapshot(1000)['components'][3]['state']);
    }

    /** @return array<string, mixed> */
    private function success(int $epoch = 990): array
    {
        return ['status' => 'success', 'last_started_at' => $epoch - 1, 'last_finished_at' => $epoch, 'last_success_at' => $epoch];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function history(array $row): array
    {
        return (new StatusService(static fn (): array => $row === [] ? [] : ['history' => $row]))->snapshot(1000)['components'][0];
    }
}
