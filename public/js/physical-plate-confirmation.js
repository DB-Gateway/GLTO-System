(() => {
    document.querySelectorAll('[data-saved-physical-plate][data-update-url]').forEach(control => {
        const confirm = control.querySelector('[data-confirm-physical-plate]');
        const undo = control.querySelector('[data-undo-physical-plate]');
        const status = control.querySelector('[data-physical-plate-status]');
        const value = control.querySelector('[data-physical-plate-value]');
        let confirmed = confirm.disabled;
        let pending = false;

        async function save(available) {
            if (pending || (available ? confirm : undo).disabled) return;
            pending = true;
            confirm.disabled = true;
            undo.disabled = true;
            try {
                if (available && !await window.GLSDialog.confirm('Physical Plate Available?', {
                    title: 'Physical Plate Available?',
                    confirmText: 'Confirm',
                    cancelText: 'Keep previous value',
                })) return;

                control.setAttribute('aria-busy', 'true');
                status.hidden = false;
                status.removeAttribute('data-error');
                status.textContent = '';
                const response = await fetch(control.dataset.updateUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({ has_physical_plate: available, physical_plate_confirmed: true }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || typeof data?.has_physical_plate !== 'boolean') {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to save physical plate availability. Please try again.');
                }
                confirmed = data.has_physical_plate;
                value.textContent = confirmed ? '' : '';
                status.textContent = 'Saved.';
                // Refresh the lifecycle, document counts and receipt eligibility together.
                const snapHost = control.closest?.('.rfp-registration-vehicle');
                const snapSelector = snapHost?.id
                    ? `#${snapHost.id}`
                    : (control.closest?.('.rfp-physical-plate-container')
                        ? '.rfp-physical-plate-container'
                        : (control.closest?.('.vehicle-detail-card') ? '.vehicle-detail-card' : '[data-saved-physical-plate]'));
                globalThis.window?.GLSViewSnap?.remember?.(snapSelector, { block: 'start' });
                window.location.reload();
            } catch (error) {
                status.hidden = false;
                status.setAttribute('data-error', '');
                const errMsg = error.message || 'Unable to save physical plate availability. Please try again.';
                status.textContent = errMsg;
                if (window.GLSDialog?.alert) {
                    await window.GLSDialog.alert(errMsg, {
                        title: 'Plate Availability Update',
                        tone: 'warning',
                    });
                }
            } finally {
                confirm.disabled = confirmed;
                confirm.textContent = confirmed ? 'Yes' : 'Confirm';
                confirm.classList?.toggle('is-confirmed-yes', confirmed);
                if (confirm.dataset) {
                    confirm.dataset.confirmed = confirmed ? 'true' : 'false';
                }
                if (confirmed) {
                    confirm.title = 'Physical plate availability is already saved';
                } else {
                    confirm.removeAttribute('title');
                }
                undo.hidden = !confirmed;
                undo.disabled = false;
                control.removeAttribute('aria-busy');
                pending = false;
            }
        }

        confirm.addEventListener('click', () => save(true));
        undo.addEventListener('click', () => save(false));
    });
})();
