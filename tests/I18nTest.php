<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\CatalogMaintenance;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\LocaleRegistry;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;

final class I18nTest extends TestCase
{
    private string $directory;
    private array $fixture;

    protected function setUp(): void
    {
        $this->fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/i18n/parity.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->directory = sys_get_temp_dir() . '/jellydash-i18n-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/en', 0777, true);
        mkdir($this->directory . '/cs', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([...(new LocaleRegistry())->ids(), 'qaa'] as $locale) {
            $file = $this->directory . '/' . $locale . '/fixture.json';
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir(dirname($file))) {
                rmdir(dirname($file));
            }
        }
        if (is_dir($this->directory . '/locks')) {
            foreach (glob($this->directory . '/locks/*') ?: [] as $lock) {
                unlink($lock);
            }
            rmdir($this->directory . '/locks');
        }
        foreach (glob($this->directory . '/ready-*') ?: [] as $marker) {
            unlink($marker);
        }
        rmdir($this->directory);
    }

    public function testFormattingAndWholeMessageFallback(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech parity needs native ICU.');
        }
        $catalog = $this->writeCatalog();
        foreach (['en', 'cs'] as $locale) {
            $translator = new Translator($catalog, $locale, 'Europe/Prague');
            $t = $translator->text(...);
            self::assertSame($this->fixture[$locale], array_map(
                static fn ($count) => $t('fixture.days', ['count' => $count]),
                $this->fixture['counts'],
            ));
            self::assertSame($this->fixture['mixed'][$locale], $t('fixture.summary', [
                'days' => $t('fixture.days', ['count' => 1]),
                'minutes' => $t('fixture.minutes', ['count' => 4]),
            ]));
            self::assertSame('1.5 items', $t('fixture.missing', ['count' => 1.5]));
            self::assertSame($this->fixture['number'][$locale], $translator->number(1234.5));
            self::assertSame($this->fixture['date'][$locale], $translator->date($this->fixture['epochSeconds']));
            self::assertSame($this->fixture['calendarDate'][$locale], $translator->calendarDate('2026-03-29'));
            self::assertStringEndsWith($this->fixture['external'], $t('fixture.external', ['label' => $this->fixture['external']]));
        }
    }

    public function testStaleAndStructurallyInvalidCzechEntriesUseEnglish(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Czech payload selection needs native ICU.');
        }
        $catalog = $this->writeCatalog(static function (array $entries): array {
            $entries[0]['source'] = 'sha256:' . str_repeat('0', 64);
            unset($entries[1]['forms']['few']);
            return $entries;
        });
        $translator = new Translator($catalog, 'cs', 'UTC');
        self::assertSame('1.5 days', $translator->text('fixture.days', ['count' => 1.5]));
        self::assertSame('2 minutes', $translator->text('fixture.minutes', ['count' => 2]));
        $payload = json_decode($translator->browserPayload(['fixture.days', 'fixture.external']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['fixture.days', 'fixture.external'], array_keys($payload['entries']));
        self::assertSame('en', $payload['entries']['fixture.days']['locale']);
        self::assertSame('cs', $payload['entries']['fixture.external']['locale']);
        self::assertArrayNotHasKey('source', $payload['entries']['fixture.external']);
    }

    public function testLanguageAllowlistAndCookieOptions(): void
    {
        $locales = new LocaleRegistry();
        self::assertSame('en', $locales->resolve('cs/../../en'));
        self::assertSame('en', $locales->resolve(['cs']));
        self::assertSame('en', $locales->resolve('CS'));
        self::assertSame(LocaleRegistry::localizationAvailable() ? 'cs' : 'en', $locales->resolve('cs'));
        self::assertSame(LocaleRegistry::localizationAvailable() ? 'de' : 'en', $locales->resolve('de'));
        self::assertSame(LocaleRegistry::localizationAvailable() ? 'fr' : 'en', $locales->resolve('fr'));
        foreach (['en', 'cs', 'de', 'fr', 'it'] as $required) {
            self::assertContains($required, $locales->ids());
        }
        self::assertSame(['one', 'other'], $locales->cardinals('de'));
        self::assertSame(['one', 'many', 'other'], $locales->cardinals('fr'));
        self::assertSame([
            'expires' => 100 + 365 * 86400,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ], LocalePreference::cookieOptions(true, 100));
    }

    public function testLanguageDefaultsAndBrowserChoicesStaySeparate(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Regional language choices require native Intl.');
        }
        $registry = new LocaleRegistry();
        $oldDefault = getenv('APP_DEFAULT_LANGUAGE');
        $oldCookies = $_COOKIE;
        try {
            foreach (['es-ar' => 'es-AR', 'es' => 'es-ES', 'it' => 'it-IT'] as $locale => $tag) {
                unset($_COOKIE[LocalePreference::COOKIE]);
                putenv('APP_DEFAULT_LANGUAGE=' . $locale);
                $translator = LocalePreference::translator();
                self::assertSame($locale, $translator->locale);
                self::assertSame($tag, $registry->tag($locale));
                self::assertSame(['one', 'many', 'other'], $registry->cardinals($locale));
                self::assertSame($locale === 'it' ? '1 flusso' : '1 transmisión', $translator->text('now_playing.stream_count', ['count' => 1]));
                self::assertSame($locale === 'it' ? '2 flussi' : '2 transmisiones', $translator->text('now_playing.stream_count', ['count' => 2]));
                $saved = $locale === 'es' ? 'es-ar' : 'es';
                $_COOKIE[LocalePreference::COOKIE] = $saved;
                self::assertSame($saved, LocalePreference::translator()->locale);
                self::assertSame($locale, LocalePreference::translator($locale)->locale);
            }
        } finally {
            $_COOKIE = $oldCookies;
            putenv($oldDefault === false ? 'APP_DEFAULT_LANGUAGE' : 'APP_DEFAULT_LANGUAGE=' . $oldDefault);
        }
    }

    public function testEndonymsUseStableAccentAwareOrdering(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Locale ordering requires native Intl.');
        }
        $extra = [];
        foreach (['qae' => 'Élan', 'qad' => 'Elan', 'qac' => 'Élan', 'qab' => 'Beta', 'qaa' => 'Åland'] as $id => $label) {
            $extra[$id] = ['tag' => 'nl-NL', 'label' => $label, 'cardinals' => ['one', 'other']];
        }
        $previous = Locale::getDefault();
        try {
            Locale::setDefault('sv_SE');
            $ordered = (new LocaleRegistry($extra))->selectable();
            self::assertSame(['qaa', 'qab', 'qad', 'qac', 'qae'], array_keys(array_intersect_key($ordered, $extra)));
            self::assertSame(['cs', 'de', 'en', 'fr', 'it'], array_values(array_intersect(array_keys($ordered), ['en', 'cs', 'de', 'fr', 'it'])));
            self::assertSame($ordered, (new LocaleRegistry(array_reverse($extra, true)))->selectable());
        } finally {
            Locale::setDefault($previous);
        }
    }

    public function testExplicitAndBrowserLanguageTakePriorityOverSiteDefault(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('The site locale needs native Intl.');
        }
        $oldDefault = getenv('APP_DEFAULT_LANGUAGE');
        $oldCookies = $_COOKIE;
        $oldServer = $_SERVER;
        try {
            putenv('APP_DEFAULT_LANGUAGE=fr');
            unset($_COOKIE[LocalePreference::COOKIE], $_SERVER['HTTP_X_JELLYDASH_LOCALE']);
            self::assertSame('fr', LocalePreference::translator()->locale);
            $_COOKIE[LocalePreference::COOKIE] = 'qaa';
            self::assertSame('fr', LocalePreference::translator('qaa')->locale);
            $_COOKIE[LocalePreference::COOKIE] = 'en';
            self::assertSame('en', LocalePreference::translator()->locale);
            $_COOKIE[LocalePreference::COOKIE] = 'cs';
            self::assertSame('en', LocalePreference::translator('en')->locale);
            self::assertSame('cs', LocalePreference::translator('qaa')->locale);
            $_SERVER['HTTP_X_JELLYDASH_LOCALE'] = 'de';
            self::assertSame('cs', LocalePreference::translator()->locale);
            self::assertSame('de', LocalePreference::translator(useApiHeader: true)->locale);
            self::assertSame('de', LocalePreference::translator('qaa', useApiHeader: true)->locale);
            self::assertSame('en', LocalePreference::translator('en', useApiHeader: true)->locale);
            self::assertSame('1.5 items', LocalePreference::translator('de', $this->writeCatalog())->text('fixture.missing', ['count' => 1.5]));

            unset($_COOKIE[LocalePreference::COOKIE]);
            putenv('APP_DEFAULT_LANGUAGE=qaa');
            self::assertSame('en', LocalePreference::translator()->locale);
            putenv('APP_DEFAULT_LANGUAGE=');
            self::assertSame('en', LocalePreference::translator()->locale);
        } finally {
            $_COOKIE = $oldCookies;
            $_SERVER = $oldServer;
            putenv($oldDefault === false ? 'APP_DEFAULT_LANGUAGE' : 'APP_DEFAULT_LANGUAGE=' . $oldDefault);
        }
    }

    public function testCoverageAndNamedStampPreserveReviewStatusAndUnrelatedEntryBytes(): void
    {
        $catalog = $this->writeCatalog(static function (array $entries): array {
            unset($entries[0]['source']);
            return $entries;
        });
        $maintenance = new CatalogMaintenance($catalog, $this->directory . '/locks');
        $file = $catalog->path('cs', 'fixture');
        chmod($file, 0644);
        $original = file_get_contents($file);
        self::assertFalse($maintenance->check()['passed']);
        self::assertStringStartsWith('sha256:', $maintenance->stamp('cs', 'fixture.days'));
        $updated = file_get_contents($file);
        $untouched = substr($original, strpos($original, '{"key":"fixture.minutes"'));
        self::assertStringEndsWith($untouched, $updated);
        self::assertSame('draft', Catalog::decode('fixture', $updated)['fixture.days']['status']);
        if (DIRECTORY_SEPARATOR === '/') {
            clearstatcache(true, $file);
            self::assertSame(0644, fileperms($file) & 0777);
        }

        self::assertTrue($maintenance->check()['passed']);
        self::assertContains('cs: 4/5 translated, 0/5 human-reviewed', $maintenance->check()['lines']);
        self::assertFalse($maintenance->check(complete: 'cs')['passed'], 'A missing key still fails completeness.');
        self::assertFalse($maintenance->check(reviewedOnly: 'cs')['passed']);
    }

    public function testCompletenessRejectsAnUnregisteredZeroLocale(): void
    {
        $maintenance = new CatalogMaintenance($this->writeCatalog(), $this->directory . '/locks');
        $this->expectException(InvalidArgumentException::class);
        $maintenance->check(complete: '0');
    }

    public function testCompleteAllIncludesNewRegistryEntriesEvenWithNoCatalogFiles(): void
    {
        $locales = new LocaleRegistry(['qaa' => ['tag' => 'nl-NL', 'label' => 'Test language', 'cardinals' => ['one', 'other']]]);
        $catalog = new Catalog($this->directory, $locales);
        $source = ['key' => 'fixture.title', 'params' => (object) [], 'text' => 'Settings'];
        file_put_contents($catalog->path('en', 'fixture'), json_encode([$source], JSON_THROW_ON_ERROR));
        $draft = ['key' => $source['key'], 'source' => Catalog::fingerprint($source), 'status' => 'draft'];
        foreach (array_diff($locales->ids(), ['en', 'qaa']) as $locale) {
            if ($locale !== 'cs') {
                mkdir($this->directory . '/' . $locale);
            }
            file_put_contents($catalog->path($locale, 'fixture'), json_encode([$draft + ['text' => 'Settings ' . $locale]], JSON_THROW_ON_ERROR));
        }
        $maintenance = new CatalogMaintenance($catalog, $this->directory . '/locks');
        self::assertTrue($maintenance->check(complete: 'cs')['passed']);
        self::assertFalse($maintenance->check(reviewedOnly: 'cs')['passed']);
        $incomplete = $maintenance->check(completeAll: true);
        self::assertFalse($incomplete['passed']);
        self::assertContains('qaa/fixture/fixture.title: missing', $incomplete['lines']);

        mkdir($this->directory . '/qaa');
        file_put_contents($catalog->path('qaa', 'fixture'), json_encode([$draft + ['text' => 'Instellingen']], JSON_THROW_ON_ERROR));
        $catalog->invalidate('qaa', 'fixture');
        self::assertTrue($maintenance->check(completeAll: true)['passed']);

        $source['text'] = 'Preferences';
        file_put_contents($catalog->path('en', 'fixture'), json_encode([$source], JSON_THROW_ON_ERROR));
        $catalog->invalidate('en', 'fixture');
        $stale = $maintenance->check(completeAll: true);
        self::assertFalse($stale['passed']);
        self::assertStringContainsString('fr/fixture/fixture.title: source-changed', implode("\n", $stale['lines']));
    }

    public function testMeaningfulContextChangeInvalidatesApprovalWithSameEnglishText(): void
    {
        $catalog = $this->writeCatalog();
        $file = $catalog->path('en', 'fixture');
        $source = json_decode(file_get_contents($file), flags: JSON_THROW_ON_ERROR);
        $source[0]->note = 'The day count measures viewing time.';
        file_put_contents($file, json_encode($source, JSON_THROW_ON_ERROR));
        $changed = new CatalogMaintenance(new Catalog($this->directory), $this->directory . '/locks');
        self::assertStringContainsString('fixture.days: source-changed', implode("\n", $changed->check()['lines']));
        self::assertContains('cs: 3/5 translated, 0/5 human-reviewed', $changed->check()['lines']);
    }

    public function testCooperatingStampsWaitForOneStableLockAndBothSurvive(): void
    {
        $catalog = $this->writeCatalog(static function (array $entries): array {
            unset($entries[0]['source'], $entries[1]['source']);
            return $entries;
        });
        $lockDirectory = $this->directory . '/locks';
        (new CatalogMaintenance($catalog, $lockDirectory))->stamp('cs', 'fixture.summary');
        $lockFiles = glob($lockDirectory . '/*.lock');
        self::assertCount(1, $lockFiles);
        $lock = fopen($lockFiles[0], 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $file = $catalog->path('cs', 'fixture');
        $before = file_get_contents($file);
        $workers = [];
        $child = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            $catalog = new Mk\Framework\I18n\Catalog($argv[2]);
            $editor = new Mk\Framework\I18n\CatalogMaintenance($catalog, $argv[2] . '/locks');
            file_put_contents($argv[2] . '/ready-' . $argv[3], 'ready');
            $editor->stamp('cs', $argv[3]);
            PHP;
        $keys = ['fixture.days', 'fixture.minutes'];
        try {
            foreach ($keys as $key) {
                $process = proc_open([PHP_BINARY, '-r', $child, ROOT_DIR, $this->directory, $key], [2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $workers[] = [$process, $pipes[2]];
            }
            $deadline = microtime(true) + 10;
            while ((!is_file($this->directory . '/ready-fixture.days') || !is_file($this->directory . '/ready-fixture.minutes'))
                && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($this->directory . '/ready-fixture.days');
            self::assertFileExists($this->directory . '/ready-fixture.minutes');
            usleep(100000);
            self::assertSame($before, file_get_contents($file));
            foreach ($workers as [$worker]) {
                self::assertTrue(proc_get_status($worker)['running']);
            }
        } finally {
            // Workers can inherit the lock descriptor on POSIX.
            flock($lock, LOCK_UN);
            fclose($lock);
            $results = [];
            foreach ($workers as [$worker, $errors]) {
                $error = stream_get_contents($errors);
                fclose($errors);
                $results[] = [proc_close($worker), $error];
            }
        }
        self::assertSame([[0, ''], [0, '']], $results);

        $updated = Catalog::decode('fixture', file_get_contents($file));
        foreach ($keys as $key) {
            self::assertSame(Catalog::fingerprint($catalog->entries('en', 'fixture')[$key]), $updated[$key]['source']);
        }
    }

    public function testDuplicateMessageKeysFailBeforeIndexing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Duplicate message key fixture.title.');
        Catalog::decode('fixture', '[{"key":"fixture.title"},{"key":"fixture.title"}]');
    }

    public function testAdditionalLocaleUsesTheSameCatalogAndDisplayPath(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Locale extension parity needs native ICU.');
        }
        $base = $this->writeCatalog();
        $locales = new LocaleRegistry(['qaa' => ['tag' => 'nl-NL', 'label' => 'Test language', 'cardinals' => ['one', 'other']]]);
        $catalog = new Catalog($this->directory, $locales);
        $source = $base->entries('en', 'fixture')['fixture.days'];
        mkdir($this->directory . '/qaa');
        file_put_contents($catalog->path('qaa', 'fixture'), json_encode([[
            'key' => 'fixture.days',
            'status' => 'draft',
            'source' => Catalog::fingerprint($source),
            'forms' => ['one' => '{count} dag', 'other' => '{count} dagen'],
        ]], JSON_THROW_ON_ERROR));

        $translator = new Translator($catalog, $locales->resolve('qaa'), 'UTC');
        self::assertSame('Test language', $translator->selectableLocales()['qaa']);
        self::assertSame('1,5 dagen', $translator->text('fixture.days', ['count' => 1.5]));
        self::assertSame('1.5 items', $translator->text('fixture.missing', ['count' => 1.5]));
        $payload = json_decode($translator->browserPayload(['fixture.days', 'fixture.missing']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['qaa' => 'nl-NL', 'en' => 'en-US'], $payload['formats']);
        self::assertSame('en', (new LocaleRegistry())->resolve('qaa'));
    }

    public function testGermanAndFrenchUseTheirOwnCardinalBranches(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Locale extension parity needs native ICU.');
        }
        $catalog = $this->writeCatalog();
        $source = $catalog->entries('en', 'fixture')['fixture.days'];
        $forms = [
            'de' => ['one' => 'one {count}', 'other' => 'other {count}'],
            'fr' => ['one' => 'one {count}', 'many' => 'many {count}', 'other' => 'other {count}'],
        ];
        $expected = ['de' => ['other', 'one', 'other', 'other', 'other'], 'fr' => ['one', 'one', 'one', 'other', 'many']];
        foreach ($forms as $locale => $categories) {
            mkdir($this->directory . '/' . $locale);
            file_put_contents($catalog->path($locale, 'fixture'), json_encode([[
                'key' => 'fixture.days', 'status' => 'draft', 'source' => Catalog::fingerprint($source), 'forms' => $categories,
            ]], JSON_THROW_ON_ERROR));
            $translator = new Translator($catalog, $locale, 'UTC');
            foreach ([0, 1, 1.5, 2, 1_000_000] as $i => $count) {
                self::assertSame($expected[$locale][$i] . ' ' . $translator->number($count), $translator->text('fixture.days', ['count' => $count]));
            }
        }
    }

    public function testInstantUsesTheAppTimeZoneEvenWhenIcuDoesNotKnowItsName(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('This regression needs native ICU.');
        }
        $translator = new Translator($this->writeCatalog(), 'cs', 'America/Ciudad_Juarez');
        self::assertSame('28.03.26', $translator->date(strtotime('2026-03-29T05:30:00Z')));
        self::assertSame('29.03.26', $translator->date(strtotime('2026-03-29T06:30:00Z')));
    }

    public function testTwigBootstrapsTextAsEscapedInertJson(): void
    {
        $catalog = $this->writeCatalog();
        $label = $this->fixture['external'];
        file_put_contents($catalog->path('en', 'fixture'), json_encode([[
            'key' => 'fixture.external',
            'params' => (object) [],
            'text' => str_replace('{label}', '', $label),
        ]], JSON_THROW_ON_ERROR));
        $translator = new Translator($catalog, 'en', 'UTC');
        $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(TEMPLATES_DIR));
        $twig->addGlobal('asset_revision', 'test');
        $twig->addFunction(new Twig\TwigFunction('i18n_payload', $translator->browserPayload(...)));
        $html = $twig->render('_i18n_bootstrap.twig', ['i18n_keys' => ['fixture.external']]);
        $dom = new DOMDocument();
        self::assertTrue($dom->loadHTML($html));
        self::assertSame(0, $dom->getElementsByTagName('img')->length);
        self::assertSame(1, $dom->getElementsByTagName('script')->length);
        $attribute = $dom->getElementsByTagName('div')->item(0)->getAttribute('data-jellydash-i18n');
        $payload = json_decode($attribute, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(str_replace('{label}', '', $label), $payload['entries']['fixture.external']['text']);
    }

    public function testEnglishWorksWithoutNativeIntl(): void
    {
        $process = proc_open([PHP_BINARY, '-n', __DIR__ . '/fixtures/i18n/no-intl.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) === 77) {
            self::markTestSkipped('This PHP binary has native ICU compiled in.');
        }
        self::assertSame('', $stderr);
        self::assertSame(['en', false, false, false, ['en' => 'English'], '1 stream', '2 streams', '1,234.5', '3/30/26'], json_decode($stdout, true, flags: JSON_THROW_ON_ERROR));
    }

    private function writeCatalog(?callable $changeCzech = null): Catalog
    {
        $en = $cs = [];
        foreach ($this->fixture['entries'] as $key => $message) {
            $params = (object) $message['params'];
            $entry = ['key' => $key, 'params' => $params] + array_intersect_key($message, ['plural' => true]) + $message['en'];
            $en[] = $entry;
            if (isset($message['cs'])) {
                $cs[] = ['key' => $key, 'source' => Catalog::fingerprint($entry), 'status' => 'draft'] + $message['cs'];
            }
        }
        foreach (['en' => $en, 'cs' => $changeCzech ? $changeCzech($cs) : $cs] as $locale => $entries) {
            file_put_contents($this->directory . '/' . $locale . '/fixture.json', json_encode($entries, JSON_THROW_ON_ERROR));
        }
        return new Catalog($this->directory);
    }
}
