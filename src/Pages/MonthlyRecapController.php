<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Controller;
use Mk\Framework\I18n\MonthlyRecapPresentation;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\MonthlyRecapService;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Main;

final class MonthlyRecapController extends Controller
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
        $data = (new MonthlyRecapService(source: $server->source))->cachedData(
            Main::captureGetString('month'),
            Main::captureGetString('viewer'),
        );
        $data = (new MonthlyRecapPresentation($this->view->translator()))->page($data);
        $this->render('statistics/recap', array_merge($data, [
            'layout' => $this->layout([
                'title' => 'Monthly recap',
                'title_key' => 'recap.title',
                'page' => 'statistics',
                'hide_footer' => true,
            ]),
        ], $server->viewData($this->view->translator(), '/statistics/recap?month=' . rawurlencode((string) $data['recap']['month']))));
    }
}
