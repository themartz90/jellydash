<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class ServerActivityLocaleTemplateTest extends TestCase
{
    public function testFiltersKeepProtocolValuesAndDisplayLocalizedLabels(): void
    {
        foreach (['en', 'cs'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
            $loader = new ChainLoader([
                new ArrayLoader(['_shell.twig' => '{% block dashboard_header %}{% endblock %}{% block dashboard_content %}{% endblock %}']),
                new FilesystemLoader(TEMPLATES_DIR),
            ]);
            $twig = new Environment($loader, ['autoescape' => 'html']);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));
            $html = $twig->render('server-activity/index.twig', ['can_view_activity' => true]);
            foreach (['Information', 'Warning', 'Error', 'Critical', 'Debug', 'Trace', 'None'] as $value) {
                self::assertStringContainsString('<option value="' . $value . '">' . $translator->text('server_activity.' . strtolower($value)) . '</option>', $html);
            }
            foreach (['day', 'week', 'month', 'all', 'custom', 'user', 'system'] as $value) {
                self::assertStringContainsString('value="' . $value . '"', $html);
            }
        }
    }
}
