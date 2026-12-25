<?php

declare(strict_types=1);

use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\I18n\Catalog;
use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\MonitoringExclusions;
use Mk\Framework\Jellyfin\PlaybackTimeline;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\PlayHistorySchema;
use PHPUnit\Framework\TestCase;

final class PlaybackTimelineTest extends TestCase
{
    private Database $database;
    private PlayHistoryRepository $repo;
    private string $session;
    private int $number = 0;

    protected function setUp(): void
    {
        $this->database = Container::db();
        $this->session = 'tl-' . bin2hex(random_bytes(5));
        $this->repo = new PlayHistoryRepository($this->database, new MonitoringExclusions(['Ignored']));
    }

    protected function tearDown(): void
    {
        $this->database->getDibi()->delete('play_history')->where('session_key LIKE %s', $this->session . '-%')->execute();
    }

    public function testAnchorFindsOnlyTheExactVisibleAccountAndItemOnOneServer(): void
    {
        $first = $this->play(['user_name' => 'Old name', 'first_sample_position_sec' => 100, 'last_sample_position_sec' => 400]);
        $selected = $this->play(['user_name' => 'New name']);
        $this->play(['user_id' => 'Other']);
        $this->play(['user_id' => 'USER-A']);
        $this->play(['item_type' => 'Episode']);
        $this->play(['item_id' => $this->session . '-other']);
        $this->play(['user_id' => null]);
        $other = $this->play(['server_id' => 'secondary']);
        $hidden = $this->play(['user_name' => 'Ignored']);

        $result = $this->repo->playbackTimeline($selected);
        self::assertSame([$first, $selected], array_map('intval', array_column($result['rows'], 'id')));
        self::assertSame(2, $result['total']);
        self::assertNull($this->repo->playbackTimeline($hidden));
        self::assertNull($this->repo->playbackTimeline($other));
        $secondary = new JellyfinConnection('unconfigured', '', '', true, 0, 'secondary', id: 'secondary');
        $repo = new PlayHistoryRepository($this->database, new MonitoringExclusions([]), connection: $secondary);
        self::assertSame(1, $repo->playbackTimeline($other)['total']);
        self::assertNull($repo->playbackTimeline($selected));
        $timeline = (new PlaybackTimeline(new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'Europe/Prague')))->present($result);
        self::assertTrue($timeline['entries'][1]['selected']);
        self::assertSame('01:40', $timeline['entries'][0]['first']);
        self::assertSame('06:40', $timeline['entries'][0]['last']);
        self::assertNull($timeline['entries'][1]['first']);
    }

    public function testCalendarMonthFilterMovesWithTheCalendarAndExportsTheSameRows(): void
    {
        $this->play([]);
        $filters = \Mk\Framework\Jellyfin\HistoryFilters::fromQuery(['range' => 'month', 'media_type' => 'item',
            'media_title' => 'Movie', 'media_item_type' => 'Movie', 'media_id' => $this->session . '-movie']);
        self::assertSame('month', $filters->queryParameters()['range']);
        $january = new DateTimeImmutable('2025-01-31 23:59:59');
        $february = $january->modify('+1 second');
        self::assertSame(1, $this->repo->historyTotal($filters, $january));
        self::assertSame(0, $this->repo->historyTotal($filters, $february));
        self::assertCount(1, iterator_to_array($this->repo->historyExportRows($filters, $january)));
        self::assertCount(0, iterator_to_array($this->repo->historyExportRows($filters, $february)));
    }

    public function testNoIdUsesOnlyOtherExactUnidentifiedNamesAndRejectsUnnamedOrLiveItems(): void
    {
        $anchor = $this->play(['user_id' => null]);
        $this->play(['user_id' => '']);
        $this->play(['user_id' => null, 'user_name' => 'viewer']);
        $this->play([]);
        self::assertSame(2, $this->repo->playbackTimeline($anchor)['total']);
        foreach ([['user_id' => null, 'user_name' => null], ['item_id' => ''], ['item_type' => 'TvChannel']] as $fields) {
            self::assertNull($this->repo->playbackTimeline($this->play($fields)));
        }
        self::assertNull($this->repo->playbackTimeline(-1));
    }

    public function testConfirmedMovieReplacementsAndPaginationPreserveEveryPlayInChronologicalOrder(): void
    {
        $new = $this->session . '-new';
        $old = $this->session . '-old';
        $replacements = $this->repo->movieReplacements();
        $replacements->link($old, $new);
        try {
            $ids = [];
            for ($i = 0; $i < 28; ++$i) {
                $ids[] = $this->play(['item_id' => $i < 26 ? $old : $new]);
            }
            $this->play(['item_id' => $this->session . '-same-name']);
            $second = $this->repo->playbackTimeline($ids[25]);
            self::assertSame(2, $second['page']);
            self::assertSame(2, $second['pages']);
            self::assertSame(28, $second['total']);
            $first = $this->repo->playbackTimeline($ids[26], 1);
            self::assertSame($ids, array_map('intval', array_column([...$first['rows'], ...$second['rows']], 'id')));
            self::assertSame(2, $this->repo->playbackTimeline($ids[0], 999)['page']);
        } finally {
            $replacements->unlink($old);
        }
    }

    public function testRepeatedHourUsesObservedInstantsForOrderingAndSelectedPageWithLegacyPlays(): void
    {
        $first = new DateTimeImmutable('2026-10-25T02:50:00+02:00');
        $last = new DateTimeImmutable('2026-10-25T02:10:00+01:00');
        for ($i = 0; $i < 24; ++$i) {
            $this->play([]);
        }
        $later = $this->play(['started_at' => $last->format('Y-m-d H:i:s'), 'started_at_epoch' => $last->getTimestamp()]);
        $earlier = $this->play(['started_at' => $first->format('Y-m-d H:i:s'), 'started_at_epoch' => $first->getTimestamp()]);
        $selected = $this->repo->playbackTimeline($later);
        self::assertSame(2, $selected['page']);
        self::assertSame($later, (int) $selected['rows'][0]['id']);
        $display = new PlaybackTimeline(new Translator(new Catalog(ROOT_DIR . '/locales'), 'en', 'Europe/Prague'));
        self::assertStringContainsString('02:10:00 UTC+01:00', $display->present($selected)['entries'][0]['start']);
        $pageOne = $this->repo->playbackTimeline($earlier);
        self::assertStringContainsString('02:50:00 UTC+02:00', $display->present($pageOne)['entries'][24]['start']);
        self::assertSame(1, $pageOne['page']);
        self::assertSame($earlier, (int) $pageOne['rows'][24]['id']);
        $this->database->getDibi()->delete('play_history')->where('session_key LIKE %s', $this->session . '-%')
            ->where('started_at_epoch IS NULL')->execute();
        self::assertSame([$earlier, $later], array_map('intval', array_column($this->repo->playbackTimeline($later)['rows'], 'id')));
    }

    public function testNewSamplesKeepFirstPositionAfterSeekingAndUpgradesDoNotInventIt(): void
    {
        $database = Database::sqlite(':memory:');
        $repo = new PlayHistoryRepository($database);
        $start = new DateTimeImmutable('2026-03-20 23:59:50');
        $stream = ['id' => 'view', 'itemId' => 'film', 'itemType' => 'Movie', 'itemName' => 'Film',
            'userId' => 'u', 'user' => 'Viewer', 'playMethod' => 'DirectPlay', 'runtimeSec' => 3600];
        $repo->logActiveStreams([$stream + ['watchedSec' => 900]], $start);
        $repo->logActiveStreams([$stream + ['watchedSec' => 300]], $start->modify('+20 seconds'));
        $db = $database->getDibi();
        $row = $db->select('*')->from('play_history')->fetch();
        self::assertSame(900, (int) $row['first_sample_position_sec']);
        self::assertSame(300, (int) $row['last_sample_position_sec']);
        self::assertSame(900, (int) $row['watched_sec']);
        $db->query('ALTER TABLE play_history DROP COLUMN first_sample_position_sec');
        PlayHistorySchema::ensure($database);
        $row = $db->select('*')->from('play_history')->fetch();
        self::assertNull($row['first_sample_position_sec']);
        self::assertSame(300, (int) $row['last_sample_position_sec']);
    }

    /** @param array<string, mixed> $fields */
    private function play(array $fields): int
    {
        $db = $this->database->getDibi();
        $db->insert('play_history', $fields + [
            'session_key' => $this->session . '-' . (++$this->number),
            'item_id' => $this->session . '-movie', 'item_type' => 'Movie', 'item_name' => 'Movie',
            'user_id' => 'user-a', 'user_name' => 'Viewer', 'play_method' => 'DirectPlay',
            'runtime_sec' => 3600, 'watched_sec' => 800, 'watch_duration_sec' => 300,
            'started_at' => '2025-01-02 12:00:00', 'updated_at' => '2025-01-02 12:05:00',
            'ended_at' => '2025-01-02 12:05:00',
        ])->execute();
        return (int) $db->getInsertId();
    }
}
