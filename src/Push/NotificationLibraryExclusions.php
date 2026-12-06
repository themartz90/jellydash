<?php

declare(strict_types=1);

namespace Mk\Framework\Push;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;
use Mk\Framework\ExclusionList;

/**
 * Library names for playback alerts. Settings use JSON so a library name can
 * contain commas; the environment fallback and manual field accept CSV.
 */
final class NotificationLibraryExclusions
{
    /** @return list<string> */
    public static function names(bool $requireAvailable = false): array
    {
        $stored = AppSettings::get('push_ignore_libraries', null, $requireAvailable);
        if ($stored === null) {
            return ExclusionList::parseCsv((string) Config::get('PUSH_IGNORE_LIBRARIES', ''));
        }
        if ($stored === '') {
            return [];
        }

        $decoded = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new \UnexpectedValueException('Invalid notification library exclusions setting.');
        }
        foreach ($decoded as $name) {
            if (!is_string($name)) {
                throw new \UnexpectedValueException('Invalid notification library exclusions setting.');
            }
        }

        return ExclusionList::normalize($decoded);
    }

    /**
     * @param array<int, mixed> $checked
     * @return list<string>
     */
    public static function fromForm(array $checked, string $additional): array
    {
        return ExclusionList::fromForm($checked, $additional);
    }

    /** @param array<int, string> $names */
    public static function storedValue(array $names): string
    {
        return ExclusionList::storedValue($names);
    }

    /** @param array<int, string> $names */
    public static function csvFieldValue(array $names): string
    {
        return ExclusionList::csvFieldValue($names);
    }
}
