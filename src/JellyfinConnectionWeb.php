<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionRepository;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinConnectionService;

final class JellyfinConnectionWeb
{
    public static function service(): JellyfinConnectionService
    {
        return new JellyfinConnectionService(new JellyfinConnectionRepository(Container::db()));
    }

    /** @return \Closure(): void */
    public static function beforeWrite(Authorization $authorization, int $actor): \Closure
    {
        return static function () use ($authorization, $actor): void {
            if (!Config::bool('AUTH_ENABLED', false)) {
                return;
            }
            $user = $authorization->verifiedUserForWrite();
            if ($user === null || $user['id'] !== $actor || $user['role'] > Authorization::ROLE_ADMIN) {
                throw new JellyfinConnectionException('access_changed');
            }
        };
    }

    /** @return array{int, string} */
    public static function failure(string $reason): array
    {
        $key = match ($reason) {
            'invalid_endpoint', 'invalid_link_url', 'invalid_api_key', 'api_key_required', 'authentication_failed',
            'invalid_server_identity', 'connection_failed', 'different_server', 'history_identity_unavailable',
            'history_busy', 'storage_failed', 'stale_connection', 'access_changed', 'environment_unavailable',
            'invalid_name', 'unknown_server', 'primary_identity_unavailable', 'duplicate_server' => $reason,
            default => 'general',
        };
        $status = match ($key) {
            'stale_connection', 'different_server', 'history_identity_unavailable', 'history_busy',
            'environment_unavailable', 'duplicate_server', 'primary_identity_unavailable' => 409,
            'access_changed' => 403,
            'unknown_server' => 404,
            'connection_failed', 'authentication_failed', 'invalid_server_identity' => 502,
            'storage_failed', 'general' => 500,
            default => 422,
        };
        return [$status, $key];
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
