<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\HistoryCsvExporter;
use Mk\Framework\Jellyfin\HistoryFilters;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    exit(LocalePreference::apiTranslator()->textOr('history.export_method', 'Method not allowed.'));
}

$preview = ($_GET['preview'] ?? '') === '1';
if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
    http_response_code(403);
    header('Cache-Control: no-store');
    header('Content-Type: ' . ($preview ? 'application/json' : 'text/plain') . '; charset=utf-8');
    $message = LocalePreference::apiTranslator()->textOr('shell.forbidden', 'Forbidden');
    exit($preview ? json_encode(['error' => $message], JSON_THROW_ON_ERROR) : $message);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$filters = HistoryFilters::fromQuery($_GET);
try {
    $server = JellyfinReadWeb::resolve($_GET);
} catch (JellyfinConnectionException) {
    http_response_code(404);
    header('Cache-Control: no-store');
    $translator = LocalePreference::apiTranslator();
    $error = $translator->textOr('history.export_failed', 'Could not prepare the History export.');
    header('Content-Type: ' . ($preview ? 'application/json' : 'text/plain') . '; charset=utf-8');
    exit($preview ? json_encode(['error' => $error], JSON_THROW_ON_ERROR) : $error);
}
if ($preview) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    try {
        echo json_encode([
            'plays' => ($server->source?->history() ?? new PlayHistoryRepository())->historyTotal($filters),
        ], JSON_THROW_ON_ERROR);
    } catch (\Throwable $e) {
        Log::logException($e);
        http_response_code(500);
        $translator = LocalePreference::apiTranslator();
        echo json_encode(['error' => $translator->textOr('history.export_count_failed', 'Could not count matching History plays.')], JSON_THROW_ON_ERROR);
    }
    exit;
}

$output = fopen('php://temp/maxmemory:5242880', 'w+b');
if ($output === false) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit(LocalePreference::apiTranslator()->textOr('history.export_failed', 'Could not prepare the History export.'));
}

try {
    (new HistoryCsvExporter($server->source?->history()))->write($filters, $output);
    rewind($output);

    $size = fstat($output);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="jellydash-history-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    if (is_array($size)) {
        header('Content-Length: ' . (int) $size['size']);
    }

    fpassthru($output);
} catch (\Throwable $e) {
    Log::logException($e);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo LocalePreference::apiTranslator()->textOr('history.export_write_failed', 'Could not export History.');
} finally {
    fclose($output);
}
