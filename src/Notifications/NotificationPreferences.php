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

    public const DEFAULT_QUIET_START = '23:00';
    public const DEFAULT_QUIET_END = '07:00';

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
