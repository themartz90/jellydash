<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\HistoryImportWeb;
use Mk\Framework\Jellyfin\ImportFailure;
use Mk\Framework\Jellyfin\ImportValidationException;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\PlaybackReportingClient;
use Mk\Framework\Jellyfin\PlaybackReportingImporter;
use Mk\Framework\Jellyfin\PlaybackReportingUpload;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 2));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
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
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    $wantsStream = str_contains($accept, 'ndjson');
    $translator = LocalePreference::translator($_SERVER['HTTP_X_JELLYDASH_LOCALE'] ?? null);
    header('Content-Language: ' . $translator->locale);
    header('Vary: X-Jellydash-Locale, Cookie');

    try {
        $fromPlugin = ($_POST['import_source'] ?? '') === 'plugin';
        try {
            $target = HistoryImportWeb::forPost($_POST, $fromPlugin ? 'reporting-plugin' : 'reporting-file');
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }
        $file = $fromPlugin ? null : PlaybackReportingUpload::path();
        $importer = new PlaybackReportingImporter(source: $target->source);
        if ($commit) {
            $target->verify($_POST['preview_token'] ?? null, $file);
            if ($wantsStream) {
                streamImport($translator, $importer, $file);
            } else {
                set_time_limit(300);
                redirectImport(runImport($importer, $file), $translator);
            }
        } else {
            header('Content-Type: application/json; charset=utf-8');
            $preview = $file === null ? $importer->previewPlugin() : $importer->previewFile($file);
            echo json_encode($preview + $target->previewFields($file), JSON_THROW_ON_ERROR);
        }
    } catch (\Throwable $e) {
        $message = ImportFailure::message($e, $translator);
        if ($commit && !$wantsStream) {
            redirectImportError($message);
        }
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($e instanceof ImportValidationException ? 400 : 500);
        echo json_encode(['error' => $message]);
    }

    return;
}

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$probePlugin = isset($_GET['probe']);

try {
    $source = JellyfinReadWeb::resolve($_GET, enabledOnly: true)->source;
    $historyEmpty = ($source?->history() ?? new PlayHistoryRepository())->totalRows() === 0;
} catch (JellyfinConnectionException) {
    http_response_code(404);
    echo json_encode(['error' => LocalePreference::apiTranslator()->text('history.import_choose_destination')], JSON_THROW_ON_ERROR);
    return;
} catch (\Throwable $e) {
    Log::logException($e);
    http_response_code(503);
    echo json_encode(['error' => LocalePreference::apiTranslator()->text('history.import_analysis_failed')], JSON_THROW_ON_ERROR);
    return;
}

$available = false;
$importable = false;
$broken = false;
$helpUrl = null;
if (($probePlugin || $historyEmpty) && ($source === null || isset($_GET['server']))) {
    try {
        $status = (new PlaybackReportingClient($source?->verifiedClient()))->status($probePlugin);
        $available = $status['available'];
        $importable = $status['importable'];
        $broken = $status['broken'];
        $helpUrl = $status['help_url'];
    } catch (\Throwable $e) {
        Log::logException($e);
    }
}

try {
    echo json_encode([
        'available' => $available,
        'importable' => $importable,
        'broken' => $broken,
        'help_url' => $helpUrl,
        'history_empty' => $historyEmpty,
    ], JSON_THROW_ON_ERROR);
} catch (\JsonException $e) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Could not encode playback reporting status.',
        'detail' => Config::isDebug() ? $e->getMessage() : null,
    ]);
}

/**
 * @return array{parsed: int, inserted: int, skipped: int, conflicts: int, unresolved: int}
 */
function runImport(PlaybackReportingImporter $importer, ?string $file, ?callable $emit = null): array
{
    return $file === null
        ? $importer->importFromPlugin(false, $emit)
        : $importer->importFile($file, false, $importer->detectKind($file), $emit);
}

function streamImport(Translator $translator, PlaybackReportingImporter $importer, ?string $file): void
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
        $result = runImport($importer, $file, $emit);
    } catch (\Throwable $e) {
        $emit([
            'phase' => 'error',
            'error' => ImportFailure::message($e, $translator),
            'processed' => 0,
            'total' => 0,
            'inserted' => 0,
            'skipped' => 0,
            'conflicts' => 0,
        ]);

        return;
    }

    if ($result['parsed'] === 0) {
        $emit([
            'phase' => 'error',
            'error' => $translator->text('history.plugin_no_rows'),
            'processed' => 0,
            'total' => 0,
            'inserted' => 0,
            'skipped' => 0,
            'conflicts' => 0,
        ]);

        return;
    }

    $emit([
        'phase' => 'done',
        'processed' => $result['parsed'],
        'total' => $result['parsed'],
        'inserted' => $result['inserted'],
        'skipped' => $result['skipped'],
        'conflicts' => $result['conflicts'],
        'unresolved' => $result['unresolved'],
    ]);
}

/**
 * @param array{parsed: int, inserted: int, skipped: int, conflicts: int, unresolved?: int} $result
 */
function redirectImport(array $result, Translator $translator): never
{
    if ($result['parsed'] === 0) {
        redirectImportError($translator->text('history.plugin_no_rows'));
    }

    $query = [
        'section' => 'data',
        'imported' => $result['inserted'],
        'skipped' => $result['skipped'],
        'conflicts' => $result['conflicts'],
    ];
    if (($result['unresolved'] ?? 0) > 0) {
        $query['unresolved'] = $result['unresolved'];
    }

    header('Location: /settings?' . http_build_query($query) . '#import-history');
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
