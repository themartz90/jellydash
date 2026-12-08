(() => {
    'use strict';
    const root = document.querySelector('[data-multi-now-playing]');
    if (!root || typeof window.JellydashMultiCard !== 'function') return;
    const label = document.querySelector('[data-live-label]');
    const dot = document.querySelector('[data-live-dot]');
    const i18n = window.JellydashI18n;
    const text = (key, fallback, params = {}) => i18n?.t('playback.' + key, params) ?? fallback;
    let sources;
    try { sources = JSON.parse(root.dataset.sources); } catch { return; }
    if (!Array.isArray(sources)) return;
    const sections = new Map(Array.from(root.querySelectorAll('[data-source-id]')).map(section => [section.dataset.sourceId, section]));
    const entries = sources.map(source => ({...source, section:sections.get(source.id), pending:false, timer:null, success:false, streams:0, users:0, controller:null, attempted:false, lastSuccessAt:null, lastTime:''})).filter(entry => entry.section);
    const queue = [];
    const limit = 4;
    let running = 0;
    let suspended = false;
    let authExpired = false;
    let generation = 0;
    function updateSummary() {
        const reported = entries.filter(entry => entry.success);
        const streams = reported.reduce((total, entry) => total + entry.streams, 0);
        const users = reported.reduce((total, entry) => total + entry.users, 0);
        label.textContent = reported.length ? text('multi_summary', `${streams} streams · ${reported.length} of ${entries.length} servers reporting`, {streams, users, reported:reported.length, total:entries.length}) : (entries.some(entry => !entry.attempted) ? text('multi_checking', 'Checking servers…') : text('multi_no_reports', 'No servers are reporting.'));
        dot.classList.toggle('is-live', streams > 0);
        dot.classList.toggle('is-idle', streams === 0);
        const badge = document.querySelector('[data-nav-count]');
        if (badge) {
            badge.textContent = reported.length ? (i18n?.number(streams) ?? String(streams)) : '';
            badge.classList.remove('is-loading');
            badge.classList.toggle('is-stale', reported.length !== entries.length);
        }
    }
    function render(entry, payload) {
        if (!Array.isArray(payload.streams) || !payload.stats || typeof payload.stats !== 'object') throw new Error('Invalid response');
        const grid = entry.section.querySelector('[data-source-streams]');
        const status = entry.section.querySelector('[data-source-status]');
        entry.attempted = true; entry.success = true;
        entry.lastSuccessAt = Date.now();
        entry.lastTime = typeof payload.refreshed_time === 'string' && payload.refreshed_time ? payload.refreshed_time : new Date().toLocaleTimeString(document.documentElement?.lang || undefined, {hour:'2-digit', minute:'2-digit'});
        entry.streams = payload.streams.length;
        entry.users = Number.isFinite(Number(payload.stats.active_users)) ? Math.max(0, Number(payload.stats.active_users)) : 0;
        entry.section.classList.remove('is-offline', 'is-stale');
        const busy = grid.querySelector('.is-diagnostics-open') || (document.activeElement && grid.contains(document.activeElement));
        if (!busy) {
            const fragment = document.createDocumentFragment();
            for (const stream of payload.streams) {
                const key = `${entry.id}:${String(stream.id || '')}`;
                const diagnostics = `${entry.id}-${String(stream.diagnosticsId || '')}`;
                const scoped = {...stream, id:key, diagnosticsId:diagnostics, display:{...stream.display, id:key, diagnosticsId:diagnostics}};
                const template = document.createElement('template');
                template.innerHTML = window.JellydashMultiCard(scoped).trim();
                const card = template.content.firstElementChild;
                const badge = document.createElement('span'); badge.className = 'multi-source-badge'; badge.textContent = entry.name;
                const status = card.querySelector('.now-pill');
                const stack = document.createElement('div');
                stack.className = 'multi-status-stack';
                status.replaceWith(stack);
                stack.append(status, badge);
                fragment.append(card);
            }
            grid.replaceChildren(fragment);
        }
        const state = busy ? text('multi_paused', 'Display paused while details are open.') : (entry.streams ? text('multi_active', 'Playing') : text('multi_idle', 'No active sessions'));
        const updated = text('multi_updated', 'Updated ' + entry.lastTime, {time:entry.lastTime});
        status.textContent = [state, updated].filter(Boolean).join(' · ');
        updateSummary();
    }
    function fail(entry, error) {
        entry.attempted = true; entry.success = false; entry.streams = 0; entry.users = 0;
        entry.section.classList.remove('is-stale');
        entry.section.classList.add('is-offline');
        const status = entry.section.querySelector('[data-source-status]');
        if (error?.status === 401 || error?.status === 403) {
            const grid = entry.section.querySelector('[data-source-streams]');
            const hadFocus = document.activeElement && grid.contains(document.activeElement);
            grid.replaceChildren();
            if (hadFocus) entry.section.querySelector('h2')?.focus();
            status.textContent = text('session_expired', 'Session expired');
        } else {
            status.textContent = entry.lastSuccessAt === null
                ? text('multi_offline', 'Unavailable')
                : text('multi_offline_last', 'Unavailable · Last observed ' + entry.lastTime, {time:entry.lastTime});
        }
        updateSummary();
    }
    function expire() {
        let changed = false;
        for (const entry of entries) {
            if (entry.success && entry.lastSuccessAt !== null && Date.now() - entry.lastSuccessAt >= 15000) {
                entry.success = false;
                entry.section.classList.add('is-stale');
                entry.section.querySelector('[data-source-status]').textContent = text('multi_stale', 'Last observed ' + entry.lastTime, {time:entry.lastTime});
                changed = true;
            }
        }
        if (changed) updateSummary();
    }
    function enqueue(entry) {
        if (suspended || authExpired || document.hidden || entry.pending) return;
        entry.pending = true; queue.push(entry); drain();
    }
    function drain() {
        while (!suspended && !authExpired && !document.hidden && running < limit && queue.length) {
            const entry = queue.shift(); running++;
            const epoch = generation;
            const controller = new AbortController(); entry.controller = controller;
            const timeout = window.setTimeout(() => controller.abort(), 8000);
            const headers = {Accept:'application/json'};
            if (document.documentElement?.lang) headers['X-Jellydash-Locale'] = document.documentElement.lang;
            fetch('/api/now-playing.php?server=' + encodeURIComponent(entry.id), {headers, cache:'no-store', signal:controller.signal})
                .then(response => { if (!response.ok) { const error = new Error('Request failed'); error.status = response.status; throw error; } return response.json(); })
                .then(payload => { if (epoch === generation) render(entry, payload); })
                .catch(error => {
                    if (epoch !== generation) return;
                    if (error.status === 401 || error.status === 403) {
                        authExpired = true; generation++;
                        queue.splice(0).forEach(waiting => { waiting.pending = false; });
                        entries.forEach(source => { source.controller?.abort(); fail(source, error); });
                    } else {
                        fail(entry, error);
                    }
                })
                .finally(() => {
                    window.clearTimeout(timeout); entry.controller = null; entry.pending = false; running--;
                    if (!suspended && !authExpired && !document.hidden) {
                        if (epoch === generation) entry.timer = window.setTimeout(() => enqueue(entry), 5000);
                        else enqueue(entry);
                    }
                    drain();
                });
        }
    }
    function pause() {
        suspended = true; generation++;
        queue.splice(0).forEach(entry => { entry.pending = false; });
        entries.forEach(entry => { if (entry.timer !== null) window.clearTimeout(entry.timer); entry.controller?.abort(); });
    }
    function resume() {
        if (document.hidden || authExpired) return;
        suspended = false;
        expire();
        entries.forEach(entry => enqueue(entry));
    }
    document.addEventListener('visibilitychange', () => document.hidden ? pause() : resume());
    window.addEventListener('pagehide', pause);
    window.addEventListener('pageshow', resume);
    window.setInterval?.(expire, 1000);
    resume();
})();
