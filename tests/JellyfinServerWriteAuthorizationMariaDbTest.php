<?php

declare(strict_types=1);

use Dibi\Connection;
use Mk\Framework\Authorization;
use Mk\Framework\Database;
use Mk\Framework\DatabasePlatform;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinConnectionRepository;
use Mk\Framework\Jellyfin\JellyfinConnectionService;
use Mk\Framework\JellyfinConnectionWeb;
use PHPUnit\Framework\TestCase;

final class JellyfinServerWriteAuthorizationMariaDbTest extends TestCase
{
    private const PRIMARY = 'https://primary.example.test';
    private const SECONDARY = 'https://secondary.example.test';

    private ?Connection $admin = null;
    private Connection $writer;
    private Connection $peer;
    private string $fixtureName = '';
    private JellyfinConnectionRepository $repository;
    private JellyfinConnectionService $service;
    private Authorization $auth;
    private int $actor;
    private array $previousSession = [];
    /** @var array<string, string|false> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        if (DatabasePlatform::isSqliteDriver(DATABASE_DRIVER_DIBI)) {
            self::markTestSkipped('Exercises MariaDB transaction and locking semantics.');
        }

        foreach ([
            'AUTH_ENABLED' => 'true',
            'JELLYFIN_URL' => self::PRIMARY,
            'JELLYFIN_API_TOKEN' => 'synthetic-primary-key',
            'JELLYFIN_API_KEY' => '',
            'JELLYFIN_VERIFY_SSL' => 'true',
            'JELLYFIN_LINK_URL' => '',
        ] as $key => $value) {
            $this->previousEnvironment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        $this->previousSession = $_SESSION ?? [];
        $_SESSION = [];

        $config = [
            'driver' => 'mysqli', 'host' => DATABASE_HOST, 'username' => DATABASE_USERNAME,
            'password' => DATABASE_PASSWORD, 'port' => (int) (DATABASE_PORT ?? 3306),
        ];
        $this->admin = new Connection($config);
        $this->fixtureName = 'jellydash_phpunit_server_auth_' . bin2hex(random_bytes(8));
        $this->admin->query('CREATE DATABASE %n CHARACTER SET utf8mb4', $this->fixtureName);
        $config['database'] = $this->fixtureName;
        $this->writer = new Connection($config);
        $this->peer = new Connection($config);

        $db = new Database($this->writer);
        $db->ensureAuthSchema();
        $this->actor = $db->addAuthUser('manager', 'synthetic-password', 'Manager', Authorization::ROLE_ADMIN);
        $this->auth = new Authorization($db);
        self::assertTrue($this->auth->userLogin('manager', 'synthetic-password'));

        $this->repository = new JellyfinConnectionRepository($db);
        $this->service = new JellyfinConnectionService(
            $this->repository,
            static fn (JellyfinConnection $connection): string => match ($connection->endpoint) {
                self::PRIMARY => 'primary-fixture',
                self::SECONDARY => 'secondary-fixture',
                default => throw new LogicException('Unexpected fixture endpoint.'),
            },
        );
    }

    protected function tearDown(): void
    {
        if ($this->previousEnvironment === []) {
            return;
        }
        try {
            if (isset($this->writer)) {
                $this->writer->disconnect();
            }
            if (isset($this->peer)) {
                $this->peer->disconnect();
            }
            if ($this->admin !== null && $this->fixtureName !== '') {
                $this->admin->query('DROP DATABASE IF EXISTS %n', $this->fixtureName);
                $this->admin->disconnect();
            }
        } finally {
            $_SESSION = $this->previousSession;
            foreach ($this->previousEnvironment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    public function testFirstSecondaryInsertFailureRollsBackTheOriginalPin(): void
    {
        $this->writer->nativeQuery(<<<'SQL'
            CREATE TRIGGER fixture_fail_secondary BEFORE INSERT ON jellyfin_secondary_connections
            FOR EACH ROW BEGIN
                SET @fixture_seen_revision = (SELECT config_revision FROM jellyfin_connection WHERE id = 'jellyfin-primary');
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejection';
            END
            SQL);
        $beforeWrite = JellyfinConnectionWeb::beforeWrite($this->auth, $this->actor);
        $this->assertSaveRejected('storage_failed', $beforeWrite);
        self::assertSame(1, (int) $this->writer->nativeQuery('SELECT @fixture_seen_revision')->fetchSingle());
        $this->assertOriginalIsUnpinned();

        $this->writer->query('DROP TRIGGER fixture_fail_secondary');
        $added = $this->service->saveSecondary(null, 'Secondary', self::SECONDARY, 'synthetic-secondary-key', true, 0,
            beforeWrite: $beforeWrite);
        self::assertSame('secondary-fixture', $added->boundServerId);
        self::assertSame('primary-fixture', $this->service->resolve()->boundServerId);
        self::assertSame(1, $this->service->resolve()->revision);
        self::assertNull($this->repository->read()['credential_envelope'] ?? null);
    }

    public function testWriteRecheckSeesRoleDowngradePastRepeatableReadSnapshot(): void
    {
        $this->writer->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $beforeWrite = JellyfinConnectionWeb::beforeWrite($this->auth, $this->actor);
        $this->assertSaveRejected('access_changed', function () use ($beforeWrite): void {
            self::assertSame(1, (int) $this->writer->nativeQuery('SELECT @@in_transaction')->fetchSingle());
            self::assertSame(Authorization::ROLE_ADMIN, $this->role($this->writer));
            $this->peer->query('UPDATE users SET role = %i, auth_generation = auth_generation + 1 WHERE id = %i',
                Authorization::ROLE_USER, $this->actor);
            self::assertSame(Authorization::ROLE_USER, $this->role($this->peer));
            self::assertSame(Authorization::ROLE_ADMIN, $this->role($this->writer));
            $beforeWrite();
        });
        $this->assertOriginalIsUnpinned();
        self::assertSame(Authorization::ROLE_USER, $this->role($this->writer));
    }

    private function role(Connection $connection): int
    {
        return (int) $connection->select('role')->from('users')->where('id = %i', $this->actor)->fetchSingle();
    }

    private function assertSaveRejected(string $reason, callable $beforeWrite): void
    {
        try {
            $this->service->saveSecondary(null, 'Secondary', self::SECONDARY, 'synthetic-secondary-key', true, 0,
                beforeWrite: $beforeWrite);
            self::fail('Expected the secondary save to be rejected.');
        } catch (JellyfinConnectionException $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame($reason, $error->getMessage());
        }
    }

    private function assertOriginalIsUnpinned(): void
    {
        self::assertSame(0, (int) $this->writer->nativeQuery('SELECT @@in_transaction')->fetchSingle());
        self::assertNull($this->repository->read());
        self::assertSame([], $this->repository->secondaryRows());
        $original = $this->service->resolve();
        self::assertSame('environment', $original->source);
        self::assertSame(0, $original->revision);
        self::assertNull($original->boundServerId);
    }
}
