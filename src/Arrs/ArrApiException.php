<?php

declare(strict_types=1);

namespace Mk\Framework\Arrs;

final class ArrApiException extends \RuntimeException
{
    public const REASON_INVALID_URL = 'invalid_url';
    public const REASON_INVALID_EXTERNAL_URL = 'invalid_external_url';
    public const REASON_INVALID_SERVICE = 'invalid_service';
    public const REASON_INVALID_NAME = 'invalid_name';
    public const REASON_SECRET_REQUIRED = 'secret_required';
    public const REASON_DUPLICATE = 'duplicate';
    public const REASON_LIMIT_REACHED = 'limit_reached';
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_CONFLICT = 'conflict';
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_UNREACHABLE = 'unreachable';
    public const REASON_TIMEOUT = 'timeout';
    public const REASON_RESPONSE_TOO_LARGE = 'response_too_large';
    public const REASON_SERVICE_MISMATCH = 'service_mismatch';
    public const REASON_API_ERROR = 'api_error';
    public const REASON_PERMISSION = 'permission';

    public function __construct(
        public readonly string $reason = self::REASON_API_ERROR,
        public readonly int $statusCode = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('Arr API request failed: ' . $reason, $statusCode, $previous);
    }

    public function isTemporary(): bool
    {
        return in_array($this->reason, [self::REASON_UNREACHABLE, self::REASON_TIMEOUT], true)
            || $this->statusCode === 429
            || $this->statusCode >= 500;
    }
}
