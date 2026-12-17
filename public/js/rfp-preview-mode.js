(() => {
    'use strict';

    const page = document.getElementById('rfpPreviewPage');
    const form = document.getElementById('rfpForm');
    const panel = document.getElementById('rfpEditPanel');
    const toggle = document.getElementById('editRfpDetailsButton');
    const preview = document.getElementById('rfpLivePreview');
    const summarySection = page?.querySelector('.rfp-request-summary');
    const inlineEdit = page?.dataset.rfpInlineEdit === 'true';
    if (!page || !form || (!panel && !inlineEdit) || !toggle || !preview) return;

    const originalInputState = new WeakMap();
    const lockPreviewInputs = editing => {
        preview.querySelectorAll('input, textarea').forEach(input => {
            if (!originalInputState.has(input)) {
                originalInputState.set(input, {
                    readOnly: input.readOnly,
                    tabIndex: input.getAttribute('tabindex'),
                });
            }
            const original = originalInputState.get(input);
            input.readOnly = editing ? original.readOnly : true;
            if (!editing) input.setAttribute('tabindex', '-1');
            else if (original.tabIndex === null) input.removeAttribute('tabindex');
            else input.setAttribute('tabindex', original.tabIndex);
        });
    };

    const setEditing = (editing, focus = false, snapView = false) => {
        page.dataset.rfpMode = editing ? 'edit' : 'preview';
        if (panel) {
            panel.inert = inlineEdit ? true : !editing;
        }
        toggle.textContent = editing ? 'Review preview' : 'Edit details';
        toggle.setAttribute('aria-expanded', String(editing));
        const modeLabel = document.getElementById('rfpModeLabel');
        if (modeLabel) {
            modeLabel.textContent = editing
                ? (modeLabel.dataset.editLabel || 'Editing request details')
                : (modeLabel.dataset.previewLabel || 'Request preview');
        }
        lockPreviewInputs(editing);
        const editTarget = inlineEdit ? (summarySection || preview) : panel;
        if (editing && focus && editTarget) {
            editTarget.querySelector('input:not([type="hidden"]):not([readonly]):not([disabled]), select:not([disabled]), textarea:not([readonly]):not([disabled])')?.focus({ preventScroll: true });
        }
        if (snapView) {
            globalThis.window?.GLSViewSnap?.snap?.(editing ? editTarget : preview, { block: 'start' });
        }
    };

    toggle.addEventListener('click', () => {
        const editing = page.dataset.rfpMode !== 'edit';
        if (!editing) {
            const controls = [...(form.elements ?? form.querySelectorAll('input, select, textarea'))];
            const invalid = controls.find(input => (!inlineEdit || !panel?.contains(input)) && input.willValidate && !input.validity.valid);
            if (invalid) {
                globalThis.window?.GLSViewSnap?.snap?.(invalid.closest?.('.rfp-field, .sp-item-card, .rfp-edit-card, .rfp-request-summary') || invalid, { block: 'center' });
                invalid.reportValidity();
                return;
            }
        }
        setEditing(editing, editing, true);
    });
    // Reveal invalid controls before native browser validation focuses them.
    form.addEventListener('invalid', event => {
        setEditing(true, false, false);
        const invalidTarget = event.target?.closest?.('.rfp-field, .sp-item-card, .rfp-edit-card, .rfp-request-summary') || (inlineEdit ? (summarySection || preview) : panel);
        globalThis.window?.GLSViewSnap?.snap?.(invalidTarget, { block: 'center' });
    }, true);
    document.addEventListener('rfp:edit-required', () => setEditing(true, false, true));
    new MutationObserver(() => lockPreviewInputs(page.dataset.rfpMode === 'edit'))
        .observe(preview, { childList: true, subtree: true });

    setEditing(page.dataset.rfpMode === 'edit');
})();
