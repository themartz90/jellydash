<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Integrations\ConnectionInput;

/**
 * @phpstan-import-type ConnectionRow from JellyfinConnectionRepository
 * @phpstan-import-type SecondaryRow from JellyfinConnectionRepository
 * @phpstan-type RemoteIdentity array{serverId:string,serverName:string}
 */
final class JellyfinConnectionService
{
    /** @var \Closure(JellyfinConnection):(string|RemoteIdentity) */
    private readonly \Closure $verify;

    /**
     * The verifier must authenticate and return Jellyfin's server ID.
     * @param (callable(JellyfinConnection):(string|RemoteIdentity))|null $verify
     */
    public function __construct(private readonly JellyfinConnectionRepository $repository, ?callable $verify = null)
    {
        $this->verify = $verify !== null ? $verify(...) : self::verifyRemote(...);
    }

    public function resolve(): JellyfinConnection
    {
        return $this->effective($this->repository->read());
    }

    public function find(string $id): ?JellyfinConnection
    {
        if ($id === JellyfinConnection::PRIMARY_ID) {
            return $this->resolve();
        }
        $row = $this->repository->readSecondary($id);
        return $row !== null ? $this->secondary($row) : null;
    }

    /** @return list<JellyfinConnection> */
    public function connections(): array
    {
        return [$this->resolve(), ...array_map($this->secondary(...), $this->repository->secondaryRows())];
    }

    /** @return RemoteIdentity */
    public function testSecondary(
        ?string $id,
        string $endpoint,
        #[\SensitiveParameter] ?string $apiKey,
        bool $verifyTls,
        int $expectedRevision,
        ?string $linkUrl = null,
    ): array {
        [, $identity] = $this->prepareSecondary($id, $endpoint, $apiKey, $verifyTls, $expectedRevision, $linkUrl);
        return $identity;
    }

    public function saveSecondary(
        ?string $id,
        string $name,
        string $endpoint,
        #[\SensitiveParameter] ?string $apiKey,
        bool $verifyTls,
        int $expectedRevision,
        ?string $linkUrl = null,
        bool $enabled = true,
        ?callable $beforeWrite = null,
    ): JellyfinConnection {
        $name = trim($name);
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 80 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new JellyfinConnectionException('invalid_name');
        }
        [$candidate, $identity, $original, $primaryIdentity] = $this->prepareSecondary(
            $id, $endpoint, $apiKey, $verifyTls, $expectedRevision, $linkUrl, $name, $enabled,
        );
        $remote = $identity['serverId'];

        return $this->repository->change(function () use ($candidate, $original, $id, $expectedRevision, $remote, $primaryIdentity, $beforeWrite): JellyfinConnection {
            $primary = $this->resolve();
            if ($primary->revision !== $original->revision || $primary->endpoint !== $original->endpoint
                || $primary->apiKey() !== $original->apiKey() || $primary->verifyTls !== $original->verifyTls) {
                throw new JellyfinConnectionException('stale_connection');
            }
            $current = $id !== null ? $this->find($id) : null;
            self::assertRevision($current->revision ?? 0, $expectedRevision);
            $this->repository->assertRemoteAvailable($remote, $candidate->id);
            if ($beforeWrite !== null) {
                $beforeWrite();
            }
            if ($primary->boundServerId === null) {
                $this->pinOriginalIdentity($primary, $primaryIdentity);
            }
            $saved = new JellyfinConnection(
                'database', $candidate->endpoint, $candidate->apiKey(), $candidate->verifyTls, $candidate->revision,
                $candidate->storageScope, $remote, $candidate->linkUrl,
                id: $candidate->id, name: $candidate->name, enabled: $candidate->enabled,
            );
            $this->repository->writeSecondary($saved);
            return $saved;
        }, $id);
    }

    /** @return array{JellyfinConnection, RemoteIdentity, JellyfinConnection, RemoteIdentity} */
    private function prepareSecondary(
        ?string $id,
        string $endpoint,
        #[\SensitiveParameter] ?string $apiKey,
        bool $verifyTls,
        int $expectedRevision,
        ?string $linkUrl,
        string $name = '',
        bool $enabled = true,
    ): array {
        $existing = $id !== null ? $this->find($id) : null;
        if ($id !== null && ($id === JellyfinConnection::PRIMARY_ID || $existing === null)) {
            throw new JellyfinConnectionException('unknown_server');
        }
        self::assertRevision($existing->revision ?? 0, $expectedRevision);
        $endpoint = self::normalizedEndpoint($endpoint);
        if ($apiKey === null || $apiKey === '') {
            if ($existing === null || $existing->endpoint !== $endpoint || $existing->apiKey() === ''
                || (str_starts_with($endpoint, 'https://') && $existing->verifyTls && !$verifyTls)) {
                throw new JellyfinConnectionException('api_key_required');
            }
            $apiKey = $existing->apiKey();
        }
        $linkUrl = $linkUrl === null
            ? $existing?->linkUrl
            : (trim($linkUrl) === '' ? null : self::normalizedEndpoint($linkUrl, 'invalid_link_url'));
        $localId = $id ?? bin2hex(random_bytes(16));
        $scope = $existing->storageScope ?? hash('sha256', 'jellyfin-connection:' . $localId);
        $candidate = new JellyfinConnection(
            'database', $endpoint, $apiKey, $verifyTls, $expectedRevision + 1,
            $scope, linkUrl: $linkUrl, id: $localId, name: $name, enabled: $enabled,
        );
        $identity = $this->probeIdentity($candidate);
        if ($existing !== null && $existing->boundServerId !== $identity['serverId']) {
            throw new JellyfinConnectionException('different_server');
        }
        $original = $this->resolve();
        try {
            $primaryIdentity = $original->boundServerId === null
                ? $this->probeIdentity($original) : ['serverId' => $original->boundServerId, 'serverName' => $original->name];
        } catch (JellyfinConnectionException) {
            throw new JellyfinConnectionException('primary_identity_unavailable');
        }
        if ($primaryIdentity['serverId'] === $identity['serverId']) {
            throw new JellyfinConnectionException('duplicate_server');
        }
        $this->repository->assertRemoteAvailable($identity['serverId'], $localId);
        if ($original->boundServerId === null) {
            $this->assertOriginalIdentityCanBePinned($original, $primaryIdentity['serverId']);
        }
        return [$candidate, $identity, $original, $primaryIdentity];
    }

    /** Retire an unreachable server without changing its credentials or History owner. */
    public function disableSecondary(string $id, int $expectedRevision, ?callable $beforeWrite = null): void
    {
        $this->repository->change(function () use ($id, $expectedRevision, $beforeWrite): void {
            $current = $id !== JellyfinConnection::PRIMARY_ID ? $this->find($id) : null;
            if ($current === null) {
                throw new JellyfinConnectionException('unknown_server');
            }
            self::assertRevision($current->revision, $expectedRevision);
            if ($beforeWrite !== null) {
                $beforeWrite();
            }
            $this->repository->disableSecondary($id, $expectedRevision);
        }, $id === JellyfinConnection::PRIMARY_ID ? null : $id);
    }

    /** @param RemoteIdentity $identity */
    private function pinOriginalIdentity(JellyfinConnection $primary, array $identity): void
    {
        $this->assertOriginalIdentityCanBePinned($primary, $identity['serverId']);
        $this->repository->write(new JellyfinConnection(
            $primary->source, $primary->endpoint, $primary->apiKey(), $primary->verifyTls,
            $primary->revision + 1, $primary->storageScope, $identity['serverId'], $primary->linkUrl,
            name: $identity['serverName'],
        ));
    }

    private function assertOriginalIdentityCanBePinned(JellyfinConnection $primary, string $serverId): void
    {
        $recorded = $this->repository->recordedIdentityMatches($primary->storageScope, $serverId);
        if ($recorded === false) {
            throw new JellyfinConnectionException('different_server');
        }
        if ($recorded === null && $this->repository->hasPendingSamples($primary->storageScope)) {
            throw new JellyfinConnectionException('history_identity_unavailable');
        }
        $this->repository->assertRemoteAvailable($serverId, JellyfinConnection::PRIMARY_ID);
    }

    /** @param SecondaryRow $row */
    private function secondary(array $row): JellyfinConnection
    {
        return new JellyfinConnection(
            'database', $row['endpoint'], $this->repository->apiKey($row, $row['id']), $row['verify_tls'],
            $row['config_revision'], $row['storage_scope'], $row['verified_server_id'], $row['link_url'],
            id: $row['id'], name: $row['display_name'], enabled: $row['enabled'],
        );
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
        $this->repository->assertRemoteAvailable($serverId, JellyfinConnection::PRIMARY_ID);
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
        $identity = $this->probeIdentity($candidate);
        $legacyId = $this->legacyProof($current, $candidate, $identity['serverId']);
        return $this->commit($candidate, $identity, $expectedRevision, $legacyId, $beforeWrite);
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
        $identity = $this->probeIdentity($environment);
        $restored = new JellyfinConnection(
            $environment->source, $environment->endpoint, $environment->apiKey(), $environment->verifyTls,
            $expectedRevision + 1, $current->storageScope, $identity['serverId'], $environment->linkUrl,
        );

        return $this->commit($restored, $identity, $expectedRevision, null, $beforeWrite);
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
            name: $row['display_name'],
        );
    }

    /** @param ConnectionRow|null $row */
    private function environment(?array $row): JellyfinConnection
    {
        return JellyfinConnection::fromEnvironment(
            $row['storage_scope'] ?? null, $row['config_revision'] ?? 0, $row['verified_server_id'] ?? null,
            $row['display_name'] ?? '',
        );
    }

    private function usableEnvironment(): bool
    {
        return $this->environment(null)->configured();
    }

    private function verifyIdentity(JellyfinConnection $connection): string
    {
        return $this->probeIdentity($connection)['serverId'];
    }

    /** @return RemoteIdentity */
    private function probeIdentity(JellyfinConnection $connection): array
    {
        $endpoint = self::normalizedEndpoint($connection->endpoint);
        self::validateKey($connection->apiKey());
        $target = new JellyfinConnection(
            $connection->source, $endpoint, $connection->apiKey(), $connection->verifyTls,
            $connection->revision, $connection->storageScope,
            id: $connection->id,
        );
        try {
            $result = ($this->verify)($target);
        } catch (JellyfinConnectionException $e) {
            if (in_array($e->reason, ['authentication_failed', 'invalid_server_identity'], true)) {
                throw new JellyfinConnectionException($e->reason);
            }
            throw new JellyfinConnectionException('connection_failed');
        } catch (\Exception) {
            throw new JellyfinConnectionException('connection_failed');
        }

        $id = is_string($result) ? $result : $result['serverId'];
        $key = $connection->apiKey();
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) !== 1 || strcasecmp($id, $key) === 0
            || (strlen($key) >= 16 && stripos($id, $key) !== false)) {
            throw new JellyfinConnectionException('invalid_server_identity');
        }

        $name = is_string($result) ? '' : $result['serverName'];
        if (stripos($name, $key) !== false) {
            $name = '';
        }
        $name = trim(preg_replace('/[\s\p{C}]+/u', ' ', $name) ?? '');
        return ['serverId' => ThemePlaybackExclusions::canonicalItemId($id), 'serverName' => mb_substr($name, 0, 80)];
    }

    /** @return RemoteIdentity */
    private static function verifyRemote(JellyfinConnection $connection): array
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

        return ['serverId' => $system['Id'], 'serverName' => is_string($system['ServerName'] ?? null) ? $system['ServerName'] : ''];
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

    /** @param RemoteIdentity $identity */
    private function commit(JellyfinConnection $candidate, array $identity, int $expectedRevision, ?string $legacyId, ?callable $beforeWrite): JellyfinConnection
    {
        return $this->repository->change(function () use ($candidate, $identity, $expectedRevision, $legacyId, $beforeWrite): JellyfinConnection {
            $current = $this->resolve();
            self::assertRevision($current->revision, $expectedRevision);
            if ($beforeWrite !== null) {
                $beforeWrite();
            }
            $serverId = $identity['serverId'];
            $storageScope = $this->bindingScope($current, $candidate, $serverId, $legacyId);
            $this->repository->assertRemoteAvailable($serverId, JellyfinConnection::PRIMARY_ID);
            $saved = new JellyfinConnection(
                $candidate->source, $candidate->endpoint, $candidate->apiKey(), $candidate->verifyTls,
                $candidate->revision, $storageScope, $serverId, $candidate->linkUrl,
                $candidate->source === 'database' && $this->usableEnvironment(),
                name: $identity['serverName'] !== '' ? $identity['serverName'] : $current->name,
            );
            $this->repository->write($saved);
            return $saved;
        });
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
