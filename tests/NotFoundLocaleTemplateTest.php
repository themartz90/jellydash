<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class NotFoundLocaleTemplateTest extends TestCase
{
    public function testStandaloneDocumentDeclaresItsRenderedLanguageAndTitle(): void
    {
        foreach (['en', 'cs'] as $requested) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $requested, 'UTC');
            $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $html = $twig->render('_404.twig', ['ui_locale' => $translator->locale]);
            $label = $translator->text('common.page_not_found');
            self::assertStringContainsString('<html lang="' . $translator->locale . '">', $html);
            self::assertStringContainsString('<title>' . $label . '</title>', $html);
            self::assertStringContainsString('<p>' . $label . '</p>', $html);
        }
    }
}
