(function () {
    'use strict';

    const dialog = document.querySelector('[data-history-delete-dialog]');
    if (!dialog) return;

    const body = dialog.querySelector('[data-history-delete-body]');
    const errorEl = dialog.querySelector('[data-history-delete-error]');
    const cancelBtn = dialog.querySelector('[data-history-delete-cancel]');
    const confirmBtn = dialog.querySelector('[data-history-delete-confirm]');
    const deleteUrl = dialog.dataset.deleteUrl || '/api/history-delete.php';
    const csrfToken = dialog.dataset.csrfToken || '';

    const tr = (key, fallback, params) => {
        try {
            const value = window.JellydashI18n?.tOr?.('history.' + key, fallback, params);
            return value || fallback;
        } catch (_) {
            return fallback;
        }
    };

    let activePlayId = 0;
    let activeOpener = null;

    function closeDialog() {
        if (typeof dialog.close === 'function' && dialog.open) {
            dialog.close();
        }
        activePlayId = 0;
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.hidden = true;
        }
        activeOpener?.focus?.();
        activeOpener = null;
    }

    document.addEventListener('click', (event) => {
        const trigger = event.target?.closest?.('[data-history-delete]');
        if (!trigger) return;
        const playId = Number(trigger.dataset.playId || 0);
        if (!Number.isInteger(playId) || playId <= 0) return;

        activePlayId = playId;
        activeOpener = trigger;
        const title = trigger.dataset.playTitle || '';
        const user = trigger.dataset.playUser || '';
        if (body) {
            body.textContent = tr(
                'remove_play_body',
                `Remove "${title}" by ${user} from History? Statistics and recaps will update.`,
                { title, user },
            );
        }
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.hidden = true;
        }
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        }
    });

    cancelBtn?.addEventListener('click', closeDialog);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeDialog();
    });

    confirmBtn?.addEventListener('click', async () => {
        if (activePlayId <= 0) return;
        if (confirmBtn) confirmBtn.disabled = true;
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.hidden = true;
        }
        try {
            const response = await fetch(deleteUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Jellydash-Locale': document.documentElement?.lang || 'en',
                },
                body: JSON.stringify({
                    id: activePlayId,
                    csrf_token: csrfToken,
                }),
            });
            if (!response.ok) {
                let msg = tr('remove_play_failed', 'Could not remove this play.');
                try {
                    const data = await response.json();
                    if (data && typeof data.error === 'string' && data.error) msg = data.error;
                } catch (_) {}
                if (errorEl) {
                    errorEl.textContent = msg;
                    errorEl.hidden = false;
                }
                return;
            }
            closeDialog();
            window.location.reload();
        } catch (_) {
            if (errorEl) {
                errorEl.textContent = tr('remove_play_failed', 'Could not remove this play.');
                errorEl.hidden = false;
            }
        } finally {
            if (confirmBtn) confirmBtn.disabled = false;
        }
    });
})();
