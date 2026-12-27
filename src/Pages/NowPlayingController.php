<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\AppSettings;
use Mk\Framework\Authorization;
use Mk\Framework\Controller;
use Mk\Framework\Container;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinRuntime;

final class NowPlayingController extends Controller
{
    public function handle(): void
    {
        $singleServerId = '';
        $serverNavigation = null;
        try {
            $connections = array_values(array_filter(
                JellyfinRuntime::connections(Container::db()),
                static fn (JellyfinConnection $connection): bool => $connection->enabled && $connection->configured(),
            ));
        } catch (\Throwable) {
            if (isset($_GET['server'])) {
                http_response_code(503);
                return;
            }
            $connections = [];
        }
        if ($connections !== [] || isset($_GET['server'])) {
            $selected = $_GET['server'] ?? 'all';
            $ids = array_map(static fn (JellyfinConnection $connection): string => $connection->id, $connections);
            if (!is_string($selected) || ($selected !== 'all' && !in_array($selected, $ids, true))) {
                http_response_code(404);
                $this->view->render('_404');
                return;
            }
            if ($connections === []) {
                http_response_code(503);
                return;
            }
            if (count($connections) > 1 && $selected === 'all') {
                $this->renderMultiServer($connections);
                return;
            }
            $active = $selected === 'all' ? $connections[0]->id : $selected;
            if ($active !== JellyfinConnection::PRIMARY_ID || isset($_GET['server']) || count($connections) > 1) {
                $singleServerId = $active;
            }
            if (count($connections) > 1) {
                $serverNavigation = $this->navigation($connections, $active);
            }
        }
        $auth = new Authorization();
        $canControlSessions = $auth->canControlSessions();
        $controlDefaultHeader = trim((string) (AppSettings::get('server_label') ?? '')) ?: 'Jellydash';

        $this->render('now_playing/index', [
            'now_playing_server_id' => $singleServerId,
            'can_control_sessions' => $canControlSessions,
            'session_controls_default_header' => $controlDefaultHeader,
            'layout' => $this->layout([
                'title' => 'Now Playing',
                'title_key' => 'playback.header',
                'page' => 'now-playing',
                'header_class' => 'dashboard-header-now-playing',
                'content_class' => 'dashboard-content-now-playing',
                'hide_footer' => true,
            ]),
            'is_loading' => true,
            'streams' => [],
            'hidden_count' => 0,
            'hidden_sources' => '',
            'stats' => [
                'watch_today' => 'Unavailable',
                'watch_today_available' => false,
                'collection_status' => 'checking',
                'metadata_available' => false,
                'active_streams' => 0,
                'active_users' => 0,
                'bandwidth_mbps' => '0.0',
                'transcodes' => 0,
            ],
        ] + ($serverNavigation === null ? [] : ['server_navigation' => $serverNavigation]));
    }

    /** @param list<JellyfinConnection> $connections */
    private function renderMultiServer(array $connections): void
    {
        $selected = $_GET['server'] ?? 'all';
        $servers = [];
        foreach ($connections as $connection) {
            $name = $connection->displayName($this->view->translator()->text('playback.multi_primary'));
            $servers[] = ['id' => $connection->id, 'name' => $name];
        }
        $ids = array_column($servers, 'id');
        if (!is_string($selected) || ($selected !== 'all' && !in_array($selected, $ids, true))) {
            http_response_code(404);
            $this->view->render('_404');
            return;
        }
        $navigation = $this->navigation($connections, $selected);
        $visible = $servers;
        $auth = new Authorization();
        $canControlSessions = $auth->canControlSessions();
        $controlDefaultHeader = trim((string) (AppSettings::get('server_label') ?? '')) ?: 'Jellydash';

        $this->render('now_playing/multiple', [
            'can_control_sessions' => $canControlSessions,
            'session_controls_default_header' => $controlDefaultHeader,
            'layout' => $this->layout(['title_key' => 'playback.header', 'page' => 'now-playing',
                'header_class' => 'dashboard-header-now-playing', 'content_class' => 'dashboard-content-now-playing',
                'hide_footer' => true]),
            'server_navigation' => $navigation,
            'multi_servers' => $visible,
        ]);
    }

    /** @param list<JellyfinConnection> $connections @return array{servers: list<array{id: string, name: string, href: string}>, selected: string, all_href: string} */
    private function navigation(array $connections, string $selected): array
    {
        $servers = array_map(fn (JellyfinConnection $connection): array => [
            'id' => $connection->id,
            'name' => $connection->displayName($this->view->translator()->text('playback.multi_primary')),
            'href' => '/now-playing?server=' . rawurlencode($connection->id),
        ], $connections);
        return ['servers' => $servers, 'selected' => $selected, 'all_href' => '/now-playing?server=all'];
    }

}
