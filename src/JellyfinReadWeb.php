<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\I18n\Translator;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinLinks;
use Mk\Framework\Jellyfin\JellyfinReadContext;
use Mk\Framework\Jellyfin\JellyfinRuntime;

final class JellyfinReadWeb
{
    public static function activeConnection(mixed $id): ?JellyfinConnection
    {
        if (!is_string($id)) {
            return null;
        }
        $connection = JellyfinRuntime::find($id);
        return $connection !== null && $connection->enabled && $connection->configured() ? $connection : null;
    }

    /** @param list<JellyfinConnection> $connections */
    private function __construct(public readonly ?JellyfinReadContext $source, private readonly array $connections = [])
    {
    }

    /** @param array<string,mixed> $query */
    public static function resolve(array $query, ?Database $database = null, bool $enabledOnly = false): self
    {
        $explicit = array_key_exists('server', $query);
        $id = $query['server'] ?? JellyfinConnection::PRIMARY_ID;
        if ($explicit && (!is_string($query['server'])
            || ($id !== JellyfinConnection::PRIMARY_ID && preg_match('/^[a-f0-9]{32}$/D', $id) !== 1))) {
            throw new JellyfinConnectionException('unknown_server');
        }

        $database ??= Container::db();
        $connections = JellyfinRuntime::connections($database);
        $multiple = count($connections) > 1;
        if ($enabledOnly) {
            $connections = array_values(array_filter($connections, static fn (JellyfinConnection $connection): bool => $connection->enabled));
        }
        if (!$explicit && !$multiple) {
            return new self(null);
        }
        foreach ($connections as $connection) {
            if ($connection->id === $id) {
                return new self(new JellyfinReadContext($database, $connection, $multiple), $connections);
            }
        }
        throw new JellyfinConnectionException('unknown_server');
    }

    public function path(string $path): string
    {
        return $this->source?->path($path) ?? $path;
    }

    /** @return array<string,mixed> */
    public function viewData(Translator $translator, string $switchPath): array
    {
        $primaryName = $translator->text('playback.multi_primary');
        $selected = $this->source->connection->id ?? '';
        $servers = [];
        foreach ($this->connections as $connection) {
            $servers[] = [
                'id' => $connection->id,
                'name' => $connection->displayName($primaryName),
                'enabled' => $connection->enabled,
                'href' => JellyfinLinks::scopedPath($switchPath, $connection->id, includePrimary: true),
            ];
        }
        return [
            'jellyfin_server_id' => $selected,
            'server_navigation' => ['selected' => $selected, 'servers' => $servers],
            'jellyfin_page_urls' => array_map($this->path(...), [
                'history' => '/history', 'statistics' => '/statistics', 'viewer' => '/statistics/user', 'recap' => '/statistics/recap', 'year' => '/statistics/year',
                'libraries' => '/libraries', 'history_export' => '/api/history-export.php',
                'recap_day' => '/api/recap-day.php', 'libraries_api' => '/api/libraries.php',
            ]),
        ];
    }
}
