const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const fixture = require('../fixtures/i18n/parity.json');
const script = fs.readFileSync(path.join(__dirname, '../../public/assets/js/i18n.js'), 'utf8');

function runtime(locale, options = {}) {
    const entries = Object.fromEntries(Object.entries(fixture.entries).map(([key, entry]) => {
        const effectiveLocale = Object.hasOwn(entry, locale) ? locale : 'en';
        const plural = entry.plural ? { plural: entry.plural } : {};
        return [key, { locale: effectiveLocale, params: entry.params, ...plural, ...entry[effectiveLocale] }];
    }));
    const window = {};
    const payload = JSON.stringify({
        locale,
        formats: options.formats ?? { en: 'en-US', cs: 'cs-CZ' },
        timezone: 'Europe/Prague',
        entries: options.entries ?? entries,
    });
    vm.runInNewContext(script, {
        window,
        document: { querySelector: () => ({ getAttribute: () => options.payload ?? payload }) },
        Intl: Object.hasOwn(options, 'intl') ? options.intl : Intl,
        RangeError,
    });
    return window.JellydashI18n;
}

for (const locale of ['en', 'cs']) {
    test('formats shared ' + locale + ' fixture with an independent category for each count', () => {
        const { t, number, date, calendarDate } = runtime(locale);
        assert.deepEqual(fixture.counts.map(count => t('fixture.days', { count })), fixture[locale]);
        assert.equal(t('fixture.summary', {
            days: t('fixture.days', { count: 1 }),
            minutes: t('fixture.minutes', { count: 4 }),
        }), fixture.mixed[locale]);
        assert.equal(t('fixture.missing', { count: 1.5 }), '1.5 items');
        assert.equal(number(1234.5), fixture.number[locale]);
        assert.equal(date(fixture.epochSeconds), fixture.date[locale]);
        assert.equal(calendarDate('2026-03-29'), fixture.calendarDate[locale]);
        assert.ok(t('fixture.external', { label: fixture.external }).endsWith(fixture.external));
        assert.equal(t('constructor'), 'constructor');
        assert.throws(() => t('fixture.days', { count: -1 }), /nonnegative/);
        assert.throws(() => t('fixture.days', { count: 1.0001 }), /three fraction digits/);
        assert.throws(() => t('fixture.external', { label: 17 }), /Invalid parameter/);
    });
}

test('formats whole percentages in the active page locale', () => {
    const de = runtime('de', { formats: { de: 'de-DE', en: 'en-US' } });
    assert.equal(de.percent(4), '4\u00a0%');
    assert.equal(de.percent(27.4), '27\u00a0%');
    assert.equal(runtime('en').percent(4), '4%');
    assert.equal(runtime('cs').percent(0), '0\u00a0%');
});

test('allows unrelated scripts to run when the payload or browser locale support is unavailable', () => {
    assert.equal(runtime('cs', { payload: '{"entries":{}}' }), undefined);
    assert.equal(runtime('cs', { payload: '<img>' }), undefined);
    assert.equal(runtime('cs', { intl: {} }), undefined);
    assert.equal(runtime('cs', { formats: { cs: 'bad_tag' } }), undefined);
    assert.equal(runtime('cs', { entries: {
        'fixture.days': { locale: 'cs', params: { count: 'number' }, plural: 'cnt', forms: { other: '{count} dní' } },
    } }), undefined);
});

test('formats a locale supplied by the registry without a browser change', () => {
    const i18n = runtime('qaa', {
        formats: { qaa: 'nl-NL', en: 'en-US' },
        entries: {
            'fixture.days': { locale: 'qaa', params: { count: 'number' }, plural: 'count', forms: { one: '{count} dag', other: '{count} dagen' } },
            'fixture.missing': { locale: 'en', params: { count: 'number' }, plural: 'count', forms: { one: '{count} item', other: '{count} items' } },
        },
    });
    assert.equal(i18n.t('fixture.days', { count: 1.5 }), '1,5 dagen');
    assert.equal(i18n.t('fixture.missing', { count: 1.5 }), '1.5 items');
});

test('formats cardinal branches including millions for the registered Romance languages and German', () => {
    const samples = [
        ['de', 'de-DE', { one: 'one {count}', other: 'other {count}' }, ['other', 'one', 'other', 'other', 'other']],
        ['fr', 'fr-FR', { one: 'one {count}', many: 'many {count}', other: 'other {count}' }, ['one', 'one', 'one', 'other', 'many']],
        ['es-ar', 'es-AR', { one: 'one {count}', many: 'many {count}', other: 'other {count}' }, ['other', 'one', 'other', 'other', 'many']],
        ['es', 'es-ES', { one: 'one {count}', many: 'many {count}', other: 'other {count}' }, ['other', 'one', 'other', 'other', 'many']],
        ['it', 'it-IT', { one: 'one {count}', many: 'many {count}', other: 'other {count}' }, ['other', 'one', 'other', 'other', 'many']],
    ];
    for (const [locale, tag, forms, expected] of samples) {
        const i18n = runtime(locale, {
            formats: { en: 'en-US', [locale]: tag },
            entries: { 'fixture.days': { locale, params: { count: 'number' }, plural: 'count', forms } },
        });
        assert.deepEqual([0, 1, 1.5, 2, 1_000_000].map(count => i18n.t('fixture.days', { count }).split(' ')[0]), expected);
    }
});

test('uses server display text if browser ICU rejects the configured time zone', () => {
    function DateTimeFormat(locale, options) {
        if (options.timeZone === 'Europe/Prague') throw new RangeError('Fixture time zone');
        return new Intl.DateTimeFormat(locale, options);
    }
    DateTimeFormat.supportedLocalesOf = Intl.DateTimeFormat.supportedLocalesOf;
    const i18n = runtime('cs', { intl: { DateTimeFormat, NumberFormat: Intl.NumberFormat, PluralRules: Intl.PluralRules } });
    assert.equal(i18n.date(fixture.epochSeconds, '30.03.26'), '30.03.26');
    assert.equal(i18n.calendarDate('2026-03-29'), '29.03.26');
});
