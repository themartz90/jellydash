<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Config;

final class ServerActivityClient
{
    private string $url;
    private string $token;
    private bool $verifySsl;
    private readonly ?JellyfinConnection $connection;
    private bool $identityVerified = false;
    /** @var (\Closure(string): array<mixed>)|null */
    private ?\Closure $requester;

    /** @param (callable(string): array<mixed>)|null $requester */
    public function __construct(?string $url = null, #[\SensitiveParameter] ?string $token = null, ?bool $verifySsl = null, ?callable $requester = null, ?JellyfinConnection $connection = null)
    {
        $this->connection = $connection ?? ($url === null && $token === null && $verifySsl === null && $requester === null
            ? JellyfinRuntime::connection() : null);
        $this->url = rtrim($url ?? $this->connection->endpoint ?? Config::get('JELLYFIN_URL', '') ?? '', '/');
        $this->token = $token ?? $this->connection?->apiKey() ?? Config::get('JELLYFIN_API_TOKEN', Config::get('JELLYFIN_API_KEY', '')) ?? '';
        $this->verifySsl = $verifySsl ?? $this->connection->verifyTls ?? Config::bool('JELLYFIN_VERIFY_SSL', true);
        $this->requester = $requester !== null ? $requester(...) : null;
    }

    public function configured(): bool
    {
        return JellyfinLinks::validatedBaseUrl($this->url) !== null && $this->token !== '';
    }

    public function sourceKey(): string
    {
        $parts = [$this->url, $this->token, $this->verifySsl];
        if ($this->connection?->boundServerId !== null) {
            $parts[] = $this->connection->id;
            $parts[] = $this->connection->boundServerId;
        }
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    public function dashboardUrl(): ?string
    {
        $baseUrl = $this->connection === null ? JellyfinLinks::baseUrl($this->url) : $this->connection->browserBaseUrl();

        return $baseUrl !== null ? $baseUrl . '/web/' : null;
    }

    /** @return array<mixed> */
    public function get(string $path, float $budget = 5.0): array
    {
        $expected = $this->connection->boundServerId ?? null;
        if ($expected !== null && !$this->identityVerified) {
            $identityPath = $path === '/System/Info' ? $path : '/System/Info/Public';
            $started = hrtime(true);
            $info = $this->request($identityPath, $budget);
            if (!is_string($info['Id'] ?? null) || ThemePlaybackExclusions::canonicalItemId($info['Id']) !== $expected) {
                throw new ServerActivityException();
            }
            $this->identityVerified = true;
            if ($identityPath === $path) {
                return $info;
            }
            $budget -= (hrtime(true) - $started) / 1e9;
        }
        return $this->request($path, $budget);
    }

    /** @return array<mixed> */
    private function request(string $path, float $budget): array
    {
        if (!$this->configured()) {
            throw new ServerActivityException('unconfigured');
        }
        if ($this->requester !== null) {
            return ($this->requester)($path);
        }
        if ($budget <= 0 || !function_exists('curl_init')) {
            throw new ServerActivityException();
        }
        $handle = curl_init($this->url . $path);
        if ($handle === false) {
            throw new ServerActivityException();
        }
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: MediaBrowser Token="' . $this->token . '"'],
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, max(1, (int) ($budget * 1000))),
            CURLOPT_TIMEOUT_MS => max(1, (int) ($budget * 1000)),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2097152) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (in_array($status, [401, 403], true)) {
            throw new ServerActivityException('forbidden');
        }
        if ($ok === false || $status < 200 || $status >= 300) {
            throw new ServerActivityException();
        }
        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ServerActivityException();
        }
        if (!is_array($data)) {
            throw new ServerActivityException();
        }
        return $data;
    }
}
