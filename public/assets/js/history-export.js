(function () {
    'use strict';

    var dialog = document.querySelector('[data-history-export-dialog]');
    var openButton = document.querySelector('[data-history-export-open]');
    var form = dialog && dialog.querySelector('[data-history-export-form]');
    var countBox = dialog && dialog.querySelector('[data-history-export-count]');
    var countLabel = dialog && dialog.querySelector('[data-history-export-count-label]');
    var downloadButton = dialog && dialog.querySelector('[data-history-export-download]');
    var allButton = dialog && dialog.querySelector('[data-history-export-all]');
    var closeButtons = dialog && dialog.querySelectorAll('[data-history-export-close]');
    var downloadFrame = dialog && dialog.querySelector('[data-history-export-frame]');
    var mediaScope = dialog && dialog.querySelector('[data-history-export-media-scope]');
    var timer = null;
    var requestController = null;
    var downloadRequested = false;
    var i18n = window.JellydashI18n;
    var t = (key, fallback, params = {}) => i18n?.t('history.' + key, params) ?? fallback;

    if (!dialog || typeof dialog.showModal !== 'function' || !openButton || !form || !countBox || !countLabel || !downloadButton || !allButton || !closeButtons || !downloadFrame) {
        return;
    }

    function setCountState(state, label) {
        countBox.className = 'history-export-count is-' + state;
        countLabel.textContent = label;
        downloadButton.disabled = state !== 'ready';
    }

    function params(preview) {
        var values = new URLSearchParams(new FormData(form));
        if (values.get('range') !== 'custom') {
            values.delete('start');
            values.delete('end');
        }
        if (preview) {
            values.set('preview', '1');
        }
        return values;
    }

    function updateCount() {
        if (requestController) {
            requestController.abort();
        }
        requestController = typeof AbortController === 'function' ? new AbortController() : null;
        setCountState('loading', t('checking_matches', 'Checking matching plays…'));

        const headers = { Accept: 'application/json' };
        const locale = document.documentElement?.lang;
        if (locale) headers['X-Jellydash-Locale'] = locale;
        fetch('/api/history-export.php?' + params(true).toString(), {
            headers,
            credentials: 'same-origin',
            cache: 'no-store',
            signal: requestController ? requestController.signal : undefined,
        }).then(function (response) {
            return response.json().then(function (payload) {
                if (!response.ok) {
                    var error = new Error(payload && payload.error ? payload.error : 'Could not count matching plays.');
                    error.status = response.status;
                    throw error;
                }
                return payload;
            });
        }).then(function (payload) {
            var plays = Math.max(0, Number(payload.plays) || 0);
            if (plays === 0) {
                setCountState('empty', t('export_none', 'No plays match these choices'));
                return;
            }
            setCountState('ready', t('export_ready', plays + (plays === 1 ? ' play is ready to export' : ' plays are ready to export'), { count: plays }));
        }).catch(function (error) {
            if (error && error.name === 'AbortError') {
                return;
            }
            setCountState('error', error?.status === 401 || error?.status === 403
                ? t('export_expired', 'The export session expired or the download could not start.')
                : t('export_count_error', 'Could not count matching plays.'));
        });
    }

    function scheduleCount() {
        if (timer !== null) {
            window.clearTimeout(timer);
        }
        timer = window.setTimeout(updateCount, 180);
    }

    function closeDialog() {
        if (dialog.open) {
            dialog.close();
        }
    }

    openButton.addEventListener('click', function () {
        dialog.showModal();
        updateCount();
    });
    closeButtons.forEach(function (button) {
        button.addEventListener('click', closeDialog);
    });
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            closeDialog();
        }
    });
    form.addEventListener('input', scheduleCount);
    form.addEventListener('change', scheduleCount);
    form.addEventListener('formdata', function (event) {
        if (event.formData.get('range') !== 'custom') {
            event.formData.delete('start');
            event.formData.delete('end');
        }
    });
    form.addEventListener('submit', function () {
        downloadRequested = true;
        setCountState('loading', t('export_requested', 'Download requested. Your browser will save the CSV when it is ready.'));
        window.setTimeout(closeDialog, 0);
    });
    downloadFrame.addEventListener('load', function () {
        if (!downloadRequested) {
            return;
        }
        try {
            var frameDocument = downloadFrame.contentDocument;
            var contentType = frameDocument && String(frameDocument.contentType || '').toLowerCase();
            if (contentType && contentType !== 'text/csv' && contentType !== 'application/octet-stream') {
                downloadRequested = false;
                setCountState('error', contentType.indexOf('text/html') !== -1
                    ? t('export_expired', 'The export session expired or the download could not start.')
                    : t('export_failed', 'Could not prepare the History export.'));
                if (!dialog.open) {
                    dialog.showModal();
                }
            }
        } catch (error) {
            // A successful attachment may not expose a document to its target frame.
        }
    });
    allButton.addEventListener('click', function () {
        form.querySelectorAll('[data-history-metadata-field]').forEach(function (field) {
            field.value = '';
        });
        form.querySelectorAll('[data-history-export-metadata-scope]').forEach(function (scope) {
            scope.hidden = true;
        });
        form.querySelectorAll('[data-history-device-field]').forEach(function (field) {
            field.value = '';
        });
        form.querySelectorAll('[data-history-export-device-scope]').forEach(function (scope) {
            scope.hidden = true;
        });
        form.querySelectorAll('[data-history-media-field]').forEach(function (field) {
            field.value = '';
        });
        if (mediaScope) {
            mediaScope.hidden = true;
        }
        form.elements.search.value = '';
        form.elements.user.value = '';
        form.elements.library.value = '';
        form.elements.client.value = '';
        form.elements.method.value = '';
        form.elements.range.value = 'all';
        updateCount();
    });
}());
