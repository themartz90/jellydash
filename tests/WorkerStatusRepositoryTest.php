<?php

declare(strict_types=1);

use Mk\Framework\Database;
use Mk\Framework\DatabasePlatform;
use Mk\Framework\Health\WorkerMonitor;
use Mk\Framework\Health\WorkerStatusRepository;
use PHPUnit\Framework\TestCase;

final class WorkerStatusRepositoryTest extends TestCase
{
    private Database $database;
    private WorkerStatusRepository $repository;
    private ?\Dibi\Connection $admin = null;
    private string $databaseName = '';

    protected function setUp(): void
    {
        if (DatabasePlatform::isSqliteDriver(DATABASE_DRIVER_DIBI) && !extension_loaded('sqlite3')) {
            $this->markTestSkipped('The sqlite3 extension is not available.');
        }
        $this->database = $this->isolatedDatabase();
        $this->repository = new WorkerStatusRepository($this->database);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->getDibi()->isConnected()) {
            $this->database->getDibi()->disconnect();
        }
        if ($this->admin !== null && $this->databaseName !== '') {
            if (preg_match('/^jellydash_phpunit_worker_status_[a-z0-9_]+$/', $this->databaseName) !== 1) {
                throw new RuntimeException('Refusing to drop an unsafe temporary database name.');
            }
            $this->admin->query('DROP DATABASE IF EXISTS %n', $this->databaseName);
            $this->admin->disconnect();
        }
    }

    public function testRecordsSuccessFailureAndRecoveryWithoutExposingClaimState(): void
    {
        $this->assertSame([], $this->repository->all());

        $first = $this->repository->start('history', now: 100);
        $this->repository->succeed('history', $first, now: 110);
        $this->repository->fail('history', $this->repository->start('history', now: 120), 'not-safe', now: 130);

        $failed = $this->repository->all()['history'];
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('request_failed', $failed['error_code']);
        $this->assertSame(110, $failed['last_success_at']);
        $this->assertArrayNotHasKey('attempt_token', $failed);
        $this->assertArrayNotHasKey('attempt_sequence', $failed);

        $this->repository->succeed('history', $this->repository->start('history', now: 140), now: 150);
        $recovered = $this->repository->all()['history'];
        $this->assertSame('success', $recovered['status']);
        $this->assertNull($recovered['error_code']);
        $this->assertSame(150, $recovered['last_success_at']);
    }

    public function testNewestSameSecondAttemptWinsAndStaleCompletionDoesNothing(): void
    {
        $older = $this->repository->start('jellyseerr', now: 200);
        $newer = $this->repository->start('jellyseerr', now: 200);
        $this->assertNotSame($older, $newer);

        $this->repository->fail('jellyseerr', $older, now: 210);
        $this->assertSame('running', $this->repository->all()['jellyseerr']['status']);

        $this->repository->succeed('jellyseerr', $newer, now: 220);
        $this->repository->fail('jellyseerr', $older, now: 230);
        $row = $this->repository->all()['jellyseerr'];
        $this->assertSame('success', $row['status']);
        $this->assertSame(220, $row['last_finished_at']);

        $future = $this->repository->start('libraries', now: 400);
        $outOfOrder = $this->repository->start('libraries', now: 300);
        $this->repository->fail('libraries', $outOfOrder, now: 500);
        $this->repository->succeed('libraries', $future, now: 410);
        $this->assertSame('success', $this->repository->all()['libraries']['status']);
    }

    public function testCollectionUpgradePreservesExistingWorkerAndStaleResultsCannotChangeLogOrRetry(): void
    {
        $db = $this->database->getDibi();
        $server = new \Mk\Framework\Jellyfin\JellyfinConnection('database', 'https://test.invalid', 'test', true, 1, 'source');
        $this->repository->succeed('history', $this->repository->start('history', now: 120), now: 122);
        foreach (['history_collection', 'availability_notice'] as $name) {
            $db->query('ALTER TABLE system_status DROP COLUMN %n', $name);
        }
        WorkerStatusRepository::ensureSchema($this->database);
        WorkerStatusRepository::ensureSchema($this->database);
        self::assertSame(122, $this->repository->all()['history']['last_success_at']);
        self::assertSame([], $this->repository->collectionLog($server)->entries(999, 10));
        $first = $this->repository->start('history', now: 130);
        self::assertNull($this->repository->finishHistory($server, $first, 'failed', 'jellyfin_unavailable', 60, 130));
        $stale = $this->repository->start('history', now: 190);
        $new = $this->repository->start('history', now: 190);
        self::assertNull($this->repository->finishHistory($server, $stale, 'failed', 'jellyfin_unavailable', 60, 190));
        $pending = $this->repository->finishHistory($server, $new, 'failed', 'jellyfin_unavailable', 60, 190);
        self::assertNotNull($pending);
        self::assertNull($this->repository->finishHistory($server, $stale, 'success', null, 60, 191));
        self::assertTrue($this->repository->replaceNotice($server, $pending, 'other'));
        self::assertFalse($this->repository->replaceNotice($server, $pending, null));
        self::assertSame([['start' => 130, 'end' => null, 'cause' => 'unavailable']],
            $this->repository->collectionLog($server)->entries(195, 10));
        $status = $this->repository->all()['history'];
        self::assertSame('failed', $status['status']);
        self::assertArrayNotHasKey('history_collection', $status);
        self::assertArrayNotHasKey('availability_notice', $status);
    }

    public function testReportAndRecentJournalUseTheSelectedServerAndLocalizedBoundaries(): void
    {
        $primary = new \Mk\Framework\Jellyfin\JellyfinConnection('database', 'https://test.invalid', 'test', true, 1, 'source', name: 'Living room');
        $secondary = new \Mk\Framework\Jellyfin\JellyfinConnection('database', 'https://other.invalid', 'test', true, 1, 'other',
            id: 'cabinet', name: 'Guest room');
        $first = new DateTimeImmutable('2026-03-29 01:45:00 Europe/Prague');
        $last = new DateTimeImmutable('2026-03-29 03:15:00 Europe/Prague');
        for ($epoch = $first->getTimestamp(); $epoch < $last->getTimestamp(); $epoch += 60) {
            $token = $this->repository->start('history', now: $epoch);
            $this->repository->finishHistory($primary, $token, 'failed', 'jellyfin_unavailable', 60, $epoch);
        }
        $now = $last->getTimestamp();
        $this->repository->finishHistory($primary, $this->repository->start('history', now: $now), 'success', null, 60, $now);
        $source = new \Mk\Framework\Jellyfin\JellyfinReadContext($this->database, $primary);
        $other = new \Mk\Framework\Jellyfin\JellyfinReadContext($this->database, $secondary);
        self::assertTrue(\Mk\Framework\Health\HistoryCoverage::interrupted($source, $first, $last, $now));
        self::assertFalse(\Mk\Framework\Health\HistoryCoverage::interrupted($other, $first, $last, $now));
        self::assertFalse(\Mk\Framework\Health\HistoryCoverage::interrupted($source, null, $first, $now));
        self::assertFalse(\Mk\Framework\Health\HistoryCoverage::interrupted($source, $last, $last->modify('+1 day'), $now));
        $translator = new \Mk\Framework\I18n\Translator(new \Mk\Framework\I18n\Catalog(ROOT_DIR . '/locales'), 'en', 'Europe/Prague');
        $view = new \Mk\Framework\I18n\HistoryCollectionPresentation($translator);
        $recent = $view->recent($this->repository, [$primary, $secondary], $now);
        self::assertCount(1, $recent);
        self::assertSame('Living room', $recent[0]['server']);
        self::assertSame('Jellyfin unavailable', $recent[0]['cause']);
        self::assertStringContainsString('01:45 UTC+01:00', $recent[0]['period']);
        self::assertStringContainsString('03:15 UTC+02:00', $recent[0]['period']);
        self::assertSame('30m', $recent[0]['duration']);
        self::assertFalse($recent[0]['ongoing']);
        self::assertStringNotContainsString('test.invalid', json_encode($recent, JSON_THROW_ON_ERROR));
        self::assertSame([], $view->recent($this->repository, [$secondary], $now));
    }

    public function testSourcesAreIndependent(): void
    {
        $this->repository->succeed('libraries', $this->repository->start('libraries', 'second', 10), 'second', 11);
        $this->assertSame([], $this->repository->all());
        $this->assertSame('success', $this->repository->all('second')['libraries']['status']);
    }

    public function testMonitorPreservesWorkerResultAndOriginalFailureWhenDiagnosticsBreak(): void
    {
        $monitor = new WorkerMonitor($this->repository);
        $this->database->getDibi()->query('DROP TABLE `system_status`');
        $this->assertSame(42, $monitor->run('history', static fn (): int => 42));

        $original = new RuntimeException('worker failed');
        try {
            $monitor->run('history', static function () use ($original): never {
                throw $original;
            });
            $this->fail('The worker exception was not rethrown.');
        } catch (RuntimeException $caught) {
            $this->assertSame($original, $caught);
        }
    }

    public function testMonitorConstructionDoesNotOpenDatabaseAndFactoryFailureIsIsolated(): void
    {
        $monitor = new WorkerMonitor(repositoryFactory: static function (): WorkerStatusRepository {
            throw new RuntimeException('diagnostics unavailable');
        });

        $this->assertSame('ran', $monitor->run('history', static fn (): string => 'ran'));
    }

    public function testObserveTreatsOnlyFalseAsAReportedFailure(): void
    {
        $monitor = new WorkerMonitor($this->repository);
        $this->assertFalse($monitor->observe('playback_delivery', static fn (): bool => false));
        $this->assertSame('delivery_failed', $this->repository->all()['playback_delivery']['error_code']);
        $this->assertSame(0, $monitor->observe('request_delivery', static fn (): int => 0));
        $this->assertSame('success', $this->repository->all()['request_delivery']['status']);
    }

    private function isolatedDatabase(): Database
    {
        if (DatabasePlatform::isSqliteDriver(DATABASE_DRIVER_DIBI)) {
            return Database::sqlite(':memory:');
        }

        $config = [
            'driver' => DATABASE_DRIVER_DIBI,
            'host' => DATABASE_HOST,
            'username' => DATABASE_USERNAME,
            'password' => DATABASE_PASSWORD,
        ];
        if (DATABASE_PORT !== null && DATABASE_PORT !== '') {
            $config['port'] = (int) DATABASE_PORT;
        }
        $this->admin = new \Dibi\Connection($config);
        $this->databaseName = 'jellydash_phpunit_worker_status_' . getmypid() . '_' . bin2hex(random_bytes(4));
        $this->admin->query('CREATE DATABASE %n CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $this->databaseName);
        $config['database'] = $this->databaseName;

        return new Database(new \Dibi\Connection($config));
    }
}
