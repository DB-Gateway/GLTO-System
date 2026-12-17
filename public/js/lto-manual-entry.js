(() => {
    const root = document.querySelector('[data-manual-entry]');
    if (!root) return;
    const form = root.querySelector('[data-entry-form]');
    const slots = [...root.querySelectorAll('[data-document-slot]')];
    const token = root.querySelector('[data-document-token]');
    const message = root.querySelector('[data-extraction-message]');
    const readButton = root.querySelector('[data-read-document]');
    const dialog = root.querySelector('[data-entry-dialog]');
    const reviewed = root.querySelector('[data-entry-reviewed]');
    const confirm = root.querySelector('[data-review-confirm]');
    const save = root.querySelector('[data-save-entry]');
    const details = root.querySelector('[data-details-panel]');
    const content = root.querySelector('[data-details-content]');
    const fields = root.querySelector('[data-details-fields]');
    let sourceValues = {};
    try { sourceValues = JSON.parse(root.dataset.sourceValues || '{}'); } catch (_) { /* Ignore invalid retained values. */ }
    let reading = false;
    const selected = new Map();
    const retained = new Map();
    const uploadDrafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;
    const draftKeyFor = type => `manual-entry|${type}`;
    slots.forEach(slot => {
        try { if (slot.dataset.retainedDocument) retained.set(slot.dataset.documentSlot, JSON.parse(slot.dataset.retainedDocument)); } catch (_) { /* An invalid retained source must be uploaded again. */ }
        if (retained.has(slot.dataset.documentSlot)) {
            void uploadDrafts?.remove?.(draftKeyFor(slot.dataset.documentSlot));
        }
    });
    const hasFile = slot => selected.has(slot.dataset.documentSlot) || retained.has(slot.dataset.documentSlot);
    const renderIcon = (slot, filename) => {
        const icon = slot.querySelector('[data-source-icon]');
        if (!icon) return;
        const isImage = /\.(png|jpe?g)$/i.test(filename);
        icon.replaceChildren();
        icon.dataset.attachmentType = isImage ? 'image' : 'pdf';
        icon.style.color = isImage ? '#7c3aed' : '#dc2626';
        const shapes = isImage
            ? [['rect', {x:3,y:3,width:18,height:18,rx:2}], ['circle', {cx:8,cy:8,r:1.5}], ['path', {d:'m21 15-5-5L5 21'}]]
            : [['path', {d:'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 0v6h6'}], ['path', {d:'M9 18v-6h3a2 2 0 0 1 0 4H9'}]];
        shapes.forEach(([tag, attributes]) => {
            const element = document.createElementNS('http://www.w3.org/2000/svg', tag);
            Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, value));
            icon.appendChild(element);
        });
    };
    const setMessage = (text, state = 'idle') => { message.textContent = text; message.dataset.state = state; };
    const invalidateReview = () => { reviewed.value = '0'; confirm.checked = false; save.disabled = true; };
    const syncLock = () => {
        const locked = !token.value || reading;
        details.classList.toggle('is-locked', locked);
        content.inert = locked;
        fields.disabled = locked;
        root.querySelector('[data-details-lock]').hidden = !locked;
        root.querySelector('[data-preview-entry]').disabled = locked;
        readButton.disabled = reading || !!token.value || slots.some(slot => !hasFile(slot));
        slots.forEach(slot => {
            const uploaded = hasFile(slot);
            slot.querySelector('[data-dropzone]').hidden = uploaded;
            slot.querySelector('[data-file-selection]').hidden = !uploaded;
            slot.querySelector('[data-source-file]').disabled = reading || uploaded;
            slot.querySelector('[data-source-file]').required = !token.value;
            slot.querySelector('[data-remove-document]').disabled = reading;
            slot.querySelector('[data-dropzone]').classList.toggle('is-reading', reading);
        });
    };
    const invalidateSource = () => {
        token.value = '';
        invalidateReview();
        syncLock();
    };
    form.addEventListener('input', event => { if (event.target !== confirm) invalidateReview(); });
    slots.forEach(slot => {
        const type = slot.dataset.documentSlot;
        const input = slot.querySelector('[data-source-file]');
        const zone = slot.querySelector('[data-dropzone]');
        const error = slot.querySelector('[data-file-error]');
        slot.querySelector('[data-open-source]').addEventListener('click', event => {
            event.preventDefault();
            if (typeof window.openLtoDocumentViewer !== 'function') return;
            const file = selected.get(type);
            const stored = retained.get(type);
            if (!file && !stored) return;
            window.openLtoDocumentViewer({
                previewUrl: file ? URL.createObjectURL(file) : stored.preview_url,
                isBlob: !!file,
                filename: file ? file.name : stored.filename,
                mime: file ? file.type : stored.mime_type,
                title: type === 'official_receipt' ? 'Official Receipt (OR)' : 'Certificate of Registration (CR)',
            });
        });
        const select = files => {
            if (reading || hasFile(slot) || !files?.length) return;
            const file = files[0];
            let reason = '';
            if (files.length !== 1) reason = 'Choose one document for this area.';
            else if (!/\.(pdf|jpe?g|png)$/i.test(file.name) || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) reason = 'Choose a PDF, JPG/JPEG or PNG document.';
            else if (!file.size || file.size > 10 * 1024 * 1024) reason = 'Choose a non-empty document up to 10 MB.';
            error.textContent = reason;
            error.hidden = !reason;
            if (reason) {
                selected.delete(type);
                input.value = '';
                slot.querySelector('[data-file-selection]').hidden = true;
                invalidateSource();
                setMessage('Check the selected documents before reading them.', 'error');
                return;
            }
            selected.set(type, file);
            void uploadDrafts?.save?.(draftKeyFor(type), file);
            renderIcon(slot, file.name);
            slot.querySelector('[data-source-name]').textContent = file.name;
            slot.querySelector('[data-file-selection]').hidden = false;
            invalidateSource();
            setMessage(slots.every(hasFile) ? 'Both documents are ready. Click Read documents to check that they match.' : 'Choose the other document to check your OR and CR together.');
        };
        input.addEventListener('change', () => select(input.files));
        let depth = 0;
        zone.addEventListener('dragenter', event => { event.preventDefault(); if (!reading) { depth++; zone.classList.add('is-dragging'); } });
        zone.addEventListener('dragover', event => { event.preventDefault(); if (event.dataTransfer) event.dataTransfer.dropEffect = reading ? 'none' : 'copy'; });
        zone.addEventListener('dragleave', event => { event.preventDefault(); if (--depth <= 0) { depth = 0; zone.classList.remove('is-dragging'); } });
        zone.addEventListener('drop', event => {
            event.preventDefault();
            depth = 0;
            zone.classList.remove('is-dragging');
            // FormData accepts dropped Files directly, without assigning input.files.
            select(event.dataTransfer?.files);
        });
        slot.querySelector('[data-remove-document]').addEventListener('click', () => {
            if (reading) return;
            selected.delete(type);
            retained.delete(type);
            void uploadDrafts?.remove?.(draftKeyFor(type));
            input.value = '';
            error.hidden = true;
            slot.querySelector('[data-file-selection]').hidden = true;
            invalidateSource();
            setMessage('Choose both documents, then click Read documents to check that they match.');
        });
    });
    readButton.addEventListener('click', async () => {
        if (reading || token.value || slots.some(slot => !hasFile(slot))) return;
        invalidateSource();
        reading = true;
        syncLock();
        root.setAttribute('aria-busy', 'true');
        readButton.textContent = 'Reading documents…';
        setMessage('Reading and comparing your OR and CR. Scanned documents may take a moment…', 'reading');
        slots.forEach(slot => { slot.querySelector('[data-file-error]').hidden = true; });
        const uploadFilesList = slots.map(slot => {
            const type = slot.dataset.documentSlot;
            const picked = selected.get(type);
            const savedDoc = retained.get(type);
            return {
                field: type,
                name: picked?.name || savedDoc?.filename || (type === 'official_receipt' ? 'Official Receipt (OR)' : 'Certificate of Registration (CR)'),
                size: picked?.size || 0,
                meta: type === 'official_receipt' ? 'Official receipt (OR)' : 'Certificate of registration (CR)',
            };
        });
        const uploadSession = typeof window.GLSUploadFeedback?.open === 'function'
            ? window.GLSUploadFeedback.open({
                title: 'Uploading & reading OR / CR',
                message: 'Please wait while your Official Receipt and Certificate of Registration are uploaded and verified.',
                files: uploadFilesList,
                simulate: true,
            })
            : null;
        const payload = new FormData();
        selected.forEach((file, type) => payload.append(type, file));
        payload.append('_token', form.elements._token.value);
        try {
            for (const [type, document] of retained) {
                if (selected.has(type)) continue;
                const previous = await fetch(document.preview_url, { credentials: 'same-origin' });
                if (!previous.ok) throw new Error('The retained document is unavailable. Click Undo and upload it again.');
                payload.append(type, await previous.blob(), document.filename);
            }
            const response = await fetch(root.dataset.extractUrl, { method: 'POST', body: payload, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            let result;
            try { result = await response.json(); } catch (_) { throw new Error('The server could not read the documents. Refresh the page and try again.'); }
            if (!response.ok) {
                slots.forEach(slot => {
                    const errors = result.errors?.[slot.dataset.documentSlot];
                    if (!errors) return;
                    const error = slot.querySelector('[data-file-error]');
                    error.textContent = errors.join('\n');
                    error.hidden = false;
                });
                throw new Error(Object.values(result.errors || {}).flat().join('\n') || result.message || 'The documents could not be read.');
            }
            if (!result.matched || !result.token || slots.some(slot => !result.documents?.[slot.dataset.documentSlot]?.preview_url)) throw new Error('The OR and CR could not be confirmed as a matching pair. Try again.');
            for (const [field, previous] of Object.entries(sourceValues)) {
                const input = form.elements.namedItem(field);
                if (input?.matches('[data-entry-field]') && input.value === String(previous)) input.value = '';
            }
            for (const [field, value] of Object.entries(result.values || {})) {
                const input = form.elements.namedItem(field);
                if (input?.matches('[data-entry-field]')) input.value = value;
            }
            sourceValues = result.values || {};
            token.value = result.token;
            slots.forEach(slot => {
                const document = result.documents[slot.dataset.documentSlot];
                retained.set(slot.dataset.documentSlot, document);
                void uploadDrafts?.remove?.(draftKeyFor(slot.dataset.documentSlot));
                renderIcon(slot, document.filename);
                // The verified source is retained server-side; saving only needs its token.
                slot.querySelector('[data-source-file]').value = '';
                slot.querySelector('[data-source-name]').textContent = document.filename;
                slot.querySelector('[data-open-source]').href = document.preview_url;
            });
            uploadSession?.finish('saved', 'OR and CR uploaded and matched successfully.', 550);
            setMessage(`OR and CR matched. Filled ${Object.keys(sourceValues).length} fields. Review each value and complete the remaining details.`, 'success');
            invalidateReview();
        } catch (error) {
            uploadSession?.close();
            setMessage(error.message || 'The documents could not be read. Try again.', 'error');
        }
        finally {
            reading = false;
            root.removeAttribute('aria-busy');
            readButton.textContent = 'Read documents';
            syncLock();
        }
    });
    root.querySelector('[data-preview-entry]').addEventListener('click', () => {
        if (reading || !token.value) return;
        if (!form.reportValidity()) return;
        const summary = root.querySelector('[data-entry-summary]');
        summary.replaceChildren();
        const add = (label, value) => {
            const dt = document.createElement('dt'); dt.textContent = label;
            const dd = document.createElement('dd'); dd.textContent = value;
            summary.append(dt, dd);
        };
        root.querySelectorAll('[data-entry-field]').forEach(input => add(input.dataset.label, input.value));
        add('Transmittal Type', form.elements.transmittal_type.value);
        invalidateReview();
        dialog.showModal();
    });
    root.querySelector('[data-close-preview]').addEventListener('click', () => dialog.close());
    confirm.addEventListener('change', () => { save.disabled = !confirm.checked; });
    save.addEventListener('click', () => {
        if (!confirm.checked || reading || !token.value) return;
        reviewed.value = '1';
        save.disabled = true;
        form.requestSubmit();
    });
    form.addEventListener('submit', event => {
        if (reviewed.value !== '1' || !token.value || reading) { event.preventDefault(); return; }
        slots.forEach(slot => uploadDrafts?.markSubmitted?.(draftKeyFor(slot.dataset.documentSlot)));
        dialog.close();
    });
    retained.forEach((document, type) => renderIcon(slots.find(slot => slot.dataset.documentSlot === type), document.filename));
    syncLock();
    if (uploadDrafts?.load) {
        void Promise.all(slots.map(async slot => {
            const type = slot.dataset.documentSlot;
            if (hasFile(slot) || reading) return false;
            const draft = await uploadDrafts.load(draftKeyFor(type));
            if (!draft?.file || hasFile(slot) || reading) return false;
            const file = draft.file;
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name)
                || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))
                || !file.size || file.size > 10 * 1024 * 1024) {
                void uploadDrafts.remove(draftKeyFor(type));
                return false;
            }
            selected.set(type, file);
            const input = slot.querySelector('[data-source-file]');
            uploadDrafts.assignFiles(input, [file]);
            renderIcon(slot, file.name);
            slot.querySelector('[data-source-name]').textContent = file.name;
            slot.querySelector('[data-file-selection]').hidden = false;
            return true;
        })).then(restored => {
            if (!restored.some(Boolean)) return;
            syncLock();
            setMessage(slots.every(hasFile)
                ? 'Both documents are ready. Click Read documents to check that they match.'
                : 'Choose the other document to check your OR and CR together.');
        });
    }
})();
