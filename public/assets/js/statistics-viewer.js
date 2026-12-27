(function () {
    'use strict';

    const form = document.querySelector('[data-viewer-picker]');
    const select = form?.querySelector('[data-viewer-select]');
    const submit = form?.querySelector('[data-viewer-submit]');
    if (!form || !select) return;

    if (submit) submit.hidden = true;
    select.addEventListener('change', () => {
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });
})();
