(() => {
    'use strict';

    const dialog = document.querySelector('[data-history-saved]');
    const open = document.querySelector('[data-saved-open]');
    const filters = document.querySelector('[data-history-filter-form]');
    if (!dialog || !filters || !open || typeof dialog.showModal !== 'function') return;

    const form = dialog.querySelector('[data-saved-form]');
    const field = dialog.querySelector('[data-saved-name]');
    const list = dialog.querySelector('[data-saved-list]');
    const empty = dialog.querySelector('[data-saved-empty]');
    const template = dialog.querySelector('[data-saved-row]');
    const states = dialog.querySelectorAll('[data-saved-state]');
    const storageKey = 'jellydash.history.filters.v1.' + dialog.dataset.scope;
    const csv = document.querySelector('[data-history-results-csv]');
    const appliedCsv = csv?.getAttribute('href');
    let removed = null;

    // Stored values can only supply filters. The current page owns the path,
    // the server selection and the account-specific storage key.
    function href(query) {
        const url = new URL(dialog.dataset.history, window.location.origin);
        const params = new URLSearchParams(query);
        if (!params.has('range')) return null;
        for (const [key, value] of params) {
            if (!/^(?:search|user|library|client|device|method|range|start|end|media_(?:type|id|item_type|title|library)|(?:reason|codec)\[\d+\])$/.test(key)) return null;
            url.searchParams.append(key, value);
        }
        return url.pathname + url.search;
    }

    function read() {
        const records = JSON.parse(localStorage.getItem(storageKey) ?? '[]');
        if (!Array.isArray(records)) throw new TypeError();
        return records.filter(item =>
            typeof item?.name === 'string' && item.name.length <= 60 && item.name.trim() !== '' &&
            typeof item.query === 'string' && href(item.query) !== null);
    }

    function message(state) {
        states.forEach(el => { el.hidden = el.dataset.savedState !== state; });
    }

    function update(mutator) {
        try {
            const records = read();
            if (mutator && mutator(records)) {
                if (records.length) localStorage.setItem(storageKey, JSON.stringify(records));
                else localStorage.removeItem(storageKey);
            }
            list.replaceChildren(...records.map(row));
            empty.hidden = records.length > 0;
            return true;
        } catch (_) {
            message('error');
            return false;
        }
    }

    function row(record) {
        const child = template.content.firstElementChild.cloneNode(true);
        const link = child.querySelector('a');
        link.textContent = record.name;
        link.href = href(record.query);
        const remove = child.querySelector('button');
        const label = window.JellydashI18n.t('history.scope_filter_remove', {filter: record.name});
        remove.setAttribute('aria-label', label);
        remove.title = label;
        remove.addEventListener('click', () => {
            update(records => {
                const index = records.findIndex(item => item.name === record.name && item.query === record.query);
                if (index < 0) return false;
                removed = {index, record};
                records.splice(index, 1);
                message('removed');
                return true;
            });
            dialog.querySelector('[data-saved-undo]').focus();
        });
        return child;
    }

    function add(records, record, index) {
        if (records.some(item => item.name === record.name)) {
            message('duplicate');
            field.focus();
            return false;
        }
        records.splice(index, 0, record);
        message('saved');
        return true;
    }

    dialog.querySelector('[data-saved-undo]').addEventListener('click', () => {
        if (removed) update(records => add(records, removed.record, removed.index));
        list.querySelector('a')?.focus();
    });

    form.addEventListener('submit', event => {
        event.preventDefault();
        const name = field.value.trim();
        if (!name || form.hidden) return;
        const saved = update(records => add(records, {name, query: dialog.dataset.query}, records.length));
        if (saved && dialog.querySelector('[data-saved-state="saved"]:not([hidden])')) {
            field.value = '';
            list.lastElementChild.querySelector('a').focus();
        }
    });

    function syncApplied() {
        const custom = filters.querySelector('select[name="range"]').value === 'custom';
        const dirty = Array.from(filters.querySelectorAll('input[type=search], input[type=date], select')).some(input =>
            input.tagName === 'SELECT'
                ? Array.from(input.options).some(option => option.selected !== option.defaultSelected)
                : (custom || input.type !== 'date') && input.value !== input.defaultValue);
        document.querySelector('[data-history-dirty]').hidden = !dirty;
        dialog.querySelector('[data-saved-dirty]').hidden = !dirty;
        form.hidden = dirty;
        if (csv && appliedCsv) {
            if (dirty) {
                csv.removeAttribute('href');
                csv.setAttribute('aria-disabled', 'true');
            } else {
                csv.setAttribute('href', appliedCsv);
                csv.removeAttribute('aria-disabled');
            }
        }
    }

    filters.addEventListener('change', syncApplied);
    filters.addEventListener('input', syncApplied);
    window.addEventListener('pageshow', syncApplied);
    window.addEventListener('storage', event => {
        if (dialog.open && (event.key === storageKey || event.key === null)) {
            message('');
            update();
        }
    });
    open.hidden = false;
    open.addEventListener('click', () => {
        syncApplied();
        message('');
        removed = null;
        field.value = '';
        update();
        dialog.showModal();
        if (!form.hidden) field.focus();
    });
    dialog.querySelector('[data-saved-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    syncApplied();
})();
