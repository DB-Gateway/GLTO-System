(() => {
    'use strict';

    const root = document.getElementById('dealer-receipt-documents');
    if (!root) return;

    const recordId = root.dataset.recordId;
    let recipientPending = false;
    const recipientUpdateUrl = root.dataset.recipientUpdateUrl;
    const isSaved = root.dataset.saved === 'true';
    const requiresCr = root.dataset.requiresCr !== 'false';
    const canReceivePlate = root.dataset.canReceivePlate !== 'false';
    const isPlateFollowUp = root.dataset.plateFollowUp === 'true';
    const isDocumentScoped = root.dataset.documentScoped === 'true';
    const isPlateOnly = root.dataset.plateOnly === 'true';
    const crReminderMessage = root.dataset.crReminderMessage;
    const crAcknowledgedBadge = root.querySelector('[data-cr-acknowledged-badge]');
    let crAcknowledgment = null;
    try { crAcknowledgment = JSON.parse(root.dataset.crAcknowledgment || 'null'); } catch { /* No saved acknowledgment. */ }
    let isStep2Unlocked = false;
    let crPromptPending = false;
    let initialized = false;
    let prevStep2Ready = null;
    let prevStep3Ready = null;
    let prevAuthVisible = null;

    // Elements
    const recipientRadios = root.querySelectorAll('input[name="dealer_received_by_toggle"]');
    const recipientChoices = root.querySelectorAll('[data-recipient-label]');
    const hiddenRecipientInputs = root.querySelectorAll('[data-form-received-by]');
    const step1Card = root.querySelector('[data-dealer-step="1"]');
    const stageChecklistReadOnly = step1Card?.classList.contains('is-readonly');
    const step1Pill = root.querySelector('[data-step-1-pill]');
    const step1Banner = root.querySelector('[data-step-1-banner]');
    const step1BannerTitle = root.querySelector('[data-step-1-banner-title]');
    const step1BannerDesc = root.querySelector('[data-step-1-banner-desc]');

    const step2Card = root.querySelector('[data-dealer-step="2"]');
    const step2Pill = root.querySelector('[data-step-2-pill]');
    const step3Card = root.querySelector('[data-dealer-step="3"]');
    const step3Pill = root.querySelector('[data-step-3-pill]');
    const checklistFieldset = root.querySelector('[data-checklist-fieldset]');
    const checklistLockBanner = root.querySelector('[data-checklist-lock-banner]');
    const checklistLockText = root.querySelector('[data-checklist-lock-text]');
    const checklistHint = root.querySelector('[data-checklist-hint]');
    const saveButton = root.querySelector('[data-dealer-receipt-save-button]');
    const actionsContainer = root.querySelector('[data-dealer-receipt-actions]');
    const receivingForm = root.querySelector('form[data-dealer-receipt-form]');
    const remarksInput = receivingForm?.elements?.namedItem('receipt_remarks');
    const draftKey = `dealer-checklist-${recordId}-${root.dataset.transmittalStage}`;
    const noticeModal = document.getElementById('dealer-registration-notice-modal');

    const authCard = root.querySelector('[data-dealer-receipt-document][data-document-type="authorization_letter"]');
    const receiptCard = root.querySelector('[data-dealer-receipt-document][data-document-type="signed_receipt"]');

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
                try { noticeModal.showModal(); } catch (e) { /* ignore */ }
            }
        } else {
            alert(message);
        }
    }

    if (noticeModal) {
        noticeModal.querySelectorAll('[data-dealer-notice-close]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (typeof noticeModal.close === 'function') {
                    try { noticeModal.close(); } catch (e) { noticeModal.style.display = 'none'; }
                } else {
                    noticeModal.style.display = 'none';
                }
            });
        });
    }

    // Show warning modal on load if redirected with session warning
    if (root.dataset.modalAlert) {
        showRegistrationModal(root.dataset.modalAlert);
    }

    function getSelectedRecipient() {
        const checked = root.querySelector('input[name="dealer_received_by_toggle"]:checked');
        return checked ? checked.value : (root.dataset.receivedBy || 'customer');
    }

    function checkDocumentsUploaded(recipient) {
        const hasReceipt = receiptCard?.dataset.saved === 'true';
        const hasAuth = authCard?.dataset.saved === 'true';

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

    function updateStepGating() {
        const isEligible = root.dataset.eligible === 'true';
        const canConfirm = root.dataset.canConfirm === 'true';
        const isStep1Locked = root.dataset.step1Locked === 'true';
        const recipient = getSelectedRecipient();
        const docStatus = checkDocumentsUploaded(recipient);
        const is3Step = Boolean(step3Card || root.querySelector('[data-step-3-pill]') || step1Card?.querySelector('[data-checklist-fieldset]'));

        // Update recipient button styling
        recipientChoices.forEach(choice => {
            const isMatch = choice.dataset.recipientLabel === recipient;
            choice.classList.toggle('is-selected', isMatch);
        });

        // Update hidden inputs across forms
        hiddenRecipientInputs.forEach(input => {
            input.value = recipient;
        });

        // Show/hide Authorization Letter card based on recipient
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
            // STEP 1: Checklist (OR, CR & Physical Plate)
            const step1Unlocked = isEligible && canConfirm && !isStep1Locked;
            const checklistReady = step1Unlocked && (checklistItemsComplete() || isSaved);
            const recipientReady = checklistReady && !recipientPending
                && (recipient === 'customer' || docStatus.hasAuth);
            isStep2Unlocked = step1Unlocked;
            if (step1Card) {
                step1Card.classList.toggle('is-locked', !step1Unlocked);
                step1Card.classList.toggle('is-unlocked', step1Unlocked && !stageChecklistReadOnly);
            }

            // STEP 2: Documents to be received by:
            if (step2Card) {
                step2Card.classList.toggle('is-locked', !checklistReady);
                step2Card.classList.toggle('is-undone-locked', isStep1Locked);
                step2Card.inert = !checklistReady;
            }
            if (initialized && checklistReady && prevStep2Ready === false && step2Card) {
                globalThis.window?.GLSViewSnap?.snap?.(step2Card, { block: 'nearest' });
            }
            prevStep2Ready = checklistReady;
            if (step2Pill) {
                if (!checklistReady) {
                    step2Pill.textContent = 'Locked · Complete Step 1 first';
                    step2Pill.classList.remove('is-complete');
                    step2Pill.classList.add('is-pending');
                } else if (recipient === 'customer' || (recipient === 'representative' && docStatus.hasAuth)) {
                    step2Pill.textContent = '✓ Step 2 Complete';
                    step2Pill.classList.remove('is-pending');
                    step2Pill.classList.add('is-complete');
                } else {
                    step2Pill.textContent = 'Step 2 Incomplete';
                    step2Pill.classList.remove('is-complete');
                    step2Pill.classList.add('is-pending');
                }
            }

            // STEP 3: Signed printed receipt
            if (step3Card) {
                step3Card.classList.toggle('is-locked', !recipientReady);
                step3Card.classList.toggle('is-undone-locked', isStep1Locked);
                step3Card.inert = !recipientReady;
            }
            if (initialized && recipientReady && prevStep3Ready === false && step3Card) {
                globalThis.window?.GLSViewSnap?.snap?.(step3Card, { block: 'nearest' });
            }
            prevStep3Ready = recipientReady;
            if (step3Pill) {
                if (!recipientReady) {
                    step3Pill.textContent = 'Locked · Complete Step 2 first';
                    step3Pill.classList.remove('is-complete');
                    step3Pill.classList.add('is-pending');
                } else if (docStatus.hasReceipt) {
                    step3Pill.textContent = '✓ Step 3 Complete';
                    step3Pill.classList.remove('is-pending');
                    step3Pill.classList.add('is-complete');
                } else {
                    step3Pill.textContent = 'Step 3 Incomplete';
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

            root.querySelectorAll('[data-checklist-input]').forEach(input => {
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
                        + 'Complete Step 1 to choose the recipient in Step 2. You can save received items before uploading the signed receipt in Step 3.';
                } else if (!isEligible || !canConfirm) {
                    checklistHint.textContent = 'Physical checklist is locked. Complete the LTO registration before confirming receipt.';
                }
            }
            if (!stageChecklistReadOnly) updateChecklistStatus();
            return;
        }

        // Update Step 1 Pill & Banner (legacy 2-step fallback)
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
                step1BannerDesc.textContent = 'All required receipt documents have been uploaded. You can now interact with and confirm the physical checklist in Step 2.';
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
                        step1BannerDesc.textContent = 'Recipient is set to Representative. Upload the Signed printed receipt and Authorization letter above when available. You can save received items before uploading them.';
                    } else if (docStatus.missingAuth) {
                        step1BannerDesc.textContent = 'Recipient is set to Representative. Upload the Authorization letter above when available. You can save received items before uploading it.';
                    } else {
                        step1BannerDesc.textContent = 'Recipient is set to Representative. Upload the Signed printed receipt above when available. You can save received items before uploading it.';
                    }
                } else {
                    step1BannerDesc.textContent = 'You can save received items before uploading the Signed printed receipt.';
                }
            }
        }

        // Update Step 2 Card and Checklist Fieldset & Save Button Gating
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

        root.querySelectorAll('[data-checklist-input]').forEach(input => {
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
                            ? 'Upload both the Signed printed receipt and Authorization letter in Step 1 before interacting with this checklist.'
                            : (docStatus.missingAuth
                                ? 'Upload the Authorization letter in Step 1 before interacting with this checklist.'
                                : 'Upload the Signed printed receipt in Step 1 before interacting with this checklist.');
                    } else {
                        checklistLockText.textContent = 'Upload the Signed printed receipt in Step 1 before interacting with this checklist.';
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

    function checklistItemsComplete() {
        if (stageChecklistReadOnly) {
            const markedStageItems = [...receivingForm.querySelectorAll('[data-checklist-input][data-stage-item="true"]')];
            const stageItems = markedStageItems.length > 0
                ? markedStageItems
                : [...receivingForm.querySelectorAll('[data-checklist-input]')];
            return stageItems.length > 0 && stageItems.every(input => input.checked);
        }
        if (isPlateOnly) {
            return canReceivePlate && Boolean(receivingForm?.querySelector('input[type="checkbox"][name="received_plate"]')?.checked);
        }
        if (root.dataset.transmittalStage === 'or_cr') {
            return ['received_or', ...(requiresCr ? ['received_cr'] : [])]
                .every(field => receivingForm?.querySelector(`input[type="checkbox"][name="${field}"]`)?.checked);
        }
        if (!canReceivePlate) return false;
        return ['received_or', 'received_plate', ...(requiresCr ? ['received_cr'] : [])]
            .every(field => receivingForm?.querySelector(`input[type="checkbox"][name="${field}"]`)?.checked);
    }

    function updateChecklistStatus() {
        const is3Step = Boolean(step3Card || root.querySelector('[data-step-3-pill]') || step1Card?.querySelector('[data-checklist-fieldset]'));
        const pill = is3Step ? (step1Pill || step2Pill) : step2Pill;
        if (!pill) return;
        const stepNum = (is3Step && pill === step1Pill) ? '1' : '2';
        const complete = isSaved && root.dataset.receiptComplete === 'true';
        if (isSaved && root.dataset.partialComplete === 'true') {
            pill.classList.remove('is-complete');
            pill.classList.add('is-pending');
            pill.textContent = 'OR/CR Received · Pending Transmittal';
            return;
        }
        pill.classList.toggle('is-complete', complete);
        pill.classList.toggle('is-pending', !complete);
        pill.textContent = complete ? `✓ Step ${stepNum} Complete`
            : ((!isSaved || isPlateFollowUp) && isStep2Unlocked && checklistItemsComplete() ? 'Ready to complete · Save received items' : `Step ${stepNum} Incomplete`);
        step2Pill.textContent = complete ? '✓ Step 2 Complete'
            : ((!isSaved || isPlateFollowUp) && isStep2Unlocked && checklistItemsComplete() ? 'Ready to complete · Save received items' : 'Step 2 Incomplete');
    }

    function skippedReceivingStep() {
        if (!step3Card || (isSaved && !isPlateFollowUp)) return null;
        if (!checklistItemsComplete()) {
            return 'Step 1 has not been completed. Confirm the required received items in the checklist before proceeding.';
        }
        if (recipientPending) {
            return 'Step 2 is still saving your recipient choice. Please wait before proceeding.';
        }
        const documents = checkDocumentsUploaded(getSelectedRecipient());
        if (documents.missingAuth) {
            return 'Step 2 has not been completed. Upload the authorization letter for the representative before proceeding.';
        }
        if (documents.missingReceipt) {
            return 'Step 3 has not been completed. Print the receipt, have it signed, and upload the signed receipt before proceeding.';
        }
        return null;
    }

    function skippedReceivingTarget() {
        if (!step3Card || (isSaved && !isPlateFollowUp)) return null;
        if (!checklistItemsComplete()) return step1Card || root;
        if (recipientPending) return step2Card || root;
        const documents = checkDocumentsUploaded(getSelectedRecipient());
        if (documents.missingAuth) return authCard || step2Card || root;
        if (documents.missingReceipt) return step3Card || root;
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

    // Prepare the receiving summary before the shared document-level confirmation handler.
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
            const isEligible = root.dataset.eligible === 'true';
            const canConfirm = root.dataset.canConfirm === 'true';
            if (!isEligible || !canConfirm) {
                event.preventDefault();
                event.stopImmediatePropagation();
                globalThis.window?.GLSViewSnap?.snap?.(root, { block: 'start' });
                showRegistrationModal('Complete the LTO registration before confirming receipt.');
                return false;
            }

            const plateCheckbox = receivingForm.querySelector('input[type="checkbox"][name="received_plate"]');
            if (step3Card && (!checklistItemsComplete() || recipientPending || !checkDocumentsUploaded(getSelectedRecipient()).complete)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                const missingTarget = skippedReceivingTarget();
                if (missingTarget) globalThis.window?.GLSViewSnap?.snap?.(missingTarget, { block: 'center' });
                return false;
            }
            if (plateCheckbox?.checked && !canReceivePlate) {
                plateCheckbox.checked = false;
                event.preventDefault();
                event.stopImmediatePropagation();
                globalThis.window?.GLSViewSnap?.snap?.(step1Card || root, { block: 'center' });
                showRegistrationModal('Physical Plate cannot be marked received until LTO confirms Physical Plate availability and transmits TRANSMITTAL - Physical Plate.');
                return false;
            }

            if (isPlateFollowUp && !plateCheckbox?.checked) {
                event.preventDefault();
                event.stopImmediatePropagation();
                globalThis.window?.GLSViewSnap?.snap?.(step1Card || root, { block: 'center' });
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
                ? (root.dataset.transmittalStage === 'or_cr'
                    ? 'Pending Transmittal · Physical Plate still pending'
                    : (isDocumentScoped || requiresCr || crChecked ? 'Completed' : 'Completed while an outstanding balance remains'))
                : 'Incomplete';
            receivingForm.dataset.confirm = `Save receiving confirmation for CS #${receivingForm.dataset.csNo}?\n\nReceived: ${received.join(', ') || 'None'}\nStill pending: ${pending.join(', ') || 'None'}\nCompletion after saving: ${completion}\n\nUse Undo to edit this confirmation after saving.`;
        }, true);
    }

    if (actionsContainer) {
        actionsContainer.addEventListener('click', event => {
            if (event.target === saveButton || event.target.closest('[data-dealer-receipt-save-button]')) {
                const isEligible = root.dataset.eligible === 'true';
                const canConfirm = root.dataset.canConfirm === 'true';
                if (!isEligible || !canConfirm) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    globalThis.window?.GLSViewSnap?.snap?.(root, { block: 'start' });
                    showRegistrationModal('Complete the LTO registration before confirming receipt.');
                }
            }
        }, true);
    }

    // Recipient selection change event
    recipientRadios.forEach(radio => {
        radio.addEventListener('change', async () => {
            if (isSaved || root.dataset.eligible !== 'true') return;
            const newRecipient = radio.value;
            const previousRecipient = root.dataset.receivedBy || 'customer';
            recipientPending = true;
            recipientRadios.forEach(input => { input.disabled = true; });
            updateStepGating();

            // Persist to server via AJAX
            if (recipientUpdateUrl) {
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                    || root.querySelector('input[name="_token"]')?.value;

                try {
                    const response = await fetch(recipientUpdateUrl, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': token || '',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({ dealer_received_by: newRecipient, transmittal_stage: root.dataset.transmittalStage })
                    });
                    if (!response.ok) throw new Error('The recipient could not be saved. Please choose again.');
                    root.dataset.receivedBy = newRecipient;
                } catch (error) {
                    recipientRadios.forEach(input => { input.checked = input.value === previousRecipient; });
                    showRegistrationModal(error.message);
                }
            }
            recipientPending = false;
            recipientRadios.forEach(input => { input.disabled = isSaved || root.dataset.eligible !== 'true'; });
            updateStepGating();
        });
    });

    function updateChecklistItem(checkbox) {
        const label = checkbox.closest('[data-checklist-label]');
        label?.classList.toggle('is-checked', checkbox.checked);
        const badge = label?.querySelector('[data-state-badge]');
        if (badge) {
            const pendingLabel = (checkbox.name === 'received_cr' && root.dataset.financing === 'true')
                ? 'For submission to bank'
                : 'Pending';
            badge.textContent = checkbox.checked ? 'Received' : pendingLabel;
        }
    }

    function saveChecklistDraft() {
        try {
            window.sessionStorage?.setItem(draftKey, JSON.stringify({
                selected: stageChecklistReadOnly ? undefined : [...root.querySelectorAll('[data-checklist-input]')]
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

    // Checklist items interactive styling
    root.querySelectorAll('[data-checklist-input]').forEach(checkbox => {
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
                updateStepGating();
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
                updateStepGating();
            }
            applyChecklistVisual(checkbox);
        });
    });

    // Document Drop Zone and File Upload Handling
    root.querySelectorAll('[data-dealer-receipt-document]').forEach(card => {
        const form = card.querySelector('[data-dealer-receipt-upload]');
        if (!form) return;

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
        let dragDepth = 0;

        function showError(message = '') {
            error.textContent = message;
            error.hidden = !message;
            input.setAttribute('aria-invalid', String(Boolean(message)));
        }

        function isUploadLocked() {
            return saved || receivingLocked || root.dataset.eligible !== 'true' || Boolean(fieldset?.disabled);
        }

        function update() {
            const isStepLocked = isUploadLocked();
            input.disabled = isStepLocked || Boolean(selected) || busy;
            if (upload) upload.disabled = isStepLocked || !selected || busy;
            zone.classList.toggle('has-document', saved || Boolean(selected));
            zone.classList.toggle('is-uploading', busy);
            card.setAttribute('aria-busy', String(busy));
            filename.textContent = selected?.name || initialName;
            hint.textContent = busy ? 'Uploading document…' : (selected ? 'Ready to upload' : initialHint);
            if (clear) {
                clear.hidden = !selected;
                clear.disabled = busy;
            }
        }

        function resetSelection(message = '') {
            busy = false;
            selected = null;
            input.value = '';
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
            } catch (exception) {
                if (input.files?.[0] !== file) {
                    showError('Use Choose a file to select this document in your browser.');
                    return;
                }
            }
            selected = file;
            showError();
            if (autoUpload) {
                // Keep the file input enabled until native submission collects it.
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
            const snapTarget = stepEl ? `[data-dealer-step="${stepEl.dataset.dealerStep}"]` : '#dealer-receipt-documents';
            globalThis.window?.GLSViewSnap?.remember?.(snapTarget, { block: 'start' });
            if (autoUpload) {
                queueMicrotask(() => {
                    if (event.defaultPrevented) resetSelection('The upload could not start. Choose the file again.');
                });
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
        update();
    });

    ['dragover', 'drop'].forEach(type => root.addEventListener(type, event => {
        if (Array.from(event.dataTransfer?.types || []).includes('Files')) event.preventDefault();
    }));

    // Preserve receipt drafts through document-upload refreshes.
    try {
        if (isSaved) {
            window.sessionStorage?.removeItem(draftKey);
        } else {
            const draft = JSON.parse(window.sessionStorage?.getItem(draftKey) || 'null');
            const legacyDraft = Array.isArray(draft);
            const selected = legacyDraft ? draft : draft?.selected;
            if (!stageChecklistReadOnly && Array.isArray(selected)) {
                root.querySelectorAll('[data-checklist-input]:not(:disabled)').forEach(input => {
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
    // Initialize gating state on load
    updateStepGating();
    initialized = true;
    if (remarksInput) resizeRemarks();
    const dealerErrors = root.querySelector('.dealer-receipt-document-errors');
    if (dealerErrors) {
        globalThis.window?.GLSViewSnap?.snap?.(dealerErrors, { block: 'center' });
    } else if (root.dataset.modalAlert) {
        globalThis.window?.GLSViewSnap?.snap?.(root, { block: 'start' });
    }
})();
