'use strict';
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');

(async () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'jellydash-servers-'));
    for (const name of ['public', 'src', 'utils', 'vendor', 'templates', 'locales', 'operations']) {
        fs.cpSync(path.resolve(name), path.join(directory, name), {recursive:true});
    }
    fs.mkdirSync(path.join(directory, 'modules'));
    const mock = http.createServer((request, response) => {
        response.setHeader('Content-Type', 'application/json');
        const primary = request.url.startsWith('/primary/');
        if (request.url.includes('/Sessions')) response.end(JSON.stringify([{Id:'same-session',UserId:'same-user',UserName:'Viewer',DeviceName:'Fixture',PlayState:{PositionTicks:10000000,PlayMethod:'DirectPlay'},NowPlayingItem:{Id:'same-item',Name:primary?'Home film':'Cabin film',Type:'Movie',RunTimeTicks:100000000}}]));
        else if (request.url.endsWith('/System/Info') || request.url.endsWith('/System/Info/Public')) response.end(JSON.stringify({Id: primary ? 'primary-fixture' : 'secondary-fixture', ServerName:primary ? 'Home' : 'Cabin'}));
        else if (request.url.includes('/Items?')) response.end(JSON.stringify({Items:[{Id:'same-item',Name:primary?'Home recent':'Cabin recent',Type:'Movie',DateCreated:new Date().toISOString()}]}));
        else { response.statusCode=404; response.end('{}'); }
    });
    await new Promise(resolve => mock.listen(0, '127.0.0.1', resolve));
    const mockUrl = `http://127.0.0.1:${mock.address().port}`;
    const reserve = http.createServer(); await new Promise(resolve => reserve.listen(0, '127.0.0.1', resolve));
    const port = reserve.address().port; await new Promise(resolve => reserve.close(resolve));
    const docroot = path.join(directory, 'public').replaceAll('\\', '/');
    const router = path.join(directory, 'router.php');
    const missingPrimary = path.join(directory, 'missing-primary');
    fs.writeFileSync(router, `<?php
    if (is_file(__DIR__ . '/missing-primary')) putenv('JELLYFIN_API_TOKEN=');
    $file = '${docroot}' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); if (is_file($file)) return false; $_GET['page'] = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'); require '${docroot}/index.php';`);
    const env = {PATH:process.env.PATH, SystemRoot:process.env.SystemRoot, TEMP:directory, TMP:directory, APP_ENV:'testing', APP_DEBUG:'false', AUTH_ENABLED:'false', FORCE_HTTPS:'false', DB_DRIVER:'sqlite3', DB_NAME:path.join(directory, 'test.sqlite'), JELLYFIN_URL:mockUrl+'/primary', JELLYFIN_API_TOKEN:'fixture-primary-key', JELLYFIN_API_KEY:'', JELLYFIN_LINK_URL:'', JELLYFIN_VERIFY_SSL:'true', TRUSTED_PROXIES:' '};
    const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', docroot, router], {env, stdio:'ignore'});
    const base = `http://127.0.0.1:${port}`;
    try {
        let response;
        for (let i=0; i<80; i++) { try { response = await fetch(base + '/settings'); break; } catch { await new Promise(resolve => setTimeout(resolve, 50)); } }
        assert.ok(response, 'server did not start');
        assert.equal(response.status, 200);
        const cookie = response.headers.get('set-cookie').split(';')[0];
        const html = await response.text();
        assert.match(html, /data-secondary-servers/);
        const csrf = html.match(/name="csrf-token" content="([^"]+)"/)[1];
        const post = (body, token=csrf) => fetch(base+'/api/jellyfin-servers.php', {method:'POST', headers:{cookie,'Content-Type':'application/json','X-CSRF-Token':token},body:JSON.stringify(body)});
        const get = () => fetch(base+'/api/jellyfin-servers.php',{headers:{cookie}});
        const input = {action:'test',id:null,revision:0,name:'',url:mockUrl+'/secondary',linkUrl:'',secret:'fixture-secondary-key',verifyTls:true,enabled:true};
        assert.equal((await post(input,'bad')).status,419);
        assert.equal((await post({...input,revision:'0'})).status,422);
        response=await post(input); assert.equal(response.status,200); const tested=await response.json(); assert.equal(tested.name,'Cabin');
        assert.deepEqual((await (await get()).json()).servers, []);
        response=await post({...input,action:'save',name:'Cabin'}); assert.equal(response.status,200);
        const created=(await response.json()).server; assert.equal(created.name,'Cabin'); assert.equal(created.revision,1);
        assert.ok(!JSON.stringify(created).includes('fixture-secondary-key'));
        response=await post({...input,action:'save',id:created.id,revision:1,name:'Holiday house',secret:''}); assert.equal(response.status,200);
        const edited=(await response.json()).server; assert.equal(edited.revision,2); assert.equal(edited.name,'Holiday house');
        response = await fetch(base + '/history?server=' + created.id, {headers:{cookie}});
        assert.equal(response.status, 200);
        assert.ok((await response.text()).includes('/settings?section=data&amp;server=' + created.id + '#import-history'));
        response = await fetch(base + '/settings?server=' + created.id, {headers:{cookie}});
        const importSettings = await response.text();
        assert.ok(importSettings.includes('value="' + created.id + '" selected'));
        response = await fetch(base + '/now-playing?server=all', {headers:{cookie}});
        assert.equal(response.status, 200);
        const combined = await response.text();
        assert.match(combined, /data-multi-now-playing/);
        assert.ok(combined.includes(created.id));
        for (const [id, prefix] of [['jellyfin-primary', '/primary/'], [created.id, '/secondary/']]) {
            response = await fetch(base + '/api/now-playing.php?server=' + id, {headers:{cookie}});
            assert.equal(response.status, 200);
            const payload = await response.json();
            assert.equal(payload.streams.length, 1);
            assert.equal(payload.streams[0].id, 'same-session');
            assert.ok(payload.streams[0].jellyfinUrl.includes(prefix + 'web/#/details?id=same-item'));
            assert.equal(payload.stats.active_users, 1);
        }
        for (const [id, name, prefix] of [['jellyfin-primary', 'Home recent', '/primary/'], [created.id, 'Cabin recent', '/secondary/']]) {
            response = await fetch(base + '/now-playing?server=' + id, {headers:{cookie}});
            assert.equal(response.status, 200);
            const individual = await response.text();
            assert.doesNotMatch(individual, /data-multi-now-playing/);
            assert.ok(individual.includes('data-server-id="' + id + '"'));
            assert.match(individual, /data-recently-added/);
            response = await fetch(base + '/api/recently-added.php?server=' + id, {headers:{cookie}});
            assert.equal(response.status, 200);
            const fresh = await response.json();
            assert.equal(fresh.items[0].title, name);
            assert.ok(fresh.items[0].jellyfinUrl.includes(prefix + 'web/#/details?id=same-item'));
            response = await fetch(base + '/api/recently-added.php?server=' + id, {headers:{cookie}});
            const cached = await response.json();
            assert.equal(cached.cached, true);
            assert.equal(cached.items[0].title, name);
            assert.ok(cached.items[0].jellyfinUrl.includes(prefix + 'web/#/details?id=same-item'));
        }
        response = await fetch(base + '/api/now-playing.php?server=00000000000000000000000000000000', {headers:{cookie}});
        assert.equal(response.status, 404);
        const exclusionsUrl = base + '/settings?exclusions=' + created.id;
        const exclusionsPage = await (await fetch(exclusionsUrl, {headers:{cookie}})).text();
        assert.ok(exclusionsPage.includes('id="server-exclusions"'));
        const exclusionFields = {server:created.id, csrf_token:csrf, revision:'2', monitoring_users:'Viewer',
            notification_users:'Alerts', notification_libraries:'"TV, HD"', ranking_libraries:'Rare'};
        const saveExclusions = (fields) => fetch(base + '/settings?req=server-exclusions', {
            method:'POST', headers:{cookie}, body:new URLSearchParams(fields), redirect:'manual'
        });
        response = await saveExclusions(exclusionFields);
        assert.equal(response.status, 303);
        assert.equal((await saveExclusions(exclusionFields)).status, 409);
        const reloaded = await (await fetch(exclusionsUrl, {headers:{cookie}})).text();
        assert.ok(reloaded.includes('name="notification_libraries" value="&quot;TV, HD&quot;"'));
        response = await fetch(base + '/statistics?req=statistics-default', {
            method:'POST', headers:{cookie},
            body:new URLSearchParams({csrf_token:csrf, range:'month', server:created.id}),
            redirect:'manual',
        });
        assert.equal(response.status, 302);
        assert.equal(response.headers.get('location'), '/statistics?range=month&server=' + created.id);
        for (const [id, streams] of [['jellyfin-primary', 1], [created.id, 0]]) {
            const playback = await (await fetch(base + '/api/now-playing.php?server=' + id, {headers:{cookie}})).json();
            assert.equal(playback.streams.length, streams);
        }
        fs.writeFileSync(missingPrimary, '');
        for (const suffix of ['', '?server=' + created.id]) {
            response = await fetch(base + '/now-playing' + suffix, {headers:{cookie}, redirect:'manual'});
            assert.equal(response.status, 200);
            assert.ok((await response.text()).includes('data-server-id="' + created.id + '"'));
        }
        await new Promise(resolve => mock.close(resolve));
        const offlinePoster = await fetch(base + '/api/image.php?item=same-item&type=Primary&retained=1&server=' + created.id, {headers:{cookie}});
        assert.equal(offlinePoster.status, 200);
        assert.match(offlinePoster.headers.get('content-type') || '', /^image\/svg\+xml/);
        assert.equal((await post({action:'disable',id:created.id,revision:1})).status,409);
        assert.equal((await post({action:'disable',id:created.id,revision:3})).status,200);
        response = await fetch(base + '/now-playing', {headers:{cookie}, redirect:'manual'});
        assert.equal(response.status, 302);
        assert.equal(response.headers.get('location'), '/setup');
        fs.unlinkSync(missingPrimary);
        response = await fetch(base + '/history?server=' + created.id, {headers:{cookie}});
        assert.equal(response.status, 200);
        assert.ok(!(await response.text()).includes('/settings?server=' + created.id + '#import-history'));
        response = await fetch(base + '/settings?server=' + created.id, {headers:{cookie}});
        assert.ok(!(await response.text()).includes('value="' + created.id + '" selected'));
        const rows=(await (await get()).json()).servers; assert.equal(rows[0].enabled,false); assert.equal(rows[0].revision,4);
        response = await fetch(base + '/now-playing?server=' + created.id, {headers:{cookie}});
        assert.equal(response.status, 404);
        response = await fetch(base + '/now-playing?server=jellyfin-primary', {headers:{cookie}});
        assert.equal(response.status, 200);
        assert.doesNotMatch(await response.text(), /data-multi-now-playing/);
        console.log('Secondary server HTTP checks passed');
    } finally {
        server.kill(); mock.close(); await new Promise(resolve => server.once('exit',resolve));
        fs.rmSync(directory,{recursive:true,force:true});
    }
})().catch(error => { console.error(error); process.exitCode=1; });
