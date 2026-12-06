<?php

declare(strict_types=1);

namespace Mk\Framework;

/**
 * Shared parser and encoder for comma-safe exclusion lists stored in AppSettings.
 *
 * Settings are saved as JSON arrays so names containing commas or quotes round-trip
 * cleanly. Reading accepts both JSON arrays and legacy CSV values (including
 * environment fallbacks and existing installations).
 */
final class ExclusionList
{
    /** @return list<string> */
    public static function parse(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }

        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && array_is_list($decoded)) {
                $allStrings = true;
                foreach ($decoded as $item) {
                    if (!is_string($item)) {
                        $allStrings = false;
                        break;
                    }
                }
                if ($allStrings) {
                    return self::normalize($decoded);
                }
            }
        }

        return self::parseCsv($raw);
    }

    /**
     * @param array<int, mixed> $checked
     * @return list<string>
     */
    public static function fromForm(array $checked, string $additional): array
    {
        return self::normalize([...$checked, ...self::parseCsv($additional)]);
    }

    /** @param array<int, string> $names */
    public static function storedValue(array $names): string
    {
        return json_encode(self::normalize($names), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param array<int, string> $names */
    public static function csvFieldValue(array $names): string
    {
        return implode(',', array_map(static function (string $name): string {
            if (!str_contains($name, ',') && !str_contains($name, '"')) {
                return $name;
            }

            return '"' . str_replace('"', '""', $name) . '"';
        }, $names));
    }

    /** @return list<string> */
    private static function parseCsv(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return self::normalize(str_getcsv($raw, ',', '"', ''));
    }

    /**
     * @param array<int, mixed> $names
     * @return list<string>
     */
    private static function normalize(array $names): array
    {
        $unique = [];
        foreach ($names as $name) {
            if (!is_string($name)) {
                continue;
            }
            $name = trim($name);
            if ($name === '' || mb_strlen($name, 'UTF-8') > 128) {
                continue;
            }
            $key = mb_strtolower($name, 'UTF-8');
            $unique[$key] ??= $name;
        }

        return array_values($unique);
    }
}
