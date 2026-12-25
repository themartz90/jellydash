'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/recap-export.js'), 'utf8');
async function render(translate, locale = 'cs', watch = '2 h', extra = {}, privacy = {}) {
 const drawn = [];
 const paints = [];
 const requested = [];
 const ctx = {
     measureText(text) { return {width: String(text).length * Number(this.font.match(/(\d+)px/)[1]) / 2}; },
     fillText(text, x, y, maxWidth) {
         drawn.push(String(text));
         paints.push({text: String(text), x, y, font: this.font, maxWidth, width: this.measureText(text).width});
     },
     createLinearGradient: () => ({addColorStop(){}}), createRadialGradient: () => ({addColorStop(){}}), fillRect(){}, save(){}, restore(){}, translate(){}, scale(){}, beginPath(){}, arc(){}, clip(){}, roundRect(){}, fill(){}, stroke(){}, moveTo(){}, lineTo(){}, drawImage(){}
 };
 const canvas = { getContext: () => ctx };
 const button = { dataset: { recapExport: '{}' }, addEventListener() {} };
 const document = { documentElement: {lang:locale}, body: {appendChild() {}}, fonts: {ready: Promise.resolve()}, querySelector: selector => selector === '[data-recap-export]' ? button : null, createElement: tag => tag === 'canvas' ? canvas : {} };
 const window = { location: { href: 'https://local.test/statistics/recap', origin: 'https://local.test' } };
 class FakeImage { constructor() { this.naturalWidth=10; this.naturalHeight=10; } set src(value) { requested.push(value); this.onload(); } }
 if (translate) window.JellydashI18n = { t: translate, number: value => value === 1234 ? '1 234' : String(value) };
 vm.runInNewContext(source, {document, window, HTMLCanvasElement: function(){}, Image: FakeImage, getComputedStyle: () => ({fontFamily:'sans-serif'}), Promise, Number, String, Math, Array, URL});
 await window.jellydashRecapExport.render({year:'2026',monthName:'leden',scope:'Všichni',watch,estimated:null,plays:1234,titleCount:0,activeDays:1,viewers:[{name:'Sam',initials:'S',avatarUrl:'/api/image.php?user=abc&maxWidth=80',duration:'2 h',plays:2,percent:100}],titles:[{title:'Synthetic film',poster:'/api/image.php?item=abc&retained=1',duration:'2 h',plays:2},{title:'External',poster:'https://example.test/image.png',duration:'1 h',plays:1}], ...extra}, privacy);
 return {drawn, paints, requested};
}
(async () => {
 let result = await render((key, p = {}) => ({'recap.png_kicker':'CS KICKER','recap.cover_title':`${p.month} CS SUFFIX`,'recap.watch_time':'CS WATCH','recap.plays':'CS PLAYS','recap.movies_series':'CS MOVIES','recap.active_days':'CS DAYS','recap.top_viewers':'CS VIEWERS','recap.no_ranked_titles':'CS EMPTY','recap.png_footer':'CS FOOTER'})[key] || key);
 for (const text of ['CS KICKER','Leden',' CS SUFFIX','CS WATCH','CS PLAYS','1 234','CS VIEWERS','CS FOOTER']) assert.ok(result.drawn.includes(text), text);
 assert.ok(result.requested.filter(url => url.startsWith('/api/image.php?')).every(url => url.includes('locale=cs')));
 assert.ok(result.requested.includes('https://example.test/image.png'));
 result = await render(null);
 const seen = result.drawn;
 assert.ok(seen.includes('JELLYDASH · 2026 MONTHLY RECAP'));
 assert.ok(seen.includes(' on screen.'));
 assert.ok(seen.includes('WATCH TIME'));
 for (const [locale, duration] of [['de', '11 Std. 20 Min.'], ['fr', '1 234 h 20 min']]) {
     const { paints } = await render(null, locale, duration);
     const primary = paints.find(item => item.x === 72 && item.text === duration);
     assert.ok(primary, `The ${locale} headline should include the complete duration`);
     const next = paints.find(item => item.y === primary.y && item.text === '1234');
     assert.ok(next, 'The next metric remains on the same row');
     assert.ok(primary.width <= primary.maxWidth && primary.x + primary.width < next.x, 'The duration fits before the next metric');
     assert.notEqual(primary.font, next.font, 'Only the long duration needs smaller type');
 }
 const annual = {
     scope: 'Sam', personal: true, annual: true, period: 'Through 24 Dec 2026',
     months: Array.from({length: 12}, (_, i) => ({label: 'M' + (i + 1), seconds: i * 120})),
     bestDay: '23 May', bestDuration: '4 h', bestMonth: 'May', bestMonthDuration: '8 h', hour: '20:00–21:00', weekday: 'Tuesday'
 };
 result = await render(null, 'en', '20 h', annual, {names: true, avatars: true, titles: true});
 assert.deepEqual(result.requested, [], 'No hidden photos or posters are requested');
 for (const hidden of ['Sam', 'S', 'External', 'Synthetic film', 'Leden', 'No movies or series to rank this month.']) assert.ok(!result.drawn.some(value => value === hidden || value.startsWith(hidden + ' · ')), hidden);
 for (const shown of ['2026', 'Watch time by month', 'M12', 'May', '23 May', 'Tuesday']) assert.ok(result.drawn.includes(shown), shown);
 assert.ok(result.drawn.some(value => value.includes('Personal recap') && value.includes(annual.period)));
 result = await render(null, 'en', '20 h', annual, {names: true});
 assert.equal(result.requested.length, 3, 'Photos may be kept independently');
 assert.ok(!result.drawn.includes('Top viewers') && !result.drawn.includes('Sam'));
 assert.ok(result.drawn.includes('May') && result.drawn.includes('23 May'));
 result = await render(null, 'en', '20 h', {...annual, personal: false, scope: 'All viewers'}, {names: true});
 assert.ok(result.drawn.includes('Top viewers') && result.drawn.includes('Viewer 1') && !result.drawn.includes('Sam'));
 assert.ok(result.drawn.includes('External'));
 result = await render(null, 'en', '20 h', {personal: true, scope: 'Sam', days: [120, 0, 3600], bestDay: '3 January', bestDuration: '1 h',
     titles: [{title: 'No artwork', poster: null, duration: '1 h', plays: 1}]});
 assert.ok(!result.drawn.includes('Top viewers') && result.drawn.includes('Daily watch time'));
 assert.ok(result.drawn.includes('3 January'));
 assert.equal(result.drawn.filter(value => value === 'No artwork').length, 1);
 result = await render(null, 'en', '20 h', {personal: true, scope: 'Sam', days: [120, 0, 3600], bestDay: '3 January', bestDuration: '1 h'},
     {names: true, titles: true, avatars: true});
 assert.equal(result.drawn.filter(value => value === 'Daily watch time').length, 1);
 assert.ok(result.drawn.includes('3 January') && !result.drawn.includes('Sam'));
 assert.deepEqual(result.requested, []);
 result = await render(null, 'en', '20 h', {days: [120, 0, 3600]}, {titles: true, avatars: true});
 assert.ok(result.drawn.includes('Sam') && result.drawn.includes('Daily watch time'));
 assert.ok(!result.drawn.includes('S'));
 assert.deepEqual(result.requested, []);
 console.log('Recap canvas localization tests passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
