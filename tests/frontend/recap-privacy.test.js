'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function fixture() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/recap-export.js'), 'utf8');
    const pending = [], links = [], shares = [], revoked = [];
    function element(props = {}) {
        const listeners = {};
        return {
            addEventListener(type, cb) { listeners[type] = cb; },
            emit(type) { listeners[type]?.({target: this}); },
            setAttribute() {}, removeAttribute() {}, replaceChildren(child) { this.child = child; },
            ...props,
        };
    }
    const option = element({dataset: {recapHide: 'names'}, checked: false});
    const nodes = Object.fromEntries(['preview', 'status', 'image', 'download', 'share'].map(name => ['[data-recap-export-' + name + ']', element()]));
    const image = nodes['[data-recap-export-image]'];
    const download = nodes['[data-recap-export-download]'];
    const share = nodes['[data-recap-export-share]'];
    const dialog = element({
        querySelector(selector) { return nodes[selector]; },
        querySelectorAll(selector) { return selector === '[data-recap-hide]' ? [option] : []; },
        showModal() { this.open = true; },
        close() { this.open = false; this.emit('close'); },
    });
    const data = {year: '2024', file: 'jellydash-year-2024.png', annual: true, personal: true,
        scope: 'Alex', watch: '10 h', plays: 8, titleCount: 0, activeDays: 2, months: [{label: 'Jan', seconds: 36000}],
        viewers: [{name: 'Alex', initials: 'A', avatarUrl: null, duration: '10 h', plays: 8, percent: 100}], titles: []};
    const button = element({dataset: {recapExport: JSON.stringify(data)}});
    const document = {
        body: {appendChild() {}},
        querySelector(selector) { return selector === '[data-recap-export]' ? button : dialog; },
        createElement(tag) {
            if (tag === 'a') return {click() { links.push(this.href); }, remove() {}};
            const labels = [];
            const ctx = new Proxy({
                measureText: text => ({width: String(text).length * 9}),
                fillText: text => labels.push(text),
                createRadialGradient: () => ({addColorStop() {}}),
                createLinearGradient: () => ({addColorStop() {}}),
            }, {get: (obj, key) => obj[key] ?? (() => {})});
            return {labels, getContext: () => ctx, toBlob: cb => pending.push(() => cb({labels}))};
        },
    };
    const window = {};
    const URL = {createObjectURL: blob => blob.labels.includes('Alex') ? 'full' : 'anonymous', revokeObjectURL: url => revoked.push(url)};
    const navigator = {canShare: () => true, share: async payload => shares.push(payload)};
    class File { constructor([blob], name) { this.blob = blob; this.name = name; } }
    vm.runInNewContext(source, {document, window, navigator, File, HTMLCanvasElement: function(){}, getComputedStyle: () => ({}), URL});
    return {button, dialog, option, pending, links, shares, revoked, download, share, image};
}

const tick = () => new Promise(resolve => setImmediate(resolve));

test('An older PNG finishing last cannot replace a redacted preview, download or share', async () => {
    const f = fixture();
    f.button.emit('click');
    await tick();
    f.option.checked = true;
    f.option.emit('change');
    await tick();
    assert.equal(f.pending.length, 2);
    f.pending[1]();
    await tick();
    f.pending[0]();
    await tick();
    assert.ok(!f.image.child.labels.includes('Alex'));
    assert.equal(f.download.disabled, false);
    f.download.emit('click');
    f.share.emit('click');
    assert.deepEqual(f.links, ['anonymous']);
    assert.equal(f.shares[0].files[0].name, 'jellydash-year-2024.png');
    assert.ok(!f.shares[0].files[0].blob.labels.includes('Alex'));
    assert.equal(f.shares[0].title, '2024 in review');
    f.option.checked = false;
    f.option.emit('change');
    assert.deepEqual(f.revoked, ['anonymous']);
    assert.ok(f.download.disabled && f.share.hidden && f.image.hidden);
    f.download.emit('click');
    f.share.emit('click');
    assert.deepEqual(f.links, ['anonymous']);
    assert.equal(f.shares.length, 1);
    await tick();
    f.dialog.close();
    f.pending[2]();
    await tick();
    assert.equal(f.image.child, undefined);
    assert.ok(f.download.disabled && f.share.hidden);
});
