<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

/** An import error whose message is written for the person doing the import. */
final class ImportValidationException extends \InvalidArgumentException
{
    /** @param array<string, int|string> $messageParams */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $messageKey = null,
        public readonly array $messageParams = [],
    ) {
        parent::__construct($message, $code, $previous);
    }
}
