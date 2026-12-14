<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyseerr;

use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\Http\RemoteRequestException;
use Mk\Framework\Integrations\ConnectionInput;
use Mk\Framework\Integrations\ServiceConfigException;
use Mk\Framework\Integrations\ServiceConfigRepository;

/**
 * Resolves Seerr / Jellyseerr configuration with database-first precedence
 * and full .env fallback (JELLYSEER_URL, JELLYSEER_API_TOKEN, JELLYSEER_VERIFY_SSL).
 *
 * @phpstan-type SeerrRuntimeConfig array{
 *   source: 'database'|'environment'|'unconfigured',
 *   configured: bool,
 *   enabled: bool,
 *   url: string,
 *   api_key: string,
 *   verify_ssl: bool,
 *   has_secret: bool,
 *   revision: int,
 *   can_restore_environment: bool,
 *   env_configured: bool,
 *   incomplete: bool,
 * }
 */
final class SeerrConfigService
{
    public const SERVICE_KEY = 'seerr';

    private readonly ServiceConfigRepository $repository;
    /** @var (\Closure(string, string, bool): ?string)|null */
    private readonly ?\Closure $probe;

    /**
     * @param (\Closure(string, string, bool): ?string)|null $probe
     */
    public function __construct(
        ?Database $database = null,
        ?ServiceConfigRepository $repository = null,
        ?\Closure $probe = null,
    ) {
        $this->repository = $repository ?? new ServiceConfigRepository($database);
        $this->probe = $probe;
    }

    /**
     * Safe runtime lookup used by JellyseerrClient and StatusService.
     * Falls back cleanly to .env when the database is unavailable (for example
     * in isolated unit tests).
     *
     * @return SeerrRuntimeConfig
     */
    public static function runtimeConfig(?Database $database = null): array
    {
        try {
            $repo = new ServiceConfigRepository($database ?? Container::db());
            return (new self(repository: $repo))->resolve();
        } catch (\Throwable) {
            return self::environmentConfig();
        }
    }

    /** @return SeerrRuntimeConfig */
    public function resolve(): array
    {
        $env = self::environmentConfig();
        $row = $this->repository->find(self::SERVICE_KEY);
        if ($row === null) {
            return $env;
        }

        $url = rtrim(trim((string) ($row['settings']['url'] ?? '')), '/');
        $verifySsl = (bool) ($row['settings']['verify_ssl'] ?? true);
        $apiKey = $this->repository->decodeSecret($row);
        $enabled = $row['enabled'];
        $configured = $enabled && $url !== '' && $apiKey !== '';

        return [
            'source' => 'database',
            'configured' => $configured,
            'enabled' => $enabled,
            'url' => $url,
            'api_key' => $apiKey,
            'verify_ssl' => $verifySsl,
            'has_secret' => $apiKey !== '',
            'revision' => $row['config_revision'],
            'can_restore_environment' => $env['env_configured'],
            'env_configured' => $env['env_configured'],
            'incomplete' => $enabled && ($url !== '' || $apiKey !== '') && !$configured,
        ];
    }

    /**
     * Browser-safe summary. Never includes the API key.
     *
     * @return array{
     *   service: string,
     *   source: 'database'|'environment'|'unconfigured',
     *   status: 'active'|'disabled'|'unconfigured',
     *   configured: bool,
     *   enabled: bool,
     *   url: string,
     *   verify_ssl: bool,
     *   has_secret: bool,
     *   revision: int,
     *   can_restore_environment: bool,
     *   can_remove: bool,
     * }
     */
    public function present(): array
    {
        $config = $this->resolve();
        $status = $config['configured']
            ? 'active'
            : ($config['source'] === 'database' && !$config['enabled'] ? 'disabled' : 'unconfigured');

        return [
            'service' => self::SERVICE_KEY,
            'source' => $config['source'],
            'status' => $status,
            'configured' => $config['configured'],
            'enabled' => $config['enabled'],
            'url' => $config['url'],
            'verify_ssl' => $config['verify_ssl'],
            'has_secret' => $config['has_secret'],
            'revision' => $config['revision'],
            'can_restore_environment' => $config['can_restore_environment'],
            'can_remove' => $config['source'] === 'database' && !$config['can_restore_environment'],
        ];
    }

    /** @return array{version: ?string} */
    public function test(
        string $url,
        #[\SensitiveParameter] string $apiKey,
        bool $verifySsl,
        int $revision,
    ): array {
        $current = $this->resolve();
        if ($current['revision'] !== $revision) {
            throw new ServiceConfigException('conflict');
        }

        $normalizedUrl = self::validateUrl($url);
        $resolvedKey = trim($apiKey);
        if ($resolvedKey === '') {
            // Never send an existing secret to a different URL than the one it belongs to.
            if ($current['has_secret'] && self::urlsMatch($normalizedUrl, $current['url'])) {
                $resolvedKey = $current['api_key'];
            } else {
                throw new ServiceConfigException('secret_required');
            }
        } elseif (!self::validApiKey($resolvedKey)) {
            throw new ServiceConfigException('invalid_secret');
        }

        try {
            $version = $this->probe !== null
                ? ($this->probe)($normalizedUrl, $resolvedKey, $verifySsl)
                : (new JellyseerrClient($normalizedUrl, $resolvedKey, $verifySsl, 5_000))->libraryRemovalVersion();
        } catch (RemoteRequestException $error) {
            if (in_array($error->getCode(), [401, 403], true)) {
                throw new ServiceConfigException('authentication_failed', previous: $error);
            }
            throw new ServiceConfigException('unreachable', previous: $error);
        } catch (\RuntimeException $error) {
            throw new ServiceConfigException('unreachable', previous: $error);
        }

        return ['version' => $version !== null && trim($version) !== '' ? trim($version) : null];
    }

    /**
     * @param (callable(): void)|null $beforeWrite
     * @return array<string, mixed>
     */
    public function save(
        bool $enabled,
        string $url,
        #[\SensitiveParameter] string $apiKey,
        bool $verifySsl,
        int $revision,
        ?callable $beforeWrite = null,
    ): array {
        $current = $this->resolve();
        if ($current['revision'] !== $revision) {
            throw new ServiceConfigException('conflict');
        }

        $trimmedUrl = trim($url);
        $normalizedUrl = $trimmedUrl !== '' ? self::validateUrl($trimmedUrl) : '';
        $trimmedKey = trim($apiKey);
        if ($trimmedKey !== '' && !self::validApiKey($trimmedKey)) {
            throw new ServiceConfigException('invalid_secret');
        }

        $hasDbSecret = $current['source'] === 'database' && $current['has_secret'];
        if ($enabled) {
            if ($normalizedUrl === '') {
                throw new ServiceConfigException('invalid_url');
            }
            // Never silently import an .env secret into the database.
            if ($trimmedKey === '' && !$hasDbSecret) {
                throw new ServiceConfigException('secret_required');
            }
        }

        $this->repository->save(
            self::SERVICE_KEY,
            $enabled,
            ['url' => $normalizedUrl, 'verify_ssl' => $verifySsl],
            $trimmedKey !== '' ? $trimmedKey : null,
            false,
            $revision,
            $beforeWrite,
        );

        return $this->present();
    }

    /**
     * Removes the database override row. If .env has Seerr configured, falls back to .env.
     *
     * @param (callable(): void)|null $beforeWrite
     * @return array<string, mixed>
     */
    public function remove(int $revision, ?callable $beforeWrite = null): array
    {
        $this->repository->delete(self::SERVICE_KEY, $revision, $beforeWrite);

        return $this->present();
    }

    /** @return SeerrRuntimeConfig */
    public static function environmentConfig(): array
    {
        $rawUrl = trim((string) Config::get('JELLYSEER_URL', ''));
        $url = rtrim($rawUrl, '/');
        $apiKey = trim((string) Config::get('JELLYSEER_API_TOKEN', ''));
        try {
            $verifySsl = Config::bool('JELLYSEER_VERIFY_SSL', true);
        } catch (\InvalidArgumentException) {
            $verifySsl = true;
        }
        $hasAny = $url !== '' || $apiKey !== '';
        $configured = $url !== '' && $apiKey !== '';

        return [
            'source' => $hasAny ? 'environment' : 'unconfigured',
            'configured' => $configured,
            'enabled' => true,
            'url' => $url,
            'api_key' => $apiKey,
            'verify_ssl' => $verifySsl,
            'has_secret' => $apiKey !== '',
            'revision' => 0,
            'can_restore_environment' => false,
            'env_configured' => $configured,
            'incomplete' => $hasAny && !$configured,
        ];
    }

    private static function validateUrl(string $url): string
    {
        try {
            return rtrim(ConnectionInput::normalizeUrl($url), '/');
        } catch (\InvalidArgumentException|\ValueError $error) {
            throw new ServiceConfigException('invalid_url', previous: $error);
        }
    }

    private static function validApiKey(#[\SensitiveParameter] string $key): bool
    {
        return $key !== '' && strlen($key) <= 4096 && preg_match('/[^\x21-\x7e]/', $key) === 0;
    }

    private static function urlsMatch(string $candidate, string $existing): bool
    {
        if ($existing === '') {
            return false;
        }
        try {
            return rtrim(ConnectionInput::normalizeUrl($existing), '/') === $candidate;
        } catch (\InvalidArgumentException|\ValueError) {
            return rtrim($existing, '/') === $candidate;
        }
    }
}
