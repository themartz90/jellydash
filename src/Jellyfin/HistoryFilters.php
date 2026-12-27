<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

final readonly class HistoryFilters
{
    /** @param list<string> $codecs
     * @param list<string> $reasons
     */
    public function __construct(
        public string $search = '',
        public string $user = '',
        public string $library = '',
        public string $client = '',
        public string $method = '',
        public string $range = '30',
        public int $limit = 100,
        public int $offset = 0,
        public ?\DateTimeImmutable $start = null,
        public ?\DateTimeImmutable $end = null,
        public string $mediaType = '',
        public string $mediaId = '',
        public string $mediaItemType = '',
        public string $mediaTitle = '',
        public string $mediaLibrary = '',
        public array $codecs = [],
        public array $reasons = [],
        public string $device = '',
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $range = self::queryString($query, 'range', '30');
        if (!in_array($range, ['7', '30', 'month', 'all', 'custom'], true)) {
            $range = '30';
        }

        $method = self::queryString($query, 'method');
        if (!in_array($method, [
            '', 'direct', 'direct-play', 'direct-stream', 'transcode',
            'transcode-audio', 'transcode-video', 'transcode-remux', 'transcode-unknown',
        ], true)) {
            $method = '';
        }

        $start = null;
        $end = null;
        if ($range === 'custom') {
            $candidateStart = self::queryDate($query, 'start');
            $candidateEnd = self::queryDate($query, 'end');
            if ($candidateStart !== null && $candidateEnd !== null && $candidateStart < $candidateEnd) {
                $start = $candidateStart;
                $end = $candidateEnd;
            } else {
                $range = '30';
            }
        }

        $mediaType = trim(self::queryString($query, 'media_type'));
        $mediaId = trim(self::queryString($query, 'media_id'));
        $mediaItemType = trim(self::queryString($query, 'media_item_type'));
        $mediaTitle = trim(self::queryString($query, 'media_title'));
        $mediaLibrary = trim(self::queryString($query, 'media_library'));
        if ($mediaType === 'item'
            && $mediaId !== ''
            && $mediaItemType !== ''
            && $mediaTitle !== ''
        ) {
            $mediaLibrary = '';
        } elseif ($mediaType === 'series' && $mediaTitle !== '' && $mediaLibrary !== '') {
            $mediaId = '';
            $mediaItemType = '';
        } else {
            $mediaType = '';
            $mediaId = '';
            $mediaItemType = '';
            $mediaTitle = '';
            $mediaLibrary = '';
        }

        return new self(
            search: trim(self::queryString($query, 'search')),
            user: self::queryString($query, 'user'),
            library: trim(self::queryString($query, 'library')),
            client: self::queryString($query, 'client'),
            method: $method,
            range: $range,
            start: $start,
            end: $end,
            mediaType: $mediaType,
            mediaId: $mediaId,
            mediaItemType: $mediaItemType,
            mediaTitle: $mediaTitle,
            mediaLibrary: $mediaLibrary,
            codecs: self::queryValues($query, 'codec'),
            reasons: self::queryValues($query, 'reason'),
            device: self::queryString($query, 'device'),
        );
    }

    public function hasMediaScope(): bool
    {
        return ($this->mediaType === 'item'
                && $this->mediaId !== ''
                && $this->mediaItemType !== ''
                && $this->mediaTitle !== ''
                && $this->mediaLibrary === '')
            || ($this->mediaType === 'series'
                && $this->mediaId === ''
                && $this->mediaItemType === ''
                && $this->mediaTitle !== ''
                && $this->mediaLibrary !== '');
    }

    public function hasExactPeriod(): bool
    {
        return $this->range === 'custom'
            && $this->start !== null
            && $this->end !== null
            && $this->start < $this->end;
    }

    public function rangeDays(): ?int
    {
        return match ($this->range) {
            '7' => 7,
            '30' => 30,
            default => null,
        };
    }

    /** @return array<string, string|list<string>> */
    public function queryParameters(): array
    {
        $metadata = array_filter(['codec' => $this->codecs, 'reason' => $this->reasons], static fn (array $values): bool => $values !== []);
        $media = $this->hasMediaScope() ? [
            'media_type' => $this->mediaType,
            'media_id' => $this->mediaId,
            'media_item_type' => $this->mediaItemType,
            'media_title' => $this->mediaTitle,
            'media_library' => $this->mediaLibrary,
        ] : [];

        if ($this->hasExactPeriod()) {
            return array_filter(array_merge([
                'search' => $this->search,
                'user' => $this->user,
                'library' => $this->library,
                'client' => $this->client,
                'device' => $this->device,
                'method' => $this->method,
            ], $media, $metadata, [
                'range' => 'custom',
                'start' => $this->start?->format('Y-m-d') ?? '',
                'end' => $this->end?->format('Y-m-d') ?? '',
            ]), static fn (string|array $value): bool => $value !== '');
        }

        return array_filter(array_merge([
            'search' => $this->search,
            'user' => $this->user,
            'library' => $this->library,
            'client' => $this->client,
            'device' => $this->device,
            'method' => $this->method,
        ], $media, $metadata, [
            'range' => $this->range !== '30' ? $this->range : '',
        ]), static fn (string|array $value): bool => $value !== '');
    }

    /** @param array<string, mixed> $query
     * @return list<string>
     */
    private static function queryValues(array $query, string $key): array
    {
        $values = $query[$key] ?? [];
        $values = is_array($values) ? $values : [$values];

        return array_values(array_unique(array_filter($values, static fn (mixed $value): bool => is_string($value) && trim($value) !== '')));
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function queryString(array $query, string $key, string $default = ''): string
    {
        $value = $query[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function queryDate(array $query, string $key): ?\DateTimeImmutable
    {
        $value = trim(self::queryString($query, $key));
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            return null;
        }

        return $date;
    }
}
