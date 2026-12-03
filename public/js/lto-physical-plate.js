(() => {
    document.querySelectorAll('[data-physical-plate-edit]').forEach(button => {
        const box = button.querySelector('[data-physical-plate]');
        const status = button.parentElement.querySelector('[data-physical-plate-status]');
        const undoButton = button.parentElement.querySelector('[data-undo-physical-plate-table]');
        let pending = false;

        async function saveAvailability(desired) {
            if (status) {
                status.hidden = false;
                status.removeAttribute('data-error');
                status.textContent = 'Saving...';
            }
            const response = await fetch(button.dataset.updateUrl, {
                method: 'PATCH',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({ has_physical_plate: desired, physical_plate_confirmed: true }),
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || typeof data?.has_physical_plate !== 'boolean') {
                throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to save physical plate availability. Please try again.');
            }

            const available = data.has_physical_plate;
            const isDocumentLink = 'documentAvailable' in button.dataset;
            if (box) box.checked = available;
            if (typeof button.getAttribute !== 'function' || button.getAttribute('role') === 'switch') {
                button.setAttribute('aria-checked', String(available));
            }
            if (isDocumentLink) {
                button.dataset.documentAvailable = String(available);
                button.setAttribute('aria-label', `Physical Plate for vehicle ${button.dataset.vehicleCs} (${available ? 'available' : 'unavailable'})`);
            } else {
                button.setAttribute('aria-label', `Physical plate ${available ? 'available' : 'not available'} for vehicle ${button.dataset.vehicleCs}. Click to change availability.`);
            }
            const row = button.closest?.('[data-record-id]');
            if (row) {
                row.dataset.exportPhysicalPlate = available ? 'Yes' : 'No';
                const badge = row.querySelector('[data-vehicle-status-badge] .badge');
                if (badge && data.display_status) {
                    const upperStatus = data.display_status.toUpperCase();
                    badge.textContent = upperStatus === 'COMPLETED'
                        ? 'Completed Transmittal'
                        : (data.display_status_label || data.display_status);
                    const tone = ['COMPLETED', 'TRANSMITTED'].includes(upperStatus) ? 'green'
                        : (upperStatus.startsWith('PENDING TRANSMITTAL') || ['ON GOING', 'PENDING TRANSIT', 'PARTIALLY REGISTERED', 'PARTIAL', 'FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'].includes(upperStatus)) ? 'amber'
                        : upperStatus === 'FOR REQUEST' ? 'teal'
                        : (upperStatus === 'CLOSED' || upperStatus === 'REGISTERED') ? 'cyan' : 'blue';
                    badge.className = `badge status-card-tone-badge tone-${tone}`;
                }
                Object.entries(data.request_status_labels || data.request_statuses || {}).forEach(([id, label]) => {
                    document.querySelectorAll(`[data-linked-request-status="${id}"]`).forEach(status => { status.textContent = label; });
                });
                if (typeof row.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
                    row.dispatchEvent(new CustomEvent('gls:physical-plate-updated', {
                        bubbles: true,
                        detail: { recordId: row.dataset.recordId, hasPhysicalPlate: available },
                    }));
                }
                if (typeof data.transmittal_selectable === 'boolean') {
                    row.dispatchEvent(new CustomEvent('gls:transmittal-availability', {
                        bubbles: true,
                        detail: { recordId: row.dataset.recordId, eligible: data.transmittal_selectable },
                    }));
                }
            }
            if (status) {
                status.textContent = isDocumentLink
                    ? (available ? 'Physical plate confirmed.' : 'Physical plate confirmation undone.')
                    : (available ? 'Saved: Physical plate available.' : 'Saved: No physical plate yet.');
            }
            return available;
        }

        async function changeAvailability() {
            if (pending) return;
            pending = true;
            try {
                if (!button.dataset.updateUrl) {
                    await window.GLSDialog.alert('Only LTO Staff and Supervisors can change physical plate availability.', {
                        title: 'Physical Plate Available?',
                    });
                    return;
                }
                const isDocumentLink = 'documentAvailable' in button.dataset;
                const current = isDocumentLink ? button.dataset.documentAvailable === 'true' : (box ? Boolean(box.checked) : (typeof button.getAttribute === 'function' && button.getAttribute('aria-checked') === 'true'));
                const desired = !current;
                const message = isDocumentLink
                    ? (desired
                        ? `Confirm the physical plate for vehicle ${button.dataset.vehicleCs}?`
                        : `Undo physical plate confirmation for vehicle ${button.dataset.vehicleCs}?`)
                    : '';
                const proceed = await window.GLSDialog.confirm(message, {
                    title: isDocumentLink ? 'Physical Plate' : 'Physical Plate Available?',
                    confirmText: desired ? 'Confirm' : 'Undo',
                    cancelText: 'Keep previous value',
                });
                if (!proceed) return;

                button.disabled = true;
                if (undoButton) undoButton.disabled = true;
                button.setAttribute('aria-busy', 'true');
                const available = await saveAvailability(desired);
                if (undoButton) {
                    undoButton.hidden = !available;
                }
            } catch (error) {
                if (status) {
                    status.hidden = false;
                    status.setAttribute('data-error', '');
                    status.textContent = error.message || 'Unable to save physical plate availability. Please try again.';
                }
            } finally {
                button.disabled = false;
                if (undoButton) undoButton.disabled = false;
                button.removeAttribute('aria-busy');
                pending = false;
            }
        }

        button.addEventListener('click', changeAvailability);
        undoButton?.addEventListener('click', changeAvailability);
    });
})();
