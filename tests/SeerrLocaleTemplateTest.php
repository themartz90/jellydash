<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class SeerrLocaleTemplateTest extends TestCase
{
    public function testFileRemovalStatesRemainDistinctAndEscapeSuppliedData(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $target = ['token' => 'opaque', 'title' => '<Film>', 'is4k' => true, 'type' => 'tv', 'service' => 'Server & Co'];
        $html = $twig->render('jellyseerr/_file_removal.twig', ['target' => $target]);
        self::assertStringContainsString('&lt;Film&gt;', $html);
        self::assertStringContainsString('Server &amp; Co', $html);
        self::assertStringContainsString($translator->text('seerr.file_scope_tv', ['edition' => '4K', 'service' => 'Server &amp; Co']), $html);
        self::assertStringNotContainsString('<Film>', $html);
        foreach (['movie', 'tv'] as $type) {
            foreach ([false, true] as $is4k) {
                $target['type'] = $type;
                $target['is4k'] = $is4k;
                $rendered = $twig->render('jellyseerr/_file_removal.twig', ['target' => $target]);
                $edition = $is4k ? '4K' : $translator->text('seerr.standard');
                $scope = $translator->text('seerr.file_scope_' . $type, ['edition' => $edition, 'service' => 'Server &amp; Co']);
                self::assertStringContainsString($scope, $rendered);
            }
        }
        $empty = $twig->render('jellyseerr/_file_removal.twig', ['target' => null]);
        self::assertStringContainsString($translator->text('seerr.file_unavailable'), $empty);
        self::assertStringNotContainsString('data-file-token', $empty);
    }

    public function testDetailUsesLocalizedDateAndPreservesRequestIdentity(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'UTC');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $request = [
            'requestId' => 1234, 'title' => 'Unknown title', 'missingTitle' => false,
            'managementVersion' => 'v1', 'statusKind' => 'approved', 'statusLabel' => 'Approved',
            'requester' => 'A', 'mediaType' => 'movie', 'year' => null, 'posterUrl' => null,
            'is4k' => false, 'requestedAt' => '2025-11-03T14:30:00+00:00',
            'requestedAtLabel' => $translator->date(1762180200) . ', ' . $translator->time(1762180200),
        ];
        $context = ['request' => $request, 'state' => 'ready', 'can_manage' => true,
            'check_jellyfin_link' => false, 'can_remove_files' => false];
        $html = $twig->render('jellyseerr/_detail.twig', $context);
        self::assertStringContainsString($request['requestedAtLabel'], $html);
        self::assertStringContainsString($translator->text('seerr.delete_title', ['title' => 'Unknown title']), $html);
        $context['request']['missingTitle'] = true;
        $html = $twig->render('jellyseerr/_detail.twig', $context);
        self::assertStringContainsString($translator->text('seerr.delete_id', ['id' => '1234']), $html);
        $context['request']['requestedAt'] = 'not a date';
        unset($context['request']['requestedAtLabel']);
        $html = $twig->render('jellyseerr/_detail.twig', $context);
        self::assertStringNotContainsString('<time ', $html);

        $controller = new \Mk\Framework\Pages\JellyseerrController(new \Mk\Framework\View($translator));
        $method = new ReflectionMethod($controller, 'localizeCard');
        $localized = $method->invoke($controller, $request);
        self::assertSame($translator->date(1762180200) . ', ' . $translator->time(1762180200), $localized['requestedAtLabel']);
        $request['requestedAt'] = 'not a date';
        unset($request['requestedAtLabel']);
        self::assertArrayNotHasKey('requestedAtLabel', $method->invoke($controller, $request));
    }

}
