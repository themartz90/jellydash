<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\I18n\Translator;

final class PlaybackTimeline
{
    public const PER_PAGE = 25;

    public function __construct(private Translator $translator)
    {
    }

    /** @param array<string, mixed> $play */
    public static function available(array $play): bool
    {
        return !empty($play['id']) && trim((string) ($play['item_id'] ?? '')) !== ''
            && in_array($play['item_type'] ?? '', ['Movie', 'Episode', 'MusicVideo', 'Video', 'Audio'], true)
            && (trim((string) ($play['user_id'] ?? '')) !== '' || trim((string) ($play['user_name'] ?? '')) !== '');
    }

    /**
     * @param array{anchor: \Dibi\Row, rows: list<\Dibi\Row>, total: int, page: int, pages: int, offset: int} $result
     * @return array<string, mixed>
     */
    public function present(array $result): array
    {
        $play = $result['anchor'];
        $labels = [(string) $play['item_name']];
        if ($play['item_type'] === 'Episode') {
            array_unshift($labels, (string) $play['series_name'], (string) $play['season_ep']);
        }
        $title = implode(' · ', array_filter($labels, static fn (string $part): bool => trim($part) !== ''));
        $entries = [];
        foreach ($result['rows'] as $index => $row) {
            $start = new \DateTimeImmutable((string) $row['started_at']);
            $end = $row['ended_at'] === null ? null : new \DateTimeImmutable((string) $row['ended_at']);
            $startEpoch = isset($row['started_at_epoch']) ? (int) $row['started_at_epoch'] : null;
            $endEpoch = isset($row['ended_at_epoch']) ? (int) $row['ended_at_epoch'] : null;
            $startDate = $start->format('Y-m-d');
            $endDate = $end?->format('Y-m-d');
            $positionAvailable = !str_starts_with((string) $row['session_key'], PlaybackReportingParser::SESSION_PREFIX);
            $runtime = (int) $row['runtime_sec'];
            $progress = (int) $row['watched_sec'];
            $first = $row['first_sample_position_sec'];
            $last = $row['last_sample_position_sec'];
            $entries[] = [
                'number' => $result['offset'] + $index + 1,
                'selected' => (int) $row['id'] === (int) $play['id'],
                'start' => $this->translator->calendarDate($startDate, 'medium') . ' · ' . $start->format('H:i:s')
                    . $this->translator->clockChangeSuffix($startEpoch, $endEpoch),
                'end' => $end === null ? null : ($endDate === $startDate ? '' : $this->translator->calendarDate((string) $endDate, 'medium') . ' · ') . $end->format('H:i:s')
                    . $this->translator->clockChangeSuffix($endEpoch, $startEpoch),
                'first' => $first !== null && $positionAvailable ? self::position((int) $first) : null,
                'last' => $last !== null && $positionAvailable ? self::position((int) $last) : null,
                'percent' => $positionAvailable && $runtime > 0 ? min(100, (int) round(100 * $progress / $runtime)) : null,
                'watch' => $this->translator->duration((int) ($row['watch_duration_sec'] ?? $progress)),
                'estimated' => $row['watch_duration_sec'] === null,
                'client' => implode(' · ', array_unique(array_filter([(string) $row['client'], (string) $row['device']], static fn (string $field): bool => $field !== ''))),
            ];
        }

        return [
            'title' => $title !== '' ? $title : $this->translator->text('playback.unknown_title'),
            'user' => trim((string) $play['user_name']) !== '' ? (string) $play['user_name'] : $this->translator->text('playback.unknown_user'),
            'byName' => (string) $play['user_id'] === '',
            'total' => $result['total'],
            'entries' => $entries,
        ];
    }

    private static function position(int $seconds): string
    {
        return ($seconds >= 3600 ? intdiv($seconds, 3600) . ':' : '')
            . sprintf('%02d:%02d', intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
