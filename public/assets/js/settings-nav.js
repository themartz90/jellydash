'use strict';

(function () {
    var nav = document.querySelector('[data-settings-nav]');
    if (!nav) {
        return;
    }

    var tabs = Array.prototype.slice.call(nav.querySelectorAll('[data-settings-tab]'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('[data-settings-panel]'));
    if (tabs.length === 0 || panels.length === 0) {
        return;
    }

    var toggle = typeof nav.querySelector === 'function' ? nav.querySelector('[data-settings-nav-toggle]') : null;
    var currentLabel = typeof nav.querySelector === 'function' ? nav.querySelector('[data-settings-nav-current-label]') : null;
    var currentIcon = typeof nav.querySelector === 'function' ? nav.querySelector('[data-settings-nav-current-icon]') : null;
    var isOpen = false;

    if (toggle && nav.classList && typeof nav.classList.add === 'function') {
        nav.classList.add('is-enhanced');
    }

    var tabMap = {};
    var panelMap = {};
    tabs.forEach(function (tab) {
        var id = tab.getAttribute('data-settings-tab') || '';
        if (id) {
            tabMap[id] = tab;
        }
    });
    panels.forEach(function (panel) {
        var id = panel.getAttribute('data-settings-panel') || '';
        if (id) {
            panelMap[id] = panel;
        }
    });

    var hashSectionFallback = {
        'general': 'general',
        'settings-general': 'general',
        'accounts': 'accounts',
        'settings-accounts': 'accounts',
        'settings-accounts-list': 'accounts',
        'settings-password': 'accounts',
        'connections': 'connections',
        'settings-jellyfin': 'connections',
        'jellyfin-servers': 'connections',
        'settings-downloads': 'connections',
        'settings-seerr': 'connections',
        'notifications': 'notifications',
        'settings-notification-rules': 'notifications',
        'settings-notifications': 'notifications',
        'notification-devices': 'notifications',
        'tracking': 'tracking',
        'settings-short-plays': 'tracking',
        'settings-exclusions': 'tracking',
        'server-exclusions': 'tracking',
        'data': 'data',
        'import-history': 'data',
        'export-history': 'data',
        'artwork-recovery': 'data',
        'external-poster-review': 'data',
        'movie-recovery': 'data',
        'system': 'system',
        'system-status': 'system',
    };

    var activeId = '';

    function setOpen(open) {
        if (!toggle) {
            return;
        }
        isOpen = !!open;
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        if (nav.classList) {
            if (isOpen && typeof nav.classList.add === 'function') {
                nav.classList.add('is-open');
            } else if (!isOpen && typeof nav.classList.remove === 'function') {
                nav.classList.remove('is-open');
            }
        }
    }

    function syncTrigger(tab) {
        if (!tab) {
            return;
        }
        if (currentLabel) {
            var labelNode = typeof tab.querySelector === 'function' ? tab.querySelector('[data-settings-tab-label]') : null;
            var labelText = labelNode ? labelNode.textContent : tab.textContent;
            if (typeof labelText === 'string' && labelText.trim()) {
                currentLabel.textContent = labelText.trim();
            }
        }
        if (currentIcon && typeof tab.querySelector === 'function') {
            var iconSvg = tab.querySelector('[data-settings-tab-icon] svg');
            if (iconSvg && typeof iconSvg.cloneNode === 'function' && typeof currentIcon.replaceChildren === 'function') {
                currentIcon.replaceChildren(iconSvg.cloneNode(true));
            }
        }
    }

    function resolveSectionForHash(hash) {
        if (!hash) {
            return '';
        }
        var target = typeof document.getElementById === 'function' ? document.getElementById(hash) : null;
        if (target && typeof target.closest === 'function') {
            var panel = target.closest('[data-settings-panel]');
            var panelId = panel ? panel.getAttribute('data-settings-panel') : '';
            if (panelId && panelMap[panelId]) {
                return panelId;
            }
        }
        var mapped = hashSectionFallback[hash] || '';
        return mapped && panelMap[mapped] ? mapped : '';
    }

    function readQuerySection() {
        var search = (window.location && typeof window.location.search === 'string') ? window.location.search : '';
        if (!search || typeof URLSearchParams !== 'function') {
            return '';
        }
        var section = new URLSearchParams(search).get('section') || '';
        return section && panelMap[section] ? section : '';
    }

    function updateUrl(sectionId) {
        if (!window.history || typeof window.history.replaceState !== 'function') {
            return;
        }
        var pathname = (window.location && typeof window.location.pathname === 'string') ? window.location.pathname : '/settings';
        var search = (window.location && typeof window.location.search === 'string') ? window.location.search : '';
        var params = typeof URLSearchParams === 'function' ? new URLSearchParams(search) : null;
        if (!params) {
            return;
        }
        params.set('section', sectionId);
        params.delete('saved');
        params.delete('account_notice');
        params.delete('account_error');
        if (sectionId !== 'tracking') {
            params.delete('exclusions');
        }
        var query = params.toString();
        var nextUrl = pathname + (query ? '?' + query : '');
        try {
            window.history.replaceState({ section: sectionId }, '', nextUrl);
        } catch (_error) {
            // Ignore history restrictions in sandboxed environments.
        }
    }

    function activate(sectionId, options) {
        var opts = options || {};
        if (!sectionId || !panelMap[sectionId] || !tabMap[sectionId]) {
            return false;
        }
        Object.keys(panelMap).forEach(function (id) {
            panelMap[id].hidden = (id !== sectionId);
        });
        Object.keys(tabMap).forEach(function (id) {
            if (id === sectionId) {
                tabMap[id].setAttribute('aria-current', 'page');
            } else {
                tabMap[id].removeAttribute('aria-current');
            }
        });
        activeId = sectionId;
        syncTrigger(tabMap[sectionId]);
        if (opts.updateUrl) {
            updateUrl(sectionId);
        }
        return true;
    }

    function scrollTargetIntoView(hash) {
        if (!hash || typeof document.getElementById !== 'function') {
            return;
        }
        var target = document.getElementById(hash);
        if (target && typeof target.scrollIntoView === 'function') {
            try {
                target.scrollIntoView({ block: 'start' });
            } catch (_error) {
                target.scrollIntoView();
            }
        }
    }

    function syncFromHash() {
        var hash = (window.location && typeof window.location.hash === 'string')
            ? window.location.hash.replace(/^#/, '')
            : '';
        if (!hash) {
            return false;
        }
        var sectionId = resolveSectionForHash(hash);
        if (!sectionId) {
            return false;
        }
        activate(sectionId);
        setOpen(false);
        scrollTargetIntoView(hash);
        return true;
    }

    if (toggle) {
        toggle.addEventListener('click', function () {
            setOpen(!isOpen);
        });

        if (typeof document.addEventListener === 'function') {
            document.addEventListener('click', function (event) {
                if (!isOpen || !event || !event.target) {
                    return;
                }
                if (typeof nav.contains === 'function' && !nav.contains(event.target)) {
                    setOpen(false);
                }
            });
            document.addEventListener('keydown', function (event) {
                if (!isOpen || !event || event.key !== 'Escape') {
                    return;
                }
                setOpen(false);
                if (typeof toggle.focus === 'function') {
                    toggle.focus();
                }
            });
        }
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function (event) {
            if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (typeof event.button === 'number' && event.button !== 0))) {
                return;
            }
            var sectionId = tab.getAttribute('data-settings-tab') || '';
            if (!sectionId || !panelMap[sectionId]) {
                return;
            }
            if (event && typeof event.preventDefault === 'function') {
                event.preventDefault();
            }
            setOpen(false);
            if (sectionId !== activeId) {
                activate(sectionId, { updateUrl: true });
            }
        });
    });

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('hashchange', syncFromHash);
        window.addEventListener('popstate', function () {
            if (!syncFromHash()) {
                var fromQuery = readQuerySection();
                if (fromQuery) {
                    activate(fromQuery);
                    setOpen(false);
                }
            }
        });
    }

    if (!syncFromHash()) {
        var initial = readQuerySection();
        if (!initial) {
            tabs.forEach(function (tab) {
                if (!initial && tab.getAttribute('aria-current') === 'page') {
                    initial = tab.getAttribute('data-settings-tab') || '';
                }
            });
        }
        if (!initial) {
            initial = tabs[0].getAttribute('data-settings-tab') || '';
        }
        activate(initial);
    }
})();
