<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final readonly class ArrHttpResponse
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        public int $statusCode,
        public string $body,
        public array $headers = [],
    ) {
    }

    public function header(string $name): ?string
    {
        $key = strtolower($name);
        $values = $this->headers[$key] ?? null;

        return is_array($values) && isset($values[0]) ? $values[0] : null;
    }
}
