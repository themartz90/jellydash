// Registers the service worker so the app is installable as a standalone PWA
// (kept in an external file because the page CSP blocks inline scripts).
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register('/sw.js').catch(function () {});
    });

    const host = document.querySelector('[data-seerr-notification-host]');
    if (host) {
        const home = host.parentNode;
        const notice = host.querySelector('[data-seerr-notification]');
        const link = notice.querySelector('a');
        const status = host.querySelector('[data-seerr-notification-status]');
        const label = notice.querySelector('span');
        const requestLabel = label.textContent;
        const requestLink = link.textContent;
        const requestAria = notice.getAttribute('aria-label');
        let previousFocus = null;

        const currentRequest = () => document.querySelector('[data-seerr-dialog][open]')
            ? new URLSearchParams(location.search).get('request')
            : null;
        const placeNotice = () => {
            const modal = document.activeElement.closest('dialog:modal') ?? Array.from(document.querySelectorAll('dialog:modal')).at(-1);
            const destination = !notice.hidden && modal ? modal : home;
            if (host.parentNode !== destination) destination.prepend(host);
        };
        const observeDialogs = new MutationObserver((changes) => {
            if (!notice.hidden && changes.some(({ target }) => target.matches('dialog'))) placeNotice();
        });
        observeDialogs.observe(document.body, { subtree: true, attributes: true, attributeFilter: ['open'] });

        navigator.serviceWorker.addEventListener('message', (event) => {
            if (event.origin !== location.origin || event.source?.scriptURL !== new URL('/sw.js', location.origin).href) return;
            if (event.data?.type === 'jellydash:current-seerr-request' && event.ports[0]) {
                event.ports[0].postMessage(currentRequest());
                return;
            }
            const url = event.data?.url;
            const playback = event.data?.type === 'jellydash:playback' && typeof url === 'string'
                && /^\/now-playing\?server=(?:jellyfin-primary|[a-f0-9]{32})$/.test(url);
            if (!playback && event.data?.type !== 'jellydash:seerr-request') return;
            const id = typeof url === 'string' && /^\/jellyseerr\?request=([1-9]\d{0,15})$/.exec(url)?.[1];
            if (!playback && (!id || !Number.isSafeInteger(Number(id)) || id === currentRequest())) return;

            if (notice.hidden) previousFocus = document.activeElement;
            link.setAttribute('href', url);
            label.textContent = playback ? host.dataset.playbackLabel : requestLabel;
            link.textContent = playback ? host.dataset.playbackLink : requestLink;
            notice.setAttribute('aria-label', playback ? host.dataset.playbackLabel : requestAria);
            notice.hidden = false;
            placeNotice();
            const fallback = 'Seerr request #' + id + ' is ready to open.';
            status.textContent = playback ? host.dataset.playbackLabel
                : (window.JellydashI18n?.tOr?.('seerr.notification_ready', fallback, { id }) ?? fallback);
        });
        notice.querySelector('button').addEventListener('click', () => {
            notice.hidden = true;
            status.textContent = '';
            placeNotice();
            if (previousFocus?.isConnected) previousFocus.focus({ preventScroll: true });
        });
    }
}
