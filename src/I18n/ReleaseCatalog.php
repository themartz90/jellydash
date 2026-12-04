<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use Throwable;

/** A version-scoped reference and complete current translation for release highlights. */
final class ReleaseCatalog
{
    public static function payload(Catalog $catalog, Translator $translator, string $version): string
    {
        if (!preg_match('/\A\d+\.\d+\.\d+\z/', $version) || $translator->locale === LocaleRegistry::DEFAULT_LOCALE) {
            return '{}';
        }
        try {
            $source = $catalog->entries(LocaleRegistry::DEFAULT_LOCALE, 'release_dialog');
            $prefix = 'release_dialog.v' . str_replace('.', '_', $version) . '_';
            $keys = [$prefix . 'title', $prefix . 'summary'];
            foreach (['highlight_', 'link_'] as $group) {
                $indices = [];
                foreach (array_keys($source) as $key) {
                    if (preg_match('/\A' . preg_quote($prefix . $group, '/') . '([1-9][0-9]*)\z/', $key, $matches)) {
                        $indices[] = (int) $matches[1];
                    }
                }
                sort($indices, SORT_NUMERIC);
                if ($indices === [] || $indices !== range(1, count($indices))) {
                    return '{}';
                }
                foreach ($indices as $index) {
                    $keys[] = $prefix . $group . $index;
                }
            }
            $effective = json_decode($translator->browserPayload($keys), true, flags: JSON_THROW_ON_ERROR)['entries'] ?? [];
            $english = $translated = [];
            foreach ($keys as $key) {
                $entry = $source[$key] ?? null;
                $resolved = $effective[$key] ?? null;
                if (!is_array($entry) || $catalog->problem(LocaleRegistry::DEFAULT_LOCALE, $entry, $entry) !== null
                    || (array) ($entry['params'] ?? []) !== [] || !is_string($entry['text'] ?? null)
                    || !is_array($resolved) || ($resolved['locale'] ?? null) !== $translator->locale
                    || !is_string($resolved['text'] ?? null)) {
                    return '{}';
                }
                $english[$key] = $entry['text'];
                $translated[$key] = $resolved['text'];
            }
            $result = ['title' => $english[$prefix . 'title'], 'summary' => $english[$prefix . 'summary'], 'highlights' => [], 'labels' => [], 'translations' => $translated];
            foreach ($keys as $key) {
                if (str_starts_with($key, $prefix . 'highlight_')) $result['highlights'][] = $english[$key];
                if (str_starts_with($key, $prefix . 'link_')) $result['labels'][] = $english[$key];
            }
            return json_encode($result, Catalog::JSON_FLAGS);
        } catch (Throwable) {
            return '{}';
        }
    }
}
