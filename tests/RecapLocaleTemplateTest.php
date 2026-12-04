<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class RecapLocaleTemplateTest extends TestCase
{
    public function testRecapRendersLocalizedPageWithoutChangingUserData(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'Europe/Prague');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new TwigFunction('locale_number', $translator->number(...)));
        $twig->addFunction(new TwigFunction('locale_image_url', static fn (string $url): string => \Mk\Framework\I18n\LocalizedImageUrl::pin($url, $translator->locale)));
        $twig->addFunction(new TwigFunction('i18n_payload', $translator->browserPayload(...)));
        $twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));
        $twig->addFunction(new TwigFunction('release_i18n_payload', static fn (string $version): string => '{}'));
        $recap = [
            'empty' => false, 'month' => '2026-01', 'monthName' => 'leden', 'label' => 'leden 2026', 'year' => '2026',
            'scopeLabel' => 'Test Viewer', 'watch' => '2 h', 'hasEstimates' => false, 'plays' => 2,
            'titleCount' => 1, 'activeDays' => 1, 'featured' => [], 'movies' => [], 'series' => [],
            'days' => [], 'viewers' => [], 'bestDay' => null, 'coverageNote' => 'Coverage fixture',
            'rankingNote' => '', 'timezone' => 'Europe/Prague', 'export' => ['file' => 'recap.png'],
        ];
        $html = $twig->render('statistics/recap.twig', [
            'layout' => ['page' => 'statistics', 'title' => 'Monthly recap'], 'ui_locale' => $translator->locale,
            'asset_revision' => 'test', 'app_version' => '1.19.0', 'csrf_token' => 'fixture',
            'recap' => $recap, 'viewer' => '01', 'viewerOptions' => ['' => 'All', '01' => '01', 1 => '1'], 'months' => ['2026-01' => 'leden 2026'],
            'module_nav' => [], 'module_styles' => [], 'module_scripts' => [], 'server_label' => '',
        ]);
        self::assertStringContainsString($translator->text('recap.title'), $html);
        self::assertStringContainsString('Test Viewer', $html);
        self::assertStringContainsString('value="2026-01"', $html);
        self::assertStringContainsString('value="01" selected', $html);
        self::assertStringNotContainsString('value="1" selected', $html);
        self::assertStringContainsString('history_upgrade.progress', $html);
        self::assertStringContainsString('recap.cover_title', $html);
        self::assertStringNotContainsString('{{', $html);
    }
}
