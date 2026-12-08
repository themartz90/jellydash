<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\Jellyseerr\RequestLink;
use Mk\Framework\Jellyfin\JellyfinConnection;

class Pager
{

    public static function getPage(): ?string
    {
        return Main::captureGetString('page') ?? null;
    }

    public static function getCategory(): ?string
    {
        return Main::captureGetString('category') ?? null;
    }


    public static function homePage(): never
    {
        header('Location: /' . HOMEPAGE);
        exit();
    }

    public static function playbackServerId(mixed $value): ?string
    {
        return is_string($value) && ($value === JellyfinConnection::PRIMARY_ID || preg_match('/^[a-f0-9]{32}$/D', $value) === 1)
            ? $value : null;
    }

    public static function login(?int $seerrRequestId = null, ?string $serverId = null): never
    {
        $query = $seerrRequestId !== null ? '?seerr_request=' . $seerrRequestId : '';
        if ($query === '' && self::playbackServerId($serverId) !== null) {
            $query = '?playback_server=' . $serverId;
        }
        header('Location: /' . LOGIN_PAGE . $query);
        exit();
    }

    public static function afterLogin(?int $seerrRequestId, ?string $serverId = null): never
    {
        if ($seerrRequestId !== null) {
            header('Location: ' . RequestLink::path($seerrRequestId));
            exit();
        }
        if (self::playbackServerId($serverId) !== null) {
            header('Location: /now-playing?server=' . $serverId);
            exit();
        }
        self::homePage();
    }



}
