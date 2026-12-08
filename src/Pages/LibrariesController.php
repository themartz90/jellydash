<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Controller;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\JellyfinReadWeb;

final class LibrariesController extends Controller
{
    public function handle(): void
    {
        try {
            $server = JellyfinReadWeb::resolve($_GET);
        } catch (JellyfinConnectionException) {
            http_response_code(404);
            $this->render('_404');
            return;
        }
        $this->render('libraries/index', [
            'layout' => $this->layout([
                'title' => 'Libraries',
                'title_key' => 'libraries.title',
                'page' => 'libraries',
                'hide_footer' => true,
            ]),
        ] + $server->viewData($this->view->translator(), '/libraries'));
    }
}
