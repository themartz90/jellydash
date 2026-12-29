<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\LocaleRegistry;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class SettingsLocaleTemplateTest extends TestCase
{
    public function testLanguagePickerHasItsOwnFormForBothSettingsRolesAndLocalFlags(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Multiple language choices require native Intl.');
        }
        $catalog = new Catalog(ROOT_DIR . '/locales', new LocaleRegistry([
            'qaa' => ['tag' => 'nl-NL', 'label' => 'Test language', 'cardinals' => ['one', 'other']],
            'qab' => ['tag' => 'nl-NL', 'label' => 'Åland', 'cardinals' => ['one', 'other']],
            'qac' => ['tag' => 'nl-NL', 'label' => 'Élan', 'cardinals' => ['one', 'other']],
            'qad' => ['tag' => 'nl-NL', 'label' => 'Elan', 'cardinals' => ['one', 'other']],
        ]));
        $translator = new Translator($catalog, 'fr', 'UTC');
        $helpLinks = [
            'settings.help_with_translations' => 'https://github.com/themartz90/jellydash/blob/main/docs/TRANSLATIONS.md',
            'settings.language_discussion' => 'https://github.com/themartz90/jellydash/discussions/40',
        ];
        $loader = new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['_shell.twig' => <<<'TWIG'
                {% include '_sidebar.twig' %}
                {% block dashboard_content %}{% endblock %}
                TWIG]),
            new FilesystemLoader(TEMPLATES_DIR),
        ]);
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new TwigFunction('locale_number', $translator->number(...)));
        $twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));

        foreach ([false, true] as $canManageGlobal) {
            $html = $twig->render('settings/index.twig', [
                'ui_language_choices' => $translator->selectableLocales(), 'ui_language_choice_available' => true,
                'ui_locale' => 'fr', 'can_manage_global' => $canManageGlobal, 'csrf_token' => 'fixture-csrf',
                'notification_prefs' => $canManageGlobal ? ['timezone' => 'Europe/Prague'] : null,
            ]);
            $doc = new DOMDocument();
            self::assertTrue($doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING));
            $xpath = new DOMXPath($doc);
            self::assertSame((int) $canManageGlobal, (int) $xpath->evaluate('count(//*[@data-collection-log])'));
            $personal = '//form[@id="settings-language-form"]';
            $row = '//section[@aria-labelledby="settings-general-title"]//div[contains(@class,"settings-language-row")]';
            self::assertSame(1, (int) $xpath->evaluate('count(' . $personal . '[@method="post" and @action="?req=language" and not(ancestor::form)])'));
            self::assertSame(0, (int) $xpath->evaluate('count(//form[ancestor::form])'));
            self::assertSame(1, (int) $xpath->evaluate('count(' . $row . ')'));
            self::assertSame($translator->text('settings.general'), $xpath->evaluate('string(//*[@id="settings-general-title"])'));
            self::assertSame(0, (int) $xpath->evaluate('count(//aside[@id="dashboard-sidebar"]//form[@action="?req=language"])'));
            self::assertSame(0, (int) $xpath->evaluate('count(//*[@id="language-settings"])'));
            self::assertSame((int) $canManageGlobal, (int) $xpath->evaluate('count(//form[@id="settings-form"])'));
            self::assertSame('fixture-csrf', $xpath->evaluate('string(' . $personal . '/input[@name="csrf_token"]/@value)'));
            self::assertSame('settings', $xpath->evaluate('string(' . $personal . '/input[@name="return_page"]/@value)'));
            self::assertSame((int) $canManageGlobal, (int) $xpath->evaluate('count(//form[@id="settings-form"]//input[@name="server_label" and not(@form)])'));
            self::assertSame(0, (int) $xpath->evaluate('count(//form[@id="settings-form"]//*[@name="language" and not(@form="settings-language-form")])'));
            self::assertSame('fr', $xpath->evaluate('string(' . $row . '//button[@name="language" and @aria-current="true"]/@value)'));
            self::assertSame($translator->text('navigation.language'), $xpath->evaluate('string(' . $row . '/span[@id="settings-language-label"])'));
            $links = $row . '//a[@class="settings-language-help" and not(ancestor::details)]';
            self::assertSame(count($helpLinks), (int) $xpath->evaluate('count(' . $links . ')'));
            foreach ($helpLinks as $key => $url) {
                $link = $links . '[@href="' . $url . '"]';
                $label = $translator->text($key);
                self::assertSame(1, (int) $xpath->evaluate('count(' . $link . ')'));
                self::assertNotSame($key, $label);
                self::assertSame($label, $xpath->evaluate('string(' . $link . ')'));
                self::assertSame('_blank', $xpath->evaluate('string(' . $link . '/@target)'));
                self::assertSame('noopener noreferrer', $xpath->evaluate('string(' . $link . '/@rel)'));
            }
            $picker = $row . '//details[@class="settings-language-disclosure"]';
            self::assertSame('settings-language-label settings-language-current', $xpath->evaluate('string(' . $picker . '/summary/@aria-labelledby)'));
            self::assertSame('Français', $xpath->evaluate('string(' . $picker . '/summary//*[@id="settings-language-current"]/span[@lang="fr"])'));
            self::assertSame('/assets/img/languages/fr.svg', $xpath->evaluate('string(' . $picker . '/summary//img[@alt=""]/@src)'));
            self::assertSame(0, (int) $xpath->evaluate('count(' . $picker . '[@open])'));
            $choices = [];
            foreach ($xpath->query($picker . '/div/button[@type="submit" and @name="language" and @form="settings-language-form"]') as $button) {
                $choices[] = $button->getAttribute('value');
            }
            self::assertSame(array_keys($translator->selectableLocales()), $choices);
            foreach (['en' => 'us', 'cs' => 'cz', 'de' => 'de', 'es-ar' => 'ar', 'es' => 'es', 'fr' => 'fr', 'it' => 'it', 'qaa' => null] as $locale => $flag) {
                $option = $row . '//button[@name="language" and @value="' . $locale . '"]';
                self::assertSame($translator->selectableLocales()[$locale], $xpath->evaluate('string(' . $option . '/span[@lang="' . $locale . '"])'));
                self::assertSame($flag === null ? 0 : 1, (int) $xpath->evaluate('count(' . $option . '/img)'));
                if ($flag !== null) {
                    $path = '/assets/img/languages/' . $flag . '.svg';
                    self::assertSame($path, $xpath->evaluate('string(' . $option . '/img[@alt=""]/@src)'));
                    self::assertFileExists(ROOT_DIR . '/public' . $path);
                }
            }
        }
    }

    public function testRecoveryPanelsRenderCatalogTextAndKeepTheirControls(): void
    {
        foreach (['en', 'cs'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
            $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $posters = $twig->render('settings/_artwork.twig');
            self::assertStringContainsString($translator->text('settings.posters_legacy'), $posters);
            self::assertStringContainsString($translator->text('settings.online_shared_help'), $posters);
            self::assertStringContainsString('data-artwork-retry', $posters);
            self::assertStringContainsString('data-external-action="next"', $posters);
            $movies = $twig->render('settings/_movie_recovery.twig');
            self::assertStringContainsString($translator->text('settings.movie_replacements_help'), $movies);
            self::assertStringContainsString('data-movie-recovery-refresh', $movies);
        }
    }

    public function testDeviceRowsUseValidatedDisplayDatesAndOmitMissingDates(): void
    {
        foreach (['en', 'cs'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'Europe/Prague');
            $loader = new \Twig\Loader\ChainLoader([
                new \Twig\Loader\ArrayLoader(['_shell.twig' => '{% block dashboard_content %}{% endblock %}']),
                new FilesystemLoader(TEMPLATES_DIR),
            ]);
            $twig = new Environment($loader, ['autoescape' => 'html']);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));
            $device = ['id' => 1, 'state' => 'active', 'current' => false, 'label' => 'Browser',
                'owner' => null, 'failure_count' => 0, 'created_at' => 'malformed',
                'last_success_at' => '', 'created_at_label' => null, 'last_success_at_label' => null];
            $context = ['can_manage_global' => false, 'can_manage_push' => true,
                'can_manage_all_push' => false, 'push_devices_error' => false, 'push_devices' => [$device]];
            $html = $twig->render('settings/index.twig', $context);
            self::assertStringNotContainsString($translator->text('settings.device_added', ['date' => '']), $html);
            self::assertStringNotContainsString($translator->text('settings.device_delivered', ['date' => '']), $html);
            self::assertStringNotContainsString('malformed', $html);
            $context['push_devices'][0]['created_at_label'] = 'DATE 1 08:15';
            $context['push_devices'][0]['last_success_at_label'] = 'DATE 2 09:30';
            $html = $twig->render('settings/index.twig', $context);
            self::assertStringContainsString($translator->text('settings.device_added', ['date' => 'DATE 1 08:15']), $html);
            self::assertStringContainsString($translator->text('settings.device_delivered', ['date' => 'DATE 2 09:30']), $html);
        }
    }

    public function testStatusDayAgeUsesCorrectEnglishAndCzechForms(): void
    {
        $english = new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'UTC');
        self::assertSame('1 day ago', $english->text('shell.system_age_days', ['count' => 1]));
        self::assertSame('2 days ago', $english->text('shell.system_age_days', ['count' => 2]));
        $czech = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
        if ($czech->locale === 'cs') {
            self::assertSame('před 1 dnem', $czech->text('shell.system_age_days', ['count' => 1]));
            self::assertSame('před 2 dny', $czech->text('shell.system_age_days', ['count' => 2]));
            self::assertSame('před 5 dny', $czech->text('shell.system_age_days', ['count' => 5]));
        }
    }


    public function testStatusPayloadIncludesUnavailableWhenSidebarStatisticsAreOff(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'UTC');
        $loader = new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['_shell.twig' => '{% block browser_i18n %}{% endblock %}']),
            new FilesystemLoader(TEMPLATES_DIR),
        ]);
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));
        $seen = [];
        $twig->addFunction(new TwigFunction('i18n_payload', static function (array $keys) use (&$seen): string {
            $seen = $keys;
            return '{}';
        }));
        $twig->render('settings/index.twig', ['shell_i18n_keys' => [], 'show_server_stats' => false,
            'downloads_can_manage' => false, 'can_manage_global' => false, 'asset_revision' => 'test']);
        self::assertContains('shell.unavailable', $seen);
    }

}
