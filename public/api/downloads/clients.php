<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Mk\Framework\Authorization;
use Mk\Framework\Csrf;
use Mk\Framework\Downloads\DownloadAccess;
use Mk\Framework\Downloads\ManagementService;
use Mk\Framework\Downloads\ProviderException;
use Mk\Framework\Downloads\Providers;
use Mk\Framework\Downloads\TestReceipts;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Integrations\ConnectionInput;
use Mk\Framework\Integrations\ConnectionRepository;
use Mk\Framework\Log;

define('ROOT_DIR', dirname(__DIR__, 3));
require_once ROOT_DIR . '/utils/@constants.php';
require_once ROOT_DIR . '/vendor/autoload.php';
Dotenv::createImmutable(ROOT_DIR)->safeLoad();
include_once ROOT_DIR . '/utils/@settings.php';
include_once ROOT_DIR . '/utils/@api-guard.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
$translator = LocalePreference::apiTranslator();
$text = static fn (string $key, string $fallback): string => $translator->textOr('downloads.' . $key, $fallback);
$invalid = static function (string $message) use ($translator): string {
    $key = match ($message) {
        'Wait a minute before testing another connection.' => 'api_test_limit',
        'Expected a client request object.' => 'api_request_object',
        'Test the connection before saving these changes.' => 'api_test_required',
        'Invalid client enabled setting.' => 'api_invalid_enabled',
        'Unknown client action.' => 'api_unknown_action',
        'Enter the client credential.' => 'api_credential_required',
        'Enter the credential again when changing the URL or username.' => 'api_credential_change',
        'Invalid client identity or revision. Reload the client list.' => 'api_invalid_identity_revision',
        'This client changed in another session. Reload the client list.' => 'api_stale_client',
        'Unsupported download client.' => 'api_unsupported_client',
        'The connection changed. Reload it and try again.' => 'api_stale_connection',
        'A maximum of 10 download clients is supported.' => 'api_maximum_clients',
        'The connection provider cannot be changed.' => 'api_fixed_provider',
        'A connection for this client already exists.' => 'api_duplicate_connection',
        'A valid client credential is required.' => 'api_credential_invalid',
        'Enter the client credential for this endpoint.' => 'api_endpoint_credential',
        'Another saved connection already uses the environment client. Change or remove it before using environment settings.' => 'api_environment_duplicate',
        'The connection identity is invalid.' => 'api_identity_invalid',
        'The download client provider is invalid.' => 'api_provider_invalid',
        'The connection name is invalid.' => 'api_name_invalid',
        'The connection URL is invalid.' => 'api_url_invalid',
        'The client username is too long.' => 'api_username_long',
        'The download filter mode is invalid.' => 'api_filter_mode_invalid',
        'This client does not support tag filters.' => 'api_no_tag_filters',
        'Select at least one category or tag.' => 'api_selection_required',
        'Too many download filter values were supplied.' => 'api_too_many_filters',
        'A download filter value is invalid.' => 'api_filter_value_invalid',
        'Choose a supported client. An existing client type cannot be changed.' => 'api_choose_provider',
        'Enter a client name between 1 and 80 characters.' => 'api_name_length',
        'Choose all downloads or selected categories and tags.' => 'api_filter_selection',
        'This client does not support tags.' => 'api_tags_unsupported',
        'Select a category or tag, or choose all downloads.' => 'api_filter_selection_required',
        'Invalid client setting.' => 'api_setting_invalid',
        'Enter a valid HTTP or HTTPS client URL.' => 'api_invalid_http_url',
        'Use an HTTP or HTTPS URL without credentials, a query, or a fragment.' => 'api_url_credentials',
        'Enter a valid client hostname.' => 'api_hostname_invalid',
        'The client URL contains an invalid base path.' => 'api_path_invalid',
        'Enter a valid client port.' => 'api_port_invalid',
        'The client secret is too long.' => 'api_secret_long',
        'Use at most 50 category or tag names.' => 'api_too_many_categories',
        'A category or tag name is invalid.' => 'api_invalid_category',
        default => null,
    };
    if ($key !== null) {
        return $translator->textOr('downloads.' . $key, $message);
    }
    if (preg_match('/^Enter a valid (.+) username\.$/D', $message, $match) === 1 && in_array($match[1], Providers::NAMES, true)) {
        return $translator->textOr('downloads.api_username_invalid', $message, ['provider' => $match[1]]);
    }
    if (preg_match('/^Invalid or missing client field: ([a-z_]+)\.$/D', $message, $match) === 1) {
        return $translator->textOr('downloads.api_field_invalid', $message, ['field' => $match[1]]);
    }
    return $message;
};

try {
    $authorization = new Authorization();
    if (!DownloadAccess::canManage($authorization)) {
        http_response_code(403);
        echo json_encode(['error' => $text('api_permission', 'You do not have permission to manage download clients.')]);
        return;
    }
    $actor = (int) ($authorization->verifiedUser()['id'] ?? 0);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        echo json_encode(['error' => $text('method_not_allowed', 'Method not allowed.')]);
        return;
    }
    $connections = new ConnectionRepository();
    if ($method === 'GET') {
        session_write_close();
        echo json_encode(['clients' => array_map(static fn ($client): array => $client->managementData(), $connections->all())], JSON_THROW_ON_ERROR);
        return;
    }
    if (!Csrf::validateHeader()) {
        http_response_code(419);
        echo json_encode(['error' => $text('api_csrf_expired', 'Your session token expired. Refresh the page and try again.')]);
        return;
    }
    $stream = fopen('php://input', 'rb');
    if ($stream === false) {
        throw new \RuntimeException('Could not read the client request.');
    }
    try {
        $raw = stream_get_contents($stream, 32769);
    } finally {
        fclose($stream);
    }
    if (!is_string($raw)) {
        throw new \RuntimeException('Could not read the client request.');
    }
    if (strlen($raw) > 32768) {
        throw new \LengthException('Client request is too large.');
    }
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new \InvalidArgumentException('Expected a client request object.');
    }
    $action = $input['action'] ?? null;
    $service = new ManagementService($connections);
    if ($action === 'test') {
        TestReceipts::reserve($_SESSION, time());
        $prepared = $service->prepare($input);
        session_write_close();
        $result = Providers::get($prepared['connection']->provider)->testConnection($prepared['connection'], $prepared['credentials']);
        session_start();
        $currentAuthorization = new Authorization();
        if (!DownloadAccess::canManage($currentAuthorization) || (int) ($currentAuthorization->verifiedUser()['id'] ?? 0) !== $actor) {
            http_response_code(403);
            echo json_encode(['error' => $text('api_access_changed', 'Your access changed. Refresh the page before saving this connection.')]);
            return;
        }
        $receipt = TestReceipts::issue($_SESSION, $prepared['connection'], $prepared['credentials'], $actor, time());
        session_write_close();
        echo json_encode(['ok' => true, 'receipt' => $receipt] + $result, JSON_THROW_ON_ERROR);
        return;
    }
    if ($action === 'save') {
        $prepared = $service->prepare($input);
        if ($prepared['test_required'] && (!is_string($input['receipt'] ?? null)
            || !TestReceipts::consume($_SESSION, $input['receipt'], $prepared['connection'], $prepared['credentials'], $actor, time()))) {
            throw new \InvalidArgumentException('Test the connection before saving these changes.');
        }
        $saved = $connections->save($prepared['connection'], $prepared['secret'], $prepared['existing']?->revision);
        session_write_close();
        echo json_encode(['ok' => true, 'client' => $saved->managementData()], JSON_THROW_ON_ERROR);
        return;
    }
    if ($action === 'toggle') {
        $existing = $service->existing($input);
        if (!is_bool($input['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Invalid client enabled setting.');
        }
        $data = $existing->managementData();
        $data['enabled'] = $input['enabled'];
        $saved = $connections->save(ConnectionInput::parse($data, $existing), null, $existing->revision);
        session_write_close();
        echo json_encode(['ok' => true, 'client' => $saved->managementData()], JSON_THROW_ON_ERROR);
        return;
    }
    if ($action === 'remove') {
        $existing = $service->existing($input);
        $connections->delete($existing->id, $existing->revision);
        session_write_close();
        echo json_encode(['ok' => true]);
        return;
    }
    throw new \InvalidArgumentException('Unknown client action.');
} catch (\OverflowException $error) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(['error' => $invalid($error->getMessage())]);
} catch (\LengthException $error) {
    http_response_code(413);
    echo json_encode(['error' => $text('api_request_large', 'Client request is too large.')]);
} catch (\JsonException $error) {
    http_response_code(400);
    echo json_encode(['error' => $text('api_bad_json', 'Invalid client request.')]);
} catch (\InvalidArgumentException $error) {
    http_response_code(422);
    echo json_encode(['error' => $invalid($error->getMessage())]);
} catch (\DomainException $error) {
    http_response_code(409);
    echo json_encode(['error' => $invalid($error->getMessage())]);
} catch (ProviderException $error) {
    http_response_code(502);
    echo json_encode(['error' => $error->messageFor($translator)]);
} catch (\Throwable $error) {
    http_response_code(500);
    Log::logException(new \RuntimeException('Download client management failed. Check the application database.'));
    echo json_encode(['error' => $text('api_save_error', 'Could not save the client. Check the application database.')]);
}
