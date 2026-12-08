<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SettingsTemplateTest extends TestCase
{
    public function testDeviceLoadFailureIsNotPresentedAsAnEmptyList(): void
    {
        $controller = (string) file_get_contents(ROOT_DIR . '/src/Pages/SettingsController.php');
        $template = (string) file_get_contents(TEMPLATES_DIR . '/settings/index.twig');

        $this->assertStringContainsString("'push_devices_error' => \$devicesError", $controller);
        $this->assertStringContainsString('Log::logException', $controller);
        $this->assertStringContainsString('{% if push_devices_error %}', $template);
        $this->assertStringContainsString("t('settings.devices_error')", $template);
        $this->assertStringContainsString('{% elseif push_devices is empty %}', $template);
    }

    public function testImportSectionKeepsNativeAndPlaybackReportingSourcesSeparate(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/settings/index.twig');

        $this->assertIsString($template);
        $this->assertStringContainsString('action="/api/history-csv.php"', $template);
        $this->assertStringContainsString('action="/api/playback-reporting.php"', $template);
        $this->assertStringContainsString('name="commit"', $template);
        $this->assertStringContainsString('data-import-dropzone', $template);
        $this->assertStringContainsString('id="import-history"', $template);
        $this->assertStringContainsString('name="jellydash_history"', $template);
        $this->assertStringContainsString('name="playback_reporting"', $template);
        $this->assertStringContainsString('data-import-source="jellydash"', $template);
        $this->assertStringContainsString('data-import-source="playback-reporting"', $template);
        $this->assertStringContainsString('Jellydash CSV', $template);
        $this->assertStringContainsString("t('history.import_plugin_help')", $template);
        $this->assertStringContainsString('data-import-plugin', $template);
        $this->assertStringContainsString("t('history.import_server_plugin')", $template);
        $this->assertStringContainsString('data-import-alt', $template);
        $this->assertStringContainsString("t('history.import_section_help')", $template);
        $this->assertStringContainsString('data-import-plugin-broken-note', $template);
        $this->assertStringContainsString('history-import.js?v={{ asset_revision }}', $template);
        $this->assertStringContainsString('https://github.com/jellyfin/jellyfin-plugin-playbackreporting/pull/131', $template);
        $this->assertStringContainsString('value="plugin"', $template);
        $this->assertStringNotContainsString('Import file', $template);
        $this->assertStringNotContainsString('value="tsv"', $template);
        $this->assertStringNotContainsString('value="sqlite"', $template);

        $dialog = (string) file_get_contents(TEMPLATES_DIR . '/_import_history_dialog.twig');
        $this->assertStringContainsString('data-import-history-kicker', $dialog);
    }

    public function testChangedSettingsExposeAnImmediateSaveAction(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/settings/index.twig');
        $script = file_get_contents(ROOT_DIR . '/public/assets/js/settings-dirty.js');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/settings.css');

        $this->assertIsString($template);
        $this->assertIsString($script);
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString('id="settings-form"', $template);
        $this->assertStringContainsString('data-settings-dirty-bar hidden', $template);
        $this->assertStringContainsString('form="settings-form"', $template);
        $this->assertStringContainsString('settings-dirty.js?v={{ asset_revision }}', $template);
        $this->assertStringContainsString("form.addEventListener('change', sync)", $script);
        $this->assertStringContainsString("window.addEventListener('beforeunload'", $script);
        $this->assertStringContainsString('.settings-dirty-bar[hidden]', $stylesheet);
    }

    public function testMonitoringAndNotificationExclusionsStaySeparate(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/settings/index.twig');

        $this->assertIsString($template);
        $this->assertStringContainsString("<strong>{{ t('settings.exclusions') }}", $template);
        $this->assertStringContainsString('{{ primary_exclusion_name }}', $template);
        $this->assertStringContainsString("<legend>{{ t('settings.monitoring') }}</legend>", $template);
        $this->assertStringContainsString('name="monitoring_ignore[]"', $template);
        $this->assertStringContainsString('name="monitoring_ignore_extra"', $template);
        $this->assertStringContainsString("t('settings.monitoring_warning')", $template);
        $this->assertStringContainsString("<legend>{{ t('settings.notifications') }}</legend>", $template);
        $this->assertStringContainsString('name="push_ignore[]"', $template);
        $this->assertStringContainsString('name="push_ignore_extra"', $template);
    }

    public function testMonitoringExclusionSettingUsesEnvironmentFallbackAndSavesEmptySelections(): void
    {
        $controller = file_get_contents(ROOT_DIR . '/src/Pages/SettingsController.php');
        $request = file_get_contents(ROOT_DIR . '/operations/@request.php');
        $environment = file_get_contents(ROOT_DIR . '/.env.example');

        $this->assertIsString($controller);
        $this->assertIsString($request);
        $this->assertIsString($environment);
        $this->assertStringContainsString("AppSettings::get('ignore_users')", $controller);
        $this->assertStringContainsString("Config::get('IGNORE_USERS', '')", $controller);
        $this->assertStringContainsString('users(true)', $controller);
        $this->assertStringContainsString("AppSettings::set('ignore_users', ExclusionList::storedValue(", $request);
        $this->assertStringContainsString("ExclusionList::fromForm(\$monitoringIgnore, (string) (\$_POST['monitoring_ignore_extra'] ?? ''))", $request);
        $this->assertStringContainsString('IGNORE_USERS=', $environment);
        $this->assertStringNotContainsString("requestIs('upload')", $request);
        $this->assertFileDoesNotExist(ROOT_DIR . '/src/Upload.php');
    }

    public function testSettingsUseOneResponsiveWorkspace(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/settings/index.twig');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/settings.css');

        $this->assertIsString($template);
        $this->assertIsString($stylesheet);
        $this->assertStringContainsString('/assets/css/settings.css?v={{ asset_revision }}', $template);
        $this->assertStringContainsString('class="settings-page"', $template);
        $this->assertStringContainsString('class="settings-workspace"', $template);
        $this->assertStringContainsString('class="settings-layout"', $template);
        $this->assertStringContainsString('class="settings-card-head"', $template);
        $this->assertStringContainsString('class="settings-card-mark"', $template);
        $this->assertStringContainsString('class="settings-card-actions"', $template);
        $this->assertStringContainsString('name="settings_section" value="general"', $template);
        $this->assertStringContainsString('name="settings_section" value="downloads"', $template);
        $this->assertStringContainsString('name="settings_section" value="short-plays"', $template);
        $this->assertStringContainsString('name="settings_section" value="exclusions"', $template);
        $this->assertStringNotContainsString('settings-header-save', $template);
        $this->assertStringNotContainsString('class="settings-actions"', $template);
        $this->assertStringContainsString('.settings-workspace {', $stylesheet);
        $this->assertStringContainsString('.settings-panel[hidden]', $stylesheet);
        $this->assertStringContainsString('.settings-server-tabs {', $stylesheet);
    }

    public function testSettingsNavigationLinksToVisibleSectionsWithoutBreakingAnchors(): void
    {
        $template = file_get_contents(TEMPLATES_DIR . '/settings/index.twig');
        $nav = file_get_contents(TEMPLATES_DIR . '/settings/_navigation.twig');
        $stylesheet = file_get_contents(ROOT_DIR . '/public/assets/css/settings.css');
        $login = file_get_contents(TEMPLATES_DIR . '/login.twig');
        $libraries = file_get_contents(TEMPLATES_DIR . '/libraries/index.twig');

        $this->assertIsString($template);
        $this->assertIsString($nav);
        $this->assertIsString($stylesheet);
        $this->assertIsString($login);
        $this->assertIsString($libraries);
        $this->assertStringContainsString('/assets/css/login.css?v={{ asset_revision }}', $login);
        $this->assertStringContainsString('/assets/css/libraries.css?v={{ asset_revision }}', $libraries);
        $this->assertStringContainsString("include 'settings/_navigation.twig'", $template);
        $this->assertStringContainsString('id="settings-downloads"', $template);
        $this->assertStringContainsString('id="settings-general"', $template);
        $this->assertStringContainsString('id="settings-seerr"', $template);
        $this->assertStringContainsString('id="settings-exclusions"', $template);
        $this->assertStringContainsString('id="system-status"', $template);
        $this->assertStringContainsString('id="import-history"', $template);
        $this->assertStringContainsString('settings-nav.js?v={{ asset_revision }}', $template);
        $this->assertStringContainsString('class="settings-section-nav"', $nav);
        $this->assertStringContainsString('data-settings-nav', $nav);
        $this->assertStringContainsString('data-settings-nav-toggle', $nav);
        $this->assertStringContainsString('.settings-section-nav {', $stylesheet);
        $this->assertStringContainsString('.settings-nav-trigger {', $stylesheet);
    }
}
