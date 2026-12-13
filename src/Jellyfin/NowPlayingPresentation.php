<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\I18n\Translator;

final class NowPlayingPresentation
{
    public function __construct(private Translator $translator)
    {
    }

    /**
     * The mapper's legacy fields remain available to API consumers and History.
     * This projection is created after capture, for the current browser.
     *
     * @param array<string, mixed> $stream
     * @return array<string, mixed>
     */
    public function stream(array $stream): array
    {
        $facts = $stream['displayFacts'] ?? [];
        $type = $stream['itemType'] ?? '';
        $live = (bool) ($stream['isLive'] ?? $type === 'TvChannel');
        $kind = $live ? 'live_tv' : match ($type) {
            'Episode' => 'kind_episode',
            'Audio' => 'kind_music',
            'Video' => 'kind_video',
            default => 'kind_movie',
        };
        $status = !empty($stream['isPaused']) ? 'status_paused' : ($live ? 'status_live' : 'status_playing');
        $method = $facts['method'] ?? match (true) {
            !empty($stream['isTranscode']) && ($stream['isVideoDirect'] ?? false) && !($stream['isAudioDirect'] ?? true) => 'audio_transcode',
            !empty($stream['isTranscode']) && ($stream['isVideoDirect'] ?? false) => 'remux',
            !empty($stream['isTranscode']) && isset($stream['isVideoDirect']) => 'video_transcode',
            !empty($stream['isTranscode']) => 'transcoding',
            ($stream['playMethod'] ?? '') === 'DirectStream' => 'direct_stream',
            default => 'direct_play',
        };

        $titleKey = $live ? 'live_tv' : ($type === 'Episode' ? 'unknown_episode' : 'unknown_title');
        $title = !empty($facts['titleMissing']) ? $this->t($titleKey) : (string) ($stream['title'] ?? $this->t($titleKey));
        $user = !empty($facts['userMissing']) ? $this->t('unknown_user') : (string) ($stream['user'] ?? $this->t('unknown_user'));
        $device = !empty($facts['deviceMissing']) ? $this->t('unknown_device') : (string) ($stream['device'] ?? '');
        $client = !empty($facts['clientMissing']) ? $this->t('unknown_client') : (string) ($stream['client'] ?? '');
        $deviceLine = $facts === []
            ? (string) ($stream['deviceLine'] ?? ($this->joined([$device, $client], ' - ') ?: $this->t('unknown_device')))
            : $this->joined([$device, $client], ' - ');

        $elapsed = (string) ($stream['timeLabel'] ?? '0:00 / ' . $this->t('unknown'));
        $remaining = (string) ($stream['remaining'] ?? $this->t('unknown_remaining'));
        if ($facts !== []) {
            $minutes = $facts['remainingMinutes'] ?? null;
            if ($minutes !== null) {
                $remaining = $this->t('minutes_left', ['count' => (int) $minutes]);
            } elseif ($live) {
                $elapsed = $remaining = $this->t('status_live');
            } else {
                $elapsed = $facts['elapsed'] . ' / ' . $this->t('unknown');
                $remaining = $this->t('unknown_remaining');
            }
        }

        $bitrate = isset($stream['bitrate'])
            ? $this->bitrate((int) $stream['bitrate'])
            : (string) ($stream['bitrateLabel'] ?? '');

        $endsAt = '';
        if (!$live && empty($stream['isPaused'])) {
            if (is_int($facts['endsAtEpoch'] ?? null)) {
                $endsAt = $this->t('ends_at', ['time' => $this->translator->time($facts['endsAtEpoch'])]);
            } elseif (is_string($stream['endsAt'] ?? null) && $stream['endsAt'] !== '') {
                $endsAt = $this->t('ends_at', ['time' => $stream['endsAt']]);
            }
        }

        $transcodeProgressLabel = is_int($stream['transcodeProgressPct'] ?? null)
            ? $this->translator->number($stream['transcodeProgressPct'], 0) . '%'
            : '';
        $transcodeFpsLabel = is_int($stream['transcodeFps'] ?? null) && $stream['transcodeFps'] > 0
            ? $this->translator->number($stream['transcodeFps'], 0) . ' fps'
            : '';

        return [
            'statusLabel' => $this->t($status),
            'kindLabel' => $this->t($kind),
            'methodLabel' => $this->t($method),
            'title' => $title,
            'subtitle' => $this->subtitle($stream, $facts, $type, $live),
            'user' => $user,
            'device' => $device,
            'deviceLine' => $deviceLine,
            'quality' => $this->quality($facts['quality'] ?? [], (string) ($stream['quality'] ?? '')),
            'timeLabel' => $elapsed,
            'remaining' => $remaining,
            'endsAt' => $endsAt,
            'bitrateLabel' => $bitrate,
            'transcodeProgressLabel' => $transcodeProgressLabel,
            'transcodeFpsLabel' => $transcodeFpsLabel,
            'sourceMediaLabel' => !empty($facts['sourceMissing']) ? $this->t('source_unknown') : ($stream['sourceMediaLabel'] ?? $this->t('source_unknown')),
            'outputMediaLabel' => !empty($facts['outputMissing']) ? $this->t('output_unknown') : ($stream['outputMediaLabel'] ?? $this->t('output_unknown')),
            'transcodeReasons' => isset($facts['reasons'])
                ? array_map($this->reason(...), $facts['reasons'])
                : ($stream['transcodeReasons'] ?? []),
        ];
    }

    /** @param array<string, mixed> $stats @return array{watchToday: string, bandwidth: string} */
    public function stats(array $stats): array
    {
        $seconds = $stats['watch_today_seconds'] ?? null;
        if (($stats['watch_today_available'] ?? null) === false) {
            $watchToday = $this->t('unavailable');
        } elseif (is_int($seconds)) {
            $watchToday = $this->translator->duration($seconds);
            if (!empty($stats['watch_today_estimated'])) {
                $watchToday = $this->t('duration_estimate', ['duration' => $watchToday]);
            }
        } else {
            $watchToday = (string) ($stats['watch_today'] ?? $this->t('unavailable'));
        }

        return [
            'watchToday' => $watchToday,
            'bandwidth' => $this->translator->number((float) ($stats['bandwidth_mbps'] ?? 0), 1),
        ];
    }

    /** @param array<string, mixed> $item @return array{library: string, meta: string, date: string, shortDate: string} */
    public function recent(array $item): array
    {
        $facts = $item['displayFacts'] ?? [];
        $age = max(0, (int) ($item['ageDays'] ?? 0));
        $date = match ($age) {
            0 => $this->t('recent_today'),
            1 => $this->t('recent_yesterday'),
            default => $this->t('recent_days_ago', ['count' => $age]),
        };
        $meta = match ($facts['type'] ?? null) {
            'Movie' => (int) ($facts['year'] ?? 0) > 0
                ? $this->t('recent_movie_year', ['year' => (string) $facts['year']])
                : $this->t('kind_movie'),
            'Series' => (int) ($facts['count'] ?? 0) > 0
                ? $this->t('recent_series_episodes', ['episodes' => $this->t('episode_count', ['count' => $facts['count']])])
                : $this->t('new_series'),
            'Episode' => $this->recentEpisode($facts),
            default => (string) ($item['meta'] ?? ''),
        };

        return [
            'library' => !empty($facts['libraryDefault']) ? $this->t('media') : (string) ($item['library'] ?? $this->t('media')),
            'meta' => $meta,
            'date' => $date,
            'shortDate' => $age === 0 ? $date : $this->t('short_days', ['count' => $age]),
        ];
    }

    /** @param array<string, mixed> $facts */
    private function recentEpisode(array $facts): string
    {
        $season = (int) $facts['season'];
        if ((int) $facts['count'] > 1) {
            $name = $season > 0 ? $this->t('recent_season', ['season' => $season]) : (string) $facts['seasonName'];
            $episodes = $this->t('episode_count', ['count' => (int) $facts['count']]);
            return $name === '' ? $episodes : $this->t('recent_season_episodes', ['season' => $name, 'episodes' => $episodes]);
        }
        $episode = ($season > 0 ? 'S' . $season . ' ' : '') . ((int) $facts['episode'] > 0
            ? 'E' . (int) $facts['episode']
            : $this->t('recent_unnumbered_episode'));
        $title = (string) $facts['episodeTitle'];
        return $title === '' ? $episode : $this->t('recent_episode_title', ['episode' => $episode, 'title' => $title]);
    }

    /** @param array<string, mixed> $stream @param array<string, mixed> $facts */
    private function subtitle(array $stream, array $facts, string $type, bool $live): string
    {
        if ($facts === []) {
            return (string) ($stream['subtitle'] ?? '');
        }
        if ($live) {
            $channel = !empty($facts['channelMissing']) ? $this->t('live_tv') : (string) $facts['liveChannel'];
            return $this->joined([$channel, (string) $facts['liveSubtitle']], ' - ');
        }
        if ($type === 'Episode') {
            return (string) ($stream['subtitle'] ?? '');
        }
        $minutes = (int) $facts['durationMinutes'];
        $parts = [(string) $facts['year'], (string) $facts['genre'], $minutes > 0 ? $this->translator->duration($minutes * 60) : ''];

        $details = $this->joined($parts, ' - ');
        if ($details !== '') {
            return $details;
        }
        if ($this->translator->locale === 'en' && ($stream['subtitle'] ?? '') !== '') {
            return (string) $stream['subtitle'];
        }
        return match ($type) {
            'Movie' => $this->t('kind_movie'),
            'Audio' => $this->t('kind_music'),
            'Video' => $this->t('kind_video'),
            '' => $this->t('media'),
            default => $type,
        };
    }

    /** @param array<string, mixed> $parts */
    private function quality(array $parts, string $fallback): string
    {
        if ($parts === [] || $this->translator->locale === 'en') {
            return $fallback;
        }
        $source = $parts['sourceMissing'] ? $this->joined([$this->t('unknown'), $parts['codec']], ' ') : $parts['source'];
        if ($parts['target'] !== '') {
            return $source . ' -> ' . $parts['target'];
        }
        return $parts['suffix'] === '' ? $source : $source . ' | ' . $this->t($parts['suffix']);
    }

    /** @param array{code: string, label: string} $reason */
    private function reason(array $reason): string
    {
        $key = match ($reason['code']) {
            'AudioCodecNotSupported' => 'reason_audio_codec',
            'VideoCodecNotSupported' => 'reason_video_codec',
            'ContainerNotSupported' => 'reason_container',
            'BitrateTooHigh' => 'reason_bitrate',
            'SubtitleCodecNotSupported', 'SubtitleIsExternal', 'SubtitleIsImageBased' => 'reason_subtitles',
            default => null,
        };

        return $key === null ? $reason['label'] : $this->t($key);
    }

    private function bitrate(int $bitrate): string
    {
        if ($bitrate <= 0) {
            return '';
        }
        if ($bitrate < 1000000) {
            return $this->translator->number(max(1, (int) round($bitrate / 1000)), 0) . ' Kbps';
        }
        $value = $bitrate / 1000000;
        $precision = $value < 10 || fmod($value, 1.0) !== 0.0 ? 1 : 0;
        return $this->translator->number($value, $precision) . ' Mbps';
    }

    /** @param list<string> $parts */
    private function joined(array $parts, string $separator): string
    {
        return implode($separator, array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /** @param array<string, mixed> $params */
    private function t(string $key, array $params = []): string
    {
        return $this->translator->text('playback.' . $key, $params);
    }
}
