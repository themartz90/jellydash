<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\I18n\Translator;

final class DeviceActivityService
{
    private const VALID_RANGES = ['week', 'month', 'year', 'all'];

    public function __construct(
        private ?JellyfinClient $client = null,
        private ?PlayHistoryRepository $history = null,
        private ?JellyfinReadContext $source = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(string $range, ?Translator $translator = null): array
    {
        $client = $this->client ?? new JellyfinClient();
        $now = new \DateTimeImmutable('now');
        $normalizedRange = in_array($range, self::VALID_RANGES, true) ? $range : 'week';
        $periodStart = StatisticsPeriod::currentStart($normalizedRange, $now);
        $periodEnd = $periodStart === null ? null : $now->setTime(0, 0)->modify('+1 day');

        $recordedPairs = [];
        try {
            $recordedPairs = ($this->history ?? new PlayHistoryRepository())
                ->recordedDeviceClientPairs($periodStart, $periodEnd);
        } catch (\Throwable) {
            // Leave device cards unlinked when history metadata cannot be read.
            $recordedPairs = [];
        }

        $payload = $this->fromApiPayloads(
            $client->getJson('/Devices', 5),
            $client->sessions(),
            $normalizedRange,
            now: $now,
            translator: $translator,
            recordedPairs: $recordedPairs,
        );
        $linkUrl = $client->linkUrl();
        $payload['manageUrl'] = $linkUrl !== null ? $linkUrl . '/web/#/dashboard/devices' : null;

        return $payload;
    }

    public function devicesDashboardUrl(string $baseUrl): ?string
    {
        $baseUrl = JellyfinLinks::baseUrl($baseUrl);
        if ($baseUrl === null) {
            return null;
        }

        return $baseUrl . '/web/#/dashboard/devices';
    }

    /**
     * Turn Jellyfin's device and session responses into the small, safe shape
     * used by Statistics. DeviceInfoDto can contain an access token and other
     * internal fields, so only this explicit allowlist may leave the backend.
     *
     * @param array<string, true> $recordedPairs
     * @return array<string, mixed>
     */
    public function fromApiPayloads(
        mixed $devicePayload,
        mixed $sessionPayload,
        string $range,
        ?\DateTimeImmutable $now = null,
        ?Translator $translator = null,
        array $recordedPairs = [],
    ): array {
        $range = in_array($range, self::VALID_RANGES, true) ? $range : 'week';
        $now ??= new \DateTimeImmutable('now');
        $devices = $this->safeDevices($devicePayload);
        $identityCounts = $this->deviceIdentityCounts($devices);
        $periodStart = StatisticsPeriod::currentStart($range, $now);
        $periodEnd = $periodStart === null ? null : $now->setTime(0, 0)->modify('+1 day');
        $activeIds = $this->activeDeviceIds($sessionPayload);
        $knownIds = array_fill_keys(array_column($devices, 'id'), true);
        $activeIds = array_intersect_key($activeIds, $knownIds);
        $cutoff = $this->cutoff($range, $now);

        $seen = array_values(array_filter(
            $devices,
            static fn (array $device): bool => $cutoff === null
                || ($device['lastActivity'] instanceof \DateTimeImmutable && $device['lastActivity'] >= $cutoff),
        ));

        usort($seen, static function (array $a, array $b): int {
            $aTime = $a['lastActivity'] instanceof \DateTimeImmutable ? $a['lastActivity']->getTimestamp() : 0;
            $bTime = $b['lastActivity'] instanceof \DateTimeImmutable ? $b['lastActivity']->getTimestamp() : 0;

            return $bTime <=> $aTime;
        });

        $items = [];
        foreach (array_slice($seen, 0, 6) as $device) {
            $active = isset($activeIds[$device['id']]);
            $lastActivity = $device['lastActivity'] instanceof \DateTimeImmutable ? $device['lastActivity'] : null;
            $name = $device['customName'] !== '' ? $device['customName'] : $device['name'];
            $displayName = $name !== '' ? $name : ($translator?->text('statistics.unknown_device') ?? 'Unknown device');
            $appDisplay = $device['appName'] !== '' ? $device['appName'] : ($translator?->text('statistics.unknown_client') ?? 'Unknown client');
            $lastSeen = $active
                ? ($translator?->text('statistics.active_now') ?? 'Active now')
                : $this->relativeTime($lastActivity, $now, $translator);
            $lastSeenExact = $lastActivity === null
                ? ($translator?->text('statistics.last_activity_unavailable') ?? 'Last activity unavailable')
                : ($translator === null
                    ? $lastActivity->format('M j, Y, H:i')
                    : $translator->date($lastActivity->getTimestamp()) . ', ' . $translator->time($lastActivity->getTimestamp()));
            $item = [
                'name' => $displayName,
                'app' => $appDisplay,
                'version' => $device['appVersion'],
                'icon' => $this->iconKind($device['appName'], $device['name']),
                'user' => $device['lastUserName'] !== '' ? $device['lastUserName'] : ($translator?->text('statistics.unknown_user') ?? 'Unknown user'),
                'lastSeen' => $lastSeen,
                'lastSeenExact' => $lastSeenExact,
                'status' => $active ? 'active' : $this->status($lastActivity, $now),
            ];
            $href = $this->unambiguousHistoryHref($device, $identityCounts, $recordedPairs, $range, $periodStart, $periodEnd);
            if ($href !== null) {
                $item['href'] = $href;
                $item['hrefLabel'] = $translator?->text('statistics.device_history_link', [
                    'device' => $displayName,
                    'client' => $appDisplay,
                ]) ?? "Open {$displayName} ({$appDisplay}) plays in History";
            }
            $items[] = $item;
        }

        return [
            'range' => $range,
            'rangeLabel' => $translator?->text('statistics.range_' . $range . ($range === 'all' ? '' : '_sub')) ?? $this->rangeLabel($range),
            'known' => count($devices),
            'seen' => count($seen),
            'active' => count($activeIds),
            'items' => $items,
            'hasMore' => count($seen) > count($items),
            'emptyLabel' => $translator?->text($devices === [] ? 'statistics.no_devices_registered' : 'statistics.no_devices_period'),
        ];
    }

    /**
     * Count how many registered devices could claim each (app, deviceName) pair.
     * Collisions across devices leave links absent rather than risking false history.
     *
     * @param array<int, array<string, mixed>> $devices
     * @return array<string, int>
     */
    private function deviceIdentityCounts(array $devices): array
    {
        $counts = [];
        foreach ($devices as $device) {
            $appName = (string) $device['appName'];
            if ($appName === '') {
                continue;
            }
            $appKey = mb_strtolower($appName);
            $seenNames = [];
            foreach ([(string) $device['customName'], (string) $device['name']] as $candidate) {
                if ($candidate === '') {
                    continue;
                }
                $nameKey = mb_strtolower($candidate);
                if (isset($seenNames[$nameKey])) {
                    continue;
                }
                $seenNames[$nameKey] = true;
                $key = $appKey . "\0" . $nameKey;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $device
     * @param array<string, int> $identityCounts
     * @param array<string, true> $recordedPairs
     */
    private function unambiguousHistoryHref(
        array $device,
        array $identityCounts,
        array $recordedPairs,
        string $range,
        ?\DateTimeImmutable $periodStart,
        ?\DateTimeImmutable $periodEnd,
    ): ?string {
        $appName = (string) $device['appName'];
        if ($appName === '' || $recordedPairs === []) {
            return null;
        }

        $candidates = [];
        foreach ([(string) $device['customName'], (string) $device['name']] as $candidate) {
            if ($candidate !== '' && !in_array($candidate, $candidates, true)) {
                $candidates[] = $candidate;
            }
        }

        $matched = [];
        foreach ($candidates as $candidate) {
            if (isset($recordedPairs[$appName . "\0" . $candidate])) {
                $matched[] = $candidate;
            }
        }
        if (count($matched) !== 1) {
            return null;
        }

        $matchedName = $matched[0];
        $identityKey = mb_strtolower($appName) . "\0" . mb_strtolower($matchedName);
        if (($identityCounts[$identityKey] ?? 0) !== 1) {
            return null;
        }

        $query = [
            'client' => $appName,
            'device' => $matchedName,
        ];
        if ($range === 'all' || $periodStart === null || $periodEnd === null) {
            $query['range'] = 'all';
        } else {
            $query['range'] = 'custom';
            $query['start'] = $periodStart->format('Y-m-d');
            $query['end'] = $periodEnd->format('Y-m-d');
        }

        $path = '/history?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $this->source?->path($path) ?? $path;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function safeDevices(mixed $payload): array
    {
        $rawItems = is_array($payload) && is_array($payload['Items'] ?? null) ? $payload['Items'] : [];
        $devices = [];

        foreach ($rawItems as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $id = trim((string) ($raw['Id'] ?? ''));
            if ($id === '' || isset($devices[$id])) {
                continue;
            }

            $devices[$id] = [
                'id' => $id,
                'name' => $this->label($raw['Name'] ?? null),
                'customName' => $this->label($raw['CustomName'] ?? null),
                'appName' => $this->label($raw['AppName'] ?? null),
                'appVersion' => $this->label($raw['AppVersion'] ?? null),
                'lastUserName' => $this->label($raw['LastUserName'] ?? null),
                'lastActivity' => $this->date($raw['DateLastActivity'] ?? null),
            ];
        }

        return array_values($devices);
    }

    /**
     * @return array<string, true>
     */
    private function activeDeviceIds(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }

        $ids = [];
        foreach ($payload as $session) {
            if (!is_array($session) || !is_array($session['NowPlayingItem'] ?? null)) {
                continue;
            }

            $id = trim((string) ($session['DeviceId'] ?? ''));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    private function cutoff(string $range, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $today = $now->setTime(0, 0);

        return match ($range) {
            'week' => $today->modify('-6 days'),
            'month' => $today->modify('-29 days'),
            'year' => $today->modify('first day of this month')->modify('-11 months'),
            default => null,
        };
    }

    private function rangeLabel(string $range): string
    {
        return match ($range) {
            'week' => 'Last 7 days',
            'month' => 'Last 30 days',
            'year' => 'Last 12 months',
            default => 'All time',
        };
    }

    private function relativeTime(?\DateTimeImmutable $date, \DateTimeImmutable $now, ?Translator $translator): string
    {
        if ($date === null) {
            return $translator?->text('statistics.last_seen_unknown') ?? 'Last seen unknown';
        }

        $localDate = $date->setTimezone($now->getTimezone());
        $localDay = $localDate->setTime(0, 0);
        $today = $now->setTime(0, 0);
        $days = max(0, (int) $localDay->diff($today)->format('%r%a'));
        if ($days === 1) {
            return $translator?->text('statistics.device_yesterday') ?? 'Yesterday';
        }
        if ($days >= 2 && $days < 30) {
            return $translator?->text('statistics.relative_days', ['count' => $days]) ?? $days . 'd ago';
        }
        if ($days >= 30) {
            return $translator?->calendarDate($localDate->format('Y-m-d'), 'chart_day') ?? $localDate->format('M j');
        }

        $seconds = max(0, $now->getTimestamp() - $date->getTimestamp());
        if ($seconds < 60) {
            return $translator?->text('statistics.device_just_now') ?? 'Just now';
        }
        if ($seconds < 3600) {
            $minutes = intdiv($seconds, 60);
            return $translator?->text('statistics.relative_minutes', ['count' => $minutes]) ?? $minutes . 'm ago';
        }
        $hours = intdiv($seconds, 3600);
        return $translator?->text('statistics.relative_hours', ['count' => $hours]) ?? $hours . 'h ago';
    }

    private function status(?\DateTimeImmutable $date, \DateTimeImmutable $now): string
    {
        if ($date !== null && $date >= $now->modify('-7 days')) {
            return 'recent';
        }

        return 'older';
    }

    private function iconKind(string $appName, string $deviceName): string
    {
        $app = strtolower($appName);
        $device = strtolower($deviceName);
        $identity = $app . ' ' . $device;

        if (
            str_contains($app, 'jellyseerr')
            || str_contains($app, 'seerr')
            || str_contains($app, 'jellywatch')
        ) {
            return 'integration';
        }
        if (str_contains($identity, 'home assistant')) {
            return 'home';
        }
        if (str_contains($identity, 'finamp') || str_contains($identity, 'mopidy')) {
            return 'audio';
        }
        if (
            str_contains($identity, 'infuse')
            || str_contains($identity, 'swiftfin')
            || str_contains($identity, 'apple tv')
            || str_contains($identity, 'iphone')
            || str_contains($identity, 'ipad')
            || str_contains($identity, 'ipados')
            || str_contains($identity, 'tvos')
            || str_contains($identity, 'ios')
            || str_contains($identity, 'macos')
            || str_contains($identity, 'macintosh')
        ) {
            return 'apple';
        }
        if (str_contains($identity, 'android') || str_contains($identity, 'findroid')) {
            return 'android';
        }
        if (
            str_contains($identity, 'webos')
            || str_contains($identity, 'lg tv')
            || str_contains($identity, 'smart tv')
            || str_contains($identity, 'tizen')
            || str_contains($identity, 'roku')
            || str_contains($identity, 'fire tv')
            || str_contains($identity, 'kodi')
            || str_contains($identity, 'jellycon')
        ) {
            return 'tv';
        }
        if (str_contains($identity, 'xbox')) {
            return 'xbox';
        }
        if (
            str_contains($identity, 'playstation')
            || str_contains($identity, 'ps4')
            || str_contains($identity, 'ps5')
        ) {
            return 'console';
        }
        if (
            str_contains($app, 'jellyfin media player')
            || str_contains($app, 'jellyfin desktop')
            || str_contains($app, 'mpv shim')
        ) {
            return 'desktop';
        }
        if (str_contains($identity, 'windows')) {
            return 'windows';
        }
        if (str_contains($identity, 'firefox')) {
            return 'firefox';
        }
        if (str_contains($identity, 'chrome') || str_contains($identity, 'chromium')) {
            return 'chrome';
        }
        if (str_contains($identity, 'safari')) {
            return 'safari';
        }
        if (str_contains($identity, 'edge')) {
            return 'edge';
        }
        if (str_contains($identity, 'opera')) {
            return 'opera';
        }
        if (str_contains($app, 'web') || str_contains($app, 'browser')) {
            return 'browser';
        }

        return 'device';
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function label(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
