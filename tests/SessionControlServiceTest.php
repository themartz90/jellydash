<?php

declare(strict_types=1);

use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\MonitoringExclusions;
use Mk\Framework\Jellyfin\SessionControlException;
use Mk\Framework\Jellyfin\SessionControlService;
use PHPUnit\Framework\TestCase;

final class SessionControlServiceTest extends TestCase
{
    /** @return array<string, mixed> */
    private function sampleSession(array $overrides = []): array
    {
        return array_replace_recursive([
            'Id' => 'sess-123',
            'UserName' => 'Maya',
            'DeviceName' => 'Living Room TV',
            'Client' => 'Jellyfin Web',
            'ServerId' => 'server-abc',
            'SupportsRemoteControl' => true,
            'SupportedCommands' => ['DisplayMessage', 'MoveUp'],
            'NowPlayingItem' => [
                'Id' => 'movie-42',
                'Name' => 'Arrival',
                'Type' => 'Movie',
                'ServerId' => 'server-abc',
            ],
            'PlayState' => ['IsPaused' => false],
        ], $overrides);
    }

    public function testPauseUnpauseStopAndMessageDispatchExpectedJellyfinCommands(): void
    {
        $calls = [];
        $session = $this->sampleSession();
        $client = new JellyfinClient(
            baseUrl: 'https://jf.example.com',
            token: 'test-token',
            verifySsl: true,
            requester: function (string $path, string $method, ?array $payload) use (&$calls, $session): mixed {
                $calls[] = [$method, $path, $payload];
                if ($method === 'GET' && $path === '/Sessions') {
                    return [$session];
                }
                if ($method === 'GET' && $path === '/System/Info') {
                    return ['Id' => 'server-abc'];
                }
                return null; // simulates 204 No Content
            },
        );
        $service = new SessionControlService($client);

        $pause = $service->execute('pause', 'sess-123', ['item_id' => 'movie-42']);
        $this->assertSame('pause', $pause['action']);
        $this->assertSame(['POST', '/Sessions/sess-123/Playing/Pause', null], $calls[count($calls) - 1]);

        $unpause = $service->execute('unpause', 'sess-123');
        $this->assertSame('unpause', $unpause['action']);
        $this->assertSame(['POST', '/Sessions/sess-123/Playing/Unpause', null], $calls[count($calls) - 1]);

        $stop = $service->execute('stop', 'sess-123');
        $this->assertSame('stop', $stop['action']);
        $this->assertSame(['POST', '/Sessions/sess-123/Playing/Stop', null], $calls[count($calls) - 1]);

        $msg = $service->execute('message', 'sess-123', [
            'header' => '  ',
            'text' => '  Restarting in 5 min  ',
            'timeout_ms' => 15000,
        ]);
        $this->assertSame('message', $msg['action']);
        $this->assertSame([
            'POST',
            '/Sessions/sess-123/Message',
            ['Header' => 'Jellydash', 'Text' => 'Restarting in 5 min', 'TimeoutMs' => 15000],
        ], $calls[count($calls) - 1]);
    }

    public function testValidationRejectsBadActionSessionAndMessageFields(): void
    {
        $client = new JellyfinClient(
            baseUrl: 'https://jf.example.com',
            token: 'test-token',
            requester: static fn (): mixed => [],
        );
        $service = new SessionControlService($client);

        $cases = [
            ['delete', 'sess-1', [], 422],
            ['pause', '../evil', [], 422],
            ['message', 'sess-1', ['text' => '   '], 422],
            ['message', 'sess-1', ['text' => str_repeat('a', 301)], 422],
            ['message', 'sess-1', ['text' => 'Hi', 'header' => str_repeat('h', 81)], 422],
            ['message', 'sess-1', ['text' => 'Hi', 'timeout_ms' => 1000], 422],
            ['message', 'sess-1', ['text' => 'Hi', 'timeout_ms' => 90000], 422],
        ];

        foreach ($cases as [$action, $sessionId, $options, $status]) {
            try {
                $service->execute($action, $sessionId, $options);
                self::fail("Expected SessionControlException for $action / $sessionId");
            } catch (SessionControlException $error) {
                $this->assertSame('invalid_input', $error->reason);
                $this->assertSame($status, $error->statusCode);
            }
        }
    }

    public function testMissingChangedExcludedAndUnsupportedSessionsAreRejected(): void
    {
        $readOnly = $this->sampleSession([
            'Id' => 'sess-ro',
            'SupportsRemoteControl' => false,
        ]);
        $readOnly['SupportedCommands'] = [];
        $sessions = [$readOnly, $this->sampleSession([
            'Id' => 'sess-hidden',
            'UserName' => 'HiddenUser',
        ])];

        $client = new JellyfinClient(
            baseUrl: 'https://jf.example.com',
            token: 'test-token',
            requester: static fn (string $path): mixed => $path === '/Sessions' ? $sessions : ['Id' => 'server-abc'],
        );
        $service = new SessionControlService($client, new MonitoringExclusions(['HiddenUser']));

        // Excluded user session is invisible.
        try {
            $service->execute('pause', 'sess-hidden');
            self::fail('Excluded user session should not be controllable.');
        } catch (SessionControlException $error) {
            $this->assertSame('session_not_found', $error->reason);
            $this->assertSame(404, $error->statusCode);
        }

        // Changed item returns 409 conflict.
        try {
            $service->execute('pause', 'sess-ro', ['item_id' => 'different-item']);
            self::fail('Mismatched item should fail.');
        } catch (SessionControlException $error) {
            $this->assertSame('session_changed', $error->reason);
            $this->assertSame(409, $error->statusCode);
        }

        // Non-controllable client returns 422 unsupported for both pause and message.
        foreach (['pause', 'message'] as $action) {
            try {
                $service->execute($action, 'sess-ro', $action === 'message' ? ['text' => 'Hi'] : []);
                self::fail("Unsupported action $action should fail.");
            } catch (SessionControlException $error) {
                $this->assertSame('unsupported', $error->reason);
                $this->assertSame(422, $error->statusCode);
            }
        }
    }

    public function testBoundServerMismatchStopsCommandBeforePosting(): void
    {
        $posted = false;
        $connection = new JellyfinConnection(
            source: 'database',
            endpoint: 'https://jf.example.com',
            key: 'test-token',
            verifyTls: true,
            revision: 1,
            storageScope: 'scope-1',
            boundServerId: 'expected-server',
        );
        $client = new JellyfinClient(
            requester: function (string $path, string $method) use (&$posted): mixed {
                if ($method === 'POST') {
                    $posted = true;
                }
                return $path === '/System/Info' ? ['Id' => 'wrong-server'] : [];
            },
            connection: $connection,
        );

        $this->expectException(\Mk\Framework\Jellyfin\JellyfinConnectionException::class);
        try {
            (new SessionControlService($client))->execute('pause', 'sess-1');
        } finally {
            $this->assertFalse($posted);
        }
    }

    public function testMessageFallbackAllowsRemoteControlSessionWithEmptyCommandsList(): void
    {
        $posted = [];
        $session = $this->sampleSession([
            'Id' => 'sess-fallback',
            'SupportsRemoteControl' => true,
        ]);
        $session['SupportedCommands'] = [];
        $client = new JellyfinClient(
            baseUrl: 'https://jf.example.com',
            token: 'test-token',
            requester: function (string $path, string $method, ?array $payload) use (&$posted, $session): mixed {
                if ($method === 'POST') {
                    $posted[] = [$path, $payload];
                    return null;
                }
                return [$session];
            },
        );

        (new SessionControlService($client))->execute('message', 'sess-fallback', ['text' => 'Hello']);
        $this->assertCount(1, $posted);
        $this->assertSame('/Sessions/sess-fallback/Message', $posted[0][0]);
    }
}
