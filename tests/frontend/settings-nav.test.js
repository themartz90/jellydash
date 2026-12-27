'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function makeClassList() {
    const items = new Set();
    return {
        add(name) { items.add(name); },
        remove(name) { items.delete(name); },
        contains(name) { return items.has(name); },
    };
}

function makeTab(id, label, active) {
    const attrs = {
        href: '/settings?section=' + id,
        'data-settings-tab': id,
    };
    if (active) {
        attrs['aria-current'] = 'page';
    }
    const listeners = {};
    const labelNode = { textContent: label };
    const iconSvg = { iconId: id, cloneNode() { return { iconId: id }; } };
    return {
        textContent: label,
        getAttribute(name) { return attrs[name] ?? null; },
        setAttribute(name, value) { attrs[name] = String(value); },
        removeAttribute(name) { delete attrs[name]; },
        querySelector(selector) {
            if (selector === '[data-settings-tab-label]') return labelNode;
            if (selector === '[data-settings-tab-icon] svg') return iconSvg;
            return null;
        },
        addEventListener(type, cb) { listeners[type] = cb; },
        trigger(type, event) { if (listeners[type]) listeners[type](event); },
    };
}

function makePanel(id, hidden) {
    return {
        id,
        hidden,
        getAttribute(name) { return name === 'data-settings-panel' ? id : null; },
    };
}

function makeAnchorTarget(panel) {
    return {
        scrolled: 0,
        closest(selector) { return selector === '[data-settings-panel]' ? panel : null; },
        scrollIntoView() { this.scrolled++; },
    };
}

function boot({ search = '', hash = '', initialSection = 'general', sections = ['general', 'connections', 'notifications', 'tracking', 'data', 'system'] } = {}) {
    const labels = {
        general: 'General',
        connections: 'Connections',
        notifications: 'Notifications',
        tracking: 'Tracking & Exclusions',
        data: 'Data & Media',
        system: 'System',
    };
    const tabs = {};
    const panels = {};
    for (const id of sections) {
        tabs[id] = makeTab(id, labels[id] || id, id === initialSection);
        panels[id] = makePanel(id, id !== initialSection);
    }
    const targets = {
        'settings-general': makeAnchorTarget(panels.general),
        'settings-jellyfin': makeAnchorTarget(panels.connections),
        'settings-downloads': makeAnchorTarget(panels.connections),
        'settings-notification-rules': makeAnchorTarget(panels.notifications),
        'settings-notifications': makeAnchorTarget(panels.notifications),
        'notification-devices': makeAnchorTarget(panels.notifications),
        'settings-exclusions': makeAnchorTarget(panels.tracking),
        'server-exclusions': makeAnchorTarget(panels.tracking),
        'import-history': makeAnchorTarget(panels.data),
        'artwork-recovery': makeAnchorTarget(panels.data),
        'external-poster-review': makeAnchorTarget(panels.data),
        'system-status': makeAnchorTarget(panels.system),
    };
    const toggleAttrs = { 'aria-expanded': 'false' };
    const toggleListeners = {};
    const toggle = {
        focused: 0,
        getAttribute(name) { return toggleAttrs[name] ?? null; },
        setAttribute(name, value) { toggleAttrs[name] = String(value); },
        addEventListener(type, cb) { toggleListeners[type] = cb; },
        trigger(type, event) { if (toggleListeners[type]) toggleListeners[type](event); },
        focus() { this.focused++; },
    };
    const currentLabel = { textContent: labels[initialSection] || initialSection };
    const currentIcon = {
        children: [],
        replaceChildren(...nodes) { this.children = nodes; },
    };
    const navClassList = makeClassList();
    const nav = {
        classList: navClassList,
        contains(target) { return target === toggle || Object.values(tabs).includes(target); },
        querySelector(selector) {
            if (selector === '[data-settings-nav-toggle]') return toggle;
            if (selector === '[data-settings-nav-current-label]') return currentLabel;
            if (selector === '[data-settings-nav-current-icon]') return currentIcon;
            return null;
        },
        querySelectorAll(selector) {
            return selector === '[data-settings-tab]' ? sections.map((id) => tabs[id]) : [];
        },
    };
    const windowListeners = {};
    const documentListeners = {};
    const replacedUrls = [];
    const windowObj = {
        location: { pathname: '/settings', search, hash },
        history: {
            replaceState(_state, _title, url) {
                replacedUrls.push(url);
                const parsed = new URL(url, 'http://localhost');
                windowObj.location.search = parsed.search;
                windowObj.location.hash = parsed.hash;
            },
        },
        addEventListener(type, cb) { windowListeners[type] = cb; },
    };
    const documentObj = {
        querySelector(selector) { return selector === '[data-settings-nav]' ? nav : null; },
        querySelectorAll(selector) {
            return selector === '[data-settings-panel]' ? sections.map((id) => panels[id]) : [];
        },
        getElementById(id) { return targets[id] ?? null; },
        addEventListener(type, cb) { documentListeners[type] = cb; },
    };

    const source = fs.readFileSync(
        path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'settings-nav.js'),
        'utf8',
    );
    vm.runInNewContext(source, { window: windowObj, document: documentObj, URLSearchParams });

    return { nav, toggle, currentLabel, currentIcon, tabs, panels, targets, windowObj, windowListeners, documentListeners, replacedUrls };
}

// 1. Deep-link hash activates the owning section panel, updates the mobile trigger, and scrolls target into view.
{
    const env = boot({ hash: '#system-status', initialSection: 'general' });
    assert.equal(env.nav.classList.contains('is-enhanced'), true);
    assert.equal(env.tabs.system.getAttribute('aria-current'), 'page');
    assert.equal(env.tabs.general.getAttribute('aria-current'), null);
    assert.equal(env.panels.system.hidden, false);
    assert.equal(env.panels.general.hidden, true);
    assert.equal(env.currentLabel.textContent, 'System');
    assert.equal(env.currentIcon.children[0].iconId, 'system');
    assert.equal(env.targets['system-status'].scrolled, 1);
}

// 2. Nested anchor like #external-poster-review resolves to the Data & Media panel.
{
    const env = boot({ hash: '#external-poster-review', initialSection: 'general' });
    assert.equal(env.tabs.data.getAttribute('aria-current'), 'page');
    assert.equal(env.panels.data.hidden, false);
    assert.equal(env.panels.general.hidden, true);
    assert.equal(env.currentLabel.textContent, 'Data & Media');
}

// 3. Mobile dropdown opens on trigger click, closes when choosing a tab, and updates label/icon/URL.
{
    const env = boot({ search: '?section=general&saved=1', initialSection: 'general' });
    env.toggle.trigger('click');
    assert.equal(env.toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(env.nav.classList.contains('is-open'), true);

    let prevented = false;
    env.tabs.connections.trigger('click', {
        button: 0,
        preventDefault() { prevented = true; },
    });
    assert.equal(prevented, true);
    assert.equal(env.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(env.nav.classList.contains('is-open'), false);
    assert.equal(env.tabs.connections.getAttribute('aria-current'), 'page');
    assert.equal(env.panels.connections.hidden, false);
    assert.equal(env.panels.general.hidden, true);
    assert.equal(env.currentLabel.textContent, 'Connections');
    assert.equal(env.currentIcon.children[0].iconId, 'connections');
    assert.deepEqual(env.replacedUrls, ['/settings?section=connections']);
}

// 4. Pressing Escape or clicking outside closes the mobile dropdown.
{
    const env = boot({ initialSection: 'general' });
    env.toggle.trigger('click');
    assert.equal(env.nav.classList.contains('is-open'), true);
    env.documentListeners.keydown({ key: 'Escape' });
    assert.equal(env.nav.classList.contains('is-open'), false);
    assert.equal(env.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(env.toggle.focused, 1);

    env.toggle.trigger('click');
    assert.equal(env.nav.classList.contains('is-open'), true);
    env.documentListeners.click({ target: { outside: true } });
    assert.equal(env.nav.classList.contains('is-open'), false);
}

// 5. Modifier clicks are left alone so opening a tab in a new browser tab still works.
{
    const env = boot({ initialSection: 'general' });
    let prevented = false;
    env.tabs.data.trigger('click', {
        ctrlKey: true,
        button: 0,
        preventDefault() { prevented = true; },
    });
    assert.equal(prevented, false);
    assert.equal(env.panels.general.hidden, false);
    assert.equal(env.panels.data.hidden, true);
}

// 6. Runtime hashchange switches to the target section panel immediately.
{
    const env = boot({ initialSection: 'general' });
    env.windowObj.location.hash = '#import-history';
    env.windowListeners.hashchange();
    assert.equal(env.tabs.data.getAttribute('aria-current'), 'page');
    assert.equal(env.panels.data.hidden, false);
    assert.equal(env.panels.general.hidden, true);
    assert.equal(env.currentLabel.textContent, 'Data & Media');
    assert.equal(env.targets['import-history'].scrolled, 1);
}

// 7. Notification anchors resolve to the dedicated Notifications panel.
{
    const env = boot({ hash: '#notification-devices', initialSection: 'general' });
    assert.equal(env.tabs.notifications.getAttribute('aria-current'), 'page');
    assert.equal(env.panels.notifications.hidden, false);
    assert.equal(env.panels.general.hidden, true);
    assert.equal(env.currentLabel.textContent, 'Notifications');
    assert.equal(env.targets['notification-devices'].scrolled, 1);
}

// 8. Accounts anchors resolve to the Accounts panel.
{
    const env = boot({ hash: '#settings-password', initialSection: 'general', sections: ['general', 'accounts', 'system'] });
    assert.equal(env.tabs.accounts.getAttribute('aria-current'), 'page');
    assert.equal(env.panels.accounts.hidden, false);
    assert.equal(env.panels.general.hidden, true);
}

console.log('Settings navigation frontend checks passed');
