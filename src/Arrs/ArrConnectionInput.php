<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final readonly class ArrConnectionInput
{
    public function __construct(
        public string $serviceType,
        public string $displayName,
        public string $endpoint,
        public string $externalUrl,
        public bool $verifyTls,
        public bool $enabled,
        public string $apiKey,
    ) {
    }

    public static function validate(
        string $serviceType,
        string $displayName,
        string $endpoint,
        string $externalUrl,
        bool $verifyTls,
        bool $enabled,
        #[\SensitiveParameter] string $apiKey,
        bool $requireSecret = true,
    ): self {
        $service = strtolower(trim($serviceType));
        if (!in_array($service, ArrConnection::SERVICE_TYPES, true)) {
            throw new ArrApiException(ArrApiException::REASON_INVALID_SERVICE);
        }

        $name = trim(preg_replace('/\s+/u', ' ', $displayName) ?? '');
        if ($name === '' || mb_strlen($name) > 64 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new ArrApiException(ArrApiException::REASON_INVALID_NAME);
        }

        $normalizedEndpoint = self::normalizeUrl($endpoint, ArrApiException::REASON_INVALID_URL);
        $normalizedExternal = trim($externalUrl) === ''
            ? ''
            : self::normalizeUrl($externalUrl, ArrApiException::REASON_INVALID_EXTERNAL_URL);

        $key = trim($apiKey);
        if ($requireSecret && $key === '') {
            throw new ArrApiException(ArrApiException::REASON_SECRET_REQUIRED);
        }
        if ($key !== '' && (strlen($key) > 512 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1)) {
            throw new ArrApiException(ArrApiException::REASON_UNAUTHORIZED);
        }

        return new self(
            $service,
            $name,
            $normalizedEndpoint,
            $normalizedExternal,
            $verifyTls,
            $enabled,
            $key,
        );
    }

    public static function normalizeUrl(string $raw, string $errorReason = ArrApiException::REASON_INVALID_URL): string
    {
        $url = trim($raw);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new ArrApiException($errorReason);
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ArrApiException($errorReason);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new ArrApiException($errorReason);
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ArrApiException($errorReason);
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
        if ($path !== '' && !str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        // Strip accidental trailing /api/v3 or /api so users can paste either form cleanly.
        if (str_ends_with(strtolower($path), '/api/v3')) {
            $path = substr($path, 0, -7);
        } elseif (str_ends_with(strtolower($path), '/api')) {
            $path = substr($path, 0, -4);
        }

        $normalizedHost = str_contains($host, ':') && !str_starts_with($host, '[')
            ? '[' . strtolower($host) . ']'
            : strtolower($host);

        return $scheme . '://' . $normalizedHost . $port . $path;
    }

    public static function endpointHash(string $endpoint): string
    {
        return hash('sha256', strtolower(rtrim(trim($endpoint), '/')));
    }
}
