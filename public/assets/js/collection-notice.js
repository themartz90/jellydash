(function () {
    'use strict';
    const notice = document.querySelector('[data-collection-notice]');
    const button = notice?.querySelector('[data-collection-dismiss]');
    if (!button) return;

    const key = 'jellydash:collection:v1:' + notice.dataset.collectionNotice;
    const ids = notice.dataset.interruptions.split(' ');

    function read() {
        try {
            const saved = JSON.parse(window.localStorage.getItem(key));
            if (Array.isArray(saved)) return saved.filter(id => typeof id === 'string').slice(-96);
        } catch (_) {
            // Storage can be disabled or cleared.
        }
        return [];
    }

    function display(dismissed) {
        notice.classList.toggle('is-dismissed', dismissed);
        button.hidden = dismissed;
    }

    function refresh() {
        const saved = read();
        display(ids.every(id => saved.includes(id)));
    }

    button.addEventListener('click', () => {
        // Only acknowledge the interruptions visible in this period, even on a historical page.
        const saved = read().filter(id => !ids.includes(id));
        try {
            window.localStorage.setItem(key, JSON.stringify(saved.concat(ids).slice(-96)));
        } catch (_) {
            // The button still works for the current page.
        }
        display(true);
        notice.focus({ preventScroll: true });
    });
    window.addEventListener('storage', event => { if (event.key === key || event.key === null) refresh(); });
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    refresh();
}());
