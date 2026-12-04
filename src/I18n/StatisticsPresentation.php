<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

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
            $reason = match ($item['name']) {
                'AudioCodecNotSupported', 'Audio codec not supported' => 'reason_audio_codec',
                'VideoCodecNotSupported', 'Video codec not supported' => 'reason_video_codec',
                'ContainerNotSupported', 'Container not supported' => 'reason_container',
                'BitrateTooHigh', 'Bitrate too high' => 'reason_bitrate',
                'SubtitleCodecNotSupported', 'SubtitleIsExternal', 'SubtitleIsImageBased', 'Subtitle burn-in' => 'reason_subtitles',
                default => null,
            };
            if ($reason !== null) {
                $item['name'] = $this->translator->text('playback.' . $reason);
            }
        }
        unset($item);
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
        $stats['trending'] = array_map($this->title(...), $stats['trending']);
        foreach ($stats['mostWatched'] as &$cards) {
            $cards = array_map($this->title(...), $cards);
        }
        unset($cards);

        return $stats;
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function title(array $item): array
    {
        $item['poster'] = LocalizedImageUrl::pinBackground($item['poster'], $this->translator->locale);
        if ($item['missingTitle']) {
            $item['title'] = $this->translator->text('playback.unknown_title');
        }
        $item['meta'] = $this->text('rank_counts', [
            'plays' => $this->translator->text('history.play_count', ['count' => $item['plays']]),
            'viewers' => $this->text('viewer_count', ['count' => $item['users']]),
        ]);

        return $item;
    }

    /** @param array<string, string|int> $params */
    private function text(string $key, array $params = []): string
    {
        return $this->translator->text('statistics.' . $key, $params);
    }
}
