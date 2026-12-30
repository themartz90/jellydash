(() => {
    const root = document.querySelector('[data-arrs-root]');
    if (!root) return;

    const csrf = root.dataset.csrf || '';
    const locale = root.dataset.locale || 'en';
    const contentEl = root.querySelector('[data-arrs-content]');
    const metricsEl = document.querySelector('[data-arrs-metrics]');
    const refreshBtn = document.querySelector('[data-arrs-refresh]');
    const instancesEl = root.querySelector('[data-arrs-instances]');
    const topbarRightEl = root.querySelector('[data-arrs-topbar-right]');
    const extLinksEl = document.querySelector('[data-arrs-ext-links]');
    const subtitleEl = document.querySelector('[data-arrs-subtitle]');
    const toastEl = root.querySelector('[data-arrs-toast]');
    const tabsNav = root.querySelector('[data-arrs-tabs]');

    const state = {
        tab: root.dataset.activeTab || 'overview',
        instance: '',
        range: 0,
        calendarFilter: 'all',
        typeFilter: 'all',
        wantedPage: 1,
        selectedDay: '',
        searchEnabled: root.dataset.searchEnabled === '1',
        lastPayload: null,
        loading: false,
    };

    const i18n = (key, fallback, params = {}) => {
        if (window.jellydashI18n && typeof window.jellydashI18n.t === 'function') {
            const value = window.jellydashI18n.t(key, params);
            if (value && value !== key) return value;
        }
        let out = fallback;
        for (const [k, v] of Object.entries(params)) {
            out = out.replaceAll(`{${k}}`, String(v));
        }
        return out;
    };

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    const safeUrl = (url) => {
        if (typeof url !== 'string' || url === '') return '';
        if (url.startsWith('/')) return url;
        try {
            const parsed = new URL(url, window.location.origin);
            return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : '';
        } catch {
            return '';
        }
    };

    const fmtBytes = (bytes) => {
        const value = Number(bytes || 0);
        if (!Number.isFinite(value) || value <= 0) return '0 B';
        const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        let i = 0;
        let v = value;
        while (v >= 1024 && i < units.length - 1) {
            v /= 1024;
            i++;
        }
        return `${v >= 100 || i === 0 ? Math.round(v) : v.toFixed(1)} ${units[i]}`;
    };

    const fmtNum = (n) => {
        try {
            return new Intl.NumberFormat(locale).format(Number(n || 0));
        } catch {
            return String(n || 0);
        }
    };

    const localDayKey = (iso) => {
        const dt = new Date(iso);
        if (Number.isNaN(dt.getTime())) return '';
        const y = dt.getFullYear();
        const m = String(dt.getMonth() + 1).padStart(2, '0');
        const d = String(dt.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
    };

    const todayKey = (offsetDays = 0) => {
        const dt = new Date();
        dt.setHours(0, 0, 0, 0);
        dt.setDate(dt.getDate() + offsetDays);
        return localDayKey(dt.toISOString());
    };

    const fmtTime = (iso) => {
        const dt = new Date(iso);
        if (Number.isNaN(dt.getTime())) return '';
        try {
            return new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit' }).format(dt);
        } catch {
            return dt.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        }
    };

    const fmtShortDate = (iso) => {
        const dt = new Date(iso);
        if (Number.isNaN(dt.getTime())) return '';
        try {
            return new Intl.DateTimeFormat(locale, { weekday: 'short', month: 'short', day: 'numeric' }).format(dt);
        } catch {
            return dt.toDateString();
        }
    };

    const fmtWeekday = (dateObj) => {
        try {
            return new Intl.DateTimeFormat(locale, { weekday: 'short' }).format(dateObj);
        } catch {
            return dateObj.toDateString().slice(0, 3);
        }
    };

    let toastTimer = null;
    const showToast = (message, isError = false) => {
        if (!toastEl) return;
        toastEl.textContent = message;
        toastEl.classList.toggle('is-error', isError);
        toastEl.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastEl.hidden = true;
        }, 3600);
    };

    const extIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 6H6a2 2 0 0 0 -2 2v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2 -2v-6M11 13l9 -9M15 4h5v5"></path></svg>';
    const searchIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 10m-7 0a7 7 0 1 0 14 0a7 7 0 1 0 -14 0M21 21l-6 -6"></path></svg>';

    const statusLabel = (status) => ({
        downloaded: i18n('arrs.status_downloaded', 'Downloaded'),
        queued: i18n('arrs.status_queued', 'Queued'),
        airing: i18n('arrs.status_airing', 'Today'),
        upcoming: i18n('arrs.status_upcoming', 'Upcoming'),
        missing: i18n('arrs.status_missing', 'Missing'),
    }[status] || status);

    const releaseTypeLabel = (type) => ({
        inCinemas: i18n('arrs.release_cinemas', 'In Cinemas'),
        digital: i18n('arrs.release_digital', 'Digital'),
        physical: i18n('arrs.release_physical', 'Physical'),
    }[type] || type);

    const metricLabel = (key) => ({
        series: i18n('arrs.metric_series', 'Series'),
        movies: i18n('arrs.metric_movies', 'Movies'),
        upcoming: i18n('arrs.metric_upcoming', 'Upcoming'),
        missing: i18n('arrs.metric_missing', 'Missing'),
        queue: i18n('arrs.metric_queue', 'Queue'),
        health: i18n('arrs.metric_health', 'Health'),
    }[key] || key);

    const dotClassForTone = (tone) => ({
        green: 'dot-green',
        blue: 'dot-blue',
        amber: 'dot-amber',
        red: 'dot-red',
        purple: 'dot-purple',
    }[tone] || 'dot-blue');

    const renderMetrics = (metrics) => {
        if (!metricsEl || !Array.isArray(metrics) || !metrics.length) return;
        const slots = metricsEl.querySelectorAll('[data-arrs-metric-slot]');
        slots.forEach((slot, idx) => {
            const m = metrics[idx];
            if (!m) {
                slot.hidden = true;
                return;
            }
            slot.hidden = false;
            const dot = slot.querySelector('i');
            const label = slot.querySelector('dt span');
            const value = slot.querySelector('dd');
            if (dot) dot.className = dotClassForTone(m.tone);
            if (label) label.textContent = metricLabel(m.key);
            if (value) value.textContent = fmtNum(m.value);
        });
        metricsEl.hidden = false;
    };

    const renderTabBadges = (badges) => {
        if (!tabsNav || !badges) return;
        ['sonarr', 'radarr'].forEach((type) => {
            const el = tabsNav.querySelector(`[data-arrs-tab-badge="${type}"]`);
            if (!el) return;
            const info = badges[type] || {};
            const total = Number(info.errors || 0) + Number(info.warnings || 0);
            if (total > 0) {
                el.hidden = false;
                el.textContent = fmtNum(total);
                el.classList.toggle('is-error', Number(info.errors || 0) > 0);
            } else {
                el.hidden = true;
            }
        });
    };

    const updateActiveTabLinks = () => {
        if (!tabsNav) return;
        tabsNav.querySelectorAll('[data-arrs-tab]').forEach((a) => {
            if (a.dataset.arrsTab === state.tab) {
                a.setAttribute('aria-current', 'page');
            } else {
                a.removeAttribute('aria-current');
            }
        });
    };

    const renderInstances = (instances) => {
        if (!instancesEl) return;
        if (!Array.isArray(instances) || instances.length <= 1) {
            instancesEl.hidden = true;
            instancesEl.innerHTML = '';
            if (topbarRightEl) topbarRightEl.hidden = true;
            return;
        }
        const allBtn = `<button type="button" class="arrs-pill-btn${state.instance === '' ? ' is-active' : ''}" data-arrs-instance="">${esc(i18n('arrs.filter_all', 'All'))}</button>`;
        const buttons = instances.map((inst) =>
            `<button type="button" class="arrs-pill-btn${state.instance === inst.id ? ' is-active' : ''}" data-arrs-instance="${esc(inst.id)}">${esc(inst.displayName)}</button>`
        ).join('');
        instancesEl.innerHTML = allBtn + buttons;
        instancesEl.hidden = false;
        if (topbarRightEl) topbarRightEl.hidden = false;
    };

    const renderExtLinks = (links, instances) => {
        if (!extLinksEl) return;
        const safeLinks = (Array.isArray(links) ? links : []).filter((link) => Boolean(safeUrl(link.url)));
        const hasMultiplePills = Array.isArray(instances) && instances.length > 1;
        // Avoid repeating identical names beside multi-instance filter pills unless one specific instance is selected.
        if (!safeLinks.length || (hasMultiplePills && state.instance === '')) {
            extLinksEl.hidden = true;
            extLinksEl.innerHTML = '';
            return;
        }
        if (safeLinks.length === 1) {
            const link = safeLinks[0];
            const href = safeUrl(link.url);
            extLinksEl.innerHTML = `<a class="arrs-ext-link" href="${esc(href)}" target="_blank" rel="noopener noreferrer">${esc(link.displayName)} ${extIcon}</a>`;
            extLinksEl.hidden = false;
            return;
        }
        const chevronIcon = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9l6 6l6 -6"></path></svg>';
        const itemsHtml = safeLinks.map((link) => {
            const href = safeUrl(link.url);
            return `<a class="arrs-open-menu-item" href="${esc(href)}" target="_blank" rel="noopener noreferrer"><span class="arrs-open-menu-item-left"><span class="arrs-tab-app-dot is-${esc(link.serviceType)}" aria-hidden="true"></span>${esc(link.displayName)}</span>${extIcon}</a>`;
        }).join('');
        extLinksEl.innerHTML = `
            <details class="arrs-open-menu" data-arrs-open-menu>
                <summary>${esc(i18n('arrs.open_queue_full', 'Open in app'))} ${chevronIcon}</summary>
                <div class="arrs-open-menu-list">${itemsHtml}</div>
            </details>
        `;
        extLinksEl.hidden = false;
    };

    const renderHealthSection = (errors, health) => {
        const errList = Array.isArray(errors) ? errors : [];
        const healthList = Array.isArray(health) ? health : [];
        const total = errList.length + healthList.length;
        if (!total) return '';

        const hasErr = errList.length > 0 || healthList.some((h) => h.type === 'error');
        const rows = [];

        for (const err of errList) {
            rows.push(`
                <article class="arrs-health-item is-error" role="alert">
                    <div class="arrs-health-top">
                        <div class="arrs-health-source">
                            <span class="arrs-app-badge is-${esc(err.serviceType)}">${err.serviceType === 'sonarr' ? 'Sonarr' : 'Radarr'}</span>
                            <strong>${esc(err.instanceName)}</strong>
                        </div>
                        <span class="arrs-status-pill is-error">${esc(i18n('arrs.queue_failed', 'Error'))}</span>
                    </div>
                    <p class="arrs-health-msg">${esc(i18n('arrs.error_' + err.reason, i18n('arrs.instance_unreachable', 'Could not reach this instance right now.')))}</p>
                </article>
            `);
        }

        for (const notice of healthList.slice(0, 5)) {
            const isErr = notice.type === 'error';
            const href = safeUrl(notice.externalUrl || notice.wikiUrl);
            rows.push(`
                <article class="arrs-health-item${isErr ? ' is-error' : ''}" role="status">
                    <div class="arrs-health-top">
                        <div class="arrs-health-source">
                            <span class="arrs-app-badge is-${esc(notice.serviceType)}">${notice.serviceType === 'sonarr' ? 'Sonarr' : 'Radarr'}</span>
                            <strong>${esc(notice.source || i18n('arrs.health_notice', 'Health'))}</strong>
                        </div>
                        ${href ? `<a class="arrs-icon-btn" href="${esc(href)}" target="_blank" rel="noopener noreferrer">${esc(i18n('arrs.open_app', 'Open'))} ${extIcon}</a>` : ''}
                    </div>
                    <p class="arrs-health-msg">${esc(notice.message)}</p>
                </article>
            `);
        }

        return `
            <section class="arrs-section" id="arrs-health" aria-label="${esc(i18n('arrs.health_heading', 'System Health'))}">
                <div class="arrs-section-head">
                    <div class="arrs-section-title">
                        <h2>${esc(i18n('arrs.health_heading', 'System Health'))}</h2>
                        <span class="arrs-count-pill ${hasErr ? 'is-error' : 'is-warning'}">${fmtNum(total)}</span>
                    </div>
                </div>
                <div class="arrs-health-list">${rows.join('')}</div>
            </section>
        `;
    };

    const renderQueueSection = (queue) => {
        const items = Array.isArray(queue) ? queue : [];
        if (!items.length) {
            return `
                <section class="arrs-section" id="arrs-queue" aria-label="${esc(i18n('arrs.queue_heading', 'Activity & Queue'))}">
                    <div class="arrs-section-head">
                        <div class="arrs-section-title">
                            <h2>${esc(i18n('arrs.queue_heading', 'Activity & Queue'))}</h2>
                            <span class="arrs-count-pill">0</span>
                        </div>
                    </div>
                    <div class="arrs-queue-calm">
                        <span class="arrs-queue-calm-dot" aria-hidden="true"></span>
                        <span>${esc(i18n('arrs.queue_clear', 'Queue is clear. No active downloads or import warnings.'))}</span>
                    </div>
                </section>
            `;
        }

        const warnings = items.filter((q) => q.severity === 'error' || q.severity === 'warning').length;
        const pillClass = items.some((q) => q.severity === 'error')
            ? ' is-error'
            : (warnings > 0 ? ' is-warning' : '');
        const countLabel = warnings > 0
            ? i18n('arrs.queue_count_warnings', '{total} · {warnings} issue(s)', { total: fmtNum(items.length), warnings: fmtNum(warnings) })
            : fmtNum(items.length);

        const queueLink = safeUrl(items[0]?.externalQueueUrl || '');
        const rows = items.map((q) => {
            const sevClass = q.severity === 'error' ? ' is-error' : (q.severity === 'warning' ? ' is-warning' : '');
            const appBadge = `<span class="arrs-app-badge is-${esc(q.serviceType)}">${q.serviceType === 'sonarr' ? 'Sonarr' : 'Radarr'}</span>`;
            const epBadge = q.episodeLabel ? `<span class="arrs-mono-tag">${esc(q.episodeLabel)}</span>` : '';
            const statusPill = q.severity === 'error'
                ? `<span class="arrs-status-pill is-error">${esc(i18n('arrs.queue_failed', 'Error'))}</span>`
                : (q.severity === 'warning'
                    ? `<span class="arrs-status-pill is-warning">${esc(i18n('arrs.queue_blocked', 'Needs attention'))}</span>`
                    : `<span class="arrs-status-pill is-queued">${esc(q.status || i18n('arrs.queue_downloading', 'Downloading'))}</span>`);

            const msgs = Array.isArray(q.statusMessages) && q.statusMessages.length
                ? `<div class="arrs-queue-messages">${q.statusMessages.map((m) => `<div>${esc(m)}</div>`).join('')}</div>`
                : '';

            const metaBits = [
                q.quality ? esc(q.quality) : '',
                q.size > 0 ? esc(fmtBytes(q.size)) : '',
                q.downloadClient ? esc(q.downloadClient) : '',
                q.timeleft ? esc(i18n('arrs.queue_eta', 'ETA {time}', { time: q.timeleft })) : '',
            ].filter(Boolean).join(' · ');

            const openHref = safeUrl(q.externalQueueUrl || q.externalItemUrl);
            const showBar = q.size > 0 && q.severity === 'active';
            const bar = showBar ? `
                <div class="arrs-queue-progress">
                    <div class="arrs-progress-track"><span style="width: ${Math.max(0, Math.min(100, Number(q.progressPct || 0)))}%"></span></div>
                    <span>${Math.round(Number(q.progressPct || 0))}%</span>
                </div>
            ` : '';

            return `
                <article class="arrs-queue-item${sevClass}">
                    <div class="arrs-queue-top">
                        <div class="arrs-queue-title-wrap">
                            <div class="arrs-queue-heading">
                                ${appBadge}
                                ${epBadge}
                                <strong>${esc(q.mediaTitle || q.title)}</strong>
                                ${statusPill}
                            </div>
                            ${q.mediaTitle && q.title ? `<span class="arrs-queue-release">${esc(q.title)}</span>` : ''}
                        </div>
                        ${openHref ? `<a class="arrs-icon-btn" href="${esc(openHref)}" target="_blank" rel="noopener noreferrer">${esc(i18n('arrs.open_queue', 'Queue'))} ${extIcon}</a>` : ''}
                    </div>
                    ${metaBits ? `<div class="arrs-queue-meta">${metaBits}</div>` : ''}
                    ${msgs}
                    ${bar}
                </article>
            `;
        }).join('');

        return `
            <section class="arrs-section" id="arrs-queue" aria-label="${esc(i18n('arrs.queue_heading', 'Activity & Queue'))}">
                <div class="arrs-section-head">
                    <div class="arrs-section-title">
                        <h2>${esc(i18n('arrs.queue_heading', 'Activity & Queue'))}</h2>
                        <span class="arrs-count-pill${pillClass}">${esc(countLabel)}</span>
                    </div>
                    ${queueLink ? `<a class="arrs-ext-link" href="${esc(queueLink)}" target="_blank" rel="noopener noreferrer">${esc(i18n('arrs.open_queue_full', 'Open in app'))} ${extIcon}</a>` : ''}
                </div>
                <div class="arrs-queue-list">${rows}</div>
            </section>
        `;
    };

    const renderDayStrip = (calendar) => {
        const countsByDay = new Map();
        for (const item of calendar) {
            const key = localDayKey(item.dateUtc);
            if (!key) continue;
            const entry = countsByDay.get(key) || { sonarr: false, radarr: false, missing: false };
            if (item.serviceType === 'sonarr') entry.sonarr = true;
            if (item.serviceType === 'radarr') entry.radarr = true;
            if (item.status === 'missing') entry.missing = true;
            countsByDay.set(key, entry);
        }

        const chips = [];
        for (let i = 0; i < 7; i++) {
            const dt = new Date();
            dt.setHours(0, 0, 0, 0);
            dt.setDate(dt.getDate() + i);
            const key = localDayKey(dt.toISOString());
            const info = countsByDay.get(key);
            const classes = ['arrs-day-chip'];
            if (i === 0) classes.push('is-today');
            if (state.selectedDay === key) classes.push('is-selected');
            const dots = [];
            if (info?.sonarr) dots.push('<i class="is-sonarr"></i>');
            if (info?.radarr) dots.push('<i class="is-radarr"></i>');
            if (info?.missing) dots.push('<i class="is-missing"></i>');
            chips.push(`
                <button type="button" class="${classes.join(' ')}" data-arrs-day="${esc(key)}" aria-pressed="${state.selectedDay === key ? 'true' : 'false'}">
                    <small>${i === 0 ? esc(i18n('arrs.day_today_short', 'Today')) : esc(fmtWeekday(dt))}</small>
                    <strong>${dt.getDate()}</strong>
                    <span class="arrs-day-dots" aria-hidden="true">${dots.join('')}</span>
                </button>
            `);
        }

        return `<div class="arrs-day-strip" aria-label="${esc(i18n('arrs.day_strip_label', 'Next 7 days'))}">${chips.join('')}</div>`;
    };

    const renderCalendarCard = (item) => {
        const posterUrl = safeUrl(item.posterUrl || '');
        const fallbackLabel = item.serviceType === 'sonarr' ? 'TV' : 'FILM';
        const posterHtml = posterUrl
            ? `<img src="${esc(posterUrl)}" alt="" loading="lazy">`
            : `<span class="arrs-poster-fallback" aria-hidden="true">${fallbackLabel}</span>`;
        const itemHref = safeUrl(item.externalItemUrl || '');
        const timeStr = item.serviceType === 'sonarr' ? fmtTime(item.dateUtc) : '';
        const dateLabel = fmtShortDate(item.dateUtc) + (timeStr ? ` · ${timeStr}` : '');

        const releaseTag = item.serviceType === 'radarr' && item.releaseType
            ? `<span class="arrs-release-tag">${esc(releaseTypeLabel(item.releaseType))}</span>`
            : '';
        const epTag = item.episodeLabel
            ? `<span class="arrs-mono-tag">${esc(item.episodeLabel)}</span>`
            : '';

        const canSearch = state.searchEnabled && item.searchable;
        const searchBtn = canSearch
            ? `<button type="button" class="arrs-icon-btn" data-arrs-search data-connection-id="${esc(item.connectionId)}" data-item-id="${esc(item.id)}" aria-label="${esc(i18n('arrs.search_missing', 'Search missing'))}">${searchIcon}<span>${esc(i18n('arrs.search_btn', 'Search'))}</span></button>`
            : '';

        return `
            <article class="arrs-cal-card is-${esc(item.status)}">
                <div class="arrs-cal-poster">
                    ${posterHtml}
                    <span class="arrs-poster-corner is-${esc(item.status)}">${esc(statusLabel(item.status))}</span>
                </div>
                <div class="arrs-cal-body">
                    <div class="arrs-cal-meta">
                        <span class="arrs-app-badge is-${esc(item.serviceType)}">${item.serviceType === 'sonarr' ? 'Sonarr' : 'Radarr'}</span>
                        <span class="arrs-cal-time">${esc(dateLabel)}</span>
                    </div>
                    <h4 class="arrs-cal-title" title="${esc(item.title)}">${esc(item.title)}</h4>
                    ${item.subtitle ? `<span class="arrs-cal-sub" title="${esc(item.subtitle)}">${esc(item.subtitle)}</span>` : ''}
                    <div class="arrs-cal-footer">
                        <div class="arrs-cal-tags">
                            ${epTag}
                            ${releaseTag}
                        </div>
                        <div class="arrs-card-actions">
                            ${searchBtn}
                            ${itemHref ? `<a class="arrs-icon-btn" href="${esc(itemHref)}" target="_blank" rel="noopener noreferrer" aria-label="${esc(i18n('arrs.open_app', 'Open'))}">${extIcon}</a>` : ''}
                        </div>
                    </div>
                </div>
            </article>
        `;
    };

    const renderCalendarSection = (data) => {
        const allItems = Array.isArray(data.calendar) ? data.calendar : [];
        const range = Number(data.filters?.range || 14);
        const calFilter = data.filters?.calendarFilter || 'all';
        const typeFilter = data.filters?.typeFilter || 'all';
        const showTypeFilter = data.tabs?.activeTab === 'overview';

        const visibleItems = state.selectedDay
            ? allItems.filter((item) => localDayKey(item.dateUtc) === state.selectedDay)
            : allItems;

        const today = todayKey(0);
        const tomorrow = todayKey(1);
        const weekEnd = todayKey(7);

        const groups = [
            { key: 'today', label: i18n('arrs.group_today', 'Today'), items: [] },
            { key: 'tomorrow', label: i18n('arrs.group_tomorrow', 'Tomorrow'), items: [] },
            { key: 'week', label: i18n('arrs.group_this_week', 'This week'), items: [] },
            { key: 'later', label: i18n('arrs.group_later', 'Later'), items: [] },
        ];

        for (const item of visibleItems) {
            const dk = localDayKey(item.dateUtc);
            if (dk <= today) groups[0].items.push(item);
            else if (dk === tomorrow) groups[1].items.push(item);
            else if (dk <= weekEnd) groups[2].items.push(item);
            else groups[3].items.push(item);
        }

        const groupsHtml = groups
            .filter((g) => g.items.length > 0)
            .map((g) => `
                <div class="arrs-agenda-group">
                    <h3>${esc(g.label)} <span>${fmtNum(g.items.length)}</span></h3>
                    <div class="arrs-agenda-grid">${g.items.map(renderCalendarCard).join('')}</div>
                </div>
            `).join('');

        const emptyHtml = `<p class="arrs-empty-inline">${esc(state.selectedDay
            ? i18n('arrs.calendar_empty_day', 'Nothing scheduled for this day.')
            : i18n('arrs.calendar_empty', 'No upcoming releases match these filters.'))}</p>`;

        const typeSeg = showTypeFilter ? `
            <div class="arrs-seg" role="group" aria-label="${esc(i18n('arrs.filter_type', 'Media type'))}">
                <button type="button" class="${typeFilter === 'all' ? 'is-active' : ''}" data-arrs-type-filter="all">${esc(i18n('arrs.filter_all', 'All'))}</button>
                <button type="button" class="${typeFilter === 'sonarr' ? 'is-active' : ''}" data-arrs-type-filter="sonarr">${esc(i18n('arrs.filter_tv', 'TV'))}</button>
                <button type="button" class="${typeFilter === 'radarr' ? 'is-active' : ''}" data-arrs-type-filter="radarr">${esc(i18n('arrs.filter_movies', 'Movies'))}</button>
            </div>
        ` : '';

        return `
            <section class="arrs-section arrs-calendar-section" aria-label="${esc(i18n('arrs.calendar_heading', 'Upcoming Calendar'))}">
                <div class="arrs-section-head">
                    <div class="arrs-section-title">
                        <h2>${esc(i18n('arrs.calendar_heading', 'Upcoming Calendar'))}</h2>
                        <span class="arrs-count-pill">${fmtNum(visibleItems.length)}</span>
                        ${state.selectedDay ? `<button type="button" class="arrs-pill-btn is-active" data-arrs-clear-day>${esc(i18n('arrs.clear_day', 'Show all days'))} ×</button>` : ''}
                    </div>
                    <div class="arrs-calendar-filters">
                        ${typeSeg}
                        <div class="arrs-seg" role="group" aria-label="${esc(i18n('arrs.filter_status', 'Status'))}">
                            <button type="button" class="${calFilter === 'all' ? 'is-active' : ''}" data-arrs-cal-filter="all">${esc(i18n('arrs.filter_all', 'All'))}</button>
                            <button type="button" class="${calFilter === 'waiting' ? 'is-active' : ''}" data-arrs-cal-filter="waiting">${esc(i18n('arrs.filter_waiting', 'Waiting'))}</button>
                            <button type="button" class="${calFilter === 'downloaded' ? 'is-active' : ''}" data-arrs-cal-filter="downloaded">${esc(i18n('arrs.filter_downloaded', 'Downloaded'))}</button>
                        </div>
                        <div class="arrs-seg" role="group" aria-label="${esc(i18n('arrs.filter_range', 'Time range'))}">
                            ${[7, 14, 30].map((d) => `<button type="button" class="${range === d ? 'is-active' : ''}" data-arrs-range="${d}">${d}d</button>`).join('')}
                        </div>
                    </div>
                </div>
                ${renderDayStrip(allItems)}
                <div class="arrs-agenda-groups">${groupsHtml || emptyHtml}</div>
            </section>
        `;
    };

    const renderSummarySection = (summary, diskSpace) => {
        if (!summary && (!diskSpace || !diskSpace.length)) return '';
        const isMobile = window.matchMedia('(max-width: 720px)').matches;

        let summaryHtml = '';
        if (summary && !summary.unavailable) {
            if (summary.serviceType === 'sonarr') {
                const total = Math.max(1, Number(summary.total || 0));
                const completePct = (Number(summary.complete || 0) / total) * 100;
                const missingPct = (Number(summary.missingSeries || 0) / total) * 100;
                const unmonPct = (Number(summary.unmonitored || 0) / total) * 100;
                summaryHtml = `
                    <div>
                        <div class="arrs-section-title"><h2>${esc(i18n('arrs.library_summary', 'Library summary'))}</h2><span class="arrs-count-pill">${esc(fmtBytes(summary.sizeOnDisk))}</span></div>
                        <div class="arrs-status-bar" aria-hidden="true">
                            ${completePct > 0 ? `<span class="seg-green" style="width:${completePct}%"></span>` : ''}
                            ${missingPct > 0 ? `<span class="seg-amber" style="width:${missingPct}%"></span>` : ''}
                            ${unmonPct > 0 ? `<span class="seg-muted" style="width:${unmonPct}%"></span>` : ''}
                        </div>
                        <div class="arrs-status-chips">
                            <span class="arrs-stat-chip"><i style="background:var(--color-green)"></i>${esc(i18n('arrs.stat_complete', 'Complete'))} <strong>${fmtNum(summary.complete)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:var(--color-amber)"></i>${esc(i18n('arrs.stat_missing_eps', 'Missing episodes'))} <strong>${fmtNum(summary.missingEpisodes)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:var(--color-blue)"></i>${esc(i18n('arrs.stat_continuing', 'Continuing'))} <strong>${fmtNum(summary.continuing)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:var(--color-purple)"></i>${esc(i18n('arrs.stat_ended', 'Ended'))} <strong>${fmtNum(summary.ended)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:rgba(255,255,255,.3)"></i>${esc(i18n('arrs.stat_unmonitored', 'Unmonitored'))} <strong>${fmtNum(summary.unmonitored)}</strong></span>
                        </div>
                    </div>
                `;
            } else {
                const total = Math.max(1, Number(summary.total || 0));
                const dlPct = (Number(summary.downloaded || 0) / total) * 100;
                const missPct = (Number(summary.missing || 0) / total) * 100;
                const cinPct = (Number(summary.inCinemas || 0) / total) * 100;
                const annPct = (Number(summary.announced || 0) / total) * 100;
                summaryHtml = `
                    <div>
                        <div class="arrs-section-title"><h2>${esc(i18n('arrs.library_summary', 'Library summary'))}</h2><span class="arrs-count-pill">${esc(fmtBytes(summary.sizeOnDisk))}</span></div>
                        <div class="arrs-status-bar" aria-hidden="true">
                            ${dlPct > 0 ? `<span class="seg-green" style="width:${dlPct}%"></span>` : ''}
                            ${missPct > 0 ? `<span class="seg-amber" style="width:${missPct}%"></span>` : ''}
                            ${cinPct > 0 ? `<span class="seg-purple" style="width:${cinPct}%"></span>` : ''}
                            ${annPct > 0 ? `<span class="seg-blue" style="width:${annPct}%"></span>` : ''}
                        </div>
                        <div class="arrs-status-chips">
                            <span class="arrs-stat-chip"><i style="background:var(--color-green)"></i>${esc(i18n('arrs.status_downloaded', 'Downloaded'))} <strong>${fmtNum(summary.downloaded)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:var(--color-amber)"></i>${esc(i18n('arrs.status_missing', 'Missing'))} <strong>${fmtNum(summary.missing)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:var(--color-purple)"></i>${esc(i18n('arrs.release_cinemas', 'In Cinemas'))} <strong>${fmtNum(summary.inCinemas)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:var(--color-blue)"></i>${esc(i18n('arrs.stat_announced', 'Announced'))} <strong>${fmtNum(summary.announced)}</strong></span>
                            <span class="arrs-stat-chip"><i style="background:rgba(255,255,255,.3)"></i>${esc(i18n('arrs.stat_unmonitored', 'Unmonitored'))} <strong>${fmtNum(summary.unmonitored)}</strong></span>
                        </div>
                    </div>
                `;
            }
        } else if (summary && summary.unavailable) {
            summaryHtml = `<p class="arrs-empty-inline">${esc(i18n('arrs.summary_unavailable', 'Library summary is temporarily unavailable.'))}</p>`;
        }

        let diskHtml = '';
        if (Array.isArray(diskSpace) && diskSpace.length) {
            const rows = diskSpace.slice(0, 4).map((d) => {
                const usedPct = Math.max(0, Math.min(100, Number(d.usedPct || 0)));
                const barCls = usedPct >= 92 ? ' is-error' : (usedPct >= 82 ? ' is-warning' : '');
                return `
                    <div class="arrs-disk-row">
                        <div class="arrs-disk-head">
                            <strong title="${esc(d.path)}">${esc(d.label || d.path)}</strong>
                            <span>${esc(i18n('arrs.disk_free', '{free} free', { free: fmtBytes(d.freeSpace) }))}</span>
                        </div>
                        <div class="arrs-disk-bar"><span class="${barCls}" style="width:${usedPct}%"></span></div>
                    </div>
                `;
            }).join('');
            diskHtml = `
                <div>
                    <div class="arrs-section-title" style="margin-bottom:10px"><h2>${esc(i18n('arrs.disk_space', 'Disk space'))}</h2></div>
                    <div class="arrs-disk-list">${rows}</div>
                </div>
            `;
        }

        return `
            <details class="arrs-section arrs-details-panel"${isMobile ? '' : ' open'}>
                <summary class="arrs-section-head" style="margin-bottom:${isMobile ? '0' : '12px'}">
                    <div class="arrs-section-title">
                        <h2>${esc(i18n('arrs.summary_disk_heading', 'Library & Disk Space'))}</h2>
                    </div>
                    <span class="arrs-pill-btn">${esc(i18n('arrs.toggle_details', 'Details'))}</span>
                </summary>
                <div class="arrs-summary-grid" style="margin-top:12px">${summaryHtml}${diskHtml}</div>
            </details>
        `;
    };

    const renderWantedSection = (wanted) => {
        if (!wanted) return '';
        const records = Array.isArray(wanted.records) ? wanted.records : [];
        const page = Number(wanted.page || 1);
        const totalPages = Math.max(1, Number(wanted.totalPages || 1));
        const totalRecords = Number(wanted.totalRecords || 0);

        const bodyHtml = records.length
            ? `<div class="arrs-wanted-list">${records.map((r) => {
                const posterUrl = safeUrl(r.posterUrl || '');
                const thumb = posterUrl
                    ? `<img src="${esc(posterUrl)}" alt="" loading="lazy">`
                    : `<span class="arrs-poster-fallback" aria-hidden="true">${r.serviceType === 'sonarr' ? 'TV' : 'FILM'}</span>`;
                const itemHref = safeUrl(r.externalItemUrl || '');
                const dateText = r.dateUtc ? fmtShortDate(r.dateUtc) : '';
                const canSearch = state.searchEnabled && !r.queued && r.id > 0;
                return `
                    <article class="arrs-wanted-row">
                        <div class="arrs-wanted-thumb">${thumb}</div>
                        <div class="arrs-wanted-body">
                            <strong title="${esc(r.title)}">${esc(r.title)}</strong>
                            <span>${r.episodeLabel ? esc(r.episodeLabel) + ' · ' : ''}${esc(r.subtitle || '')}</span>
                            ${dateText ? `<small>${esc(dateText)}${r.queued ? ' · ' + esc(i18n('arrs.status_queued', 'Queued')) : ''}</small>` : ''}
                        </div>
                        <div class="arrs-card-actions">
                            ${canSearch ? `<button type="button" class="arrs-icon-btn" data-arrs-search data-connection-id="${esc(r.connectionId)}" data-item-id="${esc(r.id)}">${searchIcon}<span>${esc(i18n('arrs.search_btn', 'Search'))}</span></button>` : ''}
                            ${itemHref ? `<a class="arrs-icon-btn" href="${esc(itemHref)}" target="_blank" rel="noopener noreferrer" aria-label="${esc(i18n('arrs.open_app', 'Open'))}">${extIcon}</a>` : ''}
                        </div>
                    </article>
                `;
            }).join('')}</div>`
            : `<p class="arrs-empty-inline">${esc(i18n('arrs.wanted_empty', 'Nothing missing right now.'))}</p>`;

        const pagerHtml = totalPages > 1 ? `
            <nav class="history-pager" style="margin-top:12px" aria-label="${esc(i18n('arrs.wanted_pages', 'Wanted pages'))}">
                <button type="button" class="history-pager-btn${page <= 1 ? ' is-disabled' : ''}" data-arrs-wanted-page="${page - 1}"${page <= 1 ? ' disabled' : ''}>${esc(i18n('arrs.previous', 'Previous'))}</button>
                <span class="history-pager-status">${esc(i18n('arrs.page_of', 'Page {page} of {pages}', { page, pages: totalPages }))}</span>
                <button type="button" class="history-pager-btn${page >= totalPages ? ' is-disabled' : ''}" data-arrs-wanted-page="${page + 1}"${page >= totalPages ? ' disabled' : ''}>${esc(i18n('arrs.next', 'Next'))}</button>
            </nav>
        ` : '';

        return `
            <section class="arrs-section" id="arrs-wanted" aria-label="${esc(i18n('arrs.wanted_heading', 'Wanted / Missing'))}">
                <div class="arrs-section-head">
                    <div class="arrs-section-title">
                        <h2>${esc(i18n('arrs.wanted_heading', 'Wanted / Missing'))}</h2>
                        <span class="arrs-count-pill${totalRecords > 0 ? ' is-warning' : ''}">${fmtNum(totalRecords)}</span>
                    </div>
                </div>
                ${bodyHtml}
                ${pagerHtml}
            </section>
        `;
    };

    const render = (data) => {
        state.lastPayload = data;
        state.searchEnabled = Boolean(data.searchControlsEnabled);
        if (data.tabs?.activeTab) {
            state.tab = data.tabs.activeTab;
        }
        updateActiveTabLinks();
        renderTabBadges(data.tabs?.badges);
        renderMetrics(data.metrics);
        renderInstances(data.instances);
        renderExtLinks(data.externalLinks, data.instances);

        if (subtitleEl) {
            const count = Array.isArray(data.externalLinks) ? data.externalLinks.length : 0;
            subtitleEl.textContent = state.tab === 'overview'
                ? i18n('arrs.subtitle_overview', 'Upcoming releases, queue health, and missing items across {count} instances.', { count: fmtNum(count) })
                : (state.tab === 'sonarr'
                    ? i18n('arrs.subtitle_sonarr', 'Upcoming episodes, active queue, and missing TV releases.')
                    : i18n('arrs.subtitle_radarr', 'Upcoming movies, release dates, active queue, and missing films.'));
        }

        const queueHtml = renderQueueSection(data.queue);
        const healthHtml = renderHealthSection(data.errors, data.health);
        const calHtml = renderCalendarSection(data);
        const summaryHtml = state.tab === 'overview' ? '' : renderSummarySection(data.summary, data.diskSpace);
        const wantedHtml = state.tab === 'overview' ? '' : renderWantedSection(data.wanted);

        const queueList = Array.isArray(data.queue) ? data.queue : [];
        const queueWarnings = queueList.filter((q) => q.severity === 'error' || q.severity === 'warning').length;
        const queueHasErr = queueList.some((q) => q.severity === 'error');
        const errList = Array.isArray(data.errors) ? data.errors : [];
        const healthList = Array.isArray(data.health) ? data.health : [];
        const healthCount = errList.length + healthList.length;
        const healthHasErr = errList.length > 0 || healthList.some((h) => h.type === 'error');

        let jumpBarHtml = '';
        if (queueList.length > 0 || healthCount > 0) {
            const pills = [];
            if (queueList.length > 0) {
                const qTone = queueHasErr ? ' is-error' : (queueWarnings > 0 ? ' is-warning' : '');
                const qDot = queueWarnings === 0 ? ' is-blue' : '';
                const qCount = queueWarnings > 0
                    ? `${fmtNum(queueList.length)} · ${fmtNum(queueWarnings)}!`
                    : fmtNum(queueList.length);
                pills.push(`
                    <a class="arrs-jump-pill${qTone}" href="#arrs-queue" data-arrs-jump="#arrs-queue">
                        <span class="arrs-jump-pill-left">
                            <span class="arrs-jump-pill-dot${qDot}" aria-hidden="true"></span>
                            <span>${esc(i18n('arrs.queue_heading', 'Activity & Queue'))}</span>
                        </span>
                        <span class="arrs-jump-pill-right">
                            <span class="arrs-count-pill${qTone}">${esc(qCount)}</span>
                            <span class="arrs-jump-pill-arrow" aria-hidden="true">↓</span>
                        </span>
                    </a>
                `);
            }
            if (healthCount > 0) {
                const hTone = healthHasErr ? ' is-error' : ' is-warning';
                pills.push(`
                    <a class="arrs-jump-pill${hTone}" href="#arrs-health" data-arrs-jump="#arrs-health">
                        <span class="arrs-jump-pill-left">
                            <span class="arrs-jump-pill-dot" aria-hidden="true"></span>
                            <span>${esc(i18n('arrs.health_heading', 'System Health'))}</span>
                        </span>
                        <span class="arrs-jump-pill-right">
                            <span class="arrs-count-pill${hTone}">${fmtNum(healthCount)}</span>
                            <span class="arrs-jump-pill-arrow" aria-hidden="true">↓</span>
                        </span>
                    </a>
                `);
            }
            jumpBarHtml = `<nav class="arrs-quick-jumps" aria-label="${esc(i18n('arrs.tabs_label', 'Arr views'))}">${pills.join('')}</nav>`;
        }

        contentEl.innerHTML = `
            ${jumpBarHtml}
            <div class="arrs-layout">
                <div class="arrs-main-col">
                    ${calHtml}
                    ${summaryHtml}
                    ${wantedHtml}
                </div>
                <aside class="arrs-rail-col" aria-label="${esc(i18n('arrs.queue_heading', 'Activity & Queue'))}">
                    ${queueHtml}
                    ${healthHtml}
                </aside>
            </div>
        `;
        contentEl.setAttribute('aria-busy', 'false');
    };

    let activeController = null;
    let requestSeq = 0;

    const load = async ({ refresh = false } = {}) => {
        if (activeController) {
            activeController.abort();
        }
        const controller = new AbortController();
        activeController = controller;
        const seq = ++requestSeq;
        state.loading = true;
        contentEl.setAttribute('aria-busy', 'true');
        if (refreshBtn) {
            refreshBtn.disabled = true;
            refreshBtn.classList.add('is-spinning');
        }

        const params = new URLSearchParams();
        params.set('tab', state.tab);
        if (state.instance) params.set('instance', state.instance);
        if (state.range > 0) params.set('range', String(state.range));
        if (state.calendarFilter !== 'all') params.set('calendar_filter', state.calendarFilter);
        if (state.typeFilter !== 'all') params.set('type_filter', state.typeFilter);
        if (state.wantedPage > 1) params.set('wanted_page', String(state.wantedPage));
        if (refresh) params.set('refresh', '1');

        try {
            const res = await fetch(`/api/arrs.php?${params.toString()}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const data = await res.json();
            if (seq !== requestSeq) return;
            if (!res.ok) throw new Error(data.error || i18n('arrs.load_error', 'Could not load Arr data right now.'));
            render(data);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== requestSeq) return;
            contentEl.innerHTML = `<div class="arrs-banner is-error" role="alert"><div class="arrs-banner-body"><strong>${esc(i18n('arrs.load_error', 'Could not load Arr data right now.'))}</strong><span>${esc(err.message)}</span></div></div>`;
            contentEl.setAttribute('aria-busy', 'false');
        } finally {
            if (seq === requestSeq) {
                state.loading = false;
                if (refreshBtn) {
                    refreshBtn.disabled = false;
                    refreshBtn.classList.remove('is-spinning');
                }
            }
        }
    };

    if (tabsNav) {
        tabsNav.addEventListener('click', (event) => {
            const link = event.target.closest('[data-arrs-tab]');
            if (!link) return;
            event.preventDefault();
            const nextTab = link.dataset.arrsTab;
            if (nextTab === state.tab) return;
            state.tab = nextTab;
            state.instance = '';
            state.range = 0;
            state.typeFilter = 'all';
            state.wantedPage = 1;
            state.selectedDay = '';
            const url = new URL(window.location.href);
            url.searchParams.set('tab', nextTab);
            window.history.replaceState({}, '', url);
            load();
        });
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', () => load({ refresh: true }));
    }

    root.addEventListener('click', async (event) => {
        const jumpLink = event.target.closest('[data-arrs-jump]');
        if (jumpLink) {
            const targetSel = jumpLink.dataset.arrsJump || '';
            const target = targetSel ? document.querySelector(targetSel) : null;
            if (target) {
                event.preventDefault();
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            return;
        }

        const instBtn = event.target.closest('[data-arrs-instance]');
        if (instBtn) {
            state.instance = instBtn.dataset.arrsInstance || '';
            state.wantedPage = 1;
            load();
            return;
        }

        const dayBtn = event.target.closest('[data-arrs-day]');
        if (dayBtn) {
            const day = dayBtn.dataset.arrsDay || '';
            state.selectedDay = state.selectedDay === day ? '' : day;
            if (state.lastPayload) render(state.lastPayload);
            return;
        }

        if (event.target.closest('[data-arrs-clear-day]')) {
            state.selectedDay = '';
            if (state.lastPayload) render(state.lastPayload);
            return;
        }

        const rangeBtn = event.target.closest('[data-arrs-range]');
        if (rangeBtn) {
            state.range = Number(rangeBtn.dataset.arrsRange || 14);
            state.selectedDay = '';
            load();
            return;
        }

        const calBtn = event.target.closest('[data-arrs-cal-filter]');
        if (calBtn) {
            state.calendarFilter = calBtn.dataset.arrsCalFilter || 'all';
            load();
            return;
        }

        const typeBtn = event.target.closest('[data-arrs-type-filter]');
        if (typeBtn) {
            state.typeFilter = typeBtn.dataset.arrsTypeFilter || 'all';
            load();
            return;
        }

        const pageBtn = event.target.closest('[data-arrs-wanted-page]');
        if (pageBtn && !pageBtn.disabled) {
            state.wantedPage = Math.max(1, Number(pageBtn.dataset.arrsWantedPage || 1));
            load();
            return;
        }

        const searchBtn = event.target.closest('[data-arrs-search]');
        if (searchBtn) {
            searchBtn.disabled = true;
            try {
                const res = await fetch('/api/arrs-search.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrf,
                    },
                    body: JSON.stringify({
                        connection_id: searchBtn.dataset.connectionId,
                        item_id: Number(searchBtn.dataset.itemId || 0),
                    }),
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.error || i18n('arrs.search_failed', 'Could not start search.'));
                searchBtn.classList.add('is-done');
                const span = searchBtn.querySelector('span');
                if (span) span.textContent = i18n('arrs.search_started_short', 'Searching');
                showToast(i18n('arrs.search_started', 'Search triggered in app.'));
            } catch (err) {
                searchBtn.disabled = false;
                showToast(err.message, true);
            }
        }
    });

    // Close the Open in app dropdown on outside click or Escape.
    document.addEventListener('click', (event) => {
        const menu = document.querySelector('[data-arrs-open-menu]');
        if (menu && menu.open && !menu.contains(event.target)) {
            menu.open = false;
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            const menu = document.querySelector('[data-arrs-open-menu]');
            if (menu && menu.open) menu.open = false;
        }
    });

    // Gentle auto-refresh while visible so queue status stays fresh.
    setInterval(() => {
        if (!document.hidden && !state.loading) {
            load();
        }
    }, 25000);

    load();
})();
