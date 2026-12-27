<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Notifications\DigestNotifier;
use Mk\Framework\Notifications\HighLoadNotifier;
use Mk\Framework\Notifications\NotificationChannel;
use Mk\Framework\Notifications\NotificationDispatcher;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Notifications\NotificationRouting;
use Mk\Framework\Notifications\RecentlyAddedNotifier;
use Mk\Framework\Notifications\TaskFailedNotifier;
use Mk\Framework\Push\WebPushSender;
use PHPUnit\Framework\TestCase;

final class AdditionalNotificationTriggersTest extends TestCase
{
    private JellyfinConnection $server;
    /** @var list<array<string, mixed>> */
    private array $messages = [];
    private NotificationDispatcher $dispatcher;
    private string|false $oldPush;
    private string|false $oldTz;
    /** @var array<string, ?string> */
    private array $oldSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new JellyfinConnection(
            'database',
            'https://jellyfin.invalid',
            'test-token',
            true,
            1,
            'p5-test',
            boundServerId: 'bound-p5',
            id: 'p5-server-' . bin2hex(random_bytes(4)),
            name: 'Home',
        );
        $this->messages = [];
        $channel = new class ($this->messages) implements NotificationChannel {
            /** @param list<array<string, mixed>> $messages */
            public function __construct(private array &$messages) {}
            public function name(): string { return 'telegram'; }
            public function isConfigured(): bool { return true; }
            public function send(array $notification): bool
            {
                $this->messages[] = $notification;
                return true;
            }
        };
        $this->dispatcher = new NotificationDispatcher(new WebPushSender(null, null), null, [$channel]);

        $this->oldPush = getenv('PUSH_ENABLED');
        $this->oldTz = getenv('APP_TIMEZONE');
        putenv('PUSH_ENABLED=true');
        putenv('APP_TIMEZONE=UTC');
        $_ENV['APP_TIMEZONE'] = 'UTC';

        foreach ([
            NotificationRouting::KEY,
            NotificationPreferences::KEY_QUIET_ENABLED,
            NotificationPreferences::KEY_QUIET_START,
            NotificationPreferences::KEY_QUIET_END,
            NotificationPreferences::KEY_HIGH_LOAD_STREAMS,
            NotificationPreferences::KEY_HIGH_LOAD_TRANSCODES,
            NotificationPreferences::KEY_HIGH_LOAD_COOLDOWN,
            NotificationPreferences::KEY_DIGEST_FREQUENCY,
            NotificationPreferences::KEY_DIGEST_DAY,
            NotificationPreferences::KEY_DIGEST_HOUR,
            'push_ignore_libraries',
            RecentlyAddedNotifier::stateKey($this->server->id),
            HighLoadNotifier::stateKey($this->server->id),
            TaskFailedNotifier::stateKey($this->server->id),
            DigestNotifier::stateKey($this->server->id),
        ] as $key) {
            $this->oldSettings[$key] = AppSettings::get($key);
            AppSettings::set($key, null);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->oldSettings as $key => $value) {
            AppSettings::set($key, $value);
        }
        putenv($this->oldPush === false ? 'PUSH_ENABLED' : 'PUSH_ENABLED=' . $this->oldPush);
        if ($this->oldTz === false) {
            putenv('APP_TIMEZONE');
            unset($_ENV['APP_TIMEZONE']);
        } else {
            putenv('APP_TIMEZONE=' . $this->oldTz);
            $_ENV['APP_TIMEZONE'] = $this->oldTz;
        }
        parent::tearDown();
    }

    public function testRoutingRemainsCompatibleWithLegacyFourEventJson(): void
    {
        $legacy = json_encode([
            'version' => 1,
            'playback_delay' => '30',
            'availability_delay' => '300',
            'routes' => [
                'playback' => ['telegram'],
                'seerr' => ['discord'],
                'unavailable' => [],
                'recovered' => [],
            ],
        ], JSON_THROW_ON_ERROR);
        AppSettings::set(NotificationRouting::KEY, $legacy);

        $rules = NotificationRouting::current();
        self::assertFalse($rules->invalid);
        self::assertSame(30, $rules->playbackDelay);
        self::assertTrue($rules->allows('playback', 'telegram'));
        self::assertFalse($rules->allows('recently_added', 'telegram'));
        self::assertFalse($rules->allows('high_load', 'telegram'));
        self::assertFalse($rules->allows('task_failed', 'telegram'));
        self::assertFalse($rules->allows('digest', 'telegram'));

        // New defaults stay OFF on fresh installs too.
        AppSettings::set(NotificationRouting::KEY, null);
        $defaults = NotificationRouting::current();
        self::assertTrue($defaults->allows('playback', 'telegram'));
        self::assertFalse($defaults->allows('recently_added', 'telegram'));
        self::assertFalse($defaults->allows('high_load', 'telegram'));
        self::assertFalse($defaults->allows('task_failed', 'telegram'));
        self::assertFalse($defaults->allows('digest', 'telegram'));
    }

    public function testRecentlyAddedSeedsQuietlyThenBatchesAndRespectsQuietHoursAndExclusions(): void
    {
        $this->routeEvents(['recently_added' => ['telegram']]);
        AppSettings::set('push_ignore_libraries', json_encode(['Kids'], JSON_THROW_ON_ERROR));

        $items = [
            ['detailsId' => 'm-1', 'title' => 'Arrival', 'meta' => 'Movie · 2016', 'library' => 'Movies', 'addedAt' => '2026-12-20T10:00:00Z'],
        ];
        $notifier = new RecentlyAddedNotifier($this->server, $this->dispatcher, itemLoader: function () use (&$items): array {
            return $items;
        });
        $now = new DateTimeImmutable('2026-12-27 12:00:00 UTC');

        // First run seeds existing items without alerting.
        self::assertSame(0, $notifier->dispatch($now));
        self::assertSame([], $this->messages);

        // Single new item sends one alert; ignored library item is skipped.
        $items[] = ['detailsId' => 'm-2', 'title' => 'Dune', 'meta' => 'Movie · 2021', 'library' => 'Movies', 'addedAt' => '2026-12-27T11:55:00Z'];
        $items[] = ['detailsId' => 'k-1', 'title' => 'Cartoons', 'meta' => 'Series', 'library' => 'Kids', 'addedAt' => '2026-12-27T11:56:00Z'];
        self::assertSame(1, $notifier->dispatch($now));
        self::assertCount(1, $this->messages);
        self::assertStringContainsString('Dune', (string) $this->messages[0]['title']);

        // Multiple new items batch into one message.
        $items[] = ['detailsId' => 'm-3', 'title' => 'Blade Runner', 'meta' => 'Movie', 'library' => 'Movies', 'addedAt' => '2026-12-27T12:05:00Z'];
        $items[] = ['detailsId' => 'm-4', 'title' => 'Solaris', 'meta' => 'Movie', 'library' => 'Movies', 'addedAt' => '2026-12-27T12:06:00Z'];
        $items[] = ['detailsId' => 'm-5', 'title' => 'Heat', 'meta' => 'Movie', 'library' => 'Movies', 'addedAt' => '2026-12-27T12:07:00Z'];
        $items[] = ['detailsId' => 'm-6', 'title' => 'Tenet', 'meta' => 'Movie', 'library' => 'Movies', 'addedAt' => '2026-12-27T12:08:00Z'];
        self::assertSame(1, $notifier->dispatch($now->modify('+10 minutes')));
        self::assertCount(2, $this->messages);
        self::assertStringContainsString('4', (string) $this->messages[1]['title']);
        self::assertStringContainsString('+1', (string) $this->messages[1]['body']);

        // Quiet hours advances seen silently so morning does not flood.
        AppSettings::set(NotificationPreferences::KEY_QUIET_ENABLED, '1');
        AppSettings::set(NotificationPreferences::KEY_QUIET_START, '23:00');
        AppSettings::set(NotificationPreferences::KEY_QUIET_END, '07:00');
        $items[] = ['detailsId' => 'm-7', 'title' => 'Night Film', 'meta' => 'Movie', 'library' => 'Movies', 'addedAt' => '2026-12-28T01:00:00Z'];
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2026-12-28 02:00:00 UTC')));
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2026-12-28 08:00:00 UTC')));
        self::assertCount(2, $this->messages);
    }

    public function testHighLoadAlertsWithCooldownAndRearmsAfterRecovery(): void
    {
        $this->routeEvents(['high_load' => ['telegram']]);
        AppSettings::set(NotificationPreferences::KEY_HIGH_LOAD_STREAMS, '4');
        AppSettings::set(NotificationPreferences::KEY_HIGH_LOAD_TRANSCODES, '2');
        AppSettings::set(NotificationPreferences::KEY_HIGH_LOAD_COOLDOWN, '1800');

        $load = ['streams' => 2, 'transcodes' => 1];
        $notifier = new HighLoadNotifier($this->server, $this->dispatcher, loadReader: function () use (&$load): array {
            return $load;
        });
        $t0 = new DateTimeImmutable('2026-12-27 14:00:00 UTC');

        self::assertSame(0, $notifier->dispatch($t0));

        // Cross transcode threshold.
        $load = ['streams' => 2, 'transcodes' => 2];
        self::assertSame(1, $notifier->dispatch($t0->modify('+1 minute')));
        self::assertCount(1, $this->messages);

        // Stays silent during cooldown even while load stays high.
        self::assertSame(0, $notifier->dispatch($t0->modify('+10 minutes')));

        // Drop below thresholds and re-spike inside cooldown: still silenced until cooldown elapses.
        $load = ['streams' => 1, 'transcodes' => 0];
        self::assertSame(0, $notifier->dispatch($t0->modify('+12 minutes')));
        $load = ['streams' => 5, 'transcodes' => 0];
        self::assertSame(0, $notifier->dispatch($t0->modify('+15 minutes')));

        // After cooldown elapses, next check alerts again.
        self::assertSame(1, $notifier->dispatch($t0->modify('+32 minutes')));
        self::assertCount(2, $this->messages);
    }

    public function testTaskFailedSeedsHistoricalFailuresAndAlertsOncePerNewRun(): void
    {
        $this->routeEvents(['task_failed' => ['telegram']]);
        $tasks = [
            ['id' => 't-1', 'name' => 'Scan Media Library', 'status' => 'Failed', 'ended_at' => 1700000100],
            ['id' => 't-2', 'name' => 'Clean Cache', 'status' => 'Completed', 'ended_at' => 1700000200],
        ];
        $notifier = new TaskFailedNotifier($this->server, $this->dispatcher, taskLoader: function () use (&$tasks): array {
            return $tasks;
        });
        $now = new DateTimeImmutable('2026-12-27 15:00:00 UTC');

        // Baseline seed sends nothing.
        self::assertSame(0, $notifier->dispatch($now));
        self::assertSame([], $this->messages);

        // Same failure again does not re-alert.
        self::assertSame(0, $notifier->dispatch($now->modify('+5 minutes')));

        // New failure alerts once.
        $tasks[] = ['id' => 't-3', 'name' => 'Refresh Guide', 'status' => 'Failed', 'ended_at' => 1700000900];
        self::assertSame(1, $notifier->dispatch($now->modify('+10 minutes')));
        self::assertSame(0, $notifier->dispatch($now->modify('+15 minutes')));
        self::assertCount(1, $this->messages);
        self::assertStringContainsString('Refresh Guide', (string) $this->messages[0]['title']);
    }

    public function testDigestSendsOncePerScheduledPeriodAndSkipsZeroPlayPeriods(): void
    {
        $this->routeEvents(['digest' => ['telegram']]);
        AppSettings::set(NotificationPreferences::KEY_DIGEST_FREQUENCY, 'weekly');
        AppSettings::set(NotificationPreferences::KEY_DIGEST_DAY, '1'); // Monday
        AppSettings::set(NotificationPreferences::KEY_DIGEST_HOUR, '9');

        $summary = ['plays' => 12, 'watch_seconds' => 14400, 'viewers' => 3, 'top_title' => 'Severance', 'url' => '/statistics?range=week'];
        $notifier = new DigestNotifier($this->server, $this->dispatcher, summaryLoader: function () use (&$summary): array {
            return $summary;
        });

        // Wrong day (Sunday) -> skip.
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2026-12-27 10:00:00 UTC')));
        // Monday before 09:00 -> skip.
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2026-12-28 08:30:00 UTC')));
        // Monday at 09:00 -> send once.
        self::assertSame(1, $notifier->dispatch(new DateTimeImmutable('2026-12-28 09:00:00 UTC')));
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2026-12-28 11:00:00 UTC')));
        self::assertCount(1, $this->messages);
        self::assertStringContainsString('Severance', (string) $this->messages[0]['body']);

        // Monthly zero-play period skips cleanly and records state so it does not retry.
        AppSettings::set(NotificationPreferences::KEY_DIGEST_FREQUENCY, 'monthly');
        $summary['plays'] = 0;
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2027-01-01 10:00:00 UTC')));
        self::assertCount(1, $this->messages);
        $summary['plays'] = 5;
        self::assertSame(0, $notifier->dispatch(new DateTimeImmutable('2027-01-01 11:00:00 UTC')));
    }

    /** @param array<string, list<string>> $routes */
    private function routeEvents(array $routes): void
    {
        AppSettings::set(NotificationRouting::KEY, NotificationRouting::fromForm([
            'routing_complete' => '1',
            'playback_delay' => '0',
            'availability_delay' => '300',
            'routes' => $routes,
        ])->encode());
    }
}
