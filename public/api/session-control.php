<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\SessionControlException;
use Mk\Framework\Jellyfin\SessionControlService;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$translator = LocalePreference::apiTranslator();
header('Content-Language: ' . $translator->locale);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['error' => $translator->text('playback.control_method_error')], JSON_THROW_ON_ERROR);
    return;
}

$rawBody = file_get_contents('php://input', false, null, 0, 8193);
if (!is_string($rawBody) || strlen($rawBody) > 8192) {
    http_response_code(413);
    echo json_encode(['error' => $translator->text('playback.control_invalid_request')], JSON_THROW_ON_ERROR);
    return;
}

try {
    $body = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
} catch (\JsonException) {
    http_response_code(400);
    echo json_encode(['error' => $translator->text('playback.control_invalid_request')], JSON_THROW_ON_ERROR);
    return;
}

if (!is_array($body) || array_is_list($body)) {
    http_response_code(400);
    echo json_encode(['error' => $translator->text('playback.control_invalid_request')], JSON_THROW_ON_ERROR);
    return;
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf_token'] ?? null);
if (!is_string($csrfToken) || !Csrf::validate($csrfToken)) {
    http_response_code(419);
    echo json_encode(['error' => $translator->textOr('shell.csrf_invalid', 'Invalid or missing CSRF token.')], JSON_THROW_ON_ERROR);
    return;
}

$auth = new Authorization();
$actorName = 'open';
if (AuthMode::isEnabled()) {
    $actor = $auth->verifiedUserForWrite();
    if ($actor === null) {
        http_response_code(401);
        echo json_encode(['error' => $translator->text('playback.session_expired')], JSON_THROW_ON_ERROR);
        return;
    }
    $actorName = $actor['username'];
}

if (!$auth->canControlSessions()) {
    http_response_code(403);
    echo json_encode(['error' => $translator->text('playback.control_forbidden')], JSON_THROW_ON_ERROR);
    return;
}

// Release the session lock before outbound calls to Jellyfin.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$serverId = $body['server'] ?? '';
if ($serverId !== '' && !is_string($serverId)) {
    http_response_code(422);
    echo json_encode(['error' => $translator->text('playback.control_invalid_request')], JSON_THROW_ON_ERROR);
    return;
}

if ($serverId !== '') {
    $connection = JellyfinReadWeb::activeConnection($serverId);
    if ($connection === null) {
        http_response_code(404);
        echo json_encode(['error' => $translator->text('playback.control_server_unavailable')], JSON_THROW_ON_ERROR);
        return;
    }
} else {
    $connection = JellyfinRuntime::connection();
    if (!$connection->enabled || !$connection->configured()) {
        http_response_code(503);
        echo json_encode(['error' => $translator->text('playback.control_server_unavailable')], JSON_THROW_ON_ERROR);
        return;
    }
}

$action = is_string($body['action'] ?? null) ? $body['action'] : '';
$sessionId = is_string($body['session_id'] ?? null) ? $body['session_id'] : '';
$options = [];
if (is_string($body['item_id'] ?? null)) {
    $options['item_id'] = $body['item_id'];
}
if (array_key_exists('header', $body)) {
    $options['header'] = $body['header'];
}
if (array_key_exists('text', $body)) {
    $options['text'] = $body['text'];
}
if (array_key_exists('timeout_ms', $body)) {
    $options['timeout_ms'] = $body['timeout_ms'];
}

try {
    $client = new JellyfinClient(connection: $connection);
    $exclusions = (new PlayHistoryRepository(Container::db(), connection: $connection))->exclusions();
    $result = (new SessionControlService($client, $exclusions))->execute($action, $sessionId, $options);

    Log::logInfoMessage(
        sprintf('Session control "%s" sent on server "%s" by "%s".', $result['action'], $connection->id, $actorName),
        SessionControlService::class
    );

    $messageKey = match ($result['action']) {
        'pause' => 'playback.control_paused_ok',
        'unpause' => 'playback.control_resumed_ok',
        'stop' => 'playback.control_stopped_ok',
        'message' => 'playback.control_message_ok',
        default => 'playback.control_failed',
    };

    echo json_encode([
        'ok' => true,
        'action' => $result['action'],
        'message' => $translator->text($messageKey),
    ], JSON_THROW_ON_ERROR);
} catch (SessionControlException $error) {
    http_response_code($error->statusCode);
    $errorKey = match ($error->reason) {
        'session_not_found' => 'playback.control_session_gone',
        'session_changed' => 'playback.control_session_changed',
        'unsupported' => 'playback.control_unsupported',
        default => 'playback.control_invalid_request',
    };
    echo json_encode(['error' => $translator->text($errorKey)], JSON_THROW_ON_ERROR);
} catch (JellyfinConnectionException) {
    http_response_code(409);
    echo json_encode(['error' => $translator->text('playback.control_server_unavailable')], JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    Log::logException($error);
    http_response_code(502);
    echo json_encode([
        'error' => $translator->text('playback.control_failed'),
        'detail' => Config::isDebug() ? $error->getMessage() : null,
    ], JSON_THROW_ON_ERROR);
}
