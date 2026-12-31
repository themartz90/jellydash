<?php

declare(strict_types=1);

use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\I18n\LocaleRegistry;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\JellyfinSessionMapper;
use Mk\Framework\Jellyfin\NowPlayingPresentation;
use Mk\Framework\View;
use PHPUnit\Framework\TestCase;

final class PilotNowPlayingTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LocaleRegistry::localizationAvailable()) {
            self::markTestSkipped('Localized playback needs native ICU.');
        }
    }

    private function view(Translator $translator): View
    {
        $debug = getenv('APP_DEBUG');
        putenv('APP_DEBUG=true');
        try {
            return new View($translator);
        } finally {
            putenv($debug === false ? 'APP_DEBUG' : 'APP_DEBUG=' . $debug);
        }
    }

    public function testCzechFirstPaintPreservesNamesAndUsesOneDictionary(): void
    {
        $view = $this->view($this->translator());
        $stream = $this->pausedAudioTranscode();
        $html = $this->render($view, [
            'server_label' => null,
            'downloads_configured' => false,
            'show_recently_added' => true,
            'streams' => [$stream, array_replace($stream, ['id' => 'other', 'title' => 'Unknown title'])],
            'is_loading' => false,
            'stats' => $this->stats(),
        ]);
        self::assertStringContainsString('<title>Právě se přehrává | Jellydash</title>', $html);
        self::assertStringContainsString('2 přehrávání · 1 uživatel', $html);
        self::assertStringContainsString('Přehled Jellyfinu', $html);
        self::assertStringContainsString('<small>Překódování zvuku</small>', $html);
        self::assertStringContainsString('Zdroj &lt;film&gt;', $html);
        self::assertStringContainsString('<h3>Unknown title</h3>', $html);
        self::assertStringContainsString('Unknown user', $html);
        self::assertStringContainsString('1,5', $html);
        self::assertStringNotContainsString('Zdroj <film>', $html);
        self::assertSame(1, substr_count($html, 'data-jellydash-i18n='));
        self::assertStringContainsString('history_upgrade.auth_error', $html);
        self::assertStringContainsString('shell.see_version_changes', $html);
        self::assertStringNotContainsString('playback.downloads_open', $html);

        $idle = $this->render($view, [
            'server_label' => 'Jellyfin dashboard',
            'downloads_configured' => true,
            'show_recently_added' => false,
            'streams' => [],
            'is_loading' => true,
            'stats' => array_replace($this->stats(), ['active_streams' => 0, 'watch_today_available' => false]),
        ]);
        self::assertStringContainsString('<small>Jellyfin dashboard</small>', $idle);
        self::assertStringNotContainsString('Přehled Jellyfinu', $idle);
        self::assertStringContainsString('playback.downloads_open', $idle);
        self::assertStringNotContainsString('playback.recent_count', $idle);
        self::assertStringNotContainsString('data-recently-added aria-labelledby=', $idle);
    }

    public function testGermanBitratesUseTheSameUnitsOnFirstRenderAndInLiveCards(): void
    {
        $translator = new Translator(new Catalog(ROOT_DIR . '/locales'), 'de', 'Europe/Berlin');
        $stream = $this->pausedAudioTranscode();
        $html = $this->render($this->view($translator), [
            'server_label' => null,
            'downloads_configured' => false,
            'show_recently_added' => false,
            'streams' => [$stream],
            'is_loading' => false,
            'stats' => $this->stats(),
        ]);
        self::assertStringContainsString('<span>1,5</span><small>Mbit/s</small>', $html);
        self::assertStringContainsString('playback.unit_mbps', $html);
        self::assertStringContainsString('1,5 Mbit/s</strong>', $html);
        $presentation = new NowPlayingPresentation($translator);
        self::assertSame('1,5 Mbit/s', $presentation->stream($stream)['bitrateLabel']);
        self::assertSame('450 kbit/s', $presentation->stream(array_replace($stream, ['bitrate' => 450000]))['bitrateLabel']);
        unset($stream['bitrate']);
        $stream['bitrateLabel'] = 'Legacy bitrate';
        self::assertSame('Legacy bitrate', $presentation->stream($stream)['bitrateLabel']);
    }

    public function testPresentationLeavesMapperCodesAndStorageFieldsIntact(): void
    {
        $stream = $this->pausedAudioTranscode();
        $presentation = new NowPlayingPresentation($this->translator());
        $display = $presentation->stream($stream);
        self::assertSame('Překódování zvuku', $display['methodLabel']);
        self::assertSame('Pozastaveno', $display['statusLabel']);
        self::assertSame('Zdroj <film>', $display['title']);
        self::assertSame('Unknown user', $display['user']);
        self::assertContains('Zvukový kodek není podporován', $display['transcodeReasons']);
        self::assertContains('Unlisted Fixture Reason', $display['transcodeReasons']);
        self::assertSame('1,5 Mbps', $display['bitrateLabel']);
        self::assertSame('Transcode', $stream['playMethod']);
        self::assertSame('Movies', $stream['library']);
        self::assertSame('Audio Transcode', $stream['methodLabel']);
        self::assertSame(['watchToday' => 'asi <1 min', 'bandwidth' => '1,5'], $presentation->stats($this->stats()));
    }

    public function testPollLocalePinsThePageLanguageWithoutOverwritingTheBrowserPreference(): void
    {
        $original = $_COOKIE;
        try {
            $_COOKIE[LocalePreference::COOKIE] = 'cs';
            self::assertSame('en', LocalePreference::translator('en')->locale);
            self::assertSame('cs', LocalePreference::translator('cs')->locale);
            self::assertSame('cs', LocalePreference::translator('en/../../cs')->locale);
            self::assertSame('cs', LocalePreference::translator()->locale);
            self::assertSame('cs', $_COOKIE[LocalePreference::COOKIE]);
        } finally {
            $_COOKIE = $original;
        }
    }

    public function testSparseStreamKeepsItsSpecificTypeAsTheSubtitle(): void
    {
        $mapper = new JellyfinSessionMapper();
        $english = new NowPlayingPresentation(new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'UTC'));
        $czech = new NowPlayingPresentation($this->translator());
        foreach (['Movie' => 'kind_movie', 'Audio' => 'kind_music', 'Video' => 'kind_video'] as $type => $key) {
            $stream = $mapper->map([[
                'NowPlayingItem' => ['Id' => 'fixture', 'Type' => $type, 'Name' => 'Fixture item'],
                'PlayState' => ['PositionTicks' => 0],
            ]])['streams'][0];
            self::assertSame($type, $english->stream($stream)['subtitle']);
            self::assertSame($this->translator()->text('playback.' . $key), $czech->stream($stream)['subtitle']);
        }
    }

    public function testRecentMetadataUsesCountAndAgeFactsAndPreservesNamedMediaLibrary(): void
    {
        $presentation = new NowPlayingPresentation($this->translator());
        $card = [
            'library' => 'Media', 'ageDays' => 1, 'meta' => 'New series · 2 episodes',
            'displayFacts' => ['type' => 'Series', 'count' => 2, 'libraryDefault' => false],
        ];
        $display = $presentation->recent($card);
        self::assertSame('Media', $display['library']);
        self::assertSame('Včera', $display['date']);
        self::assertStringStartsWith('Nový seriál · 2 ', $display['meta']);
        self::assertStringNotContainsString('Yesterday', $display['shortDate']);
        $card['displayFacts']['libraryDefault'] = true;
        self::assertSame('Média', $presentation->recent($card)['library']);
        unset($card['displayFacts']);
        self::assertSame('New series · 2 episodes', $presentation->recent($card)['meta']);
        self::assertSame('Včera', $presentation->recent($card)['date']);
    }

    private function pausedAudioTranscode(): array
    {
        $result = (new JellyfinSessionMapper())->map([[
            'Id' => 'pilot-audio-only', 'UserId' => 'fixture', 'UserName' => 'Unknown user',
            'DeviceName' => 'Player', 'Client' => 'Fixture client',
            'NowPlayingItem' => ['Id' => 'film', 'Type' => 'Movie', 'Name' => 'Zdroj <film>', 'RunTimeTicks' => 600000000],
            'PlayState' => ['PositionTicks' => 100000000, 'PlayMethod' => 'Transcode', 'IsPaused' => true],
            'TranscodingInfo' => ['IsVideoDirect' => true, 'IsAudioDirect' => false, 'Bitrate' => 1500000,
                'TranscodeReasons' => ['AudioCodecNotSupported', 'UnlistedFixtureReason']],
        ]]);
        return $result['streams'][0];
    }

    private function stats(): array
    {
        return [
            'active_streams' => 2, 'active_users' => 1, 'transcodes' => 1, 'bandwidth_mbps' => '1.5',
            'watch_today_seconds' => 20, 'watch_today_available' => true, 'watch_today_estimated' => true,
            'collection_status' => 'degraded', 'metadata_available' => false,
        ];
    }

    private function translator(): Translator
    {
        return new Translator(new Catalog(ROOT_DIR . '/locales'), 'cs', 'Europe/Prague');
    }

    private function render(View $view, array $data): string
    {
        ob_start();
        try {
            $view->render('now_playing/index', $data + ['layout' => [
                'title_key' => 'playback.header', 'page' => 'now-playing', 'hide_footer' => true,
            ]]);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
