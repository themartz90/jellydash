<?php

declare(strict_types=1);

namespace Mk\Framework\I18n;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use InvalidArgumentException;
use JsonException;
use MessageFormatter;
use NumberFormatter;
use RuntimeException;

final class Translator
{
    private const CATEGORY_PATTERN = '{count, plural, zero {zero} one {one} two {two} few {few} many {many} other {other}}';
    private const MAX_COUNT = 9_007_199_254_740_991;

    public readonly string $locale;
    /** @var array<string, NumberFormatter> */
    private array $numbers = [];
    /** @var array<string, MessageFormatter> */
    private array $plurals = [];
    /** @var array<string, IntlDateFormatter> */
    private array $calendars = [];
    /** @var array<string, array<string, mixed>|null> */
    private array $messages = [];

    public function __construct(private Catalog $catalog, string $locale, private string $timezone)
    {
        $this->locale = $catalog->locales->resolve($locale);
    }

    /** @return array<string, string> */
    public function selectableLocales(): array
    {
        return $this->catalog->locales->selectable();
    }

    /** @return list<string> */
    public function domainKeys(string $domain): array
    {
        return array_keys($this->catalog->entries(LocaleRegistry::DEFAULT_LOCALE, $domain));
    }

    /** @param array<string, mixed> $params */
    public function textOr(string $key, string $fallback, array $params = []): string
    {
        $text = $this->text($key, $params);

        return $text === $key ? $fallback : $text;
    }

    /** @param array<string, mixed> $params */
    public function text(string $key, array $params = []): string
    {
        $entry = $this->message($key);
        if ($entry === null) {
            return $key;
        }
        $locale = $entry['locale'];
        $types = (array) $entry['params'];
        if (array_diff_key($types, $params) !== [] || array_diff_key($params, $types) !== []) {
            throw new InvalidArgumentException('Incorrect parameters for ' . $key . '.');
        }

        $values = [];
        foreach ($types as $name => $type) {
            $value = $params[$name];
            if ($type === 'text' && is_string($value)) {
                $values['{' . $name . '}'] = $value;
            } elseif ($type === 'number' && (is_int($value) || is_float($value)) && is_finite((float) $value)) {
                $values['{' . $name . '}'] = $this->formatNumber($locale, $value);
            } else {
                throw new InvalidArgumentException('Invalid parameter ' . $name . ' for ' . $key . '.');
            }
        }

        if (isset($entry['plural'])) {
            $category = $this->category($locale, $params[$entry['plural']]);
            $forms = (array) $entry['forms'];
            return strtr($forms[$category] ?? $forms['other'], $values);
        }

        return strtr($entry['text'], $values);
    }

    public function number(int|float $value, ?int $fractionDigits = null): string
    {
        if (!is_finite((float) $value) || ($fractionDigits !== null && ($fractionDigits < 0 || $fractionDigits > 3))) {
            throw new InvalidArgumentException('Display number must be finite and use up to three fraction digits.');
        }
        return $this->formatNumber($this->locale, $value, $fractionDigits);
    }

    public function percent(int $percent): string
    {
        if (!LocaleRegistry::localizationAvailable()) {
            return $this->number($percent) . '%';
        }
        $formatter = $this->numbers['percent'] ??= new NumberFormatter(
            $this->catalog->locales->tag($this->locale),
            NumberFormatter::PERCENT,
        );
        $formatted = $formatter->format($percent / 100);
        if ($formatted === false) {
            throw new RuntimeException('Cannot format display percentage.');
        }

        return $formatted;
    }

    public function time(int $epochSeconds): string
    {
        return (new DateTimeImmutable('@' . $epochSeconds))->setTimezone(new DateTimeZone($this->timezone))->format('H:i');
    }

    /** Disambiguate repeated hours and elapsed times that cross a clock change. */
    public function clockChangeSuffix(?int $epoch, ?int $other): string
    {
        if ($epoch === null) {
            return '';
        }
        $zone = new DateTimeZone($this->timezone);
        $local = (new DateTimeImmutable('@' . $epoch))->setTimezone($zone);
        if ($local->setTime(0, 0)->getOffset() !== $local->setTime(23, 59, 59)->getOffset()
            || ($other !== null && $local->getOffset() !== $zone->getOffset(new DateTimeImmutable('@' . $other)))) {
            return ' UTC' . $local->format('P');
        }
        return '';
    }

    public function date(int $epochSeconds): string
    {
        $local = (new DateTimeImmutable('@' . $epochSeconds))->setTimezone(new DateTimeZone($this->timezone));
        return $this->calendarDate($local->format('Y-m-d'));
    }

    public function calendarDate(string $date, string $style = 'short'): string
    {
        $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($value === false || $value->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Expected an ISO calendar date.');
        }
        $fallback = match ($style) {
            'short' => 'n/j/y',
            'medium' => 'M j, Y',
            'weekday' => 'l, M j',
            'month' => 'F',
            'month_year' => 'F Y',
            'day_month' => 'j F',
            'weekday_month' => 'l j F',
            'chart_day' => 'M j',
            'chart_weekday' => 'D',
            'weekday_name' => 'l',
            'chart_month' => 'M',
            default => throw new InvalidArgumentException('Unknown calendar display style.'),
        };
        if (!LocaleRegistry::localizationAvailable()) {
            return $value->format($fallback);
        }
        if (!isset($this->calendars[$style])) {
            $tag = $this->catalog->locales->tag($this->locale);
            $skeleton = match ($style) {
                'weekday' => 'EEEE MMM d',
                'month_year' => 'yLLLL',
                'day_month' => 'MMMMd',
                'weekday_month' => 'EEEEMMMMd',
                'chart_day' => 'MMMd',
                default => null,
            };
            $pattern = match (true) {
                $style === 'month' => 'LLLL',
                $style === 'chart_month' => 'LLL',
                $style === 'chart_weekday' => 'EEE',
                $style === 'weekday_name' => 'EEEE',
                $skeleton !== null => (new IntlDatePatternGenerator($tag))->getBestPattern($skeleton),
                default => null,
            };
            $this->calendars[$style] = new IntlDateFormatter(
                $tag,
                $style === 'short' ? IntlDateFormatter::SHORT : IntlDateFormatter::MEDIUM,
                IntlDateFormatter::NONE,
                'UTC',
                IntlDateFormatter::GREGORIAN,
                $pattern,
            );
        }
        $formatted = $this->calendars[$style]->format($value->getTimestamp());
        if ($formatted === false) {
            throw new RuntimeException('Cannot format display date.');
        }
        return $formatted;
    }

    public function duration(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($seconds > 0 && $minutes === 0) {
            return $this->text('playback.duration_under_minute');
        }
        if ($minutes < 60) {
            return $this->text('playback.duration_minutes', ['minutes' => $minutes]);
        }
        return $this->text('playback.duration_hours_minutes', ['hours' => intdiv($minutes, 60), 'minutes' => $minutes % 60]);
    }

    /** @param list<string> $keys */
    public function browserPayload(array $keys): string
    {
        $entries = [];
        $formats = [$this->locale => $this->catalog->locales->tag($this->locale)];
        foreach ($keys as $key) {
            $entry = $this->message($key);
            if ($entry !== null) {
                $entries[$key] = $entry;
                $locale = $entry['locale'];
                $formats[$locale] = $this->catalog->locales->tag($locale);
            }
        }

        return json_encode([
            'locale' => $this->locale,
            'formats' => $formats,
            'timezone' => $this->timezone,
            'entries' => (object) $entries,
        ], Catalog::JSON_FLAGS);
    }

    /** @return array<string, mixed>|null */
    private function message(string $key): ?array
    {
        if (array_key_exists($key, $this->messages)) {
            return $this->messages[$key];
        }
        $domain = Catalog::domainOf($key);
        if ($domain === null) {
            return null;
        }
        $source = $this->catalog->entries(LocaleRegistry::DEFAULT_LOCALE, $domain)[$key] ?? null;
        if ($source === null || $this->catalog->problem(LocaleRegistry::DEFAULT_LOCALE, $source, $source) !== null) {
            return $this->messages[$key] = null;
        }

        $contract = array_intersect_key($source, array_flip(['params', 'plural']));
        $locale = LocaleRegistry::DEFAULT_LOCALE;
        $wording = $source;
        if ($this->locale !== $locale) {
            try {
                $translation = $this->catalog->entries($this->locale, $domain)[$key] ?? null;
            } catch (RuntimeException|JsonException) {
                $translation = null;
            }
            if ($translation !== null && ($translation['source'] ?? null) === Catalog::fingerprint($source)
                && $this->catalog->problem($this->locale, $translation, $source) === null) {
                $locale = $this->locale;
                $wording = $translation;
            }
        }

        return $this->messages[$key] = ['locale' => $locale] + $contract
            + array_intersect_key($wording, ['text' => true, 'forms' => true]);
    }

    private function category(string $locale, int|float $count): string
    {
        if (!is_finite((float) $count) || $count < 0 || $count > self::MAX_COUNT
            || round($count, 3) !== (float) $count) {
            throw new InvalidArgumentException('Plural count must be nonnegative and have up to three fraction digits.');
        }
        if (!LocaleRegistry::localizationAvailable()) {
            return (float) $count === 1.0 ? 'one' : 'other';
        }

        $formatter = $this->plurals[$locale] ??= new MessageFormatter($this->catalog->locales->tag($locale), self::CATEGORY_PATTERN);
        $category = $formatter->format(['count' => $count]);
        if ($category === false) {
            throw new RuntimeException('Cannot select a plural form.');
        }
        return $category;
    }

    private function formatNumber(string $locale, int|float $value, ?int $fractionDigits = null): string
    {
        if (!LocaleRegistry::localizationAvailable()) {
            $formatted = number_format($value, $fractionDigits ?? 3, '.', ',');
            return $fractionDigits === null ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
        }
        $cacheKey = $locale . '/' . ($fractionDigits ?? 'variable');
        if (!isset($this->numbers[$cacheKey])) {
            $formatter = new NumberFormatter($this->catalog->locales->tag($locale), NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::GROUPING_USED, 1);
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $fractionDigits ?? 0);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $fractionDigits ?? 3);
            $formatter->setAttribute(NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP);
            $this->numbers[$cacheKey] = $formatter;
        }
        $formatted = $this->numbers[$cacheKey]->format($value);
        if ($formatted === false) {
            throw new RuntimeException('Cannot format display number.');
        }
        return $formatted;
    }
}
