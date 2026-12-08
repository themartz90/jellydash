<?php

declare(strict_types=1);

namespace Mk\Framework\Api\HistoryCsv;

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\ImportFailure;
use Mk\Framework\Jellyfin\ImportValidationException;
use Mk\Framework\Jellyfin\HistoryCsvImporter;
use Mk\Framework\Jellyfin\HistoryCsvUpload;
use Mk\Framework\Jellyfin\HistoryImportWeb;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
    http_response_code(403);
    exit('Forbidden');
}

$csrfToken = $_POST[Csrf::fieldName()] ?? null;
if (!Csrf::validateHeader() && !Csrf::validate(is_string($csrfToken) ? $csrfToken : null)) {
    http_response_code(419);
    exit('Invalid or missing CSRF token.');
}

$commit = ($_POST['commit'] ?? '') === '1';
$wantsStream = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'ndjson');
$translator = LocalePreference::translator($_SERVER['HTTP_X_JELLYDASH_LOCALE'] ?? null);
header('Content-Language: ' . $translator->locale);
header('Vary: X-Jellydash-Locale, Cookie');

try {
    try {
        $target = HistoryImportWeb::forPost($_POST, 'jellydash-csv');
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
    $file = HistoryCsvUpload::path();
    $importer = new HistoryCsvImporter(source: $target->source);
    if (!$commit) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            $importer->previewFile($file) + $target->previewFields($file),
            JSON_THROW_ON_ERROR,
        );
        return;
    }

    $target->verify($_POST['preview_token'] ?? null, $file);
    if ($wantsStream) {
        streamImport($translator, $importer, $file);
        return;
    }

    redirectImport($importer->importFile($file));
} catch (\Throwable $e) {
    $message = ImportFailure::message($e, $translator);
    if ($commit && !$wantsStream) {
        redirectImportError($message);
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($e instanceof ImportValidationException ? 400 : 500);
    echo json_encode(['error' => $message]);
}

function streamImport(Translator $translator, HistoryCsvImporter $importer, string $file): void
{
    set_time_limit(300);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }

    $emit = static function (array $payload): void {
        echo json_encode($payload, JSON_THROW_ON_ERROR) . "\n";
        flush();
    };

    try {
        $result = $importer->importFile($file, $emit);
    } catch (\Throwable $e) {
        $emit([
            'phase' => 'error',
            'error' => ImportFailure::message($e, $translator),
            'processed' => 0,
            'total' => 0,
            'inserted' => 0,
            'skipped' => 0,
        ]);
        return;
    }

    $emit([
        'phase' => 'done',
        'processed' => $result['parsed'],
        'total' => $result['parsed'],
        'inserted' => $result['inserted'],
        'skipped' => $result['skipped'],
    ]);
}

/** @param array{parsed: int, inserted: int, skipped: int} $result */
function redirectImport(array $result): never
{
    header('Location: /settings?' . http_build_query([
        'section' => 'data',
        'imported' => $result['inserted'],
        'skipped' => $result['skipped'],
    ]) . '#import-history');
    exit;
}

function redirectImportError(string $message): never
{
    header('Location: /settings?' . http_build_query([
        'section' => 'data',
        'import_error' => mb_substr($message, 0, 180),
    ]) . '#import-history');
    exit;
}
