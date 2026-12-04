'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const script = fs.readFileSync(path.resolve(__dirname, '..', '..', 'public', 'assets', 'js', 'history-library-upgrade.js'), 'utf8');
const pending = { required: true, state: 'pending', total: 3, processed: 0, percent: 0, busy: false };
const running = { ...pending, state: 'running', processed: 1, percent: 33 };
function element() {
    const listeners = {};
    return {
        hidden: false, textContent: '', style: {}, attributes: {},
        addEventListener(name, callback) { listeners[name] = callback; },
        setAttribute(name, value) { this.attributes[name] = value; },
        focus() {},
        click() { if (listeners.click) listeners.click(); },
        event(name) { if (listeners[name]) listeners[name]({ preventDefault() {} }); },
    };
}
function deferred() {
    let resolve;
    const promise = new Promise((done) => { resolve = done; });
    return { promise, resolve };
}
function harness(onFetch, translate) {
    const nodes = new Map();
    const child = (selector) => {
        if (!nodes.has(selector)) nodes.set(selector, element());
        return nodes.get(selector);
    };
    const dialog = Object.assign(element(), {
        open: false,
        querySelector: child, dataset: { localized: translate ? 'true' : 'false' },
        showModal() { this.open = true; },
        close() { this.open = false; },
    });
    const reopen = element();
    reopen.hidden = true;
    const timers = new Map();
    let nextTimer = 1;
    const requests = [];
    const window = {
        setTimeout(callback, delay) { const id = nextTimer++; timers.set(id, { callback, delay }); return id; },
        clearTimeout(id) { timers.delete(id); },
    };
    if (translate) window.JellydashI18n = { t: translate };
    vm.runInNewContext(script, {
        document: {
            documentElement: { lang: translate ? 'cs' : 'en' },
            querySelector(selector) {
                if (selector === '[data-history-library-upgrade]') return dialog;
                if (selector === '[data-history-library-upgrade-reopen]') return reopen;
                if (selector === 'meta[name="csrf-token"]') return { content: 'csrf' };
                return null;
            },
        },
        window, AbortController,
        fetch: (url, options) => {
            requests.push(options.method);
            return onFetch(options.method, requests.length, options.signal, options.headers);
        },
        Promise,
        Number,
        Math,
        String,
        Error,
    }, { filename: 'public/assets/js/history-library-upgrade.js' });
    return {
        dialog, reopen, requests, ready: window.jellydashUpgradeReady, child,
        get timerCount() { return [...timers.values()].filter(({ delay }) => delay < 15000).length; },
        hide() { child('[data-history-library-upgrade-hide]').click(); },
        tick(timeout = false) {
            for (const [id, { callback, delay }] of [...timers.entries()]) {
                if ((delay === 15000) !== timeout) continue;
                timers.delete(id);
                callback();
            }
        },
    };
}
async function testHungRequestsAreBoundedAndRetryChecksStatusBeforeWriting() {
    const hang = (signal) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(signal.reason), { once: true });
    });
    const stalledStatus = harness((method, count, signal) => hang(signal));
    stalledStatus.tick(true);
    await stalledStatus.ready;
    assert.equal(stalledStatus.dialog.open, false);
    const ui = harness((method, count, signal) => {
        if (count === 1) return Promise.resolve(response(pending));
        if (method === 'POST') return hang(signal);
        return Promise.resolve(response({ ...running, required: false, state: 'complete' }));
    });
    await settle();
    ui.tick();
    assert.deepEqual(ui.requests, ['GET', 'POST']);
    ui.tick(true);
    await settle();
    assert.match(ui.child('[data-history-library-upgrade-summary]').textContent, /timed out/);
    ui.child('[data-history-library-upgrade-retry]').click();
    await settle();
    assert.deepEqual(ui.requests, ['GET', 'POST', 'GET']);
    assert.equal(ui.child('[data-history-library-upgrade-title]').textContent, 'History update complete');
    assert.equal(ui.timerCount, 0);
}
function response(payload) {
    return { ok: true, json: async () => payload };
}
async function settle() {
    for (let index = 0; index < 6; ++index) await new Promise((resolve) => setImmediate(resolve));
}
async function testHiddenDialogDoesNotContinuePostingAfterPendingResponse() {
    const firstPost = deferred();
    const secondPost = deferred();
    let postCount = 0;
    const ui = harness((method) => method === 'GET'
        ? Promise.resolve(response(pending))
        : (++postCount === 1 ? firstPost.promise : secondPost.promise));
    await settle();
    assert.equal(ui.dialog.open, true);
    ui.tick();
    await settle();
    assert.equal(postCount, 1);
    ui.hide();
    assert.equal(ui.dialog.open, false);
    firstPost.resolve(response(running));
    await settle();
    assert.equal(ui.timerCount, 0);
    ui.tick();
    assert.equal(postCount, 1);
    ui.reopen.click();
    await settle();
    ui.tick();
    await settle();
    assert.equal(postCount, 2);
    secondPost.resolve(response(running));
    await settle();
    assert.equal(ui.timerCount, 1);
    ui.hide();
    assert.equal(ui.timerCount, 0);
}
async function testOverlappingOldResponseCannotStartAnotherLoopAfterReopen() {
    const oldPost = deferred();
    const newPost = deferred();
    let postCount = 0;
    const ui = harness((method) => method === 'GET'
        ? Promise.resolve(response(pending))
        : (++postCount === 1 ? oldPost.promise : newPost.promise));
    await settle();
    ui.tick();
    await settle();
    ui.hide();
    ui.reopen.click();
    await settle();
    ui.tick();
    await settle();
    assert.equal(postCount, 2);
    oldPost.resolve(response(running));
    await settle();
    assert.equal(ui.timerCount, 0);
    newPost.resolve(response(running));
    await settle();
    assert.equal(ui.timerCount, 1);
    ui.hide();
}
async function testLocalizedProgressAndSafeFallback() {
    const translations = {
        'history_upgrade.progress': (p) => `Progress ${p.processed}/${p.count}`,
        'history_upgrade.checked': (p) => `Checked localized ${p.count}`,
        'history_upgrade.complete_title': () => 'Finished localized',
    };
    const ui = harness(() => Promise.resolve(response(pending)), (key, params) =>
        translations[key] ? translations[key](params) : key);
    await settle();
    assert.equal(ui.child('[data-history-library-upgrade-count]').textContent, 'Progress 0/3');
    ui.tick();
    await settle();
    assert.equal(ui.child('[data-history-library-upgrade-title]').textContent, 'Updating your History');
    ui.hide();
    const bad = harness(() => Promise.resolve(response(pending)), () => { throw new Error('invalid payload'); });
    await settle();
    assert.equal(bad.child('[data-history-library-upgrade-count]').textContent, 'Checking 0 of 3 plays');
    bad.hide();
}
async function testExpiredAuthenticationCanRetryWithoutChangingAccess() {
    const ui = harness((method, n, signal, headers) => {
        assert.equal(headers['X-Jellydash-Locale'], 'cs');
        return Promise.resolve(n === 1 ? response(pending) : {
            ok: false, status: 401, json: async () => ({ error: 'Authentication required.' })
        });
    }, (key) => key === 'history_upgrade.auth_error' ? 'Authentication localized' : key);
    await settle();
    ui.tick();
    await settle();
    assert.equal(ui.child('[data-history-library-upgrade-summary]').textContent, 'Authentication localized');
    assert.equal(ui.child('[data-history-library-upgrade-error]').hidden, false);
    assert.deepEqual(ui.requests, ['GET', 'POST']);
    ui.child('[data-history-library-upgrade-retry]').click();
    await settle();
    assert.deepEqual(ui.requests, ['GET', 'POST', 'GET']);
    assert.equal(ui.child('[data-history-library-upgrade-summary]').textContent, 'Authentication localized');
    ui.hide();
}

(async () => {
    await testExpiredAuthenticationCanRetryWithoutChangingAccess();
    await testLocalizedProgressAndSafeFallback();
    await testHiddenDialogDoesNotContinuePostingAfterPendingResponse();
    await testOverlappingOldResponseCannotStartAnotherLoopAfterReopen();
    await testHungRequestsAreBoundedAndRetryChecksStatusBeforeWriting();
    process.stdout.write('History upgrade state tests passed.\n');
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
