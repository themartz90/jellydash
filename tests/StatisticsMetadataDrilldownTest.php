<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Jellyfin\HistoryCsvExporter;
use Mk\Framework\Jellyfin\HistoryFilters;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use PHPUnit\Framework\TestCase;

final class StatisticsMetadataDrilldownTest extends TestCase
{
    private PlayHistoryRepository $repository;
    private \Dibi\Connection $db;
    private const USER = 'PHPUnit Metadata Drilldowns';

    protected function setUp(): void
    {
        $this->repository = new PlayHistoryRepository(Container::db());
        $this->db = Container::db()->getDibi();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    public function testCodecFiltersAreExactAndCarryThroughEveryHistoryRead(): void
    {
        foreach (['HEVC', 'hevc', 'HEVC extra', 'AV1', 'H.264', 'A%_"雪'] as $index => $codec) {
            $this->play('codec-' . $index, ['sourceVideoCodec' => $codec]);
        }
        $filters = HistoryFilters::fromQuery(['user' => self::USER, 'range' => 'all', 'codec' => ['HEVC', 'AV1']]);
        self::assertSame(['HEVC', 'AV1'], $filters->queryParameters()['codec'] ?? null);
        self::assertSame(2, $this->repository->historyTotal($filters));
        self::assertSame(2, $this->repository->historyAggregate($filters)['plays']);
        self::assertCount(2, $this->repository->historyRows($filters));
        self::assertCount(2, iterator_to_array($this->repository->historyExportRows($filters)));
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        self::assertSame(2, (new HistoryCsvExporter($this->repository))->write($filters, $stream));
        fclose($stream);
        self::assertSame(1, $this->repository->historyTotal(HistoryFilters::fromQuery([
            'user' => self::USER, 'range' => 'all', 'codec' => 'A%_"雪',
        ])));
    }

    public function testCodecBarsKeepExactMembersIncludingOtherAndWhitespaceVariants(): void
    {
        foreach (['HEVC', 'HEVC ', 'AV1', 'H.264', 'VP9', 'MPEG2', 'VC1', 'Other codecs', 'VP8', 'MPEG4'] as $index => $codec) {
            $this->play('group-' . $index, ['sourceVideoCodec' => $codec]);
        }
        $stats = (new PlaybackStatisticsService($this->repository))->data('week', new DateTimeImmutable('2091-10-08 12:00:00'));
        self::assertCount(7, $stats['codecs']);
        foreach ($stats['codecs'] as $bar) {
            self::assertArrayHasKey('href', $bar);
            parse_str((string) parse_url($bar['href'], PHP_URL_QUERY), $query);
            self::assertSame('2091-10-02', $query['start']);
            self::assertSame('2091-10-09', $query['end']);
            self::assertSame($bar['count'], $this->repository->historyTotal(HistoryFilters::fromQuery($query)));
        }
    }

    public function testHistoryCodecScopeSurvivesControllerFormsAndPagination(): void
    {
        $this->play('included', ['sourceVideoCodec' => 'HEVC', 'transcodeReasons' => ['Audio codec not supported']]);
        $this->play('excluded', ['sourceVideoCodec' => 'AV1', 'transcodeReasons' => ['Video codec not supported']]);
        $query = ['user' => self::USER, 'range' => 'custom', 'start' => '2091-10-02', 'end' => '2091-10-09', 'codec' => ['HEVC'], 'reason' => ['Audio codec not supported']];
        $previous = $_GET;
        $_GET = $query;
        try {
            $translator = new \Mk\Framework\I18n\Translator(new \Mk\Framework\I18n\Catalog(ROOT_DIR . '/locales'), 'en', 'UTC');
            $view = new class ($translator) extends \Mk\Framework\View {
                public array $data = [];
                public function __construct(private \Mk\Framework\I18n\Translator $translations)
                {
                }
                public function translator(): \Mk\Framework\I18n\Translator
                {
                    return $this->translations;
                }
                public function render(string $template, array $data = []): void
                {
                    $this->data = $data;
                }
            };
            $controller = new \Mk\Framework\Pages\HistoryController($view);
            $controller->handle();
            self::assertSame(1, $view->data['summary']['filtered_total']);
            self::assertCount(1, $view->data['groups'][0]['plays']);
            $scope = $view->data['filters']['metadata_scopes'][0];
            self::assertSame(['HEVC'], $scope['values']);
            parse_str((string) parse_url($scope['clear_url'], PHP_URL_QUERY), $clear);
            self::assertArrayNotHasKey('codec', $clear);
            self::assertSame('2091-10-02', $clear['start']);
            self::assertSame(self::USER, $clear['user']);
            self::assertSame($query['reason'], $clear['reason']);
            $reasonScope = $view->data['filters']['metadata_scopes'][1];
            self::assertSame($query['reason'], $reasonScope['values']);
            parse_str((string) parse_url($reasonScope['clear_url'], PHP_URL_QUERY), $reasonClear);
            self::assertArrayNotHasKey('reason', $reasonClear);
            self::assertSame($query['codec'], $reasonClear['codec']);
            $url = (new ReflectionMethod($controller, 'historyUrl'))->invoke($controller, HistoryFilters::fromQuery($query), 2);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $page);
            self::assertSame(['HEVC'], $page['codec']);
            self::assertSame('2', $page['p']);
            self::assertSame($query['reason'], $page['reason']);
            $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(TEMPLATES_DIR));
            $twig->addFunction(new \Twig\TwigFunction('t', $translator->text(...)));
            $twig->addFunction(new \Twig\TwigFunction('locale_number', $translator->number(...)));
            $twig->addFunction(new \Twig\TwigFunction('locale_duration', $translator->duration(...)));
            $twig->addFunction(new \Twig\TwigFunction('locale_calendar_date', $translator->calendarDate(...)));
            $header = $twig->load('history/index.twig')->renderBlock('dashboard_header', $view->data);
            self::assertStringContainsString('Source video codec: HEVC', $header);
            self::assertStringContainsString('name="codec[]" value="HEVC"', $header);
            self::assertStringContainsString('Transcoding reason: Audio codec not supported', $header);
            self::assertStringContainsString('name="reason[]" value="Audio codec not supported"', $header);
            $export = $twig->render('history/_export_dialog.twig', $view->data);
            self::assertStringContainsString('name="codec[]" value="HEVC"', $export);
            self::assertStringContainsString('name="reason[]" value="Audio codec not supported"', $export);
            self::assertStringContainsString('data-history-export-metadata-scope', $export);
        } finally {
            $_GET = $previous;
        }
    }

    public function testReasonFiltersMatchArrayTokensOnceAndCombineWithCodecs(): void
    {
        $reason = 'Video codec not supported';
        $this->play('both', ['sourceVideoCodec' => 'HEVC', 'transcodeReasons' => [$reason, 'Audio codec not supported']]);
        $this->play('audio', ['sourceVideoCodec' => 'AV1', 'transcodeReasons' => ['Audio codec not supported']]);
        $this->play('substring', ['transcodeReasons' => [$reason . ' extra']]);
        $this->play('case', ['transcodeReasons' => ['video codec not supported']]);
        $this->play('special', ['transcodeReasons' => ['A%_"雪\\reason']]);
        foreach ([
            'bad-json' => '[broken',
            'object' => '{"reason":"Video codec not supported"}',
            'numeric-object' => '{"0":"Video codec not supported"}',
            'scalar' => '"Video codec not supported"',
            'nested' => '[["Video codec not supported"]]',
        ] as $id => $encoded) {
            $this->play($id);
            $this->db->update('play_history', ['transcode_reasons' => $encoded])->where('item_id = %s', 'metadata-' . $id)->execute();
        }
        $query = ['user' => self::USER, 'range' => 'all', 'reason' => [$reason, 'Audio codec not supported']];
        $filters = HistoryFilters::fromQuery($query);
        self::assertSame($query['reason'], $filters->queryParameters()['reason'] ?? null);
        self::assertSame(2, $this->repository->historyTotal($filters));
        self::assertSame(2, $this->repository->historyAggregate($filters)['plays']);
        self::assertCount(2, $this->repository->historyRows($filters));
        self::assertCount(2, iterator_to_array($this->repository->historyExportRows($filters)));
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        self::assertSame(2, (new HistoryCsvExporter($this->repository))->write($filters, $stream));
        fclose($stream);
        self::assertSame(1, $this->repository->historyTotal(HistoryFilters::fromQuery($query + ['codec' => 'HEVC'])));
        self::assertSame(1, $this->repository->historyTotal(HistoryFilters::fromQuery([
            'user' => self::USER, 'range' => 'all', 'reason' => 'A%_"雪\\reason',
        ])));
        $stats = (new PlaybackStatisticsService($this->repository))->data('week', new DateTimeImmutable('2091-10-08 12:00:00'));
        $counts = array_column($stats['reasons'], 'count', 'name');
        self::assertSame(1, $counts[$reason]);
    }

    public function testTranscodingInsightsAndClientLinksMatchOnlyTheIndicatedPlays(): void
    {
        $audio = ['isVideoDirect' => true, 'isAudioDirect' => false, 'client' => 'Browser'];
        $this->play('one', $audio + ['transcodeReasons' => ['Audio codec not supported', 'AudioCodecNotSupported']]);
        $this->play('two', $audio + ['transcodeReasons' => ['AudioCodecNotSupported', 'VideoBitrateNotSupported']]);
        $this->play('three', ['client' => 'TV', 'isVideoDirect' => false, 'isAudioDirect' => false,
            'transcodeReasons' => ['Audio codec not supported']]);
        $this->play('four', ['isVideoDirect' => true, 'isAudioDirect' => true]);
        $this->play('five');
        $this->play('six', ['isVideoDirect' => false, 'isAudioDirect' => false, 'itemType' => 'Audio']);
        $this->play('seven', ['playMethod' => 'DirectPlay', 'transcodeReasons' => ['AudioCodecNotSupported'], 'client' => 'Browser']);
        $this->play('eight', ['isVideoDirect' => true]);
        $stats = (new PlaybackStatisticsService($this->repository))->data('week', new DateTimeImmutable('2091-10-08 12:00:00'));
        self::assertSame(7, $stats['transcodeCount']);
        self::assertSame(3, $stats['reasonCovered']);
        self::assertArrayHasKey('conversions', $stats);
        self::assertEquals(['audio' => 3, 'video' => 1, 'remux' => 1, 'unknown' => 2], array_column($stats['conversions'], 'count', 'type'));
        foreach ($stats['conversions'] as $conversion) {
            parse_str((string) parse_url($conversion['href'], PHP_URL_QUERY), $query);
            self::assertSame('transcode-' . $conversion['type'], $query['method']);
            $filters = HistoryFilters::fromQuery($query);
            self::assertSame($conversion['count'], $this->repository->historyTotal($filters));
            self::assertCount($conversion['count'], iterator_to_array($this->repository->historyExportRows($filters)));
        }
        $insight = $stats['reasonInsights'][0];
        self::assertSame('Audio codec not supported', $insight['name']);
        self::assertSame(3, $insight['count']);
        self::assertSame('Browser', $insight['client']);
        self::assertSame(2, $insight['clientCount']);
        foreach (['href' => 3, 'clientHref' => 2] as $link => $count) {
            parse_str((string) parse_url($insight[$link], PHP_URL_QUERY), $query);
            self::assertSame('2091-10-02', $query['start']);
            self::assertSame('2091-10-09', $query['end']);
            self::assertSame('transcode', $query['method']);
            self::assertEqualsCanonicalizing(['Audio codec not supported', 'AudioCodecNotSupported'], $query['reason']);
            self::assertSame($count, $this->repository->historyTotal(HistoryFilters::fromQuery($query)));
        }
    }

    public function testEquivalentReasonsMergeBeforeRankingAndRetainAllRawMembers(): void
    {
        $this->play('one', ['transcodeReasons' => ['Audio codec not supported', 'AudioCodecNotSupported', 'Audio codec not supported']]);
        $this->play('two', ['transcodeReasons' => ['AudioCodecNotSupported']]);
        $this->play('three', ['transcodeReasons' => [' Audio codec not supported ', 'Container Bitrate Exceeds Limit']]);
        $this->play('four', ['transcodeReasons' => ['ContainerBitrateExceedsLimit']]);
        $this->play('five', ['transcodeReasons' => ['CustomReason', 'Custom Reason']]);
        $stats = (new PlaybackStatisticsService($this->repository))->data('week', new DateTimeImmutable('2091-10-08 12:00:00'));
        self::assertCount(4, $stats['reasons']);
        self::assertSame([3, 2, 1, 1], array_column($stats['reasons'], 'count'));
        self::assertSame(5, $stats['reasonCovered']);
        self::assertSame('Audio codec not supported', $stats['reasons'][0]['name']);
        foreach ($stats['reasons'] as $bar) {
            parse_str((string) parse_url($bar['href'], PHP_URL_QUERY), $query);
            self::assertSame($bar['count'], $this->repository->historyTotal(HistoryFilters::fromQuery($query)));
        }
        self::assertEqualsCanonicalizing(['Audio codec not supported', 'AudioCodecNotSupported', ' Audio codec not supported '], $stats['reasons'][0]['members']);
    }

    public function testOtherReasonsKeepTheirMembersAndDifferentOccurrenceDenominator(): void
    {
        foreach (range(1, 6) as $index) {
            foreach (range(1, 3) as $play) {
                $this->play('top-' . $index . '-' . $play, ['transcodeReasons' => ['Frequent ' . $index]]);
            }
        }
        $this->play('tail-pair', ['transcodeReasons' => ['Tail A', 'Tail B']]);
        $this->play('tail-space', ['transcodeReasons' => [' Tail A ']]);
        $this->play('tail-literal', ['transcodeReasons' => ['Other reasons']]);
        $stats = (new PlaybackStatisticsService($this->repository))->data('week', new DateTimeImmutable('2091-10-08 12:00:00'));
        self::assertCount(7, $stats['reasons']);
        $other = $stats['reasons'][6];
        self::assertSame('Other reasons', $other['name']);
        self::assertSame(4, $other['count']);
        self::assertArrayHasKey('href', $other);
        parse_str((string) parse_url($other['href'], PHP_URL_QUERY), $query);
        self::assertEqualsCanonicalizing(['Tail A', 'Tail B', ' Tail A ', 'Other reasons'], $query['reason']);
        self::assertSame('2091-10-02', $query['start']);
        self::assertSame('2091-10-09', $query['end']);
        self::assertSame(3, $this->repository->historyTotal(HistoryFilters::fromQuery($query)));
    }

    public function testMetadataQueriesPreserveRawValuesAndRejectNestedValues(): void
    {
        $filters = HistoryFilters::fromQuery([
            'codec' => ['HEVC ', 'HEVC ', '', ' ', ['AV1']],
            'reason' => ' Audio codec not supported ',
        ]);
        self::assertSame(['HEVC '], $filters->codecs);
        self::assertSame([' Audio codec not supported '], $filters->reasons);
        parse_str(http_build_query($filters->queryParameters()), $roundTrip);
        self::assertSame($filters->queryParameters(), HistoryFilters::fromQuery($roundTrip)->queryParameters());
    }

    public function testNestedReasonDataOnlyMatchesItsTopLevelStrings(): void
    {
        $reason = 'Video codec not supported';
        foreach ([
            'nested-only' => [[$reason]],
            'nested-and-top' => [[$reason], $reason],
            'nested-with-wrong-case-top' => [[$reason], 'video codec not supported'],
        ] as $id => $tokens) {
            $this->play($id);
            $this->db->update('play_history', ['transcode_reasons' => json_encode($tokens, JSON_THROW_ON_ERROR)])
                ->where('item_id = %s', 'metadata-' . $id)->execute();
        }
        $filters = HistoryFilters::fromQuery(['user' => self::USER, 'range' => 'all', 'reason' => $reason]);
        self::assertSame(1, $this->repository->historyTotal($filters));
        self::assertSame('nested-and-top', $this->repository->historyRows($filters)[0]['item_name']);
        $stats = (new PlaybackStatisticsService($this->repository))->data('week', new DateTimeImmutable('2091-10-08 12:00:00'));
        $bar = array_values(array_filter($stats['reasons'], static fn (array $item): bool => $item['name'] === $reason))[0];
        self::assertSame(1, $bar['count']);
    }

    /** @param array<string, mixed> $metadata */
    private function play(string $id, array $metadata = []): void
    {
        $this->repository->logActiveStreams([array_merge([
            'id' => 'phpunit-metadata-' . $id, 'itemId' => 'metadata-' . $id,
            'itemType' => 'Movie', 'itemName' => $id, 'user' => self::USER,
            'client' => 'Fixture client', 'playMethod' => 'Transcode', 'watchedSec' => 60,
        ], $metadata)], new DateTimeImmutable('2091-10-08 12:00:00'));
    }

    private function cleanup(): void
    {
        $this->db->delete('play_history')->where('user_name = %s', self::USER)->execute();
    }
}
