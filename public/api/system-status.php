<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Container;
use Mk\Framework\Health\StatusService;
use Mk\Framework\Health\WorkerStatusRepository;
use Mk\Framework\I18n\HistoryCollectionPresentation;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

$includeCollection = ($_GET['collection'] ?? '') === '1' && (new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::apiTranslator();

try {
    $snapshot = (new StatusService(translator: $translator))->snapshot();
    if ($includeCollection) {
        try {
            $database = Container::db();
            $snapshot['history_collection'] = (new HistoryCollectionPresentation($translator))->recent(
                new WorkerStatusRepository($database), JellyfinRuntime::connections($database), $snapshot['generated_at'],
            );
        } catch (\Throwable) {
            $snapshot['history_collection'] = null;
        }
    }
    echo json_encode($snapshot, JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    try {
        Log::logException($error);
    } catch (\Throwable) {
    }
    http_response_code(503);
    echo json_encode(['error' => $translator->textOr('shell.system_api_error', 'System status is unavailable.')], JSON_THROW_ON_ERROR);
}
