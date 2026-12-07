<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Integrations\ConnectionInput;

/**
 * @phpstan-import-type ConnectionRow from JellyfinConnectionRepository
 */
final class JellyfinConnectionService
{
    /** @var \Closure(JellyfinConnection):string */
    private readonly \Closure $verify;

    /**
     * The verifier must authenticate and return Jellyfin's server ID.
     * @param (callable(JellyfinConnection):string)|null $verify
     */
    public function __construct(private readonly JellyfinConnectionRepository $repository, ?callable $verify = null)
    {
        $this->verify = $verify !== null ? $verify(...) : self::verifyRemote(...);
    }

    public function resolve(): JellyfinConnection
    {
        return $this->effective($this->repository->read());
    }

    public function test(
        string $endpoint,
        #[\SensitiveParameter] ?string $apiKey,
        bool $verifyTls,
        int $expectedRevision,
        ?string $linkUrl = null,
    ): string {
        [$candidate, $current] = $this->proposal($endpoint, $apiKey, $verifyTls, $expectedRevision, $linkUrl, forSave: false);
        $serverId = $this->verifyIdentity($candidate);
        $this->bindingScope($current, $candidate, $serverId, $this->legacyProof($current, $candidate, $serverId));

        return $serverId;
    }

    public function save(
        string $endpoint,
        #[\SensitiveParameter] ?string $apiKey,
        bool $verifyTls,
        int $expectedRevision,
        ?string $linkUrl = null,
        ?callable $beforeWrite = null,
    ): JellyfinConnection {
        [$candidate, $current] = $this->proposal($endpoint, $apiKey, $verifyTls, $expectedRevision, $linkUrl, forSave: true);
        $serverId = $this->verifyIdentity($candidate);
        $legacyId = $this->legacyProof($current, $candidate, $serverId);
        return $this->commit($candidate, $serverId, $expectedRevision, $legacyId, $beforeWrite);
    }

    public function useEnvironment(int $expectedRevision, ?callable $beforeWrite = null): JellyfinConnection
    {
        $row = $this->repository->read();
        $current = $this->effective($row);
        self::assertRevision($current->revision, $expectedRevision);
        if ($current->source !== 'database') {
            return $current;
        }

        if (!$current->canRestoreEnvironment) {
            throw new JellyfinConnectionException('environment_unavailable');
        }
        $environment = $this->environment($row);
        $serverId = $this->verifyIdentity($environment);
        $restored = new JellyfinConnection(
            $environment->source, $environment->endpoint, $environment->apiKey(), $environment->verifyTls,
            $expectedRevision + 1, $current->storageScope, $serverId, $environment->linkUrl,
        );

        return $this->commit($restored, $serverId, $expectedRevision, null, $beforeWrite);
    }

    /** @return array{JellyfinConnection,JellyfinConnection} */
    private function proposal(
        string $endpoint,
        #[\SensitiveParameter] ?string $apiKey,
        bool $verifyTls,
        int $expectedRevision,
        ?string $linkUrl,
        bool $forSave,
    ): array {
        $row = $this->repository->read();
        $current = $this->effective($row);
        self::assertRevision($current->revision, $expectedRevision);

        $endpoint = self::normalizedEndpoint($endpoint);
        if ($linkUrl === null) {
            $linkUrl = $current->linkUrl !== null ? self::comparableEndpoint($current->linkUrl) : null;
        } elseif (trim($linkUrl) !== '') {
            $linkUrl = self::normalizedEndpoint($linkUrl, 'invalid_link_url');
        } else {
            $linkUrl = null;
        }

        if ($apiKey === null || $apiKey === '') {
            if ($current->apiKey() === '' || ($forSave && $current->source !== 'database')
                || self::comparableEndpoint($current->endpoint) !== $endpoint
                || (str_starts_with($endpoint, 'https://') && $current->verifyTls && !$verifyTls)) {
                throw new JellyfinConnectionException('api_key_required');
            }
            $apiKey = $current->apiKey();
        }

        self::validateKey($apiKey);
        $storageScope = $row === null && self::comparableEndpoint($current->endpoint) === null && !$this->repository->hasHistory()
            ? ThemePlaybackExclusions::serverKey($endpoint)
            : $current->storageScope;

        return [new JellyfinConnection(
            'database', $endpoint, $apiKey, $verifyTls, $expectedRevision + 1, $storageScope, linkUrl: $linkUrl,
        ), $current];
    }

    /** @param ConnectionRow|null $row */
    private function effective(?array $row): JellyfinConnection
    {
        if ($row === null || $row['endpoint'] === null) {
            return $this->environment($row);
        }

        return new JellyfinConnection(
            'database', $row['endpoint'], $this->repository->apiKey($row), $row['verify_tls'],
            $row['config_revision'], $row['storage_scope'], $row['verified_server_id'], $row['link_url'],
            $this->usableEnvironment(),
        );
    }

    /** @param ConnectionRow|null $row */
    private function environment(?array $row): JellyfinConnection
    {
        return JellyfinConnection::fromEnvironment(
            $row['storage_scope'] ?? null, $row['config_revision'] ?? 0, $row['verified_server_id'] ?? null,
        );
    }

    private function usableEnvironment(): bool
    {
        return $this->environment(null)->configured();
    }

    private function verifyIdentity(JellyfinConnection $connection): string
    {
        $endpoint = self::normalizedEndpoint($connection->endpoint);
        self::validateKey($connection->apiKey());
        $target = new JellyfinConnection(
            $connection->source, $endpoint, $connection->apiKey(), $connection->verifyTls,
            $connection->revision, $connection->storageScope,
        );
        try {
            $id = ($this->verify)($target);
        } catch (JellyfinConnectionException $e) {
            if (in_array($e->reason, ['authentication_failed', 'invalid_server_identity'], true)) {
                throw new JellyfinConnectionException($e->reason);
            }
            throw new JellyfinConnectionException('connection_failed');
        } catch (\Exception) {
            throw new JellyfinConnectionException('connection_failed');
        }

        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) !== 1) {
            throw new JellyfinConnectionException('invalid_server_identity');
        }

        return ThemePlaybackExclusions::canonicalItemId($id);
    }

    private static function verifyRemote(JellyfinConnection $connection): string
    {
        $client = new ServerActivityClient($connection->endpoint, $connection->apiKey(), $connection->verifyTls);
        try {
            // System/Info can also be available during Jellyfin's startup wizard.
            // Verify access to Sessions, which is required for Jellydash collection.
            $sessions = $client->get('/Sessions?ActiveWithinSeconds=1', 3.0);
            $system = $client->get('/System/Info', 3.0);
        } catch (ServerActivityException $e) {
            throw new JellyfinConnectionException($e->state === 'forbidden' ? 'authentication_failed' : 'connection_failed');
        }
        if (!array_is_list($sessions) || !is_string($system['Id'] ?? null)) {
            throw new JellyfinConnectionException('invalid_server_identity');
        }

        return $system['Id'];
    }

    private function legacyProof(JellyfinConnection $current, JellyfinConnection $candidate, string $serverId): ?string
    {
        if ($current->boundServerId !== null) {
            return null;
        }
        $recorded = $this->repository->recordedIdentityMatches($candidate->storageScope, $serverId);
        if ($recorded === false) {
            throw new JellyfinConnectionException('different_server');
        }
        if ($recorded === true
            || (self::comparableEndpoint($current->endpoint) === $candidate->endpoint && $current->verifyTls === $candidate->verifyTls)) {
            return null;
        }
        if (!$current->configured()) {
            if ($this->repository->hasHistory()) {
                throw new JellyfinConnectionException('history_identity_unavailable');
            }
            return null;
        }

        try {
            return $this->verifyIdentity($current);
        } catch (JellyfinConnectionException) {
            throw new JellyfinConnectionException('history_identity_unavailable');
        }
    }

    private function bindingScope(JellyfinConnection $current, JellyfinConnection $candidate, string $candidateId, ?string $legacyId): string
    {
        if ($current->boundServerId !== null) {
            if ($current->boundServerId !== $candidateId) {
                throw new JellyfinConnectionException('different_server');
            }
            return $current->storageScope;
        }
        $recorded = $this->repository->recordedIdentityMatches($candidate->storageScope, $candidateId);
        if ($recorded === false || ($legacyId !== null && $legacyId !== $candidateId)) {
            throw new JellyfinConnectionException('different_server');
        }
        if ($recorded === true) {
            return $candidate->storageScope;
        }
        $sameEndpoint = self::comparableEndpoint($current->endpoint) === $candidate->endpoint;
        if (($legacyId === null || $sameEndpoint)
            && $current->endpoint !== '' && $this->repository->hasPendingSamples($current->storageScope)) {
            // A response from the same address only describes the current server.
            // Pending playback needs independent evidence of the original server.
            throw new JellyfinConnectionException('history_identity_unavailable');
        }
        if ($legacyId !== null || ($sameEndpoint && $current->verifyTls === $candidate->verifyTls)) {
            return $candidate->storageScope;
        }
        if ($current->configured() || $this->repository->hasHistory()) {
            throw new JellyfinConnectionException('history_identity_unavailable');
        }

        // A fresh setup using an incomplete environment can start in a new
        // scope. A late capture from the old URL stays in its own queue.
        return ThemePlaybackExclusions::serverKey($candidate->endpoint);
    }

    private function commit(JellyfinConnection $candidate, string $serverId, int $expectedRevision, ?string $legacyId, ?callable $beforeWrite): JellyfinConnection
    {
        try {
            return $this->repository->change(function () use ($candidate, $serverId, $expectedRevision, $legacyId, $beforeWrite): JellyfinConnection {
                $current = $this->resolve();
                self::assertRevision($current->revision, $expectedRevision);
                if ($beforeWrite !== null) {
                    $beforeWrite();
                }
                $storageScope = $this->bindingScope($current, $candidate, $serverId, $legacyId);
                $saved = new JellyfinConnection(
                    $candidate->source, $candidate->endpoint, $candidate->apiKey(), $candidate->verifyTls,
                    $candidate->revision, $storageScope, $serverId, $candidate->linkUrl,
                    $candidate->source === 'database' && $this->usableEnvironment(),
                );
                $this->repository->write($saved);
                return $saved;
            });
        } catch (HistoryWriteBusyException) {
            throw new JellyfinConnectionException('history_busy');
        } catch (\Dibi\DriverException $e) {
            if (in_array((int) $e->getCode(), [5, 6, 1205, 1213], true)) {
                throw new JellyfinConnectionException('history_busy');
            }
            throw new JellyfinConnectionException('storage_failed');
        }
    }

    private static function assertRevision(int $actual, int $expected): void
    {
        if ($actual !== $expected) {
            throw new JellyfinConnectionException('stale_connection');
        }
    }

    private static function normalizedEndpoint(string $endpoint, string $reason = 'invalid_endpoint'): string
    {
        return self::comparableEndpoint($endpoint) ?? throw new JellyfinConnectionException($reason);
    }

    private static function comparableEndpoint(string $endpoint): ?string
    {
        try {
            return ConnectionInput::normalizeUrl($endpoint);
        } catch (\InvalidArgumentException|\ValueError) {
            return null;
        }
    }

    private static function validateKey(#[\SensitiveParameter] string $key): void
    {
        if (!JellyfinConnection::validApiKey($key)) {
            throw new JellyfinConnectionException('invalid_api_key');
        }
    }
}
