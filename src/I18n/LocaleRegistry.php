<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use Collator;
use InvalidArgumentException;

final class LocaleRegistry
{
    public const DEFAULT_LOCALE = 'en';

    private const LOCALES = [
        'en' => ['tag' => 'en-US', 'label' => 'English', 'cardinals' => ['one', 'other']],
        'cs' => ['tag' => 'cs-CZ', 'label' => 'Čeština', 'cardinals' => ['one', 'few', 'many', 'other']],
        'de' => ['tag' => 'de-DE', 'label' => 'Deutsch', 'cardinals' => ['one', 'other']],
        'es-ar' => ['tag' => 'es-AR', 'label' => 'Español (Argentina)', 'cardinals' => ['one', 'many', 'other']],
        'es' => ['tag' => 'es-ES', 'label' => 'Español (España)', 'cardinals' => ['one', 'many', 'other']],
        'fr' => ['tag' => 'fr-FR', 'label' => 'Français', 'cardinals' => ['one', 'many', 'other']],
        'it' => ['tag' => 'it-IT', 'label' => 'Italiano', 'cardinals' => ['one', 'many', 'other']],
    ];

    /** @var array<string, array{tag: string, label: string, cardinals: list<string>}> */
    private readonly array $locales;

    /** @param array<string, array{tag: string, label: string, cardinals: list<string>}> $additional */
    public function __construct(array $additional = [])
    {
        foreach (array_keys($additional) as $locale) {
            if (isset(self::LOCALES[$locale]) || preg_match('/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/', $locale) !== 1) {
                throw new InvalidArgumentException('Invalid or already registered locale.');
            }
        }
        $this->locales = self::LOCALES + $additional;
    }

    public static function localizationAvailable(): bool
    {
        return extension_loaded('intl');
    }

    public function registered(string $locale): bool
    {
        return isset($this->locales[$locale]);
    }

    public function accepts(mixed $value): bool
    {
        return $value === self::DEFAULT_LOCALE
            || (is_string($value) && self::localizationAvailable() && $this->registered($value));
    }

    public function resolve(mixed $value): string
    {
        return is_string($value) && $this->accepts($value) ? $value : self::DEFAULT_LOCALE;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->locales);
    }

    /** @return array<string, string> */
    public function selectable(): array
    {
        if (!self::localizationAvailable()) {
            return [self::DEFAULT_LOCALE => $this->locales[self::DEFAULT_LOCALE]['label']];
        }
        $choices = [];
        foreach ($this->locales as $id => $locale) {
            $choices[$id] = $locale['label'];
        }
        $collator = new Collator('root');
        uksort($choices, static fn (string $a, string $b): int => (int) $collator->compare($choices[$a], $choices[$b]) ?: strcmp($a, $b));

        return $choices;
    }

    public function tag(string $locale): string
    {
        return $this->locales[$locale]['tag'];
    }

    /** @return list<string> */
    public function cardinals(string $locale): array
    {
        return $this->locales[$locale]['cardinals'];
    }
}
