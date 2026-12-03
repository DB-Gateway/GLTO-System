(() => {
    document.querySelectorAll('[data-bank-transmittal-control][data-update-url]').forEach(control => {
        if (control.dataset.bankTransmittalBound === 'true') return;
        control.dataset.bankTransmittalBound = 'true';

        const confirmBtn = control.querySelector('[data-confirm-bank-transmittal]');
        const undoBtn = control.querySelector('[data-undo-bank-transmittal]');
        const status = control.querySelector('[data-bank-transmittal-status]');
        const value = control.querySelector('[data-bank-transmittal-value]');
        if (!confirmBtn) return;

        let completed = control.dataset.completed === 'true';
        const isIconOnly = control.dataset.iconOnly === 'true' || Boolean(confirmBtn.classList?.contains?.('bank-transmittal-icon-btn'));
        let pending = false;

        function updateButtons() {
            const cs = control.dataset.vehicleCs || 'this vehicle';
            confirmBtn.hidden = false;
            if (!isIconOnly) {
                confirmBtn.textContent = completed ? 'Yes' : 'Confirm';
            }
            confirmBtn.classList?.toggle('is-confirmed-yes', completed);
            if (confirmBtn.dataset) {
                confirmBtn.dataset.confirmed = completed ? 'true' : 'false';
            }
            confirmBtn.disabled = pending || (!isIconOnly && completed);
            if (isIconOnly) {
                confirmBtn.setAttribute('aria-checked', String(completed));
                confirmBtn.title = `${completed ? 'Undo' : 'Confirm'} Bank Transmittal for vehicle ${cs}`;
            } else {
                confirmBtn.title = completed ? 'Bank Transmittal is already confirmed' : `Confirm Bank Transmittal for vehicle ${cs}`;
                confirmBtn.setAttribute('aria-label', completed
                    ? `Bank Transmittal confirmed for vehicle ${cs}`
                    : `Confirm completed Bank Transmittal for vehicle ${cs}`);
                if (completed) {
                    confirmBtn.removeAttribute('aria-haspopup');
                } else {
                    confirmBtn.setAttribute('aria-haspopup', 'dialog');
                }
            }
            if (undoBtn) {
                undoBtn.hidden = !completed;
                undoBtn.disabled = pending;
            }
        }

        async function save(desired) {
            if (pending || completed === desired || (isIconOnly || desired ? confirmBtn : undoBtn)?.disabled) return;
            pending = true;
            updateButtons();
            try {
                const cs = control.dataset.vehicleCs || 'this vehicle';
                const proceed = window.GLSDialog?.confirm
                    ? await window.GLSDialog.confirm(
                        desired
                            ? `Confirm that Bank Transmittal is completed for vehicle ${cs}?`
                            : `Undo completed Bank Transmittal status for vehicle ${cs}?`,
                        {
                            title: desired ? 'Complete Bank Transmittal' : 'Undo Bank Transmittal',
                            confirmText: desired ? 'Confirm' : 'Undo',
                            cancelText: 'Cancel',
                        }
                    )
                    : true;
                if (!proceed) return;

                control.setAttribute('aria-busy', 'true');
                if (status) {
                    status.hidden = false;
                    status.removeAttribute('data-error');
                    status.textContent = '';
                }

                const response = await fetch(control.dataset.updateUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ completed: desired, confirmed: true }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || typeof data?.completed !== 'boolean') {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to update Bank Transmittal status. Please try again.');
                }

                completed = data.completed;
                control.dataset.completed = String(completed);
                updateButtons();
                const pendingLabel = data.display_status_label || data.display_status || 'Pending Transmittal (CNC)';
                if (value) {
                    value.textContent = completed ? 'Completed Transmittal' : pendingLabel;
                }

                const row = control.closest?.('[data-record-id]');
                if (row) {
                    const badge = row.querySelector('[data-vehicle-status-badge] .badge');
                    if (badge && data.display_status) {
                        const upperStatus = data.display_status.toUpperCase();
                        badge.textContent = data.display_status_label || data.display_status;
                        const tone = upperStatus === 'TRANSMITTED' ? 'green' : 'amber';
                        badge.className = `badge status-card-tone-badge tone-${tone}`;
                    }
                }

                if (status) {
                    status.textContent = completed ? 'Saved: Completed Transmittal.' : `Saved: ${pendingLabel}.`;
                }
                const inTable = Boolean(control.closest?.('table'));
                const vehicleCard = control.closest?.('.rfp-registration-vehicle');
                if (control.dataset.reloadOnSave === 'true') {
                    if (!inTable) {
                        const snapSelector = vehicleCard?.id
                            ? `#${vehicleCard.id}`
                            : '[data-bank-transmittal-control]';
                        globalThis.window?.GLSViewSnap?.remember?.(snapSelector, { block: 'start' });
                    }
                    window.location.reload();
                } else if (!inTable) {
                    globalThis.window?.GLSViewSnap?.snap?.(vehicleCard || control, { block: 'nearest' });
                }
            } catch (error) {
                const errMsg = error.message || 'Unable to update Bank Transmittal status. Please try again.';
                if (status) {
                    status.hidden = false;
                    status.setAttribute('data-error', '');
                    status.textContent = errMsg;
                }
                if (window.GLSDialog?.alert) {
                    await window.GLSDialog.alert(errMsg, {
                        title: 'Bank Transmittal Update',
                        tone: 'warning',
                    });
                }
            } finally {
                control.removeAttribute('aria-busy');
                pending = false;
                updateButtons();
            }
        }

        updateButtons();
        confirmBtn.addEventListener('click', () => save(isIconOnly ? !completed : true));
        undoBtn?.addEventListener('click', () => save(false));
    });
})();
