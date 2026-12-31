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
    const entries = sources.map(source => ({
        ...source,
        section: sections.get(source.id),
        pending: false,
        timer: null,
        success: false,
        streams: 0,
        users: 0,
        transcodes: 0,
        bandwidthMbps: 0,
        watchTodaySeconds: null,
        watchTodayEstimated: false,
        streamKeys: new Set(),
        controller: null,
        attempted: false,
        lastSuccessAt: null,
        lastTime: '',
    })).filter(entry => entry.section);
    const queue = [];
    const limit = 4;
    let running = 0;
    let suspended = false;
    let authExpired = false;
    let generation = 0;
    const formatNumber = (value, decimals = 0) => i18n?.number(value, decimals)
        ?? (decimals > 0 ? Number(value).toFixed(decimals) : String(value));
    function formatWatchToday(reported) {
        const available = reported.filter(entry => typeof entry.watchTodaySeconds === 'number');
        if (!available.length) {
            return text('unavailable', 'Unavailable');
        }
        const totalSeconds = available.reduce((total, entry) => total + entry.watchTodaySeconds, 0);
        const estimated = available.some(entry => entry.watchTodayEstimated);
        let duration;
        if (totalSeconds > 0 && totalSeconds < 60) {
            duration = text('duration_under_minute', '<1m');
        } else {
            const minutes = Math.round(totalSeconds / 60);
            const hours = Math.floor(minutes / 60);
            const remainingMinutes = minutes % 60;
            duration = hours > 0
                ? text('duration_hours_minutes', `${hours}h ${remainingMinutes}m`, { hours, minutes: remainingMinutes })
                : text('duration_minutes', `${minutes}m`, { minutes });
        }
        return estimated ? text('duration_estimate', `about ${duration}`, { duration }) : duration;
    }
    function setStatBlock(selector, valueText, suffixText, placeholderText) {
        const block = document.querySelector(selector);
        if (!block) return;
        const nodes = [];
        if (placeholderText !== null) {
            const span = document.createElement('span');
            span.className = 'stat-placeholder';
            span.textContent = placeholderText;
            nodes.push(span);
        } else {
            const span = document.createElement('span');
            span.textContent = valueText;
            const small = document.createElement('small');
            small.textContent = suffixText;
            nodes.push(span, small);
        }
        if (typeof block.replaceChildren === 'function') {
            block.replaceChildren(...nodes);
        } else {
            block.textContent = placeholderText !== null ? placeholderText : `${valueText} ${suffixText}`;
        }
    }
    function updateSummary() {
        const reported = entries.filter(entry => entry.success);
        const streams = reported.reduce((total, entry) => total + entry.streams, 0);
        const users = reported.reduce((total, entry) => total + entry.users, 0);
        const transcodes = reported.reduce((total, entry) => total + entry.transcodes, 0);
        const bandwidth = reported.reduce((total, entry) => total + entry.bandwidthMbps, 0);
        label.textContent = reported.length ? text('multi_summary', `${streams} streams · ${reported.length} of ${entries.length} servers reporting`, {streams, users, reported:reported.length, total:entries.length}) : (entries.some(entry => !entry.attempted) ? text('multi_checking', 'Checking servers…') : text('multi_no_reports', 'No servers are reporting.'));
        dot.classList.toggle('is-live', streams > 0);
        dot.classList.toggle('is-idle', streams === 0);
        const badge = document.querySelector('[data-nav-count]');
        if (badge) {
            badge.textContent = reported.length ? (i18n?.number(streams) ?? String(streams)) : '';
            badge.classList.remove('is-loading');
            badge.classList.toggle('is-stale', reported.length !== entries.length);
        }
        const watchTodayEl = document.querySelector('[data-stat="watch_today"]');
        if (watchTodayEl) {
            watchTodayEl.textContent = formatWatchToday(reported);
        }
        if (reported.length === 0 && !entries.some(entry => !entry.attempted)) {
            const unavailable = text('unavailable', 'Unavailable');
            setStatBlock('[data-stat-block="bandwidth"]', '', '', unavailable);
            setStatBlock('[data-stat-block="transcoding"]', '', '', unavailable);
        } else if (streams > 0) {
            setStatBlock('[data-stat-block="bandwidth"]', formatNumber(bandwidth, 1), text('unit_mbps', 'Mbps'), null);
            setStatBlock('[data-stat-block="transcoding"]', formatNumber(transcodes, 0), `/ ${formatNumber(streams, 0)}`, null);
        } else {
            setStatBlock('[data-stat-block="bandwidth"]', '', '', text('idle', 'Idle'));
            setStatBlock('[data-stat-block="transcoding"]', '', '', text('none', 'None'));
        }
    }
    function clearTrackedStreams(entry) {
        entry.streamKeys.forEach(key => window.JellydashUntrackStream?.(key));
        entry.streamKeys.clear();
    }
    function buildScopedCard(entry, stream) {
        const rawSessionId = String(stream.rawSessionId || stream.id || '');
        const key = `${entry.id}:${String(stream.id || '')}`;
        const diagnostics = `${entry.id}-${String(stream.diagnosticsId || '')}`;
        const scoped = {...stream, id:key, rawSessionId, controlServerId:String(entry.id || ''), diagnosticsId:diagnostics, display:{...stream.display, id:key, diagnosticsId:diagnostics}};
        const template = document.createElement('template');
        template.innerHTML = window.JellydashMultiCard(scoped).trim();
        const card = template.content.firstElementChild;
        const badge = document.createElement('span'); badge.className = 'multi-source-badge'; badge.textContent = entry.name;
        const status = card.querySelector('.now-pill');
        const stack = document.createElement('div');
        stack.className = 'multi-status-stack';
        status.replaceWith(stack);
        stack.append(status, badge);
        return { key, scoped, card };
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
        entry.transcodes = Number.isFinite(Number(payload.stats.transcodes)) ? Math.max(0, Number(payload.stats.transcodes)) : 0;
        entry.bandwidthMbps = Number.isFinite(Number(payload.stats.bandwidth_mbps)) ? Math.max(0, Number(payload.stats.bandwidth_mbps)) : 0;
        entry.watchTodaySeconds = typeof payload.stats.watch_today_seconds === 'number' && Number.isFinite(payload.stats.watch_today_seconds)
            ? Math.max(0, payload.stats.watch_today_seconds)
            : null;
        entry.watchTodayEstimated = Boolean(payload.stats.watch_today_estimated);
        entry.section.classList.remove('is-offline', 'is-stale');
        const canPatchInPlace = typeof grid.querySelectorAll === 'function'
            && typeof grid.insertBefore === 'function'
            && typeof window.JellydashPatchCard === 'function';
        let busy = false;
        if (canPatchInPlace) {
            const existingCards = new Map(Array.from(grid.querySelectorAll('[data-stream-id]'))
                .map(element => [element.dataset.streamId, element]));
            const activeElement = document.activeElement;
            const nextKeys = new Set();
            payload.streams.forEach((stream, index) => {
                const { key, scoped, card } = buildScopedCard(entry, stream);
                nextKeys.add(key);
                const existing = existingCards.get(key);
                if (!existing) {
                    grid.insertBefore(card, grid.children[index] || null);
                    window.JellydashTrackStream?.(card, scoped);
                    return;
                }
                window.JellydashPatchCard(existing, card);
                window.JellydashTrackStream?.(existing, scoped);
                if (grid.children[index] !== existing) {
                    grid.insertBefore(existing, grid.children[index] || null);
                    if (activeElement && existing.contains(activeElement)) {
                        activeElement.focus();
                    }
                }
                existingCards.delete(key);
            });
            existingCards.forEach((element, key) => {
                const hadFocus = activeElement && element.contains(activeElement);
                window.JellydashUntrackStream?.(key);
                element.remove();
                if (hadFocus) entry.section.querySelector('h2')?.focus();
            });
            entry.streamKeys = nextKeys;
        } else {
            busy = Boolean(grid.querySelector('.is-diagnostics-open') || (document.activeElement && grid.contains(document.activeElement)));
            if (!busy) {
                const fragment = document.createDocumentFragment();
                const nextKeys = new Set();
                for (const stream of payload.streams) {
                    const { key, card } = buildScopedCard(entry, stream);
                    nextKeys.add(key);
                    fragment.append(card);
                }
                grid.replaceChildren(fragment);
                entry.streamKeys = nextKeys;
            }
        }
        const state = busy ? text('multi_paused', 'Display paused while details are open.') : (entry.streams ? text('multi_active', 'Playing') : text('multi_idle', 'No active sessions'));
        const updated = text('multi_updated', 'Updated ' + entry.lastTime, {time:entry.lastTime});
        status.textContent = [state, updated].filter(Boolean).join(' · ');
        updateSummary();
    }
    function fail(entry, error) {
        entry.attempted = true; entry.success = false; entry.streams = 0; entry.users = 0;
        entry.transcodes = 0; entry.bandwidthMbps = 0; entry.watchTodaySeconds = null; entry.watchTodayEstimated = false;
        clearTrackedStreams(entry);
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
                entry.streams = 0;
                entry.users = 0;
                entry.transcodes = 0;
                entry.bandwidthMbps = 0;
                entry.watchTodaySeconds = null;
                entry.watchTodayEstimated = false;
                clearTrackedStreams(entry);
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
    window.JellydashRefreshMultiSource = (serverId) => {
        const entry = entries.find(item => item.id === serverId);
        if (entry) {
            if (entry.timer !== null) {
                window.clearTimeout(entry.timer);
                entry.timer = null;
            }
            enqueue(entry);
        }
    };
    document.addEventListener('visibilitychange', () => document.hidden ? pause() : resume());
    window.addEventListener('pagehide', pause);
    window.addEventListener('pageshow', resume);
    window.setInterval?.(expire, 1000);
    resume();
})();
