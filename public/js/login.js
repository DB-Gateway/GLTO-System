(() => {
    'use strict';

    const form = document.querySelector('[data-login-form]');
    if (!form) return;

    const token = form.querySelector('input[name="_token"]');
    const button = form.querySelector('button[type="submit"]');
    const feedback = document.getElementById('loginSessionError');
    const label = button.textContent;
    let submitting = false;

    // A page left open can outlive its session, or another tab can change its token.
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submitting) return;

        submitting = true;
        button.disabled = true;
        button.textContent = 'Signing in...';
        feedback.hidden = true;

        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);

        try {
            const response = await fetch(form.dataset.csrfUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });

            // Another tab may have already signed in with this browser session.
            if (response.redirected && new URL(response.url).origin === window.location.origin) {
                window.location.assign(response.url);
                return;
            }

            if (!response.ok) throw new Error('Unable to refresh the sign-in session.');
            const data = await response.json();
            if (typeof data.token !== 'string' || !data.token) {
                throw new Error('Missing sign-in token.');
            }

            token.value = data.token;
            document.querySelector('meta[name="csrf-token"]').content = data.token;
            try {
                if (typeof window !== 'undefined' && window.sessionStorage) {
                    window.sessionStorage.clear();
                }
            } catch (_) {
                // Browser storage may be restricted.
            }
            HTMLFormElement.prototype.submit.call(form);
        } catch (_) {
            feedback.textContent = 'Unable to connect. Please check your connection and try logging in again.';
            feedback.hidden = false;
            submitting = false;
            button.disabled = false;
            button.textContent = label;
        } finally {
            clearTimeout(timeout);
        }
    });

    // Browsers can restore the disabled button when navigating back after login.
    window.addEventListener('pageshow', () => {
        submitting = false;
        button.disabled = false;
        button.textContent = label;
    });
})();
