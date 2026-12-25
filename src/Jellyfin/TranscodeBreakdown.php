<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

final class TranscodeBreakdown
{
    /** @param list<\Dibi\Row> $rows
     * @return array{counts: array<string, int>, members: array<string, list<string>>, covered: int,
     *     types: array<string, int>, insights: list<array{name: string, count: int, client: string, clientCount: int, missingClient: bool}>}
     */
    public static function summarize(array $rows): array
    {
        $counts = $members = $clients = $named = [];
        $types = ['video' => 0, 'audio' => 0, 'remux' => 0, 'unknown' => 0];
        $covered = 0;
        foreach ($rows as $row) {
            if ($row['play_method'] !== 'Transcode') {
                continue;
            }
            $types[$row['conversion_type']]++;
            $reasons = json_decode((string) ($row['transcode_reasons'] ?? ''));
            if (!is_array($reasons)) {
                continue;
            }
            $client = (string) ($row['client'] ?? '');
            $clientKey = $client === '' ? 'Unknown client' : $client;
            if ($client !== '') {
                $named[$clientKey] = true;
            }
            $seen = [];
            foreach ($reasons as $raw) {
                if (!is_string($raw) || trim($raw) === '') {
                    continue;
                }
                $name = TranscodeReason::name($raw);
                $members[$name][$raw] = $raw;
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $counts[$name] = ($counts[$name] ?? 0) + 1;
                $clients[$name][$clientKey] = ($clients[$name][$clientKey] ?? 0) + 1;
            }
            if ($seen !== []) {
                $covered++;
            }
        }
        arsort($counts);
        $insights = [];
        foreach (array_slice($counts, 0, 7, true) as $name => $count) {
            arsort($clients[$name]);
            $client = array_key_first($clients[$name]);
            $insights[] = [
                'name' => (string) $name,
                'count' => $count,
                'client' => (string) $client,
                'clientCount' => $clients[$name][$client],
                'missingClient' => !isset($named[$client]),
            ];
        }

        return [
            'counts' => $counts, 'members' => array_map('array_values', $members), 'covered' => $covered,
            'types' => array_filter($types), 'insights' => $insights,
        ];
    }
}
