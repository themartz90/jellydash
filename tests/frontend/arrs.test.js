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
