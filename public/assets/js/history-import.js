(function () {
    'use strict';

    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var CSRF_TOKEN = csrfMeta && csrfMeta.content ? csrfMeta.content : '';
    var i18n = window.JellydashI18n;
    function t(key, fallback, params = {}) {
        var id = 'history.' + key;
        var text = i18n?.t(id, params);
        return text && text !== id ? text : fallback;
    }

    function requestHeaders(accept) {
        var headers = { Accept: accept, 'X-CSRF-Token': CSRF_TOKEN };
        var locale = document.documentElement?.lang;
        if (locale) headers['X-Jellydash-Locale'] = locale;
        return headers;
    }

    function requestError(status, fallback) {
        var recovery = {
            401: ['shell.server_session_expired', 'Session expired. Sign in again.'],
            403: ['history_upgrade.forbidden_error', 'Forbidden'],
            419: ['shell.push_csrf', 'Security token expired or missing. Refresh the page and try again.'],
        }[status];
        return new Error(recovery ? (i18n?.t(recovery[0]) ?? recovery[1]) : fallback);
    }

    function probe(forSettings, server) {
        var url = '/api/playback-reporting.php' + (forSettings ? '?probe=1' : '');
        if (server) url += (url.includes('?') ? '&' : '?') + 'server=' + encodeURIComponent(server);
        return fetch(url, {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            credentials: 'same-origin',
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Playback reporting probe failed');
            }
            return response.json();
        });
    }

    function preview(body, endpoint) {
        return fetch(endpoint, {
            method: 'POST',
            headers: requestHeaders('application/json'),
            credentials: 'same-origin',
            body: body,
        }).then(function (response) {
            return response.json().then(function (payload) {
                if (!response.ok) {
                    throw requestError(response.status, payload?.error || t('import_analysis_failed', 'Could not analyze the import.'));
                }
                return payload;
            }, function () {
                throw requestError(response.status, t('import_analysis_failed', 'Could not analyze the import.'));
            });
        });
    }

    function readNdjson(stream, onProgress) {
        var reader = stream.getReader();
        var decoder = new TextDecoder('utf-8', { fatal: true });
        var buffer = '';
        var last = null;

        function interrupted() {
            return new Error(t('import_interrupted', 'Import progress was interrupted. Check History before trying again.'));
        }

        function consume(chunk, done) {
            buffer += chunk;
            var lines = buffer.split('\n');
            buffer = done ? '' : lines.pop() || '';
            lines.forEach(function (line) {
                line = line.trim();
                if (!line) {
                    return;
                }
                var payload;
                try {
                    payload = JSON.parse(line);
                } catch (error) {
                    throw interrupted();
                }
                if (!payload || !['preparing', 'importing', 'done', 'error'].includes(payload.phase)
                    || (last && last.phase === 'done')) throw interrupted();
                if (payload.phase === 'error') {
                    if (typeof payload.error !== 'string' || !payload.error.trim()) throw interrupted();
                    throw new Error(payload.error);
                }
                if (!['processed', 'total', 'inserted', 'skipped'].every(function (field) {
                    return Number.isSafeInteger(payload[field]) && payload[field] >= 0;
                })) throw interrupted();
                last = payload;
                if (typeof onProgress === 'function') {
                    onProgress(payload);
                }
            });
        }

        function pump() {
            return reader.read().then(function (result) {
                var chunk;
                try {
                    chunk = decoder.decode(result.value, { stream: !result.done });
                } catch (error) {
                    throw interrupted();
                }
                consume(chunk, result.done);
                if (result.done) {
                    if (!last || last.phase !== 'done') {
                        throw interrupted();
                    }
                    return last;
                }
                return pump();
            }, function () { throw interrupted(); });
        }

        return pump().catch(function (error) {
            reader.cancel().catch(function () {});
            throw error;
        }).finally(function () { reader.releaseLock(); });
    }

    function commit(body, onProgress, endpoint) {
        body.append('commit', '1');
        return fetch(endpoint, {
            method: 'POST',
            headers: requestHeaders('application/x-ndjson, application/json'),
            credentials: 'same-origin',
            body: body,
        }).then(function (response) {
            var type = response.headers.get('Content-Type') || '';
            if (!response.ok) {
                var fallback = t('import_http_error', 'Could not import. The server returned HTTP ' + response.status + '.', { status: response.status });
                if (!type.includes('application/json')) throw requestError(response.status, fallback);
                return response.json().then(
                    payload => { throw requestError(response.status, payload?.error || fallback); },
                    () => { throw requestError(response.status, fallback); },
                );
            }
            if (!response.body || type.indexOf('ndjson') === -1) {
                return response.json().then(function (payload) {
                    throw new Error((payload && payload.error) || t('import_failed_generic', 'Could not import.'));
                }, function () {
                    throw new Error(t('import_failed_generic', 'Could not import.'));
                });
            }
            return readNdjson(response.body, onProgress);
        });
    }

    if (window.JellydashFrontendTestHooks) {
        window.JellydashFrontendTestHooks.readImportNdjson = readNdjson;
        window.JellydashFrontendTestHooks.commitHistoryImport = commit;
        window.JellydashFrontendTestHooks.importHistoryDialog = getDialog;
        window.JellydashFrontendTestHooks.applyImportProgress = applyProgress;
    }

    function playLabel(count) {
        return count === 1 ? '1 play' : String(count) + ' plays';
    }

    function resultLabel(payload) {
        if (i18n) {
            var inserted = payload.inserted || 0;
            var parts = [t('import_result', 'Imported ' + playLabel(inserted) + '.', { count: inserted })];
            if (payload.skipped) parts.push(t('import_result_skipped', 'Skipped ' + payload.skipped + '.', { count: payload.skipped }));
            if (payload.conflicts) parts.push(t('import_result_conflicts', payload.conflicts + ' need review and were not imported.', { count: payload.conflicts }));
            if (payload.unresolved) parts.push(t('import_unresolved', payload.unresolved + ' without Jellyfin runtime.', { count: payload.unresolved }));
            return parts.join(' ');
        }
        var label = 'Imported ' + playLabel(payload.inserted || 0);
        if (payload.skipped) {
            label += ', skipped ' + payload.skipped;
        }
        if (payload.conflicts) {
            label += ', ' + payload.conflicts + ' need review and were not imported';
        }
        if (payload.unresolved) {
            label += ', ' + payload.unresolved + ' without Jellyfin runtime';
        }
        return label;
    }

    function setText(nodes, text) {
        nodes.forEach(function (node) {
            node.textContent = text;
        });
    }

    function applyProgress(payload) {
        payload = payload || {};
        var phase = payload.phase || 'preparing';
        var processed = typeof payload.processed === 'number' ? payload.processed : 0;
        var total = typeof payload.total === 'number' ? payload.total : 0;
        var pct = total > 0 ? Math.max(0, Math.min(100, Math.round((processed / total) * 100))) : (phase === 'preparing' ? 2 : 0);
        if (phase === 'done') {
            pct = 100;
        }

        var label = t('import_preparing', 'Preparing…');
        if (phase === 'importing' && total > 0) {
            label = t('import_checked', processed + ' of ' + playLabel(total) + ' checked', { processed, total });
            if (payload.conflicts) {
                label += i18n ? '. ' + t('import_progress_conflicts', payload.conflicts + ' need review.', { count: payload.conflicts })
                    : ', ' + payload.conflicts + ' need review';
            }
        } else if (phase === 'done') {
            label = resultLabel(payload);
        }

        document.querySelectorAll('[data-import-history-progress]').forEach(function (node) {
            node.hidden = false;
        });
        document.querySelectorAll('[data-import-history-progress-bar]').forEach(function (bar) {
            bar.style.width = pct + '%';
        });
        document.querySelectorAll('[data-import-history-progress-track]').forEach(function (track) {
            track.setAttribute('aria-valuenow', String(pct));
        });
        setText(document.querySelectorAll('[data-import-history-progress-label]'), label);
    }

    function hideProgress() {
        document.querySelectorAll('[data-import-history-progress]').forEach(function (node) {
            node.hidden = true;
        });
    }

    function runImport(body, dialog, gen, endpoint) {
        dialog.setState('importing', { processed: 0, total: 0 });
        applyProgress({ phase: 'preparing', processed: 0, total: 0, inserted: 0, skipped: 0 });
        return commit(body, function (payload) {
            if (dialog.isCurrent(gen) || (dialog.element && dialog.element.open)) {
                dialog.setState('importing', payload);
            }
            applyProgress(payload);
        }, endpoint).then(function (payload) {
            applyProgress(payload || { phase: 'done', processed: 0, total: 0, inserted: 0, skipped: 0 });
            if (dialog.isCurrent(gen) || (dialog.element && dialog.element.open)) {
                dialog.setState('done', payload || {});
            }
        }).catch(function (error) {
            if (!dialog.isCurrent(gen)) {
                return;
            }
            dialog.setState('error', { error: error.message || t('import_failed_generic', 'Could not import.') });
        });
    }

    function wireDropzone(form) {
        if (!form) {
            return;
        }

        var zone = form.querySelector('[data-import-dropzone]');
        var input = form.querySelector('input[type="file"]');
        var pluginBtn = form.querySelector('[data-import-plugin]');
        var alt = form.querySelector('[data-import-alt]');
        var serverSelect = form.querySelector('[data-import-server]');
        var endpoint = form.getAttribute('data-import-endpoint') || form.action;
        var sourceType = form.getAttribute('data-import-source') || 'playback-reporting';
        if (!zone || !input) {
            return;
        }

        function setOver(over) {
            zone.classList.toggle('is-over', over);
        }

        ['dragenter', 'dragover'].forEach(function (type) {
            zone.addEventListener(type, function (event) {
                event.preventDefault();
                setOver(true);
            });
        });
        zone.addEventListener('dragleave', function () {
            setOver(false);
        });
        zone.addEventListener('drop', function () {
            setOver(false);
        });
        input.addEventListener('change', function () {
            if (input.files && input.files.length) {
                form.requestSubmit();
            }
        });

        var allowSubmit = false;
        form.addEventListener('submit', function (event) {
            if (allowSubmit) {
                allowSubmit = false;
                return;
            }
            event.preventDefault();

            if (serverSelect && !serverSelect.value) {
                serverSelect.reportValidity();
                return;
            }

            var submitter = event.submitter;
            var fromPlugin = !!(submitter && submitter.getAttribute('name') === 'import_source' && submitter.value === 'plugin');
            var nativeCsv = sourceType === 'jellydash';
            var dialog = getDialog();
            if (!dialog || !CSRF_TOKEN) {
                allowSubmit = true;
                form.requestSubmit(submitter || undefined);
                return;
            }
            if (dialog.isImporting()) {
                dialog.reopen();
                return;
            }

            var body = new FormData();
            var server = serverSelect ? serverSelect.value : '';
            var serverName = serverSelect ? serverSelect.options[serverSelect.selectedIndex].text : '';
            var selectedFile = input.files && input.files[0];
            var previewToken = '';
            if (server) body.append('server', server);
            if (fromPlugin) {
                body.append('import_source', 'plugin');
            } else if (!input.files || !input.files.length) {
                dialog.openConfirm({ source: nativeCsv ? 'jellydash' : 'file', kind: nativeCsv ? 'jellydash' : 'tsv' });
                dialog.setState('error', { error: nativeCsv ? t('import_choose_csv_first', 'Choose a Jellydash History CSV first.') : t('import_choose_backup_first', 'Drop a Playback Reporting TSV backup or playback_reporting.db first.') });
                return;
            } else {
                body.append(input.name, selectedFile);
            }

            var gen = dialog.openConfirm({
                source: nativeCsv ? 'jellydash' : (fromPlugin ? 'plugin' : 'file'),
                kind: nativeCsv ? 'jellydash' : 'tsv',
                onConfirm: function () {
                    var importBody = new FormData();
                    if (server) {
                        importBody.append('server', server);
                        importBody.append('preview_token', previewToken);
                    }
                    if (fromPlugin) {
                        importBody.append('import_source', 'plugin');
                    } else if (selectedFile) {
                        importBody.append(input.name, selectedFile);
                    }
                    runImport(importBody, dialog, gen, endpoint);
                },
            });
            dialog.setState('busy');
            preview(body, endpoint).then(function (payload) {
                if (!dialog.isCurrent(gen)) {
                    return;
                }
                if (server && (typeof payload.previewToken !== 'string' || !payload.previewToken || payload.server !== server)) {
                    dialog.setState('error', { error: t('import_analysis_failed', 'Could not analyze the import.') });
                    return;
                }
                previewToken = payload.previewToken || '';
                var count = payload && typeof payload.parsed === 'number' ? payload.parsed : 0;
                var kind = payload && payload.kind ? payload.kind : (fromPlugin ? 'plugin' : 'tsv');
                if (count <= 0) {
                    dialog.setState('empty');
                    return;
                }
                dialog.setState('confirm', {
                    count: count,
                    kind: kind,
                    source: nativeCsv ? 'jellydash' : (fromPlugin ? 'plugin' : 'file'),
                    importable: payload && typeof payload.importable === 'number' ? payload.importable : count,
                    skipped: payload && typeof payload.skipped === 'number' ? payload.skipped : 0,
                    conflicts: payload && typeof payload.conflicts === 'number' ? payload.conflicts : 0,
                    serverName: serverName,
                });
            }).catch(function (error) {
                if (!dialog.isCurrent(gen)) {
                    return;
                }
                dialog.setState('error', { error: error.message || t('import_analysis_failed', 'Could not analyze the import.') });
            });
        });

        if (pluginBtn) {
            var brokenNote = document.querySelector('[data-import-plugin-broken-note]');
            var okNote = document.querySelector('[data-import-plugin-ok-note]');
            function probeSelected() {
                if (alt) alt.hidden = true;
                if (brokenNote) brokenNote.hidden = true;
                if (okNote) okNote.hidden = false;
                if (serverSelect && !serverSelect.value) return;
                var probedServer = serverSelect ? serverSelect.value : '';
                probe(true, probedServer).then(function (payload) {
                    if (serverSelect && serverSelect.value !== probedServer) return;
                    if (!payload) return;
                    if (payload.broken) {
                        if (brokenNote) brokenNote.hidden = false;
                        if (okNote) okNote.hidden = true;
                        return;
                    }
                    if ((payload.importable || payload.available) && alt) {
                        alt.hidden = false;
                    }
                }).catch(function () {});
            }
            if (serverSelect) serverSelect.addEventListener('change', probeSelected);
            probeSelected();
        }
    }

    var dialogApi = null;

    function getDialog() {
        if (dialogApi) {
            return dialogApi;
        }

        var dialog = document.querySelector('[data-import-history-dialog]');
        if (!dialog || typeof dialog.showModal !== 'function') {
            return null;
        }

        var title = dialog.querySelector('[data-import-history-title]');
        var summary = dialog.querySelector('[data-import-history-summary]');
        var kicker = dialog.querySelector('[data-import-history-kicker]');
        var form = dialog.querySelector('[data-import-history-form]');
        var confirmBtn = dialog.querySelector('[data-import-history-confirm]');
        var progress = dialog.querySelector('[data-import-history-progress]');
        var closeButtons = dialog.querySelectorAll('[data-import-history-close]');
        var dismissBtn = dialog.querySelector('.release-dialog-dismiss');
        var reopenBtn = document.querySelector('[data-import-history-reopen]');
        var token = 0;
        var pending = null;
        var importing = false;
        var lastState = 'confirm';
        var lastOptions = {};

        function isCurrent(generation) {
            return generation === token;
        }

        function updateReopenButton() {
            if (!reopenBtn) {
                return;
            }
            reopenBtn.hidden = dialog.open || (!importing && lastState !== 'done' && lastState !== 'error');
            reopenBtn.textContent = lastState === 'done' || lastState === 'error' ? t('import_show_result', 'Show import result') : t('import_show_progress', 'Show import progress');
        }

        function setProgressVisible(visible) {
            if (progress) {
                progress.hidden = !visible;
            }
        }

        function setState(state, options) {
            options = options || {};
            lastState = state;
            lastOptions = options;
            if (!title || !summary || !confirmBtn) {
                return;
            }

            if (state === 'busy') {
                importing = false;
                title.textContent = t('import_checking', 'Checking the import…');
                summary.textContent = t('import_counting', 'Jellydash is counting the plays before asking you to confirm.');
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(false);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('cancel', 'Cancel');
                }
                return;
            }

            if (state === 'importing') {
                importing = true;
                title.textContent = t('import_running', 'Importing history…');
                summary.textContent = t('import_running_help', 'Jellydash is restoring the selected history. Keep this page open. You can hide this progress panel.');
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(true);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('hide_progress', 'Hide progress');
                }
                updateReopenButton();
                return;
            }

            if (state === 'done') {
                importing = false;
                title.textContent = t('import_complete', 'Import complete');
                summary.textContent = resultLabel(options) + (i18n ? '' : '.');
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(true);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('close', 'Close');
                }
                updateReopenButton();
                return;
            }

            if (state === 'error') {
                importing = false;
                title.textContent = t('import_failed', 'Could not import');
                summary.textContent = options.error || t('import_analysis_failed', 'Could not analyze the import.');
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(false);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('close', 'Close');
                }
                updateReopenButton();
                return;
            }

            if (state === 'empty') {
                importing = false;
                title.textContent = t('import_empty', 'No plays to import');
                summary.textContent = t('import_empty_help', "Jellydash didn't find any plays to import.");
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(false);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('close', 'Close');
                }
                return;
            }

            importing = false;
            var count = options.count || 0;
            var source = options.source || (pending && pending.source) || 'plugin';
            var kind = options.kind || (pending && pending.kind) || 'tsv';
            var importable = typeof options.importable === 'number' ? options.importable : count;
            var skipped = typeof options.skipped === 'number' ? options.skipped : 0;
            var conflicts = typeof options.conflicts === 'number' ? options.conflicts : 0;
            var plays = playLabel(importable);
            if (source === 'jellydash' && importable <= 0) {
                title.textContent = t('import_up_to_date', 'History is already up to date');
                summary.textContent = t('import_already_present', 'All ' + playLabel(count) + ' in this backup are already present.', { count });
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(false);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('close', 'Close');
                }
                return;
            }
            if (source !== 'jellydash' && importable <= 0) {
                title.textContent = t('import_no_new', 'No new plays to import');
                summary.textContent = t('import_found', 'Found ' + playLabel(count) + '.', { count })
                    + (skipped ? ' ' + t('import_skipped', skipped + ' will be skipped (already present or excluded).', { count: skipped }) : '')
                    + (conflicts ? ' ' + t('import_conflicts', conflicts + ' need review and will not be imported.', { count: conflicts }) : '');
                confirmBtn.hidden = true;
                confirmBtn.disabled = true;
                setProgressVisible(false);
                if (dismissBtn) {
                    dismissBtn.hidden = false;
                    dismissBtn.textContent = t('close', 'Close');
                }
                return;
            }
            title.textContent = t('import_question', 'Import ' + plays + '?', { count: importable });
            if (source === 'jellydash') {
                summary.textContent = t('import_backup_count', 'This Jellydash backup contains ' + playLabel(count) + '.', { count })
                    + (skipped ? ' ' + t('import_csv_skipped', skipped + ' already present will be skipped.', { count: skipped })
                        : ' ' + t('import_no_duplicates', 'Nothing already in History will be duplicated.'));
            } else if (source === 'plugin') {
                summary.textContent = t('import_plugin_count', 'Jellydash found ' + playLabel(count) + ' in Playback Reporting.', { count });
            } else if (kind === 'sqlite') {
                summary.textContent = t('import_database_count', 'This database contains ' + playLabel(count) + '.', { count });
            } else {
                summary.textContent = t('import_file_count', 'This backup contains ' + playLabel(count) + '.', { count });
            }
            if (source !== 'jellydash') {
                summary.textContent += (skipped ? ' ' + t('import_skipped', skipped + ' will be skipped (already present or excluded).', { count: skipped }) : '')
                    + (conflicts ? ' ' + t('import_conflicts', conflicts + ' need review and will not be imported.', { count: conflicts }) : '')
                    + ' ' + t('import_no_notifications', 'Imported plays never trigger notifications.');
            }
            if (options.serverName) summary.textContent += ' ' + t('import_destination_selected', 'Destination: ' + options.serverName + '.', {server: options.serverName});
            confirmBtn.hidden = false;
            confirmBtn.disabled = false;
            confirmBtn.textContent = t('import_action', 'Import ' + plays, { count: importable });
            setProgressVisible(false);
            if (dismissBtn) {
                dismissBtn.hidden = false;
                dismissBtn.textContent = t('import_not_now', 'Not now');
            }
        }

        function dismiss() {
            if (importing) {
                if (dialog.open) {
                    dialog.close();
                }
                updateReopenButton();
                return;
            }
            pending = null;
            token += 1;
            lastState = 'dismissed';
            hideProgress();
            if (dialog.open) {
                dialog.close();
            }
            updateReopenButton();
        }

        function openConfirm(options) {
            if (importing) {
                reopen();
                return token;
            }
            pending = options || {};
            token += 1;
            if (kicker) {
                kicker.textContent = pending.source === 'jellydash' ? 'Jellydash CSV' : 'Playback Reporting';
            }
            if (!dialog.open) {
                dialog.showModal();
            }
            updateReopenButton();
            return token;
        }

        function reopen() {
            if (!dialog.open) {
                dialog.showModal();
            }
            setState(lastState, lastOptions);
            updateReopenButton();
        }

        closeButtons.forEach(function (button) {
            button.addEventListener('click', dismiss);
        });
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                dismiss();
            }
        });
        dialog.addEventListener('cancel', function (event) {
            if (importing) {
                event.preventDefault();
                dialog.close();
                updateReopenButton();
                return;
            }
            pending = null;
            token += 1;
            hideProgress();
            updateReopenButton();
        });
        if (reopenBtn) {
            reopenBtn.addEventListener('click', reopen);
        }
        if (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if (!pending || importing) {
                    return;
                }
                if (typeof pending.onConfirm === 'function') {
                    pending.onConfirm();
                    return;
                }
                var body = new FormData();
                body.append('import_source', 'plugin');
                runImport(body, dialogApi, token, '/api/playback-reporting.php');
            });
        }

        dialogApi = {
            openConfirm: openConfirm,
            setState: setState,
            isCurrent: isCurrent,
            isImporting: function () { return importing; },
            reopen: reopen,
            element: dialog,
        };

        return dialogApi;
    }

    getDialog();
    document.querySelectorAll('[data-import-drop]').forEach(wireDropzone);
}());
