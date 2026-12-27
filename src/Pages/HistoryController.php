<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Authorization;
use Mk\Framework\Controller;
use Mk\Framework\I18n\LocalizedImageUrl;
use Mk\Framework\Jellyfin\CompletionThreshold;
use Mk\Framework\Jellyfin\HistoryFilters;
use Mk\Framework\Jellyfin\JellyfinConnectionException;
use Mk\Framework\Jellyfin\JellyfinLinks;
use Mk\Framework\Jellyfin\JellyfinRuntime;
use Mk\Framework\Jellyfin\JellyfinUserAvatars;
use Mk\Framework\Jellyfin\PlaybackReportingParser;
use Mk\Framework\Jellyfin\PlaybackStatisticsService;
use Mk\Framework\Jellyfin\PlaybackTimeline;
use Mk\Framework\Jellyfin\PlayHistoryRepository;
use Mk\Framework\Jellyfin\TranscodeReason;
use Mk\Framework\JellyfinReadWeb;
use Mk\Framework\Main;

final class HistoryController extends Controller
{
    private ?JellyfinReadWeb $server = null;
    private ?string $jellyfinBrowserBaseUrl = null;
    private ?string $jellyfinBoundServerId = null;
    private bool $jellyfinLinkResolved = false;

    public function handle(): void
    {
        try {
            $this->server = JellyfinReadWeb::resolve($_GET);
        } catch (JellyfinConnectionException) {
            http_response_code(404);
            $this->render('_404');
            return;
        }
        $filters = $this->filters();
        $repository = $this->server->source?->history() ?? new PlayHistoryRepository();
        if (isset($_GET['timeline'])) {
            $this->showTimeline($repository, $filters);
            return;
        }
        $aggregate = $repository->historyAggregate($filters);
        $totalFiltered = $aggregate['plays'];
        $page = $this->currentPage($totalFiltered, $filters->limit);
        $filters = new HistoryFilters(
            search: $filters->search,
            user: $filters->user,
            library: $filters->library,
            client: $filters->client,
            method: $filters->method,
            range: $filters->range,
            limit: $filters->limit,
            offset: ($page - 1) * $filters->limit,
            start: $filters->start,
            end: $filters->end,
            mediaType: $filters->mediaType,
            mediaId: $filters->mediaId,
            mediaItemType: $filters->mediaItemType,
            mediaTitle: $filters->mediaTitle,
            mediaLibrary: $filters->mediaLibrary,
            codecs: $filters->codecs,
            reasons: $filters->reasons,
            device: $filters->device,
        );
        $rows = $repository->historyRows($filters);
        $pages = max(1, (int) ceil($totalFiltered / max(1, $filters->limit)));
        $summary = $this->summary($rows, $aggregate, $repository->totalRows(), $filters->offset);
        $summary['transcoded_pct'] = $this->view->translator()->percent((int) $summary['transcoded_pct']);

        $this->render('history/index', [
            'layout' => $this->layout([
                'title' => 'History',
                'title_key' => 'history.title',
                'page' => 'history',
            ]),
            'groups' => $this->groups($rows, $filters),
            'actions' => $this->historyActions($filters),
            'can_delete_history' => (new Authorization())->can(Authorization::CAPABILITY_MANAGE_GLOBAL),
            'history_delete_url' => $this->sourcePath('/api/history-delete.php'),
            'summary' => $summary,
            'pager' => $this->pager($page, $pages, $filters),
            'users' => $repository->users(),
            'libraries' => $repository->libraries(),
            'clients' => $repository->clients(),
            'filters' => [
                'search' => $filters->search,
                'user' => $filters->user,
                'library' => $filters->library,
                'client' => $filters->client,
                'device' => $filters->device,
                'method' => $filters->method,
                'range' => $filters->range,
                'is_exact' => $filters->hasExactPeriod(),
                'period_label' => $this->periodLabel($filters),
                'start' => $filters->start?->format('Y-m-d') ?? '',
                'end' => $filters->end?->format('Y-m-d') ?? '',
                'end_inclusive' => $filters->end?->modify('-1 day')->format('Y-m-d') ?? '',
                'has_media' => $filters->hasMediaScope(),
                'media_type' => $filters->mediaType,
                'media_id' => $filters->mediaId,
                'media_item_type' => $filters->mediaItemType,
                'media_title' => $filters->mediaTitle,
                'media_library' => $filters->mediaLibrary,
                'media_clear_url' => $this->mediaClearUrl($filters),
                'metadata_scopes' => $this->metadataScopes($filters),
                'active_chips' => $this->activeChips($filters),
            ],
        ] + $this->server->viewData($this->view->translator(), '/history'));
    }

    /** @return array{export: string, query: string, history: string, scope: string} */
    private function historyActions(HistoryFilters $filters): array
    {
        $auth = new Authorization();
        $account = $auth->user();
        $connection = $this->server->source->connection ?? JellyfinRuntime::connection();
        $scope = [
            $connection->id, $connection->storageScope,
            $account['id'] ?? null, $account['username'] ?? null,
        ];
        $query = http_build_query($filters->queryParameters() + ['range' => $filters->range], '', '&', PHP_QUERY_RFC3986);

        return [
            'history' => $this->sourcePath('/history'),
            'query' => $query,
            'scope' => hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR)),
            'export' => $auth->can(Authorization::CAPABILITY_MANAGE_GLOBAL)
                ? $this->sourcePath('/api/history-export.php?' . $query)
                : '',
        ];
    }

    private function timelineUrl(HistoryFilters $filters, int $id, int $fromPage, int $step = 0): string
    {
        $query = $filters->queryParameters();
        if ($fromPage > 1) {
            $query['p'] = (string) $fromPage;
        }
        $query['timeline'] = (string) $id;
        if ($step > 0) {
            $query['step'] = (string) $step;
        }

        return $this->queryUrl($query) . ($step === 0 ? '#selected-play' : '');
    }

    private function showTimeline(PlayHistoryRepository $repository, HistoryFilters $filters): void
    {
        $id = (int) filter_var($_GET['timeline'] ?? null, FILTER_VALIDATE_INT);
        $step = (int) filter_var($_GET['step'] ?? null, FILTER_VALIDATE_INT);
        $sourcePage = max(1, (int) filter_var($_GET['p'] ?? null, FILTER_VALIDATE_INT));
        $result = $repository->playbackTimeline($id, $step);
        if ($result === null || $this->server === null) {
            http_response_code(404);
            $this->render('_404');
            return;
        }

        $translator = $this->view->translator();
        $page = $result['page'];
        $pages = $result['pages'];
        $this->render('history/timeline', [
            'layout' => $this->layout([
                'title' => 'Playback timeline',
                'title_key' => 'history.timeline',
                'page' => 'history',
                'hide_footer' => true,
            ]),
            'timeline' => (new PlaybackTimeline($translator))->present($result),
            'back' => $this->historyUrl($filters, $sourcePage) . '#play-' . $id,
            'pager' => [
                'page' => $page,
                'pages' => $pages,
                'prev_url' => $page > 1 ? $this->timelineUrl($filters, $id, $sourcePage, $page - 1) : '',
                'next_url' => $page < $pages ? $this->timelineUrl($filters, $id, $sourcePage, $page + 1) : '',
            ],
        ] + $this->server->viewData($translator, '/history'));
    }

    private function filters(): HistoryFilters
    {
        return HistoryFilters::fromQuery($_GET);
    }

    private function currentPage(int $total, int $perPage): int
    {
        $page = (int) (Main::captureGetString('p') ?? '1');
        if ($page < 1) {
            $page = 1;
        }

        $pages = max(1, (int) ceil($total / max(1, $perPage)));

        return min($page, $pages);
    }

    /**
     * @return array<string, mixed>
     */
    private function pager(int $page, int $pages, HistoryFilters $filters): array
    {
        return [
            'page' => $page,
            'pages' => $pages,
            'prev_url' => $page > 1 ? $this->historyUrl($filters, $page - 1) : '',
            'next_url' => $page < $pages ? $this->historyUrl($filters, $page + 1) : '',
        ];
    }

    private function historyUrl(HistoryFilters $filters, int $page): string
    {
        $query = $filters->queryParameters();

        if ($page > 1) {
            $query['p'] = (string) $page;
        }

        return $this->sourcePath('/history' . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    private function mediaClearUrl(HistoryFilters $filters): string
    {
        $query = $filters->queryParameters();
        unset(
            $query['media_type'],
            $query['media_id'],
            $query['media_item_type'],
            $query['media_title'],
            $query['media_library'],
        );

        return $this->sourcePath('/history' . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    /** @return list<array{key: string, label: string, label_key: string, values: list<string>, clear_url: string}> */
    private function metadataScopes(HistoryFilters $filters): array
    {
        $scopes = [];
        foreach (['codec' => ['Source video codec', $filters->codecs], 'reason' => ['Transcoding reason', $filters->reasons]] as $key => [$label, $values]) {
            if ($values === []) {
                continue;
            }
            $query = $filters->queryParameters();
            unset($query[$key]);
            $scopes[] = [
                'key' => $key, 'label' => $label, 'values' => $values,
                'display' => $key === 'reason' ? array_values(array_unique(array_map(
                    fn (string $value): string => TranscodeReason::display($value, $this->view->translator()),
                    $values,
                ))) : $values,
                'label_key' => 'history.scope_' . $key,
                'clear_url' => $this->sourcePath('/history' . ($query === [] ? '' : '?' . http_build_query($query))),
            ];
        }

        return $scopes;
    }

    /** @return list<array{key: string, label_key: string, value: string, clear_url: string}> */
    private function activeChips(HistoryFilters $filters): array
    {
        $chips = [];
        $translator = $this->view->translator();

        if ($filters->search !== '') {
            $query = $filters->queryParameters();
            unset($query['search']);
            $chips[] = [
                'key' => 'search',
                'label_key' => 'history.search',
                'value' => $filters->search,
                'clear_url' => $this->queryUrl($query),
            ];
        }
        if ($filters->user !== '') {
            $query = $filters->queryParameters();
            unset($query['user']);
            $chips[] = [
                'key' => 'user',
                'label_key' => 'history.user',
                'value' => $filters->user,
                'clear_url' => $this->queryUrl($query),
            ];
        }
        if ($filters->library !== '') {
            $query = $filters->queryParameters();
            unset($query['library']);
            $chips[] = [
                'key' => 'library',
                'label_key' => 'history.library',
                'value' => $filters->library,
                'clear_url' => $this->queryUrl($query),
            ];
        }
        if ($filters->client !== '') {
            $query = $filters->queryParameters();
            unset($query['client']);
            $chips[] = [
                'key' => 'client',
                'label_key' => 'history.client',
                'value' => $filters->client === 'Unknown client' ? $translator->text('playback.unknown_client') : $filters->client,
                'clear_url' => $this->queryUrl($query),
            ];
        }
        if ($filters->device !== '') {
            $query = $filters->queryParameters();
            unset($query['device']);
            $chips[] = [
                'key' => 'device',
                'label_key' => 'history.device',
                'value' => $filters->device,
                'clear_url' => $this->queryUrl($query),
            ];
        }
        if ($filters->method !== '') {
            $query = $filters->queryParameters();
            unset($query['method']);
            $methodKey = match ($filters->method) {
                'direct' => 'history.direct',
                'direct-play' => 'history.direct_play',
                'direct-stream' => 'history.direct_stream',
                'transcode' => 'history.transcode',
                'transcode-video' => 'statistics.conversion_video',
                'transcode-audio' => 'statistics.conversion_audio',
                'transcode-remux' => 'statistics.conversion_remux',
                'transcode-unknown' => 'statistics.conversion_unknown',
                default => 'history.method',
            };
            $chips[] = [
                'key' => 'method',
                'label_key' => 'history.method',
                'value' => $translator->text($methodKey),
                'clear_url' => $this->queryUrl($query),
            ];
        }
        if ($filters->hasExactPeriod()) {
            $query = $filters->queryParameters();
            unset($query['range'], $query['start'], $query['end']);
            $chips[] = [
                'key' => 'range',
                'label_key' => 'history.range',
                'value' => $this->periodLabel($filters),
                'clear_url' => $this->queryUrl($query),
            ];
        } elseif ($filters->range !== '30') {
            $query = $filters->queryParameters();
            unset($query['range']);
            $chips[] = [
                'key' => 'range',
                'label_key' => 'history.range',
                'value' => $translator->text(match ($filters->range) {
                    '7' => 'history.last_7_days',
                    'month' => 'history.this_month',
                    default => 'history.all_time',
                }),
                'clear_url' => $this->queryUrl($query),
            ];
        }

        return $chips;
    }

    /** @param array<string, string|list<string>> $query */
    private function queryUrl(array $query): string
    {
        return $this->sourcePath('/history' . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    private function periodLabel(HistoryFilters $filters): string
    {
        if (!$filters->hasExactPeriod()) {
            return '';
        }

        $start = $filters->start;
        $inclusiveEnd = $filters->end?->modify('-1 day');
        if ($start === null || $inclusiveEnd === null) {
            return '';
        }
        $translator = $this->view->translator();
        if ($translator->locale !== 'en') {
            $fromLabel = $translator->calendarDate($start->format('Y-m-d'), 'medium');
            $toLabel = $translator->calendarDate($inclusiveEnd->format('Y-m-d'), 'medium');
            return $fromLabel === $toLabel ? $fromLabel : $fromLabel . ' - ' . $toLabel;
        }

        if ($start->format('Y-m-d') === $inclusiveEnd->format('Y-m-d')) {
            return $start->format('M j, Y');
        }

        if ($start->format('Y') !== $inclusiveEnd->format('Y')) {
            return $start->format('M j, Y') . ' - ' . $inclusiveEnd->format('M j, Y');
        }

        if ($start->format('m') === $inclusiveEnd->format('m')) {
            return $start->format('M j') . ' - ' . $inclusiveEnd->format('j, Y');
        }

        return $start->format('M j') . ' - ' . $inclusiveEnd->format('M j, Y');
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @return array<int, array<string, mixed>>
     */
    private function groups(array $rows, ?HistoryFilters $filters = null): array
    {
        $avatars = new JellyfinUserAvatars($this->server?->source);
        $groups = [];
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');

        foreach ($rows as $row) {
            $rowData = $row->toArray();
            $watchDuration = $rowData['watch_duration_sec'] ?? null;
            $startedAt = new \DateTimeImmutable((string) $row['started_at']);
            $dayKey = $startedAt->format('Y-m-d');

            if (!isset($groups[$dayKey])) {
                $groups[$dayKey] = [
                    'label' => match ($dayKey) {
                        $today => 'Today',
                        $yesterday => 'Yesterday',
                        default => $startedAt->format('l, M j'),
                    },
                    'dateSub' => $startedAt->format('l, M j'),
                    'day' => $dayKey,
                    'relativeDay' => match ($dayKey) {
                        $today => 'playback.recent_today',
                        $yesterday => 'playback.recent_yesterday',
                        default => null,
                    },
                    'summary' => '',
                    'plays' => [],
                    'watch_sec' => 0,
                    'estimated' => false,
                ];
            }

            $play = $this->rowView($row, $startedAt, $avatars, $filters);
            $play['poster'] = LocalizedImageUrl::pinBackground($play['poster'], $this->view->translator()->locale);
            $groups[$dayKey]['watch_sec'] += (int) ($watchDuration ?? $row['watched_sec']);
            $groups[$dayKey]['estimated'] = $groups[$dayKey]['estimated'] || $watchDuration === null;
            $groups[$dayKey]['plays'][] = $play;
        }

        foreach ($groups as &$group) {
            $count = count($group['plays']);
            $group['summary'] = $count . ($count === 1 ? ' play - ' : ' plays - ')
                . $this->durationLabel((int) $group['watch_sec'])
                . ($group['estimated'] ? ' estimated' : '');
        }
        unset($group);

        return array_values($groups);
    }

    /**
     * @return array<string, mixed>
     */
    private function rowView(\Dibi\Row $row, \DateTimeImmutable $startedAt, JellyfinUserAvatars $avatars, ?HistoryFilters $filters = null): array
    {
        $rowData = $row->toArray();
        $itemType = (string) $row['item_type'];
        $isTranscode = (string) $row['play_method'] === 'Transcode';
        $watchedSec = (int) $row['watched_sec'];
        $watchDuration = $rowData['watch_duration_sec'] ?? null;
        $viewingSec = (int) ($watchDuration ?? $watchedSec);
        $runtimeSec = (int) $row['runtime_sec'];
        $completion = $runtimeSec > 0 ? min(100, (int) round(($watchedSec / $runtimeSec) * 100)) : 0;
        $positionKnown = $runtimeSec > 0 && !str_starts_with((string) ($row['session_key'] ?? ''), PlaybackReportingParser::SESSION_PREFIX);
        $completionThreshold = CompletionThreshold::percent();
        $positionFinished = $positionKnown && CompletionThreshold::reached($watchedSec, $runtimeSec, $completionThreshold);
        $seriesName = trim((string) ($row['series_name'] ?? ''));
        $itemName = trim((string) ($row['item_name'] ?? ''));
        $itemNameMissing = $itemName === '';
        if ($itemNameMissing) {
            $itemName = 'Unknown title';
        }
        $user = (string) ($row['user_name'] ?? '');
        $userMissing = trim($user) === '';
        if ($userMissing) {
            $user = 'Unknown user';
        }
        $userId = (string) ($row['user_id'] ?? '');
        $library = trim((string) ($row['library'] ?? ''));
        $client = (string) ($row['client'] ?? '');
        $device = (string) ($row['device'] ?? '');
        $resolvedItemId = (string) ($rowData['resolved_item_id'] ?? $rowData['item_id'] ?? '');
        $title = $itemType === 'Episode' && $seriesName !== '' ? $seriesName : $itemName;
        $titleMissing = $itemNameMissing && !($itemType === 'Episode' && $seriesName !== '');
        $rowId = isset($rowData['id']) && is_numeric($rowData['id']) ? (int) $rowData['id'] : 0;
        $detailId = 'history-detail-' . ($rowId > 0
            ? (string) $rowId
            : substr(hash('sha256', implode("\0", [$startedAt->format('c'), $resolvedItemId, $user, $client, $device])), 0, 10));

        return [
            'detailId' => $detailId,
            'rowId' => $rowId,
            'timeline' => $filters !== null && PlaybackTimeline::available($rowData)
                ? $this->timelineUrl($filters, $rowId, 1 + intdiv($filters->offset, max(1, $filters->limit)))
                : '',
            'time' => $startedAt->format('H:i'),
            'user' => $user,
            'initials' => $this->initials($user),
            'avatarBg' => $this->avatarBg($userId !== '' ? $userId : $user),
            'avatarUrl' => $avatars->url($userId) ?? '',
            'title' => $title,
            'titleMissing' => $titleMissing,
            'userMissing' => $userMissing,
            'itemType' => $itemType,
            'sub' => $this->itemDetail($itemType, (string) ($row['season_ep'] ?? ''), $itemNameMissing ? '' : $itemName),
            'library' => $library,
            'methodLabel' => $isTranscode ? 'Transcoding' : 'Direct',
            'isTranscode' => $isTranscode,
            'isDirect' => !$isTranscode,
            'client' => $client,
            'device' => $device,
            'watchedLabel' => $this->durationLabel($viewingSec) . ($watchDuration === null ? ' estimated' : ''),
            'watchSeconds' => $viewingSec,
            'watchEstimated' => $watchDuration === null,
            'completionPct' => $completion,
            'completionThreshold' => $completionThreshold,
            'positionKnown' => $positionKnown,
            'finishedLabel' => $positionFinished ? 'Reached ' . $completionThreshold . '% of runtime' : 'Marked complete',
            'positionFinished' => $positionFinished,
            'finished' => (bool) $row['is_finished'] || $positionFinished,
            'poster' => $this->poster($resolvedItemId, $itemType),
            'filterUrls' => $this->rowFilterUrls(
                $filters,
                $userMissing ? '' : $user,
                $library,
                $client,
                $titleMissing ? '' : $title,
                $itemType,
                $seriesName,
                $resolvedItemId,
            ),
            'details' => $this->rowDetails($rowData, $startedAt, $isTranscode, $runtimeSec, $resolvedItemId, $itemType),
        ];
    }

    /**
     * @return array{user: string, library: string, title: string, client: string}
     */
    private function rowFilterUrls(
        ?HistoryFilters $filters,
        string $user,
        string $library,
        string $client,
        string $title,
        string $itemType,
        string $seriesName,
        string $itemId,
    ): array {
        $base = $filters?->queryParameters() ?? [];

        $userUrl = '';
        if ($user !== '') {
            $query = $base;
            $query['user'] = $user;
            $userUrl = $this->queryUrl($query);
        }

        $libraryUrl = '';
        if ($library !== '') {
            $query = $base;
            $query['library'] = $library;
            $libraryUrl = $this->queryUrl($query);
        }

        $clientUrl = '';
        if (trim($client) !== '') {
            $query = $base;
            $query['client'] = $client;
            $clientUrl = $this->queryUrl($query);
        }

        $titleUrl = '';
        if ($title !== '') {
            $query = $base;
            unset($query['search'], $query['media_type'], $query['media_id'], $query['media_item_type'], $query['media_title'], $query['media_library']);
            if ($itemType === 'Episode' && $seriesName !== '' && $library !== '') {
                $query['media_type'] = 'series';
                $query['media_title'] = $seriesName;
                $query['media_library'] = $library;
            } elseif ($itemId !== '' && $itemType !== '') {
                $query['media_type'] = 'item';
                $query['media_id'] = $itemId;
                $query['media_item_type'] = $itemType;
                $query['media_title'] = $title;
            } else {
                $query['search'] = $title;
            }
            $titleUrl = $this->queryUrl($query);
        }

        return [
            'user' => $userUrl,
            'library' => $libraryUrl,
            'title' => $titleUrl,
            'client' => $clientUrl,
        ];
    }

    /**
     * @param array<string, mixed> $rowData
     * @return array<string, mixed>
     */
    private function rowDetails(
        array $rowData,
        \DateTimeImmutable $startedAt,
        bool $isTranscode,
        int $runtimeSec,
        string $resolvedItemId,
        string $itemType,
    ): array {
        $endedTime = '';
        $rawEnded = trim((string) ($rowData['ended_at'] ?? ''));
        if ($rawEnded !== '') {
            try {
                $endedAt = new \DateTimeImmutable($rawEnded);
                $endedTime = $endedAt->format('H:i');
            } catch (\Throwable) {
                $endedTime = '';
            }
        }

        $sourceVideo = trim((string) ($rowData['source_video_codec'] ?? ''));
        $targetVideo = trim((string) ($rowData['target_video_codec'] ?? ''));
        $sourceAudio = trim((string) ($rowData['source_audio_codec'] ?? ''));
        $targetAudio = trim((string) ($rowData['target_audio_codec'] ?? ''));
        $sourceContainer = trim((string) ($rowData['source_container'] ?? ''));
        $targetContainer = trim((string) ($rowData['target_container'] ?? ''));
        $isVideoDirect = array_key_exists('is_video_direct', $rowData) && $rowData['is_video_direct'] !== null
            ? (bool) $rowData['is_video_direct']
            : null;
        $isAudioDirect = array_key_exists('is_audio_direct', $rowData) && $rowData['is_audio_direct'] !== null
            ? (bool) $rowData['is_audio_direct']
            : true;

        $videoPath = $this->mediaPath($sourceVideo, $targetVideo, $isTranscode && $isVideoDirect === false);
        $audioPath = $this->mediaPath($sourceAudio, $targetAudio, $isTranscode && $isAudioDirect === false);
        $containerPath = $this->mediaPath($sourceContainer, $targetContainer, $isTranscode);

        $reasons = [];
        $rawReasons = json_decode((string) ($rowData['transcode_reasons'] ?? ''), true);
        if (is_array($rawReasons)) {
            foreach ($rawReasons as $reason) {
                if (is_string($reason) && trim($reason) !== '') {
                    $reasons[] = TranscodeReason::display($reason, $this->view->translator());
                }
            }
        }

        $methodDetail = trim((string) ($rowData['play_method_detail'] ?? ''));
        if ($isTranscode && $methodDetail === 'Video Transcode' && $isVideoDirect === null
            && str_starts_with((string) ($rowData['session_key'] ?? ''), PlaybackReportingParser::SESSION_PREFIX)) {
            $methodDetail = 'Transcoding';
        }
        if ($methodDetail === '') {
            $methodDetail = match ((string) ($rowData['play_method'] ?? '')) {
                'DirectPlay' => 'Direct Play',
                'DirectStream' => 'Direct Stream',
                'Transcode' => 'Transcoding',
                default => '',
            };
        }

        $jellyfinUrl = '';
        if ($itemType !== 'TvChannel' && $resolvedItemId !== '') {
            $jellyfinUrl = $this->jellyfinItemUrl($resolvedItemId);
        }

        return [
            'startedTime' => $startedAt->format('H:i'),
            'endedTime' => $endedTime,
            'runtimeSeconds' => $runtimeSec,
            'runtimeLabel' => $runtimeSec > 0 ? $this->durationLabel($runtimeSec) : '',
            'methodDetail' => match ($methodDetail) {
                'Transcoding' => $this->view->translator()->text('playback.transcoding'),
                'Video Transcode' => $this->view->translator()->text('playback.video_transcode'),
                'Audio Transcode' => $this->view->translator()->text('playback.audio_transcode'),
                'Direct Play' => $this->view->translator()->text('playback.direct_play'),
                'Direct Stream' => $this->view->translator()->text('playback.direct_stream'),
                'Remux' => $this->view->translator()->text('playback.remux'),
                default => $methodDetail,
            },
            'videoPath' => $videoPath,
            'audioPath' => $audioPath,
            'containerPath' => $containerPath,
            'transcodeReasons' => array_values(array_unique($reasons)),
            'jellyfinUrl' => $jellyfinUrl,
        ];
    }

    private function mediaPath(string $source, string $target, bool $showTarget): string
    {
        if ($showTarget && $target !== '' && strcasecmp($target, $source) !== 0) {
            return $source !== '' ? $source . ' → ' . $target : $target;
        }

        return $source !== '' ? $source : $target;
    }

    private function jellyfinItemUrl(string $itemId): string
    {
        if (!$this->jellyfinLinkResolved) {
            $this->jellyfinLinkResolved = true;
            try {
                $connection = $this->server?->source !== null
                    ? $this->server->source->connection
                    : JellyfinRuntime::connection();
                $this->jellyfinBrowserBaseUrl = $connection->browserBaseUrl();
                $this->jellyfinBoundServerId = $connection->boundServerId;
            } catch (\Throwable) {
                $this->jellyfinBrowserBaseUrl = null;
                $this->jellyfinBoundServerId = null;
            }
        }

        if ($this->jellyfinBrowserBaseUrl === null || $this->jellyfinBoundServerId === null) {
            return '';
        }

        return JellyfinLinks::itemDetails($this->jellyfinBrowserBaseUrl, $itemId, $this->jellyfinBoundServerId) ?? '';
    }

    private function itemDetail(string $itemType, string $seasonEp, string $itemName): string
    {
        if ($itemType === 'Episode') {
            return trim($seasonEp . ' - ' . $itemName, ' -');
        }

        return match ($itemType) {
            'Movie' => 'Movie',
            'TvChannel' => 'Live TV',
            'MusicVideo' => 'Music video',
            'Audio' => 'Audio',
            default => $itemType !== '' ? $itemType : 'Video',
        };
    }

    /**
     * @param array<int, \Dibi\Row> $rows
     * @param array{plays: int, unique_users: int, watch_sec: int, estimated_plays: int, transcodes: int} $aggregate
     * @return array<string, mixed>
     */
    private function summary(array $rows, array $aggregate, int $totalRows, int $offset): array
    {
        $shown = count($rows);
        $totalFiltered = $aggregate['plays'];

        return [
            'shown' => $shown,
            'from' => $shown === 0 ? 0 : $offset + 1,
            'to' => $offset + $shown,
            'total' => $totalRows,
            'filtered_total' => $totalFiltered,
            'unique_users' => $aggregate['unique_users'],
            'watch_time' => $this->durationLabel($aggregate['watch_sec']),
            'watch_seconds' => $aggregate['watch_sec'],
            'watch_time_estimated' => $aggregate['estimated_plays'] > 0,
            'transcoded_pct' => PlaybackStatisticsService::standalonePercentage(
                $aggregate['transcodes'],
                $totalFiltered,
            ) . '%',
        ];
    }

    private function durationLabel(int $seconds): string
    {
        return PlaybackStatisticsService::formatDuration($seconds);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = '';

        foreach ($parts as $part) {
            if ($part !== '') {
                $letters .= mb_strtoupper(mb_substr($part, 0, 1));
            }
        }

        return mb_substr($letters !== '' ? $letters : 'U', 0, 2);
    }

    private function avatarBg(string $seed): string
    {
        $gradients = [
            'linear-gradient(135deg,#7c5cff,#b06bff)',
            'linear-gradient(135deg,#f0913a,#f7b955)',
            'linear-gradient(135deg,#1fb6a6,#34d8a6)',
            'linear-gradient(135deg,#3b9eff,#6f7bff)',
        ];

        return $gradients[abs(crc32($seed)) % count($gradients)];
    }

    /**
     * Real Jellyfin poster art layered over a colored gradient, so the gradient
     * shows through while the image loads (or if the item has no artwork).
     */
    private function poster(string $itemId, string $itemType): string
    {
        $gradient = $this->posterGradient($itemId);

        if ($itemId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $itemId)) {
            return $gradient;
        }

        // Episodes resolve to their series poster; movies use their own poster.
        $url = '/api/image.php?item=' . rawurlencode($itemId) . '&type=Primary&maxWidth=240&retained=1';
        if ($itemType === 'Episode') {
            $url .= '&kind=series';
        }

        return 'url("' . $this->sourcePath($url) . '"), ' . $gradient;
    }

    private function sourcePath(string $path): string
    {
        return $this->server?->path($path) ?? $path;
    }

    private function posterGradient(string $seed): string
    {
        $gradients = [
            'linear-gradient(145deg,#7a4a1e,#160d07)',
            'linear-gradient(145deg,#1f4a5c,#0a141c)',
            'linear-gradient(145deg,#233d5d,#090d18)',
            'linear-gradient(145deg,#69411f,#100b0c)',
            'linear-gradient(145deg,#375449,#091411)',
        ];

        return $gradients[abs(crc32($seed)) % count($gradients)];
    }
}
