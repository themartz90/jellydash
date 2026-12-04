<?php

declare(strict_types=1);

namespace Mk\Framework\Downloads;

use Mk\Framework\I18n\Translator;

final class ProviderException extends \RuntimeException
{
    private const MESSAGES = [
        'authentication_failed' => 'The client rejected the credentials.',
        'session_unavailable' => 'The client accepted the login but did not return a usable session cookie.',
        'timeout' => 'The client did not respond in time.',
        'invalid_response' => 'The client returned an unreadable response.',
        'response_too_large' => 'The client response exceeded the size limit.',
        'unsupported_version' => 'This client API version is not supported.',
        'ambiguous_host' => 'Deluge Web has multiple saved daemons. Use a Web instance with one saved daemon.',
        'labels_unavailable' => 'Enable the Label plugin in Deluge to use the selected labels.',
        'request_failed' => 'Could not connect to the download client.',
    ];

    public function __construct(public readonly string $reason = 'request_failed')
    {
        parent::__construct(self::MESSAGES[$reason] ?? self::MESSAGES['request_failed']);
    }

    public function messageFor(?Translator $translator): string
    {
        $reason = array_key_exists($this->reason, self::MESSAGES) ? $this->reason : 'request_failed';
        return $translator?->textOr('downloads.provider_' . $reason, $this->getMessage()) ?? $this->getMessage();
    }
}
