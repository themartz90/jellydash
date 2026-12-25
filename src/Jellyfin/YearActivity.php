<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

/** Watch time belongs to the start date. Hours, weekdays and clients count starts. */
final class YearActivity
{
    /** @var array<string, int> */
    private array $months = [];
    /** @var array<int, int> */
    private array $hours;
    /** @var array<int, int> */
    private array $weekdays;
    /** @var array<string, int> */
    private array $clients = [];

    public function __construct(private \DateTimeImmutable $start, private \DateTimeImmutable $through)
    {
        $this->hours = array_fill(0, 24, 0);
        $this->weekdays = array_fill(1, 7, 0);
        for ($i = 0; $i < 12; ++$i) {
            $this->months[$start->modify('+' . $i . ' months')->format('Y-m')] = 0;
        }
    }

    public function record(string $startedAt, string $client, int $seconds): void
    {
        $this->months[substr($startedAt, 0, 7)] += $seconds;
        $date = new \DateTimeImmutable(substr($startedAt, 0, 10), $this->start->getTimezone());
        ++$this->weekdays[(int) $date->format('N')];
        ++$this->hours[(int) substr($startedAt, 11, 2)];
        if (trim($client) !== '') {
            $this->clients[$client] = ($this->clients[$client] ?? 0) + 1;
        }
    }

    /** @return array<string, mixed> */
    public function results(): array
    {
        ksort($this->clients, SORT_STRING);
        $peak = static function (array $values): int|string|null {
            if ($values === [] || max($values) === 0) {
                return null;
            }

            return array_search(max($values), $values, true);
        };
        $client = $peak($this->clients);

        return [
            'through' => $this->through->format('Y-m-d'),
            'months' => $this->months,
            'bestMonth' => $peak($this->months),
            'peakHour' => $peak($this->hours),
            'peakWeekday' => $peak($this->weekdays),
            'topClient' => $client === null ? null : (string) $client,
            'clientPlays' => $client === null ? 0 : $this->clients[$client],
            'hourPlays' => max($this->hours),
            'weekdayPlays' => max($this->weekdays),
        ];
    }
}
