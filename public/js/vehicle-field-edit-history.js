(() => {
    const dialog = document.getElementById('vehicle-field-edit-history-modal');
    if (!dialog || dialog.dataset.initialized === 'true') {
        return;
    }
    dialog.dataset.initialized = 'true';

    const title = dialog.querySelector('[data-edit-history-title]');
    const values = dialog.querySelector('[data-edit-history-values]');
    const closeButtons = dialog.querySelectorAll('[data-edit-history-close]');
    let opener = null;

    const sourceLabel = (source) => {
        if (source === 'admin_undo') return 'IT Admin Undo';
        if (source === 'inline_update') return 'Inline Update';
        if (source === 'document_extract') return 'Document Extract';
        return 'Manual Edit';
    };

    const formatValue = (value) => {
        if (value === null || value === undefined || String(value).trim() === '') {
            return '(blank)';
        }
        return String(value);
    };

    const closeModal = () => {
        if (dialog.open) {
            dialog.close();
        }
    };

    closeButtons.forEach((button) => {
        button.addEventListener('click', closeModal);
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            closeModal();
        }
    });

    dialog.addEventListener('close', () => {
        if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
            opener.focus();
        }
        opener = null;
    });

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element
            ? event.target.closest('[data-edit-history-field][data-edit-history-details]')
            : null;
        if (!trigger) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();

        let entries = [];
        try {
            const parsed = JSON.parse(trigger.getAttribute('data-edit-history-details') || '[]');
            if (Array.isArray(parsed)) {
                entries = parsed;
            }
        } catch {
            entries = [];
        }
        if (entries.length === 0) {
            return;
        }

        opener = trigger;
        const fieldLabel = entries[0]?.label || trigger.getAttribute('data-edit-history-field') || 'Field';
        if (title) {
            title.textContent = `Edit history: ${fieldLabel}`;
        }

        if (values) {
            const cards = entries.map((entry) => {
                const section = document.createElement('section');
                section.className = 'accepted-document-mismatch-card';

                const heading = document.createElement('h3');
                heading.style.display = 'flex';
                heading.style.justifyContent = 'space-between';
                heading.style.alignItems = 'center';
                heading.style.gap = '8px';
                heading.style.flexWrap = 'wrap';

                const dateSpan = document.createElement('span');
                dateSpan.textContent = entry.edited_at_display || '—';
                heading.appendChild(dateSpan);

                const metaSpan = document.createElement('span');
                metaSpan.style.fontSize = '11px';
                metaSpan.style.fontWeight = '500';
                metaSpan.style.color = '#64748b';
                const actorText = entry.edited_by
                    ? `${entry.edited_by}${entry.edited_by_role ? ` (${entry.edited_by_role})` : ''}`
                    : 'System';
                metaSpan.textContent = `${actorText} · ${sourceLabel(entry.source)}`;
                heading.appendChild(metaSpan);

                section.appendChild(heading);

                const dl = document.createElement('dl');

                const prevWrap = document.createElement('div');
                prevWrap.className = 'accepted-document-mismatch-value';
                const prevDt = document.createElement('dt');
                prevDt.textContent = 'Previous value';
                const prevDd = document.createElement('dd');
                prevDd.textContent = formatValue(entry.old_value);
                prevWrap.append(prevDt, prevDd);

                const newWrap = document.createElement('div');
                newWrap.className = 'accepted-document-mismatch-value';
                const newDt = document.createElement('dt');
                newDt.textContent = 'Updated value';
                const newDd = document.createElement('dd');
                newDd.textContent = formatValue(entry.new_value);
                newWrap.append(newDt, newDd);

                dl.append(prevWrap, newWrap);
                section.appendChild(dl);

                return section;
            });
            values.replaceChildren(...cards);
        }

        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', 'open');
        }
        dialog.querySelector('[data-edit-history-close]')?.focus();
    });
})();
