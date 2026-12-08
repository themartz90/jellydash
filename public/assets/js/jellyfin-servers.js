(() => {
    'use strict';
    const root = document.querySelector('[data-secondary-servers]');
    if (!root) return;
    const list = root.querySelector('[data-server-list]');
    const listStatus = root.querySelector('[data-server-list-status]');
    const editor = root.querySelector('[data-server-editor]');
    const form = root.querySelector('[data-server-form]');
    const title = root.querySelector('[data-server-editor-title]');
    const result = root.querySelector('[data-server-result]');
    const field = (name) => form.elements.namedItem(name);
    let rows = [];
    let editing = null;
    let busy = false;
    function errorMessage(error, fallback) {
        if (error instanceof TypeError || error instanceof SyntaxError) return fallback;
        return error && typeof error.message === 'string' && error.message ? error.message : fallback;
    }
    function reloadSettings() {
        if (window.location?.pathname === '/settings' && window.location?.search === '?section=connections&saved=1' && typeof window.location.reload === 'function') {
            window.location.reload();
        } else if (typeof window.location?.assign === 'function') {
            window.location.assign('/settings?section=connections&saved=1');
        }
    }
    async function request(method, payload) {
        const response = await fetch('/api/jellyfin-servers.php', {method, credentials:'same-origin', cache:'no-store',
            headers:{'Content-Type':'application/json', 'X-CSRF-Token':root.dataset.csrf, 'X-Jellydash-Locale':root.dataset.locale},
            ...(payload ? {body:JSON.stringify(payload)} : {})});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(typeof data.error === 'string' ? data.error : listStatus.dataset.error);
        return data;
    }
    function draw(notice = '') {
        list.replaceChildren();
        listStatus.textContent = notice || (rows.length ? '' : listStatus.dataset.empty);
        for (const row of rows) {
            const item = document.createElement('li'); item.className = 'jellyfin-server-row';
            const description = document.createElement('div');
            const name = document.createElement('strong'); name.textContent = row.name;
            const address = document.createElement('small'); address.textContent = row.url;
            description.append(name, address);
            const state = document.createElement('span'); state.className = 'jellyfin-server-state';
            state.textContent = row.enabled ? listStatus.dataset.enabled : listStatus.dataset.disabled;
            const edit = document.createElement('button'); edit.type='button'; edit.className='settings-secondary-btn';
            edit.textContent = listStatus.dataset.edit; edit.setAttribute('aria-label', `${listStatus.dataset.edit}: ${row.name}`); edit.addEventListener('click', () => open(row));
            item.append(description, state, edit);
            if (row.enabled) {
                const exclusions = document.createElement('a');
                exclusions.href = '/settings?section=tracking&exclusions=' + encodeURIComponent(row.id) + '#server-exclusions';
                exclusions.textContent = root.dataset.exclusions;
                description.append(exclusions);
                const disable = document.createElement('button'); disable.type='button'; disable.className='settings-secondary-btn';
                disable.textContent = listStatus.dataset.disable;
                disable.setAttribute('aria-label', `${listStatus.dataset.disable}: ${row.name}`);
                disable.addEventListener('click', async () => {
                    if (busy || !window.confirm(listStatus.dataset.confirm)) return;
                    busy = true;
                    disable.disabled = true;
                    try { await request('POST', {action:'disable', id:row.id, revision:row.revision}); editor.hidden=true; reloadSettings(); }
                    catch (error) { listStatus.textContent = errorMessage(error, listStatus.dataset.error); disable.disabled = false; }
                    finally { busy = false; }
                });
                item.append(disable);
            }
            list.append(item);
        }
    }
    async function load(notice = '') {
        listStatus.textContent = listStatus.dataset.loading;
        try { const data = await request('GET'); rows = data.servers; draw(notice); }
        catch (error) { listStatus.textContent = errorMessage(error, listStatus.dataset.error); }
    }
    function open(row) {
        if (busy) return;
        editing = row;
        form.reset();
        title.textContent = row ? title.dataset.edit : title.dataset.add;
        field('name').value = row?.name || '';
        field('url').value = row?.url || '';
        field('linkUrl').value = row?.linkUrl || '';
        field('verifyTls').checked = row ? row.verifyTls : true;
        field('enabled').checked = row ? row.enabled : true;
        field('secret').required = !row?.hasSecret;
        editor.querySelector('[data-connection-secret-help]').textContent = row ? editor.dataset.editSecretHelp : editor.dataset.addSecretHelp;
        result.hidden = true;
        editor.hidden = false;
        field('name').focus();
    }
    async function submit(action) {
        if (busy) return;
        field('name').required = action !== 'test';
        const valid = form.reportValidity();
        field('name').required = true;
        if (!valid) return;
        busy = true;
        const controls = Array.from(form.querySelectorAll('button'));
        controls.forEach(button => { button.disabled = true; });
        result.hidden = false; result.classList.remove('is-error');
        result.textContent = action === 'test' ? result.dataset.testing : result.dataset.saving;
        const payload = {action, id:editing?.id || null, revision:editing?.revision || 0,
            name:field('name').value.trim(), url:field('url').value.trim(), linkUrl:field('linkUrl').value.trim(),
            secret:field('secret').value, verifyTls:field('verifyTls').checked, enabled:field('enabled').checked};
        try {
            const data = await request('POST', payload);
            result.textContent = action === 'test' ? result.dataset.testOk : result.dataset.saved;
            if (action === 'test' && data.name) result.textContent += ` ${result.dataset.reported}: ${data.name}`;
            if (action === 'test' && !field('name').value.trim() && data.name) field('name').value = data.name;
            if (action === 'save') {
                const navigationChanged = !editing || editing.enabled !== payload.enabled || editing.name !== payload.name;
                field('secret').value = '';
                editor.hidden = true;
                if (navigationChanged) { reloadSettings(); }
                else { await load(result.dataset.saved); }
            }
        } catch (error) { result.classList.add('is-error'); result.textContent = errorMessage(error, result.dataset.error); }
        finally { busy = false; controls.forEach(button => { button.disabled = false; }); }
    }
    root.querySelector('[data-server-add]').addEventListener('click', () => open(null));
    root.querySelector('[data-server-cancel]').addEventListener('click', () => { editor.hidden = true; field('secret').value = ''; });
    root.querySelector('[data-server-test]').addEventListener('click', () => submit('test'));
    form.addEventListener('submit', event => { event.preventDefault(); submit('save'); });
    load();
})();
