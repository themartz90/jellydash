(() => {
    const root = document.querySelector('[data-arrs-settings]');
    if (!root) return;

    const csrf = root.dataset.csrf || '';
    const listEl = root.querySelector('[data-arrs-instance-list]');
    const statusEl = root.querySelector('[data-arrs-settings-status]');
    const addBtn = root.querySelector('[data-arrs-add]');
    const openLink = root.querySelector('[data-arrs-open-link]');
    const permWrap = root.querySelector('[data-arrs-permissions-wrap]');
    const dialog = root.querySelector('[data-arrs-dialog]');
    const form = root.querySelector('[data-arrs-dialog-form]');
    const dialogTitle = root.querySelector('[data-arrs-dialog-title]');
    const dialogStatus = root.querySelector('[data-arrs-dialog-status]');
    const testBtn = root.querySelector('[data-arrs-dialog-test]');
    const saveBtn = root.querySelector('[data-arrs-dialog-save]');
    const cancelBtn = root.querySelector('[data-arrs-dialog-cancel]');
    const closeBtn = root.querySelector('[data-arrs-dialog-close]');
    const keyHelp = root.querySelector('[data-arrs-key-help]');
    const typeSelect = root.querySelector('[data-arrs-field-type]');

    const t = (key, fallback, params = {}) => {
        if (window.jellydashI18n && typeof window.jellydashI18n.t === 'function') {
            const val = window.jellydashI18n.t(key, params);
            if (val && val !== key) return val;
        }
        return fallback;
    };

    const setStatus = (el, message, tone = 'info') => {
        if (!el) return;
        el.hidden = !message;
        el.textContent = message || '';
        el.classList.toggle('is-error', tone === 'error');
        el.classList.toggle('is-success', tone === 'ok');
    };

    const api = async (payload) => {
        const res = await fetch('/api/arrs-connections.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf,
            },
            body: JSON.stringify(payload),
        });
        let data = {};
        try {
            data = await res.json();
        } catch {
            data = {};
        }
        if (!res.ok) {
            throw new Error(data.error || t('arrs.error_api_error', 'Could not complete the request.'));
        }
        return data;
    };

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    const renderList = (connections, enabledCount) => {
        if (permWrap) permWrap.hidden = enabledCount <= 0;
        if (openLink) openLink.hidden = enabledCount <= 0;
        else if (enabledCount > 0) {
            const actions = root.querySelector('.arrs-settings-actions');
            if (actions) {
                const a = document.createElement('a');
                a.className = 'settings-secondary-btn arrs-open-link-btn';
                a.href = '/arrs';
                a.setAttribute('data-arrs-open-link', '');
                a.innerHTML = `${esc(t('arrs.settings_open_page', 'Open Arrs'))} <span aria-hidden="true">→</span>`;
                actions.appendChild(a);
            }
        }

        if (!connections.length) {
            listEl.innerHTML = `<p class="arrs-instance-empty" data-arrs-empty>${esc(t('arrs.settings_empty', 'No Sonarr or Radarr instances added yet.'))}</p>`;
            return;
        }

        listEl.innerHTML = connections.map((conn) => {
            const badge = conn.service_type === 'sonarr' ? 'Sonarr' : 'Radarr';
            const extNote = conn.external_url ? ` · ${esc(t('arrs.settings_external_link_set', 'External link set'))}` : '';
            const stateLabel = conn.enabled ? t('arrs.settings_enabled', 'Enabled') : t('arrs.settings_disabled', 'Disabled');
            const toggleLabel = conn.enabled ? t('arrs.settings_disable', 'Disable') : t('arrs.settings_enable', 'Enable');
            return `
                <article class="arrs-instance-row${conn.enabled ? '' : ' is-disabled'}"
                         data-arrs-instance-row
                         data-id="${esc(conn.id)}"
                         data-revision="${esc(conn.revision)}"
                         data-service-type="${esc(conn.service_type)}"
                         data-display-name="${esc(conn.display_name)}"
                         data-endpoint="${esc(conn.endpoint)}"
                         data-external-url="${esc(conn.external_url)}"
                         data-verify-tls="${conn.verify_tls ? '1' : '0'}"
                         data-enabled="${conn.enabled ? '1' : '0'}"
                         data-has-secret="${conn.has_secret ? '1' : '0'}">
                    <div class="arrs-instance-main">
                        <span class="arrs-app-badge is-${esc(conn.service_type)}">${badge}</span>
                        <div class="arrs-instance-meta">
                            <strong>${esc(conn.display_name)}</strong>
                            <small>${esc(conn.endpoint)}${extNote}</small>
                        </div>
                        <span class="arrs-state-pill ${conn.enabled ? 'is-enabled' : 'is-disabled'}">${esc(stateLabel)}</span>
                    </div>
                    <div class="arrs-instance-actions">
                        <button type="button" class="settings-secondary-btn" data-arrs-test-row>${esc(t('settings.jellyfin_test', 'Test connection'))}</button>
                        <button type="button" class="settings-secondary-btn" data-arrs-edit-row>${esc(t('arrs.settings_edit', 'Edit'))}</button>
                        <button type="button" class="settings-secondary-btn" data-arrs-toggle-row>${esc(toggleLabel)}</button>
                        <button type="button" class="settings-secondary-btn is-danger" data-arrs-delete-row>${esc(t('settings.remove', 'Remove'))}</button>
                    </div>
                </article>
            `;
        }).join('');
    };

    const openModal = (row = null) => {
        if (!dialog || !form) return;
        setStatus(dialogStatus, '');
        if (row) {
            dialogTitle.textContent = t('arrs.settings_edit_title', 'Edit Arr instance');
            form.elements.id.value = row.dataset.id || '';
            form.elements.revision.value = row.dataset.revision || '0';
            form.elements.service_type.value = row.dataset.serviceType || 'sonarr';
            form.elements.service_type.disabled = true;
            form.elements.display_name.value = row.dataset.displayName || '';
            form.elements.endpoint.value = row.dataset.endpoint || '';
            form.elements.external_url.value = row.dataset.externalUrl || '';
            form.elements.api_key.value = '';
            form.elements.api_key.placeholder = t('arrs.settings_api_key_keep', 'Leave blank to keep saved key');
            form.elements.verify_tls.checked = row.dataset.verifyTls !== '0';
            form.elements.enabled.checked = row.dataset.enabled !== '0';
            if (keyHelp) keyHelp.textContent = t('arrs.settings_api_key_edit_help', 'Leave blank to keep the currently saved API key.');
        } else {
            dialogTitle.textContent = t('arrs.settings_add', 'Add instance');
            form.reset();
            form.elements.id.value = '';
            form.elements.revision.value = '0';
            form.elements.service_type.value = 'sonarr';
            form.elements.service_type.disabled = false;
            form.elements.display_name.placeholder = 'Sonarr';
            form.elements.endpoint.placeholder = 'http://sonarr:8989';
            form.elements.api_key.placeholder = t('arrs.settings_api_key_placeholder', 'Paste API key');
            form.elements.verify_tls.checked = true;
            form.elements.enabled.checked = true;
            if (keyHelp) keyHelp.textContent = t('arrs.settings_api_key_help', 'Found under Settings, General, Security in Sonarr or Radarr. Stored server-side and never sent back to the browser.');
        }
        dialog.showModal();
    };

    if (typeSelect) {
        typeSelect.addEventListener('change', () => {
            if (form.elements.id.value) return;
            const isRadarr = typeSelect.value === 'radarr';
            form.elements.display_name.placeholder = isRadarr ? 'Radarr' : 'Sonarr';
            form.elements.endpoint.placeholder = isRadarr ? 'http://radarr:7878' : 'http://sonarr:8989';
            form.elements.external_url.placeholder = isRadarr ? 'https://radarr.example.com' : 'https://sonarr.example.com';
        });
    }

    if (addBtn) addBtn.addEventListener('click', () => openModal(null));
    if (cancelBtn) cancelBtn.addEventListener('click', () => dialog.close());
    if (closeBtn) closeBtn.addEventListener('click', () => dialog.close());

    if (testBtn) {
        testBtn.addEventListener('click', async () => {
            setStatus(dialogStatus, t('arrs.settings_testing', 'Testing connection...'));
            testBtn.disabled = true;
            try {
                const payload = {
                    action: 'test',
                    service_type: form.elements.service_type.value,
                    endpoint: form.elements.endpoint.value,
                    api_key: form.elements.api_key.value,
                    verify_tls: form.elements.verify_tls.checked,
                };
                if (form.elements.id.value) {
                    payload.id = form.elements.id.value;
                    payload.revision = Number(form.elements.revision.value);
                }
                const data = await api(payload);
                const msg = t('arrs.settings_test_ok', 'Connected to {app} {version}.', {
                    app: data.appName || form.elements.service_type.value,
                    version: data.version || '',
                }).replace('{app}', data.appName || '').replace('{version}', data.version || '').trim();
                setStatus(dialogStatus, msg, 'ok');
            } catch (err) {
                setStatus(dialogStatus, err.message, 'error');
            } finally {
                testBtn.disabled = false;
            }
        });
    }

    if (form) {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const isEdit = Boolean(form.elements.id.value);
            saveBtn.disabled = true;
            setStatus(dialogStatus, t('arrs.settings_saving', 'Saving...'));
            try {
                const payload = {
                    action: isEdit ? 'update' : 'create',
                    service_type: form.elements.service_type.value,
                    display_name: form.elements.display_name.value,
                    endpoint: form.elements.endpoint.value,
                    external_url: form.elements.external_url.value,
                    api_key: form.elements.api_key.value,
                    verify_tls: form.elements.verify_tls.checked,
                    enabled: form.elements.enabled.checked,
                };
                if (isEdit) {
                    payload.id = form.elements.id.value;
                    payload.revision = Number(form.elements.revision.value);
                }
                const data = await api(payload);
                renderList(data.connections || [], Number(data.enabled_count || 0));
                dialog.close();
                setStatus(statusEl, t('arrs.settings_saved', 'Saved. Refresh to update sidebar navigation.'), 'ok');
            } catch (err) {
                setStatus(dialogStatus, err.message, 'error');
            } finally {
                saveBtn.disabled = false;
            }
        });
    }

    if (listEl) {
        listEl.addEventListener('click', async (event) => {
            const btn = event.target.closest('button');
            const row = event.target.closest('[data-arrs-instance-row]');
            if (!btn || !row) return;

            const id = row.dataset.id || '';
            const revision = Number(row.dataset.revision || 0);

            if (btn.hasAttribute('data-arrs-edit-row')) {
                openModal(row);
                return;
            }

            if (btn.hasAttribute('data-arrs-test-row')) {
                btn.disabled = true;
                setStatus(statusEl, t('arrs.settings_testing', 'Testing connection...'));
                try {
                    const data = await api({ action: 'test', id, revision });
                    const msg = `${data.appName || ''} ${data.version || ''}`.trim();
                    setStatus(statusEl, `${row.dataset.displayName}: ${msg || 'OK'}`, 'ok');
                } catch (err) {
                    setStatus(statusEl, `${row.dataset.displayName}: ${err.message}`, 'error');
                } finally {
                    btn.disabled = false;
                }
                return;
            }

            if (btn.hasAttribute('data-arrs-toggle-row')) {
                btn.disabled = true;
                try {
                    const nextEnabled = row.dataset.enabled !== '1';
                    const data = await api({ action: 'toggle', id, revision, enabled: nextEnabled });
                    renderList(data.connections || [], Number(data.enabled_count || 0));
                    setStatus(statusEl, t('arrs.settings_saved', 'Saved.'), 'ok');
                } catch (err) {
                    setStatus(statusEl, err.message, 'error');
                } finally {
                    btn.disabled = false;
                }
                return;
            }

            if (btn.hasAttribute('data-arrs-delete-row')) {
                const name = row.dataset.displayName || id;
                if (!window.confirm(t('arrs.settings_delete_confirm', 'Remove {name} from Jellydash?').replace('{name}', name))) {
                    return;
                }
                btn.disabled = true;
                try {
                    const data = await api({ action: 'delete', id, revision });
                    renderList(data.connections || [], Number(data.enabled_count || 0));
                    setStatus(statusEl, t('arrs.settings_removed', 'Instance removed.'), 'ok');
                } catch (err) {
                    setStatus(statusEl, err.message, 'error');
                } finally {
                    btn.disabled = false;
                }
            }
        });
    }
})();
