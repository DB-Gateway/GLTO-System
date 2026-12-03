(function () {
    'use strict';

    const dialog = document.getElementById('accepted-document-mismatch-modal');
    if (!dialog || dialog.dataset.initialized === 'true') return;
    dialog.dataset.initialized = 'true';

    const title = dialog.querySelector('[data-accepted-mismatch-title]');
    const values = dialog.querySelector('[data-accepted-mismatch-values]');
    const documentNames = {
        official_receipt: 'Official Receipt',
        certificate_of_registration: 'Certificate of Registration'
    };
    let opener = null;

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

            if (!dialog.open) dialog.showModal();
            dialog.querySelector('[data-accepted-mismatch-close]')?.focus();
            return;
        }

        if (event.target.closest('[data-accepted-mismatch-close]') && dialog.open) {
            dialog.close();
        }
    });

    dialog.addEventListener('close', function () {
        opener?.focus();
        opener = null;
    });
})();
