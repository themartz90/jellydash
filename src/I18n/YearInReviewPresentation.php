<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use Mk\Framework\Jellyfin\JellyfinReadContext;

final class YearInReviewPresentation
{
    public function __construct(private Translator $translator, private ?JellyfinReadContext $source = null)
    {
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function page(array $data): array
    {
        $t = $this->translator;
        $data['viewerOptions'][''] = $t->text('recap.all_viewers');
        $viewer = $data['viewer'];
        $r = (new RecapPresentation($t))->summary($data['recap'], $viewer);
        $through = new \DateTimeImmutable($r['through']);
        $until = $through->modify('+1 day');
        $r['label'] = $r['year'];
        $r['periodLabel'] = $r['yearToDate']
            ? $t->text('recap.through', ['date' => $t->calendarDate($r['through'], 'medium')])
            : $t->text('recap.recorded_history');
        $r['coverageNote'] = ($r['lateStart'] && !$r['empty']
            ? $t->text('recap.first_recorded', ['date' => $t->calendarDate($r['firstRecorded'], 'medium')]) . ' '
            : '') . $t->text('recap.year_coverage');
        $r['bestMonthLabel'] = $r['bestMonth'] === null ? null : $t->calendarDate($r['bestMonth'] . '-01', 'month');
        $r['bestMonthDuration'] = $r['bestMonth'] === null ? null : $t->duration($r['months'][$r['bestMonth']]);
        $r['hourLabel'] = $r['peakHour'] === null ? null : sprintf('%02d:00–%02d:00', $r['peakHour'], ($r['peakHour'] + 1) % 24);
        $r['weekdays'] = [];
        for ($i = 1; $i <= 7; ++$i) {
            // Fixed Monday through Sunday, independent of the year selected.
            $date = '2024-01-0' . $i;
            $r['weekdays'][] = $t->calendarDate($date, 'chart_weekday');
            if ($r['peakWeekday'] === $i) {
                $r['weekdayLabel'] = $t->calendarDate($date, 'weekday_name');
            }
        }

        $calendar = [];
        $months = [];
        foreach ($r['months'] as $key => $seconds) {
            $start = new \DateTimeImmutable($key . '-01');
            $future = $start >= $until;
            $calendar[$key] = [
                'label' => $t->calendarDate($key . '-01', 'month'),
                'duration' => $t->duration($seconds),
                'offset' => (int) $start->format('N'),
                'future' => $future,
                'href' => $future ? null : $this->history($start, min($until, $start->modify('+1 month')), $viewer),
                'days' => [],
            ];
            $months[] = ['label' => $t->calendarDate($key . '-01', 'chart_month'), 'seconds' => $seconds, 'future' => $future];
        }

        foreach ($r['days'] as $day) {
            $date = new \DateTimeImmutable($day['date']);
            $detail = $day['known'] ? $t->duration($day['seconds']) . ' · ' . $t->text('recap.play_count', ['count' => $day['plays']])
                : $t->text('recap.no_recorded_viewing');
            $day['label'] = $t->calendarDate($day['date'], 'weekday_month') . ' · ' . $detail;
            $day['level'] = $day['known'] ? max(1, (int) ceil(4 * $day['seconds'] / max(1, $r['bestSeconds']))) : 0;
            $day['href'] = $day['known'] ? $this->history($date, $date->modify('+1 day'), $viewer) : null;
            $calendar[substr($day['date'], 0, 7)]['days'][] = $day;
        }
        $r['calendar'] = array_values($calendar);
        $r['export'] += [
            'annual' => true, 'months' => $months, 'period' => $r['periodLabel'],
            'bestMonth' => $r['bestMonthLabel'], 'bestDay' => $r['bestDay'],
            'bestDuration' => $r['bestDuration'], 'bestMonthDuration' => $r['bestMonthDuration'],
            'weekday' => $r['weekdayLabel'] ?? '', 'hour' => $r['hourLabel'],
        ];
        unset($r['export']['monthName']);
        $data['recap'] = $r;

        return $data;
    }

    private function history(\DateTimeImmutable $start, \DateTimeImmutable $end, string $viewer): string
    {
        $query = ['range' => 'custom', 'start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
        if ($viewer !== '') {
            $query['user'] = $viewer;
        }
        $path = '/history?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->source?->path($path) ?? $path;
    }
}
