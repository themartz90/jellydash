<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Authorization;
use Mk\Framework\Controller;
use Mk\Framework\JellyfinConnectionWeb;

final class JellyfinSetupController extends Controller
{
    public function handle(): void
    {
        if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
            http_response_code(403);
            return;
        }
        $this->render('jellyfin/setup', [
            'jellyfin_connection' => JellyfinConnectionWeb::present(JellyfinConnectionWeb::service()->resolve()),
        ]);
    }
}
