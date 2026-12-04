<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

/** Pins only local image-proxy URLs to the language of the rendered page. */
final class LocalizedImageUrl
{
    public static function pinBackground(string $background, string $locale): string
    {
        return preg_replace_callback(
            '/^url\("(\/api\/image\.php\?[^"\\r\\n]+)"\)/',
            static fn (array $match): string => 'url("' . self::pin($match[1], $locale) . '")',
            $background,
        ) ?? $background;
    }

    public static function pin(string $url, string $locale): string
    {
        $parts = parse_url($url);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host'])
            || ($parts['path'] ?? '') !== '/api/image.php') {
            return $url;
        }
        parse_str($parts['query'] ?? '', $query);
        if (array_key_exists('locale', $query)) {
            return $url;
        }
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
        $withoutFragment = $fragment === '' ? $url : substr($url, 0, -strlen($fragment));
        $locale = (new LocaleRegistry())->resolve($locale);
        return $withoutFragment . (isset($parts['query']) ? '&' : '?') . 'locale=' . rawurlencode($locale) . $fragment;
    }
}
