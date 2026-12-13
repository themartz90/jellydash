<?php

declare(strict_types=1);

use Mk\Framework\Console\PeriodicWorker;
use PHPUnit\Framework\TestCase;

final class PeriodicWorkerTest extends TestCase
{
    public function testSwitchesBetweenActiveAndIdleIntervals(): void
    {
        $states = [true, false, true];
        $sleptBetweenIterations = [];
        $currentSleep = 0;

        $worker = new PeriodicWorker(
            static function () use (&$states, &$sleptBetweenIterations, &$currentSleep): bool {
                if ($currentSleep > 0) {
                    $sleptBetweenIterations[] = $currentSleep;
                    $currentSleep = 0;
                }

                return array_shift($states) ?? false;
            },
            static function (int $seconds) use (&$currentSleep): void {
                $currentSleep += $seconds;
            },
            static function (\Throwable $error): void {
                self::fail('Unexpected exception: ' . $error->getMessage());
            },
            static function (): void {
                self::fail('Connection reset should not run when iterations succeed.');
            },
            activeInterval: 5,
            idleInterval: 15,
            maxIterations: 3,
        );

        $worker->run();

        self::assertSame([5, 15], $sleptBetweenIterations);
        self::assertSame(0, $currentSleep);
    }

    public function testStopsImmediatelyDuringInterruptibleSleep(): void
    {
        $sleepTicks = 0;
        $worker = null;

        $worker = new PeriodicWorker(
            static fn (): bool => true,
            static function (int $seconds) use (&$sleepTicks, &$worker): void {
                $sleepTicks += $seconds;
                if ($sleepTicks === 2) {
                    $worker?->requestStop();
                }
            },
            static function (\Throwable $error): void {
                self::fail('Unexpected exception: ' . $error->getMessage());
            },
            static function (): void {
            },
            activeInterval: 30,
            maxIterations: 5,
        );

        $worker->run();

        self::assertTrue($worker->stopped());
        self::assertSame(2, $sleepTicks);
    }

    public function testLogsErrorsAndResetsConnectionsOnlyOnDatabaseExceptions(): void
    {
        $iteration = 0;
        $logged = [];
        $resets = 0;

        $worker = new PeriodicWorker(
            static function () use (&$iteration): bool {
                ++$iteration;
                if ($iteration === 1) {
                    throw new \RuntimeException('transient network timeout');
                }
                if ($iteration === 2) {
                    throw new \PDOException('server has gone away');
                }

                return true;
            },
            static function (int $seconds): void {
            },
            static function (\Throwable $error) use (&$logged): void {
                $logged[] = $error->getMessage();
            },
            static function () use (&$resets): void {
                ++$resets;
            },
            activeInterval: 1,
            maxIterations: 3,
        );

        $worker->run();

        self::assertSame(3, $iteration);
        self::assertSame(['transient network timeout', 'server has gone away'], $logged);
        self::assertSame(1, $resets);
    }

    public function testEntrypointUsesPersistentWatchersAndGuardsUnconfiguredSeerr(): void
    {
        $entrypoint = (string) file_get_contents(ROOT_DIR . '/docker/entrypoint.sh');

        self::assertStringContainsString('bin/console.php artwork:watch', $entrypoint);
        self::assertStringContainsString('bin/console.php downloads:watch', $entrypoint);
        self::assertStringContainsString('bin/console.php artwork:expire --watch', $entrypoint);
        self::assertStringContainsString('JELLYSEER_URL', $entrypoint);
        self::assertStringContainsString('JELLYSEER_API_TOKEN', $entrypoint);
    }
}
