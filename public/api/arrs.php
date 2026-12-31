<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\AppSettings;
use Mk\Framework\Arrs\ArrOverviewService;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\I18n\LocalePreference;

define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed'], JSON_THROW_ON_ERROR);
    exit;
}

$auth = new Authorization();
$canManage = $auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL);
$searchControls = AppSettings::arrSearchControls(AuthMode::isEnabled()) === true && $canManage;

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$translator = LocalePreference::apiTranslator();

try {
    $payload = (new ArrOverviewService())->build([
        'tab' => is_string($_GET['tab'] ?? null) ? $_GET['tab'] : '',
        'instance' => is_string($_GET['instance'] ?? null) ? $_GET['instance'] : '',
        'range' => (int) ($_GET['range'] ?? 0),
        'calendar_filter' => is_string($_GET['calendar_filter'] ?? null) ? $_GET['calendar_filter'] : 'all',
        'type_filter' => is_string($_GET['type_filter'] ?? null) ? $_GET['type_filter'] : 'all',
        'wanted_pages' => is_array($_GET['wanted_pages'] ?? null) ? $_GET['wanted_pages'] : [],
        'wanted_page' => max(1, (int) ($_GET['wanted_page'] ?? 1)),
        'refresh' => ($_GET['refresh'] ?? '') === '1',
    ]);
    $payload['searchControlsEnabled'] = $searchControls;
    $payload['canManageGlobal'] = $canManage;

    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable) {
    http_response_code(503);
    echo json_encode(['error' => $translator->textOr('arrs.load_error', 'Could not load Arr data right now.')], JSON_THROW_ON_ERROR);
}
