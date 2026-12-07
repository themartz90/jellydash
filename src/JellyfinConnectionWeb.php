<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionRepository;
use Mk\Framework\Jellyfin\JellyfinConnectionService;

final class JellyfinConnectionWeb
{
    public static function service(): JellyfinConnectionService
    {
        return new JellyfinConnectionService(new JellyfinConnectionRepository(Container::db()));
    }

    /** @return array{url:string,linkUrl:string,verifyTls:bool,hasSecret:bool,source:string,revision:int,canRestoreEnvironment:bool} */
    public static function present(JellyfinConnection $connection): array
    {
        $data = $connection->managementData();
        return [
            'url' => $data['endpoint'], 'linkUrl' => $data['link_url'] ?? '',
            'verifyTls' => $data['verify_tls'], 'hasSecret' => $data['has_api_key'],
            'source' => $data['source'], 'revision' => $data['revision'],
            'canRestoreEnvironment' => $data['can_restore_environment'],
        ];
    }
}
