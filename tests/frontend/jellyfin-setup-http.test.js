'use strict';
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');

(async () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'jellydash-setup-'));
    for (const name of ['public', 'src', 'utils', 'vendor', 'templates', 'locales', 'operations']) {
        fs.cpSync(path.resolve(name), path.join(directory, name), {recursive:true});
    }
    fs.mkdirSync(path.join(directory, 'modules'));
    const mock = http.createServer((request, response) => {
        response.setHeader('Content-Type', 'application/json');
        if (request.url.startsWith('/Sessions')) response.end('[]');
        else if (request.url === '/System/Info') response.end('{"Id":"fixture-server"}');
        else { response.statusCode = 404; response.end('{}'); }
    });
    await new Promise(resolve => mock.listen(0, '127.0.0.1', resolve));
    const mockUrl = `http://127.0.0.1:${mock.address().port}`;
    const reserve = http.createServer();
    await new Promise(resolve => reserve.listen(0, '127.0.0.1', resolve));
    const port = reserve.address().port;
    await new Promise(resolve => reserve.close(resolve));
    const docroot = path.join(directory, 'public').replaceAll('\\', '/');
    const router = path.join(directory, 'router.php');
    fs.writeFileSync(router, `<?php $file = '${docroot}' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); if (is_file($file)) return false; $_GET['page'] = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'); require '${docroot}/index.php';`);
    const env = {PATH:process.env.PATH, SystemRoot:process.env.SystemRoot, TEMP:directory, TMP:directory, APP_ENV:'testing', APP_DEBUG:'false', AUTH_ENABLED:'false', FORCE_HTTPS:'false', DB_DRIVER:'sqlite3', DB_NAME:path.join(directory, 'test.sqlite'), JELLYFIN_URL:'', JELLYFIN_API_TOKEN:'', JELLYFIN_API_KEY:'', JELLYFIN_LINK_URL:'', JELLYFIN_VERIFY_SSL:'true', TRUSTED_PROXIES:' '};
    const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', docroot, router], {env, stdio:'ignore'});
    const base = `http://127.0.0.1:${port}`;
    try {
        let response;
        for (let i=0; i<80; i++) { try { response = await fetch(base + '/now-playing', {redirect:'manual'}); break; } catch { await new Promise(resolve => setTimeout(resolve, 50)); } }
        assert.ok(response, 'server did not start');
        assert.equal(response.status, 302);
        assert.equal(response.headers.get('location'), '/setup');
        const cookie = response.headers.get('set-cookie').split(';')[0];
        response = await fetch(base + '/setup', {headers:{cookie}});
        assert.equal(response.status, 200);
        const html = await response.text();
        assert.doesNotMatch(html, /data-secondary-servers/);
        const servers = await fetch(base + '/api/jellyfin-servers.php', {headers:{cookie}});
        assert.equal(servers.status, 200);
        assert.deepEqual((await servers.json()).servers, []);
        const csrf = html.match(/name="csrf_token" value="([^"]+)"/)[1];
        const post = (body, token = csrf) => fetch(base + '/api/jellyfin-connection.php', {method:'POST', headers:{cookie, 'Content-Type':'application/json', 'X-CSRF-Token':token, 'X-Jellydash-Locale':'en'}, body:JSON.stringify(body)});
        const input = {action:'test', url:mockUrl, linkUrl:'', verifyTls:true, secret:'fixture-key', revision:0};
        const localeResponse = await fetch(base + '/api/jellyfin-connection.php', {method:'POST', headers:{cookie, 'Content-Type':'application/json', 'X-CSRF-Token':'invalid', 'X-Jellydash-Locale':'fr'}, body:JSON.stringify(input)});
        assert.equal(localeResponse.status, 419);
        assert.equal(localeResponse.headers.get('content-language'), 'fr');
        assert.match((await localeResponse.json()).error, /session/);
        assert.equal((await post(input, 'invalid')).status, 419);
        assert.equal((await post({...input, revision:'0'})).status, 422);
        response = await post(input);
        assert.equal(response.status, 200);
        assert.deepEqual(await response.json(), {ok:true});
        response = await post({...input, action:'save'});
        assert.equal(response.status, 200);
        const saved = await response.json();
        assert.equal(saved.connection.source, 'database');
        assert.equal(saved.connection.revision, 1);
        assert.equal(saved.connection.canRestoreEnvironment, false);
        assert.ok(!JSON.stringify(saved).includes('fixture-key'));
        assert.equal((await post({action:'restore', revision:1})).status, 409);
        assert.equal((await post({...input, action:'save'})).status, 409);
        response = await fetch(base + '/now-playing', {redirect:'manual', headers:{cookie}});
        assert.equal(response.status, 200);
        assert.doesNotMatch(await response.text(), /server-navigation\.js/);
        response = await fetch(base + '/settings', {headers:{cookie}});
        assert.equal(response.status, 200);
        assert.match(await response.text(), /data-secondary-servers/);
        console.log('Jellyfin setup HTTP checks passed');
    } finally {
        server.kill(); mock.close();
        await new Promise(resolve => server.once('exit', resolve));
        fs.rmSync(directory, {recursive:true, force:true});
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
