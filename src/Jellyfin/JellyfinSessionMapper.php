<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

final class JellyfinSessionMapper
{
    private const ALLOWED_TYPES = ['Episode', 'Movie', 'Audio', 'Video', 'TvChannel'];

    private const AVATAR_GRADIENTS = [
        'linear-gradient(135deg,#7c5cff,#b06bff)',
        'linear-gradient(135deg,#f0913a,#f7b955)',
        'linear-gradient(135deg,#1fb6a6,#34d8a6)',
        'linear-gradient(135deg,#3b9eff,#6f7bff)',
    ];

    private const BACKDROP_GRADIENTS = [
        'radial-gradient(130% 120% at 78% 12%, #7a4a1e 0%, #3a2410 50%, #160d07 100%)',
        'radial-gradient(130% 120% at 22% 8%, #1f4a5c 0%, #122733 52%, #0a141c 100%)',
        'radial-gradient(130% 120% at 70% 24%, #233d5d 0%, #121d33 48%, #090d18 100%)',
        'radial-gradient(130% 120% at 24% 16%, #69411f 0%, #2d1c16 54%, #100b0c 100%)',
    ];

    public function __construct(
        private string $baseUrl = '',
        private ?string $storageScope = null,
        private string $serverId = JellyfinConnection::PRIMARY_ID,
        private readonly ?string $browserBaseUrl = null,
        private readonly ?string $boundServerId = null,
    )
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @param array<int, array<string, mixed>> $sessions
     * @return array{streams: array<int, array<string, mixed>>, hidden_count: int, hidden_sources: string}
     */
    public function map(array $sessions): array
    {
        $streams = [];
        $hiddenNames = [];

        foreach ($sessions as $session) {
            if (!$this->isActivePlayback($session)) {
                $hiddenNames[] = $this->sessionSource($session);
                continue;
            }

            $streams[] = $this->mapSession($session);
        }

        $hiddenNames = array_values(array_unique(array_filter($hiddenNames)));

        return [
            'streams' => $streams,
            'hidden_count' => count($sessions) - count($streams),
            'hidden_sources' => implode(' - ', array_slice($hiddenNames, 0, 3)),
        ];
    }

    /**
     * @param array<string, mixed> $session
     */
    public function isActivePlayback(array $session): bool
    {
        $item = $session['NowPlayingItem'] ?? null;
        $playState = $session['PlayState'] ?? null;

        if (!is_array($item) || !is_array($playState)) {
            return false;
        }

        if (!array_key_exists('PositionTicks', $playState)) {
            return false;
        }

        $type = (string) ($item['Type'] ?? '');

        return in_array($type, self::ALLOWED_TYPES, true);
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function mapSession(array $session): array
    {
        /** @var array<string, mixed> $item */
        $item = $session['NowPlayingItem'];
        /** @var array<string, mixed> $playState */
        $playState = $session['PlayState'];

        $type = (string) ($item['Type'] ?? '');
        $itemName = (string) ($item['Name'] ?? 'Unknown title');
        $seriesName = (string) ($item['SeriesName'] ?? '');
        $user = (string) ($session['UserName'] ?? 'Unknown user');
        $positionTicks = $this->intValue($playState['PositionTicks'] ?? 0);
        $runtimeTicks = $this->intValue($item['RunTimeTicks'] ?? 0);
        $playMethod = (string) ($playState['PlayMethod'] ?? '');
        $isTranscode = $playMethod === 'Transcode' || isset($session['TranscodingInfo']);
        $isPaused = filter_var($playState['IsPaused'] ?? false, FILTER_VALIDATE_BOOL);
        $playbackRate = is_numeric($playState['PlaybackRate'] ?? null)
            ? (float) $playState['PlaybackRate']
            : 1.0;
        $playSessionId = $this->playSessionId($playState['PlaySessionId'] ?? $session['PlaySessionId'] ?? null);
        $lastPlaybackCheckIn = $this->utcTimestamp((string) ($session['LastPlaybackCheckIn'] ?? ''));
        $itemId = (string) ($item['Id'] ?? '');
        $sessionId = trim((string) ($session['Id'] ?? ''));
        $streamId = $sessionId !== '' ? $sessionId : 'stream-' . substr(hash('sha256', implode("\0", [
            (string) ($session['DeviceId'] ?? $session['DeviceName'] ?? ''),
            (string) ($session['UserId'] ?? ''),
            $itemId,
        ])), 0, 20);
        $video = $this->videoStream($item);
        $audio = $this->audioStream($item);
        $subtitleStream = $this->subtitleStream($item, $playState);
        $transcoding = $session['TranscodingInfo'] ?? [];
        $isLive = $type === 'TvChannel';
        $bitrate = $this->bitrate($item, $session);
        $sourceVideoCodec = $this->codecLabel((string) ($video['Codec'] ?? ''));
        $sourceAudioCodec = $this->codecLabel((string) ($audio['Codec'] ?? ''));
        $sourceContainer = $this->sourceContainer($item);
        $targetVideoCodec = is_array($transcoding) ? $this->codecLabel((string) ($transcoding['VideoCodec'] ?? '')) : '';
        $targetAudioCodec = is_array($transcoding) ? $this->codecLabel((string) ($transcoding['AudioCodec'] ?? '')) : '';
        $targetContainer = is_array($transcoding) ? strtoupper((string) ($transcoding['Container'] ?? '')) : '';
        $isVideoDirect = is_array($transcoding) ? filter_var($transcoding['IsVideoDirect'] ?? !$isTranscode, FILTER_VALIDATE_BOOL) : !$isTranscode;
        $isAudioDirect = is_array($transcoding) ? filter_var($transcoding['IsAudioDirect'] ?? true, FILTER_VALIDATE_BOOL) : true;
        $transcodeReasons = is_array($transcoding) ? $this->transcodeReasons($transcoding) : [];
        $subtitleTrack = $this->subtitleTrackLabel($subtitleStream);
        $subtitleBurnIn = $subtitleTrack !== '' && (
            strtolower(trim((string) ($subtitleStream['DeliveryMethod'] ?? ''))) === 'encode'
            || ($isTranscode && array_intersect(
                array_column($transcodeReasons, 'code'),
                ['SubtitleCodecNotSupported', 'SubtitleIsExternal', 'SubtitleIsImageBased'],
            ) !== [])
        );
        $transcodeProgressPct = $isTranscode && is_array($transcoding)
            && isset($transcoding['CompletionPercentage']) && is_numeric($transcoding['CompletionPercentage'])
            ? min(100, max(0, (int) round((float) $transcoding['CompletionPercentage'])))
            : null;
        $transcodeFps = $isTranscode && is_array($transcoding)
            && isset($transcoding['Framerate']) && is_numeric($transcoding['Framerate'])
            && (float) $transcoding['Framerate'] > 0
            ? max(1, (int) round((float) $transcoding['Framerate']))
            : null;
        $transcodeThrottled = $isTranscode && is_array($transcoding)
            && filter_var($transcoding['IsThrottled'] ?? false, FILTER_VALIDATE_BOOL);
        $transcodeHwAccel = $isTranscode && is_array($transcoding)
            ? $this->hwAccelLabel((string) ($transcoding['HardwareAccelerationType'] ?? ''))
            : '';
        $remainingSeconds = $runtimeTicks > 0 ? max(0, (int) floor(($runtimeTicks - $positionTicks) / 10000000)) : 0;
        $effectiveRate = $playbackRate > 0 ? $playbackRate : 1.0;
        $endsAtEpoch = (!$isLive && !$isPaused && $remainingSeconds > 0)
            ? (time() + (int) round($remainingSeconds / $effectiveRate))
            : null;
        $sourceMediaLabel = $this->mediaSummary($sourceVideoCodec, $sourceAudioCodec, $sourceContainer);
        $outputMediaLabel = $this->mediaSummary(
            $isVideoDirect ? $sourceVideoCodec : ($targetVideoCodec !== '' ? $targetVideoCodec : $sourceVideoCodec),
            $isAudioDirect ? $sourceAudioCodec : ($targetAudioCodec !== '' ? $targetAudioCodec : $sourceAudioCodec),
            $targetContainer !== '' ? $targetContainer : $sourceContainer,
        );
        $quality = $this->quality($video, $transcoding, $isTranscode);
        $method = $this->method($playMethod, $transcoding, $isTranscode);

        $stream = [
            'id' => $streamId,
            'playbackOwner' => hash('sha256', json_encode([(string) ($session['UserId'] ?? ''), (string) ($session['DeviceId'] ?? ''), (string) ($session['Client'] ?? '')], JSON_THROW_ON_ERROR)),
            'playbackServer' => hash('sha256', (string) ($item['ServerId'] ?? $session['ServerId'] ?? '')),
            'diagnosticsId' => 'stream-diagnostics-' . substr(hash('sha256', $streamId), 0, 12),
            'itemId' => $itemId,
            'itemType' => $type,
            'itemName' => $itemName,
            'jellyfinUrl' => $isLive ? '' : $this->itemDetails($itemId, $item['ServerId'] ?? null, $session['ServerId'] ?? null),
            'seriesName' => $seriesName !== '' ? $seriesName : null,
            'seasonEp' => $type === 'Episode' ? $this->seasonEpisodeLabel($item) : null,
            'library' => $this->libraryLabel($type),
            'libraryResolved' => false,
            'userId' => (string) ($session['UserId'] ?? ''),
            'client' => (string) ($session['Client'] ?? ''),
            'device' => (string) ($session['DeviceName'] ?? ''),
            'playMethod' => $playMethod !== '' ? $playMethod : ($isTranscode ? 'Transcode' : 'DirectPlay'),
            'watchedSec' => $this->ticksToSeconds($positionTicks),
            'runtimeSec' => $this->ticksToSeconds($runtimeTicks),
            'kindLabel' => $this->kindLabel($type),
            'title' => $this->title($item, $type),
            'subtitle' => $this->subtitle($item, $type),
            'user' => $user,
            'initials' => $this->initials($user),
            'avatarUrl' => $this->avatarUrl(
                (string) ($session['UserId'] ?? ''),
                (string) ($session['UserPrimaryImageTag'] ?? ''),
            ),
            'deviceLine' => trim((string) ($session['DeviceName'] ?? 'Unknown device') . ' - ' . (string) ($session['Client'] ?? 'Unknown client')),
            'quality' => $quality['legacy'],
            'isTranscode' => $isTranscode,
            'isDirect' => in_array($playMethod, ['DirectPlay', 'DirectStream'], true) || !$isTranscode,
            'methodLabel' => match ($method) {
                'video_transcode' => 'Video Transcode', 'audio_transcode' => 'Audio Transcode',
                'transcoding' => 'Transcoding', 'remux' => 'Remux', 'direct_stream' => 'Direct Stream', default => 'Direct Play',
            },
            'isPaused' => $isPaused,
            'playbackRate' => $playbackRate,
            'playSessionId' => $playSessionId,
            'lastPlaybackCheckIn' => $lastPlaybackCheckIn > 0 ? $lastPlaybackCheckIn : null,
            'statusLabel' => $isPaused ? 'Paused' : 'Now Playing',
            'progressPct' => $this->progressPct($positionTicks, $runtimeTicks),
            'timeLabel' => $this->formatTicks($positionTicks) . ' / '
                . ($runtimeTicks > 0 ? $this->formatTicks($runtimeTicks) : 'Unknown'),
            'remaining' => $this->remainingLabel($positionTicks, $runtimeTicks),
            'endsAt' => $endsAtEpoch !== null ? date('H:i', $endsAtEpoch) : '',
            'avatarBg' => $this->pick(self::AVATAR_GRADIENTS, (string) ($session['UserId'] ?? $user)),
            'backdrop' => $this->backdrop($item, $type),
            'bitrate' => $bitrate,
            'bitrateLabel' => $this->bitrateLabel($bitrate),
            'subtitleTrack' => $subtitleTrack,
            'subtitleBurnIn' => $subtitleBurnIn,
            'transcodeProgressPct' => $transcodeProgressPct,
            'transcodeFps' => $transcodeFps,
            'transcodeThrottled' => $transcodeThrottled,
            'transcodeHwAccel' => $transcodeHwAccel,
            'sourceVideoCodec' => $sourceVideoCodec,
            'sourceAudioCodec' => $sourceAudioCodec,
            'sourceContainer' => $sourceContainer,
            'targetVideoCodec' => $targetVideoCodec,
            'targetAudioCodec' => $targetAudioCodec,
            'targetContainer' => $targetContainer,
            'isVideoDirect' => $isVideoDirect,
            'isAudioDirect' => $isAudioDirect,
            'videoPath' => $this->mediaPath($sourceVideoCodec, $targetVideoCodec, $isTranscode && !$isVideoDirect),
            'audioPath' => $this->mediaPath($sourceAudioCodec, $targetAudioCodec, $isTranscode && !$isAudioDirect),
            'containerPath' => $this->mediaPath($sourceContainer, $targetContainer, $isTranscode),
            'sourceMediaLabel' => $sourceMediaLabel !== '' ? $sourceMediaLabel : 'Source unknown',
            'outputMediaLabel' => $outputMediaLabel !== '' ? $outputMediaLabel : 'Output unknown',
            'transcodeReasons' => array_column($transcodeReasons, 'label'),
            'isLive' => $isLive,
            'displayFacts' => [
                'method' => $method,
                'quality' => $quality,
                'titleMissing' => $type === 'Episode'
                    ? !isset($item['SeriesName']) && !isset($item['Name'])
                    : !isset($item['Name']),
                'userMissing' => !isset($session['UserName']),
                'deviceMissing' => !isset($session['DeviceName']),
                'clientMissing' => !isset($session['Client']),
                'remainingMinutes' => $this->remainingMinutes($positionTicks, $runtimeTicks),
                'endsAtEpoch' => $endsAtEpoch,
                'elapsed' => $this->formatTicks($positionTicks),
                'sourceMissing' => $sourceMediaLabel === '',
                'outputMissing' => $outputMediaLabel === '',
                'reasons' => $transcodeReasons,
                'year' => (string) ($item['ProductionYear'] ?? ''),
                'genre' => is_array($item['Genres'] ?? null) ? (string) ($item['Genres'][0] ?? '') : '',
                'durationMinutes' => (int) round($this->ticksToSeconds($runtimeTicks) / 60),
            ],
        ];

        if (in_array($session['_jellydash_theme_classification'] ?? null, [ThemePlaybackClassifier::ORDINARY, ThemePlaybackClassifier::THEME], true)) {
            $stream['themeClassification'] = $session['_jellydash_theme_classification'];
            if (is_int($session['_jellydash_theme_observed_at_epoch'] ?? null)) {
                $stream['themeClassificationEpoch'] = $session['_jellydash_theme_observed_at_epoch'];
            }
            if (is_int($session['_jellydash_theme_base_version'] ?? null)) {
                $stream['themeClassificationVersion'] = $session['_jellydash_theme_base_version'];
            }
        }

        if (in_array($type, ['Movie', 'Episode'], true)) {
            $serverId = $this->validArtworkId($item['ServerId'] ?? null)
                ? $item['ServerId']
                : ($this->validArtworkId($session['ServerId'] ?? null) ? $session['ServerId'] : '');
            $stream['artworkServerId'] = $serverId;
            if ($this->baseUrl !== '') {
                $stream['artworkSource'] = $this->storageScope ?? ThemePlaybackExclusions::serverKey($this->baseUrl);
            }
            if ($type === 'Episode' && $this->validArtworkId($item['SeriesId'] ?? null)) {
                $stream['seriesId'] = $item['SeriesId'];
            }
            $tag = $type === 'Episode'
                ? ($item['SeriesPrimaryImageTag'] ?? null)
                : (is_array($item['ImageTags'] ?? null) ? ($item['ImageTags']['Primary'] ?? null) : null);
            if ($this->validArtworkTag($tag)) {
                $stream['posterTag'] = $tag;
            }
        }

        if ($isLive) {
            $live = $this->liveOverrides($item, $positionTicks);
            $live['displayFacts'] += $stream['displayFacts'];
            return array_merge($stream, $live);
        }

        return $stream;
    }

    private function validArtworkId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value) === 1;
    }

    private function itemDetails(string $itemId, mixed $itemServer, mixed $sessionServer): string
    {
        $server = '';
        $expected = $this->boundServerId;
        foreach ([$itemServer, $sessionServer] as $observed) {
            if ($observed === null || $observed === '') {
                continue;
            }
            if (!is_string($observed) || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $observed) !== 1) {
                return '';
            }
            $canonical = ThemePlaybackExclusions::canonicalItemId($observed);
            if ($expected !== null && $canonical !== $expected) {
                return '';
            }
            $expected = $canonical;
            $server = $server !== '' ? $server : $observed;
        }

        return JellyfinLinks::itemDetails($this->browserBaseUrl, $itemId, $server !== '' ? $server : ($expected ?? '')) ?? '';
    }

    private function validArtworkTag(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $value) === 1;
    }

    private function playSessionId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || !mb_check_encoding($trimmed, 'UTF-8') || mb_strlen($trimmed, 'UTF-8') > 128
            || preg_match('/[\x00-\x20\x7f]/u', $trimmed) === 1) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Live TV (Tunarr et al.): the NowPlayingItem is the channel and carries the
     * current program under CurrentProgram. PositionTicks counts time since
     * tune-in, so progress and remaining come from the program's wall-clock
     * start/end instead. runtimeSec stays 0 so history never marks a live
     * viewing "finished" against a meaningless runtime.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function liveOverrides(array $item, int $positionTicks): array
    {
        $channelName = (string) ($item['Name'] ?? 'Live TV');
        $program = is_array($item['CurrentProgram'] ?? null) ? $item['CurrentProgram'] : [];
        $programName = trim((string) ($program['Name'] ?? ''));
        $episodeTitle = trim((string) ($program['EpisodeTitle'] ?? ''));
        $seasonEp = $this->seasonEpisodeLabel($program);

        $start = $this->utcTimestamp((string) ($program['StartDate'] ?? ''));
        $end = $this->utcTimestamp((string) ($program['EndDate'] ?? ''));
        $now = time();

        $progressPct = '0%';
        $timeLabel = 'Live';
        $remaining = 'Live';
        if ($start > 0 && $end > $start) {
            $progressPct = min(100, max(0, (int) round((($now - $start) / ($end - $start)) * 100))) . '%';
            $timeLabel = date('H:i', $start) . ' - ' . date('H:i', $end);
            $remaining = max(0, (int) ceil(($end - $now) / 60)) . ' min left';
        }

        $subtitleParts = array_values(array_filter([
            $channelName,
            $seasonEp !== '' ? $seasonEp : null,
            $episodeTitle !== '' ? $episodeTitle : null,
        ]));

        return [
            'kindLabel' => 'Live TV',
            'library' => 'Live TV',
            'libraryResolved' => true,
            'title' => $programName !== '' ? $programName : $channelName,
            'subtitle' => implode(' - ', $subtitleParts),
            'seasonEp' => null,
            'statusLabel' => 'Live',
            'progressPct' => $progressPct,
            'timeLabel' => $timeLabel,
            'remaining' => $remaining,
            'endsAt' => '',
            'runtimeSec' => 0,
            'watchedSec' => $this->ticksToSeconds($positionTicks),
            'backdrop' => $this->liveBackdrop($item, $program),
            'displayFacts' => [
                'titleMissing' => $programName === '' && !isset($item['Name']),
                'channelMissing' => !isset($item['Name']),
                'liveSubtitle' => implode(' - ', array_filter([$seasonEp, $episodeTitle], static fn (string $part): bool => $part !== '')),
                'liveChannel' => $channelName,
                'remainingMinutes' => $start > 0 && $end > $start ? max(0, (int) ceil(($end - $now) / 60)) : null,
                'endsAtEpoch' => null,
            ],
        ];
    }

    /**
     * Program artwork first (an episode still or poster), then the channel logo,
     * over the usual gradient fallback.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $program
     */
    private function liveBackdrop(array $item, array $program): string
    {
        $fallback = $this->pick(self::BACKDROP_GRADIENTS, (string) ($item['Id'] ?? '') . (string) ($item['Name'] ?? ''));

        $imageId = '';
        $programTags = $program['ImageTags'] ?? null;
        if (is_array($programTags) && ($programTags['Primary'] ?? '') !== '') {
            $imageId = (string) ($program['Id'] ?? '');
        }
        if ($imageId === '') {
            $channelTags = $item['ImageTags'] ?? null;
            if (is_array($channelTags) && ($channelTags['Primary'] ?? '') !== '') {
                $imageId = (string) ($item['Id'] ?? '');
            }
        }

        if ($imageId === '') {
            return $fallback;
        }

        $url = JellyfinLinks::scopedPath('/api/image.php?item=' . rawurlencode($imageId) . '&type=Primary&maxWidth=1280', $this->serverId);
        return 'url("' . $url . '"), ' . $fallback;
    }

    private function utcTimestamp(string $isoDate): int
    {
        if ($isoDate === '') {
            return 0;
        }

        try {
            return (new \DateTimeImmutable($isoDate))->getTimestamp();
        } catch (\Exception) {
            return 0;
        }
    }

    private function kindLabel(string $type): string
    {
        return match ($type) {
            'Episode' => 'TV - Episode',
            'Audio' => 'Music',
            'Video' => 'Video',
            default => 'Movie',
        };
    }

    /**
     * @param array<string, mixed> $item
     */
    private function title(array $item, string $type): string
    {
        if ($type === 'Episode') {
            return (string) ($item['SeriesName'] ?? $item['Name'] ?? 'Unknown episode');
        }

        return (string) ($item['Name'] ?? 'Unknown title');
    }

    /**
     * @param array<string, mixed> $item
     */
    private function subtitle(array $item, string $type): string
    {
        if ($type === 'Episode') {
            $season = $this->episodeNumber('S', $item['ParentIndexNumber'] ?? null);
            $episode = $this->episodeNumber('E', $item['IndexNumber'] ?? null);
            return trim($season . ' - ' . $episode . ' - ' . (string) ($item['Name'] ?? ''), ' -');
        }

        $parts = [];
        if (isset($item['ProductionYear'])) {
            $parts[] = (string) $item['ProductionYear'];
        }

        $genres = $item['Genres'] ?? [];
        if (is_array($genres) && isset($genres[0])) {
            $parts[] = (string) $genres[0];
        }

        $runtime = $this->durationLabel($this->intValue($item['RunTimeTicks'] ?? 0));
        if ($runtime !== '0m') {
            $parts[] = $runtime;
        }

        return $parts === [] ? (string) ($item['Type'] ?? 'Media') : implode(' - ', $parts);
    }

    private function episodeNumber(string $prefix, mixed $value): string
    {
        $number = $this->intValue($value);
        return $number > 0 ? $prefix . $number : '';
    }

    /**
     * @param array<string, mixed> $item
     */
    private function seasonEpisodeLabel(array $item): string
    {
        return trim(
            $this->episodeNumber('S', $item['ParentIndexNumber'] ?? null)
            . ' '
            . $this->episodeNumber('E', $item['IndexNumber'] ?? null)
        );
    }

    private function libraryLabel(string $type): string
    {
        return match ($type) {
            'Episode' => 'TV Shows',
            'Movie' => 'Movies',
            'Audio' => 'Music',
            default => 'Videos',
        };
    }

    /**
     * @param array<string, mixed> $video
     * @return array{legacy: string, source: string, sourceMissing: bool, codec: string, target: string, suffix: string}
     */
    private function quality(array $video, mixed $transcoding, bool $isTranscode): array
    {
        $source = $this->sourceVideoLabel($video);
        $target = $suffix = '';
        $legacy = $source;
        if ($isTranscode && !is_array($transcoding)) {
            $suffix = 'transcoding';
            $legacy .= ' | Transcoding';
        } elseif ($isTranscode && !filter_var($transcoding['IsVideoDirect'] ?? false, FILTER_VALIDATE_BOOL)) {
            $target = $this->targetVideoLabel($transcoding);
            if ($target !== '' && $target !== $source) {
                $legacy .= ' -> ' . $target;
            } else {
                $target = '';
                $suffix = 'video_transcode';
                $legacy .= ' | Video transcode';
            }
        }

        return [
            'legacy' => $legacy,
            'source' => $source,
            'sourceMissing' => trim((string) ($video['DisplayTitle'] ?? '')) === '' && $this->intValue($video['Height'] ?? 0) <= 0,
            'codec' => strtoupper((string) ($video['Codec'] ?? '')),
            'target' => $target,
            'suffix' => $suffix,
        ];
    }

    private function method(string $playMethod, mixed $transcoding, bool $isTranscode): string
    {
        if (!$isTranscode) {
            return $playMethod === 'DirectStream' ? 'direct_stream' : 'direct_play';
        }

        if (!is_array($transcoding)) {
            return 'transcoding';
        }

        $isVideoDirect = filter_var($transcoding['IsVideoDirect'] ?? false, FILTER_VALIDATE_BOOL);
        $isAudioDirect = filter_var($transcoding['IsAudioDirect'] ?? true, FILTER_VALIDATE_BOOL);

        if ($isVideoDirect && !$isAudioDirect) {
            return 'audio_transcode';
        }

        if ($isVideoDirect) {
            return 'remux';
        }

        return 'video_transcode';
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function videoStream(array $item): array
    {
        $streams = $item['MediaStreams'] ?? [];
        if (!is_array($streams)) {
            return [];
        }

        foreach ($streams as $stream) {
            if (is_array($stream) && ($stream['Type'] ?? '') === 'Video') {
                return $stream;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function audioStream(array $item): array
    {
        $streams = $item['MediaStreams'] ?? [];
        if (!is_array($streams)) {
            return [];
        }

        foreach ($streams as $stream) {
            if (is_array($stream) && ($stream['Type'] ?? '') === 'Audio') {
                return $stream;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $playState
     * @return array<string, mixed>
     */
    private function subtitleStream(array $item, array $playState): array
    {
        if (!isset($playState['SubtitleStreamIndex']) || !is_numeric($playState['SubtitleStreamIndex'])) {
            return [];
        }
        $index = (int) $playState['SubtitleStreamIndex'];
        if ($index < 0) {
            return [];
        }

        $streams = $item['MediaStreams'] ?? [];
        if (!is_array($streams)) {
            return [];
        }

        foreach ($streams as $stream) {
            if (
                is_array($stream)
                && ($stream['Type'] ?? '') === 'Subtitle'
                && isset($stream['Index'])
                && is_numeric($stream['Index'])
                && (int) $stream['Index'] === $index
            ) {
                return $stream;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $subtitle
     */
    private function subtitleTrackLabel(array $subtitle): string
    {
        if ($subtitle === []) {
            return '';
        }

        $displayTitle = trim((string) ($subtitle['DisplayTitle'] ?? ''));
        if ($displayTitle !== '') {
            return $displayTitle;
        }

        $language = trim((string) ($subtitle['DisplayLanguage'] ?? ''));
        if ($language === '') {
            $rawLang = trim((string) ($subtitle['Language'] ?? ''));
            $language = $rawLang !== '' ? strtoupper($rawLang) : '';
        }
        $codec = $this->subtitleCodecLabel((string) ($subtitle['Codec'] ?? ''));

        return implode(' ', array_values(array_filter([$language, $codec], static fn (string $part): bool => $part !== '')));
    }

    private function subtitleCodecLabel(string $codec): string
    {
        $normalized = strtolower(trim($codec));

        return match ($normalized) {
            'subrip', 'srt' => 'SRT',
            'pgssub', 'hdmv_pgs_subtitle' => 'PGS',
            'dvdsub', 'dvd_subtitle' => 'VOBSUB',
            'webvtt', 'vtt' => 'VTT',
            'ass', 'ssa' => strtoupper($normalized),
            'mov_text' => 'TX3G',
            '' => '',
            default => strtoupper($normalized),
        };
    }

    private function hwAccelLabel(string $type): string
    {
        $normalized = strtolower(trim($type));

        return match ($normalized) {
            '', 'none' => '',
            'videotoolbox' => 'VideoToolbox',
            'mediacodec' => 'MediaCodec',
            default => strtoupper($normalized),
        };
    }

    private function heightLabel(int $height): string
    {
        if ($height >= 2160) {
            return '4K';
        }

        if ($height > 0) {
            return $height . 'p';
        }

        return 'Unknown';
    }

    /**
     * @param array<string, mixed> $video
     */
    private function sourceVideoLabel(array $video): string
    {
        $displayTitle = trim((string) ($video['DisplayTitle'] ?? ''));
        if ($displayTitle !== '') {
            return $displayTitle;
        }

        $height = $this->heightLabel($this->intValue($video['Height'] ?? 0));
        $codec = strtoupper((string) ($video['Codec'] ?? ''));

        return trim($height . ($codec !== '' ? ' ' . $codec : ''));
    }

    /**
     * @param array<string, mixed> $transcoding
     */
    private function targetVideoLabel(array $transcoding): string
    {
        $height = $this->heightLabel($this->intValue($transcoding['Height'] ?? 0));
        $codec = strtoupper((string) ($transcoding['VideoCodec'] ?? ''));

        if ($height === 'Unknown' && $codec === '') {
            return '';
        }

        return trim(($height !== 'Unknown' ? $height : '') . ($codec !== '' ? ' ' . $codec : ''));
    }

    private function codecLabel(string $codec): string
    {
        $codec = strtolower(trim($codec));

        return match ($codec) {
            'hevc', 'h265', 'h.265' => 'HEVC',
            'h264', 'h.264', 'avc' => 'H.264',
            'mpeg4', 'mpeg-4', 'msmpeg4' => 'MPEG-4',
            'aac' => 'AAC',
            'ac3' => 'AC3',
            'eac3' => 'EAC3',
            'dts' => 'DTS',
            'truehd' => 'TrueHD',
            'opus' => 'Opus',
            'mp3' => 'MP3',
            '' => '',
            default => strtoupper($codec),
        };
    }

    /**
     * @param array<string, mixed> $item
     */
    private function sourceContainer(array $item): string
    {
        $mediaSources = $item['MediaSources'] ?? [];
        if (is_array($mediaSources) && isset($mediaSources[0]) && is_array($mediaSources[0])) {
            return strtoupper((string) ($mediaSources[0]['Container'] ?? ''));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $transcoding
     * @return list<array{code: string, label: string}>
     */
    private function transcodeReasons(array $transcoding): array
    {
        $rawReasons = $transcoding['TranscodeReasons'] ?? [];
        $rawReasons = is_array($rawReasons) ? $rawReasons : [];

        $isVideoDirect = filter_var($transcoding['IsVideoDirect'] ?? true, FILTER_VALIDATE_BOOL);
        $isAudioDirect = filter_var($transcoding['IsAudioDirect'] ?? true, FILTER_VALIDATE_BOOL);

        if (!$isAudioDirect) {
            $rawReasons[] = 'AudioCodecNotSupported';
        }

        if (!$isVideoDirect) {
            $rawReasons[] = 'VideoCodecNotSupported';
        }

        $reasons = [];
        foreach ($rawReasons as $reason) {
            $code = trim((string) $reason);
            $label = $this->reasonLabel($code);
            if ($label !== '' && !isset($reasons[$label])) {
                $reasons[$label] = ['code' => $code, 'label' => $label];
            }
        }

        return array_values($reasons);
    }

    private function reasonLabel(string $reason): string
    {
        $reason = trim($reason);

        return match ($reason) {
            'AudioCodecNotSupported' => 'Audio codec not supported',
            'VideoCodecNotSupported' => 'Video codec not supported',
            'ContainerNotSupported' => 'Container not supported',
            'BitrateTooHigh' => 'Bitrate too high',
            'SubtitleCodecNotSupported',
            'SubtitleIsExternal',
            'SubtitleIsImageBased' => 'Subtitle burn-in',
            '' => '',
            default => trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $reason)),
        };
    }

    private function bitrateLabel(int $bitrate): string
    {
        if ($bitrate <= 0) {
            return '';
        }

        if ($bitrate < 1000000) {
            return (string) max(1, (int) round($bitrate / 1000)) . ' Kbps';
        }

        $megabits = $bitrate / 1000000;
        $precision = $megabits < 10 || fmod($megabits, 1.0) !== 0.0 ? 1 : 0;

        return number_format($megabits, $precision, '.', '') . ' Mbps';
    }

    private function mediaPath(string $source, string $target, bool $showTarget): string
    {
        if ($showTarget && $target !== '' && $target !== $source) {
            return $source !== '' ? $source . ' → ' . $target : $target;
        }

        return $source !== '' ? $source : $target;
    }

    private function mediaSummary(string $videoCodec, string $audioCodec, string $container): string
    {
        return implode(' · ', array_values(array_filter(
            [$videoCodec, $audioCodec, $container],
            static fn (string $value): bool => $value !== '',
        )));
    }

    private function progressPct(int $positionTicks, int $runtimeTicks): string
    {
        if ($runtimeTicks <= 0) {
            return '0%';
        }

        return min(100, max(0, (int) round(($positionTicks / $runtimeTicks) * 100))) . '%';
    }

    private function remainingLabel(int $positionTicks, int $runtimeTicks): string
    {
        $minutes = $this->remainingMinutes($positionTicks, $runtimeTicks);
        return $minutes === null ? 'Remaining time unknown' : $minutes . ' min left';
    }

    private function remainingMinutes(int $positionTicks, int $runtimeTicks): ?int
    {
        if ($runtimeTicks <= 0) {
            return null;
        }
        $remainingSeconds = max(0, (int) floor(($runtimeTicks - $positionTicks) / 10000000));
        return (int) ceil($remainingSeconds / 60);
    }

    private function formatTicks(int $ticks): string
    {
        $seconds = $this->ticksToSeconds($ticks);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $remainingSeconds = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $remainingSeconds);
        }

        return sprintf('%d:%02d', $minutes, $remainingSeconds);
    }

    private function durationLabel(int $ticks): string
    {
        $minutes = (int) round($this->ticksToSeconds($ticks) / 60);
        if ($minutes <= 0) {
            return '0m';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $hours > 0 ? $hours . 'h ' . $remainingMinutes . 'm' : $remainingMinutes . 'm';
    }

    /**
     * @param array<string, mixed> $item
     */
    private function backdrop(array $item, string $type): string
    {
        $itemId = $this->backdropItemId($item, $type);
        $fallback = $this->pick(self::BACKDROP_GRADIENTS, $itemId . (string) ($item['Name'] ?? ''));

        if ($itemId === '') {
            return $fallback;
        }

        $url = JellyfinLinks::scopedPath('/api/image.php?item=' . rawurlencode($itemId) . '&type=Backdrop&maxWidth=1280', $this->serverId);
        return 'url("' . $url . '"), ' . $fallback;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function backdropItemId(array $item, string $type): string
    {
        if ($type === 'Episode') {
            foreach (['ParentBackdropItemId', 'SeriesId', 'ParentId'] as $key) {
                $id = (string) ($item[$key] ?? '');
                if ($id !== '') {
                    return $id;
                }
            }
        }

        return (string) ($item['Id'] ?? '');
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $session
     */
    private function bitrate(array $item, array $session): int
    {
        // Transcode: the actual output bitrate.
        $transcoding = $session['TranscodingInfo'] ?? [];
        if (is_array($transcoding) && ($transcoding['Bitrate'] ?? 0)) {
            return $this->intValue($transcoding['Bitrate']);
        }

        // Direct play: the source bitrate. /Sessions items usually omit
        // MediaSources but always include MediaStreams, so fall back to summing
        // the video + audio stream bitrates.
        $mediaSources = $item['MediaSources'] ?? [];
        if (is_array($mediaSources) && is_array($mediaSources[0] ?? null) && ($mediaSources[0]['Bitrate'] ?? 0)) {
            return $this->intValue($mediaSources[0]['Bitrate']);
        }

        return $this->intValue($this->videoStream($item)['BitRate'] ?? 0)
            + $this->intValue($this->audioStream($item)['BitRate'] ?? 0);
    }

    /**
     * @param array<int, string> $values
     */
    private function pick(array $values, string $seed): string
    {
        $index = abs(crc32($seed)) % count($values);
        return $values[$index];
    }

    /**
     * @param array<string, mixed> $session
     */
    private function sessionSource(array $session): string
    {
        $client = (string) ($session['Client'] ?? '');
        $device = (string) ($session['DeviceName'] ?? '');

        return trim($client . ($client !== '' && $device !== '' ? ' - ' : '') . $device) ?: 'Unknown session';
    }

    /**
     * Sessions include UserPrimaryImageTag when the account has a photo.
     * Skip the proxy otherwise so the poller does not 404 every 5 seconds.
     */
    private function avatarUrl(string $userId, string $imageTag): string
    {
        if (trim($imageTag) === '') {
            return '';
        }

        return JellyfinLinks::scopedPath(JellyfinUserAvatars::proxyUrl($userId, $imageTag) ?? '', $this->serverId);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = '';

        foreach ($parts as $part) {
            if ($part !== '') {
                $letters .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }

        return mb_substr($letters !== '' ? $letters : 'U', 0, 2);
    }

    private function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function ticksToSeconds(int $ticks): int
    {
        return (int) floor($ticks / 10000000);
    }
}
