(function () {
    const modal = document.getElementById('duplicateImportModal');
    const form = document.getElementById('confirmYanaImport');
    const continueButton = document.getElementById('continueNonDuplicateImport');
    if (!modal || !form) return;
    let acknowledged = false;
    const cancelButton = modal.querySelector('[form="cancelYanaImport"]');
    const toggleAllButton = document.getElementById('toggleAllDuplicateCopies');
    const rowViewButtons = Array.from(modal.querySelectorAll ? modal.querySelectorAll('[data-view-duplicate-row]') : []);
    const copyPanels = Array.from(modal.querySelectorAll ? modal.querySelectorAll('[data-duplicate-copy-panel]') : []);

    function syncToggleAllButton() {
        if (!toggleAllButton || copyPanels.length === 0) return;
        const allOpen = copyPanels.every(panel => !panel.hidden);
        toggleAllButton.setAttribute?.('aria-expanded', allOpen ? 'true' : 'false');
        toggleAllButton.textContent = allOpen
            ? (copyPanels.length > 1 ? 'Hide Duplicates' : 'Hide Duplicate')
            : (copyPanels.length > 1 ? 'View Duplicates' : 'View Duplicate');
    }

    function setRowExpanded(rowKey, expanded) {
        const key = String(rowKey);
        const panel = copyPanels.find(el => String(el.dataset?.duplicateCopyPanel) === key);
        const button = rowViewButtons.find(el => String(el.dataset?.viewDuplicateRow) === key);
        if (panel) panel.hidden = !expanded;
        if (button) {
            button.setAttribute?.('aria-expanded', expanded ? 'true' : 'false');
            button.textContent = expanded ? 'Hide Duplicate' : 'View Duplicate';
        }
        syncToggleAllButton();
        return panel || null;
    }

    rowViewButtons.forEach(button => {
        button.addEventListener('click', () => {
            const rowKey = button.dataset?.viewDuplicateRow;
            const panel = copyPanels.find(el => String(el.dataset?.duplicateCopyPanel) === String(rowKey));
            const shouldExpand = panel ? Boolean(panel.hidden) : true;
            setRowExpanded(rowKey, shouldExpand);
        });
    });

    toggleAllButton?.addEventListener('click', () => {
        const shouldExpand = copyPanels.some(panel => Boolean(panel.hidden));
        copyPanels.forEach(panel => setRowExpanded(panel.dataset?.duplicateCopyPanel, shouldExpand));
    });

    function openModal(focusRowKey) {
        acknowledged = false;
        modal.style.display = 'flex';
        if (focusRowKey !== undefined && focusRowKey !== null && focusRowKey !== '') {
            const panel = setRowExpanded(focusRowKey, true);
            panel?.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' });
        }
        (continueButton || cancelButton)?.focus();
    }

    document.querySelectorAll('[data-review-duplicates]').forEach(button => {
        button.addEventListener('click', () => {
            openModal(button.dataset?.focusDuplicateRow);
        });
    });

    form.addEventListener('submit', event => {
        if (!acknowledged || !continueButton) {
            event.preventDefault();
            openModal();
        }
    });

    modal.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        const focusables = modal.querySelectorAll
            ? Array.from(modal.querySelectorAll('button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'))
                .filter(el => !el.hidden && (!el.closest || !el.closest('[hidden]')))
            : [cancelButton, continueButton].filter(Boolean);
        const first = focusables[0] || cancelButton;
        const last = focusables[focusables.length - 1] || continueButton || first;
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first?.focus();
        }
    });

    continueButton?.addEventListener('click', () => {
        acknowledged = true;
        modal.style.display = 'none';
        form.requestSubmit();
    });

    syncToggleAllButton();
    openModal();
}());
