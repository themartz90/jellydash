(function () {
    const root = document.querySelector('[data-now-playing-root]');
    const multiView = root?.hasAttribute?.('data-multi-now-playing') === true;
    const label = document.querySelector('[data-live-label]');
    const dot = document.querySelector('[data-live-dot]');
    const i18n = window.JellydashI18n;
    const t = (key, fallback, params = {}) => i18n?.t('playback.' + key, params) ?? fallback;
    const number = value => i18n?.number(value) ?? String(value);
    let hasLoaded = false;
    let refreshInFlight = false;
    let authExpired = false;
    let authRendered = false;
    let pageSuspended = false;
    let resumePending = false;
    let activeController = null;
    let requestSequence = 0;
    let latestAppliedSequence = 0;
    let openDiagnosticsId = null;
    let lastSuccessfulRefresh = null;
    const liveProgress = new Map();

    if (!root || !label || !dot) {
        return;
    }

    function formatSeconds(totalSeconds) {
        const safe = Math.max(0, Math.floor(Number(totalSeconds) || 0));
        const hours = Math.floor(safe / 3600);
        const minutes = Math.floor((safe % 3600) / 60);
        const seconds = safe % 60;
        const pad = (value) => String(value).padStart(2, '0');
        return hours > 0 ? `${hours}:${pad(minutes)}:${pad(seconds)}` : `${minutes}:${pad(seconds)}`;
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

    function methodBadge(stream) {
        const isTranscode = Boolean(stream.isTranscode);
        return `
            <span class="method-badge ${isTranscode ? 'is-transcode' : 'is-direct'}">
                <i></i>
                <span>${escapeHtml(stream.methodLabel || (isTranscode ? t('transcoding', 'Transcoding') : t('direct_play', 'Direct Play')))}</span>
            </span>
        `;
    }

    function progress(stream, large) {
        const endsMarkup = stream.endsAt
            ? `<span class="progress-ends" data-progress-ends>${escapeHtml(stream.endsAt)}</span>`
            : '';
        return `
            <div class="progress-block ${large ? 'is-large' : ''}">
                <div class="progress-track"><span data-progress-fill style="width: ${escapeAttr(stream.progressPct || '0%')}"></span></div>
                <div class="progress-labels">
                    <span data-progress-time>${escapeHtml(stream.timeLabel || ('0:00 / ' + t('unknown', 'Unknown')))}</span>
                    <span class="progress-remaining-group">
                        <span data-progress-remaining>${escapeHtml(stream.remaining || t('unknown_remaining', 'Remaining time unknown'))}</span>
                        ${endsMarkup}
                    </span>
                </div>
            </div>
        `;
    }

    function watcher(stream, large) {
        const avatarUrl = stream.avatarUrl || '';
        const avatarClass = 'watcher-avatar' + (large ? ' is-large' : '');
        const img = avatarUrl
            ? `<img class="watcher-avatar-image" data-avatar-img src="${escapeAttr(avatarUrl)}" alt="">`
            : '';

        return `
            <div class="watcher-row ${large ? 'is-large' : ''}">
                <span class="${avatarClass}" style="background: ${escapeAttr(stream.avatarBg || '')}">${escapeHtml(stream.initials || 'U')}${img}</span>
                <span>
                    <strong>${escapeHtml(stream.user || t('unknown_user', 'Unknown user'))}</strong>
                    <small>${escapeHtml(stream.deviceLine || '')}</small>
                </span>
            </div>
        `;
    }

    function transcodeDetails(stream) {
        const bitrate = stream.bitrateLabel
            ? `<strong class="stream-detail-rate">${escapeHtml(stream.bitrateLabel)}</strong>`
            : '';
        const output = stream.outputMediaLabel || t('output_unknown', 'Output unknown');
        const reasonCount = Array.isArray(stream.transcodeReasons) ? stream.transcodeReasons.length : 0;
        const reasonLabel = t('reason_count', reasonCount + (reasonCount === 1 ? ' reason' : ' reasons'), { count: reasonCount });

        return `
            <div class="stream-details stream-overlay-summary" aria-label="${escapeAttr(t('transcode_summary', 'Transcode summary'))}">
                ${bitrate}
                <span class="stream-overlay-output"><small>${escapeHtml(t('output', 'Output'))}</small>${escapeHtml(output)}</span>
                <button class="stream-diagnostics-open" type="button" data-diagnostics-open aria-expanded="false" aria-controls="${escapeAttr(stream.diagnosticsId || '')}">
                    ${escapeHtml(reasonLabel)}
                    <svg class="icon-filled" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M7 6l-.112 .006a1 1 0 0 0-.669 1.619l3.501 4.375l-3.5 4.375a1 1 0 0 0 .78 1.625h6a1 1 0 0 0 .78-.375l4-5a1 1 0 0 0 0-1.25l-4-5a1 1 0 0 0-.78-.375h-6z"></path></svg>
                </button>
            </div>
        `;
    }

    function transcodeDiagnostics(stream) {
        if (!stream.isTranscode) {
            return '';
        }

        const reasons = Array.isArray(stream.transcodeReasons) ? stream.transcodeReasons : [];
        const reasonMarkup = reasons.length > 0
            ? `
                <div class="stream-diagnostics-reasons">
                    <span class="stream-diagnostics-section-label">${escapeHtml(t('why_converted', 'Why Jellyfin converted it'))}</span>
                    <div class="stream-diagnostics-reason-list">
                        ${reasons.map((reason) => `<span class="stream-diagnostics-reason"><i></i>${escapeHtml(reason)}</span>`).join('')}
                    </div>
                </div>
            `
            : '';
        const bitrate = stream.bitrateLabel
            ? `<span>${escapeHtml(t('output_bitrate', 'Output bitrate'))} <strong>${escapeHtml(stream.bitrateLabel)}</strong></span>`
            : '';
        const viewer = [stream.user, stream.device].filter(Boolean).map(escapeHtml).join(' · ');
        const title = stream.title || t('unknown_title', 'Unknown title');
        const progressLabel = stream.transcodeProgressLabel
            || (typeof stream.transcodeProgressPct === 'number' ? `${number(stream.transcodeProgressPct)}%` : '');
        const fpsLabel = stream.transcodeFpsLabel
            || (typeof stream.transcodeFps === 'number' && stream.transcodeFps > 0 ? `${number(stream.transcodeFps)} fps` : '');
        const metrics = [];
        if (progressLabel) {
            metrics.push(`<span class="stream-diagnostics-metric"><small>${escapeHtml(t('transcode_progress', 'Transcoded'))}</small><strong>${escapeHtml(progressLabel)}</strong></span>`);
        }
        if (fpsLabel) {
            metrics.push(`<span class="stream-diagnostics-metric"><small>${escapeHtml(t('transcode_speed', 'Speed'))}</small><strong>${escapeHtml(fpsLabel)}</strong></span>`);
        }
        if (stream.transcodeHwAccel) {
            metrics.push(`<span class="stream-diagnostics-metric"><small>${escapeHtml(t('transcode_hw', 'Hardware'))}</small><strong>${escapeHtml(stream.transcodeHwAccel)}</strong></span>`);
        }
        if (stream.transcodeThrottled) {
            metrics.push(`<span class="stream-diagnostics-pill is-throttled">${escapeHtml(t('transcode_throttled', 'Throttled'))}</span>`);
        }
        if (stream.subtitleTrack) {
            const burnIn = stream.subtitleBurnIn
                ? `<em class="stream-diagnostics-pill is-burn-in">${escapeHtml(t('subtitle_burn_in', 'Burn-in'))}</em>`
                : '';
            metrics.push(`<span class="stream-diagnostics-metric is-subtitle"><small>${escapeHtml(t('subtitles', 'Subtitles'))}</small><strong>${escapeHtml(stream.subtitleTrack)}</strong>${burnIn}</span>`);
        }
        const metricsMarkup = metrics.length > 0
            ? `<div class="stream-diagnostics-metrics">${metrics.join('')}</div>`
            : '';

        return `
            <section class="stream-diagnostics-overlay" id="${escapeAttr(stream.diagnosticsId || '')}" data-diagnostics-overlay aria-hidden="true" aria-label="${escapeAttr(t('transcode_details_for', 'Transcode details for ' + title, { title }))}" inert>
                <header class="stream-diagnostics-header">
                    <span class="stream-diagnostics-heading"><small>${escapeHtml(stream.methodLabel || t('transcoding', 'Transcoding'))}</small><strong>${escapeHtml(title)}</strong></span>
                    <button class="stream-diagnostics-close" type="button" data-diagnostics-close aria-label="${escapeAttr(t('close_transcode', 'Close transcode details'))}">
                        <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M6 6l12 12M18 6l-12 12"></path></svg>
                    </button>
                </header>
                <div class="stream-diagnostics-route">
                    <span class="stream-diagnostics-endpoint"><small>${escapeHtml(t('source', 'Source'))}</small><strong>${escapeHtml(stream.sourceMediaLabel || t('source_unknown', 'Source unknown'))}</strong></span>
                    <span class="stream-transcode-marker" aria-hidden="true">
                        <svg class="stream-transcode-icon icon-filled" viewBox="0 0 24 24" focusable="false"><path d="M7 6l-.112 .006a1 1 0 0 0-.669 1.619l3.501 4.375l-3.5 4.375a1 1 0 0 0 .78 1.625h6a1 1 0 0 0 .78-.375l4-5a1 1 0 0 0 0-1.25l-4-5a1 1 0 0 0-.78-.375h-6z"></path></svg>
                    </span>
                    <span class="stream-diagnostics-endpoint is-output"><small>${escapeHtml(t('output', 'Output'))}</small><strong>${escapeHtml(stream.outputMediaLabel || t('output_unknown', 'Output unknown'))}</strong></span>
                </div>
                ${metricsMarkup}
                ${reasonMarkup}
                <footer class="stream-diagnostics-footer">${bitrate}<span>${viewer}</span></footer>
            </section>
        `;
    }

    function streamDetails(stream) {
        if (stream.isTranscode) {
            return transcodeDetails(stream);
        }

        const details = [];

        if (stream.bitrateLabel) {
            details.push(`<strong class="stream-detail-rate">${escapeHtml(stream.bitrateLabel)}</strong>`);
        }
        if (stream.videoPath) {
            details.push(`<span class="stream-detail"><small>${escapeHtml(t('video', 'Video'))}</small>${escapeHtml(stream.videoPath)}</span>`);
        }
        if (stream.audioPath) {
            details.push(`<span class="stream-detail"><small>${escapeHtml(t('audio', 'Audio'))}</small>${escapeHtml(stream.audioPath)}</span>`);
        }
        if (stream.subtitleTrack) {
            details.push(`<span class="stream-detail"><small>${escapeHtml(t('subtitles', 'Subtitles'))}</small>${escapeHtml(stream.subtitleTrack)}</span>`);
        }
        if (stream.containerPath) {
            details.push(`<span class="stream-detail"><small>${escapeHtml(t('output', 'Output'))}</small>${escapeHtml(stream.containerPath)}</span>`);
        }
        return details.length > 0
            ? `<div class="stream-details" aria-label="${escapeAttr(t('playback_details', 'Playback details'))}">${details.join('')}</div>`
            : '';
    }

    function safeJellyfinUrl(value) {
        try {
            const url = new URL(String(value ?? ''));
            if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || !url.hash.startsWith('#/details?')) return '';
            return url.href;
        } catch (_) {
            return '';
        }
    }

    function sessionControls(stream) {
        if (root.dataset?.sessionControls !== '1') {
            return '';
        }
        const canRemote = Boolean(stream.supportsRemoteControl);
        const canMessage = Boolean(stream.supportsMessage);
        if (!canRemote && !canMessage) {
            return '';
        }
        const rawSessionId = String(stream.rawSessionId || stream.id || '');
        if (!rawSessionId) {
            return '';
        }
        const serverId = String(stream.controlServerId ?? root.dataset?.serverId ?? '');
        const buttons = [];
        if (canRemote) {
            const action = stream.isPaused ? 'unpause' : 'pause';
            const labelText = stream.isPaused ? t('control_resume', 'Resume') : t('control_pause', 'Pause');
            buttons.push(`<button class="stream-control-btn" type="button" data-session-action="${action}">${escapeHtml(labelText)}</button>`);
        }
        if (canMessage) {
            buttons.push(`<button class="stream-control-btn" type="button" data-session-action="message">${escapeHtml(t('control_message', 'Message'))}</button>`);
        }
        if (canRemote) {
            buttons.push(`<button class="stream-control-btn is-danger" type="button" data-session-action="stop">${escapeHtml(t('control_stop', 'Stop'))}</button>`);
        }
        return `
            <div class="stream-controls" role="group" aria-label="${escapeAttr(t('control_actions_label', 'Session controls'))}"
                data-stream-controls
                data-control-session-id="${escapeAttr(rawSessionId)}"
                data-control-server-id="${escapeAttr(serverId)}"
                data-control-item-id="${escapeAttr(stream.itemId || '')}"
                data-control-user="${escapeAttr(stream.user || '')}"
                data-control-title="${escapeAttr(stream.title || '')}"
                data-control-device="${escapeAttr(stream.device || '')}">
                ${buttons.join('')}
            </div>
        `;
    }

    function card(stream) {
        stream = { ...stream, ...stream.display };
        const itemUrl = safeJellyfinUrl(stream.jellyfinUrl);
        const title = stream.title || t('unknown_title', 'Unknown title');
        const titleHtml = itemUrl ? `<a class="stream-title-link" href="${escapeAttr(itemUrl)}" target="_blank" rel="noopener noreferrer" title="${escapeAttr(t('open_jellyfin', 'Open ' + title + ' in Jellyfin', {title}))}">${escapeHtml(title)}</a>` : escapeHtml(title);
        const status = stream.isPaused ? t('status_paused', 'Paused')
            : (stream.isLive ? t('status_live', 'Live') : t('status_playing', 'Now Playing'));
        return `
            <article class="stream-card" data-stream-id="${escapeAttr(stream.id || '')}">
                <div class="stream-backdrop" style="background-image: ${escapeAttr(stream.backdrop || '')}"></div>
                <div class="stream-card-overlay"></div>
                <div class="stream-watermark">${escapeHtml(stream.initials || '')}</div>

                <div class="stream-card-content">
                    <div class="stream-card-top">
                        <span class="now-pill ${stream.isPaused ? 'is-paused' : ''} ${stream.isLive && !stream.isPaused ? 'is-live-tv' : ''}" data-stream-status><i></i>${escapeHtml(status)}</span>
                        <div class="playback-stack">
                            ${methodBadge(stream)}
                            <span class="quality-chip">${escapeHtml(stream.quality || '')}</span>
                            ${stream.networkType === 'lan' || stream.networkType === 'remote' ? `<span class="network-chip is-${stream.networkType}">${escapeHtml(t('network_' + stream.networkType, stream.networkType === 'lan' ? 'LAN' : 'Remote'))}</span>` : ''}
                        </div>
                    </div>

                    <div class="stream-card-spacer"></div>

                    <div>
                        <div class="kind-label">${escapeHtml(stream.kindLabel || '')}</div>
                        <h3>${titleHtml}</h3>
                        <p>${escapeHtml(stream.subtitle || '')}</p>
                    </div>

                    ${watcher(stream, false)}
                    ${streamDetails(stream)}
                    ${progress(stream, false)}
                    ${sessionControls(stream)}
                    ${transcodeDiagnostics(stream)}
                </div>
            </article>
        `;
    }

    function emptyState() {
        return `
            <div class="empty-state">
                <div class="empty-orbit" aria-hidden="true">
                    <span></span>
                    <svg class="icon-filled" viewBox="0 0 24 24" role="img" focusable="false">
                        <path d="M6 4v16a1 1 0 0 0 1.524 .852l13 -8a1 1 0 0 0 0 -1.704l-13 -8a1 1 0 0 0 -1.524 .852z"></path>
                    </svg>
                </div>
                <h2>${escapeHtml(t('empty_title', 'All quiet on the server'))}</h2>
                <p>${escapeHtml(t('empty_description', 'No active playback right now. New streams appear here automatically.'))}</p>
                <small><span class="status-dot"></span>${escapeHtml(t('checking_sessions', 'Checking for sessions...'))}</small>
            </div>
        `;
    }

    function errorState() {
        return `
            <div class="empty-state">
                <div class="empty-orbit" aria-hidden="true">
                    <span></span>
                    <svg class="icon-filled" viewBox="0 0 24 24" role="img" focusable="false">
                        <path d="M12 1.67c.955 0 1.845 .467 2.39 1.247l.105 .16l8.114 13.548a2.914 2.914 0 0 1 -2.307 4.363l-.195 .008h-16.225a2.914 2.914 0 0 1 -2.582 -4.2l.099 -.185l8.11 -13.538a2.914 2.914 0 0 1 2.491 -1.403zm.01 13.33l-.127 .007a1 1 0 0 0 0 1.986l.117 .007l.127 -.007a1 1 0 0 0 0 -1.986l-.117 -.007zm-.01 -7a1 1 0 0 0 -.993 .883l-.007 .117v4l.007 .117a1 1 0 0 0 1.986 0l.007 -.117v-4l-.007 -.117a1 1 0 0 0 -.993 -.883z"></path>
                    </svg>
                </div>
                <h2>${escapeHtml(t('load_error', 'Could not load sessions'))}</h2>
                <p>${escapeHtml(t('load_error_description', 'Jellyfin did not answer this request. Jellydash will keep trying automatically.'))}</p>
                <small><span class="status-dot"></span>${escapeHtml(t('waiting_jellyfin', 'waiting for Jellyfin...'))}</small>
            </div>
        `;
    }

    function createCard(stream) {
        const template = document.createElement('template');
        template.innerHTML = card(stream).trim();
        return template.content.firstElementChild;
    }

    function updateProtectedCard(existing, replacement) {
        function updateNode(current, next) {
            if (current.nodeType !== next.nodeType || current.tagName !== next.tagName) {
                current.replaceWith(next);
                return;
            }
            if (current.nodeType !== 1) {
                if (current.nodeValue !== next.nodeValue) {
                    current.nodeValue = next.nodeValue;
                }
                return;
            }

            const interactionAttributes = current.hasAttribute('data-diagnostics-overlay')
                ? ['aria-hidden', 'inert']
                : (current.hasAttribute('data-diagnostics-open')
                    ? ['aria-expanded', 'disabled']
                    : (current.hasAttribute('data-session-action') && current.hasAttribute('data-control-busy')
                        ? ['disabled', 'data-control-busy']
                        : []));
            if (current.hasAttribute('data-avatar-img') && next.hasAttribute('data-avatar-img')) {
                interactionAttributes.push('data-avatar-bound');
            }
            if (current.classList.contains('watcher-avatar') && next.classList.contains('watcher-avatar')) {
                const currentImage = current.querySelector('[data-avatar-img]');
                const nextImage = next.querySelector('[data-avatar-img]');
                // Keep the loaded state only while the same avatar is retained.
                next.classList.toggle('has-image', Boolean(currentImage && nextImage
                    && currentImage.getAttribute('src') === nextImage.getAttribute('src')
                    && current.classList.contains('has-image')));
            }
            Array.from(current.attributes).forEach(({ name }) => {
                if (!interactionAttributes.includes(name) && !next.hasAttribute(name)) {
                    current.removeAttribute(name);
                }
            });
            Array.from(next.attributes).forEach(({ name, value }) => {
                if (!interactionAttributes.includes(name) && current.getAttribute(name) !== value) {
                    current.setAttribute(name, value);
                }
            });
            updateChildren(current, next);
        }

        function updateChildren(current, next) {
            const currentChildren = Array.from(current.childNodes);
            const nextChildren = Array.from(next.childNodes);
            const available = new Set(currentChildren);
            nextChildren.forEach((child, index) => {
                const match = currentChildren.find((candidate) => available.has(candidate)
                    && candidate.nodeType === child.nodeType
                    && candidate.tagName === child.tagName
                    && (candidate.nodeType !== 1
                        || candidate.getAttribute('class')?.split(' ')[0] === child.getAttribute('class')?.split(' ')[0]));
                const node = match || child;
                if (match) {
                    available.delete(match);
                    updateNode(match, child);
                }
                if (current.childNodes[index] !== node) {
                    const focused = document.activeElement;
                    current.insertBefore(node, current.childNodes[index] || null);
                    if (focused && node.contains(focused)) {
                        focused.focus();
                    }
                }
            });
            available.forEach((child) => child.remove());
        }

        updateChildren(existing, replacement);
    }

    function focusAfterRemoval() {
        const candidates = [
            ...root.querySelectorAll('[data-diagnostics-open]'),
            document.querySelector('[data-nav-toggle]'),
            document.querySelector('.dashboard-nav a'),
        ];
        const fallback = candidates.find((element) => element && !element.disabled
            && !element.closest?.('[inert]') && !element.closest?.('[hidden]')
            && (typeof element.getClientRects !== 'function' || element.getClientRects().length > 0));
        if (fallback && typeof fallback.focus === 'function') {
            fallback.focus();
        }
    }

    function trackStreamProgress(cardElement, stream) {
        const key = String(stream?.id || cardElement?.dataset?.streamId || '');
        if (!key) {
            return;
        }
        const runtimeSec = Number(stream?.runtimeSec || 0);
        if (!cardElement || !stream || stream.isPaused || stream.isLive || !(runtimeSec > 0)) {
            liveProgress.delete(key);
            return;
        }
        const positionSec = Math.max(0, Number(stream.watchedSec || 0));
        const rate = Number(stream.playbackRate) > 0 ? Number(stream.playbackRate) : 1;
        liveProgress.set(key, {
            card: cardElement,
            positionSec,
            runtimeSec,
            rate,
            fetchedAt: Date.now(),
        });
    }

    function tickProgress() {
        if (document.hidden || pageSuspended || root.classList.contains('is-stale') || liveProgress.size === 0) {
            return;
        }
        const now = Date.now();
        liveProgress.forEach((entry, key) => {
            if (!entry.card || entry.card.isConnected === false) {
                liveProgress.delete(key);
                return;
            }
            const elapsedSec = Math.min(15, Math.max(0, (now - entry.fetchedAt) / 1000)) * entry.rate;
            const currentSec = Math.min(entry.runtimeSec, Math.floor(entry.positionSec + elapsedSec));
            const pct = Math.min(100, Math.max(0, (currentSec / entry.runtimeSec) * 100));
            const fill = entry.card.querySelector?.('[data-progress-fill]');
            if (fill && fill.style) {
                fill.style.width = pct.toFixed(2) + '%';
            }
            const timeEl = entry.card.querySelector?.('[data-progress-time]');
            if (timeEl) {
                timeEl.textContent = `${formatSeconds(currentSec)} / ${formatSeconds(entry.runtimeSec)}`;
            }
            const remainingEl = entry.card.querySelector?.('[data-progress-remaining]');
            if (remainingEl) {
                const remainingMinutes = Math.ceil(Math.max(0, entry.runtimeSec - currentSec) / 60);
                remainingEl.textContent = t('minutes_left', remainingMinutes + ' min left', { count: remainingMinutes });
            }
        });
    }

    function reconcileStreams(streams) {
        let grid = root.querySelector('.stream-grid');
        if (!grid) {
            root.innerHTML = '<div class="stream-grid"></div>';
            grid = root.querySelector('.stream-grid');
        }

        const existingCards = new Map(Array.from(grid.querySelectorAll('[data-stream-id]'))
            .map((element) => [element.dataset.streamId, element]));
        const activeElement = document.activeElement;
        let needsFocusFallback = false;

        streams.forEach((stream, index) => {
            const key = String(stream.id || '');
            const replacement = createCard(stream);
            const existing = existingCards.get(key);
            if (!existing) {
                grid.insertBefore(replacement, grid.children[index] || null);
                trackStreamProgress(replacement, stream);
                return;
            }

            const containedFocus = activeElement && existing.contains(activeElement);
            updateProtectedCard(existing, replacement);
            trackStreamProgress(existing, stream);
            if (grid.children[index] !== existing) {
                grid.insertBefore(existing, grid.children[index] || null);
                if (activeElement && existing.contains(activeElement)) {
                    activeElement.focus();
                }
            }
            if (containedFocus && !existing.contains(activeElement)) {
                needsFocusFallback = true;
            }
            existingCards.delete(key);
        });

        existingCards.forEach((element, key) => {
            const containedFocus = activeElement && element.contains(activeElement);
            liveProgress.delete(key);
            element.remove();
            if (containedFocus) {
                needsFocusFallback = true;
            }
        });
        if (needsFocusFallback) {
            focusAfterRemoval();
        }
    }

    function renderStreams(payload) {
        const streams = Array.isArray(payload.streams) ? payload.streams : [];
        root.classList.toggle('has-streams', streams.length > 0);

        if (streams.length === 0) {
            const containedFocus = document.activeElement && root.contains(document.activeElement);
            openDiagnosticsId = null;
            liveProgress.clear();
            root.innerHTML = emptyState();
            if (containedFocus) {
                focusAfterRemoval();
            }
            return;
        }

        reconcileStreams(streams);

        if (openDiagnosticsId !== null) {
            const openCard = Array.from(root.querySelectorAll('[data-stream-id]'))
                .find((candidate) => candidate.dataset.streamId === openDiagnosticsId);

            if (openCard) {
                setDiagnosticsOpen(openCard, true, false);
            } else {
                openDiagnosticsId = null;
            }
        }
    }

    function setDiagnosticsOpen(cardElement, open, moveFocus = true) {
        const trigger = cardElement.querySelector('[data-diagnostics-open]');
        const overlay = cardElement.querySelector('[data-diagnostics-overlay]');
        const close = cardElement.querySelector('[data-diagnostics-close]');

        if (!trigger || !overlay || !close) {
            cardElement.classList.remove('is-diagnostics-open');
            openDiagnosticsId = null;
            return;
        }

        if (open) {
            root.querySelectorAll('.stream-card.is-diagnostics-open').forEach((openCard) => {
                if (openCard !== cardElement) {
                    setDiagnosticsOpen(openCard, false, false);
                }
            });
        }

        cardElement.classList.toggle('is-diagnostics-open', open);
        trigger.setAttribute('aria-expanded', String(open));
        trigger.disabled = open;
        overlay.setAttribute('aria-hidden', String(!open));
        if (open) {
            overlay.inert = false;
        }
        openDiagnosticsId = open ? (cardElement.dataset.streamId || null) : null;

        if (moveFocus) {
            (open ? close : trigger).focus();
        }
        overlay.inert = !open;
    }

    function setText(selector, value) {
        const element = document.querySelector(selector);
        if (element) {
            element.textContent = String(value);
            if (selector === '[data-nav-count]') {
                element.classList.remove('is-loading');
            }
        }
    }

    function updateStats(payload) {
        const stats = payload.stats || {};
        const activeStreams = Number(stats.active_streams || 0);
        const activeUsers = Number(stats.active_users || 0);

        if (activeStreams > 0) {
            const streams = i18n?.t('now_playing.stream_count', { count: activeStreams })
                ?? activeStreams + ' ' + (activeStreams === 1 ? 'stream' : 'streams');
            const users = t('user_count', activeUsers + (activeUsers === 1 ? ' user' : ' users'), { count: activeUsers });
            label.textContent = t('header_summary', streams + ' - ' + users, { streams, users });
        } else {
            label.textContent = i18n?.t('now_playing.no_active_sessions') ?? 'No active sessions';
        }
        dot.classList.toggle('is-live', activeStreams > 0);
        dot.classList.toggle('is-idle', activeStreams === 0);
        dot.classList.remove('is-stale');
        root.classList.remove('is-stale');

        setText('[data-nav-count]', number(activeStreams));
        const unavailable = t('unavailable', 'Unavailable');
        setText('[data-stat="watch_today"]', stats.display?.watchToday
            ?? (stats.watch_today_available === false ? unavailable : (stats.watch_today || unavailable)));

        const collectionStatus = document.querySelector('[data-collection-status]');
        if (collectionStatus) {
            const degraded = stats.collection_status === 'degraded';
            const metadataUnavailable = stats.metadata_available === false;
            collectionStatus.hidden = !degraded && !metadataUnavailable;
            collectionStatus.textContent = degraded
                ? t('collection_delayed', 'Playback history collection is delayed.')
                : (metadataUnavailable ? t('metadata_unavailable', 'Some playback details are unavailable.') : '');
        }

        const bandwidthBlock = document.querySelector('[data-stat-block="bandwidth"]');
        const transcodeBlock = document.querySelector('[data-stat-block="transcoding"]');

        if (activeStreams > 0) {
            if (bandwidthBlock) {
                bandwidthBlock.innerHTML = `<span>${escapeHtml(stats.display?.bandwidth ?? (stats.bandwidth_mbps || '0.0'))}</span><small>${escapeHtml(t('unit_mbps', 'Mbps'))}</small>`;
            }
            if (transcodeBlock) {
                transcodeBlock.innerHTML = `<span>${escapeHtml(number(Number(stats.transcodes || 0)))}</span><small>/ ${escapeHtml(number(activeStreams))}</small>`;
            }
            return;
        }

        if (bandwidthBlock) {
            bandwidthBlock.innerHTML = `<span class="stat-placeholder">${escapeHtml(t('idle', 'Idle'))}</span>`;
        }
        if (transcodeBlock) {
            transcodeBlock.innerHTML = `<span class="stat-placeholder">${escapeHtml(t('none', 'None'))}</span>`;
        }
    }

    function renderError(error) {
        const expired = error && (error.status === 401 || error.status === 403);
        if (expired) {
            if (authRendered) return;
            authRendered = true;
            if (!hasLoaded) {
                root.replaceChildren();
            }
            root.classList.add('is-stale');
            dot.classList.remove('is-live', 'is-idle');
            dot.classList.add('is-stale');
            label.textContent = t('session_expired', 'Session expired.') + ' ';
            const link = document.createElement('a');
            link.href = '/login';
            link.textContent = t('sign_in_again', 'Sign in again');
            label.appendChild(link);
            setText('[data-nav-count]', '-');
            return;
        }
        if (hasLoaded) {
            root.classList.add('is-stale');
            dot.classList.remove('is-live', 'is-idle');
            dot.classList.add('is-stale');
            label.textContent = lastSuccessfulRefresh
                ? t('updates_paused_since', 'Updates paused since ' + lastSuccessfulRefresh + '.', { time: lastSuccessfulRefresh })
                : t('updates_paused', 'Updates paused.');
            setText('[data-nav-count]', '-');
            return;
        }

        root.innerHTML = errorState();
        label.textContent = t('load_error', 'Could not load sessions');
        dot.classList.remove('is-live');
        dot.classList.add('is-idle');
        setText('[data-nav-count]', '-');

        ['bandwidth', 'transcoding'].forEach((name) => {
            const block = document.querySelector(`[data-stat-block="${name}"]`);
            if (block) {
                block.innerHTML = `<span class="stat-placeholder">${escapeHtml(t('unavailable', 'Unavailable'))}</span>`;
            }
        });
    }

    function resume() {
        pageSuspended = false;
        if (refreshInFlight) resumePending = true;
        else refreshNowPlaying().catch(renderError);
    }

    async function refreshNowPlaying() {
        if (authExpired || pageSuspended || refreshInFlight || document.hidden) {
            return;
        }

        refreshInFlight = true;
        const sequence = ++requestSequence;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        activeController = controller;
        const timer = window.setTimeout ? window.setTimeout(() => controller?.abort(), 8000) : null;

        try {
            const headers = { Accept: 'application/json' };
            const locale = document.documentElement?.lang;
            if (locale) headers['X-Jellydash-Locale'] = locale;
            const endpoint = '/api/now-playing.php' + (root.dataset.serverId ? '?server=' + encodeURIComponent(root.dataset.serverId) : '');
            const response = await fetch(endpoint, {
                headers,
                cache: 'no-store',
                signal: controller?.signal,
            });

            if (!response.ok) {
                const error = new Error('Now Playing request failed with HTTP ' + response.status);
                error.status = response.status;
                throw error;
            }

            const payload = await response.json();
            if (sequence !== requestSequence || sequence < latestAppliedSequence) {
                return;
            }
            latestAppliedSequence = sequence;
            updateStats(payload);
            renderStreams(payload);
            hasLoaded = true;
            lastSuccessfulRefresh = payload.refreshed_time || new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

            window.dispatchEvent(new CustomEvent('jellydash:now-playing', { detail: payload }));
        } catch (error) {
            if (sequence !== requestSequence) return;
            if (error.status === 401 || error.status === 403) authExpired = true;
            throw error;
        } finally {
            if (timer !== null && window.clearTimeout) {
                window.clearTimeout(timer);
            }
            if (activeController === controller) {
                activeController = null;
            }
            refreshInFlight = false;
            if (resumePending) { resumePending = false; refreshNowPlaying().catch(renderError); }
        }
    }

    window.JellydashRefreshNowPlaying = () => {
        if (!multiView) {
            refreshNowPlaying().catch(renderError);
        }
    };

    if (multiView) {
        window.JellydashMultiCard = card;
        window.JellydashPatchCard = updateProtectedCard;
        window.JellydashTrackStream = trackStreamProgress;
        window.JellydashUntrackStream = (id) => liveProgress.delete(String(id || ''));
    }

    if (window.JellydashFrontendTestHooks) {
        window.JellydashFrontendTestHooks.renderNowPlayingCard = card;
        window.JellydashFrontendTestHooks.refreshNowPlaying = refreshNowPlaying;
        window.JellydashFrontendTestHooks.renderNowPlayingError = renderError;
        window.JellydashFrontendTestHooks.tickNowPlayingProgress = tickProgress;
    }

    root.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const trigger = target?.closest('[data-diagnostics-open]');
        const close = target?.closest('[data-diagnostics-close]');
        const control = trigger || close;

        if (!control) {
            return;
        }

        const cardElement = control.closest('[data-stream-id]');
        if (cardElement) {
            setDiagnosticsOpen(cardElement, Boolean(trigger));
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || openDiagnosticsId === null) {
            return;
        }

        const openCard = Array.from(root.querySelectorAll('[data-stream-id]'))
            .find((candidate) => candidate.dataset.streamId === openDiagnosticsId);
        if (openCard) {
            setDiagnosticsOpen(openCard, false);
        }
    });

    if (window.setInterval) {
        window.setInterval(tickProgress, 1000);
    }

    if (multiView) return;

    refreshNowPlaying().catch(renderError);
    window.setInterval(() => {
        refreshNowPlaying().catch(renderError);
    }, 5000);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) { ++requestSequence; activeController?.abort(); }
        else {
            resume();
        }
    });
    if (window.addEventListener) {
        window.addEventListener('pagehide', () => { pageSuspended = true; ++requestSequence; activeController?.abort(); });
        window.addEventListener('pageshow', resume);
    }
}());
