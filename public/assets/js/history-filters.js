(function () {
    'use strict';

    var form = document.querySelector('[data-history-filter-form]');
    if (!form) {
        return;
    }

    form.addEventListener('formdata', function (event) {
        if (event.formData.get('range') !== 'custom') {
            event.formData.delete('start');
            event.formData.delete('end');
        }
    });

    var toggle = form.querySelector('[data-history-filters-toggle]');
    var panel = form.querySelector('[data-history-filters-panel]');
    if (!toggle || !panel) {
        return;
    }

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
}());
