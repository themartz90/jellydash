<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

final class SessionControlException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $statusCode,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $reason, $statusCode, $previous);
    }
}
