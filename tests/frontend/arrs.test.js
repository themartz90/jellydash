import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const root = path.resolve(import.meta.dirname, '../..');

test('Arrs JS has no em dashes and uses safe URL checks', () => {
    const arrsJs = fs.readFileSync(path.join(root, 'public/assets/js/arrs.js'), 'utf8');
    const settingsJs = fs.readFileSync(path.join(root, 'public/assets/js/arrs-settings.js'), 'utf8');
    const css = fs.readFileSync(path.join(root, 'public/assets/css/arrs.css'), 'utf8');

    assert.equal(arrsJs.includes('\u2014'), false);
    assert.equal(settingsJs.includes('\u2014'), false);
    assert.equal(css.includes('\u2014'), false);
    assert.match(arrsJs, /const safeUrl =/);
    assert.match(arrsJs, /\/api\/arrs\.php/);
    assert.match(arrsJs, /\/api\/arrs-search\.php/);
    assert.match(settingsJs, /\/api\/arrs-connections\.php/);
});

test('Arrs templates exist and sidebar entry stays conditional', () => {
    const sidebar = fs.readFileSync(path.join(root, 'templates/_sidebar.twig'), 'utf8');
    const indexTwig = fs.readFileSync(path.join(root, 'templates/arrs/index.twig'), 'utf8');
    const settingsTwig = fs.readFileSync(path.join(root, 'templates/settings/_arrs_connections.twig'), 'utf8');

    assert.match(sidebar, /\{% if arrs_configured %\}/);
    assert.match(indexTwig, /_header_metrics\.twig/);
    assert.match(indexTwig, /statistics-view-nav/);
    assert.match(settingsTwig, /data-arrs-dialog/);
});

test('Arrs keeps the tab language, local day and calendar DOM across queue updates', async () => {
    const read = file => fs.readFileSync(path.join(root, file), 'utf8');
    const source = new Map(JSON.parse(read('locales/en/arrs.json')).map(e => [e.key, e]));
    const entries = Object.fromEntries(JSON.parse(read('locales/cs/arrs.json')).map(e =>
        [e.key, { ...source.get(e.key), ...e, locale: 'cs' }]));
    const payload = JSON.stringify({ locale: 'cs', timezone: 'Europe/Prague', formats: { cs: 'cs-CZ' }, entries });
    const data = {
        configured: true, today: '2026-03-28', timezone: 'Europe/Prague',
        tabs: { activeTab: 'overview', showTabs: true }, externalLinks: [{}, {}], unavailable: {},
        calendar: [{ day: '2026-03-28', dateUtc: '2026-03-27T23:15:00Z', serviceType: 'sonarr', title: 'Pilot' }],
        queueTotal: 62, queue: [{ severity: 'warning', serviceType: 'sonarr', title: 'Pilot' }],
    };
    const nodes = new Map();
    const node = selector => {
        if (!nodes.has(selector)) nodes.set(selector, {
            contains: () => false, querySelector: () => null, setAttribute() {},
            get innerHTML() { return this.html; },
            set innerHTML(html) { this.html = html; this.writes = (this.writes || 0) + 1; },
        });
        return nodes.get(selector);
    };
    const content = node('content');
    content.querySelector = selector => selector.startsWith('[data-arrs-part=') ? node(selector) : null;
    const elements = {
        '[data-jellydash-i18n]': { getAttribute: () => payload },
        '[data-arrs-root]': { dataset: { locale: 'cs' }, querySelector: key => elements[key], addEventListener() {} },
        '[data-arrs-tabs]': { addEventListener() {}, querySelectorAll: () => [] },
        '[data-arrs-content]': content,
        '[data-arrs-subtitle]': node('subtitle'),
    };
    let poll, headers;
    const context = vm.createContext({
        document: { querySelector: key => elements[key], addEventListener() {} }, window: {},
        AbortController, URLSearchParams, Intl,
        setInterval(fn) { poll = fn; },
        async fetch(url, options) {
            headers = options.headers;
            return { ok: true, json: async () => data };
        },
    });
    vm.runInContext(read('public/assets/js/i18n.js'), context);
    vm.runInContext(read('public/assets/js/arrs.js'), context);
    await new Promise(resolve => setImmediate(resolve));
    const calendar = node('[data-arrs-part="calendar"]');
    const queue = node('[data-arrs-part="queue"]');
    assert.equal(headers['X-Jellydash-Locale'], 'cs');
    assert.match(node('subtitle').textContent, /2/);
    assert.match(calendar.innerHTML, /Kalendář/);
    assert.match(calendar.innerHTML, /data-arrs-day="2026-03-28"/);
    assert.match(calendar.innerHTML, /0:15/);
    assert.match(queue.innerHTML, /62 · 1 problém/);
    data.queue = [];
    data.unavailable.queue = true;
    poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calendar.writes, 1);
    assert.match(queue.innerHTML, /arrs-incomplete/);
    assert.doesNotMatch(queue.innerHTML, /arrs-queue-calm/);
});

test('Arrs adds poster error fallback attributes and hides raw UUID disk labels', async () => {
    const read = file => fs.readFileSync(path.join(root, file), 'utf8');
    const source = new Map(JSON.parse(read('locales/en/arrs.json')).map(e => [e.key, e]));
    const entries = Object.fromEntries(JSON.parse(read('locales/en/arrs.json')).map(e =>
        [e.key, { ...source.get(e.key), locale: 'en' }]));
    const payload = JSON.stringify({ locale: 'en', timezone: 'UTC', formats: { en: 'en-US' }, entries });
    const data = {
        configured: true, today: '2026-12-31', timezone: 'UTC',
        tabs: { activeTab: 'radarr', showTabs: false }, externalLinks: [{}], unavailable: {},
        calendar: [{
            id: 1, day: '2026-12-31', dateUtc: '2026-12-31T00:00:00Z',
            serviceType: 'radarr', title: 'Sample Film', posterUrl: '/api/arrs-poster.php?connection=a&path=%2Fapi%2Fv3%2Fmediacover%2F1%2Fposter-500.jpg',
        }],
        summary: { serviceType: 'radarr', total: 1, downloaded: 1, sizeOnDisk: 1000 },
        diskSpace: [
            { path: '/movies', label: 'UUID=12f417b8-0c17-454b-95f1-b326f0381932', freeSpace: 5000, usedPct: 50 },
            { path: '/apps', label: '//192.168.50.14/apps', freeSpace: 5000, usedPct: 50 },
            { path: '/media', label: 'Media Array', freeSpace: 5000, usedPct: 50 },
        ],
        wanted: {
            totalRecords: 1,
            groups: [{
                connectionId: 'a', instanceName: 'Radarr', page: 1, totalPages: 1, totalRecords: 1,
                records: [{ id: 2, serviceType: 'radarr', title: 'Missing Film', posterUrl: '/api/arrs-poster.php?connection=a&path=%2Fapi%2Fv3%2Fmediacover%2F2%2Fposter-500.jpg' }],
            }],
        },
        queueTotal: 0, queue: [],
    };
    const nodes = new Map();
    const node = selector => {
        if (!nodes.has(selector)) nodes.set(selector, {
            contains: () => false, querySelector: () => null, setAttribute() {},
            get innerHTML() { return this.html; },
            set innerHTML(html) { this.html = html; },
        });
        return nodes.get(selector);
    };
    const content = node('content');
    content.querySelector = selector => selector.startsWith('[data-arrs-part=') ? node(selector) : null;
    const listeners = {};
    const elements = {
        '[data-jellydash-i18n]': { getAttribute: () => payload },
        '[data-arrs-root]': {
            dataset: { locale: 'en', activeTab: 'radarr' },
            querySelector: key => elements[key],
            addEventListener(type, fn, capture) { listeners[`${type}:${Boolean(capture)}`] = fn; },
        },
        '[data-arrs-content]': content,
        '[data-arrs-subtitle]': node('subtitle'),
    };
    const context = vm.createContext({
        document: {
            querySelector: key => elements[key],
            addEventListener() {},
            createElement: () => ({ attrs: {}, setAttribute(k, v) { this.attrs[k] = v; } }),
        },
        window: { matchMedia: () => ({ matches: false }) },
        AbortController, URLSearchParams, Intl,
        setInterval() {},
        async fetch() { return { ok: true, json: async () => data }; },
    });
    vm.runInContext(read('public/assets/js/i18n.js'), context);
    vm.runInContext(read('public/assets/js/arrs.js'), context);
    await new Promise(resolve => setImmediate(resolve));

    assert.match(node('[data-arrs-part="calendar"]').innerHTML, /data-poster-fallback="FILM"/);
    assert.match(node('[data-arrs-part="wanted"]').innerHTML, /data-poster-fallback="FILM"/);
    const summaryHtml = node('[data-arrs-part="summary"]').innerHTML;
    assert.match(summaryHtml, />\/movies<\/strong>/);
    assert.match(summaryHtml, />\/apps<\/strong>/);
    assert.match(summaryHtml, />Media Array<\/strong>/);
    assert.doesNotMatch(summaryHtml, />UUID=12f417b8/);

    let replaced = null;
    listeners['error:true']({
        target: { tagName: 'IMG', dataset: { posterFallback: 'TV' }, replaceWith(el) { replaced = el; } },
    });
    assert.equal(replaced?.className, 'arrs-poster-fallback');
    assert.equal(replaced?.textContent, 'TV');
});
