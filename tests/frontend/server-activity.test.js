'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function node(tag = 'div', text = '') {
    return {
        tag, textContent: text, value: '', hidden: false, disabled: false, children: [], attrs: {}, listeners: {},
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
        setAttribute(name, value) { this.attrs[name] = value; },
        addEventListener(name, callback) { this.listeners[name] = callback; },
        get options() { return this.children; },
    };
}

const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/server-activity.js'), 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));
const NOW = 1791374430000;
const ready = (data) => ({ state: 'ready', stale: false, updated_at: NOW / 1000, data, message: '' });
const overview = { timezone: 'UTC', server: ready({ name: 'Studio', version: '10.11.0', url: 'http://jellyfin.test/web/' }), tasks: ready({ running: [], recent: [] }) };
const events = (overrides = {}) => ready({ anchor: NOW / 1000, page: 1, pages: 3, items: [{ timestamp: NOW / 1000 - 30, name: '<img src=x onerror=alert(1)>', type: 'TaskCompleted', severity: 'Information', has_user: false }], types: ['TaskCompleted', 'PluginUpdated'], total: 70, timezone: 'UTC', ...overrides });

function harness({ locale, i18n, formats = Intl, serverId = '' } = {}) {
    const nodes = {};
    for (const name of ['filters', 'refresh', 'type', 'server-name', 'server-meta', 'open-jellyfin', 'server-state', 'running', 'recent-tasks', 'events', 'pagination', 'coverage', 'tasks-message', 'events-message', 'task-count', 'event-count', 'event-summary', 'server', 'server-message', 'task-results', 'page-label', 'prev', 'next', 'updated', 'range', 'custom-dates']) nodes[name] = node();
    for (const name of ['server', 'running', 'events']) nodes[name].attrs['aria-busy'] = 'true';
    const controls = { range: nodes.range, type: nodes.type, severity: node(), actor: node(), start: node(), end: node() };
    nodes.filters.elements = Object.assign(Object.values(controls), controls);
    nodes.type.children = [Object.assign(node('option', 'All types'), { value: '' })];
    const requests = [];
    const timers = [];
    let now = NOW;
    const root = Object.assign(node(), { dataset: { serverId } });
    const document = { ...(locale ? { documentElement: { lang: locale } } : {}), hidden: false, listeners: {}, querySelector(selector) { return selector === '[data-server-activity-root]' ? root : nodes[selector.slice(15, -1)]; }, createElement: node, createElementNS: (_, tag) => node(tag), createTextNode: (text) => node('#text', text), addEventListener(name, callback) { this.listeners[name] = callback; } };
    const window = { JellydashI18n: i18n, location: { href: 'http://dashboard.test/server-activity', search: '' }, listeners: {}, setTimeout: () => 1, clearTimeout() {}, setInterval: (callback) => timers.push(callback), addEventListener(name, callback) { this.listeners[name] = callback; }, history: { pushState() {}, replaceState() {} } };
    class TestDate extends Date { static now() { return now; } }
    const context = { document, window, Date: TestDate, Intl: formats, URL, URLSearchParams, AbortController, Error, Number, JSON, Option: function (text, value) { return Object.assign(node('option', text), { value }); }, FormData: function () { return Object.entries(controls).filter(([, control]) => !control.disabled).map(([name, control]) => [name, control.value]); }, fetch(url, options) { return new Promise((resolve, reject) => { const request = { url, options, reject, resolve: (payload, status = 200) => resolve({ status, ok: status === 200, json: async () => payload }) }; requests.push(request); options.signal.addEventListener('abort', () => reject(Object.assign(new Error('Aborted'), { name: 'AbortError' }))); }); } };
    vm.runInNewContext(source, context);
    return { nodes, requests, document, window, tick(ms) { now += ms; timers.forEach((callback) => callback()); } };
}

(async () => {
    const catalog = require('../../locales/de/server_activity.json');
    const labels = new Map(catalog.map(entry => [entry.key, entry.text]));
    const german = harness({ locale: 'de', i18n: { formatTag: 'de-DE', tOr: (key, fallback) => labels.get(key) ?? fallback } });
    const types = ['SessionStarted', 'SessionEnded', 'VideoPlaybackStopped', 'CustomPlugin.Event'];
    const expectedTypes = ['Sitzung gestartet', 'Sitzung beendet', 'Wiedergabe beendet', 'Custom Plugin Event'];
    german.requests[0].resolve(overview);
    german.requests[1].resolve(events({ types, items: types.map(type => ({
        timestamp: NOW / 1000, name: 'Original ' + type, type, severity: 'Information', has_user: false,
    })) }));
    await flush();
    for (const [index, type] of types.entries()) {
        assert.equal(german.nodes.type.options.find(option => option.value === type).textContent, expectedTypes[index]);
        const row = german.nodes.events.children[index + 1].children[2];
        assert.equal(row.children[0].textContent, 'Original ' + type);
        assert.equal(row.children[1].children[0].textContent, expectedTypes[index]);
    }
    german.nodes.type.value = types[2];
    german.nodes.filters.listeners.submit({ preventDefault() {} });
    assert.match(german.requests.at(-1).url, /type=VideoPlaybackStopped/);

    const cached = harness();
    const previousUpdate = NOW / 1000 - 125;
    const lastSuccess = new Intl.DateTimeFormat(undefined, { timeZone: 'UTC', year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(new Date(previousUpdate * 1000));
    const stale = (section) => ({ ...section, state: 'unavailable', stale: true, updated_at: previousUpdate, message: 'Jellyfin could not be reached.' });
    cached.requests[0].resolve({ ...overview, tasks: stale(overview.tasks) });
    cached.requests[1].resolve(stale(events({ items: [], total: 0, pages: 1 })));
    await flush();
    assert.match(cached.nodes.updated.textContent, /^Refresh attempted /, 'A new request must not imply cached sections are fresh.');
    assert.equal(cached.nodes['server-message'].hidden, true, 'A fresh section keeps its normal state when another section is stale.');
    for (const name of ['tasks-message', 'events-message']) {
        assert.ok(cached.nodes[name].textContent.includes(lastSuccess), 'Stale sections show their original successful update time.');
        assert.match(cached.nodes[name].textContent, /Jellyfin could not be reached\./, 'Keep the existing failure explanation.');
    }
    assert.equal(cached.nodes.running.children[0].children[0].textContent, 'No tasks were running', 'A stale empty snapshot must use past-tense wording.');
    assert.match(cached.nodes.running.children[0].children[1].textContent, /Current task activity is unavailable/);
    cached.nodes.refresh.listeners.click();
    cached.requests.at(-2).resolve({ ...overview, server: stale(overview.server) });
    cached.requests.at(-1).resolve(events());
    await flush();
    assert.ok(cached.nodes['server-message'].textContent.includes(lastSuccess));
    assert.equal(cached.nodes['tasks-message'].hidden, true, 'Recovered sections clear stale warnings.');
    assert.equal(cached.nodes['events-message'].hidden, true);
    assert.equal(cached.nodes.running.children[0].children[0].textContent, 'No tasks are running');
    cached.nodes.refresh.listeners.click();
    cached.requests.at(-2).resolve({ ...overview, tasks: { ...stale(overview.tasks), updated_at: null } });
    cached.requests.at(-1).resolve(events());
    await flush();
    assert.match(cached.nodes['tasks-message'].textContent, /update time is unavailable/, 'Missing source time is not replaced with the request time.');

    const staleEvents = harness();
    staleEvents.requests[0].resolve(overview);
    staleEvents.requests[1].resolve(stale(events()));
    await flush();
    assert.match(staleEvents.nodes.updated.textContent, /^Refresh attempted /, 'Stale activity is not hidden by a fresh overview.');
    staleEvents.nodes.refresh.listeners.click();
    staleEvents.requests.at(-1).resolve(events());
    staleEvents.requests.at(-2).resolve(overview);
    await flush();
    assert.match(staleEvents.nodes.updated.textContent, /^Checked /, 'A recovered page clears the incomplete-refresh label.');

    const selectedServer = 'e'.repeat(32);
    const h = harness({ serverId: selectedServer });
    assert.equal(h.requests.length, 2);
    h.tick(5000);
    assert.equal(h.requests.length, 2, 'Polling must allow a slow initial request to finish.');
    h.requests[0].resolve(overview); h.requests[1].resolve(events());
    await flush();
    assert.equal(h.nodes['event-count'].textContent, '70 events');
    assert.equal(h.nodes.events.children[1].children[2].children[0].textContent, '<img src=x onerror=alert(1)>', 'Remote text is inserted literally.');

    h.nodes.type.value = 'PluginUpdated';
    h.nodes.refresh.listeners.click();
    h.requests[2].resolve(overview); h.requests[3].resolve(events({ types: ['TaskCompleted', 'NewType'] }));
    await flush();
    assert.equal(h.nodes.type.value, 'PluginUpdated', 'Refresh preserves the draft selection.');
    assert.ok(h.nodes.type.options.some((option) => option.value === 'PluginUpdated'));

    h.nodes.next.listeners.click();
    const interrupted = h.requests.at(-1);
    assert.match(interrupted.url, /page=2/);
    h.document.hidden = true; h.document.listeners.visibilitychange();
    await flush();
    assert.equal(h.nodes['event-count'].textContent, '70 events', 'Visibility cancellation preserves the current rows.');
    h.document.hidden = false; h.document.listeners.visibilitychange();
    const resumed = h.requests.at(-1);
    assert.match(resumed.url, /page=2/);
    assert.equal(new URL(resumed.url, 'http://dashboard.test').searchParams.get('anchor'), String(NOW / 1000));
    h.requests.at(-2).resolve(overview); resumed.resolve(events({ page: 2 }));
    await flush();
    assert.equal(h.nodes['page-label'].textContent, 'Page 2 of 3');

    h.nodes.refresh.listeners.click();
    const old = h.requests.at(-1);
    h.nodes.refresh.listeners.click();
    old.resolve(events({ total: 999 }));
    h.requests.at(-2).resolve(overview); h.requests.at(-1).resolve(events({ total: 12 }));
    await flush();
    assert.equal(h.nodes['event-count'].textContent, '12 events', 'An older request cannot replace newer results.');

    h.nodes.refresh.listeners.click();
    h.requests.at(-1).resolve({}, 403);
    await flush();
    assert.equal(h.nodes.refresh.disabled, true);
    assert.equal(h.nodes['updated'].textContent, 'Access denied');
    for (const name of ['server', 'running', 'events']) assert.equal(h.nodes[name].attrs['aria-busy'], 'false');
    assert.equal(h.nodes['open-jellyfin'].hidden, true);
    assert.equal(h.nodes['event-count'].textContent, '');
    const count = h.requests.length; h.tick(60000);
    assert.equal(h.requests.length, count, 'Access denial stops polling.');
    for (const request of h.requests) {
        assert.equal(new URL(request.url, 'http://dashboard.test').searchParams.get('server'), selectedServer);
    }
    assert.ok(cached.requests.every((request) => !new URL(request.url, 'http://dashboard.test').searchParams.has('server')));
    const expired = harness();
    expired.requests[0].resolve({}, 401);
    await flush();
    assert.equal(expired.nodes.updated.textContent, 'Sign in required');
    assert.equal(expired.nodes.events.children[1].href, '/login');
    for (const name of ['server', 'running', 'events']) assert.equal(expired.nodes[name].attrs['aria-busy'], 'false');

    const fallback = harness({
        locale: 'cs',
        i18n: { formatTag: 'cs-CZ', tOr: (key, text) => key === 'server_activity.load_error' ? 'Aktivitu se nepodařilo načíst. Zkuste to znovu.' : text },
        formats: {
            DateTimeFormat: function (language, options) {
                if (options.timeZone === 'Factory') throw new RangeError('Unsupported timezone');
                return new Intl.DateTimeFormat(language, options);
            },
        },
    });
    const factoryEvent = events({ timezone: 'Factory' });
    const eventTimestamp = factoryEvent.data.items[0].timestamp;
    const offset = 5400;
    assert.equal(fallback.requests[1].options.headers['X-Jellydash-Locale'], 'cs');
    fallback.requests[0].resolve({ ...overview, timezone: 'Factory', timezone_offset: 3600 });
    fallback.requests[1].resolve({ ...factoryEvent, timezone: 'Factory', timezone_offset: 3600, timezone_offsets: { [eventTimestamp]: offset } });
    await flush();
    const expected = new Intl.DateTimeFormat('cs-CZ', { timeZone: 'UTC', hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date((eventTimestamp + offset) * 1000));
    assert.equal(fallback.nodes.events.children[1].children[0].textContent, expected);
    assert.equal(fallback.nodes.events.children[1].children[0].dateTime, new Date(eventTimestamp * 1000).toISOString());
    fallback.nodes.refresh.listeners.click();
    fallback.requests.at(-1).reject(new TypeError('Failed to fetch'));
    await flush();
    assert.equal(fallback.nodes['events-message'].textContent, 'Aktivitu se nepodařilo načíst. Zkuste to znovu.');
    console.log('Server Activity frontend tests passed.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
