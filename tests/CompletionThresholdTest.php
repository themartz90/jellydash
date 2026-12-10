<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Jellyfin\CompletionThreshold;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use PHPUnit\Framework\TestCase;

final class CompletionThresholdTest extends TestCase
{
    public function testParserAcceptsWholePercentagesFromFiftyToOneHundred(): void
    {
        self::assertSame(50, CompletionThreshold::parse('50'));
        self::assertSame(85, CompletionThreshold::parse('85'));
        self::assertSame(90, CompletionThreshold::parse('90'));
        self::assertSame(100, CompletionThreshold::parse('100'));
        self::assertNull(CompletionThreshold::parse('49'));
        self::assertNull(CompletionThreshold::parse('101'));
        self::assertNull(CompletionThreshold::parse('0'));
        self::assertNull(CompletionThreshold::parse('-10'));
        self::assertNull(CompletionThreshold::parse('90.5'));
        self::assertNull(CompletionThreshold::parse('090'));
        self::assertNull(CompletionThreshold::parse('abc'));
        self::assertNull(CompletionThreshold::parse(null));
    }

    public function testSettingDefaultsToNinetyAndControlsCompletionBoundary(): void
    {
        $previous = AppSettings::get('completion_threshold_pct');
        try {
            AppSettings::set('completion_threshold_pct', null);
            self::assertSame(90, CompletionThreshold::percent());
            self::assertFalse(PlayHistoryRepository::isPlayFinished(899, 1000));
            self::assertTrue(PlayHistoryRepository::isPlayFinished(900, 1000));

            AppSettings::set('completion_threshold_pct', '80');
            self::assertSame(80, CompletionThreshold::percent());
            self::assertFalse(PlayHistoryRepository::isPlayFinished(799, 1000));
            self::assertTrue(PlayHistoryRepository::isPlayFinished(800, 1000));

            AppSettings::set('completion_threshold_pct', 'invalid');
            self::assertSame(90, CompletionThreshold::percent());
        } finally {
            AppSettings::set('completion_threshold_pct', $previous);
        }
    }
}
