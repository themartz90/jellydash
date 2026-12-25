<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Health\WorkerMonitor;
use Mk\Framework\Health\WorkerStatusRepository;
use Mk\Framework\Jellyfin\HistoryPollDeferredException;
use Mk\Framework\Jellyfin\HistoryWriteBusyException;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionRepository;
use Mk\Framework\Jellyfin\JellyfinSessionUnavailable;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Notifications\AvailabilityNotifier;
use Mk\Framework\Jellyseerr\RequestNotifier;
use Mk\Framework\Jellyseerr\SeerrRequestRepository;
use Mk\Framework\Notifications\NotificationChannel;
use Mk\Framework\Notifications\NotificationDispatcher;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Notifications\NotificationRouting;
use Mk\Framework\Push\PlaybackNotifier;
use Mk\Framework\Push\WebPushSender;
use PHPUnit\Framework\TestCase;

final class NotificationRoutingTest extends TestCase
{
    private Database $database;
    private PlayHistoryRepository $history;
    private NotificationDispatcher $dispatcher;
    private DateTimeImmutable $now;
    /** @var list<string> */
    private array $sent = [];
    /** @var array<string, ?string> */
    private array $old = [];
    private string|false $push;
    private bool $deliver = true;
    private JellyfinConnection $server;
    private WorkerStatusRepository $workers;
    /** @var list<array<string, mixed>> */
    private array $messages = [];

    protected function setUp(): void
    {
        $this->database = Container::db();
        $this->history = new PlayHistoryRepository($this->database);
        $this->server = new JellyfinConnection('database', 'https://private.invalid', 'synthetic', true, 1, 'routing-test',
            boundServerId: bin2hex(random_bytes(16)), id: bin2hex(random_bytes(16)), name: 'Cabin');
        $registry = new JellyfinConnectionRepository($this->database);
        $registry->change(fn () => $registry->writeSecondary($this->server));
        $this->workers = new WorkerStatusRepository($this->database);
        $this->now = new DateTimeImmutable('2095-05-10 13:15:00');
        $this->push = getenv('PUSH_ENABLED');
        putenv('PUSH_ENABLED=true');
        foreach (['notify_delivery_rules', 'notify_playback_enabled', 'notify_seerr_enabled', 'notify_quiet_hours_enabled',
            'minimum_viewing_seconds', 'push_ignore_users', 'push_ignore_libraries', 'notify_quiet_hours_start', 'notify_quiet_hours_end'] as $name) {
            $this->old[$name] = AppSettings::get($name);
            AppSettings::set($name, null);
        }
        AppSettings::set(NotificationPreferences::KEY_SEERR_ENABLED, '1');
        $this->dispatcher = new NotificationDispatcher(new WebPushSender(null, null), null,
            [$this->fake('telegram'), $this->fake('discord'), $this->fake('ntfy', false)]);
    }

    protected function tearDown(): void
    {
        $db = $this->database->getDibi();
        $db->delete('system_status')->where('source_id = %s', $this->server->id)->execute();
        $db->delete('jellyfin_secondary_connections')->where('id = %s', $this->server->id)->execute();
        $db->delete('play_history')->where('session_key LIKE %s', 'routing-test-%')->execute();
        if ($this->database->getPlatform()->tableExists('seerr_requests')) {
            $db->delete('seerr_requests')->where('request_id = %i', 809521)->execute();
        }
        foreach ($this->old as $name => $value) {
            AppSettings::set($name, $value);
        }
        putenv($this->push === false ? 'PUSH_ENABLED' : 'PUSH_ENABLED=' . $this->push);
    }

    public function testDefaultRoutesPreserveExistingChannelsAndServerEventsStartOff(): void
    {
        $routes = NotificationRouting::current();
        self::assertSame(0, $routes->playbackDelay);
        self::assertFalse($this->dispatcher->forEvent('unavailable', $routes)->hasAnyChannel());
        self::assertFalse($this->dispatcher->forEvent('recovered', $routes)->hasAnyChannel());
        $this->sample(0);
        self::assertSame(1, $this->dispatch());
        self::assertSame(['telegram', 'discord'], $this->sent);
        self::assertSame(0, $this->dispatch());
    }

    public function testPlaybackDelayUsesMeasuredSecondsAndDoesNotConsumeAnAttemptWhileWaiting(): void
    {
        $this->configure(30);
        AppSettings::set('minimum_viewing_seconds', '120');
        $this->sample(1800, true);
        $this->advance(40);
        $this->sample(2300, true);
        self::assertSame(0, $this->dispatch());
        $this->advance(1);
        $this->sample(2300);
        $this->advance(15);
        $this->sample(3000);
        self::assertSame(0, $this->dispatch());
        self::assertSame(0, (int) $this->record()['notification_attempts']);
        $this->advance(15);
        $this->sample(3015);
        self::assertSame(1, $this->dispatch());
        self::assertSame(['telegram'], $this->sent);
        self::assertSame(0, $this->dispatch());
        self::assertSame(1, (int) $this->record()['notification_attempts']);
        self::assertSame(30, (int) $this->record()['watch_duration_sec']);
    }

    public function testFreshnessUsesElapsedTimeAcrossBothPragueClockChanges(): void
    {
        $this->configure(15);
        $zone = new DateTimeZone('Europe/Prague');
        $this->now = (new DateTimeImmutable('2026-03-29T01:59:55+01:00'))->setTimezone($zone);
        $this->sample(100);
        $this->now = $this->now->setTimestamp($this->now->getTimestamp() + 15);
        $this->sample(115);
        self::assertSame(1, $this->dispatch());
        $this->configure(0);
        $this->now = (new DateTimeImmutable('2026-10-25T02:50:00+02:00'))->setTimezone($zone);
        $this->sample(0, id: 'routing-test-old-hour');
        $this->now = $this->now->setTimestamp($this->now->getTimestamp() + 1200);
        $this->sample(0, id: 'routing-test-new-hour');
        self::assertSame(1, $this->dispatch());
        self::assertSame(0, (int) $this->record('routing-test-old-hour')['notification_attempts']);
        self::assertSame(1, (int) $this->record('routing-test-new-hour')['notification_attempts']);
    }

    public function testDelayKeepsRetryBackoffAndChecksDestinationsAgain(): void
    {
        $this->configure(15);
        $this->sample(0);
        $this->advance(15);
        $this->sample(15);
        $this->deliver = false;
        self::assertSame(0, $this->dispatch());
        self::assertSame($this->now->getTimestamp() + 60, (int) $this->record()['notification_next_attempt_at_epoch']);
        $this->advance(59);
        $this->deliver = true;
        self::assertSame(0, $this->dispatch());
        $this->configure(15, ['discord']);
        $this->advance(1);
        self::assertSame(1, $this->dispatch());
        self::assertSame(['telegram', 'discord'], $this->sent);
        self::assertSame(2, (int) $this->record()['notification_attempts']);
    }

    public function testDelayedAlertsRespectQuietHoursAndExclusions(): void
    {
        $this->configure(15);
        $local = $this->now->setTimezone(new DateTimeZone(\Mk\Framework\Config::timezone()));
        AppSettings::set('notify_quiet_hours_enabled', '1');
        AppSettings::set('notify_quiet_hours_start', $local->modify('-1 hour')->format('H:i'));
        AppSettings::set('notify_quiet_hours_end', $local->modify('+1 hour')->format('H:i'));
        $this->sample(0);
        self::assertSame(0, $this->dispatch());
        AppSettings::set('notify_quiet_hours_enabled', '0');
        $this->advance(16);
        $this->sample(16);
        self::assertSame(0, $this->dispatch());
        foreach (['push_ignore_users' => 'Viewer', 'push_ignore_libraries' => '["Movies"]'] as $name => $excluded) {
            $id = 'routing-test-' . $name;
            AppSettings::set($name, $excluded);
            $this->sample(5, id: $id);
            $this->advance(15);
            $this->sample(20, id: $id);
            self::assertSame(0, $this->dispatch());
            self::assertSame(1, (int) $this->record($id)['notified']);
            AppSettings::set($name, '');
        }
        self::assertSame([], $this->sent);
    }

    public function testNoDelayedPlaybackAfterQuietSuppressionExpiryOrDisabledRoute(): void
    {
        $this->configure(15);
        AppSettings::set('notify_playback_enabled', '0');
        $this->sample(20);
        self::assertSame(0, $this->dispatch());
        AppSettings::set('notify_playback_enabled', '1');
        $this->advance(20);
        $this->sample(40);
        self::assertSame(0, $this->dispatch());
        self::assertSame(1, (int) $this->record()['notified']);
        $this->configure(0, []);
        $this->sample(10, id: 'routing-test-unrouted');
        self::assertSame(0, $this->dispatch());
        $this->configure(0);
        self::assertSame(0, $this->dispatch());
        $this->configure(120);
        $this->sample(10, id: 'routing-test-old');
        $this->advance(610);
        self::assertSame(0, $this->dispatch());
        self::assertSame(1, (int) $this->record('routing-test-old')['notified']);
        self::assertSame([], $this->sent);
    }

    public function testNewRequestRoutesIndependentlyAndTestsDoNotUseTheEventMatrix(): void
    {
        $this->configure(0);
        $requests = new SeerrRequestRepository($this->database);
        $this->database->getDibi()->insert('seerr_requests', [
            'request_id' => 809521, 'media_type' => 'movie', 'tmdb_id' => 101, 'title' => 'Example', 'year' => '2026',
            'requested_by' => 'Viewer', 'request_status' => 1, 'media_status' => 2, 'is_4k' => 0,
            'requested_at' => date('Y-m-d H:i:s'), 'requested_at_epoch' => time(), 'notified' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ])->execute();
        self::assertSame(1, (new RequestNotifier($requests, $this->dispatcher))->dispatch());
        self::assertSame(['discord'], $this->sent);
        $this->dispatcher->test(['title' => 'Example', 'body' => '', 'tag' => 'test', 'url' => '/']);
        self::assertSame(['discord', 'telegram', 'discord'], $this->sent);
    }

    public function testSuppressionOfUnconfiguredAndCorruptRoutesCannotBroadenDelivery(): void
    {
        $this->configure(0, ['ntfy']);
        $this->sample(0);
        self::assertSame(0, $this->dispatch());
        AppSettings::set('notify_delivery_rules', '{"playback":[]');
        $this->sample(0, id: 'routing-test-malformed');
        self::assertSame(0, $this->dispatch());
        self::assertSame([], $this->sent);
        self::assertTrue(NotificationRouting::current()->invalid);
    }

    public function testReconnectAndMasterSwitchCannotReviveUnroutablePlayback(): void
    {
        $this->configure(15);
        $this->sample(0);
        $offline = new NotificationDispatcher(new WebPushSender(null, null), null, []);
        self::assertSame(0, (new PlaybackNotifier($this->history, $offline, clock: fn () => $this->now))->dispatch());
        self::assertSame(1, (int) $this->record()['notified']);
        $this->advance(20);
        $this->sample(20);
        self::assertSame(0, $this->dispatch());

        $this->configure(0);
        putenv('PUSH_ENABLED=0');
        $this->sample(0, id: 'routing-test-disabled');
        self::assertSame(0, $this->dispatch());
        putenv('PUSH_ENABLED=1');
        self::assertSame(0, $this->dispatch());
        self::assertSame([], $this->sent);
        self::assertSame(1, (int) $this->record('routing-test-disabled')['notified']);
    }

    public function testRetiringAPlaybackDoesNotWaitForLibraryMetadataOrBackoff(): void
    {
        $this->configure(0);
        $this->deliver = false;
        $this->sample(0);
        self::assertSame(0, $this->dispatch());
        $this->sample(30, id: 'routing-test-unresolved');
        AppSettings::set('push_ignore_libraries', '["Quiet library"]');
        $this->database->getDibi()->update('play_history', ['library_resolved_at' => null])
            ->where('session_key = %s', 'routing-test-unresolved')->execute();
        $this->configure(15, []);
        self::assertSame(0, $this->dispatch());
        self::assertSame(1, (int) $this->record()['notified']);
        self::assertSame(1, (int) $this->record('routing-test-unresolved')['notified']);
        $this->advance(61);
        $this->sample(100, id: 'routing-test-unresolved');
        $this->configure(0);
        $this->deliver = true;
        self::assertSame(0, $this->dispatch());
        self::assertSame(['telegram'], $this->sent);
    }

    public function testSecondaryDelayAndSuppressionAreIndependentOfPrimaryAndActiveLeases(): void
    {
        $this->configure(15);
        $primary = $this->history;
        $this->sample(0, id: 'routing-test-primary');
        $this->history = new PlayHistoryRepository($this->database, connection: $this->server);
        $secondary = new PlaybackNotifier($this->history, $this->dispatcher, connection: $this->server, clock: fn () => $this->now);
        $this->sample(500, id: 'routing-test-other');
        self::assertSame(0, $secondary->dispatch());
        $this->advance(15);
        $this->sample(515, id: 'routing-test-other');
        self::assertSame(1, $secondary->dispatch());
        self::assertSame(['telegram'], $this->sent);
        $this->sample(100, id: 'routing-test-lease');
        $claimed = $this->history->claimUnnotifiedPlays([], 600, $this->now);
        self::assertCount(1, $claimed);
        $this->sample(200, id: 'routing-test-waiting');
        $this->database->getDibi()->update('play_history', ['notification_next_attempt_at_epoch' => $this->now->getTimestamp() + 30])
            ->where('session_key = %s', 'routing-test-waiting')->execute();
        $this->configure(0, []);
        self::assertSame(0, $secondary->dispatch());
        self::assertSame(1, (int) $this->record('routing-test-waiting')['notified']);
        self::assertSame(0, (int) $this->record('routing-test-primary')['notified']);
        self::assertSame($claimed[0]['notification_claim_token'], $this->record('routing-test-lease')['notification_claim_token']);
        $this->history = $primary;
    }

    public function testBusySecondaryCompletionDoesNotLeaveAWorkerRunning(): void
    {
        $now = $this->now->getTimestamp();
        $token = $this->workers->start('history', $this->server->id, $now);
        $this->workers->withCurrentServer($this->server, $token, $now,
            static fn () => throw new HistoryWriteBusyException());
        $status = $this->workers->all($this->server->id)['history'];
        self::assertSame('deferred', $status['status']);
        self::assertSame('history_busy', $status['error_code']);
        self::assertSame([], $this->workers->collectionLog($this->server)->entries($now, 30));
    }

    public function testAnInFlightCheckCannotAlertAfterDisablingTheSource(): void
    {
        $this->availability();
        $this->observe('unavailable');
        $this->advance(60);
        $monitor = new WorkerMonitor($this->workers, availability: new AvailabilityNotifier($this->dispatcher),
            clock: fn (): int => $this->now->getTimestamp());
        try {
            $monitor->collect($this->server, function (): never {
                $registry = new JellyfinConnectionRepository($this->database);
                $registry->change(fn () => $registry->disableSecondary($this->server->id, $this->server->revision));
                throw new JellyfinSessionUnavailable('Synthetic failure');
            });
            self::fail('The failed check must still reach the caller.');
        } catch (JellyfinSessionUnavailable) {
            self::assertSame([], $this->sent);
        }
        self::assertNull($this->database->getDibi()->select('availability_notice')->from('system_status')
            ->where('source_id = %s', $this->server->id)->fetchSingle());
    }

    public function testConfirmedAvailabilityAlertsAreScopedAndDeduplicatedAcrossRestarts(): void
    {
        $this->availability();
        $this->observe();
        $this->observe('unavailable', 10);
        $this->observe('unavailable', 50);
        self::assertSame([], $this->sent);
        $this->observe('unavailable', 10);
        self::assertSame(['discord'], $this->sent);
        $this->observe('unavailable', 30);
        $this->observe(null, 10);
        $this->observe(null, 10);
        self::assertSame(['discord', 'telegram'], $this->sent);
        self::assertStringContainsString('Cabin', $this->messages[0]['body']);
        self::assertStringContainsString('server=' . $this->server->id, $this->messages[0]['url']);
        self::assertNotSame($this->messages[0]['title'], $this->messages[1]['title']);
        self::assertStringNotContainsString('private.invalid', json_encode($this->messages, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private.invalid', json_encode($this->workers->all($this->server->id), JSON_THROW_ON_ERROR));
        $entries = $this->workers->collectionLog($this->server)->entries($this->now->getTimestamp(), 10);
        self::assertSame([['start' => $this->now->getTimestamp() - 110, 'end' => $this->now->getTimestamp() - 10,
            'cause' => 'unavailable']], $entries);
    }

    public function testBriefOutagesDatabaseAndAuthenticationErrorsNeverSignalUnavailability(): void
    {
        $this->availability();
        $this->observe('unavailable');
        $this->observe(null, 61);
        $this->observe('unavailable', 10);
        $this->observe('unavailable', 120);
        $this->observe('busy', 10);
        $this->observe('busy', 60);
        $this->observe('auth', 10);
        $this->observe('auth', 60);
        $this->observe('other', 10);
        $this->observe('other', 60);
        $this->observe('drain', 10);
        $this->observe('classification', 10);
        $this->observe(null, 10);
        $entries = $this->workers->collectionLog($this->server)->entries($this->now->getTimestamp(), 10);
        self::assertSame(['failed', 'authentication', 'busy', 'unavailable', 'worker', 'unavailable', 'unavailable'],
            array_column($entries, 'cause'));
        self::assertSame($this->now->getTimestamp() - 20, $entries[0]['end']);
        self::assertSame([], $this->sent);
    }

    public function testAvailabilityCanRouteRecoveryAloneAndSuppressQuietTimeWithoutAReplay(): void
    {
        $this->availability([]);
        $this->observe('unavailable');
        $this->observe('unavailable', 60);
        $this->observe(null, 10);
        self::assertSame(['telegram'], $this->sent);
        $this->availability();
        $local = $this->now->setTimezone(new DateTimeZone(\Mk\Framework\Config::timezone()));
        AppSettings::set('notify_quiet_hours_start', $local->modify('-1 hour')->format('H:i'));
        AppSettings::set('notify_quiet_hours_end', $local->modify('+1 hour')->format('H:i'));
        AppSettings::set('notify_quiet_hours_enabled', '1');
        $this->observe('unavailable', 10);
        $this->observe('unavailable', 60);
        $this->observe(null, 10);
        AppSettings::set('notify_quiet_hours_enabled', '0');
        $this->observe(null, 10);
        putenv('PUSH_ENABLED=false');
        $this->observe('unavailable', 10);
        $this->observe('unavailable', 60);
        $this->observe(null, 10);
        putenv('PUSH_ENABLED=true');
        $this->observe(null, 10);
        self::assertSame(['telegram'], $this->sent);
    }

    public function testFailedAvailabilityRetriesAreBoundedAndCancelledByRecovery(): void
    {
        $this->availability();
        $this->deliver = false;
        $this->observe('unavailable');
        $this->observe('unavailable', 60);
        $this->observe('unavailable', 59);
        self::assertSame(['discord'], $this->sent);
        $this->observe('unavailable', 1);
        self::assertSame(['discord', 'discord'], $this->sent);
        for ($i = 0; $i < 11; $i++) {
            $this->observe('unavailable', 60);
        }
        self::assertSame(['discord', 'discord', 'discord'], $this->sent);
        $this->deliver = true;
        $this->observe(null, 10);
        $this->deliver = false;
        $this->observe('unavailable', 10);
        $this->observe('unavailable', 60);
        $this->deliver = true;
        $this->observe(null, 30);
        $this->observe(null, 60);
        self::assertSame(['discord', 'discord', 'discord', 'telegram', 'discord', 'telegram'], $this->sent);
    }

    /** @param list<string> $unavailable */
    private function availability(array $unavailable = ['discord']): void
    {
        $form = $this->form(0);
        $form['availability_delay'] = '60';
        $form['routes']['unavailable'] = $unavailable;
        $form['routes']['recovered'] = ['telegram'];
        AppSettings::set(NotificationRouting::KEY, NotificationRouting::fromForm($form)->encode());
    }

    private function observe(?string $failure = null, int $advance = 0): void
    {
        $this->advance($advance);
        $monitor = new WorkerMonitor($this->workers, availability: new AvailabilityNotifier($this->dispatcher),
            clock: fn (): int => $this->now->getTimestamp());
        $problem = match ($failure) {
            'unavailable' => new JellyfinSessionUnavailable('private.invalid'),
            'busy' => new HistoryPollDeferredException(HistoryPollDeferredException::CAPTURE, new HistoryWriteBusyException()),
            'auth' => new RuntimeException('HTTP 401', 401),
            'other' => new RuntimeException('Local timeout on private.invalid'),
            'drain' => new HistoryPollDeferredException(HistoryPollDeferredException::DRAIN, new HistoryWriteBusyException()),
            'classification' => new HistoryPollDeferredException(HistoryPollDeferredException::CLASSIFICATION, new HistoryWriteBusyException()),
            default => null,
        };
        try {
            $result = $monitor->collect($this->server, static fn (): int => $problem === null ? 7 : throw $problem);
            self::assertNull($problem);
            self::assertSame(7, $result);
        } catch (Throwable $error) {
            self::assertSame($problem, $error);
        }
    }

    public function testFormRequiresKnownWholeChoicesAndACompleteSubmission(): void
    {
        foreach ([0, 15, 30, 60, 120] as $delay) {
            $this->configure($delay);
            self::assertSame($delay, NotificationRouting::current()->playbackDelay);
        }
        foreach ([['playback_delay' => '15s'], ['playback_delay' => ['30']], ['availability_delay' => '0'],
            ['routes' => ['other' => ['telegram']]], ['routes' => ['playback' => ['email']]],
            ['routes' => ['playback' => ['telegram', 1]]], ['routes' => 'x'], ['routing_complete' => '0']] as $invalid) {
            try {
                NotificationRouting::fromForm($invalid + $this->form(0));
                self::fail('Invalid route settings were accepted');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /** @param list<string> $playback */
    private function configure(int $delay, array $playback = ['telegram']): void
    {
        $form = $this->form($delay);
        $form['routes']['playback'] = $playback;
        AppSettings::set('notify_delivery_rules', NotificationRouting::fromForm($form)->encode());
    }

    /** @return array<string, mixed> */
    private function form(int $delay): array
    {
        return ['playback_delay' => (string) $delay, 'availability_delay' => '120', 'routing_complete' => '1',
            'routes' => ['playback' => ['telegram'], 'seerr' => ['discord'], 'unavailable' => ['ntfy', 'discord']]];
    }

    private function sample(int $position, bool $paused = false, string $id = 'routing-test-play'): void
    {
        $this->history->logActiveStreams([[
            'id' => $id, 'itemId' => $id, 'itemName' => 'Example', 'itemType' => 'Movie', 'library' => 'Movies', 'libraryResolved' => true,
            'userId' => 'routing-test-viewer', 'user' => 'Viewer', 'playMethod' => 'DirectPlay',
            'watchedSec' => $position, 'runtimeSec' => 7200, 'isPaused' => $paused, 'playbackRate' => 1.0,
        ]], $this->now);
    }

    private function record(string $id = 'routing-test-play'): Dibi\Row
    {
        return $this->database->getDibi()->select('*')->from('play_history')->where('session_key = %s', $id)->fetch();
    }

    private function advance(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }

    private function dispatch(): int
    {
        return (new PlaybackNotifier($this->history, $this->dispatcher, clock: fn () => $this->now))->dispatch();
    }

    private function fake(string $name, bool $configured = true): NotificationChannel
    {
        return new class ($name, $configured, $this->sent, $this->deliver, $this->messages) implements NotificationChannel {
            public function __construct(private string $id, private bool $active, private array &$sent, private bool &$deliver, private array &$messages) {}
            public function name(): string { return $this->id; }
            public function isConfigured(): bool { return $this->active; }
            public function send(array $notification): bool
            {
                $this->sent[] = $this->id;
                $this->messages[] = $notification;
                return $this->deliver;
            }
        };
    }
}
