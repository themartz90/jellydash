<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class FirstUseLocaleTest extends TestCase
{
    public function testCurrentReleaseCatalogMirrorsCanonicalJson(): void
    {
        $version = trim((string) file_get_contents(ROOT_DIR . '/VERSION'));
        $path = ROOT_DIR . '/public/assets/release-highlights/' . $version . '.json';
        if (!is_file($path)) {
            self::markTestSkipped('This version has no release highlights JSON.');
        }
        $release = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($version, $release['version']);
        $prefix = 'release_dialog.v' . str_replace('.', '_', $version) . '_';
        $expected = [$prefix . 'title' => $release['title'], $prefix . 'summary' => $release['summary']];
        foreach (array_values($release['highlights']) as $index => $text) {
            $expected[$prefix . 'highlight_' . ($index + 1)] = $text;
        }
        foreach (array_values($release['links']) as $index => $link) {
            $expected[$prefix . 'link_' . ($index + 1)] = $link['label'];
        }

        $catalog = new Catalog(ROOT_DIR . '/locales');
        $entries = array_filter($catalog->entries('en', 'release_dialog'), static fn (string $key): bool => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
        $actual = array_column($entries, 'text', 'key');
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual, 'The current release display catalog must match the canonical JSON.');
    }

    public function testCzechCountsAndDialogScope(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'Europe/Prague');
        foreach ([0, 1, 2, 4, 5, 11, 21, 1.5] as $count) {
            $this->assertStringNotContainsString('{', $translator->text('history_upgrade.progress', ['processed' => 0, 'count' => $count]));
            $this->assertStringNotContainsString('{', $translator->text('history_upgrade.checked', ['count' => $count]));
        }
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR));
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new TwigFunction('release_i18n_payload', static fn (string $version): string => '{}'));
        $pilot = $twig->render('_history_library_upgrade_dialog.twig', ['layout' => ['page' => 'now-playing']]);
        $this->assertStringContainsString($translator->text('history_upgrade.kicker'), $pilot);
        $this->assertStringContainsString('data-localized="true"', $pilot);
        $history = $twig->render('_history_library_upgrade_dialog.twig', ['layout' => ['page' => 'history']]);
        $this->assertStringContainsString($translator->text('history_upgrade.kicker'), $history);
        $this->assertStringContainsString('data-localized="true"', $history);
        foreach (['settings', 'server-activity', 'jellyseerr', 'downloads'] as $page) {
            $localized = $twig->render('_history_library_upgrade_dialog.twig', ['layout' => ['page' => $page]]);
            $this->assertStringContainsString('data-localized="true"', $localized);
            $this->assertStringContainsString($translator->text('history_upgrade.kicker'), $localized);
        }
        $other = $twig->render('_history_library_upgrade_dialog.twig', ['layout' => ['page' => 'module-example']]);
        $this->assertStringContainsString('One-time History update', $other);
        $this->assertStringContainsString('data-localized="false"', $other);
        $english = new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'UTC');
        $englishTwig = new Environment(new FilesystemLoader(TEMPLATES_DIR));
        $englishTwig->addFunction(new TwigFunction('t', $english->text(...)));
        $englishHtml = $englishTwig->render('_history_library_upgrade_dialog.twig', ['layout' => ['page' => 'history']]);
        $this->assertStringContainsString($english->text('history_upgrade.kicker'), $englishHtml);
        $release = $twig->render('_release_dialog.twig', ['layout' => ['page' => 'now-playing'], 'ui_locale' => 'cs', 'app_version' => '1.19.0']);
        $this->assertStringContainsString(htmlspecialchars($translator->text('release_dialog.close_accessible'), ENT_QUOTES, 'UTF-8'), $release);
    }
    public function testReleaseCatalogRejectsIncompleteOrStaleTranslation(): void
    {
        if (!extension_loaded('intl')) {
            self::markTestSkipped('Czech release translations require native intl.');
        }
        $dir = sys_get_temp_dir() . '/jellydash-release-' . bin2hex(random_bytes(6));
        mkdir($dir . '/en', 0777, true);
        mkdir($dir . '/cs', 0777, true);
        try {
            $english = $czech = [];
            foreach (['title', 'summary', 'highlight_1', 'link_1'] as $name) {
                $source = ['key' => 'release_dialog.v2_0_0_' . $name, 'params' => (object) [], 'text' => 'English ' . $name];
                $english[] = $source;
                $czech[] = ['key' => $source['key'], 'status' => 'draft', 'source' => Catalog::fingerprint($source), 'text' => 'Czech ' . $name];
            }
            file_put_contents($dir . '/en/release_dialog.json', json_encode($english, JSON_THROW_ON_ERROR));
            file_put_contents($dir . '/cs/release_dialog.json', json_encode($czech, JSON_THROW_ON_ERROR));
            $catalog = new Catalog($dir);
            $translator = new Translator($catalog, 'cs', 'UTC');
            $payload = json_decode(\Mk\Framework\I18n\ReleaseCatalog::payload($catalog, $translator, '2.0.0'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('English title', $payload['title']);
            self::assertSame('Czech title', $payload['translations']['release_dialog.v2_0_0_title']);
            $czech[0]['source'] = 'sha256:' . str_repeat('0', 64);
            file_put_contents($dir . '/cs/release_dialog.json', json_encode($czech, JSON_THROW_ON_ERROR));
            $catalog = new Catalog($dir);
            $translator = new Translator($catalog, 'cs', 'UTC');
            self::assertSame('{}', \Mk\Framework\I18n\ReleaseCatalog::payload($catalog, $translator, '2.0.0'));
            self::assertSame('{}', \Mk\Framework\I18n\ReleaseCatalog::payload($catalog, $translator, '../2.0.0'));
        } finally {
            unlink($dir . '/en/release_dialog.json'); unlink($dir . '/cs/release_dialog.json');
            rmdir($dir . '/en'); rmdir($dir . '/cs'); rmdir($dir);
        }
    }

}
