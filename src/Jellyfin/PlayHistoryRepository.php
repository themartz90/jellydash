<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Config;
use Mk\Framework\Container;
use Mk\Framework\Database;
use Mk\Framework\DatabasePlatform;
use Mk\Framework\Log;
use Mk\Framework\SchemaReadyCache;

final class PlayHistoryRepository implements LibraryHistorySource
{
    /**
     * Fields consumed by PlaybackStatisticsService. Keeping this projection
     * explicit avoids hydrating the larger History rows for every Statistics
     * range while retaining the confirmed library metadata used by its strips.
     *
     * @var array<int, string>
     */
    private const STATISTICS_COLUMNS = [
        'item_id',
        'item_type',
        'item_name',
        'series_name',
        'season_ep',
        'library',
        'library_resolved_at',
        'user_id',
        'user_name',
        'client',
        'play_method',
        'watched_sec',
        'watch_duration_sec',
        'source_video_codec',
        'transcode_reasons',
        'started_at',
        'ended_at',
    ];

    private \Dibi\Connection $db;
    private Database $database;
    private DatabasePlatform $platform;
    private ?MonitoringExclusions $monitoringExclusions;
    private ThemePlaybackExclusions $themePlaybackExclusions;
    private MovieReplacements $movieReplacements;
    private PlaybackSessionState $playbackState;
    private ?string $captureSourceKey = null;
    private readonly string $serverId;
    /** @var \WeakMap<\Dibi\Connection, true>|null */
    private static ?\WeakMap $schemaConnections = null;

    // The freshness window for active history. Long gaps do not prove a restart;
    // observed samples alone determine measured watch time.
    private const PLAY_GAP_SECONDS = 1800;

    // Imported Playback Reporting rows that start within this window of a live
    // poller row (same user + item) are treated as the same play.
    private const LIVE_OVERLAP_SECONDS = 300;
    private const MAX_SAMPLE_GAP_SECONDS = 120;

    /** @var array<string, int> */
    private const LIVE_TEXT_LIMITS = [
        'item_type' => 16, 'season_ep' => 32, 'play_method' => 32, 'play_method_detail' => 64,
        'source_video_codec' => 64, 'source_audio_codec' => 64,
        'source_container' => 64, 'target_video_codec' => 64, 'target_audio_codec' => 64, 'target_container' => 64,
    ];

    private const LONG_TEXT_COLUMNS = PlayHistorySchema::LONG_TEXT_COLUMNS;
    public const MAX_METADATA_CHARACTERS = 16_383;

    /** @param (\Closure(array<string, mixed>): void)|null $beforeImportWrite */
    public function __construct(
        ?Database $database = null,
        ?MonitoringExclusions $monitoringExclusions = null,
        private ?\Closure $beforeImportWrite = null,
        ?ThemePlaybackExclusions $themePlaybackExclusions = null,
        ?MovieReplacements $movieReplacements = null,
        private ?HistorySampleQueue $sampleQueue = null,
        private readonly ?JellyfinConnection $connection = null,
    ) {
        $database ??= Container::db();
        $this->database = $database;
        $this->db = $database->getDibi();
        $this->platform = $database->getPlatform();
        $this->monitoringExclusions = $monitoringExclusions;
        $this->serverId = $this->connection->id ?? JellyfinConnection::PRIMARY_ID;
        $this->ensureSchema();
        $this->playbackState = new PlaybackSessionState($database);
        $this->movieReplacements = $movieReplacements ?? new MovieReplacements($database, $this->connection?->storageScope);
        $this->themePlaybackExclusions = $themePlaybackExclusions ?? new ThemePlaybackExclusions(
            $database,
            $this->storageScope(),
            serverId: $this->serverId,
            beforePlaybackWrite: $this->serverId === JellyfinConnection::PRIMARY_ID ? null : $this->withCurrentPlayback(...),
        );
    }

    public function assertPlaybackCurrent(): void
    {
        if ($this->connection !== null && $this->serverId !== JellyfinConnection::PRIMARY_ID) {
            (new JellyfinSecondaryActivity($this->database, $this->serverId))->assertCurrent($this->connection);
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function withCurrentPlayback(callable $operation): mixed
    {
        if ($this->serverId === JellyfinConnection::PRIMARY_ID) {
            return $operation();
        }
        return (new JellyfinSecondaryActivity($this->database, $this->serverId))->run(function () use ($operation): mixed {
            $this->assertPlaybackCurrent();
            return $operation();
        });
    }

    private function storageScope(): string
    {
        return $this->connection->storageScope ?? JellyfinRuntime::connection($this->database)->storageScope;
    }

    public function themePlaybackExclusions(): ThemePlaybackExclusions
    {
        return $this->themePlaybackExclusions;
    }

    public function movieReplacements(): MovieReplacements
    {
        return $this->movieReplacements;
    }

    /**
     * Resolve settings-backed exclusions before an import transaction starts.
     * Their first read can create app_settings, and MariaDB DDL commits transactions.
     */
    public function prepareHistoryImport(): void
    {
        $this->exclusions();
    }

    public function hasIgnoredUsers(): bool
    {
        return $this->exclusions()->names() !== [];
    }

    public function visibleHistorySql(string $historyAlias = 'play_history', bool $alsoPending = false): string
    {
        return '(' . $this->db->translate('%n.%n = %s', $historyAlias, 'server_id', $this->serverId)
            . ' AND ' . $this->themePlaybackExclusions->visibilitySql($historyAlias, $alsoPending) . ')';
    }

    /**
     * @param array<int, array<string, mixed>> $streams
     */
    public function logActiveStreams(array $streams, ?\DateTimeImmutable $now = null, int $casAttempt = 0): void
    {
        $now ??= new \DateTimeImmutable('now');
        $guard = new HistoryWriteGuard($this->database);
        if ($guard->isOwned()) {
            $this->logActiveStreamsGuarded($streams, $now, $casAttempt);
            return;
        }
        $valid = [];
        foreach ($streams as $stream) {
            try {
                $this->validateStreamIdentity($stream);
                $valid[] = $stream;
            } catch (\InvalidArgumentException $e) {
                Log::logException($e);
            }
        }
        $queue = $this->sampleQueue ??= HistorySampleQueue::forDatabase($this->database, $this->storageScope());
        $this->withCurrentPlayback(fn () => $queue->record(
            $valid,
            $now,
            function (array $pending, \DateTimeImmutable $observedAt, ?array $capture = null) use ($guard): void {
                $this->prepareHistoryImport();
                $guard->runSample(fn () => $capture === null ? $this->applyLegacySnapshot($pending, $observedAt) : $this->applyCapturedSnapshot($pending, $observedAt, $capture));
            }
        ));
    }

    /** @param \Closure(): array<string, mixed> $prepare @return array<string, mixed> */
    public function captureSnapshot(string $source, \Closure $prepare): array
    {
        if ($this->connection !== null && $source !== $this->connection->storageScope) {
            throw new \InvalidArgumentException('Playback capture does not belong to this Jellyfin server.');
        }
        $this->captureSourceKey = $source;
        return ($this->sampleQueue ??= HistorySampleQueue::forDatabase($this->database, $this->storageScope()))->capture(
            $source,
            $prepare,
            fn (string $journal): int => $this->playbackState->captureOrder($source, $journal),
            $this->serverId === JellyfinConnection::PRIMARY_ID ? null : $this->withCurrentPlayback(...),
        );
    }

    /** @param \Closure(array<int, array<string, mixed>>): array<int, array<string, mixed>> $enrich */
    public function drainSnapshots(\Closure $enrich): void
    {
        $guard = new HistoryWriteGuard($this->database);
        ($this->sampleQueue ??= HistorySampleQueue::forDatabase($this->database, $this->storageScope()))->drain(function (array $pending, \DateTimeImmutable $at, ?array $capture = null) use ($guard, $enrich): void {
            $this->prepareHistoryImport();
            if ($capture === null || $capture['source'] === $this->captureSourceKey) {
                $pending = $enrich($pending);
            }
            $this->withCurrentPlayback(fn () => $guard->runSample(
                fn () => $capture === null ? $this->applyLegacySnapshot($pending, $at) : $this->applyCapturedSnapshot($pending, $at, $capture),
            ));
        });
    }

    /** @param list<array<string, mixed>> $streams */
    private function applyLegacySnapshot(array $streams, \DateTimeImmutable $at): void
    {
        $source = $this->captureSourceKey ?? $this->storageScope();
        foreach ($streams as $stream) {
            $state = $this->playbackState->connection($source, (string) $stream['id']);
            if ($state !== null) {
                if ((int) $at->format('Uu') <= (int) $state['observed_at'] || (int) $state['is_open'] !== 1 || $state['item_id'] !== ($stream['itemId'] ?? null)) {
                    continue;
                }
                $stream['id'] = $state['stream_key'];
            }
            $this->logActiveStreamsGuarded([$stream], $at, 0);
        }
    }

    /** @param list<array<string, mixed>> $streams @param array<string, mixed> $capture */
    private function applyCapturedSnapshot(array $streams, \DateTimeImmutable $at, array $capture): void
    {
        if ($this->connection !== null && $capture['source'] !== $this->connection->storageScope) {
            throw new \RuntimeException('Pending playback does not belong to this Jellyfin server.');
        }
        $operation = function () use ($streams, $at, $capture): void {
            if (($capture['receipt_id'] ?? null) !== null && $this->playbackState->hasReceipt($capture['source'], $capture['receipt_id'])) {
                return;
            }
            $remaining = [];
            foreach ($streams as $stream) {
                $remaining[(string) $stream['id']] = $stream;
            }
            $observedIds = [];
            foreach ($capture['connections'] as $connection) {
                $id = $connection['id'];
                $observedIds[] = $id;
                $stream = $remaining[$id] ?? null;
                unset($remaining[$id]);
                $previous = $this->playbackState->connection($capture['source'], $id);
                $next = $this->playbackState->next($capture, $connection, $at);
                if ($next === null) {
                    continue;
                }
                $this->db->query('SAVEPOINT playback_connection');
                $release = true;
                try {
                    if (!$connection['idle']) {
                        if ($stream === null || $this->exclusions()->excludes($this->nullableString($stream['user'] ?? null))) {
                            continue;
                        }
                        $stream['id'] = ($connection['eligible'] ?? true) ? $next['stream_key'] : $next['pending_stream_key'];
                        $this->logActiveStream($stream, $at, 0);
                        if ($this->themePlaybackExclusions->classification((string) $stream['itemId']) === ThemePlaybackClassifier::THEME
                            || $this->activePlaySelection((string) $stream['id'], (string) $stream['itemId'], 'id')->fetchSingle() === null) {
                            continue;
                        }
                    }
                } catch (\Throwable $error) {
                    $rowLocal = $error instanceof \InvalidArgumentException || $error instanceof \JsonException || $error instanceof \Dibi\ConstraintViolationException
                        || (!$this->platform->isSqlite() && $error instanceof \Dibi\DriverException && in_array((int) $error->getCode(), [1048, 1264, 1366, 1406], true));
                    if (!$rowLocal) {
                        $release = false;
                        throw $error;
                    }
                    $this->db->query('ROLLBACK TO SAVEPOINT playback_connection');
                    Log::logException($error);
                    continue;
                } finally {
                    if ($release) {
                        $this->db->query('RELEASE SAVEPOINT playback_connection');
                    }
                }
                $this->playbackState->save($next);
                if ($previous !== null && (int) $previous['is_open'] === 1
                    && ((int) $next['is_open'] === 0 || $next['stream_key'] !== $previous['stream_key'])
                    && is_string($previous['stream_key'] ?? null) && $previous['stream_key'] !== ''
                    && is_string($previous['item_id'] ?? null) && $previous['item_id'] !== '') {
                    $this->finalizeEndedPlay($previous['stream_key'], $previous['item_id']);
                }
            }
            foreach ($this->playbackState->closeVanished($capture, $observedIds) as $ended) {
                $this->finalizeEndedPlay($ended['stream_key'], $ended['item_id']);
            }
            foreach ($remaining as $stream) {
                $tracked = $this->playbackState->connection($capture['source'], (string) $stream['id']);
                if ($tracked !== null && $tracked['item_id'] === ($stream['itemId'] ?? null)) {
                    continue;
                }
                $this->logActiveStreamsGuarded([$stream], $at, 0);
            }
            if (($capture['receipt_id'] ?? null) !== null) {
                $this->playbackState->acknowledge($capture['source'], $capture['receipt_id'], $at);
            }
        };
        $originalThemes = $this->themePlaybackExclusions;
        $currentSource = $this->captureSourceKey ?? $this->storageScope();
        if ($capture['source'] !== $currentSource) {
            $this->themePlaybackExclusions = new ThemePlaybackExclusions($this->database, $capture['source'], serverId: $this->serverId);
        }
        try {
            if ($this->platform->isSqlite()) {
                $operation();
            } else {
                $this->db->transaction($operation);
            }
        } finally {
            $this->themePlaybackExclusions = $originalThemes;
        }
    }

    /** @param array<int, array<string, mixed>> $streams */
    private function logActiveStreamsGuarded(array $streams, ?\DateTimeImmutable $now, int $casAttempt): void
    {
        $now ??= new \DateTimeImmutable('now');
        foreach ($streams as $stream) {
            try {
                $this->logActiveStream($stream, $now, $casAttempt);
            } catch (\InvalidArgumentException|\JsonException $e) {
                Log::logException($e);
            } catch (\Dibi\DriverException $e) {
                // Invalid row data must not discard the other active streams.
                // Connection and lock failures remain retryable by the caller.
                if (!$e instanceof \Dibi\ConstraintViolationException
                    && !(!$this->platform->isSqlite() && in_array((int) $e->getCode(), [1048, 1264, 1366, 1406], true))) {
                    throw $e;
                }
                Log::logException($e);
            }
        }
    }

    /** @param array<string, mixed> $stream */
    private function logActiveStream(array $stream, \DateTimeImmutable $now, int $casAttempt): void
    {
        $nowSql = $now->format('Y-m-d H:i:s');
        $this->validateStreamIdentity($stream);
        if ($this->exclusions()->excludes($this->nullableString($stream['user'] ?? null))) {
            return;
        }
        $previousSampleEpoch = null;
        $sessionKey = (string) ($stream['id'] ?? '');
        $itemId = (string) ($stream['itemId'] ?? '');

        if ($sessionKey === '' || $itemId === '') {
            return;
        }
        $classification = $stream['themeClassification'] ?? null;
        if (in_array($classification, [ThemePlaybackClassifier::ORDINARY, ThemePlaybackClassifier::THEME], true)) {
            $classificationEpoch = is_int($stream['themeClassificationEpoch'] ?? null) ? $stream['themeClassificationEpoch'] : $now->getTimestamp();
            $version = is_int($stream['themeClassificationVersion'] ?? null) ? $stream['themeClassificationVersion'] : null;
            $this->themePlaybackExclusions->remember($itemId, (string) ($stream['itemType'] ?? ''), $classification, $classificationEpoch, fromQueue: true, expectedVersion: $version);
            if ($classification === ThemePlaybackClassifier::THEME) {
                return;
            }
        }
        if ($this->themePlaybackExclusions->classification($itemId) === ThemePlaybackClassifier::THEME) {
            return;
        }

        $existing = $this->activePlaySelection(
            $sessionKey,
            $itemId,
            'id, watched_sec, watch_duration_sec, runtime_sec, is_finished, last_sample_epoch, last_sample_position_sec, last_sample_paused, last_sample_rate, last_position_epoch, last_checkin_epoch, updated_at_epoch, artwork_observation, artwork_observed_at',
        )->fetch();

        $previousObservation = $existing && is_string($existing['artwork_observation'] ?? null)
            ? $existing['artwork_observation']
            : null;
        $artworkObservation = ArtworkObservation::encode($stream, $now, $previousObservation);
        $artworkObservedAt = (int) $now->format('Uu');

        $position = max(0, (int) ($stream['watchedSec'] ?? 0));
        $runtimeSec = max(0, (int) ($stream['runtimeSec'] ?? 0));
        $paused = ($stream['isPaused'] ?? false) === true;
        $playbackRate = self::playbackRate($stream['playbackRate'] ?? 1.0);
        $checkInEpoch = isset($stream['lastPlaybackCheckIn']) && is_int($stream['lastPlaybackCheckIn']) && $stream['lastPlaybackCheckIn'] > 0
            ? $stream['lastPlaybackCheckIn']
            : null;
        $completionThreshold = CompletionThreshold::percent();

        // Continuation of the existing row, or a brand-new play?
        $isNewPlay = false;
        if ($existing) {
            $previousSampleEpoch = $existing['last_sample_epoch'] === null
                ? null
                : (int) $existing['last_sample_epoch'];
            if ($previousSampleEpoch !== null && $now->getTimestamp() <= $previousSampleEpoch) {
                if ($artworkObservation !== null) {
                    $this->persistArtworkObservation((int) $existing['id'], $artworkObservation, $artworkObservedAt);
                }
                return;
            }
            if ($previousSampleEpoch === null && $existing['updated_at_epoch'] !== null
                && $now->getTimestamp() <= (int) $existing['updated_at_epoch']) {
                if ($artworkObservation !== null) {
                    $this->persistArtworkObservation((int) $existing['id'], $artworkObservation, $artworkObservedAt);
                }
                return;
            }
            // A finished row only becomes a new play when the position
            // jumped back well below what was already watched (an actual
            // restart). A finished item still playing out (credits) is a
            // continuation; treating it as new would reset the row and
            // re-fire its alert on every poll until the session ends.
            $shortRestart = $runtimeSec > 0 && $runtimeSec <= 60 && $runtimeSec === (int) $existing['runtime_sec']
                && $previousSampleEpoch !== null && !$paused && $existing['last_sample_paused'] !== null
                && (int) $existing['last_sample_paused'] === 0
                && CompletionThreshold::reached((int) $existing['last_sample_position_sec'], $runtimeSec, $completionThreshold)
                && $position <= min(5, intdiv($runtimeSec, 10));
            $restarted = (bool) $existing['is_finished']
                && ($position + 60 < (int) $existing['watched_sec'] || $shortRestart);

            $isNewPlay = $restarted;
        }

        $previousWatchedSec = ($existing && !$isNewPlay) ? (int) $existing['watched_sec'] : 0;
        $watchedSec = max($position, $previousWatchedSec);
        $isFinished = self::isPlayFinished($watchedSec, $runtimeSec, $completionThreshold);
        $library = $this->nullableString($stream['library'] ?? null);
        $libraryResolved = ($stream['libraryResolved'] ?? false) === true;

        $data = [
            'user_id' => $this->nullableString($stream['userId'] ?? null),
            'user_name' => $this->nullableString($stream['user'] ?? null),
            'item_type' => (string) ($stream['itemType'] ?? ''),
            'series_name' => $this->nullableString($stream['seriesName'] ?? null),
            'item_name' => $this->nullableString($stream['itemName'] ?? null),
            'season_ep' => $this->nullableString($stream['seasonEp'] ?? null),
            'library' => $library,
            'library_resolved_at' => $libraryResolved ? $nowSql : null,
            'play_method' => (string) ($stream['playMethod'] ?? ''),
            'play_method_detail' => $this->nullableString($stream['methodLabel'] ?? null),
            'client' => $this->nullableString($stream['client'] ?? null),
            'device' => $this->nullableString($stream['device'] ?? null),
            'source_video_codec' => $this->nullableString($stream['sourceVideoCodec'] ?? null),
            'source_audio_codec' => $this->nullableString($stream['sourceAudioCodec'] ?? null),
            'source_container' => $this->nullableString($stream['sourceContainer'] ?? null),
            'target_video_codec' => $this->nullableString($stream['targetVideoCodec'] ?? null),
            'target_audio_codec' => $this->nullableString($stream['targetAudioCodec'] ?? null),
            'target_container' => $this->nullableString($stream['targetContainer'] ?? null),
            'is_video_direct' => isset($stream['isVideoDirect']) ? (filter_var($stream['isVideoDirect'], FILTER_VALIDATE_BOOL) ? 1 : 0) : null,
            'is_audio_direct' => isset($stream['isAudioDirect']) ? (filter_var($stream['isAudioDirect'], FILTER_VALIDATE_BOOL) ? 1 : 0) : null,
            'transcode_reasons' => $this->encodedReasons($stream['transcodeReasons'] ?? []),
            'watched_sec' => $watchedSec,
            'runtime_sec' => $runtimeSec,
            'updated_at' => $nowSql,
            'updated_at_epoch' => $now->getTimestamp(),
            'ended_at' => $isFinished ? $nowSql : null,
            'ended_at_epoch' => $isFinished ? $now->getTimestamp() : null,
            'library_resolved_at_epoch' => $libraryResolved ? $now->getTimestamp() : null,
            'is_finished' => $isFinished ? 1 : 0,
        ];

        foreach (self::LONG_TEXT_COLUMNS as $column) {
            if ($data[$column] !== null && mb_strlen((string) $data[$column], 'UTF-8') > self::MAX_METADATA_CHARACTERS) {
                throw new \InvalidArgumentException('Jellyfin supplied History metadata that exceeds the storage limit.');
            }
        }
        foreach (self::LIVE_TEXT_LIMITS as $column => $limit) {
            if ($data[$column] !== null) {
                $data[$column] = mb_substr(mb_scrub((string) $data[$column], 'UTF-8'), 0, $limit, 'UTF-8');
            }
        }

        if ($existing && !$isNewPlay) {
            $nextPositionEpoch = $now->getTimestamp();
            if ($existing['watch_duration_sec'] !== null && $previousSampleEpoch !== null) {
                $previousPositionEpoch = $existing['last_position_epoch'] === null
                    ? $previousSampleEpoch
                    : (int) $existing['last_position_epoch'];
                $transition = self::sampleViewingTransition(
                    $previousSampleEpoch,
                    $previousPositionEpoch,
                    (int) ($existing['last_sample_position_sec'] ?? 0),
                    (bool) ($existing['last_sample_paused'] ?? false),
                    $now->getTimestamp(),
                    $position,
                    $paused,
                    (float) ($existing['last_sample_rate'] ?? $playbackRate),
                    $playbackRate,
                );
                $data['watch_duration_sec'] = (int) $existing['watch_duration_sec'] + $transition['seconds'];
                $nextPositionEpoch = $transition['position_epoch'];
            }
            $data['last_sample_epoch'] = $now->getTimestamp();
            $data['last_sample_position_sec'] = $position;
            $data['last_sample_paused'] = $paused ? 1 : 0;
            $data['last_sample_rate'] = $playbackRate;
            $data['last_position_epoch'] = $nextPositionEpoch;
            $data['last_checkin_epoch'] = $checkInEpoch ?? ($existing['last_checkin_epoch'] === null ? null : (int) $existing['last_checkin_epoch']);
            if (!$libraryResolved) {
                unset($data['library'], $data['library_resolved_at'], $data['library_resolved_at_epoch']);
            }

            $update = $this->db->update('play_history', $data)
                ->where('id = %i AND server_id = %s', (int) $existing['id'], $this->serverId);
            if ($previousSampleEpoch === null) {
                $update->where('last_sample_epoch IS NULL');
            } else {
                $update->where('last_sample_epoch = %i', $previousSampleEpoch);
            }
            $update->execute();
            $progressRowsUpdated = $this->db->getAffectedRows();
            if ($artworkObservation !== null) {
                $this->persistArtworkObservation((int) $existing['id'], $artworkObservation, $artworkObservedAt);
            }
            if ($progressRowsUpdated === 0 && $casAttempt < 2) {
                $this->logActiveStreamsGuarded([$stream], $now, $casAttempt + 1);
            }
            return;
        }

        $data['session_key'] = $isNewPlay
            ? self::replayPrefix($sessionKey, $itemId) . $now->getTimestamp() . '-' . bin2hex(random_bytes(8))
            : $sessionKey;
        $data['item_id'] = $itemId;
        $data['server_id'] = $this->serverId;
        $data['started_at'] = $nowSql;
        $data['started_at_epoch'] = $now->getTimestamp();
        $data['notified'] = 0;
        $data['notification_attempts'] = 0;
        $data['notification_claim_token'] = null;
        $data['notification_claimed_at_epoch'] = null;
        $data['notification_next_attempt_at_epoch'] = null;
        $data['watch_duration_sec'] = 0;
        $data['first_sample_position_sec'] = isset($stream['watchedSec']) ? $position : null;
        $data['last_sample_epoch'] = $now->getTimestamp();
        $data['last_sample_position_sec'] = $position;
        $data['last_sample_paused'] = $paused ? 1 : 0;
        $data['last_sample_rate'] = $playbackRate;
        $data['last_position_epoch'] = $now->getTimestamp();
        $data['last_checkin_epoch'] = $checkInEpoch;
        $data['artwork_observation'] = $artworkObservation;
        $data['artwork_observed_at'] = $artworkObservation === null ? null : $artworkObservedAt;

        try {
            $this->db->insert('play_history', $data)->execute();
        } catch (\Dibi\UniqueConstraintViolationException) {
            // Another writer (the poller and an open dashboard both call this)
            // inserted the same session+item first, so update that row instead.
            // The winning writer may already have claimed this row for a
            // notification. Preserve its flag when applying our fresher
            // playback details so the alert cannot become eligible again.
            // Re-read through the CAS path. A same-time sample becomes a
            // no-op, while a genuinely newer sample can add its interval.
            if ($casAttempt < 2) {
                $this->logActiveStreamsGuarded([$stream], $now, $casAttempt + 1);
            }
        }
    }

    private function persistArtworkObservation(int $id, string $observation, int $observedAt): void
    {
        $this->db->update('play_history', [
            'artwork_observation' => $observation,
            'artwork_observed_at' => $observedAt,
        ])->where('id = %i AND server_id = %s', $id, $this->serverId)
            ->where('(artwork_observed_at IS NULL OR artwork_observed_at < %i)', $observedAt)
            ->execute();
    }

    private static function replayPrefix(string $sessionKey, string $itemId): string
    {
        return 'jd-replay-' . hash('sha256', $sessionKey . "\0" . $itemId) . '-';
    }

    /** @param array<string, mixed> $stream */
    private function validateStreamIdentity(array $stream): void
    {
        foreach (['user', 'seriesName', 'itemName', 'library', 'client', 'device'] as $field) {
            if (!mb_check_encoding((string) ($stream[$field] ?? ''), 'UTF-8')) {
                throw new \InvalidArgumentException('Jellyfin supplied invalid History metadata.');
            }
        }
        foreach (['id' => 128, 'itemId' => 64, 'userId' => 64] as $field => $limit) {
            $value = (string) ($stream[$field] ?? '');
            if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit) {
                throw new \InvalidArgumentException('Jellyfin supplied an invalid History identity.');
            }
        }
    }

    private function activePlaySelection(string $sessionKey, string $itemId, string $columns): \Dibi\Fluent
    {
        return $this->db->select($columns)->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('(session_key = %s OR session_key LIKE %s)', $sessionKey, self::replayPrefix($sessionKey, $itemId) . '%')
            ->where('item_id = %s', $itemId)
            ->orderBy('started_at_epoch')->desc()
            ->orderBy('started_at')->desc()
            ->orderBy('id')->desc()
            ->limit(1);
    }

    private static function playbackRate(mixed $rate): float
    {
        $rate = is_numeric($rate) ? (float) $rate : 1.0;

        return $rate >= 0.1 && $rate <= 16.0 ? $rate : 1.0;
    }

    public function hasOpenPlaybackSessions(): bool
    {
        return $this->playbackState->hasOpenSessions($this->captureSourceKey ?? $this->storageScope());
    }

    private function finalizeEndedPlay(string $streamKey, string $itemId): void
    {
        $row = $this->activePlaySelection($streamKey, $itemId, 'id, updated_at, updated_at_epoch, last_sample_epoch, ended_at')->fetch();
        if (!$row || $row['ended_at'] !== null) {
            return;
        }

        $endedAt = $row['updated_at'] instanceof \DateTimeInterface
            ? $row['updated_at']->format('Y-m-d H:i:s')
            : (string) $row['updated_at'];
        $endedEpoch = $row['last_sample_epoch'] !== null
            ? (int) $row['last_sample_epoch']
            : ($row['updated_at_epoch'] !== null ? (int) $row['updated_at_epoch'] : null);

        $this->db->update('play_history', [
            'ended_at' => $endedAt,
            'ended_at_epoch' => $endedEpoch,
        ])->where('id = %i AND server_id = %s AND ended_at IS NULL', (int) $row['id'], $this->serverId)->execute();
    }

    /**
     * Calculate newly observed viewing seconds and the next position-anchor epoch.
     *
     * Keeps the anchor epoch fixed while an active (unpaused) stream reports an
     * unchanged PositionTicks (common when polling faster than a client checks in),
     * up to MAX_SAMPLE_GAP_SECONDS. Credits real progress on pause/resume edges
     * instead of dropping both boundary intervals.
     *
     * @return array{seconds: int, position_epoch: int}
     */
    private static function sampleViewingTransition(
        int $previousSampleEpoch,
        int $previousPositionEpoch,
        int $previousPosition,
        bool $previousPaused,
        int $epoch,
        int $position,
        bool $paused,
        float $previousRate,
        float $currentRate,
    ): array {
        $sampleGap = $epoch - $previousSampleEpoch;
        $positionAdvance = $position - $previousPosition;
        if ($sampleGap <= 0 || $sampleGap > self::MAX_SAMPLE_GAP_SECONDS) {
            return ['seconds' => 0, 'position_epoch' => $epoch];
        }
        if ($previousPaused && $paused) {
            return ['seconds' => 0, 'position_epoch' => $epoch];
        }
        if ($positionAdvance < 0) {
            return ['seconds' => 0, 'position_epoch' => $epoch];
        }
        if ($positionAdvance === 0) {
            if (!$previousPaused && !$paused && ($epoch - $previousPositionEpoch) <= self::MAX_SAMPLE_GAP_SECONDS) {
                return ['seconds' => 0, 'position_epoch' => $previousPositionEpoch];
            }

            return ['seconds' => 0, 'position_epoch' => $epoch];
        }

        $effectiveElapsed = $previousPaused ? $sampleGap : ($epoch - $previousPositionEpoch);
        if ($effectiveElapsed <= 0 || $effectiveElapsed > self::MAX_SAMPLE_GAP_SECONDS) {
            return ['seconds' => 0, 'position_epoch' => $epoch];
        }

        $rate = self::playbackRate($previousPaused ? $currentRate : $previousRate);
        $seconds = min($effectiveElapsed, (int) ceil($positionAdvance / $rate));

        return ['seconds' => $seconds, 'position_epoch' => $epoch];
    }

    /**
     * Atomically lease freshly-started plays that haven't been notified yet.
     * A successful delivery acknowledges the row. Total failure releases it
     * with bounded retries and backoff. Plays older than $withinSeconds are
     * retired silently so a poller that was down doesn't fire stale alerts.
     *
     * @param array<int, string> $ignoreUsers
     * @param array<int, string> $ignoreLibraries
     * @return array<int, \Dibi\Row>
     */
    public function claimUnnotifiedPlays(array $ignoreUsers, int $withinSeconds, ?\DateTimeImmutable $now = null, array $ignoreLibraries = [], ?int $claimLimit = null, int $minimumWatchSeconds = 0): array
    {
        $now ??= new \DateTimeImmutable('now');
        $nowEpoch = $now->getTimestamp();
        $sinceEpoch = $nowEpoch - max(1, $withinSeconds);
        $since = $now->setTimestamp($sinceEpoch)->format('Y-m-d H:i:s');

        $this->recoverExpiredNotificationClaims($nowEpoch);

        // Retire anything too old to alert about so it neither fires late nor
        // lingers unnotified forever.
        $this->db->update('play_history', [
            'notified' => 1,
            'notification_claim_token' => null,
            'notification_claimed_at_epoch' => null,
            'notification_next_attempt_at_epoch' => null,
        ])
            ->where('server_id = %s AND notified = 0', $this->serverId)
            ->where('(started_at_epoch < %i OR (started_at_epoch IS NULL AND started_at < %s))', $sinceEpoch, $since)
            ->execute();

        // Confirmed theme media can never become a playback alert. Retire any
        // old unnotified row once its classification becomes known.
        $this->db->update('play_history', [
            'notified' => 1,
            'notification_claim_token' => null,
            'notification_claimed_at_epoch' => null,
            'notification_next_attempt_at_epoch' => null,
        ])
            ->where('server_id = %s AND notified = 0', $this->serverId)
            ->where('NOT (' . $this->visibleHistorySql() . ')')
            ->execute();

        $selection = $this->db->select('*')
            ->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('notified = 0')
            ->where('(started_at_epoch >= %i OR (started_at_epoch IS NULL AND started_at >= %s))', $sinceEpoch, $since)
            ->where('notification_attempts < %i', 3)
            ->where('notification_claim_token IS NULL')
            ->where('(notification_next_attempt_at_epoch IS NULL OR notification_next_attempt_at_epoch <= %i)', $nowEpoch)
            ->where($this->visibleHistorySql());
        if ($minimumWatchSeconds > 0) {
            // Seeks, the initial playhead and wall time while paused are not time watched.
            $selection->where('watch_duration_sec >= %i', $minimumWatchSeconds);
        }
        $rows = $selection->orderBy('started_at')->asc()->fetchAll();

        if ($rows === []) {
            return [];
        }

        // Claim row by row with a conditional lease. If another writer already
        // leased the row, the update touches nothing and this worker skips it.
        $claimed = [];
        $ignore = array_map(
            static fn (string $u): string => mb_strtolower(trim($u)),
            [...$ignoreUsers, ...$this->exclusions()->names()]
        );
        $ignoredLibraries = [];
        foreach ($ignoreLibraries as $library) {
            $library = mb_strtolower(trim($library));
            if ($library !== '') {
                $ignoredLibraries[$library] = true;
            }
        }
        foreach ($rows as $row) {
            $user = mb_strtolower(trim((string) ($row['user_name'] ?? '')));
            $ignoredUser = $user === '' || in_array($user, $ignore, true);
            $library = mb_strtolower(trim((string) ($row['library'] ?? '')));
            $libraryResolved = trim((string) ($row['library_resolved_at'] ?? '')) !== '';
            if (!$ignoredUser && $ignoredLibraries !== [] && (!$libraryResolved || $library === '')) {
                // The temporary media-type label is not a library. Wait for
                // metadata rather than alerting on an excluded library.
                continue;
            }

            $token = bin2hex(random_bytes(32));
            $this->db->query(
                'UPDATE `play_history` SET `notification_attempts` = `notification_attempts` + 1, `notification_claim_token` = %s, `notification_claimed_at_epoch` = %i, `notification_next_attempt_at_epoch` = NULL WHERE `id` = %i AND `server_id` = %s AND `started_at` = %s AND `notified` = 0 AND `notification_attempts` < 3 AND `notification_claim_token` IS NULL AND (`notification_next_attempt_at_epoch` IS NULL OR `notification_next_attempt_at_epoch` <= %i)',
                $token,
                $nowEpoch,
                (int) $row['id'],
                $this->serverId,
                (string) $row['started_at'],
                $nowEpoch,
            );

            if ($this->db->getAffectedRows() === 1) {
                $row['notification_claim_token'] = $token;
                $row['notification_attempts'] = (int) ($row['notification_attempts'] ?? 0) + 1;
                if ($ignoredUser || isset($ignoredLibraries[$library])) {
                    $this->acknowledgeNotificationClaim((int) $row['id'], $token);
                    continue;
                }
                $claimed[] = $row;
                if ($claimLimit !== null && count($claimed) >= $claimLimit) {
                    break;
                }
            }
        }

        return $claimed;
    }

    /** Skip queued alerts even when their delay, metadata or retry is still pending. */
    public function retirePlaybackNotifications(?int $nowEpoch = null): void
    {
        $this->db->update('play_history', [
            'notified' => 1,
            'notification_claim_token' => null,
            'notification_claimed_at_epoch' => null,
            'notification_next_attempt_at_epoch' => null,
        ])->where('server_id = %s AND notified = 0', $this->serverId)
            ->where('(notification_claim_token IS NULL OR notification_claimed_at_epoch <= %i)', ($nowEpoch ?? time()) - 300)
            ->execute();
    }

    public function acknowledgeNotificationClaim(int $id, string $token): void
    {
        $this->finishNotificationClaim($id, $token, true, time());
    }

    public function failNotificationClaim(int $id, string $token, ?int $nowEpoch = null): void
    {
        $this->finishNotificationClaim($id, $token, false, $nowEpoch ?? time());
    }

    private function finishNotificationClaim(int $id, string $token, bool $delivered, int $nowEpoch): void
    {
        $attempts = (int) $this->db->select('notification_attempts')->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('id = %i', $id)->where('notification_claim_token = %s', $token)->fetchSingle();
        if ($attempts < 1) {
            return;
        }
        $terminal = $delivered || $attempts >= 3;
        $this->db->update('play_history', [
            'notified' => $terminal ? 1 : 0,
            'notification_claim_token' => null,
            'notification_claimed_at_epoch' => null,
            'notification_next_attempt_at_epoch' => $terminal ? null : $nowEpoch + ($attempts === 1 ? 60 : 300),
        ])->where('id = %i AND server_id = %s', $id, $this->serverId)->where('notification_claim_token = %s', $token)->execute();
    }

    private function recoverExpiredNotificationClaims(int $nowEpoch): void
    {
        $expired = $nowEpoch - 300;
        $this->db->query('UPDATE `play_history` SET `notified` = 1, `notification_claim_token` = NULL, `notification_claimed_at_epoch` = NULL, `notification_next_attempt_at_epoch` = NULL WHERE `server_id` = %s AND `notified` = 0 AND `notification_attempts` >= 3 AND `notification_claimed_at_epoch` IS NOT NULL AND `notification_claimed_at_epoch` <= %i', $this->serverId, $expired);
        $this->db->query('UPDATE `play_history` SET `notification_claim_token` = NULL, `notification_claimed_at_epoch` = NULL, `notification_next_attempt_at_epoch` = %i WHERE `server_id` = %s AND `notified` = 0 AND `notification_attempts` < 3 AND `notification_claimed_at_epoch` IS NOT NULL AND `notification_claimed_at_epoch` <= %i', $nowEpoch, $this->serverId, $expired);
    }

    /** @return array{seconds: int, estimated: bool} */
    public function watchTimeTodaySummary(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');
        $start = $now->setTime(0, 0)->format('Y-m-d H:i:s');
        $end = $now->setTime(23, 59, 59)->format('Y-m-d H:i:s');

        $selection = $this->db->select(
            'COALESCE(SUM(COALESCE(watch_duration_sec, watched_sec)), 0) AS watch_sec,
             COALESCE(SUM(CASE WHEN watch_duration_sec IS NULL THEN 1 ELSE 0 END), 0) AS estimated_plays'
        )
            ->from('play_history')->where('server_id = %s', $this->serverId);
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        $row = $selection
            ->where('started_at BETWEEN %s AND %s', $start, $end)
            ->fetch();

        return [
            'seconds' => (int) ($row['watch_sec'] ?? 0),
            'estimated' => (int) ($row['estimated_plays'] ?? 0) > 0,
        ];
    }

    public function watchTimeToday(?\DateTimeImmutable $now = null): int
    {
        return $this->watchTimeTodaySummary($now)['seconds'];
    }

    public function watchTimeTodayIsEstimated(?\DateTimeImmutable $now = null): bool
    {
        return $this->watchTimeTodaySummary($now)['estimated'];
    }

    /**
     * Lightweight change watermark for a time period (used to invalidate
     * completed Monthly Recap caches when plays are imported or updated).
     */
    public function periodWatermark(?\DateTimeImmutable $start, ?\DateTimeImmutable $end): string
    {
        $selection = $this->db->select(
            'COUNT(*) AS total, COALESCE(MAX(id), 0) AS max_id, COALESCE(MAX(updated_at), %s) AS max_updated,
            COUNT(library_resolved_at) AS resolved, COUNT(watch_duration_sec) AS measured,
            COALESCE(SUM(watch_duration_sec), 0) AS measured_seconds',
            ''
        )
            ->from('play_history')
            ->where('server_id = %s', $this->serverId);

        if ($start !== null) {
            $selection->where('started_at >= %s', $start->format('Y-m-d H:i:s'));
        }
        if ($end !== null) {
            $selection->where('started_at < %s', $end->format('Y-m-d H:i:s'));
        }

        $row = $selection->fetch();
        $maxUpdated = $row['max_updated'] ?? '';
        if ($maxUpdated instanceof \DateTimeInterface) {
            $maxUpdated = $maxUpdated->format('Y-m-d H:i:s');
        }

        // Backfill and reporting repairs preserve the original playback timestamps.
        return implode(':', [
            (int) ($row['total'] ?? 0), (int) ($row['max_id'] ?? 0), (string) $maxUpdated,
            (int) ($row['resolved'] ?? 0), (int) ($row['measured'] ?? 0), (int) ($row['measured_seconds'] ?? 0),
        ]);
    }

    /**
     * Confirmed libraries already stored for these exact active sessions.
     * The resolution flag matters when the real library is literally named
     * Movies or TV Shows, which is indistinguishable from a generic label.
     *
     * @param array<int, array<string, mixed>> $streams
     * @return array<int, string> Stream index => confirmed library.
     */
    public function resolvedLibrariesForStreams(
        array $streams,
        ?\DateTimeImmutable $now = null,
    ): array {
        $now ??= new \DateTimeImmutable('now');
        $freshSince = $now->modify('-' . self::PLAY_GAP_SECONDS . ' seconds');
        $resolved = [];

        foreach ($streams as $index => $stream) {
            $sessionKey = (string) ($stream['id'] ?? '');
            $itemId = (string) ($stream['itemId'] ?? '');
            if ($sessionKey === '' || $itemId === '' || ($stream['isLive'] ?? false) === true) {
                continue;
            }
            $state = $this->playbackState->connection($this->captureSourceKey ?? $this->storageScope(), $sessionKey);
            if ($state !== null) {
                if ((int) $state['is_open'] !== 1 || $state['item_id'] !== $itemId || $state['owner_key'] !== ($stream['playbackOwner'] ?? null)
                    || ($state['server_key'] !== hash('sha256', '') && ($stream['playbackServer'] ?? hash('sha256', '')) !== hash('sha256', '') && $state['server_key'] !== $stream['playbackServer'])) {
                    continue;
                }
                $sessionKey = (string) $state['stream_key'];
            } elseif ($this->captureSourceKey !== null) {
                continue;
            }

            $row = $this->activePlaySelection($sessionKey, $itemId, 'library, library_resolved_at')->fetch();
            if (!$row) {
                continue;
            }
            $library = trim((string) ($row['library'] ?? ''));
            $resolvedAtValue = trim((string) ($row['library_resolved_at'] ?? ''));
            if ($library === '' || $resolvedAtValue === '') {
                continue;
            }

            try {
                $resolvedAt = new \DateTimeImmutable($resolvedAtValue);
            } catch (\Exception) {
                continue;
            }
            if ($resolvedAt < $freshSince) {
                continue;
            }

            $resolved[$index] = $library;
        }

        return $resolved;
    }

    /**
     * @return array<int, \Dibi\Row>
     */
    public function historyRows(HistoryFilters $filters, ?\DateTimeImmutable $now = null): array
    {
        $selection = $this->filteredSelection($filters, $now)
            ->orderBy('started_at')->desc()
            ->orderBy('id')->desc()
            ->limit($filters->limit)
            ->offset($filters->offset);

        return $this->withMovieReplacements($selection->fetchAll());
    }

    /**
     * Find the selected play in visible History first. A timeline may span filters
     * and pages, but never other servers, hidden plays or unrelated accounts.
     *
     * @return array{anchor: \Dibi\Row, rows: list<\Dibi\Row>, total: int, page: int, pages: int, offset: int}|null
     */
    public function playbackTimeline(int $id, int $page = 0): ?array
    {
        if ($id < 1) {
            return null;
        }
        $columns = 'id, user_id, user_name, item_id, item_type, item_name, series_name, season_ep,
            session_key, client, device, started_at, started_at_epoch, ended_at, ended_at_epoch, first_sample_position_sec,
            last_sample_position_sec, watched_sec, runtime_sec, watch_duration_sec, is_finished';
        $anchor = $this->filteredSelection(new HistoryFilters(range: 'all'), null, $columns)
            ->where('id = %i', $id)->fetch();
        if (!$anchor || !PlaybackTimeline::available($anchor->toArray())) {
            return null;
        }

        $userId = (string) $anchor['user_id'];
        $filters = new HistoryFilters(
            user: $userId === '' ? (string) $anchor['user_name'] : '',
            range: 'all',
            mediaType: 'item',
            mediaId: (string) $anchor['item_id'],
            mediaItemType: (string) $anchor['item_type'],
            mediaTitle: (string) ($anchor['item_name'] ?: $anchor['item_id']),
        );
        $select = function (string $columns) use ($filters, $userId): \Dibi\Fluent {
            $query = $this->filteredSelection($filters, null, $columns);
            $field = $this->platform->isSqlite() ? 'user_id COLLATE BINARY' : 'BINARY user_id';
            return $userId !== '' ? $query->where($field . ' = %s', $userId)
                : $query->where('(user_id IS NULL OR ' . $field . ' = %s)', '');
        };
        $perPage = PlaybackTimeline::PER_PAGE;
        $counts = $select('COUNT(*) AS total, COUNT(started_at_epoch) AS instants')->fetch();
        $total = (int) $counts['total'];
        if ($total === 0) {
            return null;
        }
        $pages = (int) ceil($total / $perPage);
        $known = (int) $counts['instants'];
        if ($known > 0 && $known < $total) {
            // Combine legacy wall times and observed instants in Jellydash's
            // timezone. Only read the sort keys for this viewer and title.
            $times = [];
            $zone = new \DateTimeZone(Config::timezone());
            foreach ($select('id, started_at, started_at_epoch')->orderBy('id')->asc() as $item) {
                $times[(int) $item['id']] = $item['started_at_epoch'] !== null ? (int) $item['started_at_epoch']
                    : (new \DateTimeImmutable((string) $item['started_at'], $zone))->getTimestamp();
            }
            asort($times, SORT_NUMERIC);
            $ids = array_keys($times);
            $page = $page < 1 ? 1 + intdiv((int) array_search($id, $ids, true), $perPage) : min($pages, $page);
            $offset = ($page - 1) * $perPage;
            $order = array_flip(array_slice($ids, $offset, $perPage));
            $rows = $select($columns)->where('id IN %in', array_keys($order))->fetchAll();
            usort($rows, static fn (\Dibi\Row $a, \Dibi\Row $b): int => $order[(int) $a['id']] <=> $order[(int) $b['id']]);
        } else {
            $field = $known === $total ? 'started_at_epoch' : 'started_at';
            if ($page < 1) {
                $value = $anchor[$field];
                $start = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
                $before = $select('COUNT(*)')
                    ->where('(%n < %s OR (%n = %s AND id < %i))', $field, $start, $field, $start, $id)
                    ->fetchSingle();
                $page = 1 + intdiv((int) $before, $perPage);
            }
            $page = min($pages, $page);
            $offset = ($page - 1) * $perPage;
            $rows = $select($columns)->orderBy($field)->asc()->orderBy('id')->asc()
                ->limit($perPage)->offset($offset)->fetchAll();
        }

        return ['anchor' => $anchor, 'rows' => $rows, 'total' => $total,
            'page' => $page, 'pages' => $pages, 'offset' => $offset];
    }

    /**
     * Stream every filtered row in the same stable order as the History page.
     * Pagination is cursor-based so large exports do not live in PHP memory.
     *
     * @return \Generator<int, \Dibi\Row>
     */
    public function historyExportRows(HistoryFilters $filters, ?\DateTimeImmutable $now = null): \Generator
    {
        yield from $this->historyBatches($filters, $now);
    }

    /** @return list<string> */
    public function recordedYears(\DateTimeImmutable $until): array
    {
        $selection = $this->db->select('DISTINCT SUBSTR(started_at, 1, 4) AS recorded_year')
            ->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('started_at < %s', $until->format('Y-m-d H:i:s'));
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        return array_map('strval', array_values($selection->orderBy('recorded_year')->desc()->fetchPairs(null, 'recorded_year')));
    }

    /** @return \Generator<int, \Dibi\Row> */
    public function recapRows(HistoryFilters $filters): \Generator
    {
        yield from $this->historyBatches($filters, null, true);
    }

    /** @return \Generator<int, \Dibi\Row> */
    private function historyBatches(HistoryFilters $filters, ?\DateTimeImmutable $now, bool $recap = false): \Generator
    {
        $cursorStartedAt = null;
        $cursorId = 0;
        $batchSize = $recap ? 2000 : 500;
        $columns = $recap ? 'id, item_id, item_type, item_name, series_name, library, library_resolved_at, '
            . 'user_id, user_name, client, watched_sec, watch_duration_sec, started_at' : '*';

        do {
            $selection = $this->filteredSelection($filters, $now, $columns)
                ->orderBy('started_at')->desc()
                ->orderBy('id')->desc()
                ->limit($batchSize);

            if ($cursorStartedAt !== null) {
                $selection->where(
                    '(started_at < %s OR (started_at = %s AND id < %i))',
                    $cursorStartedAt,
                    $cursorStartedAt,
                    $cursorId,
                );
            }

            $rows = $selection->fetchAll();
            if ($recap) {
                $rows = $this->withMovieReplacements($rows);
            }
            foreach ($rows as $row) {
                yield $row;
            }

            $last = $rows === [] ? null : $rows[array_key_last($rows)];
            if ($last === null) {
                break;
            }

            $startedAt = $last['started_at'];
            $cursorStartedAt = $startedAt instanceof \DateTimeInterface
                ? $startedAt->format('Y-m-d H:i:s')
                : (string) $startedAt;
            $cursorId = (int) $last['id'];
        } while (count($rows) === $batchSize);
    }

    public function historyTotal(HistoryFilters $filters, ?\DateTimeImmutable $now = null): int
    {
        return (int) $this->filteredSelection($filters, $now, 'COUNT(*)')
            ->fetchSingle();
    }

    /** @return array{plays: int, watch_sec: int} */
    public function recapDayTotals(HistoryFilters $filters): array
    {
        // The monthly recap counts each play and clamps its duration at zero.
        $seconds = 'COALESCE(watch_duration_sec, watched_sec)';
        $row = $this->filteredSelection(
            $filters,
            null,
            "COUNT(*) AS plays, SUM(CASE WHEN {$seconds} > 0 THEN {$seconds} ELSE 0 END) AS watch_sec",
        )->fetch();

        return ['plays' => (int) ($row['plays'] ?? 0), 'watch_sec' => (int) ($row['watch_sec'] ?? 0)];
    }

    /** @return array{plays: int, unique_users: int, watch_sec: int, estimated_plays: int, transcodes: int} */
    public function historyAggregate(HistoryFilters $filters, ?\DateTimeImmutable $now = null): array
    {
        $exactTranscode = $this->platform->isSqlite()
            ? "play_method COLLATE BINARY = 'Transcode'"
            : "BINARY play_method = 'Transcode'";
        $uniqueUsers = $this->platform->isSqlite()
            ? "COUNT(DISTINCT COALESCE(user_name, '') COLLATE BINARY)"
            : "COUNT(DISTINCT BINARY COALESCE(user_name, ''))";
        $row = $this->filteredSelection(
            $filters,
            $now,
            "COUNT(*) AS plays,
                {$uniqueUsers} AS unique_users,
                COALESCE(SUM(COALESCE(watch_duration_sec, watched_sec)), 0) AS watch_sec,
                COALESCE(SUM(CASE WHEN watch_duration_sec IS NULL THEN 1 ELSE 0 END), 0) AS estimated_plays,
                COALESCE(SUM(CASE WHEN {$exactTranscode} THEN 1 ELSE 0 END), 0) AS transcodes",
        )->fetch();

        return [
            'plays' => (int) ($row['plays'] ?? 0),
            'unique_users' => (int) ($row['unique_users'] ?? 0),
            'watch_sec' => (int) ($row['watch_sec'] ?? 0),
            'estimated_plays' => (int) ($row['estimated_plays'] ?? 0),
            'transcodes' => (int) ($row['transcodes'] ?? 0),
        ];
    }

    public function totalRows(): int
    {
        $selection = $this->db->select('COUNT(*)')->from('play_history')->where('server_id = %s', $this->serverId);
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        return (int) $selection->fetchSingle();
    }

    /**
     * Delete a single play row scoped to this server. Works on both MariaDB
     * and SQLite.
     */
    public function deletePlayById(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $this->db->delete('play_history')
            ->where('id = %i', $id)
            ->where('server_id = %s', $this->serverId)
            ->execute();

        return $this->db->getAffectedRows() > 0;
    }

    /**
     * @return array<int, \Dibi\Row>
     */
    public function statisticsRows(string $range, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now');

        $since = StatisticsPeriod::currentStart($range, $now);

        return $this->statisticsRowsForPeriod($since, null);
    }

    /**
     * Keep each play in the library recorded at the time, even if an item moved.
     * Use the same exact library names as the History filter on both databases.
     *
     * @return array<int, \Dibi\Row>
     */
    public function itemPlaySummaries(): array
    {
        $excluded = $this->excludedStoredUserNames();
        $conditions = [$this->visibleHistorySql('play_history'), MinimumViewingTime::visibilitySql()];
        if ($excluded !== []) {
            $conditions[] = $this->exactUserExclusionSql($excluded);
        }
        $where = implode(' AND ', $conditions);
        $library = $this->platform->isSqlite() ? 'library COLLATE BINARY' : 'BINARY library';
        $partition = "PARTITION BY item_id, {$library}";

        return $this->db->query(
            "SELECT id, item_id, library, plays, watch_sec, estimated_plays, unresolved_plays, started_at, series_name, item_name, season_ep, user_name
            FROM (
                SELECT id, item_id, library, started_at, series_name, item_name, season_ep, user_name,
                    COUNT(*) OVER ({$partition}) AS plays,
                    SUM(COALESCE(watch_duration_sec, watched_sec)) OVER ({$partition}) AS watch_sec,
                    SUM(CASE WHEN watch_duration_sec IS NULL THEN 1 ELSE 0 END) OVER ({$partition}) AS estimated_plays,
                    SUM(CASE WHEN library_resolved_at IS NULL THEN 1 ELSE 0 END) OVER ({$partition}) AS unresolved_plays,
                    ROW_NUMBER() OVER ({$partition} ORDER BY started_at DESC, id DESC) AS rn
                FROM play_history WHERE {$where}
            ) AS ranked
            WHERE rn = 1"
        )->fetchAll();
    }

    /**
     * @return array<int, \Dibi\Row>
     */
    public function statisticsRowsForPeriod(?\DateTimeImmutable $start, ?\DateTimeImmutable $end, bool $includeConversion = false, bool $includeDevice = false): array
    {
        $columns = implode(', ', self::STATISTICS_COLUMNS);
        if ($includeDevice) {
            $columns .= ', device';
        }
        if ($includeConversion) {
            $columns .= ', ' . PlayHistoryFilterQuery::conversionSql() . ' AS conversion_type';
        }
        $selection = $this->db->select($columns)->from('play_history')->where('server_id = %s', $this->serverId);
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        if ($start !== null) {
            $selection->where('started_at >= %s', $start->format('Y-m-d H:i:s'));
        }

        if ($end !== null) {
            $selection->where('started_at < %s', $end->format('Y-m-d H:i:s'));
        }

        return $this->withMovieReplacements($selection->orderBy('started_at')->asc()->fetchAll());
    }

    /**
     * Keep the recorded ID for exports and import deduplication. Presentation
     * uses a separate current ID only for explicitly linked movie copies.
     *
     * @param list<\Dibi\Row> $rows
     * @return list<\Dibi\Row>
     */
    private function withMovieReplacements(array $rows): array
    {
        $replacements = $this->movieReplacements->all();
        $canonicalTargets = PlayHistoryFilterQuery::canonicalMovieAliasTargets($replacements);
        foreach ($rows as $row) {
            $itemId = (string) ($row['item_id'] ?? '');
            if ((string) ($row['item_type'] ?? '') === 'Movie') {
                $resolvedId = PlayHistoryFilterQuery::resolvedMovieId($itemId, $replacements, $canonicalTargets);
                if ($resolvedId !== $itemId) {
                    $row['resolved_item_id'] = $resolvedId;
                }
            }
        }

        return $rows;
    }

    public function firstStatisticsStartedAt(): ?\DateTimeImmutable
    {
        $selection = $this->db->select('MIN(started_at)')->from('play_history')->where('server_id = %s', $this->serverId);
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);
        $value = trim((string) $selection->fetchSingle());
        if ($value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Lifetime bounds and totals for a single visible viewer on this server.
     * Compatible with both MariaDB (ONLY_FULL_GROUP_BY) and SQLite.
     *
     * @return array{first_started_at: ?string, last_started_at: ?string, plays: int, watch_seconds: int}
     */
    public function viewerLifetimeSummary(string $userName): array
    {
        $empty = [
            'first_started_at' => null,
            'last_started_at' => null,
            'plays' => 0,
            'watch_seconds' => 0,
        ];
        if ($userName === '') {
            return $empty;
        }

        $selection = $this->db->select(
            'MIN(started_at) AS first_started_at, MAX(started_at) AS last_started_at, '
            . 'COUNT(*) AS plays, COALESCE(SUM(COALESCE(watch_duration_sec, watched_sec, 0)), 0) AS watch_seconds'
        )
            ->from('play_history')
            ->where('server_id = %s', $this->serverId)
            ->where(
                $this->platform->isSqlite()
                    ? 'user_name = %s COLLATE BINARY'
                    : 'BINARY user_name = %s',
                $userName
            );
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);
        $row = $selection->fetch();
        if ($row === null) {
            return $empty;
        }

        $first = trim((string) ($row['first_started_at'] ?? ''));
        $last = trim((string) ($row['last_started_at'] ?? ''));

        return [
            'first_started_at' => $first !== '' ? $first : null,
            'last_started_at' => $last !== '' ? $last : null,
            'plays' => max(0, (int) ($row['plays'] ?? 0)),
            'watch_seconds' => max(0, (int) ($row['watch_seconds'] ?? 0)),
        ];
    }

    public static function isPlayFinished(int $watchedSec, int $runtimeSec, ?int $thresholdPercent = null): bool
    {
        return CompletionThreshold::reached($watchedSec, $runtimeSec, $thresholdPercent);
    }

    /**
     * Insert historical plays (Playback Reporting import). Already-imported
     * rows are skipped via the session_key + item_id unique key. A re-import
     * can still fill runtime_sec when the stored value is 0, and replace a
     * type-based library label with the real Jellyfin library. Plays that
     * overlap a live poller row (same user, item, and start time) are skipped.
     * Imported plays must already have notified=1 so they never fire a
     * "started watching" alert.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param callable(array{phase: string, processed: int, total: int, inserted: int, skipped: int}): void|null $onProgress
     * @param array<string, true> $dryRunSeen
     * @return array{inserted: int, skipped: int, conflicts: int, repaired: int}
     */
    public function importHistoricalPlays(array $rows, bool $dryRun = false, ?callable $onProgress = null, array &$dryRunSeen = []): array
    {
        if ($dryRun) {
            return $this->importHistoricalPlaysBatch($rows, true, $onProgress, $dryRunSeen);
        }

        $this->prepareHistoryImport();
        return (new HistoryWriteGuard($this->database))->run(function () use ($rows, $onProgress): array {
            $this->db->begin();
            try {
                $seen = [];
                $result = $this->importHistoricalPlaysBatch($rows, false, null, $seen);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollback();
                throw $e;
            }

            $this->reportImportProgress($onProgress, count($rows), count($rows), $result['inserted'], $result['skipped'], $result['conflicts']);

            return $result;
        });
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param callable(array{phase: string, processed: int, total: int, inserted: int, skipped: int}): void|null $onProgress
     * @param array<string, true> $dryRunSeen
     * @return array{inserted: int, skipped: int, conflicts: int, repaired: int}
     */
    private function importHistoricalPlaysBatch(array $rows, bool $dryRun, ?callable $onProgress, array &$dryRunSeen): array
    {
        $inserted = 0;
        $skipped = 0;
        $conflicts = 0;
        $repaired = 0;
        $livePlays = $this->livePlaysNearImport($rows);
        [$exactKeys, $legacyBySecond] = $this->pluginImportCandidates($rows);
        $total = count($rows);
        $processed = 0;

        foreach ($rows as $row) {
            $sessionKey = (string) ($row['session_key'] ?? '');
            $itemId = (string) ($row['item_id'] ?? '');
            $legacyKey = (string) ($row['legacy_session_key'] ?? '');
            $identity = $this->serverId . "\0" . $sessionKey . "\0" . $itemId;
            if ($this->exclusions()->excludes($this->nullableString($row['user_name'] ?? null))) {
                $skipped++;
            } elseif ($sessionKey === '' || $itemId === '') {
                $skipped++;
            } elseif ($this->themePlaybackExclusions->classification($itemId) === ThemePlaybackClassifier::THEME) {
                $skipped++;
            } elseif ($this->overlapsLivePlay($row, $livePlays)) {
                $skipped++;
            } elseif ($dryRun && isset($dryRunSeen[$identity])) {
                $skipped++;
            } elseif ($legacyKey !== '' && $this->hasExactImportCandidate($exactKeys, $sessionKey, $itemId)) {
                if (!$dryRun && $this->repairImportedRow($sessionKey, $itemId, $row)) {
                    $repaired++;
                }
                $skipped++;
            } elseif ($legacyKey !== '' && $this->hasExactImportCandidate($exactKeys, $legacyKey, $itemId)) {
                if (!$dryRun && $this->repairImportedRow($legacyKey, $itemId, $row)) {
                    $repaired++;
                }
                $skipped++;
            } elseif ($legacyKey !== '' && $this->hasAmbiguousLegacyCandidate($row, $legacyBySecond)) {
                $conflicts++;
            } elseif ($dryRun) {
                $exists = $legacyKey === '' && $this->db->select('id')
                    ->from('play_history')->where('server_id = %s', $this->serverId)->where('session_key = %s', $sessionKey)
                    ->where('item_id = %s', $itemId)->fetch();
                if ($exists) {
                    $skipped++;
                } else {
                    $inserted++;
                    $dryRunSeen[$identity] = true;
                }
            } else {
                if ($this->beforeImportWrite !== null) {
                    ($this->beforeImportWrite)($row);
                }
                try {
                    unset($row['legacy_session_key']);
                    $row['server_id'] = $this->serverId;
                    $row['notified'] = 1;
                    $this->db->insert('play_history', $row)->execute();
                    $inserted++;
                } catch (\Dibi\UniqueConstraintViolationException) {
                    if ($this->repairImportedRow($sessionKey, $itemId, $row)) {
                        $repaired++;
                    }
                    $skipped++;
                }
            }

            $processed++;
            $this->reportImportProgress($onProgress, $processed, $total, $inserted, $skipped, $conflicts);
        }

        if ($total === 0) {
            $this->reportImportProgress($onProgress, 0, 0, 0, 0, 0);
        }

        return ['inserted' => $inserted, 'skipped' => $skipped, 'conflicts' => $conflicts, 'repaired' => $repaired];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{array<string, true>, array<string, list<\Dibi\Row>>}
     */
    private function pluginImportCandidates(array $rows): array
    {
        $keys = [];
        $seconds = [];
        foreach ($rows as $row) {
            if (empty($row['legacy_session_key'])) {
                continue;
            }
            $keys[(string) $row['session_key']] = true;
            $keys[(string) $row['legacy_session_key']] = true;
            $seconds[(string) ($row['started_at'] ?? '')] = true;
        }

        $exact = [];
        foreach (array_chunk(array_keys($keys), 300) as $chunk) {
            foreach ($this->db->select('session_key, item_id')->from('play_history')->where('server_id = %s', $this->serverId)
                ->where('session_key IN %in', $chunk)->fetchAll() as $row) {
                $exact[(string) $row['session_key'] . "\0" . (string) $row['item_id']] = true;
            }
        }

        $legacy = [];
        foreach (array_chunk(array_keys($seconds), 300) as $chunk) {
            foreach ($this->db->select('session_key, item_id, user_id, started_at')->from('play_history')->where('server_id = %s', $this->serverId)
                ->where('started_at IN %in', $chunk)
                ->where('session_key LIKE %s', PlaybackReportingParser::SESSION_PREFIX . '%')
                ->fetchAll() as $row) {
                if (preg_match('/^pr-v2-[0-9a-f]{40}$/', (string) $row['session_key']) === 1) {
                    continue;
                }
                // MariaDB can return DATETIME with a fractional suffix while
                // the source parser stores this indexed lookup at second precision.
                $legacy[substr((string) $row['started_at'], 0, 19)][] = $row;
            }
        }

        return [$exact, $legacy];
    }

    /** @param array<string, true> $exact */
    private function hasExactImportCandidate(array $exact, string $sessionKey, string $itemId): bool
    {
        return isset($exact[$sessionKey . "\0" . $itemId]);
    }

    /** @param array<string, mixed> $incoming @param array<string, list<\Dibi\Row>> $legacyBySecond */
    private function hasAmbiguousLegacyCandidate(array $incoming, array $legacyBySecond): bool
    {
        $startedAt = (string) ($incoming['started_at'] ?? '');
        $itemId = ThemePlaybackExclusions::canonicalItemId((string) ($incoming['item_id'] ?? ''));
        $userId = trim((string) ($incoming['user_id'] ?? ''));
        foreach ($legacyBySecond[$startedAt] ?? [] as $candidate) {
            if (ThemePlaybackExclusions::canonicalItemId((string) $candidate['item_id']) !== $itemId) {
                continue;
            }
            $storedUser = trim((string) ($candidate['user_id'] ?? ''));
            if ($storedUser === '' || $userId === ''
                || ThemePlaybackExclusions::canonicalItemId($storedUser) === ThemePlaybackExclusions::canonicalItemId($userId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Restore native Jellydash History rows using their exact CSV identity.
     * Existing session_key + item_id pairs are left unchanged. Unlike Playback
     * Reporting imports, native backups are not matched approximately to live
     * plays and never repair stored rows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param callable(array{phase: string, processed: int, total: int, inserted: int, skipped: int}): void|null $onProgress
     * @return array{inserted: int, skipped: int}
     */
    public function importNativeHistoricalPlays(
        array $rows,
        bool $dryRun = false,
        ?callable $onProgress = null,
    ): array {
        if ($dryRun) {
            return $this->importNativeHistoricalPlaysBatch($rows, true, $onProgress);
        }

        return (new HistoryWriteGuard($this->database))->run(
            fn (): array => $this->importNativeHistoricalPlaysBatch($rows, false, $onProgress),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param callable(array{phase: string, processed: int, total: int, inserted: int, skipped: int}): void|null $onProgress
     * @return array{inserted: int, skipped: int}
     */
    private function importNativeHistoricalPlaysBatch(array $rows, bool $dryRun, ?callable $onProgress): array
    {
        $inserted = 0;
        $skipped = 0;
        $total = count($rows);
        $processed = 0;

        foreach ($rows as $row) {
            $sessionKey = (string) ($row['session_key'] ?? '');
            $itemId = (string) ($row['item_id'] ?? '');
            if ($this->exclusions()->excludes($this->nullableString($row['user_name'] ?? null))) {
                $skipped++;
            } elseif ($sessionKey === '' || $itemId === '') {
                $skipped++;
            } elseif ($this->themePlaybackExclusions->classification($itemId) === ThemePlaybackClassifier::THEME) {
                $skipped++;
            } elseif ($dryRun) {
                $exists = $this->db->select('id')
                    ->from('play_history')->where('server_id = %s', $this->serverId)
                    ->where('session_key = %s', $sessionKey)
                    ->where('item_id = %s', $itemId)
                    ->fetch();
                if ($exists) {
                    $skipped++;
                } else {
                    $inserted++;
                }
            } else {
                try {
                    $row['server_id'] = $this->serverId;
                    $row['notified'] = 1;
                    $this->db->insert('play_history', $row)->execute();
                    $inserted++;
                } catch (\Dibi\UniqueConstraintViolationException) {
                    $skipped++;
                }
            }

            $processed++;
            $this->reportImportProgress($onProgress, $processed, $total, $inserted, $skipped);
        }

        if ($total === 0) {
            $this->reportImportProgress($onProgress, 0, 0, 0, 0);
        }

        return ['inserted' => $inserted, 'skipped' => $skipped];
    }

    /**
     * @param callable(array{phase: string, processed: int, total: int, inserted: int, skipped: int}): void|null $onProgress
     */
    private function reportImportProgress(?callable $onProgress, int $processed, int $total, int $inserted, int $skipped, int $conflicts = 0): void
    {
        if ($onProgress === null) {
            return;
        }

        if ($processed !== 1 && $processed !== $total && $processed % 10 !== 0) {
            return;
        }

        $onProgress([
            'phase' => 'importing',
            'processed' => $processed,
            'total' => $total,
            'inserted' => $inserted,
            'skipped' => $skipped,
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * Fill runtime when it was stored as 0, and replace a type-based library
     * label (Movies / TV Shows / …) with the real Jellyfin library name.
     *
     * @param array<string, mixed> $row
     */
    private function repairImportedRow(string $sessionKey, string $itemId, array $row): bool
    {
        $existing = $this->db->select('id, runtime_sec, watch_duration_sec, library, library_resolved_at, started_at, started_at_epoch, updated_at, updated_at_epoch, ended_at, ended_at_epoch')
            ->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('session_key = %s', $sessionKey)
            ->where('item_id = %s', $itemId)
            ->fetch();

        if (!$existing) {
            return false;
        }

        $data = [];
        if ($existing['watch_duration_sec'] === null && isset($row['watch_duration_sec'])) {
            $data['watch_duration_sec'] = max(0, (int) $row['watch_duration_sec']);
        }
        $incomingRuntime = max(0, (int) ($row['runtime_sec'] ?? 0));
        if ($incomingRuntime > 0 && (int) $existing['runtime_sec'] <= 0) {
            $watchedSec = max(0, (int) ($row['watched_sec'] ?? 0));
            $finished = self::isPlayFinished($watchedSec, $incomingRuntime);
            $endedAt = $this->recordedImportEnd($row, $existing);
            $data['runtime_sec'] = $incomingRuntime;
            $data['watched_sec'] = $watchedSec;
            $data['is_finished'] = $finished ? 1 : 0;
            if ($endedAt !== null) {
                $data['updated_at'] = $endedAt->format('Y-m-d H:i:s');
                $data['updated_at_epoch'] = $endedAt->getTimestamp();
            }
            $data['ended_at'] = $finished && $endedAt !== null ? $endedAt->format('Y-m-d H:i:s') : null;
            $data['ended_at_epoch'] = $finished && $endedAt !== null ? $endedAt->getTimestamp() : null;
        }

        $incomingLibrary = $this->nullableString($row['library'] ?? null);
        $storedLibrary = trim((string) ($existing['library'] ?? ''));
        if ($incomingLibrary !== null && $this->shouldReplaceLibrary($storedLibrary, $incomingLibrary)) {
            $data['library'] = $incomingLibrary;
        }
        if (trim((string) ($existing['library_resolved_at'] ?? '')) === ''
            && trim((string) ($row['library_resolved_at'] ?? '')) !== '') {
            $data['library_resolved_at'] = $row['library_resolved_at'];
            $data['library_resolved_at_epoch'] = (int) ($row['library_resolved_at_epoch'] ?? 0);
        }

        if ($data === []) {
            return false;
        }

        $this->db->update('play_history', $data)
            ->where('id = %i', (int) $existing['id'])
            ->execute();

        return true;
    }

    private function shouldReplaceLibrary(string $stored, string $incoming): bool
    {
        if ($incoming === '' || strcasecmp($stored, $incoming) === 0) {
            return false;
        }

        if ($stored === '') {
            return true;
        }

        return in_array(mb_strtolower($stored), ['movies', 'tv shows', 'music', 'videos', 'live tv'], true);
    }

    /** @param array<string, mixed> $incoming */
    private function recordedImportEnd(array $incoming, \Dibi\Row $existing): ?\DateTimeImmutable
    {
        try {
            $start = new \DateTimeImmutable((string) $existing['started_at']);
        } catch (\Exception) {
            return null;
        }
        $storedUpdatedAt = $existing['updated_at'] instanceof \DateTimeInterface
            ? $existing['updated_at']->format('Y-m-d H:i:s')
            : trim((string) ($existing['updated_at'] ?? ''));
        $storedEndedAt = $existing['ended_at'] instanceof \DateTimeInterface
            ? $existing['ended_at']->format('Y-m-d H:i:s')
            : trim((string) ($existing['ended_at'] ?? ''));
        foreach ([$incoming['updated_at'] ?? null, $existing['updated_at'] ?? null] as $candidate) {
            $candidate = $candidate instanceof \DateTimeInterface
                ? $candidate->format('Y-m-d H:i:s')
                : (is_string($candidate) ? trim($candidate) : '');
            if ($candidate === '') {
                continue;
            }
            try {
                $end = new \DateTimeImmutable($candidate);
                if ($end >= $start) {
                    foreach ([
                        [$storedUpdatedAt, $existing['updated_at_epoch'] ?? null],
                        [$storedEndedAt, $existing['ended_at_epoch'] ?? null],
                    ] as [$storedTime, $storedEpoch]) {
                        if ($candidate !== $storedTime || !is_numeric($storedEpoch)) {
                            continue;
                        }
                        $knownEnd = (new \DateTimeImmutable('@' . (int) $storedEpoch))
                            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                        if ($knownEnd->format('Y-m-d H:i:s') === $candidate
                            && (!is_numeric($existing['started_at_epoch'] ?? null)
                                || $knownEnd->getTimestamp() >= (int) $existing['started_at_epoch'])) {
                            return $knownEnd;
                        }
                    }
                    return $end;
                }
            } catch (\Exception) {
                continue;
            }
        }

        // Invalid or absent elapsed evidence cannot be reconstructed from active watch time.
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, list<int>>
     */
    private function livePlaysNearImport(array $rows): array
    {
        $times = [];
        foreach ($rows as $row) {
            $startedAt = (string) ($row['started_at'] ?? '');
            if ($startedAt === '') {
                continue;
            }
            try {
                $times[] = (new \DateTimeImmutable($startedAt))->getTimestamp();
            } catch (\Exception) {
                continue;
            }
        }

        if ($times === []) {
            return [];
        }

        $min = (new \DateTimeImmutable('@' . (min($times) - self::LIVE_OVERLAP_SECONDS)))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s');
        $max = (new \DateTimeImmutable('@' . (max($times) + self::LIVE_OVERLAP_SECONDS)))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d H:i:s');

        $liveRows = $this->db->select('user_id, item_id, started_at')
            ->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('started_at >= %s', $min)
            ->where('started_at <= %s', $max)
            ->where('session_key NOT LIKE %s', PlaybackReportingParser::SESSION_PREFIX . '%')
            ->fetchAll();

        $plays = [];
        foreach ($liveRows as $live) {
            try {
                $startedTs = (new \DateTimeImmutable((string) $live['started_at']))->getTimestamp();
            } catch (\Exception) {
                continue;
            }

            $key = $this->livePlayKey(
                (string) ($live['user_id'] ?? ''),
                (string) ($live['item_id'] ?? ''),
            );
            if ($key === '') {
                continue;
            }

            $plays[$key][] = $startedTs;
        }

        return $plays;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, list<int>> $livePlays
     */
    private function overlapsLivePlay(array $row, array $livePlays): bool
    {
        $key = $this->livePlayKey((string) ($row['user_id'] ?? ''), (string) ($row['item_id'] ?? ''));
        if ($key === '' || !isset($livePlays[$key])) {
            return false;
        }

        try {
            $startedTs = (new \DateTimeImmutable((string) ($row['started_at'] ?? '')))->getTimestamp();
        } catch (\Exception) {
            return false;
        }

        foreach ($livePlays[$key] as $liveTs) {
            if (abs($liveTs - $startedTs) <= self::LIVE_OVERLAP_SECONDS) {
                return true;
            }
        }

        return false;
    }

    private function livePlayKey(string $userId, string $itemId): string
    {
        $userKey = $this->normalizedUserKey($userId);
        $itemKey = $this->normalizedUserKey($itemId);
        if ($userKey === '' || $itemKey === '') {
            return '';
        }

        return $userKey . "\0" . $itemKey;
    }

    private function normalizedUserKey(string $userId): string
    {
        return strtolower(str_replace('-', '', trim($userId)));
    }

    /**
     * @return array<int, string>
     */
    public function users(bool $includeExcluded = false): array
    {
        $pairs = $this->db->select($this->platform->isSqlite()
            ? 'DISTINCT user_name COLLATE BINARY AS user_name'
            : 'DISTINCT BINARY user_name AS user_name')
            ->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('user_name IS NOT NULL')
            ->orderBy('user_name');
        $pairs->where($this->visibleHistorySql());
        if (!$includeExcluded) {
            $pairs->where(MinimumViewingTime::visibilitySql());
        }
        $pairs = $pairs->fetchPairs(null, 'user_name');

        $users = array_values(array_map('strval', $pairs));

        return $includeExcluded
            ? $users
            : array_values(array_filter($users, fn (string $name): bool => !$this->exclusions()->excludes($name)));
    }

    /**
     * @return array<int, string>
     */
    public function libraries(): array
    {
        $pairs = $this->db->select($this->platform->isSqlite()
            ? 'DISTINCT library COLLATE BINARY AS library'
            : 'DISTINCT BINARY library AS library')
            ->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('library IS NOT NULL')
            ->where('library <> %s', '')
            ->orderBy('library');
        $this->excludeConfiguredUsers($pairs);
        $this->excludeHiddenPlayback($pairs);
        $values = $pairs->fetchPairs(null, 'library');

        return array_values(array_map('strval', $values));
    }

    /**
     * Client names use the same raw, case-sensitive grouping as Statistics.
     * Missing names and a literal "Unknown client" share one visible option.
     *
     * @return array<int, string>
     */
    public function clients(): array
    {
        $selection = $this->db->select($this->platform->isSqlite()
            ? 'DISTINCT client COLLATE BINARY AS client'
            : 'DISTINCT BINARY client AS client')
            ->from('play_history')->where('server_id = %s', $this->serverId);
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        $clients = [];
        foreach ($selection->fetchAll() as $row) {
            $name = (string) ($row['client'] ?? '');
            $clients[$name !== '' ? $name : 'Unknown client'] = true;
        }
        ksort($clients, SORT_STRING);

        return array_map('strval', array_keys($clients));
    }

    /**
     * Exact (client, device) pairs present in visible History for the given
     * [start, end) period. Used by Statistics to link only unambiguous devices.
     *
     * @return array<string, true>
     */
    public function recordedDeviceClientPairs(?\DateTimeImmutable $start = null, ?\DateTimeImmutable $end = null): array
    {
        $selection = $this->db->select(
            $this->platform->isSqlite()
                ? 'DISTINCT client COLLATE BINARY AS client, device COLLATE BINARY AS device'
                : 'DISTINCT BINARY client AS client, BINARY device AS device'
        )
            ->from('play_history')
            ->where('server_id = %s', $this->serverId)
            ->where('client IS NOT NULL AND client <> %s', '')
            ->where('device IS NOT NULL AND device <> %s', '');
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        if ($start !== null) {
            $selection->where('started_at >= %s', $start->format('Y-m-d H:i:s'));
        }
        if ($end !== null) {
            $selection->where('started_at < %s', $end->format('Y-m-d H:i:s'));
        }

        $pairs = [];
        foreach ($selection->fetchAll() as $row) {
            $client = (string) ($row['client'] ?? '');
            $device = (string) ($row['device'] ?? '');
            if ($client !== '' && $device !== '') {
                $pairs[$client . "\0" . $device] = true;
            }
        }

        return $pairs;
    }

    private function ensureSchema(): void
    {
        self::$schemaConnections ??= new \WeakMap();
        if (isset(self::$schemaConnections[$this->db])) {
            return;
        }

        SchemaReadyCache::ensure($this->platform, 'play_history', function (): void {
            PlayHistorySchema::ensure($this->database);
        });
        self::$schemaConnections[$this->db] = true;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private function encodedReasons(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }

        $reasons = array_values(array_filter(array_map('strval', $value)));

        return $reasons === [] ? null : json_encode($reasons, JSON_THROW_ON_ERROR);
    }

    private function filteredSelection(HistoryFilters $filters, ?\DateTimeImmutable $now, string $columns = '*'): \Dibi\Fluent
    {
        $selection = $this->db->select($columns)->from('play_history')->where('server_id = %s', $this->serverId);
        $this->excludeConfiguredUsers($selection);
        $this->excludeHiddenPlayback($selection);

        return (new PlayHistoryFilterQuery($this->db, $this->platform, $this->movieReplacements))
            ->apply($selection, $filters, $now);
    }

    public function exclusions(): MonitoringExclusions
    {
        return $this->monitoringExclusions ??= new MonitoringExclusions(
            $this->serverId === JellyfinConnection::PRIMARY_ID ? null : $this->secondaryExclusions()['monitoring_users'],
        );
    }

    /** @return array<string,list<string>> */
    public function secondaryExclusions(): array
    {
        return (new SecondaryServerExclusions($this->database, $this->serverId))->read();
    }

    /** @return list<string> */
    private function excludedStoredUserNames(): array
    {
        if ($this->exclusions()->names() === []) {
            return [];
        }
        $names = $this->db->select($this->platform->isSqlite()
            ? 'DISTINCT user_name COLLATE BINARY AS user_name'
            : 'DISTINCT BINARY user_name AS user_name')->from('play_history')->where('server_id = %s', $this->serverId)
            ->where('user_name IS NOT NULL')->fetchPairs(null, 'user_name');

        return array_values(array_filter(
            array_map('strval', $names),
            fn (string $name): bool => $this->exclusions()->excludes($name),
        ));
    }

    private function excludeConfiguredUsers(\Dibi\Fluent $selection): void
    {
        foreach ($this->excludedStoredUserNames() as $name) {
            $selection->where($this->platform->isSqlite()
                ? '(user_name IS NULL OR user_name COLLATE BINARY <> %s)'
                : '(user_name IS NULL OR BINARY user_name <> %s)', $name);
        }
    }

    private function excludeHiddenPlayback(\Dibi\Fluent $selection, bool $alsoPending = false): void
    {
        $selection->where($this->visibleHistorySql('play_history', $alsoPending));
        $selection->where(MinimumViewingTime::visibilitySql());
    }

    /** @param list<string> $names */
    private function exactUserExclusionSql(array $names): string
    {
        $parts = [];
        foreach ($names as $name) {
            $expression = $this->platform->isSqlite()
                ? '(user_name IS NULL OR user_name COLLATE BINARY <> %s)'
                : '(user_name IS NULL OR BINARY user_name <> %s)';
            $parts[] = $this->db->translate($expression, $name);
        }

        return implode(' AND ', $parts);
    }
}
