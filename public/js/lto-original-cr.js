(() => {
    document.querySelectorAll('[data-original-cr-edit]').forEach(button => {
        if (button.dataset.originalCrBound === 'true') return;
        button.dataset.originalCrBound = 'true';

        const box = button.querySelector('[data-original-cr]');
        const status = button.parentElement?.querySelector('[data-original-cr-status]');
        let pending = false;

        async function saveAvailability(desired) {
            if (status) {
                status.hidden = false;
                status.removeAttribute('data-error');
                status.textContent = '';
            }
            const response = await fetch(button.dataset.updateUrl, {
                method: 'PATCH',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({ has_original_cr: desired, original_cr_confirmed: true }),
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || typeof data?.has_original_cr !== 'boolean') {
                throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to save Original CR copy status. Please try again.');
            }

            button.dataset.documentAvailable = String(data.has_original_cr);
            if (box) box.checked = data.has_original_cr;
            if (button.getAttribute('role') === 'switch') button.setAttribute('aria-checked', String(data.has_original_cr));
            button.setAttribute('aria-label', `CR Original for vehicle ${button.dataset.vehicleCs} (${data.has_original_cr ? 'available' : 'unavailable'})`);
            const row = button.closest?.('[data-record-id]');
            if (row) {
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
                    document.querySelectorAll(`[data-linked-request-status="${id}"]`).forEach(el => { el.textContent = label; });
                });
                if (typeof row.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
                    row.dispatchEvent(new CustomEvent('gls:original-cr-updated', {
                        bubbles: true,
                        detail: { recordId: row.dataset.recordId, hasOriginalCr: data.has_original_cr },
                    }));
                }
            }
            if (status) {
                status.textContent = data.has_original_cr ? 'Original CR confirmed.' : 'Original CR confirmation undone.';
            }
        }

        button.addEventListener('click', async () => {
            if (pending) return;
            pending = true;
            try {
                if (!button.dataset.updateUrl) {
                    if (window.GLSDialog?.alert) {
                        await window.GLSDialog.alert('Only LTO Staff and Supervisors can confirm Original CR copy availability.', {
                            title: 'Original CR Copy Available?',
                        });
                    }
                    return;
                }
                const desired = button.dataset.documentAvailable !== 'true';
                const message = desired
                    ? 'Are you sure you want to confirm the Original CR copy? The original will be sent only to CNC for bank/company transmittal.'
                    : 'Undo Original CR copy confirmation for this vehicle?';
                const proceed = window.GLSDialog?.confirm
                    ? await window.GLSDialog.confirm(message, {
                        title: desired ? 'Confirm Original CR Copy?' : 'Undo Original CR Copy?',
                        confirmText: desired ? 'Confirm' : 'Undo',
                        cancelText: 'Keep previous value',
                    })
                    : window.confirm(message);
                if (!proceed) return;

                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
                await saveAvailability(desired);
            } catch (error) {
                if (status) {
                    status.hidden = false;
                    status.setAttribute('data-error', '');
                    status.textContent = error.message || 'Unable to save Original CR copy status. Please try again.';
                }
                if (window.GLSDialog?.alert) {
                    await window.GLSDialog.alert(error.message || 'Unable to save Original CR copy status. Please try again.', {
                        title: 'Original CR Copy Update',
                        tone: 'warning',
                    });
                }
            } finally {
                button.disabled = false;
                button.removeAttribute('aria-busy');
                pending = false;
            }
        });
    });
})();
