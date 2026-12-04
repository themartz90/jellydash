<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class LibraryOverviewFrontendTest extends TestCase
{
    public function testLibraryCardsUseBoundedMetricsAndExposeUnavailableCounts(): void
    {
        $script = (string) file_get_contents(ROOT_DIR . '/public/assets/js/libraries.js');

        $this->assertStringContainsString("stat(library.kind === 'mixed' ? t('playable_items'", $script);
        $this->assertStringContainsString('library.playbackAvailable === false', $script);
        $this->assertStringContainsString("playbackUnavailable ? t('playback_unavailable'", $script);
        $this->assertStringContainsString('Live item counts are unavailable.', $script);
        $this->assertStringContainsString("payload.partial || payload.stale ? 'warning' : 'ok'", $script);
        $this->assertStringNotContainsString("stat('Total Time', library.totalTime)", $script);
        $this->assertStringNotContainsString("stat('Library Size', library.size)", $script);
    }

    public function testLibraryLoadingSummaryMatchesTheLiveMetrics(): void
    {
        $template = (string) file_get_contents(ROOT_DIR . '/templates/libraries/index.twig');

        $this->assertStringContainsString("['title', 'total_items', 'total_playback', 'total_plays']", $template);
        $this->assertStringNotContainsString('Storage Used', $template);
    }

    public function testLibraryFailureAndEmptyStatesUseSettledGenericCopy(): void
    {
        exec(sprintf('node %s 2>&1', escapeshellarg(ROOT_DIR . '/tests/frontend/libraries-state.test.js')), $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertContains('Libraries state tests passed.', $output);
    }
}
