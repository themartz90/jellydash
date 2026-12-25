<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Container;
use Mk\Framework\Health\StatusService;
use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyseerr\RequestNotifier;
use Mk\Framework\Jellyseerr\SeerrRequestRepository;
use Mk\Framework\Notifications\NotificationChannel;
use Mk\Framework\Notifications\NotificationDispatcher;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Push\PlaybackNotifier;
use Mk\Framework\Push\WebPushSender;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class NotificationPreferencesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    /** @var list<string> */
    private const ENV_KEYS = ['PUSH_ENABLED', 'SEERR_NOTIFY_ENABLED', 'APP_TIMEZONE', 'TZ'];

    /** @var list<string> */
    private const SETTING_KEYS = [
        NotificationPreferences::KEY_PLAYBACK_ENABLED,
        NotificationPreferences::KEY_SEERR_ENABLED,
        NotificationPreferences::KEY_QUIET_ENABLED,
        NotificationPreferences::KEY_QUIET_START,
        NotificationPreferences::KEY_QUIET_END,
        NotificationPreferences::KEY_QUIET_ALLOW_SEERR,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
            putenv($key);
        }
        $this->clearPreferenceRows();
    }

    protected function tearDown(): void
    {
        $this->clearPreferenceRows();
        foreach (self::ENV_KEYS as $key) {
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

    public function testQuietHoursWindowMathHandlesOvernightSameDayAndTimezones(): void
    {
        $_ENV['APP_TIMEZONE'] = 'UTC';
        AppSettings::set(NotificationPreferences::KEY_QUIET_ENABLED, '1');
        AppSettings::set(NotificationPreferences::KEY_QUIET_START, '23:00');
        AppSettings::set(NotificationPreferences::KEY_QUIET_END, '07:00');

        self::assertFalse(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 22:59:00 UTC')));
        self::assertTrue(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 23:00:00 UTC')));
        self::assertTrue(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-16 03:30:00 UTC')));
        self::assertTrue(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-16 06:59:00 UTC')));
        self::assertFalse(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-16 07:00:00 UTC')));

        // Same-day window (13:00 -> 15:00)
        AppSettings::set(NotificationPreferences::KEY_QUIET_START, '13:00');
        AppSettings::set(NotificationPreferences::KEY_QUIET_END, '15:00');
        self::assertFalse(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 12:59:00 UTC')));
        self::assertTrue(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 13:00:00 UTC')));
        self::assertTrue(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 14:59:00 UTC')));
        self::assertFalse(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 15:00:00 UTC')));

        // Equal start/end produces no suppression
        AppSettings::set(NotificationPreferences::KEY_QUIET_END, '13:00');
        self::assertFalse(NotificationPreferences::isQuietNow(new \DateTimeImmutable('2026-12-15 13:00:00 UTC')));

        // Seerr bypass toggle
        AppSettings::set(NotificationPreferences::KEY_QUIET_START, '23:00');
        AppSettings::set(NotificationPreferences::KEY_QUIET_END, '07:00');
        $night = new \DateTimeImmutable('2026-12-16 01:00:00 UTC');
        self::assertTrue(NotificationPreferences::suppressesPlayback($night));
        self::assertTrue(NotificationPreferences::suppressesSeerr($night));

        AppSettings::set(NotificationPreferences::KEY_QUIET_ALLOW_SEERR, '1');
        self::assertTrue(NotificationPreferences::suppressesPlayback($night));
        self::assertFalse(NotificationPreferences::suppressesSeerr($night));
    }

    public function testEventTogglesRespectEnvFallbacksAndSuppressWithoutDelayedFlood(): void
    {
        $_ENV['APP_TIMEZONE'] = 'UTC';
        $_ENV['SEERR_NOTIFY_ENABLED'] = 'false';
        self::assertFalse(NotificationPreferences::seerrEnabled());

        // Saving in AppSettings overrides SEERR_NOTIFY_ENABLED=false
        AppSettings::set(NotificationPreferences::KEY_SEERR_ENABLED, '1');
        self::assertTrue(NotificationPreferences::seerrEnabled());

        // PUSH_ENABLED=false remains master switch
        $_ENV['PUSH_ENABLED'] = 'false';
        self::assertFalse(NotificationPreferences::playbackEnabled());
        self::assertFalse(NotificationPreferences::seerrEnabled());
        unset($_ENV['PUSH_ENABLED']);

        // Configure Quiet Hours 23:00 -> 07:00
        AppSettings::set(NotificationPreferences::KEY_QUIET_ENABLED, '1');
        AppSettings::set(NotificationPreferences::KEY_QUIET_START, '23:00');
        AppSettings::set(NotificationPreferences::KEY_QUIET_END, '07:00');

        $sent = [];
        $channel = new class ($sent) implements NotificationChannel {
            /** @param list<array<string, mixed>> $sent */
            public function __construct(private array &$sent) {}
            public function name(): string { return 'fake'; }
            public function isConfigured(): bool { return true; }
            public function send(array $notification): bool { $this->sent[] = $notification; return true; }
        };
        $dispatcher = new NotificationDispatcher(new WebPushSender(null, null), null, [$channel]);

        // Playback during quiet hours is suppressed AND marked notified (no 07:00 flood)
        $db = Container::db();
        $history = new PlayHistoryRepository($db);
        $db->getDibi()->delete('play_history')->where('session_key = %s', 'quiet-session-1')->execute();
        $db->getDibi()->insert('play_history', [
            'session_key' => 'quiet-session-1',
            'item_id' => 'quiet-item-1',
            'item_type' => 'Movie',
            'item_name' => 'Night Movie',
            'user_name' => 'Alice',
            'play_method' => 'DirectPlay',
            'watched_sec' => 10,
            'runtime_sec' => 3600,
            'started_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
            'is_finished' => 0,
            'notified' => 0,
        ])->execute();

        $nightClock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-16 02:00:00 UTC');
        $dayClock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-16 08:00:00 UTC');

        self::assertSame(0, (new PlaybackNotifier($history, $dispatcher, clock: $nightClock))->dispatch());
        self::assertSame([], $sent);
        // Once morning arrives, the quiet-hours play is NOT re-sent!
        self::assertSame(0, (new PlaybackNotifier($history, $dispatcher, clock: $dayClock))->dispatch());
        self::assertSame([], $sent);

        // Seerr request during quiet hours is suppressed unless allow_seerr is checked
        $requests = new SeerrRequestRepository($db);
        $db->getDibi()->delete('seerr_requests')->where('request_id IN %in', [9001, 9002])->execute();
        $db->getDibi()->insert('seerr_requests', [
            'request_id' => 9001,
            'media_type' => 'movie',
            'tmdb_id' => 101,
            'title' => 'Quiet Request',
            'year' => '2026',
            'requested_by' => 'Bob',
            'request_status' => 1,
            'media_status' => 2,
            'is_4k' => 0,
            'requested_at' => date('Y-m-d H:i:s'),
            'requested_at_epoch' => time(),
            'notified' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
        self::assertSame(0, (new RequestNotifier($requests, $dispatcher, clock: $nightClock))->dispatch());
        self::assertSame([], $sent);
        self::assertSame(0, (new RequestNotifier($requests, $dispatcher, clock: $dayClock))->dispatch());
        self::assertSame([], $sent);

        // Allow Seerr during quiet hours -> delivers immediately even at 02:00
        AppSettings::set(NotificationPreferences::KEY_QUIET_ALLOW_SEERR, '1');
        $db->getDibi()->insert('seerr_requests', [
            'request_id' => 9002,
            'media_type' => 'movie',
            'tmdb_id' => 102,
            'title' => 'Urgent Request',
            'year' => '2026',
            'requested_by' => 'Bob',
            'request_status' => 1,
            'media_status' => 2,
            'is_4k' => 0,
            'requested_at' => date('Y-m-d H:i:s'),
            'requested_at_epoch' => time(),
            'notified' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
        self::assertSame(1, (new RequestNotifier($requests, $dispatcher, clock: $nightClock))->dispatch());
        self::assertCount(1, $sent);
    }

    public function testStatusServiceAndRulesTemplateReflectEventToggles(): void
    {
        AppSettings::set(NotificationPreferences::KEY_PLAYBACK_ENABLED, '0');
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
        self::assertSame('disabled', $playback['state']);

        $catalog = new Catalog(ROOT_DIR . '/locales');
        $translator = new Translator($catalog, 'en', 'UTC');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));

        $html = $twig->render('settings/_notification_rules.twig', [
            'csrf_token' => 'test-csrf',
            'notification_prefs' => NotificationPreferences::snapshot(),
        ]);
        self::assertStringContainsString('id="settings-notification-rules"', $html);
        self::assertStringContainsString('name="notify_playback_enabled"', $html);
        self::assertStringContainsString('name="notify_quiet_hours_start"', $html);
        self::assertStringContainsString('name="playback_delay"', $html);
        self::assertStringContainsString('name="availability_delay"', $html);
        self::assertSame(6, substr_count($html, 'name="routes[unavailable][]"'));
        self::assertSame(6, substr_count($html, 'name="routes[recovered][]"'));
        self::assertStringContainsString('name="routing_complete" value="1"', $html);
    }

    private function clearPreferenceRows(): void
    {
        try {
            $db = Container::db();
            AppSettings::ensureSchema($db);
            $db->getDibi()->delete('app_settings')->where('setting_key IN %in', self::SETTING_KEYS)->execute();
            AppSettings::clearCache();
            if ($db->getPlatform()->tableExists('play_history')) {
                $db->getDibi()->delete('play_history')->where('session_key = %s', 'quiet-session-1')->execute();
            }
            if ($db->getPlatform()->tableExists('seerr_requests')) {
                $db->getDibi()->delete('seerr_requests')->where('request_id IN %in', [9001, 9002])->execute();
            }
        } catch (\Throwable) {
        }
    }
}
