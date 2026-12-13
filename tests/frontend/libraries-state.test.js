'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.resolve(__dirname, '..', '..', 'public', 'assets', 'js', 'libraries.js'), 'utf8');

function element(initialClasses = []) {
    const classes = new Set(initialClasses);
    return {
        innerHTML: '', textContent: '', dataset: {},
        classList: {
            contains(name) { return classes.has(name); },
            remove(name) { classes.delete(name); },
            toggle(name, on) { on ? classes.add(name) : classes.delete(name); },
        },
    };
}

function harness(fetchResult, i18n, rootDataset = {}) {
    const cards = Array.from({ length: 4 }, () => {
        const card = element(['is-loading']);
        const value = element();
        const note = element();
        card.querySelector = (selector) => selector === 'strong' ? value : (selector === 'small' ? note : null);
        return { card, value, note };
    });
    const summary = element(['is-loading']);
    summary.querySelectorAll = () => cards.map(({ card }) => card);
    const grid = element(['is-loading']);
    const status = element();
    const root = element();
    root.dataset = { ...rootDataset };
    const nodes = {
        '[data-libraries-root]': root,
        '[data-library-summary]': summary,
        '[data-library-grid]': grid,
        '[data-libraries-status]': status,
    };
    vm.runInNewContext(script, {
        document: { querySelector: (selector) => nodes[selector] || null },
        window: { setTimeout: () => 1, clearTimeout() {}, JellydashI18n: i18n },
        fetch: fetchResult,
        AbortController,
        String,
        Array,
        Error,
    }, { filename: 'public/assets/js/libraries.js' });

    return { summary, grid, status, cards };
}

async function settle() {
    for (let index = 0; index < 6; ++index) await new Promise((resolve) => setImmediate(resolve));
}

async function testFailedRequestSettlesBothSections() {
    for (const fetchResult of [
        async () => ({ ok: false, status: 502 }),
        async () => { throw new Error('Connection lost'); },
    ]) {
        const page = harness(fetchResult);
        await settle();
        assert.equal(page.summary.classList.contains('is-loading'), false);
        assert.equal(page.grid.classList.contains('is-loading'), false);
        assert.equal(page.status.classList.contains('is-error'), true);
        assert.match(page.grid.innerHTML, /Could not load Jellyfin libraries/);
        for (const { card, value, note } of page.cards) {
            assert.equal(card.classList.contains('is-loading'), false);
            assert.equal(value.textContent, 'N/A');
            assert.equal(note.textContent, 'Could not load');
        }
    }
}

async function testEmptyResultDoesNotNamePersonalLibraries() {
    const page = harness(async () => ({
        ok: true,
        json: async () => ({ summary: [], libraries: [], refreshedLabel: 'Live from Jellyfin' }),
    }));
    await settle();
    assert.equal(page.grid.classList.contains('is-loading'), false);
    assert.match(page.grid.innerHTML, /Jellyfin did not return any media libraries/);
    assert.doesNotMatch(page.grid.innerHTML, /Stand-Up Comedy|PPV & Events/);
}

async function testMixedLibraryLabelsPlayableItems() {
    const page = harness(async () => ({
        ok: true,
        json: async () => ({ summary: [], refreshedLabel: 'Live from Jellyfin', libraries: [{
            kind: 'mixed', available: true, playbackAvailable: true,
            totalFiles: '9', totalPlays: '0', playback: '0m',
            name: 'Mixed', type: 'Library', glyph: 'M', accent: '#abcdef',
            chipBg: '#abcdef', chipBorder: '#abcdef', banner: '',
            lastActivity: '', lastPlayed: '', lastUser: '',
            breakdown: [
                { label: 'Movies', value: '2', color: '#abcdef' },
                { label: 'Series', value: '3', color: '#abcdef' },
                { label: 'Videos', value: '1', color: '#abcdef' },
                { label: 'Episodes', value: '6', color: '#abcdef' },
            ],
        }] }),
    }));
    await settle();
    assert.match(page.grid.innerHTML, /9 playable items/);
    assert.match(page.grid.innerHTML, /<dt>Playable Items<\/dt>\s*<dd>9<\/dd>/);
    assert.match(page.grid.innerHTML, /6<\/strong>Episodes/);
    assert.doesNotMatch(page.grid.innerHTML, /library-history-link/, 'Libraries with zero recorded plays hide the History drilldown link');
}

async function testLibraryHistoryDrilldownLinksPreserveServerAndSkipUnavailable() {
    const activeLibrary = {
        kind: 'movies', available: true, playbackAvailable: true,
        totalFiles: '40', totalPlays: '12', playback: '14h 20m',
        name: 'Sci-Fi & 4K', type: 'Movies', glyph: 'SF', accent: '#7c5cff',
        chipBg: '#111', chipBorder: '#222', banner: '',
        lastActivity: '2 hours ago', lastPlayed: 'Dune', lastUser: 'Alice',
        breakdown: [],
    };
    const unavailableHistory = {
        ...activeLibrary,
        name: 'Broken History',
        playbackAvailable: false,
    };

    const single = harness(async () => ({
        ok: true,
        json: async () => ({ summary: [], refreshedLabel: 'Live from Jellyfin', libraries: [activeLibrary, unavailableHistory] }),
    }));
    await settle();
    assert.match(single.grid.innerHTML, /href="\/history\?library=Sci-Fi%20%26%204K&amp;range=all"/);
    assert.match(single.grid.innerHTML, /aria-label="View History for Sci-Fi &amp; 4K"/);
    assert.doesNotMatch(single.grid.innerHTML, /Broken%20History/);

    const scoped = harness(async () => ({
        ok: true,
        json: async () => ({ summary: [], refreshedLabel: 'Live from Jellyfin', libraries: [activeLibrary] }),
    }), undefined, { historyUrl: '/history?server=cabin-42' });
    await settle();
    assert.match(scoped.grid.innerHTML, /href="\/history\?server=cabin-42&amp;library=Sci-Fi%20%26%204K&amp;range=all"/);
}

async function testCzechFreshAndWarmCache() {
    const records = JSON.parse(fs.readFileSync(path.resolve(__dirname, '..', '..', 'locales', 'cs', 'libraries.json'), 'utf8'));
    const wording = new Map(records.map(record => [record.key, record]));
    const numeric = new Intl.NumberFormat('cs-CZ');
    const plurals = new Intl.PluralRules('cs-CZ');
    const i18n = {
        number: value => numeric.format(value),
        t(key, params) {
            const record = wording.get(key);
            if (!record) return key;
            const text = record.text ?? (record.forms[plurals.select(params.count)] ?? record.forms.other);
            return text.replace(/\{(\w+)\}/g, (_match, name) => (typeof params[name] === 'number' ? numeric.format(params[name]) : String(params[name] ?? '')));
        },
    };
    for (const warm of [true, false]) {
        const page = harness(async () => ({
            ok: true,
            json: async () => ({
                summary: [{label: 'Estimated Playback', value: '3d 4h', ...(warm ? {} : {raw: 273600, duration: true})}],
                refreshedLabel: 'Showing cached library stats', stale: true,
                generated_at: Math.floor(Date.now() / 1000) - (warm ? 2 * 86400 : 0),
                libraries: [{
                    name: 'Knihovna <test>', kind: 'tv', type: 'TV', totalFiles: '2', totalPlays: '1',
                    lastActivity: '16 hours ago', playback: '2d 3h', lastPlayed: 'Unknown title', lastUser: 'Prokop',
                    ...(warm ? {} : {lastPlayedAt: Math.floor(Date.now() / 1000) - 16 * 3600 - 20, playbackRaw: 183600}),
                    breakdown: [{label: 'Seasons', value: '1'}],
                }],
            }),
        }), i18n);
        await settle();
        assert.match(page.summary.innerHTML, /3 d 4 h/);
        assert.match(page.grid.innerHTML, /2 d 3 h/);
        assert.match(page.grid.innerHTML, warm ? /≈ před 2 d/ : /před 16 h/);
        assert.match(page.grid.innerHTML, /1 řada/);
        assert.match(page.grid.innerHTML, /Knihovna &lt;test&gt;/);
        assert.match(page.grid.innerHTML, /Unknown title/);
        assert.equal(page.status.classList.contains('is-warning'), true);
    }
}

(async () => {
    await testFailedRequestSettlesBothSections();
    await testEmptyResultDoesNotNamePersonalLibraries();
    await testMixedLibraryLabelsPlayableItems();
    await testLibraryHistoryDrilldownLinksPreserveServerAndSkipUnavailable();
    await testCzechFreshAndWarmCache();
    process.stdout.write('Libraries state tests passed.\n');
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
