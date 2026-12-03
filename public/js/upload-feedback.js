(() => {
    'use strict';
    if (window.GLSUploadFeedback) return;

    const PROGRESS_TICK_MS = 45;
    const UPLOAD_CURVE = [
        [40, 0.75, 0.35],
        [75, 0.5, 0.3],
        [90, 0.25, 0.2],
        [95, 0.1, 0.1],
        [98, 0.04, 0.05],
        [98.7, 0.02, 0.03],
    ];
    const TOAST_DURATION_MS = 3800;
    const UPLOAD_DIALOG_SELECTOR = '.rfp-upload-progress-modal[open], .confirm-import-loading-modal[open], #gls-global-upload-modal[open]';
    const ALLOWED_INTERACTIVE_SELECTOR = '.closed-import-upload-card, .gls-upload-wait-toast, .gls-system-dialog[open], .rfp-validation-modal[open]';

    let globalModal = null;
    let modalRefs = null;
    let modalOpen = false;
    let activeEntries = [];
    let stopProgressRunner = null;
    let releaseKeepAlive = null;
    let finishTimer = null;

    let toastEl = null;
    let toastTimer = null;
    let toastPaused = false;
    let toastRemainingMs = TOAST_DURATION_MS;
    let toastStartedAt = 0;

    function bg() {
        return typeof window !== 'undefined' ? window.GLSBackgroundLoading : null;
    }

    function scheduleTimeout(callback, delay) {
        const helper = bg();
        if (typeof helper?.setTimeout === 'function') {
            return { bg: true, id: helper.setTimeout(callback, delay) };
        }
        const fn = typeof window.setTimeout === 'function' ? window.setTimeout.bind(window) : setTimeout;
        return { bg: false, id: fn(callback, delay) };
    }

    function cancelTimeout(handle) {
        if (!handle) return;
        if (handle.bg) {
            bg()?.clearTimeout?.(handle.id);
            return;
        }
        const fn = typeof window.clearTimeout === 'function' ? window.clearTimeout.bind(window) : clearTimeout;
        fn(handle.id);
    }

    function advanceUploadCurve(currentValue, elapsedSteps) {
        const helper = bg();
        if (typeof helper?.advanceCurve === 'function') {
            return helper.advanceCurve(currentValue, elapsedSteps, UPLOAD_CURVE, 98.8);
        }
        let value = currentValue;
        let remaining = Math.min(Math.max(0, Number(elapsedSteps) || 0), 3000);
        while (remaining > 0 && value < 98.7) {
            const fraction = Math.min(1, remaining);
            let step = 0;
            for (let i = 0; i < UPLOAD_CURVE.length; i++) {
                if (value < UPLOAD_CURVE[i][0]) {
                    step = UPLOAD_CURVE[i][1] + Math.random() * UPLOAD_CURVE[i][2];
                    break;
                }
            }
            if (step <= 0) break;
            value = Math.min(98.8, value + step * fraction);
            remaining -= fraction;
        }
        return value;
    }

    function startBackgroundRunner(callback, delayMs) {
        const helper = bg();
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

    function formatBytes(bytes) {
        const size = Number(bytes);
        if (!Number.isFinite(size) || size <= 0) return '';
        if (size < 1024) return size + ' B';
        if (size < 1024 * 1024) return (size / 1024).toFixed(1) + ' KB';
        return (size / (1024 * 1024)).toFixed(2) + ' MB';
    }

    function createToastElement() {
        if (toastEl) return toastEl;
        const container = document.createElement('div');
        container.id = 'gls-upload-wait-toast';
        container.className = 'gls-upload-wait-toast';
        container.setAttribute('role', 'alertdialog');
        container.setAttribute('aria-live', 'assertive');
        container.setAttribute('aria-atomic', 'true');
        container.setAttribute('aria-labelledby', 'gls-upload-wait-toast-title');
        container.setAttribute('aria-describedby', 'gls-upload-wait-toast-message');
        container.hidden = true;
        container.innerHTML = `
            <div class="gls-upload-wait-toast-inner">
                <span class="gls-upload-wait-toast-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="9"></circle>
                        <path d="M12 8v4m0 4h.01"></path>
                    </svg>
                </span>
                <div class="gls-upload-wait-toast-body">
                    <p class="gls-upload-wait-toast-message" id="gls-upload-wait-toast-message">
                        <span class="gls-upload-wait-toast-title" id="gls-upload-wait-toast-title">Upload in progress.</span>
                        <span data-upload-toast-text>Please wait for your files to finish uploading before interacting with the Gateway New Vehicle Registration System.</span>
                    </p>
                </div>
                <button type="button" class="gls-upload-wait-toast-close" data-upload-toast-close aria-label="Dismiss notice">&times;</button>
            </div>`;

        container.querySelector('[data-upload-toast-close]')?.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();
            hideWaitToast();
        });
        container.addEventListener('click', event => {
            event.stopPropagation();
        });
        container.addEventListener('mouseenter', () => {
            if (!toastTimer || toastPaused) return;
            toastPaused = true;
            cancelTimeout(toastTimer);
            toastTimer = null;
            toastRemainingMs = Math.max(400, toastRemainingMs - Math.max(0, Date.now() - toastStartedAt));
        });
        container.addEventListener('mouseleave', () => {
            if (!toastPaused || container.hidden) return;
            toastPaused = false;
            toastStartedAt = Date.now();
            toastTimer = scheduleTimeout(hideWaitToast, toastRemainingMs);
        });

        document.body?.appendChild(container);
        toastEl = container;
        return toastEl;
    }

    function activeTopLayerUploadDialog() {
        if (typeof document.querySelectorAll !== 'function') return null;
        const openDialogs = Array.from(document.querySelectorAll(UPLOAD_DIALOG_SELECTOR));
        return openDialogs.length ? openDialogs[openDialogs.length - 1] : null;
    }

    function feeCheckModalActive() {
        const feeModal = document.getElementById?.('feeImportConfirmModal');
        if (!feeModal || !feeModal.classList?.contains('open')) return false;
        return Boolean(feeModal.querySelector?.('.fee-import-progress-stage'));
    }

    function isUploadActive() {
        return modalOpen || Boolean(activeTopLayerUploadDialog()) || feeCheckModalActive();
    }

    function mountToastForContext(preferredDialog = null) {
        const toast = createToastElement();
        const hostDialog = (preferredDialog && preferredDialog.open) ? preferredDialog : activeTopLayerUploadDialog();
        const targetParent = hostDialog || document.body;
        if (targetParent && toast.parentNode !== targetParent) {
            targetParent.appendChild(toast);
        }
        return toast;
    }

    function showWaitToast(options = {}) {
        const isElement = (typeof window.HTMLElement === 'function' && options instanceof window.HTMLElement)
            || (options && typeof options.showModal === 'function');
        const opts = isElement ? { dialog: options } : (options || {});
        const toast = mountToastForContext(opts.dialog || null);
        const titleEl = toast.querySelector?.('#gls-upload-wait-toast-title');
        const msgEl = toast.querySelector?.('[data-upload-toast-text]');
        if (titleEl) titleEl.textContent = typeof opts.title === 'string' ? opts.title : 'Upload in progress.';
        if (msgEl) msgEl.textContent = typeof opts.message === 'string'
            ? opts.message
            : 'Please wait for your files to finish uploading before interacting with the Gateway New Vehicle Registration System.';

        const wasVisible = !toast.hidden && toast.classList.contains('is-visible');
        toast.hidden = false;
        toast.classList.add('is-visible');
        if (wasVisible) {
            toast.classList.remove('is-nudged');
            void toast.offsetWidth;
            toast.classList.add('is-nudged');
        }

        cancelTimeout(toastTimer);
        toastPaused = false;
        toastRemainingMs = Number.isFinite(opts.duration) ? opts.duration : TOAST_DURATION_MS;
        toastStartedAt = Date.now();
        toastTimer = scheduleTimeout(hideWaitToast, toastRemainingMs);
        return toast;
    }

    function hideWaitToast() {
        cancelTimeout(toastTimer);
        toastTimer = null;
        toastPaused = false;
        if (!toastEl) return;
        toastEl.classList.remove('is-visible', 'is-nudged');
        toastEl.hidden = true;
        if (document.body && toastEl.parentNode !== document.body) {
            document.body.appendChild(toastEl);
        }
    }

    function ensureGlobalModal() {
        if (globalModal && globalModal.isConnected) return globalModal;
        const dialog = document.createElement('dialog');
        dialog.id = 'gls-global-upload-modal';
        dialog.className = 'gls-global-upload-modal rfp-upload-progress-modal';
        dialog.setAttribute('aria-labelledby', 'gls-global-upload-title');
        dialog.setAttribute('aria-describedby', 'gls-global-upload-message');
        dialog.setAttribute('aria-modal', 'true');
        dialog.tabIndex = -1;
        dialog.innerHTML = `
            <div class="closed-import-upload-card">
                <div class="closed-import-upload-header">
                    <h4>
                        <span class="closed-import-upload-spinner" data-gls-upload-spinner aria-hidden="true"></span>
                        <span id="gls-global-upload-title" data-upload-dock-title-text>Uploading files</span>
                    </h4>
                    <div class="closed-import-upload-header-actions">
                        <button type="button" class="closed-import-upload-minimize" data-gls-upload-minimize aria-label="Minimize upload progress" aria-controls="gls-global-upload-files" aria-expanded="true" title="Minimize upload progress">&minus;</button>
                    </div>
                </div>
                <p id="gls-global-upload-message" class="closed-import-upload-desc" role="status" aria-live="polite">Please wait while your files are uploaded and saved.</p>
                <ol id="gls-global-upload-files" class="rfp-upload-progress-files closed-import-upload-files" aria-label="File upload progress" tabindex="0"></ol>
                <p class="gls-global-upload-hint">Upload continues even if you switch to another browser tab.</p>
            </div>`;

        const minBtn = dialog.querySelector('[data-gls-upload-minimize]');
        const setMinimized = minimized => {
            dialog.classList.toggle('is-minimized', minimized);
            if (minBtn) {
                minBtn.setAttribute('aria-expanded', String(!minimized));
                minBtn.setAttribute('aria-label', minimized ? 'Restore upload progress' : 'Minimize upload progress');
                minBtn.setAttribute('title', minimized ? 'Restore upload progress' : 'Minimize upload progress');
                minBtn.textContent = minimized ? '+' : '−';
            }
        };
        minBtn?.addEventListener('click', () => setMinimized(!dialog.classList.contains('is-minimized')));
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            showWaitToast({ dialog });
        });

        document.body?.appendChild(dialog);
        globalModal = dialog;
        modalRefs = {
            title: dialog.querySelector('#gls-global-upload-title'),
            message: dialog.querySelector('#gls-global-upload-message'),
            files: dialog.querySelector('#gls-global-upload-files'),
            spinner: dialog.querySelector('[data-gls-upload-spinner]'),
            setMinimized,
        };
        return globalModal;
    }

    function stopModalTimers() {
        if (stopProgressRunner) {
            const stop = stopProgressRunner;
            stopProgressRunner = null;
            stop();
        }
        if (finishTimer) {
            cancelTimeout(finishTimer);
            finishTimer = null;
        }
        if (releaseKeepAlive) {
            const release = releaseKeepAlive;
            releaseKeepAlive = null;
            release();
        }
    }

    function setEntryDisplay(entry, value) {
        entry.currentValue = Math.max(1, Math.min(100, value));
        const shown = Math.floor(entry.currentValue);
        entry.progress.value = shown;
        entry.progress.setAttribute('value', String(shown));
        entry.percent.textContent = shown + '%';
    }

    function openUploadModal({ title = 'Uploading files', message = 'Please wait while your files are uploaded and saved.', files = [], simulate = true } = {}) {
        const dialog = ensureGlobalModal();
        stopModalTimers();

        modalRefs.title.textContent = title;
        modalRefs.message.textContent = message;
        if (modalRefs.spinner) modalRefs.spinner.hidden = false;
        modalRefs.setMinimized(false);

        const list = (Array.isArray(files) && files.length)
            ? files
            : [{ name: 'Selected document', size: 0, meta: 'Document upload' }];

        activeEntries = [];
        modalRefs.files.replaceChildren();
        list.forEach(item => {
            const filename = item?.name || 'Document';
            const sizeText = formatBytes(item?.size);
            const metaText = [item?.meta || '', sizeText].filter(Boolean).join(' · ') || 'Uploading file';

            const row = document.createElement('li');
            row.className = 'rfp-upload-file';
            row.dataset.uploadState = 'uploading';

            const heading = document.createElement('div');
            heading.className = 'rfp-upload-file-heading';
            const nameEl = document.createElement('span');
            nameEl.className = 'rfp-upload-file-name';
            nameEl.textContent = filename;
            const percentEl = document.createElement('span');
            percentEl.className = 'rfp-upload-file-percent';
            percentEl.setAttribute('aria-hidden', 'true');
            percentEl.textContent = '1%';
            heading.append(nameEl, percentEl);

            const metaEl = document.createElement('p');
            metaEl.className = 'rfp-upload-file-meta';
            metaEl.textContent = metaText;

            const progressEl = document.createElement('progress');
            progressEl.className = 'rfp-upload-file-progress';
            progressEl.max = 100;
            progressEl.value = 1;
            progressEl.setAttribute('max', '100');
            progressEl.setAttribute('value', '1');
            progressEl.setAttribute('aria-label', 'Upload progress for ' + filename);

            const statusEl = document.createElement('p');
            statusEl.className = 'rfp-upload-file-status';
            statusEl.textContent = 'Uploading…';

            row.append(heading, metaEl, progressEl, statusEl);
            modalRefs.files.appendChild(row);
            activeEntries.push({
                field: item?.field || '',
                name: filename,
                row,
                progress: progressEl,
                percent: percentEl,
                status: statusEl,
                currentValue: 1,
            });
        });

        modalOpen = true;
        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) dialog.showModal();
        } else {
            dialog.open = true;
        }

        if (typeof bg()?.keepAlive === 'function') {
            releaseKeepAlive = bg().keepAlive();
        }

        if (simulate) {
            stopProgressRunner = startBackgroundRunner(({ elapsedSteps }) => {
                if (!modalOpen) return;
                activeEntries.forEach(entry => {
                    const next = advanceUploadCurve(entry.currentValue, elapsedSteps);
                    if (next > entry.currentValue) {
                        setEntryDisplay(entry, next);
                        if (next >= 45 && entry.row.dataset.uploadState !== 'processing') {
                            entry.row.dataset.uploadState = 'processing';
                            entry.status.textContent = 'Uploaded · checking and saving…';
                        }
                    }
                });
            }, PROGRESS_TICK_MS);
        }

        return {
            update(update) {
                updateUploadModal(update);
            },
            finish(state = 'saved', finishMessage = null, autoCloseMs = 0) {
                finishUploadModal(state, finishMessage, autoCloseMs);
            },
            close() {
                closeUploadModal();
            },
        };
    }

    function updateUploadModal(update) {
        if (!modalOpen || !update) return;
        const files = Array.isArray(update.files) ? update.files : [];
        files.forEach(file => {
            const entry = activeEntries.find(item => (file.field && item.field === file.field) || item.name === file.filename);
            if (!entry) return;
            const measurable = update.lengthComputable !== false && Number.isFinite(file.percent);
            const transferred = update.uploaded === true || file.state === 'uploaded';
            if (measurable) {
                const raw = Math.max(1, Math.min(100, file.percent));
                const next = transferred ? Math.max(entry.currentValue, Math.min(88, Math.max(85, raw * 0.88))) : Math.min(85, raw);
                setEntryDisplay(entry, next);
            }
            entry.row.dataset.uploadState = transferred ? 'processing' : (file.state === 'queued' ? 'queued' : 'uploading');
            entry.status.textContent = transferred ? 'Uploaded · checking and saving…' : (file.state === 'queued' ? 'Queued' : 'Uploading…');
        });
    }

    function finishUploadModal(state = 'saved', finishMessage = null, autoCloseMs = 0) {
        if (!globalModal) return;
        if (stopProgressRunner) {
            const stop = stopProgressRunner;
            stopProgressRunner = null;
            stop();
        }
        if (modalRefs?.spinner) modalRefs.spinner.hidden = true;
        if (finishMessage && modalRefs?.message) modalRefs.message.textContent = finishMessage;
        activeEntries.forEach(entry => {
            entry.row.dataset.uploadState = state;
            entry.status.textContent = state === 'saved' ? 'Saved' : 'Upload failed · save not confirmed';
            if (state === 'saved') setEntryDisplay(entry, 100);
        });
        if (autoCloseMs > 0) {
            cancelTimeout(finishTimer);
            finishTimer = scheduleTimeout(closeUploadModal, autoCloseMs);
        }
    }

    function closeUploadModal() {
        modalOpen = false;
        stopModalTimers();
        hideWaitToast();
        if (globalModal) {
            if (globalModal.open && typeof globalModal.close === 'function') globalModal.close();
            else globalModal.open = false;
            modalRefs?.setMinimized(false);
        }
        activeEntries = [];
    }

    function collectFormFiles(form, fallbackMeta = '') {
        if (!form || typeof form.querySelectorAll !== 'function') return [];
        const inputs = Array.from(form.querySelectorAll('input[type="file"]'));
        const files = [];
        inputs.forEach(input => {
            if (!input.files || !input.files.length) return;
            const aria = (input.getAttribute('aria-label') || '').trim();
            const meta = fallbackMeta || (aria && aria.length <= 60 ? aria : '');
            for (const file of Array.from(input.files)) {
                files.push({
                    field: input.name || '',
                    name: file.name || 'Selected file',
                    size: file.size || 0,
                    meta,
                });
            }
        });
        return files;
    }

    function describeFormUpload(form, files) {
        if (form.dataset?.uploadTitle) {
            return {
                title: form.dataset.uploadTitle,
                message: form.dataset.uploadMessage || 'Please wait while your document is uploaded and saved.',
                fileMeta: form.dataset.uploadMeta || '',
            };
        }
        if (form.hasAttribute('data-dealer-receipt-upload')) {
            const docType = form.querySelector('input[name="document_type"]')?.value || '';
            const label = docType === 'authorization_letter'
                ? 'Authorization letter'
                : (docType === 'signed_receipt' ? 'Signed printed receipt' : 'Dealer receipt document');
            return {
                title: 'Uploading ' + label,
                message: 'Please wait while your ' + label.toLowerCase() + ' is uploaded and saved to the Gateway New Vehicle Registration System.',
                fileMeta: label,
            };
        }
        if (form.classList?.contains('transmittal-signed-upload-form')) {
            return {
                title: 'Uploading signed transmittal',
                message: 'Please wait while the signed transmittal document is uploaded and saved.',
                fileMeta: 'Signed transmittal scan',
            };
        }
        if (form.closest?.('#importModal')) {
            return {
                title: 'Uploading YANA report',
                message: 'Please wait while your Excel file is uploaded and checked for review.',
                fileMeta: 'YANA released report (.xlsx)',
            };
        }
        if (form.classList?.contains('rfp-upload')) {
            return {
                title: 'Uploading payment request PDF',
                message: 'Please wait while your payment request PDF is uploaded and analyzed.',
                fileMeta: 'Payment request PDF',
            };
        }
        if (form.id === 'ltoTransferForm' || form.id === 'rejected-transfer-continue') {
            return {
                title: 'Uploading transfer documents',
                message: 'Please wait while your area transfer files are uploaded and saved.',
                fileMeta: 'Area transfer document',
            };
        }
        if (form.querySelector?.('#profile_photo')) {
            return {
                title: 'Uploading profile photo',
                message: 'Please wait while your profile photo is uploaded and saved.',
                fileMeta: 'Profile photo',
            };
        }
        return {
            title: files.length > 1 ? `Uploading ${files.length} files` : 'Uploading file',
            message: 'Please wait while your files are uploaded and saved to the Gateway New Vehicle Registration System.',
            fileMeta: 'Document upload',
        };
    }

    // Automatically display the upload progress modal for any native multipart file upload across the site.
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!form || event.defaultPrevented) return;
        if (form.hasAttribute('data-upload-graphic-handled') || form.hasAttribute('data-upload-graphic-skip')) return;
        const enctype = String(form.getAttribute?.('enctype') || form.enctype || '').toLowerCase();
        const rawFiles = collectFormFiles(form);
        if (!rawFiles.length && enctype !== 'multipart/form-data') return;
        if (!rawFiles.length) return;

        // Wait one microtask so any later submit listener (validation or AJAX handler)
        // that calls event.preventDefault() suppresses the native upload overlay.
        queueMicrotask(() => {
            if (event.defaultPrevented || modalOpen) return;
            // Re-check in case an AJAX handler already opened a dedicated upload dialog.
            if (activeTopLayerUploadDialog()) return;
            const info = describeFormUpload(form, rawFiles);
            const files = info.fileMeta
                ? rawFiles.map(item => ({ ...item, meta: info.fileMeta }))
                : rawFiles;
            openUploadModal({
                title: info.title,
                message: info.message,
                files,
                simulate: true,
            });
        });
    });

    // Detect clicks anywhere on the page outside the upload progress card while any upload is active.
    document.addEventListener('click', event => {
        const target = event.target;
        if (!target) return;

        // Case 1: An open upload <dialog> received a click on its transparent backdrop.
        const openDialog = activeTopLayerUploadDialog();
        if (openDialog) {
            if (target === openDialog) {
                event.preventDefault();
                event.stopImmediatePropagation();
                showWaitToast({ dialog: openDialog });
                return;
            }
            if (target.closest?.(ALLOWED_INTERACTIVE_SELECTOR)) return;
            // Click outside the upload card on the page while upload dialog is open.
            event.preventDefault();
            event.stopImmediatePropagation();
            showWaitToast({ dialog: openDialog });
            return;
        }

        // Case 2: Fee schedule check progress card inside #feeImportConfirmModal.
        if (feeCheckModalActive()) {
            if (target.closest?.('.closed-import-upload-card, .gls-upload-wait-toast, #feeImportModalCloseBtn, #feeImportCancelBtn')) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            showWaitToast();
            return;
        }

        // Case 3: Our global modal is open without native showModal support.
        if (modalOpen) {
            if (target.closest?.(ALLOWED_INTERACTIVE_SELECTOR)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            showWaitToast();
        }
    }, true);

    // Hide the wait toast automatically whenever any upload dialog closes.
    if (typeof MutationObserver === 'function' && document.documentElement) {
        const observer = new MutationObserver(() => {
            if (!isUploadActive() && toastEl && !toastEl.hidden) {
                hideWaitToast();
            }
        });
        observer.observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open', 'class'] });
    }

    window.addEventListener('pageshow', closeUploadModal);
    window.addEventListener('pagehide', closeUploadModal);

    window.GLSUploadFeedback = Object.freeze({
        open: openUploadModal,
        update: updateUploadModal,
        finish: finishUploadModal,
        close: closeUploadModal,
        showWaitToast,
        hideWaitToast,
        get active() { return isUploadActive(); },
    });
})();
