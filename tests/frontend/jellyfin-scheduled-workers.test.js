'use strict';

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'jellydash-worker-cadence-'));
try {
    fs.mkdirSync(path.join(directory, 'bin'));
    fs.writeFileSync(path.join(directory, 'bin', 'console.php'), `<?php
$id = substr($argv[2], strlen('--server='));
$log = dirname(__DIR__) . '/observations';
$record = static function (string $event) use ($log, $id): void {
    file_put_contents($log, json_encode([$id, $event, microtime(true)]) . PHP_EOL, FILE_APPEND | LOCK_EX);
};
$record('start');
if ($id === 'slow') usleep(3300000);
$record('end');
`);
    const main = path.join(directory, 'watch.php');
    fs.writeFileSync(main, `<?php
define('ROOT_DIR', __DIR__);
require $argv[1];
$start = microtime(true);
(new Mk\\Framework\\Console\\JellyfinWorkerGroup())->watchHistory(
    static function () use ($start): array {
        $elapsed = microtime(true) - $start;
        if ($elapsed > 2.7) return [];
        return $elapsed > 0.8 ? ['slow', 'healthy', 'added'] : ['slow', 'healthy'];
    }, 1
);
`);
    execFileSync('php', [main, path.resolve('src/Console/JellyfinWorkerGroup.php')], {timeout: 15000});
    const events = fs.readFileSync(path.join(directory, 'observations'), 'utf8').trim().split(/\r?\n/).map(line => JSON.parse(line));
    const slow = events.filter(([id]) => id === 'slow');
    assert.deepEqual(slow.map(([, event]) => event), ['start', 'end']);
    const healthy = events.filter(([id, event]) => id === 'healthy' && event === 'start');
    assert.ok(healthy.filter(([, , time]) => time < slow[1][2]).length >= 2, 'The healthy server polls again while the slow request is still running.');
    assert.ok(events.some(([id, event]) => id === 'added' && event === 'start'), 'New sources join without restarting the scheduler.');

    const timeoutRunner = path.join(directory, 'run-timeout.php');
    fs.writeFileSync(timeoutRunner, `<?php
define('ROOT_DIR', __DIR__);
require $argv[1];
$group = new Mk\\Framework\\Console\\JellyfinWorkerGroup(graceSeconds: 0.1);
$okLong = $group->run('libraries:warm', ['healthy'], 2.0);
$timedOut = $group->run('libraries:warm', ['slow'], 0.3);
echo json_encode(['okLong' => $okLong, 'timedOut' => $timedOut]);
`);
    const timeoutResult = JSON.parse(execFileSync('php', [timeoutRunner, path.resolve('src/Console/JellyfinWorkerGroup.php')], {timeout: 10000, stdio: ['ignore', 'pipe', 'ignore']}).toString('utf8'));
    assert.equal(timeoutResult.okLong, true, 'Worker within custom timeout succeeds.');
    assert.equal(timeoutResult.timedOut, false, 'Worker exceeding custom timeout is terminated and reported as failed.');
} finally {
    fs.rmSync(directory, {recursive:true, force:true});
}
