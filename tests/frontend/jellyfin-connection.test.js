'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

async function run(onboarding) {
    const callbacks = {};
    const values = { url: {value: 'http://fixture.test'}, linkUrl: {value: ''}, verifyTls: {checked: true}, secret: {value: 'synthetic-key', required: true}, csrf_token: {value: 'fixture-csrf'} };
    const result = {hidden: true, textContent: '', dataset: {testing:'Testing', testOk:'Connected', saving:'Saving', saved:'Saved', restored:'Restored', error:'Error'}, classList: {add() {}, remove() {}}};
    const source = {textContent:'', dataset:{database:'Database', environment:'Environment'}};
    const restore = {hidden:true, addEventListener: (type, cb) => {callbacks.restore = cb;}};
    const test = {addEventListener: (type, cb) => {callbacks.test = cb;}};
    const buttons = [{disabled:false}, {disabled:false}, restore];
    const form = {elements:{namedItem: (name) => values[name]}, reportValidity: () => true, querySelectorAll: () => buttons, addEventListener: (type, cb) => {callbacks.submit = cb;}};
    const root = {dataset:{onboarding: String(onboarding), revision:'0', locale:'fr'}, querySelector: (selector) => ({'[data-jellyfin-form]':form, '[data-jellyfin-result]':result, '[data-jellyfin-source]':source, '[data-jellyfin-restore]':restore, '[data-jellyfin-test]':test}[selector])};
    const calls = [], redirects = [];
    const connection = {url:'http://fixture.test', linkUrl:'', verifyTls:true, hasSecret:true, source:'database', revision:1, canRestoreEnvironment:true};
    const context = {document:{querySelector: () => root}, window:{location:{assign: (url) => redirects.push(url)}}, fetch: async (url, options) => {calls.push({url, options}); return {ok:true, json:async () => ({ok:true, connection})};}, TypeError, SyntaxError, Error};
    vm.runInNewContext(fs.readFileSync('public/assets/js/jellyfin-connection.js', 'utf8'), context);
    callbacks.test(); await new Promise(setImmediate);
    assert.equal(JSON.parse(calls[0].options.body).action, 'test');
    assert.equal(calls[0].options.headers['X-CSRF-Token'], 'fixture-csrf');
    assert.equal(calls[0].options.headers['X-Jellydash-Locale'], 'fr');
    assert.equal(JSON.parse(calls[0].options.body).revision, 0);
    assert.deepEqual(redirects, []);
    assert.equal(values.secret.value, 'synthetic-key');
    values.secret.value = 'synthetic-key';
    callbacks.submit({preventDefault() {}}); await new Promise(setImmediate);
    assert.equal(JSON.parse(calls[1].options.body).action, 'save');
    assert.equal(values.secret.value, '');
    assert.equal(root.dataset.revision, '1');
    assert.equal(restore.hidden, false);
    assert.deepEqual(redirects, onboarding ? ['/now-playing'] : []);
    callbacks.restore(); await new Promise(setImmediate);
    const body = JSON.parse(calls[2].options.body);
    assert.equal(body.action, 'restore');
    assert.equal(body.secret, undefined);
}
(async () => { await run(false); await run(true); console.log('Jellyfin connection frontend checks passed'); })().catch((error) => { console.error(error); process.exitCode = 1; });
