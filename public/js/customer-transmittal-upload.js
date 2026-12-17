(() => {
    const drafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;

    // Clean up any stale drafts for transmittals that are already uploaded on the server.
    if (drafts?.remove) {
        document.querySelectorAll('form[action*="/customer-transmittals/"]').forEach(undoForm => {
            const action = undoForm.getAttribute('action') || '';
            if (/\/signed-scan\/undo(?:[?#]|$)/.test(action)) {
                const uploadAction = action.replace(/\/undo(?=[?#]|$)/, '');
                const key = drafts.formKey({ action: uploadAction }, { name: 'document' }, 'transmittal');
                void drafts.remove(key);
            } else if (/\/bank-receipt\/undo(?:[?#]|$)/.test(action)) {
                const uploadAction = action.replace(/\/undo(?=[?#]|$)/, '');
                const key = drafts.formKey({ action: uploadAction }, { name: 'bank_receipt' }, 'transmittal');
                void drafts.remove(key);
            }
        });
    }

    const signedSection = document.getElementById('signedTransmittal');
    const pendingBar = signedSection?.querySelector('[data-transmittal-pending-bar]')
        || document.getElementById('transmittal-pending-uploads-bar');
    const pendingTitle = pendingBar?.querySelector('[data-transmittal-pending-title]') || null;
    const saveAllBtn = pendingBar?.querySelector('[data-transmittal-save-all-btn]') || null;
    const clearAllBtn = pendingBar?.querySelector('[data-transmittal-clear-all-btn]') || null;

    const uploadEntries = [];
    let isSavingAll = false;

    const clearInputSelection = input => {
        try {
            input.value = '';
        } catch {
            // Ignore read-only value errors in synthetic DOMs.
        }
        if (input.files?.length) {
            if (!drafts?.assignFiles?.(input, [])) {
                try {
                    Object.defineProperty(input, 'files', { value: [], configurable: true });
                } catch {
                    // Ignore if files property is non-configurable.
                }
            }
        }
    };

    const getActiveEntries = () => uploadEntries.filter(entry =>
        !entry.uploaded
        && !entry.input.disabled
        && !entry.form.closest('[hidden]')
        && (!signedSection || signedSection.contains(entry.form))
    );

    const getSelectedEntries = () => getActiveEntries().filter(entry => {
        const file = entry.input.files?.[0] || null;
        return Boolean(file && entry.isValidFile(file));
    });

    const resolveTopBarSnapTargets = targetEntries => {
        if (!document.querySelector('.vehicle-show-header-bar')) {
            return null;
        }
        const modalIds = [];
        targetEntries.forEach(entry => {
            if (entry.isBankReceipt) return;
            const container = entry.form.closest?.('.transmittal-step-container, [data-plate-transmittal-card]');
            const modalId = container?.querySelector?.('[data-transmittal-document-open]')?.dataset?.transmittalDocumentOpen || '';
            if (modalId && !modalIds.includes(modalId)) {
                modalIds.push(modalId);
            }
        });
        if (modalIds.length > 0) {
            return modalIds.map(id => `.vehicle-show-header-bar [data-transmittal-document-open="${id}"]`);
        }
        return ['.vehicle-show-header-bar'];
    };

    const updatePendingBar = () => {
        if (!pendingBar) return;

        const activeEntries = getActiveEntries();
        if (activeEntries.length <= 1) {
            pendingBar.style.display = 'none';
            pendingBar.querySelectorAll('[data-transmittal-pending-count]').forEach(span => {
                span.textContent = '0';
            });
            if (saveAllBtn) saveAllBtn.disabled = true;
            if (clearAllBtn) clearAllBtn.disabled = true;
            globalThis.window?.GLSFloatingSaveAll?.syncStack?.();
            return;
        }

        const selectedEntries = getSelectedEntries();
        const count = selectedEntries.length;

        if (pendingTitle) {
            const docWord = count === 1 ? '1 document' : `${count} documents`;
            pendingTitle.innerHTML = `${docWord} selected for upload (<span data-transmittal-pending-count>${count}</span>)`;
        }

        pendingBar.querySelectorAll('[data-transmittal-pending-count]').forEach(span => {
            span.textContent = String(count);
        });

        if (saveAllBtn) {
            saveAllBtn.disabled = isSavingAll || count === 0;
        }
        if (clearAllBtn) {
            clearAllBtn.disabled = isSavingAll || count === 0;
        }

        pendingBar.style.display = count > 0 ? 'flex' : 'none';
        globalThis.window?.GLSFloatingSaveAll?.syncStack?.();
    };

    document.querySelectorAll('.transmittal-signed-upload-form').forEach(form => {
        if (form.hasAttribute('data-bank-receipt-modal-form')) return;
        if (form.dataset.transmittalUploadBound === 'true') return;
        form.dataset.transmittalUploadBound = 'true';

        const input = form.querySelector('input[type="file"][name="document"], input[type="file"][name="bank_receipt"]');
        const zone = form.closest('[data-bank-transmittal-receipt-card], .rfp-registration-file');
        const status = form.querySelector('[data-transmittal-upload-status]');
        if (!input || !zone || !status) return;
        const isBankReceipt = form.hasAttribute('data-bank-receipt-upload-form') || input.name === 'bank_receipt';
        const draftKey = drafts?.formKey ? drafts.formKey(form, input, 'transmittal') : '';

        let depth = 0;
        let userInteracted = false;
        const isFileDrag = event => Array.from(event.dataTransfer?.types || []).includes('Files');
        const reset = () => {
            depth = 0;
            zone.classList.remove('is-dragging');
        };
        const showStatus = (message, error = false) => {
            status.textContent = message;
            status.classList.toggle('rfp-registration-drop-error', error);
        };
        const isValidFile = file => {
            if (!file) return false;
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name) ||
                (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
                return false;
            }
            if (file.size > 10 * 1024 * 1024) return false;
            return true;
        };

        const entry = {
            form,
            input,
            zone,
            status,
            isBankReceipt,
            draftKey,
            showStatus,
            isValidFile,
            uploaded: false,
        };
        uploadEntries.push(entry);

        input.addEventListener('change', () => {
            userInteracted = true;
            const file = input.files?.[0] || null;
            showStatus(file ? `Selected: ${file.name}` : '');
            if (file) {
                if (draftKey && isValidFile(file)) {
                    void drafts.save(draftKey, file);
                } else if (draftKey) {
                    void drafts.remove(draftKey);
                }
                globalThis.window?.GLSViewSnap?.snap?.(zone, { block: 'nearest' });
            } else if (draftKey) {
                void drafts.remove(draftKey);
            }
            updatePendingBar();
        });
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (draftKey) {
                drafts.markSubmitted(draftKey);
            }
            const topBarTargets = !isBankReceipt ? resolveTopBarSnapTargets([entry]) : null;
            if (topBarTargets) {
                globalThis.window?.GLSViewSnap?.remember?.(topBarTargets, { block: 'start' });
                return;
            }
            const stepContainer = form.closest?.('[data-transmittal-document-step]');
            const plateStep = form.closest?.('[data-transmittal-plate-step]');
            const selector = isBankReceipt
                ? (form.closest?.('#bankTransmittalReceipt') ? '#bankTransmittalReceipt' : '[data-bank-transmittal-receipt-card]')
                : (stepContainer
                    ? `[data-transmittal-document-step="${stepContainer.dataset.transmittalDocumentStep}"]`
                    : (plateStep ? '[data-transmittal-plate-step]' : '#signedTransmittal'));
            globalThis.window?.GLSViewSnap?.remember?.(selector, { block: 'start' });
        });
        zone.addEventListener('dragenter', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            if (!input.disabled && ++depth) zone.classList.add('is-dragging');
        });
        zone.addEventListener('dragover', event => {
            if (!isFileDrag(event)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = input.disabled ? 'none' : 'copy';
        });
        zone.addEventListener('dragleave', event => {
            event.preventDefault();
            if (--depth <= 0) reset();
        });
        zone.addEventListener('drop', event => {
            event.preventDefault();
            reset();
            if (input.disabled) return;
            const files = event.dataTransfer?.files;
            if (!files?.length) return;
            if (files.length !== 1) {
                showStatus(isBankReceipt ? 'Please drop one Transmittal Receipt file at a time.' : 'Please drop one signed scan at a time.', true);
                return;
            }
            const file = files[0];
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name) ||
                (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
                showStatus('Please choose a PDF, JPG, or PNG file.', true);
                return;
            }
            if (file.size > 10 * 1024 * 1024) {
                showStatus(isBankReceipt ? 'The Transmittal Receipt must be no larger than 10 MB.' : 'The signed scan must be no larger than 10 MB.', true);
                return;
            }
            if (!drafts?.assignFiles?.(input, [file])) {
                input.files = files;
            }
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        if (draftKey && !input.disabled && !input.files?.length) {
            void drafts.load(draftKey).then(draft => {
                if (!draft?.file || userInteracted || input.disabled || input.files?.length) return;
                if (!isValidFile(draft.file)) {
                    void drafts.remove(draftKey);
                    return;
                }
                if (drafts.assignFiles(input, [draft.file])) {
                    showStatus(`Selected: ${draft.file.name}`);
                    updatePendingBar();
                }
            });
        }
    });

    if (clearAllBtn && clearAllBtn.dataset.clearAllBound !== 'true') {
        clearAllBtn.dataset.clearAllBound = 'true';
        clearAllBtn.addEventListener('click', async () => {
            if (isSavingAll) return;
            const selectedEntries = getSelectedEntries();
            if (!selectedEntries.length) return;

            if (globalThis.window?.GLSDialog?.confirm) {
                const confirmed = await globalThis.window.GLSDialog.confirm(
                    'Are you sure you want to clear all staged transmittal files?',
                    { title: 'Clear staged files', confirmText: 'Clear files', tone: 'danger' }
                );
                if (!confirmed) return;
            }

            await Promise.all(selectedEntries.map(async entry => {
                clearInputSelection(entry.input);
                entry.showStatus('');
                if (entry.draftKey && drafts?.remove) {
                    await drafts.remove(entry.draftKey);
                }
            }));
            updatePendingBar();
        });
    }

    if (saveAllBtn && saveAllBtn.dataset.saveAllBound !== 'true') {
        saveAllBtn.dataset.saveAllBound = 'true';
        saveAllBtn.addEventListener('click', async () => {
            if (isSavingAll) return;
            const entriesToUpload = getSelectedEntries();
            if (!entriesToUpload.length) return;

            const total = entriesToUpload.length;
            if (globalThis.window?.GLSDialog?.confirm) {
                const confirmed = await globalThis.window.GLSDialog.confirm(
                    `Save all ${total} selected transmittal file${total > 1 ? 's' : ''}?`,
                    { title: 'Save all transmittals', confirmText: 'Save all' }
                );
                if (!confirmed) return;
            }

            isSavingAll = true;
            saveAllBtn.disabled = true;
            saveAllBtn.setAttribute('aria-busy', 'true');
            if (clearAllBtn) clearAllBtn.disabled = true;
            entriesToUpload.forEach(entry => {
                entry.form.querySelectorAll('button[type="submit"]').forEach(btn => {
                    btn.disabled = true;
                });
            });

            let successCount = 0;
            let lastRedirectUrl = '';
            const uploadedEntries = [];
            const failedEntries = [];

            try {
                for (let index = 0; index < entriesToUpload.length; index++) {
                    const entry = entriesToUpload[index];
                    saveAllBtn.textContent = `Saving (${index + 1}/${total})...`;
                    entry.showStatus('Uploading...');

                    try {
                        const formData = new FormData(entry.form);
                        const csrf = entry.form.querySelector('input[name="_token"]')?.value
                            || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                            || '';
                        const headers = {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        };
                        if (csrf) {
                            headers['X-CSRF-TOKEN'] = csrf;
                        }

                        const uploadUrl = entry.form.getAttribute('action') || entry.form.action;
                        const response = await fetch(uploadUrl, {
                            method: 'POST',
                            headers,
                            body: formData,
                            credentials: 'same-origin',
                        });
                        const data = await response.json().catch(() => null);

                        if (!response.ok || data?.success === false) {
                            const errorMessage = data?.errors?.document?.[0]
                                || data?.errors?.bank_receipt?.[0]
                                || data?.message
                                || 'Upload failed. Please try again.';
                            throw new Error(errorMessage);
                        }

                        entry.uploaded = true;
                        entry.input.disabled = true;
                        entry.showStatus('Uploaded');
                        if (entry.draftKey && drafts) {
                            drafts.markSubmitted?.(entry.draftKey);
                            await drafts.remove?.(entry.draftKey);
                        }
                        successCount++;
                        uploadedEntries.push(entry);
                        if (data?.redirect_url) {
                            lastRedirectUrl = data.redirect_url;
                        }
                    } catch (error) {
                        const message = error?.message || 'Upload failed. Please try again.';
                        entry.showStatus(message, true);
                        entry.form.querySelectorAll('button[type="submit"]').forEach(btn => {
                            btn.disabled = false;
                        });
                        failedEntries.push({ entry, message });
                    }
                }
            } finally {
                isSavingAll = false;
                saveAllBtn.setAttribute('aria-busy', 'false');
                saveAllBtn.innerHTML = 'Save all (<span data-transmittal-pending-count>0</span>)';
                updatePendingBar();
            }

            if (failedEntries.length === 0 && successCount > 0) {
                const topBarTargets = resolveTopBarSnapTargets(uploadedEntries);
                globalThis.window?.GLSViewSnap?.remember?.(topBarTargets || '#signedTransmittal', { block: 'start' });
                const loc = globalThis.window?.location;
                let navigated = false;
                if (lastRedirectUrl && loc && typeof loc.assign === 'function') {
                    try {
                        const currentHref = loc.href || '';
                        const targetHref = new URL(lastRedirectUrl, currentHref || 'http://localhost').href;
                        if (!currentHref || targetHref !== currentHref) {
                            loc.assign(targetHref);
                            navigated = true;
                        }
                    } catch {
                        // Fall through to reload.
                    }
                }
                if (!navigated && loc && typeof loc.reload === 'function') {
                    loc.reload();
                }
                return;
            }

            if (failedEntries.length > 0 && globalThis.window?.GLSDialog?.alert) {
                const summary = successCount > 0
                    ? `${successCount} file${successCount > 1 ? 's' : ''} uploaded, ${failedEntries.length} failed. Please review the highlighted error and try again.`
                    : `${failedEntries.length} upload${failedEntries.length > 1 ? 's' : ''} failed. Please review the highlighted error and try again.`;
                await globalThis.window.GLSDialog.alert(summary, {
                    title: 'Some uploads failed',
                    tone: 'warning',
                });
            }
        });
    }

    updatePendingBar();

    document.querySelectorAll('.transmittal-step-container--locked').forEach(lockedStep => {
        lockedStep.addEventListener('click', () => {
            globalThis.window?.GLSViewSnap?.snap?.(lockedStep, { block: 'center' });
        });
    });
})();
