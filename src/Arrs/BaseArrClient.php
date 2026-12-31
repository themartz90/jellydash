<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

abstract class BaseArrClient
{
    public const DEFAULT_MAX_BYTES = 2097152;
    public const SUMMARY_MAX_BYTES = 16777216;
    public const POSTER_MAX_BYTES = 4194304;
    private const POSTER_SUBPATH_REGEX = '#\A[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*\.(?:jpg|jpeg|png|webp)\z#i';
    private const POSTER_PATH_REGEX = '#(?:^|/)(api/v3/mediacover|MediaCover)/([A-Za-z0-9/_.-]+\.(?:jpg|jpeg|png|webp))\z#i';

    public function __construct(
        protected readonly string $endpoint,
        #[\SensitiveParameter] protected readonly string $apiKey,
        protected readonly bool $verifyTls = true,
        protected readonly ArrTransport $transport = new ArrHttpClient(),
    ) {
    }

    abstract protected function expectedServiceType(): string;

    /** @return list<array<string, mixed>> */
    abstract public function calendar(\DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc): array;

    /** @return array{totalRecords: int, records: list<array<string, mixed>>} */
    abstract public function queue(int $page = 1, int $pageSize = 50): array;

    /** @return array{page: int, pageSize: int, totalRecords: int, records: list<array<string, mixed>>} */
    abstract public function wantedMissing(int $page = 1, int $pageSize = 20): array;

    /** @return array<string, mixed> */
    abstract public function librarySummary(): array;

    abstract public function searchMissingItem(int $itemId): void;

    /** @return array{totalRecords: int, records: list<array<string, mixed>>, complete: bool} */
    public function queueSnapshot(): array
    {
        $snapshot = $this->queue(1, 100);
        $seen = array_fill_keys(array_column($snapshot['records'], 'id'), true);
        // Bound work on a dashboard refresh, even if a download client keeps adding items.
        for ($page = 2; $page <= 10 && count($snapshot['records']) < $snapshot['totalRecords']; $page++) {
            try {
                $next = $this->queue($page, 100);
            } catch (ArrApiException) {
                break;
            }
            if ($next['records'] === [] || $next['totalRecords'] !== $snapshot['totalRecords']) {
                break;
            }
            foreach ($next['records'] as $row) {
                // A changing queue can repeat a row and skip another even if the total has not changed.
                if (isset($seen[$row['id']])) {
                    return $snapshot + ['complete' => false];
                }
                $seen[$row['id']] = true;
                $snapshot['records'][] = $row;
            }
        }
        $snapshot['complete'] = count($snapshot['records']) === $snapshot['totalRecords'];

        return $snapshot;
    }

    public function assertMissing(int $itemId): void
    {
        $episode = $this->expectedServiceType() === ArrConnection::SERVICE_SONARR;
        $item = $this->getJson(($episode ? '/api/v3/episode/' : '/api/v3/movie/') . $itemId);
        if (!is_array($item) || ($item['id'] ?? null) !== $itemId || ($item['monitored'] ?? null) !== true
            || ($item['hasFile'] ?? null) !== false || ($item[$episode ? 'episodeFileId' : 'movieFileId'] ?? 0) > 0) {
            throw new ArrApiException(ArrApiException::REASON_CONFLICT);
        }
        $airDate = self::normalizeUtcDate($item['airDateUtc'] ?? null);
        $released = $episode
            ? $airDate !== null && new \DateTimeImmutable($airDate) <= new \DateTimeImmutable()
            : ($item['isAvailable'] ?? false) === true;
        if (!$released) {
            throw new ArrApiException(ArrApiException::REASON_CONFLICT);
        }

        $queue = $this->queueSnapshot();
        if (!$queue['complete'] || in_array($itemId, array_column($queue['records'], 'itemId'), true)) {
            throw new ArrApiException(ArrApiException::REASON_CONFLICT);
        }
    }

    /** @return array{appName: string, version: string} */
    public function testConnection(): array
    {
        $data = $this->getJson('/api/v3/system/status', timeoutMs: 6000);
        if (!is_array($data)) {
            throw new ArrApiException(ArrApiException::REASON_API_ERROR);
        }

        $appName = trim((string) ($data['appName'] ?? ''));
        $version = trim((string) ($data['version'] ?? ''));
        $expected = $this->expectedServiceType();
        if ($appName === '' || !str_contains(strtolower($appName), $expected)) {
            throw new ArrApiException(ArrApiException::REASON_SERVICE_MISMATCH);
        }

        return [
            'appName' => $appName,
            'version' => $version,
        ];
    }

    /** @return list<array{source: string, type: string, message: string, wikiUrl: string}> */
    public function health(): array
    {
        $data = $this->getJson('/api/v3/health');
        if (!is_array($data) || !array_is_list($data)) {
            throw new ArrApiException();
        }

        $items = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type = strtolower(trim((string) ($entry['type'] ?? 'notice')));
            if (!in_array($type, ['error', 'warning', 'notice'], true)) {
                $type = 'notice';
            }
            $wiki = trim((string) ($entry['wikiUrl'] ?? ''));
            if ($wiki !== '' && !str_starts_with(strtolower($wiki), 'https://')) {
                $wiki = '';
            }
            $message = trim((string) ($entry['message'] ?? ''));
            if ($message === '') {
                continue;
            }
            $items[] = [
                'source' => trim((string) ($entry['source'] ?? '')),
                'type' => $type,
                'message' => $message,
                'wikiUrl' => $wiki,
            ];
        }

        return $items;
    }

    /** @return list<array{path: string, label: string, freeSpace: int, totalSpace: int, usedPct: float}> */
    public function diskSpace(): array
    {
        $data = $this->getJson('/api/v3/diskspace');
        if (!is_array($data) || !array_is_list($data)) {
            throw new ArrApiException();
        }

        $items = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $path = trim((string) ($entry['path'] ?? ''));
            $free = max(0, (int) ($entry['freeSpace'] ?? 0));
            $total = max(0, (int) ($entry['totalSpace'] ?? 0));
            if ($path === '' || $total <= 0) {
                continue;
            }
            $used = max(0, $total - $free);
            $usedPct = round(min(100.0, ($used / $total) * 100.0), 1);
            $items[] = [
                'path' => $path,
                'label' => trim((string) ($entry['label'] ?? '')),
                'freeSpace' => $free,
                'totalSpace' => $total,
                'usedPct' => $usedPct,
            ];
        }

        return $items;
    }

    /** @return array{body: string, contentType: string}|null */
    public function fetchPoster(string $posterPath): ?array
    {
        $clean = self::sanitizePosterPath($posterPath);
        if ($clean === null) {
            return null;
        }

        foreach (self::posterFetchCandidates($clean) as $candidate) {
            $response = $this->transport->request(new ArrHttpRequest(
                'GET',
                $this->buildUrl($candidate),
                [
                    'X-Api-Key: ' . $this->apiKey,
                    'Accept: image/jpeg, image/png, image/webp',
                ],
                verifyTls: $this->verifyTls,
                timeoutMs: 6000,
                maxResponseBytes: self::POSTER_MAX_BYTES,
            ));

            if ($response->statusCode === 200 && $response->body !== '') {
                $contentType = self::resolveImageContentType($response->header('content-type') ?? '', $response->body);
                if ($contentType !== null) {
                    return [
                        'body' => $response->body,
                        'contentType' => $contentType,
                    ];
                }
            }

            if (str_starts_with(strtolower($candidate), '/api/v3/mediacover/') && in_array($response->statusCode, [401, 403], true)) {
                return null;
            }
        }

        return null;
    }

    public static function sanitizePosterPath(string $raw): ?string
    {
        $path = trim($raw);
        if ($path === '') {
            return null;
        }
        // Strip query strings like ?lastWrite=... or ?apikey=...
        if (str_contains($path, '?')) {
            $path = explode('?', $path, 2)[0];
        }
        if (str_contains($path, '..') || str_contains($path, '\\')) {
            return null;
        }
        if (preg_match('#\Ahttps?://[^/]+(/.+)\z#i', $path, $matches) === 1) {
            $path = $matches[1];
        }
        if (preg_match(self::POSTER_PATH_REGEX, $path, $matches) !== 1) {
            return null;
        }

        $subpath = $matches[2];
        if (preg_match(self::POSTER_SUBPATH_REGEX, $subpath) !== 1) {
            return null;
        }

        $prefix = strtolower($matches[1]) === 'api/v3/mediacover' ? '/api/v3/mediacover/' : '/MediaCover/';

        return $prefix . $subpath;
    }

    protected static function extractPosterPath(mixed $images, int $fallbackMediaId = 0): ?string
    {
        $sawPoster = false;
        if (is_array($images)) {
            foreach ($images as $image) {
                if (!is_array($image)) {
                    continue;
                }
                if (strtolower((string) ($image['coverType'] ?? '')) !== 'poster') {
                    continue;
                }
                $sawPoster = true;
                if (is_string($image['url'] ?? null)) {
                    $sanitized = self::sanitizePosterPath($image['url']);
                    if ($sanitized !== null) {
                        return $sanitized;
                    }
                } elseif (is_string($image['remoteUrl'] ?? null) && str_starts_with(trim($image['remoteUrl']), '/')) {
                    $sanitized = self::sanitizePosterPath($image['remoteUrl']);
                    if ($sanitized !== null) {
                        return $sanitized;
                    }
                }
            }
        }

        if ($fallbackMediaId > 0 && ($sawPoster || !is_array($images) || $images === [])) {
            return '/api/v3/mediacover/' . $fallbackMediaId . '/poster-500.jpg';
        }

        return null;
    }

    /** @return list<string> */
    private static function posterFetchCandidates(string $clean): array
    {
        $subpath = str_starts_with(strtolower($clean), '/api/v3/mediacover/')
            ? substr($clean, strlen('/api/v3/mediacover/'))
            : substr($clean, strlen('/MediaCover/'));

        $candidates = ['/api/v3/mediacover/' . $subpath];
        if (preg_match('#\A(.+/poster)-(?:250|500)(\.(?:jpg|jpeg|png|webp))\z#i', $subpath, $matches) === 1) {
            $full = $matches[1] . $matches[2];
            $candidates[] = '/api/v3/mediacover/' . $full;
            $candidates[] = '/MediaCover/' . $subpath;
            $candidates[] = '/MediaCover/' . $full;
        } else {
            $candidates[] = '/MediaCover/' . $subpath;
        }

        return array_values(array_unique($candidates));
    }

    private static function resolveImageContentType(string $header, string $body): ?string
    {
        $mime = strtolower(trim(explode(';', $header)[0]));
        if ($mime === 'image/jpg') {
            $mime = 'image/jpeg';
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return $mime;
        }
        if ($mime !== '' && $mime !== 'application/octet-stream') {
            return null;
        }
        if (str_starts_with($body, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($body, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (strlen($body) >= 12 && str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /** @return list<string> */
    protected static function extractStatusMessages(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $messages = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $title = trim((string) ($entry['title'] ?? ''));
            $inner = $entry['messages'] ?? null;
            if (is_array($inner) && $inner !== []) {
                foreach ($inner as $msg) {
                    if (is_string($msg) && trim($msg) !== '') {
                        $messages[] = trim($msg);
                    }
                }
            } elseif ($title !== '') {
                $messages[] = $title;
            }
        }

        return array_values(array_unique($messages));
    }

    protected static function queueSeverity(string $trackedStatus, string $trackedState, string $status): string
    {
        $ts = strtolower(trim($trackedStatus));
        $state = strtolower(trim($trackedState));
        $st = strtolower(trim($status));

        if ($ts === 'error' || $st === 'failed') {
            return 'error';
        }
        if ($ts === 'warning' || $st === 'warning'
            || in_array($state, ['importblocked', 'importpending', 'failedpending'], true)) {
            return 'warning';
        }

        return 'active';
    }

    protected static function normalizeUtcDate(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable(trim($raw), new \DateTimeZone('UTC'));

            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function getJson(string $path, array $query = [], int $timeoutMs = 8000, int $maxBytes = self::DEFAULT_MAX_BYTES): mixed
    {
        $url = $this->buildUrl($path);
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $response = $this->transport->request(new ArrHttpRequest(
            'GET',
            $url,
            [
                'X-Api-Key: ' . $this->apiKey,
                'Accept: application/json',
            ],
            verifyTls: $this->verifyTls,
            timeoutMs: $timeoutMs,
            maxResponseBytes: $maxBytes,
        ));

        $this->assertOk($response);
        if (trim($response->body) === '') {
            throw new ArrApiException();
        }

        try {
            return json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ArrApiException(ArrApiException::REASON_API_ERROR, $response->statusCode, $e);
        }
    }

    /** @param array<string, mixed> $payload */
    protected function postJson(string $path, array $payload, int $timeoutMs = 8000): mixed
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $response = $this->transport->request(new ArrHttpRequest(
            'POST',
            $this->buildUrl($path),
            [
                'X-Api-Key: ' . $this->apiKey,
                'Accept: application/json',
                'Content-Type: application/json',
            ],
            body: $body,
            verifyTls: $this->verifyTls,
            timeoutMs: $timeoutMs,
            maxResponseBytes: self::DEFAULT_MAX_BYTES,
        ));

        $this->assertOk($response);
        if (trim($response->body) === '') {
            return [];
        }

        try {
            return json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
    }

    protected function assertOk(ArrHttpResponse $response): void
    {
        if ($response->statusCode >= 200 && $response->statusCode < 300) {
            return;
        }
        if ($response->statusCode === 401 || $response->statusCode === 403) {
            throw new ArrApiException(ArrApiException::REASON_UNAUTHORIZED, $response->statusCode);
        }
        if ($response->statusCode === 404) {
            throw new ArrApiException(ArrApiException::REASON_NOT_FOUND, $response->statusCode);
        }

        throw new ArrApiException(ArrApiException::REASON_API_ERROR, $response->statusCode);
    }

    private function buildUrl(string $path): string
    {
        $base = rtrim($this->endpoint, '/');
        $cleanPath = str_starts_with($path, '/') ? $path : '/' . $path;

        return $base . $cleanPath;
    }
}
