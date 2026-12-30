<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Arrs\ArrConnectionRepository;
use Mk\Framework\Arrs\ArrConnectionService;
use Mk\Framework\Arrs\BaseArrClient;

define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$connectionId = is_string($_GET['connection'] ?? null) ? trim($_GET['connection']) : '';
$rawPath = is_string($_GET['path'] ?? null) ? $_GET['path'] : '';

if (!ArrConnectionRepository::isValidId($connectionId)) {
    http_response_code(404);
    exit;
}

$cleanPath = BaseArrClient::sanitizePosterPath($rawPath);
if ($cleanPath === null) {
    http_response_code(404);
    exit;
}

try {
    $repo = new ArrConnectionRepository();
    $connection = $repo->find($connectionId);
    if ($connection === null || !$connection->enabled || !$connection->hasSecret()) {
        http_response_code(404);
        exit;
    }

    $cacheDir = ROOT_DIR . '/var/cache/arrs-posters';
    $cacheKey = hash('sha256', $connection->id . '|' . $connection->configRevision . '|' . $cleanPath);
    $metaPath = $cacheDir . '/' . $cacheKey . '.meta';
    $bodyPath = $cacheDir . '/' . $cacheKey . '.bin';
    $ttl = 86400;

    if (is_file($metaPath) && is_file($bodyPath) && (time() - (int) filemtime($bodyPath)) < $ttl) {
        $type = trim((string) @file_get_contents($metaPath));
        if (in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $body = @file_get_contents($bodyPath);
            if (is_string($body) && $body !== '') {
                header('Content-Type: ' . $type);
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: private, max-age=86400');
                echo $body;
                exit;
            }
        }
    }

    $service = new ArrConnectionService($repo);
    $poster = $service->clientFor($connection)->fetchPoster($cleanPath);
    if ($poster === null) {
        http_response_code(404);
        exit;
    }

    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        @file_put_contents($bodyPath, $poster['body'], LOCK_EX);
        @file_put_contents($metaPath, $poster['contentType'], LOCK_EX);
    }

    header('Content-Type: ' . $poster['contentType']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    echo $poster['body'];
} catch (Throwable) {
    http_response_code(404);
}
