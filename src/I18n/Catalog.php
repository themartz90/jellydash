<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use InvalidArgumentException;
use RuntimeException;
use stdClass;

final class Catalog
{
    public const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;
    public const TOKEN = '/\{([a-z][a-z0-9_]*)\}/';

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $loaded = [];

    public function __construct(private string $root, public readonly LocaleRegistry $locales = new LocaleRegistry())
    {
    }

    public function path(string $locale, string $domain): string
    {
        if (!$this->locales->registered($locale) || !self::validDomain($domain)) {
            throw new InvalidArgumentException('Invalid catalog locale or domain.');
        }

        return $this->root . '/' . $locale . '/' . $domain . '.json';
    }

    /** @return list<string> */
    public function domains(string $locale): array
    {
        $pattern = dirname($this->path($locale, 'common')) . '/*.json';
        $domains = array_map(static fn (string $file): string => basename($file, '.json'), glob($pattern) ?: []);
        sort($domains, SORT_STRING);
        return $domains;
    }

    /** @return array<string, array<string, mixed>> */
    public function entries(string $locale, string $domain): array
    {
        $path = $this->path($locale, $domain);
        if (!array_key_exists($path, $this->loaded)) {
            $json = is_file($path) ? file_get_contents($path) : '[]';
            if ($json === false) {
                throw new RuntimeException('Cannot read ' . $locale . '/' . $domain . '.json.');
            }
            $this->loaded[$path] = self::decode($domain, $json);
        }

        return $this->loaded[$path];
    }

    public function invalidate(string $locale, string $domain): void
    {
        unset($this->loaded[$this->path($locale, $domain)]);
    }

    /** @return array<string, array<string, mixed>> */
    public static function decode(string $domain, string $json): array
    {
        $rows = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (!is_array($rows)) {
            throw new RuntimeException('Catalog must contain a JSON array.');
        }
        $entries = [];
        foreach ($rows as $row) {
            if (!$row instanceof stdClass || !is_string($row->key ?? null) || self::domainOf($row->key) !== $domain) {
                throw new RuntimeException('Invalid catalog message key for ' . $domain . '.');
            }
            if (isset($entries[$row->key])) {
                throw new RuntimeException('Duplicate message key ' . $row->key . '.');
            }
            $entries[$row->key] = get_object_vars($row);
        }

        return $entries;
    }

    public static function domainOf(string $key): ?string
    {
        return preg_match('/\A([a-z][a-z0-9_]*)\.[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*\z/', $key, $matches)
            ? $matches[1]
            : null;
    }

    /** @param array<string, mixed> $source */
    public static function fingerprint(array $source): string
    {
        $fields = array_intersect_key($source, array_flip(['params', 'plural', 'forms', 'text', 'note']));
        ksort($fields, SORT_STRING);
        foreach ($fields as $name => $value) {
            if (is_array($value) || $value instanceof stdClass) {
                $members = (array) $value;
                ksort($members, SORT_STRING);
                $fields[$name] = (object) $members;
            }
        }

        return 'sha256:' . hash('sha256', json_encode($fields, self::JSON_FLAGS));
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $source
     */
    public function problem(string $locale, array $entry, array $source, bool $requireSource = true): ?string
    {
        if ($locale === LocaleRegistry::DEFAULT_LOCALE) {
            if (array_diff(array_keys($entry), ['key', 'params', 'plural', 'text', 'forms', 'note']) !== []
                || (array_key_exists('note', $entry) && !is_string($entry['note']))) {
                return 'invalid English entry fields';
            }
        } elseif (array_diff(array_keys($entry), ['key', 'source', 'status', 'text', 'forms']) !== []
            || !in_array($entry['status'] ?? null, ['draft', 'reviewed'], true)
            || ($requireSource && (!is_string($entry['source'] ?? null)
                || preg_match('/\Asha256:[0-9a-f]{64}\z/', $entry['source']) !== 1))) {
            return 'invalid translation fields, source fingerprint or review status';
        }

        if (!(($source['params'] ?? null) instanceof stdClass)) {
            return 'params must be an object';
        }
        $params = (array) $source['params'];
        foreach ($params as $name => $type) {
            if (preg_match('/\A[a-z][a-z0-9_]*\z/', (string) $name) !== 1 || !in_array($type, ['text', 'number'], true)) {
                return 'invalid parameter name or type';
            }
        }

        if (array_key_exists('plural', $source)) {
            $selector = $source['plural'];
            if (!is_string($selector) || ($params[$selector] ?? null) !== 'number'
                || array_key_exists('text', $entry) || !(($entry['forms'] ?? null) instanceof stdClass)) {
                return 'a plural must select a number parameter and use forms';
            }
            $forms = (array) $entry['forms'];
            $categories = $this->locales->cardinals($locale);
            if (array_diff($categories, array_keys($forms)) !== [] || array_diff(array_keys($forms), $categories) !== []) {
                return 'expected plural forms ' . implode(', ', $categories);
            }
            $texts = array_values($forms);
        } else {
            if (array_key_exists('forms', $entry)) {
                return 'a nonplural must use one text string';
            }
            $texts = [$entry['text'] ?? null];
        }

        foreach ($texts as $text) {
            if (!is_string($text) || trim($text) === '') {
                return 'message text must be a nonempty string';
            }
            preg_match_all(self::TOKEN, $text, $matches);
            $remainder = preg_replace(self::TOKEN, '', $text);
            if (array_diff(array_keys($params), $matches[1]) !== [] || array_diff($matches[1], array_keys($params)) !== []
                || (is_string($remainder) && strpbrk($remainder, '{}') !== false)) {
                return 'message placeholders must match the declared parameters';
            }
        }

        return null;
    }

    private static function validDomain(string $domain): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]*\z/', $domain) === 1;
    }
}
