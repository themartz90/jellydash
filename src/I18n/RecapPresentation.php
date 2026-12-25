<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

final class RecapPresentation
{
    public function __construct(private Translator $translator)
    {
    }

    /** @param array<string, mixed> $recap @return array<string, mixed> */
    public function summary(array $recap, string $viewerName): array
    {
        $all = $this->translator->text('recap.all_viewers');
        $recap['scopeLabel'] = $viewerName === '' ? $all : $viewerName;
        $recap['watch'] = $this->translator->duration($recap['totalSeconds']);
        $recap['estimated'] = $this->translator->duration($recap['estimatedSeconds']);
        $recap['otherWatch'] = $this->translator->duration($recap['otherSeconds']);
        $recap['bestDuration'] = $this->translator->duration($recap['bestSeconds']);
        $recap['bestDay'] = $recap['bestDate'] === null ? null : $this->translator->calendarDate($recap['bestDate'], 'day_month');
        $notes = [];
        if ($recap['excludesRankedLibraries']) {
            $notes[] = $this->translator->text('recap.ranking_excluded');
        }
        if ($recap['unconfirmedRanking'] ?? false) {
            $notes[] = $this->translator->text('recap.ranking_unconfirmed');
        }
        if ($recap['hasOtherMedia']) {
            $notes[] = $this->translator->text('recap.ranking_other', ['duration' => $recap['otherWatch']]);
        }
        $recap['rankingNote'] = implode(' ', $notes);
        foreach (['movies', 'series', 'featured'] as $field) {
            foreach ($recap[$field] as &$title) {
                if ($title['missingTitle']) {
                    $title['title'] = $this->translator->text($title['type'] === 'Series' ? 'recap.unknown_series' : 'recap.untitled_movie');
                }
                // The cover and PNG can use the ranked title if artwork is missing.
                if (isset($title['poster']) && str_starts_with($title['poster'], '/api/image.php?')) {
                    $title['poster'] .= '&client_fallback=1';
                }
                $title['duration'] = $this->translator->duration($title['seconds']);
            }
            unset($title);
        }
        foreach ($recap['viewers'] as &$viewer) {
            if ($viewer['missingName']) {
                $viewer['name'] = $this->translator->text('recap.unknown_viewer');
                $viewer['initials'] = mb_strtoupper(mb_substr($viewer['name'], 0, 1));
            }
            $viewer['duration'] = $this->translator->duration($viewer['seconds']);
        }
        unset($viewer);

        $export = $recap['export'];
        $export['scope'] = $recap['scopeLabel'];
        $export['personal'] = $viewerName !== '';
        $export['watch'] = $recap['watch'];
        $export['estimated'] = $recap['hasEstimates'] ? $recap['estimated'] : null;
        foreach (['viewers' => 'viewers', 'titles' => 'featured'] as $output => $source) {
            foreach ($export[$output] as $i => $item) {
                $export[$output][$i] = array_replace($item, array_intersect_key($recap[$source][$i], $item));
            }
        }
        $recap['export'] = $export;
        return $recap;
    }
}
