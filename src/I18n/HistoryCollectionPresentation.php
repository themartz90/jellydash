<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use Mk\Framework\Health\HistoryCollectionLog;
use Mk\Framework\Health\WorkerStatusRepository;
use Mk\Framework\Jellyfin\JellyfinConnection;

final readonly class HistoryCollectionPresentation
{
    public function __construct(private Translator $translator)
    {
    }

    /**
     * @param list<JellyfinConnection> $servers
     * @return list<array{server:string, cause:string, period:string, duration:string, ongoing:bool}>
     */
    public function recent(WorkerStatusRepository $workers, array $servers, int $now): array
    {
        $items = [];
        $interval = HistoryCollectionLog::interval();
        foreach ($servers as $server) {
            $label = $server->displayName($this->translator->text('playback.multi_primary'));
            $log = $workers->collectionLog($server);
            foreach ($log->entries($now, $interval, $server->enabled && $server->configured()) as $entry) {
                $items[] = $entry + ['server' => $label];
            }
        }
        usort($items, static fn (array $a, array $b): int => (int) ($b['end'] === null) <=> (int) ($a['end'] === null)
            ?: $b['start'] <=> $a['start']);
        $recent = [];
        foreach ($items as $item) {
            $start = $item['start'];
            $end = $item['end'];
            $date = $this->translator->date($start);
            $period = $date . ' ' . $this->translator->time($start)
                . $this->translator->clockChangeSuffix($start, $end ?? $now) . ' – ';
            if ($end === null) {
                $period .= $this->translator->text('settings.collection_ongoing');
            } else {
                $endDate = $this->translator->date($end);
                $period .= ($endDate === $date ? '' : $endDate . ' ') . $this->translator->time($end)
                    . $this->translator->clockChangeSuffix($end, $start);
            }
            $recent[] = [
                'server' => $item['server'],
                'cause' => $this->translator->text($item['cause'] === 'unavailable'
                    ? 'settings.notify_event_unavailable' : 'settings.collection_' . $item['cause']),
                'period' => $period,
                'duration' => $this->translator->duration(max(1, ($end ?? $now) - $start)),
                'ongoing' => $end === null,
            ];
        }
        return $recent;
    }
}
