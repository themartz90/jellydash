<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class OnboardingAndAccountsTemplateTest extends TestCase
{
    private function twig(string $locale = 'en'): Environment
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        return $twig;
    }

    public function testSetupAccessStepAndLoginClaimFormRenderCleanly(): void
    {
        $fixture = [
            'url' => 'http://fixture.test',
            'linkUrl' => '',
            'verifyTls' => true,
            'hasSecret' => true,
            'source' => 'database',
            'revision' => 1,
            'canRestoreEnvironment' => false,
        ];
        $twig = $this->twig();

        $step1 = $twig->render('jellyfin/setup.twig', [
            'ui_locale' => 'en',
            'asset_revision' => 'test',
            'csrf_token' => 'csrf',
            'jellyfin_connection' => $fixture,
            'setup_step' => 'jellyfin',
            'setup_show_steps' => true,
            'setup_next_url' => '/setup?step=access',
        ]);
        self::assertStringContainsString('data-next-url="/setup?step=access"', $step1);
        self::assertStringContainsString('onboarding-steps', $step1);

        $step2 = $twig->render('jellyfin/setup.twig', [
            'ui_locale' => 'en',
            'asset_revision' => 'test',
            'csrf_token' => 'csrf',
            'jellyfin_connection' => $fixture,
            'setup_step' => 'access',
            'setup_show_steps' => true,
        ]);
        self::assertStringContainsString('action="?req=onboarding-owner"', $step2);
        self::assertStringContainsString('href="/now-playing"', $step2);

        $loginClaim = $twig->render('login.twig', [
            'ui_locale' => 'en',
            'asset_revision' => 'test',
            'csrf_token' => 'csrf',
            'layout' => ['title' => 'Login'],
            'no_users' => true,
            'error_msg' => null,
            'seerr_request' => null,
            'playback_server' => null,
            'ui_language_options' => [],
            'ui_language_choice_available' => false,
            'language_picker_return_page' => 'login',
            'language_return_query' => '',
            'vapid_public_key' => '',
            'push_enabled' => false,
            'push_enrollment_allowed' => false,
            'auth_enabled' => true,
            'seerr_enabled' => false,
        ]);
        self::assertStringContainsString('action="?auth=claim-owner"', $loginClaim);
        self::assertStringNotContainsString('action="?auth=login"', $loginClaim);
    }

    public function testAccountsPanelSeparatesOwnerControlsFromRegularUserPassword(): void
    {
        $twig = $this->twig();

        $ownerHtml = $twig->render('settings/_accounts.twig', [
            'csrf_token' => 'csrf',
            'can_manage_accounts' => true,
            'can_change_own_password' => true,
            'auth_enabled_effective' => true,
            'auth_env_enforced' => false,
            'current_account' => ['id' => 1, 'username' => 'owner', 'name' => 'Owner', 'role' => 1],
            'accounts_list' => [
                ['id' => 1, 'username' => 'owner', 'name' => 'Owner', 'role' => 1, 'remembered_devices' => 1],
                ['id' => 2, 'username' => 'maya', 'name' => 'Maya', 'role' => 3, 'remembered_devices' => 2],
            ],
            'accounts_has_owner' => true,
            'account_notice' => '',
            'account_error' => '',
        ]);
        self::assertStringContainsString('id="settings-accounts"', $ownerHtml);
        self::assertStringContainsString('id="settings-accounts-list"', $ownerHtml);
        self::assertStringContainsString('id="settings-password"', $ownerHtml);
        self::assertStringContainsString('@maya', $ownerHtml);

        $userHtml = $twig->render('settings/_accounts.twig', [
            'csrf_token' => 'csrf',
            'can_manage_accounts' => false,
            'can_change_own_password' => true,
            'auth_enabled_effective' => true,
            'auth_env_enforced' => false,
            'current_account' => ['id' => 2, 'username' => 'maya', 'name' => 'Maya', 'role' => 3],
            'accounts_list' => [],
            'accounts_has_owner' => false,
            'account_notice' => '',
            'account_error' => '',
        ]);
        self::assertStringNotContainsString('id="settings-accounts"', $userHtml);
        self::assertStringNotContainsString('id="settings-accounts-list"', $userHtml);
        self::assertStringContainsString('id="settings-password"', $userHtml);
    }
}
