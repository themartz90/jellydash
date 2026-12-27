<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\AppSettings;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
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
    $respond(405, ['error' => $translator->text('server_activity.run_task_failed')]);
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

$allowed = AppSettings::taskControls(AuthMode::isEnabled());
if ($allowed === null) {
    $respond(503, ['error' => $translator->text('server_activity.run_task_failed')]);
}
if (!$allowed) {
    $respond(403, ['error' => $translator->text('server_activity.run_task_disabled')]);
}

$taskId = is_string($input['task_id'] ?? null) ? trim($input['task_id']) : '';
if ($taskId === '' || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $taskId) !== 1) {
    $respond(400, ['error' => $translator->text('server_activity.run_task_failed')]);
}

$query = $_GET;
if (!isset($query['server']) && is_string($input['server'] ?? null) && $input['server'] !== '') {
    $query['server'] = $input['server'];
}

try {
    $connection = JellyfinReadWeb::resolve($query, enabledOnly: true)->source?->connection;
} catch (JellyfinConnectionException) {
    $respond(404, ['error' => $translator->text('server_activity.section_unavailable')]);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $client = new JellyfinClient(connection: $connection);
    $client->postCommand('/ScheduledTasks/Running/' . rawurlencode($taskId));
    Log::logInfoMessage('Started scheduled task ' . $taskId . '.', 'server-task-run');
    $respond(200, ['started' => true, 'task_id' => $taskId]);
} catch (Throwable) {
    $respond(503, ['error' => $translator->text('server_activity.run_task_failed')]);
}
