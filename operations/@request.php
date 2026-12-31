<?php

declare(strict_types=1);

use Mk\Framework\AccountException;
use Mk\Framework\AccountService;
use Mk\Framework\AppSettings;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Csrf;
use Mk\Framework\ExclusionList;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\LocaleRegistry;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\SecondaryServerExclusions;
use Mk\Framework\JellyfinConnectionWeb;
use Mk\Framework\Jellyseerr\JellyseerrClient;
use Mk\Framework\Jellyseerr\RequestLink;
use Mk\Framework\Main;
use Mk\Framework\Pager;
use Mk\Framework\Pages\LoginController;
use Mk\Framework\Push\NotificationLibraryExclusions;
use Mk\Framework\RequestContext;
use Mk\Framework\Requests;
use Mk\Framework\View;

{
    // Init Requests Class
    $requests = new Requests();
    $translator ??= LocalePreference::translator();
    $localeRegistry ??= new LocaleRegistry();
    $requestContext ??= RequestContext::fromConfig();
    $reject = static function (int $status, string $key, string $fallback) use ($translator): never {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        exit($translator->textOr($key, $fallback));
    };

    // State-changing actions must be POST + carry a valid CSRF token.
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

    if ($requests->requestIs('language')) {
        if (!$isPost) {
            header('Allow: POST');
            $reject(405, 'shell.language_method', 'Use POST to change the language.');
        }
        Csrf::check($translator);
        $language = $_POST['language'] ?? null;
        if (!is_string($language) || !$localeRegistry->accepts($language)) {
            $reject(400, 'shell.language_invalid', 'Choose an available language.');
        }

        $destination = LocalePreference::returnPath(
            $_POST['return_page'] ?? null,
            $_POST['return_query'] ?? null,
            $_POST['seerr_request'] ?? null,
            $_POST['playback_server'] ?? null,
        );
        if (!setcookie(LocalePreference::COOKIE, $language, LocalePreference::cookieOptions($requestContext->secureCookies($_SERVER), time()))) {
            $reject(500, 'shell.language_save_error', 'Could not save your language preference.');
        }
        header('Location: ' . $destination, true, 303);
        exit;
    }

    // LOGIN -----------------------------------------------------------------------------------------------------------
    if ($requests->authIs('login') && $isPost) {
        Csrf::check($translator);

        $auth_class = new Authorization();

        // password is passed raw to password_verify (never escaped)
        $username = Main::capturePostString('username');
        $password = $_POST['pwd'] ?? null;
        $remember = isset($_POST['remember_me']) && $_POST['remember_me'] === '1';

        if ($auth_class->userLogin($username, $password, $remember)) {
            Pager::afterLogin(RequestLink::id($_POST['seerr_request'] ?? null), Pager::playbackServerId($_POST['playback_server'] ?? null));
        }

        // Bad credentials -> generic message (DB errors propagate to ErrorHandler).
        (new LoginController(new View($translator)))->withError('Invalid username or password.')->handle();
        exit;
    }

    // FIRST OWNER CLAIM ON LOGIN (when login is enabled with zero accounts) ------------------------------------------
    if ($requests->authIs('claim-owner') && $isPost) {
        Csrf::check($translator);
        $accounts = new AccountService();
        if (!AuthMode::isEnabled() || $accounts->hasAnyUsers()) {
            Pager::login(RequestLink::id($_POST['seerr_request'] ?? null), Pager::playbackServerId($_POST['playback_server'] ?? null));
        }

        $username = (string) ($_POST['username'] ?? '');
        $displayName = (string) ($_POST['display_name'] ?? '');
        $password = (string) ($_POST['pwd'] ?? '');
        $confirm = (string) ($_POST['pwd_confirm'] ?? '');
        $requestId = RequestLink::id($_POST['seerr_request'] ?? null);
        $serverId = Pager::playbackServerId($_POST['playback_server'] ?? null);

        if ($password !== $confirm) {
            (new LoginController(new View($translator)))
                ->withError($translator->text('settings.account_error_password_mismatch'))
                ->handle();
            exit;
        }

        try {
            $owner = $accounts->claimFirstOwner($username, $password, $displayName, enableAuth: true);
            (new Authorization())->signInUserRecord($owner);
            \Mk\Framework\Log::logInfoMessage('First owner account created from login screen.', AccountService::class);
            Pager::afterLogin($requestId, $serverId);
        } catch (AccountException $error) {
            (new LoginController(new View($translator)))
                ->withError($translator->textOr('settings.account_error_' . $error->reason, 'Could not create the owner account.'))
                ->handle();
            exit;
        }
    }

    // ONBOARDING OWNER CREATION (Step 2 of /setup) --------------------------------------------------------------------
    if ($requests->requestIs('onboarding-owner') && $isPost) {
        Csrf::check($translator);
        $accounts = new AccountService();
        if (AuthMode::isEnabled() || $accounts->hasAnyUsers()) {
            header('Location: /now-playing', true, 303);
            exit;
        }

        $username = (string) ($_POST['username'] ?? '');
        $displayName = (string) ($_POST['display_name'] ?? '');
        $password = (string) ($_POST['pwd'] ?? '');
        $confirm = (string) ($_POST['pwd_confirm'] ?? '');

        $renderSetupError = static function (string $message) use ($translator, $username, $displayName): never {
            (new View($translator))->render('jellyfin/setup', [
                'jellyfin_connection' => JellyfinConnectionWeb::present(JellyfinConnectionWeb::service()->resolve()),
                'setup_step' => 'access',
                'setup_show_steps' => true,
                'setup_next_url' => '/now-playing',
                'setup_error' => $message,
                'setup_username' => $username,
                'setup_name' => $displayName,
            ]);
            exit;
        };

        if ($password !== $confirm) {
            $renderSetupError($translator->text('settings.account_error_password_mismatch'));
        }

        try {
            $owner = $accounts->claimFirstOwner($username, $password, $displayName, enableAuth: true);
            (new Authorization())->signInUserRecord($owner);
            \Mk\Framework\Log::logInfoMessage('First owner account created during onboarding.', AccountService::class);
            header('Location: /now-playing', true, 303);
            exit;
        } catch (AccountException $error) {
            $renderSetupError($translator->textOr('settings.account_error_' . $error->reason, 'Could not create the owner account.'));
        }
    }

    // BROWSER ACCOUNT MANAGEMENT --------------------------------------------------------------------------------------
    if ($requests->requestIs('accounts') && $isPost) {
        Csrf::check($translator);
        $auth = new Authorization();
        $accounts = new AccountService();
        $action = Main::capturePostString('account_action') ?? '';
        $redirectBase = '/settings?section=accounts';
        $authEnabled = AuthMode::isEnabled();
        $actor = $authEnabled ? $auth->verifiedUserForWrite() : null;

        if ($action === 'change_own_password') {
            if (!$authEnabled || $actor === null) {
                $reject(403, 'shell.forbidden', 'Forbidden');
            }
            $current = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['pwd'] ?? '');
            $confirm = (string) ($_POST['pwd_confirm'] ?? '');
            if ($newPassword !== $confirm) {
                header('Location: ' . $redirectBase . '&account_error=password_mismatch#settings-password', true, 303);
                exit;
            }
            try {
                $generation = $accounts->changeOwnPassword($actor['id'], $current, $newPassword);
                $auth->syncOwnAuthGeneration($generation);
                header('Location: ' . $redirectBase . '&account_notice=password_changed#settings-password', true, 303);
                exit;
            } catch (AccountException $error) {
                header('Location: ' . $redirectBase . '&account_error=' . rawurlencode($error->reason) . '#settings-password', true, 303);
                exit;
            }
        }

        if (!$auth->isOwner()) {
            $reject(403, 'shell.forbidden', 'Forbidden');
        }

        try {
            switch ($action) {
                case 'claim_owner':
                    $password = (string) ($_POST['pwd'] ?? '');
                    $confirm = (string) ($_POST['pwd_confirm'] ?? '');
                    if ($password !== $confirm) {
                        header('Location: ' . $redirectBase . '&account_error=password_mismatch#settings-accounts', true, 303);
                        exit;
                    }
                    $owner = $accounts->claimFirstOwner(
                        (string) ($_POST['username'] ?? ''),
                        $password,
                        (string) ($_POST['display_name'] ?? ''),
                        enableAuth: true,
                    );
                    $auth->signInUserRecord($owner);
                    header('Location: ' . $redirectBase . '&account_notice=login_enabled#settings-accounts', true, 303);
                    exit;

                case 'enable_login':
                    $accounts->setLoginEnabled(true);
                    header('Location: /login', true, 303);
                    exit;

                case 'disable_login':
                    $accounts->setLoginEnabled(false, $actor['id'] ?? null, (string) ($_POST['current_password'] ?? ''));
                    $auth->userLogout();
                    header('Location: ' . $redirectBase . '&account_notice=login_disabled#settings-accounts', true, 303);
                    exit;

                case 'create_account':
                    $password = (string) ($_POST['pwd'] ?? '');
                    $confirm = (string) ($_POST['pwd_confirm'] ?? '');
                    if ($password !== $confirm) {
                        header('Location: ' . $redirectBase . '&account_error=password_mismatch#settings-accounts-list', true, 303);
                        exit;
                    }
                    $role = (int) ($_POST['role'] ?? Authorization::ROLE_USER);
                    $accounts->createAccount(
                        (string) ($_POST['username'] ?? ''),
                        $password,
                        (string) ($_POST['display_name'] ?? ''),
                        $role,
                    );
                    header('Location: ' . $redirectBase . '&account_notice=created#settings-accounts-list', true, 303);
                    exit;

                case 'update_role':
                    $targetId = (int) ($_POST['user_id'] ?? 0);
                    $role = (int) ($_POST['role'] ?? 0);
                    $generation = $accounts->updateRole($targetId, $role, $actor['id'] ?? null);
                    if ($actor !== null && $targetId === $actor['id']) {
                        $auth->syncOwnAuthGeneration($generation);
                    }
                    header('Location: ' . $redirectBase . '&account_notice=role_updated#settings-accounts-list', true, 303);
                    exit;

                case 'reset_password':
                    $targetId = (int) ($_POST['user_id'] ?? 0);
                    $password = (string) ($_POST['pwd'] ?? '');
                    $confirm = (string) ($_POST['pwd_confirm'] ?? '');
                    if ($password !== $confirm) {
                        header('Location: ' . $redirectBase . '&account_error=password_mismatch#settings-accounts-list', true, 303);
                        exit;
                    }
                    $generation = $accounts->resetPassword($targetId, $password);
                    if ($actor !== null && $targetId === $actor['id']) {
                        $auth->syncOwnAuthGeneration($generation);
                    }
                    header('Location: ' . $redirectBase . '&account_notice=password_reset#settings-accounts-list', true, 303);
                    exit;

                case 'revoke_sessions':
                    $targetId = (int) ($_POST['user_id'] ?? 0);
                    $generation = $accounts->revokeSessions($targetId);
                    if ($actor !== null && $targetId === $actor['id']) {
                        $auth->syncOwnAuthGeneration($generation);
                    }
                    header('Location: ' . $redirectBase . '&account_notice=sessions_revoked#settings-accounts-list', true, 303);
                    exit;

                case 'delete_account':
                    $targetId = (int) ($_POST['user_id'] ?? 0);
                    $accounts->deleteAccount($targetId, $actor['id'] ?? null);
                    header('Location: ' . $redirectBase . '&account_notice=deleted#settings-accounts-list', true, 303);
                    exit;

                default:
                    header('Location: ' . $redirectBase . '&account_error=invalid_request', true, 303);
                    exit;
            }
        } catch (AccountException $error) {
            header('Location: ' . $redirectBase . '&account_error=' . rawurlencode($error->reason), true, 303);
            exit;
        }
    }

    // SETTINGS --------------------------------------------------------------------------------------------------------
    if ($requests->requestIs('server-exclusions') && $isPost) {
        Csrf::check($translator);
        $auth = new Authorization();
        if (!$auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
            $reject(403, 'settings.jellyfin_api_permission', 'Permission denied.');
        }
        $id = $_POST['server'] ?? null;
        $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || $revision === false) {
            $reject(422, 'settings.jellyfin_api_request', 'Invalid request.');
        }
        try {
            $rules = new SecondaryServerExclusions(Container::db(), $id);
            $rules->save($_POST, $revision, JellyfinConnectionWeb::beforeWrite($auth, (int) ($auth->verifiedUser()['id'] ?? 0)));
        } catch (JellyfinConnectionException $error) {
            if ($error->reason === 'invalid_input') {
                $reject(422, 'settings.jellyfin_api_request', 'Invalid request.');
            }
            [$status, $key] = JellyfinConnectionWeb::failure($error->reason);
            $reject($status, 'settings.jellyfin_api_' . $key, 'Could not save exclusions.');
        }
        header('Location: /settings?section=tracking&saved=1&exclusions=' . $id . '#server-exclusions', true, 303);
        exit;
    }

    if ($requests->requestIs('settings') && $isPost) {
        Csrf::check($translator);

        if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
            $reject(403, 'shell.forbidden', 'Forbidden');
        }

        $section = Main::capturePostString('settings_section') ?? '';
        $all = $section === '';
        if (!$all && !in_array($section, ['general', 'downloads', 'seerr', 'arrs', 'notifications', 'short-plays', 'exclusions'], true)) {
            $reject(400, 'settings.jellyfin_api_request', 'Invalid request.');
        }

        $seerrManagement = null;
        $seerrFileRemoval = null;
        $authEnabled = AuthMode::isEnabled();
        $sessionControls = null;
        if (($all || $section === 'general') && array_key_exists('session_controls_mode', $_POST)) {
            $auth = new Authorization();
            if (!$auth->canConfigureSessionControls()) {
                $reject(403, 'shell.forbidden', 'Forbidden');
            }
            $mode = $authEnabled ? 'authenticated' : 'open';
            if ($_POST['session_controls_mode'] !== $mode) {
                $reject(409, 'settings.session_controls_changed', 'Session control settings changed. Reload Settings and try again.');
            }
            if (AppSettings::sessionControls($authEnabled) === null) {
                $reject(503, 'settings.session_controls_unavailable', 'Session control settings are unavailable. Try again later.');
            }
            if (array_key_exists('session_controls_enabled', $_POST) && $_POST['session_controls_enabled'] !== '1') {
                $reject(400, 'settings.session_controls_invalid', 'Invalid session control setting.');
            }
            $sessionControls = isset($_POST['session_controls_enabled']) ? '1' : '0';
        }
        $arrSearchControls = null;
        if (($all || $section === 'arrs') && array_key_exists('arrs_search_controls_mode', $_POST)) {
            $mode = $authEnabled ? 'authenticated' : 'open';
            if ($_POST['arrs_search_controls_mode'] !== $mode) {
                $reject(409, 'settings.arrs_search_changed', 'Arrs search settings changed. Reload Settings and try again.');
            }
            if (AppSettings::arrSearchControls($authEnabled) === null) {
                $reject(503, 'settings.arrs_search_unavailable', 'Arrs search settings are unavailable. Try again later.');
            }
            if (array_key_exists('arrs_search_controls_enabled', $_POST) && $_POST['arrs_search_controls_enabled'] !== '1') {
                $reject(400, 'settings.arrs_search_invalid', 'Invalid Arrs search setting.');
            }
            $arrSearchControls = isset($_POST['arrs_search_controls_enabled']) ? '1' : '0';
        }
        $taskControls = null;
        if (($all || $section === 'general') && array_key_exists('task_controls_mode', $_POST)) {
            $mode = $authEnabled ? 'authenticated' : 'open';
            if ($_POST['task_controls_mode'] !== $mode) {
                $reject(409, 'settings.task_controls_changed', 'Scheduled task settings changed. Reload Settings and try again.');
            }
            if (AppSettings::taskControls($authEnabled) === null) {
                $reject(503, 'settings.task_controls_unavailable', 'Scheduled task settings are unavailable. Try again later.');
            }
            if (array_key_exists('task_controls_enabled', $_POST) && $_POST['task_controls_enabled'] !== '1') {
                $reject(400, 'settings.task_controls_invalid', 'Invalid scheduled task setting.');
            }
            $taskControls = isset($_POST['task_controls_enabled']) ? '1' : '0';
        }
        if (($all || $section === 'seerr') && array_key_exists('seerr_management_mode', $_POST)) {
            $mode = $authEnabled ? 'authenticated' : 'open';
            if ($_POST['seerr_management_mode'] !== $mode || !(new JellyseerrClient())->isConfigured()) {
                $reject(409, 'settings.seerr_changed', 'Seerr settings changed. Reload Settings and try again.');
            }
            if (AppSettings::seerrRequestManagement($authEnabled) === null) {
                $reject(503, 'settings.seerr_unavailable', 'Seerr settings are unavailable. Try again later.');
            }
            if (array_key_exists('seerr_management_enabled', $_POST) && $_POST['seerr_management_enabled'] !== '1') {
                $reject(400, 'settings.seerr_management_invalid', 'Invalid Seerr management setting.');
            }
            $seerrManagement = isset($_POST['seerr_management_enabled']) ? '1' : '0';
            if (array_key_exists('seerr_file_removal_present', $_POST)) {
                if ($_POST['seerr_file_removal_present'] !== '1'
                    || (array_key_exists('seerr_file_removal_enabled', $_POST) && $_POST['seerr_file_removal_enabled'] !== '1')) {
                    $reject(400, 'settings.seerr_removal_invalid', 'Invalid Seerr file removal setting.');
                }
                if (AppSettings::seerrFileRemoval($authEnabled) === null) {
                    $reject(503, 'settings.seerr_unavailable', 'Seerr settings are unavailable. Try again later.');
                }
                $seerrFileRemoval = isset($_POST['seerr_file_removal_enabled']) ? '1' : '0';
            }
        }

        $minimumViewingSeconds = null;
        if (($all || $section === 'short-plays' || $section === 'exclusions') && array_key_exists('minimum_viewing_seconds', $_POST)) {
            $minimumViewingSeconds = \Mk\Framework\Jellyfin\MinimumViewingTime::parse($_POST['minimum_viewing_seconds']);
            if ($minimumViewingSeconds === null) {
                $reject(400, 'settings.minimum_viewing_invalid', 'Minimum viewing time must be a whole number from 0 to 2147483647 seconds.');
            }
        }
        $collectionNoticeMinutes = null;
        if (($all || $section === 'short-plays') && array_key_exists('collection_notice_minutes', $_POST)) {
            $collectionNoticeMinutes = \Mk\Framework\Health\HistoryCoverage::parseMinutes($_POST['collection_notice_minutes']);
            if ($collectionNoticeMinutes === null) {
                $reject(400, 'settings.collection_notice_invalid', 'Select a minimum interruption length from the list.');
            }
        }
        $completionThresholdPct = null;
        if (($all || $section === 'short-plays' || $section === 'exclusions') && array_key_exists('completion_threshold_pct', $_POST)) {
            $completionThresholdPct = \Mk\Framework\Jellyfin\CompletionThreshold::parse($_POST['completion_threshold_pct']);
            if ($completionThresholdPct === null) {
                $reject(400, 'settings.completion_threshold_invalid', 'Completion threshold must be a whole number from 50 to 100 percent.');
            }
        }

        $notificationRules = null;
        if (($all || $section === 'notifications') && ($_POST['notification_rules_present'] ?? null) === '1') {
            $quietEnabled = isset($_POST['notify_quiet_hours_enabled']);
            $quietStart = trim((string) ($_POST['notify_quiet_hours_start'] ?? ''));
            $quietEnd = trim((string) ($_POST['notify_quiet_hours_end'] ?? ''));
            if (!\Mk\Framework\Notifications\NotificationPreferences::isValidTime($quietStart)
                || !\Mk\Framework\Notifications\NotificationPreferences::isValidTime($quietEnd)) {
                $reject(400, 'settings.notify_quiet_time_invalid', 'Enter valid 24-hour start and end times for Quiet Hours.');
            }
            if ($quietEnabled && $quietStart === $quietEnd) {
                $reject(400, 'settings.notify_quiet_same_time', 'Quiet Hours start and end times must be different.');
            }
            $notificationRules = [
                \Mk\Framework\Notifications\NotificationPreferences::KEY_PLAYBACK_ENABLED => isset($_POST['notify_playback_enabled']) ? '1' : '0',
                \Mk\Framework\Notifications\NotificationPreferences::KEY_SEERR_ENABLED => isset($_POST['notify_seerr_enabled']) ? '1' : '0',
                \Mk\Framework\Notifications\NotificationPreferences::KEY_QUIET_ENABLED => $quietEnabled ? '1' : '0',
                \Mk\Framework\Notifications\NotificationPreferences::KEY_QUIET_START => $quietStart,
                \Mk\Framework\Notifications\NotificationPreferences::KEY_QUIET_END => $quietEnd,
                \Mk\Framework\Notifications\NotificationPreferences::KEY_QUIET_ALLOW_SEERR => isset($_POST['notify_quiet_hours_allow_seerr']) ? '1' : '0',
            ];
            if (array_key_exists('notification_routing_present', $_POST)) {
                try {
                    $routing = \Mk\Framework\Notifications\NotificationRouting::fromForm($_POST);
                    $notificationRules[\Mk\Framework\Notifications\NotificationRouting::KEY] = $routing->encode();
                } catch (\InvalidArgumentException) {
                    $reject(400, 'settings.notify_routing_invalid', 'Check the notification delays and destinations, then save again.');
                }
            }
            if (array_key_exists('notification_triggers_present', $_POST)) {
                $streamsRaw = trim((string) ($_POST['notify_high_load_streams'] ?? ''));
                $transcodesRaw = trim((string) ($_POST['notify_high_load_transcodes'] ?? ''));
                $cooldownRaw = trim((string) ($_POST['notify_high_load_cooldown'] ?? ''));
                $digestFreq = trim((string) ($_POST['notify_digest_frequency'] ?? ''));
                $digestDayRaw = trim((string) ($_POST['notify_digest_day'] ?? ''));
                $digestHourRaw = trim((string) ($_POST['notify_digest_hour'] ?? ''));

                if (!ctype_digit($streamsRaw) || (int) $streamsRaw > 50
                    || !ctype_digit($transcodesRaw) || (int) $transcodesRaw > 20
                    || !ctype_digit($cooldownRaw) || !in_array((int) $cooldownRaw, \Mk\Framework\Notifications\NotificationPreferences::HIGH_LOAD_COOLDOWNS, true)
                    || !in_array($digestFreq, \Mk\Framework\Notifications\NotificationPreferences::DIGEST_FREQUENCIES, true)
                    || !ctype_digit($digestDayRaw) || (int) $digestDayRaw < 1 || (int) $digestDayRaw > 7
                    || !ctype_digit($digestHourRaw) || (int) $digestHourRaw > 23) {
                    $reject(400, 'settings.notify_triggers_invalid', 'Check the alert thresholds and digest schedule, then save again.');
                }
                $notificationRules[\Mk\Framework\Notifications\NotificationPreferences::KEY_HIGH_LOAD_STREAMS] = (string) (int) $streamsRaw;
                $notificationRules[\Mk\Framework\Notifications\NotificationPreferences::KEY_HIGH_LOAD_TRANSCODES] = (string) (int) $transcodesRaw;
                $notificationRules[\Mk\Framework\Notifications\NotificationPreferences::KEY_HIGH_LOAD_COOLDOWN] = (string) (int) $cooldownRaw;
                $notificationRules[\Mk\Framework\Notifications\NotificationPreferences::KEY_DIGEST_FREQUENCY] = $digestFreq;
                $notificationRules[\Mk\Framework\Notifications\NotificationPreferences::KEY_DIGEST_DAY] = (string) (int) $digestDayRaw;
                $notificationRules[\Mk\Framework\Notifications\NotificationPreferences::KEY_DIGEST_HOUR] = (string) (int) $digestHourRaw;
            }
        }

        if ($all || $section === 'general') {
            \Mk\Framework\AppSettings::set('server_label', mb_substr(trim((string) ($_POST['server_label'] ?? '')), 0, 64));
            \Mk\Framework\AppSettings::set('show_server_stats', isset($_POST['show_server_stats']) ? '1' : '0');
            \Mk\Framework\AppSettings::set('show_recently_added', isset($_POST['show_recently_added']) ? '1' : '0');
        }
        if (($all || $section === 'downloads') && ($_POST['downloads_settings_present'] ?? null) === '1') {
            \Mk\Framework\AppSettings::set('downloads_enabled', isset($_POST['downloads_enabled']) ? '1' : '0');
        }
        if ($notificationRules !== null) {
            foreach ($notificationRules as $prefKey => $prefValue) {
                \Mk\Framework\AppSettings::set($prefKey, $prefValue);
            }
        }
        if ($seerrManagement !== null) {
            AppSettings::set(AppSettings::seerrRequestManagementKey($authEnabled), $seerrManagement);
        }
        if ($seerrFileRemoval !== null) {
            AppSettings::set(AppSettings::seerrFileRemovalKey($authEnabled), $seerrFileRemoval);
        }
        if ($sessionControls !== null) {
            AppSettings::set(AppSettings::sessionControlsKey($authEnabled), $sessionControls);
        }
        if ($taskControls !== null) {
            AppSettings::set(AppSettings::taskControlsKey($authEnabled), $taskControls);
        }
        if ($arrSearchControls !== null) {
            AppSettings::set(AppSettings::arrSearchControlsKey($authEnabled), $arrSearchControls);
        }
        if ($all || $section === 'exclusions') {
            $exclude = is_array($_POST['trending_exclude'] ?? null) ? $_POST['trending_exclude'] : [];
            $ignore = is_array($_POST['push_ignore'] ?? null) ? $_POST['push_ignore'] : [];
            $ignoreLibraries = is_array($_POST['push_ignore_library'] ?? null) ? $_POST['push_ignore_library'] : [];
            $monitoringIgnore = is_array($_POST['monitoring_ignore'] ?? null) ? $_POST['monitoring_ignore'] : [];

            \Mk\Framework\AppSettings::set('trending_exclude_libraries', ExclusionList::storedValue(
                ExclusionList::fromForm($exclude, (string) ($_POST['trending_exclude_extra'] ?? ''))
            ));
            \Mk\Framework\AppSettings::set('push_ignore_users', ExclusionList::storedValue(
                ExclusionList::fromForm($ignore, (string) ($_POST['push_ignore_extra'] ?? ''))
            ));
            \Mk\Framework\AppSettings::set('push_ignore_libraries', NotificationLibraryExclusions::storedValue(
                NotificationLibraryExclusions::fromForm($ignoreLibraries, (string) ($_POST['push_ignore_library_extra'] ?? ''))
            ));
            \Mk\Framework\AppSettings::set('ignore_users', ExclusionList::storedValue(
                ExclusionList::fromForm($monitoringIgnore, (string) ($_POST['monitoring_ignore_extra'] ?? ''))
            ));
        }
        if ($minimumViewingSeconds !== null) {
            \Mk\Framework\AppSettings::set('minimum_viewing_seconds', (string) $minimumViewingSeconds);
        }
        if ($completionThresholdPct !== null) {
            \Mk\Framework\AppSettings::set('completion_threshold_pct', (string) $completionThresholdPct);
        }
        if ($collectionNoticeMinutes !== null) {
            AppSettings::set('collection_notice_minutes', (string) $collectionNoticeMinutes);
        }

        $redirect = match ($section) {
            'general' => '/settings?section=general&saved=1',
            'downloads' => '/settings?section=connections&saved=1#settings-downloads',
            'seerr' => '/settings?section=connections&saved=1#settings-seerr',
            'arrs' => '/settings?section=connections&saved=1#settings-arrs',
            'notifications' => '/settings?section=notifications&saved=1#settings-notification-rules',
            'short-plays' => '/settings?section=tracking&saved=1#settings-short-plays',
            'exclusions' => '/settings?section=tracking&saved=1#settings-exclusions',
            default => '/settings?saved=1',
        };
        header('Location: ' . $redirect);
        exit;
    }

    // STATISTICS DEFAULT ---------------------------------------------------------------------------------------------
    if ($requests->requestIs('statistics-default') && $isPost) {
        Csrf::check($translator);

        if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
            $reject(403, 'shell.forbidden', 'Forbidden');
        }

        $range = Main::capturePostString('range');
        if (!\Mk\Framework\Jellyfin\StatisticsPeriod::isValidRange($range)) {
            $reject(400, 'settings.statistics_range_invalid', 'Invalid statistics range.');
        }

        \Mk\Framework\AppSettings::set('statistics_default_range', $range);

        $serverId = Pager::playbackServerId($_POST['server'] ?? null);
        $destination = '/statistics?range=' . rawurlencode($range)
            . ($serverId !== null ? '&server=' . rawurlencode($serverId) : '');
        header('Location: ' . $destination);
        exit;
    }

    // NOTIFICATION DEVICE REVOCATION --------------------------------------------------------------------------------
    if ($requests->requestIs('push-revoke') && $isPost) {
        Csrf::check($translator);

        $auth_class = new Authorization();
        if (!$auth_class->can(Authorization::CAPABILITY_MANAGE_OWN_PUSH)) {
            $reject(403, 'shell.forbidden', 'Forbidden');
        }
        $authEnabled = \Mk\Framework\AuthMode::isEnabled();
        $verifiedUser = $authEnabled ? $auth_class->verifiedUser() : null;
        $userId = $verifiedUser !== null ? $verifiedUser['id'] : null;
        $canManageAll = $auth_class->can(Authorization::CAPABILITY_MANAGE_ALL_PUSH);
        $deviceId = max(0, (int) ($_POST['device_id'] ?? 0));
        (new \Mk\Framework\Push\PushSubscriptionRepository())
            ->revokeById($deviceId, $userId, $canManageAll, $authEnabled);

        header('Location: /settings?section=notifications#notification-devices');
        exit;
    }

    // LOGOUT ----------------------------------------------------------------------------------------------------------
    if ($requests->authIs('logout') && $isPost) {
        Csrf::check($translator);

        try {
            $auth_class = new Authorization();
            $auth_class->userLogout();
        } catch (\Throwable $e) {
            Authorization::clearLocalAuthentication();
            \Mk\Framework\Log::logException($e);
        }
        Pager::login();
    }
}
