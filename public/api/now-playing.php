<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\NowPlayingPresentation;
use Mk\Framework\Jellyfin\NowPlayingService;
use Mk\Framework\Log;
use Mk\Framework\JellyfinReadWeb;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

$canControlSessions = (new Authorization())->canControlSessions();

// Read-only endpoint: release the session lock so this 5s poll never blocks
// other requests from the same browser on the session lock.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::apiTranslator();

try {
    $summaryOnly = ($_GET['summary'] ?? '') === '1';
    $service = new NowPlayingService();
    if (array_key_exists('server', $_GET)) {
        $connection = JellyfinReadWeb::activeConnection($_GET['server']);
        if ($connection === null) {
            http_response_code(404);
            echo json_encode(['error' => $translator->text('playback.sessions_load_error')], JSON_THROW_ON_ERROR);
            return;
        }
        $service = NowPlayingService::forConnection(Container::db(), $connection);
    }
    if ($summaryOnly) {
        echo json_encode($service->activeStreamCountPayload(), JSON_THROW_ON_ERROR);
        return;
    }
    $presentation = new NowPlayingPresentation($translator);
    $payload = $service->payload();
    foreach ($payload['streams'] as &$stream) {
        $stream['display'] = $presentation->stream($stream);
        unset($stream['displayFacts']);
        if (!$canControlSessions) {
            unset($stream['hasSessionId'], $stream['supportsRemoteControl'], $stream['supportsMessage']);
        }
    }
    unset($stream);
    $payload['session_controls'] = $canControlSessions;
    $payload['stats']['display'] = $presentation->stats($payload['stats']);
    $payload['refreshed_time'] = $translator->time((new DateTimeImmutable($payload['refreshed_at']))->getTimestamp());
    echo json_encode($payload, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    http_response_code(502);
    Log::logException($e);

    echo json_encode([
        'error' => $translator->textOr('playback.sessions_load_error', 'Could not load Jellyfin sessions.'),
        'detail' => Config::isDebug() ? $e->getMessage() : null,
    ], JSON_THROW_ON_ERROR);
}
