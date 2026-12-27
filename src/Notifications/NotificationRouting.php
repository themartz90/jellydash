<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\AppSettings;

/** One stored rule set prevents a partial save from mixing destinations and delays. */
final readonly class NotificationRouting
{
    public const KEY = 'notify_delivery_rules';
    public const CHANNELS = ['webpush' => 'Web Push', 'telegram' => 'Telegram', 'pushover' => 'Pushover',
        'discord' => 'Discord', 'ntfy' => 'ntfy', 'gotify' => 'Gotify'];
    public const CORE_EVENTS = ['playback', 'seerr', 'unavailable', 'recovered'];
    public const EVENTS = [
        'playback',
        'seerr',
        'unavailable',
        'recovered',
        'recently_added',
        'high_load',
        'task_failed',
        'digest',
    ];
    public const PLAYBACK_DELAYS = [0, 15, 30, 60, 120];
    public const AVAILABILITY_DELAYS = [60, 120, 300, 600, 900, 1800];

    /** @param array<string, list<string>> $routes */
    private function __construct(
        public int $playbackDelay,
        public int $availabilityDelay,
        public array $routes,
        public bool $invalid = false,
        private bool $legacy = false,
    ) {
    }

    public static function current(): self
    {
        try {
            $stored = AppSettings::get(self::KEY, requireAvailable: true);
            if ($stored === null) {
                $all = array_keys(self::CHANNELS);
                $defaults = array_fill_keys(self::EVENTS, []);
                $defaults['playback'] = $all;
                $defaults['seerr'] = $all;
                return new self(0, 300, $defaults, legacy: true);
            }
            $data = json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($data) && ($data['version'] ?? null) === 1 && is_array($data['routes'] ?? null)
                && array_diff(self::CORE_EVENTS, array_keys($data['routes'])) === []) {
                return self::fromForm(['routing_complete' => '1'] + $data);
            }
        } catch (\Throwable) {
            // An unreadable rule set must never broaden delivery.
        }

        return new self(0, 300, array_fill_keys(self::EVENTS, []), invalid: true);
    }

    /** @param array<string, mixed> $input */
    public static function fromForm(array $input): self
    {
        $playback = $input['playback_delay'] ?? null;
        $availability = $input['availability_delay'] ?? null;
        $routes = $input['routes'] ?? [];
        if (($input['routing_complete'] ?? '') !== '1' || !is_array($routes)
            || !in_array($playback, array_map('strval', self::PLAYBACK_DELAYS), true)
            || !in_array($availability, array_map('strval', self::AVAILABILITY_DELAYS), true)
            || array_diff(array_keys($routes), self::EVENTS) !== []) {
            throw new \InvalidArgumentException('Invalid notification rules.');
        }
        $normalized = [];
        foreach (self::EVENTS as $event) {
            $names = $routes[$event] ?? [];
            if (!is_array($names) || !array_is_list($names)) {
                throw new \InvalidArgumentException('Invalid notification destinations.');
            }
            foreach ($names as $name) {
                if (!is_string($name) || !isset(self::CHANNELS[$name])) {
                    throw new \InvalidArgumentException('Unknown notification destination.');
                }
            }
            $normalized[$event] = array_values(array_intersect(array_keys(self::CHANNELS), $names));
        }

        return new self((int) $playback, (int) $availability, $normalized);
    }

    public function encode(): string
    {
        return json_encode([
            'version' => 1,
            'playback_delay' => (string) $this->playbackDelay,
            'availability_delay' => (string) $this->availabilityDelay,
            'routes' => $this->routes,
        ], JSON_THROW_ON_ERROR);
    }

    public function allows(string $event, string $channel): bool
    {
        if ($this->legacy && in_array($event, ['playback', 'seerr'], true)) {
            return true;
        }

        return in_array($channel, $this->routes[$event] ?? [], true);
    }

    public function hasAnyRoute(string $event): bool
    {
        return ($this->routes[$event] ?? []) !== [];
    }

    /** @return array<string, mixed> */
    public function form(): array
    {
        return [
            'events' => self::EVENTS, 'channels' => self::CHANNELS,
            'playbackDelays' => self::PLAYBACK_DELAYS, 'availabilityDelays' => self::AVAILABILITY_DELAYS,
            'playbackDelay' => $this->playbackDelay, 'availabilityDelay' => $this->availabilityDelay,
            'routes' => $this->routes, 'invalid' => $this->invalid,
        ];
    }
}
