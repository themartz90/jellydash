<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\AppSettings;
use Mk\Framework\Arrs\ArrApiException;
use Mk\Framework\Arrs\ArrCache;
use Mk\Framework\Arrs\ArrConnectionRepository;
use Mk\Framework\Arrs\ArrConnectionService;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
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
    $respond(405, ['error' => $translator->textOr('arrs.search_failed', 'Could not start search.')]);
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
if (!Csrf::validateHeader() && !Csrf::validate($csrf)) {
    $respond(403, ['error' => $translator->textOr('shell.csrf_expired', 'Your session expired. Refresh and try again.')]);
}

if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
    $respond(403, ['error' => $translator->textOr('shell.forbidden', 'Forbidden.')]);
}

$allowed = AppSettings::arrSearchControls(AuthMode::isEnabled());
if ($allowed === null) {
    $respond(503, ['error' => $translator->textOr('arrs.search_failed', 'Search controls are unavailable right now.')]);
}
if (!$allowed) {
    $respond(403, ['error' => $translator->textOr('arrs.search_disabled', 'Search triggers are turned off in Settings.')]);
}

$connectionId = is_string($input['connection_id'] ?? null) ? trim($input['connection_id']) : '';
$itemId = is_int($input['item_id'] ?? null) ? $input['item_id'] : (ctype_digit((string) ($input['item_id'] ?? '')) ? (int) $input['item_id'] : 0);

$revision = is_int($input['revision'] ?? null) ? $input['revision'] : 0;
if (!ArrConnectionRepository::isValidId($connectionId) || $itemId <= 0) {
    $respond(400, ['error' => $translator->textOr('arrs.search_failed', 'Invalid search request.')]);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $repo = new ArrConnectionRepository();
    $connection = $repo->find($connectionId);
    if ($connection === null || !$connection->enabled || !$connection->hasSecret()) {
        $respond(404, ['error' => $translator->textOr('arrs.search_failed', 'That instance was not found.')]);
    }

    $cache = new ArrCache();
    $service = new ArrConnectionService($repo, $cache);
    if ($connection->configRevision !== $revision) {
        throw new ArrApiException(ArrApiException::REASON_CONFLICT);
    }
    $client = $service->clientFor($connection);
    $client->assertMissing($itemId);
    if ($repo->find($connectionId)?->configRevision !== $revision
        || !AppSettings::arrSearchControls(AuthMode::isEnabled())) {
        throw new ArrApiException(ArrApiException::REASON_CONFLICT);
    }
    $client->searchMissingItem($itemId);
    $cache->invalidateQueueAndWanted($connection->id);

    Log::logInfoMessage(
        sprintf('Triggered %s search for item %d on %s.', $connection->serviceType, $itemId, $connection->id),
        'arrs-search',
    );
    $respond(200, ['started' => true, 'connection_id' => $connection->id, 'item_id' => $itemId]);
} catch (ArrApiException $e) {
    if ($e->reason === ArrApiException::REASON_CONFLICT) {
        $respond(409, ['error' => $translator->textOr('arrs.search_changed', 'The item or connection changed. Refresh and try again.')]);
    }
    $respond(502, ['error' => $translator->textOr('arrs.search_failed', 'Could not start search on that instance.')]);
} catch (Throwable) {
    $respond(503, ['error' => $translator->textOr('arrs.search_failed', 'Could not start search.')]);
}
