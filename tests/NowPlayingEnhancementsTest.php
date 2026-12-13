<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\JellyfinSessionMapper;
use Mk\Framework\Jellyfin\NowPlayingPresentation;
use PHPUnit\Framework\TestCase;

final class NowPlayingEnhancementsTest extends TestCase
{
    public function testMapsActiveSubtitlesTranscodeTelemetryAndEstimatedFinishTime(): void
    {
        $mapper = new JellyfinSessionMapper();
        $result = $mapper->map([[
            'Id' => 'sess-transcode-1',
            'UserName' => 'Alice',
            'Client' => 'Jellyfin Web',
            'DeviceName' => 'Chrome',
            'NowPlayingItem' => [
                'Id' => 'movie-1',
                'Type' => 'Movie',
                'Name' => 'Dune',
                'RunTimeTicks' => 7_200 * 10_000_000,
                'MediaStreams' => [
                    ['Type' => 'Video', 'Index' => 0, 'Codec' => 'hevc', 'Height' => 2160],
                    ['Type' => 'Audio', 'Index' => 1, 'Codec' => 'truehd'],
                    [
                        'Type' => 'Subtitle',
                        'Index' => 2,
                        'Codec' => 'pgssub',
                        'Language' => 'eng',
                        'DisplayTitle' => 'English - PGSSUB',
                        'DeliveryMethod' => 'Encode',
                    ],
                ],
                'MediaSources' => [['Container' => 'mkv']],
            ],
            'PlayState' => [
                'PositionTicks' => 1_800 * 10_000_000,
                'IsPaused' => false,
                'PlayMethod' => 'Transcode',
                'SubtitleStreamIndex' => 2,
                'PlaybackRate' => 1.0,
            ],
            'TranscodingInfo' => [
                'VideoCodec' => 'h264',
                'AudioCodec' => 'aac',
                'Container' => 'ts',
                'IsVideoDirect' => false,
                'IsAudioDirect' => false,
                'CompletionPercentage' => 42.6,
                'Framerate' => 84.3,
                'IsThrottled' => true,
                'HardwareAccelerationType' => 'vaapi',
                'TranscodeReasons' => ['SubtitleCodecNotSupported'],
            ],
        ]]);

        $stream = $result['streams'][0];
        self::assertSame('English - PGSSUB', $stream['subtitleTrack']);
        self::assertTrue($stream['subtitleBurnIn']);
        self::assertSame(43, $stream['transcodeProgressPct']);
        self::assertSame(84, $stream['transcodeFps']);
        self::assertTrue($stream['transcodeThrottled']);
        self::assertSame('VAAPI', $stream['transcodeHwAccel']);
        self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $stream['endsAt']);
        self::assertIsInt($stream['displayFacts']['endsAtEpoch']);

        $catalog = new Catalog(ROOT_DIR . '/locales');
        $english = (new NowPlayingPresentation(new Translator($catalog, 'en', 'UTC')))->stream($stream);
        self::assertSame('43%', $english['transcodeProgressLabel']);
        self::assertSame('84 fps', $english['transcodeFpsLabel']);
        self::assertStringStartsWith('Ends ', $english['endsAt']);

        $czech = (new NowPlayingPresentation(new Translator($catalog, 'cs', 'UTC')))->stream($stream);
        self::assertStringStartsWith('Končí v ', $czech['endsAt']);
    }

    public function testSubtitlesFallbackAndOmitFinishTimeWhenPausedOrLive(): void
    {
        $mapper = new JellyfinSessionMapper();
        $result = $mapper->map([
            [
                'Id' => 'sess-paused',
                'UserName' => 'Bob',
                'NowPlayingItem' => [
                    'Id' => 'movie-2',
                    'Type' => 'Movie',
                    'Name' => 'Arrival',
                    'RunTimeTicks' => 3_600 * 10_000_000,
                    'MediaStreams' => [
                        ['Type' => 'Video', 'Index' => 0, 'Codec' => 'h264', 'Height' => 1080],
                        ['Type' => 'Subtitle', 'Index' => 3, 'Codec' => 'subrip', 'DisplayLanguage' => 'Czech', 'DeliveryMethod' => 'External'],
                    ],
                ],
                'PlayState' => [
                    'PositionTicks' => 600 * 10_000_000,
                    'IsPaused' => true,
                    'PlayMethod' => 'DirectPlay',
                    'SubtitleStreamIndex' => 3,
                ],
            ],
            [
                'Id' => 'sess-off',
                'UserName' => 'Cara',
                'NowPlayingItem' => [
                    'Id' => 'movie-3',
                    'Type' => 'Movie',
                    'Name' => 'Heat',
                    'RunTimeTicks' => 3_600 * 10_000_000,
                    'MediaStreams' => [
                        ['Type' => 'Subtitle', 'Index' => 2, 'Codec' => 'subrip', 'DisplayTitle' => 'English SRT'],
                    ],
                ],
                'PlayState' => [
                    'PositionTicks' => 600 * 10_000_000,
                    'IsPaused' => false,
                    'PlayMethod' => 'Transcode',
                    'SubtitleStreamIndex' => -1,
                ],
                'TranscodingInfo' => [
                    'HardwareAccelerationType' => 'none',
                    'IsVideoDirect' => true,
                    'IsAudioDirect' => false,
                ],
            ],
            [
                'Id' => 'sess-live',
                'UserName' => 'Dan',
                'NowPlayingItem' => [
                    'Id' => 'ch-1',
                    'Type' => 'TvChannel',
                    'Name' => 'News 24',
                    'CurrentProgram' => [
                        'Name' => 'Evening Bulletin',
                        'StartDate' => gmdate('c', time() - 600),
                        'EndDate' => gmdate('c', time() + 1200),
                    ],
                ],
                'PlayState' => ['PositionTicks' => 100 * 10_000_000, 'IsPaused' => false],
            ],
        ]);

        $paused = $result['streams'][0];
        self::assertSame('Czech SRT', $paused['subtitleTrack']);
        self::assertFalse($paused['subtitleBurnIn']);
        self::assertSame('', $paused['endsAt']);
        self::assertNull($paused['displayFacts']['endsAtEpoch']);

        $off = $result['streams'][1];
        self::assertSame('', $off['subtitleTrack']);
        self::assertFalse($off['subtitleBurnIn']);
        self::assertSame('', $off['transcodeHwAccel']);

        $live = $result['streams'][2];
        self::assertSame('', $live['endsAt']);
        self::assertNull($live['displayFacts']['endsAtEpoch']);
    }

    public function testMultiServerTemplateEmbedsSharedHeaderMetrics(): void
    {
        $multiTemplate = (string) file_get_contents(TEMPLATES_DIR . '/now_playing/multiple.twig');
        $cardTemplate = (string) file_get_contents(TEMPLATES_DIR . '/now_playing/_stream_card.twig');

        self::assertStringContainsString('{% embed "_header_metrics.twig" %}', $multiTemplate);
        self::assertStringContainsString('data-stat="watch_today"', $multiTemplate);
        self::assertStringContainsString('data-stat-block="bandwidth"', $multiTemplate);
        self::assertStringContainsString('data-stat-block="transcoding"', $multiTemplate);
        self::assertStringContainsString('data-progress-ends', $cardTemplate);
        self::assertStringContainsString('stream-diagnostics-metrics', $cardTemplate);
        self::assertStringContainsString('subtitle_burn_in', $cardTemplate);
    }
}
