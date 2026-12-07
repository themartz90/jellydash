<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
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
$fail = static function (int $status, string $key) use ($translator): void {
    http_response_code($status);
    echo json_encode(['error' => $translator->text('settings.jellyfin_api_' . $key)], JSON_THROW_ON_ERROR);
};
try {
    if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
        $fail(403, 'permission');
        return;
    }
    $actor = (int) ((new Authorization())->verifiedUser()['id'] ?? 0);
    $beforeWrite = static function () use ($actor): void {
        $auth = new Authorization();
        if (!$auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL) || (int) ($auth->verifiedUser()['id'] ?? 0) !== $actor) {
            throw new JellyfinConnectionException('access_changed');
        }
    };
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        $fail(405, 'method');
        return;
    }
    if (!Csrf::validateHeader()) {
        $fail(419, 'csrf');
        return;
    }
    $stream = fopen('php://input', 'rb');
    if ($stream === false) throw new RuntimeException('Request input unavailable.');
    $raw = stream_get_contents($stream, 16385);
    fclose($stream);
    if (!is_string($raw) || strlen($raw) > 16384) {
        $fail(413, 'request');
        return;
    }
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input) || !is_string($input['action'] ?? null)
        || !is_int($input['revision'] ?? null) || $input['revision'] < 0 || $input['revision'] > 9007199254740991) {
        $fail(422, 'request');
        return;
    }
    $action = $input['action'];
    if (!in_array($action, ['test', 'save', 'restore'], true)) {
        $fail(422, 'request');
        return;
    }
    if ($action !== 'restore' && (!is_string($input['url'] ?? null) || !is_string($input['linkUrl'] ?? null)
        || !is_string($input['secret'] ?? null) || !is_bool($input['verifyTls'] ?? null))) {
        $fail(422, 'request');
        return;
    }
    $service = JellyfinConnectionWeb::service();
    if ($action === 'restore') {
        if (!JellyfinConnectionWeb::present($service->resolve())['canRestoreEnvironment']) {
            $fail(409, 'no_environment');
            return;
        }
        $connection = $service->useEnvironment($input['revision'], $beforeWrite);
    } elseif ($action === 'test') {
        $service->test($input['url'], $input['secret'], $input['verifyTls'], $input['revision'], $input['linkUrl']);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        return;
    } else {
        $connection = $service->save($input['url'], $input['secret'], $input['verifyTls'], $input['revision'], $input['linkUrl'], $beforeWrite);
    }
    echo json_encode(['ok' => true, 'connection' => JellyfinConnectionWeb::present($connection)], JSON_THROW_ON_ERROR);
} catch (JsonException) {
    $fail(400, 'request');
} catch (JellyfinConnectionException $error) {
    $key = match ($error->reason) {
        'invalid_endpoint', 'invalid_link_url', 'invalid_api_key', 'api_key_required', 'authentication_failed',
        'invalid_server_identity', 'connection_failed', 'different_server', 'history_identity_unavailable',
        'history_busy', 'storage_failed', 'stale_connection', 'access_changed', 'environment_unavailable' => $error->reason,
        default => 'general',
    };
    $status = match ($key) {
        'stale_connection', 'different_server', 'history_identity_unavailable', 'history_busy', 'environment_unavailable' => 409,
        'access_changed' => 403,
        'connection_failed', 'authentication_failed', 'invalid_server_identity' => 502,
        'storage_failed', 'general' => 500,
        default => 422,
    };
    $fail($status, $key);
} catch (Throwable) {
    $fail(500, 'general');
}
