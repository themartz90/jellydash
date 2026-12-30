<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class ArrsLocaleTemplateTest extends TestCase
{
    public function testArrsTemplatesRenderInEnglishAndCzechWithNoMissingKeys(): void
    {
        $catalog = new Catalog(ROOT_DIR . '/locales');
        foreach (['en', 'cs', 'de'] as $locale) {
            $translator = new Translator($catalog, $locale, 'UTC');
            $loader = new FilesystemLoader(TEMPLATES_DIR);
            $twig = new Environment($loader, ['cache' => false, 'strict_variables' => false]);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));
            $twig->addFunction(new TwigFunction('locale_number', $translator->number(...)));

            $settingsHtml = $twig->render('settings/_arrs_connections.twig', [
                'csrf_token' => 'test-csrf',
                'arrs_connections' => ['connections' => [], 'max_connections' => 10, 'enabled_count' => 0],
                'arrs_search_controls' => false,
                'arrs_auth_enabled' => false,
            ]);
            self::assertStringNotContainsString('arrs.settings_', $settingsHtml);
            self::assertStringContainsString('data-arrs-dialog', $settingsHtml);
            self::assertStringNotContainsString("\u{2014}", $settingsHtml);

            self::assertNotSame('navigation.arrs', $translator->text('navigation.arrs'));
            self::assertNotSame('arrs.calendar_heading', $translator->text('arrs.calendar_heading'));
            self::assertNotSame('arrs.health_heading', $translator->text('arrs.health_heading'));
            self::assertNotSame('settings.arrs_search_changed', $translator->text('settings.arrs_search_changed'));
        }
    }
}
