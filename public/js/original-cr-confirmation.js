(() => {
    document.querySelectorAll('[data-saved-original-cr][data-update-url]').forEach(control => {
        if (control.dataset.originalCrBound === 'true') return;
        control.dataset.originalCrBound = 'true';

        const confirm = control.querySelector('[data-confirm-original-cr]');
        const undo = control.querySelector('[data-undo-original-cr]');
        const status = control.querySelector('[data-original-cr-status]');
        const value = control.querySelector('[data-original-cr-value]');
        if (!confirm || !undo) return;

        const form = control.closest('form.rfp-registration-upload');
        const rfpConfirmations = control.closest('.rfp-registration-confirmations');
        let confirmed = control.dataset.originalCrConfirmed === 'true';
        let pending = false;

        function requestLocked() {
            return form
                ? form.dataset.registrationSaved === 'true' && form.dataset.registrationEditing !== 'true'
                : control.dataset.originalCrRequestLocked === 'true';
        }

        function requestSaving() {
            return form?.dataset.registrationSaving === 'true' || form?.dataset.requestStateSaving === 'true';
        }

        function transmittalFiled() {
            return control.dataset.originalCrTransmittalFiled === 'true';
        }

        function confirmationLocked() {
            return !rfpConfirmations && requestLocked() && !transmittalFiled();
        }

        function undoLocked() {
            return rfpConfirmations ? transmittalFiled() : requestLocked();
        }

        function updateButtons() {
            const locked = undoLocked();
            confirm.textContent = confirmed ? 'Yes' : 'Confirm';
            confirm.classList?.toggle('is-confirmed-yes', confirmed);
            if (confirm.dataset) {
                confirm.dataset.confirmed = confirmed ? 'true' : 'false';
            }
            confirm.disabled = pending || confirmed || confirmationLocked() || requestSaving();
            confirm.title = confirmed ? 'Original CR copy confirmation is already saved'
                : confirmationLocked() ? 'Choose Undo Request to change Original CR copy confirmation.' : '';
            undo.hidden = !confirmed || locked;
            undo.disabled = pending || locked;
        }

        async function save(available) {
            if (pending || available === confirmed || requestSaving() || (available ? confirm : undo).disabled) return;
            pending = true;
            updateButtons();
            try {
                const dialogTitle = available ? 'Confirm Original CR Copy?' : 'Undo Original CR Copy?';
                const dialogMessage = available
                    ? 'Are you sure you want to confirm the Original CR copy? The original will be sent only to CNC for bank/company transmittal.'
                    : 'Undo Original CR copy confirmation for this vehicle?';
                const proceed = window.GLSDialog?.confirm
                    ? await window.GLSDialog.confirm(dialogMessage, {
                        title: dialogTitle,
                        confirmText: available ? 'Confirm' : 'Undo',
                        cancelText: 'Keep previous value',
                    })
                    : window.confirm(dialogMessage);
                if (!proceed || (undoLocked() && !available) || requestSaving()) return;

                control.setAttribute('aria-busy', 'true');
                status.hidden = false;
                status.removeAttribute('data-error');
                status.textContent = '';
                const response = await fetch(control.dataset.updateUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ has_original_cr: available, original_cr_confirmed: true }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || typeof data?.has_original_cr !== 'boolean') {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to save Original CR copy status. Please try again.');
                }
                confirmed = data.has_original_cr;
                updateButtons();
                if (value) {
                    value.textContent = '';
                }
                if (rfpConfirmations) {
                    status.hidden = true;
                    globalThis.window?.GLSViewSnap?.snap?.(control.closest?.('.rfp-registration-vehicle') || control, { block: 'nearest' });
                } else {
                    status.textContent = 'Saved.';
                    const snapHost = control.closest?.('.rfp-registration-vehicle');
                    const snapSelector = snapHost?.id
                        ? `#${snapHost.id}`
                        : (control.closest?.('.vehicle-detail-card') ? '.vehicle-detail-card' : '[data-saved-original-cr]');
                    globalThis.window?.GLSViewSnap?.remember?.(snapSelector, { block: 'start' });
                    window.location.reload();
                }
            } catch (error) {
                status.hidden = false;
                status.setAttribute('data-error', '');
                const errMsg = error.message || 'Unable to save Original CR copy status. Please try again.';
                status.textContent = errMsg;
                if (window.GLSDialog?.alert) {
                    await window.GLSDialog.alert(errMsg, {
                        title: 'Original CR Copy Update',
                        tone: 'warning',
                    });
                }
            } finally {
                control.removeAttribute('aria-busy');
                pending = false;
                updateButtons();
            }
        }

        confirm.addEventListener('click', () => save(true));
        undo.addEventListener('click', () => save(false));
        form?.addEventListener('rfp:registration-edit-state', updateButtons);
        updateButtons();
    });
})();
