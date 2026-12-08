<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinConnection;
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
$present = static function (JellyfinConnection $connection): array {
    $data = $connection->managementData();
    return ['id' => $data['id'], 'name' => $data['name'] ?? '', 'url' => $data['endpoint'],
        'linkUrl' => $data['link_url'] ?? '', 'verifyTls' => $data['verify_tls'], 'hasSecret' => $data['has_api_key'],
        'enabled' => $data['enabled'] ?? true, 'revision' => $data['revision']];
};
try {
    $auth = new Authorization();
    if (!$auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
        $fail(403, 'permission');
        return;
    }
    $actor = (int) ($auth->verifiedUser()['id'] ?? 0);
    $beforeWrite = JellyfinConnectionWeb::beforeWrite($auth, $actor);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        $fail(405, 'method');
        return;
    }
    if ($method === 'POST' && !Csrf::validateHeader()) {
        $fail(419, 'csrf');
        return;
    }
    $service = JellyfinConnectionWeb::service();
    if ($method === 'GET') {
        $servers = array_values(array_filter($service->connections(), static fn (JellyfinConnection $c): bool => $c->id !== JellyfinConnection::PRIMARY_ID));
        echo json_encode(['ok' => true, 'servers' => array_map($present, $servers)], JSON_THROW_ON_ERROR);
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
    if (!is_array($input) || array_is_list($input) || !in_array($input['action'] ?? null, ['test','save','disable'], true)
        || !is_int($input['revision'] ?? null) || $input['revision'] < 0 || $input['revision'] > 9007199254740991
        || !array_key_exists('id', $input) || ($input['id'] !== null && (!is_string($input['id']) || preg_match('/^[a-f0-9]{32}$/D', $input['id']) !== 1))) {
        $fail(422, 'request');
        return;
    }
    $action = $input['action'];
    if ($action === 'disable') {
        if ($input['id'] === null) {
            $fail(422, 'request');
            return;
        }
        $service->disableSecondary($input['id'], $input['revision'], $beforeWrite);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        return;
    }
    if (!is_string($input['url'] ?? null) || !is_string($input['linkUrl'] ?? null)
        || !is_string($input['secret'] ?? null) || !is_bool($input['verifyTls'] ?? null)
        || !is_string($input['name'] ?? null) || !is_bool($input['enabled'] ?? null)) {
        $fail(422, 'request');
        return;
    }
    if ($action === 'test') {
        $test = $service->testSecondary($input['id'], $input['url'], $input['secret'], $input['verifyTls'], $input['revision'], $input['linkUrl']);
        $beforeWrite();
        echo json_encode(['ok' => true, 'name' => $test['serverName']], JSON_THROW_ON_ERROR);
        return;
    }
    $connection = $service->saveSecondary($input['id'], $input['name'], $input['url'], $input['secret'], $input['verifyTls'],
        $input['revision'], $input['linkUrl'], $input['enabled'], $beforeWrite);
    echo json_encode(['ok' => true, 'server' => $present($connection)], JSON_THROW_ON_ERROR);
} catch (JsonException) {
    $fail(400, 'request');
} catch (JellyfinConnectionException $error) {
    [$status, $key] = JellyfinConnectionWeb::failure($error->reason);
    $fail($status, $key);
} catch (Throwable) {
    $fail(500, 'general');
}
