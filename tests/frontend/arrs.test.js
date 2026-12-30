import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '../..');

test('Arrs JS has no em dashes and uses safe URL checks', () => {
    const arrsJs = fs.readFileSync(path.join(root, 'public/assets/js/arrs.js'), 'utf8');
    const settingsJs = fs.readFileSync(path.join(root, 'public/assets/js/arrs-settings.js'), 'utf8');
    const css = fs.readFileSync(path.join(root, 'public/assets/css/arrs.css'), 'utf8');

    assert.equal(arrsJs.includes('\u2014'), false);
    assert.equal(settingsJs.includes('\u2014'), false);
    assert.equal(css.includes('\u2014'), false);
    assert.match(arrsJs, /const safeUrl =/);
    assert.match(arrsJs, /\/api\/arrs\.php/);
    assert.match(arrsJs, /\/api\/arrs-search\.php/);
    assert.match(settingsJs, /\/api\/arrs-connections\.php/);
});

test('Arrs templates exist and sidebar entry stays conditional', () => {
    const sidebar = fs.readFileSync(path.join(root, 'templates/_sidebar.twig'), 'utf8');
    const indexTwig = fs.readFileSync(path.join(root, 'templates/arrs/index.twig'), 'utf8');
    const settingsTwig = fs.readFileSync(path.join(root, 'templates/settings/_arrs_connections.twig'), 'utf8');

    assert.match(sidebar, /\{% if arrs_configured %\}/);
    assert.match(indexTwig, /_header_metrics\.twig/);
    assert.match(indexTwig, /statistics-view-nav/);
    assert.match(settingsTwig, /data-arrs-dialog/);
});
