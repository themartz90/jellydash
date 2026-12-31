<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Controller;
use Mk\Framework\Health\HistoryCoverage;
use Mk\Framework\I18n\YearInReviewPresentation;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\YearInReviewService;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Main;

final class YearInReviewController extends Controller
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
        $data = (new YearInReviewService(source: $server->source))->cachedData(
            Main::captureGetString('year'),
            Main::captureGetString('viewer'),
        );
        $translator = $this->view->translator();
        $data = (new YearInReviewPresentation($translator, $server->source))->page($data);
        $data['history_coverage'] = HistoryCoverage::report(
            $server->source,
            new \DateTimeImmutable($data['recap']['year'] . '-01-01'),
            (new \DateTimeImmutable($data['recap']['through']))->modify('+1 day'),
        );
        $data['recap']['export']['interrupted'] = $data['history_coverage']->interrupted;
        $this->render('statistics/recap', $data + [
            'annual' => true,
            'layout' => $this->layout([
                'title' => 'Year in Review',
                'title_key' => 'recap.year_title',
                'page' => 'statistics',
                'hide_footer' => true,
            ]),
        ] + $server->viewData($translator, '/statistics/year?year=' . $data['recap']['year']));
    }
}
