<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\JellyfinReadWeb;

/** Binds an import confirmation to its connection, input and browser session. */
final class HistoryImportWeb
{
    private const SESSION_KEY = 'history_import_secret';
    private const VALID_SECONDS = 1800;

    private function __construct(
        public readonly ?JellyfinReadContext $source,
        private readonly string $kind,
        #[\SensitiveParameter] private readonly string $sessionSecret,
    ) {
    }

    /** @param array<string,mixed> $post */
    public static function forPost(array $post, string $kind): self
    {
        try {
            $source = JellyfinReadWeb::resolve($post, enabledOnly: true)->source;
        } catch (JellyfinConnectionException) {
            throw self::invalidDestination();
        }
        if ($source === null) {
            return new self(null, $kind, '');
        }
        if (!isset($post['server']) || !$source->connection->configured()) {
            throw self::invalidDestination();
        }
        if (!is_string($_SESSION[self::SESSION_KEY] ?? null)) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return new self($source, $kind, $_SESSION[self::SESSION_KEY]);
    }

    /** @return array{server?:string,previewToken?:string} */
    public function previewFields(?string $file): array
    {
        if ($this->source === null) {
            return [];
        }
        $expires = time() + self::VALID_SECONDS;
        return [
            'server' => $this->source->connection->id,
            'previewToken' => $expires . '.' . $this->digest($file, $expires),
        ];
    }

    public function verify(mixed $previewToken, ?string $file): void
    {
        if ($this->source === null) {
            return;
        }
        if (!is_string($previewToken) || preg_match('/^([1-9][0-9]{0,10})\.([a-f0-9]{64})$/D', $previewToken, $parts) !== 1) {
            throw self::previewChanged();
        }
        $expires = (int) $parts[1];
        if ($expires < time() || $expires > time() + self::VALID_SECONDS || !hash_equals($this->digest($file, $expires), $parts[2])) {
            throw self::previewChanged();
        }
    }

    private function digest(?string $file, int $expires): string
    {
        $fileDigest = $file === null ? '' : hash_file('sha256', $file);
        if ($fileDigest === false) {
            throw self::previewChanged();
        }
        return hash_hmac('sha256', json_encode([
            $this->source->connection->id ?? '',
            $this->source->connection->revision ?? 0,
            $this->kind,
            $fileDigest,
            $expires,
        ], JSON_THROW_ON_ERROR), $this->sessionSecret);
    }

    private static function invalidDestination(): ImportValidationException
    {
        return new ImportValidationException('Select the Jellyfin server to import into.', messageKey: 'history.import_choose_destination');
    }

    private static function previewChanged(): ImportValidationException
    {
        return new ImportValidationException('Preview the import again for this server and file.', messageKey: 'settings.jellyfin_api_stale_connection');
    }
}
