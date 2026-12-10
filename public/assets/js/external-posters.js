(function () {
    'use strict';
    var i18n = window.JellydashI18n;
    var t = (key, fallback, params) => i18n?.tOr?.('external_posters.' + key, fallback, params) ?? fallback;
    var locale = document.documentElement?.lang;
    var localeHeaders = locale ? { 'X-Jellydash-Locale': locale } : {};
    var number = (value, digits) => i18n?.number?.(value, digits) ?? (digits === undefined ? String(value) : value.toFixed(digits));
    function linkedTitles(count) { return t('linked_titles', count + ' linked title' + (count === 1 ? '' : 's'), { count }); }
    function mediaKind(kind) {
        return kind === 'Series' ? t('tv_series', 'TV series') : kind === 'Movie' ? t('movie', 'Movie') : kind || t('result', 'Result');
    }

    var panel = document.querySelector('[data-external-posters]');
    var csrf = document.querySelector('meta[name="csrf-token"]');
    if (!panel || !csrf || !csrf.content) return;

    var endpoint = '/api/external-posters.php';
    var page = 1;
    var pages = 1;
    var statusData = null;
    var busy = false;
    var stopped = false;
    var authExpired = false;
    var statusSequence = 0;
    var statusController = null;
    var pollTimer = null;
    var searchSequence = 0;
    var activeSearches = new Map();
    var groupStates = new Map();
    var openGroups = new Set();
    var previewQueue = [];
    var activePreviewRecords = new Set();
    var activePreviews = 0;

    function find(name) {
        return panel.querySelector('[data-external-' + name + ']');
    }

    function node(tag, text, className) {
        var element = document.createElement(tag);
        if (text !== undefined && text !== null) element.textContent = String(text);
        if (className) element.className = className;
        return element;
    }

    function button(label, action, key) {
        var element = node('button', label, 'settings-secondary-btn');
        element.type = 'button';
        element.dataset.externalAction = action;
        if (key) {
            element.dataset.externalKey = key;
            element.dataset.externalFocusKey = action + '-' + key;
        } else {
            element.dataset.externalFocusKey = action;
        }
        return element;
    }

    function errorMessage(body, fallback) {
        return body && typeof body.error === 'string' && body.error.trim() !== '' ? body.error : fallback;
    }

    function requestError(message, status) {
        return Object.assign(new Error(message), { userMessage: message, status });
    }

    function request(url, action, payload, signal) {
        var controller = new AbortController();
        var externalSignal = signal || null;
        var abortFromCaller = function () { controller.abort(); };
        if (externalSignal) {
            if (externalSignal.aborted) controller.abort();
            else externalSignal.addEventListener('abort', abortFromCaller, { once: true });
        }
        var timeout = window.setTimeout(function () { controller.abort(); }, 25000);
        signal = controller.signal;
        var options = { credentials: 'same-origin', cache: 'no-store', signal: signal, headers: localeHeaders };
        if (action) {
            options.method = 'POST';
            options.headers = { ...localeHeaders, 'Content-Type': 'application/json', 'X-CSRF-Token': csrf.content };
            options.body = JSON.stringify(Object.assign({ action: action }, payload || {}));
        }
        return fetch(url, options).then(function (response) {
            if (!signal.aborted && (response.status === 401 || response.status === 403 || response.status === 419)) {
                authExpired = true;
                stopped = true;
            }
            return response.json().catch(function () { throw requestError(t('online_poster_status_could_not_be_read', 'Online poster status could not be read.'), response.status); }).then(function (body) {
                if (!response.ok) {
                    var error = requestError(errorMessage(body, t("the_online_poster_request_failed", 'The online poster request failed.')));
                    error.status = response.status;
                    throw error;
                }
                return body;
            });
        }).finally(function () {
            window.clearTimeout(timeout);
            if (externalSignal) externalSignal.removeEventListener('abort', abortFromCaller);
        });
    }

    function validStatus(data) {
        function isRecord(value) {
            return value !== null && typeof value === 'object' && !Array.isArray(value);
        }
        function hasId(value) {
            return typeof value === 'string' && value !== '';
        }
        function hasTextFields(row, fields) {
            return fields.every(function (field) { return row[field] == null || typeof row[field] === 'string'; });
        }
        function validSelection(entry) {
            return isRecord(entry) && hasId(entry.fingerprint) && Array.isArray(entry.ids) && entry.ids.every(hasId);
        }
        return isRecord(data)
            && typeof data.enabled === 'boolean'
            && Number.isInteger(data.configRevision)
            && isRecord(data.source) && typeof data.source.blocked === 'boolean'
            && typeof data.source.confirmed === 'boolean' && hasTextFields(data.source, ['error'])
            && Number.isInteger(data.noticeCount)
            && Array.isArray(data.review) && data.review.every(function (group) {
                return validSelection(group) && hasId(group.key) && hasTextFields(group, ['title', 'library', 'kind', 'reason'])
                    && Number.isInteger(group.count) && Number.isInteger(group.snoozedUntil)
                    && Array.isArray(group.items) && group.items.every(function (item) {
                        return isRecord(item) && hasId(item.id) && hasTextFields(item, ['title']);
                    })
                    && (group.discovery == null || (isRecord(group.discovery) && Number.isInteger(group.discovery.count)
                        && typeof group.discovery.status === 'string'));
            })
            && Array.isArray(data.jobs) && data.jobs.every(function (job) {
                return validSelection(job) && hasTextFields(job, ['title', 'selectedTitle', 'state', 'error']);
            })
            && Array.isArray(data.assets) && data.assets.every(function (asset) {
                return isRecord(asset) && hasId(asset.key) && hasId(asset.fingerprint)
                    && hasTextFields(asset, ['title', 'kind', 'providerId', 'imageUrl'])
                    && Number.isInteger(asset.bodySize) && Number.isInteger(asset.refCount);
            })
            && Number.isInteger(data.page) && Number.isInteger(data.pages);
    }

    function groupSignature(group) {
        return String(group.fingerprint || '') + '|' + (Array.isArray(group.ids) ? group.ids.join('|') : '');
    }

    function groupState(group) {
        var key = String(group.key || group.fingerprint || '');
        var signature = groupSignature(group);
        var current = groupStates.get(key);
        if (!current || current.signature !== signature) {
            if (current && current.controller) current.controller.abort();
            current = {
                signature: signature,
                selectedIds: Array.isArray(group.ids) && group.ids.length === 1 ? [String(group.ids[0])] : [],
                query: String(group.title || ''),
                candidates: [],
                chosenToken: '',
                searchError: '',
                resultSource: '',
                resultQuery: '',
                controller: null,
                sequence: 0,
            };
            groupStates.set(key, current);
        }
        return { key: key, state: current };
    }

    function clearGroupSearch(state) {
        if (state.controller) state.controller.abort();
        state.controller = null;
        state.candidates = [];
        state.chosenToken = '';
        state.searchError = '';
        state.resultSource = '';
        state.resultQuery = '';
    }

    function cancelSearches() {
        activeSearches.forEach(function (controller) { controller.abort(); });
        activeSearches.clear();
        groupStates.forEach(function (state) {
            if (state.controller) state.controller.abort();
            state.controller = null;
        });
    }

    function safePreviewUrl(value) {
        if (typeof value !== 'string' || value === '') return '';
        try {
            var url = new URL(value, window.location.href);
            if (url.origin !== window.location.origin) return '';
            if (locale && url.pathname === '/api/image.php' && !url.searchParams.has('locale')) url.searchParams.set('locale', locale);
            return url.href;
        } catch (error) {
            return '';
        }
    }

    function finishPreview(record, failed) {
        if (record.finished) return;
        record.finished = true;
        window.clearTimeout(record.timeout);
        record.image.onload = null;
        record.image.onerror = null;
        activePreviewRecords.delete(record);
        activePreviews = Math.max(0, activePreviews - 1);
        if (failed) {
            record.image.removeAttribute('src');
            record.image.hidden = true;
        }
        pumpPreviewQueue();
    }

    function pumpPreviewQueue() {
        activePreviewRecords.forEach(function (record) {
            if (!record.image.isConnected) {
                record.image.removeAttribute('src');
                finishPreview(record, false);
            }
        });
        previewQueue = previewQueue.filter(function (record) { return record.image.isConnected; });
        while (activePreviews < 2 && previewQueue.length > 0) {
            let record = previewQueue.shift();
            if (!record.image.isConnected) continue;
            activePreviews += 1;
            activePreviewRecords.add(record);
            record.image.loading = 'eager';
            record.image.onload = function () { finishPreview(record, false); };
            record.image.onerror = function () { finishPreview(record, true); };
            record.timeout = window.setTimeout(function () { finishPreview(record, true); }, 15000);
            record.image.src = record.url;
        }
    }

    function queuePreview(image, url) {
        if (!url) return;
        previewQueue.push({ image: image, url: url, timeout: null, finished: false });
    }

    function formatBytes(value) {
        var bytes = Number.isFinite(Number(value)) ? Math.max(0, Number(value)) : 0;
        if (bytes < 1024) return t('bytes', Math.round(bytes) + ' bytes', { count: Math.round(bytes) });
        var amount = bytes / 1024;
        var unit = 'KiB';
        if (amount >= 1024) {
            amount /= 1024;
            unit = 'MiB';
        }
        return number(amount, amount >= 10 ? 0 : 1) + ' ' + unit;
    }

    function displayError(message) {
        var element = find('error');
        element.textContent = message || '';
        element.hidden = !message;
    }

    function sourceErrorText(error) {
        var messages = {
            source_changed: t("jellyfin_identity_changed_online_recovery_is_paused", 'Jellyfin identity changed. Online recovery is paused until you review the connection.'),
            server_changed: t("jellyfin_identity_changed_online_recovery_is_paused", 'Jellyfin identity changed. Online recovery is paused until you review the connection.'),
            request_failed: t("jellyfin_could_not_be_reached_saved_online", 'Jellyfin could not be reached. Saved online posters remain stored.'),
            provider_unavailable: t("the_online_metadata_provider_is_unavailable_you", 'The online metadata provider is unavailable. You can retry later.'),
            storage_limit: t("the_storage_limit_prevented_new_saves_existing", 'The storage limit prevented new saves. Existing saved posters are kept.'),
            capacity: t("the_storage_limit_prevented_new_saves_existing", 'The storage limit prevented new saves. Existing saved posters are kept.'),
        };
        return messages[String(error)] || t("online_poster_recovery_reported_an_operational_issue", 'Online poster recovery reported an operational issue. Saved copies remain stored.');
    }

    function renderNotices(data) {
        var notices = find('notices');
        notices.replaceChildren();
        if (data.source.blocked) {
            notices.appendChild(node('p', sourceErrorText(data.source.error || 'source_changed'), 'external-posters-warning is-blocked'));
        } else if (data.source.confirmed === false) {
            var legacy = node('p', t("older_history_still_needs_a_server_identity", 'Older History still needs a server identity check before online recovery can use it.'), 'external-posters-warning');
            var link = node('a', t("review_existing_saved_posters", 'Review existing saved posters'));
            link.href = '#artwork-recovery';
            legacy.appendChild(document.createTextNode(' '));
            legacy.appendChild(link);
            notices.appendChild(legacy);
        } else if (data.source.error) {
            notices.appendChild(node('p', sourceErrorText(data.source.error), 'external-posters-warning'));
        }
        if (!data.enabled) {
            notices.appendChild(node('p', t("online_recovery_is_off_saved_online_posters", 'Online recovery is off. Saved online posters stay available until cleared or expired. No new provider requests will start.'), 'external-posters-notice'));
        }
        if (Number(data.noticeCount) > 0) {
            notices.appendChild(node('p', t('matches_need_review', Number(data.noticeCount) + ' poster ' + (Number(data.noticeCount) === 1 ? 'match needs' : 'matches need') + ' review.', { count: Number(data.noticeCount) }), 'external-posters-notice'));
        }
    }

    function renderGroup(group, index) {
        var details = node('details', null, 'external-posters-group');
        var keyState = groupState(group);
        var key = keyState.key;
        var state = keyState.state;
        details.dataset.externalGroup = key;
        details.open = openGroups.has(key);

        var summary = node('summary');
        summary.textContent = (group.title || t("untitled_media", 'Untitled media')) + ' (' + mediaKind(group.kind) + ')';
        details.appendChild(summary);

        var meta = node('p', null, 'external-posters-group-meta');
        meta.textContent = (group.library ? group.library + ' · ' : '') + t('affected_count', Number(group.count || 0) + ' affected History item' + (Number(group.count) === 1 ? '' : 's'), { count: Number(group.count || 0) });
        details.appendChild(meta);
        if (Number(group.snoozedUntil || 0) > Math.floor(Date.now() / 1000)) {
            details.appendChild(node('p', t("skipped_for_7_days_this_choice_is", 'Skipped for 7 days. This choice is shared across managers.'), 'external-posters-notice'));
        }
        var shown = Array.isArray(group.ids) ? group.ids.length : 0;
        var total = Number(group.totalCount ?? group.count ?? 0);
        if (total > shown) {
            details.appendChild(node('p', t('group_partial', 'Showing the first ' + shown + ' of ' + total + ' History items.', { shown, total }), 'external-posters-group-meta'));
        }
        var reason = group.reasonCode === 'batch_limited'
            ? t('review_batch_limited', 'Remaining items appear as these are reviewed or skipped.')
            : group.reasonCode === 'verify_title'
                ? t('review_verify_title', 'Choose the correct title before saving a poster.')
                : group.reason;
        if (reason) details.appendChild(node('p', reason, 'external-posters-group-meta'));

        var itemLabels = new Map();
        (Array.isArray(group.items) ? group.items : []).forEach(function (item) {
            if (item && typeof item.id === 'string') itemLabels.set(item.id, String(item.title || item.id));
        });
        var choices = node('fieldset', null, 'external-posters-items');
        var legend = node('legend', group.ids && group.ids.length > 1 ? t("choose_the_history_items_for_this_match", 'Choose the History items for this match') : t("affected_history_item", 'Affected History item'));
        choices.appendChild(legend);
        (Array.isArray(group.ids) ? group.ids : []).forEach(function (id, itemIndex) {
            id = String(id);
            var label = node('label', null, 'external-posters-item-choice');
            var input = node('input');
            input.type = 'checkbox';
            input.value = id;
            input.name = 'external-items-' + index;
            input.dataset.externalItemGroup = key;
            input.checked = state.selectedIds.indexOf(id) !== -1;
            label.appendChild(input);
            label.appendChild(node('span', itemLabels.get(id) || id));
            choices.appendChild(label);
        });
        details.appendChild(choices);

        var form = node('form', null, 'external-posters-search');
        form.dataset.externalSearch = key;
        var queryId = 'external-query-' + index;
        var queryLabel = node('label', t("search_title_online", 'Search title online'));
        queryLabel.setAttribute('for', queryId);
        var query = node('input');
        query.type = 'search';
        query.id = queryId;
        query.name = 'query';
        query.maxLength = 160;
        query.value = state.query;
        query.dataset.externalQuery = key;
        queryLabel.appendChild(query);
        form.appendChild(queryLabel);
        var search = button(t("search_online", 'Search online'), 'search', key);
        search.disabled = busy || !dataEnabled() || Boolean(statusData && statusData.source.blocked);
        form.appendChild(search);
        details.appendChild(form);

        if (group.discovery) {
            var discovered = group.discovery;
            var discoveryText = discovered.status === 'ready'
                ? t('found_suggestions', Number(discovered.count) + (Number(discovered.count) === 1 ? ' suggestion' : ' suggestions') + ' found for the saved title. Choose affected items, then review the results.', { count: Number(discovered.count) })
                : (discovered.status === 'empty' ? t("the_automatic_lookup_returned_no_usable_suggestions", 'The automatic lookup returned no usable suggestions. Try another title or its original name.')
                    : (discovered.status === 'unavailable' ? t("the_automatic_lookup_could_not_complete_it", 'The automatic lookup could not complete. It will retry later, or you can search by title.')
                        : (discovered.status === 'paused' ? t("automatic_title_lookup_is_paused_you_can", 'Automatic title lookup is paused. You can resume recovery when ready.')
                            : (discovered.status === 'manual' ? t("this_entry_needs_manual_review_search_by", 'This entry needs manual review. Search by title or its original name.')
                                : t("automatic_title_lookup_is_waiting_for_a", 'Automatic title lookup is waiting for a background check. You can also search now.')))));
            details.appendChild(node('p', discoveryText, 'external-posters-group-meta'));
            if (discovered.status === 'ready' && Number(discovered.count) > 0) {
                var reviewSuggestions = button(t("review_suggestions", 'Review suggestions'), 'suggestions', key);
                reviewSuggestions.disabled = busy || !dataEnabled() || Boolean(statusData && statusData.source.blocked);
                details.appendChild(reviewSuggestions);
            }
        }

        if (state.searchError) {
            var searchError = node('p', state.searchError, 'external-posters-error');
            searchError.dataset.externalSearchError = key;
            details.appendChild(searchError);
        }
        if (state.candidates.length) {
            if (state.resultSource === 'discovery') details.appendChild(node('p', t('suggestions_for', 'Suggestions for saved title: ' + state.resultQuery + '. Confirm the correct title before saving.', { title: state.resultQuery }), 'external-posters-notice'));
            var results = node('div', null, 'external-posters-candidates');
            results.dataset.externalCandidates = key;
            state.candidates.forEach(function (candidate, candidateIndex) {
                var card = node('div', null, 'external-posters-candidate');
                var preview = safePreviewUrl(candidate.previewUrl);
                if (preview) {
                    var image = node('img');
                    image.alt = '';
                    image.dataset.externalPreview = key + '-' + candidateIndex;
                    queuePreview(image, preview);
                    card.appendChild(image);
                }
                var copy = node('div', null, 'external-posters-candidate-copy');
                var label = node('label', null, 'external-posters-candidate-choice');
                var radio = node('input');
                radio.type = 'radio';
                radio.name = 'external-candidate-' + index;
                radio.value = String(candidate.token || '');
                radio.dataset.externalCandidateGroup = key;
                radio.checked = state.chosenToken !== '' && state.chosenToken === radio.value;
                label.appendChild(radio);
                var title = String(candidate.title || t("untitled_result", 'Untitled result'));
                var detail = title + (candidate.year ? ' (' + String(candidate.year) + ')' : '') + ' · ' + mediaKind(candidate.kind || group.kind) + ' · TMDB';
                label.appendChild(node('span', detail));
                copy.appendChild(label);
                if (Array.isArray(candidate.recordedYears) && candidate.recordedYears.length > 0) {
                    var years = candidate.recordedYears.join(', ');
                    var covered = Number(candidate.yearCoverage || 0);
                    var total = Number(candidate.selectedCount || 0);
                    var evidence = t('year_evidence', 'Recorded year' + (candidate.recordedYears.length === 1 ? '' : 's') + ': ' + years + ' (' + covered + ' of ' + total + ' selected entries).', {
                        count: candidate.recordedYears.length, years, covered, total,
                    });
                    if (candidate.year && candidate.recordedYears.indexOf(Number(candidate.year)) === -1) evidence += ' ' + t('different_year', 'The result has a different year.');
                    copy.appendChild(node('small', evidence));
                }
                card.appendChild(copy);
                results.appendChild(card);
            });
            details.appendChild(results);
            var use = button(t("use_selected_poster", 'Use selected poster'), 'select', key);
            use.disabled = busy || state.chosenToken === '' || state.selectedIds.length === 0;
            details.appendChild(use);
        } else if (state.searchError) {
            var retrySearch = button(t("retry_search", 'Retry search'), 'retry-search', key);
            retrySearch.disabled = busy;
            details.appendChild(retrySearch);
        }

        var actions = node('div', null, 'external-posters-actions');
        var snooze = button(t("skip_for_7_days", 'Skip for 7 days'), 'snooze', key);
        snooze.disabled = busy;
        snooze.setAttribute('aria-label', total > shown
            ? t('skip_batch_label', 'Skip the ' + shown + ' items shown for 7 days.', { count: shown })
            : t('skip_this_poster_match_for_7_days', 'Skip this poster match for 7 days. This is shared across managers.'));
        actions.appendChild(snooze);
        var allSuppressed = (group.ids || []).length > 0 && (group.ids || []).every(function (id) {
            return (statusData.jobs || []).some(function (job) { return job.state === 'suppressed' && job.ids.indexOf(id) !== -1; });
        });
        var suppress = button(allSuppressed ? t("resume_online_recovery", 'Resume online recovery') : t("keep_placeholder", 'Keep placeholder'), 'suppress', key);
        if (total > shown) {
            suppress.setAttribute('aria-label', allSuppressed
                ? t('resume_batch_label', 'Resume online recovery for the ' + shown + ' items shown.', { count: shown })
                : t('placeholder_batch_label', 'Keep placeholders for the ' + shown + ' items shown.', { count: shown }));
        }
        suppress.dataset.externalSuppressed = allSuppressed ? 'false' : 'true';
        suppress.disabled = busy;
        actions.appendChild(suppress);
        details.appendChild(actions);
        return details;
    }

    function dataEnabled() {
        return Boolean(statusData && statusData.enabled);
    }

    function renderJob(job, index) {
        var article = node('article', null, 'external-posters-job');
        var heading = String(job.title || job.selectedTitle || t("selected_poster", 'Selected poster'));
        article.appendChild(node('h4', heading));
        var stateText = {
            pending: t("saving_poster", 'Saving poster…'),
            saved: t("poster_saved", 'Poster saved.'),
            suppressed: t("keeping_the_placeholder_for_this_item", 'Keeping the placeholder for this item.'),
            present: t("jellyfin_has_its_own_poster_which_keeps", 'Jellyfin has its own poster, which keeps priority.'),
            review: t("this_match_still_needs_review", 'This match still needs review.'),
            waiting: t("waiting_for_the_next_automatic_poster_check", 'Waiting for the next automatic poster check.'),
        }[job.state] || t("online_poster_status_is_pending", 'Online poster status is pending.');
        article.appendChild(node('p', stateText));
        if (job.selectedTitle) article.appendChild(node('small', t('selected_poster_label', 'Selected poster: ' + String(job.selectedTitle), { title: String(job.selectedTitle) })));
        if (job.error) {
            var reasons = {
                throttled: t("the_provider_asked_jellydash_to_wait_before", 'The provider asked Jellydash to wait before trying again.'),
                capacity: t("there_is_no_room_for_another_saved", 'There is no room for another saved image.'),
                request_failed: t("jellyfin_or_the_image_provider_could_not", 'Jellyfin or the image provider could not be reached.'),
                invalid_image: t("the_downloaded_image_could_not_be_validated", 'The downloaded image could not be validated.'),
                oversized: t("the_image_exceeded_the_poster_size_limit", 'The image exceeded the poster size limit.'),
                decoder_missing: t("php_needs_gd_enabled_to_validate_posters", 'PHP needs GD enabled to validate posters.'),
                no_exact_match: t("the_provider_did_not_return_a_single", 'The provider did not return a single verified match.'),
                selection_changed: t("the_provider_now_returns_a_different_poster", 'The provider now returns a different poster. Review the match again.'),
            };
            var prefix = job.state === 'waiting' ? t('recovery_delayed', 'Automatic recovery is delayed.') + ' '
                : (job.state === 'saved' ? t('renewal_delayed', 'The saved poster is available, but renewal is delayed.') + ' ' : t('selected_not_saved', 'The selected poster has not been saved yet.') + ' ');
            article.appendChild(node('p', prefix + (reasons[String(job.error)] || t('retry_later', 'A later check will try again.')), 'external-posters-error'));
        }
        if (job.state === 'pending' && job.error) {
            var retry = button(t("retry_poster_download", 'Retry poster download'), 'retry-job', 'job-' + index);
            retry.dataset.externalJob = String(index);
            article.appendChild(retry);
        }
        if (job.state === 'suppressed') {
            var resume = button(t("resume_online_recovery", 'Resume online recovery'), 'resume-job', 'job-' + index);
            resume.dataset.externalJob = String(index);
            article.appendChild(resume);
        }
        if (job.state === 'saved' || job.state === 'present' || job.state === 'pending') {
            var unlink = button(t("remove_match", 'Remove match'), 'unlink-job', 'job-' + index);
            unlink.dataset.externalJob = String(index);
            article.appendChild(unlink);
        }
        return article;
    }

    function renderAsset(asset, index) {
        var article = node('article', null, 'external-posters-asset');
        var row = node('div', null, 'external-posters-asset-row');
        var imageUrl = safePreviewUrl(asset.imageUrl);
        if (imageUrl) {
            var image = node('img', null, 'external-posters-asset-preview');
            image.alt = t('preview_title', String(asset.title || t('saved_poster', 'Saved poster')) + ' preview', { title: String(asset.title || t('saved_poster', 'Saved poster')) });
            queuePreview(image, imageUrl);
            row.appendChild(image);
        }
        var copy = node('div', null, 'external-posters-asset-copy');
        copy.appendChild(node('h4', asset.title || t("saved_online_image", 'Saved online image')));
        var kind = mediaKind(asset.kind);
        copy.appendChild(node('small', kind + ' · TMDB ' + String(asset.providerId || '') + ' · ' + formatBytes(asset.bodySize) + ' · ' + linkedTitles(Number(asset.refCount || 0))));
        var clear = button(t("clear_image_everywhere", 'Clear image everywhere'), 'clear-asset', 'asset-' + index);
        clear.dataset.externalAsset = String(index);
        copy.appendChild(clear);
        row.appendChild(copy);
        article.appendChild(row);
        return article;
    }

    function render(data, focusKey) {
        statusData = data;
        page = data.page;
        pages = Math.max(1, data.pages);
        var attention = Math.max(0, Number(data.noticeCount) || 0);
        var badge = document.querySelector('[data-external-review-badge]');
        var settingsLink = document.querySelector('[data-external-review-nav]');
        if (badge) {
            badge.hidden = attention === 0;
            var i18n = window.JellydashI18n;
            badge.textContent = i18n?.number(attention) ?? String(attention);
            badge.setAttribute('aria-label', i18n?.t('shell.poster_review_count', { count: attention })
                ?? attention + (attention === 1 ? ' poster match to review' : ' poster matches to review'));
        }
        if (settingsLink) {
            settingsLink.href = attention > 0 ? '/settings?section=data#external-poster-review' : '/settings';
            settingsLink.setAttribute('aria-label', window.JellydashI18n?.t(attention > 0 ? 'shell.settings_poster_warning' : 'navigation.settings')
                ?? (attention > 0 ? t("settings_posters_need_review", 'Settings, posters need review') : t("settings", 'Settings')));
        }
        find('enabled').checked = data.enabled;
        find('enabled').disabled = busy;
        find('status').textContent = data.enabled ? t("online_poster_recovery_is_enabled", 'Online poster recovery is enabled.') : t("online_poster_recovery_is_disabled", 'Online poster recovery is disabled.');
        renderNotices(data);

        var review = find('review');
        review.replaceChildren();
        data.review.forEach(function (group, index) { review.appendChild(renderGroup(group, index)); });
        find('review-wrap').hidden = data.review.length === 0;
        find('review-count').textContent = data.noticeCount ? '(' + number(Number(data.noticeCount)) + ')' : '';

        var jobs = find('jobs');
        jobs.replaceChildren();
        data.jobs.forEach(function (job, index) { jobs.appendChild(renderJob(job, index)); });
        find('jobs-wrap').hidden = data.jobs.length === 0;
        find('jobs-count').textContent = data.jobs.length ? '(' + number(data.jobs.length) + ')' : '';

        var assets = find('assets');
        assets.replaceChildren();
        data.assets.forEach(function (asset, index) { assets.appendChild(renderAsset(asset, index)); });
        find('assets-wrap').hidden = data.assets.length === 0;
        find('assets-count').textContent = data.assets.length ? '(' + number(data.assets.length) + ')' : '';

        var pager = find('pager');
        pager.hidden = pages <= 1;
        find('page').textContent = t('page', 'Page ' + page + ' of ' + pages, { page, pages });
        find('prev').disabled = busy || page <= 1;
        find('next').disabled = busy || page >= pages;
        if (focusKey) {
            var focusTarget = Array.from(panel.querySelectorAll('[data-external-focus-key]')).find(function (element) {
                return element.dataset.externalFocusKey === focusKey;
            });
            if (focusTarget && typeof focusTarget.focus === 'function') focusTarget.focus();
        }
        pumpPreviewQueue();
    }

    function loadStatus(nextPage, focusKey) {
        if (stopped) return Promise.resolve();
        if (statusController) statusController.abort();
        statusController = new AbortController();
        var controller = statusController;
        var sequence = ++statusSequence;
        return request(endpoint + '?page=' + encodeURIComponent(String(nextPage || page)), null, null, controller.signal).then(function (data) {
            if (sequence !== statusSequence) return;
            if (!validStatus(data)) throw requestError(t("online_poster_status_returned_an_incomplete_response", 'Online poster status returned an incomplete response.'));
            render(data, focusKey);
            displayError('');
        }).catch(function (error) {
            if (sequence !== statusSequence || error.name === 'AbortError') return;
            displayError(error.userMessage || t("online_poster_status_could_not_be_loaded", 'Online poster status could not be loaded.'));
        }).finally(function () {
            if (statusController === controller) statusController = null;
        });
    }

    function schedulePoll() {
        if (pollTimer !== null) window.clearTimeout(pollTimer);
        pollTimer = null;
        if (stopped) return;
        pollTimer = window.setTimeout(function () {
            pollTimer = null;
            if (document.hidden) return;
            if (!busy && activeSearches.size === 0 && !panel.contains(document.activeElement)) loadStatus(page);
            schedulePoll();
        }, 30000);
    }

    function setBusy(value) {
        busy = value;
        panel.querySelectorAll('button').forEach(function (control) { control.disabled = value; });
        find('enabled').disabled = value;
    }

    function mutate(action, payload, focusKey) {
        if (busy || stopped) return Promise.resolve();
        statusSequence += 1;
        if (statusController) statusController.abort();
        setBusy(true);
        cancelSearches();
        displayError('');
        return request(endpoint + '?page=' + encodeURIComponent(String(page)), action, payload).then(function (data) {
            if (!validStatus(data)) throw requestError(t("online_poster_status_could_not_be_read", 'Online poster status could not be read.'));
            if (action === 'select') {
                var selectedGroup = statusData && statusData.review.find(function (group) { return group.fingerprint === payload.fingerprint; });
                if (selectedGroup) clearGroupSearch(groupState(selectedGroup).state);
            }
            setBusy(false);
            render(data, focusKey);
        }).catch(function (error) {
            setBusy(false);
            if (error.status === 401 || error.status === 403 || error.status === 419) stopped = true;
            if (statusData) render(statusData, focusKey);
            displayError(error.userMessage || t("the_online_poster_request_failed", 'The online poster request failed.'));
        });
    }

    function selectedIds(group, state) {
        return (Array.isArray(group.ids) ? group.ids : []).filter(function (id) { return state.selectedIds.indexOf(String(id)) !== -1; });
    }

    function searchGroup(key, retry, useSuggestions) {
        if (busy || stopped || !statusData || !statusData.enabled || statusData.source.blocked) return;
        var group = statusData.review.find(function (item) { return String(item.key || item.fingerprint || '') === key; });
        var current = group && groupState(group).state;
        if (!group || !current) return;
        var ids = selectedIds(group, current);
        if (ids.length === 0) {
            current.searchError = t("choose_at_least_one_history_item_before", 'Choose at least one History item before searching.');
            render(statusData, 'search-' + key);
            return;
        }
        if (!useSuggestions && !current.query.trim()) {
            current.searchError = t("enter_a_title_to_search", 'Enter a title to search.');
            render(statusData, 'search-' + key);
            return;
        }
        clearGroupSearch(current);
        var controller = new AbortController();
        var sequence = ++searchSequence;
        current.controller = controller;
        current.sequence = sequence;
        activeSearches.set(key, controller);
        current.searchError = '';
        var payload = {
            ids: ids,
            fingerprint: group.fingerprint,
            page: page,
        };
        if (!useSuggestions) {
            payload.query = current.query.trim().slice(0, 160);
            payload.kind = group.kind;
        }
        request(endpoint, useSuggestions ? 'suggestions' : 'search', payload, controller.signal).then(function (response) {
            if (current.sequence !== sequence || !panel.isConnected) return;
            if (!response || response.fingerprint !== group.fingerprint || !Array.isArray(response.candidates)) {
                throw requestError(t("this_history_group_changed_refresh_and_open", 'This History group changed. Refresh and open it again.'));
            }
            current.candidates = response.candidates.filter(function (candidate) {
                return candidate && typeof candidate.token === 'string' && candidate.token !== '';
            });
            current.chosenToken = '';
            current.resultSource = response.origin || 'manual';
            current.resultQuery = response.queryTitle || current.query;
            current.searchError = current.candidates.length ? '' : t("no_usable_posters_were_found_edit_the", 'No usable posters were found. Edit the title or try again.');
            render(statusData, 'search-' + key);
        }).catch(function (error) {
            if (error.name === 'AbortError' || current.sequence !== sequence) return;
            current.searchError = error.userMessage || t("the_online_search_failed_you_can_retry", 'The online search failed. You can retry it.');
            render(statusData, 'search-' + key);
        }).finally(function () {
            if (current.sequence === sequence) current.controller = null;
            if (activeSearches.get(key) === controller) activeSearches.delete(key);
        });
    }

    function handleSubmit(event) {
        var form = event.target.closest && event.target.closest('form[data-external-search]');
        if (!form || !panel.contains(form)) return;
        event.preventDefault();
        if (busy) return;
        searchGroup(form.dataset.externalSearch, false);
    }

    function handleInput(event) {
        var target = event.target;
        if (!target || !target.dataset || !target.dataset.externalQuery) return;
        var group = statusData && statusData.review.find(function (item) { return String(item.key || item.fingerprint || '') === target.dataset.externalQuery; });
        if (!group) return;
        var state = groupState(group).state;
        if (state.query !== target.value) {
            state.query = target.value.slice(0, 160);
            clearGroupSearch(state);
            activeSearches.delete(target.dataset.externalQuery);
            var details = target.closest('details[data-external-group]');
            if (details) {
                var results = details.querySelector('[data-external-candidates]');
                if (results) results.replaceChildren();
                var oldError = details.querySelector('[data-external-search-error]');
                if (oldError) oldError.remove();
                var useButton = details.querySelector('[data-external-action="select"]');
                if (useButton) useButton.disabled = true;
            }
        }
    }

    function handleChange(event) {
        var target = event.target;
        if (!target || !target.dataset) return;
        if (target.matches && target.matches('[data-external-enabled]')) {
            if (!statusData || busy) {
                target.checked = statusData ? statusData.enabled : true;
                return;
            }
            mutate('configure', { enabled: target.checked, configRevision: statusData.configRevision }, 'enabled');
            return;
        }
        if (target.dataset.externalItemGroup) {
            var itemGroup = statusData.review.find(function (group) { return String(group.key || group.fingerprint || '') === target.dataset.externalItemGroup; });
            if (!itemGroup) return;
            var itemState = groupState(itemGroup).state;
            var itemId = String(target.value);
            if (target.checked && itemState.selectedIds.indexOf(itemId) === -1) itemState.selectedIds.push(itemId);
            if (!target.checked) itemState.selectedIds = itemState.selectedIds.filter(function (id) { return id !== itemId; });
            clearGroupSearch(itemState);
            activeSearches.delete(target.dataset.externalItemGroup);
            var groupDetails = target.closest('details[data-external-group]');
            if (groupDetails) {
                var candidateArea = groupDetails.querySelector('[data-external-candidates]');
                if (candidateArea) candidateArea.replaceChildren();
                var oldError = groupDetails.querySelector('[data-external-search-error]');
                if (oldError) oldError.remove();
                var chooseButton = groupDetails.querySelector('[data-external-action="select"]');
                if (chooseButton) chooseButton.disabled = true;
            }
            return;
        }
        if (target.dataset.externalCandidateGroup) {
            var selectedGroup = statusData.review.find(function (group) { return String(group.key || group.fingerprint || '') === target.dataset.externalCandidateGroup; });
            if (!selectedGroup) return;
            groupState(selectedGroup).state.chosenToken = String(target.value);
            var candidateDetails = target.closest('details[data-external-group]');
            var selectedButton = candidateDetails && candidateDetails.querySelector('[data-external-action="select"]');
            if (selectedButton) selectedButton.disabled = busy || !target.value;
            return;
        }
    }

    function handleClick(event) {
        var control = event.target.closest && event.target.closest('[data-external-action]');
        if (!control || !panel.contains(control) || control.disabled || busy) return;
        var action = control.dataset.externalAction;
        var focusKey = control.dataset.externalFocusKey || action;
        if (action === 'prev' || action === 'next') {
            var destination = action === 'prev' ? Math.max(1, page - 1) : Math.min(pages, page + 1);
            if (destination !== page) cancelSearches();
            loadStatus(destination, focusKey);
            return;
        }
        if (action === 'search' || action === 'retry-search') {
            searchGroup(control.dataset.externalKey, action === 'retry-search');
            return;
        }
        if (action === 'suggestions') {
            searchGroup(control.dataset.externalKey, false, true);
            return;
        }
        if (action === 'select') {
            var group = statusData.review.find(function (item) { return String(item.key || item.fingerprint || '') === control.dataset.externalKey; });
            if (!group) return;
            var state = groupState(group).state;
            var ids = selectedIds(group, state);
            if (!state.chosenToken || ids.length === 0) return;
            mutate('select', { candidateToken: state.chosenToken, ids: ids, fingerprint: group.fingerprint, page: page }, focusKey);
            return;
        }
        if (action === 'snooze' || action === 'suppress') {
            var reviewGroup = statusData.review.find(function (item) { return String(item.key || item.fingerprint || '') === control.dataset.externalKey; });
            if (!reviewGroup) return;
            var payload = { ids: reviewGroup.ids, fingerprint: reviewGroup.fingerprint, page: page };
            if (action === 'suppress') payload.suppressed = control.dataset.externalSuppressed === 'true';
            mutate(action, payload, focusKey);
            return;
        }
        if (action === 'clear-asset') {
            var asset = statusData.assets[Number(control.dataset.externalAsset)];
            if (!asset) return;
            var referenceCount = Math.max(0, Number(asset.refCount || 0));
            var scope = linkedTitles(referenceCount);
            if (!window.confirm(t('clear_confirm', 'Clear this saved image for ' + scope + '? The shared bytes will be removed and external recovery will pause for every linked title.', { scope }))) return;
            mutate('clearAsset', { assetKey: asset.key, fingerprint: asset.fingerprint }, focusKey);
            return;
        }
        if (action === 'retry-job' || action === 'unlink-job' || action === 'resume-job') {
            var job = statusData.jobs[Number(control.dataset.externalJob)];
            if (!job) return;
            var jobAction = action === 'retry-job' ? 'retry' : (action === 'unlink-job' ? 'unlink' : 'suppress');
            var jobPayload = { ids: job.ids, fingerprint: job.fingerprint, page: page };
            if (action === 'resume-job') jobPayload.suppressed = false;
            mutate(jobAction, jobPayload, focusKey);
            return;
        }
    }

    panel.addEventListener('click', handleClick);
    panel.addEventListener('submit', handleSubmit);
    panel.addEventListener('input', handleInput);
    panel.addEventListener('change', handleChange);
    panel.addEventListener('toggle', function (event) {
        var details = event.target;
        if (!details || !details.dataset || !details.dataset.externalGroup) return;
        if (details.open) openGroups.add(details.dataset.externalGroup);
        else openGroups.delete(details.dataset.externalGroup);
    }, true);
    document.addEventListener('visibilitychange', function () {
        if (pollTimer !== null) window.clearTimeout(pollTimer);
        pollTimer = null;
        if (!document.hidden) schedulePoll();
    });
    window.addEventListener('pagehide', function () {
        stopped = true;
        if (statusController) statusController.abort();
        cancelSearches();
        if (pollTimer !== null) window.clearTimeout(pollTimer);
    });
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted || authExpired) return;
        stopped = false;
        loadStatus(page).finally(schedulePoll);
    });
    function openLinkedReview() {
        if (window.location.hash === '#external-poster-review') find('review-wrap').open = true;
    }
    window.addEventListener('hashchange', openLinkedReview);
    openLinkedReview();

    loadStatus(1).finally(schedulePoll);
})();
