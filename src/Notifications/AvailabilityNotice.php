<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

/** A single short-lived notification per server. A newer transition replaces it. */
final readonly class AvailabilityNotice
{
    private function __construct(
        public string $event,
        public int $created,
        public int $attempts,
        public int $due,
    ) {
    }

    public static function create(string $event, int $now): self
    {
        return new self($event, $now, 0, $now);
    }

    public static function read(?string $value): ?self
    {
        $data = $value === null ? null : json_decode($value, true, 3);
        if (!is_array($data) || !in_array($data['event'] ?? null, ['unavailable', 'recovered'], true)
            || !is_int($data['created'] ?? null) || !is_int($data['due'] ?? null)
            || !is_int($data['attempts'] ?? null) || $data['attempts'] < 0 || $data['attempts'] > 3) {
            return null;
        }
        return new self($data['event'], $data['created'], $data['attempts'], $data['due']);
    }

    public function expired(int $now): bool
    {
        return $this->created > $now || $now - $this->created > 600 || $this->attempts >= 3;
    }

    public function claim(int $now): self
    {
        return new self($this->event, $this->created, $this->attempts + 1, $now + 180);
    }

    public function retry(int $now): ?self
    {
        return $this->attempts < 3
            ? new self($this->event, $this->created, $this->attempts, $now + ($this->attempts === 1 ? 60 : 300))
            : null;
    }

    public function encode(): string
    {
        // The nonce distinguishes two transitions or leases in the same second.
        return json_encode(['event' => $this->event, 'created' => $this->created, 'attempts' => $this->attempts,
            'due' => $this->due, 'id' => bin2hex(random_bytes(16))], JSON_THROW_ON_ERROR);
    }
}
