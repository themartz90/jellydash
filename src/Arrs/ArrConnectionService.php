<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final class ArrConnectionService
{
    /** @var callable(ArrConnection, string): BaseArrClient */
    private $clientFactory;

    /** @param (callable(ArrConnection, string): BaseArrClient)|null $clientFactory */
    public function __construct(
        private readonly ArrConnectionRepository $repository = new ArrConnectionRepository(),
        private readonly ArrCache $cache = new ArrCache(),
        ?callable $clientFactory = null,
    ) {
        $this->clientFactory = $clientFactory ?? static fn (ArrConnection $connection, string $apiKey): BaseArrClient =>
            self::makeClient($connection->serviceType, $connection->endpoint, $apiKey, $connection->verifyTls);
    }

    public static function makeClient(
        string $serviceType,
        string $endpoint,
        #[\SensitiveParameter] string $apiKey,
        bool $verifyTls,
        ArrTransport $transport = new ArrHttpClient(),
    ): BaseArrClient {
        return match ($serviceType) {
            ArrConnection::SERVICE_SONARR => new SonarrClient($endpoint, $apiKey, $verifyTls, $transport),
            ArrConnection::SERVICE_RADARR => new RadarrClient($endpoint, $apiKey, $verifyTls, $transport),
            default => throw new ArrApiException(ArrApiException::REASON_INVALID_SERVICE),
        };
    }

    public function clientFor(ArrConnection $connection): BaseArrClient
    {
        $apiKey = $this->repository->decodeApiKey($connection);

        return ($this->clientFactory)($connection, $apiKey);
    }

    /** @return array{connections: list<array<string, mixed>>, max_connections: int, enabled_count: int} */
    public function presentAll(): array
    {
        $all = $this->repository->all();
        $enabledCount = 0;
        $presented = [];
        foreach ($all as $connection) {
            if ($connection->enabled && $connection->hasSecret()) {
                $enabledCount++;
            }
            $presented[] = $connection->present();
        }

        return [
            'connections' => $presented,
            'max_connections' => ArrConnectionRepository::MAX_CONNECTIONS,
            'enabled_count' => $enabledCount,
        ];
    }

    /** @return array{appName: string, version: string} */
    public function test(
        string $serviceType,
        string $endpoint,
        #[\SensitiveParameter] string $apiKey,
        bool $verifyTls,
        ?string $existingId = null,
        ?int $expectedRevision = null,
    ): array {
        $input = ArrConnectionInput::validate(
            $serviceType,
            'Test',
            $endpoint,
            '',
            $verifyTls,
            true,
            $apiKey,
            requireSecret: $existingId === null || $existingId === '',
        );
        $resolvedKey = $input->apiKey;
        if ($resolvedKey === '' && $existingId !== null) {
            $existing = $this->repository->find($existingId);
            if ($existing === null) {
                throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
            }
            if ($expectedRevision !== null && $existing->configRevision !== $expectedRevision) {
                throw new ArrApiException(ArrApiException::REASON_CONFLICT);
            }
            $existing->assertSecretReusable($input);
            $resolvedKey = $this->repository->decodeApiKey($existing);
        }

        $tempConnection = new ArrConnection(
            'arr-0000000000000000',
            $input->serviceType,
            $input->displayName,
            $input->endpoint,
            ArrConnectionInput::endpointHash($input->endpoint),
            '',
            $input->verifyTls,
            true,
            null,
            1,
            0,
            0,
        );

        return ($this->clientFactory)($tempConnection, $resolvedKey)->testConnection();
    }

    public function testSaved(string $id, int $expectedRevision): array
    {
        $existing = $this->repository->find($id);
        if ($existing === null) {
            throw new ArrApiException(ArrApiException::REASON_NOT_FOUND);
        }
        if ($existing->configRevision !== $expectedRevision) {
            throw new ArrApiException(ArrApiException::REASON_CONFLICT);
        }

        return $this->clientFor($existing)->testConnection();
    }

    public function create(
        string $serviceType,
        string $displayName,
        string $endpoint,
        string $externalUrl,
        bool $verifyTls,
        bool $enabled,
        #[\SensitiveParameter] string $apiKey,
        ?callable $beforeWrite = null,
    ): ArrConnection {
        $input = ArrConnectionInput::validate($serviceType, $displayName, $endpoint, $externalUrl, $verifyTls, $enabled, $apiKey, requireSecret: true);
        if ($beforeWrite !== null) {
            $beforeWrite();
        }
        $created = $this->repository->create($input);
        $this->cache->invalidateConnection($created->id);

        return $created;
    }

    public function update(
        string $id,
        int $expectedRevision,
        string $serviceType,
        string $displayName,
        string $endpoint,
        string $externalUrl,
        bool $verifyTls,
        bool $enabled,
        #[\SensitiveParameter] string $apiKey,
        ?callable $beforeWrite = null,
    ): ArrConnection {
        $input = ArrConnectionInput::validate($serviceType, $displayName, $endpoint, $externalUrl, $verifyTls, $enabled, $apiKey, requireSecret: false);
        if ($beforeWrite !== null) {
            $beforeWrite();
        }
        $updated = $this->repository->update($id, $expectedRevision, $input);
        $this->cache->invalidateConnection($updated->id);

        return $updated;
    }

    public function toggle(string $id, int $expectedRevision, bool $enabled, ?callable $beforeWrite = null): ArrConnection
    {
        if ($beforeWrite !== null) {
            $beforeWrite();
        }
        $updated = $this->repository->setEnabled($id, $expectedRevision, $enabled);
        $this->cache->invalidateConnection($updated->id);

        return $updated;
    }

    public function delete(string $id, int $expectedRevision, ?callable $beforeWrite = null): void
    {
        if ($beforeWrite !== null) {
            $beforeWrite();
        }
        $this->repository->delete($id, $expectedRevision);
        $this->cache->invalidateConnection($id);
    }
}
