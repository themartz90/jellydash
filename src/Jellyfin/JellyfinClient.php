<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Config;
use Mk\Framework\Database;

final class JellyfinClient implements LibraryOverviewClient
{
    private string $baseUrl;
    private string $token;
    private bool $verifySsl;
    private readonly ?JellyfinConnection $connection;
    private bool $verifiedForRead = false;
    private readonly string $cacheContext;
    private static ?string $metadataCacheContext = null;

    /** @var (\Closure(string, string, ?array, int): mixed)|null */
    private ?\Closure $requester;
    private ?\CurlHandle $curlHandle = null;

    /** @var array<string, array<int, string>>|null lowercased library name => physical locations */
    private static ?array $libraryLocations = null;

    /** @var array<int, string>|null Original-case library names, for display. */
    private static ?array $libraryNames = null;

    /** @var array<string, string> per-process cache of itemId => file path */
    private static array $itemPathCache = [];

    /** @param (\Closure(string, string, ?array, int): mixed)|null $requester */
    public function __construct(
        ?string $baseUrl = null,
        #[\SensitiveParameter] ?string $token = null,
        ?bool $verifySsl = null,
        ?\Closure $requester = null,
        ?JellyfinConnection $connection = null,
    ) {
        $this->connection = $connection ?? (
            $baseUrl === null && $token === null && $verifySsl === null && $requester === null
                ? JellyfinRuntime::connection() : null
        );
        $this->baseUrl = rtrim((string) ($baseUrl ?? $this->connection->endpoint ?? Config::get('JELLYFIN_URL', '')), '/');
        $this->token = (string) ($token ?? $this->connection?->apiKey() ?? Config::get('JELLYFIN_API_TOKEN', Config::get('JELLYFIN_API_KEY', '')));
        $this->verifySsl = $verifySsl ?? $this->connection->verifyTls ?? Config::bool('JELLYFIN_VERIFY_SSL', true);
        $this->requester = $requester;
        $this->cacheContext = $requester !== null ? bin2hex(random_bytes(16)) : hash('sha256', serialize([
            $this->baseUrl, $this->token, $this->verifySsl, $this->connection?->id, $this->connection?->revision,
        ]));
    }

    public static function forDatabase(Database $database): self
    {
        return new self(connection: JellyfinRuntime::connection($database));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function sessions(): array
    {
        $payload = $this->getJson('/Sessions');

        if (!is_array($payload) || !array_is_list($payload)) {
            throw new \RuntimeException('Jellyfin /Sessions returned an invalid payload.');
        }
        foreach ($payload as $session) {
            if (!is_array($session) || array_is_list($session)
                || !isset($session['Id']) && !isset($session['UserName']) && !isset($session['DeviceId'])
                    && !isset($session['Client']) && !isset($session['ServerId']) && !isset($session['NowPlayingItem'])) {
                throw new \RuntimeException('Jellyfin /Sessions returned an invalid session.');
            }
        }

        $sessions = $payload;
        $expectedServer = $this->connection?->boundServerId;
        if ($expectedServer !== null) {
            $identityObserved = false;
            foreach ($sessions as $session) {
                $item = $session['NowPlayingItem'] ?? null;
                $serverIds = [$session['ServerId'] ?? null, is_array($item) ? ($item['ServerId'] ?? null) : null];
                foreach ($serverIds as $server) {
                    if (is_string($server) && $server !== '') {
                        if (ThemePlaybackExclusions::canonicalItemId($server) !== $expectedServer) {
                            throw new JellyfinConnectionException('different_server');
                        }
                        $identityObserved = true;
                    }
                }
            }
            if (!$identityObserved) {
                $this->verifyBoundIdentity();
            }
        }

        return $sessions;
    }

    public function verifyBoundIdentity(): void
    {
        $expectedServer = $this->connection?->boundServerId;
        if ($expectedServer === null) {
            return;
        }
        $info = $this->getJson('/System/Info', 4, 65536);
        $server = is_array($info) ? ($info['Id'] ?? null) : null;
        if (!is_string($server) || $server === '') {
            throw new JellyfinConnectionException('invalid_server_identity');
        }
        if (ThemePlaybackExclusions::canonicalItemId($server) !== $expectedServer) {
            throw new JellyfinConnectionException('different_server');
        }
    }

    public function verifiedRead(): self
    {
        if (!$this->verifiedForRead) {
            $this->verifyBoundIdentity();
            $this->verifiedForRead = true;
        }
        return $this;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function mediaFolders(): array
    {
        $payload = $this->getJson('/Library/MediaFolders');
        $items = is_array($payload) && is_array($payload['Items'] ?? null) ? $payload['Items'] : [];

        return array_values(array_filter($items, 'is_array'));
    }

    /**
     * @param array<string, string|int|bool> $query
     * @return array<int, array<string, mixed>>
     */
    public function items(array $query): array
    {
        $items = [];
        $start = 0;
        $limit = 500;

        do {
            $payload = $this->getJson('/Items?' . http_build_query(
                array_merge($query, ['StartIndex' => $start, 'Limit' => $limit]),
                '',
                '&',
                PHP_QUERY_RFC3986
            ));

            $pageItems = is_array($payload) && is_array($payload['Items'] ?? null) ? array_values(array_filter($payload['Items'], 'is_array')) : [];
            $total = is_array($payload) ? (int) ($payload['TotalRecordCount'] ?? count($pageItems)) : count($pageItems);
            array_push($items, ...$pageItems);
            $start += $limit;
        } while ($start < $total && $pageItems !== []);

        return $items;
    }

    /**
     * @param array<string, string|int|bool> $query
     */
    public function itemCount(array $query): int
    {
        $payload = $this->getJson('/Items?' . http_build_query(
            array_merge($query, ['StartIndex' => 0, 'Limit' => 0]),
            '',
            '&',
            PHP_QUERY_RFC3986
        ));

        return is_array($payload) ? (int) ($payload['TotalRecordCount'] ?? 0) : 0;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function configured(): bool
    {
        return $this->baseUrl !== '' && $this->token !== '';
    }

    public function storageScope(): string
    {
        return $this->connection->storageScope ?? ThemePlaybackExclusions::serverKey($this->baseUrl);
    }

    public function linkUrl(): ?string
    {
        return $this->connection === null ? JellyfinLinks::baseUrl($this->baseUrl) : $this->connection->browserBaseUrl();
    }

    public function boundServerId(): ?string
    {
        return $this->connection?->boundServerId;
    }

    /**
     * Jellyfin users (id + name). Needs an admin API token.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function users(): array
    {
        $payload = $this->getJson('/Users');
        if (!is_array($payload)) {
            return [];
        }

        $users = [];
        foreach ($payload as $user) {
            if (!is_array($user)) {
                continue;
            }
            $id = (string) ($user['Id'] ?? '');
            $name = trim((string) ($user['Name'] ?? ''));
            if ($id !== '' && $name !== '') {
                $users[] = ['id' => $id, 'name' => $name];
            }
        }

        return $users;
    }

    /**
     * Map of lowercased library name => its physical folder locations, from
     * Jellyfin's VirtualFolders. Used to map an item's path back to a library.
     * Cached per process. Requires an admin API token.
     *
     * @return array<string, array<int, string>>
     */
    public function libraryLocations(): array
    {
        $this->useMetadataCache();
        if (self::$libraryLocations !== null) {
            return self::$libraryLocations;
        }

        $payload = $this->getJson('/Library/VirtualFolders');
        $locationsByName = [];
        $libraryNames = [];

        if (is_array($payload)) {
            foreach ($payload as $folder) {
                if (!is_array($folder)) {
                    continue;
                }
                $displayName = trim((string) ($folder['Name'] ?? ''));
                $name = mb_strtolower($displayName);
                $locations = is_array($folder['Locations'] ?? null)
                    ? array_values(array_filter(array_map('strval', $folder['Locations'])))
                    : [];
                if ($name !== '' && $locations !== []) {
                    $locationsByName[$name] = $locations;
                    $libraryNames[] = $displayName;
                }
            }
        }

        self::$libraryLocations = $locationsByName;
        self::$libraryNames = $libraryNames;

        return self::$libraryLocations;
    }

    /**
     * Library names in their original casing (the locations map lowercases its
     * keys for case-insensitive matching; these are for display).
     *
     * @return array<int, string>
     */
    public function libraryNames(): array
    {
        $this->useMetadataCache();
        if (self::$libraryNames === null) {
            $this->libraryLocations();
        }

        return self::$libraryNames ?? [];
    }

    /**
     * Runtime and real library name for items that still exist in Jellyfin.
     * Library is resolved from the item path against VirtualFolders. Missing
     * items are omitted; items with no matching folder keep library = ''.
     *
     * @param array<int, string> $ids
     * @return array<string, array{runtime_sec: int, library: string}>
     */
    public function itemImportMeta(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            $normalized = $this->normalizedItemId((string) $id);
            if ($normalized !== '') {
                $unique[$normalized] = $normalized;
            }
        }

        $locations = [];
        $names = [];
        $librariesLoaded = false;
        $meta = [];
        foreach (array_chunk(array_values($unique), 100) as $chunk) {
            $payload = $this->getJson('/Items?' . http_build_query(
                [
                    'Ids' => implode(',', $chunk),
                    'Fields' => 'RunTimeTicks,Path',
                    'Limit' => count($chunk),
                ],
                '',
                '&',
                PHP_QUERY_RFC3986
            ), 15);

            $items = is_array($payload) && is_array($payload['Items'] ?? null)
                ? array_values(array_filter($payload['Items'], 'is_array'))
                : [];

            foreach ($items as $item) {
                $id = $this->normalizedItemId((string) ($item['Id'] ?? ''));
                if ($id === '') {
                    continue;
                }

                $ticks = (int) ($item['RunTimeTicks'] ?? 0);
                $runtime = $ticks > 0 ? (int) floor($ticks / 10000000) : 0;
                $path = (string) ($item['Path'] ?? '');
                if ($path !== '' && !$librariesLoaded) {
                    try {
                        $locations = $this->libraryLocations();
                        $names = $this->libraryNames();
                    } catch (\Throwable) {
                        $locations = [];
                        $names = [];
                    }
                    $librariesLoaded = true;
                }

                $library = $path !== ''
                    ? ($this->libraryNameForPath($path, $locations, $names) ?? '')
                    : '';

                if ($runtime <= 0 && $library === '') {
                    continue;
                }

                $meta[$id] = [
                    'runtime_sec' => $runtime,
                    'library' => $library,
                ];
            }
        }

        return $meta;
    }

    /**
     * Minimal item metadata used to distinguish theme media from ordinary
     * Audio and Video items. Paths are returned only to the in-process
     * classifier and are never persisted.
     *
     * @param array<int, string> $ids
     * @return array<string, array{Type: string, ExtraType: string, Path: string}>
     */
    public function itemPlaybackMeta(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            $normalized = self::normalizedItemId((string) $id);
            if ($normalized !== '') {
                $unique[$normalized] = trim((string) $id);
            }
        }

        $meta = [];
        foreach (array_chunk(array_values($unique), 100) as $chunk) {
            $payload = $this->getJson('/Items?' . http_build_query(
                [
                    'Ids' => implode(',', $chunk),
                    'Fields' => 'Path,MediaSources',
                    'Limit' => count($chunk),
                ],
                '',
                '&',
                PHP_QUERY_RFC3986
            ), 15);
            $items = is_array($payload) && is_array($payload['Items'] ?? null)
                ? array_values(array_filter($payload['Items'], 'is_array'))
                : [];

            foreach ($items as $item) {
                $id = self::normalizedItemId((string) ($item['Id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $path = trim((string) ($item['Path'] ?? ''));
                if ($path === '' && is_array($item['MediaSources'] ?? null)) {
                    $sourcePaths = [];
                    foreach ($item['MediaSources'] as $source) {
                        if (is_array($source) && trim((string) ($source['Path'] ?? '')) !== '') {
                            $sourcePath = trim((string) $source['Path']);
                            $sourcePaths[$sourcePath] = $sourcePath;
                        }
                    }
                    // Multiple source paths are ambiguous. Keep the item
                    // pending instead of classifying it from an arbitrary one.
                    $path = count($sourcePaths) === 1 ? (string) reset($sourcePaths) : '';
                }
                $meta[$id] = [
                    'Type' => trim((string) ($item['Type'] ?? '')),
                    'ExtraType' => trim((string) ($item['ExtraType'] ?? '')),
                    'Path' => $path,
                ];
            }
        }

        return $meta;
    }

    /**
     * Original-case library name whose folder contains $path. Longest prefix
     * wins when libraries nest. Pass $locations / $names to avoid a Jellyfin
     * round-trip (keys of $locations are lowercased library names).
     *
     * @param array<string, array<int, string>>|null $locations
     * @param array<int, string>|null $names
     */
    public function libraryNameForPath(string $path, ?array $locations = null, ?array $names = null): ?string
    {
        $path = MediaPath::normalize($path);
        if ($path === '') {
            return null;
        }

        $locations ??= $this->libraryLocations();
        $names ??= $this->libraryNames();

        $bestName = null;
        $bestLen = -1;
        foreach ($locations as $lowerName => $prefixes) {
            foreach ($prefixes as $prefix) {
                $prefix = MediaPath::normalize((string) $prefix);
                if ($prefix === '') {
                    continue;
                }
                if (MediaPath::isWithin($path, $prefix)) {
                    $len = strlen($prefix);
                    if ($len > $bestLen) {
                        $bestLen = $len;
                        $bestName = (string) $lowerName;
                    }
                }
            }
        }

        if ($bestName === null) {
            return null;
        }

        foreach ($names as $name) {
            if (mb_strtolower((string) $name) === $bestName) {
                return (string) $name;
            }
        }

        return $bestName;
    }

    /**
     * Jellyfin sometimes returns Ids with dashes and sometimes without.
     */
    private static function normalizedItemId(string $id): string
    {
        return ThemePlaybackExclusions::canonicalItemId($id);
    }

    /**
     * Absolute file path of an item, or '' if unavailable. Cached per process.
     */
    public function itemPath(string $itemId): string
    {
        if ($itemId === '') {
            return '';
        }

        $this->useMetadataCache();
        if (array_key_exists($itemId, self::$itemPathCache)) {
            return self::$itemPathCache[$itemId];
        }

        $payload = $this->getJson('/Items?' . http_build_query(
            ['Ids' => $itemId, 'Fields' => 'Path', 'Limit' => 1],
            '',
            '&',
            PHP_QUERY_RFC3986
        ));

        $path = is_array($payload) && is_array($payload['Items'][0] ?? null)
            ? (string) ($payload['Items'][0]['Path'] ?? '')
            : '';

        return self::$itemPathCache[$itemId] = $path;
    }

    private function useMetadataCache(): void
    {
        if (self::$metadataCacheContext !== $this->cacheContext) {
            self::$libraryLocations = null;
            self::$libraryNames = null;
            self::$itemPathCache = [];
            self::$metadataCacheContext = $this->cacheContext;
        }
    }

    /**
     * @return mixed
     */
    public function getJson(string $path, int $timeout = 8, int $maxBytes = 0): mixed
    {
        try {
            return $this->requestJson($path, 'GET', null, $timeout, $maxBytes);
        } catch (\RuntimeException $error) {
            if ($path === '/Sessions' && in_array($error->getCode(), [500, 502, 503, 504], true)) {
                throw new JellyfinSessionUnavailable('Jellyfin could not return active sessions.', $error->getCode(), $error);
            }
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return mixed
     */
    public function postJson(string $path, array $payload, int $timeout = 8, int $maxBytes = 0): mixed
    {
        return $this->requestJson($path, 'POST', $payload, $timeout, $maxBytes);
    }

    /**
     * Send a POST command to Jellyfin that may return 204 No Content or an empty body.
     *
     * @param array<string, mixed>|null $payload
     */
    public function postCommand(string $path, ?array $payload = null, int $timeout = 8): void
    {
        if ($this->requester !== null) {
            ($this->requester)($path, 'POST', $payload, $timeout);
            return;
        }

        if (!$this->configured()) {
            throw new \RuntimeException('Jellyfin URL or API token is missing.');
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The PHP cURL extension is required.');
        }

        if ($this->curlHandle === null) {
            $handle = curl_init();
            if ($handle === false) {
                throw new \RuntimeException('Could not initialize cURL.');
            }
            $this->curlHandle = $handle;
        } else {
            curl_reset($this->curlHandle);
        }
        $handle = $this->curlHandle;

        $headers = [
            'Authorization: MediaBrowser Token="' . $this->token . '"',
        ];
        if ($payload !== null) {
            $bodyPayload = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } else {
            $bodyPayload = '';
            $headers[] = 'Content-Length: 0';
        }

        $retryAfter = 0;
        curl_setopt_array($handle, [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $bodyPayload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $retryAfter = 0;
                } elseif (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = max($retryAfter, \Mk\Framework\Http\RemoteRequestException::parseRetryAfter(substr($line, 12), time()));
                }
                return strlen($line);
            },
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        if ($body === false) {
            $this->curlHandle = null;
            throw new \RuntimeException('Jellyfin request failed: ' . $error);
        }

        if ($status < 200 || $status >= 300) {
            if (in_array($status, [429, 503], true)) {
                throw new \Mk\Framework\Http\RemoteRequestException($this->httpErrorMessage($path, $status), $status, $retryAfter);
            }
            throw new \RuntimeException($this->httpErrorMessage($path, $status), $status);
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return mixed
     */
    private function requestJson(string $path, string $method = 'GET', ?array $payload = null, int $timeout = 8, int $maxBytes = 0): mixed
    {
        if ($this->requester !== null) {
            $value = ($this->requester)($path, $method, $payload, $timeout);
            if ($maxBytes > 0 && strlen(json_encode($value, JSON_THROW_ON_ERROR)) > $maxBytes) {
                throw new \RuntimeException('Jellyfin response exceeded its size limit.');
            }
            return $value;
        }

        if (!$this->configured()) {
            throw new \RuntimeException('Jellyfin URL or API token is missing.');
        }

        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The PHP cURL extension is required.');
        }

        if ($this->curlHandle === null) {
            $handle = curl_init();
            if ($handle === false) {
                throw new \RuntimeException('Could not initialize cURL.');
            }
            $this->curlHandle = $handle;
        } else {
            curl_reset($this->curlHandle);
        }
        $handle = $this->curlHandle;

        $headers = [
            'Accept: application/json',
            'Authorization: MediaBrowser Token="' . $this->token . '"',
        ];
        $options = [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
        ];

        if (strtoupper($method) === 'POST') {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        $options[CURLOPT_HTTPHEADER] = $headers;
        $boundedBody = '';
        $tooLarge = false;
        $retryAfter = 0;
        $options[CURLOPT_HEADERFUNCTION] = static function ($curl, string $line) use (&$retryAfter): int {
            if (str_starts_with($line, 'HTTP/')) {
                $retryAfter = 0;
            } elseif (stripos($line, 'Retry-After:') === 0) {
                $retryAfter = max($retryAfter, \Mk\Framework\Http\RemoteRequestException::parseRetryAfter(substr($line, 12), time()));
            }
            return strlen($line);
        };
        if ($maxBytes > 0) {
            $options[CURLOPT_RETURNTRANSFER] = false;
            $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk) use (&$boundedBody, &$tooLarge, $maxBytes): int {
                if (strlen($boundedBody) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $boundedBody .= $chunk;
                return strlen($chunk);
            };
        }
        curl_setopt_array($handle, $options);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        if ($body === false) {
            $this->curlHandle = null;
        }

        if ($tooLarge) {
            if (in_array($status, [429, 503], true)) {
                throw new \Mk\Framework\Http\RemoteRequestException($this->httpErrorMessage($path, $status), $status, $retryAfter);
            }
            throw new \RuntimeException('Jellyfin response exceeded its size limit.');
        }

        if ($body === false) {
            if ($path === '/Sessions' && in_array(curl_errno($handle), [
                CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT,
                CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR,
            ], true)) {
                throw new JellyfinSessionUnavailable('Could not reach Jellyfin for active sessions.');
            }
            throw new \RuntimeException('Jellyfin request failed: ' . $error);
        }

        if ($status < 200 || $status >= 300) {
            if (in_array($status, [429, 503], true)) {
                throw new \Mk\Framework\Http\RemoteRequestException($this->httpErrorMessage($path, $status), $status, $retryAfter);
            }
            throw new \RuntimeException($this->httpErrorMessage($path, $status), $status);
        }

        if ($path === '/Sessions' && !str_starts_with(ltrim($maxBytes > 0 ? $boundedBody : (string) $body), '[')) {
            throw new \RuntimeException('Jellyfin /Sessions returned an invalid payload.');
        }

        try {
            return json_decode($maxBytes > 0 ? $boundedBody : (string) $body, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Jellyfin returned invalid JSON.', previous: $e);
        }
    }

    private function httpErrorMessage(string $path, int $status): string
    {
        return 'Jellyfin request failed with HTTP ' . $status . ' (' . $path . ').';
    }
}
