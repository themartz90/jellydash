<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\AccountService;
use Mk\Framework\AuthMode;
use Mk\Framework\Authorization;
use Mk\Framework\Controller;
use Mk\Framework\JellyfinConnectionWeb;
use Mk\Framework\Main;

final class JellyfinSetupController extends Controller
{
    public function handle(): void
    {
        if (!(new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL)) {
            http_response_code(403);
            return;
        }

        $step = Main::captureGetString('step') ?? '';
        $accounts = new AccountService();
        $canOfferAccessStep = !AuthMode::isEnabled() && !$accounts->hasAnyUsers();

        if ($step === 'access') {
            if (!$canOfferAccessStep) {
                header('Location: /now-playing', true, 303);
                return;
            }
            $this->render('jellyfin/setup', [
                'jellyfin_connection' => JellyfinConnectionWeb::present(JellyfinConnectionWeb::service()->resolve()),
                'setup_step' => 'access',
                'setup_show_steps' => true,
                'setup_next_url' => '/now-playing',
                'setup_error' => '',
                'setup_username' => '',
                'setup_name' => '',
            ]);
            return;
        }

        $this->render('jellyfin/setup', [
            'jellyfin_connection' => JellyfinConnectionWeb::present(JellyfinConnectionWeb::service()->resolve()),
            'setup_step' => 'jellyfin',
            'setup_show_steps' => $canOfferAccessStep,
            'setup_next_url' => $canOfferAccessStep ? '/setup?step=access' : '/now-playing',
        ]);
    }
}
