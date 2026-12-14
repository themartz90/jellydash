const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const scriptPath = path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'service-integrations.js');
const scriptSource = fs.readFileSync(scriptPath, 'utf8');

function createElement(attrs = {}) {
    const classes = new Set((attrs.className || '').split(/\s+/).filter(Boolean));
    const listeners = new Map();
    const el = {
        dataset: { ...(attrs.dataset || {}) },
        hidden: Boolean(attrs.hidden),
        disabled: Boolean(attrs.disabled),
        value: attrs.value ?? '',
        checked: Boolean(attrs.checked),
        name: attrs.name ?? '',
        placeholder: attrs.placeholder ?? '',
        textContent: attrs.textContent ?? '',
        attributes: new Map(),
        children: [],
        classList: {
            add: (...names) => names.forEach((n) => classes.add(n)),
            remove: (...names) => names.forEach((n) => classes.delete(n)),
            toggle: (name, force) => {
                if (force === undefined) {
                    if (classes.has(name)) classes.delete(name);
                    else classes.add(name);
                    return classes.has(name);
                }
                if (force) classes.add(name);
                else classes.delete(name);
                return Boolean(force);
            },
            contains: (name) => classes.has(name),
        },
        setAttribute(name, value) {
            this.attributes.set(name, String(value));
        },
        getAttribute(name) {
            return this.attributes.get(name) ?? null;
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        async dispatch(type, event = {}) {
            const list = listeners.get(type) || [];
            for (const fn of list) {
                await fn({ preventDefault() {}, ...event });
            }
        },
        querySelector: () => null,
        querySelectorAll: () => [],
        closest: () => null,
    };
    return el;
}

test('Seerr save, test, and restore update badge, revision, permissions, and clear secret input', async () => {
    const badge = createElement({
        className: 'jellyfin-source-pill is-unconfigured',
        dataset: { environment: 'From .env', database: 'Saved in database', disabled: 'Disabled', unconfigured: 'Not connected' },
        textContent: 'Not connected',
    });
    const sourceText = createElement({
        dataset: { environment: 'Env source', database: 'DB source', disabled: 'Disabled source', unconfigured: 'Unconfigured source' },
    });
    const resultEl = createElement({
        hidden: true,
        dataset: {
            testing: 'Testing...',
            testOk: 'Connected to Seerr.',
            testOkVersion: 'Connected to Seerr {version}.',
            saving: 'Saving...',
            saved: 'Saved.',
            restored: 'Restored.',
            removed: 'Removed.',
            error: 'Error.',
        },
    });
    const urlInput = createElement({ name: 'url', value: 'https://seerr.local' });
    const secretInput = createElement({
        name: 'secret',
        value: 'api-key-1',
        dataset: { placeholderDatabase: 'Saved (blank to keep)', placeholderEnvironment: 'From .env', placeholderEmpty: 'Paste key' },
    });
    const verifyInput = createElement({ name: 'verify_ssl', checked: true });
    const enabledInput = createElement({ name: 'enabled', checked: true });
    const testBtn = createElement({ textContent: 'Test' });
    const removeBtn = createElement({ hidden: true, dataset: { labelRestore: 'Use .env', labelRemove: 'Remove' } });
    const permissionsWrap = createElement({ hidden: true });
    const card = createElement();
    card.querySelector = (sel) => (sel === '[data-seerr-permissions-wrap]' ? permissionsWrap : null);

    const form = createElement();
    form.elements = {
        namedItem: (name) => ({ url: urlInput, verify_ssl: verifyInput, enabled: enabledInput }[name] || null),
    };
    form.querySelectorAll = (sel) => (sel === 'button' ? [testBtn, removeBtn] : []);

    const root = createElement({
        dataset: { csrf: 'csrf-1', locale: 'en', revision: '0', source: 'unconfigured', status: 'unconfigured', hasSecret: 'false' },
    });
    root.closest = (sel) => (sel === '.service-integration-card' ? card : null);
    root.querySelector = (sel) => ({
        '[data-seerr-form]': form,
        '[data-integration-badge]': badge,
        '[data-integration-source]': sourceText,
        '[data-integration-result]': resultEl,
        '[data-seerr-test]': testBtn,
        '[data-seerr-remove]': removeBtn,
        '[data-secret-input]': secretInput,
    }[sel] || null);

    const calls = [];
    const fakeFetch = async (url, init) => {
        const body = JSON.parse(init.body);
        calls.push({ url, body, headers: init.headers });
        if (body.action === 'test') {
            return { ok: true, json: async () => ({ ok: true, version: '3.5.2' }) };
        }
        if (body.action === 'save') {
            return {
                ok: true,
                json: async () => ({
                    ok: true,
                    seerr: {
                        source: 'database',
                        status: 'active',
                        configured: true,
                        enabled: true,
                        url: 'https://seerr.local',
                        verify_ssl: true,
                        has_secret: true,
                        revision: 1,
                        can_restore_environment: true,
                        can_remove: false,
                    },
                }),
            };
        }
        return {
            ok: true,
            json: async () => ({
                ok: true,
                seerr: {
                    source: 'environment',
                    status: 'active',
                    configured: true,
                    enabled: true,
                    url: 'https://env-seerr.local',
                    verify_ssl: true,
                    has_secret: true,
                    revision: 0,
                    can_restore_environment: false,
                    can_remove: false,
                },
            }),
        };
    };

    const document = {
        querySelectorAll: (sel) => (sel === '[data-seerr-connection]' ? [root] : []),
    };

    vm.runInNewContext(scriptSource, { document, fetch: fakeFetch, console });

    await testBtn.dispatch('click');
    assert.equal(resultEl.textContent, 'Connected to Seerr 3.5.2.');
    assert.equal(calls[0].headers['X-CSRF-Token'], 'csrf-1');

    await form.dispatch('submit');
    assert.equal(root.dataset.revision, '1');
    assert.equal(badge.textContent, 'Saved in database');
    assert.equal(secretInput.value, '');
    assert.equal(secretInput.placeholder, 'Saved (blank to keep)');
    assert.equal(permissionsWrap.hidden, false);
    assert.equal(removeBtn.hidden, false);
    assert.equal(removeBtn.textContent, 'Use .env');

    await removeBtn.dispatch('click');
    assert.equal(root.dataset.source, 'environment');
    assert.equal(badge.textContent, 'From .env');
    assert.equal(urlInput.value, 'https://env-seerr.local');
    assert.equal(resultEl.textContent, 'Restored.');
    assert.equal(removeBtn.hidden, true);
});

test('Notification channel toggle, save, and test update active badge and summary', async () => {
    const activeBadge = createElement({
        className: 'jellyfin-source-pill is-unconfigured',
        dataset: { activeLabel: '{count} active', noneLabel: 'Not connected' },
        textContent: 'Not connected',
    });
    const toggleBtn = createElement({
        dataset: { labelConfigure: 'Configure', labelEdit: 'Edit', labelClose: 'Close' },
        textContent: 'Configure',
    });
    const panel = createElement({ hidden: true });
    const badge = createElement({
        className: 'jellyfin-source-pill is-unconfigured',
        dataset: { environment: 'From .env', database: 'Saved in database', disabled: 'Disabled', incomplete: 'Incomplete', unconfigured: 'Not connected' },
    });
    const summaryEl = createElement({ hidden: true });
    const resultEl = createElement({
        hidden: true,
        dataset: { testing: 'Sending...', testOk: 'Sent.', saving: 'Saving...', saved: 'Saved.', restored: 'Restored.', removed: 'Removed.', error: 'Error.' },
    });
    const chatIdInput = createElement({ name: 'field_chat_id', value: '424242' });
    const secretInput = createElement({
        name: 'secret',
        value: 'bot-token-xyz',
        dataset: { placeholderDatabase: 'Saved', placeholderEnvironment: 'Env', placeholderEmpty: 'Token' },
    });
    const enabledInput = createElement({ name: 'enabled', checked: true });
    const testBtn = createElement({ textContent: 'Send test' });
    const removeBtn = createElement({ hidden: true, dataset: { labelRestore: 'Use .env', labelRemove: 'Remove' } });

    const form = createElement();
    form.elements = {
        namedItem: (name) => ({ enabled: enabledInput }[name] || null),
    };
    form.querySelectorAll = (sel) => {
        if (sel === 'input[name^="field_"]') return [chatIdInput];
        if (sel === 'button') return [testBtn, removeBtn];
        return [];
    };

    const item = createElement({
        dataset: { notifyChannel: 'telegram', revision: '0', source: 'unconfigured', status: 'unconfigured', hasSecret: 'false' },
    });
    item.querySelector = (sel) => ({
        '[data-channel-toggle]': toggleBtn,
        '[data-channel-panel]': panel,
        '[data-channel-form]': form,
        '[data-integration-badge]': badge,
        '[data-channel-summary]': summaryEl,
        '[data-integration-result]': resultEl,
        '[data-channel-test]': testBtn,
        '[data-channel-remove]': removeBtn,
        '[data-secret-input]': secretInput,
    }[sel] || null);

    const card = createElement({ dataset: { csrf: 'csrf-2', locale: 'en' } });
    card.querySelector = (sel) => (sel === '[data-notify-active-badge]' ? activeBadge : null);
    card.querySelectorAll = (sel) => (sel === '[data-notify-channel]' ? [item] : []);

    const fakeFetch = async (_url, init) => {
        const body = JSON.parse(init.body);
        if (body.action === 'save') {
            return {
                ok: true,
                json: async () => ({
                    ok: true,
                    active_count: 1,
                    channel: {
                        channel: 'telegram',
                        source: 'database',
                        status: 'active',
                        configured: true,
                        enabled: true,
                        fields: { chat_id: '424242' },
                        has_secret: true,
                        revision: 1,
                        can_restore_environment: false,
                        can_remove: true,
                        summary: 'Chat 424242',
                    },
                }),
            };
        }
        return { ok: true, json: async () => ({ ok: true }) };
    };

    const document = {
        querySelectorAll: (sel) => (sel === '[data-notification-channels]' ? [card] : []),
    };

    vm.runInNewContext(scriptSource, { document, fetch: fakeFetch, console });

    await toggleBtn.dispatch('click');
    assert.equal(panel.hidden, false);
    assert.equal(toggleBtn.textContent, 'Close');
    assert.equal(toggleBtn.getAttribute('aria-expanded'), 'true');

    await form.dispatch('submit');
    assert.equal(activeBadge.textContent, '1 active');
    assert.equal(summaryEl.textContent, 'Chat 424242');
    assert.equal(summaryEl.hidden, false);
    assert.equal(secretInput.value, '');
    assert.equal(removeBtn.hidden, false);
    assert.equal(removeBtn.textContent, 'Remove');

    await testBtn.dispatch('click');
    assert.equal(resultEl.textContent, 'Sent.');
});
