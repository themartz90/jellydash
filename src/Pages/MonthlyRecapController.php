<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Controller;
use Mk\Framework\I18n\MonthlyRecapPresentation;
use Mk\Framework\Jellyfin\MonthlyRecapService;
use Mk\Framework\Main;

final class MonthlyRecapController extends Controller
{
    public function handle(): void
    {
        $data = (new MonthlyRecapService())->data(
            Main::captureGetString('month'),
            Main::captureGetString('viewer'),
        );
        $data = (new MonthlyRecapPresentation($this->view->translator()))->page($data);
        $this->render('statistics/recap', array_merge($data, [
            'layout' => $this->layout([
                'title' => 'Monthly recap',
                'title_key' => 'recap.title',
                'page' => 'statistics',
                'language_return_page' => 'statistics-recap',
                'language_query' => http_build_query(['month' => $data['recap']['month'], 'viewer' => $data['viewer']]),
                'hide_footer' => true,
            ]),
        ]));
    }
}
