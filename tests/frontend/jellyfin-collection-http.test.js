'use strict';

const assert = require('node:assert/strict');
const {execFile, spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const execute = require('node:util').promisify(execFile);

async function listen(server) {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    return 'http://127.0.0.1:' + server.address().port;
}

function endpointDescription(page, source, html) {
    return page + ' did not render the ' + source + ' History row. ' + (html.match(/<title>[^<]+<\/title>/)?.[0] ?? '');
}

function jellyfin(name, key, png) {
    const state = {id: 'fixture-' + name, count: 0, slow: false, waiting: false, session: 'same-session', libraries: 0,
        plugin: 0, pluginProbes: 0, artwork: 0, itemReads: 0, userReads: 0};
    state.server = http.createServer((request, response) => {
        if (request.headers.authorization !== 'MediaBrowser Token="' + key + '"') {
            response.writeHead(401).end();
            return;
        }
        const url = new URL(request.url, 'http://fixture.invalid');
        const send = body => response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify(body));
        if (state.offline) {
            response.writeHead(503).end();
            return;
        }
        if (url.pathname === '/Sessions') {
            if (url.searchParams.has('ActiveWithinSeconds')) {
                send([]);
                return;
            }
            ++state.count;
            if (state.empty) {
                send([]);
                return;
            }
            if (state.slow) {
                state.waiting = true;
                setTimeout(() => {
                    state.waiting = false;
                    response.writeHead(503).end();
                }, 3000);
                return;
            }
            const session = {
                Id: state.session, UserId: 'same-user', UserName: name + ' viewer',
                Client: 'Fixture player', DeviceId: 'same-device', UserPrimaryImageTag: 'same-tag',
                PlayState: {PositionTicks: state.positionTicks ?? 1_800_000_000, PlayMethod: 'DirectPlay'},
                NowPlayingItem: {
                    Id: state.item ?? 'same-item', Name: name + ' film', Type: 'Movie', RunTimeTicks: 72_000_000_000,
                    Path: '/' + name + '/' + (state.item ?? 'same-item') + '.mkv',
                },
            };
            if (!state.omitServerIds) {
                session.ServerId = state.id;
                session.NowPlayingItem.ServerId = state.id;
            }
            if (state.holdSessions) {
                state.releaseSessions = () => send([session]);
            } else {
                send([session]);
            }
            return;
        }
        if (['/System/Info', '/System/Info/Public'].includes(url.pathname)) {
            send({Id: state.id, ServerName: name});
        } else if (url.pathname === '/Library/VirtualFolders') {
            send([{Name: name + ' library', Locations: ['/' + name]}]);
        } else if (url.pathname === '/Library/MediaFolders') {
            ++state.libraries;
            if (state.libraryUnavailable) { response.writeHead(503).end(); return; }
            send({Items: [{Id: 'same-folder', Name: name + ' library', CollectionType: 'movies'}]});
        } else if (url.pathname === '/Items') {
            ++state.itemReads;
            const id = url.searchParams.get('Ids') ?? 'same-item';
            send({Items: [{Id: id, Type: 'Movie', Name: name + ' film', ServerId: state.id, ImageTags: {Primary: 'same-tag'},
                Path: '/' + name + '/' + id + '.mkv', RunTimeTicks: 72_000_000_000}],
                TotalRecordCount: name === 'Original' ? 12 : 4});
        } else if (url.pathname === '/Users') {
            ++state.userReads;
            send([{Id: 'same-user', Name: name + ' viewer'}, {Id: '42', Name: name + ' Report viewer'}]);
        } else if (url.pathname === '/user_usage_stats/type_filter_list') {
            ++state.pluginProbes;
            send([]);
        } else if (url.pathname === '/user_usage_stats/submit_custom_query') {
            ++state.plugin;
            let body = '';
            request.setEncoding('utf8');
            request.on('data', chunk => body += chunk);
            request.on('end', () => {
                const sql = JSON.parse(body).CustomQueryString;
                if (sql.includes('COUNT(*)')) {
                    send({results: [[1, 1]]});
                } else if (sql.startsWith('PRAGMA')) {
                    send({columns: ['name'], results: [['PlayDuration']]});
                } else if (sql.includes('rowid > 0')) {
                    send({
                        columns: ['jellydash_row_id', 'DateCreated', 'UserId', 'ItemId', 'ItemType', 'ItemName', 'PlaybackMethod', 'ClientName', 'DeviceName', 'PlayDuration'],
                        results: [[1, '2026-03-17 01:00:00', '42', '43', 'Movie', name + ' reporting import',
                            'DirectPlay', 'Fixture client', 'Fixture device', 2400]],
                    });
                } else {
                    send({results: []});
                }
            });
        } else if (url.pathname === '/Users/same-user/Images/Primary') {
            response.writeHead(200, {'Content-Type': 'image/png'}).end(png);
        } else if (/^\/Items\/[^/]+\/Images\/Primary$/.test(url.pathname)) {
            ++state.artwork;
            const respond = () => response.writeHead(200, {'Content-Type': 'image/png'}).end(png);
            if (state.holdArtwork && url.pathname.includes(state.holdArtwork)) state.releaseArtwork = respond;
            else respond();
        } else {
            response.writeHead(404).end();
        }
    });
    return state;
}

const phpFixture = `<?php
use Mk\\Framework\\Container;
use Mk\\Framework\\Database;
use Mk\\Framework\\Jellyfin\\HistorySampleQueue;
use Mk\\Framework\\Jellyfin\\JellyfinConnectionRepository;
use Mk\\Framework\\Jellyfin\\JellyfinConnectionService;
use Mk\\Framework\\Jellyfin\\NowPlayingService;
use Mk\\Framework\\Jellyfin\\PlaybackReportingImporter;
use Mk\\Framework\\Jellyfin\\PlayHistoryRepository;
define('ROOT_DIR', __DIR__);
require ROOT_DIR . '/vendor/autoload.php';
require ROOT_DIR . '/utils/@constants.php';
$db = Database::sqlite((string) getenv('DB_NAME'));
Container::set('db', $db);
$registry = new JellyfinConnectionService(new JellyfinConnectionRepository($db));
switch ($argv[1]) {
    case 'register-primary':
        $registry->save($argv[2], 'primary-fixture-key', true, 0);
        break;
    case 'register-secondary':
        $reported = $registry->testSecondary(null, $argv[2], 'second-fixture-key', true, 0);
        $secondary = $registry->saveSecondary(null, $reported['serverName'], $argv[2], 'second-fixture-key', true, 0, 'https://watch-second.example.test/media');
        echo json_encode(['id' => $secondary->id, 'name' => $secondary->name], JSON_THROW_ON_ERROR);
        break;
    case 'inspect':
        $dibi = $db->getDibi();
        echo json_encode([
            'plays' => $dibi->select('server_id, item_id, user_id, user_name, item_name, library, notified, watched_sec, last_sample_epoch')
                ->from('play_history')->orderBy('server_id')->fetchAll(),
            'status' => $dibi->select('source_id, status')->from('system_status')->where("component = 'history'")->fetchPairs('source_id', 'status'),
            'deferReason' => $dibi->select('source_id, error_code')->from('system_status')->where("component = 'history'")->fetchPairs('source_id', 'error_code'),
        ], JSON_THROW_ON_ERROR);
        break;
    case 'payload':
        echo json_encode(NowPlayingService::forConnection($db, $registry->find($argv[2]))->payload(), JSON_THROW_ON_ERROR);
        break;
    case 'retire':
        $registry->disableSecondary($argv[2], $registry->find($argv[2])->revision);
        break;
    case 'enable':
        $current = $registry->find($argv[2]);
        $registry->saveSecondary($current->id, $current->name, $current->endpoint, null, $current->verifyTls, $current->revision);
        break;
    case 'lose-primary-config':
        $db->getDibi()->update('jellyfin_connection', ['credential_envelope' => null])
            ->where('id = %s', 'jellyfin-primary')->execute();
        break;
    case 'seed-solo':
        $day = new DateTimeImmutable('first day of last month 08:00:00');
        $db->getDibi()->insert('play_history', [
            'server_id' => 'jellyfin-primary', 'session_key' => 'solo-enrichment', 'item_id' => 'same-item', 'item_type' => 'Movie',
            'item_name' => 'Solo retained title', 'user_id' => 'same-user', 'user_name' => 'Original viewer',
            'play_method' => 'DirectPlay', 'started_at' => $day->format('Y-m-d H:i:s'),
            'updated_at' => $day->modify('+40 minutes')->format('Y-m-d H:i:s'), 'watched_sec' => 2400, 'runtime_sec' => 2400,
            'watch_duration_sec' => 2400, 'is_finished' => 1, 'notified' => 1,
        ])->execute();
        echo $day->format('Y-m');
        break;
    case 'confirm-solo-library':
        $db->getDibi()->update('play_history', [
            'library' => 'Original library', 'library_resolved_at' => date('Y-m-d H:i:s'),
        ])->where('session_key = %s', 'solo-enrichment')->execute();
        break;
    case 'solo-offline-backup':
        echo json_encode((new PlaybackReportingImporter())->importFile($argv[2]), JSON_THROW_ON_ERROR);
        break;
    case 'clear-solo-fixture':
        $db->getDibi()->delete('play_history')->where("session_key = 'solo-enrichment' OR item_name = 'Solo offline backup'")->execute();
        break;
    case 'break-secondary-storage':
        $db->getDibi()->query('ALTER TABLE jellyfin_secondary_connections RENAME TO held_secondary_registry');
        $db->getDibi()->query('CREATE VIEW jellyfin_secondary_connections AS SELECT * FROM absent_secondary_registry');
        break;
    case 'restore-secondary-storage':
        $db->getDibi()->query('DROP VIEW jellyfin_secondary_connections');
        $db->getDibi()->query('ALTER TABLE held_secondary_registry RENAME TO jellyfin_secondary_connections');
        break;
    case 'pending':
        $connection = $registry->find($argv[2]);
        echo json_encode(HistorySampleQueue::forDatabase($db, $connection->storageScope)->hasPendingSamples());
        break;
    case 'queue':
        $connection = $registry->find($argv[2]);
        $history = new PlayHistoryRepository($db, connection: $connection);
        $pending = $argv[3] ?? 'pending';
        $history->captureSnapshot($connection->storageScope, static fn () => [
            'streams' => [[
                'id' => $pending . '-session', 'itemId' => $pending . '-item', 'itemType' => 'Movie', 'itemName' => 'Pending second film',
                'userId' => 'same-user', 'user' => 'Second viewer', 'library' => 'Second library', 'libraryResolved' => true,
                'playMethod' => 'DirectPlay', 'runtimeSec' => 7200, 'watchedSec' => 530,
            ]],
            'connections' => [],
            'at' => new DateTimeImmutable('now'),
        ]);
        break;
    case 'seed-reads':
        $day = new DateTimeImmutable('first day of last month 08:00:00');
        foreach (['jellyfin-primary' => 'Original', $argv[2] => 'Second'] as $id => $name) {
            $db->getDibi()->insert('play_history', [
                'server_id' => $id, 'session_key' => 'same-read', 'item_id' => 'same-read-item', 'item_type' => 'Movie',
                'item_name' => 'Scoped read ' . $name, 'user_id' => 'same-user', 'user_name' => $name . ' viewer',
                'library' => $name . ' library', 'play_method' => 'DirectPlay',
                'started_at' => $day->format('Y-m-d H:i:s'), 'updated_at' => $day->modify('+40 minutes')->format('Y-m-d H:i:s'),
                'library_resolved_at' => $day->format('Y-m-d H:i:s'), 'watched_sec' => 2400, 'runtime_sec' => 2400,
                'watch_duration_sec' => 2400, 'is_finished' => 1, 'notified' => 1,
            ])->execute();
        }
        echo $day->format('Y-m');
        break;
}
`;

(async () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'jellydash-collection-'));
    const primaryPng = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWO8IyfHwMDAxMDAwMDAAAAOCAEchcSHIgAAAABJRU5ErkJggg==', 'base64');
    const secondPng = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWMU0bjDwMDAxMDAwMDAAAAMggEcq+JWswAAAABJRU5ErkJggg==', 'base64');
    const primary = jellyfin('Original', 'primary-fixture-key', primaryPng);
    const second = jellyfin('Second', 'second-fixture-key', secondPng);
    const messages = [];
    let holdGotify = false;
    let releaseGotify;
    const gotify = http.createServer(async (request, response) => {
        const chunks = [];
        for await (const chunk of request) chunks.push(chunk);
        messages.push(JSON.parse(Buffer.concat(chunks).toString()));
        const respond = () => response.writeHead(200, {'Content-Type': 'application/json'}).end(JSON.stringify({id: messages.length}));
        if (holdGotify) releaseGotify = respond;
        else respond();
    });
    let web;
    try {
        for (const name of ['public', 'src', 'utils', 'vendor', 'templates', 'locales', 'operations', 'bin']) {
            fs.cpSync(path.resolve(name), path.join(directory, name), {recursive: true});
        }
        fs.mkdirSync(path.join(directory, 'modules'));
        const setup = path.join(directory, 'fixture.php');
        fs.writeFileSync(setup, phpFixture);
        const router = path.join(directory, 'router.php');
        fs.writeFileSync(router, `<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_file(__DIR__ . '/public' . $path)) return false;
$segments = explode('/', trim($path, '/'));
$_GET['page'] = array_pop($segments);
if ($segments !== []) $_GET['category'] = $segments[0];
require __DIR__ . '/public/index.php';
`);
        const [originalUrl, secondUrl, gotifyUrl] = await Promise.all([listen(primary.server), listen(second.server), listen(gotify)]);
        const env = {
            PATH: process.env.PATH, SystemRoot: process.env.SystemRoot, TEMP: directory, TMP: directory,
            APP_ENV: 'testing', APP_DEBUG: 'false', AUTH_ENABLED: 'false', FORCE_HTTPS: 'false', TRUSTED_PROXIES: ' ',
            DB_DRIVER: 'sqlite3', DB_NAME: path.join(directory, 'test.sqlite'),
            PUSH_ENABLED: 'true', GOTIFY_URL: gotifyUrl, GOTIFY_APP_TOKEN: 'synthetic-notification-key',
            APP_URL: 'http://127.0.0.1:8080', JELLYFIN_VERIFY_SSL: 'true',
            TRENDING_EXCLUDE_LIBRARIES: 'Fixture excluded library',
        };
        const invoke = async (php, args) => (await execute('php', [php, ...args], {cwd: directory, env, timeout: 35000})).stdout;
        const inspect = async () => JSON.parse(await invoke(setup, ['inspect']));
        const poll = (...args) => invoke(path.join(directory, 'bin', 'console.php'), ['history:poll', ...args]);
        const artworkPoll = (...args) => invoke(path.join(directory, 'bin', 'console.php'), ['artwork:poll', ...args]);
        await invoke(setup, ['register-primary', originalUrl]);
        primary.empty = true;
        await poll();
        assert.equal(primary.count, 1);
        assert.equal(second.count, 0);
        assert.equal((await inspect()).status.default, 'success');
        primary.empty = false;
        const available = http.createServer();
        await listen(available);
        const port = available.address().port;
        await new Promise(resolve => available.close(resolve));
        web = spawn('php', ['-S', '127.0.0.1:' + port, '-t', path.join(directory, 'public'), router], {cwd: directory, env, stdio: 'ignore'});
        const app = 'http://127.0.0.1:' + port;
        let soloSettings;
        for (let i = 0; i < 80; i++) {
            try { soloSettings = await fetch(app + '/settings'); break; }
            catch { await new Promise(resolve => setTimeout(resolve, 50)); }
        }
        assert.equal(soloSettings?.status, 200);
        const soloCookie = (soloSettings.headers.get('set-cookie') ?? '').split(';')[0];
        const soloCsrf = (await soloSettings.text()).match(/name="csrf-token" content="([^"]+)"/)?.[1];
        assert.ok(soloCookie && soloCsrf);
        const saveTracking = (minutes, section = 'short-plays') => fetch(app + '/settings?req=settings', {
            method: 'POST', headers: {Cookie: soloCookie}, redirect: 'manual',
            body: new URLSearchParams({csrf_token: soloCsrf, settings_section: section, collection_notice_minutes: minutes}),
        });
        const selectedThreshold = async () => {
            const response = await fetch(app + '/settings?section=tracking', {headers: {Cookie: soloCookie}});
            const menu = (await response.text()).match(/<select name="collection_notice_minutes"[^>]*>([\s\S]*?)<\/select>/);
            return menu?.[1].match(/value="(\d+)" selected/)?.[1];
        };
        assert.equal(await selectedThreshold(), '5');
        assert.equal((await saveTracking('3')).status, 400);
        assert.equal((await saveTracking('0')).status, 302);
        assert.equal(await selectedThreshold(), '0');
        assert.equal((await saveTracking('10', 'downloads')).status, 302);
        assert.equal(await selectedThreshold(), '0');
        assert.equal((await saveTracking('5')).status, 302);
        // A new server has neither another year nor another viewer to select.
        const firstYear = await fetch(app + '/statistics/year');
        assert.equal(firstYear.status, 200);
        const firstPage = await firstYear.text();
        assert.ok(firstPage.includes('No plays yet'));
        assert.ok(firstPage.includes('class="empty-state-action" href="/history"'));
        assert.ok(!firstPage.includes('class="recap-controls"'));
        assert.ok(!firstPage.includes('data-recap-export='));
        const originalId = primary.id;
        primary.id = 'solo-replacement';
        const beforeSolo = [primary.plugin, primary.pluginProbes, primary.itemReads, primary.userReads, primary.libraries];
        const soloReporting = app + '/api/playback-reporting.php';
        assert.equal((await (await fetch(soloReporting + '?probe=1')).json()).available, false);
        const wrongImport = await fetch(soloReporting, {
            method: 'POST', headers: {Cookie: soloCookie, 'X-CSRF-Token': soloCsrf, Accept: 'application/x-ndjson'},
            body: new URLSearchParams({import_source: 'plugin', commit: '1'}),
        });
        assert.match(wrongImport.headers.get('content-type'), /ndjson/);
        assert.equal(JSON.parse((await wrongImport.text()).trim().split('\n').at(-1)).phase, 'error');
        assert.equal((await inspect()).plays.length, 0);
        assert.equal((await fetch(app + '/api/libraries.php')).status, 502);
        const warm = () => invoke(path.join(directory, 'bin', 'console.php'), ['libraries:warm']);
        assert.doesNotMatch(await warm(), /cache refreshed/);
        const soloMonth = await invoke(setup, ['seed-solo']);
        const soloStats = await fetch(app + '/statistics?range=all');
        assert.equal(soloStats.status, 200);
        assert.ok((await soloStats.text()).includes('Solo retained title'));
        // A different server cannot supply evidence for a ranking exclusion.
        // The play stays in day History, and local library evidence restores both recaps.
        const soloDay = await fetch(app + '/api/recap-day.php?month=' + soloMonth + '&day=1');
        assert.equal(soloDay.status, 200);
        assert.equal((await soloDay.json()).entries[0].title, 'Solo retained title');
        const recaps = ['/statistics/recap?month=' + soloMonth, '/statistics/year?year=' + soloMonth.slice(0, 4)];
        for (const path of recaps) {
            const response = await fetch(app + path);
            assert.equal(response.status, 200);
            const html = await response.text();
            assert.ok(!html.includes('Solo retained title'));
            assert.ok(html.includes('whose library could not be confirmed'));
            if (path.startsWith('/statistics/year')) {
                assert.ok(html.includes('action="/statistics/year"'));
                assert.ok(html.includes('name="year"'));
            }
        }
        await invoke(setup, ['confirm-solo-library']);
        for (const path of recaps) {
            const response = await fetch(app + path);
            assert.equal(response.status, 200);
            assert.ok((await response.text()).includes('Solo retained title'));
        }
        assert.deepEqual([primary.plugin, primary.pluginProbes, primary.itemReads, primary.userReads, primary.libraries], beforeSolo);

        primary.offline = true;
        const backupPath = path.join(directory, 'offline-reporting.tsv');
        fs.writeFileSync(backupPath, ['2026-03-16 01:00:00', '42', '43', 'Movie', 'Solo offline backup', 'DirectPlay', 'Fixture client',
            'Fixture device', '2400'].join('\t') + '\n');
        assert.equal(JSON.parse(await invoke(setup, ['solo-offline-backup', backupPath])).inserted, 1);
        const storedBackup = (await inspect()).plays.find(row => row.item_name === 'Solo offline backup');
        assert.equal(storedBackup.notified, 1);
        assert.equal(storedBackup.user_name, null);
        primary.offline = false;
        primary.id = originalId;
        assert.match(await warm(), /cache refreshed/);
        const warmedReads = primary.libraries;
        primary.id = 'solo-replacement';
        const warmSoloLibrary = (await (await fetch(app + '/api/libraries.php')).json()).libraries[0];
        assert.equal(warmSoloLibrary.name, 'Original library');
        assert.equal(primary.libraries, warmedReads);
        primary.id = originalId;
        await invoke(setup, ['clear-solo-fixture']);

        const secondary = JSON.parse(await invoke(setup, ['register-secondary', secondUrl]));
        assert.equal(secondary.name, 'Second');
        await poll();
        await poll('--all-servers');
        // SQLite defers History writes that contend with another local writer.
        // Let each fixture source settle before checking retained state.
        await poll('--server=jellyfin-primary');
        await poll('--server=' + secondary.id);
        const stored = await inspect();
        assert.equal(stored.plays.length, 2);
        const bySource = Object.fromEntries(stored.plays.map(row => [row.server_id, row]));
        assert.equal(bySource['jellyfin-primary'].item_name, 'Original film');
        assert.equal(bySource[secondary.id].item_name, 'Second film');
        assert.equal(bySource[secondary.id].item_id, bySource['jellyfin-primary'].item_id);
        assert.equal(bySource[secondary.id].user_id, bySource['jellyfin-primary'].user_id);
        assert.equal(bySource[secondary.id].library, 'Second library');
        assert.equal(stored.status[secondary.id], 'success');
        assert.equal(stored.status.default, 'success');
        assert.equal(messages.length, 2);
        assert.ok(messages.some(message => message.message.endsWith('\nSecond')
            && message.extras['client::notification'].click.url.endsWith('/now-playing?server=' + secondary.id)));
        assert.ok(messages.some(message => message.message.endsWith('\nOriginal')
            && message.extras['client::notification'].click.url.endsWith('/now-playing?server=jellyfin-primary')));

        // History keeps one progress observation per epoch second.
        const nextObservation = (bySource[secondary.id].last_sample_epoch + 1) * 1000;
        if (Date.now() < nextObservation) {
            await new Promise(resolve => setTimeout(resolve, nextObservation - Date.now() + 10));
        }
        primary.slow = true;
        second.positionTicks = 2_400_000_000;
        const secondBeforeSlow = second.count;
        const pass = poll('--all-servers');
        let healthyRanWhilePrimaryWaited = false;
        for (let i = 0; i < 160; i++) {
            if (primary.waiting && second.count > secondBeforeSlow) {
                healthyRanWhilePrimaryWaited = true;
                break;
            }
            await new Promise(resolve => setTimeout(resolve, 25));
        }
        await pass;
        assert.ok(healthyRanWhilePrimaryWaited, 'the secondary ran while the first source was still waiting on its upstream');
        const slowPass = await inspect();
        assert.equal(slowPass.status.default, 'failed');
        if (slowPass.status[secondary.id] === 'deferred') {
            assert.equal(slowPass.deferReason[secondary.id], 'history_drain_deferred');
            assert.equal(await invoke(setup, ['pending', secondary.id]), 'true');
            await poll('--server=' + secondary.id);
        } else {
            assert.equal(slowPass.status[secondary.id], 'success');
        }
        const healthyRecorded = await inspect();
        assert.equal(healthyRecorded.status[secondary.id], 'success');
        assert.equal(healthyRecorded.plays.find(row => row.server_id === secondary.id)?.watched_sec, 240);
        assert.equal(await invoke(setup, ['pending', secondary.id]), 'false');
        primary.slow = false;
        await poll('--server=jellyfin-primary');
        assert.equal((await inspect()).status.default, 'success');
        assert.equal((await inspect()).plays.length, 2);
        assert.equal(messages.length, 2);

        const playing = JSON.parse(await invoke(setup, ['payload', secondary.id]));
        assert.ok(playing.streams[0].avatarUrl.includes('server=' + secondary.id));
        assert.equal(playing.streams[0].jellyfinUrl, 'https://watch-second.example.test/media/web/#/details?id=same-item&serverId=fixture-Second');
        const image = await fetch(app + playing.streams[0].avatarUrl);
        assert.equal(image.status, 200);
        assert.deepEqual(Buffer.from(await image.arrayBuffer()), secondPng);
        const originalImage = await fetch(app + '/api/image.php?user=same-user');
        assert.deepEqual(Buffer.from(await originalImage.arrayBuffer()), primaryPng);
        await artworkPoll();
        assert.ok(primary.artwork > 0 && second.artwork > 0, 'scheduled artwork collection must fetch each source independently');
        const posterPath = '/api/image.php?item=same-item&type=Primary&retained=1&direct=1';
        const originalRetained = await fetch(app + posterPath);
        assert.equal(originalRetained.status, 200);
        assert.deepEqual(Buffer.from(await originalRetained.arrayBuffer()), primaryPng);
        const secondaryActivePoster = await fetch(app + posterPath + '&server=' + secondary.id);
        assert.equal(secondaryActivePoster.status, 200);
        assert.deepEqual(Buffer.from(await secondaryActivePoster.arrayBuffer()), secondPng);
        const primaryIdentity = primary.id;
        primary.id = 'replacement-original';
        primary.omitServerIds = true;
        primary.session = 'wrong-primary-session';
        assert.equal((await fetch(app + '/api/image.php?user=same-user')).status, 404);
        await poll('--server=jellyfin-primary');
        assert.equal((await inspect()).status.default, 'failed');
        assert.equal((await inspect()).plays.length, 2);
        assert.deepEqual(Buffer.from(await (await fetch(app + posterPath)).arrayBuffer()), primaryPng);
        primary.id = primaryIdentity;
        primary.omitServerIds = false;
        primary.session = 'same-session';

        assert.equal((await fetch(app + '/api/image.php?user=same-user&server=' + 'a'.repeat(32))).status, 404);
        const secondIdentity = second.id;
        second.id = 'replacement-remote';
        assert.equal((await fetch(app + playing.streams[0].avatarUrl)).status, 404);
        second.id = secondIdentity;

        await invoke(setup, ['queue', secondary.id]);
        second.holdSessions = true;
        second.session = 'started-during-retirement';
        const stalePoll = poll('--server=' + secondary.id);
        for (let i = 0; i < 80 && !second.releaseSessions; i++) {
            await new Promise(resolve => setTimeout(resolve, 25));
        }
        assert.equal(typeof second.releaseSessions, 'function');
        await invoke(setup, ['retire', secondary.id]);
        second.releaseSessions();
        await stalePoll;
        assert.equal(await invoke(setup, ['pending', secondary.id]), 'true');
        assert.equal((await inspect()).plays.length, 2);
        assert.equal(messages.length, 2);

        second.holdSessions = false;
        second.session = 'same-session';
        const secondRetained = await fetch(app + posterPath + '&server=' + secondary.id);
        assert.deepEqual(Buffer.from(await secondRetained.arrayBuffer()), secondPng);
        assert.equal((await fetch(app + playing.streams[0].avatarUrl)).status, 404);
        const beforeRetired = second.count;
        await poll('--server=' + secondary.id);
        assert.equal(second.count, beforeRetired);
        assert.equal((await inspect()).plays.length, 2);
        assert.equal(await invoke(setup, ['pending', secondary.id]), 'true');

        await invoke(setup, ['enable', secondary.id]);
        await poll('--server=' + secondary.id);
        const resumed = await inspect();
        assert.equal(await invoke(setup, ['pending', secondary.id]), 'false');
        assert.equal(resumed.plays.length, 3);
        assert.equal(resumed.plays.find(row => row.item_id === 'pending-item')?.server_id, secondary.id);
        assert.equal(messages.length, 3);

        const month = await invoke(setup, ['seed-reads', secondary.id]);
        await invoke(path.join(directory, 'bin', 'console.php'), ['libraries:warm', '--all-servers']);
        const follow = (endpoint, id, query = {}) => fetch(app + endpoint + '?' + new URLSearchParams({...query, server: id}));
        for (const [id, label, peer] of [['jellyfin-primary', 'Original', 'Second'], [secondary.id, 'Second', 'Original']]) {
            const history = await follow('/history', id, {search: 'Scoped read', range: 'all'});
            const html = await history.text();
            assert.equal(history.status, 200);
            assert.ok(html.includes('Scoped read ' + label), endpointDescription('History', label, html));
            assert.ok(!html.includes('Scoped read ' + peer));
            assert.match(html, new RegExp('server=' + id));
            const csv = await follow('/api/history-export.php', id, {search: 'Scoped read', range: 'all'});
            assert.match(csv.headers.get('content-type'), /text\/csv/);
            const exported = await csv.text();
            assert.match(exported, new RegExp('Scoped read ' + label));
            assert.doesNotMatch(exported, new RegExp('Scoped read ' + peer));
            const count = await follow('/api/history-export.php', id, {search: 'Scoped read', range: 'all', preview: '1'});
            assert.deepEqual(await count.json(), {plays: 1});
            const stats = await follow('/statistics', id, {range: 'all'});
            const statsHtml = await stats.text();
            assert.equal(stats.status, 200);
            assert.ok(statsHtml.includes('Scoped read ' + label), endpointDescription('Statistics', label, statsHtml));
            assert.ok(!statsHtml.includes('Scoped read ' + peer));
            assert.match(statsHtml, new RegExp('server=' + id));
            const recap = await follow('/api/recap-day.php', id, {month, day: '1'});
            assert.equal(recap.status, 200);
            const [entry] = (await recap.json()).entries;
            assert.equal(entry.title, 'Scoped read ' + label);
            assert.match(entry.avatarUrl, new RegExp('server=' + id));
            assert.match(entry.poster, new RegExp('server=' + id));
            const response = await follow('/api/libraries.php', id);
            const libraries = await response.json();
            assert.equal(response.status, 200);
            assert.equal(libraries.cached, true);
            assert.equal(libraries.libraries[0].name, label + ' library');
            assert.match(libraries.libraries[0].banner, new RegExp('server=' + id));
        }
        for (const endpoint of ['/history', '/statistics', '/statistics/recap', '/libraries', '/api/history-export.php',
            '/api/recap-day.php', '/api/libraries.php']) {
            assert.equal((await follow(endpoint, 'a'.repeat(32))).status, 404, endpoint);
            assert.equal((await fetch(app + endpoint + '?server[]=jellyfin-primary')).status, 404, endpoint);
        }

        const settings = await fetch(app + '/settings');
        const cookie = (settings.headers.get('set-cookie') ?? '').split(';')[0];
        const csrf = (await settings.text()).match(/name="csrf-token" content="([^"]+)"/)?.[1];
        assert.ok(cookie && csrf, 'expected a fixture session with a CSRF token');
        const sendImport = (endpoint, fields, file = null, commit = false) => {
            const form = new FormData();
            for (const [key, value] of Object.entries(fields)) form.append(key, value);
            if (file !== null) form.append('jellydash_history', new Blob([file], {type: 'text/csv'}), 'history.csv');
            if (commit) form.append('commit', '1');
            return fetch(app + '/api/' + endpoint + '.php', {
                method: 'POST', headers: {Cookie: cookie, 'X-CSRF-Token': csrf, Accept: commit ? 'application/x-ndjson' : 'application/json'},
                body: form,
            });
        };
        const exportForRestore = await follow('/api/history-export.php', 'jellyfin-primary', {search: 'Scoped read', range: 'all'});
        const backup = (await exportForRestore.text()).replaceAll('same-read', 'restore-only').replace('Scoped read Original', 'Restored fixture');
        assert.equal((await sendImport('history-csv', {}, backup)).status, 400);
        const previewA = await (await sendImport('history-csv', {server: 'jellyfin-primary'}, backup)).json();
        const previewB = await (await sendImport('history-csv', {server: secondary.id}, backup)).json();
        assert.equal(previewA.server, 'jellyfin-primary');
        assert.equal(previewB.server, secondary.id);
        assert.equal(previewB.importable, 1);
        assert.equal((await sendImport('history-csv', {server: secondary.id}, backup, true)).status, 400);
        assert.equal((await sendImport('history-csv', {server: 'jellyfin-primary', preview_token: previewB.previewToken}, backup, true)).status, 400);
        assert.equal((await sendImport('history-csv', {server: secondary.id, preview_token: previewB.previewToken}, backup + '\n', true)).status, 400);
        const csvCommit = await sendImport('history-csv', {server: secondary.id, preview_token: previewB.previewToken}, backup, true);
        assert.match(csvCommit.headers.get('content-type'), /ndjson/);
        assert.equal(JSON.parse((await csvCommit.text()).trim().split('\n').at(-1)).inserted, 1);

        const pluginFields = {server: secondary.id, import_source: 'plugin'};
        const pluginPreviewResponse = await sendImport('playback-reporting', pluginFields);
        const pluginPreview = await pluginPreviewResponse.json();
        assert.equal(pluginPreviewResponse.status, 200);
        assert.equal(pluginPreview.importable, 1);
        assert.equal(primary.plugin, 0);
        assert.ok(second.plugin > 0);
        assert.equal((await sendImport('playback-reporting', {
            server: 'jellyfin-primary', import_source: 'plugin', preview_token: pluginPreview.previewToken,
        }, null, true)).status, 400);
        const pluginCommit = await sendImport('playback-reporting', {...pluginFields, preview_token: pluginPreview.previewToken}, null, true);
        assert.match(pluginCommit.headers.get('content-type'), /ndjson/);
        assert.equal(JSON.parse((await pluginCommit.text()).trim().split('\n').at(-1)).inserted, 1);
        const imported = (await inspect()).plays.filter(row => ['Restored fixture', 'Second reporting import'].includes(row.item_name));
        assert.equal(imported.length, 2);
        assert.ok(imported.every(row => row.server_id === secondary.id && row.notified === 1));
        assert.equal(imported.find(row => row.item_id === '43')?.user_name, 'Second Report viewer');
        assert.equal(imported.find(row => row.item_id === '43')?.library, 'Second library');
        assert.equal(primary.plugin, 0);

        await invoke(setup, ['retire', secondary.id]);
        assert.equal((await sendImport('history-csv', {server: secondary.id, preview_token: previewB.previewToken}, backup, true)).status, 400);
        const libraryReads = second.libraries;
        const retired = await follow('/api/libraries.php', secondary.id);
        const retainedLibrary = await retired.json();
        assert.equal(retainedLibrary.stale, true);
        assert.equal(retainedLibrary.libraries[0].name, 'Second library');
        assert.equal(second.libraries, libraryReads);
        const retainedHistory = await follow('/history', secondary.id, {search: 'Scoped read', range: 'all'});
        assert.ok((await retainedHistory.text()).includes('Scoped read Second'));
        await invoke(setup, ['enable', secondary.id]);
        assert.equal((await sendImport('history-csv', {server: secondary.id, preview_token: previewB.previewToken}, backup, true)).status, 400);
        holdGotify = true;
        await invoke(setup, ['queue', secondary.id, 'delivery']);
        const delivery = poll('--server=' + secondary.id);
        for (let i = 0; i < 80 && !releaseGotify; i++) {
            await new Promise(resolve => setTimeout(resolve, 25));
        }
        assert.equal(typeof releaseGotify, 'function');
        let retirementFinished = false;
        const retirement = invoke(setup, ['retire', secondary.id]).then(() => { retirementFinished = true; });
        await new Promise(resolve => setTimeout(resolve, 250));
        assert.equal(retirementFinished, false, 'retirement must wait for an already-started delivery');
        holdGotify = false;
        releaseGotify();
        await Promise.all([delivery, retirement]);
        const sentBeforeRetirement = (await inspect()).plays.find(row => row.item_id === 'delivery-item');
        assert.equal(sentBeforeRetirement?.notified, 1);
        const messagesAfterRetirement = messages.length;
        await poll('--server=' + secondary.id);
        assert.equal(messages.length, messagesAfterRetirement);
        await invoke(setup, ['enable', secondary.id]);
        second.item = 'artwork-during-retirement';
        second.session = 'artwork-session';
        await poll('--server=' + secondary.id);
        second.holdArtwork = second.item;
        const inFlightArtwork = artworkPoll('--server=' + secondary.id);
        for (let i = 0; i < 80 && !second.releaseArtwork; i++) {
            await new Promise(resolve => setTimeout(resolve, 25));
        }
        assert.equal(typeof second.releaseArtwork, 'function');
        await invoke(setup, ['retire', secondary.id]);
        second.releaseArtwork();
        await inFlightArtwork;
        const newPoster = await fetch(app + '/api/image.php?item=' + second.item + '&type=Primary&retained=1&direct=1&server=' + secondary.id);
        assert.equal(newPoster.status, 404);
        assert.deepEqual(Buffer.from(await (await fetch(app + posterPath + '&server=' + secondary.id)).arrayBuffer()), secondPng);
        second.holdArtwork = null;
        await invoke(setup, ['enable', secondary.id]);
        const secondaryLibraries = () => follow('/api/libraries.php', secondary.id);
        await invoke(path.join(directory, 'bin', 'console.php'), ['libraries:warm', '--all-servers']);
        const warmCard = (await (await secondaryLibraries()).json()).libraries[0];
        assert.equal(warmCard.lastUser, 'Second viewer');
        const exclusionSettings = await fetch(app + '/settings?exclusions=' + secondary.id, {headers: {Cookie: cookie}});
        const exclusionForm = (await exclusionSettings.text()).split('id="server-exclusions"')[1].split('</form>')[0];
        const revision = exclusionForm.match(/name="revision" value="(\d+)"/)[1];
        const saveExclusions = await fetch(app + '/settings?req=server-exclusions', {
            method: 'POST', redirect: 'manual', headers: {Cookie: cookie},
            body: new URLSearchParams({csrf_token: csrf, revision, server: secondary.id, monitoring_users: 'Second viewer',
                notification_users: '', notification_libraries: '', ranking_libraries: ''}),
        });
        assert.equal(saveExclusions.status, 303);
        second.libraryUnavailable = true;
        assert.equal((await secondaryLibraries()).status, 502);
        await invoke(setup, ['retire', secondary.id]);
        assert.equal((await secondaryLibraries()).status, 502);
        second.libraryUnavailable = false;
        await invoke(setup, ['enable', secondary.id]);
        await invoke(path.join(directory, 'bin', 'console.php'), ['libraries:warm', '--all-servers']);
        const filteredCard = (await (await secondaryLibraries()).json()).libraries[0];
        assert.notEqual(filteredCard.lastUser, 'Second viewer');
        assert.ok(filteredCard.totalPlaysRaw < warmCard.totalPlaysRaw);
        const originalCard = (await (await follow('/api/libraries.php', 'jellyfin-primary')).json()).libraries[0];
        assert.equal(originalCard.lastUser, 'Original viewer');

        const primaryProbesBeforeFailure = primary.pluginProbes;
        await invoke(setup, ['break-secondary-storage']);
        const failedProbe = await follow('/api/playback-reporting.php', secondary.id, {probe: '1'});
        assert.equal(failedProbe.status, 503);
        assert.equal(primary.pluginProbes, primaryProbesBeforeFailure);
        await invoke(setup, ['restore-secondary-storage']);
        await invoke(setup, ['lose-primary-config']);
        const upstreamCounts = [primary.count, second.count];
        await poll();
        assert.deepEqual([primary.count, second.count], [upstreamCounts[0], upstreamCounts[1] + 1]);
        assert.equal((await inspect()).status[secondary.id], 'success');
        console.log('Scoped collection, reads, notifications, media, and import checks passed');
    } finally {
        if (web && web.exitCode === null) {
            const exited = once(web, 'exit');
            web.kill();
            await exited;
        }
        await Promise.all([primary.server, second.server, gotify].map(server => new Promise(resolve => server.close(resolve))));
        fs.rmSync(directory, {recursive: true, force: true});
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
