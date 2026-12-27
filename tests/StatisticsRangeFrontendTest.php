<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class StatisticsRangeFrontendTest extends TestCase
{
    public function testRangePickerExposesTheDefaultViewAction(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/statistics/index.twig');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/dashboard.css');
        $controller = file_get_contents(ROOT_DIR . '/src/Pages/StatisticsController.php');
        $request = file_get_contents(ROOT_DIR . '/operations/@request.php');

        $this->assertIsString($template);
        $this->assertIsString($stylesheet);
        $this->assertIsString($controller);
        $this->assertIsString($request);
        $this->assertStringContainsString('class="statistics-range-picker"', $template);
        $this->assertStringContainsString("t('statistics.viewing_period')", $template);
        $this->assertStringContainsString("t('statistics.default_view')", $template);
        $this->assertStringContainsString("t('statistics.make_default')", $template);
        $this->assertStringContainsString('name="csrf_token"', $template);
        $this->assertStringContainsString('aria-current="page"', $template);
        $this->assertStringContainsString('.statistics-range-control a.is-active', $stylesheet);
        $this->assertStringContainsString("AppSettings::get('statistics_default_range')", $controller);
        $this->assertStringContainsString('->cachedData($range)', $controller);
        $this->assertStringContainsString("AppSettings::set('statistics_default_range'", $request);
        $this->assertStringContainsString("requestIs('statistics-default')", $request);
    }

    public function testTrendAndCoverageValuesAreExposedInTheStatisticsMarkup(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/statistics/index.twig');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/dashboard.css');

        $this->assertIsString($template);
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString("t('statistics.trend_link', {period: bar.periodLabel, value: bar.value})", $template);
        $this->assertStringContainsString('<a href="{{ bar.href }}"', $template);
        $this->assertStringContainsString('coverage: stats.codecCoverage', $template);
        $this->assertStringContainsString('coverage: stats.reasonCoverage', $template);
        $this->assertStringContainsString('width: {{ user.share }}', $template);
        $this->assertStringContainsString(".stats-trend-bars i {\n    width: min(30px, 100%);\n    min-height: 0;", $stylesheet);
    }

    public function testPlaybackDrilldownsAreLinksWithMobileFriendlyTargets(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/statistics/index.twig');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/dashboard.css');

        $this->assertIsString($template);
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString('class="stats-kpi-link" href="{{ kpi.href }}"', $template);
        $this->assertStringContainsString("{% set user_target = user.profileHref|default(user.href|default('')) %}", $template);
        $this->assertStringContainsString('class="stats-user-row stats-user-link" href="{{ user_target }}"', $template);
        $this->assertStringContainsString('class="stats-user-table-row stats-user-table-link" href="{{ user_target }}"', $template);
        $this->assertStringContainsString('{% if user_target %}', $template);
        $this->assertStringContainsString('.stats-kpi-link:focus-visible,', $stylesheet);
        $this->assertStringContainsString(".stats-user-link {\n    min-height: 44px;", $stylesheet);
        $this->assertStringContainsString('class="stats-legend-row stats-drilldown-link" href="{{ item.href }}"', $template);
        $this->assertStringContainsString('class="stats-ranked-row stats-drilldown-link" href="{{ item.href }}"', $template);
        $this->assertStringContainsString('class="stats-bar-row stats-drilldown-link" href="{{ item.href }}"', $template);
        $this->assertStringContainsString('class="stats-client-name-link" href="{{ item.href }}"', $template);
        $this->assertStringContainsString('class="stats-stack-filter-links"', $template);
        $this->assertStringContainsString('href="{{ item.directHref }}"', $template);
        $this->assertStringContainsString('href="{{ item.transcodeHref }}"', $template);
        $this->assertStringContainsString('.stats-drilldown-link:focus-visible,', $stylesheet);
        $this->assertStringContainsString('.stats-stack-filter-links a {', $stylesheet);
        $this->assertStringContainsString('min-height: 44px;', $stylesheet);
    }

    public function testStatisticsExplainsThatBreakdownsOpenHistory(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/statistics/index.twig');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/dashboard.css');

        $this->assertIsString($template);
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString('class="stats-history-hint"', $template);
        $this->assertStringContainsString("t('statistics.drilldown_help')", $template);
        $this->assertStringContainsString('.stats-history-hint {', $stylesheet);
        $this->assertStringContainsString(".stats-history-hint svg {\n    width: 16px;", $stylesheet);
        $this->assertStringContainsString('stroke: currentColor;', $stylesheet);
        $this->assertStringContainsString('.stats-user-table-link:active,', $stylesheet);
    }
}
