<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Log;
use Mk\Framework\Push\PlaybackNotifier;
use Mk\Framework\Push\PushDeviceCapability;
use Mk\Framework\Push\PushJsonRequest;
use Mk\Framework\Push\PushSubscriptionRepository;

define('ROOT_DIR', dirname(__DIR__, 3));

require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';

Dotenv::createImmutable(ROOT_DIR)->safeLoad();

include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::apiTranslator();
$text = static fn (string $key, string $fallback): string => $translator->textOr('shell.' . $key, $fallback);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => $text('push_method', 'Method not allowed')]);

    return;
}

if (!Csrf::validateHeader()) {
    http_response_code(419);
    echo json_encode(['error' => $text('push_csrf', 'Security token expired or missing. Refresh the page and try again.')]);

    return;
}

$authEnabled = Config::bool('AUTH_ENABLED', false);
$authorization = new Authorization();
try {
    $body = PushJsonRequest::decode();
} catch (\LengthException) {
    http_response_code(413);
    echo json_encode(['error' => $text('push_request_large', 'Notification request is too large.')]);

    return;
} catch (\JsonException|\InvalidArgumentException) {
    http_response_code(400);
    echo json_encode(['error' => $text('push_json_invalid', 'Invalid JSON request.')]);

    return;
} catch (\Throwable $e) {
    http_response_code(500);
    Log::logException($e);
    echo json_encode(['error' => $text('push_read_failed', 'Could not read notification request.')]);

    return;
}
$scope = is_array($body) ? (string) ($body['scope'] ?? 'current') : 'current';
if (!in_array($scope, ['current', 'all'], true)) {
    http_response_code(400);
    echo json_encode(['error' => $text('push_scope_invalid', 'Invalid notification test scope.')]);

    return;
}
$allowed = $scope === 'all'
    ? $authorization->canSendGlobalNotificationTest()
    : $authorization->can(Authorization::CAPABILITY_ENROLL_PUSH);
if (!$allowed) {
    http_response_code(403);
    echo json_encode(['error' => $scope === 'all'
        ? $text('push_test_all_denied', 'Testing every channel requires an admin login. Open installs can use the server console command push:test.')
        : $text('push_test_denied', 'This account cannot send that notification test.')]);

    return;
}
$verifiedUser = $authEnabled ? $authorization->verifiedUser() : null;
$userId = $verifiedUser !== null ? $verifiedUser['id'] : null;

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    if ($scope === 'all') {
        echo json_encode((new PlaybackNotifier())->sendTest());

        return;
    }

    $capabilityHash = (new PushDeviceCapability())->existingHash();
    $subscription = $capabilityHash !== null
        ? (new PushSubscriptionRepository())->currentSubscription($capabilityHash, $userId, $authEnabled)
        : null;
    if ($subscription === null) {
        http_response_code(404);
        echo json_encode(['error' => $text('push_no_device', 'No current notification device was found.')]);

        return;
    }
    echo json_encode((new PlaybackNotifier())->sendCurrentDeviceTest($subscription));
} catch (\Throwable $e) {
    http_response_code(500);
    Log::logException($e);

    echo json_encode([
        'error' => $text('push_test_failed', 'Could not send test notification.'),
        'detail' => Config::isDebug() ? $e->getMessage() : null,
    ]);
}
