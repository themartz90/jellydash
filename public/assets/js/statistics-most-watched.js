(() => {
    const disclosure = document.querySelector('[data-most-watched]');

    function loadPosters() {
        document.querySelectorAll('[data-playback-view]:not([hidden]) [data-deferred-poster]').forEach(poster => {
            if (poster.closest('[data-most-watched]') && !disclosure?.open) return;
            const background = poster.getAttribute('data-deferred-poster');
            if (background) {
                poster.style.backgroundImage = background;
            }
            poster.removeAttribute('data-deferred-poster');
        });
    }

    if (disclosure) disclosure.addEventListener('toggle', loadPosters);
    window.JellydashPlaybackMetric?.init(metric => {
        document.querySelectorAll('[data-playback-view]').forEach(view => {
            view.hidden = view.dataset.playbackView !== metric;
        });
        loadPosters();
    });
    loadPosters();
})();
