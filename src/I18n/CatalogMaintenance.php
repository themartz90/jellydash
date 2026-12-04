<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class CatalogMaintenance
{
    public function __construct(private Catalog $catalog, private string $lockDirectory)
    {
    }

    /** @return array{passed: bool, lines: list<string>} */
    public function check(?string $complete = null, ?string $reviewedOnly = null, bool $completeAll = false): array
    {
        foreach ([$complete, $reviewedOnly] as $locale) {
            if ($locale !== null) {
                $this->requireTranslationLocale($locale);
            }
        }

        $passed = true;
        $lines = [];
        $entries = [];
        $source = [];
        foreach ($this->catalog->locales->ids() as $locale) {
            foreach ($this->catalog->domains($locale) as $domain) {
                try {
                    $entries[$locale][$domain] = $this->catalog->entries($locale, $domain);
                } catch (RuntimeException|InvalidArgumentException|JsonException $error) {
                    $lines[] = $locale . '/' . $domain . ': invalid catalog, ' . $error->getMessage();
                    $passed = false;
                }
            }
        }
        foreach ($entries['en'] ?? [] as $domain => $rows) {
            ksort($rows, SORT_STRING);
            foreach ($rows as $key => $row) {
                $problem = $this->catalog->problem('en', $row, $row);
                if ($problem !== null) {
                    $lines[] = 'en/' . $domain . '/' . $key . ': invalid, ' . $problem;
                    $passed = false;
                    continue;
                }
                $source[$domain][$key] = $row;
            }
        }
        $total = array_sum(array_map('count', $source));
        if ($total === 0) {
            $lines[] = 'en: no valid source messages';
            $passed = false;
        }

        $translationLocales = array_diff($this->catalog->locales->ids(), ['en']);
        sort($translationLocales, SORT_STRING);
        foreach ($translationLocales as $locale) {
            $requireCoverage = $completeAll || $locale === $complete || $locale === $reviewedOnly;
            $translated = $reviewed = 0;
            $localized = $entries[$locale] ?? [];
            $domains = array_unique([...array_keys($source), ...array_keys($localized)]);
            sort($domains, SORT_STRING);
            foreach ($domains as $domain) {
                $english = $source[$domain] ?? [];
                $translations = $localized[$domain] ?? [];
                $keys = array_unique([...array_keys($english), ...array_keys($translations)]);
                sort($keys, SORT_STRING);
                foreach ($keys as $key) {
                    $prefix = $locale . '/' . $domain . '/' . $key . ': ';
                    $row = $translations[$key] ?? null;
                    $original = $english[$key] ?? null;
                    if ($row === null || $original === null) {
                        $lines[] = $prefix . ($row === null ? 'missing' : 'obsolete');
                        $passed = $passed && !$requireCoverage;
                        continue;
                    }

                    $problem = $this->catalog->problem($locale, $row, $original);
                    $expected = Catalog::fingerprint($original);
                    $fingerprint = $row['source'] ?? null;
                    $stale = is_string($fingerprint) && preg_match('/\Asha256:[0-9a-f]{64}\z/', $fingerprint) === 1
                        && $fingerprint !== $expected;
                    if ($stale) {
                        $lines[] = $prefix . 'source-changed, have ' . $fingerprint . ', expected ' . $expected
                            . ($problem === null ? '' : ' (' . $problem . ')');
                        $passed = $passed && !$requireCoverage;
                    } elseif ($problem !== null) {
                        $lines[] = $prefix . 'invalid, ' . $problem;
                        $passed = false;
                    } else {
                        ++$translated;
                        if ($row['status'] === 'reviewed') {
                            ++$reviewed;
                        } else {
                            $lines[] = $prefix . 'draft';
                            $passed = $passed && $locale !== $reviewedOnly;
                        }
                    }
                }
            }
            $lines[] = sprintf('%s: %d/%d translated, %d/%d human-reviewed', $locale, $translated, $total, $reviewed, $total);
        }

        return ['passed' => $passed, 'lines' => $lines];
    }

    public function stamp(string $locale, string $key): string
    {
        $this->requireTranslationLocale($locale);
        $domain = Catalog::domainOf($key);
        if ($domain === null) {
            throw new InvalidArgumentException('Expected an exact catalog message key.');
        }
        $path = realpath($this->catalog->path($locale, $domain));
        if ($path === false || !is_file($path)) {
            throw new RuntimeException('Translation catalog does not exist.');
        }

        if (!is_dir($this->lockDirectory) && !@mkdir($this->lockDirectory, 0775, true) && !is_dir($this->lockDirectory)) {
            throw new RuntimeException('Cannot create the catalog lock directory.');
        }
        $lockKey = DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
        $lock = fopen($this->lockDirectory . '/catalog-' . hash('sha256', $lockKey) . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the catalog lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot acquire the catalog lock.');
            }
            return $this->stampLocked($path, $locale, $domain, $key);
        } finally {
            // Keep the lock file so waiting and future processes use the same inode.
            fclose($lock);
        }
    }

    private function stampLocked(string $path, string $locale, string $domain, string $key): string
    {
        $this->catalog->invalidate('en', $domain);
        $source = $this->catalog->entries('en', $domain)[$key] ?? null;
        if ($source === null || $this->catalog->problem('en', $source, $source) !== null) {
            throw new RuntimeException('No valid English source for ' . $key . '.');
        }
        clearstatcache(true, $path);
        $mode = fileperms($path);
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('Cannot read the translation catalog.');
        }
        if ($mode === false) {
            throw new RuntimeException('Cannot read the translation catalog file mode.');
        }
        $entries = Catalog::decode($domain, $json);
        $row = $entries[$key] ?? null;
        if ($row === null) {
            throw new RuntimeException('Add the translation for ' . $key . ' before stamping it.');
        }
        $problem = $this->catalog->problem($locale, $row, $source, requireSource: false);
        if ($problem !== null) {
            throw new RuntimeException('Cannot stamp ' . $key . ': ' . $problem . '.');
        }
        $fingerprint = Catalog::fingerprint($source);
        if (($row['source'] ?? null) === $fingerprint) {
            return $fingerprint;
        }
        $index = array_search($key, array_keys($entries), true);
        if ($index === false) {
            throw new RuntimeException('Cannot locate ' . $key . '.');
        }

        $row['source'] = $fingerprint;
        $updated = self::replaceEntry($json, $index, $row);
        Catalog::decode($domain, $updated);
        $temporary = tempnam(dirname($path), '.catalog-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary catalog.');
        }
        try {
            if (file_put_contents($temporary, $updated) !== strlen($updated) || !chmod($temporary, $mode & 0777)
                || file_get_contents($path) !== $json || !rename($temporary, $path)) {
                throw new RuntimeException('Could not replace the catalog. Check for concurrent edits and retry.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        $this->catalog->invalidate($locale, $domain);
        return $fingerprint;
    }

    /** @param array<string, mixed> $row */
    private static function replaceEntry(string $json, int $index, array $row): string
    {
        // The decoded root is an array of objects. Skip quoted strings when locating
        // the one top-level object to replace, leaving other entries byte-for-byte intact.
        preg_match_all('~"(?:[^"\\\\]++|\\\\.)*"|[{}]~s', $json, $matches, PREG_OFFSET_CAPTURE);
        $depth = $entry = $start = 0;
        foreach ($matches[0] as [$token, $offset]) {
            if ($token === '{') {
                if ($depth++ === 0) {
                    $start = $offset;
                }
            } elseif ($token === '}' && --$depth === 0 && $entry++ === $index) {
                $encoded = json_encode($row, Catalog::JSON_FLAGS | JSON_PRETTY_PRINT);
                $lineStart = strrpos(substr($json, 0, $start), "\n");
                $prefix = $lineStart === false ? '' : substr($json, $lineStart + 1, $start - $lineStart - 1);
                $indent = trim($prefix) === '' ? $prefix : '';
                $encoded = str_replace("\n", (str_contains($json, "\r\n") ? "\r\n" : "\n") . $indent, $encoded);
                return substr_replace($json, $encoded, $start, $offset + 1 - $start);
            }
        }

        throw new RuntimeException('Could not locate the selected catalog entry.');
    }

    private function requireTranslationLocale(string $locale): void
    {
        if ($locale === 'en' || !$this->catalog->locales->registered($locale)) {
            throw new InvalidArgumentException('Expected a supported non-English locale.');
        }
    }
}
