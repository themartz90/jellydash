(function () {
    'use strict';
    var i18n = window.JellydashI18n;
    var t = (key, fallback, params) => i18n?.tOr?.('movie_recovery.' + key, fallback, params) ?? fallback;
    var locale = document.documentElement?.lang;
    var localeHeaders = locale ? { 'X-Jellydash-Locale': locale } : {};

    var panel = document.querySelector('[data-movie-recovery]');
    var notice = document.querySelector('[data-movie-recovery-notice]');
    var csrf = document.querySelector('meta[name="csrf-token"]');
    if (!csrf || !csrf.content || (!panel && !notice)) return;
    var page = 1;
    var pages = 1;
    var timer = null;
    var queue = Promise.resolve();
    var generation = 0;
    var acting = false;
    var stopped = false;
    var suspended = false;
    var lastRendered = '';

    function find(name) { return panel && panel.querySelector('[data-movie-recovery-' + name + ']'); }
    function node(tag, text, className) {
        var element = document.createElement(tag);
        if (text) element.textContent = text;
        if (className) element.className = className;
        return element;
    }

    function movieTitle(title, id, removed = false) {
        if (typeof title === 'string' && title.trim() !== '') return title;
        const identifier = String(id ?? '');
        return removed
            ? t('removed_movie_id', 'Removed movie #' + identifier, { id: identifier })
            : t('movie_id', 'Movie #' + identifier, { id: identifier });
    }

    function titleWithYear(title, year) {
        return year ? title + ' (' + year + ')' : title;
    }
    function actionButton(label, action, sourceId, targetId) {
        var button = node('button', label, 'settings-secondary-btn');
        button.type = 'button';
        button.dataset.recoveryAction = action;
        button.dataset.sourceId = sourceId;
        if (targetId) button.dataset.targetId = targetId;
        return button;
    }
    function emptyPage(list, total, label) {
        if (!total || list.children.length) return;
        list.appendChild(node('p', t('empty_page', 'No ' + label + ' on this page.', { list: label })));
        var button = node('button', t("go_to_page_1", 'Go to page 1'), 'settings-secondary-btn');
        button.type = 'button';
        button.dataset.recoveryPage = '1';
        button.setAttribute('aria-label', t('goto_first', 'Go to page 1 of ' + label, { list: label }));
        list.appendChild(button);
    }
    function requestError(message, status) {
        return Object.assign(new Error(message), { userMessage: message, status });
    }

    function request(action, data) {
        var controller = new AbortController();
        var timeout = window.setTimeout(function () { controller.abort(); }, 25000);
        var options = { credentials: 'same-origin', cache: 'no-store', signal: controller.signal, headers: localeHeaders };
        if (action) {
            options.method = 'POST';
            options.headers = { ...localeHeaders, 'Content-Type': 'application/json', 'X-CSRF-Token': csrf.content };
            options.body = JSON.stringify(Object.assign({ action: action }, data || {}));
        }
        return fetch('/api/movie-recovery.php?page=' + page, options).then(function (response) {
            if (response.status === 401 || response.status === 403 || response.status === 419) stopped = true;
            return response.json().catch(function () {
                throw requestError(t('response_invalid', 'Movie replacements returned an unreadable response. Try again.'), response.status);
            }).then(function (body) {
                if (!response.ok) {
                    var error = requestError(typeof body?.error === 'string' && body.error ? body.error : t('movie_replacements_could_not_be_checked', 'Movie replacements could not be checked.'));
                    error.status = response.status;
                    throw error;
                }
                if (!body || typeof body.state !== 'string' || !Array.isArray(body.suggestions)) {
                    throw requestError(t("movie_replacements_returned_an_incomplete_response", 'Movie replacements returned an incomplete response.'));
                }
                return body;
            });
        }).finally(function () { window.clearTimeout(timeout); });
    }
    function enqueue(action, data) {
        var result = queue.then(function () { return request(action, data); });
        queue = result.catch(function () {});
        return result;
    }
    function render(data, force) {
        if (notice) {
            notice.hidden = !data.suggestionCount;
            var count = Number(data.suggestionCount) || 0;
            var key = 'statistics.movie_recovery_notice';
            var wording = window.JellydashI18n?.t(key, { count: count });
            notice.textContent = wording && wording !== key ? wording : count === 1
                ? 'A removed movie has a possible replacement. Review it in Settings.'
                : count + ' removed movies have possible replacements. Review them in Settings.';
        }
        if (!panel) return;
        find('status').textContent = data.message || t("movie_replacement_checks_run_automatically", 'Movie replacement checks run automatically.');
        var signature = JSON.stringify([data.suggestions, data.repairs, data.dismissed, data.page, data.pages,
            data.suggestionCount, data.repairCount, data.dismissedCount]);
        var focusedList = ['suggestions', 'repairs', 'dismissed'].some(function (name) {
            return find(name).contains(document.activeElement);
        });
        if (!force && (signature === lastRendered || focusedList)) return;
        lastRendered = signature;
        var suggestions = find('suggestions');
        suggestions.replaceChildren();
        data.suggestions.forEach(function (item) {
            var card = node('article', '', 'movie-recovery-item');
            const source = titleWithYear(movieTitle(item.sourceTitle, item.sourceId, true), item.sourceYear);
            card.appendChild(node('h3', source));
            card.appendChild(node('p', t('saved_plays', item.plays + (item.plays === 1 ? ' saved play. Choose the same movie to reconnect it.' : ' saved plays. Choose the same movie to reconnect them.'), { count: item.plays })));
            item.candidates.forEach(function (candidate) {
                var row = node('div', '', 'movie-recovery-candidate');
                var poster = node('img');
                poster.alt = '';
                poster.loading = 'lazy';
                poster.src = '/api/image.php?item=' + encodeURIComponent(candidate.id) + '&type=Primary&maxWidth=120' + (locale ? '&locale=' + encodeURIComponent(locale) : '');
                row.appendChild(poster);
                var copy = node('div');
                const title = movieTitle(candidate.title, candidate.id);
                copy.appendChild(node('strong', title));
                if (candidate.year) copy.appendChild(node('small', String(candidate.year)));
                var button = actionButton(t("use_this_movie", 'Use this movie'), 'confirm', item.sourceId, candidate.id);
                var target = titleWithYear(title, candidate.year);
                button.setAttribute('aria-label', t('reconnect_label', 'Reconnect ' + source + ' to ' + target, { source, target }));
                copy.appendChild(button);
                row.appendChild(copy);
                card.appendChild(row);
            });
            card.appendChild(actionButton(t("keep_separate", 'Keep separate'), 'dismiss', item.sourceId));
            suggestions.appendChild(card);
        });
        emptyPage(suggestions, data.suggestionCount, t('list_suggestions', 'suggestions'));
        var repairs = find('repairs');
        repairs.replaceChildren();
        (data.repairs || []).forEach(function (item) {
            var card = node('article', '', 'movie-recovery-item');
            const title = movieTitle(item.targetTitle || item.sourceTitle, item.targetId || item.sourceId);
            card.appendChild(node('h3', titleWithYear(title, item.targetYear || item.sourceYear)));
            card.appendChild(node('p', item.automatic ? t("reconnected_automatically_undo_keeps_these_entries_separate", 'Reconnected automatically. Undo keeps these entries separate until you choose to check them again.') : t("reconnected_after_confirmation_every_original_play_is", 'Reconnected after confirmation. Every original play is still saved.')));
            if (item.needsReview) card.appendChild(node('p', t("new_history_conflicts_with_this_movie_group", 'New history conflicts with this movie group. Review the mapping before checking again.')));
            if (item.undoMode === 'remove') {
                card.appendChild(node('p', t("the_previous_group_was_not_recorded_removing", 'The previous group was not recorded. Removing this mapping keeps other mappings as they are.')));
            }
            card.appendChild(actionButton(item.undoMode === 'remove' ? t("remove_mapping", 'Remove mapping') : t("undo", 'Undo'), item.undoMode === 'remove' ? 'remove' : 'undo', item.sourceId, item.undoMode === 'remove' ? item.targetId : null));
            repairs.appendChild(card);
        });
        emptyPage(repairs, data.repairCount, t('list_repairs', 'reconnected movies'));
        find('repairs-wrap').hidden = !data.repairCount;
        find('repairs-label').textContent = t('reconnected_count', 'Reconnected movies (' + (data.repairCount || 0) + ')', { count: data.repairCount || 0 });
        var dismissed = find('dismissed');
        dismissed.replaceChildren();
        (data.dismissed || []).forEach(function (item) {
            var card = node('article', '', 'movie-recovery-item');
            card.appendChild(node('h3', titleWithYear(movieTitle(item.sourceTitle, item.sourceId, true), item.sourceYear)));
            card.appendChild(actionButton(t("check_again", 'Check again'), 'resume', item.sourceId));
            dismissed.appendChild(card);
        });
        emptyPage(dismissed, data.dismissedCount, t('list_dismissed', 'kept-separate movies'));
        find('dismissed-wrap').hidden = !data.dismissedCount;
        find('dismissed-label').textContent = t('kept_separate_count', 'Kept separate (' + (data.dismissedCount || 0) + ')', { count: data.dismissedCount || 0 });
        page = data.page || 1;
        pages = data.pages || 1;
        find('pager').hidden = data.pages <= 1;
        find('page').textContent = t('page', 'Page ' + page + ' of ' + pages, { page, pages });
        find('prev').disabled = page <= 1;
        find('next').disabled = page >= data.pages;
    }
    function showError(error) {
        if (!panel) return;
        var message = find('error');
        message.hidden = false;
        message.textContent = error.name === 'AbortError' ? t("the_check_took_too_long_it_will", 'The check took too long. It will retry automatically.') : error.userMessage || t('movie_replacements_could_not_be_checked', 'Movie replacements could not be checked.');
    }
    function schedule(delay) {
        window.clearTimeout(timer);
        if (!stopped && !suspended) timer = window.setTimeout(tick, delay);
    }
    function tick() {
        if (document.hidden || acting) { schedule(15000); return; }
        var revision = generation;
        enqueue('check').then(function (data) {
            if (revision !== generation) return;
            if (panel) find('error').hidden = true;
            render(data, false);
            schedule(['scanning', 'recovering', 'pending', 'checking'].indexOf(data.state) >= 0 ? 4000 : 60000);
        }).catch(function (error) {
            if (revision !== generation) return;
            showError(error);
            schedule(60000);
        });
    }
    if (panel) panel.addEventListener('click', function (event) {
        var button = event.target.closest('button');
        if (!button || !panel.contains(button) || acting) return;
        var action = button.dataset.recoveryAction;
        if (!action && !button.dataset.recoveryPage && button !== find('refresh') && button !== find('prev') && button !== find('next')) return;
        var previousPage = page;
        if (button === find('prev')) page = Math.max(1, page - 1);
        if (button === find('next')) page += 1;
        if (button.dataset.recoveryPage) page = Number(button.dataset.recoveryPage);
        acting = true;
        generation += 1;
        window.clearTimeout(timer);
        button.disabled = true;
        find('error').hidden = true;
        enqueue(action || (button === find('refresh') ? 'check' : null), { sourceId: button.dataset.sourceId, targetId: button.dataset.targetId }).then(function (data) {
            render(data, true);
            if (action || button.dataset.recoveryPage) document.getElementById('movie-recovery-title').focus({ preventScroll: true });
        }).catch(function (error) {
            page = previousPage;
            showError(error);
            if (action && error.status === 409) {
                return enqueue(null).then(function (data) {
                    render(data, true);
                    if (!button.isConnected) document.getElementById('movie-recovery-title').focus({ preventScroll: true });
                }).catch(function () {});
            }
        }).finally(function () {
            acting = false;
            if (button.isConnected && button !== find('prev') && button !== find('next')) button.disabled = false;
            find('prev').disabled = page <= 1;
            find('next').disabled = page >= pages;
            schedule(4000);
        });
    });
    window.addEventListener('pagehide', function () { suspended = true; window.clearTimeout(timer); });
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        suspended = false;
        schedule(1500);
    });
    schedule(1500);
}());
