<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final readonly class ArrHttpRequest
{
    /** @param list<string> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
        public bool $verifyTls = true,
        public int $timeoutMs = 8000,
        public int $maxResponseBytes = 2097152,
    ) {
    }
}
