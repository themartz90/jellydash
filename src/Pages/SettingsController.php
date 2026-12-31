<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use DateTimeImmutable;
use DateTimeZone;
use Mk\Framework\AccountService;
use Mk\Framework\AppSettings;
use Mk\Framework\Arrs\ArrConnectionService;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Controller;
use Mk\Framework\Downloads\Feature;
use Mk\Framework\ExclusionList;
use Mk\Framework\Health\HistoryCoverage;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinReadContext;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\Jellyfin\SecondaryServerExclusions;
use Mk\Framework\Jellyfin\CompletionThreshold;
use Mk\Framework\Jellyfin\MinimumViewingTime;
use Mk\Framework\JellyfinConnectionWeb;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyseerr\SeerrConfigService;
use Mk\Framework\Log;
use Mk\Framework\Main;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Notifications\NotificationChannelConfigService;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Push\NotificationLibraryExclusions;
use Mk\Framework\Push\PushDeviceCapability;
use Mk\Framework\Push\PushSubscriptionRepository;

/**
 * The Settings page: user preferences stored in the DB (AppSettings), as
 * opposed to infrastructure config which stays in the environment.
 */
final class SettingsController extends Controller
{
    public function handle(): void
    {
        $authorization = new Authorization();
        $authEnabled = AuthMode::isEnabled();
        $verifiedUser = $authEnabled ? $authorization->verifiedUser() : null;
        $userId = $verifiedUser !== null ? $verifiedUser['id'] : null;
        $canManageGlobal = $authorization->can(Authorization::CAPABILITY_MANAGE_GLOBAL);
        $canManageAccounts = $authorization->isOwner();
        $canChangeOwnPassword = $authEnabled && $verifiedUser !== null;
        $accountService = $canManageAccounts ? new AccountService() : null;
        $canManagePush = $authorization->can(Authorization::CAPABILITY_MANAGE_OWN_PUSH);
        $canManageAllPush = $authorization->can(Authorization::CAPABILITY_MANAGE_ALL_PUSH);
        $seerrConnection = $canManageGlobal ? (new SeerrConfigService())->present() : null;
        $arrsConnections = $canManageGlobal ? (new ArrConnectionService())->presentAll() : null;
        $arrsSearchControls = $canManageGlobal ? AppSettings::arrSearchControls($authEnabled) : null;
        $notificationChannels = $canManageGlobal ? (new NotificationChannelConfigService())->presentAll() : null;
        $seerrConfigured = $canManageGlobal && ($seerrConnection['configured'] ?? false);
        $seerrManagement = $canManageGlobal ? AppSettings::seerrRequestManagement($authEnabled) : null;
        $seerrFileRemoval = $canManageGlobal ? AppSettings::seerrFileRemoval($authEnabled) : null;

        // Library names for the trending-exclusion checkboxes. A Jellyfin
        // outage degrades to a free-text field instead of an error page.
        $libraries = null;
        if ($canManageGlobal) {
            try {
                $libraries = (new JellyfinClient())->libraryNames();
            } catch (\Throwable) {
                $libraries = null;
            }
        }

        // Include monitoring-excluded users so they can still be unchecked.
        $users = [];
        if ($canManageGlobal) {
            try {
                $users = (new PlayHistoryRepository())->users(true);
            } catch (\Throwable) {
                $users = [];
            }
        }

        $devices = [];
        $devicesError = false;
        if ($canManagePush) {
            try {
                $devices = (new PushSubscriptionRepository())->devices(
                    $userId,
                    $canManageAllPush,
                    $authEnabled,
                    (new PushDeviceCapability())->existingHash(),
                );
            } catch (\Throwable $e) {
                $devicesError = true;
                Log::logException(new \RuntimeException('Could not load notification devices.', previous: $e));
            }
        }

        $excluded = ExclusionList::parse(
            AppSettings::get('trending_exclude_libraries')
                ?? (string) Config::get('TRENDING_EXCLUDE_LIBRARIES', '')
        );
        $ignoredUsers = ExclusionList::parse(
            AppSettings::get('push_ignore_users')
                ?? (string) Config::get('PUSH_IGNORE_USERS', '')
        );
        $ignoredLibraries = NotificationLibraryExclusions::names();
        $monitoringIgnoredUsers = ExclusionList::parse(
            AppSettings::get('ignore_users')
                ?? (string) Config::get('IGNORE_USERS', '')
        );

        // Excluded names that aren't among the discovered libraries (renamed
        // or Jellyfin briefly down when they were saved) still need showing.
        $knownLower = array_map('mb_strtolower', $libraries ?? []);
        $extraExcluded = array_values(array_filter(
            $excluded,
            static fn (string $name): bool => !in_array(mb_strtolower($name), $knownLower, true)
        ));
        $extraIgnoredLibraries = array_values(array_filter(
            $ignoredLibraries,
            static fn (string $name): bool => !in_array(mb_strtolower($name), $knownLower, true)
        ));

        // Same for ignored users the history table hasn't seen yet.
        $knownUsersLower = array_map('mb_strtolower', $users);
        $extraIgnored = array_values(array_filter(
            $ignoredUsers,
            static fn (string $name): bool => !in_array(mb_strtolower($name), $knownUsersLower, true)
        ));
        $extraMonitoringIgnored = array_values(array_filter(
            $monitoringIgnoredUsers,
            static fn (string $name): bool => !in_array(mb_strtolower($name), $knownUsersLower, true)
        ));

        foreach ($devices as &$device) {
            if ($device['label'] === 'Browser notification device') {
                $device['label'] = $this->view->translator()->textOr('settings.browser_device', $device['label']);
            }
            $device['created_at_label'] = $this->deviceDateLabel($device['created_at']);
            $device['last_success_at_label'] = $this->deviceDateLabel($device['last_success_at']);
        }
        unset($device);

        $importServers = [];
        $exportServers = [];
        $enabledSecondaryServers = [];
        $requireImportServer = false;
        $historyExportAvailable = false;
        $exportUsers = [];
        $exportLibraries = [];
        $exportClients = [];
        if ($canManageGlobal) {
            $database = Container::db();
            $connections = JellyfinRuntime::connections($database);
            $multipleConnections = count($connections) > 1;
            $requireImportServer = $multipleConnections;
            foreach ($connections as $connection) {
                if (!$connection->configured()) {
                    continue;
                }
                $name = $connection->displayName($this->view->translator()->text('playback.multi_primary'));
                $exportServers[] = [
                    'id' => $connection->id,
                    'name' => $name,
                ];
                if ($connection->enabled) {
                    $importServers[] = [
                        'id' => $connection->id,
                        'name' => $name,
                    ];
                    if ($connection->id !== JellyfinConnection::PRIMARY_ID) {
                        $enabledSecondaryServers[] = [
                            'id' => $connection->id,
                            'name' => $name,
                        ];
                    }
                }
                try {
                    $historyRepo = $multipleConnections
                        ? (new JellyfinReadContext($database, $connection, true))->history()
                        : new PlayHistoryRepository();
                    if ($historyRepo->totalRows() > 0) {
                        $historyExportAvailable = true;
                        $exportUsers = array_merge($exportUsers, $historyRepo->users());
                        $exportLibraries = array_merge($exportLibraries, $historyRepo->libraries());
                        $exportClients = array_merge($exportClients, $historyRepo->clients());
                    }
                } catch (\Throwable) {
                    // Keep Settings usable if a server's history table is unavailable.
                }
            }
            if ($exportServers === []) {
                try {
                    $historyRepo = new PlayHistoryRepository();
                    if ($historyRepo->totalRows() > 0) {
                        $historyExportAvailable = true;
                        $exportUsers = $historyRepo->users();
                        $exportLibraries = $historyRepo->libraries();
                        $exportClients = $historyRepo->clients();
                    }
                } catch (\Throwable) {
                }
            }
            $exportUsers = array_values(array_unique($exportUsers));
            $exportLibraries = array_values(array_unique($exportLibraries));
            $exportClients = array_values(array_unique($exportClients));
            natcasesort($exportUsers);
            natcasesort($exportLibraries);
            natcasesort($exportClients);
            $exportUsers = array_values($exportUsers);
            $exportLibraries = array_values($exportLibraries);
            $exportClients = array_values($exportClients);
        }
        $requestedImportServer = Main::captureGetString('server') ?? '';
        $selectedImportServer = '';
        foreach ($importServers as $server) {
            if ($server['id'] === $requestedImportServer) {
                $selectedImportServer = $requestedImportServer;
                break;
            }
        }
        $selectedExportServer = $selectedImportServer !== ''
            ? $selectedImportServer
            : ($exportServers[0]['id'] ?? JellyfinConnection::PRIMARY_ID);

        $exclusionForm = null;
        $exclusionId = $_GET['exclusions'] ?? null;
        if ($canManageGlobal && is_string($exclusionId)) {
            $target = JellyfinReadWeb::activeConnection($exclusionId);
            if ($target !== null && $target->id !== JellyfinConnection::PRIMARY_ID) {
                $rules = (new SecondaryServerExclusions(Container::db(), $target->id))->read();
                $exclusionForm = ['id' => $target->id, 'name' => $target->name, 'revision' => $target->revision,
                    'fields' => array_map(ExclusionList::csvFieldValue(...), $rules)];
            }
        }

        $allowedSections = ['general', 'system'];
        if ($canManageAccounts || $canChangeOwnPassword) {
            $allowedSections[] = 'accounts';
        }
        if ($canManageGlobal) {
            array_push($allowedSections, 'connections', 'notifications', 'tracking', 'data');
        } elseif ($canManagePush) {
            $allowedSections[] = 'notifications';
        }
        $requestedSection = Main::captureGetString('section') ?? '';
        if (in_array($requestedSection, $allowedSections, true)) {
            $activeSection = $requestedSection;
        } elseif ($canManageGlobal && $exclusionForm !== null) {
            $activeSection = 'tracking';
        } elseif ($canManageGlobal && ($selectedImportServer !== '' || isset($_GET['imported']) || isset($_GET['import_error']))) {
            $activeSection = 'data';
        } else {
            $activeSection = 'general';
        }

        $primaryServerName = $canManageGlobal
            ? JellyfinRuntime::connection()->displayName($this->view->translator()->text('playback.multi_primary'))
            : null;

        $this->render('settings/index', [
            'layout' => $this->layout([
                'title' => 'Settings',
                'title_key' => 'settings.title',
                'page' => 'settings',
                'hide_footer' => true,
            ]),
            'saved' => isset($_GET['saved']),
            'active_section' => $activeSection,
            'can_manage_global' => $canManageGlobal,
            'auth_enabled_effective' => $authEnabled,
            'auth_env_enforced' => AuthMode::envEnforcesLogin(),
            'can_manage_accounts' => $canManageAccounts,
            'can_change_own_password' => $canChangeOwnPassword,
            'current_account' => $verifiedUser,
            'accounts_list' => $accountService !== null ? $accountService->listAccounts() : [],
            'accounts_has_owner' => $accountService !== null ? $accountService->hasAnyOwner() : false,
            'account_notice' => Main::captureGetString('account_notice') ?? '',
            'account_error' => Main::captureGetString('account_error') ?? '',
            'secondary_server_management' => $canManageGlobal,
            'secondary_exclusion_form' => $exclusionForm,
            'enabled_secondary_servers' => $enabledSecondaryServers,
            'primary_server_name' => $primaryServerName,
            'primary_exclusion_name' => $requireImportServer ? $primaryServerName : null,
            'import_servers' => $importServers,
            'require_import_server' => $requireImportServer,
            'selected_import_server' => $selectedImportServer,
            'history_export_available' => $historyExportAvailable,
            'export_servers' => $exportServers,
            'selected_export_server' => $selectedExportServer,
            'export_users' => $exportUsers,
            'export_libraries' => $exportLibraries,
            'export_clients' => $exportClients,
            'export_filters' => [
                'search' => '',
                'user' => '',
                'library' => '',
                'client' => '',
                'method' => '',
                'range' => 'all',
                'is_exact' => false,
                'start' => '',
                'end' => '',
                'period_label' => '',
                'has_media' => false,
                'media_type' => '',
                'media_id' => '',
                'media_item_type' => '',
                'media_title' => '',
                'media_library' => '',
                'metadata_scopes' => [],
            ],
            'jellyfin_connection' => $canManageGlobal ? JellyfinConnectionWeb::present(JellyfinConnectionWeb::service()->resolve()) : null,
            'can_manage_push' => $canManagePush,
            'can_manage_all_push' => $canManageAllPush,
            'push_devices' => $devices,
            'push_devices_error' => $devicesError,
            'server_label_value' => AppSettings::get('server_label') ?? '',
            'show_server_stats' => AppSettings::bool('show_server_stats', true),
            'show_recently_added' => AppSettings::bool('show_recently_added', true),
            'can_configure_session_controls' => (new Authorization())->canConfigureSessionControls(),
            'session_controls_enabled' => AppSettings::sessionControls($authEnabled) === true,
            'session_controls_auth_enabled' => $authEnabled,
            'can_configure_task_controls' => $canManageGlobal,
            'task_controls_enabled' => AppSettings::taskControls($authEnabled) === true,
            'task_controls_auth_enabled' => $authEnabled,
            'minimum_viewing_seconds' => MinimumViewingTime::seconds(),
            'collection_notice_options' => HistoryCoverage::NOTICE_MINUTES,
            'collection_notice_minutes' => HistoryCoverage::noticeMinutes(),
            'completion_threshold_pct' => CompletionThreshold::percent(),
            'downloads_enabled' => Feature::enabled(),
            'seerr_connection' => $seerrConnection,
            'arrs_connections' => $arrsConnections,
            'arrs_search_controls' => $arrsSearchControls,
            'arrs_auth_enabled' => $authEnabled,
            'arrs_configured' => ($arrsConnections['enabled_count'] ?? 0) > 0,
            'notification_channels' => $notificationChannels,
            'notification_prefs' => $canManageGlobal ? NotificationPreferences::snapshot() : null,
            'seerr_configured' => $seerrConfigured,
            'seerr_management' => $seerrManagement,
            'seerr_file_removal' => $seerrFileRemoval,
            'seerr_auth_enabled' => $authEnabled,
            'libraries' => $libraries,
            'excluded' => $excluded,
            'extra_excluded' => ExclusionList::csvFieldValue($extraExcluded),
            'excluded_csv' => ExclusionList::csvFieldValue($excluded),
            'users' => $users,
            'ignored_users' => $ignoredUsers,
            'extra_ignored' => ExclusionList::csvFieldValue($extraIgnored),
            'ignored_users_csv' => ExclusionList::csvFieldValue($ignoredUsers),
            'ignored_libraries' => $ignoredLibraries,
            'extra_ignored_libraries' => NotificationLibraryExclusions::csvFieldValue($extraIgnoredLibraries),
            'ignored_libraries_csv' => NotificationLibraryExclusions::csvFieldValue($ignoredLibraries),
            'monitoring_ignored_users' => $monitoringIgnoredUsers,
            'extra_monitoring_ignored' => ExclusionList::csvFieldValue($extraMonitoringIgnored),
            'monitoring_ignored_users_csv' => ExclusionList::csvFieldValue($monitoringIgnoredUsers),
            'import' => [
                'inserted' => max(0, (int) (Main::captureGetString('imported') ?? 0)),
                'skipped' => max(0, (int) (Main::captureGetString('skipped') ?? 0)),
                'conflicts' => max(0, (int) (Main::captureGetString('conflicts') ?? 0)),
                'unresolved' => max(0, (int) (Main::captureGetString('unresolved') ?? 0)),
                'error' => trim((string) (Main::captureGetString('import_error') ?? '')),
            ],
        ]);
    }

    private function deviceDateLabel(?string $value): ?string
    {
        if ($value === null || str_contains($value, "\0")) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone(Config::timezone()));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value || (int) $date->format('Y') === 0) {
            return null;
        }
        $translator = $this->view->translator();
        $epoch = $date->getTimestamp();

        return $translator->date($epoch) . ' ' . $translator->time($epoch);
    }
}
