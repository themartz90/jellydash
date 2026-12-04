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

    public function testSidebarChooserDoesNotRedirectOtherScreens(): void
    {
        $base = ['ui_locale' => 'en', 'ui_language_choice_available' => true,
            'ui_language_choices' => ['en' => 'English', 'cs' => 'Čeština'], 'csrf_token' => 'token',
            'server_label' => '', 'app_version' => 'test', 'module_nav' => [],
            'layout' => ['page' => 'history', 'language_query' => 'range=30&p=2'], 'streams' => [[], []]];
        $history = $this->twig()->render('_sidebar.twig', $base);
        self::assertStringContainsString('name="return_page" value="history"', $history);
        self::assertStringContainsString('name="return_query" value="range=30&amp;p=2"', $history);
        $base['layout']['page'] = 'now-playing';
        $pilot = $this->twig()->render('_sidebar.twig', $base);
        self::assertStringContainsString('name="return_page" value="now-playing"', $pilot);
        self::assertStringContainsString('name="csrf_token" value="token"', $pilot);
        self::assertStringContainsString('data-nav-count>2</span>', $pilot);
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
