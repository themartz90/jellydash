<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use Mk\Framework\Config;
use Mk\Framework\Jellyseerr\RequestLink;
use Mk\Framework\Pager;

final class LocalePreference
{
    public const COOKIE = 'jellydash_locale';

    private const BROWSE_ROUTES = [
        'now-playing' => ['/now-playing', []],
        'history' => ['/history', ['search', 'user', 'library', 'client', 'method', 'range', 'start', 'end',
            'media_type', 'media_id', 'media_item_type', 'media_title', 'media_library', 'codec', 'reason', 'p', 'timeline', 'step']],
        'libraries' => ['/libraries', []],
        'statistics' => ['/statistics', ['range', 'through']],
        'statistics-year' => ['/statistics/year', ['year', 'viewer']],
        'statistics-recap' => ['/statistics/recap', ['month', 'viewer']],
        'server-activity' => ['/server-activity', ['range', 'type', 'severity', 'actor', 'start', 'end', 'anchor', 'page']],
        'jellyseerr' => ['/jellyseerr', ['filter', 'p', 'request']],
        'downloads' => ['/downloads', []],
    ];

    public static function returnPath(mixed $page, mixed $rawQuery = null, mixed $seerrRequest = null, mixed $playbackServer = null): string
    {
        if ($page === 'login') {
            $id = RequestLink::id($seerrRequest);
            if ($id === null && Pager::playbackServerId($playbackServer) !== null) {
                return '/login?playback_server=' . $playbackServer;
            }
            return '/login' . ($id === null ? '' : '?seerr_request=' . $id);
        }
        if ($page === 'settings') {
            return '/settings';
        }
        if (!is_string($page) || !isset(self::BROWSE_ROUTES[$page])) {
            return '/now-playing';
        }
        [$path, $keys] = self::BROWSE_ROUTES[$page];
        if (!is_string($rawQuery)) {
            return $path;
        }
        parse_str($rawQuery, $query);
        if (!in_array($page, ['downloads', 'jellyseerr'], true)
            && (Pager::playbackServerId($query['server'] ?? null) !== null || ($page === 'now-playing' && ($query['server'] ?? null) === 'all'))) {
            $keys[] = 'server';
        }
        $query = http_build_query(array_intersect_key($query, array_flip($keys)));
        return $query === '' ? $path : $path . '?' . $query;
    }

    public static function translator(mixed $requestLocale = null, ?Catalog $catalog = null, bool $useApiHeader = false): Translator
    {
        $catalog ??= new Catalog(ROOT_DIR . '/locales');
        $locale = LocaleRegistry::DEFAULT_LOCALE;
        $choices = [
            $requestLocale,
            $useApiHeader ? ($_SERVER['HTTP_X_JELLYDASH_LOCALE'] ?? null) : null,
            $_COOKIE[self::COOKIE] ?? null,
            Config::get('APP_DEFAULT_LANGUAGE'),
        ];
        foreach ($choices as $choice) {
            if (is_string($choice) && $catalog->locales->accepts($choice)) {
                $locale = $choice;
                break;
            }
        }

        return new Translator($catalog, $locale, Config::timezone());
    }

    public static function apiTranslator(): Translator
    {
        $translator = self::translator(useApiHeader: true);
        header('Content-Language: ' . $translator->locale);
        header('Vary: Cookie, X-Jellydash-Locale');

        return $translator;
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string} */
    public static function cookieOptions(bool $secure, int $now): array
    {
        return [
            'expires' => $now + 365 * 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }
}
