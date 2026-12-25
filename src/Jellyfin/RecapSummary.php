<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\AppSettings;
use Mk\Framework\Config;
use Mk\Framework\ExclusionList;

/** Shared grouping, ranking and export rules for monthly and yearly recaps. */
final class RecapSummary
{
    public function __construct(
        private ?JellyfinClient $client = null,
        private ?JellyfinUserAvatars $avatars = null,
        private readonly ?JellyfinReadContext $source = null,
    ) {
    }

    /**
     * @param iterable<\Dibi\Row> $rows
     * @return array<string, mixed>
     */
    public function build(
        iterable $rows,
        \DateTimeImmutable $start,
        string $viewer,
        \DateTimeZone $timezone,
        ?\DateTimeImmutable $through = null,
    ): array {
        $year = $through === null ? null : new YearActivity($start, $through);
        $days = [];
        $end = $start->modify($year === null ? '+1 month' : '+1 year');
        for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
            $key = $date->format('Y-m-d');
            $days[$key] = [
                'day' => (int) $date->format('j'),
                'date' => $key,
                'future' => $through !== null && $date > $through,
                'label' => $date->format('l j F'),
                'minutes' => 0,
                'seconds' => 0,
                'height' => 0.0,
                'duration' => 'No recorded viewing',
                'known' => false,
                'plays' => 0,
            ];
        }

        $plays = 0;
        $titles = [];
        $totalSeconds = 0;
        $estimatedSeconds = 0;
        $otherSeconds = 0;
        $otherPlays = 0;
        $viewers = [];
        foreach ($rows as $row) {
            $seconds = $this->viewingSeconds($row);
            ++$plays;
            $totalSeconds += $seconds;
            if ($row['watch_duration_sec'] === null) {
                $estimatedSeconds += $seconds;
            }

            $startedAt = (string) ($row['started_at'] ?? '');
            $day = substr($startedAt, 0, 10);
            $year?->record($startedAt, (string) ($row['client'] ?? ''), $seconds);
            $rawName = (string) ($row['user_name'] ?? '');
            $missingName = trim($rawName) === '';
            $displayName = $missingName ? 'Unknown viewer' : $rawName;
            $userId = trim((string) ($row['user_id'] ?? ''));
            if (isset($days[$day])) {
                $days[$day]['seconds'] += $seconds;
                $days[$day]['known'] = true;
                ++$days[$day]['plays'];
            }

            $viewerKey = $missingName ? "missing\0" : "named\0" . $rawName;
            $viewers[$viewerKey] ??= [
                'name' => $displayName,
                'missingName' => $missingName,
                'initials' => $this->initials($displayName),
                'avatarUrl' => '',
                'seconds' => 0,
                'plays' => 0,
            ];
            if ($viewers[$viewerKey]['avatarUrl'] === '' && $userId !== '') {
                $viewers[$viewerKey]['avatarUrl'] = $this->avatars()->url($userId) ?? '';
            }
            $viewers[$viewerKey]['seconds'] += $seconds;
            ++$viewers[$viewerKey]['plays'];

            if (!$this->isMovieOrEpisode((string) ($row['item_type'] ?? ''))) {
                $otherSeconds += $seconds;
                ++$otherPlays;
            } elseif ($year === null) {
                $titles[] = $row;
            } else {
                $this->addTitle($titles, $row, $seconds);
            }
        }

        $peakSeconds = max(array_column($days, 'seconds'));
        $activeDays = 0;
        foreach ($days as &$day) {
            if ($day['known']) {
                ++$activeDays;
                $day['minutes'] = (int) round($day['seconds'] / 60);
                $day['duration'] = $this->duration((int) $day['seconds']);
                $day['height'] = $peakSeconds > 0
                    ? round(((int) $day['seconds'] / $peakSeconds) * 100, 2)
                    : 0.0;
            }
            if ($year !== null) {
                unset($day['height'], $day['label'], $day['duration'], $day['minutes']);
            }
        }
        unset($day);

        $unconfirmed = false;
        $rankingRows = $this->rankingRows(array_values($titles), $year === null, $unconfirmed);
        unset($titles);
        $groups = $this->titleGroups($rankingRows);
        $movies = array_values(array_filter($groups, static fn (array $group): bool => $group['type'] === 'Movie'));
        $series = array_values(array_filter($groups, static fn (array $group): bool => $group['type'] === 'Series'));

        $viewerRows = array_values($viewers);
        usort($viewerRows, $this->rankRows(...));
        foreach ($viewerRows as &$person) {
            $person['duration'] = $this->duration((int) $person['seconds']);
            $person['percent'] = $totalSeconds > 0
                ? (int) round(((int) $person['seconds'] / $totalSeconds) * 100)
                : 0;
        }
        unset($person);

        $bestDay = null;
        $bestDate = null;
        if ($peakSeconds > 0) {
            foreach ($days as $day) {
                if ($day['seconds'] === $peakSeconds) {
                    $date = new \DateTimeImmutable($day['date'], $timezone);
                    $bestDay = $date->format('j F');
                    $bestDate = $date->format('Y-m-d');
                    break;
                }
            }
        }

        $excludesRankedLibraries = $this->excludedLibraries() !== [];
        $rankingNote = $excludesRankedLibraries ? 'Movie and series rankings leave out libraries excluded in Statistics.' : '';
        if ($otherPlays > 0) {
            $rankingNote .= ($rankingNote === '' ? '' : ' ') . $this->duration($otherSeconds)
                . ' from music and other media is included in the totals, but not in these rankings.';
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->format($year === null ? 'F Y' : 'Y'),
            'monthName' => $start->format('F'),
            'year' => $start->format('Y'),
            'days' => array_values($days),
            'totalSeconds' => $totalSeconds,
            'totalMinutes' => (int) round($totalSeconds / 60),
            'watch' => $this->duration($totalSeconds),
            'hasEstimates' => $estimatedSeconds > 0,
            'estimatedSeconds' => $estimatedSeconds,
            'estimated' => $this->duration($estimatedSeconds),
            'plays' => $plays,
            'activeDays' => $activeDays,
            'titleCount' => count($groups),
            'movieCount' => count($movies),
            'seriesCount' => count($series),
            'movies' => $year === null ? $movies : array_slice($movies, 0, 3),
            'series' => $year === null ? $series : array_slice($series, 0, 3),
            'featured' => array_slice($groups, 0, 3),
            'export' => [
                'file' => $year === null ? 'jellydash-recap-' . $start->format('Y-m') . '.png' : 'jellydash-year-' . $start->format('Y') . '.png',
                'monthName' => $start->format('F'),
                'year' => $start->format('Y'),
                'scope' => $viewer !== '' ? $viewer : 'All viewers',
                'watch' => $this->duration($totalSeconds),
                'estimated' => $estimatedSeconds > 0 ? $this->duration($estimatedSeconds) : null,
                'plays' => $plays,
                'titleCount' => count($groups),
                'activeDays' => $activeDays,
                'viewers' => array_map(static fn (array $person): array => [
                    'name' => $person['name'],
                    'initials' => $person['initials'],
                    'avatarUrl' => $person['avatarUrl'],
                    'duration' => $person['duration'],
                    'plays' => $person['plays'],
                    'percent' => $person['percent'],
                ], array_slice($viewerRows, 0, 3)),
                'titles' => array_map(static fn (array $title): array => [
                    'title' => $title['title'],
                    'type' => $title['type'],
                    'duration' => $title['duration'],
                    'plays' => $title['plays'],
                    'poster' => $title['poster'],
                ], array_slice($groups, 0, 3)),
            ],
            'viewers' => $year === null ? $viewerRows : array_slice($viewerRows, 0, 3),
            ...($year?->results() ?? []),
            'bestDay' => $bestDay,
            'bestDate' => $bestDate,
            'bestSeconds' => $peakSeconds,
            'bestDuration' => $this->duration($peakSeconds),
            'empty' => $plays === 0,
            'scopeLabel' => $viewer !== '' ? $viewer : 'All viewers',
            'coverageNote' => 'Based on recorded plays in ' . $start->format($year === null ? 'F Y' : 'Y')
                . '. Days without entries mean no recorded viewing; they do not prove that nothing was watched.',
            'rankingNote' => $rankingNote,
            'unconfirmedRanking' => $unconfirmed,
            'excludesRankedLibraries' => $excludesRankedLibraries,
            'timezone' => $timezone->getName(),
            'otherSeconds' => $otherSeconds,
            'otherWatch' => $this->duration($otherSeconds),
            'otherPlays' => $otherPlays,
            'hasOtherMedia' => $otherPlays > 0,
        ];
    }

    /** @return array<string, mixed> */
    public function dayEntry(\Dibi\Row $row, string $user, string $userId, int $seconds): array
    {
        $startedAt = (string) ($row['started_at'] ?? '');
        $type = (string) ($row['item_type'] ?? '');
        $missingUser = trim($user) === '';
        $user = $missingUser ? 'Unknown viewer' : $user;
        $isEpisode = strcasecmp($type, 'Episode') === 0;
        $itemName = trim((string) ($row['item_name'] ?? ''));
        $seriesName = trim((string) ($row['series_name'] ?? ''));
        $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
        $detail = match (true) {
            $isEpisode => implode(' · ', array_filter(
                [trim((string) ($row['season_ep'] ?? '')), $itemName],
                static fn (string $part): bool => $part !== '',
            )),
            strcasecmp($type, 'Movie') === 0 => 'Movie',
            $type === 'Audio' => 'Audio',
            $type === 'MusicVideo' => 'Music video',
            $type === 'TvChannel' => 'Live TV',
            default => $type !== '' ? $type : 'Video',
        };

        return [
            'time' => strlen($startedAt) >= 16 ? substr($startedAt, 11, 5) : '',
            'user' => $user,
            'missingUser' => $missingUser,
            'initials' => $this->initials($user),
            'avatarUrl' => $this->avatars()->url($userId) ?? '',
            'title' => $isEpisode && $seriesName !== '' ? $seriesName : ($itemName !== '' ? $itemName : 'Unknown title'),
            'missingTitle' => (!$isEpisode || $seriesName === '') && $itemName === '',
            'detail' => $detail,
            'type' => $type,
            'seconds' => $seconds,
            'duration' => $this->duration($seconds),
            'estimated' => $row['watch_duration_sec'] === null,
            'poster' => $this->isMovieOrEpisode($type) ? $this->poster($itemId, $isEpisode) : null,
        ];
    }

    /**
     * Fold repeat plays before ranking a year. Keep library evidence and
     * per-episode identity, as in the monthly ranking. Rows arrive newest first.
     *
     * @param array<string, \Dibi\Row> $titles
     */
    private function addTitle(array &$titles, \Dibi\Row $row, int $seconds): void
    {
        $id = (string) ($row['resolved_item_id'] ?? $row['item_id'] ?? '');
        $key = json_encode([
            $row['item_type'], $id, $row['series_name'], $id === '' ? $row['item_name'] : '',
            $row['library'], $row['library_resolved_at'] !== null,
        ], JSON_THROW_ON_ERROR);
        if (!isset($titles[$key])) {
            $titles[$key] = new \Dibi\Row([
                'item_type' => $row['item_type'], 'item_id' => $id,
                'series_name' => $row['series_name'], 'item_name' => $row['item_name'],
                'library' => $row['library'], 'library_resolved_at' => $row['library_resolved_at'],
                'started_at' => $row['started_at'], 'watch_duration_sec' => 0, 'recap_plays' => 0,
            ]);
        }
        $title = $titles[$key];
        $title['watch_duration_sec'] = $title['watch_duration_sec'] + $seconds;
        $title['recap_plays'] = $title['recap_plays'] + 1;
    }

    private function avatars(): JellyfinUserAvatars
    {
        return $this->avatars ??= new JellyfinUserAvatars($this->source);
    }

    private function initials(string $name): string
    {
        $letters = '';
        foreach (preg_split('/\s+/', trim($name)) ?: [] as $part) {
            if ($part !== '') {
                $letters .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }

        return mb_substr($letters !== '' ? $letters : 'U', 0, 2);
    }

    public function viewingSeconds(\Dibi\Row $row): int
    {
        return max(0, (int) ($row['watch_duration_sec'] ?? $row['watched_sec'] ?? 0));
    }

    private function isMovieOrEpisode(string $type): bool
    {
        return strcasecmp($type, 'Movie') === 0 || strcasecmp($type, 'Episode') === 0;
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, \Dibi\Row>
     */
    private function rankingRows(array $rows, bool $lookup, bool &$unconfirmed): array
    {
        $rows = array_values(array_filter(
            $rows,
            fn (\Dibi\Row $row): bool => $this->isMovieOrEpisode((string) ($row['item_type'] ?? '')),
        ));
        $excluded = $this->excludedLibraries();
        if ($rows === [] || $excluded === []) {
            return $rows;
        }

        $unresolved = [];
        foreach ($rows as $row) {
            if (trim((string) ($row['library'] ?? '')) === ''
                || trim((string) ($row['library_resolved_at'] ?? '')) === '') {
                $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
                if ($itemId !== '') {
                    $unresolved[$this->normalizedItemId($itemId)] = $itemId;
                }
            }
        }

        $meta = [];
        // Annual recaps can cover thousands of items. Use only local evidence
        // there and let the existing library backfill resolve missing labels.
        if ($lookup && $unresolved !== []) {
            try {
                $client = $this->source?->verifiedClient() ?? ($this->client ?? new JellyfinClient())->verifiedRead();
                foreach ($client->itemImportMeta(array_values($unresolved)) as $itemId => $itemMeta) {
                    $meta[$this->normalizedItemId((string) $itemId)] = $itemMeta;
                }
            } catch (\Throwable) {
                // Unconfirmed library membership cannot satisfy a ranking exclusion.
            }
        }

        return array_values(array_filter($rows, function (\Dibi\Row $row) use ($excluded, $meta, &$unconfirmed): bool {
            $library = trim((string) ($row['library'] ?? ''));
            if ($library !== '' && trim((string) ($row['library_resolved_at'] ?? '')) !== '') {
                return !in_array(mb_strtolower($library), $excluded, true);
            }
            $itemId = $this->normalizedItemId((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
            $library = trim((string) ($meta[$itemId]['library'] ?? ''));
            if ($library === '') {
                $unconfirmed = true;
                return false;
            }
            return !in_array(mb_strtolower($library), $excluded, true);
        }));
    }

    /** @return list<string> */
    public function excludedLibraries(): array
    {
        if ($this->source?->isSecondary() === true) {
            return array_map(mb_strtolower(...), $this->source->history()->secondaryExclusions()['ranking_libraries']);
        }

        $raw = AppSettings::get('trending_exclude_libraries')
            ?? (string) Config::get('TRENDING_EXCLUDE_LIBRARIES', '');

        return array_map(
            static fn (string $name): string => mb_strtolower($name, 'UTF-8'),
            ExclusionList::parse($raw),
        );
    }

    private function normalizedItemId(string $itemId): string
    {
        return strtolower(str_replace('-', '', trim($itemId)));
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, mixed>>
     */
    private function titleGroups(array $rows): array
    {
        $seriesLibraries = [];
        $episodeLibraries = [];
        foreach ($rows as $row) {
            $library = trim((string) ($row['library'] ?? ''));
            if (strcasecmp((string) ($row['item_type'] ?? ''), 'Episode') !== 0
                || $library === '' || trim((string) ($row['library_resolved_at'] ?? '')) === '') {
                continue;
            }
            $name = trim((string) ($row['series_name'] ?? ''));
            $id = ThemePlaybackExclusions::canonicalItemId((string) ($row['item_id'] ?? ''));
            if ($name !== '') {
                $seriesLibraries[$name][$library] = $library;
            }
            if ($id !== '') {
                $episodeLibraries[$id][$library] = $library;
            }
        }

        $groups = [];
        foreach ($rows as $row) {
            $isEpisode = strcasecmp((string) ($row['item_type'] ?? ''), 'Episode') === 0;
            $itemId = trim((string) ($row['resolved_item_id'] ?? $row['item_id'] ?? ''));
            $library = trim((string) ($row['library'] ?? ''));
            $libraryConfirmed = $library !== '' && trim((string) ($row['library_resolved_at'] ?? '')) !== '';
            if ($isEpisode && !$libraryConfirmed) {
                // Use confirmed evidence only when it identifies one library.
                // Same-named shows in different libraries must stay separate.
                $id = ThemePlaybackExclusions::canonicalItemId($itemId);
                $name = trim((string) ($row['series_name'] ?? ''));
                $candidates = $episodeLibraries[$id] ?? $seriesLibraries[$name] ?? [];
                if (count($candidates) === 1) {
                    $library = array_values($candidates)[0];
                    $libraryConfirmed = true;
                }
            }
            $title = trim((string) ($isEpisode ? ($row['series_name'] ?? '') : ($row['item_name'] ?? '')));
            $missingTitle = $title === '';
            $title = $title !== '' ? $title : ($isEpisode ? 'Unknown series' : 'Untitled movie');
            $key = $isEpisode
                ? "series\0" . $title . "\0" . ($libraryConfirmed ? $library : '')
                : 'movie:' . ($itemId !== ''
                    ? ThemePlaybackExclusions::canonicalItemId($itemId)
                    : "title\0" . $title . "\0" . $library);
            if ($isEpisode && trim((string) ($row['series_name'] ?? '')) === '') {
                $key .= "\0" . ThemePlaybackExclusions::canonicalItemId($itemId);
            }

            $groups[$key] ??= [
                'title' => $title,
                'missingTitle' => $missingTitle,
                'year' => null,
                'plays' => 0,
                'seconds' => 0,
                'duration' => '0m',
                'poster' => $this->poster($itemId, $isEpisode),
                'type' => $isEpisode ? 'Series' : 'Movie',
                '_latest' => '',
                '_key' => $key,
            ];
            $groups[$key]['plays'] += (int) ($row['recap_plays'] ?? 1);
            $groups[$key]['seconds'] += $this->viewingSeconds($row);
            $startedAt = (string) ($row['started_at'] ?? '');
            if ($startedAt > $groups[$key]['_latest']) {
                $groups[$key]['_latest'] = $startedAt;
                $groups[$key]['poster'] = $this->poster($itemId, $isEpisode);
            }
        }

        $groups = array_values($groups);
        usort($groups, $this->rankRows(...));
        foreach ($groups as &$group) {
            $group['duration'] = $this->duration((int) $group['seconds']);
            unset($group['_latest'], $group['_key']);
        }
        unset($group);

        return $groups;
    }

    /** @param array<string, mixed> $left @param array<string, mixed> $right */
    private function rankRows(array $left, array $right): int
    {
        return ((int) ($right['seconds'] ?? 0) <=> (int) ($left['seconds'] ?? 0))
            ?: ((int) ($right['plays'] ?? 0) <=> (int) ($left['plays'] ?? 0))
            ?: strcmp((string) ($left['title'] ?? $left['name'] ?? ''), (string) ($right['title'] ?? $right['name'] ?? ''))
            ?: strcmp((string) ($left['_key'] ?? ''), (string) ($right['_key'] ?? ''));
    }

    private function poster(string $itemId, bool $series): ?string
    {
        if ($itemId === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $itemId)) {
            return null;
        }
        $url = '/api/image.php?item=' . rawurlencode($itemId) . '&type=Primary&maxWidth=320&retained=1';

        if ($series) {
            $url .= '&kind=series';
        }
        return $this->source?->path($url) ?? $url;
    }

    public function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds > 0 && $seconds < 60) {
            return '<1m';
        }
        $minutes = intdiv($seconds, 60);
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return $hours > 0 ? $hours . 'h ' . $remaining . 'm' : $minutes . 'm';
    }
}
