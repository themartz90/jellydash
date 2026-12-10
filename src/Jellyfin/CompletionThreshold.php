<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\AppSettings;

final class CompletionThreshold
{
    public const DEFAULT_PERCENT = 90;
    public const MIN_PERCENT = 50;
    public const MAX_PERCENT = 100;

    public static function percent(): int
    {
        return self::parse(AppSettings::get('completion_threshold_pct')) ?? self::DEFAULT_PERCENT;
    }

    public static function parse(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('/^(?:5[0-9]|[6-9][0-9]|100)$/D', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    public static function reached(int $watchedSec, int $runtimeSec, ?int $percent = null): bool
    {
        if ($runtimeSec <= 0 || $watchedSec <= 0) {
            return false;
        }

        $threshold = $percent ?? self::percent();
        if ($threshold < self::MIN_PERCENT || $threshold > self::MAX_PERCENT) {
            $threshold = self::DEFAULT_PERCENT;
        }

        return $watchedSec * 100 >= $runtimeSec * $threshold;
    }
}
