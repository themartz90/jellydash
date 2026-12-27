<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

final class SessionControlService
{
    public const ALLOWED_ACTIONS = ['pause', 'unpause', 'stop', 'message'];
    public const MAX_MESSAGE_LENGTH = 300;
    public const MAX_HEADER_LENGTH = 80;
    public const DEFAULT_HEADER = 'Jellydash';
    public const DEFAULT_TIMEOUT_MS = 10000;

    public function __construct(
        private JellyfinClient $client,
        private ?MonitoringExclusions $exclusions = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array{action: string, sessionId: string, user: string, title: string}
     */
    public function execute(string $action, string $sessionId, array $options = []): array
    {
        $action = trim(strtolower($action));
        $sessionId = trim($sessionId);

        if (!in_array($action, self::ALLOWED_ACTIONS, true)) {
            throw new SessionControlException('invalid_input', 422, 'Unsupported session action.');
        }

        if (preg_match('/^[A-Za-z0-9._:@-]{1,128}$/D', $sessionId) !== 1) {
            throw new SessionControlException('invalid_input', 422, 'Invalid session identifier.');
        }

        $messagePayload = null;
        if ($action === 'message') {
            $rawText = $options['text'] ?? null;
            if (!is_string($rawText)) {
                throw new SessionControlException('invalid_input', 422, 'Message text is required.');
            }
            $text = trim($rawText);
            $textLength = mb_strlen($text, 'UTF-8');
            if ($textLength < 1 || $textLength > self::MAX_MESSAGE_LENGTH) {
                throw new SessionControlException('invalid_input', 422, 'Message text must be 1 to 300 characters.');
            }

            $rawHeader = $options['header'] ?? '';
            if (!is_string($rawHeader)) {
                throw new SessionControlException('invalid_input', 422, 'Invalid message header.');
            }
            $header = trim($rawHeader);
            if ($header === '') {
                $header = self::DEFAULT_HEADER;
            }
            if (mb_strlen($header, 'UTF-8') > self::MAX_HEADER_LENGTH) {
                throw new SessionControlException('invalid_input', 422, 'Message header must be 80 characters or fewer.');
            }

            $rawTimeout = $options['timeout_ms'] ?? self::DEFAULT_TIMEOUT_MS;
            if (is_int($rawTimeout)) {
                $timeoutMs = $rawTimeout;
            } elseif (is_string($rawTimeout) && preg_match('/^\d+$/D', $rawTimeout) === 1) {
                $timeoutMs = (int) $rawTimeout;
            } else {
                throw new SessionControlException('invalid_input', 422, 'Invalid message duration.');
            }
            if ($timeoutMs !== 0 && ($timeoutMs < 3000 || $timeoutMs > 60000)) {
                throw new SessionControlException('invalid_input', 422, 'Message duration must be 0 or between 3 and 60 seconds.');
            }

            $messagePayload = [
                'Header' => $header,
                'Text' => $text,
                'TimeoutMs' => $timeoutMs,
            ];
        }

        $this->client->verifyBoundIdentity();
        $sessions = ($this->exclusions ?? new MonitoringExclusions())->filterSessions($this->client->sessions());

        $matched = null;
        foreach ($sessions as $session) {
            if (trim((string) ($session['Id'] ?? '')) === $sessionId && is_array($session['NowPlayingItem'] ?? null)) {
                $matched = $session;
                break;
            }
        }
        if ($matched === null) {
            throw new SessionControlException('session_not_found', 404, 'Playback session is no longer active.');
        }

        $expectedItemId = isset($options['item_id']) && is_string($options['item_id']) ? trim($options['item_id']) : '';
        /** @var array<string, mixed> $item */
        $item = $matched['NowPlayingItem'];
        if ($expectedItemId !== '' && (string) ($item['Id'] ?? '') !== $expectedItemId) {
            throw new SessionControlException('session_changed', 409, 'Playback item changed before the command ran.');
        }

        $supportsRemote = filter_var($matched['SupportsRemoteControl'] ?? false, FILTER_VALIDATE_BOOL);
        $supportedCommands = [];
        if (is_array($matched['SupportedCommands'] ?? null)) {
            foreach ($matched['SupportedCommands'] as $command) {
                if (is_string($command) && trim($command) !== '') {
                    $supportedCommands[] = trim($command);
                }
            }
        }
        $supportsMessage = in_array('DisplayMessage', $supportedCommands, true)
            || ($supportsRemote && $supportedCommands === []);

        if ($action === 'message') {
            if (!$supportsMessage) {
                throw new SessionControlException('unsupported', 422, 'This client does not support on-screen messages.');
            }
        } elseif (!$supportsRemote) {
            throw new SessionControlException('unsupported', 422, 'This client does not support remote playback controls.');
        }

        $encodedId = rawurlencode($sessionId);
        match ($action) {
            'pause' => $this->client->postCommand("/Sessions/{$encodedId}/Playing/Pause"),
            'unpause' => $this->client->postCommand("/Sessions/{$encodedId}/Playing/Unpause"),
            'stop' => $this->client->postCommand("/Sessions/{$encodedId}/Playing/Stop"),
            'message' => $this->client->postCommand("/Sessions/{$encodedId}/Message", $messagePayload),
        };

        return [
            'action' => $action,
            'sessionId' => $sessionId,
            'user' => (string) ($matched['UserName'] ?? ''),
            'title' => (string) ($item['Name'] ?? ''),
        ];
    }
}
