(function () {
    const root = document.querySelector('[data-update-status]');
    const openButton = document.querySelector('[data-release-changes]');
    const openLabel = document.querySelector('[data-release-changes-label]');
    const dialog = document.querySelector('[data-release-dialog]');

    if (!root || !openButton || !openLabel || !dialog || typeof dialog.showModal !== 'function') {
        return;
    }

    const version = String(root.dataset.appVersion || '').trim();
    if (!/^\d+\.\d+\.\d+$/.test(version)) {
        return;
    }

    const versionLabel = dialog.querySelector('[data-release-version]');
    const title = dialog.querySelector('[data-release-title]');
    const summary = dialog.querySelector('[data-release-summary]');
    const highlights = dialog.querySelector('[data-release-highlights]');
    const links = dialog.querySelector('[data-release-links]');
    const closeButtons = dialog.querySelectorAll('[data-release-close]');

    if (!versionLabel || !title || !summary || !highlights || !links || closeButtons.length === 0) {
        return;
    }

    const storageKey = 'jellydash.release-highlights.seen.' + version;
    const upgradeReady = window.jellydashUpgradeReady instanceof Promise
        ? window.jellydashUpgradeReady
        : Promise.resolve();

    function wasSeen() {
        try {
            return window.localStorage.getItem(storageKey) === '1';
        } catch (error) {
            return true;
        }
    }

    function rememberSeen() {
        try {
            window.localStorage.setItem(storageKey, '1');
        } catch (error) {
            // Storage can be blocked. Manual opening still works.
        }
    }

    function validLink(link) {
        if (!link || typeof link.label !== 'string' || typeof link.url !== 'string') {
            return false;
        }

        try {
            const url = new URL(link.url);

            return url.protocol === 'https:'
                && url.hostname === 'github.com'
                && url.pathname.startsWith('/themartz90/jellydash/');
        } catch (error) {
            return false;
        }
    }

    function validPayload(payload) {
        return payload
            && payload.version === version
            && typeof payload.auto_show === 'boolean'
            && typeof payload.title === 'string'
            && payload.title.trim() !== ''
            && typeof payload.summary === 'string'
            && payload.summary.trim() !== ''
            && Array.isArray(payload.highlights)
            && payload.highlights.length > 0
            && payload.highlights.every((item) => typeof item === 'string' && item.trim() !== '')
            && Array.isArray(payload.links)
            && payload.links.length > 0
            && payload.links.every(validLink);
    }

    function localized(key, fallback, params) {
        if (dialog.dataset && dialog.dataset.localized === 'true' && window.JellydashI18n && typeof window.JellydashI18n.t === 'function') {
            try {
                const result = window.JellydashI18n.t(key, params || {});
                if (typeof result === 'string' && result && result !== key) return result;
            } catch (error) { /* Use canonical English when payloads are unavailable. */ }
        }
        return fallback;
    }

    function translatedCopy(payload) {
        let source;
        try { source = JSON.parse(dialog.dataset.releaseSource || 'null'); } catch (error) { return payload; }
        if (!source || payload.title !== source.title || payload.summary !== source.summary
            || JSON.stringify(payload.highlights) !== JSON.stringify(source.highlights)
            || JSON.stringify(payload.links.map((item) => item.label)) !== JSON.stringify(source.labels)) return payload;
        const prefix = 'release_dialog.v' + payload.version.replace(/\./g, '_') + '_';
        const keys = ['title', 'summary', ...payload.highlights.map((_, i) => 'highlight_' + (i + 1)), ...payload.links.map((_, i) => 'link_' + (i + 1))];
        const values = keys.map((key) => source.translations && source.translations[prefix + key]);
        if (values.some((value) => typeof value !== 'string' || !value)) return payload;
        let index = 0;
        return { ...payload, title: values[index++], summary: values[index++],
            highlights: payload.highlights.map(() => values[index++]),
            links: payload.links.map((link) => ({ ...link, label: values[index++] })) };
    }

    function render(payload) {
        payload = translatedCopy(payload);
        versionLabel.textContent = 'Jellydash v' + payload.version;
        title.textContent = payload.title;
        summary.textContent = payload.summary;
        highlights.replaceChildren();
        links.replaceChildren();

        payload.highlights.forEach((item) => {
            const row = document.createElement('li');
            row.textContent = item;
            highlights.appendChild(row);
        });

        payload.links.forEach((item) => {
            const link = document.createElement('a');
            link.href = item.url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = item.label;
            links.appendChild(link);
        });

        openLabel.textContent = localized('shell.see_version_changes', 'See v' + payload.version + ' changes', { version: payload.version });
        openButton.hidden = false;

        openButton.addEventListener('click', () => {
            dialog.showModal();
        });
    }

    closeButtons.forEach((button) => {
        button.addEventListener('click', () => dialog.close());
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    fetch('/assets/release-highlights/' + encodeURIComponent(version) + '.json', {
        headers: { Accept: 'application/json' },
        cache: 'no-store',
    })
        .then((response) => {
            if (!response.ok) {
                throw new Error('Release highlights request failed with HTTP ' + response.status);
            }

            return response.json();
        })
        .then((payload) => {
            if (!validPayload(payload)) {
                return;
            }

            render(payload);
            upgradeReady.then(() => {
                if (payload.auto_show && !wasSeen() && !dialog.open
                    && !document.querySelector('[data-history-library-upgrade][open]')) {
                    rememberSeen();
                    dialog.showModal();
                }
            });
        })
        .catch(() => {});
}());
