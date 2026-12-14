(() => {
    const endpoint = '/api/service-integrations.php';

    function setResult(el, text, isError = false) {
        if (!el) return;
        el.textContent = text;
        el.classList.toggle('is-error', isError);
        el.hidden = text === '';
    }

    function setBadge(el, state) {
        if (!el) return;
        el.classList.remove('is-environment', 'is-database', 'is-disabled', 'is-incomplete', 'is-unconfigured');
        el.classList.add('is-' + state);
        const label = el.dataset[state] || el.dataset.unconfigured || '';
        if (label) el.textContent = label;
    }

    function setSecretPlaceholder(input, source, hasSecret) {
        if (!input) return;
        if (source === 'database' && hasSecret) {
            input.placeholder = input.dataset.placeholderDatabase || '';
        } else if (source === 'environment' && hasSecret) {
            input.placeholder = input.dataset.placeholderEnvironment || '';
        } else {
            input.placeholder = input.dataset.placeholderEmpty || '';
        }
    }

    function setRemoveButton(button, canRestore, canRemove) {
        if (!button) return;
        if (canRestore) {
            button.textContent = button.dataset.labelRestore || button.textContent;
            button.hidden = false;
            return;
        }
        if (canRemove) {
            button.textContent = button.dataset.labelRemove || button.textContent;
            button.hidden = false;
            return;
        }
        button.hidden = true;
    }

    async function postAction(csrf, locale, payload) {
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrf,
                'X-Jellydash-Locale': locale,
            },
            body: JSON.stringify(payload),
        });
        let data = {};
        try {
            data = await response.json();
        } catch (e) {
            data = {};
        }
        if (!response.ok || !data.ok) {
            throw new Error(typeof data.error === 'string' && data.error ? data.error : '');
        }
        return data;
    }

    function setBusy(container, busy) {
        container.querySelectorAll('button').forEach((btn) => {
            btn.disabled = busy;
        });
    }

    // 1. Seerr connection card
    document.querySelectorAll('[data-seerr-connection]').forEach((root) => {
        const form = root.querySelector('[data-seerr-form]');
        const badge = root.querySelector('[data-integration-badge]');
        const sourceText = root.querySelector('[data-integration-source]');
        const resultEl = root.querySelector('[data-integration-result]');
        const testBtn = root.querySelector('[data-seerr-test]');
        const removeBtn = root.querySelector('[data-seerr-remove]');
        const secretInput = root.querySelector('[data-secret-input]');
        const permissionsWrap = root.closest('.service-integration-card')?.querySelector('[data-seerr-permissions-wrap]') || null;
        if (!form) return;

        const csrf = root.dataset.csrf || '';
        const locale = root.dataset.locale || 'en';

        function applySeerrState(seerr) {
            const state = seerr.status === 'disabled'
                ? 'disabled'
                : (seerr.source === 'database' ? 'database' : (seerr.source === 'environment' ? 'environment' : 'unconfigured'));
            root.dataset.revision = String(seerr.revision ?? 0);
            root.dataset.source = seerr.source || 'unconfigured';
            root.dataset.status = seerr.status || 'unconfigured';
            root.dataset.hasSecret = seerr.has_secret ? 'true' : 'false';
            setBadge(badge, state);
            if (sourceText) {
                sourceText.textContent = sourceText.dataset[state] || '';
            }
            const urlInput = form.elements.namedItem('url');
            const verifyInput = form.elements.namedItem('verify_ssl');
            const enabledInput = form.elements.namedItem('enabled');
            if (urlInput && 'value' in urlInput) urlInput.value = seerr.url || '';
            if (verifyInput && 'checked' in verifyInput) verifyInput.checked = Boolean(seerr.verify_ssl);
            if (enabledInput && 'checked' in enabledInput) enabledInput.checked = Boolean(seerr.enabled);
            if (secretInput) {
                secretInput.value = '';
                setSecretPlaceholder(secretInput, seerr.source, Boolean(seerr.has_secret));
            }
            setRemoveButton(removeBtn, Boolean(seerr.can_restore_environment), Boolean(seerr.can_remove));
            if (permissionsWrap) {
                permissionsWrap.hidden = !seerr.configured;
            }
        }

        function currentPayload(action) {
            const urlInput = form.elements.namedItem('url');
            const verifyInput = form.elements.namedItem('verify_ssl');
            const enabledInput = form.elements.namedItem('enabled');
            return {
                target: 'seerr',
                action,
                revision: Number(root.dataset.revision || '0'),
                url: urlInput && 'value' in urlInput ? urlInput.value : '',
                secret: secretInput ? secretInput.value : '',
                verifySsl: verifyInput && 'checked' in verifyInput ? Boolean(verifyInput.checked) : true,
                enabled: enabledInput && 'checked' in enabledInput ? Boolean(enabledInput.checked) : true,
            };
        }

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            setBusy(form, true);
            setResult(resultEl, resultEl?.dataset.saving || '');
            try {
                const data = await postAction(csrf, locale, currentPayload('save'));
                if (data.seerr) applySeerrState(data.seerr);
                setResult(resultEl, resultEl?.dataset.saved || '');
            } catch (error) {
                setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
            } finally {
                setBusy(form, false);
            }
        });

        testBtn?.addEventListener('click', async () => {
            setBusy(form, true);
            setResult(resultEl, resultEl?.dataset.testing || '');
            try {
                const data = await postAction(csrf, locale, currentPayload('test'));
                const okText = data.version && resultEl?.dataset.testOkVersion
                    ? resultEl.dataset.testOkVersion.replace('{version}', String(data.version))
                    : (resultEl?.dataset.testOk || '');
                setResult(resultEl, okText);
            } catch (error) {
                setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
            } finally {
                setBusy(form, false);
            }
        });

        removeBtn?.addEventListener('click', async () => {
            const wasRestore = removeBtn.textContent.trim() === (removeBtn.dataset.labelRestore || '').trim();
            setBusy(form, true);
            setResult(resultEl, resultEl?.dataset.saving || '');
            try {
                const data = await postAction(csrf, locale, {
                    target: 'seerr',
                    action: 'remove',
                    revision: Number(root.dataset.revision || '0'),
                });
                if (data.seerr) applySeerrState(data.seerr);
                setResult(resultEl, wasRestore ? (resultEl?.dataset.restored || '') : (resultEl?.dataset.removed || ''));
            } catch (error) {
                setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
            } finally {
                setBusy(form, false);
            }
        });
    });

    // 2. Notification channels card
    document.querySelectorAll('[data-notification-channels]').forEach((card) => {
        const csrf = card.dataset.csrf || '';
        const locale = card.dataset.locale || 'en';
        const activeBadge = card.querySelector('[data-notify-active-badge]');

        function updateActiveBadge(count) {
            if (!activeBadge) return;
            activeBadge.classList.remove('is-database', 'is-unconfigured');
            if (count > 0) {
                activeBadge.classList.add('is-database');
                activeBadge.textContent = (activeBadge.dataset.activeLabel || '{count}').replace('{count}', String(count));
            } else {
                activeBadge.classList.add('is-unconfigured');
                activeBadge.textContent = activeBadge.dataset.noneLabel || '';
            }
        }

        // Public dashboard URL (APP_URL)
        const appUrlForm = card.querySelector('[data-notify-app-url]');
        if (appUrlForm) {
            const badge = appUrlForm.querySelector('[data-integration-badge]');
            const resultEl = appUrlForm.querySelector('[data-integration-result]');
            const removeBtn = appUrlForm.querySelector('[data-app-url-remove]');
            const urlInput = appUrlForm.elements.namedItem('url');

            function applyAppUrl(appUrl) {
                appUrlForm.dataset.revision = String(appUrl.revision ?? 0);
                appUrlForm.dataset.source = appUrl.source || 'unconfigured';
                setBadge(badge, appUrl.source || 'unconfigured');
                if (urlInput && 'value' in urlInput) urlInput.value = appUrl.url || '';
                setRemoveButton(removeBtn, Boolean(appUrl.can_restore_environment), Boolean(appUrl.can_remove));
            }

            appUrlForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                setBusy(appUrlForm, true);
                setResult(resultEl, resultEl?.dataset.saving || '');
                try {
                    const data = await postAction(csrf, locale, {
                        target: 'app_url',
                        action: 'save',
                        revision: Number(appUrlForm.dataset.revision || '0'),
                        url: urlInput && 'value' in urlInput ? urlInput.value : '',
                    });
                    if (data.app_url) applyAppUrl(data.app_url);
                    setResult(resultEl, resultEl?.dataset.saved || '');
                } catch (error) {
                    setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
                } finally {
                    setBusy(appUrlForm, false);
                }
            });

            removeBtn?.addEventListener('click', async () => {
                const wasRestore = removeBtn.textContent.trim() === (removeBtn.dataset.labelRestore || '').trim();
                setBusy(appUrlForm, true);
                setResult(resultEl, resultEl?.dataset.saving || '');
                try {
                    const data = await postAction(csrf, locale, {
                        target: 'app_url',
                        action: 'remove',
                        revision: Number(appUrlForm.dataset.revision || '0'),
                    });
                    if (data.app_url) applyAppUrl(data.app_url);
                    setResult(resultEl, wasRestore ? (resultEl?.dataset.restored || '') : (resultEl?.dataset.removed || ''));
                } catch (error) {
                    setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
                } finally {
                    setBusy(appUrlForm, false);
                }
            });
        }

        // Individual notification channels
        card.querySelectorAll('[data-notify-channel]').forEach((item) => {
            const channel = item.dataset.notifyChannel || '';
            const toggleBtn = item.querySelector('[data-channel-toggle]');
            const panel = item.querySelector('[data-channel-panel]');
            const form = item.querySelector('[data-channel-form]');
            const badge = item.querySelector('[data-integration-badge]');
            const summaryEl = item.querySelector('[data-channel-summary]');
            const resultEl = item.querySelector('[data-integration-result]');
            const testBtn = item.querySelector('[data-channel-test]');
            const removeBtn = item.querySelector('[data-channel-remove]');
            const secretInput = item.querySelector('[data-secret-input]');
            const clearSecretWrap = item.querySelector('[data-clear-secret-wrap]');
            if (!form || !channel) return;

            function syncToggleLabel() {
                if (!toggleBtn || !panel) return;
                const open = !panel.hidden;
                toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open) {
                    toggleBtn.textContent = toggleBtn.dataset.labelClose || toggleBtn.textContent;
                } else {
                    const isUnconfigured = (item.dataset.source || 'unconfigured') === 'unconfigured';
                    toggleBtn.textContent = isUnconfigured
                        ? (toggleBtn.dataset.labelConfigure || toggleBtn.textContent)
                        : (toggleBtn.dataset.labelEdit || toggleBtn.textContent);
                }
            }

            toggleBtn?.addEventListener('click', () => {
                if (!panel) return;
                panel.hidden = !panel.hidden;
                item.classList.toggle('is-open', !panel.hidden);
                syncToggleLabel();
            });

            function collectFields() {
                const fields = {};
                form.querySelectorAll('input[name^="field_"]').forEach((input) => {
                    const key = input.name.slice('field_'.length);
                    fields[key] = input.value;
                });
                return fields;
            }

            function currentPayload(action) {
                const enabledInput = form.elements.namedItem('enabled');
                const clearInput = form.elements.namedItem('clear_secret');
                return {
                    target: channel,
                    action,
                    revision: Number(item.dataset.revision || '0'),
                    enabled: enabledInput && 'checked' in enabledInput ? Boolean(enabledInput.checked) : true,
                    fields: collectFields(),
                    secret: secretInput ? secretInput.value : '',
                    clearSecret: clearInput && 'checked' in clearInput ? Boolean(clearInput.checked) : false,
                };
            }

            function applyChannelState(data) {
                const state = data.status === 'disabled'
                    ? 'disabled'
                    : (data.status === 'incomplete'
                        ? 'incomplete'
                        : (data.source === 'database' ? 'database' : (data.source === 'environment' ? 'environment' : 'unconfigured')));
                item.dataset.revision = String(data.revision ?? 0);
                item.dataset.source = data.source || 'unconfigured';
                item.dataset.status = data.status || 'unconfigured';
                item.dataset.hasSecret = data.has_secret ? 'true' : 'false';
                setBadge(badge, state);

                if (summaryEl) {
                    summaryEl.textContent = data.summary || '';
                    summaryEl.hidden = !data.summary;
                }
                const fields = data.fields || {};
                form.querySelectorAll('input[name^="field_"]').forEach((input) => {
                    const key = input.name.slice('field_'.length);
                    input.value = typeof fields[key] === 'string' ? fields[key] : '';
                });
                const enabledInput = form.elements.namedItem('enabled');
                if (enabledInput && 'checked' in enabledInput) enabledInput.checked = Boolean(data.enabled);
                const clearInput = form.elements.namedItem('clear_secret');
                if (clearInput && 'checked' in clearInput) clearInput.checked = false;
                if (clearSecretWrap) {
                    clearSecretWrap.hidden = !(data.source === 'database' && data.has_secret);
                }
                if (secretInput) {
                    secretInput.value = '';
                    setSecretPlaceholder(secretInput, data.source, Boolean(data.has_secret));
                }
                setRemoveButton(removeBtn, Boolean(data.can_restore_environment), Boolean(data.can_remove));
                syncToggleLabel();
            }

            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                setBusy(form, true);
                setResult(resultEl, resultEl?.dataset.saving || '');
                try {
                    const data = await postAction(csrf, locale, currentPayload('save'));
                    if (data.channel) applyChannelState(data.channel);
                    if (typeof data.active_count === 'number') updateActiveBadge(data.active_count);
                    setResult(resultEl, resultEl?.dataset.saved || '');
                } catch (error) {
                    setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
                } finally {
                    setBusy(form, false);
                }
            });

            testBtn?.addEventListener('click', async () => {
                setBusy(form, true);
                setResult(resultEl, resultEl?.dataset.testing || '');
                try {
                    await postAction(csrf, locale, currentPayload('test'));
                    setResult(resultEl, resultEl?.dataset.testOk || '');
                } catch (error) {
                    setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
                } finally {
                    setBusy(form, false);
                }
            });

            removeBtn?.addEventListener('click', async () => {
                const wasRestore = removeBtn.textContent.trim() === (removeBtn.dataset.labelRestore || '').trim();
                setBusy(form, true);
                setResult(resultEl, resultEl?.dataset.saving || '');
                try {
                    const data = await postAction(csrf, locale, {
                        target: channel,
                        action: 'remove',
                        revision: Number(item.dataset.revision || '0'),
                    });
                    if (data.channel) applyChannelState(data.channel);
                    if (typeof data.active_count === 'number') updateActiveBadge(data.active_count);
                    setResult(resultEl, wasRestore ? (resultEl?.dataset.restored || '') : (resultEl?.dataset.removed || ''));
                } catch (error) {
                    setResult(resultEl, error.message || resultEl?.dataset.error || '', true);
                } finally {
                    setBusy(form, false);
                }
            });
        });
    });
})();
