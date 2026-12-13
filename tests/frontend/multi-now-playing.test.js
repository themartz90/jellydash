'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

(async () => {
    const rendered = [];
    const timers = [];
    const calls = [];
    const callbacks = {};
    const cls = () => ({toggle() {}, add() {}, remove() {}});
    function section(id) {
        const status = {textContent:''};
        const grid = {children:[], querySelector:() => null, contains:() => false,
            replaceChildren(value) {this.children=value?.children || [];}};
        return {dataset:{sourceId:id}, classList:cls(), status, grid, querySelector(selector) {return selector === '[data-source-streams]' ? grid : status;}};
    }
    const sections = [section('home'),section('cabin')];
    const root = {dataset:{sources:JSON.stringify([{id:'home',name:'Home'},{id:'cabin',name:'Cabin'}])}, querySelectorAll:() => sections};
    const label = {textContent:''}, dot = {classList:cls()};
    const watchToday = {textContent:''};
    const bandwidthBlock = {textContent:'', children:[], replaceChildren(...nodes) {this.children=nodes; this.textContent=nodes.map(n=>n.textContent).join(' ');}};
    const transcodeBlock = {textContent:'', children:[], replaceChildren(...nodes) {this.children=nodes; this.textContent=nodes.map(n=>n.textContent).join(' ');}};
    let now = 1000;
    class FakeDate extends Date { static now() { return now; } }
    let cabinFails = true;
    let homeIdle = false;
    const stream = {id:'same-session', diagnosticsId:'same-details', display:{}, title:'Fixture'};
    const document = {hidden:false, activeElement:null, documentElement:{lang:'en'},
        querySelector(selector) {return {
            '[data-multi-now-playing]':root,
            '[data-live-label]':label,
            '[data-live-dot]':dot,
            '[data-stat="watch_today"]':watchToday,
            '[data-stat-block="bandwidth"]':bandwidthBlock,
            '[data-stat-block="transcoding"]':transcodeBlock,
        }[selector]},
        addEventListener(event, callback) {callbacks[event] = callback;},
        createDocumentFragment() {return {children:[],append(item){this.children.push(item)}}},
        createElement(tag) {
            if (tag === 'div') return {append(){}};
            if (tag === 'template') return {set innerHTML(value) {this.content={firstElementChild:{querySelector:() => ({replaceWith(){}})}}}};
            return {className:'',textContent:''};
        }};
    const window = {JellydashMultiCard(stream) {rendered.push(stream); return '<article></article>';},
        setTimeout(callback, ms) {const timer={callback,ms,cleared:false};timers.push(timer);return timer;},
        clearTimeout(timer) {timer.cleared=true;}, addEventListener(event,callback) {callbacks[event]=callback;}};
    const fetch = async url => {
        calls.push(url);
        if (url.endsWith('cabin') && cabinFails) throw new Error('offline');
        const idle = url.endsWith('home') && homeIdle;
        return {ok:true, json:async () => ({
            streams: idle ? [] : [stream],
            stats: {
                active_users: idle ? 0 : 1,
                transcodes: idle ? 0 : (url.endsWith('cabin') ? 1 : 0),
                bandwidth_mbps: idle ? '0.0' : (url.endsWith('cabin') ? '8.5' : '12.0'),
                watch_today_seconds: url.endsWith('cabin') ? 1800 : 3600,
                watch_today_estimated: url.endsWith('cabin'),
            },
            refreshed_time:'12:00',
        })};
    };
    vm.runInNewContext(fs.readFileSync('public/assets/js/multi-now-playing.js','utf8'), {window,document,fetch,AbortController,Map,Number,Array,String,JSON,Error,Date:FakeDate});
    await new Promise(setImmediate); await new Promise(setImmediate);
    assert.equal(calls.length,2);
    assert.equal(sections[0].grid.children.length,1);
    assert.equal(sections[1].grid.children.length,0);
    assert.equal(sections[1].status.textContent,'Unavailable');
    assert.match(label.textContent,/1 of 2 servers reporting/);
    assert.equal(watchToday.textContent, '1h 0m');
    assert.equal(bandwidthBlock.textContent, '12.0 Mbps');
    assert.equal(transcodeBlock.textContent, '0 / 1');
    callbacks.pagehide();
    now += 16000;
    callbacks.pageshow();
    assert.equal(sections[0].status.textContent, 'Last observed 12:00');
    assert.equal(label.textContent, 'No servers are reporting.');
    await new Promise(setImmediate); await new Promise(setImmediate);
    cabinFails=false;
    const retries=timers.filter(timer=>timer.ms===5000 && !timer.cleared);
    retries.forEach(timer=>timer.callback());
    await new Promise(setImmediate); await new Promise(setImmediate);
    assert.equal(sections[1].grid.children.length,1);
    assert.equal(sections[1].status.textContent,'Playing · Updated 12:00');
    assert.match(label.textContent,/2 of 2 servers reporting/);
    assert.equal(watchToday.textContent, 'about 1h 30m');
    assert.equal(bandwidthBlock.textContent, '20.5 Mbps');
    assert.equal(transcodeBlock.textContent, '1 / 2');
    const keys = rendered.map(item=>item.id);
    assert.ok(keys.includes('home:same-session'));
    assert.ok(keys.includes('cabin:same-session'));
    assert.notEqual(rendered.find(item=>item.id.startsWith('home:')).diagnosticsId,rendered.find(item=>item.id.startsWith('cabin:')).diagnosticsId);
    homeIdle=true; cabinFails=true;
    timers.filter(timer=>timer.ms===5000 && !timer.cleared).slice(-2).forEach(timer=>timer.callback());
    await new Promise(setImmediate); await new Promise(setImmediate);
    assert.equal(sections[0].status.textContent,'No active sessions · Updated 12:00');
    assert.equal(sections[1].status.textContent,'Unavailable · Last observed 12:00');
    assert.match(label.textContent,/1 of 2 servers reporting/);
    const manySections = Array.from({length:6}, (_, i) => section('s' + i));
    const manyRoot = {dataset:{sources:JSON.stringify(manySections.map(item => ({id:item.dataset.sourceId,name:item.dataset.sourceId})))}, querySelectorAll:() => manySections};
    const manyDocument = {...document, querySelector(selector) {return selector === '[data-multi-now-playing]' ? manyRoot : selector === '[data-live-label]' ? label : dot;}};
    const pending = [];
    const timerStart = timers.length;
    const slowFetch = (url, options) => new Promise((resolve, reject) => {
        pending.push({url, resolve});
        options.signal.addEventListener('abort', () => reject(new Error('timeout')));
    });
    vm.runInNewContext(fs.readFileSync('public/assets/js/multi-now-playing.js','utf8'), {window,document:manyDocument,fetch:slowFetch,AbortController,Map,Number,Array,String,JSON,Error,Date:FakeDate});
    assert.equal(pending.length, 4, 'at most four source requests start together');
    pending[0].resolve({ok:true,json:async () => ({streams:[],stats:{active_users:0},refreshed_time:'12:00'})});
    await new Promise(setImmediate); await new Promise(setImmediate);
    assert.equal(pending.length, 5, 'a completed source admits another request');
    const deadlines = timers.slice(timerStart).filter(timer => timer.ms === 8000);
    deadlines[1].callback();
    await new Promise(setImmediate); await new Promise(setImmediate);
    assert.equal(pending.length, 6, 'a timed-out source releases capacity');
    callbacks.pagehide();
    now += 16000;
    callbacks.pageshow();
    assert.equal(manySections[0].status.textContent, 'Last observed 12:00');
    assert.equal(label.textContent, 'Checking servers…');
    console.log('Combined Now Playing frontend checks passed');
})().catch(error => {console.error(error);process.exitCode=1;});
