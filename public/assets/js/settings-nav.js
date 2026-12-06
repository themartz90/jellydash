'use strict';

(function () {
    var nav = document.querySelector('[data-settings-nav]');
    if (!nav) {
        return;
    }

    var links = Array.prototype.slice.call(nav.querySelectorAll('a[href^="#"]'));
    if (links.length === 0) {
        return;
    }

    var entries = [];
    links.forEach(function (link) {
        var href = link.getAttribute('href') || '';
        var id = href.slice(1);
        var target = id ? document.getElementById(id) : null;
        if (target) {
            entries.push({ id: id, link: link, target: target });
        }
    });
    if (entries.length === 0) {
        return;
    }

    var activeId = '';

    function setActive(id, revealLink) {
        if (!id || id === activeId) {
            return;
        }
        var matched = null;
        entries.forEach(function (entry) {
            if (entry.id === id) {
                entry.link.setAttribute('aria-current', 'location');
                matched = entry.link;
            } else {
                entry.link.removeAttribute('aria-current');
            }
        });
        if (!matched) {
            return;
        }
        activeId = id;
        if (revealLink && typeof matched.scrollIntoView === 'function') {
            try {
                matched.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            } catch (_error) {
                // Older engines without options support can skip horizontal reveal.
            }
        }
    }

    function syncFromHash() {
        var hash = (window.location && typeof window.location.hash === 'string')
            ? window.location.hash.replace(/^#/, '')
            : '';
        if (hash && entries.some(function (entry) { return entry.id === hash; })) {
            setActive(hash, true);
            return true;
        }
        return false;
    }

    function syncFromScroll() {
        var threshold = 110;
        var chosen = entries[0].id;
        for (var i = 0; i < entries.length; i++) {
            var rect = entries[i].target.getBoundingClientRect();
            if (rect.top <= threshold) {
                chosen = entries[i].id;
            }
        }
        setActive(chosen, false);
    }

    links.forEach(function (link) {
        link.addEventListener('click', function () {
            var id = (link.getAttribute('href') || '').slice(1);
            if (id) {
                setActive(id, false);
            }
        });
    });

    window.addEventListener('hashchange', syncFromHash);

    var ticking = false;
    window.addEventListener('scroll', function () {
        if (ticking) {
            return;
        }
        ticking = true;
        var schedule = typeof window.requestAnimationFrame === 'function'
            ? window.requestAnimationFrame
            : function (cb) { return window.setTimeout(cb, 16); };
        schedule(function () {
            ticking = false;
            syncFromScroll();
        });
    }, { passive: true });

    if (!syncFromHash()) {
        syncFromScroll();
    }
})();
