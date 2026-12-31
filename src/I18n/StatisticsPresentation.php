<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use Mk\Framework\Jellyfin\TranscodeReason;

final class StatisticsPresentation
{
    public function __construct(private Translator $translator)
    {
    }

    /** @param array<string, mixed> $stats @return array<string, mixed> */
    public function overview(array $stats): array
    {
        $range = $stats['range'];
        $rangeKey = 'range_' . $range;
        $stats['rangeLabel'] = $this->text($rangeKey);
        foreach ($stats['ranges'] as &$option) {
            $option['label'] = $this->text('range_' . $option['key']);
        }
        unset($option);
        $period = match (true) {
            $stats['periodStart'] === null => $this->text($rangeKey . '_sub'),
            $this->translator->locale === 'en' => (new \DateTimeImmutable($stats['periodStart']))->format('j M Y')
                . ' to ' . (new \DateTimeImmutable($stats['periodLastDay']))->format('j M Y'),
            default => $this->translator->calendarDate($stats['periodStart'], 'medium') . ' – '
                . $this->translator->calendarDate($stats['periodLastDay'], 'medium'),
        };
        $stats['subLabel'] = $this->text('range_all_libraries', ['range' => $period]);
        $stats['trendUnit'] = $this->text('trend_' . $range);
        $stats['totalWatch'] = $this->translator->duration($stats['watchSeconds']);
        $stats['totalSessionsVal'] = $this->translator->number($stats['playsRaw']);
        $stats['codecCoverage'] = $stats['playsRaw'] === 0 ? $this->text('no_session_data')
            : $this->text('codec_coverage', ['covered' => $stats['codecCovered'], 'total' => $stats['playsRaw']]);
        $stats['reasonCoverage'] = $stats['transcodeCount'] === 0 ? $this->text('no_transcodes')
            : $this->text('reason_coverage', ['covered' => $stats['reasonCovered'], 'total' => $stats['transcodeCount']]);
        $kpis = [
            [$stats['watchTimeEstimated'] ? 'estimated_watch_time' : 'total_watch_time', $stats['totalWatch']],
            ['total_plays', $stats['totalSessionsVal']],
            ['viewers', $this->translator->number($stats['viewersRaw'])],
            ['transcode_rate', $this->translator->percent($stats['transcodeRateRaw'])],
        ];
        foreach ($stats['kpis'] as $i => &$kpi) {
            [$key, $kpi['value']] = $kpis[$i];
            $kpi['label'] = $this->text($key);
            $change = $kpi['deltaChange'];
            $signed = $change === null ? '' : ($change >= 0 ? '+' : '') . $this->translator->number($change);
            $params = match ($kpi['deltaKey']) {
                'unique_viewers_count' => ['count' => $stats['viewersRaw']],
                'versus_previous' => ['change' => $signed, 'period' => $stats['rangeLabel']],
                'points_previous' => ['change' => $signed],
                default => [],
            };
            $kpi['delta'] = $this->text($kpi['deltaKey'], $params);
        }
        unset($kpi);
        $stats['totalWatchDelta'] = $stats['kpis'][0]['delta'];
        foreach ($stats['trend'] as &$bar) {
            $axisStyle = match ($range) {
                'week' => 'chart_weekday',
                'month' => 'chart_day',
                'year' => 'chart_month',
                default => null,
            };
            if ($axisStyle !== null) {
                $bar['label'] = $this->translator->calendarDate($bar['date'], $axisStyle);
                $bar['periodLabel'] = $this->translator->calendarDate($bar['date'], $range === 'year' ? 'month_year' : 'medium');
            }
            $bar['value'] = $this->translator->duration($bar['seconds']);
        }
        unset($bar);
        $stats['directVal'] = $this->translator->percent((int) $stats['directVal']);
        foreach ($stats['directnessLegend'] as &$item) {
            $item['label'] = $this->translator->text('history.' . str_replace('-', '_', $item['method']));
            $item['pct'] = $this->translator->percent((int) $item['pct']);
        }
        unset($item);
        foreach ($stats['codecs'] as &$item) {
            $item['pct'] = $this->translator->percent((int) $item['pct']);
            if ($item['grouped']) {
                $item['name'] = $this->text('other_codecs');
            }
        }
        unset($item);
        foreach ($stats['reasons'] as &$item) {
            $item['pct'] = $this->translator->percent((int) $item['pct']);
            if ($item['grouped']) {
                $item['name'] = $this->text('other_reasons');
                continue;
            }
            $item['name'] = TranscodeReason::display($item['name'], $this->translator);
        }
        unset($item);
        foreach ($stats['reasonInsights'] ?? [] as $index => $insight) {
            $stats['reasonInsights'][$index]['name'] = TranscodeReason::display($insight['name'], $this->translator);
            if ($insight['missingClient']) {
                $stats['reasonInsights'][$index]['client'] = $this->translator->text('playback.unknown_client');
            }
        }
        foreach (['topUsers', 'usersTable'] as $table) {
            foreach ($stats[$table] as &$user) {
                $user['watch'] = $this->translator->duration($user['watchSeconds']);
                $user['avg'] = $this->translator->duration($user['avgSeconds']);
                $user['plays'] = $this->translator->number($user['playsRaw']);
                $user['shareLabel'] = $this->translator->percent((int) $user['share']);
                if ($user['missingUser']) {
                    $user['user'] = $this->text('unknown_user');
                }
            }
            unset($user);
        }
        foreach (['clientBreakdown', 'clientsRanked', 'clientsTranscode', 'clientsUsage'] as $table) {
            foreach ($stats[$table] as &$client) {
                if ($client['missingName']) {
                    $client['name'] = $this->text('unknown_client');
                }
                if (isset($client['sessionsRaw'])) {
                    $client['sessions'] = $this->translator->number($client['sessionsRaw']);
                }
                if (isset($client['pct'])) {
                    $client['pct'] = $this->translator->percent((int) $client['pct']);
                }
                if (isset($client['transcodePercent'])) {
                    $client['transcodeVal'] = $this->text('transcoded_percent', ['percent' => $client['transcodePercent']]);
                    $client['transcodePctLabel'] = $this->translator->percent((int) $client['transcodePctStr']);
                    $client['directPctLabel'] = $this->translator->percent((int) $client['directPct']);
                }
                if (isset($client['watchSeconds'])) {
                    $client['watch'] = $this->translator->duration($client['watchSeconds']);
                }
            }
            unset($client);
        }
        foreach (['' => false, 'ByTime' => true] as $suffix => $byTime) {
            $present = fn (array $item): array => $this->title($item, $byTime);
            $stats['trending' . $suffix] = array_map($present, $stats['trending' . $suffix] ?? []);
            foreach ($stats['mostWatched' . $suffix] ?? [] as $type => $cards) {
                $stats['mostWatched' . $suffix][$type] = array_map($present, $cards);
            }
        }

        if (is_array($stats['activityHeatmap'] ?? null)) {
            $stats['activityHeatmap'] = $this->heatmap($stats['activityHeatmap']);
        }
        if (is_array($stats['peakConcurrent'] ?? null)) {
            $stats['peakConcurrent'] = $this->peakConcurrent($stats['peakConcurrent']);
        }

        return $stats;
    }

    /** @param array<string, mixed> $profile @return array<string, mixed> */
    public function viewerProfile(array $profile): array
    {
        $range = (string) ($profile['range'] ?? 'week');
        $rangeKey = 'range_' . $range;
        $profile['rangeLabel'] = $this->text($rangeKey);
        foreach ($profile['ranges'] as &$option) {
            $option['label'] = $this->text('range_' . $option['key']);
        }
        unset($option);

        $period = match (true) {
            ($profile['periodStart'] ?? null) === null => $this->text($rangeKey . '_sub'),
            $this->translator->locale === 'en' => (new \DateTimeImmutable((string) $profile['periodStart']))->format('j M Y')
                . ' to ' . (new \DateTimeImmutable((string) $profile['periodLastDay']))->format('j M Y'),
            default => $this->translator->calendarDate((string) $profile['periodStart'], 'medium') . ' - '
                . $this->translator->calendarDate((string) $profile['periodLastDay'], 'medium'),
        };
        $profile['subLabel'] = $this->text('range_all_libraries', ['range' => $period]);
        $profile['trendUnit'] = $this->text('trend_' . $range);
        $profile['totalWatch'] = $this->translator->duration((int) ($profile['watchSeconds'] ?? 0));
        $profile['reasonCoverage'] = (int) ($profile['transcodeCount'] ?? 0) === 0
            ? $this->text('no_transcodes')
            : $this->text('reason_coverage', ['covered' => (int) ($profile['reasonCovered'] ?? 0), 'total' => (int) ($profile['transcodeCount'] ?? 0)]);

        $viewer = is_array($profile['viewer'] ?? null) ? $profile['viewer'] : [];
        $firstSeen = $viewer['firstSeenDate'] ?? null;
        $lastSeen = $viewer['lastSeenDate'] ?? null;
        $viewer['firstSeenLabel'] = is_string($firstSeen) && $firstSeen !== ''
            ? $this->translator->calendarDate($firstSeen, 'medium')
            : '';
        $viewer['lastSeenLabel'] = is_string($lastSeen) && $lastSeen !== ''
            ? $this->translator->calendarDate($lastSeen, 'medium')
            : '';
        $viewer['lifetimeWatch'] = $this->translator->duration((int) ($viewer['lifetimeWatchSeconds'] ?? 0));
        $viewer['lifetimePlays'] = $this->translator->number((int) ($viewer['lifetimePlaysRaw'] ?? 0));
        $viewer['shareOfServerLabel'] = $this->translator->percent((int) ($viewer['shareOfServerRaw'] ?? 0));
        $profile['viewer'] = $viewer;

        $activeDays = (int) ($profile['activeDaysRaw'] ?? 0);
        foreach ($profile['kpis'] as &$kpi) {
            $metric = (string) ($kpi['metric'] ?? '');
            $kpi['label'] = match ($metric) {
                'watch_time' => $this->text(!empty($profile['watchTimeEstimated']) ? 'estimated_watch_time' : 'total_watch_time'),
                'total_plays' => $this->text('total_plays'),
                'average_play' => $this->text('average_play'),
                'transcode_rate' => $this->text('transcode_rate'),
                default => (string) ($kpi['label'] ?? ''),
            };
            $kpi['value'] = match ($metric) {
                'watch_time' => $profile['totalWatch'],
                'total_plays' => $this->translator->number((int) ($profile['playsRaw'] ?? 0)),
                'average_play' => $this->translator->duration((int) ($profile['avgSeconds'] ?? 0)),
                'transcode_rate' => $this->translator->percent((int) ($profile['transcodeRateRaw'] ?? 0)),
                default => (string) ($kpi['value'] ?? ''),
            };
            $change = $kpi['deltaChange'] ?? null;
            $signed = $change === null ? '' : ($change >= 0 ? '+' : '') . $this->translator->number((int) $change);
            $deltaKey = (string) ($kpi['deltaKey'] ?? '');
            if ($deltaKey === 'active_days_count') {
                $kpi['delta'] = $this->text('viewer_active_days', ['count' => $activeDays]);
            } else {
                $params = match ($deltaKey) {
                    'versus_previous' => ['change' => $signed, 'period' => $profile['rangeLabel']],
                    'points_previous' => ['change' => $signed],
                    default => [],
                };
                $kpi['delta'] = $this->text($deltaKey, $params);
            }
        }
        unset($kpi);

        foreach ($profile['trend'] as &$bar) {
            $axisStyle = match ($range) {
                'week' => 'chart_weekday',
                'month' => 'chart_day',
                'year' => 'chart_month',
                default => null,
            };
            if ($axisStyle !== null) {
                $bar['label'] = $this->translator->calendarDate((string) $bar['date'], $axisStyle);
                $bar['periodLabel'] = $this->translator->calendarDate((string) $bar['date'], $range === 'year' ? 'month_year' : 'medium');
            }
            $bar['value'] = $this->translator->duration((int) $bar['seconds']);
        }
        unset($bar);

        if (is_array($profile['activityHeatmap'] ?? null)) {
            $profile['activityHeatmap'] = $this->heatmap($profile['activityHeatmap']);
        }

        $profile['directVal'] = $this->translator->percent((int) $profile['directVal']);
        foreach ($profile['directnessLegend'] as &$item) {
            $item['label'] = $this->translator->text('history.' . str_replace('-', '_', (string) $item['method']));
            $item['pct'] = $this->translator->percent((int) $item['pct']);
        }
        unset($item);

        foreach ($profile['reasons'] as &$item) {
            $item['pct'] = $this->translator->percent((int) $item['pct']);
            $item['name'] = !empty($item['grouped'])
                ? $this->text('other_reasons')
                : TranscodeReason::display((string) $item['name'], $this->translator);
        }
        unset($item);

        foreach ($profile['clients'] as &$client) {
            if (!empty($client['missingName'])) {
                $client['name'] = $this->text('unknown_client');
            }
            $client['sessions'] = $this->translator->number((int) ($client['sessionsRaw'] ?? 0));
            $client['watch'] = $this->translator->duration((int) ($client['watchSeconds'] ?? 0));
            $client['transcodeVal'] = $this->text('transcoded_percent', ['percent' => (int) ($client['transcodePercent'] ?? 0)]);
            $client['transcodePctLabel'] = $this->translator->percent((int) ($client['transcodePctStr'] ?? 0));
            $client['directPctLabel'] = $this->translator->percent((int) ($client['directPct'] ?? 0));
        }
        unset($client);

        foreach ($profile['devices'] as &$device) {
            if (!empty($device['missingDevice'])) {
                $device['device'] = $this->text('viewer_unknown_device');
            }
            if (!empty($device['missingClient'])) {
                $device['client'] = $this->text('unknown_client');
            }
            $device['sessions'] = $this->translator->number((int) ($device['sessionsRaw'] ?? 0));
            $device['watch'] = $this->translator->duration((int) ($device['watchSeconds'] ?? 0));
        }
        unset($device);

        foreach ($profile['topTitles'] as &$cards) {
            $cards = array_map($this->viewerTitle(...), $cards);
        }
        unset($cards);

        return $profile;
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function viewerTitle(array $item): array
    {
        $item['poster'] = LocalizedImageUrl::pinBackground((string) $item['poster'], $this->translator->locale);
        if (!empty($item['missingTitle'])) {
            $item['title'] = $this->translator->text('playback.unknown_title');
        }
        $parts = [
            'plays' => $this->translator->text('history.play_count', ['count' => (int) ($item['plays'] ?? 0)]),
            'duration' => $this->translator->duration((int) ($item['watchedSeconds'] ?? 0)),
        ];
        $item['meta'] = $this->text('viewer_title_meta', $parts);
        $item['metaLines'] = array_values($parts);

        return $item;
    }

    /** @param array<string, mixed> $heatmap @return array<string, mixed> */
    private function heatmap(array $heatmap): array
    {
        // 2026-01-05 is a Monday; adding (dayIso - 1) days produces Mon..Sun reliably across locales.
        $dayLabel = function (int $dayIso): string {
            $isoDate = sprintf('2026-01-%02d', 4 + max(1, min(7, $dayIso)));
            return $this->translator->calendarDate($isoDate, 'chart_weekday');
        };
        $hourRange = static fn (int $hour): string => sprintf('%02d:00 - %02d:00', $hour, ($hour + 1) % 24);
        $hourStart = static fn (int $hour): string => sprintf('%02d:00', $hour);

        $rows = [];
        foreach ((array) ($heatmap['rows'] ?? []) as $row) {
            $label = $dayLabel((int) ($row['dayIso'] ?? 1));
            $cells = [];
            foreach ((array) ($row['cells'] ?? []) as $cell) {
                $hour = (int) ($cell['hour'] ?? 0);
                $count = (int) ($cell['count'] ?? 0);
                $plays = $this->translator->text('history.play_count', ['count' => $count]);
                $detail = $this->text('heatmap_cell_detail', [
                    'day' => $label,
                    'hour' => $hourRange($hour),
                    'plays' => $plays,
                ]);
                $cells[] = [
                    'hour' => $hour,
                    'count' => $count,
                    'level' => (int) ($cell['level'] ?? 0),
                    'detail' => $detail,
                ];
            }
            $rows[] = [
                'dayIso' => (int) ($row['dayIso'] ?? 1),
                'label' => $label,
                'cells' => $cells,
            ];
        }

        $peakLabel = '';
        if (!empty($heatmap['hasData']) && is_int($heatmap['peakDayIso'] ?? null) && is_int($heatmap['peakHour'] ?? null)) {
            $peakLabel = $this->text('heatmap_peak', [
                'day' => $dayLabel($heatmap['peakDayIso']),
                'hour' => $hourStart($heatmap['peakHour']),
            ]);
        }

        $heatmap['rows'] = $rows;
        $heatmap['peakLabel'] = $peakLabel;

        return $heatmap;
    }

    /** @param array<string, mixed> $peak @return array<string, mixed> */
    private function peakConcurrent(array $peak): array
    {
        $streams = (int) ($peak['peakStreams'] ?? 0);
        $transcodes = (int) ($peak['peakTranscodes'] ?? 0);
        $covered = (int) ($peak['coveredPlays'] ?? 0);
        $excluded = (int) ($peak['excludedPlays'] ?? 0);
        $total = (int) ($peak['totalPlays'] ?? 0);

        $peak['hasData'] = $streams > 0 && is_int($peak['peakAtEpoch'] ?? null);
        $peak['streamsLabel'] = $this->translator->number($streams);
        $peak['streamsUnit'] = $this->translator->text('now_playing.stream_count', ['count' => $streams]);
        $peak['transcodesLabel'] = $transcodes > 0
            ? $this->text('peak_concurrent_transcodes', ['count' => $transcodes])
            : '';
        $peak['whenLabel'] = '';
        if ($peak['hasData'] && is_string($peak['peakDate'] ?? null) && $peak['peakDate'] !== '') {
            $dateText = $this->translator->calendarDate($peak['peakDate'], 'medium');
            $timeText = $this->translator->time((int) $peak['peakAtEpoch']);
            $peak['whenLabel'] = $this->text('peak_concurrent_at', ['date' => $dateText, 'time' => $timeText]);
        }
        $peak['coverageNote'] = $covered === 0
            ? ''
            : ($excluded > 0
                ? $this->text('peak_concurrent_coverage', ['covered' => $covered, 'total' => $total])
                : $this->text('peak_concurrent_all_covered'));

        return $peak;
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function title(array $item, bool $byTime): array
    {
        $item['poster'] = LocalizedImageUrl::pinBackground($item['poster'], $this->translator->locale);
        if ($item['missingTitle']) {
            $item['title'] = $this->translator->text('playback.unknown_title');
        }
        $plays = $this->translator->text('history.play_count', ['count' => $item['plays']]);
        $viewers = $this->text('viewer_count', ['count' => $item['users']]);
        $item['meta'] = $this->text('rank_counts', ['plays' => $plays, 'viewers' => $viewers]);
        $item['metaLines'] = [$byTime ? $this->translator->duration($item['watchedSeconds']) : $plays, $viewers];

        return $item;
    }

    /** @param array<string, string|int> $params */
    private function text(string $key, array $params = []): string
    {
        return $this->translator->text('statistics.' . $key, $params);
    }
}
