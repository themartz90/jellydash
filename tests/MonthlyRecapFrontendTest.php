<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MonthlyRecapFrontendTest extends TestCase
{
    public function testDayHistoryBehaviorExecutesInNode(): void
    {
        $script = ROOT_DIR . '/tests/frontend/recap-day-history.test.js';
        exec(sprintf('node %s 2>&1', escapeshellarg($script)), $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertContains('Recap day History frontend tests passed.', $output);
    }
}
