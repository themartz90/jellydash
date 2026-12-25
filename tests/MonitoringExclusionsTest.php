<?php

declare(strict_types=1);

use Mk\Framework\AppSettings;
use Mk\Framework\ExclusionList;
use Mk\Framework\Jellyfin\MonitoringExclusions;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\RecapSummary;
use Mk\Framework\Push\PlaybackNotifier;
use PHPUnit\Framework\TestCase;

final class MonitoringExclusionsTest extends TestCase
{
    public function testExactCaseInsensitiveNamesIncludeUnicodeAndNumericUsernames(): void
    {
        $policy = new MonitoringExclusions([' Admin ', 'admin', 'ÄNNE', '0']);
        self::assertTrue($policy->excludes('ADMIN'));
        self::assertTrue($policy->excludes('änne'));
        self::assertTrue($policy->excludes('0'));
        self::assertFalse($policy->excludes('Administrator'));
        self::assertFalse($policy->excludes('Anne'));
        self::assertFalse($policy->excludes(null));
        self::assertSame($policy->fingerprint(), (new MonitoringExclusions(['0', 'änne', 'admin']))->fingerprint());
    }

    public function testExcludedSessionsDoNotContributeEvenHiddenClientMetadata(): void
    {
        $policy = new MonitoringExclusions(['Manager']);
        $sessions = [
            ['UserName' => 'Manager', 'DeviceName' => 'private-device', 'NowPlayingItem' => ['Name' => 'private-title']],
            ['UserName' => 'manager', 'Client' => 'private-client'],
            ['UserName' => 'Viewer'],
        ];
        self::assertSame([['UserName' => 'Viewer']], $policy->filterSessions($sessions));
    }

    public function testSettingsOverrideEnvironmentAndClearingChangesTheStatisticsCacheContext(): void
    {
        $previous = AppSettings::get('ignore_users');
        $environment = getenv('IGNORE_USERS');
        try {
            AppSettings::set('ignore_users', null);
            putenv('IGNORE_USERS=Manager');
            self::assertTrue((new MonitoringExclusions())->excludes('manager'));
            $fingerprint = new ReflectionMethod(PlaybackStatisticsService::class, 'cacheContextFingerprint');
            $before = $fingerprint->invoke(new PlaybackStatisticsService());

            AppSettings::set('ignore_users', 'Viewer');
            self::assertFalse((new MonitoringExclusions())->excludes('Manager'));
            self::assertTrue((new MonitoringExclusions())->excludes('Viewer'));
            self::assertNotSame($before, $fingerprint->invoke(new PlaybackStatisticsService()));

            AppSettings::set('ignore_users', '');
            self::assertSame([], (new MonitoringExclusions())->names());
        } finally {
            AppSettings::set('ignore_users', $previous);
            putenv($environment === false ? 'IGNORE_USERS' : 'IGNORE_USERS=' . $environment);
        }
    }

    public function testExclusionListsPreserveNamesContainingCommasAcrossSettingsAndConsumers(): void
    {
        $names = ExclusionList::fromForm(['Movies, 4K', 'Doe, Jane'], 'Kids,"Docs, Nature"');
        self::assertSame(['Movies, 4K', 'Doe, Jane', 'Kids', 'Docs, Nature'], $names);
        self::assertSame(
            $names,
            ExclusionList::fromForm([], ExclusionList::csvFieldValue($names)),
        );
        self::assertSame($names, ExclusionList::parse(ExclusionList::storedValue($names)));
        self::assertSame(['Legacy One', 'Legacy Two'], ExclusionList::parse('Legacy One, Legacy Two'));
        self::assertSame(['[BracketUser]'], ExclusionList::parse('[BracketUser]'));

        $previousIgnore = AppSettings::get('ignore_users');
        $previousPushIgnore = AppSettings::get('push_ignore_users');
        $previousTrending = AppSettings::get('trending_exclude_libraries');
        try {
            AppSettings::set('ignore_users', ExclusionList::storedValue(['Doe, Jane', 'Admin']));
            $monitoring = new MonitoringExclusions();
            self::assertTrue($monitoring->excludes('doe, jane'));
            self::assertFalse($monitoring->excludes('Doe'));
            self::assertFalse($monitoring->excludes('Jane'));

            AppSettings::set('push_ignore_users', ExclusionList::storedValue(['Doe, Jane']));
            $ignoredUsers = (new ReflectionMethod(PlaybackNotifier::class, 'ignoredUsers'))->invoke(new PlaybackNotifier());
            self::assertSame(['Doe, Jane'], $ignoredUsers);

            AppSettings::set('trending_exclude_libraries', ExclusionList::storedValue(['Movies, 4K', 'Kids']));
            $statsExcluded = (new ReflectionMethod(PlaybackStatisticsService::class, 'excludedLibraries'))->invoke(new PlaybackStatisticsService());
            $summary = new RecapSummary();
            self::assertSame(['movies, 4k', 'kids'], $statsExcluded);
            self::assertSame(['movies, 4k', 'kids'], $summary->excludedLibraries());

            $rows = [];
            foreach (['Movies, 4K', 'Movies', 'Kids'] as $index => $library) {
                $rows[] = new \Dibi\Row([
                    'item_id' => 'library-' . $index, 'item_name' => 'Film ' . $index,
                    'item_type' => 'Movie', 'series_name' => null, 'user_name' => 'Sample',
                    'library' => $library, 'library_resolved_at' => '2026-01-02 12:00:00',
                    'started_at' => '2026-01-02 12:00:00', 'watch_duration_sec' => 100,
                ]);
            }
            $start = new DateTimeImmutable('2026-01-01 UTC');
            foreach ([null, $start->modify('+1 year -1 day')] as $through) {
                $recap = $summary->build($rows, $start, '', $start->getTimezone(), $through);
                self::assertSame(['Film 1'], array_column($recap['movies'], 'title'));
                self::assertSame(3, $recap['plays']);
            }
        } finally {
            AppSettings::set('ignore_users', $previousIgnore);
            AppSettings::set('push_ignore_users', $previousPushIgnore);
            AppSettings::set('trending_exclude_libraries', $previousTrending);
        }
    }
}
