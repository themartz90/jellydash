(() => {
    'use strict';
    const root = document.querySelector('[data-jellyfin-connection]');
    if (!root) return;
    const form = root.querySelector('[data-jellyfin-form]');
    const status = root.querySelector('[data-jellyfin-result]');
    const source = root.querySelector('[data-jellyfin-source]');
    const badge = root.querySelector('[data-jellyfin-badge]');
    const restore = root.querySelector('[data-jellyfin-restore]');
    const buttons = Array.from(form.querySelectorAll('button'));
    const field = (name) => form.elements.namedItem(name);
    function update(connection) {
        if (!connection) return;
        field('url').value = connection.url;
        field('linkUrl').value = connection.linkUrl;
        field('verifyTls').checked = connection.verifyTls;
        field('secret').value = '';
        field('secret').required = !connection.hasSecret;
        root.dataset.revision = String(connection.revision);
        root.dataset.source = connection.source;
        source.textContent = source.dataset[connection.source] || '';
        if (badge) {
            badge.textContent = badge.dataset[connection.source] || '';
            badge.className = 'jellyfin-source-pill is-' + connection.source;
        }
        restore.hidden = !connection.canRestoreEnvironment;
    }
    async function send(action) {
        if (action !== 'restore' && !form.reportValidity()) return;
        buttons.forEach((button) => { button.disabled = true; });
        status.hidden = false;
        status.textContent = action === 'test' ? status.dataset.testing : status.dataset.saving;
        status.classList.remove('is-error');
        const body = { action, revision: Number(root.dataset.revision) };
        if (action !== 'restore') {
            Object.assign(body, { url: field('url').value.trim(), linkUrl: field('linkUrl').value.trim(), verifyTls: field('verifyTls').checked, secret: field('secret').value });
        }
        try {
            const response = await fetch('/api/jellyfin-connection.php', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': field('csrf_token').value, 'X-Jellydash-Locale': root.dataset.locale },
                body: JSON.stringify(body),
            });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(typeof data.error === 'string' ? data.error : status.dataset.error);
            if (action !== 'test') update(data.connection);
            status.textContent = action === 'test' ? status.dataset.testOk : action === 'restore' ? status.dataset.restored : status.dataset.saved;
            if (action === 'save' && root.dataset.onboarding === 'true') window.location.assign(root.dataset.nextUrl || '/now-playing');
        } catch (error) {
            status.classList.add('is-error');
            status.textContent = error instanceof TypeError || error instanceof SyntaxError ? status.dataset.error : (error.message || status.dataset.error);
        } finally {
            buttons.forEach((button) => { button.disabled = false; });
        }
    }
    form.addEventListener('submit', (event) => { event.preventDefault(); send('save'); });
    root.querySelector('[data-jellyfin-test]').addEventListener('click', () => send('test'));
    restore.addEventListener('click', () => send('restore'));
})();
