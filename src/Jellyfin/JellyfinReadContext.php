<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Database;

final class JellyfinReadContext
{
    private ?PlayHistoryRepository $history = null;
    private ?JellyfinClient $verifiedClient = null;

    public function __construct(
        public readonly Database $database,
        public readonly JellyfinConnection $connection,
        private readonly bool $requireBoundIdentity = true,
    ) {
    }

    public function history(): PlayHistoryRepository
    {
        return $this->history ??= new PlayHistoryRepository($this->database, connection: $this->connection);
    }

    public function verifiedClient(): JellyfinClient
    {
        if ($this->verifiedClient !== null) {
            return $this->verifiedClient;
        }
        if (!$this->connection->enabled || !$this->connection->configured()) {
            throw new JellyfinConnectionException('connection_failed');
        }
        if (($this->requireBoundIdentity || $this->isSecondary()) && $this->connection->boundServerId === null) {
            throw new JellyfinConnectionException('invalid_server_identity');
        }
        return $this->verifiedClient = (new JellyfinClient(connection: $this->connection))->verifiedRead();
    }

    public function isSecondary(): bool
    {
        return $this->connection->id !== JellyfinConnection::PRIMARY_ID;
    }

    public function cacheKey(): string
    {
        return hash('sha256', $this->connection->id . ':' . $this->connection->storageScope);
    }

    public function path(string $path): string
    {
        return JellyfinLinks::scopedPath($path, $this->connection->id, includePrimary: true);
    }
}
