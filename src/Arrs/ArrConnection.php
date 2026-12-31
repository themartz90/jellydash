<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final readonly class ArrConnection
{
    public const SERVICE_SONARR = 'sonarr';
    public const SERVICE_RADARR = 'radarr';

    /** @var list<string> */
    public const SERVICE_TYPES = [self::SERVICE_SONARR, self::SERVICE_RADARR];

    public function __construct(
        public string $id,
        public string $serviceType,
        public string $displayName,
        public string $endpoint,
        public string $endpointHash,
        public string $externalUrl,
        public bool $verifyTls,
        public bool $enabled,
        public ?string $credentialEnvelope,
        public int $configRevision,
        public int $createdAtEpoch,
        public int $updatedAtEpoch,
    ) {
    }

    public function assertSecretReusable(ArrConnectionInput $input): void
    {
        if ($input->serviceType !== $this->serviceType || $input->endpoint !== $this->endpoint
            || ($this->verifyTls && !$input->verifyTls && str_starts_with($this->endpoint, 'https://'))) {
            throw new ArrApiException(ArrApiException::REASON_SECRET_REQUIRED);
        }
    }

    public function hasSecret(): bool
    {
        return $this->credentialEnvelope !== null && $this->credentialEnvelope !== '';
    }

    public function browserBaseUrl(): string
    {
        return $this->externalUrl !== '' ? $this->externalUrl : $this->endpoint;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'service_type' => $this->serviceType,
            'display_name' => $this->displayName,
            'endpoint' => $this->endpoint,
            'external_url' => $this->externalUrl,
            'browser_url' => $this->browserBaseUrl(),
            'verify_tls' => $this->verifyTls,
            'enabled' => $this->enabled,
            'has_secret' => $this->hasSecret(),
            'revision' => $this->configRevision,
        ];
    }

    public function isValidServiceType(): bool
    {
        return in_array($this->serviceType, self::SERVICE_TYPES, true);
    }

    public function itemUrl(string $slug): string
    {
        $cleanSlug = trim($slug);
        if ($cleanSlug === '') {
            return $this->browserBaseUrl();
        }
        $segment = $this->serviceType === self::SERVICE_SONARR ? 'series' : 'movie';

        return $this->browserBaseUrl() . '/' . $segment . '/' . rawurlencode($cleanSlug);
    }

    public function queueUrl(): string
    {
        return $this->browserBaseUrl() . '/activity/queue';
    }

    public function calendarUrl(): string
    {
        return $this->browserBaseUrl() . '/calendar';
    }

    public function wantedUrl(): string
    {
        return $this->browserBaseUrl() . '/wanted/missing';
    }
}
