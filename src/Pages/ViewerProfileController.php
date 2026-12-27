<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\AppSettings;
use Mk\Framework\Controller;
use Mk\Framework\Health\HistoryCoverage;
use Mk\Framework\I18n\StatisticsPresentation;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\StatisticsPeriod;
use Mk\Framework\Jellyfin\ViewerProfileService;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Main;

final class ViewerProfileController extends Controller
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
        $requestedUser = Main::captureGetString('user');

        $now = new \DateTimeImmutable();
        $period = StatisticsPeriod::navigation($range, $_GET['through'] ?? null, $now);
        $past = $period['next'] !== null;

        $profile = (new ViewerProfileService(source: $server->source))->data(
            $requestedUser !== '' ? $requestedUser : null,
            $range,
            $now,
            $past,
            $period['through'],
        );
        $profile = (new StatisticsPresentation($this->view->translator()))->viewerProfile($profile);
        $selectedUser = (string) ($profile['viewer']['name'] ?? '');

        $path = static function (?\DateTimeImmutable $through) use ($range, $selectedUser, $now): string {
            $query = ['range' => $range];
            if ($selectedUser !== '') {
                $query['user'] = $selectedUser;
            }
            if ($through !== null && $range !== 'all' && $through < $now->setTime(0, 0)) {
                $query['through'] = $through->format('Y-m-d');
            }
            return '/statistics/user?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        };

        $this->render('statistics/viewer', [
            'past' => $past,
            'history_interrupted' => HistoryCoverage::interrupted(
                $server->source,
                $profile['periodStart'] === null ? null : new \DateTimeImmutable((string) $profile['periodStart']),
                (new \DateTimeImmutable((string) $profile['periodLastDay']))->modify('+1 day'),
            ),
            'previous_period' => $period['previous'] ? $server->path($path($period['previous'])) : '',
            'next_period' => $period['next'] ? $server->path($path($period['next'])) : '',
            'current_period' => $server->path($path(null)),
            'layout' => $this->layout([
                'title' => 'Viewer profile',
                'title_key' => 'statistics.viewer_profile',
                'page' => 'statistics',
                'hide_footer' => true,
            ]),
            'profile' => $profile,
            'default_range' => $defaultRange,
            'through_param' => ($past && $range !== 'all') ? $period['through']->format('Y-m-d') : '',
        ] + $server->viewData($this->view->translator(), $path($period['through'])));
    }
}
