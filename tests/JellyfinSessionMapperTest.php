<?php

use Mk\Framework\Jellyfin\JellyfinSessionMapper;
use PHPUnit\Framework\TestCase;

final class JellyfinSessionMapperTest extends TestCase
{
    public function testFiltersNonPlaybackSessionsAndMapsActiveStreams(): void
    {
        $mapper = new JellyfinSessionMapper('http://jellyfin.local:8096');

        $result = $mapper->map([
            $this->episodeSession(),
            $this->dashboardGhost(),
            $this->unknownTypeSession(),
            $this->idleSession(),
        ]);

        $this->assertSame(1, count($result['streams']));
        $this->assertSame(3, $result['hidden_count']);
        $this->assertStringContainsString('Web Dashboard', $result['hidden_sources']);

        $stream = $result['streams'][0];
        $this->assertSame('TV - Episode', $stream['kindLabel']);
        $this->assertSame('Episode', $stream['itemType']);
        $this->assertSame('item-1', $stream['itemId']);
        $this->assertSame('user-1', $stream['userId']);
        $this->assertSame('It Reaches Out', $stream['itemName']);
        $this->assertSame('The Expanse', $stream['seriesName']);
        $this->assertSame('S3 E8', $stream['seasonEp']);
        $this->assertSame('TV Shows', $stream['library']);
        $this->assertFalse($stream['libraryResolved']);
        $this->assertSame(750, $stream['watchedSec']);
        $this->assertSame(3000, $stream['runtimeSec']);
        $this->assertSame('The Expanse', $stream['title']);
        $this->assertSame('S3 - E8 - It Reaches Out', $stream['subtitle']);
        $this->assertSame('Maya Okafor', $stream['user']);
        $this->assertSame('MO', $stream['initials']);
        $this->assertSame(
            '/api/image.php?user=user-1&maxWidth=80&tag=maya-face',
            $stream['avatarUrl']
        );
        $this->assertSame('Living Room Shield - Android TV', $stream['deviceLine']);
        $this->assertSame('4K HEVC HDR', $stream['quality']);
        $this->assertTrue($stream['isTranscode']);
        $this->assertFalse($stream['isDirect']);
        $this->assertSame('Audio Transcode', $stream['methodLabel']);
        $this->assertFalse($stream['isPaused']);
        $this->assertSame(1.0, $stream['playbackRate']);
        $this->assertSame('Now Playing', $stream['statusLabel']);
        $this->assertSame('25%', $stream['progressPct']);
        $this->assertSame('12:30 / 50:00', $stream['timeLabel']);
        $this->assertSame('38 min left', $stream['remaining']);
        $this->assertSame(12000000, $stream['bitrate']);
        $this->assertSame('12 Mbps', $stream['bitrateLabel']);
        $this->assertStringContainsString('/api/image.php?item=series-1&type=Backdrop', $stream['backdrop']);
        $this->assertSame('HEVC', $stream['sourceVideoCodec']);
        $this->assertSame('AAC', $stream['targetAudioCodec']);
        $this->assertTrue($stream['isVideoDirect']);
        $this->assertFalse($stream['isAudioDirect']);
        $this->assertSame('HEVC', $stream['videoPath']);
        $this->assertSame('AC3 → AAC', $stream['audioPath']);
        $this->assertSame('MKV → TS', $stream['containerPath']);
        $this->assertSame('HEVC · AC3 · MKV', $stream['sourceMediaLabel']);
        $this->assertSame('HEVC · AAC · TS', $stream['outputMediaLabel']);
        $this->assertSame(['Image-based subtitles'], $stream['transcodeReasons']);
        $this->assertSame('stream-diagnostics-84097828fc31', $stream['diagnosticsId']);
    }

    public function testAudioTrackCannotClaimAConvertedVideoStream(): void
    {
        $session = $this->episodeSession();
        $session['NowPlayingItem']['Type'] = 'Audio';
        $session['NowPlayingItem']['MediaStreams'] = [['Type' => 'Audio', 'Codec' => 'ac3']];
        $session['TranscodingInfo'] = ['IsVideoDirect' => false, 'IsAudioDirect' => false, 'AudioCodec' => 'aac'];
        $stream = (new JellyfinSessionMapper())->map([$session])['streams'][0];
        self::assertSame('Audio Transcode', $stream['methodLabel']);
        self::assertSame('AC3 → AAC', $stream['quality']);
        self::assertSame('', $stream['displayFacts']['quality']['suffix']);
        self::assertSame('AC3 → AAC', $stream['displayFacts']['quality']['source']);
    }

    public function testConversionDoesNotImplyAnUnsupportedCodec(): void
    {
        $mapper = new JellyfinSessionMapper();
        foreach ([
            [false, true, ['ContainerBitrateExceedsLimit'], ['Container bitrate exceeds the limit']],
            [true, false, ['AudioChannelsNotSupported'], ['Audio channel count not supported']],
            [false, false, [], []],
            [false, false, ['VideoCodecNotSupported', 'VideoCodecNotSupported'], ['Video codec not supported']],
            [true, false, 'AudioCodecNotSupported, AudioChannelsNotSupported', ['Audio codec not supported', 'Audio channel count not supported']],
            [true, false, [' ', null, ['invalid'], 5, 'FutureReason'], ['Future Reason']],
        ] as [$video, $audio, $reasons, $expected]) {
            $session = $this->episodeSession();
            $session['TranscodingInfo'] = [
                'IsVideoDirect' => $video, 'IsAudioDirect' => $audio, 'TranscodeReasons' => $reasons,
            ];
            $stream = $mapper->map([$session])['streams'][0];
            self::assertSame($expected, $stream['transcodeReasons']);
            self::assertSame($expected, array_column($stream['displayFacts']['reasons'], 'label'));
        }
    }

    public function testMissingDirectFlagsKeepConversionTypeUnknown(): void
    {
        $session = $this->episodeSession();
        unset($session['TranscodingInfo']);
        $stream = (new JellyfinSessionMapper())->map([$session])['streams'][0];
        self::assertNull($stream['isVideoDirect']);
        self::assertNull($stream['isAudioDirect']);
        self::assertSame('Transcoding', $stream['methodLabel']);
        self::assertSame([], $stream['transcodeReasons']);
        self::assertStringNotContainsString('Video transcode', $stream['quality']);
    }

    public function testDirectMovieMapsTitleAndRuntimeSubtitle(): void
    {
        $mapper = new JellyfinSessionMapper();
        $result = $mapper->map([$this->movieSession()]);

        $stream = $result['streams'][0];
        $this->assertSame('Movie', $stream['kindLabel']);
        $this->assertSame('Arrival', $stream['title']);
        $this->assertSame('2016 - Sci-Fi - 1h 56m', $stream['subtitle']);
        $this->assertSame('1080p H264 SDR', $stream['quality']);
        $this->assertSame('18 Mbps', $stream['bitrateLabel']);
        $this->assertSame('H.264', $stream['videoPath']);
        $this->assertFalse($stream['isTranscode']);
        $this->assertTrue($stream['isDirect']);
        $this->assertSame('Direct Play', $stream['methodLabel']);
        $this->assertFalse($stream['libraryResolved']);
        $this->assertSame('', $stream['avatarUrl']);
        $this->assertStringContainsString('/api/image.php?item=item-2&type=Backdrop', $stream['backdrop']);
    }

    public function testFallbackStreamIdentityDistinguishesDevicesPlayingTheSameItem(): void
    {
        $first = $this->movieSession();
        $second = $this->movieSession();
        unset($first['Id'], $second['Id']);
        $second['DeviceName'] = 'Bedroom TV';
        $second['UserId'] = 'user-3';

        $streams = (new JellyfinSessionMapper())->map([$first, $second])['streams'];

        $this->assertStringStartsWith('stream-', $streams[0]['id']);
        $this->assertNotSame($streams[0]['id'], $streams[1]['id']);
    }

    public function testDetailsLinkUsesTheBrowserEndpointAndMatchingServerIdentity(): void
    {
        $mapper = new JellyfinSessionMapper('http://internal.test:8096', browserBaseUrl: 'https://watch.test/media',
            boundServerId: 'original');
        $valid = $this->movieSession();
        $valid['ServerId'] = 'original';
        $conflict = $valid;
        $conflict['NowPlayingItem']['ServerId'] = 'other';
        $badId = $valid;
        $badId['NowPlayingItem']['Id'] = 'bad&id=another';
        $live = $valid;
        $live['NowPlayingItem']['Type'] = 'TvChannel';
        $missing = $this->movieSession();
        $streams = $mapper->map([$valid, $conflict, $badId, $live, $missing])['streams'];
        $expected = 'https://watch.test/media/web/#/details?id=item-2&serverId=original';
        self::assertSame([$expected, '', '', '', $expected], array_column($streams, 'jellyfinUrl'));
        self::assertSame('', (new JellyfinSessionMapper(browserBaseUrl: 'https://watch.test'))->map([$missing])['streams'][0]['jellyfinUrl']);
    }

    public function testMissingRuntimeUsesUnknownEndpointAndRemainingTime(): void
    {
        $session = $this->movieSession();
        unset($session['NowPlayingItem']['RunTimeTicks']);

        $stream = (new JellyfinSessionMapper())->map([$session])['streams'][0];

        $this->assertSame('25:00 / Unknown', $stream['timeLabel']);
        $this->assertSame('Remaining time unknown', $stream['remaining']);
        $this->assertSame('0%', $stream['progressPct']);
    }

    public function testKnownZeroRemainingTimeStillDisplaysZeroMinutes(): void
    {
        $session = $this->movieSession();
        $session['PlayState']['PositionTicks'] = $session['NowPlayingItem']['RunTimeTicks'];

        $stream = (new JellyfinSessionMapper())->map([$session])['streams'][0];

        $this->assertSame('1:56:00 / 1:56:00', $stream['timeLabel']);
        $this->assertSame('0 min left', $stream['remaining']);
        $this->assertSame('100%', $stream['progressPct']);
    }

    public function testPausedMissingRuntimeKeepsPausedStateWithUnknownRemainingTime(): void
    {
        $session = $this->movieSession();
        unset($session['NowPlayingItem']['RunTimeTicks']);
        $session['PlayState']['IsPaused'] = true;

        $stream = (new JellyfinSessionMapper())->map([$session])['streams'][0];

        $this->assertTrue($stream['isPaused']);
        $this->assertSame('Paused', $stream['statusLabel']);
        $this->assertSame('Remaining time unknown', $stream['remaining']);
    }

    public function testLiveTvKeepsItsProgramTimeOverrides(): void
    {
        $session = $this->movieSession();
        $session['NowPlayingItem']['Type'] = 'TvChannel';
        unset($session['NowPlayingItem']['RunTimeTicks']);
        $session['NowPlayingItem']['CurrentProgram'] = [
            'Name' => 'Live programme',
            'StartDate' => gmdate('c', time() - 60),
            'EndDate' => gmdate('c', time() + 60),
        ];

        $stream = (new JellyfinSessionMapper())->map([$session])['streams'][0];

        $this->assertTrue($stream['isLive']);
        $this->assertNotSame('25:00 / Unknown', $stream['timeLabel']);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2} - \d{2}:\d{2}$/', $stream['timeLabel']);
        $this->assertNotSame('Remaining time unknown', $stream['remaining']);
    }

    /**
     * @return array<string, mixed>
     */
    private function episodeSession(): array
    {
        return [
            'Id' => 'session-1',
            'UserId' => 'user-1',
            'UserName' => 'Maya Okafor',
            'UserPrimaryImageTag' => 'maya-face',
            'Client' => 'Android TV',
            'DeviceName' => 'Living Room Shield',
            'PlayState' => [
                'PositionTicks' => 7500000000,
                'PlayMethod' => 'Transcode',
            ],
            'TranscodingInfo' => [
                'Bitrate' => 12000000,
                'Height' => 1080,
                'IsVideoDirect' => true,
                'IsAudioDirect' => false,
                'AudioCodec' => 'aac',
                'Container' => 'ts',
                'TranscodeReasons' => ['SubtitleIsImageBased'],
            ],
            'NowPlayingItem' => [
                'Id' => 'item-1',
                'Type' => 'Episode',
                'SeriesId' => 'series-1',
                'ParentBackdropItemId' => 'series-1',
                'SeriesName' => 'The Expanse',
                'Name' => 'It Reaches Out',
                'ParentIndexNumber' => 3,
                'IndexNumber' => 8,
                'RunTimeTicks' => 30000000000,
                'MediaStreams' => [
                    [
                        'Type' => 'Video',
                        'Height' => 2160,
                        'Codec' => 'hevc',
                        'DisplayTitle' => '4K HEVC HDR',
                    ],
                    [
                        'Type' => 'Audio',
                        'Codec' => 'ac3',
                    ],
                ],
                'MediaSources' => [
                    [
                        'Container' => 'mkv',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function movieSession(): array
    {
        return [
            'Id' => 'session-2',
            'UserId' => 'user-2',
            'UserName' => 'Jon Bell',
            'Client' => 'Jellyfin Web',
            'DeviceName' => 'Office MacBook',
            'PlayState' => [
                'PositionTicks' => 15000000000,
                'PlayMethod' => 'DirectPlay',
            ],
            'NowPlayingItem' => [
                'Id' => 'item-2',
                'Type' => 'Movie',
                'Name' => 'Arrival',
                'ProductionYear' => 2016,
                'Genres' => ['Sci-Fi'],
                'RunTimeTicks' => 69600000000,
                'MediaStreams' => [
                    [
                        'Type' => 'Video',
                        'Height' => 1080,
                        'Codec' => 'h264',
                        'DisplayTitle' => '1080p H264 SDR',
                    ],
                ],
                'MediaSources' => [
                    [
                        'Bitrate' => 18000000,
                        'Container' => 'mkv',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardGhost(): array
    {
        return [
            'Client' => 'Web Dashboard',
            'DeviceName' => 'Firefox',
            'PlayState' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unknownTypeSession(): array
    {
        return [
            'Client' => 'Jellyseerr',
            'DeviceName' => 'Remote',
            'PlayState' => [
                'PositionTicks' => 1,
            ],
            'NowPlayingItem' => [
                'Type' => 'Unknown',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function idleSession(): array
    {
        return [
            'Client' => 'Jellyfin Web',
            'DeviceName' => 'Laptop',
            'PlayState' => [],
            'NowPlayingItem' => [
                'Type' => 'Movie',
            ],
        ];
    }
}
