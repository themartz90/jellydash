<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Container;
use PHPUnit\Framework\TestCase;

final class SessionControlsAuthorizationTest extends TestCase
{
    private ?string $previousAuth = null;

    protected function setUp(): void
    {
        $this->previousAuth = getenv('AUTH_ENABLED') === false ? null : (string) getenv('AUTH_ENABLED');
        AppSettings::clearCache();
        AppSettings::set(AppSettings::sessionControlsKey(false), null);
        AppSettings::set(AppSettings::sessionControlsKey(true), null);
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        AppSettings::set(AppSettings::sessionControlsKey(false), null);
        AppSettings::set(AppSettings::sessionControlsKey(true), null);
        AppSettings::clearCache();
        $_SESSION = [];
        if ($this->previousAuth === null) {
            putenv('AUTH_ENABLED');
            unset($_ENV['AUTH_ENABLED'], $_SERVER['AUTH_ENABLED']);
        } else {
            putenv('AUTH_ENABLED=' . $this->previousAuth);
            $_ENV['AUTH_ENABLED'] = $this->previousAuth;
            $_SERVER['AUTH_ENABLED'] = $this->previousAuth;
        }
    }

    private function setAuthEnabled(bool $enabled): void
    {
        $value = $enabled ? 'true' : 'false';
        putenv('AUTH_ENABLED=' . $value);
        $_ENV['AUTH_ENABLED'] = $value;
        $_SERVER['AUTH_ENABLED'] = $value;
    }

    private function seedSessionForRole(int $role): void
    {
        $db = Container::db();
        $db->ensureAuthSchema();
        $username = 'sc_test_role_' . $role . '_' . bin2hex(random_bytes(3));
        $db->getDibi()->insert('users', [
            'username' => $username,
            'name' => 'Test ' . $role,
            'password' => password_hash('password-123', PASSWORD_DEFAULT),
            'role' => $role,
            'auth_generation' => 0,
        ])->execute();
        $id = (int) $db->getDibi()->getInsertId();
        $now = time();
        $_SESSION = [
            'auth_user' => [
                'id' => $id,
                'username' => $username,
                'name' => 'Test ' . $role,
                'role' => $role,
                'auth_generation' => 0,
            ],
            'auth_login_time' => $now,
            'auth_last_activity' => $now,
        ];
    }

    public function testDefaultsOffInBothOpenAndAuthenticatedModesAndStoresSeparately(): void
    {
        $this->assertFalse(AppSettings::sessionControls(false));
        $this->assertFalse(AppSettings::sessionControls(true));

        AppSettings::set(AppSettings::sessionControlsKey(false), '1');
        $this->assertTrue(AppSettings::sessionControls(false));
        $this->assertFalse(AppSettings::sessionControls(true));

        AppSettings::set(AppSettings::sessionControlsKey(true), '1');
        AppSettings::set(AppSettings::sessionControlsKey(false), '0');
        $this->assertFalse(AppSettings::sessionControls(false));
        $this->assertTrue(AppSettings::sessionControls(true));
    }

    public function testOpenModeRespectsSeparateOptInToggle(): void
    {
        $this->setAuthEnabled(false);
        $auth = new Authorization();

        $this->assertTrue($auth->canConfigureSessionControls());
        $this->assertFalse($auth->canControlSessions());

        AppSettings::set(AppSettings::sessionControlsKey(false), '1');
        $this->assertTrue($auth->canControlSessions());
    }

    public function testAuthenticatedModeRestrictsConfigurationAndControlStrictlyToOwners(): void
    {
        $this->setAuthEnabled(true);
        AppSettings::set(AppSettings::sessionControlsKey(true), '1');

        foreach ([Authorization::ROLE_OWNER, Authorization::ROLE_ADMIN, Authorization::ROLE_USER, Authorization::ROLE_GUEST] as $role) {
            $this->seedSessionForRole($role);
            $auth = new Authorization();

            if ($role === Authorization::ROLE_OWNER) {
                $this->assertTrue($auth->canConfigureSessionControls(), 'Owner can configure session controls');
                $this->assertTrue($auth->canControlSessions(), 'Owner can control sessions when enabled');
            } else {
                $this->assertFalse($auth->canConfigureSessionControls(), "Role {$role} cannot configure session controls");
                $this->assertFalse($auth->canControlSessions(), "Role {$role} cannot control sessions");
            }
        }
    }
}
