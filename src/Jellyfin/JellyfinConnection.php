<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Config;
use Mk\Framework\Integrations\ConnectionInput;

final readonly class JellyfinConnection implements \JsonSerializable
{
    public const PRIMARY_ID = 'jellyfin-primary';

    /** @param 'database'|'environment'|'unconfigured'|'unavailable' $source */
    public function __construct(
        public string $source,
        public string $endpoint,
        #[\SensitiveParameter] private string $key,
        public bool $verifyTls,
        public int $revision,
        public string $storageScope,
        public ?string $boundServerId = null,
        public ?string $linkUrl = null,
        public bool $canRestoreEnvironment = false,
        public string $id = self::PRIMARY_ID,
        public string $name = '',
        public bool $enabled = true,
    ) {
    }

    public static function fromEnvironment(?string $storageScope = null, int $revision = 0, ?string $boundServerId = null, string $name = ''): self
    {
        $endpoint = rtrim((string) Config::get('JELLYFIN_URL', ''), '/');
        $key = (string) Config::get('JELLYFIN_API_TOKEN', Config::get('JELLYFIN_API_KEY', ''));
        $source = $endpoint !== '' || $key !== '' ? 'environment' : 'unconfigured';
        try {
            $verifyTls = Config::bool('JELLYFIN_VERIFY_SSL', true);
        } catch (\InvalidArgumentException) {
            $verifyTls = true;
            $key = '';
        }
        if (self::managementUrl($endpoint) === null || !self::validApiKey($key)) {
            $key = '';
        }

        return new self(
            $source, $endpoint, $key, $verifyTls, $revision,
            $storageScope ?? ThemePlaybackExclusions::serverKey($endpoint), $boundServerId, Config::get('JELLYFIN_LINK_URL'),
            name: $name,
        );
    }

    public static function validApiKey(#[\SensitiveParameter] string $key): bool
    {
        return $key !== '' && strlen($key) <= 4096 && preg_match('/[^\x21-\x7e]|["\\\\]/', $key) === 0;
    }

    public function apiKey(): string
    {
        return $this->key;
    }

    public function configured(): bool
    {
        return $this->endpoint !== '' && $this->key !== '';
    }

    public function displayName(string $fallback): string
    {
        return $this->name !== '' ? $this->name : $fallback;
    }

    public function browserBaseUrl(): ?string
    {
        if ($this->source === 'unavailable') {
            return null;
        }
        $linkUrl = trim($this->linkUrl ?? '');
        return JellyfinLinks::validatedBaseUrl($linkUrl !== '' ? $linkUrl : $this->endpoint);
    }

    /** @return array{id:string,source:string,credential_source:string,endpoint:string,link_url:?string,verify_tls:bool,has_api_key:bool,configured:bool,revision:int,can_restore_environment:bool,name?:string,enabled?:bool} */
    public function managementData(): array
    {
        $data = [
            'id' => $this->id,
            'source' => $this->source,
            'credential_source' => $this->key === '' ? 'none' : ($this->source === 'database' ? 'stored' : 'environment'),
            'endpoint' => self::managementUrl($this->endpoint) ?? '',
            'link_url' => $this->linkUrl !== null ? self::managementUrl($this->linkUrl) : null,
            'verify_tls' => $this->verifyTls,
            'has_api_key' => $this->key !== '',
            'configured' => $this->configured(),
            'revision' => $this->revision,
            'can_restore_environment' => $this->canRestoreEnvironment,
        ];
        if ($this->id !== self::PRIMARY_ID) {
            return $data + ['name' => $this->name, 'enabled' => $this->enabled];
        }
        return $this->name === '' ? $data : $data + ['name' => $this->name];
    }

    /** @return array<string,mixed> */
    public function jsonSerialize(): array
    {
        return $this->managementData();
    }

    private static function managementUrl(string $url): ?string
    {
        try {
            return ConnectionInput::normalizeUrl($url);
        } catch (\InvalidArgumentException|\ValueError) {
            return null;
        }
    }
}
