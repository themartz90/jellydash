<?php

declare(strict_types=1);

use Mk\Framework\Database;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinConnectionRepository;
use Mk\Framework\Jellyfin\JellyfinConnectionService;
use PHPUnit\Framework\TestCase;

final class JellyfinSetupWebTest extends TestCase
{
    public function testRevokedManagerAbortsTheGuardedWrite(): void
    {
        $previousAuth = getenv('AUTH_ENABLED');
        $previousSession = $_SESSION ?? [];
        putenv('AUTH_ENABLED=true');
        try {
            $db = Database::sqlite(':memory:');
            $db->ensureAuthSchema();
            $id = $db->addAuthUser('manager', 'synthetic-password', 'Manager', 2);
            $_SESSION = [];
            $auth = new \Mk\Framework\Authorization($db);
            self::assertTrue($auth->userLogin('manager', 'synthetic-password'));
            $repository = new JellyfinConnectionRepository($db);
            $service = new JellyfinConnectionService($repository, static function () use ($db, $id): string {
                $db->setUserRole('manager', 3);
                return 'synthetic-server';
            });
            try {
                $service->save('http://fixture.test', 'fixture-key', true, 0, '', \Mk\Framework\JellyfinConnectionWeb::beforeWrite($auth, $id));
                self::fail('Revoked manager must not save.');
            } catch (JellyfinConnectionException $error) {
                self::assertSame('access_changed', $error->reason);
            }
            self::assertNull($repository->read());
        } finally {
            $_SESSION = $previousSession;
            putenv($previousAuth === false ? 'AUTH_ENABLED' : 'AUTH_ENABLED=' . $previousAuth);
        }
    }

    public function testGuardedRecheckDoesNotInitializeSchemaAndAllowsOpenMode(): void
    {
        $previousAuth = getenv('AUTH_ENABLED');
        $previousSession = $_SESSION ?? [];
        try {
            putenv('AUTH_ENABLED=true');
            $db = Database::sqlite(':memory:');
            $db->ensureAuthSchema();
            $id = $db->addAuthUser('guard', 'synthetic-password', 'Guard', 2);
            $_SESSION = [];
            $auth = new \Mk\Framework\Authorization($db);
            self::assertTrue($auth->userLogin('guard', 'synthetic-password'));
            $repository = new JellyfinConnectionRepository($db);
            $queries = [];
            $db->getDibi()->onEvent[] = static function (\Dibi\Event $event) use (&$queries): void {
                $queries[] = (string) $event->sql;
            };
            $repository->change(\Mk\Framework\JellyfinConnectionWeb::beforeWrite($auth, $id));
            self::assertNotEmpty($queries);
            foreach ($queries as $query) {
                self::assertDoesNotMatchRegularExpression('/\\b(?:CREATE|ALTER|DROP)\\b/i', $query);
            }
            putenv('AUTH_ENABLED=false');
            $_SESSION = [];
            $repository->change(\Mk\Framework\JellyfinConnectionWeb::beforeWrite($auth, 0));
        } finally {
            $_SESSION = $previousSession;
            putenv($previousAuth === false ? 'AUTH_ENABLED' : 'AUTH_ENABLED=' . $previousAuth);
        }
    }

    public function testSignedInViewerCannotCallTheManagerApi(): void
    {
        $code = <<<'PHP'
            error_reporting(E_ERROR | E_PARSE);
            require $argv[1] . '/vendor/autoload.php';
            $db = Mk\Framework\Database::sqlite(':memory:');
            $db->ensureAuthSchema();
            Mk\Framework\Container::set('db', $db);
            $id = $db->addAuthUser('viewer', 'synthetic-password', 'Viewer', 3);
            $sessionId = 'setupfixture' . bin2hex(random_bytes(12));
            $directory = $argv[2];
            ini_set('session.save_path', $directory);
            session_id($sessionId);
            session_start();
            $_SESSION['auth_user'] = ['id' => $id, 'username' => 'viewer', 'name' => 'Viewer', 'role' => 3, 'auth_generation' => 0];
            $_SESSION['auth_login_time'] = time();
            $_SESSION['auth_last_activity'] = time();
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
            $_SERVER['REQUEST_URI'] = '/api/jellyfin-connection.php';
            $_SERVER['SERVER_PORT'] = '80';
            register_shutdown_function(static function () use ($directory, $sessionId): void {
                echo "\nSTATUS:", http_response_code();
                if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                @unlink($directory . '/sess_' . $sessionId);
            });
            require $argv[1] . '/public/api/' . $argv[3];
            PHP;
        $directory = sys_get_temp_dir() . '/jellydash-web-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $environment = array_replace(getenv(), ['AUTH_ENABLED' => 'true', 'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
            'DB_DRIVER' => 'sqlite3', 'DB_NAME' => ':memory:', 'JELLYFIN_URL' => '', 'JELLYFIN_API_TOKEN' => '',
            'JELLYFIN_API_KEY' => '', 'TRUSTED_PROXIES' => ' ']);
        foreach (['jellyfin-connection.php', 'jellyfin-servers.php'] as $entry) {
            $process = proc_open([PHP_BINARY, '-r', $code, ROOT_DIR, $directory, $entry], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, ROOT_DIR, $environment);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
            self::assertStringContainsString('STATUS:403', $output, $entry);
            self::assertStringNotContainsString('fixture-key', $output);
        }
        rmdir($directory);
    }
}
