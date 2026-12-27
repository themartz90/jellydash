<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\ServerActivityFilters;
use Mk\Framework\Jellyfin\ServerActivityClient;
use Mk\Framework\Jellyfin\ServerActivityService;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\JellyfinReadWeb;

define('ROOT_DIR', dirname(__DIR__, 2));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::apiTranslator();
$text = static fn (string $key, string $fallback): string => $translator->textOr('server_activity.' . $key, $fallback);

if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
    http_response_code(403);
    echo json_encode(['error' => $text('permission_required', 'Server Activity is available to owners and admins.')], JSON_THROW_ON_ERROR);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => $text('get_required', 'Use GET to read Server Activity.')], JSON_THROW_ON_ERROR);
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $section = $_GET['section'] ?? 'overview';
    if (!is_string($section) || !in_array($section, ['overview', 'activity'], true)) {
        throw new InvalidArgumentException('Choose a valid Server Activity section.');
    }
    $connection = JellyfinReadWeb::resolve($_GET, enabledOnly: true)->source?->connection;
    $service = new ServerActivityService(new ServerActivityClient(connection: $connection));
    $payload = $section === 'overview' ? $service->overview() : $service->activity(ServerActivityFilters::fromQuery($_GET));
    if (($payload['state'] ?? null) === 'expired') {
        http_response_code(409);
    }
    $localize = static function (array $block) use ($text): array {
        $key = match ($block['state']) {
            'forbidden' => 'section_forbidden',
            'unconfigured' => 'section_unconfigured',
            'expired' => 'section_expired',
            'checking' => 'section_checking',
            'unavailable' => 'section_unavailable',
            default => null,
        };
        if ($key !== null) {
            $block['message'] = $text($key, $block['message']);
        }
        return $block;
    };
    if ($section === 'overview') {
        $payload['server'] = $localize($payload['server']);
        $payload['tasks'] = $localize($payload['tasks']);
        $payload['can_run_tasks'] = \Mk\Framework\AppSettings::taskControls(\Mk\Framework\AuthMode::isEnabled()) === true;
        $dates = [$payload['server']['updated_at'], $payload['tasks']['updated_at']];
        foreach ($payload['tasks']['data']['recent'] ?? [] as $task) {
            $dates[] = $task['ended_at'];
        }
    } else {
        $payload = $localize($payload);
        $dates = [$payload['updated_at'], $payload['data']['anchor'] ?? null];
        foreach ($payload['data']['items'] ?? [] as $event) {
            $dates[] = $event['timestamp'];
        }
    }
    // PHP accepts some timezone identifiers that browser ICU does not know.
    // Supply offsets for the exact displayed instants, including DST changes.
    $zone = new DateTimeZone(date_default_timezone_get());
    $offsets = [];
    foreach ($dates as $date) {
        if (is_int($date)) {
            $offsets[$date] = $zone->getOffset(new DateTimeImmutable('@' . $date));
        }
    }
    $payload['timezone'] = $zone->getName();
    $payload['timezone_offset'] = $zone->getOffset(new DateTimeImmutable('now'));
    $payload['timezone_offsets'] = (object) $offsets;
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (JellyfinConnectionException) {
    http_response_code(404);
    echo json_encode(['error' => $text('section_unavailable', 'Server Activity is unavailable.')], JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
    http_response_code(422);
    $message = $error->getMessage();
    $key = match ($message) {
        'Choose a valid Server Activity section.' => 'invalid_section',
        'Choose valid start and end dates.' => 'invalid_dates',
        'The end date must be on or after the start date.' => 'end_before_start',
        'An activity filter is too long.' => 'filter_too_long',
        default => 'invalid_filters',
    };
    echo json_encode(['error' => $text($key, $message)], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    echo json_encode(['error' => $text('load_error', 'Server Activity could not be loaded. Try refreshing shortly.')], JSON_THROW_ON_ERROR);
}
