<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class JellyfinSetupTemplateTest extends TestCase
{
    public function testFormRendersInEveryLocaleWithoutASecret(): void
    {
        $fixture = ['url' => 'http://fixture.test', 'linkUrl' => '', 'verifyTls' => true, 'hasSecret' => true,
            'source' => 'environment', 'revision' => 0, 'canRestoreEnvironment' => false];
        foreach (['en', 'cs', 'de', 'fr'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
            $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html', 'strict_variables' => true]);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $html = $twig->render('jellyfin/setup.twig', ['ui_locale' => $locale, 'asset_revision' => 'test',
                'csrf_token' => 'fixture-csrf', 'jellyfin_connection' => $fixture]);
            self::assertStringContainsString('type="password" name="secret"', $html);
            self::assertDoesNotMatchRegularExpression('/<input[^>]*name="secret"[^>]*value=/i', $html);
            self::assertStringContainsString('data-onboarding="true"', $html);
            self::assertStringContainsString('method="post"', $html);
            self::assertStringContainsString($translator->text('settings.jellyfin_title'), $html);
        }
    }

    public function testInstallerAllowsBlankCredentials(): void
    {
        $xml = simplexml_load_file(ROOT_DIR . '/unraid/jellydash.xml');
        self::assertNotFalse($xml);
        foreach (['JELLYFIN_URL', 'JELLYFIN_API_TOKEN'] as $target) {
            $node = $xml->xpath("/Container/Config[@Target='{$target}']");
            self::assertCount(1, $node);
            self::assertSame('false', (string) $node[0]['Required']);
        }
        $example = file_get_contents(ROOT_DIR . '/.env.example');
        self::assertMatchesRegularExpression('/^JELLYFIN_URL=\s*$/m', $example);
        self::assertMatchesRegularExpression('/^JELLYFIN_API_TOKEN=\s*$/m', $example);
        $compose = file_get_contents(ROOT_DIR . '/docker-compose.yml');
        self::assertStringContainsString('${JELLYFIN_URL:-}', $compose);
        self::assertStringContainsString('${JELLYFIN_API_TOKEN:-}', $compose);
    }
}
