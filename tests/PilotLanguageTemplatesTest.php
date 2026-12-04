<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class PilotLanguageTemplatesTest extends TestCase
{
    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', static fn (string $key): string => match ($key) {
            'login.invalid_credentials' => 'Nesprávné heslo.',
            'navigation.language' => 'Jazyk',
            'navigation.apply_language' => 'Změnit jazyk',
            default => '[' . $key . ']',
        }));
        $twig->addFunction(new TwigFunction('locale_number', static fn (int|float $value): string => (string) $value));
        return $twig;
    }

    public function testLoginKeepsRequestContextInSeparateLanguageForm(): void
    {
        $html = $this->twig()->render('login.twig', [
            'ui_locale' => 'cs', 'ui_language_choice_available' => true,
            'ui_language_choices' => ['en' => 'English', 'cs' => 'Čeština'],
            'csrf_token' => 'token', 'seerr_request' => 42, 'asset_revision' => 'test',
            'no_users' => false, 'error_msg' => 'Invalid username or password.',
        ]);
        self::assertStringContainsString('Nesprávné heslo.', $html);
        self::assertStringContainsString('action="?req=language"', $html);
        self::assertStringContainsString('name="return_page" value="login"', $html);
        self::assertSame(2, substr_count($html, 'name="seerr_request" value="42"'));
        self::assertSame(2, substr_count($html, 'name="csrf_token" value="token"'));
        self::assertStringContainsString('value="cs" selected', $html);
        self::assertStringContainsString('Čeština', $html);
        self::assertSame(2, substr_count($html, '</form>'));
    }

    public function testSidebarKeepsNavigationAndControlsWithoutALanguagePicker(): void
    {
        $base = ['ui_locale' => 'en', 'ui_language_choice_available' => true,
            'ui_language_choices' => ['en' => 'English', 'cs' => 'Čeština'], 'csrf_token' => 'token',
            'server_label' => '', 'app_version' => 'test', 'module_nav' => [],
            'downloads_configured' => true, 'seerr_enabled' => true, 'push_enabled' => true,
            'push_enrollment_allowed' => true, 'vapid_public_key' => 'fixture', 'streams' => [[], []]];
        $twig = $this->twig();
        foreach (['now-playing', 'settings', 'history', 'libraries', 'statistics', 'statistics-recap', 'server-activity', 'jellyseerr', 'downloads', 'module-example'] as $page) {
            $sidebar = $twig->render('_sidebar.twig', $base + [
                'layout' => ['page' => $page, 'user' => ['name' => 'Fixture'], 'language_query' => 'range=30&p=2'],
            ]);
            self::assertStringNotContainsString('action="?req=language"', $sidebar, $page);
            self::assertStringNotContainsString('name="language"', $sidebar, $page);
            self::assertStringContainsString('href="/settings"', $sidebar);
            self::assertStringContainsString('href="/downloads"', $sidebar);
            self::assertStringContainsString('href="/jellyseerr"', $sidebar);
            self::assertStringContainsString('data-nav-count>2</span>', $sidebar);
            self::assertStringContainsString('data-update-status', $sidebar);
            self::assertStringContainsString('data-push-toggle', $sidebar);
            self::assertStringContainsString('action="?auth=logout"', $sidebar);
            self::assertStringContainsString('name="csrf_token" value="token"', $sidebar);
        }

        $anonymous = $twig->render('_sidebar.twig', $base + ['layout' => ['page' => 'settings']]);
        self::assertStringNotContainsString('action="?req=language"', $anonymous);
        self::assertStringNotContainsString('action="?auth=logout"', $anonymous);
    }
    public function testCzechCatalogRendersLoginAndKeepsUnknownErrorsEscaped(): void
    {
        $translator = new \Mk\Framework\I18n\Translator(
            new \Mk\Framework\I18n\Catalog(ROOT_DIR . '/locales'), 'cs', 'Europe/Prague'
        );
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $html = $twig->render('login.twig', [
            'ui_locale' => 'cs', 'ui_language_choice_available' => true,
            'ui_language_choices' => ['en' => 'English', 'cs' => 'Čeština'],
            'csrf_token' => 'token', 'seerr_request' => null, 'asset_revision' => 'test',
            'no_users' => false, 'error_msg' => '<unexpected>',
        ]);
        self::assertStringContainsString($translator->text('login.submit'), $html);
        self::assertStringContainsString($translator->text('login.remember'), $html);
        self::assertStringContainsString('&lt;unexpected&gt;', $html);
        self::assertStringNotContainsString('<unexpected>', $html);
    }

}
