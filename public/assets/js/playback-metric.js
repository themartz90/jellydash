(() => {
    'use strict';

    const key = 'jellydash.playbackMetric';

    function init(onChange) {
        const group = document.querySelector('[data-playback-metric]');
        if (!group) return onChange('plays');

        const buttons = group.querySelectorAll('button[data-metric]');
        let current;
        function select(metric) {
            if (current === metric) return;
            current = metric;
            buttons.forEach(button => {
                const selected = button.dataset.metric === metric;
                button.setAttribute('aria-pressed', String(selected));
                button.classList.toggle('is-active', selected);
            });
            onChange(metric);
        }

        function restore() {
            let saved = current;
            try {
                saved = window.localStorage.getItem(key);
            } catch {
                // Keep the current selection when storage is disabled.
            }
            select(saved === 'time' ? 'time' : 'plays');
        }
        restore();
        window.addEventListener('pageshow', event => { if (event.persisted) restore(); });
        buttons.forEach(button => button.addEventListener('click', () => {
            const metric = button.dataset.metric;
            select(metric);
            try {
                window.localStorage.setItem(key, metric);
            } catch {
                // Keep the selection for this page.
            }
        }));
        group.hidden = false;
    }

    window.JellydashPlaybackMetric = { init };
})();
