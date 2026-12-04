<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Log;
use Mk\Framework\Push\PushJsonRequest;
use Mk\Framework\Push\PushDeviceCapability;
use Mk\Framework\Push\PushSubscriptionRepository;
use Mk\Framework\Push\PushSubscriptionValidator;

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
if (!$authorization->can(Authorization::CAPABILITY_MANAGE_OWN_PUSH)) {
    http_response_code(403);
    echo json_encode(['error' => $text('push_manage_denied', 'This account cannot manage notification devices.')]);

    return;
}
$verifiedUser = $authEnabled ? $authorization->verifiedUser() : null;
$userId = $verifiedUser !== null ? $verifiedUser['id'] : null;
$capabilityHash = (new PushDeviceCapability())->existingHash();

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $body = PushJsonRequest::decode();
    $endpoint = is_array($body) ? (string) ($body['endpoint'] ?? '') : '';
    $keys = is_array($body) && isset($body['keys']) && is_array($body['keys']) ? $body['keys'] : [];
    $p256dh = (string) ($keys['p256dh'] ?? '');
    $auth = (string) ($keys['auth'] ?? '');

    if (!PushSubscriptionValidator::isValidEndpoint($endpoint)) {
        http_response_code(422);
        echo json_encode(['error' => $text('push_invalid_subscription', 'Invalid subscription')]);

        return;
    }

    $repository = new PushSubscriptionRepository();
    $removed = $capabilityHash !== null
        && $repository->revokeCurrentEndpoint($endpoint, $capabilityHash, $userId, $authEnabled);
    if (!$removed) {
        $removed = $repository->revokeCurrentEndpointWithKeys($endpoint, $p256dh, $auth, $userId, $authEnabled);
    }
    echo json_encode(['ok' => true]);
} catch (\LengthException) {
    http_response_code(413);
    echo json_encode(['error' => $text('push_request_large', 'Notification request is too large.')]);
} catch (\JsonException|\InvalidArgumentException) {
    http_response_code(400);
    echo json_encode(['error' => $text('push_json_invalid', 'Invalid JSON request.')]);
} catch (\Throwable $e) {
    http_response_code(500);
    Log::logException($e);

    echo json_encode([
        'error' => $text('push_remove_failed', 'Could not remove subscription.'),
        'detail' => Config::isDebug() ? $e->getMessage() : null,
    ]);
}
