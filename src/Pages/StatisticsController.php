<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\AppSettings;
use Mk\Framework\Controller;
use Mk\Framework\Health\HistoryCoverage;
use Mk\Framework\I18n\StatisticsPresentation;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\StatisticsPeriod;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Main;

final class StatisticsController extends Controller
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
        $defaultRange = StatisticsPeriod::normalizeRange(AppSettings::get('statistics_default_range'));
        $range = StatisticsPeriod::normalizeRange(Main::captureGetString('range'), $defaultRange);

        $now = new \DateTimeImmutable();
        $period = StatisticsPeriod::navigation($range, $_GET['through'] ?? null, $now);
        $past = $period['next'] !== null;
        $path = static function (?\DateTimeImmutable $through) use ($range, $now): string {
            $url = '/statistics?range=' . rawurlencode($range);
            return $through !== null && $through < $now->setTime(0, 0)
                ? $url . '&through=' . $through->format('Y-m-d')
                : $url;
        };
        $service = new PlaybackStatisticsService(source: $server->source);
        $stats = $past
            ? $service->historicalData($range, $period['through'], $now)
            : $service->cachedData($range);
        $stats = (new StatisticsPresentation($this->view->translator()))->overview($stats);

        if ($past) {
            $stats['trendUnit'] = $stats['rangeLabel'];
        }
        $this->render('statistics/index', [
            'past' => $past,
            'history_interrupted' => HistoryCoverage::interrupted(
                $server->source,
                $stats['periodStart'] === null ? null : new \DateTimeImmutable($stats['periodStart']),
                (new \DateTimeImmutable($stats['periodLastDay']))->modify('+1 day'),
            ),
            'previous_period' => $period['previous'] ? $server->path($path($period['previous'])) : '',
            'next_period' => $period['next'] ? $server->path($path($period['next'])) : '',
            'current_period' => $server->path($path(null)),
            'layout' => $this->layout([
                'title' => 'Statistics',
                'title_key' => 'statistics.title',
                'page' => 'statistics',
                'hide_footer' => true,
            ]),
            'stats' => $stats,
            'default_range' => $defaultRange,
        ] + $server->viewData($this->view->translator(), $path($period['through'])));
    }
}
