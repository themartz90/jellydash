(function () {
    'use strict';

    const root = document.querySelector('[data-now-playing-root]');
    const feedback = document.querySelector('[data-session-control-feedback]');
    if (!root || !feedback || root.dataset.sessionControls !== '1') {
        return;
    }

    const csrfToken = feedback.dataset.csrf || '';
    const defaultHeader = feedback.dataset.defaultHeader || 'Jellydash';
    const messageDialog = document.querySelector('[data-session-message-dialog]');
    const messageForm = messageDialog?.querySelector('[data-session-message-form]');
    const messageTarget = messageDialog?.querySelector('[data-session-message-target]');
    const messageHeader = messageDialog?.querySelector('[data-session-message-header]');
    const messageText = messageDialog?.querySelector('[data-session-message-text]');
    const messageTimeout = messageDialog?.querySelector('[data-session-message-timeout]');
    const messageCount = messageDialog?.querySelector('[data-session-message-count]');
    const messageError = messageDialog?.querySelector('[data-session-message-error]');
    const messageSubmit = messageDialog?.querySelector('[data-session-message-submit]');

    const stopDialog = document.querySelector('[data-session-stop-dialog]');
    const stopTarget = stopDialog?.querySelector('[data-session-stop-target]');
    const stopError = stopDialog?.querySelector('[data-session-stop-error]');
    const stopConfirm = stopDialog?.querySelector('[data-session-stop-confirm]');

    const i18n = window.JellydashI18n;
    const t = (key, fallback, params = {}) => i18n?.t('playback.' + key, params) ?? fallback;

    let activeTarget = null;
    let feedbackTimer = null;
    let lastOpener = null;

    function showFeedback(message, isError = false) {
        feedback.textContent = String(message || '');
        feedback.classList.toggle('is-error', Boolean(isError));
        feedback.hidden = false;
        if (feedbackTimer !== null) {
            window.clearTimeout(feedbackTimer);
        }
        feedbackTimer = window.setTimeout(() => {
            feedback.hidden = true;
            feedbackTimer = null;
        }, isError ? 6000 : 4000);
    }

    function targetFrom(button) {
        const group = button.closest('[data-stream-controls]');
        if (!group) {
            return null;
        }
        return {
            sessionId: group.dataset.controlSessionId || '',
            serverId: group.dataset.controlServerId || '',
            itemId: group.dataset.controlItemId || '',
            user: group.dataset.controlUser || '',
            title: group.dataset.controlTitle || '',
            device: group.dataset.controlDevice || '',
        };
    }

    function targetSummary(target) {
        const viewer = [target.user, target.device].filter(Boolean).join(' · ');
        const title = target.title || t('unknown_title', 'Unknown title');
        if (!viewer) {
            return title;
        }
        return t('control_target_format', `${title} (${viewer})`, { title, viewer });
    }

    function refreshTarget(serverId) {
        if (root.hasAttribute('data-multi-now-playing') && typeof window.JellydashRefreshMultiSource === 'function') {
            window.JellydashRefreshMultiSource(serverId);
        } else if (typeof window.JellydashRefreshNowPlaying === 'function') {
            window.JellydashRefreshNowPlaying();
        }
    }

    async function sendCommand(action, target, extra = {}) {
        const headers = {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-Token': csrfToken,
        };
        const locale = document.documentElement?.lang;
        if (locale) {
            headers['X-Jellydash-Locale'] = locale;
        }
        const payload = {
            action,
            session_id: target.sessionId,
            server: target.serverId,
            item_id: target.itemId,
            ...extra,
        };
        const response = await fetch('/api/session-control.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify(payload),
        });
        let data = {};
        try {
            data = await response.json();
        } catch (_) {
            data = {};
        }
        if (!response.ok) {
            const error = new Error(data.error || t('control_failed', 'Could not send command to Jellyfin.'));
            error.status = response.status;
            throw error;
        }
        return data;
    }

    function setDialogError(el, message) {
        if (!el) {
            return;
        }
        el.textContent = message || '';
        el.hidden = !message;
    }

    function updateMessageCount() {
        if (messageText && messageCount) {
            messageCount.textContent = `${messageText.value.length} / 300`;
        }
    }

    function closeDialog(dialog) {
        if (dialog && dialog.open) {
            dialog.close();
        }
    }

    function wireDialogClose(dialog) {
        if (!dialog) {
            return;
        }
        dialog.querySelectorAll('[data-session-dialog-close]').forEach((button) => {
            button.addEventListener('click', () => closeDialog(dialog));
        });
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                closeDialog(dialog);
            }
        });
        dialog.addEventListener('close', () => {
            activeTarget = null;
            if (lastOpener && lastOpener.isConnected && typeof lastOpener.focus === 'function') {
                lastOpener.focus();
            }
            lastOpener = null;
        });
    }

    wireDialogClose(messageDialog);
    wireDialogClose(stopDialog);

    if (messageText) {
        messageText.addEventListener('input', updateMessageCount);
    }

    if (messageForm) {
        messageForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!activeTarget || !messageText || !messageSubmit) {
                return;
            }
            const text = messageText.value.trim();
            if (!text) {
                setDialogError(messageError, t('control_message_required', 'Enter a message to display.'));
                messageText.focus();
                return;
            }
            setDialogError(messageError, '');
            const originalLabel = messageSubmit.textContent;
            messageSubmit.disabled = true;
            messageSubmit.textContent = t('control_sending', 'Sending...');
            try {
                const data = await sendCommand('message', activeTarget, {
                    header: messageHeader?.value ?? '',
                    text,
                    timeout_ms: Number(messageTimeout?.value ?? 10000),
                });
                closeDialog(messageDialog);
                showFeedback(data.message || t('control_message_ok', 'Message sent.'));
            } catch (error) {
                setDialogError(messageError, error?.message || t('control_failed', 'Could not send command to Jellyfin.'));
            } finally {
                messageSubmit.disabled = false;
                messageSubmit.textContent = originalLabel;
            }
        });
    }

    if (stopConfirm) {
        stopConfirm.addEventListener('click', async () => {
            if (!activeTarget) {
                return;
            }
            const target = activeTarget;
            setDialogError(stopError, '');
            const originalLabel = stopConfirm.textContent;
            stopConfirm.disabled = true;
            stopConfirm.textContent = t('control_sending', 'Sending...');
            try {
                const data = await sendCommand('stop', target);
                closeDialog(stopDialog);
                showFeedback(data.message || t('control_stopped_ok', 'Playback stopped.'));
                refreshTarget(target.serverId);
            } catch (error) {
                setDialogError(stopError, error?.message || t('control_failed', 'Could not send command to Jellyfin.'));
            } finally {
                stopConfirm.disabled = false;
                stopConfirm.textContent = originalLabel;
            }
        });
    }

    root.addEventListener('click', async (event) => {
        const element = event.target instanceof Element ? event.target : null;
        const button = element?.closest('[data-session-action]');
        if (!button || button.disabled) {
            return;
        }
        const action = button.dataset.sessionAction || '';
        const target = targetFrom(button);
        if (!target || !target.sessionId) {
            return;
        }

        if (action === 'message' && messageDialog && typeof messageDialog.showModal === 'function') {
            activeTarget = target;
            lastOpener = button;
            if (messageTarget) messageTarget.textContent = targetSummary(target);
            if (messageHeader) messageHeader.value = defaultHeader;
            if (messageText) messageText.value = '';
            if (messageTimeout) messageTimeout.value = '10000';
            updateMessageCount();
            setDialogError(messageError, '');
            messageDialog.showModal();
            messageText?.focus();
            return;
        }

        if (action === 'stop' && stopDialog && typeof stopDialog.showModal === 'function') {
            activeTarget = target;
            lastOpener = button;
            if (stopTarget) stopTarget.textContent = targetSummary(target);
            setDialogError(stopError, '');
            stopDialog.showModal();
            stopConfirm?.focus();
            return;
        }

        if (action === 'pause' || action === 'unpause') {
            button.disabled = true;
            button.setAttribute('data-control-busy', '1');
            try {
                const data = await sendCommand(action, target);
                showFeedback(data.message || t(action === 'pause' ? 'control_paused_ok' : 'control_resumed_ok', action === 'pause' ? 'Playback paused.' : 'Playback resumed.'));
                refreshTarget(target.serverId);
            } catch (error) {
                showFeedback(error?.message || t('control_failed', 'Could not send command to Jellyfin.'), true);
            } finally {
                button.disabled = false;
                button.removeAttribute('data-control-busy');
            }
        }
    });

    if (window.JellydashFrontendTestHooks) {
        window.JellydashFrontendTestHooks.sendSessionCommand = sendCommand;
    }
}());
