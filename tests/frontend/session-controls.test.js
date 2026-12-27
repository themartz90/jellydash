'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const rootDir = path.resolve(__dirname, '..', '..');

function runCardRender(sessionControlsEnabled, streamOverrides = {}, multiView = false) {
    const root = {
        dataset: { sessionControls: sessionControlsEnabled ? '1' : '0', serverId: 'srv-1' },
        hasAttribute: (name) => (multiView && name === 'data-multi-now-playing'),
        addEventListener: () => {},
        querySelectorAll: () => [],
        classList: { contains: () => false },
    };
    const hooks = {};
    const window = {
        JellydashFrontendTestHooks: hooks,
        JellydashI18n: { t: (key) => key, number: (v) => String(v) },
        setInterval: () => 1,
        setTimeout: () => 1,
        clearTimeout: () => {},
    };
    const document = {
        hidden: true,
        querySelector: (sel) => (sel === '[data-now-playing-root]' || sel === '[data-live-label]' || sel === '[data-live-dot]' ? root : null),
        addEventListener: () => {},
    };
    vm.runInNewContext(
        fs.readFileSync(path.join(rootDir, 'public/assets/js/now-playing.js'), 'utf8'),
        { window, document, Element: function () {}, URL, Map, Set, Number, String, Array, Date },
        { filename: 'public/assets/js/now-playing.js' },
    );

    const stream = {
        id: 'raw-sess-1',
        itemId: 'item-42',
        title: 'Arrival',
        user: 'Maya',
        device: 'Living Room',
        isPaused: false,
        isLive: false,
        isTranscode: false,
        supportsRemoteControl: true,
        supportsMessage: true,
        ...streamOverrides,
    };
    return hooks.renderNowPlayingCard(stream);
}

function testNowPlayingControlGating() {
    // Disabled globally -> zero buttons.
    const hidden = runCardRender(false);
    assert.doesNotMatch(hidden, /data-stream-controls/);
    assert.doesNotMatch(hidden, /data-session-action/);

    // Enabled globally, stream has no capability -> zero buttons.
    const unsupported = runCardRender(true, { supportsRemoteControl: false, supportsMessage: false });
    assert.doesNotMatch(unsupported, /data-stream-controls/);

    // Enabled globally, message-only -> only message button.
    const messageOnly = runCardRender(true, { supportsRemoteControl: false, supportsMessage: true });
    assert.match(messageOnly, /data-session-action="message"/);
    assert.doesNotMatch(messageOnly, /data-session-action="pause"/);
    assert.doesNotMatch(messageOnly, /data-session-action="stop"/);

    // Enabled globally, playing + remote + message -> pause, message, stop.
    const full = runCardRender(true, { isPaused: false });
    assert.match(full, /data-control-session-id="raw-sess-1"/);
    assert.match(full, /data-control-server-id="srv-1"/);
    assert.match(full, /data-session-action="pause"/);
    assert.match(full, /data-session-action="message"/);
    assert.match(full, /data-session-action="stop"/);

    // Paused stream flips pause button to unpause.
    const paused = runCardRender(true, { isPaused: true });
    assert.match(paused, /data-session-action="unpause"/);

    // Multi-server keeps rawSessionId + controlServerId distinct from scoped id.
    const multi = runCardRender(true, {
        id: 'srv-2:real-sess-9',
        rawSessionId: 'real-sess-9',
        controlServerId: 'srv-2',
    }, true);
    assert.match(multi, /data-control-session-id="real-sess-9"/);
    assert.match(multi, /data-control-server-id="srv-2"/);

    // Dialog & script checks.
    const sessionJs = fs.readFileSync(path.join(rootDir, 'public/assets/js/session-controls.js'), 'utf8');
    assert.match(sessionJs, /'X-CSRF-Token': csrfToken/);
    assert.match(sessionJs, /\/api\/session-control\.php/);
    assert.match(sessionJs, /data-session-stop-dialog/);
    assert.match(sessionJs, /data-session-message-dialog/);

    console.log('Now Playing session controls frontend tests passed.');
}

testNowPlayingControlGating();
