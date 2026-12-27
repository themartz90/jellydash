<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\StatisticsPayloadCache;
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
$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $respond(405, ['error' => $translator->text('history.remove_play_failed')]);
}

$rawBody = file_get_contents('php://input');
$input = [];
if (is_string($rawBody) && $rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}
if ($input === []) {
    $input = $_POST;
}

$csrf = is_string($input['csrf_token'] ?? null) ? $input['csrf_token'] : '';
if (!Csrf::validate($csrf)) {
    $respond(403, ['error' => $translator->text('shell.csrf_expired')]);
}

if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
    $respond(403, ['error' => $translator->text('shell.forbidden')]);
}

$id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
if (!is_int($id) || $id <= 0) {
    $respond(400, ['error' => $translator->text('history.remove_play_failed')]);
}

$query = $_GET;
if (!isset($query['server']) && is_string($input['server'] ?? null) && $input['server'] !== '') {
    $query['server'] = $input['server'];
}

try {
    $server = JellyfinReadWeb::resolve($query);
} catch (JellyfinConnectionException) {
    $respond(404, ['error' => $translator->text('history.remove_play_failed')]);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $repository = $server->source?->history() ?? new PlayHistoryRepository();
    if (!$repository->deletePlayById($id)) {
        $respond(404, ['error' => $translator->text('history.remove_play_not_found')]);
    }
    StatisticsPayloadCache::invalidateAll();
    Log::logInfoMessage('Removed play #' . $id . ' from History.', 'history-delete');
    $respond(200, ['deleted' => true, 'id' => $id]);
} catch (Throwable) {
    $respond(503, ['error' => $translator->text('history.remove_play_failed')]);
}
