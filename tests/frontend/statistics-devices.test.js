'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const rootDir = path.resolve(__dirname, '..', '..');

class FakeNode {
    constructor(tag) {
        this.tagName = tag.toUpperCase();
        this.className = '';
        this.textContent = '';
        this.href = '';
        this.title = '';
        this.hidden = false;
        this.attrs = {};
        this.children = [];
        this.dataset = {};
    }
    setAttribute(name, value) {
        this.attrs[name] = String(value);
        if (name === 'href') this.href = String(value);
    }
    getAttribute(name) {
        return this.attrs[name] ?? null;
    }
    removeAttribute(name) {
        delete this.attrs[name];
        if (name === 'href') this.href = '';
    }
    append(...nodes) {
        this.children.push(...nodes);
    }
    replaceChildren(...nodes) {
        this.children = [...nodes];
    }
}

async function testStatisticsDevicesLinks(activeCount) {
    const list = new FakeNode('div');
    const known = new FakeNode('strong');
    const seen = new FakeNode('strong');
    const active = new FakeNode('strong');
    const live = new FakeNode('small');
    live.hidden = true;
    const rangeCopy = new FakeNode('span');
    const note = new FakeNode('p');
    const manage = new FakeNode('a');
    const section = new FakeNode('div');
    section.hidden = true;
    section.dataset = { range: 'week', serverId: '0123456789abcdef0123456789abcdef' };
    section.querySelector = (selector) => ({
        '[data-device-list]': list,
        '[data-device-known]': known,
        '[data-device-seen]': seen,
        '[data-device-active]': active,
        '[data-device-live]': live,
        '[data-device-range-copy]': rangeCopy,
        '[data-device-note]': note,
        '[data-device-manage]': manage,
    }[selector] || null);

    let requestedUrl = '';
    const document = {
        documentElement: { lang: 'en' },
        querySelector: (sel) => (sel === '[data-statistics-devices]' ? section : null),
        createElement: (tag) => new FakeNode(tag),
        createElementNS: (_ns, tag) => new FakeNode(tag),
    };
    const window = {
        location: { origin: 'https://dash.example.com' },
        setTimeout: (fn) => 1,
        clearTimeout: () => {},
        JellydashI18n: { number: (v) => String(v) },
    };
    const fetch = async (url) => {
        requestedUrl = url;
        return {
            ok: true,
            json: async () => ({
                known: 4,
                seen: 4,
                active: activeCount,
                rangeLabel: 'seen in the last 7 days',
                hasMore: false,
                items: [
                    {
                        name: 'Living Room',
                        app: 'Jellyfin Web',
                        icon: 'tv',
                        user: 'Martin',
                        lastSeen: 'Active now',
                        status: 'active',
                        href: '/history?client=Jellyfin%20Web&device=Living%20Room&range=custom&start=2026-08-13&end=2026-08-20&server=0123456789abcdef0123456789abcdef',
                        hrefLabel: 'Open Living Room (Jellyfin Web) plays in History',
                    },
                    {
                        name: 'Bad Scheme',
                        app: 'Client',
                        icon: 'device',
                        user: 'User',
                        lastSeen: '1d ago',
                        status: 'recent',
                        href: 'javascript:alert(1)',
                    },
                    {
                        name: 'External',
                        app: 'Client',
                        icon: 'device',
                        user: 'User',
                        lastSeen: '1d ago',
                        status: 'recent',
                        href: 'https://evil.example.com/history?device=x',
                    },
                    {
                        name: 'Ambiguous Chrome',
                        app: 'Jellyfin Web',
                        icon: 'chrome',
                        user: 'User',
                        lastSeen: '2d ago',
                        status: 'recent',
                    },
                ],
            }),
        };
    };

    vm.runInNewContext(
        fs.readFileSync(path.join(rootDir, 'public/assets/js/statistics-devices.js'), 'utf8'),
        { window, document, fetch, URL, Set, AbortController, Number, String, Array, encodeURIComponent },
        { filename: 'public/assets/js/statistics-devices.js' },
    );

    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(requestedUrl, '/api/client-activity.php?range=week&server=0123456789abcdef0123456789abcdef');
    assert.equal(section.hidden, false);
    assert.equal(active.textContent, String(activeCount));
    assert.equal(live.hidden, activeCount === 0);
    assert.equal(list.children.length, 4);

    assert.equal(list.children[0].tagName, 'A');
    assert.match(list.children[0].className, /\bstats-device-link\b/);
    assert.equal(list.children[0].href, '/history?client=Jellyfin%20Web&device=Living%20Room&range=custom&start=2026-08-13&end=2026-08-20&server=0123456789abcdef0123456789abcdef');
    assert.equal(list.children[0].getAttribute('aria-label'), 'Open Living Room (Jellyfin Web) plays in History');

    assert.equal(list.children[1].tagName, 'ARTICLE');
    assert.equal(list.children[2].tagName, 'ARTICLE');
    assert.equal(list.children[3].tagName, 'ARTICLE');

    const savedJs = fs.readFileSync(path.join(rootDir, 'public/assets/js/history-saved.js'), 'utf8');
    assert.match(savedJs, /\|client\|device\|method\|/);
    const exportJs = fs.readFileSync(path.join(rootDir, 'public/assets/js/history-export.js'), 'utf8');
    assert.match(exportJs, /data-history-device-field/);
    assert.match(exportJs, /data-history-export-device-scope/);

    console.log('Statistics device drilldown frontend tests passed.');
}

Promise.all([testStatisticsDevicesLinks(0), testStatisticsDevicesLinks(1)]);
