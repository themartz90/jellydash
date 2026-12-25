<?php

declare(strict_types=1);

use Mk\Framework\Health\HistoryCollectionLog;
use Mk\Framework\Jellyfin\JellyfinConnection;
use PHPUnit\Framework\TestCase;

final class HistoryCollectionLogTest extends TestCase
{
    private function server(string $scope = 'library-a', string $id = JellyfinConnection::PRIMARY_ID): JellyfinConnection
    {
        return new JellyfinConnection('database', 'https://example.invalid', 'test', true, 1, $scope, id: $id);
    }

    public function testTheFirstCheckMakesNoClaimsAboutThePastAndBriefFailuresDoNotAlert(): void
    {
        $log = HistoryCollectionLog::restore($this->server(), null);
        self::assertSame([], $log->entries(1000, 10));
        self::assertNull($log->record(1000, null, 10, 60));
        self::assertNull($log->record(1010, 'unavailable', 10, 60));
        self::assertNull($log->record(1050, 'unavailable', 10, 60));
        self::assertSame([['start' => 1010, 'end' => null, 'cause' => 'unavailable']], $log->entries(1060, 10));
        self::assertNull($log->record(1080, null, 10, 60), 'A success is not confirmation of a long outage.');
        $loaded = HistoryCollectionLog::restore($this->server(), $log->encode());
        self::assertSame([['start' => 1010, 'end' => 1080, 'cause' => 'unavailable']], $loaded->entries(1090, 10));
        self::assertFalse($loaded->overlaps(900, 1010, 1090, 10));
        self::assertTrue($loaded->overlaps(1000, 1011, 1090, 10));
        self::assertTrue($loaded->overlaps(1079, 1085, 1090, 10));
        self::assertFalse($loaded->overlaps(1080, 1090, 1090, 10));
    }

    public function testOnlyARepeatedOutageFollowedByCaptureTransitionsOnce(): void
    {
        $log = HistoryCollectionLog::restore($this->server(), null);
        self::assertNull($log->record(1000, 'unavailable', 10, 60));
        self::assertSame('unavailable', $log->record(1060, 'unavailable', 10, 60));
        $log = HistoryCollectionLog::restore($this->server(), $log->encode());
        self::assertNull($log->record(1070, 'unavailable', 10, 60));
        self::assertNull($log->record(1080, 'authentication', 10, 60));
        self::assertNull($log->record(1090, 'busy', 10, 60));
        self::assertNull($log->record(1100, 'failed', 10, 60));
        self::assertSame('recovered', $log->record(1110, null, 10, 60));
        self::assertNull($log->record(1120, null, 10, 60));
        self::assertSame(['failed', 'busy', 'authentication', 'unavailable'], array_column($log->entries(1120, 10), 'cause'));
    }

    public function testSilenceIsASeparateGapAndCannotConfirmAnOutage(): void
    {
        $log = HistoryCollectionLog::restore($this->server(), null);
        $log->record(1000, null, 10, 60);
        self::assertSame([], $log->entries(1090, 10));
        self::assertSame([], $log->entries(1095, 60));
        self::assertSame([['start' => 1010, 'end' => null, 'cause' => 'worker']], $log->entries(1095, 10));
        self::assertTrue($log->overlaps(1060, 1080, 1095, 10));
        self::assertFalse($log->overlaps(1100, 1150, 1095, 10));
        self::assertNull($log->record(1100, 'unavailable', 10, 60));
        self::assertNull($log->record(1800, 'unavailable', 10, 60));
        self::assertNull($log->record(1820, null, 10, 60));
        self::assertSame([
            ['start' => 1800, 'end' => 1820, 'cause' => 'unavailable'],
            ['start' => 1110, 'end' => 1800, 'cause' => 'worker'],
            ['start' => 1100, 'end' => 1110, 'cause' => 'unavailable'],
            ['start' => 1010, 'end' => 1100, 'cause' => 'worker'],
        ], $log->entries(1820, 10));
    }

    public function testJournalIsBoundedAndNeverReusesAnotherServersHistory(): void
    {
        $log = HistoryCollectionLog::restore($this->server(), null);
        for ($i = 0; $i < 300; $i++) {
            $log->record(1000 + $i * 10, 'busy', 10, 60);
            $log->record(1005 + $i * 10, null, 10, 60);
        }
        $stored = $log->encode();
        self::assertCount(96, $log->entries(4000, 10));
        self::assertLessThan(16000, strlen($stored));
        self::assertStringNotContainsString('example.invalid', $stored);
        self::assertStringNotContainsString('library-a', $stored);
        self::assertSame([], HistoryCollectionLog::restore($this->server('changed'), $stored)->entries(4000, 10));
        self::assertSame([], HistoryCollectionLog::restore($this->server(id: 'another'), $stored)->entries(4000, 10));
        self::assertSame([], HistoryCollectionLog::restore($this->server(), '{')->entries(4000, 10));
        $log->record(4000 + 402 * 86400, null, 10, 60);
        self::assertSame(['worker'], array_column($log->entries(4000 + 402 * 86400, 10), 'cause'));
    }
}
