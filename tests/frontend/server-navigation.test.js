'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync('public/assets/js/server-navigation.js', 'utf8');
function run(storage, current, known, enabled=true, blocked=false) {
    const links = ['/history?range=30', '/statistics', '/libraries', '/server-activity'].map((href, index) => ({href, dataset:{scopedNav:['history','statistics','libraries','server-activity'][index]}, getAttribute(){return this.href}, setAttribute(_, value){this.href=value}}));
    const document = {body:{dataset:{multiServerNavigation:String(enabled),jellyfinServerId:current,jellyfinKnownServers:JSON.stringify(known)}}, querySelectorAll:() => links};
    const sessionStorage = {getItem: key => {if (blocked) throw new Error('blocked'); return storage[key] || null;}, setItem:(key,value) => {storage[key]=value;}, removeItem:key => {delete storage[key];}};
    vm.runInNewContext(script,{document,sessionStorage,window:{location:{href:'http://jellydash.test/settings',origin:'http://jellydash.test'}},URL,Date,JSON,Number,Array});
    return links.map(link=>link.href);
}
const known = [{id:'home',enabled:true},{id:'cabin',enabled:true}], a = {}, b = {};
assert.equal(run(a,'home',known)[0],'/history?range=30&server=home');
assert.equal(run(b,'cabin',known)[0],'/history?range=30&server=cabin');
assert.equal(run(a,'',[])[1],'/statistics?server=home');
assert.equal(run(b,'',[])[1],'/statistics?server=cabin');
assert.equal(run(a,'',known.filter(x=>x.id!=='home'))[0],'/history?range=30');
assert.equal(run(b,'',known,false)[0],'/history?range=30');
assert.equal(run({},'home',known,true,true)[0],'/history?range=30&server=home');
const retired = [{id:'home',enabled:true},{id:'cabin',enabled:false}];
assert.equal(run(b,'cabin',retired)[0],'/history?range=30&server=cabin');
assert.equal(run(b,'',retired)[3],'/server-activity?server=home');
assert.equal(run(b,'',retired)[0],'/history?range=30&server=cabin');
const stale = {'jellydash-tab-server':JSON.stringify({id:'cabin',time:Date.now()-13*3600000})};
assert.equal(run(stale,'',[])[0],'/history?range=30');
console.log('Per-tab navigation checks passed');
