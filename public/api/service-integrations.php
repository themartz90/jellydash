<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Integrations\ServiceConfigException;
use Mk\Framework\JellyfinConnectionWeb;
use Mk\Framework\Jellyseerr\SeerrConfigService;
use Mk\Framework\Notifications\NotificationChannelConfigService;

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
    echo json_encode(['error' => $translator->text('settings.integration_api_' . $key)], JSON_THROW_ON_ERROR);
};

$mapFailure = static function (string $reason): array {
    return match ($reason) {
        'invalid_url' => [422, 'invalid_url'],
        'invalid_topic' => [422, 'invalid_topic'],
        'invalid_secret' => [422, 'invalid_secret'],
        'secret_required' => [422, 'secret_required'],
        'invalid_input', 'invalid_channel' => [422, 'invalid_input'],
        'conflict' => [409, 'conflict'],
        'authentication_failed' => [422, 'auth_failed'],
        'unreachable' => [502, 'unreachable'],
        'delivery_failed' => [502, 'delivery_failed'],
        default => [500, 'general'],
    };
};

try {
    $auth = new Authorization();
    if (!$auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
        $fail(403, 'permission');
        return;
    }
    $actor = (int) ($auth->verifiedUser()['id'] ?? 0);
    $beforeWrite = static function () use ($auth, $actor): void {
        try {
            JellyfinConnectionWeb::beforeWrite($auth, $actor)();
        } catch (\Throwable $e) {
            throw new ServiceConfigException('permission', previous: $e);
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
    if ($stream === false) {
        throw new RuntimeException('Request input unavailable.');
    }
    $raw = stream_get_contents($stream, 16385);
    fclose($stream);
    if (!is_string($raw) || strlen($raw) > 16384) {
        $fail(413, 'request');
        return;
    }

    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)
        || !is_string($input['target'] ?? null)
        || !is_string($input['action'] ?? null)
        || !is_int($input['revision'] ?? null)
        || $input['revision'] < 0
        || $input['revision'] > 9007199254740991) {
        $fail(422, 'request');
        return;
    }

    $target = $input['target'];
    $action = $input['action'];
    $revision = $input['revision'];

    if ($target === 'seerr') {
        if (!in_array($action, ['test', 'save', 'remove'], true)) {
            $fail(422, 'request');
            return;
        }
        $service = new SeerrConfigService();
        if ($action === 'remove') {
            $seerr = $service->remove($revision, $beforeWrite);
            echo json_encode(['ok' => true, 'seerr' => $seerr], JSON_THROW_ON_ERROR);
            return;
        }
        if (!is_string($input['url'] ?? null) || !is_string($input['secret'] ?? null) || !is_bool($input['verifySsl'] ?? null)) {
            $fail(422, 'request');
            return;
        }
        if ($action === 'test') {
            $result = $service->test($input['url'], $input['secret'], $input['verifySsl'], $revision);
            echo json_encode(['ok' => true, 'version' => $result['version']], JSON_THROW_ON_ERROR);
            return;
        }
        $enabled = is_bool($input['enabled'] ?? null) ? $input['enabled'] : true;
        $seerr = $service->save($enabled, $input['url'], $input['secret'], $input['verifySsl'], $revision, $beforeWrite);
        echo json_encode(['ok' => true, 'seerr' => $seerr], JSON_THROW_ON_ERROR);
        return;
    }

    if ($target === 'app_url') {
        if (!in_array($action, ['save', 'remove'], true)) {
            $fail(422, 'request');
            return;
        }
        $service = new NotificationChannelConfigService();
        if ($action === 'remove') {
            $appUrl = $service->removeAppUrl($revision, $beforeWrite);
            echo json_encode(['ok' => true, 'app_url' => $appUrl], JSON_THROW_ON_ERROR);
            return;
        }
        if (!is_string($input['url'] ?? null)) {
            $fail(422, 'request');
            return;
        }
        $appUrl = $service->saveAppUrl($input['url'], $revision, $beforeWrite);
        echo json_encode(['ok' => true, 'app_url' => $appUrl], JSON_THROW_ON_ERROR);
        return;
    }

    if (in_array($target, NotificationChannelConfigService::CHANNELS, true)) {
        if (!in_array($action, ['test', 'save', 'remove'], true)) {
            $fail(422, 'request');
            return;
        }
        $service = new NotificationChannelConfigService();
        if ($action === 'remove') {
            $channel = $service->removeChannel($target, $revision, $beforeWrite);
            $all = $service->presentAll();
            echo json_encode(['ok' => true, 'channel' => $channel, 'active_count' => $all['active_count']], JSON_THROW_ON_ERROR);
            return;
        }
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $secret = is_string($input['secret'] ?? null) ? $input['secret'] : '';
        $clearSecret = is_bool($input['clearSecret'] ?? null) ? $input['clearSecret'] : false;
        if ($action === 'test') {
            $service->testChannel($target, $fields, $secret, $clearSecret, $revision);
            echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
            return;
        }
        $enabled = is_bool($input['enabled'] ?? null) ? $input['enabled'] : true;
        $channel = $service->saveChannel($target, $enabled, $fields, $secret, $clearSecret, $revision, $beforeWrite);
        $all = $service->presentAll();
        echo json_encode(['ok' => true, 'channel' => $channel, 'active_count' => $all['active_count']], JSON_THROW_ON_ERROR);
        return;
    }

    $fail(422, 'request');
} catch (JsonException) {
    $fail(400, 'request');
} catch (ServiceConfigException $error) {
    if ($error->reason === 'permission') {
        $fail(403, 'permission');
        return;
    }
    [$status, $key] = $mapFailure($error->reason);
    $fail($status, $key);
} catch (Throwable) {
    $fail(500, 'general');
}
