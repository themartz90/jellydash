<?php

declare(strict_types=1);

use Mk\Framework\Console\HistoryWatcher;
use PHPUnit\Framework\TestCase;

final class HistoryWatcherTest extends TestCase
{
    public function testAdaptiveIntervalsUseActiveCadenceWhenPlayingAndIdleOtherwise(): void
    {
        $results = [true, false, true];
        $index = 0;
        $sleepCounts = [];
        $currentBatch = 0;

        $watcher = new HistoryWatcher(
            static function () use ($results, &$index, &$sleepCounts, &$currentBatch): bool {
                if ($index > 0) {
                    $sleepCounts[] = $currentBatch;
                    $currentBatch = 0;
                }
                return $results[$index++] ?? false;
            },
            static fn (): bool => false,
            static function (int $seconds) use (&$currentBatch): void {
                $currentBatch += $seconds;
            },
            static function (Throwable $error): void {
                throw $error;
            },
            static function (): void {
            },
            idleInterval: 10,
            maxIterations: 3,
        );

        $watcher->run();

        self::assertSame(3, $index);
        self::assertSame([5, 10], $sleepCounts);
    }

    public function testActiveIntervalNeverExceedsConfiguredIdleInterval(): void
    {
        self::assertSame(5, HistoryWatcher::activeInterval(10));
        self::assertSame(5, HistoryWatcher::activeInterval(30));
        self::assertSame(3, HistoryWatcher::activeInterval(3));
        self::assertSame(1, HistoryWatcher::activeInterval(0));
    }

    public function testDatabaseErrorTriggersConnectionResetAndContinuesLoop(): void
    {
        $attempts = 0;
        $logged = 0;
        $resets = 0;

        $watcher = new HistoryWatcher(
            static function () use (&$attempts): bool {
                $attempts++;
                if ($attempts === 1) {
                    throw new Dibi\DriverException('MySQL server has gone away');
                }
                return false;
            },
            static fn (): bool => false,
            static function (int $seconds): void {
            },
            static function () use (&$logged): void {
                $logged++;
            },
            static function () use (&$resets): void {
                $resets++;
            },
            idleInterval: 2,
            maxIterations: 2,
        );

        $watcher->run();

        self::assertSame(2, $attempts);
        self::assertSame(1, $logged);
        self::assertSame(1, $resets);
    }

    public function testYieldsImmediatelyWhenSecondaryServersAreEnabled(): void
    {
        $polls = 0;
        $watcher = new HistoryWatcher(
            static function () use (&$polls): bool {
                $polls++;
                return false;
            },
            static fn (): bool => true,
            static function (int $seconds): void {
            },
            static function (): void {
            },
            static function (): void {
            },
            idleInterval: 10,
            maxIterations: 5,
        );

        $watcher->run();

        self::assertSame(0, $polls);
        self::assertFalse($watcher->stopped());
    }
}
