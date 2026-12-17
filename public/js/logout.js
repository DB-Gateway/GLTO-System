(() => {
    'use strict';

    const forms = document.querySelectorAll('[data-logout-form]');
    if (!forms.length) return;

    let submitting = false;
    let control;
    let wasDisabled = false;

    function reset() {
        submitting = false;
        if (control) control.disabled = wasDisabled;
        control = null;
    }

    for (const form of forms) {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submitting) return;

            submitting = true;
            // The password-change screen's logout button sits outside its form.
            control = event.submitter || form.querySelector('button[type="submit"]');
            if (control) {
                wasDisabled = control.disabled;
                control.disabled = true;
            }

            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 15000);

            try {
                const response = await fetch(form.dataset.csrfUrl, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error('Unable to refresh the sign-out session.');

                const data = await response.json();
                if (typeof data.token !== 'string' || !data.token) {
                    throw new Error('Missing sign-out token.');
                }

                form.querySelector('input[name="_token"]').value = data.token;
                const meta = document.querySelector('meta[name="csrf-token"]');
                if (meta) meta.content = data.token;
                try {
                    if (typeof window !== 'undefined' && window.sessionStorage) {
                        window.sessionStorage.clear();
                    }
                    void window.GLSUploadDrafts?.clearAll?.();
                } catch (_) {
                    // Browser storage may be restricted.
                }
                HTMLFormElement.prototype.submit.call(form);
            } catch (_) {
                reset();
                window.alert('Unable to log out. Check your connection and try again.');
            } finally {
                clearTimeout(timeout);
            }
        });
    }

    window.addEventListener('pageshow', reset);
})();
