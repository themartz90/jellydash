<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

final class MonthlyRecapPresentation
{
    public function __construct(private Translator $translator)
    {
    }

    /**
     * @param array{recap: array<string, mixed>, months: array<string, string>, viewer: string, viewerOptions: array<string, string>} $data
     * @return array{recap: array<string, mixed>, months: array<string, string>, viewer: string, viewerOptions: array<string, string>}
     */
    public function page(array $data): array
    {
        $recap = $data['recap'];
        $month = $recap['month'] . '-01';
        $recap['label'] = $this->translator->calendarDate($month, 'month_year');
        $recap['monthName'] = $this->translator->calendarDate($month, 'month');
        foreach ($data['months'] as $key => $label) {
            $data['months'][$key] = $this->translator->calendarDate($key . '-01', 'month_year');
        }
        $all = $this->translator->text('recap.all_viewers');
        $data['viewerOptions'][''] = $all;
        $recap['scopeLabel'] = $data['viewer'] === '' ? $all : $data['viewer'];
        $recap['watch'] = $this->translator->duration($recap['totalSeconds']);
        $recap['estimated'] = $this->translator->duration($recap['estimatedSeconds']);
        $recap['otherWatch'] = $this->translator->duration($recap['otherSeconds']);
        $recap['bestDuration'] = $this->translator->duration($recap['bestSeconds']);
        $recap['bestDay'] = $recap['bestDate'] === null ? null : $this->translator->calendarDate($recap['bestDate'], 'day_month');
        $recap['coverageNote'] = $this->translator->text('recap.coverage', ['month' => $recap['label']]);
        $notes = [];
        if ($recap['excludesRankedLibraries']) {
            $notes[] = $this->translator->text('recap.ranking_excluded');
        }
        if ($recap['hasOtherMedia']) {
            $notes[] = $this->translator->text('recap.ranking_other', ['duration' => $recap['otherWatch']]);
        }
        $recap['rankingNote'] = implode(' ', $notes);
        foreach ($recap['days'] as &$day) {
            $date = sprintf('%s-%02d', $recap['month'], $day['day']);
            $day['label'] = $this->translator->calendarDate($date, 'weekday_month');
            $day['duration'] = $day['known'] ? $this->translator->duration($day['seconds']) : $this->translator->text('recap.no_recorded_viewing');
        }
        unset($day);
        foreach (['movies', 'series', 'featured'] as $field) {
            foreach ($recap[$field] as &$title) {
                if ($title['missingTitle']) {
                    $title['title'] = $this->translator->text($title['type'] === 'Series' ? 'recap.unknown_series' : 'recap.untitled_movie');
                }
                $title['duration'] = $this->translator->duration($title['seconds']);
            }
            unset($title);
        }
        foreach ($recap['viewers'] as &$viewer) {
            if ($viewer['missingName']) {
                $viewer['name'] = $this->unknownViewer();
                $viewer['initials'] = mb_strtoupper(mb_substr($viewer['name'], 0, 1));
            }
            $viewer['duration'] = $this->translator->duration($viewer['seconds']);
        }
        unset($viewer);

        $export = $recap['export'];
        $export['monthName'] = $recap['monthName'];
        $export['scope'] = $recap['scopeLabel'];
        $export['watch'] = $recap['watch'];
        $export['estimated'] = $recap['hasEstimates'] ? $recap['estimated'] : null;
        foreach (['viewers' => 'viewers', 'titles' => 'featured'] as $output => $source) {
            foreach ($export[$output] as $i => $item) {
                $export[$output][$i] = array_replace($item, array_intersect_key($recap[$source][$i], $item));
            }
        }
        $recap['export'] = $export;
        $data['recap'] = $recap;

        return $data;
    }

    /**
     * @param array{day: int, date: string, label: string, plays: int, seconds: int, duration: string, entries: list<array<string, mixed>>, page: int, hasMore: bool} $data
     * @return array{day: int, label: string, plays: int, duration: string, entries: list<array<string, mixed>>, page: int, hasMore: bool}
     */
    public function day(array $data): array
    {
        $data['label'] = $this->translator->calendarDate($data['date'], 'weekday_month');
        $data['duration'] = $this->translator->duration($data['seconds']);
        foreach ($data['entries'] as &$entry) {
            $entry['duration'] = $this->translator->duration($entry['seconds']);
            if ($entry['missingTitle']) {
                $entry['title'] = $this->translator->text('recap.unknown_title');
            }
            if ($entry['missingUser']) {
                $entry['user'] = $this->unknownViewer();
                $entry['initials'] = mb_strtoupper(mb_substr($entry['user'], 0, 1));
            }
            $detail = match (strtolower($entry['type'])) {
                'movie' => 'playback.kind_movie',
                'audio' => 'playback.audio',
                'musicvideo' => 'history.music_video',
                'tvchannel' => 'playback.live_tv',
                'video', '' => 'playback.kind_video',
                default => null,
            };
            if ($detail !== null) {
                $entry['detail'] = $this->translator->text($detail);
            }
            unset($entry['missingTitle'], $entry['missingUser'], $entry['type'], $entry['seconds']);
        }
        unset($entry, $data['date'], $data['seconds']);

        return $data;
    }

    private function unknownViewer(): string
    {
        return $this->translator->text('recap.unknown_viewer');
    }
}
