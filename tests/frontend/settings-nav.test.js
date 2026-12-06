'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function makeLink(id) {
    const attrs = { href: '#' + id };
    const listeners = {};
    return {
        scrolled: 0,
        getAttribute(name) { return attrs[name] ?? null; },
        setAttribute(name, value) { attrs[name] = String(value); },
        removeAttribute(name) { delete attrs[name]; },
        addEventListener(type, cb) { listeners[type] = cb; },
        trigger(type) { if (listeners[type]) listeners[type](); },
        scrollIntoView() { this.scrolled++; },
    };
}

function makeTarget(top) {
    return {
        top,
        getBoundingClientRect() { return { top: this.top }; },
    };
}

function boot(hash, tops) {
    const ids = Object.keys(tops);
    const links = {};
    const targets = {};
    for (const id of ids) {
        links[id] = makeLink(id);
        targets[id] = makeTarget(tops[id]);
    }
    const nav = {
        querySelectorAll() { return ids.map((id) => links[id]); },
    };
    const windowListeners = {};
    const windowObj = {
        location: { hash },
        addEventListener(type, cb) { windowListeners[type] = cb; },
        requestAnimationFrame(cb) { cb(); },
        setTimeout(cb) { cb(); },
    };
    const documentObj = {
        querySelector(selector) { return selector === '[data-settings-nav]' ? nav : null; },
        getElementById(id) { return targets[id] ?? null; },
    };

    const source = fs.readFileSync(
        path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'settings-nav.js'),
        'utf8',
    );
    vm.runInNewContext(source, { window: windowObj, document: documentObj });

    return { links, targets, windowObj, windowListeners };
}

// 1. Initial hash activates matching section link and reveals it in the nav strip.
{
    const env = boot('#system-status', {
        'settings-general': 20,
        'settings-exclusions': 400,
        'system-status': 900,
    });
    assert.equal(env.links['system-status'].getAttribute('aria-current'), 'location');
    assert.equal(env.links['settings-general'].getAttribute('aria-current'), null);
    assert.equal(env.links['system-status'].scrolled, 1);
}

// 2. Without a hash, scroll position drives the active section link.
{
    const env = boot('', {
        'settings-general': 40,
        'settings-exclusions': 450,
        'system-status': 900,
    });
    assert.equal(env.links['settings-general'].getAttribute('aria-current'), 'location');

    env.targets['settings-general'].top = -400;
    env.targets['settings-exclusions'].top = 60;
    env.windowListeners.scroll();
    assert.equal(env.links['settings-exclusions'].getAttribute('aria-current'), 'location');
    assert.equal(env.links['settings-general'].getAttribute('aria-current'), null);
}

// 3. Clicking a link or changing location.hash updates aria-current immediately.
{
    const env = boot('', {
        'settings-general': 40,
        'import-history': 800,
    });
    env.links['import-history'].trigger('click');
    assert.equal(env.links['import-history'].getAttribute('aria-current'), 'location');
    assert.equal(env.links['settings-general'].getAttribute('aria-current'), null);

    env.windowObj.location.hash = '#settings-general';
    env.windowListeners.hashchange();
    assert.equal(env.links['settings-general'].getAttribute('aria-current'), 'location');
    assert.equal(env.links['import-history'].getAttribute('aria-current'), null);
}
