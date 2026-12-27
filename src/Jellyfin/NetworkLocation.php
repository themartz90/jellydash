<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

/**
 * Classifies a Jellyfin session RemoteEndPoint as LAN, Remote, or unknown
 * without exposing raw IP addresses to templates or API payloads.
 */
final class NetworkLocation
{
    /** @return ''|'lan'|'remote' */
    public static function classify(?string $remoteEndPoint): string
    {
        $ip = self::extractIp($remoteEndPoint);
        if ($ip === null) {
            return '';
        }

        if (str_contains($ip, ':')) {
            return self::isPrivateIpv6($ip) ? 'lan' : 'remote';
        }

        return self::isPrivateIpv4($ip) ? 'lan' : 'remote';
    }

    private static function extractIp(?string $remoteEndPoint): ?string
    {
        if ($remoteEndPoint === null) {
            return null;
        }
        $raw = trim($remoteEndPoint);
        if ($raw === '') {
            return null;
        }

        // Bracketed IPv6 with optional port: [::1]:8096 or [fe80::1]
        if (str_starts_with($raw, '[')) {
            $end = strpos($raw, ']');
            if ($end === false) {
                return null;
            }
            $ip = substr($raw, 1, $end - 1);
        } elseif (substr_count($raw, ':') === 1) {
            // IPv4 with port: 192.168.1.5:8096
            [$ip] = explode(':', $raw, 2);
        } else {
            $ip = $raw;
        }

        // Strip IPv6 zone identifier (for example fe80::1%eth0)
        $zonePos = strpos($ip, '%');
        if ($zonePos !== false) {
            $ip = substr($ip, 0, $zonePos);
        }

        // Unwrap IPv4-mapped IPv6 addresses (::ffff:192.168.1.5)
        if (preg_match('/\A::ffff:(\d{1,3}(?:\.\d{1,3}){3})\z/i', $ip, $match) === 1) {
            $ip = $match[1];
        }

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private static function isPrivateIpv4(string $ip): bool
    {
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        // Unsigned comparison
        $addr = (int) sprintf('%u', $long);

        $ranges = [
            [167772160, 184549375],    // 10.0.0.0/8
            [1681915904, 1686110207],  // 100.64.0.0/10 (CGNAT / Tailscale)
            [2130706432, 2147483647],  // 127.0.0.0/8 (loopback)
            [2851995648, 2852061183],  // 169.254.0.0/16 (link-local)
            [2886729728, 2887778303],  // 172.16.0.0/12
            [3232235520, 3232301055],  // 192.168.0.0/16
        ];
        foreach ($ranges as [$start, $end]) {
            if ($addr >= $start && $addr <= $end) {
                return true;
            }
        }

        return false;
    }

    private static function isPrivateIpv6(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        // ::1 loopback
        if ($packed === str_repeat("\x00", 15) . "\x01") {
            return true;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        // fc00::/7 (ULA)
        if (($first & 0xFE) === 0xFC) {
            return true;
        }
        // fe80::/10 (link-local)
        if ($first === 0xFE && ($second & 0xC0) === 0x80) {
            return true;
        }

        return false;
    }
}
