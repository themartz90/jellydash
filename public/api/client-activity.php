<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Config;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\DeviceActivityService;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::translator($_SERVER['HTTP_X_JELLYDASH_LOCALE'] ?? null);
header('Content-Language: ' . $translator->locale);
header('Vary: Cookie, X-Jellydash-Locale');

$range = isset($_GET['range']) && is_string($_GET['range']) ? $_GET['range'] : 'week';

try {
    $server = JellyfinReadWeb::resolve($_GET);
} catch (JellyfinConnectionException) {
    http_response_code(404);
    echo json_encode([
        'error' => $translator->text('statistics.devices_load_error'),
    ], JSON_THROW_ON_ERROR);
    exit;
}

try {
    $client = $server->source?->verifiedClient();
    $history = $server->source?->history();
    echo json_encode((new DeviceActivityService($client, $history, $server->source))->payload($range, $translator), JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    Log::logException($e);
    http_response_code(502);

    echo json_encode([
        'error' => $translator->text('statistics.devices_load_error'),
        'detail' => Config::isDebug() ? $e->getMessage() : null,
    ], JSON_THROW_ON_ERROR);
}
