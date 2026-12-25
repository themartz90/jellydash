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
        $data['viewerOptions'][''] = $this->translator->text('recap.all_viewers');
        $recap = (new RecapPresentation($this->translator))->summary($recap, $data['viewer']);
        $recap['coverageNote'] = $this->translator->text('recap.coverage', ['month' => $recap['label']]);
        $recap['export']['monthName'] = $recap['monthName'];
        $recap['export']['days'] = array_column($recap['days'], 'seconds');
        $recap['export']['bestDay'] = $recap['bestDay'];
        $recap['export']['bestDuration'] = $recap['bestDuration'];
        foreach ($recap['days'] as &$day) {
            $date = sprintf('%s-%02d', $recap['month'], $day['day']);
            $day['label'] = $this->translator->calendarDate($date, 'weekday_month');
            $day['duration'] = $day['known'] ? $this->translator->duration($day['seconds']) : $this->translator->text('recap.no_recorded_viewing');
        }
        unset($day);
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
