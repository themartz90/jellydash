(function () {
    'use strict';

    var i18n = window.JellydashI18n;
    var text = function (key, fallback) {
        return i18n?.t('history.' + key) ?? fallback;
    };

    function formatIsoDate(date) {
        var year = date.getFullYear();
        var month = String(date.getMonth() + 1).padStart(2, '0');
        var day = String(date.getDate()).padStart(2, '0');
        return year + '-' + month + '-' + day;
    }

    function addDaysIso(isoDate, days) {
        var match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(isoDate || '').trim());
        if (!match) {
            return '';
        }
        var date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));
        if (Number.isNaN(date.getTime())) {
            return '';
        }
        date.setUTCDate(date.getUTCDate() + days);
        return date.toISOString().slice(0, 10);
    }

    var form = document.querySelector('[data-history-filter-form]');
    if (form) {
        var rangeSelect = form.querySelector('[data-history-range]') || form.querySelector('select[name="range"]');
        var customDates = form.querySelector('[data-history-custom-dates]');
        var fromInput = form.querySelector('[data-history-date-from]');
        var throughInput = form.querySelector('[data-history-date-through]');
        var hiddenStart = form.querySelector('[data-history-start-hidden]') || form.querySelector('input[name="start"]');
        var hiddenEnd = form.querySelector('[data-history-end-hidden]') || form.querySelector('input[name="end"]');

        function syncCustomDates() {
            if (!rangeSelect || !customDates || !fromInput || !throughInput) {
                return;
            }
            var isCustom = rangeSelect.value === 'custom';
            customDates.hidden = !isCustom;
            if (!isCustom) {
                return;
            }
            if (!fromInput.value && !throughInput.value) {
                var today = new Date();
                var monthAgo = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 29);
                fromInput.value = formatIsoDate(monthAgo);
                throughInput.value = formatIsoDate(today);
            } else if (fromInput.value && !throughInput.value) {
                throughInput.value = fromInput.value;
            } else if (!fromInput.value && throughInput.value) {
                fromInput.value = throughInput.value;
            }
            if (fromInput.value && throughInput.value && throughInput.value < fromInput.value) {
                throughInput.value = fromInput.value;
            }
            if (hiddenStart) {
                hiddenStart.value = fromInput.value;
            }
            if (hiddenEnd) {
                hiddenEnd.value = addDaysIso(throughInput.value, 1);
            }
        }

        if (rangeSelect && customDates) {
            rangeSelect.addEventListener('change', syncCustomDates);
            if (fromInput) {
                fromInput.addEventListener('change', syncCustomDates);
            }
            if (throughInput) {
                throughInput.addEventListener('change', syncCustomDates);
            }
            syncCustomDates();
        }

        form.addEventListener('formdata', function (event) {
            if (event.formData.get('range') !== 'custom') {
                event.formData.delete('start');
                event.formData.delete('end');
                return;
            }
            syncCustomDates();
            if (hiddenStart && hiddenStart.value) {
                event.formData.set('start', hiddenStart.value);
            }
            if (hiddenEnd && hiddenEnd.value) {
                event.formData.set('end', hiddenEnd.value);
            }
        });

        var toggle = form.querySelector('[data-history-filters-toggle]');
        var panel = form.querySelector('[data-history-filters-panel]');
        if (toggle && panel) {
            form.classList.add('is-collapsible');

            function setOpen(open) {
                form.classList.toggle('is-open', open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            }

            toggle.addEventListener('click', function () {
                setOpen(!form.classList.contains('is-open'));
            });

            form.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && form.classList.contains('is-open')) {
                    setOpen(false);
                    toggle.focus();
                }
            });
        }
    }

    function setRowExpanded(row, expanded) {
        var button = row.querySelector('[data-history-row-toggle]');
        var details = row.querySelector('[data-history-row-details]');
        if (!button || !details) {
            return;
        }
        row.classList.toggle('is-expanded', expanded);
        details.hidden = !expanded;
        button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        button.setAttribute(
            'aria-label',
            expanded ? text('hide_details', 'Hide playback details') : text('show_details', 'Show playback details'),
        );
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        var toggleButton = target.closest('[data-history-row-toggle]');
        if (toggleButton) {
            var toggleRow = toggleButton.closest('[data-history-row]');
            if (toggleRow) {
                setRowExpanded(toggleRow, !toggleRow.classList.contains('is-expanded'));
            }
            return;
        }

        var row = target.closest('[data-history-row]');
        if (!row) {
            return;
        }
        if (target.closest('a, button, input, select, [data-history-row-details]')) {
            return;
        }
        var selection = typeof window.getSelection === 'function' ? window.getSelection() : null;
        if (selection && !selection.isCollapsed) {
            return;
        }
        setRowExpanded(row, !row.classList.contains('is-expanded'));
    });

    if (window.JellydashFrontendTestHooks) {
        window.JellydashFrontendTestHooks.addDaysIso = addDaysIso;
    }
}());
