<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\MovieRecoveryService;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$translator = LocalePreference::apiTranslator();
$text = static fn (string $key, string $fallback): string => $translator->textOr('movie_recovery.' . $key, $fallback);
$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
};
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    $respond(405, ['error' => $text('api_method', 'Method not allowed.')]);
}
if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
    $respond(403, ['error' => $text('api_permission', 'Only a manager can review movie replacements.')]);
}
if ($method === 'POST' && !Csrf::validateHeader()) {
    $respond(419, ['error' => $text('api_csrf', 'Refresh the page and try again.')]);
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $page = max(1, min(1000000, (int) (is_string($_GET['page'] ?? null) ? $_GET['page'] : 1)));
    if (isset($_GET['server']) && $_GET['server'] !== JellyfinConnection::PRIMARY_ID) {
        $respond(404, ['error' => $text('api_invalid_selection', 'This movie selection is invalid. Refresh the page and try again.')]);
    }
    $input = [];
    if ($method === 'POST') {
        $body = file_get_contents('php://input', length: 4097);
        if ($body === false || strlen($body) > 4096) {
            $respond(413, ['error' => $text('api_large', 'The request is too large.')]);
        }
        $input = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($input) || !is_string($input['action'] ?? null)) {
            $respond(400, ['error' => $text('api_action', 'Choose a movie replacement action.')]);
        }
        if (array_key_exists('server', $input) && $input['server'] !== JellyfinConnection::PRIMARY_ID) {
            $respond(404, ['error' => $text('api_invalid_selection', 'This movie selection is invalid. Refresh the page and try again.')]);
        }
        $action = $input['action'];
        if (!in_array($action, ['check', 'confirm', 'dismiss', 'undo', 'remove', 'resume'], true)) {
            $respond(400, ['error' => $text('api_unknown_action', 'Unknown movie replacement action.')]);
        }
        foreach (in_array($action, ['confirm', 'remove'], true) ? ['sourceId', 'targetId'] : ($action === 'check' ? [] : ['sourceId']) as $key) {
            if (!is_string($input[$key] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $input[$key]) !== 1) {
                $respond(400, ['error' => $text('api_invalid_selection', 'This movie selection is invalid. Refresh the page and try again.')]);
            }
        }
    }
    $service = new MovieRecoveryService();
    if ($method === 'POST') {
        match ($input['action']) {
            'check' => $service->runBatch(),
            'confirm' => $service->confirm($input['sourceId'], $input['targetId']),
            'dismiss' => $service->dismiss($input['sourceId']),
            'undo' => $service->undo($input['sourceId']),
            'remove' => $service->removeMapping($input['sourceId'], $input['targetId']),
            'resume' => $service->resume($input['sourceId']),
        };
    }
    $status = $service->status($page);
    $key = match ($status['message']) {
        'Movie recovery is up to date.' => 'status_ready',
        'Checking movie metadata.' => 'status_checking',
        'Movie metadata is unavailable. Recovery will retry.' => 'status_unavailable',
        'The configured Jellyfin server has changed. Movie recovery is paused.' => 'status_blocked',
        default => null,
    };
    if ($key !== null) {
        $status['message'] = $text($key, $status['message']);
    }
    $respond(200, $status);
} catch (\JsonException | \InvalidArgumentException $error) {
    $respond(400, ['error' => $text('api_invalid', 'This movie selection could not be read. Refresh the page and try again.')]);
} catch (\Throwable $error) {
    Log::logException($error);
    $respond(409, ['error' => $text('api_conflict', 'The movie could not be updated. It may have changed in Jellyfin, or another check is running. Refresh and try again.')]);
}
