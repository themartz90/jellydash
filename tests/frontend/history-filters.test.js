'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const rootDir = path.resolve(__dirname, '..', '..');

function makeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...names) => names.forEach((n) => set.add(n)),
        remove: (...names) => names.forEach((n) => set.delete(n)),
        toggle: (name, force) => (force === undefined ? (set.has(name) ? (set.delete(name), false) : (set.add(name), true)) : (force ? (set.add(name), true) : (set.delete(name), false))),
        contains: (name) => set.has(name),
    };
}

class FakeElement {
    constructor(attrs = {}, classes = []) {
        this.attrs = { ...attrs };
        this.classList = makeClassList(classes);
        this.listeners = {};
        this.hidden = false;
        this.value = '';
        this.parent = null;
    }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    getAttribute(name) { return this.attrs[name] ?? null; }
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
    dispatch(type, event = {}) { (this.listeners[type] || []).forEach((fn) => fn(event)); }
    closest(selector) {
        if (this.matches(selector)) return this;
        return this.parent ? this.parent.closest(selector) : null;
    }
    matches(selector) {
        return selector.split(',').map((s) => s.trim()).some((part) => {
            if (part.startsWith('[')) {
                const name = part.slice(1, -1);
                return Object.hasOwn(this.attrs, name);
            }
            return this.attrs._tag === part.toLowerCase();
        });
    }
}

function testHistoryFiltersAndExpandableRows() {
    const rangeSelect = new FakeElement({ 'data-history-range': '' });
    rangeSelect.value = '30';
    const customDates = new FakeElement({ 'data-history-custom-dates': '' });
    customDates.hidden = true;
    const fromInput = new FakeElement({ 'data-history-date-from': '' });
    const throughInput = new FakeElement({ 'data-history-date-through': '' });
    const hiddenStart = new FakeElement({ 'data-history-start-hidden': '' });
    const hiddenEnd = new FakeElement({ 'data-history-end-hidden': '' });
    const filterToggle = new FakeElement({ 'data-history-filters-toggle': '' });
    const filterPanel = new FakeElement({ 'data-history-filters-panel': '' });
    const form = new FakeElement({ 'data-history-filter-form': '' });
    form.querySelector = (sel) => ({
        '[data-history-range]': rangeSelect,
        '[data-history-custom-dates]': customDates,
        '[data-history-date-from]': fromInput,
        '[data-history-date-through]': throughInput,
        '[data-history-start-hidden]': hiddenStart,
        '[data-history-end-hidden]': hiddenEnd,
        '[data-history-filters-toggle]': filterToggle,
        '[data-history-filters-panel]': filterPanel,
    }[sel] || null);

    const row = new FakeElement({ 'data-history-row': '' });
    const rowToggle = new FakeElement({ 'data-history-row-toggle': '', _tag: 'button' });
    rowToggle.parent = row;
    const rowDetails = new FakeElement({ 'data-history-row-details': '' });
    rowDetails.hidden = true;
    rowDetails.parent = row;
    const filterLink = new FakeElement({ _tag: 'a' });
    filterLink.parent = row;
    const rowCell = new FakeElement({ _tag: 'div' });
    rowCell.parent = row;
    row.querySelector = (sel) => ({
        '[data-history-row-toggle]': rowToggle,
        '[data-history-row-details]': rowDetails,
    }[sel] || null);

    const docListeners = {};
    const document = {
        querySelector: (sel) => (sel === '[data-history-filter-form]' ? form : null),
        addEventListener: (type, fn) => { (docListeners[type] ||= []).push(fn); },
    };
    const hooks = {};
    const window = {
        JellydashFrontendTestHooks: hooks,
        JellydashI18n: {
            t: (key) => ({ 'history.show_details': 'Show details', 'history.hide_details': 'Hide details' }[key] || key),
        },
        getSelection: () => ({ isCollapsed: true }),
    };

    vm.runInNewContext(
        fs.readFileSync(path.join(rootDir, 'public/assets/js/history-filters.js'), 'utf8'),
        { window, document, Element: FakeElement, Date, Number, String },
        { filename: 'public/assets/js/history-filters.js' },
    );

    assert.equal(customDates.hidden, true);
    assert.equal(hooks.addDaysIso('2026-03-31', 1), '2026-04-01');

    // Selecting custom range shows date inputs and computes exclusive end date.
    rangeSelect.value = 'custom';
    fromInput.value = '2026-03-10';
    throughInput.value = '2026-03-12';
    rangeSelect.dispatch('change');
    assert.equal(customDates.hidden, false);
    assert.equal(hiddenStart.value, '2026-03-10');
    assert.equal(hiddenEnd.value, '2026-03-13');

    // Inverted through date clamps to from date.
    throughInput.value = '2026-03-05';
    throughInput.dispatch('change');
    assert.equal(throughInput.value, '2026-03-10');
    assert.equal(hiddenEnd.value, '2026-03-11');

    // FormData keeps start/end on custom and deletes them on preset range.
    const customMap = new Map([['range', 'custom']]);
    form.dispatch('formdata', {
        formData: {
            get: (k) => customMap.get(k),
            set: (k, v) => customMap.set(k, v),
            delete: (k) => customMap.delete(k),
        },
    });
    assert.equal(customMap.get('start'), '2026-03-10');
    assert.equal(customMap.get('end'), '2026-03-11');

    const presetMap = new Map([['range', '7'], ['start', '2026-03-10'], ['end', '2026-03-11']]);
    form.dispatch('formdata', {
        formData: {
            get: (k) => presetMap.get(k),
            set: (k, v) => presetMap.set(k, v),
            delete: (k) => presetMap.delete(k),
        },
    });
    assert.equal(presetMap.has('start'), false);
    assert.equal(presetMap.has('end'), false);

    // Clicking a filter link inside a row does not expand details.
    docListeners.click.forEach((fn) => fn({ target: filterLink }));
    assert.equal(rowDetails.hidden, true);
    assert.equal(row.classList.contains('is-expanded'), false);

    // Clicking the toggle button expands details and updates ARIA.
    docListeners.click.forEach((fn) => fn({ target: rowToggle }));
    assert.equal(rowDetails.hidden, false);
    assert.equal(row.classList.contains('is-expanded'), true);
    assert.equal(rowToggle.getAttribute('aria-expanded'), 'true');
    assert.equal(rowToggle.getAttribute('aria-label'), 'Hide details');

    // Clicking empty row cell collapses details again.
    docListeners.click.forEach((fn) => fn({ target: rowCell }));
    assert.equal(rowDetails.hidden, true);
    assert.equal(row.classList.contains('is-expanded'), false);
    assert.equal(rowToggle.getAttribute('aria-expanded'), 'false');
    assert.equal(rowToggle.getAttribute('aria-label'), 'Show details');

    console.log('History filters and expandable row tests passed.');
}

testHistoryFiltersAndExpandableRows();
