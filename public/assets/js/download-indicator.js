'use strict';

(() => {
    const indicator = document.querySelector('[data-download-indicator]');
    if (!indicator) return;

    const state = { timer: null, controller: null, failures: 0, sequence: 0, stopped: false, authExpired: false, resumePending: false, lastData: null, lastSuccessAt: null };
    const isFiniteNumber = (value) => typeof value === 'number' && Number.isFinite(value);
    const monitoringEnabled = (data) => data?.monitoring_enabled === undefined
        ? data?.workers_enabled !== false : data.monitoring_enabled === true;

    const i18n = window.JellydashI18n;
    const t = (key, fallback, params = {}) => i18n?.t('playback.' + key, params) ?? fallback;

    function speedReading(value) {
        if (!isFiniteNumber(value) || value < 0) return null;
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        let amount = value;
        let unit = 0;
        while (amount >= 1024 && unit < units.length - 1) {
            amount /= 1024;
            unit += 1;
        }
        const digits = unit === 0 ? 0 : amount >= 100 ? 0 : amount >= 10 ? 1 : 2;
        return { amount: i18n?.number(amount, digits) ?? amount.toFixed(digits), unit: units[unit] + '/s' };
    }

    function formatSpeed(value) {
        const reading = speedReading(value);
        return reading ? reading.amount + ' ' + reading.unit : '';
    }

    function describe(data, connections, includeSpeed = true) {
        if (!monitoringEnabled(data) || connections.every(item => item.enabled === false || item.status === 'disabled')) {
            return { summary: t('downloads_monitoring_off', 'Download monitoring off'), detail: t('downloads_monitoring_off_short', 'Monitoring off') };
        }
        const active = Number.isInteger(data.active_count) && data.active_count > 0 ? data.active_count : 0;
        const offlineCount = connections.filter(item => item.status === 'offline').length;
        const available = connections.some(item => ['connected', 'stale', 'waiting'].includes(item.status));
        if (!available && offlineCount) {
            return { summary: t('downloads_unavailable', 'Downloads unavailable'), detail: t('downloads_clients_unavailable', 'Clients unavailable') };
        }
        const offline = t('downloads_offline_count', offlineCount + ' offline', { count: offlineCount });
        const withOffline = summary => offlineCount
            ? t('downloads_with_offline', summary + ' · ' + offline, { summary, offline })
            : summary;
        if (active > 0 || connections.some(item => item.status === 'connected') && isFiniteNumber(data.speed) && data.speed > 0) {
            const detail = active > 0
                ? t('downloads_active_count', active + ' downloading', { count: active })
                : t('downloads_checking', 'Checking activity');
            let summary = active > 0 ? detail : t('downloading', 'Downloading') + ' · ' + detail;
            const speed = includeSpeed ? formatSpeed(data.speed) : '';
            if (speed) {
                summary = t('downloads_with_speed', summary + ' · ' + speed, { summary, speed });
            }
            return { summary: withOffline(summary), detail: withOffline(detail) };
        }
        if (connections.every(item => item.status === 'waiting')) {
            return { summary: t('downloads_waiting', 'Downloads waiting for first sync'), detail: t('downloads_first_update', 'Waiting for first update') };
        }
        if (connections.every(item => item.status === 'stale')) {
            return { summary: t('downloads_delayed', 'Downloads update delayed'), detail: t('downloads_updates_delayed', 'Updates delayed') };
        }
        if (!isFiniteNumber(data.speed) || data.speed < 0) {
            return { summary: t('downloads_activity_unavailable', 'Download activity unavailable'), detail: t('downloads_activity_unavailable_short', 'Activity unavailable') };
        }
        return {
            summary: offlineCount ? t('downloads_idle_offline', 'Downloads idle · ' + offline, { offline }) : t('downloads_idle', 'Downloads idle'),
            detail: withOffline(t('downloads_none_active', 'No active downloads')),
        };
    }

    function summaryText(data, connections, includeSpeed = true) {
        return describe(data, connections, includeSpeed).summary;
    }

    function element(tag, className, text) {
        const node = document.createElement(tag);
        node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function icon(path, className) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', className);
        const shape = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        shape.setAttribute('d', path);
        svg.append(shape);
        return svg;
    }

    function renderWidget(detail, speed, active, attention, accessibleText) {
        const fragment = document.createDocumentFragment();
        const mark = element('span', 'download-indicator-icon');
        mark.append(icon('M12 3v11m-4-4 4 4 4-4M5 15v5h14v-5', ''));
        const copy = element('span', 'download-indicator-copy');
        copy.append(element('span', 'download-indicator-title', i18n?.t('navigation.downloads') ?? 'Downloads'),
            element('span', 'download-indicator-detail', detail));
        fragment.append(mark, copy);
        if (active && isFiniteNumber(speed) && speed >= 0) {
            const { amount, unit } = speedReading(speed);
            const reading = element('span', 'download-indicator-speed');
            reading.append(element('strong', '', amount), element('small', '', unit));
            fragment.append(reading);
        }
        fragment.append(icon('m9 5 7 7-7 7', 'download-indicator-arrow'));
        indicator.replaceChildren(fragment);
        indicator.setAttribute('data-active', String(active));
        indicator.setAttribute('data-attention', String(attention));
        indicator.hidden = false;
        indicator.setAttribute('aria-label', t('downloads_open', accessibleText + '. Open Downloads.', { summary: accessibleText }));
        indicator.setAttribute('title', accessibleText);
    }

    function render(data) {
        const connections = Array.isArray(data?.connections) ? data.connections : [];
        if (data?.configured !== true || connections.length === 0) {
            indicator.hidden = true;
            indicator.replaceChildren();
            return false;
        }
        const enabled = connections.filter((item) => item.enabled !== false && item.status !== 'disabled');
        const { summary, detail } = describe(data, enabled);
        const active = monitoringEnabled(data) && enabled.some((item) => item.status === 'connected')
            && ((Number.isInteger(data.active_count) && data.active_count > 0) || (isFiniteNumber(data.speed) && data.speed > 0));
        const attention = monitoringEnabled(data) && enabled.some((item) => ['offline', 'stale'].includes(item.status));
        renderWidget(detail, data.speed, active, attention, summary);
        return active;
    }

    function unavailableText(lastSuccessAt, now = Math.floor(Date.now() / 1000)) {
        if (!Number.isInteger(lastSuccessAt)) return t('downloads_unavailable', 'Downloads unavailable');
        const seconds = Math.max(0, now - lastSuccessAt);
        const age = seconds < 60 ? t('last_response_seconds', seconds + 's', { count: seconds })
            : (seconds < 3600 ? t('last_response_minutes', Math.floor(seconds / 60) + 'm', { count: Math.floor(seconds / 60) })
                : t('last_response_hours', Math.floor(seconds / 3600) + 'h', { count: Math.floor(seconds / 3600) }));
        return t('downloads_last_response', 'Downloads unavailable · last response ' + age + ' ago', { age });
    }

    function renderUnavailable() {
        renderWidget(t('downloads_status_unavailable', 'Status unavailable'), null, false, true, unavailableText(state.lastSuccessAt));
    }

    function schedule(delay) {
        if (state.authExpired || state.stopped || document.hidden) return;
        window.clearTimeout(state.timer);
        state.timer = window.setTimeout(refresh, delay);
    }

    async function refresh() {
        if (state.authExpired || state.stopped || document.hidden || state.controller) return;
        state.resumePending = false;
        const sequence = ++state.sequence;
        const controller = new AbortController();
        state.controller = controller;
        let timedOut = false;
        const timeout = window.setTimeout(() => { timedOut = true; controller.abort(); }, 8000);
        try {
            const response = await fetch('/api/downloads/overview.php?summary=1', {
                cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
            });
            if (!response.ok) {
                const error = new Error(`HTTP ${response.status}`);
                error.status = response.status;
                throw error;
            }
            const data = await response.json();
            if (sequence !== state.sequence) return;
            state.failures = 0;
            state.lastData = data;
            state.lastSuccessAt = Math.floor(Date.now() / 1000);
            const isActive = render(data);
            schedule(isActive ? 5000 : 15000);
        } catch (error) {
            if (sequence !== state.sequence || (error?.name === 'AbortError' && !timedOut)) return;
            if (error.status === 401 || error.status === 403) {
                state.authExpired = true;
                window.clearTimeout(state.timer);
                state.timer = null;
                renderWidget(t('downloads_session_expired_short', 'Session expired'), null, false, true,
                    t('downloads_session_expired', 'Downloads session expired. Sign in again.'));
                return;
            }
            state.failures += 1;
            renderUnavailable();
            schedule(Math.min(60000, 5000 * (2 ** Math.min(state.failures, 4))));
        } finally {
            window.clearTimeout(timeout);
            if (state.controller === controller) state.controller = null;
            if (state.resumePending) { state.resumePending = false; refresh(); }
        }
    }

    function stop() {
        window.clearTimeout(state.timer);
        state.timer = null;
        ++state.sequence;
        if (state.controller) state.controller.abort();
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stop();
        else { state.resumePending = true; refresh(); }
    });
    window.addEventListener('pagehide', () => { state.stopped = true; stop(); });
    window.addEventListener('pageshow', () => { state.stopped = false; state.resumePending = true; refresh(); });
    refresh();

    const hooks = window.JellydashDownloadIndicatorTestHooks = window.JellydashDownloadIndicatorTestHooks || {};
    hooks.formatSpeed = formatSpeed;
    hooks.summaryText = summaryText;
    hooks.unavailableText = unavailableText;
    hooks.render = render;
    hooks.renderUnavailable = renderUnavailable;
    hooks.refresh = refresh;
})();
