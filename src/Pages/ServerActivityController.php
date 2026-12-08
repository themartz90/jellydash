<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Authorization;
use Mk\Framework\Controller;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\JellyfinReadWeb;

final class ServerActivityController extends Controller
{
    public function handle(): void
    {
        $allowed = (new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL);
        $context = [];
        if (!$allowed) {
            http_response_code(403);
        } else {
            try {
                $context = JellyfinReadWeb::resolve($_GET, enabledOnly: true)->viewData($this->view->translator(), '/server-activity');
            } catch (JellyfinConnectionException) {
                http_response_code(404);
                $this->view->render('_404');
                return;
            }
        }
        $this->render('server-activity/index', [
            'layout' => $this->layout([
                'title' => 'Server Activity', 'title_key' => 'server_activity.title',
                'page' => 'server-activity', 'hide_footer' => true,
            ]),
            'can_view_activity' => $allowed,
        ] + $context);
    }
}
