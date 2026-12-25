<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\I18n\Translator;

/**
 * History contains Jellyfin codes, older labels made by splitting those codes
 * and plain English labels. Only merge aliases we recognise. Keep the actual
 * tokens for matching History rows and exporting them unchanged.
 */
final class TranscodeReason
{
    private const REASONS = [
        'AudioCodecNotSupported' => ['Audio codec not supported', 'reason_audio_codec'],
        'VideoCodecNotSupported' => ['Video codec not supported', 'reason_video_codec'],
        'ContainerNotSupported' => ['Container not supported', 'reason_container'],
        'BitrateTooHigh' => ['Bitrate too high', 'reason_bitrate'],
        'SubtitleCodecNotSupported' => ['Subtitle codec not supported', 'reason_subtitle_codec'],
        'SubtitleIsExternal' => ['External subtitles', 'reason_external_subtitles'],
        'SubtitleIsImageBased' => ['Image-based subtitles', 'reason_image_subtitles'],
        'AudioIsExternal' => ['External audio track', 'reason_external_audio'],
        'SecondaryAudioNotSupported' => ['Secondary audio not supported', 'reason_secondary_audio'],
        'StreamCountExceedsLimit' => ['Too many streams', 'reason_stream_count'],
        'VideoProfileNotSupported' => ['Video profile not supported', 'reason_video_profile'],
        'VideoRangeTypeNotSupported' => ['Video dynamic range not supported', 'reason_video_range'],
        'VideoCodecTagNotSupported' => ['Video codec tag not supported', 'reason_video_tag'],
        'VideoLevelNotSupported' => ['Video codec level not supported', 'reason_video_level'],
        'VideoResolutionNotSupported' => ['Video resolution not supported', 'reason_video_resolution'],
        'VideoBitDepthNotSupported' => ['Video bit depth not supported', 'reason_video_depth'],
        'VideoFramerateNotSupported' => ['Frame rate not supported', 'reason_video_framerate'],
        'VideoRotationNotSupported' => ['Video rotation not supported', 'reason_rotation'],
        'RefFramesNotSupported' => ['Reference frames not supported', 'reason_reference_frames'],
        'AnamorphicVideoNotSupported' => ['Anamorphic video not supported', 'reason_anamorphic'],
        'InterlacedVideoNotSupported' => ['Interlaced video not supported', 'reason_interlaced'],
        'AudioChannelsNotSupported' => ['Audio channel count not supported', 'reason_audio_channels'],
        'AudioProfileNotSupported' => ['Audio profile not supported', 'reason_audio_profile'],
        'AudioSampleRateNotSupported' => ['Audio sample rate not supported', 'reason_audio_sample_rate'],
        'AudioBitDepthNotSupported' => ['Audio bit depth not supported', 'reason_audio_depth'],
        'ContainerBitrateExceedsLimit' => ['Container bitrate exceeds the limit', 'reason_container_bitrate'],
        'VideoBitrateNotSupported' => ['Video bitrate not supported', 'reason_video_bitrate'],
        'AudioBitrateNotSupported' => ['Audio bitrate not supported', 'reason_audio_bitrate'],
        'UnknownVideoStreamInfo' => ['Video stream details unknown', 'reason_unknown_video'],
        'UnknownAudioStreamInfo' => ['Audio stream details unknown', 'reason_unknown_audio'],
        'DirectPlayError' => ['Direct Play failed', 'reason_direct_play'],
    ];

    /** @return array<string, array{string, string}> */
    private static function aliases(): array
    {
        static $aliases = null;
        if ($aliases === null) {
            $aliases = ['Subtitle burn-in' => ['Subtitle burn-in', 'reason_subtitles']];
            foreach (self::REASONS as $code => [$name, $key]) {
                foreach ([$code, self::splitCode($code), $name] as $alias) {
                    $aliases[$alias] = [$name, $key];
                }
            }
        }

        return $aliases;
    }

    private static function splitCode(string $code): string
    {
        return (string) preg_replace('/(?<!^)[A-Z]/', ' $0', $code);
    }

    public static function name(string $value): string
    {
        $value = trim($value);
        return self::aliases()[$value][0] ?? $value;
    }

    public static function display(string $value, Translator $translator): string
    {
        $value = trim($value);
        $key = self::aliases()[$value][1] ?? null;

        return $key === null ? $value : $translator->text('playback.' . $key);
    }

    /** @return list<array{code: string, label: string}> */
    public static function reported(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }

        $reasons = [];
        foreach ($raw as $value) {
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $code = trim($value);
            $label = self::aliases()[$code][0] ?? (str_contains($code, ' ') ? $code : self::splitCode($code));
            $reasons[$label] ??= ['code' => $code, 'label' => $label];
        }

        return array_values($reasons);
    }
}
