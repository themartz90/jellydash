<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Log;
use Mk\Framework\I18n\Translator;

final class ImportFailure
{
    public static function message(\Throwable $error, ?Translator $translator = null): string
    {
        if ($error instanceof ImportValidationException) {
            $params = $error->messageParams;
            if ($error->messageKey === 'history.plugin_metadata_limit' && $translator !== null) {
                $fieldKey = match ($params['field'] ?? '') {
                    'item title' => 'history.plugin_field_item_title',
                    'series title' => 'history.plugin_field_series_title',
                    'client' => 'history.client',
                    'device' => 'history.device',
                    default => null,
                };
                if ($fieldKey !== null) {
                    $params['field'] = self::display($translator, $fieldKey, (string) $params['field']);
                }
            }
            return self::display($translator, $error->messageKey, $error->getMessage(), $params);
        }

        Log::logException($error);

        return self::display($translator, 'history.import_application_error', 'History import failed. Check the application log for details.');
    }

    /** @param array<string, int|string> $params */
    private static function display(?Translator $translator, ?string $key, string $fallback, array $params = []): string
    {
        $text = $key !== null ? $translator?->text($key, $params) : null;
        return mb_substr($text === null || $text === $key ? $fallback : $text, 0, 180);
    }
}
