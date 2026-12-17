(function () {
    'use strict';

    const dialog = document.getElementById('accepted-document-mismatch-modal');
    if (!dialog || dialog.dataset.initialized === 'true') return;
    dialog.dataset.initialized = 'true';

    const title = dialog.querySelector('[data-accepted-mismatch-title]');
    const values = dialog.querySelector('[data-accepted-mismatch-values]');
    const errorBanner = dialog.querySelector('[data-accepted-mismatch-error]');
    const ignoreButton = dialog.querySelector('[data-accepted-mismatch-ignore]');
    const documentNames = {
        official_receipt: 'Official Receipt',
        certificate_of_registration: 'Certificate of Registration'
    };
    let opener = null;
    let activeField = null;
    let activeIgnoreUrl = null;
    let ignoring = false;

    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function clearError() {
        if (!errorBanner) return;
        errorBanner.textContent = '';
        errorBanner.hidden = true;
    }

    function showError(message) {
        if (!errorBanner) return;
        errorBanner.textContent = message;
        errorBanner.hidden = false;
    }

    function addValueRow(list, label, value) {
        const row = document.createElement('div');
        row.className = 'accepted-document-mismatch-value';

        const term = document.createElement('dt');
        term.textContent = label;
        const detail = document.createElement('dd');
        const text = String(value ?? '').trim();
        detail.textContent = text || '(blank)';

        row.append(term, detail);
        list.append(row);
    }

    function removeHintsForField(field, ignoreUrl) {
        if (!field) return;
        // Remove only the mismatch hint button so the saved system value text remains untouched.
        document.querySelectorAll('.registration-accepted-hint[data-accepted-mismatch]').forEach(function (hint) {
            if (hint.dataset.acceptedMismatch !== field) return;
            if (ignoreUrl && hint.dataset.ignoreUrl !== ignoreUrl) return;
            hint.remove();
        });
    }

    async function handleIgnoreClick() {
        if (ignoring || !activeField || !activeIgnoreUrl) return;
        ignoring = true;
        clearError();
        if (ignoreButton) ignoreButton.disabled = true;
        try {
            const response = await fetch(activeIgnoreUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ field: activeField }),
            });
            let payload = null;
            try {
                payload = await response.json();
            } catch (_) {
                payload = null;
            }
            if (!response.ok || !payload || payload.ignored !== true) {
                throw new Error((payload && payload.message) || 'Could not ignore mismatch. The saved system value was kept.');
            }
            const fieldToRemove = activeField;
            const ignoreUrlToRemove = activeIgnoreUrl;
            opener = null;
            removeHintsForField(fieldToRemove, ignoreUrlToRemove);
            if (dialog.open) dialog.close();
        } catch (error) {
            if (ignoreButton) ignoreButton.disabled = false;
            showError(error instanceof Error && error.message ? error.message : 'Could not ignore mismatch. The saved system value was kept.');
        } finally {
            ignoring = false;
        }
    }

    document.addEventListener('click', function (event) {
        const trigger = event.target.closest('[data-accepted-mismatch][data-mismatch-details]');
        if (trigger) {
            let details;
            try {
                details = JSON.parse(trigger.dataset.mismatchDetails || '[]');
            } catch (_) {
                return;
            }
            if (!Array.isArray(details) || details.length === 0) return;

            opener = trigger;
            activeField = trigger.dataset.acceptedMismatch || null;
            activeIgnoreUrl = trigger.dataset.ignoreUrl || null;
            clearError();
            title.textContent = 'Accepted mismatch: ' + (details[0].label || trigger.dataset.acceptedMismatch);
            values.replaceChildren();

            details.forEach(function (mismatch) {
                const card = document.createElement('section');
                card.className = 'accepted-document-mismatch-card';

                const heading = document.createElement('h3');
                heading.textContent = documentNames[mismatch.document_type] || 'Registration document';
                card.append(heading);

                const list = document.createElement('dl');
                addValueRow(list, 'Saved system value', mismatch.current);
                addValueRow(list, 'Value on document', mismatch.proposed);
                card.append(list);
                values.append(card);
            });

            if (ignoreButton) {
                ignoreButton.hidden = !activeIgnoreUrl;
                ignoreButton.disabled = false;
            }

            if (!dialog.open) dialog.showModal();
            dialog.querySelector('[data-accepted-mismatch-close]')?.focus();
            return;
        }

        if (event.target.closest('[data-accepted-mismatch-ignore]') && dialog.open) {
            void handleIgnoreClick();
            return;
        }

        if (event.target.closest('[data-accepted-mismatch-close]') && dialog.open) {
            dialog.close();
        }
    });

    dialog.addEventListener('close', function () {
        if (opener && opener.isConnected !== false) {
            opener.focus();
        }
        clearError();
        opener = null;
        activeField = null;
        activeIgnoreUrl = null;
        ignoring = false;
    });
})();
