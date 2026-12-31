'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/playback-metric.js'), 'utf8');

function page(localStorage) {
    const buttons = ['plays', 'time'].map(metric => ({
        dataset: { metric },
        classList: { toggle(_name, selected) { this.active = selected; } },
        setAttribute(name, value) { this[name] = value; },
        addEventListener(name, callback) { this[name] = callback; },
    }));
    const group = { hidden: true, querySelectorAll: () => buttons };
    const window = { localStorage, addEventListener(name, callback) { this[name] = callback; } };
    const values = [];
    vm.runInNewContext(source, { window, document: { querySelector: () => group } });
    window.JellydashPlaybackMetric.init(metric => values.push(metric));
    assert.equal(group.hidden, false);
    return { buttons, values, restore: () => window.pageshow({ persisted: true }) };
}

test('remembers the metric on other pages and exposes the selected button', () => {
    const values = new Map();
    const storage = { getItem: key => values.get(key), setItem: (key, value) => values.set(key, value) };
    const libraries = page(storage);
    assert.deepEqual(libraries.values, ['plays']);
    libraries.buttons[1].click();
    assert.deepEqual(libraries.values, ['plays', 'time']);
    assert.equal(libraries.buttons[0]['aria-pressed'], 'false');
    assert.equal(libraries.buttons[1]['aria-pressed'], 'true');
    const stats = page(storage);
    assert.deepEqual(stats.values, ['time']);
    assert.equal(stats.buttons[1].classList.active, true);
    stats.buttons[0].click();
    libraries.restore();
    assert.deepEqual(libraries.values, ['plays', 'time', 'plays']);
    assert.equal(libraries.buttons[0]['aria-pressed'], 'true');
    assert.deepEqual(page(storage).values, ['plays']);
});

test('a page missing the switch can still render the default view', () => {
    const window = {};
    vm.runInNewContext(source, { window, document: { querySelector: () => null } });
    const values = [];
    window.JellydashPlaybackMetric.init(metric => values.push(metric));
    assert.deepEqual(values, ['plays']);
});

test('rejects invalid values and keeps working when the browser blocks storage', () => {
    assert.deepEqual(page({ getItem: () => 'unknown' }).values, ['plays']);
    const { values, buttons, restore } = page({
        getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); },
    });
    buttons[1].click();
    restore();
    assert.deepEqual(values, ['plays', 'time']);
});
