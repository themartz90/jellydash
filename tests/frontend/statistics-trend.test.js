'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/statistics-trend.js'), 'utf8');

test('only pulls overflowing end labels inside the chart and refits after a resize', () => {
    let width = 90;
    let resize;
    const labels = Array.from({ length: 5 }, (_, index) => ({
        style: {},
        getBoundingClientRect() {
            const center = width * (index + 0.5) / labels.length + (parseFloat(this.style.marginLeft) || 0);
            return { left: center - 12, right: center + 12 };
        },
    }));
    const chart = {
        children: labels.map(label => ({ querySelector: () => label, addEventListener() {} })),
        getBoundingClientRect: () => ({ left: 0, right: width }),
    };
    vm.runInNewContext(source, {
        document: {
            querySelectorAll: selector => selector === '.stats-trend-bars' ? [chart] : [],
            fonts: { ready: { then() {} } },
        },
        ResizeObserver: class { constructor(callback) { resize = callback; } observe() {} },
    });
    assert.equal(labels[0].getBoundingClientRect().left, 0);
    assert.equal(labels.at(-1).getBoundingClientRect().right, width);
    assert.ok(labels[1].hidden);
    assert.ok(!labels.at(-1).hidden);
    width = 500;
    resize();
    assert.ok(labels.every(label => !label.hidden));
    assert.equal(labels[0].getBoundingClientRect().left, 38);
    assert.equal(labels.at(-1).getBoundingClientRect().right, 462);
    width = 90;
    resize();
    resize();
    assert.equal(labels.at(-1).getBoundingClientRect().right, width);
});
