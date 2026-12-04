<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class HistoryLibraryUpgradeFrontendTest extends TestCase
{
    public function testHideAndReopenDoNotLeaveExtraPollingLoops(): void
    {
        $script = ROOT_DIR . '/tests/frontend/history-upgrade.test.js';
        exec(sprintf('node %s 2>&1', escapeshellarg($script)), $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertContains('History upgrade state tests passed.', $output);
    }

    public function testUpgradeDialogIsGlobalAndCanBeHiddenAndReopenedWhileRunning(): void
    {
        $shell = (string) file_get_contents(TEMPLATES_DIR . '/_shell.twig');
        $dialog = (string) file_get_contents(TEMPLATES_DIR . '/_history_library_upgrade_dialog.twig');
        $script = (string) file_get_contents(ROOT_DIR . '/public/assets/js/history-library-upgrade.js');

        $this->assertStringContainsString('_history_library_upgrade_dialog.twig', $shell);
        $this->assertStringContainsString(
            '/assets/js/history-library-upgrade.js?v={{ asset_revision }}',
            $shell,
        );
        $this->assertStringContainsString('data-history-library-upgrade', $dialog);
        $this->assertStringContainsString('role="progressbar"', $dialog);
        $this->assertStringContainsString('data-history-library-upgrade-close', $dialog);
        $this->assertStringContainsString('data-history-library-upgrade-complete', $dialog);
        $this->assertStringContainsString("dialog.addEventListener('cancel'", $script);
        $this->assertStringContainsString('event.preventDefault()', $script);
        $this->assertStringContainsString('data-history-library-upgrade-retry', $dialog);
        $this->assertStringContainsString('data-history-library-upgrade-hide', $dialog);
        $this->assertStringContainsString('data-history-library-upgrade-continue', $dialog);
        $this->assertStringContainsString('data-history-library-upgrade-reopen', $dialog);
        $this->assertStringContainsString('hideForNow', $script);
        $this->assertStringContainsString("reopenButton.addEventListener('click'", $script);
        $this->assertStringContainsString('completeActions.hidden = false', $script);
        $this->assertStringContainsString('closeButton.focus()', $script);
    }

    public function testUpgradeUsesResumableBatchesAndDelaysReleaseHighlights(): void
    {
        $upgrade = (string) file_get_contents(ROOT_DIR . '/public/assets/js/history-library-upgrade.js');
        $release = (string) file_get_contents(ROOT_DIR . '/public/assets/js/release-highlights.js');
        $api = (string) file_get_contents(ROOT_DIR . '/public/api/history-library-upgrade.php');

        $this->assertStringContainsString('/api/history-library-upgrade.php', $upgrade);
        $this->assertStringContainsString("request('POST')", $upgrade);
        $this->assertStringContainsString("'X-CSRF-Token'", $upgrade);
        $this->assertStringContainsString('window.jellydashUpgradeReady', $upgrade);
        $this->assertStringContainsString('window.jellydashUpgradeReady', $release);
        $this->assertStringContainsString('upgradeReady.then', $release);
        $this->assertStringContainsString('Csrf::validateHeader()', $api);
        $this->assertStringContainsString('HistoryLibraryBackfillService', $api);
        $this->assertStringContainsString('if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL))', $api);
    }
    public function testBrowserFixtureRendersTheActualPartial(): void
    {
        $previous = $_GET;
        try {
            foreach (['en', 'cs'] as $locale) {
                $_GET['lang'] = $locale;
                ob_start();
                include ROOT_DIR . '/tests/fixtures/history-upgrade-browser.php';
                $html = (string) ob_get_clean();
                self::assertStringContainsString('data-history-library-upgrade', $html);
                self::assertStringContainsString('data-jellydash-i18n=', $html);
                self::assertStringContainsString('aria-label="', $html);
                self::assertStringNotContainsString('{{', $html);
                self::assertStringNotContainsString('{%', $html);
            }
        } finally {
            $_GET = $previous;
        }
    }

}
