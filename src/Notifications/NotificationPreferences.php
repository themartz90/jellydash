<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;

/**
 * Per-event notification toggles and Quiet Hours schedule stored in AppSettings,
 * preserving PUSH_ENABLED and SEERR_NOTIFY_ENABLED environment fallbacks.
 */
final class NotificationPreferences
{
    public const KEY_PLAYBACK_ENABLED = 'notify_playback_enabled';
    public const KEY_SEERR_ENABLED = 'notify_seerr_enabled';
    public const KEY_QUIET_ENABLED = 'notify_quiet_hours_enabled';
    public const KEY_QUIET_START = 'notify_quiet_hours_start';
    public const KEY_QUIET_END = 'notify_quiet_hours_end';
    public const KEY_QUIET_ALLOW_SEERR = 'notify_quiet_hours_allow_seerr';
    public const KEY_HIGH_LOAD_STREAMS = 'notify_high_load_streams';
    public const KEY_HIGH_LOAD_TRANSCODES = 'notify_high_load_transcodes';
    public const KEY_HIGH_LOAD_COOLDOWN = 'notify_high_load_cooldown';
    public const KEY_DIGEST_FREQUENCY = 'notify_digest_frequency';
    public const KEY_DIGEST_DAY = 'notify_digest_day';
    public const KEY_DIGEST_HOUR = 'notify_digest_hour';

    public const DEFAULT_QUIET_START = '23:00';
    public const DEFAULT_QUIET_END = '07:00';
    public const DEFAULT_HIGH_LOAD_STREAMS = 5;
    public const DEFAULT_HIGH_LOAD_TRANSCODES = 3;
    public const DEFAULT_HIGH_LOAD_COOLDOWN = 1800;
    public const HIGH_LOAD_COOLDOWNS = [900, 1800, 3600, 7200];
    public const DIGEST_FREQUENCIES = ['weekly', 'monthly'];
    public const DEFAULT_DIGEST_FREQUENCY = 'weekly';
    public const DEFAULT_DIGEST_DAY = 1;
    public const DEFAULT_DIGEST_HOUR = 9;

    public static function envMasterEnabled(): bool
    {
        return Config::bool('PUSH_ENABLED', true);
    }

    public static function playbackToggle(): bool
    {
        $stored = self::readSetting(self::KEY_PLAYBACK_ENABLED);

        return $stored === null ? true : $stored !== '0';
    }

    public static function seerrToggle(): bool
    {
        $stored = self::readSetting(self::KEY_SEERR_ENABLED);
        if ($stored !== null) {
            return $stored !== '0';
        }

        return Config::bool('SEERR_NOTIFY_ENABLED', true);
    }

    public static function playbackEnabled(): bool
    {
        return self::envMasterEnabled() && self::playbackToggle();
    }

    public static function seerrEnabled(): bool
    {
        return self::envMasterEnabled() && self::seerrToggle();
    }

    public static function quietHoursEnabled(): bool
    {
        return self::readSetting(self::KEY_QUIET_ENABLED) === '1';
    }

    public static function quietHoursStart(): string
    {
        $raw = self::readSetting(self::KEY_QUIET_START);

        return $raw !== null && self::isValidTime($raw) ? $raw : self::DEFAULT_QUIET_START;
    }

    public static function quietHoursEnd(): string
    {
        $raw = self::readSetting(self::KEY_QUIET_END);

        return $raw !== null && self::isValidTime($raw) ? $raw : self::DEFAULT_QUIET_END;
    }

    public static function quietHoursAllowSeerr(): bool
    {
        return self::readSetting(self::KEY_QUIET_ALLOW_SEERR) === '1';
    }

    public static function highLoadStreamsThreshold(): int
    {
        $raw = self::readSetting(self::KEY_HIGH_LOAD_STREAMS);
        if ($raw === null || !ctype_digit($raw)) {
            return self::DEFAULT_HIGH_LOAD_STREAMS;
        }
        $value = (int) $raw;

        return ($value >= 0 && $value <= 50) ? $value : self::DEFAULT_HIGH_LOAD_STREAMS;
    }

    public static function highLoadTranscodesThreshold(): int
    {
        $raw = self::readSetting(self::KEY_HIGH_LOAD_TRANSCODES);
        if ($raw === null || !ctype_digit($raw)) {
            return self::DEFAULT_HIGH_LOAD_TRANSCODES;
        }
        $value = (int) $raw;

        return ($value >= 0 && $value <= 20) ? $value : self::DEFAULT_HIGH_LOAD_TRANSCODES;
    }

    public static function highLoadCooldown(): int
    {
        $raw = self::readSetting(self::KEY_HIGH_LOAD_COOLDOWN);
        if ($raw === null || !ctype_digit($raw)) {
            return self::DEFAULT_HIGH_LOAD_COOLDOWN;
        }
        $value = (int) $raw;

        return in_array($value, self::HIGH_LOAD_COOLDOWNS, true) ? $value : self::DEFAULT_HIGH_LOAD_COOLDOWN;
    }

    public static function digestFrequency(): string
    {
        $raw = self::readSetting(self::KEY_DIGEST_FREQUENCY);

        return ($raw !== null && in_array($raw, self::DIGEST_FREQUENCIES, true))
            ? $raw
            : self::DEFAULT_DIGEST_FREQUENCY;
    }

    public static function digestDay(): int
    {
        $raw = self::readSetting(self::KEY_DIGEST_DAY);
        if ($raw === null || !ctype_digit($raw)) {
            return self::DEFAULT_DIGEST_DAY;
        }
        $value = (int) $raw;

        return ($value >= 1 && $value <= 7) ? $value : self::DEFAULT_DIGEST_DAY;
    }

    public static function digestHour(): int
    {
        $raw = self::readSetting(self::KEY_DIGEST_HOUR);
        if ($raw === null || !ctype_digit($raw)) {
            return self::DEFAULT_DIGEST_HOUR;
        }
        $value = (int) $raw;

        return ($value >= 0 && $value <= 23) ? $value : self::DEFAULT_DIGEST_HOUR;
    }

    public static function isValidTime(string $value): bool
    {
        return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) === 1;
    }

    public static function isQuietNow(?\DateTimeImmutable $now = null): bool
    {
        if (!self::quietHoursEnabled()) {
            return false;
        }

        $start = self::toMinutes(self::quietHoursStart());
        $end = self::toMinutes(self::quietHoursEnd());
        if ($start === $end) {
            return false;
        }

        $tz = self::timezone();
        $local = ($now ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);
        $current = ((int) $local->format('G')) * 60 + (int) $local->format('i');

        if ($start < $end) {
            return $current >= $start && $current < $end;
        }

        // Overnight window (for example 23:00 -> 07:00).
        return $current >= $start || $current < $end;
    }

    public static function suppressesPlayback(?\DateTimeImmutable $now = null): bool
    {
        return self::isQuietNow($now);
    }

    public static function suppressesSeerr(?\DateTimeImmutable $now = null): bool
    {
        return self::isQuietNow($now) && !self::quietHoursAllowSeerr();
    }

    /**
     * @return array{
     *   push_env_disabled: bool,
     *   playback_enabled: bool,
     *   seerr_enabled: bool,
     *   quiet_hours_enabled: bool,
     *   quiet_hours_start: string,
     *   quiet_hours_end: string,
     *   quiet_hours_allow_seerr: bool,
     *   quiet_hours_active: bool,
     *   timezone: string,
     *   routing: array<string, mixed>,
     *   high_load_streams: int,
     *   high_load_transcodes: int,
     *   high_load_cooldown: int,
     *   digest_frequency: string,
     *   digest_day: int,
     *   digest_hour: int,
     * }
     */
    public static function snapshot(?\DateTimeImmutable $now = null): array
    {
        return [
            'push_env_disabled' => !self::envMasterEnabled(),
            'playback_enabled' => self::playbackToggle(),
            'seerr_enabled' => self::seerrToggle(),
            'quiet_hours_enabled' => self::quietHoursEnabled(),
            'quiet_hours_start' => self::quietHoursStart(),
            'quiet_hours_end' => self::quietHoursEnd(),
            'quiet_hours_allow_seerr' => self::quietHoursAllowSeerr(),
            'quiet_hours_active' => self::isQuietNow($now),
            'timezone' => Config::timezone(),
            'routing' => NotificationRouting::current()->form(),
            'high_load_streams' => self::highLoadStreamsThreshold(),
            'high_load_transcodes' => self::highLoadTranscodesThreshold(),
            'high_load_cooldown' => self::highLoadCooldown(),
            'digest_frequency' => self::digestFrequency(),
            'digest_day' => self::digestDay(),
            'digest_hour' => self::digestHour(),
        ];
    }

    private static function readSetting(string $key): ?string
    {
        try {
            return AppSettings::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function toMinutes(string $hhmm): int
    {
        [$hours, $minutes] = explode(':', $hhmm, 2);

        return ((int) $hours) * 60 + (int) $minutes;
    }

    private static function timezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone(Config::timezone());
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }
}
