<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class DownloadsLocaleTemplateTest extends TestCase
{
    public function testClientDialogPreservesRemovalMeaningAndManagementScope(): void
    {
        foreach (['en', 'cs'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
            $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $html = $twig->render('downloads/_dialogs.twig', ['downloads_can_manage' => true]);
            self::assertStringContainsString($translator->text('downloads.remove_help'), $html);
            self::assertStringContainsString($translator->text('downloads.relocation'), $html);
            self::assertStringContainsString('name="confirm_relocation"', $html);
            self::assertStringContainsString('data-downloads-confirm-remove', $html);
            self::assertStringNotContainsString('data-downloads-manager', $twig->render('downloads/_dialogs.twig', ['downloads_can_manage' => false]));
        }
    }
}
