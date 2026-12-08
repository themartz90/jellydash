(() => {
    'use strict';
    const body = document.body;
    if (!body || body.dataset.multiServerNavigation !== 'true') return;
    const key = 'jellydash-tab-server';
    const maxAge = 12 * 60 * 60 * 1000;
    let remembered = '';
    let known = [];
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (saved && typeof saved.id === 'string' && Number.isFinite(saved.time) && saved.time <= Date.now() && Date.now() - saved.time < maxAge) remembered = saved.id;
        else sessionStorage.removeItem(key);
        const current = body.dataset.jellyfinServerId || '';
        known = JSON.parse(body.dataset.jellyfinKnownServers || '[]');
        if (Array.isArray(known) && known.length && remembered && !known.some(server => server.id === remembered)) {
            remembered = '';
            sessionStorage.removeItem(key);
        }
        if (current && Array.isArray(known) && known.some(server => server.id === current)) {
            remembered = current;
            sessionStorage.setItem(key, JSON.stringify({id:current,time:Date.now()}));
        }
    } catch (_) {
        remembered = body.dataset.jellyfinServerId || '';
    }
    for (const link of document.querySelectorAll('[data-scoped-nav]')) {
        try {
            const url = new URL(link.getAttribute('href'), window.location.href);
            if (url.origin !== window.location.origin) continue;
            let destination = remembered;
            if (link.dataset.scopedNav === 'server-activity' && !known.some(server => server.id === destination && server.enabled)) {
                destination = known.find(server => server.enabled)?.id || '';
            }
            if (destination) url.searchParams.set('server', destination);
            else url.searchParams.delete('server');
            link.setAttribute('href', url.pathname + url.search + url.hash);
        } catch (_) { /* Leave the server-provided link unchanged. */ }
    }
})();
