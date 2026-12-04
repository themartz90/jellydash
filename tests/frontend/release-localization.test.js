'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/release-highlights.js'), 'utf8');
const version = fs.readFileSync(path.join(root, 'VERSION'), 'utf8').trim();
const releasePath = path.join(root, 'public/assets/release-highlights', `${version}.json`);
const prefix = (value) => 'release_dialog.v' + value.replace(/\./g, '_') + '_';
const published = fs.existsSync(releasePath) ? JSON.parse(fs.readFileSync(releasePath, 'utf8')) : null;
const canonical = published || {
    version: '42.0.0', auto_show: false, title: 'Release title', summary: 'Release summary',
    highlights: ['First highlight', 'Second highlight'],
    links: [{ label: 'Full release notes', url: 'https://github.com/themartz90/jellydash/releases/tag/v42.0.0' }],
};
function element() { return { dataset: {}, hidden: false, children: [], textContent: '', addEventListener() {}, replaceChildren() { this.children = []; }, appendChild(child) { this.children.push(child); }, showModal() { this.open = true; }, close() { this.open = false; } }; }
async function render(payload, localeAvailable = true, sourcePayload = canonical) {
 const nodes = Object.fromEntries(['version','title','summary','highlights','links'].map(k => [k, element()]));
 const dialog = element(); dialog.dataset.localized = 'true'; dialog.dataset.releaseSource = JSON.stringify({ title: sourcePayload.title, summary: sourcePayload.summary, highlights: sourcePayload.highlights, labels: sourcePayload.links.map(item => item.label), translations: Object.fromEntries(['title', 'summary', ...sourcePayload.highlights.map((_, i) => 'highlight_' + (i + 1)), ...sourcePayload.links.map((_, i) => 'link_' + (i + 1))].map(key => ['release_dialog.v' + sourcePayload.version.replace(/\./g, '_') + '_' + key, 'CS:release_dialog.v' + sourcePayload.version.replace(/\./g, '_') + '_' + key])) }); dialog.querySelector = selector => nodes[selector.match(/\[data-release-(.+)\]/)[1]]; dialog.querySelectorAll = () => [element()];
 const open = element(), label = element(), status = element(); status.dataset.appVersion = payload.version;
 const document = { querySelector(selector) { return ({'[data-update-status]':status,'[data-release-changes]':open,'[data-release-changes-label]':label,'[data-release-dialog]':dialog})[selector] || null; }, createElement: element };
 const window = { localStorage: { getItem: () => '1', setItem() {} } };
 if (!localeAvailable) delete dialog.dataset.releaseSource;
 if (localeAvailable) window.JellydashI18n = { t: key => key === 'shell.see_version_changes' ? 'Zmeny' : 'CS:' + key };
 vm.runInNewContext(script, { document, window, Promise, URL, fetch: async () => ({ ok: true, json: async () => payload }) });
 for (let i=0;i<6;i++) await new Promise(resolve => setImmediate(resolve));
 return {nodes, open, label};
}
(async () => {
 let result = await render(canonical);
 assert.equal(result.nodes.title.textContent, 'CS:' + prefix(canonical.version) + 'title');
 assert.equal(result.nodes.links.children[0].href, canonical.links[0].url);
 assert.equal(result.label.textContent, 'Zmeny');
 result = await render({...canonical, summary: 'Changed upstream'});
 assert.equal(result.nodes.title.textContent, canonical.title);
 assert.equal(result.nodes.summary.textContent, 'Changed upstream');
 const next = {...canonical, version: '2.0.0', title: 'Next release'};
 result = await render(next, true, next);
 assert.equal(result.nodes.title.textContent, 'CS:release_dialog.v2_0_0_title');
 result = await render(canonical, false);
 assert.equal(result.nodes.title.textContent, canonical.title);
 assert.equal(result.label.textContent, `See v${canonical.version} changes`);
 console.log('Release localization tests passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
