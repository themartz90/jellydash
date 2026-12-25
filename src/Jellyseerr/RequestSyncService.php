<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyseerr;

use Mk\Framework\Config;
use Mk\Framework\Log;
use Mk\Framework\Notifications\NotificationPreferences;
use Mk\Framework\Notifications\NotificationRouting;

/**
 * Keeps the local request mirror in step with Jellyseerr.
 *
 * The newest page refreshes current statuses. When that page contains only
 * unseen requests, older pages are fetched through a known local boundary so
 * an outage cannot hide requests beyond the first page.
 */
final class RequestSyncService
{
    // Page size and the number refreshed during an ordinary sync.
    private const FETCH_COUNT = 40;
    private const METADATA_REPAIR_LIMIT = 5;

    public function __construct(
        private ?JellyseerrClient $client = null,
        private ?SeerrRequestRepository $repository = null,
        private ?\Closure $clock = null,
    ) {
    }

    /**
     * Pull the latest requests. Returns how many brand-new ones were stored.
     * On the very first sync everything is marked as already notified, so
     * enabling the feature never fires a burst of alerts for old requests.
     */
    public function sync(): int
    {
        $client = $this->client ?? new JellyseerrClient();
        if (!$client->isConfigured()) {
            return 0;
        }

        $repo = $this->repository ?? new SeerrRequestRepository();
        $notificationsEnabled = NotificationPreferences::seerrEnabled()
            && !NotificationPreferences::suppressesSeerr()
            && NotificationRouting::current()->routes['seerr'] !== [];
        if (!$notificationsEnabled) {
            $repo->retireUnnotified();
        }
        $firstRun = $repo->isEmpty();
        $requests = $firstRun
            ? $client->requests(self::FETCH_COUNT)
            : $this->requestsThroughKnownBoundary($client, $repo);

        $ids = [];
        foreach ($requests as $request) {
            $id = (int) ($request['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $known = $repo->knownIds($ids);
        $nowEpoch = $this->clock !== null ? ($this->clock)() : time();
        $now = (new \DateTimeImmutable('@' . $nowEpoch))->setTimezone(new \DateTimeZone(Config::timezone()))->format('Y-m-d H:i:s');
        $statusUpdates = [];
        $inserts = [];

        foreach ($requests as $request) {
            $requestId = (int) ($request['id'] ?? 0);
            $media = is_array($request['media'] ?? null) ? $request['media'] : [];
            $mediaType = (string) ($media['mediaType'] ?? 'movie');
            $tmdbId = (int) ($media['tmdbId'] ?? 0);

            if ($requestId <= 0 || $tmdbId <= 0) {
                continue;
            }

            $requestStatus = (int) ($request['status'] ?? 0);
            $mediaStatus = (int) ($media['status'] ?? 0);
            $requestedAtEpoch = $this->requestedAtEpoch($request);

            if (in_array($requestId, $known, true)) {
                $statusUpdates[] = [
                    'request_id' => $requestId,
                    'request_status' => $requestStatus,
                    'media_status' => $mediaStatus,
                    'requested_at_epoch' => $requestedAtEpoch,
                ];
                continue;
            }

            $details = $this->detailsFor($client, $mediaType, $tmdbId);
            $pending = $details === null;
            $details ??= ['title' => $mediaType === 'tv' ? 'Unknown series' : 'Unknown title', 'year' => null, 'posterPath' => null];

            $inserts[] = [
                'request_id' => $requestId,
                'media_type' => $mediaType,
                'tmdb_id' => $tmdbId,
                'title' => $details['title'],
                'year' => $details['year'],
                'poster_path' => $details['posterPath'],
                'metadata_pending' => $pending ? 1 : 0,
                'metadata_attempts' => $pending ? 1 : 0,
                'metadata_retry_at_epoch' => $pending ? $nowEpoch + 60 : null,
                'requested_by' => $this->requesterName($request),
                'request_status' => $requestStatus,
                'media_status' => $mediaStatus,
                'is_4k' => ($request['is4k'] ?? false) ? 1 : 0,
                'season_count' => isset($request['seasonCount']) ? (int) $request['seasonCount'] : null,
                'requested_at' => $this->requestedAt($request, $now),
                'requested_at_epoch' => $requestedAtEpoch ?? $nowEpoch,
                'notified' => ($firstRun || !$notificationsEnabled) ? 1 : 0,
                'created_at' => $now,
            ];
        }

        $inserted = $requests === [] ? 0 : $repo->applySyncBatch($statusUpdates, $inserts);
        foreach ($repo->pendingMetadata(self::METADATA_REPAIR_LIMIT, $nowEpoch) as $pending) {
            $details = $this->detailsFor($client, (string) $pending['media_type'], (int) $pending['tmdb_id']);
            $repo->finishMetadataAttempt($pending, $details, $nowEpoch);
        }

        return $inserted;
    }

    /**
     * Fetch the complete unseen prefix before performing any writes. A failed
     * later page therefore leaves the mirror at its previous safe boundary.
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestsThroughKnownBoundary(JellyseerrClient $client, SeerrRequestRepository $repo): array
    {
        $requests = [];
        $seen = [];
        $skip = 0;

        while (true) {
            $page = $client->requestPage(self::FETCH_COUNT, $skip);
            if ($page === []) {
                break;
            }

            $pageIds = [];
            $newIds = 0;
            foreach ($page as $request) {
                $id = (int) ($request['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $pageIds[] = $id;
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $requests[] = $request;
                    ++$newIds;
                }
            }

            if ($repo->knownIds($pageIds) !== []) {
                break;
            }
            if ($newIds === 0) {
                throw new \RuntimeException('Jellyseerr repeated a request page while syncing.');
            }
            if (count($page) < self::FETCH_COUNT) {
                break;
            }

            $skip += self::FETCH_COUNT;
        }

        return $requests;
    }

    /**
     * Title/year/poster for a request. A detail-lookup failure must not abort
     * the sync: we store a placeholder so the request still shows up and still
     * triggers its notification.
     *
     * @return array{title: string, year: ?string, posterPath: ?string}|null
     */
    private function detailsFor(JellyseerrClient $client, string $mediaType, int $tmdbId): ?array
    {
        try {
            $detail = $mediaType === 'tv' ? $client->tv($tmdbId) : $client->movie($tmdbId);

            return RequestMapper::details($detail, $mediaType);
        } catch (\Throwable $e) {
            Log::logException($e);

            return null;
        }
    }

    /**
     * @param array<string, mixed> $request
     */
    private function requesterName(array $request): ?string
    {
        $by = is_array($request['requestedBy'] ?? null) ? $request['requestedBy'] : [];

        foreach (['displayName', 'jellyfinUsername', 'username', 'email'] as $key) {
            $value = trim((string) ($by[$key] ?? ''));
            if ($value !== '') {
                return mb_substr($value, 0, 128, 'UTF-8');
            }
        }

        return null;
    }

    /**
     * Jellyseerr timestamps are UTC ISO-8601; store them in the app's timezone
     * so they line up with the rest of the dashboard.
     *
     * @param array<string, mixed> $request
     */
    private function requestedAt(array $request, string $fallback): string
    {
        $epoch = $this->requestedAtEpoch($request);
        if ($epoch === null) {
            return $fallback;
        }

        // Resolve the zone directly so this stays correct even when a caller
        // did not run the normal web bootstrap first.
        return (new \DateTimeImmutable('@' . $epoch))
            ->setTimezone(new \DateTimeZone(Config::timezone()))
            ->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $request */
    private function requestedAtEpoch(array $request): ?int
    {
        $raw = trim((string) ($request['createdAt'] ?? ''));
        if ($raw === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($raw, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }
}
