(() => {
    'use strict';

    const form = document.querySelector('[data-imported-registration-form]');
    if (!form) return;

    const save = form.querySelector('[data-save-imported-documents]');
    const status = form.querySelector('[data-upload-status]');
    const registrationStatus = document.querySelector('[data-imported-registration-status]');
    const reviewErrors = form.querySelector('[data-registration-validation-details]');
    const identityToggle = document.querySelector('[data-imported-identity-toggle]');
    const identity = identityToggle ? document.getElementById(identityToggle.getAttribute('aria-controls')) : null;
    const pendingBar = document.querySelector('[data-imported-edit-pending-bar]');
    const pendingTitle = pendingBar?.querySelector('[data-imported-edit-pending-title]') || null;
    const saveAllBtn = pendingBar?.querySelector('[data-imported-edit-save-all-btn]') || null;
    const clearAllBtn = pendingBar?.querySelector('[data-imported-edit-clear-all-btn]') || null;
    const uploadProgressModal = document.getElementById('imported-registration-upload-progress-modal');
    const uploadProgressMessage = document.getElementById('imported-registration-upload-progress-message');
    const uploadProgressFiles = document.getElementById('imported-registration-upload-progress-files');
    const availableHint = 'Drop one PDF, JPG, JPEG or PNG file here, or choose a file (max 10 MB).';
    const lockedHint = '';
    let busy = false;
    let validatedSelection = null;
    let globalUploadSession = null;
    const uploadProgressEntries = new Map();

    const documents = Array.from(form.querySelectorAll('[data-imported-document-zone]')).map(zone => ({
        zone,
        input: zone.querySelector('input[type="file"]'),
        currentName: zone.querySelector('[data-current-filename]'),
        undo: zone.querySelector('[data-undo-imported-document]'),
        selection: zone.querySelector('[data-selected-document]'),
        selectedName: zone.querySelector('[data-selected-filename]'),
        clear: zone.querySelector('[data-undo-selected-document]'),
        hint: zone.querySelector('[data-document-hint]'),
        label: zone.querySelector('[data-document-label]'),
        saved: zone.dataset.saved === 'true',
        file: null,
    }));
    const uploadDrafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;
    const draftKeyFor = doc => (uploadDrafts?.formKey ? uploadDrafts.formKey(form, doc.input, 'imported-edit') : '');
    documents.forEach(doc => {
        if (doc.saved) {
            const key = draftKeyFor(doc);
            if (key) void uploadDrafts.remove(key);
        }
    });

    function message(element, text) {
        element.textContent = text;
        element.hidden = !text;
    }

    function setUploadProgressMessage(text) {
        if (uploadProgressMessage) uploadProgressMessage.textContent = text;
    }

    function setFileProgress(entry, value) {
        entry.currentValue = Math.max(0, Math.min(100, value));
        const displayed = Math.floor(entry.currentValue);
        entry.progress.value = displayed;
        entry.progress.setAttribute('value', String(displayed));
        entry.percent.textContent = displayed + '%';
    }

    const BUFFER_TICK_MS = 120;
    const BUFFER_CURVE = [
        [88, 0.4, 0.3],
        [93, 0.2, 0.2],
        [96, 0.1, 0.1],
        [98, 0.04, 0.05],
        [98.7, 0.02, 0.03],
    ];
    let releaseUploadKeepAlive = null;

    function bgLoading() {
        return typeof window !== 'undefined' ? window.GLSBackgroundLoading : null;
    }

    function bgWait(ms) {
        const helper = bgLoading();
        if (typeof helper?.wait === 'function') return helper.wait(ms);
        return new Promise(resolve => (typeof window.setTimeout === 'function' ? window.setTimeout : setTimeout)(resolve, ms));
    }

    function advanceBufferingValue(currentValue, elapsedSteps) {
        const helper = bgLoading();
        if (typeof helper?.advanceCurve === 'function') {
            return helper.advanceCurve(currentValue, elapsedSteps, BUFFER_CURVE, 98.8);
        }
        let value = currentValue;
        let remaining = Math.min(Math.max(0, Number(elapsedSteps) || 0), 3000);
        while (remaining > 0 && value < 98.7) {
            const fraction = Math.min(1, remaining);
            let step = 0;
            for (let i = 0; i < BUFFER_CURVE.length; i++) {
                if (value < BUFFER_CURVE[i][0]) {
                    step = BUFFER_CURVE[i][1] + Math.random() * BUFFER_CURVE[i][2];
                    break;
                }
            }
            if (step <= 0) break;
            value = Math.min(98.8, value + step * fraction);
            remaining -= fraction;
        }
        return value;
    }

    function startBackgroundBufferRunner(callback, delayMs) {
        const helper = bgLoading();
        if (typeof helper?.createInterval === 'function') {
            return helper.createInterval(callback, delayMs);
        }
        const setInt = typeof window.setInterval === 'function' ? window.setInterval.bind(window) : setInterval;
        const clearInt = typeof window.clearInterval === 'function' ? window.clearInterval.bind(window) : clearInterval;
        let stopped = false;
        let lastAt = Date.now();
        const dispatch = fromVisibility => {
            if (stopped) return;
            const current = Date.now();
            const rawElapsed = Math.max(0, current - lastAt);
            const elapsedMs = (!fromVisibility && rawElapsed === 0) ? delayMs : rawElapsed;
            if (fromVisibility && elapsedMs <= 0) return;
            lastAt = current;
            callback({ elapsedMs, elapsedSteps: elapsedMs / delayMs, now: current, fromVisibility });
        };
        const id = setInt(() => dispatch(false), delayMs);
        const onVisibility = () => { if (typeof document === 'undefined' || !document.hidden) dispatch(true); };
        const onFocus = () => dispatch(true);
        document?.addEventListener?.('visibilitychange', onVisibility);
        window?.addEventListener?.('focus', onFocus);
        return () => {
            if (stopped) return;
            stopped = true;
            clearInt(id);
            document?.removeEventListener?.('visibilitychange', onVisibility);
            window?.removeEventListener?.('focus', onFocus);
        };
    }

    function clearFileProgressTimer(entry) {
        if (typeof entry.bufferTimer === 'function') {
            const stop = entry.bufferTimer;
            entry.bufferTimer = null;
            stop();
        } else if (entry.bufferTimer) {
            window.clearInterval(entry.bufferTimer);
            entry.bufferTimer = null;
        }
    }

    function startBufferingProgress(entry) {
        if (entry.bufferTimer) return;
        entry.bufferTimer = startBackgroundBufferRunner(({ elapsedSteps }) => {
            if (entry.row.dataset.uploadState !== 'processing') {
                clearFileProgressTimer(entry);
                return;
            }
            const nextValue = advanceBufferingValue(entry.currentValue, elapsedSteps);
            if (nextValue > entry.currentValue) {
                setFileProgress(entry, nextValue);
            }
        }, BUFFER_TICK_MS);
    }

    function prepareUploadProgress(selected) {
        uploadProgressEntries.clear();
        uploadProgressFiles.replaceChildren();
        selected.forEach(document => {
            const row = window.document.createElement('li');
            row.className = 'rfp-upload-file';
            row.dataset.uploadState = 'queued';

            const heading = window.document.createElement('div');
            heading.className = 'rfp-upload-file-heading';
            const name = window.document.createElement('span');
            name.className = 'rfp-upload-file-name';
            name.textContent = document.file.name;
            const percent = window.document.createElement('span');
            percent.className = 'rfp-upload-file-percent';
            percent.textContent = '0%';
            heading.append(name, percent);

            const meta = window.document.createElement('p');
            meta.className = 'rfp-upload-file-meta';
            meta.textContent = (document.input.name === 'official_receipt' ? 'Official receipt (OR)' : 'Certificate of registration (CR)')
                + ' · ' + (form.dataset.vehicleLabel || 'Imported registration');

            const progress = window.document.createElement('progress');
            progress.className = 'rfp-upload-file-progress';
            progress.max = 100;
            progress.value = 0;
            progress.setAttribute('aria-label', 'Upload progress for ' + document.file.name);

            const fileStatus = window.document.createElement('p');
            fileStatus.className = 'rfp-upload-file-status';
            fileStatus.textContent = 'Queued';

            row.append(heading, meta, progress, fileStatus);
            uploadProgressFiles.appendChild(row);
            uploadProgressEntries.set(document.input.name, {
                field: document.input.name,
                filename: document.file.name,
                row,
                progress,
                percent,
                status: fileStatus,
                currentValue: 0,
                bufferTimer: null,
            });
        });
    }

    function openUploadProgress(selected) {
        const msg = 'Uploading documents for ' + (form.dataset.vehicleLabel || 'this vehicle') + '...';
        if (!uploadProgressModal || !uploadProgressFiles) {
            if (typeof window.GLSUploadFeedback?.open === 'function') {
                globalUploadSession = window.GLSUploadFeedback.open({
                    title: 'Uploading registration documents',
                    message: msg,
                    files: selected.map(item => ({
                        field: item.input.name,
                        name: item.file.name,
                        size: item.file.size || 0,
                        meta: (item.input.name === 'official_receipt' ? 'Official receipt (OR)' : 'Certificate of registration (CR)')
                            + ' · ' + (form.dataset.vehicleLabel || 'Imported registration'),
                    })),
                    simulate: false,
                });
            }
            return;
        }
        prepareUploadProgress(selected);
        setUploadProgressMessage(msg);
        if (!uploadProgressModal.open) uploadProgressModal.showModal();
        if (!releaseUploadKeepAlive && typeof bgLoading()?.keepAlive === 'function') {
            releaseUploadKeepAlive = bgLoading().keepAlive();
        }
    }

    function closeUploadProgress() {
        uploadProgressEntries.forEach(clearFileProgressTimer);
        if (releaseUploadKeepAlive) {
            const release = releaseUploadKeepAlive;
            releaseUploadKeepAlive = null;
            release();
        }
        if (globalUploadSession) {
            const session = globalUploadSession;
            globalUploadSession = null;
            session.close();
        }
        if (uploadProgressModal?.open) uploadProgressModal.close();
        window.GLSUploadFeedback?.hideWaitToast?.();
    }

    function beginUploadProgress(measurable) {
        if (globalUploadSession) return;
        uploadProgressEntries.forEach(entry => {
            clearFileProgressTimer(entry);
            entry.row.dataset.uploadState = 'uploading';
            entry.status.textContent = 'Uploading…';
            entry.currentValue = 0;
            if (measurable) {
                setFileProgress(entry, 0);
            } else {
                entry.progress.removeAttribute('value');
                entry.percent.textContent = '—';
            }
        });
    }

    function updateUploadProgress(update) {
        if (globalUploadSession) {
            globalUploadSession.update(update);
            return;
        }
        (update.files || []).forEach(file => {
            const entry = uploadProgressEntries.get(file.field);
            if (!entry || entry.filename !== file.filename) return;
            const measurable = update.lengthComputable !== false && Number.isFinite(file.percent);
            const transferred = update.uploaded === true || file.state === 'uploaded';
            if (measurable) {
                const percent = Math.max(0, Math.min(100, file.percent));
                setFileProgress(entry, transferred
                    ? Math.max(entry.currentValue, Math.min(88, Math.max(85, percent * 0.88)))
                    : Math.min(85, percent));
            } else {
                entry.progress.removeAttribute('value');
                entry.percent.textContent = '—';
            }
            entry.row.dataset.uploadState = transferred ? 'processing' : (file.state === 'queued' ? 'queued' : 'uploading');
            entry.status.textContent = transferred ? 'Uploaded · checking and saving…' : (file.state === 'queued' ? 'Queued' : 'Uploading…');
            if (transferred && measurable) startBufferingProgress(entry);
        });
    }

    function finishUploadProgress(state) {
        if (globalUploadSession) {
            globalUploadSession.finish(state, state === 'saved' ? 'Registration documents uploaded successfully.' : null);
            return;
        }
        uploadProgressEntries.forEach(entry => {
            clearFileProgressTimer(entry);
            entry.row.dataset.uploadState = state;
            entry.status.textContent = state === 'saved' ? 'Saved' : 'Upload failed · save not confirmed';
            if (state === 'saved') setFileProgress(entry, 100);
        });
    }

    uploadProgressModal?.addEventListener('cancel', event => event.preventDefault());

    function clearError() {
        reviewErrors.hidden = true;
        markErrors();
    }

    function markErrors(entry = null) {
        documents.forEach(document => {
            const invalid = Boolean(entry?.documents.find(item => item.type === document.input.name)?.errors.length);
            document.zone.classList.toggle('has-validation-error', invalid);
            document.input.setAttribute('aria-invalid', String(invalid));
        });
    }

    function showError(message, errors = {}, selectedDocument = null, file = null, mismatches = []) {
        const entry = window.GLSRegistrationValidation.buildEntry({
            vehicleLabel: form.dataset.vehicleLabel,
            documents: documents.map(document => ({
                type: document.input.name,
                filename: (document === selectedDocument && file ? file.name : document.file?.name)
                    || (document.saved ? document.currentName.textContent : ''),
            })),
            errors,
            message,
            mismatches,
        });
        markErrors(entry);
        reviewErrors.hidden = false;
        reviewErrors.onclick = () => window.GLSRegistrationValidation.open(entry);
        window.GLSRegistrationValidation.open(entry);
    }

    function update() {
        documents.forEach(document => {
            const locked = document.saved || Boolean(document.file);
            document.zone.dataset.saved = String(document.saved);
            document.zone.classList.toggle('has-document', locked);
            document.zone.setAttribute('aria-busy', String(busy));
            document.input.disabled = busy || locked;
            document.undo.hidden = !document.saved;
            document.undo.disabled = busy;
            document.hint.hidden = locked;
            document.label.hidden = locked;
            document.selection.hidden = !document.file;
            document.selectedName.textContent = document.file?.name || '';
            document.clear.disabled = busy;
            document.hint.textContent = locked ? lockedHint : availableHint;
        });
        const hasSelectedFiles = documents.some(document => document.file);
        save.hidden = false;
        save.disabled = busy || !hasSelectedFiles || !documents.every(document => document.saved || document.file);
        if (pendingBar) {
            const unlockedDocs = documents.filter(doc => !doc.saved);
            const stagedDocs = unlockedDocs.filter(doc => Boolean(doc.file));
            const count = stagedDocs.length;
            const showFloating = unlockedDocs.length > 1 && count > 0;
            if (pendingTitle) {
                const word = count === 1 ? '1 document' : `${count} documents`;
                pendingTitle.innerHTML = `${word} selected for upload (<span data-imported-edit-pending-count>${count}</span>)`;
            }
            pendingBar.querySelectorAll('[data-imported-edit-pending-count]').forEach(span => {
                span.textContent = String(count);
            });
            if (saveAllBtn) saveAllBtn.disabled = !showFloating || save.disabled;
            if (clearAllBtn) clearAllBtn.disabled = !showFloating || busy;
            pendingBar.style.display = showFloating ? 'flex' : 'none';
            window.GLSFloatingSaveAll?.syncStack?.();
        }
        if (registrationStatus) {
            const plateCheckbox = document.querySelector('[data-physical-plate-checkbox]');
            const hasPlate = plateCheckbox && typeof plateCheckbox.checked === 'boolean'
                ? plateCheckbox.checked
                : registrationStatus.dataset.physicalPlateAvailable !== 'false';
            const complete = documents.every(document => document.saved) && hasPlate;
            registrationStatus.textContent = complete
                ? (registrationStatus.dataset.completeLabel || 'Completed Registration')
                : (registrationStatus.dataset.incompleteLabel || 'On Going');
            const completeClass = registrationStatus.dataset.completeClass;
            const incompleteClass = registrationStatus.dataset.incompleteClass;
            if (completeClass && incompleteClass) {
                registrationStatus.classList.toggle(completeClass, complete);
                registrationStatus.classList.toggle(incompleteClass, !complete);
            } else {
                registrationStatus.classList.toggle('tone-cyan', complete);
                registrationStatus.classList.toggle('tone-amber', !complete);
            }
        }
    }

    function select(document, files) {
        if (busy || document.saved || document.file || !files?.length) return;
        const file = files[0];
        if (files.length !== 1 || !/\.(pdf|jpe?g|png)$/i.test(file.name)
            || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))
            || file.size > 10 * 1024 * 1024) {
            document.input.value = '';
            showError('', { [document.input.name]: ['Choose one PDF, JPG, JPEG or PNG file, no larger than 10 MB, for this container.'] }, document, file);
            return;
        }
        document.file = file;
        validatedSelection = null;
        clearError();
        const key = draftKeyFor(document);
        if (key) void uploadDrafts.save(key, file);
        message(status, documents.every(document => document.saved || document.file)
            ? 'OR and CR ready. Choose Upload documents to check and upload.'
            : 'Choose both an Official Receipt and Certificate of Registration to check the documents.');
        update();
        if (documents.every(document => document.saved || document.file)) {
            validateSelection();
        }
    }

    async function request(url, payload, canAcknowledge = false, acknowledged = false, trackProgress = false) {
        const headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        const transport = window.GLSRegistrationUpload;
        const measurable = trackProgress && typeof transport?.send === 'function'
            && (typeof transport.supported !== 'function' || transport.supported());
        let response;
        if (trackProgress) beginUploadProgress(measurable);
        if (measurable) {
            response = await transport.send(url, payload, { headers, onProgress: updateUploadProgress });
        } else {
            response = await fetch(url, {
                method: 'POST',
                body: payload,
                credentials: 'same-origin',
                headers,
            });
        }
        let result;
        try {
            result = await response.json();
        } catch (exception) {
            throw new Error('The change could not be saved. Check your connection and try again.');
        }
        if (!response.ok || !result?.success) {
            if (canAcknowledge) markErrors(window.GLSRegistrationValidation.buildEntry({ errors: result?.errors || {}, message: result?.message, mismatches: result?.mismatches }));
            if (canAcknowledge && !acknowledged && result?.mismatch_required === true
                && Array.isArray(result.mismatches) && typeof window.GLSRegistrationValidation.requestMismatchConfirmation === 'function') {
                const reopenProgress = trackProgress && Boolean(uploadProgressModal?.open || globalUploadSession);
                if (reopenProgress) closeUploadProgress();
                const accepted = await window.GLSRegistrationValidation.requestMismatchConfirmation(result.mismatches, {
                    itemId: form.dataset.itemId || form.dataset.recordId || '',
                    vehicleLabel: form.dataset.vehicleLabel || 'Vehicle',
                    filenames: Object.fromEntries(documents.map(doc => [doc.input.name, doc.file?.name || (doc.saved ? doc.currentName.textContent : '')])),
                });
                const isAccepted = accepted === true || (accepted && accepted.accepted === true);
                if (isAccepted) {
                    payload.set('mismatch_acknowledged', '1');
                    if (reopenProgress) openUploadProgress(documents.filter(document => document.file));
                    return request(url, payload, true, true, trackProgress);
                }
                const cancelled = new Error('Upload cancelled. Clear the selected files or choose replacements to continue.');
                cancelled.cancelled = true;
                throw cancelled;
            }
            const failure = new Error(result?.message || 'The change could not be saved. Please try again.');
            failure.errors = result?.errors;
            failure.mismatches = result?.mismatches;
            failure.mismatchRequired = result?.mismatch_required === true;
            throw failure;
        }
        return result;
    }

    function uploadPayload(selected) {
        const payload = new FormData(form);
        documents.forEach(document => payload.delete(document.input.name));
        selected.forEach(document => payload.set(document.input.name, document.file, document.file.name));

        return payload;
    }

    function selectionMatchesValidation(selected) {
        return validatedSelection
            && selected.length === validatedSelection.files.size
            && selected.every(document => validatedSelection.files.get(document.input.name) === document.file);
    }

    async function validateSelection() {
        if (busy) return;
        const selected = documents.filter(document => document.file);
        if (!selected.length || !documents.every(document => document.saved || document.file)) return;

        busy = true;
        update();
        clearError();
        message(status, 'Checking the selected OR/CR documents...');
        const payload = uploadPayload(selected);
        payload.set('validation_only', '1');

        try {
            const result = await request(form.action, payload);
            if (result.validated !== true) {
                throw new Error('The documents could not be checked. Please try again.');
            }
            validatedSelection = {
                files: new Map(selected.map(document => [document.input.name, document.file])),
                mismatchAcknowledged: false,
            };
            message(status, 'Documents checked. Choose Upload documents to save them.');
        } catch (exception) {
            if (exception.cancelled) {
                clearError();
                message(status, exception.message);
            } else if (exception.mismatchRequired) {
                validatedSelection = null;
                clearError();
                message(status, 'Document differences found. Choose Upload documents to review them before saving.');
            } else {
                showError(exception.message || 'The documents could not be checked. Please try again.', exception.errors, null, null, exception.mismatches);
                message(status, '');
            }
        } finally {
            busy = false;
            update();
        }
    }

    documents.forEach(document => {
        let dragDepth = 0;
        document.input.addEventListener('change', () => select(document, document.input.files));
        document.clear.addEventListener('click', () => {
            if (busy) return;
            document.file = null;
            validatedSelection = null;
            document.input.value = '';
            const key = draftKeyFor(document);
            if (key) void uploadDrafts.remove(key);
            clearError();
            message(status, 'Selected document cleared. You can choose a replacement.');
            update();
        });
        document.zone.addEventListener('dragenter', event => {
            event.preventDefault();
            dragDepth++;
            if (!document.input.disabled) document.zone.classList.add('is-dragging');
        });
        document.zone.addEventListener('dragover', event => {
            event.preventDefault();
            if (event.dataTransfer) event.dataTransfer.dropEffect = document.input.disabled ? 'none' : 'copy';
        });
        document.zone.addEventListener('dragleave', event => {
            event.preventDefault();
            dragDepth = Math.max(0, dragDepth - 1);
            if (!dragDepth) document.zone.classList.remove('is-dragging');
        });
        document.zone.addEventListener('drop', event => {
            event.preventDefault();
            event.stopPropagation();
            dragDepth = 0;
            document.zone.classList.remove('is-dragging');
            select(document, event.dataTransfer?.files);
        });
        document.undo.addEventListener('click', async event => {
            // Keep the regular POST form available when fetch is unavailable.
            if (typeof window.fetch !== 'function') return;
            event.preventDefault();
            if (busy || !document.saved) return;
            busy = true;
            validatedSelection = null;
            update();
            clearError();
            message(status, 'Undoing uploaded document...');
            const payload = new FormData(form);
            documents.forEach(item => payload.delete(item.input.name));
            payload.delete('has_physical_plate');

            try {
                const result = await request(document.undo.dataset.undoUrl, payload);
                document.saved = false;
                document.undo.dataset.undoUrl = '';
                document.currentName.textContent = 'No document uploaded';
                document.input.value = '';
                message(status, result.message);
            } catch (exception) {
                showError(exception.message || 'The document could not be undone. Please try again.', exception.errors);
                message(status, '');
            } finally {
                busy = false;
                update();
            }
        });
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const selected = documents.filter(document => document.file);
        if (!selected.length) {
            showError('Choose an Official Receipt or Certificate of Registration to upload.');
            return;
        }
        if (!documents.every(document => document.saved || document.file)) {
            message(status, 'Choose both an Official Receipt and Certificate of Registration to check the documents.');
            return;
        }
        if (typeof window.fetch !== 'function') {
            showError('Your browser cannot check registration documents before upload. Use a current browser and try again.');
            return;
        }
        busy = true;
        update();
        clearError();
        message(status, 'Preparing registration document upload...');

        try {
            const payload = uploadPayload(selected);
            if (!selectionMatchesValidation(selected)) {
                payload.set('validation_only', '1');
                const validation = await request(form.action, payload, true);
                if (validation.validated !== true) {
                    throw new Error('The documents could not be checked. Please try again.');
                }
                payload.delete('validation_only');
            } else if (validatedSelection.mismatchAcknowledged) {
                payload.set('mismatch_acknowledged', '1');
            }

            message(status, 'Documents checked. Saving registration documents...');
            openUploadProgress(selected);
            const result = await request(form.action, payload, true, false, true);
            finishUploadProgress('saved');
            setUploadProgressMessage('Registration documents uploaded successfully.');
            clearError();
            validatedSelection = null;
            if (result && result.values && typeof result.values === 'object') {
                ['mv_file_no', 'plate_assignment', 'address'].forEach(field => {
                    const next = typeof result.values[field] === 'string' ? result.values[field].trim() : '';
                    if (!next) return;
                    document.querySelectorAll(`[data-registration-field="${field}"]`).forEach(el => {
                        const textNodes = Array.from(el.childNodes).filter(node => node.nodeType === Node.TEXT_NODE);
                        if (textNodes.length > 0) {
                            textNodes[0].nodeValue = next;
                            textNodes.slice(1).forEach(node => { node.nodeValue = ''; });
                        } else {
                            el.prepend(document.createTextNode(next));
                        }
                        el.hidden = false;
                    });
                });
            }
            selected.forEach(document => {
                const saved = result.documents[document.input.name];
                document.saved = true;
                document.currentName.textContent = saved.original_name;
                document.undo.dataset.undoUrl = saved.undo_url;
                document.undo.form.action = saved.undo_url;
                document.file = null;
                document.input.value = '';
                const key = draftKeyFor(document);
                if (key) void uploadDrafts.remove(key);
            });
            message(status, result.message);
            await bgWait(700);
        } catch (exception) {
            finishUploadProgress('error');
            closeUploadProgress();
            if (exception.cancelled) {
                validatedSelection = null;
                clearError();
                message(status, exception.message);
            } else {
                showError(exception.message || 'The documents could not be saved. Please try again.', exception.errors, null, null, exception.mismatches);
                message(status, '');
            }
        } finally {
            closeUploadProgress();
            busy = false;
            update();
        }
    });

    if (identityToggle && identity) {
        identityToggle.addEventListener('click', () => {
            const expanded = identityToggle.getAttribute('aria-expanded') === 'true';
            identity.hidden = expanded;
            identityToggle.setAttribute('aria-expanded', String(!expanded));
            identityToggle.setAttribute('aria-label', expanded ? 'Expand vehicle information' : 'Minimize vehicle information');
            identityToggle.title = expanded ? 'Expand vehicle information' : 'Minimize vehicle information';
            identityToggle.querySelector('.rfp-icon-minimize').style.display = expanded ? 'none' : '';
            identityToggle.querySelector('.rfp-icon-expand').style.display = expanded ? '' : 'none';
        });
    }

    if (saveAllBtn) {
        saveAllBtn.addEventListener('click', () => {
            if (busy || save.disabled) return;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            }
        });
    }

    if (clearAllBtn) {
        clearAllBtn.addEventListener('click', async () => {
            if (busy) return;
            const stagedDocs = documents.filter(doc => !doc.saved && Boolean(doc.file));
            if (!stagedDocs.length) return;
            if (window.GLSDialog?.confirm) {
                const confirmed = await window.GLSDialog.confirm(
                    'Are you sure you want to clear all staged registration documents?',
                    { title: 'Clear staged files', confirmText: 'Clear files', tone: 'danger' }
                );
                if (!confirmed) return;
            }
            validatedSelection = null;
            for (const doc of stagedDocs) {
                doc.file = null;
                try {
                    doc.input.value = '';
                } catch {
                    // Ignore in synthetic DOMs.
                }
                const key = draftKeyFor(doc);
                if (key && uploadDrafts?.remove) {
                    await uploadDrafts.remove(key);
                }
            }
            message(status, '');
            update();
        });
    }

    update();
    if (uploadDrafts?.load) {
        void Promise.all(documents.map(async doc => {
            if (doc.saved || doc.file) return false;
            const key = draftKeyFor(doc);
            if (!key) return false;
            const draft = await uploadDrafts.load(key);
            if (!draft?.file || doc.saved || doc.file || busy) return false;
            const file = draft.file;
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name)
                || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))
                || file.size > 10 * 1024 * 1024) {
                void uploadDrafts.remove(key);
                return false;
            }
            doc.file = file;
            uploadDrafts.assignFiles(doc.input, [file]);
            return true;
        })).then(restored => {
            if (!restored.some(Boolean)) return;
            message(status, documents.every(item => item.saved || item.file)
                ? 'OR and CR ready. Choose Upload documents to check and upload.'
                : 'Choose both an Official Receipt and Certificate of Registration to check the documents.');
            update();
        });
    }
    const initialErrors = document.getElementById('imported-registration-initial-errors');
    if (initialErrors) showError('The documents could not be saved.', JSON.parse(initialErrors.textContent));
})();
