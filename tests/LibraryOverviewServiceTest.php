<?php

declare(strict_types=1);

use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\LibraryHistorySource;
use Mk\Framework\Jellyfin\LibraryOverviewClient;
use Mk\Framework\Jellyfin\LibraryOverviewService;
use PHPUnit\Framework\TestCase;

final class LibraryOverviewServiceTest extends TestCase
{
    public function testAllRecordedPlaysContributeToTheTotalsEvenAfterSplittingALibrary(): void
    {
        $client = new FakeLibraryOverviewClient([
            ['Id' => 'a', 'Name' => 'A', 'CollectionType' => 'movies'],
            ['Id' => 'b', 'Name' => 'B', 'CollectionType' => 'movies'],
        ], ['a|Movie' => 10, 'b|Movie' => 15]);
        $history = new FakeLibraryHistorySource([
            ['A', 171, 230000], ['B', 143, 209200], ['Anime', 50, 48000],
            ['Anime', 3, 1000], ['TV Shows', 4, 4820, 1],
        ]);
        $cache = tempnam(sys_get_temp_dir(), 'library-split-');
        self::assertIsString($cache);
        $service = new LibraryOverviewService($client, $history, $cache);
        try {
            foreach ([$service->refreshCache(), $service->cachedPayload()] as $payload) {
                self::assertSame([2, 25, 493020, 371], array_column($payload['summary'], 'raw'));
                self::assertSame('estimated_playback', $payload['summary'][2]['key']);
                self::assertSame([171, 143], array_column($payload['libraries'], 'totalPlaysRaw'));
                $other = array_column($payload['otherLibraries'], null, 'name');
                self::assertCount(2, $other);
                self::assertSame(53, $other['Anime']['totalPlaysRaw']);
                self::assertSame(49000, $other['Anime']['playbackRaw']);
                self::assertSame(4, $other['TV Shows']['totalPlaysRaw']);
                self::assertTrue($other['TV Shows']['playbackEstimated']);
            }
            self::assertSame(1, $client->folderCalls);
        } finally {
            @unlink($cache);
            @unlink($cache . '.lock');
        }
    }

    public function testNoCardsStillReportsHistoricalPlaysAndUnresolvedNames(): void
    {
        $history = new FakeLibraryHistorySource([['', 3, 400], ['0', 1, 0], ['Old name', 1, 60]]);
        $data = (new LibraryOverviewService(new FakeLibraryOverviewClient([], []), $history))->data();
        self::assertSame([0, 0, 460, 5], array_column($data['summary'], 'raw'));
        self::assertSame([], $data['libraries']);
        self::assertEqualsCanonicalizing(['', '0', 'Old name'], array_column($data['otherLibraries'], 'name'));
    }

    public function testAmbiguousNamesAndDisplayAliasesCannotDoubleCountAPlay(): void
    {
        $client = new FakeLibraryOverviewClient([
            ['Id' => 'first', 'Name' => 'Movies', 'CollectionType' => 'movies'],
            ['Id' => 'second', 'Name' => 'Movies', 'CollectionType' => 'movies'],
            ['Id' => 'standup', 'Name' => 'Stand-Up Comedy', 'CollectionType' => 'movies'],
            ['Id' => 'custom', 'Name' => 'Stand-Up', 'CollectionType' => 'movies'],
        ], []);
        $history = new FakeLibraryHistorySource([['Movies', 1, 60], ['Stand-Up', 2, 80], ['Stand-Up Comedy', 3, 45]]);
        $data = (new LibraryOverviewService($client, $history))->data();
        self::assertSame([0, 0, 3, 2], array_column($data['libraries'], 'totalPlaysRaw'));
        self::assertSame(['Movies'], array_column($data['otherLibraries'], 'name'));
        self::assertSame(6, $data['summary'][3]['raw']);
    }

    public function testMinimumViewingTimeChangeInvalidatesFreshLibraryCacheAndFailureBackoff(): void
    {
        $previous = \Mk\Framework\AppSettings::get('minimum_viewing_seconds');
        foreach ([false, true] as $failure) {
            $cachePath = sys_get_temp_dir() . '/jellydash-threshold-' . bin2hex(random_bytes(8)) . '.json';
            $client = new FakeLibraryOverviewClient(
                [['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies']],
                ['movies|Movie' => 1],
                $failure ? ['movies'] : [],
            );
            $service = new LibraryOverviewService($client, new FakeLibraryHistorySource(), $cachePath);
            try {
                \Mk\Framework\AppSettings::set('minimum_viewing_seconds', '0');
                $service->cachedPayload();
                $service->cachedPayload();
                $this->assertSame(1, $client->folderCalls);
                \Mk\Framework\AppSettings::set('minimum_viewing_seconds', '60');
                $service->cachedPayload();
                $this->assertSame(2, $client->folderCalls);
                \Mk\Framework\AppSettings::set('minimum_viewing_seconds', '0');
                $service->cachedPayload();
                $this->assertSame(3, $client->folderCalls);
            } finally {
                \Mk\Framework\AppSettings::set('minimum_viewing_seconds', $previous);
                @unlink($cachePath);
                @unlink($cachePath . '.retry');
                @unlink($cachePath . '.lock');
            }
        }
    }

    public function testLegacyContributionsLabelLibraryAndSummaryTotalsAsEstimated(): void
    {
        $client = new FakeLibraryOverviewClient(
            [['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies']],
            ['movies|Movie' => 1],
        );
        foreach ([0, 1] as $estimatedPlays) {
            $history = new class ($estimatedPlays) implements LibraryHistorySource {
                public function __construct(private int $estimatedPlays)
                {
                }

                public function itemPlaySummaries(): array
                {
                    return [new \Dibi\Row([
                        'library' => 'Movies', 'plays' => 2, 'watch_sec' => 1800,
                        'estimated_plays' => $this->estimatedPlays,
                        'started_at' => '2026-09-08 12:00:00', 'series_name' => '',
                        'item_name' => 'Movie', 'user_name' => 'Viewer',
                    ])];
                }
            };
            $data = (new LibraryOverviewService($client, $history))->data();
            $this->assertSame($estimatedPlays > 0, $data['libraries'][0]['playbackEstimated']);
            $this->assertSame(1800, $data['libraries'][0]['playbackRaw']);
            $this->assertSame($estimatedPlays > 0 ? 'Estimated Playback' : 'Total Playback', $data['summary'][2]['label']);
        }
    }

    public function testRelativeTimeUsesSingularForOneMinute(): void
    {
        $service = new LibraryOverviewService();
        $relativeTime = new \ReflectionMethod($service, 'relativeTime');

        $this->assertSame('1 minute ago', $relativeTime->invoke($service, new \DateTimeImmutable('@' . (time() - 60))));
        $this->assertSame('2 minutes ago', $relativeTime->invoke($service, new \DateTimeImmutable('@' . (time() - 120))));
        $this->assertSame('1 hour ago', $relativeTime->invoke($service, new \DateTimeImmutable('@' . (time() - 3600))));
        $this->assertSame('2 hours ago', $relativeTime->invoke($service, new \DateTimeImmutable('@' . (time() - 7200))));
        $this->assertSame('1 day ago', $relativeTime->invoke($service, new \DateTimeImmutable('@' . (time() - 86400))));
        $this->assertSame('2 days ago', $relativeTime->invoke($service, new \DateTimeImmutable('@' . (time() - 172800))));
    }

    public function testGlyphForUppercasesMultibyteInitials(): void
    {
        $service = new LibraryOverviewService();
        $glyphFor = new \ReflectionMethod($service, 'glyphFor');

        $this->assertSame('ČF', $glyphFor->invoke($service, 'české filmy'));
        $this->assertSame('Š', $glyphFor->invoke($service, 'štáb'));
        $this->assertSame('Ü', $glyphFor->invoke($service, 'über'));
    }

    public function testLargeLibrariesUseCountsWithoutEnumeratingEveryItem(): void
    {
        $client = new FakeLibraryOverviewClient(
            [
                ['Id' => 'tv', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows'],
                ['Id' => 'music', 'Name' => 'Music', 'CollectionType' => 'music'],
            ],
            [
                'tv|Series' => 1200,
                'tv|Season' => 6200,
                'tv|Episode' => 55738,
                'music|MusicArtist' => 8200,
                'music|MusicAlbum' => 18900,
                'music|Audio' => 193414,
            ],
        );

        $data = (new LibraryOverviewService($client, new FakeLibraryHistorySource()))->data();

        $this->assertCount(2, $data['libraries']);
        $this->assertSame(0, $client->itemCalls);
        $this->assertSame(6, $client->countCalls);
        $this->assertSame(55738, $data['libraries'][0]['totalFilesRaw']);
        $this->assertSame(193414, $data['libraries'][1]['totalFilesRaw']);
    }

    public function testMixedLibraryBreakdownExplainsPlayableItemTotal(): void
    {
        $client = new FakeLibraryOverviewClient(
            [['Id' => 'mixed', 'Name' => 'Mixed', 'CollectionType' => 'other']],
            [
                'mixed|Movie' => 2,
                'mixed|Series' => 3,
                'mixed|Video' => 1,
                'mixed|Episode' => 6,
            ],
        );

        $data = (new LibraryOverviewService($client, new FakeLibraryHistorySource()))->data();

        $this->assertSame(9, $data['libraries'][0]['totalFilesRaw']);
        $this->assertSame(
            ['Movies' => '2', 'Series' => '3', 'Videos' => '1', 'Episodes' => '6'],
            array_column($data['libraries'][0]['breakdown'], 'value', 'label')
        );
        $this->assertSame('9', $data['summary'][1]['value']);
    }

    public function testVirtualEpisodesAreExcludedFromLibraryCounts(): void
    {
        $client = new JellyfinClient(requester: static function (string $path): array {
            if ($path === '/Library/MediaFolders') {
                return ['Items' => [
                    ['Id' => 'mixed', 'Name' => 'Mixed', 'CollectionType' => 'other'],
                    ['Id' => 'tv', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows'],
                    ['Id' => 'anime', 'Name' => 'Anime', 'CollectionType' => 'tvshows'],
                ]];
            }

            parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
            $count = match ($query['IncludeItemTypes']) {
                'Episode' => ($query['ExcludeLocationTypes'] ?? '') === 'Virtual' ? 4 : 40,
                'Movie', 'Series', 'Season' => 1,
                default => 0,
            };
            return ['Items' => [], 'TotalRecordCount' => $count];
        });
        $data = (new LibraryOverviewService($client, new FakeLibraryHistorySource()))->data();

        $this->assertSame(['Mixed' => 5, 'TV Shows' => 4, 'Anime' => 4], array_column($data['libraries'], 'totalFilesRaw', 'name'));
        foreach ($data['libraries'] as $library) {
            $this->assertSame('4', array_column($library['breakdown'], 'value', 'label')['Episodes']);
        }
        $this->assertSame('13', $data['summary'][1]['value']);
    }

    public function testIncompleteRefreshKeepsACompleteStaleCache(): void
    {
        $cachePath = tempnam(sys_get_temp_dir(), 'jellydash-libraries-');
        self::assertIsString($cachePath);
        $cached = [
            'summary' => [['label' => 'Libraries', 'color' => '#7c5cff', 'value' => '2', 'sub' => 'selected media libraries']],
            'libraries' => [
                ['name' => 'Movies'],
                ['name' => 'TV Shows'],
            ],
            'refreshedLabel' => 'Live from Jellyfin',
            'generated_at' => 1,
            'cached' => false,
        ];
        file_put_contents($cachePath, json_encode($cached, JSON_THROW_ON_ERROR));

        $client = new FakeLibraryOverviewClient(
            [
                ['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies'],
                ['Id' => 'tv', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows'],
            ],
            [
                'movies|Movie' => 3349,
                'movies|Video' => 0,
            ],
            ['tv'],
        );

        try {
            $history = new FakeLibraryHistorySource([['Movies', 7, 620], ['Removed', 2, 60]]);
            $payload = (new LibraryOverviewService($client, $history, $cachePath))->cachedPayload();

            $this->assertSame(9, $payload['summary'][3]['raw']);
            $this->assertSame(7, $payload['libraries'][0]['totalPlaysRaw']);
            $this->assertSame(['Removed'], array_column($payload['otherLibraries'], 'name'));
            $this->assertTrue($payload['cached']);
            $this->assertTrue($payload['stale']);
            $this->assertSame('Showing cached stats after an incomplete refresh', $payload['refreshedLabel']);
            $this->assertSame(['Movies', 'TV Shows'], array_column($payload['libraries'], 'name'));
            $this->assertSame($cached, json_decode((string) file_get_contents($cachePath), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            @unlink($cachePath);
            @unlink($cachePath . '.retry');
        }
    }

    public function testCardsKeepTheLatestTitleAndSumAllItemsInTheExactLibrary(): void
    {
        $client = new FakeLibraryOverviewClient([
            ['Id' => 'anime', 'Name' => 'Anime', 'CollectionType' => 'tvshows'],
            ['Id' => 'tv', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows'],
            ['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies'],
        ], []);
        $source = new class () implements LibraryHistorySource {
            public function itemPlaySummaries(): array
            {
                return [
                    new \Dibi\Row(['library' => 'Anime', 'plays' => 4, 'watch_sec' => 800,
                        'started_at' => '2024-01-02 12:00:00', 'series_name' => 'Naruto', 'season_ep' => 'S1 E1', 'item_name' => 'Pilot']),
                    new \Dibi\Row(['library' => 'Anime', 'plays' => 1, 'watch_sec' => 60,
                        'started_at' => '2024-01-01 12:00:00', 'item_name' => 'Older item']),
                    new \Dibi\Row(['library' => 'TV Shows', 'plays' => 1, 'watch_sec' => 120,
                        'started_at' => '2024-01-01 12:00:00', 'series_name' => 'The Expanse', 'season_ep' => 'S1 E1', 'item_name' => 'Dulcinea']),
                    new \Dibi\Row(['id' => 5, 'library' => 'Movies', 'plays' => 1, 'watch_sec' => 90, 'unresolved_plays' => 1,
                        'started_at' => '2024-01-03 12:00:00', 'item_name' => 'Deleted Film']),
                    new \Dibi\Row(['id' => 6, 'library' => 'Movies', 'plays' => 1, 'watch_sec' => 15,
                        'started_at' => '2024-01-03 12:00:00', 'item_name' => 'Same second', 'user_name' => 'Alex']),
                ];
            }
        };
        $cards = (new LibraryOverviewService($client, $source))->data()['libraries'];
        self::assertSame([5, 1, 2], array_column($cards, 'totalPlaysRaw'));
        self::assertSame([860, 120, 105], array_column($cards, 'playbackRaw'));
        self::assertSame(['Naruto - S1 E1 - Pilot', 'The Expanse - S1 E1 - Dulcinea', 'Same second'], array_column($cards, 'lastPlayed'));
        self::assertSame('Alex', $cards[2]['lastUser']);
        self::assertSame([false, false, true], array_column($cards, 'hasUnconfirmedLibrary'));
        self::assertSame(0, $client->itemCalls);
    }

    public function testPartialFirstLoadShowsUnavailableLibraryWithoutWritingCache(): void
    {
        $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jellydash-libraries-' . bin2hex(random_bytes(8)) . '.json';
        $client = new FakeLibraryOverviewClient(
            [
                ['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies'],
                ['Id' => 'tv', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows'],
            ],
            [
                'movies|Movie' => 3349,
                'movies|Video' => 0,
            ],
            ['tv'],
        );

        try {
            $payload = (new LibraryOverviewService($client, new FakeLibraryHistorySource(), $cachePath))->cachedPayload();

            $this->assertTrue($payload['partial']);
            $this->assertFalse($payload['cached']);
            $this->assertSame('Some library details unavailable', $payload['refreshedLabel']);
            $this->assertSame(['Movies', 'TV Shows'], array_column($payload['libraries'], 'name'));
            $this->assertTrue($payload['libraries'][0]['available']);
            $this->assertFalse($payload['libraries'][1]['available']);
            $this->assertSame('Unavailable', $payload['libraries'][1]['totalFiles']);
            $this->assertSame('Unavailable', $payload['summary'][1]['value']);
            $this->assertFileDoesNotExist($cachePath);
        } finally {
            @unlink($cachePath);
            @unlink($cachePath . '.retry');
        }
    }

    public function testPartialFirstLoadUsesFailureBackoffWithoutReplacingTheGoodCache(): void
    {
        $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jellydash-libraries-' . bin2hex(random_bytes(8)) . '.json';
        $client = new FakeLibraryOverviewClient(
            [['Id' => 'tv', 'Name' => 'TV Shows', 'CollectionType' => 'tvshows']],
            [],
            ['tv'],
        );
        $now = 1_800_000_000;
        $service = new LibraryOverviewService(
            $client,
            new FakeLibraryHistorySource(),
            $cachePath,
            null,
            static fn (): int => $now,
            30,
        );

        try {
            $first = $service->cachedPayload();
            $second = $service->cachedPayload();

            $this->assertTrue($first['partial']);
            $this->assertFalse($first['cached']);
            $this->assertTrue($second['partial']);
            $this->assertTrue($second['cached']);
            $this->assertTrue($second['retrying']);
            $this->assertSame(1, $client->folderCalls);
            $this->assertFileDoesNotExist($cachePath);
            $this->assertFileExists($cachePath . '.retry');
        } finally {
            @unlink($cachePath);
            @unlink($cachePath . '.retry');
            @unlink($cachePath . '.lock');
        }
    }

    public function testHistoryFailureIsShownAsUnavailableInsteadOfZero(): void
    {
        $client = new FakeLibraryOverviewClient(
            [['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies']],
            ['movies|Movie' => 4, 'movies|Video' => 0],
        );
        $history = new class () implements LibraryHistorySource {
            public function itemPlaySummaries(): array
            {
                throw new RuntimeException('History database is unavailable.');
            }
        };

        $data = (new LibraryOverviewService($client, $history))->data();

        $this->assertFalse($data['complete']);
        $this->assertFalse($data['historyAvailable']);
        $this->assertSame('Playback history unavailable', $data['refreshedLabel']);
        $this->assertFalse($data['libraries'][0]['playbackAvailable']);
        $this->assertSame('Unavailable', $data['libraries'][0]['totalPlays']);
        $this->assertSame('Unavailable', $data['libraries'][0]['playback']);
        $this->assertSame('Unavailable', $data['summary'][2]['value']);
        $this->assertSame('Unavailable', $data['summary'][3]['value']);
    }

    public function testLegacyPartialCacheDoesNotKeepDiscoveredLibrariesHidden(): void
    {
        $cachePath = tempnam(sys_get_temp_dir(), 'jellydash-libraries-');
        self::assertIsString($cachePath);
        $cached = [
            'summary' => [],
            'libraries' => [['name' => 'Movies']],
            'refreshedLabel' => 'Live from Jellyfin',
            'generated_at' => 1,
            'cached' => false,
        ];
        file_put_contents($cachePath, json_encode($cached, JSON_THROW_ON_ERROR));

        $client = new FakeLibraryOverviewClient(
            [
                ['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies'],
                ['Id' => 'music', 'Name' => 'Music', 'CollectionType' => 'music'],
            ],
            [
                'movies|Movie' => 3349,
                'movies|Video' => 0,
            ],
            ['music'],
        );

        try {
            $payload = (new LibraryOverviewService($client, new FakeLibraryHistorySource(), $cachePath))->cachedPayload();

            $this->assertTrue($payload['partial']);
            $this->assertFalse($payload['cached']);
            $this->assertSame(['Movies', 'Music'], array_column($payload['libraries'], 'name'));
            $this->assertFalse($payload['libraries'][1]['available']);
            $this->assertSame($cached, json_decode((string) file_get_contents($cachePath), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            @unlink($cachePath);
            @unlink($cachePath . '.retry');
        }
    }

    public function testCompleteRefreshWritesReusableCache(): void
    {
        $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jellydash-libraries-' . bin2hex(random_bytes(8)) . '.json';
        $client = new FakeLibraryOverviewClient(
            [['Id' => 'movies', 'Name' => 'Movies', 'CollectionType' => 'movies']],
            [
                'movies|Movie' => 3349,
                'movies|Video' => 7,
            ],
        );

        try {
            $payload = (new LibraryOverviewService($client, new FakeLibraryHistorySource(), $cachePath))->refreshCache();

            $this->assertFalse($payload['partial']);
            $this->assertFalse($payload['cached']);
            $this->assertSame(3356, $payload['libraries'][0]['totalFilesRaw']);
            $this->assertFileExists($cachePath);
            $this->assertSame($payload, json_decode((string) file_get_contents($cachePath), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            @unlink($cachePath);
            @unlink($cachePath . '.retry');
        }
    }

}

final class FakeLibraryOverviewClient implements LibraryOverviewClient
{
    public int $itemCalls = 0;
    public int $countCalls = 0;
    public int $folderCalls = 0;

    /**
     * @param array<int, array<string, mixed>> $folders
     * @param array<string, int> $counts
     * @param array<int, string> $failingParents
     */
    public function __construct(
        private array $folders,
        private array $counts,
        private array $failingParents = [],
    ) {
    }

    public function mediaFolders(): array
    {
        ++$this->folderCalls;

        return $this->folders;
    }

    public function items(array $query): array
    {
        ++$this->itemCalls;
        $parentId = (string) ($query['ParentId'] ?? '');
        if (in_array($parentId, $this->failingParents, true)) {
            throw new \RuntimeException('Timed out while enumerating ' . $parentId);
        }

        return [[
            'Id' => $parentId . '-item',
            'RunTimeTicks' => 600000000,
            'MediaSources' => [['Size' => 1048576]],
        ]];
    }

    public function itemCount(array $query): int
    {
        ++$this->countCalls;
        $parentId = (string) ($query['ParentId'] ?? '');
        if (in_array($parentId, $this->failingParents, true)) {
            throw new \RuntimeException('Timed out while counting ' . $parentId);
        }

        return $this->counts[$parentId . '|' . (string) ($query['IncludeItemTypes'] ?? '')] ?? 0;
    }
}

final class FakeLibraryHistorySource implements LibraryHistorySource
{
    public function __construct(private array $groups = [])
    {
    }

    public function itemPlaySummaries(): array
    {
        return array_map(static fn (array $group): \Dibi\Row => new \Dibi\Row([
            'library' => $group[0], 'plays' => $group[1], 'watch_sec' => $group[2],
            'estimated_plays' => $group[3] ?? 0, 'started_at' => '2026-12-01 10:00:00',
            'item_name' => 'Film', 'user_name' => 'Alex',
        ]), $this->groups);
    }
}
