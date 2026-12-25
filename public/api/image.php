<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Http\ImageContentType;
use Mk\Framework\Http\UserAvatarResponse;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\MovieReplacements;
use Mk\Framework\Jellyfin\ArtworkResolver;
use Mk\Framework\Jellyfin\ArtworkRepository;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

// Read-only: release the session lock so parallel poster loads don't serialize.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

foreach (['item', 'user', 'type', 'maxWidth', 'kind', 'tag', 'retained', 'direct', 'locale', 'server'] as $field) {
    if (isset($_GET[$field]) && !is_string($_GET[$field])) {
        header('Cache-Control: no-store');
        http_response_code(400);
        exit;
    }
}
$itemId = (string) ($_GET['item'] ?? '');
$userId = (string) ($_GET['user'] ?? '');
$type = (string) ($_GET['type'] ?? 'Backdrop');
$maxWidth = (int) ($_GET['maxWidth'] ?? 1280);
// kind=series resolves an episode to its parent series so we can show the
// series poster instead of the per-episode still.
$kind = (string) ($_GET['kind'] ?? '');

try {
    $jellyfin = JellyfinRuntime::find((string) ($_GET['server'] ?? JellyfinConnection::PRIMARY_ID));
} catch (\Dibi\Exception $error) {
    Log::logException($error);
    $jellyfin = null;
}
if ($jellyfin === null) {
    header('Cache-Control: no-store');
    http_response_code(404);
    exit;
}
$baseUrl = $jellyfin->endpoint;
$token = $jellyfin->apiKey();
$seriesResolved = false;
$movieResolved = false;
$direct = ($_GET['direct'] ?? '') === '1';
$retained = ($_GET['retained'] ?? '') === '1';
$placeholder = null;
$placeholderLocale = null;
if (($direct && (!$retained || $type !== 'Primary' || $userId !== ''))
    || ($retained && $userId === '' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $itemId))) {
    header('Cache-Control: no-store');
    http_response_code(400);
    exit;
}
if ($retained) {
    header('Cache-Control: private, no-cache');
    header('Vary: Cookie');
}
$ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if (($_GET['retained'] ?? '') === '1' && $userId === '' && $type === 'Primary'
    && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $itemId)) {
    try {
        $resolver = new ArtworkResolver(artwork: new ArtworkRepository(scope: $jellyfin->storageScope));
        if ($resolver->blocked()) {
            header('Cache-Control: no-store');
            http_response_code(404);
            exit;
        }
        $image = $resolver->image($itemId, $kind === 'series', $direct, $ifNoneMatch);
        if ($image !== null) {
            header('Cache-Control: private, no-cache');
            header('Vary: Cookie');
            if (($image['not_modified'] ?? false) === true) {
                header('ETag: ' . (string) $image['etag']);
                http_response_code(304);
                exit;
            }
            $storedSha = (string) ($image['sha256'] ?? '');
            $etag = '"' . ($storedSha !== '' ? $storedSha : hash('sha256', (string) $image['body'])) . '"';
            header('ETag: ' . $etag);
            if ($ifNoneMatch !== '' && ArtworkResolver::etagMatches($ifNoneMatch, $etag)) {
                http_response_code(304);
                exit;
            }
            header('Content-Type: ' . $image['content_type']);
            echo $image['body'];
            exit;
        }
        if (!$direct) {
            $translator = LocalePreference::translator($_GET['locale'] ?? null, useApiHeader: true);
            $label = $translator->text('artwork.poster_unavailable');
            $placeholder = $resolver->placeholder($itemId, $label === 'artwork.poster_unavailable' ? 'Poster unavailable' : $label);
            $placeholderLocale = $translator->locale;
            $target = $resolver->target($itemId, $kind === 'series');
            if ($target !== null) {
                $itemId = $target;
                $seriesResolved = $kind === 'series';
                $movieResolved = $kind !== 'series';
            }
        }
    } catch (\Throwable $error) {
        Log::logException($error);
    }
    if ($direct) {
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    }
}

if (!$jellyfin->enabled || $baseUrl === '' || $token === '') {
    if ($placeholder !== null) {
        respondPosterPlaceholder($placeholder, $placeholderLocale);
    }
    http_response_code(404);
    exit;
}

$verifySsl = $jellyfin->verifyTls;
if ($jellyfin->boundServerId !== null) {
    try {
        (new JellyfinClient(connection: $jellyfin))->verifyBoundIdentity();
    } catch (JellyfinConnectionException) {
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    } catch (\RuntimeException) {
        if ($placeholder !== null) {
            respondPosterPlaceholder($placeholder, $placeholderLocale);
        }
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    }
}

if ($userId !== '') {
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $userId)) {
        http_response_code(400);
        exit;
    }

    $url = $baseUrl . '/Users/' . rawurlencode($userId) . '/Images/Primary'
        . '?maxWidth=' . max(32, min(256, $maxWidth > 0 ? $maxWidth : 80));
    $tag = (string) ($_GET['tag'] ?? '');
    if ($tag !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $tag)) {
        $url .= '&tag=' . rawurlencode($tag);
    }

    $image = fetchJellyfinImage($url, $token, $verifySsl, $ifNoneMatch);
    if ($image !== null && ($image['notModified'] ?? false) === true) {
        header('Cache-Control: private, max-age=3600');
        if ($image['etag'] !== null) {
            header('ETag: ' . $image['etag']);
        }
        http_response_code(304);
        exit;
    }
    $response = UserAvatarResponse::fromImage($image);
    header('Cache-Control: ' . $response['cacheControl']);
    if ($image !== null && $response['status'] === 200) {
        $etag = $image['etag'] ?? ('"' . hash('sha256', (string) $response['body']) . '"');
        header('ETag: ' . $etag);
        if ($ifNoneMatch !== '' && ArtworkResolver::etagMatches($ifNoneMatch, $etag)) {
            http_response_code(304);
            exit;
        }
    }
    http_response_code($response['status']);
    if ($response['body'] === null || $response['contentType'] === null) {
        exit;
    }

    header('Content-Type: ' . $response['contentType']);
    echo $response['body'];
    exit;
}

if ($itemId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $itemId)) {
    http_response_code(400);
    exit;
}

// Old History links can still request the deleted copy's artwork.
if ($kind !== 'series' && !$direct && !$movieResolved) {
    try {
        $itemId = (new MovieReplacements(serverKey: $jellyfin->storageScope))->resolve($itemId);
    } catch (\Throwable $error) {
        Log::logException($error);
    }
}

$allowedTypes = ['Backdrop', 'Thumb', 'Primary'];
if (!in_array($type, $allowedTypes, true)) {
    $type = 'Backdrop';
}

$fallbackTypes = array_values(array_unique([$type, 'Backdrop', 'Thumb', 'Primary']));
if ($seriesResolved) {
    $fallbackTypes = ['Primary'];
}
if ($retained && $type === 'Primary') {
    $fallbackTypes = ['Primary'];
}

// Resolve episode -> series so TV history rows show the series poster.
// On any failure we keep the original item id (falls back to its own image).
if ($kind === 'series' && !$seriesResolved) {
    $lookupHandle = curl_init($baseUrl . '/Items?Ids=' . rawurlencode($itemId));
    if ($lookupHandle !== false) {
        curl_setopt_array($lookupHandle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: MediaBrowser Token="' . $token . '"',
            ],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        $lookupBody = curl_exec($lookupHandle);
        $lookupStatus = (int) curl_getinfo($lookupHandle, CURLINFO_RESPONSE_CODE);
        curl_close($lookupHandle);

        if ($lookupBody !== false && $lookupStatus >= 200 && $lookupStatus < 300) {
            $decoded = json_decode((string) $lookupBody, true);
            $first = is_array($decoded) && is_array($decoded['Items'][0] ?? null) ? $decoded['Items'][0] : null;
            $seriesId = $first !== null ? (string) ($first['SeriesId'] ?? '') : '';

            if ($seriesId !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $seriesId)) {
                $itemId = $seriesId;
                // For a series we only want the poster, not a landscape fallback.
                $fallbackTypes = ['Primary'];
            }
        }
    }
}

foreach ($fallbackTypes as $imageType) {
    $url = $baseUrl . '/Items/' . rawurlencode($itemId) . '/Images/' . $imageType
        . '?maxWidth=' . max(100, min(2000, $maxWidth));

    $image = fetchJellyfinImage($url, $token, $verifySsl, $ifNoneMatch);
    if ($image === null) {
        continue;
    }

    header('Cache-Control: ' . ($retained ? 'private, no-cache' : 'public, max-age=300'));
    if (($image['notModified'] ?? false) === true) {
        if ($image['etag'] !== null) {
            header('ETag: ' . $image['etag']);
        }
        http_response_code(304);
        exit;
    }

    $etag = $image['etag'] ?? ('"' . hash('sha256', $image['body']) . '"');
    header('ETag: ' . $etag);
    if ($ifNoneMatch !== '' && ArtworkResolver::etagMatches($ifNoneMatch, $etag)) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . $image['contentType']);
    echo $image['body'];
    exit;
}

if ($placeholder !== null) {
    respondPosterPlaceholder($placeholder, $placeholderLocale);
}
header('Cache-Control: no-store');
http_response_code(404);

function respondPosterPlaceholder(string $body, ?string $locale): never
{
    if (($_GET['client_fallback'] ?? '') === '1') {
        header('Cache-Control: private, no-store');
        http_response_code(204);
        exit;
    }
    header('Content-Type: image/svg+xml; charset=utf-8');
    if ($locale !== null) header('Content-Language: ' . $locale);
    header('Cache-Control: private, no-cache');
    header('Vary: Cookie, X-Jellydash-Locale');
    header('X-Content-Type-Options: nosniff');
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
    } else {
        echo $body;
    }
    exit;
}

/**
 * @return array{body: string, contentType: string, etag: ?string, notModified?: bool}|null
 */
function fetchJellyfinImage(string $url, #[\SensitiveParameter] string $token, bool $verifySsl, string $ifNoneMatch = ''): ?array
{
    $handle = curl_init($url);
    if ($handle === false) {
        return null;
    }

    $requestHeaders = [
        'Authorization: MediaBrowser Token="' . $token . '"',
    ];
    if ($ifNoneMatch !== '' && strlen($ifNoneMatch) <= 256 && preg_match('/[\r\n]/', $ifNoneMatch) !== 1) {
        $requestHeaders[] = 'If-None-Match: ' . $ifNoneMatch;
    }

    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => $verifySsl,
        CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
    ]);

    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $contentType = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($response === false) {
        Log::logErrorMessage('Jellyfin image request failed: ' . $error, 'image.php');

        return null;
    }

    $rawHeaders = substr((string) $response, 0, $headerSize);
    $etag = null;
    if (preg_match('/^ETag:\s*((?:W\/)?"[^"\r\n]{1,200}")\s*$/im', $rawHeaders, $match) === 1) {
        $etag = $match[1];
    }

    if ($status === 304) {
        return [
            'body' => '',
            'contentType' => '',
            'etag' => $etag ?? ($ifNoneMatch !== '' ? $ifNoneMatch : null),
            'notModified' => true,
        ];
    }

    if ($status < 200 || $status >= 300) {
        return null;
    }

    $body = substr((string) $response, $headerSize);
    $safeContentType = ImageContentType::normalize($contentType);
    if ($body === '' || $safeContentType === null) {
        return null;
    }

    return [
        'body' => $body,
        'contentType' => $safeContentType,
        'etag' => $etag,
    ];
}
