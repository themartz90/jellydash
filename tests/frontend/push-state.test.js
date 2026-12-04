'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = fs.readFileSync(path.resolve(__dirname, '..', '..', 'public', 'assets', 'js', 'push.js'), 'utf8');

function classList() {
    const values = new Set();
    return {
        toggle(name, force) { force ? values.add(name) : values.delete(name); },
        contains(name) { return values.has(name); },
    };
}

function toggleElement() {
    const label = { textContent: '' };
    const listeners = {};
    return {
        hidden: true,
        disabled: false,
        attributes: {},
        classList: classList(),
        querySelector(selector) { return selector === '[data-push-state]' ? label : null; },
        addEventListener(name, callback) { listeners[name] = callback; },
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
        click() { return listeners.click.call(this); },
        label,
    };
}

function response(ok, status, error, code) {
    return {
        ok,
        status,
        json: async () => error ? { error, code } : { ok: true },
    };
}

function harness(options = {}) {
    const toggle = toggleElement();
    const requests = [];
    const timers = new Map();
    let nextTimer = 1;
    let permissionRequests = 0;
    let subscription = options.subscription === undefined ? {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/existing',
        keys: { p256dh: 'key', auth: 'secret' },
        options: { applicationServerKey: Uint8Array.from([1]).buffer },
        unsubscribe: async () => true,
    } : options.subscription;
    let subscribeCalls = 0;
    let unsubscribeCalls = 0;
    if (subscription) {
        const unsubscribe = subscription.unsubscribe;
        subscription.unsubscribe = async () => {
            unsubscribeCalls += 1;
            const removed = await unsubscribe();
            if (removed) {
                subscription = null;
            }
            return removed;
        };
    }
    const registration = {
        pushManager: {
            getSubscription: async () => subscription,
            subscribe: async () => {
                subscribeCalls += 1;
                subscription = options.createdSubscription;
                return subscription;
            },
        },
    };
    const notification = {
        permission: options.permission || 'granted',
        requestPermission: async () => {
            permissionRequests += 1;
            return notification.permission;
        },
    };
    const window = {
        JellydashI18n: options.i18n,
        PushManager: function () {},
        Notification: notification,
        atob(value) { return Buffer.from(value, 'base64').toString('binary'); },
        setTimeout(callback) {
            const id = nextTimer++;
            timers.set(id, callback);
            return id;
        },
        clearTimeout(id) { timers.delete(id); },
    };
    const document = {
        documentElement: { lang: options.locale || 'en' },
        querySelector(selector) {
            if (selector === 'meta[name="vapid-public-key"]') {
                return { content: 'AQ' };
            }
            if (selector === 'meta[name="csrf-token"]') {
                return { content: 'csrf' };
            }
            return null;
        },
        querySelectorAll(selector) { return selector === '[data-push-toggle]' ? [toggle] : []; },
    };
    const fetch = async (url, init) => {
        requests.push({ url, init });
        return options.fetch ? options.fetch(url, init, requests.length) : response(true, 200);
    };
    vm.runInNewContext(script, {
        window,
        document,
        navigator: { serviceWorker: { ready: Promise.resolve(registration) } },
        Notification: notification,
        PushManager: window.PushManager,
        fetch,
        AbortController,
        Uint8Array,
        Error,
        JSON,
        Promise,
        console: { warn() {} },
    }, { filename: 'public/assets/js/push.js' });

    return {
        toggle,
        requests,
        get permissionRequests() { return permissionRequests; },
        get subscribeCalls() { return subscribeCalls; },
        get unsubscribeCalls() { return unsubscribeCalls; },
        runTimers() {
            const callbacks = Array.from(timers.values());
            timers.clear();
            callbacks.forEach((callback) => callback());
        },
    };
}

async function settle() {
    for (let index = 0; index < 6; ++index) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

async function testExistingSubscriptionIsConfirmedBeforeShowingOn() {
    const state = harness();
    assert.equal(state.toggle.label.textContent, 'Working…');
    assert.equal(state.toggle.disabled, true);

    state.toggle.click();
    await settle();

    assert.equal(state.permissionRequests, 0);
    assert.equal(state.toggle.label.textContent, 'On');
    assert.equal(state.toggle.attributes['aria-pressed'], 'true');
    assert.deepEqual(state.requests.map((request) => request.url), ['/api/push/subscribe.php']);
    assert.equal(state.subscribeCalls, 0);

    state.toggle.click();
    await settle();
    assert.equal(state.toggle.label.textContent, 'Off');
    assert.deepEqual(state.requests.map((request) => request.url), [
        '/api/push/subscribe.php',
        '/api/push/unsubscribe.php',
    ]);
}

async function testServerRemovalFailureLeavesBrowserEnabledAndShowsAnError() {
    let attempts = 0;
    const state = harness({
        fetch: async (url) => url === '/api/push/unsubscribe.php'
            ? (++attempts === 1 ? response(false, 500, 'Could not remove subscription.') : response(true, 200))
            : response(true, 200),
    });
    await settle();
    assert.equal(state.toggle.label.textContent, 'On');
    state.toggle.click();
    await settle();
    assert.equal(state.unsubscribeCalls, 0);
    assert.equal(state.toggle.label.textContent, 'Could not update. Try again.');
    assert.equal(state.toggle.title, 'Could not remove subscription.');
    assert.equal(state.toggle.attributes['aria-pressed'], 'true');
    state.toggle.click();
    await settle();
    assert.equal(state.unsubscribeCalls, 1);
    assert.equal(state.toggle.label.textContent, 'Off');
}

async function testBrowserRemovalFailureIsNotReportedAsOff() {
    const state = harness({ subscription: {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/still-active',
        options: { applicationServerKey: Uint8Array.from([1]).buffer },
        unsubscribe: async () => false,
    } });
    await settle();
    state.toggle.click();
    await settle();
    assert.equal(state.unsubscribeCalls, 1);
    assert.equal(state.toggle.label.textContent, 'Could not update. Try again.');
}

async function testRotatedKeyReplacesSubscriptionBeforeShowingOn() {
    const old = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/old-key',
        keys: { p256dh: 'old', auth: 'old' },
        options: { applicationServerKey: Uint8Array.from([2]).buffer },
        unsubscribe: async () => true,
    };
    const current = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/new-key',
        keys: { p256dh: 'new', auth: 'new' },
        options: { applicationServerKey: Uint8Array.from([1]).buffer },
        unsubscribe: async () => true,
    };
    const state = harness({ subscription: old, createdSubscription: current });
    await settle();

    assert.equal(state.unsubscribeCalls, 1);
    assert.equal(state.subscribeCalls, 1);
    assert.equal(state.toggle.label.textContent, 'On');
    assert.deepEqual(state.requests.map((request) => request.url), [
        '/api/push/unsubscribe.php',
        '/api/push/subscribe.php',
    ]);
    assert.equal(JSON.parse(state.requests[0].init.body).endpoint, old.endpoint);
    assert.equal(JSON.parse(state.requests[1].init.body).endpoint, current.endpoint);
}

async function testUnknownKeyNeedsUserActionInsteadOfReconfirmingOldSubscription() {
    const old = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/unknown-key',
        keys: { p256dh: 'old', auth: 'old' },
        unsubscribe: async () => true,
    };
    const current = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/new-key',
        keys: { p256dh: 'new', auth: 'new' },
        options: { applicationServerKey: Uint8Array.from([1]).buffer },
        unsubscribe: async () => true,
    };
    const state = harness({ subscription: old, createdSubscription: current });
    await settle();
    assert.equal(state.toggle.label.textContent, 'Could not update. Try again.');
    assert.equal(state.requests.length, 0);
    assert.equal(state.toggle.disabled, false);

    state.toggle.click();
    await settle();
    assert.equal(state.toggle.label.textContent, 'On');
    assert.equal(state.unsubscribeCalls, 1);
    assert.equal(state.subscribeCalls, 1);
}

async function testRotationCanContinueWhenOldServerRowIsAlreadyGone() {
    const old = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/already-gone',
        options: { applicationServerKey: Uint8Array.from([2]).buffer },
        unsubscribe: async () => true,
    };
    const current = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/replaced',
        options: { applicationServerKey: Uint8Array.from([1]).buffer },
        unsubscribe: async () => true,
    };
    const state = harness({
        subscription: old,
        createdSubscription: current,
        fetch: async () => response(true, 200),
    });
    await settle();
    assert.equal(state.toggle.label.textContent, 'On');
    assert.equal(state.subscribeCalls, 1);
}

async function testRotationServerFailureDoesNotShowTheStaleDeviceAsOn() {
    const old = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/old-key',
        options: { applicationServerKey: Uint8Array.from([2]).buffer },
        unsubscribe: async () => true,
    };
    const state = harness({
        subscription: old,
        fetch: async () => response(false, 500, 'Could not remove subscription.'),
    });
    await settle();
    assert.equal(state.toggle.label.textContent, 'Could not update. Try again.');
    assert.equal(state.toggle.disabled, false);
    assert.equal(state.subscribeCalls, 0);
    assert.equal(state.unsubscribeCalls, 0);
}

async function testRotationDoesNotDiscardBrowserSubscriptionOwnedByAnotherAccount() {
    const old = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/other-account',
        options: { applicationServerKey: Uint8Array.from([2]).buffer },
        unsubscribe: async () => true,
    };
    const state = harness({
        subscription: old,
        fetch: async () => response(false, 404, 'No matching notification device was found.'),
    });
    await settle();
    assert.equal(state.unsubscribeCalls, 0);
    assert.equal(state.subscribeCalls, 0);
    assert.equal(state.toggle.label.textContent, 'Could not update. Try again.');
}

async function testRejectedReconciliationStaysRetryable() {
    let subscribeAttempts = 0;
    const state = harness({
        fetch: async (url) => {
            if (url === '/api/push/subscribe.php' && ++subscribeAttempts === 1) {
                return response(false, 409, 'This account has reached its notification device limit.');
            }
            return response(true, 200);
        },
    });
    await settle();

    assert.equal(state.toggle.label.textContent, 'Could not update. Try again.');
    assert.equal(state.toggle.disabled, false);
    assert.equal(state.toggle.title, 'This account has reached its notification device limit.');
    assert.equal(state.requests.some((request) => request.url === '/api/push/test.php'), false);

    state.toggle.click();
    await settle();
    assert.equal(state.permissionRequests, 1);
    assert.equal(state.toggle.label.textContent, 'On');
    assert.deepEqual(state.requests.map((request) => request.url), [
        '/api/push/subscribe.php',
        '/api/push/subscribe.php',
        '/api/push/test.php',
    ]);
}

async function testCzechRecoveryUsesStableCodesAndKeepsUnknownActionableDetails() {
    const labels = {
        'shell.push_csrf': 'Obnovte stránku.',
        'shell.push_account_limit': 'Účet dosáhl limitu zařízení.',
        'shell.push_ownership': 'Zařízení nelze přiřadit k účtu.',
    };
    const i18n = { locale: 'cs', t: key => labels[key] ?? key };
    for (const [status, code, message, expected] of [
        [419, null, 'Refresh the page and try again.', 'Obnovte stránku.'],
        [409, 'account_limit', 'Account has reached its limit.', 'Účet dosáhl limitu zařízení.'],
        [409, 'device_ownership', 'Ownership could not be verified.', 'Zařízení nelze přiřadit k účtu.'],
        [409, 'unknown', 'Contact your administrator to register this device.', 'Contact your administrator to register this device.'],
        [409, 'install_limit', 'This install has reached its device limit.', 'This install has reached its device limit.'],
    ]) {
        const state = harness({ i18n, fetch: async () => response(false, status, message, code) });
        await settle();
        assert.equal(state.toggle.title, expected);
    }
}

async function testMissingBrowserSubscriptionStartsOffAndCanBeEnabled() {
    const createdSubscription = {
        endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/new',
        keys: { p256dh: 'new-key', auth: 'new-secret' },
        unsubscribe: async () => true,
    };
    const state = harness({ subscription: null, createdSubscription });
    await settle();
    assert.equal(state.toggle.label.textContent, 'Off');
    assert.equal(state.requests.length, 0);

    state.toggle.click();
    await settle();
    assert.equal(state.toggle.label.textContent, 'On');
    assert.deepEqual(state.requests.map((request) => request.url), [
        '/api/push/subscribe.php',
        '/api/push/test.php',
    ]);
}

async function testReconciliationNetworkWaitIsBounded() {
    const state = harness({ fetch: async () => new Promise(() => {}) });
    await settle();
    state.runTimers();
    await settle();

    assert.equal(state.toggle.label.textContent, 'Setup timed out. Try again.');
    assert.equal(state.toggle.disabled, false);
}

async function testReconciliationErrorBodyWaitIsBounded() {
    const state = harness({
        fetch: async () => ({ ok: false, status: 409, json: async () => new Promise(() => {}) }),
    });
    await settle();
    assert.equal(state.toggle.label.textContent, 'Working…');
    state.runTimers();
    await settle();

    assert.equal(state.toggle.label.textContent, 'Setup timed out. Try again.');
    assert.equal(state.toggle.disabled, false);
}

async function testLateReconciliationCompletionCannotOverrideRetryAndDisable() {
    let resolveLate;
    let subscribeAttempts = 0;
    const state = harness({
        fetch: async (url) => {
            if (url === '/api/push/subscribe.php' && ++subscribeAttempts === 1) {
                return new Promise((resolve) => { resolveLate = resolve; });
            }
            return response(true, 200);
        },
    });
    await settle();
    state.runTimers();
    await settle();
    assert.equal(state.toggle.label.textContent, 'Setup timed out. Try again.');

    state.toggle.click();
    await settle();
    assert.equal(state.toggle.label.textContent, 'On');
    state.toggle.click();
    await settle();
    assert.equal(state.toggle.label.textContent, 'Off');

    resolveLate(response(true, 200));
    await settle();
    assert.equal(state.toggle.label.textContent, 'Off');
}

async function testCzechTransportFallbackAndAuthFailureStayLocalized() {
    const messages = {
        'shell.push_error': 'Změna se nepodařila. Zkuste to znovu.',
        'shell.server_session_expired': 'Přihlaste se znovu.',
    };
    const results = [
        [{ ok: false, status: 503, json: async () => ({}) }, messages['shell.push_error']],
        [{ ok: false, status: 503, json: async () => { throw new SyntaxError('HTML'); } }, messages['shell.push_error']],
        [response(false, 503, 'Služba je dočasně nedostupná.'), 'Služba je dočasně nedostupná.'],
        [response(false, 401), messages['shell.server_session_expired']],
    ];
    for (const [result, tooltip] of results) {
        const state = harness({ locale: 'cs', i18n: { locale: 'cs', t: (key) => messages[key] || key }, fetch: async () => result });
        await settle();
        assert.equal(state.toggle.title, tooltip);
        assert.equal(state.requests[0].init.headers['X-Jellydash-Locale'], 'cs');
    }
}

(async () => {
    await testCzechTransportFallbackAndAuthFailureStayLocalized();
    await testExistingSubscriptionIsConfirmedBeforeShowingOn();
    await testServerRemovalFailureLeavesBrowserEnabledAndShowsAnError();
    await testBrowserRemovalFailureIsNotReportedAsOff();
    await testRotatedKeyReplacesSubscriptionBeforeShowingOn();
    await testUnknownKeyNeedsUserActionInsteadOfReconfirmingOldSubscription();
    await testRotationCanContinueWhenOldServerRowIsAlreadyGone();
    await testRotationServerFailureDoesNotShowTheStaleDeviceAsOn();
    await testRotationDoesNotDiscardBrowserSubscriptionOwnedByAnotherAccount();
    await testRejectedReconciliationStaysRetryable();
    await testCzechRecoveryUsesStableCodesAndKeepsUnknownActionableDetails();
    await testMissingBrowserSubscriptionStartsOffAndCanBeEnabled();
    await testReconciliationNetworkWaitIsBounded();
    await testReconciliationErrorBodyWaitIsBounded();
    await testLateReconciliationCompletionCannotOverrideRetryAndDisable();
    process.stdout.write('Push state tests passed.\n');
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
