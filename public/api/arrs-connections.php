<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Arrs\ArrApiException;
use Mk\Framework\Arrs\ArrConnectionService;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\JellyfinConnectionWeb;

const ROOT_DIR = __DIR__ . '/../..';
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$translator = LocalePreference::apiTranslator();
$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

$mapError = static function (string $reason) use ($translator): array {
    $status = match ($reason) {
        ArrApiException::REASON_INVALID_URL,
        ArrApiException::REASON_INVALID_EXTERNAL_URL,
        ArrApiException::REASON_INVALID_SERVICE,
        ArrApiException::REASON_INVALID_NAME,
        ArrApiException::REASON_SECRET_REQUIRED,
        ArrApiException::REASON_UNAUTHORIZED,
        ArrApiException::REASON_SERVICE_MISMATCH => 422,
        ArrApiException::REASON_DUPLICATE,
        ArrApiException::REASON_CONFLICT,
        ArrApiException::REASON_LIMIT_REACHED => 409,
        ArrApiException::REASON_NOT_FOUND => 404,
        ArrApiException::REASON_PERMISSION => 403,
        ArrApiException::REASON_UNREACHABLE,
        ArrApiException::REASON_TIMEOUT,
        ArrApiException::REASON_RESPONSE_TOO_LARGE,
        ArrApiException::REASON_API_ERROR => 502,
        default => 500,
    };

    $key = 'arrs.error_' . $reason;
    $fallback = match ($reason) {
        ArrApiException::REASON_INVALID_URL => 'Enter a valid http:// or https:// URL without credentials or query strings.',
        ArrApiException::REASON_INVALID_EXTERNAL_URL => 'Enter a valid external http:// or https:// URL or leave it blank.',
        ArrApiException::REASON_INVALID_SERVICE => 'Choose Sonarr or Radarr.',
        ArrApiException::REASON_INVALID_NAME => 'Enter a display name up to 64 characters.',
        ArrApiException::REASON_SECRET_REQUIRED => 'Enter an API key for this instance.',
        ArrApiException::REASON_DUPLICATE => 'An instance with this URL and type already exists.',
        ArrApiException::REASON_LIMIT_REACHED => 'A maximum of 10 Arr instances is supported.',
        ArrApiException::REASON_NOT_FOUND => 'That instance was not found.',
        ArrApiException::REASON_CONFLICT => 'That instance changed in another tab. Reload and try again.',
        ArrApiException::REASON_UNAUTHORIZED => 'Authentication failed. Check the API key.',
        ArrApiException::REASON_UNREACHABLE => 'Could not reach the server. Check the URL and network access.',
        ArrApiException::REASON_TIMEOUT => 'The request timed out.',
        ArrApiException::REASON_SERVICE_MISMATCH => 'That URL responded, but it does not match the selected app type.',
        ArrApiException::REASON_PERMISSION => 'You do not have permission to manage Arr connections.',
        default => 'Could not complete the request.',
    };

    return [$status, $translator->textOr($key, $fallback)];
};

try {
    $auth = new Authorization();
    if (!$auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
        $respond(403, ['error' => $translator->textOr('arrs.error_permission', 'Permission denied.')]);
        return;
    }

    $service = new ArrConnectionService();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $respond(200, ['ok' => true] + $service->presentAll());
        return;
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        $respond(405, ['error' => $translator->textOr('arrs.error_api_error', 'Method not allowed.')]);
        return;
    }

    if (!Csrf::validateHeader()) {
        $respond(419, ['error' => $translator->textOr('shell.csrf_expired', 'Your session expired. Refresh and try again.')]);
        return;
    }

    $actor = (int) ($auth->verifiedUser()['id'] ?? 0);
    $beforeWrite = static function () use ($auth, $actor): void {
        try {
            JellyfinConnectionWeb::beforeWrite($auth, $actor)();
        } catch (Throwable $e) {
            throw new ArrApiException(ArrApiException::REASON_PERMISSION, previous: $e);
        }
    };

    $stream = fopen('php://input', 'rb');
    if ($stream === false) {
        throw new RuntimeException('Request input unavailable.');
    }
    $raw = stream_get_contents($stream, 16385);
    fclose($stream);
    if (!is_string($raw) || strlen($raw) > 16384) {
        $respond(413, ['error' => $translator->textOr('arrs.error_api_error', 'Request too large.')]);
        return;
    }

    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input) || !is_string($input['action'] ?? null)) {
        $respond(422, ['error' => $translator->textOr('arrs.error_api_error', 'Invalid request.')]);
        return;
    }

    $action = $input['action'];

    if ($action === 'test') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $id = is_string($input['id'] ?? null) ? trim($input['id']) : '';
        $revision = is_int($input['revision'] ?? null) ? $input['revision'] : null;
        if ($id !== '' && !isset($input['endpoint'])) {
            if ($revision === null) {
                $respond(422, ['error' => $translator->textOr('arrs.error_api_error', 'Invalid request.')]);
                return;
            }
            $result = $service->testSaved($id, $revision);
        } else {
            $result = $service->test(
                is_string($input['service_type'] ?? null) ? $input['service_type'] : '',
                is_string($input['endpoint'] ?? null) ? $input['endpoint'] : '',
                is_string($input['api_key'] ?? null) ? $input['api_key'] : '',
                is_bool($input['verify_tls'] ?? null) ? $input['verify_tls'] : true,
                $id !== '' ? $id : null,
                $revision,
            );
        }
        $respond(200, ['ok' => true, 'appName' => $result['appName'], 'version' => $result['version']]);
        return;
    }

    if ($action === 'create') {
        $created = $service->create(
            is_string($input['service_type'] ?? null) ? $input['service_type'] : '',
            is_string($input['display_name'] ?? null) ? $input['display_name'] : '',
            is_string($input['endpoint'] ?? null) ? $input['endpoint'] : '',
            is_string($input['external_url'] ?? null) ? $input['external_url'] : '',
            is_bool($input['verify_tls'] ?? null) ? $input['verify_tls'] : true,
            is_bool($input['enabled'] ?? null) ? $input['enabled'] : true,
            is_string($input['api_key'] ?? null) ? $input['api_key'] : '',
            $beforeWrite,
        );
        $respond(201, ['ok' => true, 'connection' => $created->present()] + $service->presentAll());
        return;
    }

    if ($action === 'update') {
        $id = is_string($input['id'] ?? null) ? trim($input['id']) : '';
        $revision = is_int($input['revision'] ?? null) ? $input['revision'] : -1;
        if ($id === '' || $revision < 1) {
            $respond(422, ['error' => $translator->textOr('arrs.error_api_error', 'Invalid request.')]);
            return;
        }
        $updated = $service->update(
            $id,
            $revision,
            is_string($input['service_type'] ?? null) ? $input['service_type'] : '',
            is_string($input['display_name'] ?? null) ? $input['display_name'] : '',
            is_string($input['endpoint'] ?? null) ? $input['endpoint'] : '',
            is_string($input['external_url'] ?? null) ? $input['external_url'] : '',
            is_bool($input['verify_tls'] ?? null) ? $input['verify_tls'] : true,
            is_bool($input['enabled'] ?? null) ? $input['enabled'] : true,
            is_string($input['api_key'] ?? null) ? $input['api_key'] : '',
            $beforeWrite,
        );
        $respond(200, ['ok' => true, 'connection' => $updated->present()] + $service->presentAll());
        return;
    }

    if ($action === 'toggle') {
        $id = is_string($input['id'] ?? null) ? trim($input['id']) : '';
        $revision = is_int($input['revision'] ?? null) ? $input['revision'] : -1;
        $enabled = is_bool($input['enabled'] ?? null) ? $input['enabled'] : null;
        if ($id === '' || $revision < 1 || $enabled === null) {
            $respond(422, ['error' => $translator->textOr('arrs.error_api_error', 'Invalid request.')]);
            return;
        }
        $updated = $service->toggle($id, $revision, $enabled, $beforeWrite);
        $respond(200, ['ok' => true, 'connection' => $updated->present()] + $service->presentAll());
        return;
    }

    if ($action === 'delete') {
        $id = is_string($input['id'] ?? null) ? trim($input['id']) : '';
        $revision = is_int($input['revision'] ?? null) ? $input['revision'] : -1;
        if ($id === '' || $revision < 1) {
            $respond(422, ['error' => $translator->textOr('arrs.error_api_error', 'Invalid request.')]);
            return;
        }
        $service->delete($id, $revision, $beforeWrite);
        $respond(200, ['ok' => true] + $service->presentAll());
        return;
    }

    $respond(422, ['error' => $translator->textOr('arrs.error_api_error', 'Invalid action.')]);
} catch (ArrApiException $e) {
    [$status, $message] = $mapError($e->reason);
    $respond($status, ['error' => $message, 'reason' => $e->reason]);
} catch (Throwable) {
    $respond(500, ['error' => $translator->textOr('arrs.error_api_error', 'Could not complete the request.')]);
}
