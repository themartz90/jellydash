<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Authorization;
use Mk\Framework\Controller;

final class ServerActivityController extends Controller
{
    public function handle(): void
    {
        $allowed = (new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL);
        if (!$allowed) {
            http_response_code(403);
        }
        $this->render('server-activity/index', [
            'layout' => $this->layout([
                'title' => 'Server Activity', 'title_key' => 'server_activity.title',
                'page' => 'server-activity', 'hide_footer' => true,
                'language_query' => http_build_query(array_intersect_key($_GET, array_flip(['range', 'type', 'severity', 'actor', 'start', 'end', 'anchor', 'page']))),
            ]),
            'can_view_activity' => $allowed,
        ]);
    }
}
