<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\LocalizedImageUrl;
use Mk\Framework\I18n\ReleaseCatalog;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Thin Twig renderer. Knows nothing about routing or page data; controllers
 * pass it a template name and a data array.
 */
class View
{
    public const ASSET_REVISION = '20261231-playback-reports';

    private Environment $twig;
    private Translator $translator;

    public function __construct(?Translator $translator = null)
    {
        $loader = new FilesystemLoader(TEMPLATES_DIR);

        // Module templates live under a namespace matching the module name,
        // e.g. "@example/index.twig".
        foreach (Modules::templatePaths() as $namespace => $dir) {
            $loader->addPath($dir, $namespace);
        }

        $this->twig = new Environment($loader, [
            // No compiled cache in debug/dev (always fresh); file cache in production.
            'cache' => Config::isDebug() ? false : self::twigCachePath(),
            'auto_reload' => Config::isDebug(),
            'debug' => Config::isDebug(),
        ]);

        $translator ??= LocalePreference::translator();
        $this->translator = $translator;
        $languageChoices = $translator->selectableLocales();
        $this->twig->addGlobal('ui_locale', $translator->locale);
        $this->twig->addGlobal('ui_language_choices', $languageChoices);
        $this->twig->addGlobal('ui_language_choice_available', count($languageChoices) > 1);
        $this->twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $this->twig->addFunction(new TwigFunction('locale_number', $translator->number(...)));
        $this->twig->addFunction(new TwigFunction('locale_image_url', static fn (string $url): string => LocalizedImageUrl::pin($url, $translator->locale)));
        $this->twig->addFunction(new TwigFunction('locale_date', $translator->date(...)));
        $this->twig->addFunction(new TwigFunction('locale_calendar_date', $translator->calendarDate(...)));
        $this->twig->addFunction(new TwigFunction('locale_duration', $translator->duration(...)));
        $this->twig->addFunction(new TwigFunction('i18n_payload', $translator->browserPayload(...)));
        $this->twig->addFunction(new TwigFunction('i18n_domain_keys', $translator->domainKeys(...)));
        $this->twig->addFunction(new TwigFunction('release_i18n_payload', static fn (string $version): string => ReleaseCatalog::payload(new Catalog(ROOT_DIR . '/locales'), $translator, $version)));
        $playback = new Jellyfin\NowPlayingPresentation($translator);
        $this->twig->addFunction(new TwigFunction('playback_stream', $playback->stream(...)));
        $this->twig->addFunction(new TwigFunction('playback_stats', $playback->stats(...)));

        // Expose the CSRF token to every template (for forms).
        $navigationServers = [];
        try {
            foreach (JellyfinRuntime::connections(Container::db()) as $connection) {
                $navigationServers[] = ['id' => $connection->id, 'enabled' => $connection->enabled && $connection->configured()];
            }
        } catch (\Throwable) {
            // Leave destinations unqualified if the registry cannot be read.
        }
        $this->twig->addGlobal('multi_server_navigation_enabled', count($navigationServers) > 1);
        $this->twig->addGlobal('navigation_servers', $navigationServers);
        $this->twig->addGlobal('csrf_token', Csrf::token());
        $this->twig->addGlobal('asset_revision', self::ASSET_REVISION);

        // Web Push: the public VAPID key the browser needs to subscribe, and
        // whether notifications are switched on. Absent key => the toggle hides.
        $this->twig->addGlobal('vapid_public_key', Config::get('VAPID_PUBLIC_KEY'));
        $this->twig->addGlobal('push_enabled', Config::bool('PUSH_ENABLED', true));
        $this->twig->addGlobal(
            'push_enrollment_allowed',
            (new Authorization())->can(Authorization::CAPABILITY_ENROLL_PUSH),
        );

        // Sidebar subtitle under the brand: user-configurable, empty hides it.
        $this->twig->addGlobal('server_label', AppSettings::get('server_label'));
        $this->twig->addGlobal('show_server_stats', AppSettings::bool('show_server_stats', true));
        $this->twig->addGlobal('show_recently_added', AppSettings::bool('show_recently_added', true));
        $this->twig->addGlobal('history_library_upgrade_complete', self::isHistoryLibraryUpgradeComplete());
        $downloadsEnabled = Downloads\Feature::enabled();
        $this->twig->addGlobal('downloads_enabled', $downloadsEnabled);

        // Jellyseerr nav entry only shows once the integration is configured.
        $this->twig->addGlobal('seerr_enabled', (new Jellyseerr\JellyseerrClient())->isConfigured());

        $downloadsConfigured = false;
        if ($downloadsEnabled) {
            try {
                $downloadsConfigured = (new Integrations\ConnectionRepository())->all() !== [];
            } catch (\Throwable) {
                $downloadsConfigured = false;
            }
        }
        $this->twig->addGlobal('downloads_configured', $downloadsConfigured);
        $arrsConfigured = false;
        try {
            $arrsConfigured = (new Arrs\ArrConnectionRepository())->hasEnabled();
        } catch (\Throwable) {
            $arrsConfigured = false;
        }
        $this->twig->addGlobal('arrs_configured', $arrsConfigured);
        $this->twig->addGlobal('downloads_can_manage', Downloads\DownloadAccess::canManage());
        $this->twig->addGlobal('server_activity_allowed', (new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL));
        $this->twig->addGlobal('movie_recovery_allowed', trim(JellyfinRuntime::connection()->endpoint) !== ''
            && (new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL));

        // App version (VERSION file at the repo root), shown in the sidebar.
        $this->twig->addGlobal('app_version', self::version());

        // Optional authentication: the sidebar shows a sign-out row when on.
        $this->twig->addGlobal('auth_enabled', AuthMode::isEnabled());

        // Module contributions: sidebar entries + globally loaded assets.
        $moduleAssets = Modules::globalAssets();
        $this->twig->addGlobal('module_nav', Modules::navItems());
        $this->twig->addGlobal('module_styles', $moduleAssets['styles']);
        $this->twig->addGlobal('module_scripts', $moduleAssets['scripts']);
    }

    public function render(string $template, array $data = []): void
    {
        echo $this->twig->load($template . '.twig')->render($data);
    }

    public function translator(): Translator
    {
        return $this->translator;
    }

    public function exists(string $template): bool
    {
        return file_exists(TEMPLATES_DIR . $template . '.twig');
    }

    public static function twigCachePath(): string
    {
        return CACHE_DIR . '/twig/' . hash('sha256', self::version() . "\0" . self::ASSET_REVISION . "\0" . Modules::templateFingerprint());
    }

    private static function isHistoryLibraryUpgradeComplete(): bool
    {
        $raw = AppSettings::get(Jellyfin\HistoryLibraryBackfillService::STATE_KEY);
        if ($raw === null || $raw === '') {
            return false;
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return false;
        }

        return is_array($decoded) && ($decoded['state'] ?? null) === 'complete';
    }

    public static function version(): string
    {
        static $version = null;

        if ($version === null) {
            $file = ROOT_DIR . '/VERSION';
            $version = is_file($file) ? trim((string) file_get_contents($file)) : '';
            $version = $version !== '' ? $version : 'dev';
        }

        return $version;
    }
}
