(() => {
    function createReceiptModal() {
        let modal = document.getElementById('bank-transmittal-receipt-modal');
        if (!modal) {
            modal = document.createElement('div');
            modal.className = 'gls-modal bank-transmittal-receipt-modal no-print';
            modal.id = 'bank-transmittal-receipt-modal';
            modal.setAttribute('data-bank-receipt-modal', '');
            modal.setAttribute('role', 'dialog');
            modal.setAttribute('aria-modal', 'true');
            modal.setAttribute('aria-hidden', 'true');
            modal.setAttribute('aria-labelledby', 'bank-transmittal-receipt-modal-title');
            modal.innerHTML = `
                <div class="modal-card bank-transmittal-receipt-modal-card">
                    <div class="modal-header bank-transmittal-receipt-modal-header">
                        <div class="bank-transmittal-receipt-modal-heading">
                            <h3 class="modal-title" id="bank-transmittal-receipt-modal-title">Confirm Transmittal</h3>
                            <p class="bank-transmittal-receipt-modal-subtitle" data-bank-receipt-modal-subtitle>Upload the scanned Transmittal Receipt to confirm the selected vehicle.</p>
                        </div>
                        <button type="button" class="modal-close" data-bank-receipt-modal-close aria-label="Close Transmittal Receipt upload modal">&times;</button>
                    </div>
                    <div class="modal-body bank-transmittal-receipt-modal-body">
                        <div class="bank-receipt-modal-summary" data-bank-receipt-modal-summary>
                            <div class="bank-receipt-modal-summary-header">
                                <strong>Selected Vehicle</strong>
                                <span class="badge" data-bank-receipt-modal-count>1 vehicle</span>
                            </div>
                            <ul class="transmittal-selected-vehicles bank-receipt-modal-vehicles" data-bank-receipt-modal-vehicles></ul>
                        </div>
                        <div class="rfp-registration-file" data-bank-receipt-drop-zone>
                            <div class="rfp-registration-file-heading">
                                <strong>Transmittal Receipt</strong>
                                <span>Required</span>
                            </div>
                            <p class="rfp-hint" data-bank-receipt-modal-hint>Upload the scanned Transmittal Receipt below to mark Transmittal as <strong>Completed</strong>.</p>
                            <form method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" data-bank-receipt-modal-form novalidate>
                                <div>
                                    <p class="rfp-registration-drop-hint">Drag and drop a scanned receipt anywhere in this upload card, or choose a file below. Accepted formats: PDF, JPG, or PNG · Maximum 10 MB.</p>
                                    <input type="file" name="bank_receipt" id="bankTransmittalSingleReceiptFile" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required data-bank-receipt-modal-input>
                                    <p class="rfp-registration-drop-hint" data-bank-receipt-modal-status role="status" aria-live="polite"></p>
                                    <p class="rfp-registration-drop-error" data-bank-receipt-modal-error role="alert" hidden></p>
                                </div>
                                <div class="rfp-actions bank-receipt-modal-actions">
                                    <button type="submit" class="btn btn-primary" data-bank-receipt-modal-submit>Upload Transmittal Receipt</button>
                                    <button type="button" class="btn btn-secondary" data-bank-receipt-modal-close>Cancel</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            `;
            document.body.appendChild(modal);
        }

        if (modal._bankReceiptController) return modal._bankReceiptController;

        const form = modal.querySelector('[data-bank-receipt-modal-form]');
        const dropZone = modal.querySelector('[data-bank-receipt-drop-zone]');
        const input = modal.querySelector('[data-bank-receipt-modal-input]');
        const statusEl = modal.querySelector('[data-bank-receipt-modal-status]');
        const errorEl = modal.querySelector('[data-bank-receipt-modal-error]');
        const subtitleEl = modal.querySelector('[data-bank-receipt-modal-subtitle]');
        const countEl = modal.querySelector('[data-bank-receipt-modal-count]');
        const listEl = modal.querySelector('[data-bank-receipt-modal-vehicles]');
        const submitBtn = modal.querySelector('[data-bank-receipt-modal-submit]');
        const closeBtns = [...modal.querySelectorAll('[data-bank-receipt-modal-close]')];
        if (!form || !dropZone || !input || !submitBtn) return null;

        const defaultSubmitText = (submitBtn.textContent || 'Upload Transmittal Receipt').trim();
        let activeConfig = null;
        let uploading = false;
        let dragDepth = 0;

        const isFileDrag = event => Array.from(event.dataTransfer?.types || []).includes('Files');

        function resetDrag() {
            dragDepth = 0;
            dropZone.classList.remove('is-dragging');
        }

        function setStatus(message = '', isError = false) {
            if (!statusEl) return;
            statusEl.textContent = message;
            statusEl.classList.toggle('rfp-registration-drop-error', isError);
        }

        function setError(message = '') {
            if (!errorEl) return;
            errorEl.textContent = message;
            errorEl.hidden = !message;
        }

        function validateFile(file) {
            if (!file) {
                return 'Please choose a PDF, JPG, or PNG Transmittal Receipt file.';
            }
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name) ||
                (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
                return 'Please choose a PDF, JPG, or PNG file.';
            }
            if (file.size > 10 * 1024 * 1024) {
                return 'The Transmittal Receipt must be no larger than 10 MB.';
            }
            return '';
        }

        function setBusy(busy) {
            uploading = busy;
            input.disabled = busy;
            submitBtn.disabled = busy;
            submitBtn.textContent = busy ? 'Uploading…' : defaultSubmitText;
            closeBtns.forEach(btn => { btn.disabled = busy; });
            modal.setAttribute('aria-busy', busy ? 'true' : 'false');
        }

        function close() {
            if (uploading) return;
            const trigger = activeConfig?.trigger;
            activeConfig = null;
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
            resetDrag();
            setStatus('');
            setError('');
            if (trigger && typeof trigger.focus === 'function') {
                trigger.focus();
            }
        }

        function open(config) {
            activeConfig = config;
            form.reset();
            resetDrag();
            setStatus('');
            setError('');
            setBusy(false);

            if (countEl) countEl.textContent = '1 vehicle';
            if (subtitleEl) {
                subtitleEl.textContent = `Upload the scanned Transmittal Receipt to confirm ${config.term} for vehicle ${config.csNo}.`;
            }
            if (listEl) {
                listEl.replaceChildren();
                const li = document.createElement('li');
                const parts = [config.csNo || `#${config.recordId}`];
                if (config.customer) parts.push(config.customer);
                if (config.transmittalRef) parts.push(config.transmittalRef);
                li.textContent = parts.join(' · ');
                listEl.appendChild(li);
            }

            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            input.focus();
        }

        input.addEventListener('change', () => {
            setError('');
            const file = input.files?.[0];
            if (!file) {
                setStatus('');
                return;
            }
            const err = validateFile(file);
            if (err) {
                setStatus(err, true);
                return;
            }
            setStatus(`Selected: ${file.name}`);
        });

        dropZone.addEventListener('dragenter', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            if (!input.disabled && ++dragDepth) {
                dropZone.classList.add('is-dragging');
            }
        });
        dropZone.addEventListener('dragover', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = input.disabled ? 'none' : 'copy';
        });
        dropZone.addEventListener('dragleave', event => {
            event.preventDefault();
            if (--dragDepth <= 0) resetDrag();
        });
        dropZone.addEventListener('drop', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            resetDrag();
            if (input.disabled) return;
            const file = event.dataTransfer?.files?.[0];
            if (!file) return;
            const err = validateFile(file);
            if (err) {
                setStatus(err, true);
                return;
            }
            if (typeof DataTransfer !== 'undefined') {
                const dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
            }
            setError('');
            setStatus(`Selected: ${file.name}`);
        });

        closeBtns.forEach(btn => btn.addEventListener('click', close));
        modal.addEventListener('click', event => {
            if (event.target === modal) close();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && modal.classList.contains('open')) {
                close();
            }
        });

        form.addEventListener('submit', async event => {
            if (!activeConfig) return;
            event.preventDefault();
            if (uploading) return;

            const file = input.files?.[0];
            const err = validateFile(file);
            if (err) {
                setError(err);
                return;
            }

            setError('');
            setBusy(true);
            try {
                const formData = new FormData();
                formData.append('_method', 'PATCH');
                formData.append('completed', '1');
                formData.append('confirmed', '1');
                formData.append('record_ids[]', String(activeConfig.recordId));
                formData.append('bank_receipt', file);

                const response = await fetch(activeConfig.url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: formData,
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || typeof data?.completed !== 'boolean') {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || `Unable to upload Transmittal Receipt. Please try again.`);
                }

                const onSuccess = activeConfig.onSuccess;
                setBusy(false);
                close();
                if (typeof onSuccess === 'function') {
                    onSuccess(data);
                }
            } catch (error) {
                setBusy(false);
                setError(error.message || 'Unable to upload Transmittal Receipt. Please try again.');
            }
        });

        modal._bankReceiptController = { open, close };
        return modal._bankReceiptController;
    }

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
        const term = (control.dataset.transmittalTerm || 'Bank/Company Transmittal').trim();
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
                confirmBtn.title = `${completed ? 'Undo' : 'Confirm'} ${term} for vehicle ${cs}`;
            } else {
                confirmBtn.title = completed ? `${term} is already confirmed` : `Confirm ${term} for vehicle ${cs}`;
                confirmBtn.setAttribute('aria-label', completed
                    ? `${term} confirmed for vehicle ${cs}`
                    : `Confirm completed ${term} for vehicle ${cs}`);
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

        function applyResult(data) {
            completed = Boolean(data.completed);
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
                status.hidden = false;
                status.removeAttribute('data-error');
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
        }

        async function save(desired) {
            if (pending || completed === desired || (isIconOnly || desired ? confirmBtn : undoBtn)?.disabled) return;

            if (desired && control.dataset.batchUrl && control.dataset.recordId) {
                const modal = createReceiptModal();
                if (modal) {
                    modal.open({
                        url: control.dataset.batchUrl,
                        recordId: control.dataset.recordId,
                        csNo: control.dataset.vehicleCs || 'this vehicle',
                        customer: control.dataset.vehicleCustomer || '',
                        transmittalRef: control.dataset.transmittalRef || '',
                        term,
                        trigger: confirmBtn,
                        onSuccess: applyResult,
                    });
                    return;
                }
            }

            pending = true;
            updateButtons();
            try {
                const cs = control.dataset.vehicleCs || 'this vehicle';
                const proceed = window.GLSDialog?.confirm
                    ? await window.GLSDialog.confirm(
                        desired
                            ? `Confirm that ${term} is completed for vehicle ${cs}?`
                            : `Undo completed ${term} status for vehicle ${cs}?`,
                        {
                            title: desired ? `Complete ${term}` : `Undo ${term}`,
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

                const useBatchUndo = !desired && control.dataset.batchUrl && control.dataset.recordId;
                const endpoint = useBatchUndo ? control.dataset.batchUrl : control.dataset.updateUrl;
                const payload = useBatchUndo
                    ? { record_ids: [Number(control.dataset.recordId)], completed: false, confirmed: true }
                    : { completed: desired, confirmed: true };

                const response = await fetch(endpoint, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify(payload),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || typeof data?.completed !== 'boolean') {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || `Unable to update ${term} status. Please try again.`);
                }

                applyResult(data);
            } catch (error) {
                const errMsg = error.message || `Unable to update ${term} status. Please try again.`;
                if (status) {
                    status.hidden = false;
                    status.setAttribute('data-error', '');
                    status.textContent = errMsg;
                }
                if (window.GLSDialog?.alert) {
                    await window.GLSDialog.alert(errMsg, {
                        title: `${term} Update`,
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
