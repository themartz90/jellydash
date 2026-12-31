'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/collection-notice.js'), 'utf8');
const storage = new Map();
const localStorage = {
    getItem: key => storage.get(key) ?? null,
    setItem: (key, value) => storage.set(key, value),
};

function report(ids, scope = 'living-room', store = localStorage) {
    const button = {
        hidden: true,
        addEventListener(type, handler) { this[type] = handler; },
    };
    const notice = {
        dataset: {collectionNotice: scope, interruptions: ids.join(' ')},
        querySelector: () => button,
        classList: {toggle(name, on) { assert.equal(name, 'is-dismissed'); notice.dismissed = on; }},
        focus() { notice.focused = true; },
    };
    const events = {};
    vm.runInNewContext(source, {
        document: {querySelector: () => notice},
        window: {localStorage: store, addEventListener: (type, handler) => { events[type] = handler; }},
    });
    return {notice, button, events};
}

const weekly = report(['a', 'b']);
const openTab = report(['b']);
assert.equal(weekly.button.hidden, false);
weekly.button.click();
assert.ok(weekly.notice.dismissed && weekly.notice.focused && weekly.button.hidden);
assert.equal(report(['b']).notice.dismissed, true);
assert.equal(report(['a'], 'bedroom').notice.dismissed, false);
assert.equal(report(['older', 'a', 'b']).notice.dismissed, false);
assert.equal(report(['b', 'new']).notice.dismissed, false);
openTab.events.storage({key: Array.from(storage.keys())[0]});
assert.equal(openTab.notice.dismissed, true);
storage.clear();
openTab.events.pageshow({persisted: true});
assert.equal(openTab.notice.dismissed, false);

const disabled = report(['a'], 'open', {
    getItem() { throw new Error('Storage disabled'); },
    setItem() { throw new Error('Storage disabled'); },
});
disabled.button.click();
assert.equal(disabled.notice.dismissed, true);
