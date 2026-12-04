'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/recap.js'), 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

function node(tag = 'div', attrs = {}) {
    const classes = new Set();
    return {
        tag, textContent: '', hidden: false, tabIndex: 0, value: '', children: [], attrs: { ...attrs }, listeners: {}, style: {},
        dataset: {}, className: '',
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            contains: (name) => classes.has(name),
            toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
        },
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
        setAttribute(name, value) { this.attrs[name] = value; },
        removeAttribute(name) { delete this.attrs[name]; },
        addEventListener(name, callback) { (this.listeners[name] ??= []).push(callback); },
        dispatch(name, event = {}) { (this.listeners[name] || []).forEach((callback) => callback({ preventDefault() {}, ...event })); },
        focus() { focused = this; },
        querySelector(selector) { return this.parts?.[selector] ?? null; },
    };
}

let focused = null;

function harness({ viewer = '', locale = 'en', translate = null } = {}) {
    focused = null;
    const days = [1, 2, 3, 4, 5].map((day) => {
        const button = node('button');
        button.dataset.dayDetail = `${day} August · ${day === 2 ? 'No recorded viewing' : '1h'}`;
        if (day !== 2) Object.assign(button.dataset, { day: String(day), dayLabel: `Day ${day}`, daySummary: `${day} plays · 1h` });
        button.tabIndex = day === 1 ? 0 : -1;
        return button;
    });
    const detail = node('p');
    const picker = node('select');
    const panel = node('div');
    panel.hidden = true;
    panel.dataset.month = '2026-08';
    panel.dataset.viewer = viewer;
    panel.parts = {
        '[data-day-history-label]': node('strong'),
        '[data-day-history-summary]': node('span'),
        '[data-day-history-status]': node('p'),
        '[data-day-plays]': node('ol'),
        '[data-day-more]': node('button'),
        '[data-day-history-close]': node('button'),
    };
    const document = {
        documentElement: { lang: locale },
        querySelectorAll(selector) { return selector === '[data-day-detail]' ? days : []; },
        querySelector(selector) {
            return { '[data-chart-detail]': detail, '[data-day-picker]': picker, '[data-day-history]': panel }[selector] ?? null;
        },
        createElement: (tag) => node(tag),
    };
    const timers = [];
    const requests = [];
    const window = {
        setTimeout(callback) { timers.push(callback); return timers.length; },
        clearTimeout(id) { if (id) timers[id - 1] = null; },
    };
    if (translate) window.JellydashI18n = { t: translate };
    const fetch = (url, options) => new Promise((resolve, reject) => {
        const request = { url, options, resolve: (payload, status = 200) => resolve({ ok: status === 200, status, json: async () => payload }), reject };
        requests.push(request);
        options.signal.addEventListener('abort', () => reject(Object.assign(new Error('Aborted'), { name: 'AbortError' })));
    });
    vm.runInNewContext(source, { document, window, fetch, AbortController, URLSearchParams, Number, String, Math, Map, Array, Error });

    return {
        days, detail, picker, panel, requests,
        list: panel.parts['[data-day-plays]'],
        more: panel.parts['[data-day-more]'],
        status: panel.parts['[data-day-history-status]'],
        runTimers() { timers.splice(0).forEach((callback) => callback?.()); },
    };
}

const entry = (title) => ({ time: '21:40', user: 'Sam', initials: 'S', avatarUrl: '/api/image.php?user=user-sam&maxWidth=80', title, detail: 'Movie', duration: '1h', estimated: false, poster: null });
const page = (titles, number = 1, hasMore = false) => ({ entries: titles.map(entry), page: number, hasMore });
const titles = (list) => list.children.map((item) => item.children[3].children[0].textContent);

(async () => {
    const translate = (key) => ({'recap.auth_expired': 'CS AUTH', 'recap.offline': 'CS OFFLINE'})[key] || key;
    let failed = harness({ locale: 'cs', translate });
    failed.days[0].dispatch('click');
    failed.requests[0].resolve({error: 'Authentication required.'}, 401);
    await flush(); await flush();
    assert.equal(failed.status.textContent, 'CS AUTH');
    assert.equal(failed.more.hidden, false);
    failed = harness({ locale: 'cs', translate });
    failed.days[0].dispatch('click');
    failed.requests[0].reject(new TypeError('Failed to fetch'));
    await flush(); await flush();
    assert.equal(failed.status.textContent, 'CS OFFLINE');
    assert.equal(failed.more.hidden, false);
    // A click loads only that day, with the viewer filter.
    let ui = harness({ viewer: 'Alex Smith', locale: 'cs' });
    ui.days[4].dispatch('click');
    assert.equal(ui.panel.hidden, false);
    assert.equal(ui.requests.length, 1);
    assert.equal(ui.requests[0].options.headers['X-Jellydash-Locale'], 'cs');
    const params = new URL(ui.requests[0].url, 'http://dashboard.test').searchParams;
    assert.equal(new URL(ui.requests[0].url, 'http://dashboard.test').pathname, '/api/recap-day.php');
    assert.deepEqual([params.get('month'), params.get('day'), params.get('page'), params.get('viewer')], ['2026-08', '5', '1', 'Alex Smith']);
    assert.equal(ui.status.textContent, 'Loading History…');
    ui.requests[0].resolve(page(['<b>Dune</b>', 'Heat'], 1, true));
    await flush();
    assert.deepEqual(titles(ui.list), ['<b>Dune</b>', 'Heat'], 'Titles are rendered as text.');
    assert.equal(ui.more.hidden, false);
    assert.equal(ui.panel.parts['[data-day-history-label]'].textContent, 'Day 5');
    assert.deepEqual(ui.days.map((day) => day.tabIndex), [-1, -1, -1, -1, 0], 'The selected day is the only tab stop in the chart.');

    // Load more appends the next page.
    ui.more.dispatch('click');
    assert.equal(new URL(ui.requests[1].url, 'http://dashboard.test').searchParams.get('page'), '2');
    ui.requests[1].resolve(page(['Arrival'], 2, false));
    await flush();
    assert.deepEqual(titles(ui.list), ['<b>Dune</b>', 'Heat', 'Arrival']);
    assert.equal(ui.more.hidden, true);

    // Focus alone does not change the selected day, so tabbing towards History keeps it open.
    assert.equal(ui.days[3].listeners.focus, undefined);
    ui.days[3].focus();
    assert.equal(ui.days[4].classList.contains('is-selected'), true);
    assert.equal(ui.panel.hidden, false);

    // Arrow keys move between days and only fetch the day they stop on.
    ui = harness();
    ui.days[0].dispatch('click');
    ui.requests[0].resolve(page(['First']));
    await flush();
    ui.days[0].dispatch('keydown', { key: 'ArrowRight' });
    ui.days[1].dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(focused, ui.days[2]);
    assert.equal(ui.days[2].classList.contains('is-selected'), true);
    assert.equal(ui.requests.length, 1, 'Moving with the keyboard waits before fetching.');
    ui.runTimers();
    assert.equal(ui.requests.length, 2);
    assert.equal(new URL(ui.requests[1].url, 'http://dashboard.test').searchParams.get('day'), '3');
    ui.requests[1].resolve(page(['Third']));
    await flush();
    assert.deepEqual(titles(ui.list), ['Third']);

    // A day without recorded viewing hides the panel; going back to a loaded day reuses it.
    ui.days[1].dispatch('click');
    assert.equal(ui.panel.hidden, true);
    ui.days[0].dispatch('click');
    assert.equal(ui.requests.length, 2, 'A loaded day is not requested again.');
    assert.deepEqual(titles(ui.list), ['First']);
    ui.days[0].dispatch('keydown', { key: 'End' });
    assert.equal(focused, ui.days[4]);

    // Errors keep the panel open and offer a retry.
    ui = harness();
    ui.days[0].dispatch('click');
    ui.requests[0].resolve({ error: 'History for this day could not be loaded. Try again shortly.' }, 503);
    await flush();
    assert.equal(ui.status.textContent, 'History for this day could not be loaded. Try again shortly.');
    assert.equal(ui.more.textContent, 'Try again');
    ui.more.dispatch('click');
    assert.equal(new URL(ui.requests[1].url, 'http://dashboard.test').searchParams.get('page'), '1');

    // Closing clears the selection and returns focus to the chart.
    ui.panel.parts['[data-day-history-close]'].dispatch('click');
    assert.equal(ui.panel.hidden, true);
    assert.equal(ui.days[0].classList.contains('is-selected'), false);
    assert.equal(focused, ui.days[0]);

    console.log('Recap day History frontend tests passed.');
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
