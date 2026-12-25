<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\HistoryFilters;
use Mk\Framework\Jellyfin\JellyfinUserAvatars;
use Mk\Framework\Pages\HistoryController;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class HistoryInteractiveTest extends TestCase
{
    public function testHistoricalUnspecifiedReportingConversionDoesNotClaimAVideoTranscode(): void
    {
        $controller = new HistoryController(new \Mk\Framework\View());
        $raw = ['play_method' => 'Transcode', 'play_method_detail' => 'Video Transcode', 'session_key' => 'pr-example'];
        $details = (new ReflectionMethod($controller, 'rowDetails'))->invoke($controller, $raw, new DateTimeImmutable(), true, 600, '', 'Movie');
        self::assertSame('Transcoding', $details['methodDetail']);
        self::assertSame('Video Transcode', $raw['play_method_detail']);
    }

    public function testHistoryActionsUseTheAppliedFiltersWithoutPagingOrUnrelatedQueryKeys(): void
    {
        $controller = new HistoryController(new \Mk\Framework\View());
        $filters = HistoryFilters::fromQuery([
            'range' => 'custom', 'start' => '2025-01-02', 'end' => '2025-01-05',
            'search' => 'A & B?', 'user' => 'Ann', 'method' => 'transcode-audio',
            'reason' => ['Audio codec not supported', 'AudioCodecNotSupported'],
            'media_type' => 'item', 'media_title' => 'Test', 'media_id' => '1', 'media_item_type' => 'Movie',
            'p' => '5', 'timeline' => '2', 'server' => 'foreign', 'preview' => '1',
        ]);
        $actions = (new ReflectionMethod($controller, 'historyActions'))->invoke($controller, $filters);
        self::assertSame('/api/history-export.php', parse_url($actions['export'], PHP_URL_PATH));
        parse_str((string) parse_url($actions['export'], PHP_URL_QUERY), $query);
        self::assertSame($filters->queryParameters(), $query);
        parse_str($actions['query'], $saved);
        self::assertSame($query, $saved);
        self::assertSame('/history', $actions['history']);
        $default = (new ReflectionMethod($controller, 'historyActions'))->invoke($controller, new HistoryFilters());
        self::assertSame('range=30', $default['query']);
    }

    public function testSavedFilterScopeFollowsTheServerEvenOnASingleServerInstall(): void
    {
        $controller = new HistoryController(new \Mk\Framework\View());
        $server = new ReflectionProperty($controller, 'server');
        $actions = new ReflectionMethod($controller, 'historyActions');
        $filters = new HistoryFilters();
        $implicit = $actions->invoke($controller, $filters)['scope'];
        $server->setValue($controller, \Mk\Framework\JellyfinReadWeb::resolve(['server' => 'jellyfin-primary']));
        self::assertSame($implicit, $actions->invoke($controller, $filters)['scope']);
        $database = \Mk\Framework\Container::db();
        $primary = \Mk\Framework\Jellyfin\JellyfinRuntime::connection();
        foreach ([['cabin', $primary->storageScope], [$primary->id, 'changed-scope']] as [$id, $scope]) {
            $connection = new \Mk\Framework\Jellyfin\JellyfinConnection('database', 'https://other.invalid', 'test', true, 1, $scope, id: $id);
            $source = new \Mk\Framework\Jellyfin\JellyfinReadContext($database, $connection);
            $web = new ReflectionClass(\Mk\Framework\JellyfinReadWeb::class);
            $selection = $web->newInstanceWithoutConstructor();
            $web->getConstructor()->invoke($selection, $source);
            $server->setValue($controller, $selection);
            self::assertNotSame($implicit, $actions->invoke($controller, $filters)['scope']);
        }
    }

    public function testRowViewBuildsDiagnosticsDetailsAndClickToFilterUrls(): void
    {
        $controller = new HistoryController(new \Mk\Framework\View());
        $baseUrlProp = new ReflectionProperty($controller, 'jellyfinBrowserBaseUrl');
        $baseUrlProp->setValue($controller, 'https://jellyfin.example.test');
        $serverIdProp = new ReflectionProperty($controller, 'jellyfinBoundServerId');
        $serverIdProp->setValue($controller, 'server-abc123');
        $resolvedProp = new ReflectionProperty($controller, 'jellyfinLinkResolved');
        $resolvedProp->setValue($controller, true);

        $rowView = new ReflectionMethod($controller, 'rowView');
        $filters = new HistoryFilters(range: 'all');
        $row = new \Dibi\Row([
            'id' => 42,
            'item_id' => 'movie-42',
            'item_type' => 'Movie',
            'series_name' => null,
            'item_name' => 'Blade Runner 2049',
            'season_ep' => null,
            'library' => '4K Movies',
            'user_id' => 'u-1',
            'user_name' => 'Alice',
            'play_method' => 'Transcode',
            'play_method_detail' => 'Video Transcode',
            'client' => 'Jellyfin Web',
            'device' => 'Firefox Desktop',
            'source_video_codec' => 'HEVC',
            'target_video_codec' => 'H.264',
            'source_audio_codec' => 'TrueHD',
            'target_audio_codec' => 'AAC',
            'source_container' => 'MKV',
            'target_container' => 'TS',
            'is_video_direct' => 0,
            'is_audio_direct' => 0,
            'transcode_reasons' => json_encode(['Video codec not supported', 'Audio codec not supported'], JSON_THROW_ON_ERROR),
            'watched_sec' => 5400,
            'watch_duration_sec' => 5100,
            'runtime_sec' => 9840,
            'is_finished' => 0,
            'ended_at' => '2026-04-10 22:25:00',
        ]);

        $play = $rowView->invoke(
            $controller,
            $row,
            new DateTimeImmutable('2026-04-10 20:45:00'),
            new JellyfinUserAvatars(),
            $filters,
        );

        self::assertSame('history-detail-42', $play['detailId']);
        self::assertSame('/history?range=all&timeline=42#selected-play', $play['timeline']);
        self::assertSame('/history?range=all&user=Alice', $play['filterUrls']['user']);
        self::assertSame('/history?range=all&library=4K+Movies', $play['filterUrls']['library']);
        self::assertSame('/history?range=all&client=Jellyfin+Web', $play['filterUrls']['client']);
        self::assertSame(
            '/history?range=all&media_type=item&media_id=movie-42&media_item_type=Movie&media_title=Blade+Runner+2049',
            $play['filterUrls']['title'],
        );

        $details = $play['details'];
        self::assertSame('20:45', $details['startedTime']);
        self::assertSame('22:25', $details['endedTime']);
        self::assertSame('HEVC → H.264', $details['videoPath']);
        self::assertSame('TrueHD → AAC', $details['audioPath']);
        self::assertSame('MKV → TS', $details['containerPath']);
        self::assertSame(['Video codec not supported', 'Audio codec not supported'], $details['transcodeReasons']);
        self::assertSame('https://jellyfin.example.test/web/#/details?id=movie-42&serverId=server-abc123', $details['jellyfinUrl']);

        $html = $this->twig()->render('history/_history_row.twig', ['play' => $play]);
        self::assertStringNotContainsString('<details', $html);
        self::assertStringContainsString('data-history-row-toggle', $html);
        self::assertStringContainsString('id="history-detail-42"', $html);
        self::assertStringContainsString('HEVC → H.264', $html);
        self::assertStringContainsString('Video codec not supported', $html);
        self::assertStringContainsString('Open in Jellyfin', $html);
        self::assertStringContainsString('/history?range=all&amp;library=4K+Movies', $html);
    }

    public function testEpisodeTitleLinkUsesSeriesScopeAndActiveChipsRemoveIndividually(): void
    {
        $controller = new HistoryController(new \Mk\Framework\View());
        $rowView = new ReflectionMethod($controller, 'rowView');
        $activeChips = new ReflectionMethod($controller, 'activeChips');

        $filters = new HistoryFilters(
            search: 'Severance',
            user: 'Alice',
            library: 'TV Shows',
            client: 'Android TV',
            method: 'transcode',
            range: 'custom',
            start: new DateTimeImmutable('2026-03-01'),
            end: new DateTimeImmutable('2026-03-16'),
        );

        $episode = $rowView->invoke(
            $controller,
            new \Dibi\Row([
                'id' => 99,
                'item_id' => 'ep-1',
                'item_type' => 'Episode',
                'series_name' => 'Severance',
                'item_name' => 'Good News About Hell',
                'season_ep' => 'S1 E1',
                'library' => 'TV Shows',
                'user_id' => 'u-1',
                'user_name' => 'Alice',
                'play_method' => 'DirectPlay',
                'client' => 'Android TV',
                'device' => 'Shield',
                'watched_sec' => 3000,
                'watch_duration_sec' => 3000,
                'runtime_sec' => 3300,
                'is_finished' => 1,
            ]),
            new DateTimeImmutable('2026-03-05 21:00:00'),
            new JellyfinUserAvatars(),
            $filters,
        );

        self::assertStringContainsString('media_type=series', $episode['filterUrls']['title']);
        self::assertStringContainsString('media_title=Severance', $episode['filterUrls']['title']);
        self::assertStringContainsString('media_library=TV+Shows', $episode['filterUrls']['title']);

        $chips = $activeChips->invoke($controller, $filters);
        $byKey = array_column($chips, null, 'key');
        self::assertSame(['search', 'user', 'library', 'client', 'method', 'range'], array_keys($byKey));
        self::assertStringNotContainsString('user=Alice', $byKey['user']['clear_url']);
        self::assertStringContainsString('library=TV+Shows', $byKey['user']['clear_url']);
        self::assertStringNotContainsString('start=', $byKey['range']['clear_url']);
        self::assertStringNotContainsString('end=', $byKey['range']['clear_url']);
        self::assertStringContainsString('user=Alice', $byKey['range']['clear_url']);
    }

    private function twig(string $locale = 'en'): Environment
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), $locale, 'UTC');
        $twig = new Environment(new FilesystemLoader(TEMPLATES_DIR), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('t', $translator->text(...)));
        $twig->addFunction(new TwigFunction('locale_duration', $translator->duration(...)));
        $twig->addFunction(new TwigFunction('locale_number', $translator->number(...)));
        $twig->addFunction(new TwigFunction('locale_calendar_date', $translator->calendarDate(...)));

        return $twig;
    }
}
