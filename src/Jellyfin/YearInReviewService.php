<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Cache\AtomicJsonFile;

/** Calendar years, independent of the rolling twelve months in Statistics. */
final class YearInReviewService
{
    private const CACHE_SCHEMA = 1;

    public function __construct(
        private ?PlayHistoryRepository $repository = null,
        private readonly ?JellyfinReadContext $source = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function cachedData(?string $year = null, ?string $viewer = null, ?\DateTimeImmutable $now = null, ?string $directory = null): array
    {
        $directory ??= CACHE_DIR . '/recap/' . ($this->source?->cacheKey() ?? 'default');

        return $this->data($year, $viewer, $now, $directory);
    }

    /** @return array<string, mixed> */
    public function data(?string $year = null, ?string $viewer = null, ?\DateTimeImmutable $now = null, ?string $directory = null): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $today = ($now ?? new \DateTimeImmutable())->setTimezone($zone)->setTime(0, 0);
        $repository = $this->source?->history() ?? $this->repository ?? new PlayHistoryRepository();
        $years = array_values(array_unique([$today->format('Y'), ...$repository->recordedYears($today->modify('+1 day'))]));
        $year = in_array($year, $years, true) ? $year : $years[0];
        $start = $today->setDate((int) $year, 1, 1);
        $until = min($today->modify('+1 day'), $start->modify('+1 year'));
        $first = $repository->firstStatisticsStartedAt();
        $viewers = ['' => 'All viewers'];
        foreach ($repository->users() as $name) {
            if ($name !== '') {
                $viewers[$name] = $name;
            }
        }
        $viewer = $viewer !== null && array_key_exists($viewer, $viewers) ? $viewer : '';
        $filters = new HistoryFilters(user: $viewer, range: 'custom', start: $start, end: $until);
        $summary = new RecapSummary(source: $this->source);
        $cache = null;
        $fingerprint = '';
        if ($directory !== null) {
            $fingerprint = hash('sha256', json_encode([
                self::CACHE_SCHEMA, $year, $viewer, $until->format('Y-m-d'), $zone->getName(),
                $repository->periodWatermark($start, $until), $this->source?->connection->revision,
                $repository->exclusions()->fingerprint(), $repository->themePlaybackExclusions()->fingerprint(),
                $repository->movieReplacements()->fingerprint(), $summary->excludedLibraries(), MinimumViewingTime::seconds(),
            ], JSON_THROW_ON_ERROR));
            $cache = new AtomicJsonFile($directory . '/year-' . $year . '-' . hash('sha256', $viewer) . '.json');
        }
        $entry = $cache?->read();
        if (($entry['fingerprint'] ?? null) === $fingerprint && is_array($entry['recap']['days'] ?? null)) {
            $recap = $entry['recap'];
        } else {
            $recap = $summary->build($repository->recapRows($filters), $start, $viewer, $zone, $until->modify('-1 day'));
            try {
                $cache?->write(['fingerprint' => $fingerprint, 'recap' => $recap]);
            } catch (\Throwable) {
                // A read-only cache must not prevent a recap.
            }
        }
        $recap['firstRecorded'] = $first?->format('Y-m-d');
        $recap['lateStart'] = $first !== null && $first->format('Y-m-d') > $start->format('Y-m-d');
        $recap['yearToDate'] = $year === $today->format('Y');

        return ['recap' => $recap, 'years' => $years, 'viewer' => $viewer, 'viewerOptions' => $viewers];
    }
}
