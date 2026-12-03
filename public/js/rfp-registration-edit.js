(function () {
    'use strict';

    function documentIds(form) {
        try { return JSON.parse(form.dataset.registrationDocumentIds || '[]').map(String); }
        catch (ignore) { return []; }
    }

    function setEditing(form, editing) {
        form.dataset.registrationEditing = editing ? 'true' : 'false';
        const locked = form.dataset.registrationSaved === 'true' && !editing;
        form.querySelectorAll('[data-undo-registration-document]').forEach(function (button) {
            button.hidden = locked;
            button.disabled = locked;
        });
        const plateUndo = form.querySelector('[data-undo-physical-plate]');
        const plate = form.querySelector('[data-physical-plate-select]');
        const plateConfirm = form.querySelector('[data-confirm-physical-plate]');
        const plateConfirmed = plate?.value === '1';
        if (plateConfirm) {
            plateConfirm.textContent = plateConfirmed ? 'Yes' : 'Confirm';
            plateConfirm.classList?.toggle('is-confirmed-yes', plateConfirmed);
            if (plateConfirm.dataset) {
                plateConfirm.dataset.confirmed = plateConfirmed ? 'true' : 'false';
            }
            plateConfirm.disabled = locked || plateConfirmed;
        }
        if (plateUndo) {
            plateUndo.hidden = !plateConfirmed || locked;
            plateUndo.disabled = locked;
        }
        const undo = form.querySelector('[data-undo-registration-request]');
        if (undo) undo.hidden = !locked;
        const help = form.querySelector('[data-registration-edit-help]');
        if (help) {
            help.hidden = form.dataset.registrationSaved !== 'true' && !editing;
            help.textContent = editing
                ? 'Request in progress. Make your changes, then choose Save Request.'
                : 'Choose Undo Request to make changes.';
        }
        const save = form.querySelector('[data-vehicle-upload-submit]');
        if (save && locked) save.disabled = true;
        form.dispatchEvent(new CustomEvent('rfp:registration-edit-state', { bubbles: true }));
    }

    function lock(form) {
        try { window.sessionStorage.removeItem(form.dataset.registrationEditKey); } catch (ignore) {}
        form.dataset.registrationSaved = 'true';
        setEditing(form, false);
        globalThis.window?.GLSViewSnap?.snap?.(form.closest?.('.rfp-registration-vehicle') || form, { block: 'start' });
    }

    async function submitState(form, url) {
        if (form.dataset.requestStateSaving === 'true') return;
        form.dataset.requestStateSaving = 'true';
        const buttons = [...form.querySelectorAll('[data-undo-registration-request], [data-vehicle-upload-submit]')];
        const states = buttons.map(button => button.disabled);
        buttons.forEach(button => { button.disabled = true; });
        try {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': form.querySelector('input[name="_token"]')?.value || '' },
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Request could not be updated.');
            if (url === form.dataset.registrationSaveUrl) lock(form);
            const targetId = 'vehicle-registration-' + form.dataset.itemId;
            globalThis.window?.GLSViewSnap?.remember?.('#' + targetId, { block: 'start' });
            window.location.hash = targetId;
            window.location.reload();
        } catch (error) {
            buttons.forEach((button, index) => { button.disabled = states[index]; });
            await window.GLSDialog?.alert(error.message, { title: 'Request could not be updated', tone: 'danger' });
        } finally {
            delete form.dataset.requestStateSaving;
        }
    }

    window.GLSRfpRegistrationEdit = Object.freeze({ lock, save: form => submitState(form, form.dataset.registrationSaveUrl) });

    document.querySelectorAll('form.rfp-registration-upload[data-registration-edit-key]').forEach(function (form) {
        let editing = false;
        try {
            const allowedIds = JSON.parse(window.sessionStorage.getItem(form.dataset.registrationEditKey) || 'null');
            // Document removal preserves the unlock through reloads. New uploads require a new Undo Request.
            editing = Array.isArray(allowedIds) && documentIds(form).every(id => allowedIds.includes(id));
        } catch (ignore) {}
        if (form.dataset.registrationReopenUrl) editing = form.dataset.registrationReopened === 'true';
        setEditing(form, editing);
        form.querySelector('[data-undo-registration-request]')?.addEventListener('click', function () {
            if (form.dataset.autoSaving === 'true' || form.dataset.registrationSaving === 'true' || window.GLSLoading?.busy) return;
            if (form.dataset.registrationReopenUrl) {
                submitState(form, form.dataset.registrationReopenUrl);
                return;
            }
            try { window.sessionStorage.setItem(form.dataset.registrationEditKey, JSON.stringify(documentIds(form))); } catch (ignore) {}
            setEditing(form, true);
            globalThis.window?.GLSViewSnap?.snap?.(form.closest?.('.rfp-registration-vehicle') || form, { block: 'start' });
        });
    });
})();
