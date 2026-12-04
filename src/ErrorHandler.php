<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\I18n\LocalePreference;

/**
 * Global exception handler.
 *
 * Logs any uncaught throwable and renders a friendly 500 page. Full details are
 * only shown when APP_DEBUG is on.
 */
final class ErrorHandler
{
    public static function register(): void
    {
        set_exception_handler([self::class, 'handle']);
    }

    public static function handle(\Throwable $e): void
    {
        Log::logException($e);

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }

        $fallback = '500 Internal Server Error';
        try {
            $translator = LocalePreference::translator();
            $message = $translator->textOr('shell.internal_error', $fallback);
            if (!headers_sent()) {
                header('Content-Language: ' . $translator->locale);
            }
        } catch (\Throwable) {
            $message = $fallback;
        }
        echo '<h1>' . htmlspecialchars($message, ENT_QUOTES) . '</h1>';
        if (Config::isDebug()) {
            echo '<pre>' . htmlspecialchars((string) $e, ENT_QUOTES) . '</pre>';
        }
    }
}
