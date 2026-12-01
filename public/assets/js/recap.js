(function () {
    'use strict';

    const defaultDetail = 'Select a day to see its watch time and History.';
    const days = Array.from(document.querySelectorAll('[data-day-detail]'));
    const detail = document.querySelector('[data-chart-detail]');
    const picker = document.querySelector('[data-day-picker]');
    const panel = document.querySelector('[data-day-history]');
    const label = panel?.querySelector('[data-day-history-label]');
    const summary = panel?.querySelector('[data-day-history-summary]');
    const status = panel?.querySelector('[data-day-history-status]');
    const list = panel?.querySelector('[data-day-plays]');
    const more = panel?.querySelector('[data-day-more]');
    // Loaded pages per day, so going back to a day does not request it again.
    const loaded = new Map();
    let selected = null;
    let controller = null;
    let pending = 0;

    const text = (tag, className, value) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        element.textContent = value;
        return element;
    };

    const entryElement = (entry) => {
        const item = document.createElement('li');
        item.className = 'recap-day-play';

        const avatar = text('span', 'watcher-avatar', entry.initials || 'U');
        if (entry.avatarUrl) {
            avatar.style.background = 'linear-gradient(135deg, #7c5cff, #b06bff)';
            const image = document.createElement('img');
            image.className = 'watcher-avatar-image';
            image.setAttribute('data-avatar-img', '');
            image.alt = '';
            image.src = entry.avatarUrl;
            avatar.append(image);
        }

        const poster = document.createElement('span');
        poster.className = 'recap-day-play-poster';
        if (entry.poster) {
            const image = document.createElement('img');
            image.alt = '';
            image.width = 28;
            image.height = 42;
            image.loading = 'lazy';
            image.addEventListener('error', () => { image.hidden = true; });
            image.src = entry.poster;
            poster.append(image);
        }

        const copy = document.createElement('span');
        copy.className = 'recap-day-play-copy';
        copy.append(text('strong', '', entry.title), text('small', '', `${entry.user} · ${entry.detail}`));

        const duration = text('span', 'recap-day-play-duration', entry.duration);
        if (entry.estimated) duration.append(text('small', '', 'estimated'));

        item.append(text('span', 'recap-day-play-time', entry.time), avatar, poster, copy, duration);
        return item;
    };

    const showStatus = (message) => {
        status.textContent = message;
        status.hidden = message === '';
    };

    const render = (state) => {
        list.replaceChildren(...state.entries.map(entryElement));
        more.textContent = 'Load more';
        more.hidden = !state.hasMore;
        showStatus(state.entries.length === 0 ? 'No plays to show for this day.' : '');
    };

    const request = async (day, page) => {
        controller?.abort();
        controller = new AbortController();
        const params = new URLSearchParams({ month: panel.dataset.month, day: String(day), page: String(page) });
        if (panel.dataset.viewer) params.set('viewer', panel.dataset.viewer);
        const response = await fetch(`/api/recap-day.php?${params}`, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(payload.error || 'History for this day could not be loaded.');
        return payload;
    };

    const load = async (day, page) => {
        more.hidden = true;
        showStatus(page === 1 ? 'Loading History…' : 'Loading more…');
        panel.setAttribute('aria-busy', 'true');
        try {
            const payload = await request(day, page);
            if (selected !== day) return;
            const previous = loaded.get(day);
            const state = {
                entries: page === 1 || !previous ? payload.entries : previous.entries.concat(payload.entries),
                page: payload.page,
                hasMore: payload.hasMore,
            };
            loaded.set(day, state);
            render(state);
        } catch (error) {
            if (error.name === 'AbortError' || selected !== day) return;
            showStatus(error.message);
            more.textContent = 'Try again';
            more.hidden = false;
            more.dataset.retryPage = String(page);
        } finally {
            if (selected === day) panel.removeAttribute('aria-busy');
        }
    };

    const openHistory = (button, { delay = 0 } = {}) => {
        window.clearTimeout(pending);
        controller?.abort();
        panel?.removeAttribute('aria-busy');
        const day = button.dataset.day ? Number(button.dataset.day) : null;
        selected = day;
        if (!panel || day === null) {
            if (panel) panel.hidden = true;
            return;
        }
        label.textContent = button.dataset.dayLabel;
        summary.textContent = button.dataset.daySummary;
        panel.hidden = false;
        delete more.dataset.retryPage;
        const state = loaded.get(day);
        if (state) {
            render(state);
            return;
        }
        list.replaceChildren();
        // Arrow keys can move through several days quickly; only fetch the one they stop on.
        if (delay > 0) {
            more.hidden = true;
            showStatus('Loading History…');
            pending = window.setTimeout(() => load(day, 1), delay);
        } else {
            load(day, 1);
        }
    };

    const select = (index, options) => {
        const button = days[index];
        days.forEach((day) => {
            day.classList.toggle('is-selected', day === button);
            day.tabIndex = day === button ? 0 : -1;
        });
        detail.textContent = button.dataset.dayDetail;
        if (picker) picker.value = String(index);
        openHistory(button, options);
    };

    const clearSelection = () => {
        window.clearTimeout(pending);
        controller?.abort();
        selected = null;
        panel?.removeAttribute('aria-busy');
        days.forEach((day) => day.classList.remove('is-selected'));
        detail.textContent = defaultDetail;
        if (picker) picker.value = '';
        if (panel) panel.hidden = true;
    };

    days.forEach((day, index) => {
        day.addEventListener('click', () => select(index));
        // The chart is a single tab stop: arrow keys move between days, so Tab
        // from the selected day goes on to its History instead of the next day.
        day.addEventListener('keydown', (event) => {
            const target = {
                ArrowRight: index + 1,
                ArrowDown: index + 1,
                ArrowLeft: index - 1,
                ArrowUp: index - 1,
                Home: 0,
                End: days.length - 1,
            }[event.key];
            if (target === undefined) return;
            event.preventDefault();
            const next = Math.max(0, Math.min(days.length - 1, target));
            days[next].focus();
            select(next, { delay: 250 });
        });
    });

    panel?.querySelector('[data-day-history-close]')?.addEventListener('click', () => {
        const button = days.find((day) => day.classList.contains('is-selected'));
        clearSelection();
        button?.focus();
    });

    more?.addEventListener('click', () => {
        if (selected === null) return;
        const retry = more.dataset.retryPage;
        delete more.dataset.retryPage;
        load(selected, retry ? Number(retry) : (loaded.get(selected)?.page ?? 0) + 1);
    });

    document.querySelectorAll('.recap-page img:not([data-avatar-img])').forEach((poster) => {
        poster.addEventListener('error', () => { poster.hidden = true; });
        if (poster.complete && poster.naturalWidth === 0) poster.hidden = true;
    });

    picker?.addEventListener('change', (event) => {
        if (event.target.value !== '') {
            select(Number(event.target.value));
        } else {
            clearSelection();
        }
    });
})();
