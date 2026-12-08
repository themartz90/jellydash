<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\MonthlyRecapPresentation;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\MonthlyRecapService;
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
$translator = LocalePreference::translator($_SERVER['HTTP_X_JELLYDASH_LOCALE'] ?? null);
header('Content-Language: ' . $translator->locale);
header('Vary: Cookie, X-Jellydash-Locale');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => $translator->text('recap.invalid_method')], JSON_THROW_ON_ERROR);
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$query = static fn (string $name): ?string => isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : null;

try {
    $server = JellyfinReadWeb::resolve($_GET);
    $payload = (new MonthlyRecapService(source: $server->source))->dayHistory($query('month'), $query('day'), $query('viewer'), $query('page'));
    $payload = (new MonthlyRecapPresentation($translator))->day($payload);
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (JellyfinConnectionException) {
    http_response_code(404);
    echo json_encode(['error' => $translator->text('recap.day_load_error')], JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
    http_response_code(422);
    $key = match ($error->getMessage()) {
        'Choose a completed month.' => 'recap.invalid_month',
        'Choose a day in the selected month.' => 'recap.invalid_day',
        'Choose a valid page.' => 'recap.invalid_page',
        'Choose a valid viewer.' => 'recap.invalid_viewer',
        default => 'recap.day_load_error',
    };
    $message = $translator->text($key);
    echo json_encode(['error' => $message === $key ? $error->getMessage() : $message], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    Log::logException($error);
    http_response_code(503);
    echo json_encode(['error' => $translator->text('recap.day_load_error')], JSON_THROW_ON_ERROR);
}
