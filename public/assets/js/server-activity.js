(function () {
    'use strict';
    const root = document.querySelector('[data-server-activity-root]');
    if (!root) return;
    const i18n = window.JellydashI18n;
    const t = (key, fallback, params) => i18n?.tOr?.('server_activity.' + key, fallback, params) ?? fallback;
    const locale = document.documentElement?.lang;
    const headers = { Accept: 'application/json' };
    if (locale) headers['X-Jellydash-Locale'] = locale;
    const find = (name) => document.querySelector(`[data-activity-${name}]`);
    const form = find('filters');
    const refresh = find('refresh');
    const typeControl = find('type');
    const queryKeys = ['range', 'type', 'severity', 'actor', 'start', 'end', 'anchor', 'page'];
    let query = new URLSearchParams();
    let page = 1;
    let pages = 1;
    let timezone = 'UTC';
    const offsets = new Map();
    let currentOffset = 0;
    const unsupportedZones = new Set();
    let overviewController;
    let eventController;
    let eventRequest = 0;
    let overviewRequest = 0;
    let stopped = false;
    let lastOverview = 0;
    let lastEvents = 0;
    let checkedAt = 0;
    let overviewReady = false;
    let activityReady = false;

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = String(text);
        return node;
    }

    function message(name, text) {
        const node = find(name);
        node.textContent = text || '';
        node.hidden = !text;
    }

    function empty(target, title, detail) {
        const note = element('p', 'activity-empty');
        if (title) note.append(element('strong', '', title));
        if (detail) note.append(document.createTextNode(detail));
        target.replaceChildren(note);
    }

    function formattedDate(timestamp, options, formatLocale = i18n?.formatTag || locale || undefined) {
        if (!unsupportedZones.has(timezone)) {
            try {
                return new Intl.DateTimeFormat(formatLocale, { ...options, timeZone: timezone }).format(new Date(timestamp * 1000));
            } catch (error) {
                if (error.name !== 'RangeError') throw error;
                unsupportedZones.add(timezone);
            }
        }
        const offset = offsets.get(timestamp) ?? currentOffset;
        const formatter = new Intl.DateTimeFormat(formatLocale, { ...options, timeZone: 'UTC' });
        return formatter.formatToParts(new Date((timestamp + offset) * 1000))
            .map(part => part.type === 'timeZoneName' ? timezone : part.value).join('');
    }

    function applyTimezone(payload) {
        const zone = payload.timezone || payload.data?.timezone;
        if (zone && zone !== timezone) {
            offsets.clear();
            timezone = zone;
        }
        if (Number.isFinite(payload.timezone_offset)) currentOffset = payload.timezone_offset;
        for (const [timestamp, offset] of Object.entries(payload.timezone_offsets || {})) {
            if (Number.isFinite(offset)) offsets.set(Number(timestamp), offset);
        }
        // Keep only a few pages of date facts when the screen polls for a long time.
        while (offsets.size > 200) offsets.delete(offsets.keys().next().value);
    }

    function sectionMessage(section) {
        const warning = section.state !== 'ready' ? section.message : '';
        if (!section.stale || !section.data) return warning;
        const updated = section.updated_at;
        const knownTime = Number.isFinite(updated) && updated > 0 && Number.isFinite(new Date(updated * 1000).getTime());
        const time = knownTime ? formattedDate(updated, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '';
        const age = knownTime
            ? t('last_update', `Last successful update: ${time} (${timezone}).`, { time, zone: timezone })
            : t('last_update_unknown', 'Last successful update time is unavailable.');
        return [warning, age].filter(Boolean).join(' ');
    }

    function refreshLabel() {
        if (stopped || !checkedAt) return;
        const time = formattedDate(checkedAt, { hour: '2-digit', minute: '2-digit' });
        find('updated').textContent = overviewReady && activityReady
            ? t('checked', `Checked ${time}`, { time })
            : t('refresh_attempted', `Refresh attempted ${time}`, { time });
    }

    function localDay(timestamp) {
        return formattedDate(timestamp, { year: 'numeric', month: '2-digit', day: '2-digit' }, 'en-CA');
    }

    const eventTypes = new Map([
        ['SessionStarted', 'session_started'],
        ['SessionEnded', 'session_ended'],
        ['VideoPlaybackStarted', 'video_started'],
        ['VideoPlaybackStopped', 'video_stopped'],
        ['AudioPlaybackStarted', 'audio_started'],
        ['AudioPlaybackStopped', 'audio_stopped'],
        ['TaskCompleted', 'task_completed'],
        ['PluginUpdated', 'plugin_updated'],
    ]);

    function readableType(value) {
        if (!value) return t('other_event', 'Other event');
        const fallback = String(value).replace(/([a-z])([A-Z])/g, '$1 $2').replace(/[_:.-]+/g, ' ');
        const key = eventTypes.get(value);
        return key ? t(key, fallback) : fallback;
    }
    function duration(seconds) {
        if (!Number.isFinite(seconds)) return '';
        if (seconds < 60) return t('duration_s', `${seconds}s`, { seconds });
        const minutes = Math.floor(seconds / 60) % 60;
        const hours = Math.floor(seconds / 3600);
        return hours > 0 ? t('duration_hm', `${hours}h ${minutes}m`, { hours, minutes })
            : t('duration_ms', `${minutes}m ${seconds % 60}s`, { minutes, seconds: seconds % 60 });
    }

    function stateLabel(value) { return t('state_' + String(value).toLowerCase(), String(value)); }

    function status(node, text, state) { node.className = `activity-state is-${state}`; node.textContent = text; }

    function stopForAccess(code) {
        stopped = true;
        overviewController?.abort();
        eventController?.abort();
        for (const name of ['server', 'running', 'events']) find(name).setAttribute('aria-busy', 'false');
        find('updated').textContent = code === 401 ? t('sign_in_required', 'Sign in required') : t('access_denied', 'Access denied');
        find('server-name').textContent = t('title', 'Server Activity');
        find('server-meta').textContent = '';
        find('open-jellyfin').hidden = true;
        status(find('server-state'), code === 401 ? t('sign_in_required', 'Sign in required') : t('access_denied', 'Access denied'), 'warning');
        empty(find('running'), '', t('permission_required', 'Server Activity is available to owners and admins.'));
        find('recent-tasks').hidden = true;
        empty(find('events'), '', code === 401 ? t('sign_in_help', 'Sign in to view Server Activity.') : t('no_permission', 'Your account cannot view Server Activity.'));
        if (code === 401) {
            const link = element('a', 'activity-button', t('sign_in', 'Sign in'));
            link.href = '/login';
            find('events').append(link);
        }
        find('pagination').hidden = true;
        message('coverage', '');
        message('tasks-message', '');
        message('events-message', '');
        find('task-count').textContent = '';
        find('event-count').textContent = '';
        find('event-summary').textContent = '';
        refresh.disabled = true;
        for (const control of form.elements) control.disabled = true;
    }

    async function request(params, controller) {
        if (root.dataset?.serverId) params.set('server', root.dataset.serverId);
        const timer = window.setTimeout(() => controller.abort(), 13000);
        try {
            const response = await fetch(`/api/server-activity.php?${params}`, { headers, cache: 'no-store', signal: controller.signal });
            if (response.status === 401 || response.status === 403) { stopForAccess(response.status); return null; }
            const payload = await response.json();
            if (!response.ok && response.status !== 409) {
                const error = new Error('Server Activity request failed');
                if (typeof payload?.error === 'string') error.userMessage = payload.error;
                throw error;
            }
            return payload;
        } finally { window.clearTimeout(timer); }
    }

    function renderServer(section) {
        const target = find('server');
        target.setAttribute('aria-busy', 'false');
        const data = section.data;
        message('server-message', sectionMessage(section));
        if (!data) {
            find('server-name').textContent = section.state === 'unconfigured' ? t('not_configured', 'Jellyfin is not configured') : t('server_unavailable', 'Server details unavailable');
            find('server-meta').textContent = t('other_sections', 'Other sections can still load when available.');
            find('open-jellyfin').hidden = true;
            status(find('server-state'), section.state === 'forbidden' ? t('limited_access', 'Limited access') : t('unavailable', 'Unavailable'), 'warning');
            return;
        }
        find('server-name').textContent = data.name;
        find('server-meta').textContent = [`Jellyfin ${data.version}`, data.package].filter(Boolean).join(' · ');
        status(find('server-state'), section.stale ? t('last_details', 'Last known details') : data.pending_restart ? t('restart_pending', 'Restart pending') : t('connected', 'Connected'), section.stale || data.pending_restart ? 'warning' : 'ready');
        const link = find('open-jellyfin');
        try {
            const url = new URL(data.url);
            if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error();
            link.href = url.href;
            link.hidden = false;
        } catch { link.hidden = true; }
    }

    function renderTasks(section, canRunTasks = false) {
        const target = find('running');
        target.setAttribute('aria-busy', 'false');
        message('tasks-message', sectionMessage(section));
        const data = section.data;
        if (!data) {
            empty(target, t('tasks_unavailable', 'Tasks unavailable'), section.state === 'forbidden' ? t('tasks_permission', 'Check that your Jellyfin credential can read scheduled tasks.') : t('refresh_help', 'Try refreshing shortly.'));
            find('recent-tasks').hidden = true;
            find('task-count').textContent = section.state === 'checking' ? t('refreshing', 'Refreshing') : t('unavailable', 'Unavailable');
            return;
        }
        find('task-count').textContent = section.stale ? t('last_known', 'Last known') : data.running.length ? t('running_count', `${data.running.length} running`, { count: data.running.length }) : t('idle', 'Idle');
        target.replaceChildren();
        if (!data.running.length) {
            empty(target, section.stale ? t('no_tasks_previous', 'No tasks were running') : t('no_tasks_current', 'No tasks are running'),
                section.stale ? t('last_update_help', 'At the last successful update. Current task activity is unavailable.') : t('no_tasks_help', 'Jellyfin has no maintenance work in progress.'));
        }
        for (const task of data.running) {
            const row = element('div', 'activity-task');
            const head = element('div', 'activity-task-head');
            head.append(element('span', 'activity-task-name', task.name));
            head.append(element('span', 'activity-result-status', section.stale ? t('last_seen_running', 'Last seen running') : task.progress === null ? stateLabel(task.state) : t('percent', `${task.progress}%`, { percent: task.progress })));
            row.append(head);
            if (!section.stale) {
                const progress = element('div', `activity-progress${task.progress === null ? ' is-unknown' : ''}`);
                progress.setAttribute('role', 'progressbar');
                progress.setAttribute('aria-label', t('task_progress', `${task.name} progress`, { name: task.name }));
                progress.setAttribute('aria-valuemin', '0');
                progress.setAttribute('aria-valuemax', '100');
                if (task.progress !== null) { progress.setAttribute('aria-valuenow', String(task.progress)); const bar = element('span'); bar.style.width = `${task.progress}%`; progress.append(bar); }
                else progress.setAttribute('aria-valuetext', t('progress_unknown', 'Progress is not reported'));
                row.append(progress);
            }
            target.append(row);
        }
        const results = find('task-results');
        results.replaceChildren();
        find('recent-tasks').hidden = !data.recent.length;
        for (const task of data.recent) {
            const row = element('div', 'activity-task-result');
            const copy = element('div');
            copy.append(element('div', 'activity-task-name', task.name));
            copy.append(element('p', 'activity-task-caption', [formattedDate(task.ended_at, { hour: '2-digit', minute: '2-digit', month: 'short', day: 'numeric' }), duration(task.duration)].filter(Boolean).join(' · ')));
            const statusNode = element('span', `activity-result-status is-${task.status.toLowerCase()}`, stateLabel(task.status));
            if (canRunTasks && !section.stale && task.id) {
                const actions = element('div', 'activity-task-actions');
                const runBtn = element('button', 'activity-task-run', t('run_task', 'Run'));
                runBtn.type = 'button';
                runBtn.setAttribute('aria-label', t('run_task_for', `Run ${task.name}`, { name: task.name }));
                runBtn.addEventListener('click', async () => {
                    if (typeof window.confirm === 'function' && !window.confirm(t('run_task_confirm', `Run "${task.name}" on Jellyfin now?`, { name: task.name }))) return;
                    runBtn.disabled = true;
                    try {
                        const url = root.dataset.serverId
                            ? `/api/server-task-run.php?server=${encodeURIComponent(root.dataset.serverId)}`
                            : '/api/server-task-run.php';
                        const res = await fetch(url, {
                            method: 'POST',
                            headers: { ...headers, 'Content-Type': 'application/json' },
                            body: JSON.stringify({ task_id: task.id, csrf_token: root.dataset.csrfToken || '' }),
                        });
                        if (!res.ok) {
                            message('tasks-message', t('run_task_failed', 'Could not start this scheduled task.'));
                            return;
                        }
                        message('tasks-message', '');
                        loadOverview();
                    } catch (_) {
                        message('tasks-message', t('run_task_failed', 'Could not start this scheduled task.'));
                    } finally {
                        runBtn.disabled = false;
                    }
                });
                actions.append(statusNode, runBtn);
                row.append(copy, actions);
            } else {
                row.append(copy, statusNode);
            }
            results.append(row);
        }
    }

    function renderEvents(section) {
        const target = find('events');
        target.setAttribute('aria-busy', 'false');
        const data = section.data;
        message('events-message', sectionMessage(section));
        if (!data) {
            empty(target, section.state === 'expired' ? t('refresh_view', 'Refresh this activity view') : t('activity_unavailable', 'Activity unavailable'), section.state === 'forbidden' ? t('log_permission', 'Check that your Jellyfin credential can read the activity log.') : t('use_refresh', 'Use Refresh to try again.'));
            find('pagination').hidden = true;
            find('event-count').textContent = t('unavailable', 'Unavailable');
            find('event-summary').textContent = t('events_unreadable', 'Events could not be read.');
            message('coverage', '');
            return;
        }
        page = data.page;
        pages = data.pages;
        query.set('anchor', String(data.anchor));
        query.set('page', String(page));
        const currentType = typeControl.value;
        const appliedType = query.get('type') || '';
        const types = [...new Set([...(data.types || []), ...[currentType, appliedType].filter(Boolean)])].sort();
        if (Array.from(typeControl.options).slice(1).map((option) => option.value).join('|') !== types.join('|')) {
            typeControl.replaceChildren(new Option(t('all_types', 'All types'), ''));
            for (const type of types) typeControl.append(new Option(readableType(type), type));
            typeControl.value = currentType;
        }
        find('event-count').textContent = t('count_events', `${data.total} ${data.total === 1 ? 'event' : 'events'}`, { count: data.total });
        const time = formattedDate(data.anchor, { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        const snapshot = `Snapshot at ${time} · ${timezone}`;
        find('event-summary').textContent = section.stale
            ? t('stale_snapshot', snapshot + ' · Last known activity', { time, zone: timezone })
            : t('snapshot', snapshot, { time, zone: timezone });
        message('coverage', data.limited ? t('coverage', `Filters apply to ${data.read_count.toLocaleString()} read events out of ${data.source_total.toLocaleString()} returned by Jellyfin for this snapshot. Older events may be missing; narrow the dates or check Jellyfin for the full log.`, { read: data.read_count, total: data.source_total }) : '');
        target.replaceChildren();
        if (!data.items.length) empty(target, data.limited ? t('no_read_matches', 'No matches in the events read') : t('no_matches', 'No events match these filters'), t('clear_filter_help', 'Choose another period or clear a filter.'));
        let day = '';
        for (const event of data.items) {
            const nextDay = localDay(event.timestamp);
            if (nextDay !== day) { day = nextDay; target.append(element('h3', 'activity-date-heading', formattedDate(event.timestamp, { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' }))); }
            const row = element('article', 'activity-event');
            const time = element('time', '', formattedDate(event.timestamp, { hour: '2-digit', minute: '2-digit', hour12: false }));
            time.dateTime = new Date(event.timestamp * 1000).toISOString();
            time.title = formattedDate(event.timestamp, { dateStyle: 'full', timeStyle: 'long' });
            const marker = element('span', `activity-event-marker is-${event.severity.toLowerCase()}`);
            marker.setAttribute('aria-hidden', 'true');
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', ['Warning', 'Error', 'Critical'].includes(event.severity) ? 'M12 5v9m0 4h.01' : 'M5 12l4 4l10 -10');
            svg.append(path); marker.append(svg);
            const copy = element('div');
            copy.append(element('div', 'activity-event-name', event.name));
            const meta = element('div', 'activity-event-meta');
            meta.append(element('span', '', readableType(event.type)), element('span', `activity-event-level is-${event.severity.toLowerCase()}`, stateLabel(event.severity)), element('span', '', event.has_user ? t('user_event', 'User event') : t('system_event', 'System event')));
            copy.append(meta); row.append(time, marker, copy); target.append(row);
        }
        find('pagination').hidden = pages <= 1;
        find('page-label').textContent = t('page', `Page ${page} of ${pages}`, { page, pages });
        find('prev').disabled = page <= 1;
        find('next').disabled = page >= pages;
    }

    async function loadOverview() {
        if (stopped || document.hidden) return;
        overviewController?.abort();
        lastOverview = Date.now();
        const id = ++overviewRequest;
        overviewController = new AbortController();
        try {
            const payload = await request(new URLSearchParams({ section: 'overview' }), overviewController);
            if (!payload || id !== overviewRequest || stopped) return;
            applyTimezone(payload);
            renderServer(payload.server); renderTasks(payload.tasks, payload.can_run_tasks === true);
            overviewReady = [payload.server, payload.tasks].every((section) => section.state === 'ready' && !section.stale);
            checkedAt = Math.floor(Date.now() / 1000);
            refreshLabel();
        } catch (error) {
            if (error.name === 'AbortError' && id !== overviewRequest) return;
            if (stopped) return;
            const section = { state: 'unavailable', message: t('server_load_error', 'Server details could not be loaded. Try refreshing shortly.'), data: null };
            renderServer(section); renderTasks(section);
            checkedAt = 0;
            overviewReady = false;
            find('updated').textContent = t('refresh_failed', 'Could not refresh');
        }
        lastOverview = Date.now();
    }

    async function loadEvents(advance = false) {
        if (stopped || document.hidden) return;
        if (advance) { query.delete('anchor'); query.set('page', '1'); page = 1; }
        eventController?.abort();
        lastEvents = Date.now();
        const id = ++eventRequest;
        eventController = new AbortController();
        const params = new URLSearchParams(query); params.set('section', 'activity');
        find('events').setAttribute('aria-busy', 'true');
        try {
            const payload = await request(params, eventController);
            if (!payload || id !== eventRequest || stopped) return;
            applyTimezone(payload);
            renderEvents(payload);
            activityReady = payload.state === 'ready' && !payload.stale;
            refreshLabel();
            updateUrl(false);
        } catch (error) {
            if (error.name === 'AbortError' && id !== eventRequest) return;
            if (stopped) return;
            const message = error.name === 'AbortError'
                ? t('activity_timeout', 'Activity took too long to load. Try refreshing shortly.')
                : error.userMessage || t('load_error', 'Server Activity could not be loaded. Try refreshing shortly.');
            renderEvents({ state: 'unavailable', message, data: null });
            activityReady = false;
            refreshLabel();
        }
        lastEvents = Date.now();
    }

    function customDates() {
        const custom = find('range').value === 'custom';
        find('custom-dates').hidden = !custom;
        for (const name of ['start', 'end']) { form.elements[name].disabled = !custom; form.elements[name].required = custom; }
    }

    function restoreQuery() {
        query = new URLSearchParams();
        const values = new URLSearchParams(window.location.search);
        for (const key of queryKeys) { if (values.has(key)) query.set(key, values.get(key)); }
        page = Number(query.get('page') || 1);
        for (const key of ['range', 'severity', 'actor', 'start', 'end']) form.elements[key].value = query.get(key) || (key === 'range' ? 'day' : '');
        const type = query.get('type');
        if (type && !Array.from(typeControl.options).some((option) => option.value === type)) typeControl.append(new Option(readableType(type), type));
        typeControl.value = type || '';
        customDates();
    }

    function updateUrl(push) {
        const url = new URL(window.location.href);
        for (const key of queryKeys) url.searchParams.delete(key);
        for (const [key, value] of query) if (value) url.searchParams.set(key, value);
        window.history[push ? 'pushState' : 'replaceState']({}, '', url);
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        query = new URLSearchParams(new FormData(form));
        page = 1;
        updateUrl(true);
        loadEvents(true);
    });
    form.addEventListener('reset', () => { window.setTimeout(() => { query = new URLSearchParams(); page = 1; customDates(); updateUrl(true); loadEvents(true); }, 0); });
    find('range').addEventListener('change', customDates);
    for (const [name, delta] of [['prev', -1], ['next', 1]]) find(name).addEventListener('click', () => { page = Math.max(1, Math.min(pages, page + delta)); query.set('page', String(page)); updateUrl(true); loadEvents(); });
    refresh.addEventListener('click', () => { loadOverview(); loadEvents(true); });
    window.addEventListener('popstate', () => { restoreQuery(); loadEvents(); });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            ++overviewRequest; ++eventRequest;
            overviewController?.abort(); eventController?.abort();
        } else {
            loadOverview(); loadEvents(page === 1);
        }
    });
    window.setInterval(() => {
        if (document.hidden || stopped) return;
        if (Date.now() - lastOverview >= 15000) loadOverview();
        if (page === 1 && Date.now() - lastEvents >= 30000) loadEvents(true);
    }, 5000);
    restoreQuery();
    loadOverview();
    loadEvents();
})();
