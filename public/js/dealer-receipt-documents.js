(() => {
    'use strict';

    const root = document.getElementById('dealer-receipt-documents');
    if (!root) return;

    const recordId = root.dataset.recordId;
    const recipientUpdateUrl = root.dataset.recipientUpdateUrl;
    const requiresCr = root.dataset.requiresCr !== 'false';
    const isDocumentScoped = root.dataset.documentScoped === 'true';
    const isPlateOnly = root.dataset.plateOnly === 'true';
    const crReminderMessage = root.dataset.crReminderMessage;
    const crAcknowledgedBadge = root.querySelector('[data-cr-acknowledged-badge]');
    const noticeModal = document.getElementById('dealer-registration-notice-modal');
    let crAcknowledgment = null;
    try { crAcknowledgment = JSON.parse(root.dataset.crAcknowledgment || 'null'); } catch { /* No saved acknowledgment. */ }
    let crPromptPending = false;

    function showRegistrationModal(message = 'Complete the LTO registration before confirming receipt.', title = 'Registration Incomplete') {
        if (window.GLSDialog && typeof window.GLSDialog.alert === 'function') {
            window.GLSDialog.alert(message, {
                title,
                tone: 'warning',
                confirmText: 'OK'
            });
            return;
        }

        if (noticeModal) {
            const titleEl = noticeModal.querySelector('#dealer-notice-title');
            if (titleEl) titleEl.textContent = title;
            const msgEl = noticeModal.querySelector('[data-dealer-notice-message]');
            if (msgEl) msgEl.textContent = message;
            noticeModal.style.display = 'block';
            if (typeof noticeModal.showModal === 'function') {
                try { noticeModal.showModal(); } catch { /* ignore */ }
            }
        } else {
            alert(message);
        }
    }

    if (noticeModal) {
        noticeModal.querySelectorAll('[data-dealer-notice-close]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (typeof noticeModal.close === 'function') {
                    try { noticeModal.close(); } catch { noticeModal.style.display = 'none'; }
                } else {
                    noticeModal.style.display = 'none';
                }
            });
        });
    }

    if (root.dataset.modalAlert) {
        showRegistrationModal(root.dataset.modalAlert);
    }

    function showCrAcknowledgment() {
        if (!crAcknowledgment) return;
        const message = `Acknowledged by: ${crAcknowledgment.user_name}\nAcknowledged on: ${crAcknowledgment.acknowledged_at}\n\n${crAcknowledgment.message}`;
        if (window.GLSDialog && typeof window.GLSDialog.alert === 'function') {
            window.GLSDialog.alert(message, { title: 'CR Reminder Acknowledgment', tone: 'info', confirmText: 'Close' });
        } else {
            window.alert(message);
        }
    }

    crAcknowledgedBadge?.addEventListener('click', showCrAcknowledgment);

    async function acknowledgeCrReminder() {
        const message = crReminderMessage;
        let confirmed = false;
        if (window.GLSDialog && typeof window.GLSDialog.confirm === 'function') {
            confirmed = Boolean(await window.GLSDialog.confirm(message, {
                title: 'Certificate of Registration Reminder',
                confirmText: 'Yes, Acknowledge.',
                cancelText: 'Cancel',
                tone: 'warning',
            }));
        } else if (typeof window.confirm === 'function') {
            confirmed = Boolean(window.confirm(message));
        }
        if (!confirmed) return false;

        const response = await fetch(root.dataset.crAcknowledgeUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify({ acknowledged: true, photocopy: !requiresCr }),
        });
        const result = await response.json();
        if (!response.ok || !result.success || !result.acknowledgment) {
            throw new Error(result.message || 'The acknowledgment could not be saved. Please try again.');
        }

        crAcknowledgment = result.acknowledgment;
        root.dataset.crAcknowledgment = JSON.stringify(crAcknowledgment);
        if (crAcknowledgedBadge) crAcknowledgedBadge.hidden = false;
        return true;
    }

    const columns = root.querySelectorAll('[data-dealer-receiving-column]');
    const columnNodes = columns.length > 0 ? [...columns] : [root];
    const columnUpdaters = [];
    const columnApis = [];
    const combinedCard = root.querySelector('[data-dealer-combined-recipient-card]');
    const columnsContainer = root.querySelector('[data-dealer-columns-container]');
    const combineSwitches = [...root.querySelectorAll('[data-combine-recipient-switch]')];
    const combineModeStorageKey = `dealer-combine-recipient-${recordId}`;
    let isCombinedRecipientMode = Boolean(combinedCard) && (columnsContainer?.dataset.defaultCombinedRecipient !== 'false');
    if (combinedCard) {
        try {
            const storedMode = window.sessionStorage?.getItem(combineModeStorageKey);
            if (storedMode === 'true' || storedMode === 'false') {
                isCombinedRecipientMode = storedMode === 'true';
            }
        } catch { /* Browser storage is optional. */ }
    }
    let combinedRecipientPending = false;

    const uploadDrafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;
    const manualUploadCards = [];
    let isBatchUploadingDocs = false;
    let updateManualUploadBar = () => {};

    function bindDocumentCard(card, stageKey, isEligibleFn, snapPrefix = '') {
        const docType = card.dataset.documentType || 'document';
        const uploadDraftKey = `dealer-receipt|${recordId || ''}|${stageKey}|${docType}`;
        const form = card.querySelector('[data-dealer-receipt-upload]');
        if (!form) {
            if (card.dataset.saved === 'true' || card.dataset.receivingLocked === 'true') {
                void uploadDrafts?.remove?.(uploadDraftKey);
            }
            return;
        }

        const zone = card.querySelector('[data-dealer-receipt-drop-zone]');
        const input = form.querySelector('input[type="file"]');
        const upload = form.querySelector('[data-dealer-receipt-upload-button]');
        const clear = form.querySelector('[data-dealer-receipt-clear]');
        const filename = form.querySelector('[data-dealer-receipt-file-name]');
        const hint = form.querySelector('[data-dealer-receipt-file-hint]');
        const error = form.querySelector('[data-dealer-receipt-error]');
        const autoUpload = form.hasAttribute('data-dealer-receipt-auto-upload');
        const fieldset = input.closest('fieldset');
        const saved = card.dataset.saved === 'true';
        const receivingLocked = card.dataset.receivingLocked === 'true';
        const initialName = filename.textContent;
        const initialHint = hint.textContent;
        let selected = null;
        let busy = false;
        let batchUploaded = false;
        let dragDepth = 0;

        if (saved || receivingLocked) {
            void uploadDrafts?.remove?.(uploadDraftKey);
        }

        function showError(message = '') {
            error.textContent = message;
            error.hidden = !message;
            input.setAttribute('aria-invalid', String(Boolean(message)));
        }

        function isUploadLocked() {
            return saved || batchUploaded || receivingLocked || !isEligibleFn() || Boolean(fieldset?.disabled);
        }

        function update() {
            const isStepLocked = isUploadLocked();
            input.disabled = isStepLocked || Boolean(selected) || busy;
            if (upload) upload.disabled = isStepLocked || !selected || busy;
            zone.classList.toggle('has-document', saved || batchUploaded || Boolean(selected));
            zone.classList.toggle('is-uploading', busy);
            card.setAttribute('aria-busy', String(busy));
            filename.textContent = selected?.name || initialName;
            hint.textContent = busy ? 'Uploading document…' : (batchUploaded ? 'Uploaded' : (selected ? 'Ready to upload' : initialHint));
            if (clear) {
                clear.hidden = !selected || batchUploaded;
                clear.disabled = busy;
            }
            updateManualUploadBar();
        }

        function resetSelection(message = '') {
            busy = false;
            selected = null;
            input.value = '';
            void uploadDrafts?.remove?.(uploadDraftKey);
            showError(message);
            update();
        }

        function select(files) {
            if (isUploadLocked() || form.closest('[inert]') || selected || busy || !files?.length) return;
            const file = files[0];
            if (files.length !== 1 || !/\.(pdf|jpe?g|png)$/i.test(file.name)
                || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))
                || file.size > 10 * 1024 * 1024 || file.size === 0) {
                input.value = '';
                showError('Choose one PDF, JPG or PNG file, up to 10 MB.');
                return;
            }

            try {
                const transfer = new DataTransfer();
                transfer.items.add(file);
                input.files = transfer.files;
            } catch {
                if (input.files?.[0] !== file) {
                    showError('Use Choose a file to select this document in your browser.');
                    return;
                }
            }
            selected = file;
            showError();
            if (!autoUpload) {
                void uploadDrafts?.save?.(uploadDraftKey, file);
            }
            if (autoUpload) {
                form.requestSubmit();
                if (!busy) {
                    resetSelection('The upload could not start. Choose the file again.');
                    return;
                }
            }
            update();
        }

        input.addEventListener('change', () => select(input.files));
        clear?.addEventListener('click', () => {
            if (busy) return;
            resetSelection();
            input.focus();
        });

        zone.addEventListener('dragenter', event => {
            event.preventDefault();
            dragDepth++;
            if (!input.disabled) zone.classList.add('is-dragging');
        });
        zone.addEventListener('dragover', event => {
            event.preventDefault();
            if (event.dataTransfer) event.dataTransfer.dropEffect = input.disabled ? 'none' : 'copy';
        });
        zone.addEventListener('dragleave', event => {
            event.preventDefault();
            dragDepth = Math.max(0, dragDepth - 1);
            if (!dragDepth) zone.classList.remove('is-dragging');
        });
        zone.addEventListener('drop', event => {
            event.preventDefault();
            event.stopPropagation();
            dragDepth = 0;
            zone.classList.remove('is-dragging');
            select(event.dataTransfer?.files);
        });

        form.addEventListener('submit', event => {
            if (isUploadLocked() || form.closest('[inert]') || busy || !selected) {
                event.preventDefault();
                return;
            }
            input.disabled = false;
            busy = true;
            if (upload) upload.disabled = true;
            if (clear) clear.disabled = true;
            zone.classList.add('is-uploading');
            card.setAttribute('aria-busy', 'true');
            hint.textContent = 'Uploading document…';
            const stepEl = card.closest('[data-dealer-step]');
            const snapTarget = card.closest('[data-dealer-combined-recipient-card]')
                ? '[data-dealer-combined-recipient-card]'
                : (stepEl ? `${snapPrefix}[data-dealer-step="${stepEl.dataset.dealerStep}"]` : '#dealer-receipt-documents');
            globalThis.window?.GLSViewSnap?.remember?.(snapTarget, { block: 'start' });
            if (autoUpload) {
                queueMicrotask(() => {
                    if (event.defaultPrevented) {
                        resetSelection('The upload could not start. Choose the file again.');
                    } else {
                        uploadDrafts?.markSubmitted?.(uploadDraftKey);
                    }
                });
            } else {
                uploadDrafts?.markSubmitted?.(uploadDraftKey);
            }
        });

        window.addEventListener('pageshow', () => {
            if (autoUpload && busy) {
                resetSelection();
                return;
            }
            busy = false;
            update();
        });

        if (!autoUpload) {
            manualUploadCards.push({
                card,
                form,
                input,
                upload,
                clear,
                zone,
                hint,
                uploadDraftKey,
                isUploadLocked,
                getSelected: () => selected,
                isSaved: () => saved || batchUploaded,
                setBusy: value => {
                    busy = Boolean(value);
                    update();
                },
                markBatchUploaded: () => {
                    batchUploaded = true;
                    busy = false;
                    selected = null;
                    showError('');
                    update();
                },
                showError,
                resetSelection,
            });
        }

        update();

        if (!autoUpload && !isUploadLocked() && uploadDrafts?.load) {
            void uploadDrafts.load(uploadDraftKey).then(draft => {
                if (!draft?.file || selected || busy || isUploadLocked()) return;
                const file = draft.file;
                if (!/\.(pdf|jpe?g|png)$/i.test(file.name)
                    || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))
                    || file.size > 10 * 1024 * 1024 || file.size === 0) {
                    void uploadDrafts.remove(uploadDraftKey);
                    return;
                }
                if (!uploadDrafts.assignFiles(input, [file])) return;
                selected = file;
                showError();
                update();
            });
        }
    }

    function initColumn(col) {
        const stage = col.dataset.transmittalStage || root.dataset.transmittalStage || 'combined';
        const isSaved = (col.dataset.saved ?? root.dataset.saved) === 'true';
        const canReceivePlate = (col.dataset.canReceivePlate ?? root.dataset.canReceivePlate) !== 'false';
        const isPlateFollowUp = (col.dataset.plateFollowUp ?? root.dataset.plateFollowUp) === 'true';

        let recipientPending = false;
        let isStep2Unlocked = false;
        let initialized = false;
        let prevStep2Ready = null;
        let prevStep3Ready = null;
        let prevAuthVisible = null;

        const recipientRadios = col.querySelectorAll('[data-recipient-radio], input[name^="dealer_received_by_toggle"]');
        const recipientChoices = col.querySelectorAll('[data-recipient-label]');
        const hiddenRecipientInputs = col.querySelectorAll('[data-form-received-by]');
        const step1Card = col.querySelector('[data-dealer-step="1"]');
        const stageChecklistReadOnly = step1Card?.classList.contains('is-readonly');
        const step1Pill = col.querySelector('[data-step-1-pill]');
        const step1Banner = col.querySelector('[data-step-1-banner]');
        const step1BannerTitle = col.querySelector('[data-step-1-banner-title]');
        const step1BannerDesc = col.querySelector('[data-step-1-banner-desc]');

        const step2Card = col.querySelector('[data-dealer-step="2"]');
        const step2Pill = col.querySelector('[data-step-2-pill]');
        const step3Card = col.querySelector('[data-dealer-step="3"]');
        const step3Pill = col.querySelector('[data-step-3-pill]');
        const checklistFieldset = col.querySelector('[data-checklist-fieldset]');
        const checklistLockBanner = col.querySelector('[data-checklist-lock-banner]');
        const checklistLockText = col.querySelector('[data-checklist-lock-text]');
        const checklistHint = col.querySelector('[data-checklist-hint]');
        const saveButton = col.querySelector('[data-dealer-receipt-save-button]');
        const actionsContainer = col.querySelector('[data-dealer-receipt-actions]');
        const receivingForm = col.querySelector('form[data-dealer-receipt-form]');
        const remarksInput = receivingForm?.elements?.namedItem('receipt_remarks')
            || col.querySelector('textarea[name="receipt_remarks"]');
        const draftKey = `dealer-checklist-${recordId}-${stage}`;

        const authCard = col.querySelector('[data-dealer-receipt-document][data-document-type="authorization_letter"]');
        const receiptCard = col.querySelector('[data-dealer-receipt-document][data-document-type="signed_receipt"]');

        function isColEligible() {
            return (col.dataset.eligible ?? root.dataset.eligible) === 'true';
        }

        function isColCanConfirm() {
            return (col.dataset.canConfirm ?? root.dataset.canConfirm) === 'true';
        }

        function isColStep1Locked() {
            return (col.dataset.step1Locked ?? root.dataset.step1Locked) === 'true';
        }

        function isRecipientBusy() {
            return recipientPending || (isCombinedRecipientMode && combinedRecipientPending);
        }

        function getSelectedRecipient() {
            if (isSaved) {
                const savedRadio = [...recipientRadios].find(r => r.checked);
                return savedRadio ? savedRadio.value : (col.dataset.receivedBy || root.dataset.receivedBy || 'customer');
            }
            if (isCombinedRecipientMode && combinedCard) {
                const combinedRadio = combinedCard.querySelector('[data-combined-recipient-radio]:checked');
                return combinedRadio ? combinedRadio.value : (combinedCard.dataset.receivedBy || 'customer');
            }
            const checked = [...recipientRadios].find(r => r.checked);
            return checked ? checked.value : (col.dataset.receivedBy || root.dataset.receivedBy || 'customer');
        }

        function checkDocumentsUploaded(recipient) {
            const hasReceipt = receiptCard?.dataset.saved === 'true';
            const combinedAuthSaved = combinedCard?.querySelector('[data-combined-auth-card]')?.dataset.saved === 'true';
            const hasAuth = authCard?.dataset.saved === 'true' || (isCombinedRecipientMode && combinedAuthSaved);

            if (recipient === 'representative') {
                return {
                    complete: hasReceipt && hasAuth,
                    hasReceipt,
                    hasAuth,
                    missingAuth: !hasAuth,
                    missingReceipt: !hasReceipt
                };
            }

            return {
                complete: hasReceipt,
                hasReceipt,
                hasAuth,
                missingAuth: false,
                missingReceipt: !hasReceipt
            };
        }

        function checklistItemsComplete() {
            if (stageChecklistReadOnly) {
                const markedStageItems = [...(receivingForm?.querySelectorAll('[data-checklist-input][data-stage-item="true"]') || [])];
                const stageItems = markedStageItems.length > 0
                    ? markedStageItems
                    : [...(receivingForm?.querySelectorAll('[data-checklist-input]') || [])];
                return stageItems.length > 0 && stageItems.every(input => input.checked);
            }
            if (isPlateOnly || stage === 'plate') {
                return canReceivePlate && Boolean(receivingForm?.querySelector('input[type="checkbox"][name="received_plate"]')?.checked);
            }
            if (stage === 'or_cr') {
                return ['received_or', ...(requiresCr ? ['received_cr'] : [])]
                    .every(field => receivingForm?.querySelector(`input[type="checkbox"][name="${field}"]`)?.checked);
            }
            if (!canReceivePlate) return false;
            return ['received_or', 'received_plate', ...(requiresCr ? ['received_cr'] : [])]
                .every(field => receivingForm?.querySelector(`input[type="checkbox"][name="${field}"]`)?.checked);
        }

        function updateChecklistStatus() {
            const is3Step = Boolean(step3Card || col.querySelector('[data-step-3-pill]') || step1Card?.querySelector('[data-checklist-fieldset]'));
            const pill = is3Step ? (step1Pill || step2Pill) : step2Pill;
            if (!pill) return;
            const stepNum = (is3Step && pill === step1Pill) ? 1 : 2;
            const complete = isSaved && (stage === 'or_cr' ? (root.dataset.partialComplete === 'true' || root.dataset.receiptComplete === 'true') : root.dataset.receiptComplete === 'true');
            if (isSaved && stage === 'or_cr' && root.dataset.partialComplete === 'true' && columns.length <= 1) {
                pill.classList.remove('is-complete');
                pill.classList.add('is-pending');
                pill.textContent = 'OR/CR Received · Pending Transmittal';
                return;
            }
            pill.classList.toggle('is-complete', complete);
            pill.classList.toggle('is-pending', !complete);
            pill.textContent = complete ? (stepNum === 1 ? '✓ Step 1 Complete' : '✓ Complete')
                : ((!isSaved || isPlateFollowUp) && isStep2Unlocked && checklistItemsComplete() ? 'Ready to complete · Save received items' : (stepNum === 1 ? 'Step 1 Incomplete' : 'Incomplete'));
        }

        function updateStepGating() {
            const isEligible = isColEligible();
            const canConfirm = isColCanConfirm();
            const isStep1Locked = isColStep1Locked();
            const recipient = getSelectedRecipient();
            const docStatus = checkDocumentsUploaded(recipient);
            const is3Step = Boolean(step3Card || col.querySelector('[data-step-3-pill]') || step1Card?.querySelector('[data-checklist-fieldset]'));

            recipientChoices.forEach(choice => {
                const isMatch = choice.dataset.recipientLabel === recipient;
                choice.classList.toggle('is-selected', isMatch);
            });

            hiddenRecipientInputs.forEach(input => {
                input.value = recipient;
            });

            const authNowVisible = Boolean(authCard && recipient !== 'customer');
            if (authCard) {
                if (recipient === 'customer') {
                    authCard.style.display = 'none';
                    authCard.classList.add('is-hidden-by-recipient');
                } else {
                    authCard.style.display = 'flex';
                    authCard.classList.remove('is-hidden-by-recipient');
                }
            }
            if (initialized && authNowVisible && prevAuthVisible === false && authCard) {
                globalThis.window?.GLSViewSnap?.snap?.(authCard, { block: 'nearest' });
            }
            prevAuthVisible = authNowVisible;

            if (is3Step) {
                const isViewOnly = !isEligible && !isStep1Locked;
                const step1Unlocked = isEligible && canConfirm && !isStep1Locked;
                const checklistReady = step1Unlocked && (checklistItemsComplete() || isSaved);
                const representativeNeedsAuth = recipient === 'representative' && !docStatus.hasAuth;
                const recipientReady = checklistReady && !isRecipientBusy() && !representativeNeedsAuth;
                isStep2Unlocked = step1Unlocked;
                if (step1Card) {
                    step1Card.classList.toggle('is-locked', !step1Unlocked);
                    step1Card.classList.toggle('is-unlocked', step1Unlocked && !stageChecklistReadOnly);
                }

                const step2Locked = !isViewOnly && !checklistReady;
                if (step2Card) {
                    if (isCombinedRecipientMode && combinedCard) {
                        step2Card.hidden = true;
                        step2Card.style.display = 'none';
                    } else {
                        step2Card.hidden = false;
                        step2Card.style.removeProperty('display');
                    }
                    step2Card.classList.toggle('is-locked', step2Locked);
                    step2Card.classList.toggle('is-undone-locked', isStep1Locked);
                    step2Card.inert = step2Locked;
                }
                if (initialized && checklistReady && prevStep2Ready === false && step2Card) {
                    globalThis.window?.GLSViewSnap?.snap?.(step2Card, { block: 'nearest' });
                }
                prevStep2Ready = checklistReady;
                if (step2Pill) {
                    if (step2Locked) {
                        step2Pill.textContent = isStep1Locked || !step1Unlocked ? 'Locked · Awaiting Transmittal' : 'Locked · Complete checklist first';
                        step2Pill.classList.remove('is-complete');
                        step2Pill.classList.add('is-pending');
                    } else if (recipient === 'customer' || (recipient === 'representative' && docStatus.hasAuth)) {
                        step2Pill.textContent = '✓ Complete';
                        step2Pill.classList.remove('is-pending');
                        step2Pill.classList.add('is-complete');
                    } else {
                        step2Pill.textContent = 'Incomplete';
                        step2Pill.classList.remove('is-complete');
                        step2Pill.classList.add('is-pending');
                    }
                }

                const step3Locked = !isViewOnly && !recipientReady;
                if (step3Card) {
                    step3Card.classList.toggle('is-locked', step3Locked);
                    step3Card.classList.toggle('is-undone-locked', isStep1Locked);
                    step3Card.inert = step3Locked;
                }
                if (initialized && recipientReady && prevStep3Ready === false && step3Card) {
                    globalThis.window?.GLSViewSnap?.snap?.(step3Card, { block: 'nearest' });
                }
                prevStep3Ready = recipientReady;
                if (step3Pill) {
                    if (step3Locked && (isStep1Locked || !step1Unlocked)) {
                        step3Pill.textContent = 'Locked · Awaiting Transmittal';
                        step3Pill.classList.remove('is-complete');
                        step3Pill.classList.add('is-pending');
                    } else if (step3Locked && !checklistReady) {
                        step3Pill.textContent = 'Locked · Complete checklist first';
                        step3Pill.classList.remove('is-complete');
                        step3Pill.classList.add('is-pending');
                    } else if (step3Locked && representativeNeedsAuth) {
                        step3Pill.textContent = 'Locked · Upload authorization letter first';
                        step3Pill.classList.remove('is-complete');
                        step3Pill.classList.add('is-pending');
                    } else if (step3Locked && isRecipientBusy()) {
                        step3Pill.textContent = 'Saving recipient…';
                        step3Pill.classList.remove('is-complete');
                        step3Pill.classList.add('is-pending');
                    } else if (docStatus.hasReceipt) {
                        step3Pill.textContent = '✓ Complete';
                        step3Pill.classList.remove('is-pending');
                        step3Pill.classList.add('is-complete');
                    } else {
                        step3Pill.textContent = 'Incomplete';
                        step3Pill.classList.remove('is-complete');
                        step3Pill.classList.add('is-pending');
                    }
                }

                const checklistEditable = step1Unlocked && (!isSaved || isPlateFollowUp);
                if (checklistFieldset) {
                    checklistFieldset.disabled = !checklistEditable;
                }
                if (saveButton) {
                    saveButton.disabled = !checklistEditable || crPromptPending;
                }

                col.querySelectorAll('[data-checklist-input]').forEach(input => {
                    if (!canReceivePlate && input.name === 'received_plate' && input.dataset.priorReceived !== 'true') {
                        input.checked = false;
                        input.disabled = true;
                    } else if (isPlateFollowUp && input.dataset.preservedInput === 'true') {
                        input.disabled = true;
                    }
                });

                if (checklistLockBanner) {
                    if (step1Unlocked || isSaved) {
                        checklistLockBanner.style.display = 'none';
                    } else {
                        checklistLockBanner.style.display = 'block';
                        if (checklistLockText) {
                            checklistLockText.textContent = 'Complete the LTO registration before confirming receipt.';
                        }
                    }
                }

                if (checklistHint && !isSaved && !isPlateFollowUp) {
                    if (step1Unlocked && canReceivePlate) {
                        checklistHint.textContent = (isDocumentScoped ? 'Confirm the items transmitted to Dealer. ' : requiresCr
                            ? 'The outstanding balance is 0.00. OR, CR and Physical Plate are required for completion. '
                            : 'An outstanding balance remains. OR and Physical Plate are required for completion; CR may remain pending until the balance is settled. ')
                            + 'Complete the checklist to choose the recipient. You can save received items before uploading the Transmittal to Customer.';
                    } else if (!isEligible || !canConfirm) {
                        checklistHint.textContent = 'Physical checklist is locked. Complete the LTO registration before confirming receipt.';
                    }
                }
                if (!stageChecklistReadOnly) updateChecklistStatus();
                return;
            }

            if (!isEligible) {
                if (step1Pill) {
                    step1Pill.textContent = 'Locked · Registration Incomplete';
                    step1Pill.classList.remove('is-complete');
                    step1Pill.classList.add('is-pending');
                }
                if (step1Banner) {
                    step1Banner.classList.remove('is-complete');
                    step1Banner.classList.add('is-pending');
                }
                if (step1BannerTitle) {
                    step1BannerTitle.textContent = 'Step 1 Locked: Registration incomplete or undone.';
                }
                if (step1BannerDesc) {
                    step1BannerDesc.textContent = 'Uploaded documents are safely preserved. Step 1 will unlock once registration is completed.';
                }
            } else if (docStatus.complete) {
                if (step1Pill) {
                    step1Pill.textContent = '✓ Step 1 Complete';
                    step1Pill.classList.remove('is-pending');
                    step1Pill.classList.add('is-complete');
                }
                if (step1Banner) {
                    step1Banner.classList.remove('is-pending');
                    step1Banner.classList.add('is-complete');
                }
                if (step1BannerTitle) {
                    step1BannerTitle.textContent = 'Step 1 Complete: Required receipt document(s) uploaded.';
                }
                if (step1BannerDesc) {
                    step1BannerDesc.textContent = 'All required receipt documents have been uploaded. You can now interact with and confirm the physical checklist.';
                }
            } else {
                if (step1Pill) {
                    step1Pill.textContent = 'Step 1 Incomplete';
                    step1Pill.classList.remove('is-complete');
                    step1Pill.classList.add('is-pending');
                }
                if (step1Banner) {
                    step1Banner.classList.remove('is-complete');
                    step1Banner.classList.add('is-pending');
                }
                if (step1BannerTitle) {
                    step1BannerTitle.textContent = 'Step 1 Incomplete: Receipt documents have not been uploaded.';
                }
                if (step1BannerDesc) {
                    if (recipient === 'representative') {
                        if (docStatus.missingReceipt && docStatus.missingAuth) {
                            step1BannerDesc.textContent = 'Recipient is set to Representative. Upload the Transmittal to Customer and Authorization letter above when available. You can save received items before uploading them.';
                        } else if (docStatus.missingAuth) {
                            step1BannerDesc.textContent = 'Recipient is set to Representative. Upload the Authorization letter above when available. You can save received items before uploading it.';
                        } else {
                            step1BannerDesc.textContent = 'Recipient is set to Representative. Upload the Transmittal to Customer above when available. You can save received items before uploading it.';
                        }
                    } else {
                        step1BannerDesc.textContent = 'You can save received items before uploading the Transmittal to Customer.';
                    }
                }
            }

            const step2Unlocked = isEligible && canConfirm && !isStep1Locked;
            const checklistEditable = step2Unlocked && (!isSaved || isPlateFollowUp);
            isStep2Unlocked = step2Unlocked;
            if (step2Card) {
                step2Card.classList.toggle('is-locked', !step2Unlocked);
                step2Card.classList.toggle('is-unlocked', step2Unlocked);
            }

            if (checklistFieldset) {
                checklistFieldset.disabled = !checklistEditable;
            }

            if (saveButton) {
                saveButton.disabled = !checklistEditable || crPromptPending;
            }

            col.querySelectorAll('[data-checklist-input]').forEach(input => {
                if (!canReceivePlate && input.name === 'received_plate' && input.dataset.priorReceived !== 'true') {
                    input.checked = false;
                    input.disabled = true;
                } else if (isPlateFollowUp && input.dataset.preservedInput === 'true') {
                    input.disabled = true;
                }
            });

            if (checklistLockBanner) {
                if (step2Unlocked || isSaved) {
                    checklistLockBanner.style.display = 'none';
                } else {
                    checklistLockBanner.style.display = 'block';
                    if (checklistLockText) {
                        if (!isEligible || !canConfirm) {
                            checklistLockText.textContent = 'Complete the LTO registration before confirming receipt.';
                        } else if (recipient === 'representative') {
                            checklistLockText.textContent = docStatus.missingAuth && docStatus.missingReceipt
                                ? 'Upload both the Transmittal to Customer and Authorization letter before interacting with this checklist.'
                                : (docStatus.missingAuth
                                    ? 'Upload the Authorization letter before interacting with this checklist.'
                                    : 'Upload the Transmittal to Customer before interacting with this checklist.');
                        } else {
                            checklistLockText.textContent = 'Upload the Transmittal to Customer before interacting with this checklist.';
                        }
                    }
                }
            }

            if (checklistHint && !isSaved && !isPlateFollowUp) {
                if (step2Unlocked && canReceivePlate) {
                    checklistHint.textContent = (isDocumentScoped ? 'Confirm the items transmitted to Dealer. ' : requiresCr
                        ? 'The outstanding balance is 0.00. OR, CR and Physical Plate are required for completion. '
                        : 'An outstanding balance remains. OR and Physical Plate are required for completion; CR may remain pending until the balance is settled. ')
                        + 'You can save partial selections; unchecked items remain pending.';
                } else if (!isEligible || !canConfirm) {
                    checklistHint.textContent = 'Physical checklist is locked. Complete the LTO registration before confirming receipt.';
                } else if (!step2Unlocked) {
                    checklistHint.textContent = 'Physical checklist is locked until required receipt document(s) in Step 1 are uploaded.';
                }
            }
            updateChecklistStatus();
        }

        function skippedReceivingStep() {
            if (!step3Card || (isSaved && !isPlateFollowUp)) return null;
            if (!checklistItemsComplete()) {
                return 'Step 1 has not been completed. Confirm the required received items in the checklist before proceeding.';
            }
            if (isRecipientBusy()) {
                return 'Recipient choice is still saving. Please wait before proceeding.';
            }
            const documents = checkDocumentsUploaded(getSelectedRecipient());
            if (documents.missingAuth) {
                return 'Recipient details are incomplete. Upload the authorization letter for the representative before proceeding.';
            }
            if (documents.missingReceipt) {
                return 'Transmittal to Customer has not been uploaded. Print the receipt, have it signed, and upload it before proceeding.';
            }
            return null;
        }

        function skippedReceivingTarget() {
            if (!step3Card || (isSaved && !isPlateFollowUp)) return null;
            if (!checklistItemsComplete()) return step1Card || col;
            if (isRecipientBusy()) return (isCombinedRecipientMode && combinedCard ? combinedCard : step2Card) || col;
            const documents = checkDocumentsUploaded(getSelectedRecipient());
            if (documents.missingAuth) return (isCombinedRecipientMode && combinedCard ? (combinedCard.querySelector('[data-combined-auth-card]') || combinedCard) : (authCard || step2Card)) || col;
            if (documents.missingReceipt) return step3Card || col;
            return null;
        }

        saveButton?.addEventListener('click', event => {
            const message = skippedReceivingStep();
            if (!message) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            const missingTarget = skippedReceivingTarget();
            if (missingTarget) globalThis.window?.GLSViewSnap?.snap?.(missingTarget, { block: 'center' });
            showRegistrationModal(message, 'Step skipped — cannot proceed');
        });

        if (receivingForm) {
            window.addEventListener('submit', event => {
                if (event.target !== receivingForm) return;
                const skippedStep = skippedReceivingStep();
                if (skippedStep) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    const missingTarget = skippedReceivingTarget();
                    if (missingTarget) globalThis.window?.GLSViewSnap?.snap?.(missingTarget, { block: 'center' });
                    showRegistrationModal(skippedStep, 'Step skipped — cannot proceed');
                    return;
                }
                if (crPromptPending || (isSaved && !isPlateFollowUp)) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    return;
                }
                const isEligible = isColEligible();
                const canConfirm = isColCanConfirm();
                if (!isEligible || !canConfirm) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    globalThis.window?.GLSViewSnap?.snap?.(col, { block: 'start' });
                    showRegistrationModal('Complete the LTO registration before confirming receipt.');
                    return false;
                }

                const plateCheckbox = receivingForm.querySelector('input[type="checkbox"][name="received_plate"]');
                if (step3Card && (!checklistItemsComplete() || isRecipientBusy() || !checkDocumentsUploaded(getSelectedRecipient()).complete)) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    const missingTarget = skippedReceivingTarget();
                    if (missingTarget) globalThis.window?.GLSViewSnap?.snap?.(missingTarget, { block: 'center' });
                    return false;
                }
                if (!stageChecklistReadOnly && plateCheckbox && !plateCheckbox.disabled && plateCheckbox.dataset.priorReceived !== 'true' && plateCheckbox.checked && !canReceivePlate) {
                    plateCheckbox.checked = false;
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    globalThis.window?.GLSViewSnap?.snap?.(step1Card || col, { block: 'center' });
                    showRegistrationModal('Physical Plate cannot be marked received until LTO confirms Physical Plate availability and transmits TRANSMITTAL - Physical Plate.');
                    return false;
                }

                if (isPlateFollowUp && !plateCheckbox?.checked) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    globalThis.window?.GLSViewSnap?.snap?.(step1Card || col, { block: 'center' });
                    showRegistrationModal('Select Physical Plate to save the follow-up physical plate receiving confirmation.');
                    return false;
                }

                globalThis.window?.GLSViewSnap?.remember?.('#dealer-receipt-documents', { block: 'start' });
                if (!receivingForm.hasAttribute('data-confirm')) return;
                if (stageChecklistReadOnly) return;
                const received = [];
                const pending = [];
                for (const [field, fallbackLabel] of [['received_or', 'OR'], ['received_cr_photocopy', 'CR Photocopy'], ['received_cr', 'CR'], ['received_plate', 'Physical Plate']]) {
                    const input = receivingForm.querySelector(`input[type="checkbox"][name="${field}"]`);
                    if (!input) continue;
                    const label = input.closest('[data-checklist-label]')?.querySelector('.dealer-receipt-check-label')?.textContent?.trim() || fallbackLabel;
                    const checked = input.checked;
                    if (field === 'received_plate' && !canReceivePlate) {
                        pending.push('Physical Plate (Awaiting Plate Transmittal)');
                    } else {
                        (checked ? received : pending).push(label);
                    }
                }
                const crChecked = Boolean(receivingForm.querySelector('input[type="checkbox"][name="received_cr"]')?.checked);
                const complete = checklistItemsComplete() && checkDocumentsUploaded(getSelectedRecipient()).complete;
                const completion = complete
                    ? (stage === 'or_cr'
                        ? 'Pending Transmittal · Physical Plate still pending'
                        : (isDocumentScoped || requiresCr || crChecked ? 'Completed' : 'Completed while an outstanding balance remains'))
                    : 'Incomplete';
                receivingForm.dataset.confirm = `Save receiving confirmation for CS #${receivingForm.dataset.csNo}?\n\nReceived: ${received.join(', ') || 'None'}\nStill pending: ${pending.join(', ') || 'None'}\nCompletion after saving: ${completion}\n\nUse Undo to edit this confirmation after saving.`;
            }, true);
        }

        if (actionsContainer) {
            actionsContainer.addEventListener('click', event => {
                if (event.target === saveButton || event.target.closest('[data-dealer-receipt-save-button]')) {
                    const isEligible = isColEligible();
                    const canConfirm = isColCanConfirm();
                    if (!isEligible || !canConfirm) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        globalThis.window?.GLSViewSnap?.snap?.(col, { block: 'start' });
                        showRegistrationModal('Complete the LTO registration before confirming receipt.');
                    }
                }
            }, true);
        }

        recipientRadios.forEach(radio => {
            radio.addEventListener('change', async () => {
                if (isSaved || !isColEligible()) return;
                const newRecipient = radio.value;
                const previousRecipient = col.dataset.receivedBy || root.dataset.receivedBy || 'customer';
                recipientPending = true;
                recipientRadios.forEach(input => { input.disabled = true; });
                updateStepGating();

                if (recipientUpdateUrl) {
                    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                        || col.querySelector('input[name="_token"]')?.value
                        || root.querySelector('input[name="_token"]')?.value;

                    try {
                        const response = await fetch(recipientUpdateUrl, {
                            method: 'PATCH',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': token || '',
                                'Accept': 'application/json'
                            },
                            body: JSON.stringify({ dealer_received_by: newRecipient, transmittal_stage: stage })
                        });
                        if (!response.ok) throw new Error('The recipient could not be saved. Please choose again.');
                        col.dataset.receivedBy = newRecipient;
                        if (col === root || columns.length <= 1) root.dataset.receivedBy = newRecipient;
                    } catch (error) {
                        recipientRadios.forEach(input => { input.checked = input.value === previousRecipient; });
                        showRegistrationModal(error.message);
                    }
                }
                recipientPending = false;
                recipientRadios.forEach(input => { input.disabled = isSaved || !isColEligible(); });
                updateStepGating();
            });
        });

        function updateChecklistItem(checkbox) {
            const label = checkbox.closest('[data-checklist-label]');
            label?.classList.toggle('is-checked', checkbox.checked);
            const badge = label?.querySelector('[data-state-badge]');
            if (badge) {
                badge.textContent = checkbox.checked ? 'Received' : 'Pending';
            }
        }

        function saveChecklistDraft() {
            try {
                window.sessionStorage?.setItem(draftKey, JSON.stringify({
                    selected: stageChecklistReadOnly ? undefined : [...col.querySelectorAll('[data-checklist-input]')]
                        .filter(input => input.checked).map(input => input.name),
                    remarks: remarksInput?.value || '',
                }));
            } catch { /* Receiving remains usable when browser storage is unavailable. */ }
        }

        function applyChecklistVisual(checkbox) {
            updateChecklistItem(checkbox);
            saveChecklistDraft();
            updateStepGating();
        }

        function resizeRemarks() {
            if (!remarksInput) return;
            remarksInput.style.height = 'auto';
            const borderHeight = remarksInput.offsetHeight - remarksInput.clientHeight;
            remarksInput.style.height = `${remarksInput.scrollHeight + borderHeight}px`;
        }

        if (remarksInput) {
            remarksInput.style.overflowY = 'hidden';
            remarksInput.style.resize = 'none';
            remarksInput.addEventListener('input', () => {
                resizeRemarks();
                saveChecklistDraft();
            });
            window.addEventListener('resize', resizeRemarks);
        }

        col.querySelectorAll('[data-checklist-input]').forEach(checkbox => {
            checkbox.addEventListener('change', async () => {
                if (stageChecklistReadOnly) return;
                if (checkbox.dataset.plateLocked === 'true' || (!canReceivePlate && checkbox.name === 'received_plate')) {
                    checkbox.checked = false;
                    return;
                }
                if (checkbox.name === 'received_cr' && checkbox.checked) {
                    if (!isStep2Unlocked || isSaved || checkbox.disabled) {
                        checkbox.checked = false;
                        applyChecklistVisual(checkbox);
                        return;
                    }
                    if (crPromptPending) {
                        checkbox.checked = false;
                        applyChecklistVisual(checkbox);
                        return;
                    }
                    crPromptPending = true;
                    checkbox.disabled = true;
                    checkbox.checked = false;
                    applyChecklistVisual(checkbox);
                    columnUpdaters.forEach(fn => fn());
                    let confirmed = false;
                    try {
                        confirmed = await acknowledgeCrReminder();
                    } catch (error) {
                        confirmed = false;
                        const message = error.message || 'The acknowledgment could not be saved. Please try again.';
                        if (window.GLSDialog && typeof window.GLSDialog.alert === 'function') {
                            window.GLSDialog.alert(message, { title: 'Acknowledgment Not Saved', tone: 'warning', confirmText: 'OK' });
                        } else {
                            window.alert(message);
                        }
                    } finally {
                        crPromptPending = false;
                        checkbox.disabled = false;
                    }
                    checkbox.checked = confirmed;
                    columnUpdaters.forEach(fn => fn());
                }
                applyChecklistVisual(checkbox);
            });
        });

        const stageSnapPrefix = columns.length > 1 ? `[data-transmittal-stage="${stage}"] ` : '';
        col.querySelectorAll('[data-dealer-receipt-document]').forEach(card => {
            bindDocumentCard(card, stage, isColEligible, stageSnapPrefix);
        });

        try {
            if (isSaved) {
                window.sessionStorage?.removeItem(draftKey);
            } else {
                const draft = JSON.parse(window.sessionStorage?.getItem(draftKey) || 'null');
                const legacyDraft = Array.isArray(draft);
                const selected = legacyDraft ? draft : draft?.selected;
                if (!stageChecklistReadOnly && Array.isArray(selected)) {
                    col.querySelectorAll('[data-checklist-input]:not(:disabled)').forEach(input => {
                        const checked = selected.includes(input.name);
                        if (legacyDraft && !checked) return;
                        if (checked && input.name === 'received_cr' && !input.hasAttribute('checked') && !crAcknowledgment) return;
                        input.checked = checked;
                        updateChecklistItem(input);
                    });
                }
                if (remarksInput && typeof draft?.remarks === 'string') remarksInput.value = draft.remarks;
            }
        } catch { /* Browser storage is optional. */ }

        function setRecipientFromCombined(val) {
            if (isSaved) return;
            col.dataset.receivedBy = val;
            recipientRadios.forEach(input => { input.checked = input.value === val; });
        }

        function isChecklistReady() {
            const step1Unlocked = isColEligible() && isColCanConfirm() && !isColStep1Locked();
            return step1Unlocked && (checklistItemsComplete() || isSaved);
        }

        columnApis.push({
            col,
            stage,
            isSaved,
            isColEligible,
            isColCanConfirm,
            isChecklistReady,
            getSelectedRecipient,
            skippedReceivingStep,
            skippedReceivingTarget,
            receivingForm,
            remarksInput,
            setRecipientFromCombined,
            updateStepGating,
        });
        columnUpdaters.push(updateStepGating);
        updateStepGating();
        initialized = true;
        if (remarksInput) resizeRemarks();
    }

    columnNodes.forEach(initColumn);

    if (combinedCard) {
        const combinedRadios = combinedCard.querySelectorAll('[data-combined-recipient-radio]');
        const combinedChoices = combinedCard.querySelectorAll('[data-combined-recipient-label]');
        const combinedHiddenInputs = combinedCard.querySelectorAll('[data-combined-form-received-by]');
        const combinedAuthCard = combinedCard.querySelector('[data-combined-auth-card]');
        const combinedPill = combinedCard.querySelector('[data-combined-step-2-pill]');
        const allSaved = combinedCard.dataset.allSaved === 'true';
        const isCombinedEligible = () => combinedCard.dataset.eligible === 'true';
        let syncStages = [];
        try { syncStages = JSON.parse(combinedCard.dataset.syncStages || '[]'); } catch { syncStages = []; }

        combinedCard.querySelectorAll('[data-dealer-receipt-document]').forEach(card => {
            bindDocumentCard(card, 'combined', isCombinedEligible);
        });

        function getCombinedRecipient() {
            const checked = [...combinedRadios].find(r => r.checked);
            return checked ? checked.value : (combinedCard.dataset.receivedBy || 'customer');
        }

        function updateCombinedCardUI() {
            combineSwitches.forEach(sw => { sw.checked = isCombinedRecipientMode; });
            columnsContainer?.classList.toggle('is-combined-recipient', isCombinedRecipientMode);
            if (isCombinedRecipientMode) {
                combinedCard.hidden = false;
                combinedCard.style.removeProperty('display');
            } else {
                combinedCard.hidden = true;
                combinedCard.style.display = 'none';
            }

            const recipient = getCombinedRecipient();
            combinedChoices.forEach(choice => {
                choice.classList.toggle('is-selected', choice.dataset.combinedRecipientLabel === recipient);
            });
            combinedHiddenInputs.forEach(input => { input.value = recipient; });

            if (combinedAuthCard) {
                if (recipient === 'customer') {
                    combinedAuthCard.style.display = 'none';
                    combinedAuthCard.classList.add('is-hidden-by-recipient');
                } else {
                    combinedAuthCard.style.display = 'flex';
                    combinedAuthCard.classList.remove('is-hidden-by-recipient');
                }
            }

            const anyColumnReady = columnApis.length === 0 || columnApis.some(api => api.isChecklistReady());
            const isViewOnly = !isCombinedEligible();
            const cardLocked = !isViewOnly && !anyColumnReady;
            combinedCard.classList.toggle('is-locked', cardLocked);
            combinedCard.inert = cardLocked;

            const hasAuth = combinedAuthCard?.dataset.saved === 'true';
            if (combinedPill) {
                if (cardLocked) {
                    combinedPill.textContent = 'Locked · Complete checklist first';
                    combinedPill.classList.remove('is-complete');
                    combinedPill.classList.add('is-pending');
                } else if (combinedRecipientPending) {
                    combinedPill.textContent = 'Saving recipient…';
                    combinedPill.classList.remove('is-complete');
                    combinedPill.classList.add('is-pending');
                } else if (recipient === 'customer' || (recipient === 'representative' && hasAuth)) {
                    combinedPill.textContent = '✓ Complete';
                    combinedPill.classList.remove('is-pending');
                    combinedPill.classList.add('is-complete');
                } else {
                    combinedPill.textContent = 'Incomplete';
                    combinedPill.classList.remove('is-complete');
                    combinedPill.classList.add('is-pending');
                }
            }
        }

        async function persistCombinedRecipient(newRecipient, previousRecipient) {
            if (allSaved || !isCombinedEligible() || !recipientUpdateUrl) return;
            combinedRecipientPending = true;
            combinedRadios.forEach(r => { r.disabled = true; });
            updateCombinedCardUI();
            columnUpdaters.forEach(fn => fn());

            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                || combinedCard.querySelector('input[name="_token"]')?.value
                || root.querySelector('input[name="_token"]')?.value;

            try {
                const response = await fetch(recipientUpdateUrl, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': token || '',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        dealer_received_by: newRecipient,
                        transmittal_stage: combinedCard.dataset.primaryStage,
                        sync_stages: syncStages,
                    })
                });
                if (!response.ok) throw new Error('The recipient could not be saved. Please choose again.');
                combinedCard.dataset.receivedBy = newRecipient;
                columnApis.forEach(api => api.setRecipientFromCombined(newRecipient));
            } catch (error) {
                if (previousRecipient) {
                    combinedRadios.forEach(r => { r.checked = r.value === previousRecipient; });
                }
                showRegistrationModal(error.message);
            } finally {
                combinedRecipientPending = false;
                combinedRadios.forEach(r => { r.disabled = allSaved || !isCombinedEligible(); });
                updateCombinedCardUI();
                columnUpdaters.forEach(fn => fn());
            }
        }

        combinedRadios.forEach(radio => {
            radio.addEventListener('change', () => {
                const previousRecipient = combinedCard.dataset.receivedBy || 'customer';
                void persistCombinedRecipient(radio.value, previousRecipient);
            });
        });

        combineSwitches.forEach(sw => {
            sw.addEventListener('change', () => {
                isCombinedRecipientMode = sw.checked;
                try { window.sessionStorage?.setItem(combineModeStorageKey, String(isCombinedRecipientMode)); } catch { /* ignore */ }
                if (isCombinedRecipientMode) {
                    const combinedVal = getCombinedRecipient();
                    const mismatch = columnApis.some(api => !api.isSaved && (api.col.dataset.receivedBy || 'customer') !== combinedVal);
                    columnApis.forEach(api => api.setRecipientFromCombined(combinedVal));
                    if (mismatch) {
                        void persistCombinedRecipient(combinedVal, null);
                    }
                }
                updateCombinedCardUI();
                columnUpdaters.forEach(fn => fn());
            });
        });

        columnUpdaters.push(updateCombinedCardUI);
        updateCombinedCardUI();
        columnUpdaters.forEach(fn => fn());
    }

    const pendingUploadBar = root.querySelector?.('[data-dealer-receipt-pending-bar]') || null;
    const pendingUploadTitle = pendingUploadBar?.querySelector?.('[data-dealer-receipt-pending-title]') || null;
    const uploadAllBtn = pendingUploadBar?.querySelector?.('[data-dealer-receipt-upload-all-btn]') || null;
    const clearAllBtn = pendingUploadBar?.querySelector?.('[data-dealer-receipt-clear-all-btn]') || null;

    function isManualCardVisible(entry) {
        if (!entry || entry.isSaved() || entry.isUploadLocked()) return false;
        const card = entry.card;
        if (!card || card.hidden || card.style?.display === 'none' || card.classList?.contains?.('is-hidden-by-recipient')) {
            return false;
        }
        if (card.closest?.('[hidden], [inert]')) return false;
        const combinedCard = card.closest?.('[data-dealer-combined-recipient-card]');
        if (combinedCard && (combinedCard.hidden || combinedCard.style?.display === 'none')) {
            return false;
        }
        const colsContainer = root.querySelector?.('[data-dealer-columns-container]');
        if (colsContainer?.classList?.contains?.('is-combined-recipient')) {
            if (card.closest?.('[data-dealer-receiving-column] [data-dealer-step="2"]')) {
                return false;
            }
        }
        return true;
    }

    updateManualUploadBar = function updateDealerManualUploadBar() {
        if (!pendingUploadBar) return;
        const visibleCards = manualUploadCards.filter(isManualCardVisible);
        if (visibleCards.length <= 1) {
            pendingUploadBar.style.display = 'none';
            pendingUploadBar.querySelectorAll?.('[data-dealer-receipt-pending-count]')?.forEach(span => {
                span.textContent = '0';
            });
            if (uploadAllBtn) uploadAllBtn.disabled = true;
            if (clearAllBtn) clearAllBtn.disabled = true;
            globalThis.window?.GLSFloatingSaveAll?.syncStack?.();
            return;
        }

        const stagedCards = visibleCards.filter(entry => Boolean(entry.getSelected()));
        const count = stagedCards.length;
        if (pendingUploadTitle) {
            const word = count === 1 ? '1 document' : `${count} documents`;
            pendingUploadTitle.innerHTML = `${word} selected for upload (<span data-dealer-receipt-pending-count>${count}</span>)`;
        }
        pendingUploadBar.querySelectorAll?.('[data-dealer-receipt-pending-count]')?.forEach(span => {
            span.textContent = String(count);
        });
        if (uploadAllBtn) uploadAllBtn.disabled = isBatchUploadingDocs || count === 0;
        if (clearAllBtn) clearAllBtn.disabled = isBatchUploadingDocs || count === 0;
        pendingUploadBar.style.display = count > 0 ? 'flex' : 'none';
        globalThis.window?.GLSFloatingSaveAll?.syncStack?.();
    };

    if (clearAllBtn && clearAllBtn.dataset.clearAllBound !== 'true') {
        clearAllBtn.dataset.clearAllBound = 'true';
        clearAllBtn.addEventListener('click', async () => {
            if (isBatchUploadingDocs) return;
            const stagedCards = manualUploadCards.filter(entry => isManualCardVisible(entry) && Boolean(entry.getSelected()));
            if (!stagedCards.length) return;
            if (globalThis.window?.GLSDialog?.confirm) {
                const confirmed = await globalThis.window.GLSDialog.confirm(
                    'Are you sure you want to clear all staged receiving documents?',
                    { title: 'Clear staged files', confirmText: 'Clear files', tone: 'danger' }
                );
                if (!confirmed) return;
            }
            stagedCards.forEach(entry => entry.resetSelection());
            updateManualUploadBar();
        });
    }

    if (uploadAllBtn && uploadAllBtn.dataset.uploadAllBound !== 'true') {
        uploadAllBtn.dataset.uploadAllBound = 'true';
        uploadAllBtn.addEventListener('click', async () => {
            if (isBatchUploadingDocs) return;
            const stagedCards = manualUploadCards.filter(entry => isManualCardVisible(entry) && Boolean(entry.getSelected()));
            if (!stagedCards.length) return;

            const total = stagedCards.length;
            if (globalThis.window?.GLSDialog?.confirm) {
                const confirmed = await globalThis.window.GLSDialog.confirm(
                    `Save all ${total} selected document${total > 1 ? 's' : ''}?`,
                    { title: 'Save all documents', confirmText: 'Save all' }
                );
                if (!confirmed) return;
            }

            isBatchUploadingDocs = true;
            uploadAllBtn.disabled = true;
            uploadAllBtn.setAttribute('aria-busy', 'true');
            if (clearAllBtn) clearAllBtn.disabled = true;

            let successCount = 0;
            let lastRedirectUrl = '';
            const failed = [];

            try {
                for (let index = 0; index < stagedCards.length; index++) {
                    const entry = stagedCards[index];
                    uploadAllBtn.textContent = `Saving (${index + 1}/${total})...`;
                    entry.setBusy(true);
                    entry.showError('');

                    try {
                        // Re-enable the file input momentarily so FormData includes the staged file.
                        entry.input.disabled = false;
                        const formData = new FormData(entry.form);
                        entry.input.disabled = true;

                        const csrf = entry.form.querySelector?.('input[name="_token"]')?.value
                            || document.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content')
                            || '';
                        const headers = {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        };
                        if (csrf) headers['X-CSRF-TOKEN'] = csrf;

                        const uploadUrl = entry.form.getAttribute?.('action') || entry.form.action;
                        const response = await fetch(uploadUrl, {
                            method: 'POST',
                            headers,
                            body: formData,
                            credentials: 'same-origin',
                        });
                        const data = await response.json().catch(() => null);
                        if (!response.ok || data?.success === false) {
                            const errMsg = data?.errors?.document?.[0]
                                || Object.values(data?.errors || {}).flat()[0]
                                || data?.message
                                || 'Upload failed. Please try again.';
                            throw new Error(errMsg);
                        }

                        entry.markBatchUploaded();
                        if (entry.uploadDraftKey && uploadDrafts) {
                            uploadDrafts.markSubmitted?.(entry.uploadDraftKey);
                            await uploadDrafts.remove?.(entry.uploadDraftKey);
                        }
                        successCount++;
                        if (data?.redirect_url) lastRedirectUrl = data.redirect_url;
                    } catch (err) {
                        const message = err?.message || 'Upload failed. Please try again.';
                        entry.setBusy(false);
                        entry.showError(message);
                        failed.push({ entry, message });
                    }
                }
            } finally {
                isBatchUploadingDocs = false;
                uploadAllBtn.setAttribute('aria-busy', 'false');
                uploadAllBtn.innerHTML = 'Save all (<span data-dealer-receipt-pending-count>0</span>)';
                updateManualUploadBar();
            }

            if (failed.length === 0 && successCount > 0) {
                globalThis.window?.GLSViewSnap?.remember?.('#dealer-receipt-documents', { block: 'start' });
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

            if (failed.length > 0 && globalThis.window?.GLSDialog?.alert) {
                const summary = successCount > 0
                    ? `${successCount} document${successCount > 1 ? 's' : ''} uploaded, ${failed.length} failed. Please review the highlighted error and try again.`
                    : `${failed.length} upload${failed.length > 1 ? 's' : ''} failed. Please review the highlighted error and try again.`;
                await globalThis.window.GLSDialog.alert(summary, {
                    title: 'Some uploads failed',
                    tone: 'warning',
                });
            }
        });
    }

    columnUpdaters.push(updateManualUploadBar);
    updateManualUploadBar();

    const saveAllForm = root.querySelector('[data-dealer-receipt-save-all-form]');
    const saveAllButton = root.querySelector('[data-dealer-receipt-save-all-button]');
    const saveAllInputsContainer = saveAllForm?.querySelector('[data-save-all-stage-inputs]');

    if (saveAllForm && saveAllButton && saveAllInputsContainer) {
        function updateSaveAllButtonState() {
            const unsavedApis = columnApis.filter(api => !api.isSaved);
            const allEditable = unsavedApis.length > 1
                && unsavedApis.every(api => api.isColEligible() && api.isColCanConfirm());
            saveAllButton.disabled = !allEditable || crPromptPending;
        }

        function validateAndPopulateSaveAll(event) {
            const unsavedApis = columnApis.filter(api => !api.isSaved);
            if (crPromptPending || unsavedApis.length < 2) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return false;
            }

            for (const api of unsavedApis) {
                if (!api.isColEligible() || !api.isColCanConfirm()) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    globalThis.window?.GLSViewSnap?.snap?.(api.col, { block: 'start' });
                    showRegistrationModal('Complete the LTO registration before confirming receipt.');
                    return false;
                }
                const skippedStep = api.skippedReceivingStep();
                if (skippedStep) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    const missingTarget = api.skippedReceivingTarget();
                    if (missingTarget) globalThis.window?.GLSViewSnap?.snap?.(missingTarget, { block: 'center' });
                    showRegistrationModal(skippedStep, 'Step skipped — cannot proceed');
                    return false;
                }
            }

            saveAllInputsContainer.replaceChildren();
            const appendHidden = (name, value) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = value;
                saveAllInputsContainer.appendChild(input);
            };

            unsavedApis.forEach(api => {
                const prefix = `stages[${api.stage}]`;
                appendHidden(`${prefix}[transmittal_stage]`, api.stage);
                appendHidden(`${prefix}[dealer_received_by]`, api.getSelectedRecipient());
                for (const field of ['received_or', 'received_cr', 'received_cr_photocopy', 'received_plate']) {
                    const checkbox = api.receivingForm?.querySelector(`input[type="checkbox"][name="${field}"]`);
                    const hidden = api.receivingForm?.querySelector(`input[type="hidden"][name="${field}"]`);
                    const value = (checkbox && !checkbox.disabled)
                        ? (checkbox.checked ? '1' : '0')
                        : (hidden?.value || '0');
                    appendHidden(`${prefix}[${field}]`, value);
                }
                appendHidden(`${prefix}[receipt_remarks]`, api.remarksInput?.value || '');
            });

            globalThis.window?.GLSViewSnap?.remember?.('#dealer-receipt-documents', { block: 'start' });
            return true;
        }

        saveAllButton.addEventListener('click', event => {
            const unsavedApis = columnApis.filter(api => !api.isSaved);
            for (const api of unsavedApis) {
                const skippedStep = api.skippedReceivingStep();
                if (skippedStep) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    const missingTarget = api.skippedReceivingTarget();
                    if (missingTarget) globalThis.window?.GLSViewSnap?.snap?.(missingTarget, { block: 'center' });
                    showRegistrationModal(skippedStep, 'Step skipped — cannot proceed');
                    return;
                }
            }
        });

        window.addEventListener('submit', event => {
            if (event.target !== saveAllForm) return;
            validateAndPopulateSaveAll(event);
        }, true);

        columnUpdaters.push(updateSaveAllButtonState);
        updateSaveAllButtonState();
    }

    ['dragover', 'drop'].forEach(type => root.addEventListener(type, event => {
        if (Array.from(event.dataTransfer?.types || []).includes('Files')) event.preventDefault();
    }));

    const dealerErrors = root.querySelector('.dealer-receipt-document-errors');
    if (dealerErrors) {
        globalThis.window?.GLSViewSnap?.snap?.(dealerErrors, { block: 'center' });
    } else if (root.dataset.modalAlert) {
        globalThis.window?.GLSViewSnap?.snap?.(root, { block: 'start' });
    }
})();
