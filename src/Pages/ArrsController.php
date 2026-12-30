<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\AppSettings;
use Mk\Framework\Arrs\ArrConnectionRepository;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Controller;

final class ArrsController extends Controller
{
    public function handle(): void
    {
        $repo = new ArrConnectionRepository();
        $enabledTypes = $repo->enabledTypes();
        $configured = $enabledTypes !== [];
        $auth = new Authorization();
        $canManageGlobal = $auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL);
        $searchEnabled = $canManageGlobal && AppSettings::arrSearchControls(AuthMode::isEnabled()) === true;

        $requestedTab = strtolower(trim((string) ($_GET['tab'] ?? '')));
        if (count($enabledTypes) === 1) {
            $activeTab = $enabledTypes[0];
        } elseif (in_array($requestedTab, ['overview', 'sonarr', 'radarr'], true)) {
            $activeTab = $requestedTab;
        } else {
            $activeTab = 'overview';
        }

        $this->render('arrs/index', [
            'layout' => $this->layout([
                'title' => 'Arrs',
                'title_key' => 'arrs.title',
                'page' => 'arrs',
                'header_class' => 'dashboard-header-now-playing',
            ]),
            'arrs_page_configured' => $configured,
            'arrs_available_types' => $enabledTypes,
            'arrs_show_tabs' => count($enabledTypes) > 1,
            'arrs_active_tab' => $activeTab,
            'arrs_search_controls_enabled' => $searchEnabled,
            'can_manage_global' => $canManageGlobal,
        ]);
    }
}
