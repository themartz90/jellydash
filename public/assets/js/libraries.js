(function () {
    const root = document.querySelector('[data-libraries-root]');
    const summaryRoot = document.querySelector('[data-library-summary]');
    const gridRoot = document.querySelector('[data-library-grid]');
    const status = document.querySelector('[data-libraries-status]');
    const i18n = window.JellydashI18n;
    function translate(id, fallback, params = {}) {
        const value = i18n?.t(id, params);
        return value && value !== id ? value : fallback;
    }
    const t = (key, fallback, params) => translate('libraries.' + key, fallback, params);
    const number = value => i18n?.number(value) ?? value.toLocaleString('en-US');

    if (!root || !summaryRoot || !gridRoot || !status) {
        return;
    }

    async function boundedFetch(url) {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timer = window.setTimeout(() => controller?.abort(), 8000);
        try {
            const headers = { Accept: 'application/json' };
            const locale = document.documentElement?.lang;
            if (locale) headers['X-Jellydash-Locale'] = locale;
            return await fetch(url, { headers, cache: 'no-store', signal: controller?.signal });
        } finally {
            window.clearTimeout(timer);
        }
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function escapeAttr(value) {
        return escapeHtml(value).replace(/`/g, '&#096;');
    }

    function icon(library) {
        if (library.isTv) {
            return '<svg class="icon-filled" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8.707 2.293l3.293 3.292l3.293 -3.292a1 1 0 0 1 1.32 -.083l.094 .083a1 1 0 0 1 0 1.414l-2.293 2.293h4.586a3 3 0 0 1 3 3v9a3 3 0 0 1 -3 3h-14a3 3 0 0 1 -3 -3v-9a3 3 0 0 1 3 -3h4.585l-2.292 -2.293a1 1 0 0 1 1.414 -1.414"></path></svg>';
        }

        if (library.isAnime) {
            return '<svg class="icon-filled" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M16 19a1 1 0 0 1 0 -2a1 1 0 0 0 1 -1c0 -1.333 2 -1.333 2 0a1 1 0 0 0 1 1c1.333 0 1.333 2 0 2a1 1 0 0 0 -1 1c0 1.333 -2 1.333 -2 0a1 1 0 0 0 -1 -1"></path><path d="M3 11a5 5 0 0 0 5 -5c0 -1.333 2 -1.333 2 0a5 5 0 0 0 5 5c1.333 0 1.333 2 0 2a5 5 0 0 0 -5 5a1 1 0 0 1 -2 0a5 5 0 0 0 -5 -5c-1.333 0 -1.333 -2 0 -2"></path><path d="M16 7a1 1 0 0 1 0 -2a1 1 0 0 0 1 -1c0 -1.333 2 -1.333 2 0a1 1 0 0 0 1 1c1.333 0 1.333 2 0 2a1 1 0 0 0 -1 1c0 1.333 -2 1.333 -2 0a1 1 0 0 0 -1 -1"></path></svg>';
        }

        if (library.isEvent) {
            return '<svg class="icon-filled" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M16 2a1 1 0 0 1 .993 .883l.007 .117v1h1a3 3 0 0 1 2.995 2.824l.005 .176v12a3 3 0 0 1 -2.824 2.995l-.176 .005h-12a3 3 0 0 1 -2.995 -2.824l-.005 -.176v-12a3 3 0 0 1 2.824 -2.995l.176 -.005h1v-1a1 1 0 0 1 1.993 -.117l.007 .117v1h6v-1a1 1 0 0 1 1 -1m3 8h-14v8.625c0 .705 .386 1.286 .883 1.366l.117 .009h12c.513 0 .936 -.53 .993 -1.215l.007 -.16zm-9 4a1 1 0 0 1 1 1v2a1 1 0 0 1 -1 1h-2a1 1 0 0 1 -1 -1v-2a1 1 0 0 1 1 -1z"></path></svg>';
        }

        return '<svg class="icon-filled" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20.117 7.625a1 1 0 0 0 -.564 .1l-4.553 2.275v4l4.553 2.275a1 1 0 0 0 1.447 -.892v-6.766a1 1 0 0 0 -.883 -.992z"></path><path d="M5 5c-1.645 0 -3 1.355 -3 3v8c0 1.645 1.355 3 3 3h8c1.645 0 3 -1.355 3 -3v-8c0 -1.645 -1.355 -3 -3 -3z"></path></svg>';
    }

    function renderSummary(items) {
        summaryRoot.classList.remove('is-loading');
        const legacyKeys = {
            Libraries: 'title', 'Total Items': 'total_items', 'Total Playback': 'total_playback',
            'Estimated Playback': 'estimated_playback', 'Total Plays': 'total_plays',
            'selected media libraries': 'selected_libraries', 'movies - episodes - songs - videos': 'item_types',
            'one or more libraries could not be counted': 'counts_partial', 'recorded by dashboard': 'recorded_by_dashboard',
            'playback history could not be read': 'history_read_error',
        };
        function summaryValue(item) {
            if (item.raw === null || item.value === 'Unavailable') return t('unavailable', 'Unavailable');
            if (item.duration || ['Total Playback', 'Estimated Playback'].includes(item.label)) {
                return duration(item.raw, item.value);
            }
            if (Number.isFinite(item.raw)) return number(item.raw);
            return countValue(null, item.value);
        }
        summaryRoot.innerHTML = (Array.isArray(items) ? items : []).map((item) => `
            <article class="library-summary-card">
                <span><i style="background: ${escapeAttr(item.color)}"></i>${escapeHtml(t(item.key ?? legacyKeys[item.label], item.label))}</span>
                <strong>${escapeHtml(summaryValue(item))}</strong>
                <small>${escapeHtml(t(item.subKey ?? legacyKeys[item.sub], item.sub))}</small>
            </article>
        `).join('');
    }

    function showSummaryError() {
        summaryRoot.classList.remove('is-loading');
        summaryRoot.querySelectorAll('.library-summary-card').forEach((card) => {
            card.classList.remove('is-loading');
            const value = card.querySelector('strong');
            const note = card.querySelector('small');
            if (value) value.textContent = t('not_available', 'N/A');
            if (note) note.textContent = t('could_not_load', 'Could not load');
        });
    }

    function stat(label, value) {
        return `
            <div>
                <dt>${escapeHtml(label)}</dt>
                <dd>${escapeHtml(value)}</dd>
            </div>
        `;
    }

    function itemLabel(library) {
        if (library.available === false) {
            return t('item_counts_unavailable', 'Item counts unavailable');
        }

        const kind = {
            tv: 'episodes',
            anime: 'episodes',
            music: 'songs',
            videos: 'videos',
            mixed: 'playable items',
        }[library.kind] || 'items';
        const units = { episodes: 'episode', songs: 'song', videos: 'video', 'playable items': 'playable item', items: 'item' };
        const count = rawCount(library.totalFilesRaw, library.totalFiles);
        if (count === null) return t('item_counts_unavailable', 'Item counts unavailable');
        const key = 'count_' + (kind === 'playable items' ? 'playable' : kind);
        return t(key, number(count) + ' ' + (count === 1 ? units[kind] : kind), { count });
    }

    function rawCount(raw, legacy) {
        if (Number.isSafeInteger(raw) && raw >= 0) return raw;
        if (typeof legacy !== 'string' || !/^\d+(?:,\d{3})*$/.test(legacy)) return null;
        const value = Number(legacy.replaceAll(',', ''));
        return Number.isSafeInteger(value) ? value : null;
    }

    function countValue(raw, fallback) {
        const count = rawCount(raw, fallback);
        return count === null ? (fallback === 'Unavailable' ? t('unavailable', fallback) : fallback) : number(count);
    }

    function duration(seconds, fallback) {
        if (!i18n) return fallback;
        if (!Number.isSafeInteger(seconds) || seconds < 0) {
            // Older caches formatted total playback before storing the summary.
            const legacy = typeof fallback === 'string' && /^(\d+(?:,\d{3})*)(y|mo|d|h|m)(?: (\d+)(mo|d|h|m))?$/.exec(fallback);
            if (!legacy) return fallback === '<1m' ? translate('playback.duration_under_minute', fallback) : fallback;
            const units = { y: 31104000, mo: 2592000, d: 86400, h: 3600, m: 60 };
            seconds = Number(legacy[1].replaceAll(',', '')) * units[legacy[2]]
                + (legacy[4] ? Number(legacy[3]) * units[legacy[4]] : 0);
        }
        if (seconds > 0 && seconds < 60) return translate('playback.duration_under_minute', fallback);
        const hours = Math.floor(seconds / 3600);
        const days = Math.floor(hours / 24);
        const months = Math.floor(days / 30);
        const years = Math.floor(months / 12);
        if (years) return t('duration_year_month', fallback, { years, months: months % 12 });
        if (months) return t('duration_month_day', fallback, { months, days: days % 30 });
        if (days) return t('duration_day_hour', fallback, { days, hours: hours % 24 });
        const minutes = Math.floor(seconds / 60) % 60;
        return hours
            ? translate('playback.duration_hours_minutes', fallback, { hours, minutes })
            : translate('playback.duration_minutes', fallback, { minutes });
    }

    function lastActivity(library, generatedAt) {
        const idle = rawCount(library.totalPlaysRaw, library.totalPlays) === 0;
        if (library.playbackAvailable === false) return t('history_unavailable_short', 'History unavailable');
        if (idle) return t('no_plays', 'No plays yet');
        const fallback = library.lastActivity;
        const now = Math.floor(Date.now() / 1000);
        const age = typeof fallback === 'string' && /^(\d+) (minute|hour|day)s? ago$/.exec(fallback);
        let seconds = Number.isFinite(library.lastPlayedAt) ? Math.max(0, now - library.lastPlayedAt) : null;
        if (seconds === null && age && Number.isFinite(generatedAt)) {
            const units = { minute: 60, hour: 3600, day: 86400 };
            const unit = units[age[2]];
            seconds = (Number(age[1]) + 0.5) * unit + Math.max(0, now - generatedAt);
        }
        if (seconds === null) return age ? t('elapsed_' + age[2] + 's', fallback, { count: Number(age[1]) }) : fallback;
        const unit = seconds < 3600 ? 'minutes' : (seconds < 86400 ? 'hours' : 'days');
        const units = { minutes: 60, hours: 3600, days: 86400 };
        const label = t('elapsed_' + unit, fallback, { count: Math.max(1, Math.floor(seconds / units[unit])) });
        return Number.isFinite(library.lastPlayedAt) || label === fallback ? label : '≈ ' + label;
    }

    function historyUrl(libraryName) {
        const name = String(libraryName ?? '');
        if (!name || name !== name.trim()) return '';
        const base = String(root.dataset.historyUrl || '/history').trim() || '/history';
        const separator = base.includes('?') ? '&' : '?';
        return base + separator + 'library=' + encodeURIComponent(name) + '&range=all';
    }

    function historyLink(name) {
        const url = historyUrl(name);
        if (!url) return '';
        return `<a class="library-history-link" href="${escapeAttr(url)}" aria-label="${escapeAttr(t('view_history_for', 'View History for ' + name, { library: name }))}">
            <span>${escapeHtml(t('view_history', 'View History'))}</span>
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6l-6 6"></path></svg>
        </a>`;
    }

    function renderOtherLibraries(groups) {
        const section = document.querySelector('[data-other-libraries]');
        if (!section || !Array.isArray(groups) || !groups.length) return;
        section.querySelector('ul').innerHTML = groups.map(group => {
            const count = group.totalPlaysRaw;
            const name = group.name?.trim() ? group.name : translate('artwork.unknown_library', 'Unknown library');
            const plays = translate('history.play_count', number(count) + (count === 1 ? ' play' : ' plays'), { count });
            const label = group.playbackEstimated
                ? translate('history.estimated_watch_time', 'Estimated watch time')
                : translate('history.watch_time', 'Watch time');
            const seconds = group.playbackRaw;
            const time = duration(seconds, seconds > 0 && seconds < 60 ? '<1m' : Math.floor(seconds / 60) + 'm');
            return `<li>
                <div>
                    <strong>${escapeHtml(name)}</strong>
                    <span>${escapeHtml(plays)} · ${escapeHtml(label)} ${escapeHtml(time)}</span>
                </div>
                ${historyLink(group.name)}
            </li>`;
        }).join('');
        section.hidden = false;
    }

    function renderShare(value, total, byTime, estimated) {
        if (!Number.isFinite(value) || total <= 0) return '';
        const percent = Math.min(100, 100 * value / total);
        const tiny = percent > 0 && percent < 1;
        const rounded = tiny ? 1 : Math.round(percent);
        const formatted = (tiny ? '<' : '') + (i18n?.percent?.(rounded) ?? rounded + '%');
        const label = byTime
            ? t('share_of_time', formatted + ' of server watch time', { percent: formatted })
            : t('share_of_plays', formatted + ' of server plays', { percent: formatted });
        const estimate = byTime && estimated
            ? `<span aria-hidden="true">≈ </span><span class="visually-hidden">${escapeHtml(translate('history.estimated_watch_time', 'Estimated watch time'))} </span>`
            : '';
        return `<div class="library-share-insight">
            <div class="library-share-head">${estimate}${escapeHtml(label)}</div>
            <span class="library-share-track" aria-hidden="true"><i style="width: ${percent}%"></i></span>
        </div>`;
    }

    function renderLibrary(library, generatedAt, totals, byTime) {
        const breakdown = Array.isArray(library.breakdown) ? library.breakdown : [];
        const unavailable = library.available === false;
        const playbackUnavailable = library.playbackAvailable === false;
        const playsCount = rawCount(library.totalPlaysRaw, library.totalPlays) ?? 0;
        const idle = playsCount === 0;
        const active = !playbackUnavailable && !idle;
        const link = active ? historyLink(library.originalName ?? library.name) : '';
        const type = { tv: 'tv', anime: 'anime', movies: 'movies', music: 'music', videos: 'videos', standup: 'standup', events: 'events', mixed: 'library' }[library.kind];
        const unavailableValue = t('unavailable', 'Unavailable');
        const lastTitle = library.lastTitleDefault ? translate('playback.unknown_title', 'Unknown title') : library.lastPlayed;
        const lastUser = library.lastUserDefault ? t('unknown_user', 'Unknown user') : library.lastUser;

        return `
            <article class="library-card${unavailable ? ' is-unavailable' : ''}${playbackUnavailable ? ' is-playback-unavailable' : ''}" style="--library-accent: ${escapeAttr(library.accent)}; --library-chip-bg: ${escapeAttr(library.chipBg)}; --library-chip-border: ${escapeAttr(library.chipBorder)};">
                <div class="library-banner">
                    <span class="library-banner-art" style="background-image: ${escapeAttr(library.banner)}"></span>
                    <span class="library-banner-overlay"></span>
                    <span class="library-type-chip">${icon(library)}${escapeHtml(t(type, library.type))}</span>
                    <div class="library-title-block">
                        <span class="library-glyph">${escapeHtml(library.glyph)}</span>
                        <div>
                            <h2 class="library-title">${escapeHtml(library.originalName ?? library.name)}</h2>
                            <p>${escapeHtml(itemLabel(library))}</p>
                        </div>
                    </div>
                </div>

                <div class="library-body">
                    ${unavailable || playbackUnavailable ? `
                        <div class="library-unavailable-note">
                            <strong>${escapeHtml(unavailable ? t('live_counts_unavailable', 'Live item counts are unavailable.') : t('history_unavailable', 'Playback history is unavailable.'))}</strong>
                            <span>${escapeHtml(playbackUnavailable && unavailable ? t('history_also_unavailable', 'Playback history is also unavailable.') : (playbackUnavailable ? t('counts_still_shown', 'Live item counts are still shown below.') : t('recorded_stats_shown', 'Recorded playback stats are shown below.')))}</span>
                        </div>
                    ` : ''}

                    <dl class="library-stat-grid">
                        ${stat(library.kind === 'mixed' ? t('playable_items', 'Playable Items') : t('total_items', 'Total Items'), unavailable ? unavailableValue : countValue(library.totalFilesRaw, library.totalFiles))}
                        ${stat(playbackUnavailable ? t('plays_unavailable', 'Total Plays Unavailable') : t('total_plays', 'Total Plays'), playbackUnavailable ? unavailableValue : countValue(library.totalPlaysRaw, library.totalPlays))}
                        ${stat(playbackUnavailable ? t('playback_unavailable', 'Playback Unavailable') : (library.playbackEstimated ? t('estimated_playback', 'Estimated Playback') : t('total_playback', 'Total Playback')), playbackUnavailable ? unavailableValue : duration(library.playbackRaw, library.playback))}
                        ${stat(t('last_activity', 'Last Activity'), lastActivity(library, generatedAt))}
                    </dl>

                    ${active ? `<div class="library-last-played">
                        <span>${escapeHtml(t('last_played', 'Last Played'))}</span>
                        <strong>${escapeHtml(lastTitle)}</strong>
                        <small>${escapeHtml(lastUser)}</small>
                    </div>` : ''}

                    ${active ? renderShare(byTime ? library.playbackRaw : playsCount, byTime ? totals.time : totals.plays, byTime, totals.estimated) : ''}

                    ${active && library.hasUnconfirmedLibrary
                        ? `<p class="library-name-note">${escapeHtml(t('unconfirmed_name', 'Some plays use an unconfirmed library name from History.'))}</p>`
                        : ''}

                    ${breakdown.length ? `<div class="library-breakdown">
                        ${breakdown.map(renderBreakdown).join('')}
                    </div>` : ''}

                    ${link ? `<div class="library-card-actions">${link}</div>` : ''}
                </div>
            </article>
        `;
    }

    function renderBreakdown(item) {
        const key = item.key ?? item.label?.toLowerCase();
        const count = rawCount(item.raw, item.value);
        const safeColor = escapeAttr(item.color);
        const label = t(key, item.label);
        const phrase = count === null ? null : t('count_' + key, null, { count });
        if (phrase) return `<span style="color: ${safeColor}">${escapeHtml(phrase)}</span>`;
        return `<span><strong style="color: ${safeColor}">${escapeHtml(countValue(item.raw, item.value))}</strong>${escapeHtml(label)}</span>`;
    }

    function renderLibraries(libraries, generatedAt, summary) {
        gridRoot.classList.remove('is-loading');

        if (!Array.isArray(libraries) || libraries.length === 0) {
            gridRoot.innerHTML = `
                <article class="library-empty-state">
                    <strong>${escapeHtml(t('empty_title', 'No matching Jellyfin libraries found.'))}</strong>
                    <span>${escapeHtml(t('empty_help', 'Jellyfin did not return any media libraries for this connection.'))}</span>
                </article>
            `;
            return;
        }

        const items = Array.isArray(summary) ? summary : [];
        const plays = items.find(item => item.key === 'total_plays');
        const time = items.find(item => item.key === 'total_playback' || item.key === 'estimated_playback');
        const totals = {
            plays: plays ? (plays.raw ?? 0) : libraries.reduce((sum, lib) =>
                sum + (lib.playbackAvailable === false ? 0 : rawCount(lib.totalPlaysRaw, lib.totalPlays) ?? 0), 0),
            time: time?.raw ?? 0,
            estimated: time?.key === 'estimated_playback',
        };
        function render(metric) {
            gridRoot.innerHTML = libraries.map(library => renderLibrary(library, generatedAt, totals, metric === 'time')).join('');
        }
        if (window.JellydashPlaybackMetric && totals.time > 0 && totals.plays > 0
            && libraries.some(lib => lib.playbackAvailable !== false && lib.totalPlaysRaw > 0)) {
            window.JellydashPlaybackMetric.init(render);
        } else {
            render('plays');
        }
    }

    function setStatus(text, state = 'ok') {
        status.classList.toggle('is-error', state === 'error');
        status.classList.toggle('is-warning', state === 'warning');
        status.innerHTML = '<i></i>' + escapeHtml(text);
    }

    async function loadLibraries() {
        const response = await boundedFetch(root.dataset.apiUrl || '/api/libraries.php');

        if (!response.ok) {
            const error = new Error('Libraries request failed with HTTP ' + response.status);
            error.status = response.status;
            throw error;
        }

        const payload = await response.json();
        renderSummary(payload.summary);
        renderLibraries(payload.libraries, payload.generated_at, payload.summary);
        renderOtherLibraries(payload.otherLibraries);
        const state = payload.partial || payload.stale ? 'warning' : 'ok';
        const fallback = payload.refreshedLabel || (payload.cached ? 'Cached library stats' : 'Live from Jellyfin');
        const legacyStatus = {
            'Live from Jellyfin': 'live', 'Jellyfin unavailable': 'jellyfin_unavailable',
            'Some library details unavailable': 'partial', 'Playback history unavailable': 'history_unavailable_short',
            'Showing cached library stats': 'showing_cached', 'Showing cached stats after an incomplete refresh': 'cached_incomplete',
            'Showing cached stats while refresh waits to retry': 'cached_retrying', 'Cached library stats': 'cached',
        }[fallback];
        setStatus(t(payload.refreshStatus ?? legacyStatus, fallback), state);
    }

    loadLibraries().catch(error => {
        const expired = error?.status === 401 || error?.status === 403;
        const message = expired ? translate('shell.server_session_expired', 'Session expired. Sign in again.') : t('load_error', 'Could not load library stats');
        setStatus(message, 'error');
        showSummaryError();
        gridRoot.classList.remove('is-loading');
        gridRoot.innerHTML = `
            <article class="library-empty-state">
                <strong>${escapeHtml(expired ? message : t('load_error_title', 'Could not load Jellyfin libraries.'))}</strong>
                <span>${escapeHtml(expired ? '' : t('load_error_help', 'Try refreshing once Jellyfin responds again.'))}</span>
            </article>
        `;
    });
}());
