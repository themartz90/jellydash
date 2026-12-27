<?php

declare(strict_types=1);

namespace Mk\Framework\Notifications;

use Mk\Framework\AppSettings;
use Mk\Framework\I18n\LocalePreference;
use Mk\Framework\Jellyfin\JellyfinClient;
use Mk\Framework\Jellyfin\JellyfinConnection;
use Mk\Framework\Jellyfin\JellyfinLinks;
use Mk\Framework\Jellyfin\RecentlyAddedService;
use Mk\Framework\Push\NotificationLibraryExclusions;

final class RecentlyAddedNotifier
{
    private const MAX_SEEN = 200;

    /** @var (\Closure(): list<array<string, mixed>>)|null */
    private readonly ?\Closure $itemLoader;

    /** @param (callable(): list<array<string, mixed>>)|null $itemLoader */
    public function __construct(
        private readonly JellyfinConnection $server,
        private readonly ?NotificationDispatcher $dispatcher = null,
        private readonly ?JellyfinClient $client = null,
        ?callable $itemLoader = null,
    ) {
        $this->itemLoader = $itemLoader !== null ? $itemLoader(...) : null;
    }

    public function dispatch(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now');
        if (!NotificationPreferences::envMasterEnabled()) {
            return 0;
        }
        $rules = NotificationRouting::current();
        $dispatcher = ($this->dispatcher ?? new NotificationDispatcher())->forEvent('recently_added', $rules);
        if (!$dispatcher->hasAnyChannel()) {
            return 0;
        }

        $items = $this->loadItems();
        if ($items === []) {
            return 0;
        }

        $ignoredLibraries = array_map(
            static fn (string $name): string => mb_strtolower($name, 'UTF-8'),
            NotificationLibraryExclusions::names(),
        );

        $current = [];
        foreach ($items as $item) {
            $library = trim((string) ($item['library'] ?? ''));
            if ($library !== '' && in_array(mb_strtolower($library, 'UTF-8'), $ignoredLibraries, true)) {
                continue;
            }
            $key = $this->itemKey($item);
            if ($key === '') {
                continue;
            }
            $current[$key] = $item;
        }
        if ($current === []) {
            return 0;
        }

        $stateKey = self::stateKey($this->server->id);
        $state = $this->readState($stateKey);
        $currentKeys = array_keys($current);

        // Baseline-safe: never alert on items that already existed when enabled.
        if (!$state['seeded']) {
            $this->writeState($stateKey, $currentKeys, $now->getTimestamp());
            return 0;
        }

        $seenMap = array_fill_keys($state['seen'], true);
        $newItems = [];
        foreach ($current as $key => $item) {
            if (!isset($seenMap[$key])) {
                $newItems[$key] = $item;
            }
        }
        if ($newItems === []) {
            return 0;
        }

        $mergedSeen = array_values(array_unique(array_merge(array_keys($newItems), $state['seen'])));
        $this->writeState($stateKey, array_slice($mergedSeen, 0, self::MAX_SEEN), $now->getTimestamp());

        if (NotificationPreferences::isQuietNow($now)) {
            return 0;
        }

        $translator = LocalePreference::translator();
        $serverName = $this->server->displayName($translator->text('playback.multi_primary'));
        $count = count($newItems);
        $values = array_values($newItems);

        if ($count === 1) {
            $first = $values[0];
            $title = trim((string) ($first['title'] ?? ''));
            $meta = trim((string) ($first['meta'] ?? ''));
            $library = trim((string) ($first['library'] ?? ''));
            $bodyParts = array_values(array_filter([$meta, $library], static fn (string $s): bool => $s !== ''));
            $heading = $translator->text('settings.notify_recently_added_single', ['server' => $serverName, 'title' => $title]);
            $body = $bodyParts !== [] ? implode(' · ', $bodyParts) : $title;
        } else {
            $names = [];
            foreach (array_slice($values, 0, 3) as $item) {
                $title = trim((string) ($item['title'] ?? ''));
                if ($title !== '') {
                    $names[] = $title;
                }
            }
            $extra = max(0, $count - count($names));
            $summary = implode(', ', $names);
            $heading = $translator->text('settings.notify_recently_added_batch', ['server' => $serverName, 'count' => $count]);
            $body = $extra > 0
                ? $translator->text('settings.notify_recently_added_more', ['titles' => $summary, 'extra' => $extra])
                : $summary;
        }

        return $dispatcher->send([
            'title' => $heading,
            'body' => $body,
            'tag' => 'jellydash-recently-added-' . $this->server->id,
            'url' => JellyfinLinks::scopedPath('/now-playing', $this->server->id, includePrimary: true) . '#recently-added',
        ]) > 0 ? 1 : 0;
    }

    public static function stateKey(string $serverId): string
    {
        return 'notify_ra_' . substr(hash('sha256', $serverId), 0, 16);
    }

    /** @return list<array<string, mixed>> */
    private function loadItems(): array
    {
        if ($this->itemLoader !== null) {
            return ($this->itemLoader)();
        }
        $service = new RecentlyAddedService(client: $this->client, connection: $this->server);
        $payload = $service->cachedPayload();

        return array_values($payload['items']);
    }

    /** @param array<string, mixed> $item */
    private function itemKey(array $item): string
    {
        $detailsId = trim((string) ($item['detailsId'] ?? $item['id'] ?? ''));
        $addedAt = trim((string) ($item['addedAt'] ?? ''));
        if ($detailsId === '') {
            return '';
        }

        return $detailsId . ($addedAt !== '' ? ':' . $addedAt : '');
    }

    /** @return array{seeded: bool, seen: list<string>} */
    private function readState(string $key): array
    {
        $raw = AppSettings::get($key);
        if ($raw === null || $raw === '') {
            return ['seeded' => false, 'seen' => []];
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && !empty($decoded['seeded']) && is_array($decoded['seen'] ?? null)) {
                $seen = [];
                foreach ($decoded['seen'] as $entry) {
                    if (is_string($entry) && $entry !== '') {
                        $seen[] = $entry;
                    }
                }
                return ['seeded' => true, 'seen' => $seen];
            }
        } catch (\Throwable) {
        }

        return ['seeded' => false, 'seen' => []];
    }

    /** @param list<string> $seen */
    private function writeState(string $key, array $seen, int $timestamp): void
    {
        AppSettings::set($key, json_encode([
            'seeded' => true,
            'seen' => array_slice($seen, 0, self::MAX_SEEN),
            'updated_at' => $timestamp,
        ], JSON_THROW_ON_ERROR));
    }
}
