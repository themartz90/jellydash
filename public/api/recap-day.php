<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Jellyfin\MonthlyRecapService;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Use GET to read a day of the Monthly recap.'], JSON_THROW_ON_ERROR);
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$query = static fn (string $name): ?string => isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : null;

try {
    $payload = (new MonthlyRecapService())->dayHistory($query('month'), $query('day'), $query('viewer'), $query('page'));
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $error) {
    http_response_code(422);
    echo json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    Log::logException($error);
    http_response_code(503);
    echo json_encode(['error' => 'History for this day could not be loaded. Try again shortly.'], JSON_THROW_ON_ERROR);
}
