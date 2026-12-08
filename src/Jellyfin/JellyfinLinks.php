<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Config;

final class JellyfinLinks
{
    public static function scopedPath(string $path, string $serverId, bool $includePrimary = false): string
    {
        if (($serverId === JellyfinConnection::PRIMARY_ID && !$includePrimary) || $path === '') {
            return $path;
        }
        $separator = str_contains($path, '?') ? '&' : '?';
        return $path . $separator . 'server=' . rawurlencode($serverId);
    }

    public static function baseUrl(string $apiUrl): ?string
    {
        $override = trim((string) Config::get('JELLYFIN_LINK_URL', ''));

        return self::validatedBaseUrl($override !== '' ? $override : $apiUrl);
    }

    public static function itemDetails(?string $browserBaseUrl, string $itemId, string $serverId): ?string
    {
        $base = $browserBaseUrl === null ? null : self::validatedBaseUrl($browserBaseUrl);
        if ($base === null || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $itemId) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $serverId) !== 1) {
            return null;
        }
        return $base . '/web/#/details?id=' . rawurlencode($itemId) . '&serverId=' . rawurlencode($serverId);
    }

    public static function validatedBaseUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || (string) ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            return null;
        }

        return $url;
    }
}
