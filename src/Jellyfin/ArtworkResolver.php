<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\Container;
use Mk\Framework\Database;

/** Reads saved artwork without contacting Jellyfin. */
final class ArtworkResolver
{
    private ArtworkRepository $artwork;
    private MovieReplacements $movies;
    private MovieIdentityRepository $movieIdentity;

    public function __construct(?Database $database = null, ?ArtworkRepository $artwork = null, ?MovieReplacements $movies = null)
    {
        $database ??= Container::db();
        $this->artwork = $artwork ?? new ArtworkRepository($database);
        $this->movies = $movies ?? new MovieReplacements($database, $this->artwork->scope);
        $this->movieIdentity = new MovieIdentityRepository($database, $this->artwork->scope);
    }

    public function blocked(): bool
    {
        $source = $this->artwork->source();
        $movies = $this->movieIdentity->state();
        return (int) $source['blocked'] !== 0 || !empty($movies['serverMismatch'])
            || ($source['server_id'] !== '' && !empty($movies['serverId']) && $source['server_id'] !== $movies['serverId']);
    }

    public function target(string $id, bool $series): ?string
    {
        if ($this->blocked()) {
            return null;
        }
        $item = $this->artwork->item($id);
        if ($series) {
            if ($item === null || $item['item_type'] !== 'Episode' || !is_string($item['poster_id'])) {
                return null;
            }
            $poster = $this->artwork->poster($item['poster_id']);
            $liveParent = (int) ($poster['presence'] ?? -1) === 1 && (int) ($poster['provider_conflict'] ?? 0) === 0
                && (int) ($poster['suppressed'] ?? 0) === 0
                && (in_array($item['evidence'], ['observed', 'manual'], true) || (int) $this->artwork->source()['legacy_confirmed'] !== 0);
            return $item['status'] === 'ready' || $liveParent ? $item['poster_id'] : null;
        }
        if ($item !== null && $item['evidence'] === 'manual' && is_string($item['poster_id'])) {
            return $item['poster_id'];
        }
        return $this->movies->resolve($id);
    }

    /** @return array<string, mixed>|null */
    public function image(string $id, bool $series, bool $direct = false, ?string $ifNoneMatch = null): ?array
    {
        $etagHeader = $ifNoneMatch !== null ? trim($ifNoneMatch) : '';
        if ($etagHeader !== '') {
            $meta = $this->imageMeta($id, $series, $direct);
            if ($meta !== null) {
                $sha256 = (string) ($meta['sha256'] ?? '');
                if ($sha256 !== '' && self::etagMatches($etagHeader, '"' . $sha256 . '"')) {
                    return [
                        'not_modified' => true,
                        'etag' => '"' . $sha256 . '"',
                        'sha256' => $sha256,
                        'content_type' => (string) ($meta['content_type'] ?? ''),
                    ];
                }
            }
        }

        return $this->resolveImage($id, $series, $direct, false);
    }

    /**
     * Resolve poster metadata (sha256, content_type) without loading any
     * MEDIUMBLOB body column from the database.
     *
     * @return array<string, mixed>|null
     */
    public function imageMeta(string $id, bool $series, bool $direct = false): ?array
    {
        return $this->resolveImage($id, $series, $direct, true);
    }

    public static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        $header = trim($ifNoneMatch);
        if ($header === '' || $etag === '') {
            return false;
        }
        if ($header === '*') {
            return true;
        }
        $normalizedTarget = str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }
            $normalizedCandidate = str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate;
            if ($normalizedCandidate === $normalizedTarget) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function resolveImage(string $id, bool $series, bool $direct, bool $metaOnly): ?array
    {
        $image = $this->resolveJellyfinImage($id, $series, $direct, $metaOnly);
        if ($image !== null || $direct || $this->blocked()) {
            return $image;
        }
        $binding = $this->artwork->externalBinding($id);
        $target = $this->target($id, $series);
        $item = $this->artwork->item($id);
        if ($item !== null && is_string($item['poster_id'])) {
            $rawPoster = $this->artwork->poster($item['poster_id']);
            if ((int) ($rawPoster['presence'] ?? -1) === 1 || (int) ($rawPoster['suppressed'] ?? 0) !== 0) {
                return null;
            }
        }
        if ($binding === null || (int) $binding['suppressed'] !== 0 || (int) $binding['presence'] !== 0
            || ($target !== null && ((int) ($this->artwork->poster($target)['presence'] ?? -1) === 1
                || (int) ($this->artwork->poster($target)['suppressed'] ?? 0) !== 0))) {
            return null;
        }
        $readExternal = $metaOnly ? $this->artwork->externalImageMeta(...) : $this->artwork->externalImage(...);
        $image = $readExternal($id);
        if ($image !== null || $series) {
            return $image;
        }
        // Resolve the current movie group on every read so Undo never leaves a borrowed alias.
        $members = $this->movies->historyMembers($id);
        sort($members, SORT_STRING);
        foreach (array_unique([$target ?? $id, ...$members]) as $member) {
            $image = $readExternal($member);
            if ($image !== null) {
                return $image;
            }
        }
        return null;
    }

    public function placeholder(string $id, string $unavailable = 'Poster unavailable'): string
    {
        $item = $this->blocked() ? null : $this->artwork->item($id);
        $title = $item === null ? $unavailable : (string) ($item['item_type'] === 'Episode' && $item['series_name'] !== '' ? $item['series_name'] : $item['title']);
        $title = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $title);
        $lineLength = 21;
        $title = mb_substr($title, 0, 100);
        $lines = $item === null ? self::placeholderLines($title, $lineLength) : mb_str_split($title, $lineLength);
        $text = '';
        foreach (array_slice($lines, 0, 4) as $index => $line) {
            $size = mb_strlen($line) > $lineLength ? ' textLength="252" lengthAdjust="spacingAndGlyphs"' : '';
            $text .= '<tspan x="150" dy="' . ($index === 0 ? '0' : '27') . '"' . $size . '>' . htmlspecialchars($line, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</tspan>';
        }
        $footer = $item === null ? '' : htmlspecialchars($unavailable, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        return '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="450" viewBox="0 0 300 450"><rect width="300" height="450" fill="#191522"/><text x="150" y="185" text-anchor="middle" font-family="sans-serif" font-size="21" fill="#ddd8e6">' . $text . '</text><text x="150" y="395" text-anchor="middle" font-family="sans-serif" font-size="14" fill="#aaa1b8">' . $footer . '</text></svg>';
    }

    /** @return list<string> */
    private static function placeholderLines(string $text, int $lineLength): array
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            if ($line === '') {
                $line = $word;
            } elseif (mb_strlen($line . ' ' . $word) <= $lineLength) {
                $line .= ' ' . $word;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** @return array<string, mixed>|null */
    public function jellyfinImage(string $id, bool $series, bool $direct = false): ?array
    {
        return $this->resolveJellyfinImage($id, $series, $direct, false);
    }

    /** @return array<string, mixed>|null */
    private function resolveJellyfinImage(string $id, bool $series, bool $direct, bool $metaOnly): ?array
    {
        if ($this->blocked()) {
            return null;
        }
        $readImage = $metaOnly ? $this->artwork->imageMeta(...) : $this->artwork->image(...);
        if ($direct) {
            return $readImage($id);
        }
        $item = $this->artwork->item($id);
        if ($item !== null && $item['evidence'] === 'manual' && is_string($item['poster_id'])) {
            $selected = $readImage($item['poster_id']);
            if ($selected !== null) {
                return $selected;
            }
        }
        $target = $this->target($id, $series);
        if ($target === null) {
            return null;
        }
        if ($series) {
            return $readImage($target);
        }
        if ((int) ($this->artwork->poster($target)['suppressed'] ?? 0) !== 0) {
            return null;
        }
        $canonical = $this->artwork->item($target);
        if ($canonical !== null && $canonical['evidence'] === 'manual' && is_string($canonical['poster_id'])) {
            $selected = $readImage($canonical['poster_id']);
            if ($selected !== null) {
                return $selected;
            }
        }
        $current = $readImage($target);
        if ($current !== null) {
            return $current;
        }
        $members = $this->movies->historyMembers($id);
        sort($members, SORT_STRING);
        foreach ($members as $member) {
            $overlay = $this->artwork->item($member);
            if ($overlay !== null && $overlay['evidence'] === 'manual' && is_string($overlay['poster_id'])) {
                $selected = $readImage($overlay['poster_id']);
                if ($selected !== null) {
                    return $selected;
                }
            }
        }
        foreach (array_unique([$id, ...$members]) as $member) {
            $image = $readImage($member);
            if ($image !== null) {
                return $image;
            }
        }
        return null;
    }
}
