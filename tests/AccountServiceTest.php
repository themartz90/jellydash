<?php

declare(strict_types=1);

use Mk\Framework\AccountException;
use Mk\Framework\AccountService;
use Mk\Framework\AppSettings;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Container;
use Mk\Framework\RememberTokenRepository;
use PHPUnit\Framework\TestCase;

final class AccountServiceTest extends TestCase
{
    private ?string $previousAuth = null;

    protected function setUp(): void
    {
        $this->previousAuth = getenv('AUTH_ENABLED') === false ? null : (string) getenv('AUTH_ENABLED');
        $this->setEnvAuth('false');
        AppSettings::clearCache();
        AppSettings::set(AuthMode::SETTING_KEY, null);
        $db = Container::db();
        $db->ensureAuthSchema();
        $dibi = $db->getDibi();
        $dibi->delete('auth_remember_tokens')->execute();
        $dibi->delete('users')->execute();
    }

    protected function tearDown(): void
    {
        $db = Container::db();
        $dibi = $db->getDibi();
        $dibi->delete('auth_remember_tokens')->execute();
        $dibi->delete('users')->execute();
        AppSettings::set(AuthMode::SETTING_KEY, null);
        AppSettings::clearCache();
        if ($this->previousAuth === null) {
            putenv('AUTH_ENABLED');
            unset($_ENV['AUTH_ENABLED'], $_SERVER['AUTH_ENABLED']);
        } else {
            $this->setEnvAuth($this->previousAuth);
        }
    }

    private function setEnvAuth(string $value): void
    {
        putenv('AUTH_ENABLED=' . $value);
        $_ENV['AUTH_ENABLED'] = $value;
        $_SERVER['AUTH_ENABLED'] = $value;
    }

    public function testAuthModeRespectsEnvTrueHardFloorAndDatabaseToggle(): void
    {
        $this->assertFalse(AuthMode::isEnabled());
        $this->assertFalse(AuthMode::envEnforcesLogin());

        AppSettings::set(AuthMode::SETTING_KEY, '1');
        $this->assertTrue(AuthMode::isEnabled());
        $this->assertTrue(AuthMode::isBrowserManaged());

        AppSettings::set(AuthMode::SETTING_KEY, '0');
        $this->assertFalse(AuthMode::isEnabled());

        $this->setEnvAuth('true');
        $this->assertTrue(AuthMode::isEnabled());
        $this->assertTrue(AuthMode::envEnforcesLogin());
        $this->assertFalse(AuthMode::isBrowserManaged());
    }

    public function testClaimFirstOwnerIsOneTimeAndEnablesLogin(): void
    {
        $service = new AccountService();
        $this->assertFalse($service->hasAnyUsers());

        $owner = $service->claimFirstOwner('Martin', 'strong-pass-1', 'Martin', enableAuth: true);
        $this->assertSame('martin', $owner['username']);
        $this->assertSame(Authorization::ROLE_OWNER, $owner['role']);
        $this->assertTrue($service->hasAnyUsers());
        $this->assertTrue($service->hasAnyOwner());
        $this->assertTrue(AuthMode::isEnabled());

        try {
            $service->claimFirstOwner('second', 'strong-pass-2', 'Second', enableAuth: true);
            self::fail('Second claim must fail.');
        } catch (AccountException $error) {
            $this->assertSame('already_claimed', $error->reason);
            $this->assertSame(409, $error->statusCode);
        }
    }

    public function testFullAccountLifecycleProtectsLastOwnerAndRevokesTokens(): void
    {
        $service = new AccountService();
        $owner = $service->claimFirstOwner('owner', 'owner-pass-1', 'Owner', enableAuth: true);
        $member = $service->createAccount('maya', 'maya-pass-1', 'Maya', Authorization::ROLE_USER);

        // Duplicate username rejected.
        try {
            $service->createAccount('MAYA', 'another-pass-1', 'Dup', Authorization::ROLE_USER);
            self::fail('Duplicate username should fail.');
        } catch (AccountException $error) {
            $this->assertSame('duplicate_username', $error->reason);
        }

        // Cannot demote or delete the last owner.
        try {
            $service->updateRole($owner['id'], Authorization::ROLE_ADMIN);
            self::fail('Last owner demotion should fail.');
        } catch (AccountException $error) {
            $this->assertSame('last_owner', $error->reason);
        }
        try {
            $service->deleteAccount($owner['id']);
            self::fail('Last owner delete should fail.');
        } catch (AccountException $error) {
            $this->assertSame('last_owner', $error->reason);
        }

        // Remembered device count + password reset revokes tokens and bumps auth_generation.
        $tokens = new RememberTokenRepository();
        $tokens->issue($member['id'], time(), 86400);
        $list = $service->listAccounts();
        $byName = array_column($list, null, 'username');
        $this->assertSame(1, $byName['maya']['remembered_devices']);

        $genAfterReset = $service->resetPassword($member['id'], 'maya-new-pass');
        $this->assertSame(1, $genAfterReset);
        $afterList = array_column($service->listAccounts(), null, 'username');
        $this->assertSame(0, $afterList['maya']['remembered_devices']);

        // Self password change rejects wrong current password, succeeds with right password.
        try {
            $service->changeOwnPassword($member['id'], 'wrong-pass', 'maya-final-pass');
            self::fail('Wrong current password should fail.');
        } catch (AccountException $error) {
            $this->assertSame('wrong_password', $error->reason);
        }
        $genAfterChange = $service->changeOwnPassword($member['id'], 'maya-new-pass', 'maya-final-pass');
        $this->assertSame(2, $genAfterChange);

        // Role update + revoke sessions + delete.
        $genAfterRole = $service->updateRole($member['id'], Authorization::ROLE_ADMIN, $owner['id']);
        $this->assertSame(3, $genAfterRole);
        $genAfterRevoke = $service->revokeSessions($member['id']);
        $this->assertSame(4, $genAfterRevoke);

        // Disable login requires valid password and respects AUTH_ENABLED=true lock.
        try {
            $service->setLoginEnabled(false, $owner['id'], 'wrong-owner-pass');
            self::fail('Disabling login with wrong password must fail.');
        } catch (AccountException $error) {
            $this->assertSame('wrong_password', $error->reason);
        }
        $service->setLoginEnabled(false, $owner['id'], 'owner-pass-1');
        $this->assertFalse(AuthMode::isEnabled());

        $service->setLoginEnabled(true);
        $this->assertTrue(AuthMode::isEnabled());

        $this->setEnvAuth('true');
        try {
            $service->setLoginEnabled(false, $owner['id'], 'owner-pass-1');
            self::fail('Env-locked login must not be disabled.');
        } catch (AccountException $error) {
            $this->assertSame('env_locked', $error->reason);
        }

        // Delete self blocked; deleting member succeeds.
        try {
            $service->deleteAccount($owner['id'], $owner['id']);
            self::fail('Self delete must fail.');
        } catch (AccountException $error) {
            $this->assertSame('cannot_delete_self', $error->reason);
        }
        $service->deleteAccount($member['id'], $owner['id']);
        $this->assertCount(1, $service->listAccounts());
    }
}
