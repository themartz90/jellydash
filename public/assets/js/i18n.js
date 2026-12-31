(() => {
    'use strict';

    const node = document.querySelector('[data-jellydash-i18n]');
    if (!node) return;

    let data;
    try {
        data = JSON.parse(node.getAttribute('data-jellydash-i18n'));
    } catch {
        return;
    }

    const isRecord = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    if (!isRecord(data) || !isRecord(data.formats) || !isRecord(data.entries) || typeof data.timezone !== 'string'
        || typeof data.locale !== 'string' || !Object.hasOwn(data.formats, data.locale)) return;
    const formatLocales = data.formats;
    const formatLocale = formatLocales[data.locale];
    if (typeof Intl === 'undefined') return;
    const formatters = [Intl.PluralRules, Intl.NumberFormat, Intl.DateTimeFormat];
    try {
        const tags = Array.from(new Set(Object.values(formatLocales)));
        if (!tags.every(tag => typeof tag === 'string') || !formatters.every(formatter =>
            typeof formatter === 'function' && formatter.supportedLocalesOf(tags).length === tags.length)) return;
    } catch {
        return;
    }

    function validEntry(entry) {
        if (!isRecord(entry) || typeof entry.locale !== 'string' || !Object.hasOwn(formatLocales, entry.locale)
            || !isRecord(entry.params) || !Object.entries(entry.params).every(([name, type]) =>
                /^[a-z][a-z0-9_]*$/.test(name) && (type === 'text' || type === 'number'))) return false;
        if (!Object.hasOwn(entry, 'plural')) {
            return typeof entry.text === 'string' && !Object.hasOwn(entry, 'forms');
        }
        return typeof entry.plural === 'string' && Object.hasOwn(entry.params, entry.plural)
            && entry.params[entry.plural] === 'number' && isRecord(entry.forms) && Object.hasOwn(entry.forms, 'other')
            && Object.values(entry.forms).every(text => typeof text === 'string') && !Object.hasOwn(entry, 'text');
    }
    if (!Object.values(data.entries).every(validEntry)) return;

    const numbers = new Map();
    const percentages = new Intl.NumberFormat(formatLocale, { style: 'percent', maximumFractionDigits: 0 });
    const plurals = new Map();
    const dates = new Map();
    const fraction = { minimumFractionDigits: 0, maximumFractionDigits: 3 };

    function formatNumber(locale, value, digits = null) {
        if (!Number.isFinite(value) || (digits !== null && (!Number.isInteger(digits) || digits < 0 || digits > 3))) {
            throw new TypeError('Display number must be finite and use up to three fraction digits.');
        }
        const key = locale + '/' + digits;
        if (!numbers.has(key)) {
            const precision = digits === null ? fraction : { minimumFractionDigits: digits, maximumFractionDigits: digits };
            numbers.set(key, new Intl.NumberFormat(formatLocales[locale], { ...precision, useGrouping: 'always' }));
        }
        return numbers.get(key).format(value);
    }

    function category(locale, value) {
        if (!Number.isFinite(value) || value < 0 || value > Number.MAX_SAFE_INTEGER || Number(value.toFixed(3)) !== value) {
            throw new RangeError('Plural count must be nonnegative and have up to three fraction digits.');
        }
        if (!plurals.has(locale)) {
            plurals.set(locale, new Intl.PluralRules(formatLocales[locale], { ...fraction, type: 'cardinal' }));
        }
        return plurals.get(locale).select(value);
    }

    function t(key, params = {}) {
        const entry = Object.hasOwn(data.entries, key) ? data.entries[key] : null;
        if (!entry) return key;
        const types = Object.keys(entry.params);
        if (types.length !== Object.keys(params).length || types.some(name => !Object.hasOwn(params, name))) {
            throw new TypeError('Incorrect parameters for ' + key + '.');
        }

        const values = new Map();
        for (const name of types) {
            const value = params[name];
            const type = entry.params[name];
            if (type === 'text' && typeof value === 'string') {
                values.set(name, value);
            } else if (type === 'number' && Number.isFinite(value)) {
                values.set(name, formatNumber(entry.locale, value));
            } else {
                throw new TypeError('Invalid parameter ' + name + ' for ' + key + '.');
            }
        }

        const text = entry.plural
            ? entry.forms[category(entry.locale, params[entry.plural])] ?? entry.forms.other
            : entry.text;
        return text.replace(/\{([a-z][a-z0-9_]*)\}/g, (token, name) => values.get(name) ?? token);
    }

    function formatDate(value, timezone, serverText) {
        if (!dates.has(timezone)) {
            try {
                dates.set(timezone, new Intl.DateTimeFormat(formatLocale, {
                    calendar: 'gregory',
                    dateStyle: 'short',
                    timeZone: timezone,
                }));
            } catch (error) {
                if (!(error instanceof RangeError)) throw error;
                dates.set(timezone, null);
            }
        }
        return dates.get(timezone)?.format(value) ?? serverText;
    }

    window.JellydashI18n = Object.freeze({
        locale: data.locale,
        formatTag: formatLocale,
        t,
        tOr(key, fallback, params) {
            const text = t(key, params);
            return text === key ? fallback : text;
        },
        number: (value, digits) => formatNumber(data.locale, value, digits),
        percent: value => percentages.format(value / 100),
        date(epochSeconds, serverText = null) {
            if (!Number.isSafeInteger(epochSeconds)) throw new RangeError('Expected an epoch timestamp in seconds.');
            return formatDate(epochSeconds * 1000, data.timezone, serverText);
        },
        calendarDate(isoDate) {
            if (typeof isoDate !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) {
                throw new RangeError('Expected an ISO calendar date.');
            }
            const value = new Date(isoDate + 'T00:00:00Z');
            if (!Number.isFinite(value.valueOf()) || value.toISOString().slice(0, 10) !== isoDate) {
                throw new RangeError('Expected an ISO calendar date.');
            }
            return formatDate(value, 'UTC', null);
        },
    });
})();
