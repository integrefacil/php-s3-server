// Progressive enhancement for the admin panel. No inline handlers, so the
// panel can run under a strict Content-Security-Policy (script-src 'self').
(() => {
    const camel = (name) => name.replace(/-([a-z])/g, (_, char) => char.toUpperCase());

    const openDialog = (dialog) => {
        if (!(dialog instanceof HTMLDialogElement)) {
            return;
        }

        if (dialog.open) {
            dialog.close();
        }

        dialog.showModal();

        // Alert dialogs keep the browser focus on the safe action (Cancel).
        if (dialog.classList.contains('alert-dialog')) {
            return;
        }

        const focusable = dialog.querySelector(
            'input:not([type="hidden"]):not([type="file"]):not([disabled]), textarea:not([disabled]), select:not([disabled]), button:not([disabled])'
        );

        if (focusable instanceof HTMLElement) {
            focusable.focus();
        }
    };

    const fillDialog = (dialog, trigger) => {
        for (const target of dialog.querySelectorAll('[data-fill]')) {
            const key = target.getAttribute('data-fill') || '';
            const value = trigger.dataset[camel(key)] ?? '';

            if (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement) {
                target.value = value;
            } else {
                target.textContent = value;
            }
        }

        for (const target of dialog.querySelectorAll('[data-fill-text]')) {
            const key = target.getAttribute('data-fill-text') || '';
            target.textContent = trigger.dataset[camel(key)] ?? '';
        }
    };

    document.addEventListener('click', (event) => {
        const close = event.target.closest('[data-dialog-close]');
        if (close) {
            event.preventDefault();
            const dialog = close.closest('dialog');
            if (dialog) {
                dialog.close();
            }
            return;
        }

        const trigger = event.target.closest('[data-dialog-open]');
        if (!trigger) {
            return;
        }

        const dialog = document.getElementById(trigger.getAttribute('data-dialog-open') || '');
        if (!(dialog instanceof HTMLDialogElement)) {
            return;
        }

        if (trigger instanceof HTMLAnchorElement) {
            event.preventDefault();
        }

        fillDialog(dialog, trigger);
        openDialog(dialog);
    }, true);

    document.addEventListener('cancel', (event) => {
        if (event.target instanceof HTMLDialogElement && event.target.classList.contains('alert-dialog')) {
            // Destructive confirmations require an explicit choice, like
            // shadcn's AlertDialog: Escape does not dismiss them.
            event.preventDefault();
        }
    }, true);

    document.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-sidebar-toggle]');
        if (toggle) {
            const sidebar = document.getElementById('sidebar');
            if (sidebar && typeof sidebar.toggle === 'function') {
                sidebar.toggle();
            }
        }

        const copy = event.target.closest('[data-copy]');
        if (copy) {
            const value = copy.getAttribute('data-copy') || '';
            if (navigator.clipboard) {
                navigator.clipboard.writeText(value).then(() => {
                    const previous = copy.textContent;
                    copy.textContent = 'Copied';
                    setTimeout(() => {
                        copy.textContent = previous;
                    }, 2000);
                }).catch(() => {});
            }
        }
    });

    // Open dialogs flagged by the server, for example when a validation error
    // redirected back to the form.
    document.querySelectorAll('[data-dialog-auto]').forEach((dialog) => {
        openDialog(dialog);
    });

    // ---------------------------------------------------------------------
    // Reactive validation
    // ---------------------------------------------------------------------

    const touched = new WeakSet();

    const isValidateable = (element) => {
        if (!(element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement || element instanceof HTMLSelectElement)) {
            return false;
        }

        if (element.disabled || !element.name) {
            return false;
        }

        return !['hidden', 'submit', 'button', 'reset'].includes(element.type);
    };

    const fieldOf = (element) => element.closest('.field') || element.parentElement;

    const errorIdOf = (element) => `${element.id || element.name}-error`;

    const message = (element) => {
        const validity = element.validity;

        if (element.required && element.type !== 'file' && element.type !== 'checkbox' && element.value.trim() === '') {
            return element.dataset.errorRequired || 'This field is required.';
        }

        if (element.required && element.type === 'checkbox' && !element.checked) {
            return element.dataset.errorRequired || 'This field is required.';
        }

        if (element.required && element.type === 'file' && element.files && element.files.length === 0) {
            return element.dataset.errorRequired || 'This field is required.';
        }

        if (validity.customError) {
            return element.validationMessage;
        }

        if (validity.patternMismatch) {
            return element.dataset.errorPattern || 'Use the expected format.';
        }

        if (validity.typeMismatch) {
            return element.dataset.errorType || 'Enter a valid value.';
        }

        if (validity.tooShort) {
            return (element.dataset.errorMinlength || 'Use at least {min} characters.')
                .replace('{min}', element.getAttribute('minlength') || '');
        }

        if (validity.tooLong) {
            return (element.dataset.errorMaxlength || 'Use at most {max} characters.')
                .replace('{max}', element.getAttribute('maxlength') || '');
        }

        if (validity.rangeUnderflow) {
            return (element.dataset.errorMin || 'Use a value greater than or equal to {min}.')
                .replace('{min}', element.getAttribute('min') || '');
        }

        if (validity.rangeOverflow) {
            return (element.dataset.errorMax || 'Use a value less than or equal to {max}.')
                .replace('{max}', element.getAttribute('max') || '');
        }

        if (validity.badInput) {
            return element.dataset.errorNumber || 'Enter a number.';
        }

        return element.dataset.error || 'This value is invalid.';
    };

    const syncFileSize = (element) => {
        if (!(element instanceof HTMLInputElement) || element.type !== 'file') {
            return;
        }

        element.setCustomValidity('');

        const max = Number(element.dataset.maxBytes || 0);
        if (max <= 0 || !element.files || element.files.length === 0) {
            return;
        }

        if (element.files[0].size > max) {
            const limit = element.dataset.maxLabel || `${Math.ceil(max / 1024)} KiB`;
            element.setCustomValidity(
                (element.dataset.errorMaxBytes || 'The file is larger than the {max} limit.').replace('{max}', limit)
            );
        }
    };

    const isValid = (element) => {
        const min = element.getAttribute('minlength');
        if (min && element.value.length > 0 && element.value.length < Number(min)) {
            return false;
        }

        const max = element.getAttribute('maxlength');
        if (max && element.value.length > Number(max)) {
            return false;
        }

        return element.checkValidity();
    };

    const showError = (element, text) => {
        const field = fieldOf(element);
        const id = errorIdOf(element);

        if (field) {
            field.setAttribute('data-invalid', '');
        }

        element.setAttribute('aria-invalid', 'true');

        let error = document.getElementById(id);
        if (!error) {
            error = document.createElement('p');
            error.id = id;
            error.setAttribute('role', 'alert');
            (field || element.parentElement).appendChild(error);
        }

        error.textContent = text;

        const described = (element.getAttribute('aria-describedby') || '')
            .split(/\s+/)
            .filter((token) => token && token !== id);

        described.push(id);
        element.setAttribute('aria-describedby', described.join(' '));
    };

    const clearError = (element) => {
        const field = fieldOf(element);
        const id = errorIdOf(element);

        if (field) {
            field.removeAttribute('data-invalid');
        }

        element.removeAttribute('aria-invalid');

        const described = (element.getAttribute('aria-describedby') || '')
            .split(/\s+/)
            .filter((token) => token && token !== id);

        if (described.length > 0) {
            element.setAttribute('aria-describedby', described.join(' '));
        } else {
            element.removeAttribute('aria-describedby');
        }

        document.getElementById(id)?.remove();
    };

    const validate = (element) => {
        syncFileSize(element);

        if (isValid(element)) {
            clearError(element);
            return true;
        }

        showError(element, message(element));
        return false;
    };

    document.addEventListener('focusout', (event) => {
        const element = event.target;
        if (!isValidateable(element)) {
            return;
        }

        touched.add(element);
        validate(element);
    });

    document.addEventListener('input', (event) => {
        const element = event.target;
        if (!isValidateable(element)) {
            return;
        }

        // After the first blur (or a server-side error) revalidate live so the
        // message clears as soon as the value becomes valid.
        if (touched.has(element) || element.getAttribute('aria-invalid') === 'true') {
            validate(element);
        }
    });

    document.addEventListener('change', (event) => {
        const element = event.target;
        if (!isValidateable(element)) {
            return;
        }

        if (element.type === 'file' || element.type === 'checkbox' || element instanceof HTMLSelectElement) {
            touched.add(element);
            validate(element);
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.getAttribute('method')?.toLowerCase() === 'dialog') {
            return;
        }

        const controls = [...form.querySelectorAll('input[name], textarea[name], select[name]')]
            .filter(isValidateable);

        let firstInvalid = null;

        for (const control of controls) {
            touched.add(control);
            if (!validate(control) && firstInvalid === null) {
                firstInvalid = control;
            }
        }

        if (firstInvalid instanceof HTMLElement) {
            event.preventDefault();
            firstInvalid.focus();
        }
    }, true);

    // Suppress the browser's native bubbles: errors belong below the field.
    document.querySelectorAll('form').forEach((form) => {
        if (form.getAttribute('method')?.toLowerCase() === 'dialog') {
            return;
        }

        if (form.querySelector('input[name], textarea[name], select[name]')) {
            form.setAttribute('novalidate', '');
        }
    });

    // Server-rendered errors are already in the DOM; mark those controls as
    // touched so the reactive layer keeps updating them.
    document.querySelectorAll('[aria-invalid="true"]').forEach((element) => {
        if (isValidateable(element)) {
            touched.add(element);
        }
    });
})();
