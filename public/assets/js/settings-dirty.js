(function () {
    const forms = Array.from(document.querySelectorAll('[data-settings-form]'));
    const bar = document.querySelector('[data-settings-dirty-bar]');
    const submitButton = bar ? bar.querySelector('[data-settings-dirty-submit], button[type="submit"]') : null;

    if (forms.length === 0 || !bar) {
        return;
    }

    const snapshot = (form) => new URLSearchParams(new FormData(form)).toString();
    const initialStates = new Map(forms.map((form) => [form, snapshot(form)]));
    let lastDirtyForm = null;
    let submitting = false;

    function formIsDirty(form) {
        return snapshot(form) !== initialStates.get(form);
    }

    function firstDirtyForm() {
        if (lastDirtyForm && formIsDirty(lastDirtyForm)) {
            return lastDirtyForm;
        }
        return forms.find((form) => formIsDirty(form)) || null;
    }

    function isDirty() {
        return firstDirtyForm() !== null;
    }

    function sync(event) {
        if (event && event.currentTarget && forms.includes(event.currentTarget)) {
            lastDirtyForm = event.currentTarget;
        }
        const dirtyForm = firstDirtyForm();
        bar.hidden = !dirtyForm;
        if (dirtyForm && submitButton && dirtyForm.id) {
            submitButton.setAttribute('form', dirtyForm.id);
        }
    }

    forms.forEach((form) => {
        form.addEventListener('input', sync);
        form.addEventListener('change', sync);
        form.addEventListener('reset', () => window.setTimeout(() => sync(), 0));
        form.addEventListener('submit', () => {
            submitting = true;
            bar.hidden = true;
        });
    });

    window.addEventListener('pageshow', () => sync());
    window.addEventListener('beforeunload', (event) => {
        if (submitting || !isDirty()) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    });
}());
