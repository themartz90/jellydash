<?php

declare(strict_types=1);

use Mk\Framework\Arrs\ArrApiException;
use Mk\Framework\Arrs\ArrConnection;
use Mk\Framework\Arrs\ArrConnectionInput;
use Mk\Framework\Arrs\ArrConnectionRepository;
use Mk\Framework\Arrs\ArrConnectionService;
use Mk\Framework\Database;
use Mk\Framework\DatabaseSchemaInitializer;
use PHPUnit\Framework\TestCase;

final class ArrConnectionRepositoryTest extends TestCase
{
    private Database $database;
    private ArrConnectionRepository $repository;

    protected function setUp(): void
    {
        $this->database = Database::sqlite(':memory:');
        DatabaseSchemaInitializer::initialize($this->database);
        $this->repository = new ArrConnectionRepository($this->database);
    }

    public function testCreateUpdateToggleDeleteAndDecodeApiKey(): void
    {
        $created = $this->repository->create(ArrConnectionInput::validate(
            'sonarr',
            'Sonarr Main',
            'http://sonarr:8989/api/v3/',
            'https://sonarr.example.com/',
            true,
            true,
            'secret-sonarr-key',
        ));

        self::assertSame('sonarr', $created->serviceType);
        self::assertSame('http://sonarr:8989', $created->endpoint);
        self::assertSame('https://sonarr.example.com', $created->externalUrl);
        self::assertSame('https://sonarr.example.com', $created->browserBaseUrl());
        self::assertSame(1, $created->configRevision);
        self::assertTrue($created->hasSecret());
        self::assertSame('secret-sonarr-key', $this->repository->decodeApiKey($created));
        self::assertArrayNotHasKey('api_key', $created->present());
        self::assertArrayNotHasKey('credential_envelope', $created->present());

        // Blank API key on update preserves existing credential.
        $updated = $this->repository->update(
            $created->id,
            1,
            ArrConnectionInput::validate('sonarr', 'Sonarr TV', 'http://sonarr:8989', '', false, true, '', requireSecret: false),
        );
        self::assertSame('Sonarr TV', $updated->displayName);
        self::assertSame(2, $updated->configRevision);
        self::assertSame('http://sonarr:8989', $updated->browserBaseUrl());
        self::assertFalse($updated->verifyTls);
        self::assertSame('secret-sonarr-key', $this->repository->decodeApiKey($updated));

        $disabled = $this->repository->setEnabled($updated->id, 2, false);
        self::assertFalse($disabled->enabled);
        self::assertFalse($this->repository->hasEnabled());

        $this->repository->delete($disabled->id, 3);
        self::assertNull($this->repository->find($disabled->id));
    }

    public function testStoredKeyStaysWithVerifiedEndpoint(): void
    {
        $url = 'https://sonarr:8989/tv';
        $original = $this->repository->create(ArrConnectionInput::validate('sonarr', 'TV', $url, '', true, true, 'old'));
        $service = new ArrConnectionService($this->repository, clientFactory: static fn () => self::fail('Unexpected request'));
        foreach ([[$url . '2', true], [$url, false]] as [$endpoint, $verify]) {
            $input = ArrConnectionInput::validate('sonarr', 'TV', $endpoint, '', $verify, true, '', false);
            foreach ([
                fn () => $service->test('sonarr', $endpoint, '', $verify, $original->id, 1),
                fn () => $this->repository->update($original->id, 1, $input),
            ] as $action) {
                try {
                    $action();
                    self::fail('A new key is required.');
                } catch (ArrApiException $e) {
                    self::assertSame(ArrApiException::REASON_SECRET_REQUIRED, $e->reason);
                }
            }
        }
        $input = ArrConnectionInput::validate('sonarr', 'TV', $url . '2', '', true, true, 'new');
        self::assertSame('new', $this->repository->decodeApiKey($this->repository->update($original->id, 1, $input)));
    }

    public function testRejectsDuplicatesAndStaleRevisions(): void
    {
        $first = $this->repository->create(ArrConnectionInput::validate(
            'radarr',
            'Radarr',
            'http://radarr:7878',
            '',
            true,
            true,
            'key-1',
        ));

        // Same endpoint + same type fails.
        try {
            $this->repository->create(ArrConnectionInput::validate(
                'radarr',
                'Radarr Dup',
                'http://radarr:7878/',
                '',
                true,
                true,
                'key-2',
            ));
            self::fail('Expected duplicate exception.');
        } catch (ArrApiException $e) {
            self::assertSame(ArrApiException::REASON_DUPLICATE, $e->reason);
        }

        // Stale revision fails.
        try {
            $this->repository->setEnabled($first->id, 99, false);
            self::fail('Expected conflict exception.');
        } catch (ArrApiException $e) {
            self::assertSame(ArrApiException::REASON_CONFLICT, $e->reason);
        }
    }

    public function testRejectsEmbeddedCredentialsAndInvalidSchemes(): void
    {
        foreach (['ftp://sonarr:8989', 'http://user:pass@sonarr:8989', 'http://sonarr:8989?apikey=abc'] as $bad) {
            try {
                ArrConnectionInput::normalizeUrl($bad);
                self::fail('Expected invalid_url for ' . $bad);
            } catch (ArrApiException $e) {
                self::assertSame(ArrApiException::REASON_INVALID_URL, $e->reason);
            }
        }
    }

    public function testEnabledTypesOrdersSonarrBeforeRadarr(): void
    {
        $this->repository->create(ArrConnectionInput::validate('radarr', 'Radarr', 'http://radarr:7878', '', true, true, 'r-key'));
        $this->repository->create(ArrConnectionInput::validate('sonarr', 'Sonarr', 'http://sonarr:8989', '', true, true, 's-key'));

        self::assertSame([ArrConnection::SERVICE_SONARR, ArrConnection::SERVICE_RADARR], $this->repository->enabledTypes());
    }
}
