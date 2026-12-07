<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\DatabasePlatform;
use Mk\Framework\Jellyfin\ArtworkRepository;
use Mk\Framework\Jellyfin\ArtworkObservation;
use Mk\Framework\Jellyfin\HistorySampleQueue;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinConnectionRepository;
use Mk\Framework\Jellyfin\JellyfinConnectionService;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\Jellyfin\MovieIdentityRepository;
use Mk\Framework\Jellyfin\PlaybackSessionState;
use Mk\Framework\Jellyfin\PlaybackSnapshot;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\ThemePlaybackExclusions;
use PHPUnit\Framework\TestCase;

final class JellyfinConnectionServiceTest extends TestCase
{
    private const SERVER = 'abcdefabcdefabcdefabcdefabcdefab';
    private const OTHER_SERVER = 'bcdefabcdefabcdefabcdefabcdefabc';
    private const ENV_URL = 'https://jellyfin.example.test:443/media/';
    private const ENV_ENDPOINT = 'https://jellyfin.example.test/media';
    private const NEW_ENDPOINT = 'https://moved.example.test/media';

    private Database $database;
    private ?\Dibi\Connection $admin = null;
    private string $mariaName = '';
    private string $sqlitePath = '';
    /** @var array<string, callable(JellyfinConnection):string|string> */
    private array $servers = [];
    /** @var list<array{string,string,bool}> */
    private array $probes = [];
    /** @var array<string,string|false> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        foreach ([
            'JELLYFIN_URL' => '',
            'JELLYFIN_API_TOKEN' => '',
            'JELLYFIN_API_KEY' => '',
            'JELLYFIN_LINK_URL' => '',
            'JELLYFIN_VERIFY_SSL' => 'true',
        ] as $key => $value) {
            $this->previousEnvironment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }

        if (DatabasePlatform::isSqliteDriver(DATABASE_DRIVER_DIBI)) {
            $this->sqlitePath = sys_get_temp_dir() . '/jellydash-connection-' . bin2hex(random_bytes(8)) . '.sqlite';
            $this->database = Database::sqlite($this->sqlitePath);
            return;
        }

        $config = [
            'driver' => 'mysqli', 'host' => DATABASE_HOST, 'username' => DATABASE_USERNAME,
            'password' => DATABASE_PASSWORD, 'port' => (int) (DATABASE_PORT ?? 3306),
        ];
        $this->admin = new \Dibi\Connection($config);
        $this->mariaName = 'jellydash_phpunit_jellyfin_' . bin2hex(random_bytes(8));
        $this->admin->query('CREATE DATABASE %n CHARACTER SET utf8mb4', $this->mariaName);
        $this->database = new Database(new \Dibi\Connection($config + ['database' => $this->mariaName]));
    }

    protected function tearDown(): void
    {
        Container::reset();
        if (isset($this->database)) {
            $this->database->getDibi()->disconnect();
        }
        if ($this->admin !== null && $this->mariaName !== '') {
            $this->admin->query('DROP DATABASE IF EXISTS %n', $this->mariaName);
            $this->admin->disconnect();
        }
        if ($this->sqlitePath !== '') {
            foreach ([$this->sqlitePath, $this->sqlitePath . '-wal', $this->sqlitePath . '-shm'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
        foreach ($this->previousEnvironment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    public function testFreshAndEnvironmentResolutionDoNotProbeOrPersistSecrets(): void
    {
        $service = $this->service();
        $unconfigured = $service->resolve();
        self::assertSame('unconfigured', $unconfigured->source);
        self::assertFalse($unconfigured->configured());
        self::assertSame(0, $unconfigured->revision);

        $this->configureEnvironment();
        putenv('JELLYFIN_VERIFY_SSL=false');
        $environment = $service->resolve();
        self::assertSame($unconfigured->id, $environment->id);
        self::assertSame('environment', $environment->source);
        self::assertTrue($environment->configured());
        self::assertSame('environment-key', $environment->apiKey());
        self::assertFalse($environment->verifyTls);
        self::assertSame(ThemePlaybackExclusions::serverKey(self::ENV_URL), $environment->storageScope);
        self::assertSame([
            'id' => $environment->id, 'source' => 'environment', 'credential_source' => 'environment',
            'endpoint' => self::ENV_ENDPOINT, 'link_url' => null, 'verify_tls' => false, 'has_api_key' => true,
            'configured' => true, 'revision' => 0, 'can_restore_environment' => false,
        ], $environment->managementData());
        self::assertStringNotContainsString('environment-key', json_encode($environment, JSON_THROW_ON_ERROR));
        putenv('JELLYFIN_API_TOKEN=preferred-key');
        self::assertSame('preferred-key', $service->resolve()->apiKey());
        self::assertSame([], $this->probes);
        self::assertSame(0, $this->rowCount());
    }

    public function testTestIsReadOnlyAndSaveReverifiesWithoutCopyingEnvironmentKey(): void
    {
        $this->configureEnvironment();
        $this->servers[self::ENV_ENDPOINT] = self::SERVER;
        $service = $this->service();
        self::assertSame(self::SERVER, $service->test(self::ENV_URL, '', true, 0));
        self::assertSame([[self::ENV_ENDPOINT, 'environment-key', true]], $this->probes);
        self::assertSame(0, $this->rowCount());
        $this->rejects('api_key_required', fn () => $service->save(self::ENV_URL, '', true, 0));
        self::assertSame(0, $this->rowCount());

        $saved = $service->save(self::ENV_URL, 'new-key', true, 0);
        $this->assertSame([self::ENV_ENDPOINT, 'new-key', true], $this->probes[1]);
        self::assertSame('database', $saved->source);
        self::assertSame('stored', $saved->managementData()['credential_source']);
        self::assertSame(1, $saved->revision);
        self::assertSame(self::SERVER, $saved->boundServerId);
        $envelope = $this->database->getDibi()->select('credential_envelope')->from('jellyfin_connection')->fetchSingle();
        self::assertIsString($envelope);
        self::assertStringContainsString('new-key', $envelope);
        self::assertStringNotContainsString('environment-key', $envelope);
        self::assertStringNotContainsString('new-key', json_encode($saved->managementData(), JSON_THROW_ON_ERROR));

        $this->servers[self::ENV_ENDPOINT] = static fn () => throw new RuntimeException('reflected private content');
        $this->rejects('connection_failed', fn () => $service->save(self::ENV_URL, 'failed-save-key', true, 1));
        self::assertSame('new-key', $this->service()->resolve()->apiKey());
        self::assertSame(1, $this->service()->resolve()->revision);
    }

    public function testChangedEndpointOrTlsDowngradeCannotUseTheExistingKey(): void
    {
        $this->configureEnvironment();
        $service = $this->service();
        $this->rejects('api_key_required', fn () => $service->test(self::NEW_ENDPOINT, '', true, 0));
        $this->rejects('api_key_required', fn () => $service->test(self::ENV_URL, '', false, 0));
        $this->rejects('invalid_endpoint', fn () => $service->test('https://user:secret@example.test', 'key', true, 0));
        $this->rejects('invalid_api_key', fn () => $service->test(self::ENV_URL, "key\r\nheader", true, 0));
        self::assertSame([], $this->probes);

        $this->servers[self::ENV_ENDPOINT] = self::SERVER;
        $saved = $service->save(self::ENV_URL, 'stored-key', true, 0);
        $this->rejects('api_key_required', fn () => $service->save(self::NEW_ENDPOINT, '', true, $saved->revision));
        $this->rejects('api_key_required', fn () => $service->test(self::ENV_URL, '', false, $saved->revision));
        $this->rejects('stale_connection', fn () => $service->test(self::ENV_URL, '', true, 0));
        self::assertSame([[self::ENV_ENDPOINT, 'stored-key', true]], $this->probes);

        $saved = $service->save('https://JELLYFIN.example.test/media/', '', true, $saved->revision);
        self::assertSame('stored-key', $saved->apiKey());
        self::assertSame([self::ENV_ENDPOINT, 'stored-key', true], $this->probes[1]);
    }

    public function testHistoryAllowsVerifiedMoveAndSafeReturnToEnvironment(): void
    {
        $this->configureEnvironment();
        $this->seedHistory();
        $service = $this->service();
        $this->servers = [self::ENV_ENDPOINT => self::SERVER, self::NEW_ENDPOINT => self::OTHER_SERVER];
        $this->rejects('different_server', fn () => $service->save(self::NEW_ENDPOINT, 'other-key', true, 0));
        self::assertSame(0, $this->rowCount());
        self::assertContains([self::ENV_ENDPOINT, 'environment-key', true], $this->probes);
        self::assertNotContains([self::NEW_ENDPOINT, 'environment-key', true], $this->probes);

        $this->servers[self::NEW_ENDPOINT] = self::SERVER;
        $saved = $service->save(self::NEW_ENDPOINT, 'replacement-key', true, 0);
        self::assertSame(ThemePlaybackExclusions::serverKey(self::ENV_URL), $saved->storageScope);
        self::assertSame($saved->storageScope, $this->service()->resolve()->storageScope);
        $this->servers[self::ENV_ENDPOINT] = self::OTHER_SERVER;
        $this->rejects('different_server', fn () => $service->useEnvironment($saved->revision));
        self::assertSame('database', $service->resolve()->source);
        $this->servers[self::ENV_ENDPOINT] = self::SERVER;
        $restored = $service->useEnvironment($saved->revision);
        self::assertSame('environment', $restored->source);
        self::assertSame($saved->id, $restored->id);
        self::assertSame($saved->storageScope, $restored->storageScope);
        self::assertSame(self::SERVER, $restored->boundServerId);
        self::assertSame('environment-key', $restored->apiKey());
        self::assertNull($this->database->getDibi()->select('credential_envelope')->from('jellyfin_connection')->fetchSingle());
        $this->rejects('stale_connection', fn () => $service->save(self::NEW_ENDPOINT, 'old-form', true, 0));
        self::assertSame(1, (int) $this->database->getDibi()->select('COUNT(*)')->from('play_history')->fetchSingle());
    }

    public function testUnknownHistoryCannotBeClaimedAndNewHistoryDuringProbeIsRechecked(): void
    {
        $service = $this->service();
        $this->servers[self::NEW_ENDPOINT] = function (): string {
            $this->seedHistory();
            return self::SERVER;
        };
        $this->rejects('history_identity_unavailable', fn () => $service->save(self::NEW_ENDPOINT, 'key', true, 0));
        self::assertSame(0, $this->rowCount());
        $this->servers[self::NEW_ENDPOINT] = self::SERVER;
        $this->rejects('history_identity_unavailable', fn () => $service->save(self::NEW_ENDPOINT, 'key', true, 0));
    }

    public function testExistingArtworkIdentityAllowsAnOfflineLegacyEndpointAndRejectsADifferentServer(): void
    {
        $this->configureEnvironment();
        $this->seedHistory();
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $artwork = new ArtworkRepository($this->database, $scope);
        self::assertTrue($artwork->anchor(self::SERVER));
        $service = $this->service();
        $this->servers[self::NEW_ENDPOINT] = self::OTHER_SERVER;
        $this->rejects('different_server', fn () => $service->save(self::NEW_ENDPOINT, 'new-key', true, 0));
        self::assertSame([[self::NEW_ENDPOINT, 'new-key', true]], $this->probes);

        $this->servers[self::NEW_ENDPOINT] = self::SERVER;
        $saved = $service->save(self::NEW_ENDPOINT, 'new-key', true, 0, 'https://web.example.test/jellyfin/');
        self::assertSame($scope, $saved->storageScope);
        self::assertSame('https://web.example.test/jellyfin', $service->resolve()->managementData()['link_url']);
        $saved = $service->save(self::NEW_ENDPOINT, '', true, $saved->revision, '');
        self::assertNull($saved->linkUrl);
        self::assertNull($service->resolve()->managementData()['link_url']);
    }

    public function testInvalidLegacyUrlIsRedactedFromManagementAndSerialization(): void
    {
        putenv('JELLYFIN_URL=https://username:secret@jellyfin.example.test');
        putenv('JELLYFIN_LINK_URL=https://jellyfin.example.test/?api_key=another-secret');
        putenv('JELLYFIN_API_TOKEN=token-secret');
        $current = $this->service()->resolve();
        self::assertSame('', $current->managementData()['endpoint']);
        self::assertNull($current->managementData()['link_url']);
        self::assertStringNotContainsString('secret', json_encode($current, JSON_THROW_ON_ERROR));
    }

    public function testFirstAdoptionCanRotateARevokedKeyAtTheCurrentEndpoint(): void
    {
        $this->configureEnvironment();
        $this->seedHistory();
        $this->servers[self::ENV_ENDPOINT] = static function (JellyfinConnection $connection): string {
            if ($connection->apiKey() !== 'replacement-key') {
                throw new RuntimeException('Revoked credential');
            }
            return self::SERVER;
        };
        $saved = $this->service()->save(self::ENV_URL, 'replacement-key', true, 0);
        self::assertSame(self::SERVER, $saved->boundServerId);
        self::assertSame([[self::ENV_ENDPOINT, 'replacement-key', true]], $this->probes);
        self::assertTrue($saved->canRestoreEnvironment);
    }

    public function testLegacyMovieIdentityStateAndItemEvidenceBothBlockRebindingHistory(): void
    {
        $this->configureEnvironment();
        $this->seedHistory();
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $movies = new MovieIdentityRepository($this->database, $scope);
        $lease = $movies->acquireLease(time());
        self::assertNotNull($lease);
        $movies->saveState(['serverId' => self::SERVER]);
        $this->servers[self::ENV_ENDPOINT] = self::OTHER_SERVER;

        $this->rejects('different_server', fn () => $this->service()->save(self::ENV_URL, 'new-key', true, 0));
        self::assertSame(0, $this->rowCount());

        $movies->saveState(['serverId' => '']);
        $movies->put('fixture-film', ['serverId' => self::SERVER]);
        $movies->releaseLease($lease);
        $this->rejects('different_server', fn () => $this->service()->save(self::ENV_URL, 'new-key', true, 0));
        self::assertSame(0, $this->rowCount());
    }

    public function testMatchingRecordedSessionCanVerifyAMoveWhenTheOldAddressIsOffline(): void
    {
        $this->configureEnvironment();
        $this->seedHistory();
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $recorded = new PlaybackSessionState($this->database);
        $recorded->save([
            'source_key' => $scope, 'connection_key' => hash('sha256', 'fixture-session'),
            'owner_key' => hash('sha256', 'fixture-user'), 'server_key' => hash('sha256', self::SERVER),
            'journal_key' => str_repeat('a', 32), 'capture_order' => 1, 'observed_at' => 1767225600000000,
            'is_open' => 0, 'item_id' => null, 'stream_key' => null, 'pending_item_id' => null,
            'pending_stream_key' => null, 'pending_owner_key' => null, 'pending_server_key' => null,
        ]);
        $service = $this->service();
        $this->servers[self::NEW_ENDPOINT] = self::OTHER_SERVER;
        $this->rejects('different_server', fn () => $service->save(self::NEW_ENDPOINT, 'new-key', true, 0));
        $this->servers[self::NEW_ENDPOINT] = self::SERVER;
        $saved = $service->save(self::NEW_ENDPOINT, 'new-key', true, 0);

        self::assertSame(self::SERVER, $saved->boundServerId);
        self::assertSame($scope, $saved->storageScope);
        self::assertSame([
            [self::NEW_ENDPOINT, 'new-key', true],
            [self::NEW_ENDPOINT, 'new-key', true],
        ], $this->probes);
    }

    public function testArtworkObservationCanProtectHistoryBeforeArtworkCollection(): void
    {
        $this->configureEnvironment();
        $this->seedHistory();
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $this->database->getDibi()->update('play_history', [
            'artwork_observation' => ArtworkObservation::encode([
                'itemType' => 'Movie', 'artworkSource' => $scope, 'artworkServerId' => self::SERVER,
            ], new DateTimeImmutable('2026-01-01T00:00:00Z')),
            'artwork_observed_at' => 1767225600000000,
        ])->where('session_key = %s', 'existing-session')->execute();
        $this->servers[self::ENV_ENDPOINT] = self::OTHER_SERVER;

        $this->rejects('different_server', fn () => $this->service()->save(self::ENV_URL, 'new-key', true, 0));
        self::assertSame(0, $this->rowCount());
    }

    public function testEnvironmentMoveBeforeAnyHistoryStillRequiresTheSameServer(): void
    {
        $this->configureEnvironment();
        $this->servers[self::ENV_ENDPOINT] = self::SERVER;
        $this->servers[self::NEW_ENDPOINT] = self::OTHER_SERVER;
        $service = $this->service();
        $this->rejects('different_server', fn () => $service->save(self::NEW_ENDPOINT, 'new-key', true, 0));
        self::assertSame(0, $this->rowCount());
        self::assertSame([
            [self::NEW_ENDPOINT, 'new-key', true],
            [self::ENV_ENDPOINT, 'environment-key', true],
        ], $this->probes);
    }

    public function testInvalidLegacyEnvironmentDoesNotPreventExplicitBrowserSetup(): void
    {
        Container::set('db', $this->database);
        putenv('JELLYFIN_VERIFY_SSL=invalid');
        self::assertSame('unconfigured', JellyfinRuntime::connection()->source);
        self::assertFalse(JellyfinRuntime::connection()->configured());
        self::assertFalse((new JellyfinClient())->configured());

        putenv('JELLYFIN_URL=' . self::ENV_URL);
        self::assertFalse(JellyfinRuntime::connection()->configured());
        putenv('JELLYFIN_API_KEY=environment-key');
        self::assertFalse(JellyfinRuntime::connection()->configured());
        self::assertSame('', JellyfinRuntime::connection()->apiKey());

        $this->servers[self::NEW_ENDPOINT] = self::SERVER;
        $saved = $this->service()->save(self::NEW_ENDPOINT, 'new-key', true, 0);
        self::assertTrue($saved->configured());
        self::assertTrue((new JellyfinClient())->configured());
        self::assertSame(self::NEW_ENDPOINT, (new JellyfinClient())->baseUrl());
        self::assertSame(ThemePlaybackExclusions::serverKey(self::NEW_ENDPOINT), $saved->storageScope);
        self::assertFalse($saved->canRestoreEnvironment);
        self::assertSame([[self::NEW_ENDPOINT, 'new-key', true]], $this->probes);
    }

    public function testAnUnusableLegacyEnvironmentStillProtectsItsArtworkScopeWithoutHistory(): void
    {
        $this->configureEnvironment();
        putenv('JELLYFIN_VERIFY_SSL=invalid');
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        self::assertTrue((new ArtworkRepository($this->database, $scope))->anchor(self::SERVER));
        $this->servers = [self::ENV_ENDPOINT => self::OTHER_SERVER, self::NEW_ENDPOINT => self::OTHER_SERVER];
        $service = $this->service();
        $this->rejects('different_server', fn () => $service->save(self::ENV_URL, 'new-key', true, 0));
        $this->rejects('different_server', fn () => $service->save(self::NEW_ENDPOINT, 'new-key', true, 0));
        $this->servers[self::NEW_ENDPOINT] = self::SERVER;

        $saved = $service->save(self::NEW_ENDPOINT, 'new-key', true, 0);
        self::assertSame($scope, $saved->storageScope);
        self::assertSame(self::SERVER, $saved->boundServerId);
    }

    public function testPendingSamplesNeedIdentityContinuityEvenWithAnIncompleteEnvironment(): void
    {
        putenv('JELLYFIN_URL=' . self::ENV_URL);
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $queued = HistorySampleQueue::forDatabase($this->database);
        try {
            $queued->record([['id' => 'pending-session', 'itemId' => 'pending-film']], new DateTimeImmutable(), static function (): void {
                throw new LogicException('Simulated unavailable History writer');
            });
        } catch (LogicException $e) {
            self::assertSame('Simulated unavailable History writer', $e->getMessage());
        }
        $service = $this->service();
        $this->servers = [self::ENV_ENDPOINT => self::SERVER, self::NEW_ENDPOINT => self::OTHER_SERVER];
        $this->rejects('history_identity_unavailable', fn () => $service->save(self::NEW_ENDPOINT, 'new-key', true, 0));
        $this->rejects('history_identity_unavailable', fn () => $service->save(self::ENV_URL, 'new-key', true, 0));
        self::assertTrue((new ArtworkRepository($this->database, $scope))->anchor(self::SERVER));
        $saved = $service->save(self::ENV_URL, 'new-key', true, 0);
        self::assertSame($scope, $saved->storageScope);
    }

    public function testSameEndpointCannotRelabelAQueuedCaptureDuringTheGuardedWrite(): void
    {
        $this->configureEnvironment();
        putenv('JELLYFIN_VERIFY_SSL=invalid');
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $queued = HistorySampleQueue::forDatabase($this->database);
        $this->servers[self::ENV_ENDPOINT] = self::OTHER_SERVER;
        $service = $this->service();

        self::assertSame(self::OTHER_SERVER, $service->test(self::ENV_URL, 'new-key', true, 0));
        $this->rejects('history_identity_unavailable', fn () => $service->save(
            self::ENV_URL, 'new-key', true, 0,
            beforeWrite: fn () => $queued->capture($scope, fn (): array => $this->capturedSample($scope)),
        ));
        self::assertTrue($queued->hasPendingSamples());
        self::assertSame(0, $this->rowCount());
        $this->rejects('history_identity_unavailable', fn () => $service->save(self::ENV_URL, 'new-key', true, 0));
        $this->rejects('history_identity_unavailable', fn () => $service->test(self::ENV_URL, 'new-key', true, 0));
    }

    public function testAnInFlightCaptureCountsAsPendingEvenBeforeItPublishesAFile(): void
    {
        $this->configureEnvironment();
        $scope = ThemePlaybackExclusions::serverKey(self::ENV_URL);
        $queued = HistorySampleQueue::forDatabase($this->database);
        $this->servers[self::ENV_ENDPOINT] = self::OTHER_SERVER;
        $service = $this->service();
        $queued->capture($scope, function () use ($service, $scope): array {
            $this->rejects('history_identity_unavailable', fn () => $service->save(self::ENV_URL, 'new-key', true, 0));
            return $this->capturedSample($scope);
        });
        self::assertTrue($queued->hasPendingSamples());
        self::assertSame(0, $this->rowCount());
    }

    /** @return array{at:DateTimeImmutable,streams:list<array<string,mixed>>,connections:list<array<string,mixed>>} */
    private function capturedSample(string $scope): array
    {
        $raw = [[
            'Id' => 'pending-session', 'UserId' => 'fixture-user', 'DeviceId' => 'fixture-device',
            'Client' => 'Fixture client', 'ServerId' => self::SERVER,
            'NowPlayingItem' => ['ServerId' => self::SERVER],
        ]];
        $streams = [[
            'id' => 'pending-session', 'itemId' => 'pending-film', 'itemType' => 'Movie',
            'artworkSource' => $scope, 'artworkServerId' => self::SERVER,
            'playbackServer' => hash('sha256', self::SERVER),
        ]];
        return PlaybackSnapshot::create($raw, $streams) + ['at' => new DateTimeImmutable('2026-01-01T00:00:00Z')];
    }

    public function testVerifiedIdentityStaysBoundEvenBeforeHistoryIsWritten(): void
    {
        $service = $this->service();
        $this->servers = [self::ENV_ENDPOINT => self::SERVER, self::NEW_ENDPOINT => self::OTHER_SERVER];
        $saved = $service->save(self::ENV_URL, 'key', true, 0);
        self::assertFalse($saved->canRestoreEnvironment);
        $this->rejects('environment_unavailable', fn () => $service->useEnvironment($saved->revision));
        $this->rejects('different_server', fn () => $service->save(self::NEW_ENDPOINT, 'new-key', true, $saved->revision));
    }

    public function testRuntimeUsesTheSavedConnectionAndKeepsDurableScopesAcrossAMove(): void
    {
        Container::set('db', $this->database);
        $this->configureEnvironment();
        $before = JellyfinRuntime::connection();
        self::assertSame('environment', $before->source);
        $this->servers = [self::ENV_ENDPOINT => self::SERVER, self::NEW_ENDPOINT => self::SERVER];

        $service = $this->service();
        $this->seedHistory();
        $queued = HistorySampleQueue::forDatabase($this->database);
        $streams = [['id' => 'session-queued-before-move', 'itemId' => 'film-queued-before-move']];
        try {
            $queued->record($streams, new DateTimeImmutable('2026-01-01T00:00:00Z'), static function (): void {
                throw new LogicException('Simulated unavailable History writer');
            });
        } catch (LogicException $e) {
            self::assertSame('Simulated unavailable History writer', $e->getMessage());
        }
        $saved = $service->save(self::NEW_ENDPOINT, 'replacement-key', true, 0, 'https://web.example.test');
        $runtime = JellyfinRuntime::connection();
        self::assertSame($saved->endpoint, $runtime->endpoint);
        self::assertSame('replacement-key', $runtime->apiKey());
        self::assertSame($before->storageScope, $runtime->storageScope);
        self::assertSame($before->storageScope, (new ArtworkRepository($this->database))->scope);
        self::assertSame($before->storageScope, (new MovieIdentityRepository($this->database))->serverKey());
        $replayed = [];
        HistorySampleQueue::forDatabase($this->database)->drain(static function (array $pending) use (&$replayed): void {
            $replayed = $pending;
        });
        self::assertSame($streams, $replayed);

        $client = new JellyfinClient();
        self::assertSame(self::NEW_ENDPOINT, $client->baseUrl());
        self::assertSame($before->storageScope, $client->storageScope());
        self::assertSame('https://web.example.test', $client->linkUrl());
        $explicit = new JellyfinClient('http://explicit.example.test', 'explicit-key');
        self::assertSame('http://explicit.example.test', $explicit->baseUrl());
        self::assertSame('http://explicit.example.test', $explicit->linkUrl());

        foreach ([
            ['ServerId' => self::OTHER_SERVER],
            ['ServerId' => self::SERVER, 'NowPlayingItem' => ['ServerId' => self::OTHER_SERVER]],
            ['ServerId' => '', 'NowPlayingItem' => ['ServerId' => self::OTHER_SERVER]],
        ] as $unsafeSession) {
            $wrongServer = new JellyfinClient(connection: $runtime, requester: static fn (): array => [$unsafeSession]);
            $this->rejects('different_server', $wrongServer->sessions(...));
        }
        $service->useEnvironment($saved->revision);
        self::assertSame('environment-key', JellyfinRuntime::connection()->apiKey());
        self::assertSame($before->storageScope, JellyfinRuntime::connection()->storageScope);
    }

    public function testRuntimeFailsClosedWhenTheSavedConfigurationCannotBeRead(): void
    {
        $this->configureEnvironment();
        $this->database->getDibi()->query('CREATE TABLE jellyfin_connection (invalid_schema INT)');
        $runtime = JellyfinRuntime::connection($this->database);
        self::assertSame('unavailable', $runtime->source);
        self::assertFalse($runtime->configured());
        self::assertSame('', $runtime->apiKey());
        self::assertNull(JellyfinClient::forDatabase($this->database)->linkUrl());
    }

    public function testConcurrentSaveAndRestoreCannotBeOverwrittenByOlderVerification(): void
    {
        $this->configureEnvironment();
        $service = $this->service();
        $this->servers[self::ENV_ENDPOINT] = self::SERVER;
        $this->servers[self::NEW_ENDPOINT] = function () use ($service): string {
            $saved = $this->service()->save(self::ENV_ENDPOINT, 'parallel-key', true, 0);
            $service->useEnvironment($saved->revision);
            return self::SERVER;
        };
        $this->rejects('stale_connection', fn () => $service->save(self::NEW_ENDPOINT, 'slow-key', true, 0));
        $restored = $service->resolve();
        self::assertSame(2, $restored->revision);
        self::assertSame('environment', $restored->source);
        self::assertSame(self::SERVER, $restored->boundServerId);
    }

    private function service(): JellyfinConnectionService
    {
        return new JellyfinConnectionService(
            new JellyfinConnectionRepository($this->database),
            function (JellyfinConnection $connection): string {
                $this->probes[] = [$connection->endpoint, $connection->apiKey(), $connection->verifyTls];
                $server = $this->servers[$connection->endpoint] ?? throw new RuntimeException('unexpected endpoint');
                return is_string($server) ? $server : $server($connection);
            },
        );
    }

    private function configureEnvironment(): void
    {
        putenv('JELLYFIN_URL=' . self::ENV_URL);
        putenv('JELLYFIN_API_KEY=environment-key');
    }

    private function seedHistory(): void
    {
        new PlayHistoryRepository($this->database);
        $this->database->getDibi()->insert('play_history', [
            'session_key' => 'existing-session', 'item_id' => 'existing-film', 'item_type' => 'Movie',
            'play_method' => 'DirectPlay', 'watched_sec' => 20, 'runtime_sec' => 40,
            'started_at' => '2026-01-01 01:00:00', 'updated_at' => '2026-01-01 01:00:20', 'is_finished' => 0,
        ])->execute();
    }

    private function rowCount(): int
    {
        return (int) $this->database->getDibi()->select('COUNT(*)')->from('jellyfin_connection')->fetchSingle();
    }

    private function rejects(string $reason, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected the connection operation to be refused.');
        } catch (JellyfinConnectionException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($reason, $e->getMessage());
        }
    }
}
