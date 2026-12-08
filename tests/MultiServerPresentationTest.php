<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class MultiServerPresentationTest extends TestCase
{
    public function testFixtureShowsServersAndManagement(): void
    {
        $servers = [
            ['id' => 'primary', 'name' => 'Home', 'url' => 'http://home.example.test', 'enabled' => true],
            ['id' => 'second', 'name' => 'Cabin <test>', 'url' => 'http://cabin.example.test', 'enabled' => true],
        ];
        foreach (['en', 'cs', 'de', 'fr'] as $locale) {
            $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
            $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html', 'strict_variables' => true]);
            $twig->addFunction(new TwigFunction('t', $translator->text(...)));
            $list = $twig->render('jellyfin/_server_list.twig', ['servers' => $servers]);
            self::assertStringContainsString('Home', $list);
            self::assertStringContainsString('Cabin &lt;test&gt;', $list);
            self::assertStringContainsString('data-server-add', $list);
            self::assertStringNotContainsString('fixture-secret', $list);
            $form = $twig->render('jellyfin/_server_add_form.twig');
            self::assertMatchesRegularExpression('/<section[^>]*data-server-editor[^>]*hidden>/', $form);
            self::assertStringNotContainsString('action=', $form);
            self::assertStringContainsString('type="password" name="secret"', $form);
            $navigation = ['servers' => [
                ['id' => 'primary', 'name' => 'Home', 'href' => '/history?range=week&server=primary'],
                ['id' => 'second', 'name' => 'Cabin <test>', 'href' => '/history?range=week&server=second'],
            ], 'selected' => 'second'];
            $selector = $twig->render('jellyfin/_server_selector.twig', ['server_navigation' => $navigation]);
            self::assertStringContainsString('href="/history?range=week&amp;server=primary"', $selector);
            self::assertStringContainsString('href="/history?range=week&amp;server=second" aria-current="page"', $selector);
            self::assertStringNotContainsString('All servers', $selector);
            $navigation['selected'] = 'all';
            $navigation['all_href'] = '/now-playing?server=all';
            $selector = $twig->render('jellyfin/_server_selector.twig', ['server_navigation' => $navigation, 'allow_all' => true]);
            self::assertStringContainsString('href="/now-playing?server=all" aria-current="page"', $selector);
            $navigation['servers'][1]['href'] = '//untrusted.example';
            self::assertSame('', trim($twig->render('jellyfin/_server_selector.twig', ['server_navigation' => $navigation])));
            $navigation['servers'][1]['href'] = "/\\evil.example";
            self::assertSame('', trim($twig->render('jellyfin/_server_selector.twig', ['server_navigation' => $navigation])));
            $navigation['servers'] = [$navigation['servers'][0]];
            self::assertSame('', trim($twig->render('jellyfin/_server_selector.twig', ['server_navigation' => $navigation])));

            self::assertStringContainsString(
                'poster-review-notice',
                $twig->render('_poster_review_notice.twig', ['layout' => ['poster_review_count' => 2], 'jellyfin_server_id' => 'jellyfin-primary']),
            );
            self::assertSame(
                '',
                trim($twig->render('_poster_review_notice.twig', ['layout' => ['poster_review_count' => 2], 'jellyfin_server_id' => str_repeat('a', 32)])),
            );
        }
    }
}
