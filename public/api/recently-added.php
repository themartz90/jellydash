<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Config;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\NowPlayingPresentation;
use Mk\Framework\Jellyfin\RecentlyAddedService;
use Mk\Framework\Log;
use Mk\Framework\JellyfinReadWeb;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

// Read-only and independently cached, so poster discovery never holds the
// session lock or joins the five-second Now Playing polling loop.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::apiTranslator();

try {
    $presentation = new NowPlayingPresentation($translator);
    $connection = null;
    if (array_key_exists('server', $_GET)) {
        $connection = JellyfinReadWeb::activeConnection($_GET['server']);
        if ($connection === null) {
            http_response_code(404);
            echo json_encode(['error' => $translator->text('playback.recent_load_error')], JSON_THROW_ON_ERROR);
            return;
        }
    }
    $payload = (new RecentlyAddedService(connection: $connection))->cachedPayload();
    foreach ($payload['items'] as &$item) {
        $item['display'] = $presentation->recent($item);
        unset($item['displayFacts']);
    }
    unset($item);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    Log::logException($e);
    http_response_code(502);

    echo json_encode([
        'error' => $translator->textOr('playback.recent_load_error', 'Could not load recently added media.'),
        'detail' => Config::isDebug() ? $e->getMessage() : null,
    ], JSON_THROW_ON_ERROR);
}
