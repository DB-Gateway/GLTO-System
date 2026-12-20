(() => {
    const container = document.querySelector('[data-customer-transmittal-index]');
    if (!container) return;

    const mode = container.dataset.transmittalMode || 'forms';
    const bankReceiptModal = initBankTransmittalReceiptModal();

    initDocumentNotices(container);
    initForTransmittalActions(container);
    initBankTransmittalSelection(container, bankReceiptModal);
    initDealerReceiptSelection(container);
    if (mode === 'forms') {
        initFormsGroupingToggle(container, bankReceiptModal);
    }

    function initDocumentNotices(root) {
        root.querySelectorAll('[data-document-notice]').forEach(button => {
            button.addEventListener('click', () => {
                if (typeof window !== 'undefined' && window.GLSDialog?.alert) {
                    void window.GLSDialog.alert((button.dataset.documentNotice || '').trim(), {
                        title: (button.textContent || '').trim(),
                        tone: button.dataset.documentAvailable === 'true' ? 'success' : 'info',
                    });
                }
            });
        });
    }

    function initBankTransmittalReceiptModal() {
        const modal = document.getElementById?.('bank-transmittal-receipt-modal')
            ?? document.querySelector?.('#bank-transmittal-receipt-modal');
        if (!modal) return null;

        const form = modal.querySelector('[data-bank-receipt-modal-form]');
        const dropZone = modal.querySelector('[data-bank-receipt-drop-zone]');
        const dropLabel = modal.querySelector('[data-bank-receipt-drop-label]');
        const input = modal.querySelector('[data-bank-receipt-modal-input]');
        const statusEl = modal.querySelector('[data-bank-receipt-modal-status]');
        const errorEl = modal.querySelector('[data-bank-receipt-modal-error]');
        const subtitleEl = modal.querySelector('[data-bank-receipt-modal-subtitle]');
        const metaEl = modal.querySelector('[data-bank-receipt-modal-meta]');
        const badgeEl = modal.querySelector('[data-bank-receipt-modal-badge]');
        const savedInfoEl = modal.querySelector('[data-bank-receipt-saved-info]');
        const fileNameEl = modal.querySelector('[data-bank-receipt-file-name]');
        const fileHintEl = modal.querySelector('[data-bank-receipt-file-hint]');
        const footerStatusEl = modal.querySelector('[data-bank-receipt-footer-status]');
        const switcher = modal.querySelector('[data-bank-receipt-switcher]');
        const tabsContainer = modal.querySelector('[data-bank-receipt-tabs]');
        const counter = modal.querySelector('[data-bank-receipt-counter]');
        const prevBtn = modal.querySelector('[data-bank-receipt-prev]');
        const nextBtn = modal.querySelector('[data-bank-receipt-next]');
        const undoBtn = modal.querySelector('[data-bank-receipt-modal-undo]');
        const submitBtn = modal.querySelector('[data-bank-receipt-modal-submit]');
        const closeBtns = [...modal.querySelectorAll('[data-bank-receipt-modal-close]')];
        const pendingBar = modal.querySelector('[data-bank-receipt-pending-bar]');
        const pendingTitle = pendingBar?.querySelector?.('[data-bank-receipt-pending-title]') || null;
        const saveAllBtn = pendingBar?.querySelector?.('[data-bank-receipt-save-all-btn]') || null;
        const clearAllBtn = pendingBar?.querySelector?.('[data-bank-receipt-clear-all-btn]') || null;
        if (!form || !dropZone || !input || !submitBtn) return null;

        const defaultSubmitText = (submitBtn.textContent || 'Upload Transmittal Receipt').trim();
        let activeUrl = form.getAttribute('action') || '';
        let activeItems = [];
        let activeIndex = 0;
        const uploadedFiles = new Map();
        const stagedFiles = new Map();
        const drafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;
        const draftKeyFor = idKey => `bank-receipt-modal|${idKey}`;
        let onItemUploaded = null;
        let onItemUndone = null;
        let hasChanges = false;
        let isOpen = false;
        let lastTrigger = null;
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

        function renderTabs() {
            if (!switcher || !tabsContainer) return;
            const multiple = activeItems.length > 1;
            switcher.hidden = !multiple;
            if (!multiple) {
                tabsContainer.replaceChildren();
                if (counter) counter.textContent = '';
                return;
            }
            const tabButtons = activeItems.map((item, idx) => {
                const csNo = item.csNo || `#${item.id}`;
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'dealer-receipt-confirm-tab';
                btn.setAttribute('role', 'tab');
                btn.setAttribute('aria-selected', String(idx === activeIndex));
                btn.dataset.bankReceiptTabIndex = String(idx);
                if (idx === activeIndex) btn.classList.add('is-active');
                const uploaded = uploadedFiles.has(String(item.id));
                if (uploaded) btn.classList.add('is-updated');
                btn.textContent = uploaded ? `✓ ${csNo}` : csNo;
                btn.title = item.customer ? `${csNo} — ${item.customer}` : csNo;
                btn.disabled = uploading;
                btn.addEventListener('click', () => {
                    if (!uploading && idx !== activeIndex) showItem(idx);
                });
                return btn;
            });
            tabsContainer.replaceChildren(...tabButtons);
            if (counter) counter.textContent = `${activeIndex + 1} / ${activeItems.length}`;
            if (prevBtn) prevBtn.disabled = uploading || activeIndex <= 0;
            if (nextBtn) nextBtn.disabled = uploading || activeIndex >= activeItems.length - 1;
        }

        function getStagedUploadItems() {
            return activeItems.filter(item => {
                const idKey = String(item.id);
                return !uploadedFiles.has(idKey) && stagedFiles.has(idKey);
            });
        }

        function updatePendingBar() {
            if (!pendingBar) return;
            if (!isOpen || activeItems.length <= 1) {
                pendingBar.style.display = 'none';
                pendingBar.querySelectorAll?.('[data-bank-receipt-pending-count]')?.forEach(span => {
                    span.textContent = '0';
                });
                if (saveAllBtn) saveAllBtn.disabled = true;
                if (clearAllBtn) clearAllBtn.disabled = true;
                globalThis.window?.GLSFloatingSaveAll?.syncStack?.();
                return;
            }
            const staged = getStagedUploadItems();
            const count = staged.length;
            if (pendingTitle) {
                const word = count === 1 ? '1 receipt' : `${count} receipts`;
                pendingTitle.innerHTML = `${word} selected for upload (<span data-bank-receipt-pending-count>${count}</span>)`;
            }
            pendingBar.querySelectorAll?.('[data-bank-receipt-pending-count]')?.forEach(span => {
                span.textContent = String(count);
            });
            if (saveAllBtn) saveAllBtn.disabled = uploading || count === 0;
            if (clearAllBtn) clearAllBtn.disabled = uploading || count === 0;
            pendingBar.style.display = count > 0 ? 'flex' : 'none';
            globalThis.window?.GLSFloatingSaveAll?.syncStack?.();
        }

        function createSvgElement(tag, attrs = {}) {
            const el = typeof document.createElementNS === 'function'
                ? document.createElementNS('http://www.w3.org/2000/svg', tag)
                : document.createElement(tag);
            Object.entries(attrs).forEach(([key, value]) => {
                el.setAttribute(key, String(value));
            });
            return el;
        }

        function createEyeIcon() {
            const svg = createSvgElement('svg', {
                width: '15',
                height: '15',
                fill: 'none',
                viewBox: '0 0 24 24',
                stroke: 'currentColor',
                'stroke-width': '2',
                'aria-hidden': 'true',
                focusable: 'false',
            });
            svg.style.flexShrink = '0';
            svg.style.color = '#0284c7';
            svg.appendChild(createSvgElement('path', {
                'stroke-linecap': 'round',
                'stroke-linejoin': 'round',
                d: 'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
            }));
            svg.appendChild(createSvgElement('path', {
                'stroke-linecap': 'round',
                'stroke-linejoin': 'round',
                d: 'M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z',
            }));
            return svg;
        }

        function createAttachmentIcon(filename, mimeType = '') {
            const ext = String(filename || '').split('.').pop().toLowerCase();
            const mime = String(mimeType || '').toLowerCase();
            let fileKind = 'attachment';
            if (mime === 'image/jpeg' || mime === 'image/png' || ['jpg', 'jpeg', 'png'].includes(ext)) {
                fileKind = 'image';
            } else if (mime === 'application/pdf' || ext === 'pdf') {
                fileKind = 'pdf';
            }
            const iconColor = fileKind === 'pdf' ? '#dc2626' : (fileKind === 'image' ? '#7c3aed' : '#64748b');
            const svg = createSvgElement('svg', {
                class: 'attachment-file-icon',
                'data-attachment-type': fileKind,
                width: '18',
                height: '18',
                viewBox: '0 0 24 24',
                fill: 'none',
                stroke: 'currentColor',
                'stroke-width': '1.7',
                'stroke-linecap': 'round',
                'stroke-linejoin': 'round',
                'aria-hidden': 'true',
                focusable: 'false',
            });
            svg.style.color = iconColor;
            svg.style.flexShrink = '0';
            if (fileKind === 'image') {
                svg.appendChild(createSvgElement('rect', { x: '3', y: '3', width: '18', height: '18', rx: '2' }));
                svg.appendChild(createSvgElement('circle', { cx: '8', cy: '8', r: '1.5' }));
                svg.appendChild(createSvgElement('path', { d: 'm21 15-5-5L5 21' }));
            } else if (fileKind === 'pdf') {
                svg.appendChild(createSvgElement('path', { d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 0v6h6' }));
                svg.appendChild(createSvgElement('path', { d: 'M9 18v-6h3a2 2 0 0 1 0 4H9' }));
            } else {
                svg.appendChild(createSvgElement('path', { d: 'm21 11-9 9a6 6 0 0 1-8.5-8.5l10-10a4 4 0 0 1 5.7 5.7l-10 10a2 2 0 0 1-2.8-2.8l9-9' }));
            }
            return svg;
        }

        function createDownloadIcon() {
            const svg = createSvgElement('svg', {
                width: '13',
                height: '13',
                fill: 'none',
                viewBox: '0 0 24 24',
                stroke: 'currentColor',
                'stroke-width': '2',
                'aria-hidden': 'true',
                focusable: 'false',
            });
            svg.appendChild(createSvgElement('path', {
                'stroke-linecap': 'round',
                'stroke-linejoin': 'round',
                d: 'M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4',
            }));
            return svg;
        }

        function buildUploadedRecord(item, file, data) {
            const idKey = String(item.id);
            const receipt = data?.receipts_by_record?.[idKey] || data?.receipt || null;
            const previewUrl = receipt?.preview_url || item.bankReceiptPreviewUrl || '';
            const downloadUrl = receipt?.download_url
                || item.bankReceiptDownloadUrl
                || (previewUrl ? `${previewUrl}${previewUrl.includes('?') ? '&' : '?'}download=1` : '');
            return {
                filename: receipt?.filename || file.name,
                mimeType: receipt?.mime_type || file.type || '',
                previewUrl,
                downloadUrl,
                audit: receipt?.audit || 'Uploaded by CNC team',
                transmittalRef: receipt?.transmittal_ref || item.transmittalRef || '',
            };
        }

        function renderSavedReceipt(item, uploaded) {
            if (!savedInfoEl) return;
            if (!uploaded || !uploaded.filename) {
                savedInfoEl.textContent = '';
                savedInfoEl.replaceChildren();
                savedInfoEl.hidden = true;
                return;
            }

            const csNo = item.csNo || `#${item.id}`;
            const row = document.createElement('div');
            row.className = 'rfp-registration-file-row';

            if (uploaded.previewUrl) {
                const previewLink = document.createElement('a');
                previewLink.className = 'rfp-registration-download lto-doc-preview-trigger';
                previewLink.href = uploaded.previewUrl;
                previewLink.setAttribute('href', uploaded.previewUrl);
                previewLink.dataset.previewUrl = uploaded.previewUrl;
                previewLink.dataset.downloadUrl = uploaded.downloadUrl || uploaded.previewUrl;
                previewLink.dataset.docTitle = 'Transmittal Receipt';
                previewLink.dataset.filename = uploaded.filename;
                previewLink.dataset.mime = uploaded.mimeType || '';
                previewLink.dataset.docVehicle = csNo ? `CS #${csNo}` : (uploaded.transmittalRef || '');
                previewLink.dataset.audit = uploaded.audit || 'Uploaded by CNC team';
                previewLink.dataset.loadingSkip = '';
                previewLink.setAttribute('aria-haspopup', 'dialog');
                previewLink.setAttribute('aria-controls', 'lto-document-viewer-modal');
                previewLink.title = `Click to view ${uploaded.filename} in modal`;

                const nameSpan = document.createElement('span');
                nameSpan.className = 'rfp-doc-filename-text';
                nameSpan.textContent = uploaded.filename;

                previewLink.append(
                    createEyeIcon(),
                    createAttachmentIcon(uploaded.filename, uploaded.mimeType),
                    nameSpan
                );
                row.appendChild(previewLink);

                if (uploaded.downloadUrl) {
                    const downloadLink = document.createElement('a');
                    downloadLink.className = 'rfp-direct-download-icon';
                    downloadLink.href = uploaded.downloadUrl;
                    downloadLink.setAttribute('href', uploaded.downloadUrl);
                    downloadLink.dataset.loadingSkip = '';
                    downloadLink.title = `Download ${uploaded.filename} directly`;
                    downloadLink.setAttribute('aria-label', `Download ${uploaded.filename} directly`);
                    downloadLink.appendChild(createDownloadIcon());
                    row.appendChild(downloadLink);
                }
            } else {
                const labelSpan = document.createElement('span');
                labelSpan.className = 'rfp-registration-filename';
                const nameSpan = document.createElement('span');
                nameSpan.textContent = uploaded.filename;
                labelSpan.append(
                    createAttachmentIcon(uploaded.filename, uploaded.mimeType),
                    nameSpan
                );
                row.appendChild(labelSpan);
            }

            savedInfoEl.textContent = '';
            savedInfoEl.replaceChildren(row);
            savedInfoEl.hidden = false;
        }

        function setBusy(busy) {
            uploading = busy;
            const activeItem = activeItems[activeIndex];
            const alreadyUploaded = activeItem ? uploadedFiles.has(String(activeItem.id)) : false;
            input.disabled = busy || alreadyUploaded;
            submitBtn.disabled = busy || alreadyUploaded;
            submitBtn.setAttribute('aria-disabled', String(busy || alreadyUploaded));
            submitBtn.textContent = busy ? 'Uploading…' : defaultSubmitText;
            if (undoBtn) {
                undoBtn.hidden = !alreadyUploaded;
                undoBtn.disabled = busy || !alreadyUploaded;
            }
            closeBtns.forEach(btn => { btn.disabled = busy; });
            modal.setAttribute('aria-busy', busy ? 'true' : 'false');
            renderTabs();
            updatePendingBar();
        }

        function showItem(index) {
            if (index < 0 || index >= activeItems.length) return;
            activeIndex = index;
            const item = activeItems[index];
            const idKey = String(item.id);
            const csNo = item.csNo || `#${idKey}`;
            const uploaded = uploadedFiles.get(idKey) || null;
            const isUploaded = Boolean(uploaded && uploaded.filename);

            if (subtitleEl) {
                subtitleEl.textContent = item.customer
                    ? `CS #${csNo} · ${item.customer}`
                    : `CS #${csNo}`;
            }
            if (metaEl) {
                const metaParts = [item.bank, item.transmittalRef].filter(Boolean);
                metaEl.textContent = metaParts.join(' · ');
                metaEl.hidden = metaParts.length === 0;
            }
            if (badgeEl) {
                badgeEl.textContent = isUploaded ? 'Uploaded' : 'Required';
                badgeEl.classList.toggle('is-uploaded', isUploaded);
            }
            renderSavedReceipt(item, isUploaded ? uploaded : null);
            if (dropLabel) {
                dropLabel.classList.toggle('has-document', isUploaded);
            }
            if (fileNameEl) {
                fileNameEl.textContent = isUploaded ? 'Document uploaded' : 'Drag and drop a document';
            }
            if (fileHintEl) {
                fileHintEl.textContent = isUploaded ? 'Upload locked' : 'or choose a file to upload';
            }

            form.reset();
            resetDrag();
            setStatus('');
            setError('');
            setBusy(false);

            if (!isUploaded) {
                const applyStagedFile = staged => {
                    if (!staged || uploadedFiles.has(idKey)) return;
                    const assigned = drafts?.assignFiles?.(input, [staged]) || (() => {
                        if (typeof DataTransfer !== 'function') return false;
                        try {
                            const transfer = new DataTransfer();
                            transfer.items.add(staged);
                            input.files = transfer.files;
                            return input.files?.length === 1;
                        } catch {
                            return false;
                        }
                    })();
                    if (!assigned && !stagedFiles.has(idKey)) return;
                    if (fileNameEl) fileNameEl.textContent = staged.name;
                    if (fileHintEl) fileHintEl.textContent = 'Ready to upload';
                    setStatus(`Selected: ${staged.name}`);
                };

                const existingStaged = stagedFiles.get(idKey);
                if (existingStaged) {
                    applyStagedFile(existingStaged);
                } else if (drafts?.load) {
                    void drafts.load(draftKeyFor(idKey)).then(draft => {
                        if (!draft?.file || !isOpen) return;
                        const current = activeItems[activeIndex];
                        if (!current || String(current.id) !== idKey || uploadedFiles.has(idKey)) return;
                        if (stagedFiles.has(idKey) || input.files?.length) return;
                        if (validateFile(draft.file)) {
                            void drafts.remove(draftKeyFor(idKey));
                            return;
                        }
                        stagedFiles.set(idKey, draft.file);
                        applyStagedFile(draft.file);
                        updatePendingBar();
                    });
                }
            }

            if (footerStatusEl) {
                if (activeItems.length > 0 && uploadedFiles.size >= activeItems.length) {
                    footerStatusEl.textContent = 'All selected vehicles confirmed. Closing this modal will refresh the table.';
                } else if (hasChanges) {
                    footerStatusEl.textContent = 'Changes saved. Closing this modal will refresh the table.';
                } else {
                    footerStatusEl.textContent = 'Upload the scanned Transmittal Receipt for this vehicle.';
                }
            }
        }

        function open({ url, items, trigger, onUploaded, onUndone }) {
            if (!Array.isArray(items) || items.length === 0) return;
            activeUrl = url || form.getAttribute('action') || '';
            activeItems = items;
            activeIndex = 0;
            uploadedFiles.clear();
            onItemUploaded = typeof onUploaded === 'function' ? onUploaded : null;
            onItemUndone = typeof onUndone === 'function' ? onUndone : null;
            hasChanges = false;
            isOpen = true;
            lastTrigger = trigger || document.activeElement;
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            if (document.body?.style) {
                document.body.style.overflow = 'hidden';
            }
            showItem(0);
            if (activeItems.length > 1 && drafts?.load) {
                void Promise.all(activeItems.map(async item => {
                    const idKey = String(item.id);
                    if (uploadedFiles.has(idKey) || stagedFiles.has(idKey)) return;
                    const draft = await drafts.load(draftKeyFor(idKey));
                    if (!draft?.file || !isOpen || uploadedFiles.has(idKey) || stagedFiles.has(idKey)) return;
                    if (validateFile(draft.file)) {
                        void drafts.remove?.(draftKeyFor(idKey));
                        return;
                    }
                    stagedFiles.set(idKey, draft.file);
                })).then(() => {
                    if (isOpen) updatePendingBar();
                });
            }
            input.focus();
        }

        function close() {
            if (uploading || !isOpen) return;
            isOpen = false;
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
            if (document.body?.style) {
                document.body.style.overflow = '';
            }
            resetDrag();
            setStatus('');
            setError('');
            updatePendingBar();
            if (hasChanges && typeof window !== 'undefined' && typeof window.location?.reload === 'function') {
                window.location.reload();
                return;
            }
            if (lastTrigger && typeof lastTrigger.focus === 'function') {
                lastTrigger.focus();
            }
        }

        prevBtn?.addEventListener('click', () => {
            if (!uploading && activeIndex > 0) showItem(activeIndex - 1);
        });
        nextBtn?.addEventListener('click', () => {
            if (!uploading && activeIndex < activeItems.length - 1) showItem(activeIndex + 1);
        });
        undoBtn?.addEventListener('click', async () => {
            const activeItem = activeItems[activeIndex];
            if (uploading || !activeItem || !uploadedFiles.has(String(activeItem.id))) return;

            setError('');
            setBusy(true);
            try {
                const response = await fetch(activeUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({
                        record_ids: [String(activeItem.id)],
                        completed: false,
                        confirmed: true,
                    }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || data?.completed !== false) {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to undo Transmittal Receipt. Please try again.');
                }

                const idKey = String(activeItem.id);
                uploadedFiles.delete(idKey);
                hasChanges = true;
                onItemUndone?.(idKey);
                showItem(activeIndex);
            } catch (error) {
                setError(error.message || 'Unable to undo Transmittal Receipt. Please try again.');
                setBusy(false);
            }
        });

        input.addEventListener('change', () => {
            setError('');
            const activeItem = activeItems[activeIndex];
            const idKey = activeItem ? String(activeItem.id) : '';
            const file = input.files?.[0];
            if (!file) {
                if (idKey) {
                    stagedFiles.delete(idKey);
                    void drafts?.remove?.(draftKeyFor(idKey));
                }
                setStatus('');
                if (fileNameEl) fileNameEl.textContent = 'Drag and drop a document';
                if (fileHintEl) fileHintEl.textContent = 'or choose a file to upload';
                updatePendingBar();
                return;
            }
            const err = validateFile(file);
            if (err) {
                if (idKey) {
                    stagedFiles.delete(idKey);
                    void drafts?.remove?.(draftKeyFor(idKey));
                }
                setStatus(err, true);
                updatePendingBar();
                return;
            }
            if (idKey) {
                stagedFiles.set(idKey, file);
                void drafts?.save?.(draftKeyFor(idKey), file);
            }
            if (fileNameEl) fileNameEl.textContent = file.name;
            if (fileHintEl) fileHintEl.textContent = 'Ready to upload';
            setStatus(`Selected: ${file.name}`);
            updatePendingBar();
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
            event.preventDefault();
            resetDrag();
            if (input.disabled) return;
            const files = event.dataTransfer?.files;
            if (!files?.length) return;
            if (files.length !== 1) {
                setStatus('Please drop one Transmittal Receipt file at a time.', true);
                return;
            }
            const err = validateFile(files[0]);
            if (err) {
                setStatus(err, true);
                return;
            }
            input.files = files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        form.addEventListener('submit', async event => {
            event.preventDefault();
            const activeItem = activeItems[activeIndex];
            if (uploading || !activeItem || uploadedFiles.has(String(activeItem.id))) return;

            const file = input.files?.[0] || stagedFiles.get(String(activeItem.id));
            const validationError = validateFile(file);
            if (validationError) {
                setError(validationError);
                input.focus();
                return;
            }

            setError('');
            setBusy(true);
            try {
                const body = new FormData();
                body.append('_method', 'PATCH');
                body.append('completed', '1');
                body.append('confirmed', '1');
                body.append('bank_receipt', file);
                body.append('record_ids[]', String(activeItem.id));

                const response = await fetch(activeUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body,
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || data?.completed !== true) {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to upload Transmittal Receipt. Please try again.');
                }

                const idKey = String(activeItem.id);
                uploadedFiles.set(idKey, buildUploadedRecord(activeItem, file, data));
                stagedFiles.delete(idKey);
                void drafts?.remove?.(draftKeyFor(idKey));
                hasChanges = true;
                onItemUploaded?.(idKey);

                if (activeItems.length === 1) {
                    showItem(activeIndex);
                    return;
                }

                let nextIndex = activeItems.findIndex((item, idx) => idx > activeIndex && !uploadedFiles.has(String(item.id)));
                if (nextIndex === -1) {
                    nextIndex = activeItems.findIndex((item, idx) => idx !== activeIndex && !uploadedFiles.has(String(item.id)));
                }
                if (nextIndex !== -1) {
                    showItem(nextIndex);
                } else {
                    showItem(activeIndex);
                }
            } catch (error) {
                setError(error.message || 'Unable to upload Transmittal Receipt. Please try again.');
                setBusy(false);
            }
        });

        clearAllBtn?.addEventListener('click', async () => {
            if (uploading) return;
            const itemsToClear = getStagedUploadItems();
            if (!itemsToClear.length) return;
            if (globalThis.window?.GLSDialog?.confirm) {
                const confirmed = await globalThis.window.GLSDialog.confirm(
                    'Are you sure you want to clear all staged Transmittal Receipts?',
                    { title: 'Clear staged receipts', confirmText: 'Clear receipts', tone: 'danger' }
                );
                if (!confirmed) return;
            }
            await Promise.all(itemsToClear.map(async item => {
                const idKey = String(item.id);
                stagedFiles.delete(idKey);
                if (drafts?.remove) {
                    await drafts.remove(draftKeyFor(idKey));
                }
            }));
            showItem(activeIndex);
        });

        saveAllBtn?.addEventListener('click', async () => {
            if (uploading) return;
            const itemsToUpload = getStagedUploadItems();
            if (!itemsToUpload.length) return;

            const total = itemsToUpload.length;
            if (globalThis.window?.GLSDialog?.confirm) {
                const confirmed = await globalThis.window.GLSDialog.confirm(
                    `Save all ${total} staged Transmittal Receipt${total > 1 ? 's' : ''}?`,
                    { title: 'Save all receipts', confirmText: 'Save all' }
                );
                if (!confirmed) return;
            }

            setError('');
            setBusy(true);
            let successCount = 0;
            const failures = [];

            try {
                for (let idx = 0; idx < itemsToUpload.length; idx++) {
                    const item = itemsToUpload[idx];
                    const idKey = String(item.id);
                    const file = stagedFiles.get(idKey);
                    if (!file) continue;

                    saveAllBtn.textContent = `Saving (${idx + 1}/${total})...`;
                    try {
                        const body = new FormData();
                        body.append('_method', 'PATCH');
                        body.append('completed', '1');
                        body.append('confirmed', '1');
                        body.append('bank_receipt', file);
                        body.append('record_ids[]', idKey);

                        const response = await fetch(activeUrl, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                            body,
                        });
                        const data = await response.json().catch(() => null);
                        if (!response.ok || data?.completed !== true) {
                            throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || 'Unable to upload Transmittal Receipt. Please try again.');
                        }

                        uploadedFiles.set(idKey, buildUploadedRecord(item, file, data));
                        stagedFiles.delete(idKey);
                        void drafts?.remove?.(draftKeyFor(idKey));
                        hasChanges = true;
                        successCount++;
                        onItemUploaded?.(idKey);
                    } catch (err) {
                        failures.push({
                            item,
                            message: err?.message || 'Unable to upload Transmittal Receipt. Please try again.',
                        });
                    }
                }
            } finally {
                saveAllBtn.innerHTML = 'Save all (<span data-bank-receipt-pending-count>0</span>)';
                setBusy(false);
            }

            if (failures.length > 0) {
                const firstFailure = failures[0];
                const failedIdx = activeItems.findIndex(item => String(item.id) === String(firstFailure.item.id));
                showItem(failedIdx !== -1 ? failedIdx : activeIndex);
                setError(firstFailure.message);
                if (globalThis.window?.GLSDialog?.alert) {
                    const summary = successCount > 0
                        ? `${successCount} receipt${successCount > 1 ? 's' : ''} uploaded, ${failures.length} failed. Please review the highlighted error and try again.`
                        : `${failures.length} upload${failures.length > 1 ? 's' : ''} failed. Please review the highlighted error and try again.`;
                    await globalThis.window.GLSDialog.alert(summary, {
                        title: 'Some uploads failed',
                        tone: 'warning',
                    });
                }
                return;
            }

            const nextUnuploadedIdx = activeItems.findIndex(item => !uploadedFiles.has(String(item.id)));
            showItem(nextUnuploadedIdx !== -1 ? nextUnuploadedIdx : activeIndex);
            globalThis.window?.GLSViewSnap?.snap?.(switcher || tabsContainer, { block: 'nearest' });
        });

        closeBtns.forEach(btn => btn.addEventListener('click', close));
        modal.addEventListener('click', event => {
            if (event.target === modal) close();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && isOpen) {
                if (event.defaultPrevented || document.querySelector?.('.document-viewer.open')) return;
                close();
            }
        });

        return { open, close };
    }

    function initBankTransmittalSelection(root, receiptModal) {
        const action = root.querySelector('[data-bank-transmittal-batch-url]');
        if (!action) return;

        const boxes = [...root.querySelectorAll('[data-bank-transmittal-unit-box]')];
        const selectAll = root.querySelector('[data-bank-transmittal-select-all]');
        const count = action.querySelector('[data-bank-transmittal-selected-count]');
        const message = root.querySelector('[data-transmittal-message]');
        const completed = action.dataset.bankTransmittalCompleted === 'true';
        const isPendingTransit = root.dataset.transmittalStatus === 'pending_transit';
        const title = completed ? 'Confirm Transmittal' : 'Undo Transmittal';
        const saveError = 'Unable to update the selected Transmittals. Please try again.';
        let pending = false;

        function setUploadedRowHidden(box, hidden) {
            if (!isPendingTransit) return;
            const row = box?.closest?.('tr');
            if (row) row.hidden = hidden;
        }

        function render() {
            const selectableBoxes = boxes.filter(box => !box.disabled);
            const selectedCount = selectableBoxes.filter(box => box.checked).length;
            action.disabled = pending || selectedCount === 0;
            count.textContent = selectedCount ? ` (${selectedCount})` : '';
            selectAll.disabled = pending || selectableBoxes.length === 0;
            selectAll.checked = selectableBoxes.length > 0 && selectedCount === selectableBoxes.length;
            selectAll.indeterminate = selectedCount > 0 && !selectAll.checked;
            boxes.forEach(box => {
                if (pending) box.disabled = true;
                box.closest('tr')?.classList.toggle('rfp-selected-row', !box.disabled && box.checked);
            });
        }

        boxes.forEach(box => box.addEventListener('change', render));
        selectAll.addEventListener('change', () => {
            boxes.forEach(box => { box.checked = !box.disabled && selectAll.checked; });
            render();
        });

        action.addEventListener('click', async () => {
            const selectedBoxes = boxes.filter(box => !box.disabled && box.checked);
            const recordIds = selectedBoxes.map(box => box.value);
            if (pending || recordIds.length === 0) return;

            if (completed && receiptModal) {
                message.hidden = true;
                receiptModal.open({
                    url: action.dataset.bankTransmittalBatchUrl,
                    items: selectedBoxes.map(box => ({
                        id: box.value,
                        csNo: box.dataset.csNo || '',
                        customer: box.dataset.customer || '',
                        bank: box.dataset.bank || '',
                        transmittalRef: box.dataset.transmittalRef || '',
                        bankReceiptPreviewUrl: box.dataset.bankReceiptPreviewUrl || '',
                        bankReceiptDownloadUrl: box.dataset.bankReceiptDownloadUrl || '',
                    })),
                    trigger: action,
                    onUploaded: recordId => {
                        const box = boxes.find(b => String(b.value) === String(recordId));
                        if (box) {
                            box.disabled = true;
                            box.checked = false;
                            setUploadedRowHidden(box, true);
                            render();
                        }
                    },
                    onUndone: recordId => {
                        const box = boxes.find(b => String(b.value) === String(recordId));
                        if (box) {
                            box.disabled = false;
                            box.checked = true;
                            setUploadedRowHidden(box, false);
                            render();
                        }
                    },
                });
                return;
            }

            pending = true;
            render();
            message.hidden = true;
            try {
                const summary = `${title} for ${recordIds.length} selected ${recordIds.length === 1 ? 'vehicle' : 'vehicles'}?`;
                const proceed = window.GLSDialog?.confirm
                    ? await window.GLSDialog.confirm(summary, {
                        title,
                        confirmText: completed ? 'Confirm' : 'Undo',
                        cancelText: 'Cancel',
                    })
                    : window.confirm(summary);
                if (!proceed) return;

                const response = await fetch(action.dataset.bankTransmittalBatchUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ record_ids: recordIds, completed, confirmed: true }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || data?.completed !== completed) {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || saveError);
                }

                window.location.reload();
            } catch (error) {
                message.textContent = error.message || saveError;
                message.classList.add('transmittal-index-error');
                message.hidden = false;
            } finally {
                pending = false;
                render();
            }
        });
        render();
    }

    function initDealerReceiptSelection(root) {
        const controls = root.querySelector('[data-dealer-receipt-controls]');
        if (!controls) return;

        const openBtn = controls.querySelector('[data-dealer-receipt-open]');
        const countEl = openBtn?.querySelector('[data-dealer-receipt-selected-count]');
        const selectAll = root.querySelector('[data-dealer-receipt-select-all]');
        const boxes = [...root.querySelectorAll('[data-dealer-receipt-unit-box]')];

        function render() {
            const selectableBoxes = boxes.filter(box => !box.disabled);
            const selectedCount = selectableBoxes.filter(box => box.checked).length;
            if (openBtn) {
                openBtn.disabled = selectedCount === 0;
            }
            if (countEl) {
                countEl.textContent = selectedCount > 0 ? ` (${selectedCount})` : '';
            }
            if (selectAll) {
                selectAll.disabled = selectableBoxes.length === 0;
                selectAll.checked = selectableBoxes.length > 0 && selectedCount === selectableBoxes.length;
                selectAll.indeterminate = selectedCount > 0 && !selectAll.checked;
            }
            boxes.forEach(box => {
                box.closest('tr')?.classList.toggle('rfp-selected-row', !box.disabled && box.checked);
            });
        }

        boxes.forEach(box => box.addEventListener('change', render));
        selectAll?.addEventListener('change', () => {
            boxes.forEach(box => { box.checked = !box.disabled && selectAll.checked; });
            render();
        });

        const modal = document.getElementById('dealer-receipt-confirm-modal');
        const frame = modal?.querySelector('[data-dealer-receipt-frame]');
        const subtitle = modal?.querySelector('[data-dealer-receipt-subtitle]');
        const switcher = modal?.querySelector('[data-dealer-receipt-switcher]');
        const tabsContainer = modal?.querySelector('[data-dealer-receipt-tabs]');
        const counter = modal?.querySelector('[data-dealer-receipt-counter]');
        const prevBtn = modal?.querySelector('[data-dealer-receipt-prev]');
        const nextBtn = modal?.querySelector('[data-dealer-receipt-next]');
        const loading = modal?.querySelector('[data-dealer-receipt-loading]');
        const statusEl = modal?.querySelector('[data-dealer-receipt-status]');
        const fullLink = modal?.querySelector('[data-dealer-receipt-full-link]');
        const closeBtns = modal ? [...modal.querySelectorAll('[data-dealer-receipt-close]')] : [];

        let activeItems = [];
        let activeIndex = 0;
        const updatedIds = new Set();
        const completedIds = new Set();
        let hasChanges = false;
        let lastFocused = null;
        let isOpen = false;

        function renderTabs() {
            if (!switcher || !tabsContainer) return;
            const multiple = activeItems.length > 1;
            switcher.hidden = !multiple;
            if (!multiple) {
                tabsContainer.replaceChildren();
                if (counter) counter.textContent = '';
                return;
            }
            const tabButtons = activeItems.map((item, idx) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'dealer-receipt-confirm-tab';
                btn.setAttribute('role', 'tab');
                btn.setAttribute('aria-selected', String(idx === activeIndex));
                btn.dataset.dealerReceiptTabIndex = String(idx);
                if (idx === activeIndex) btn.classList.add('is-active');
                const saved = updatedIds.has(item.id);
                if (saved) btn.classList.add('is-updated');
                btn.textContent = saved ? `✓ ${item.csNo}` : item.csNo;
                btn.title = item.customer ? `${item.csNo} — ${item.customer}` : item.csNo;
                btn.addEventListener('click', () => {
                    if (idx !== activeIndex) showItem(idx);
                });
                return btn;
            });
            tabsContainer.replaceChildren(...tabButtons);
            if (counter) counter.textContent = `${activeIndex + 1} / ${activeItems.length}`;
            if (prevBtn) prevBtn.disabled = activeIndex <= 0;
            if (nextBtn) nextBtn.disabled = activeIndex >= activeItems.length - 1;
        }

        function showItem(index) {
            if (!modal || !frame || index < 0 || index >= activeItems.length) return;
            activeIndex = index;
            const item = activeItems[index];
            if (subtitle) {
                subtitle.textContent = item.customer
                    ? `CS #${item.csNo} · ${item.customer}`
                    : `CS #${item.csNo}`;
            }
            if (fullLink) {
                if (item.fullUrl) {
                    fullLink.setAttribute('href', item.fullUrl);
                    fullLink.hidden = false;
                } else {
                    fullLink.hidden = true;
                }
            }
            if (loading) loading.hidden = false;
            if (statusEl) {
                statusEl.textContent = `Loading CS #${item.csNo}…`;
            }
            frame.setAttribute('src', item.modalUrl);
            renderTabs();
        }

        function openModal(items) {
            if (!modal || !frame || items.length === 0) return;
            activeItems = items;
            activeIndex = 0;
            updatedIds.clear();
            completedIds.clear();
            hasChanges = false;
            lastFocused = document.activeElement;
            isOpen = true;
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            if (document.body?.style) {
                document.body.style.overflow = 'hidden';
            }
            showItem(0);
            if (typeof closeBtns[0]?.focus === 'function') {
                closeBtns[0].focus();
            }
        }

        function closeModal() {
            if (!modal || !isOpen) return;
            isOpen = false;
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
            if (document.body?.style) {
                document.body.style.overflow = '';
            }
            if (frame) {
                frame.setAttribute('src', 'about:blank');
            }
            if (loading) loading.hidden = true;
            if (hasChanges && typeof window !== 'undefined' && typeof window.location?.reload === 'function') {
                window.location.reload();
                return;
            }
            if (typeof lastFocused?.focus === 'function') {
                lastFocused.focus();
            }
        }

        openBtn?.addEventListener('click', () => {
            const selected = boxes
                .filter(box => !box.disabled && box.checked && box.dataset.modalUrl)
                .map(box => ({
                    id: String(box.value),
                    csNo: (box.dataset.csNo || String(box.value)).trim(),
                    customer: (box.dataset.customer || '').trim(),
                    modalUrl: box.dataset.modalUrl,
                    fullUrl: box.dataset.fullUrl || '',
                }));
            if (selected.length === 0) return;
            openModal(selected);
        });

        prevBtn?.addEventListener('click', () => {
            if (activeIndex > 0) showItem(activeIndex - 1);
        });
        nextBtn?.addEventListener('click', () => {
            if (activeIndex < activeItems.length - 1) showItem(activeIndex + 1);
        });
        closeBtns.forEach(btn => btn.addEventListener('click', closeModal));
        modal?.addEventListener('click', event => {
            if (event.target === modal) closeModal();
        });
        frame?.addEventListener('load', () => {
            if (!isOpen) return;
            if (loading) loading.hidden = true;
            if (statusEl) {
                statusEl.textContent = hasChanges
                    ? 'Changes saved. Closing this modal will refresh the table.'
                    : 'Review and confirm received items for this vehicle.';
            }
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && isOpen) {
                event.preventDefault();
                closeModal();
            }
        });
        if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
            window.addEventListener('message', event => {
                if (!isOpen) return;
                if (window.location?.origin && event.origin && event.origin !== window.location.origin) {
                    return;
                }
                const payload = event.data;
                if (!payload || payload.type !== 'gls:dealer-receipt-updated') return;
                hasChanges = true;
                let savedCurrent = false;
                if (payload.recordId !== undefined && payload.recordId !== null) {
                    const recordId = String(payload.recordId);
                    const hasRemainingStages = payload.allStagesSaved === false;
                    const isSaved = !hasRemainingStages && (payload.receiptSaved === true || payload.receiptComplete === true);
                    if (isSaved) {
                        updatedIds.add(recordId);
                        completedIds.add(recordId);
                    } else if (hasRemainingStages || payload.receiptComplete === false) {
                        completedIds.delete(recordId);
                    } else {
                        updatedIds.add(recordId);
                    }
                    const box = boxes.find(box => box.value === recordId);
                    if (box && typeof payload.receiptComplete === 'boolean') {
                        box.disabled = payload.receiptComplete;
                        if (box.disabled) box.checked = false;
                        render();
                    }
                    savedCurrent = isSaved && activeItems[activeIndex]?.id === recordId;
                }
                renderTabs();
                if (savedCurrent && activeItems.length > 1) {
                    let nextIndex = activeItems.findIndex((item, idx) => idx > activeIndex && !completedIds.has(item.id));
                    if (nextIndex === -1) {
                        nextIndex = activeItems.findIndex((item, idx) => idx !== activeIndex && !completedIds.has(item.id));
                    }
                    if (nextIndex !== -1) {
                        showItem(nextIndex);
                        return;
                    }
                }
                if (statusEl) {
                    statusEl.textContent = 'Changes saved. Closing this modal will refresh the table.';
                }
            });
        }

        render();
    }

    function initForTransmittalActions(root) {
        const boxes = [...root.querySelectorAll('[data-transmittal-unit-box]')];
        const selectAll = root.querySelector('[data-transmittal-select-all]');
        const actionLinks = [...root.querySelectorAll('[data-transmittal-prepare-action]')];
        const groupControls = root.querySelector('[data-transmittal-group-controls]');
        const groupDestination = root.querySelector('[data-transmittal-group-destination]');
        const groupPrepare = root.querySelector('[data-transmittal-group-prepare]');
        const groupPrepareLabel = root.querySelector('[data-transmittal-group-prepare-label]');
        const groupSelectedCount = root.querySelector('[data-transmittal-selected-count]');

        const validTypes = ['cash', 'financing', 'physical_plate', 'original_cr', 'or_cr', 'follow_up_dual', 'transferred'];
        const mixedWarning = 'Cash and Financing vehicles require separate transmittal forms. Select vehicles of one payment type only.';
        const mixedTransferredWarning = 'Other LTO Dept. vehicles require a separate form from Dealer or CNC transmittals.';
        const mixedTransferOriginWarning = 'Select transferred vehicles from the same origin area.';
        const mixedStageWarning = 'Initial Step 1 vehicles and follow-up transmittal vehicles require separate transmittal forms.';
        const mixedPlateWarning = 'Physical Plate transmittal vehicles require their own TRANSMITTAL - Physical Plate form. Select Physical Plate vehicles separately from Cash or Financing vehicles.';
        const missingTypeWarning = 'Every selected vehicle must have a Cash, Financing, or Physical Plate transmittal type.';
        const mixedDestinationWarning = 'Follow-up transmittals must keep the original Dealer or CNC destination. Select vehicles with the same original destination.';
        const selectOneWarning = 'Select at least one vehicle to create a transmittal.';
        const chooseDestinationWarning = 'Choose Dealer or CNC before proceeding with a transmittal.';
        const dealerOnlyWarning = 'Dealer only: vehicles with no outstanding balance can only be transmitted to Dealer. Choose Dealer to proceed.';
        const cncOnlyWarning = 'CNC only: vehicles with complete OR, CR Photocopy, CR Original Copy, and Physical Plate and an outstanding balance must be transmitted to CNC since the CR Original Copy should be given to the bank. Choose CNC to proceed.';
        const cncRequiresOriginalCrWarning = 'CR Original Copy must be confirmed to proceed with CNC transmittal, since CNC requires the CR Original.';
        const mixedCompleteDestinationWarning = 'Dealer-only vehicles (no outstanding balance) and CNC-only vehicles cannot be combined on the same transmittal form.';
        const mixedMissingOriginalCrWarning = 'Vehicles without a confirmed CR Original Copy cannot be combined with CNC-only vehicles. Please confirm CR Original first to proceed with CNC transmittal, or transmit them separately.';

        const userId = root.dataset.userId || '';
        const selectionStorageKey = userId
            ? `gls:customer-transmittal-selection:${userId}`
            : 'gls:customer-transmittal-selection';
        const isAutoFilterControl = groupDestination?.dataset.autoFilter === 'true';
        const selectedTransmittalSelectAllParam = 'transmittal_select_all';
        const pageDestination = groupDestination ? groupDestination.value : '';
        const canPersistSelection = Boolean(groupControls && groupPrepare && isAutoFilterControl);
        let activeBucketKey = ['cash', 'financing', 'transferred'].includes(pageDestination) ? pageDestination : '';
        let storedSelection = { buckets: { cash: {}, financing: {}, transferred: {} }, lastDestination: '' };

        function boxToSnapshot(box) {
            return {
                value: String(box.value),
                dataset: {
                    transmittalStage: box.dataset.transmittalStage || '',
                    transmittalType: box.dataset.transmittalType || '',
                    transmittalDestination: box.dataset.transmittalDestination || '',
                    transferOriginArea: box.dataset.transferOriginArea || '',
                    allowsDealerInitial: box.dataset.allowsDealerInitial || '',
                    allowsCncIndependent: box.dataset.allowsCncIndependent || '',
                    readyFollowUps: box.dataset.readyFollowUps || '',
                    hasOutstanding: box.dataset.hasOutstanding || '',
                    hasOriginalCr: box.dataset.hasOriginalCr || '',
                    hasPhysicalPlate: box.dataset.hasPhysicalPlate || '',
                    csNo: box.dataset.csNo || '',
                    customer: box.dataset.customer || '',
                },
            };
        }

        function readStoredSelection() {
            const empty = { buckets: { cash: {}, financing: {}, transferred: {} }, lastDestination: '' };
            if (!canPersistSelection) return empty;
            try {
                const raw = window?.sessionStorage?.getItem(selectionStorageKey);
                if (!raw) return empty;
                const parsed = JSON.parse(raw);
                const buckets = { cash: {}, financing: {}, transferred: {} };
                ['cash', 'financing', 'transferred'].forEach(dest => {
                    const entries = parsed?.buckets?.[dest];
                    if (entries && typeof entries === 'object') {
                        Object.entries(entries).forEach(([id, item]) => {
                            if (item && item.value && item.dataset && typeof item.dataset === 'object') {
                                buckets[dest][String(id)] = item;
                            }
                        });
                    }
                });
                const lastDestination = ['cash', 'financing', 'transferred'].includes(parsed?.lastDestination)
                    ? parsed.lastDestination
                    : '';
                return { buckets, lastDestination };
            } catch {
                return empty;
            }
        }

        function writeStoredSelection() {
            if (!canPersistSelection) return;
            try {
                const hasAny = ['cash', 'financing', 'transferred'].some(dest => Object.keys(storedSelection.buckets[dest] || {}).length > 0);
                if (!hasAny) {
                    window?.sessionStorage?.removeItem(selectionStorageKey);
                    return;
                }
                window?.sessionStorage?.setItem(selectionStorageKey, JSON.stringify(storedSelection));
            } catch {
                // Ignore storage quota / privacy mode errors.
            }
        }

        function preferredDestinationForSelection(items) {
            if (!items || items.length === 0) return '';
            if (items.every(isTransferredBox)) {
                return 'transferred';
            }
            if (items.every(isDocumentFollowUp)) {
                const hasDealer = items.every(allowsDealer);
                const hasCnc = items.every(allowsCnc);
                if (hasCnc && !hasDealer) return 'financing';
                if (hasDealer && !hasCnc) return 'cash';
                if (hasDealer && hasCnc) {
                    return groupDestination?.value === 'financing' ? 'financing' : 'cash';
                }
                return '';
            }
            if (items.every(isLegacyPlateFollowUp)) {
                return items[0].dataset.transmittalDestination === 'financing' ? 'financing' : 'cash';
            }
            const canDealer = items.every(allowsDealer);
            const canCnc = items.every(allowsCnc);
            if (canDealer && !canCnc) return 'cash';
            if (canCnc && !canDealer) return 'financing';
            if (canDealer && canCnc) {
                return groupDestination?.value === 'financing' ? 'financing' : 'cash';
            }
            return '';
        }

        function resolveActiveBucketKey() {
            if (['cash', 'financing', 'transferred'].includes(pageDestination)) {
                return pageDestination;
            }
            return '';
        }

        function getOffPageSelectedItems() {
            if (!canPersistSelection) return [];
            const key = resolveActiveBucketKey();
            if (!key) return [];
            const visibleIds = new Set(boxes.map(box => String(box.value)));
            return Object.values(storedSelection.buckets[key] || {}).filter(item => !visibleIds.has(String(item.value)));
        }

        function getAllSelectedItems() {
            const visibleChecked = boxes.filter(box => box.checked);
            if (!canPersistSelection) return visibleChecked;
            return [...getOffPageSelectedItems(), ...visibleChecked];
        }

        function persistCurrentSelection(targetDest = '') {
            if (!canPersistSelection) return;
            const visibleChecked = boxes.filter(box => box.checked);
            const visibleIds = new Set(boxes.map(box => String(box.value)));
            const resolvedDest = targetDest
                || preferredDestinationForSelection(getAllSelectedItems())
                || resolveActiveBucketKey();

            if (!resolvedDest) {
                writeStoredSelection();
                return;
            }

            const bucket = { ...(storedSelection.buckets[resolvedDest] || {}) };
            visibleIds.forEach(id => { delete bucket[id]; });
            visibleChecked.forEach(box => {
                bucket[String(box.value)] = boxToSnapshot(box);
            });
            storedSelection.buckets[resolvedDest] = bucket;

            if (Object.keys(bucket).length > 0) {
                activeBucketKey = resolvedDest;
                storedSelection.lastDestination = resolvedDest;
            } else {
                const fallback = ['cash', 'financing', 'transferred'].find(
                    dest => dest !== resolvedDest && Object.keys(storedSelection.buckets[dest] || {}).length > 0
                ) || '';
                storedSelection.lastDestination = fallback;
                if (pageDestination === '') {
                    activeBucketKey = '';
                }
            }
            writeStoredSelection();
        }

        function restorePersistedSelection() {
            if (!canPersistSelection) return;
            storedSelection = readStoredSelection();

            const boxById = new Map(boxes.map(box => [String(box.value), box]));
            const nonSelectableIds = new Set(
                [...root.querySelectorAll('tr[data-row-kind="unit"][data-record-id]')]
                    .map(row => String(row.dataset.recordId || ''))
                    .filter(id => id && !boxById.has(id))
            );

            ['cash', 'financing', 'transferred'].forEach(dest => {
                const bucket = storedSelection.buckets[dest];
                Object.keys(bucket).forEach(id => {
                    if (nonSelectableIds.has(id)) {
                        delete bucket[id];
                        return;
                    }
                    const liveBox = boxById.get(id);
                    if (liveBox) {
                        const liveDest = preferredDestinationForSelection([liveBox]);
                        if (liveDest && liveDest !== dest && !(allowsDealer(liveBox) && allowsCnc(liveBox))) {
                            delete bucket[id];
                            return;
                        }
                        bucket[id] = boxToSnapshot(liveBox);
                    }
                });
            });

            activeBucketKey = resolveActiveBucketKey();
            if (activeBucketKey) {
                const activeBucket = storedSelection.buckets[activeBucketKey] || {};
                boxes.forEach(box => {
                    if (Object.prototype.hasOwnProperty.call(activeBucket, String(box.value))) {
                        box.checked = true;
                    }
                });
            }
            writeStoredSelection();
        }

        function navigateWithDestinationFilter(destValue, selectAllFlag = false) {
            if (typeof window === 'undefined' || !window.location?.href) return false;
            const url = new URL(window.location.href);
            if (destValue) {
                url.searchParams.set('type', destValue);
            } else {
                url.searchParams.delete('type');
            }
            url.searchParams.delete('page');
            url.searchParams.delete(selectedTransmittalSelectAllParam);
            if (selectAllFlag && destValue) {
                url.searchParams.set(selectedTransmittalSelectAllParam, '1');
            }
            const nextHref = url.toString();
            if (nextHref === window.location.href) return false;
            window.location.href = nextHref;
            return true;
        }

        function setSelectValue(select, value) {
            if (!select) return;
            const options = [...select.querySelectorAll('option')];
            options.forEach(opt => {
                if (opt.value !== value) {
                    opt.selected = false;
                    opt.removeAttribute('selected');
                }
            });
            options.forEach(opt => {
                if (opt.value === value) {
                    opt.selected = true;
                    opt.setAttribute('selected', '');
                }
            });
            try { select.value = value; } catch {}
        }

        function isInitialType(type) {
            return type === 'cash' || type === 'financing';
        }

        function isTransferredBox(box) {
            return box?.dataset?.transmittalType === 'transferred';
        }

        function parseFollowUps(box) {
            const raw = box?.dataset?.readyFollowUps;
            if (!raw) return null;
            try {
                const parsed = JSON.parse(raw);
                const entries = Object.values(parsed || {}).filter(item => item && item.type);
                return entries.length > 0 ? entries : null;
            } catch {
                return null;
            }
        }

        function isDocumentFollowUp(box) {
            return parseFollowUps(box) !== null;
        }

        function isLegacyPlateFollowUp(box) {
            return !isDocumentFollowUp(box) && box?.dataset?.transmittalType === 'physical_plate';
        }

        function isFollowUpBox(box) {
            return isDocumentFollowUp(box) || isLegacyPlateFollowUp(box);
        }

        function hasOutstandingBalance(box) {
            if (box.dataset.hasOutstanding === 'true') return true;
            if (box.dataset.hasOutstanding === 'false') return false;
            return box.dataset.transmittalType === 'financing';
        }

        function planSignature(plan) {
            return `${plan.type}|${plan.step}|${plan.destination}|${(plan.documents || []).join(',')}`;
        }

        function sharedFollowUpPlans(selectedBoxes) {
            if (selectedBoxes.length === 0) return [];
            const lists = selectedBoxes.map(parseFollowUps);
            if (lists.some(list => !list)) return [];
            let shared = lists[0];
            for (let i = 1; i < lists.length; i++) {
                const sigs = new Set(lists[i].map(planSignature));
                shared = shared.filter(plan => sigs.has(planSignature(plan)));
            }
            return shared;
        }

        function missingOriginalCrForCnc(box) {
            return !isFollowUpBox(box) && box.dataset.hasOriginalCr === 'false';
        }

        function allowsDealer(box) {
            if (box.dataset.allowsDealerInitial === 'true') return true;
            if (isDocumentFollowUp(box)) {
                return (parseFollowUps(box) || []).some(plan => plan.destination === 'dealer');
            }
            if (box.dataset.allowsDealerInitial === 'false') return false;
            return true;
        }

        function allowsCnc(box) {
            if (box.dataset.allowsCncIndependent === 'true') return true;
            if (isDocumentFollowUp(box)) {
                return (parseFollowUps(box) || []).some(plan => plan.destination === 'cnc');
            }
            if (isLegacyPlateFollowUp(box)) return true;
            if (missingOriginalCrForCnc(box)) return false;
            return box.dataset.hasOutstanding !== 'false';
        }

        function isCncFilterActive() {
            return groupDestination?.value === 'financing';
        }

        function sameGroup(first, second) {
            if (isCncFilterActive()) {
                return allowsCnc(first) && allowsCnc(second);
            }
            if (isTransferredBox(first) || isTransferredBox(second)) {
                return isTransferredBox(first) && isTransferredBox(second)
                    && (first.dataset.transferOriginArea || '') === (second.dataset.transferOriginArea || '');
            }
            if (isFollowUpBox(first) !== isFollowUpBox(second)) {
                return false;
            }
            if (isDocumentFollowUp(first) || isDocumentFollowUp(second)) {
                return isDocumentFollowUp(first) && isDocumentFollowUp(second)
                    && ((allowsDealer(first) && allowsDealer(second)) || (allowsCnc(first) && allowsCnc(second)));
            }
            if (isLegacyPlateFollowUp(first) || isLegacyPlateFollowUp(second)) {
                return isLegacyPlateFollowUp(first) && isLegacyPlateFollowUp(second)
                    && first.dataset.transmittalDestination === second.dataset.transmittalDestination;
            }
            if (groupControls) {
                return isInitialType(first.dataset.transmittalType)
                    && isInitialType(second.dataset.transmittalType)
                    && allowsDealer(first)
                    && allowsDealer(second);
            }

            return first.dataset.transmittalType === second.dataset.transmittalType;
        }

        function showSelectionWarning(message) {
            void window.GLSDialog.alert(message, { title: 'Transmittal Selection', tone: 'warning' });
        }

        function mixedTypeWarning(types) {
            return types.includes('physical_plate') ? mixedPlateWarning : mixedWarning;
        }

        function selectionValidation(checked) {
            if (checked.length === 0) return '';
            if (checked.some(box => !validTypes.includes(box.dataset.transmittalType))) return missingTypeWarning;

            // Independent CNC: any financing vehicles with Original CR ready can be combined regardless of Dealer step.
            if (isCncFilterActive() && checked.every(allowsCnc)) {
                return '';
            }

            if (checked.some(isTransferredBox)) {
                if (!checked.every(isTransferredBox)) return mixedTransferredWarning;
                const origins = [...new Set(checked.map(box => box.dataset.transferOriginArea || '').filter(Boolean))];
                if (origins.length > 1) return mixedTransferOriginWarning;
                return '';
            }

            const hasDocFollowUp = checked.some(isDocumentFollowUp);
            const hasLegacyPlate = checked.some(isLegacyPlateFollowUp);
            const hasInitial = checked.some(box => !isFollowUpBox(box));

            if (hasLegacyPlate && (hasInitial || hasDocFollowUp)) return mixedPlateWarning;
            if (hasDocFollowUp && hasInitial) {
                if (groupDestination?.value !== 'cash' && checked.every(allowsCnc)) {
                    return '';
                }
                return mixedStageWarning;
            }

            if (hasDocFollowUp) {
                const canChooseDealer = checked.every(allowsDealer);
                const canChooseCnc = checked.every(allowsCnc);
                if (!canChooseDealer && !canChooseCnc) {
                    return mixedCompleteDestinationWarning;
                }
                return '';
            }

            if (hasLegacyPlate) {
                return checked.some(box => !sameGroup(checked[0], box)) ? mixedDestinationWarning : '';
            }

            const types = [...new Set(checked.map(box => box.dataset.transmittalType).filter(Boolean))];
            if (!groupControls && types.length > 1) return mixedTypeWarning(types);
            if (groupControls) {
                const canChooseDealer = checked.every(allowsDealer);
                const canChooseCnc = checked.every(allowsCnc);
                if (!canChooseDealer && !canChooseCnc) {
                    return checked.some(missingOriginalCrForCnc)
                        ? mixedMissingOriginalCrWarning
                        : mixedCompleteDestinationWarning;
                }
            }
            return '';
        }

        function buildPreviewUrl(baseUrl, recordIds, type = null) {
            const url = new URL(baseUrl, window.location.origin);
            url.searchParams.delete('record_ids[]');
            url.searchParams.delete('type');
            recordIds.forEach(id => url.searchParams.append('record_ids[]', String(id)));
            if (type) {
                url.searchParams.set('type', type);
            }
            return url.toString();
        }

        function availableBoxesForSelectAll(checked) {
            const preferred = groupDestination?.value === 'financing'
                ? 'financing'
                : (groupDestination?.value === 'transferred' ? 'transferred' : 'cash');
            if (groupControls && preferred === 'transferred') {
                const activeTransferred = checked.find(isTransferredBox) || boxes.find(isTransferredBox);
                return activeTransferred ? boxes.filter(box => sameGroup(activeTransferred, box)) : [];
            }
            if (groupControls && preferred === 'financing') {
                return boxes.filter(box => validTypes.includes(box.dataset.transmittalType) && allowsCnc(box));
            }
            const activeBox = checked.find(box => validTypes.includes(box.dataset.transmittalType))
                || (groupControls
                    ? boxes.find(box => validTypes.includes(box.dataset.transmittalType) && allowsDealer(box))
                    : null)
                || boxes.find(box => validTypes.includes(box.dataset.transmittalType));
            if (!activeBox) return [];

            if (isDocumentFollowUp(activeBox)) {
                if (preferred === 'financing') {
                    return boxes.filter(box => isDocumentFollowUp(box) && allowsCnc(box));
                }
                return boxes.filter(box => isDocumentFollowUp(box) && allowsDealer(box));
            }

            const sameTypeBoxes = boxes.filter(box => sameGroup(activeBox, box));
            if (!groupControls || isLegacyPlateFollowUp(activeBox)) {
                return sameTypeBoxes;
            }
            const checkedAllowsDealer = checked.length === 0 || checked.every(allowsDealer);
            const checkedAllowsCnc = checked.length === 0 || checked.every(allowsCnc);
            if (!checkedAllowsDealer && checkedAllowsCnc) {
                return sameTypeBoxes.filter(allowsCnc);
            }
            if (checkedAllowsDealer && !checkedAllowsCnc) {
                return sameTypeBoxes.filter(allowsDealer);
            }
            const preferredBoxes = sameTypeBoxes.filter(allowsDealer);
            if (preferredBoxes.length > 0) return preferredBoxes;
            return sameTypeBoxes.filter(allowsCnc);
        }

        function destinationValidation(checked, type) {
            if (checked.length === 0) return '';
            if (type === 'financing' && checked.every(allowsCnc)) return '';
            if (checked.some(isFollowUpBox)) return '';
            if (type === 'financing' && !checked.every(allowsCnc)) {
                if (checked.some(box => !hasOutstandingBalance(box))) return dealerOnlyWarning;
                return checked.some(missingOriginalCrForCnc) ? cncRequiresOriginalCrWarning : dealerOnlyWarning;
            }
            if (type === 'cash' && !checked.every(allowsDealer)) return cncOnlyWarning;
            return '';
        }

        function syncGroupControls(checked) {
            if (!groupControls || !groupPrepare) return '';
            const ids = checked.map(box => box.value);
            const hasSelection = ids.length > 0;
            const isAutoFilter = groupDestination?.dataset.autoFilter === 'true';
            const selectedDest = groupDestination ? groupDestination.value : 'cash';
            const isAllFilter = Boolean(groupDestination) && selectedDest === '';
            const resolvedAllDest = isAllFilter && hasSelection ? preferredDestinationForSelection(checked) : '';
            const effectiveDest = isAllFilter ? resolvedAllDest : selectedDest;
            const isDocFollowUpBatch = hasSelection && checked.every(isDocumentFollowUp);
            const isLegacyPlateBatch = hasSelection && checked.every(isLegacyPlateFollowUp);

            if (effectiveDest === 'transferred' && hasSelection && checked.every(isTransferredBox)) {
                const warning = selectionValidation(checked);
                if (groupDestination) groupDestination.disabled = false;
                if (!warning) {
                    groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, 'transferred');
                } else {
                    groupPrepare.removeAttribute('href');
                }
                groupPrepare.classList.toggle('is-disabled', Boolean(warning));
                groupPrepare.setAttribute('aria-disabled', String(Boolean(warning)));
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = `(${ids.length})`;
                }
                return warning;
            }

            if (effectiveDest === 'financing' && hasSelection && !isLegacyPlateBatch && checked.every(allowsCnc)) {
                if (groupDestination) groupDestination.disabled = false;
                groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, 'original_cr');
                groupPrepare.classList.remove('is-disabled');
                groupPrepare.setAttribute('aria-disabled', 'false');
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = `(${ids.length})`;
                }
                return '';
            }

            if (isAllFilter && !resolvedAllDest) {
                groupDestination.disabled = false;
                groupPrepare.removeAttribute('href');
                groupPrepare.classList.add('is-disabled');
                groupPrepare.setAttribute('aria-disabled', 'true');
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = hasSelection ? `(${ids.length})` : '';
                }
                return selectionValidation(checked);
            }

            if (isDocFollowUpBatch) {
                const shared = sharedFollowUpPlans(checked);
                let warning = selectionValidation(checked);
                const canDealer = checked.every(allowsDealer);
                const canCnc = checked.every(allowsCnc);
                const dealerPlan = shared.find(plan => plan.destination === 'dealer')
                    || (canDealer ? { type: 'cash', step: null, destination: 'dealer', label: 'Dealer Follow-Up' } : null);
                const cncPlan = shared.find(plan => plan.destination === 'cnc')
                    || (canCnc ? { type: 'original_cr', step: null, destination: 'cnc', label: 'Original CR' } : null);
                const isDualChoice = Boolean(canDealer && canCnc);

                let activePlan = null;
                if (isAutoFilter) {
                    if (groupDestination) groupDestination.disabled = false;
                    activePlan = effectiveDest === 'financing' ? cncPlan : dealerPlan;
                    if (!warning && activePlan === null) {
                        warning = effectiveDest === 'financing'
                            ? dealerOnlyWarning
                            : 'The selected follow-up transmittal is for CNC. Choose CNC to proceed.';
                    }
                } else if (isDualChoice) {
                    if (groupDestination) groupDestination.disabled = false;
                    activePlan = effectiveDest === 'financing' ? cncPlan : dealerPlan;
                } else if (dealerPlan && !cncPlan) {
                    activePlan = dealerPlan;
                    if (groupDestination) {
                        setSelectValue(groupDestination, 'cash');
                        groupDestination.disabled = true;
                    }
                } else if (cncPlan && !dealerPlan) {
                    activePlan = cncPlan;
                    if (groupDestination) {
                        setSelectValue(groupDestination, 'financing');
                        groupDestination.disabled = true;
                    }
                } else if (groupDestination) {
                    groupDestination.disabled = false;
                }

                const canProceed = hasSelection && !warning && activePlan !== null;
                if (canProceed) {
                    groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, activePlan.type);
                } else {
                    groupPrepare.removeAttribute('href');
                }
                groupPrepare.classList.toggle('is-disabled', !canProceed);
                groupPrepare.setAttribute('aria-disabled', String(!canProceed));
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = activePlan && activePlan.step
                        ? `Create ${activePlan.label}`
                        : 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = hasSelection ? `(${ids.length})` : '';
                }
                return warning;
            }

            if (groupDestination) {
                groupDestination.disabled = !isAutoFilter && isLegacyPlateBatch;
            }

            const chosenType = isLegacyPlateBatch ? null : (effectiveDest || 'cash');
            const warning = selectionValidation(checked) || destinationValidation(checked, chosenType);
            const canProceed = hasSelection && !warning;
            if (canProceed) {
                groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, chosenType);
            } else {
                groupPrepare.removeAttribute('href');
            }
            groupPrepare.classList.toggle('is-disabled', !canProceed);
            groupPrepare.setAttribute('aria-disabled', String(!canProceed));

            if (groupPrepareLabel) {
                groupPrepareLabel.textContent = isLegacyPlateBatch
                    ? 'Create Physical Plate Transmittal'
                    : 'Proceed Transmittal';
            }
            if (groupSelectedCount) {
                groupSelectedCount.textContent = hasSelection ? `(${ids.length})` : '';
            }
            return warning;
        }

        function sync(selectionWarning = '') {
            const checked = getAllSelectedItems();
            const activeType = checked.find(box => validTypes.includes(box.dataset.transmittalType))?.dataset.transmittalType || '';
            const checkedIds = new Set(checked.map(box => String(box.value)));

            boxes.forEach(box => {
                box.closest('tr')?.classList.toggle('transmittal-selected-row', box.checked);
            });

            const destinationWarning = syncGroupControls(checked);

            actionLinks.forEach(link => {
                const recordId = String(link.dataset.recordId || '');
                const rowType = String(link.dataset.transmittalType || '');
                const baseUrl = link.dataset.previewBaseUrl || link.getAttribute('href') || '';
                const countBadge = link.querySelector('[data-transmittal-action-count]');
                const usesCheckedBatch = checked.length > 0 && checkedIds.has(recordId);
                const targetIds = usesCheckedBatch ? checked.map(box => box.value) : (recordId ? [recordId] : []);
                const rowBox = boxes.find(box => String(box.value) === recordId);

                if (link.tagName === 'A') {
                    link.href = buildPreviewUrl(baseUrl, targetIds);
                }

                const dropdown = link.closest('[data-transmittal-dropdown]');
                if (dropdown) {
                    const targetBoxes = usesCheckedBatch ? checked : (rowBox ? [rowBox] : []);
                    const dealerItem = dropdown.querySelector('[data-transmittal-menu-option="dealer"]');
                    if (dealerItem) {
                        const dealerAllowed = targetBoxes.every(allowsDealer);
                        if (!dealerAllowed) {
                            dealerItem.classList.add('is-disabled');
                            dealerItem.title = 'Dealer unavailable: selected vehicles with complete documents and an outstanding balance must go to CNC';
                        } else {
                            dealerItem.classList.remove('is-disabled');
                            dealerItem.removeAttribute('title');
                            dealerItem.href = buildPreviewUrl(baseUrl, targetIds, 'cash');
                        }
                    }
                    const cncItem = dropdown.querySelector('[data-transmittal-menu-option="cnc"]');
                    if (cncItem) {
                        const cncAllowed = targetBoxes.every(allowsCnc);
                        if (!cncAllowed) {
                            cncItem.classList.add('is-disabled');
                            cncItem.title = targetBoxes.some(missingOriginalCrForCnc)
                                ? cncRequiresOriginalCrWarning
                                : 'CNC unavailable: selected vehicles with complete documents and no outstanding balance must go to Dealer';
                        } else {
                            cncItem.classList.remove('is-disabled');
                            cncItem.removeAttribute('title');
                            cncItem.href = buildPreviewUrl(baseUrl, targetIds, 'financing');
                        }
                    }
                }

                const showCount = usesCheckedBatch && checked.length > 1;
                link.toggleAttribute('data-has-selection', usesCheckedBatch);
                if (countBadge) {
                    countBadge.textContent = showCount ? String(checked.length) : '';
                }

                const incompatible = checked.length > 0 && rowBox && !sameGroup(checked[0], rowBox);
                link.classList.toggle('is-selection-incompatible', incompatible);

                const csNo = link.closest('tr')?.querySelector('[data-transmittal-unit-box]')?.dataset.csNo || recordId;
                const isPlate = (usesCheckedBatch ? activeType : rowType) === 'physical_plate';
                const label = usesCheckedBatch && checked.length > 1
                    ? (isPlate ? `Preview Physical Plate Transmittal for ${checked.length} selected vehicles` : `Preview Transmittal for ${checked.length} selected vehicles`)
                    : (isPlate ? `Preview Physical Plate Transmittal for vehicle ${csNo}` : `Preview Transmittal for vehicle ${csNo}`);
                link.title = label;
                link.setAttribute('aria-label', label);
            });

            if (selectAll) {
                const available = availableBoxesForSelectAll(checked);
                selectAll.disabled = available.length === 0;
                selectAll.checked = available.length > 0 && available.every(box => box.checked);
                selectAll.indeterminate = available.some(box => box.checked) && !selectAll.checked;
            }
            const warning = selectionWarning || destinationWarning;
            if (warning) showSelectionWarning(warning);
        }

        function maybeAutoAdjustDestination(selectedItems, wasEmpty) {
            if (!isAutoFilterControl || !groupDestination || selectedItems.length === 0) return false;
            const targetDest = preferredDestinationForSelection(selectedItems);
            if (!targetDest || groupDestination.value === targetDest) return false;
            if (groupDestination.value === '' && !wasEmpty) return false;
            setSelectValue(groupDestination, targetDest);
            persistCurrentSelection(targetDest);
            return navigateWithDestinationFilter(targetDest);
        }

        boxes.forEach(box => {
            box.addEventListener('change', () => {
                const previousSelectedCount = getAllSelectedItems().length - (box.checked ? 1 : -1);
                if (box.checked) {
                    const allSelected = getAllSelectedItems();
                    const warning = selectionValidation(allSelected);
                    if (warning) {
                        box.checked = false;
                        sync(warning);
                        return;
                    }
                    const targetDest = preferredDestinationForSelection(allSelected);
                    persistCurrentSelection(targetDest);
                    if (maybeAutoAdjustDestination(allSelected, previousSelectedCount <= 0)) {
                        sync();
                        return;
                    }
                } else {
                    persistCurrentSelection();
                }
                sync();
            });
        });

        const selectDestinationModal = document.getElementById?.('selectTransmittalDestinationModal')
            ?? document.querySelector?.('#selectTransmittalDestinationModal');
        const selectDestinationList = selectDestinationModal?.querySelector('[data-select-transmittal-destination-list]');
        let destinationModalReturnFocus = null;

        function closeDestinationSelectionModal(restoreFocus = true) {
            if (!selectDestinationModal) return;
            selectDestinationModal.classList.remove('open');
            selectDestinationModal.setAttribute('aria-hidden', 'true');
            if (restoreFocus && typeof destinationModalReturnFocus?.focus === 'function') {
                destinationModalReturnFocus.focus();
            }
            destinationModalReturnFocus = null;
        }

        selectDestinationModal?.querySelectorAll('[data-select-transmittal-destination-close]').forEach(btn => {
            btn.addEventListener('click', () => closeDestinationSelectionModal(true));
        });
        selectDestinationModal?.addEventListener('click', event => {
            if (event.target === selectDestinationModal) closeDestinationSelectionModal(true);
        });

        function countBoxesForDestination(destValue) {
            if (destValue === 'transferred') {
                return boxes.filter(isTransferredBox).length;
            }
            if (destValue === 'financing') {
                return boxes.filter(box => validTypes.includes(box.dataset.transmittalType) && allowsCnc(box)).length;
            }
            if (destValue === 'cash') {
                return boxes.filter(box => validTypes.includes(box.dataset.transmittalType) && allowsDealer(box)).length;
            }
            return 0;
        }

        function selectAllForCurrentDestination() {
            const checkedBefore = getAllSelectedItems();
            const targets = availableBoxesForSelectAll(checkedBefore);
            targets.forEach(box => { box.checked = true; });
            const allSelected = getAllSelectedItems();
            const targetDest = preferredDestinationForSelection(allSelected);
            persistCurrentSelection(targetDest);
            if (maybeAutoAdjustDestination(allSelected, checkedBefore.length === 0)) {
                sync();
                return;
            }
            const hasOtherType = boxes.some(box => !targets.includes(box));
            sync(hasOtherType ? 'Selected all compatible vehicles for this transmittal stage. Clear selection to choose other vehicles.' : '');
        }

        function openDestinationSelectionModal() {
            if (!selectDestinationModal || !selectDestinationList || !groupDestination) return false;
            const options = [...groupDestination.querySelectorAll('option')]
                .map(option => ({
                    value: (option.value || '').trim(),
                    label: option.textContent.trim(),
                }))
                .filter(option => option.value !== '');
            if (options.length === 0) return false;

            selectDestinationList.innerHTML = '';
            options.forEach(item => {
                const matchingCount = countBoxesForDestination(item.value);
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-secondary';
                button.dataset.selectTransmittalDestinationOption = item.value;
                button.style.display = 'flex';
                button.style.justifyContent = 'space-between';
                button.style.alignItems = 'center';
                button.style.width = '100%';
                button.style.textAlign = 'left';
                button.style.padding = '10px 12px';

                const title = document.createElement('strong');
                title.textContent = item.label;

                const count = document.createElement('span');
                count.textContent = `${matchingCount} ${matchingCount === 1 ? 'vehicle' : 'vehicles'} on this page`;
                count.style.color = '#475569';
                count.style.fontSize = '12.5px';
                count.style.whiteSpace = 'nowrap';
                count.style.marginLeft = '12px';

                button.append(title, count);
                button.addEventListener('click', () => {
                    closeDestinationSelectionModal(false);
                    setSelectValue(groupDestination, item.value);
                    if (isAutoFilterControl) {
                        persistCurrentSelection();
                        if (navigateWithDestinationFilter(item.value, true)) return;
                    }
                    selectAllForCurrentDestination();
                });
                selectDestinationList.appendChild(button);
            });

            destinationModalReturnFocus = document.activeElement;
            selectDestinationModal.classList.add('open');
            selectDestinationModal.setAttribute('aria-hidden', 'false');
            selectDestinationModal.querySelector('[data-select-transmittal-destination-option], [data-select-transmittal-destination-close]')?.focus();
            return true;
        }

        selectAll?.addEventListener('change', () => {
            if (!selectAll.checked) {
                boxes.forEach(box => { box.checked = false; });
                persistCurrentSelection();
                sync();
                return;
            }
            if (groupDestination && groupDestination.value === '' && openDestinationSelectionModal()) {
                selectAll.checked = false;
                sync();
                return;
            }
            selectAllForCurrentDestination();
        });

        function closeAllDropdowns() {
            root.querySelectorAll('[data-transmittal-dropdown-toggle]').forEach(toggle => {
                toggle.setAttribute('aria-expanded', 'false');
            });
            root.querySelectorAll('[data-transmittal-menu]').forEach(menu => {
                menu.hidden = true;
            });
        }

        function positionDropdown(toggle, menu) {
            if (typeof toggle.getBoundingClientRect !== 'function') return;
            const rect = toggle.getBoundingClientRect();
            const menuWidth = 260;
            menu.style.position = 'fixed';
            menu.style.top = `${rect.bottom + 4}px`;
            const maxLeft = (typeof window !== 'undefined' && window.innerWidth) ? (window.innerWidth - menuWidth - 10) : rect.left;
            const left = Math.max(10, Math.min(rect.left, maxLeft));
            menu.style.left = `${left}px`;
            menu.style.zIndex = '1000';
        }

        root.querySelectorAll('[data-transmittal-dropdown]').forEach(dropdown => {
            const toggle = dropdown.querySelector('[data-transmittal-dropdown-toggle]');
            const menu = dropdown.querySelector('[data-transmittal-menu]');
            if (!toggle || !menu) return;

            toggle.addEventListener('click', event => {
                event.preventDefault();
                event.stopPropagation();
                const wasOpen = toggle.getAttribute('aria-expanded') === 'true';
                closeAllDropdowns();
                if (!wasOpen) {
                    toggle.setAttribute('aria-expanded', 'true');
                    menu.hidden = false;
                    positionDropdown(toggle, menu);
                }
            });
        });

        document.addEventListener('click', event => {
            if (!event.target.closest || !event.target.closest('[data-transmittal-dropdown]') || event.target.closest('[data-transmittal-menu] .lto-doc-preview-trigger')) {
                closeAllDropdowns();
            }
        });

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                closeAllDropdowns();
                if (selectDestinationModal?.classList.contains('open')) {
                    closeDestinationSelectionModal(true);
                }
            }
        });

        if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
            window.addEventListener('scroll', () => {
                closeAllDropdowns();
            }, { passive: true });
        }

        groupDestination?.addEventListener('change', () => {
            if (groupDestination.dataset.autoFilter === 'true') {
                persistCurrentSelection();
                navigateWithDestinationFilter(groupDestination.value);
                return;
            }
            sync();
        });

        groupPrepare?.addEventListener('click', event => {
            const checked = getAllSelectedItems();
            if (groupDestination && groupDestination.value === '' && !preferredDestinationForSelection(checked)) {
                event.preventDefault();
                showSelectionWarning(chooseDestinationWarning);
                return;
            }
            const warning = syncGroupControls(checked) || (checked.length === 0 ? selectOneWarning : '');
            if (warning) {
                event.preventDefault();
                showSelectionWarning(warning);
            }
        });

        actionLinks.forEach(link => {
            if (link.tagName === 'A' && !link.hasAttribute('data-transmittal-dropdown-toggle')) {
                link.addEventListener('click', event => {
                    const checked = getAllSelectedItems();
                    const recordId = String(link.dataset.recordId || '');
                    const checkedIds = new Set(checked.map(box => String(box.value)));
                    const usesCheckedBatch = checked.length > 0 && checkedIds.has(recordId);

                    if (usesCheckedBatch) {
                        const error = selectionValidation(checked);
                        if (error !== '') {
                            event.preventDefault();
                            showSelectionWarning(error);
                            return;
                        }
                        link.href = buildPreviewUrl(link.dataset.previewBaseUrl || link.getAttribute('href'), checked.map(box => box.value));
                        return;
                    }

                    const rowType = String(link.dataset.transmittalType || '');
                    if (!validTypes.includes(rowType)) {
                        event.preventDefault();
                        showSelectionWarning(missingTypeWarning);
                        return;
                    }

                    link.href = buildPreviewUrl(link.dataset.previewBaseUrl || link.getAttribute('href'), recordId ? [recordId] : []);
                });
            }
        });

        function restorePendingSelectAll() {
            if (!isAutoFilterControl || typeof window === 'undefined' || !window.location?.href) return;
            const url = new URL(window.location.href);
            if (url.searchParams.get(selectedTransmittalSelectAllParam) !== '1') return;
            url.searchParams.delete(selectedTransmittalSelectAllParam);
            window.history?.replaceState(window.history.state, '', url);
            if (groupDestination && groupDestination.value !== '' && getAllSelectedItems().length === 0) {
                selectAllForCurrentDestination();
            }
        }

        restorePersistedSelection();
        restorePendingSelectAll();
        sync();
    }

    function initFormsGroupingToggle(root, receiptModal) {
        const toggleBtn = root.querySelector('[data-toggle-transmittal-grouping]');
        const table = root.querySelector('#unifiedProcessingTable');
        const tableBody = table?.querySelector('tbody');
        if (!toggleBtn || !table || !tableBody) return;

        const THEMES = [
            { accent: '#d97706', lightBg: '#fffbeb', text: '#b45309' },
            { accent: '#0284c7', lightBg: '#f0f9ff', text: '#0369a1' },
            { accent: '#7c3aed', lightBg: '#f5f3ff', text: '#6d28d9' },
            { accent: '#0891b2', lightBg: '#ecfeff', text: '#0e7490' },
        ];
        const TRANSMITTED_THEME = { accent: '#15803d', lightBg: '#f0fdf4', text: '#166534' };

        let isGrouped = false;
        let originalRowsOrder = null;

        function cleanupGrouping() {
            tableBody.querySelectorAll('.unified-request-group-row').forEach(el => el.remove());
            tableBody.querySelectorAll(':scope > tr[data-row-kind="unit"]').forEach(row => {
                row.classList.remove('unified-row-in-group', 'unified-group-hover');
                row.style.removeProperty('--group-accent');
                row.style.removeProperty('--group-bg');
                row.hidden = false;
                const badgeCell = row.querySelector('[data-group-badge-cell]');
                if (badgeCell) {
                    badgeCell.hidden = true;
                    badgeCell.replaceChildren();
                }
                const flatNum = row.querySelector('[data-transmittal-flat-num]');
                if (flatNum) {
                    flatNum.hidden = false;
                }
            });
        }

        function createLinkButton(href, text, className, openNewTab = false) {
            const link = document.createElement('a');
            link.href = href;
            link.textContent = text;
            link.className = className;
            if (openNewTab) {
                link.target = '_blank';
                link.rel = 'noopener';
            }
            return link;
        }

        function buildGroupHeaderRow(group, theme, colCount, memberRows) {
            const groupRow = document.createElement('tr');
            groupRow.className = 'unified-request-group-row';
            groupRow.dataset.transmittalGroup = group.id;

            const td = document.createElement('td');
            td.colSpan = colCount;

            const header = document.createElement('div');
            header.className = 'unified-group-header-cell';
            header.style.background = theme.lightBg;

            const left = document.createElement('div');
            left.className = 'unified-group-header-left';

            const collapseBtn = document.createElement('button');
            collapseBtn.type = 'button';
            collapseBtn.className = 'unified-group-collapse-btn';
            collapseBtn.setAttribute('aria-expanded', 'true');
            collapseBtn.setAttribute('aria-label', `Toggle vehicles in ${group.ref}`);
            collapseBtn.innerHTML = '<svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

            const refLink = createLinkButton(group.showUrl, group.ref, 'unified-group-series-link');

            const typeTag = document.createElement('span');
            typeTag.className = `unified-group-type-tag ${group.type === 'cash' ? 'type-reg' : 'type-short'}`;
            typeTag.textContent = group.header;

            const countPill = document.createElement('span');
            countPill.className = 'unified-group-count-pill';
            countPill.style.color = theme.accent;
            const vehicleTotal = Number(group.count || memberRows.length);
            countPill.textContent = `${vehicleTotal} ${vehicleTotal === 1 ? 'vehicle' : 'vehicles'}`;

            left.append(collapseBtn, refLink, typeTag, countPill);

            if (group.meta) {
                const metaSpan = document.createElement('span');
                metaSpan.style.color = '#475569';
                metaSpan.style.fontSize = '11.5px';
                metaSpan.textContent = group.meta;
                left.appendChild(metaSpan);
            }

            const right = document.createElement('div');
            right.className = 'unified-group-header-right';

            if (group.status !== 'transmitted' && group.uploadUrl) {
                if (group.printUrl) {
                    right.appendChild(createLinkButton(group.printUrl, 'Print Form', 'btn btn-secondary btn-sm', true));
                }
                right.appendChild(createLinkButton(group.uploadUrl, 'Upload Signed Scan', 'btn btn-primary btn-sm'));
            } else {
                right.appendChild(createLinkButton(group.showUrl, 'View Form', 'btn btn-secondary btn-sm'));
                if (group.previewUrl) {
                    const previewLink = createLinkButton(group.previewUrl, 'View Signed Scan', 'btn btn-primary btn-sm lto-doc-preview-trigger');
                    previewLink.dataset.previewUrl = group.previewUrl;
                    if (group.downloadUrl) previewLink.dataset.downloadUrl = group.downloadUrl;
                    previewLink.dataset.docTitle = `Signed Transmittal Form (${group.ref})`;
                    previewLink.dataset.docVehicle = group.header || group.ref;
                    previewLink.dataset.filename = group.filename || 'signed-transmittal.pdf';
                    if (group.audit) previewLink.dataset.audit = group.audit;
                    previewLink.dataset.loadingSkip = '';
                    previewLink.setAttribute('aria-haspopup', 'dialog');
                    previewLink.setAttribute('aria-controls', 'lto-document-viewer-modal');
                    right.appendChild(previewLink);
                }
                if (group.printUrl) {
                    right.appendChild(createLinkButton(group.printUrl, 'Print', 'btn btn-secondary btn-sm', true));
                }
                if (group.canUploadBankReceipt && group.bankReceiptBatchUrl && receiptModal) {
                    const uploadBtn = document.createElement('button');
                    uploadBtn.type = 'button';
                    uploadBtn.className = 'btn btn-primary btn-sm';
                    uploadBtn.textContent = 'Confirm Transmittal';
                    uploadBtn.setAttribute('aria-haspopup', 'dialog');
                    uploadBtn.setAttribute('aria-controls', 'bank-transmittal-receipt-modal');
                    uploadBtn.addEventListener('click', event => {
                        event.stopPropagation();
                        receiptModal.open({
                            url: group.bankReceiptBatchUrl,
                            items: memberRows.map(row => ({
                                id: row.dataset.recordId || '',
                                csNo: row.dataset.csNo || '',
                                customer: row.dataset.customer || '',
                                bank: row.dataset.bank || '',
                                transmittalRef: group.ref || '',
                            })).filter(item => item.id),
                            trigger: uploadBtn,
                        });
                    });
                    right.appendChild(uploadBtn);
                } else if (group.bankReceiptPreviewUrl) {
                    const receiptLink = createLinkButton(group.bankReceiptPreviewUrl, 'View Transmittal Receipt', 'btn btn-secondary btn-sm lto-doc-preview-trigger');
                    receiptLink.dataset.previewUrl = group.bankReceiptPreviewUrl;
                    if (group.bankReceiptDownloadUrl) receiptLink.dataset.downloadUrl = group.bankReceiptDownloadUrl;
                    receiptLink.dataset.docTitle = `Transmittal Receipt (${group.ref})`;
                    receiptLink.dataset.docVehicle = group.header || group.ref;
                    receiptLink.dataset.filename = group.bankReceiptFilename || 'bank-transmittal-receipt.pdf';
                    if (group.bankReceiptAudit) receiptLink.dataset.audit = group.bankReceiptAudit;
                    receiptLink.dataset.loadingSkip = '';
                    receiptLink.setAttribute('aria-haspopup', 'dialog');
                    receiptLink.setAttribute('aria-controls', 'lto-document-viewer-modal');
                    right.appendChild(receiptLink);
                }
            }

            const toggleCollapse = event => {
                if (event.target.closest('a[href], .unified-group-header-right button')) return;
                const expanded = collapseBtn.getAttribute('aria-expanded') === 'true';
                const nextExpanded = !expanded;
                collapseBtn.setAttribute('aria-expanded', String(nextExpanded));
                collapseBtn.classList.toggle('is-collapsed', !nextExpanded);
                memberRows.forEach(row => { row.hidden = !nextExpanded; });
            };

            header.addEventListener('click', toggleCollapse);

            header.append(left, right);
            td.appendChild(header);
            groupRow.appendChild(td);
            return groupRow;
        }

        toggleBtn.addEventListener('click', () => {
            const unitRows = [...tableBody.querySelectorAll(':scope > tr[data-row-kind="unit"]')];
            if (!unitRows.length) return;

            if (isGrouped) {
                cleanupGrouping();
                if (originalRowsOrder && originalRowsOrder.length) {
                    originalRowsOrder.forEach(row => {
                        row.hidden = false;
                        tableBody.appendChild(row);
                    });
                }
                isGrouped = false;
                toggleBtn.setAttribute('aria-pressed', 'false');
                toggleBtn.classList.remove('is-active');
                toggleBtn.title = 'Group showing vehicles by transmittal form';
                toggleBtn.setAttribute('aria-label', 'Group showing vehicles by transmittal form');
                return;
            }

            originalRowsOrder = [...tableBody.children];

            const groups = new Map();
            unitRows.forEach(row => {
                const groupId = row.dataset.transmittalId || '0';
                if (!groups.has(groupId)) {
                    groups.set(groupId, {
                        meta: {
                            id: groupId,
                            ref: row.dataset.transmittalRef || '',
                            header: row.dataset.transmittalHeader || '',
                            type: row.dataset.transmittalType || 'cash',
                            partial: row.dataset.transmittalPartial === 'true',
                            status: row.dataset.transmittalStatus || 'pending',
                            statusLabel: row.dataset.transmittalStatusLabel || 'Pending Transmittal',
                            count: row.dataset.transmittalCount || '',
                            meta: row.dataset.transmittalMeta || '',
                            showUrl: row.dataset.transmittalShowUrl || '#',
                            uploadUrl: row.dataset.transmittalUploadUrl || '',
                            printUrl: row.dataset.transmittalPrintUrl || '',
                            previewUrl: row.dataset.transmittalPreviewUrl || '',
                            downloadUrl: row.dataset.transmittalDownloadUrl || '',
                            filename: row.dataset.transmittalFilename || '',
                            audit: row.dataset.transmittalAudit || '',
                            canUploadBankReceipt: row.dataset.bankReceiptCanUpload === 'true',
                            bankReceiptBatchUrl: row.dataset.bankReceiptBatchUrl || '',
                            bankReceiptPreviewUrl: row.dataset.bankReceiptPreviewUrl || '',
                            bankReceiptDownloadUrl: row.dataset.bankReceiptDownloadUrl || '',
                            bankReceiptFilename: row.dataset.bankReceiptFilename || '',
                            bankReceiptAudit: row.dataset.bankReceiptAudit || '',
                        },
                        rows: [],
                    });
                }
                groups.get(groupId).rows.push(row);
            });

            const colCount = table.querySelectorAll('thead > tr > th').length || 1;
            const fragment = document.createDocumentFragment();
            let pendingThemeIndex = 0;

            groups.forEach(({ meta, rows }) => {
                const theme = meta.status === 'transmitted'
                    ? TRANSMITTED_THEME
                    : THEMES[pendingThemeIndex++ % THEMES.length];

                const groupRow = buildGroupHeaderRow(meta, theme, colCount, rows);
                fragment.appendChild(groupRow);

                rows.forEach((row, idx) => {
                    row.hidden = false;
                    row.classList.add('unified-row-in-group');
                    row.style.setProperty('--group-accent', theme.accent);
                    row.style.setProperty('--group-bg', theme.lightBg);

                    const flatNum = row.querySelector('[data-transmittal-flat-num]');
                    if (flatNum) flatNum.hidden = true;

                    const badgeCell = row.querySelector('[data-group-badge-cell]');
                    if (badgeCell) {
                        const flag = document.createElement('span');
                        flag.className = 'group-num-flag';
                        flag.style.background = theme.accent;
                        flag.textContent = `#${idx + 1}`;
                        badgeCell.replaceChildren(flag);
                        badgeCell.hidden = false;
                    }

                    fragment.appendChild(row);
                });
            });

            tableBody.replaceChildren(fragment);
            isGrouped = true;
            toggleBtn.setAttribute('aria-pressed', 'true');
            toggleBtn.classList.add('is-active');
            toggleBtn.title = 'Show ungrouped flat rows';
            toggleBtn.setAttribute('aria-label', 'Show ungrouped flat rows');
        });
    }
})();
