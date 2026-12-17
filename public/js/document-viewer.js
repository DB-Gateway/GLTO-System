(() => {
    'use strict';

    const viewers = new Map();
    const modalInstances = new WeakMap();
    const allowedTypes = new Set(['application/pdf', 'image/jpeg', 'image/png']);

    function documentUrl(value, allowBlob = false) {
        if (!value) return null;
        try {
            const url = new URL(value, window.location.href);
            if (url.origin !== window.location.origin || url.username || url.password) return null;
            return ['http:', 'https:'].includes(url.protocol) || (allowBlob && url.protocol === 'blob:') ? url.href : null;
        } catch (_) {
            return null;
        }
    }

    function viewer(context) {
        if (viewers.has(context)) return viewers.get(context);
        const modal = document.querySelector(`[data-document-viewer="${context}"]`)
            || document.querySelector('[data-document-viewer]');
        if (!modal) return null;
        if (modalInstances.has(modal)) {
            const existing = modalInstances.get(modal);
            viewers.set(context, existing);
            return existing;
        }
        const control = name => modal.querySelector(`[data-viewer-${name}]`);
        const frame = control('frame'), image = control('image'), images = control('images');
        const loading = control('loading'), error = control('error'), body = control('body');
        const unsupported = control('unsupported');
        let request, objectUrl, suppliedBlobUrl, generation = 0, currentOptions, opener, previousOverflow, releaseKeepAlive = null;

        function endKeepAlive() {
            if (releaseKeepAlive) {
                const release = releaseKeepAlive;
                releaseKeepAlive = null;
                release();
            }
        }

        function reset() {
            generation += 1;
            endKeepAlive();
            request?.abort();
            request = null;
            image.onload = image.onerror = frame.onload = frame.onerror = null;
            image.removeAttribute('src');
            frame.removeAttribute('src');
            frame.hidden = images.hidden = error.hidden = true;
            unsupported.hidden = true;
            images.classList.remove('is-zoomed');
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = null;
        }

        function fail(message, version) {
            if (version !== generation) return;
            endKeepAlive();
            loading.hidden = true;
            frame.hidden = images.hidden = true;
            control('error-message').textContent = message;
            error.hidden = false;
            body.setAttribute('aria-busy', 'false');
        }

        function show(url, mime, version) {
            const loaded = () => {
                if (version !== generation) return;
                endKeepAlive();
                loading.hidden = true;
                body.setAttribute('aria-busy', 'false');
            };
            if (mime.startsWith('image/')) {
                image.onload = () => { if (version === generation) { loaded(); images.hidden = false; } };
                image.onerror = () => fail('The image could not be displayed. Try again or download the file.', version);
                image.src = url;
            } else {
                frame.onload = loaded;
                frame.onerror = () => fail('The PDF could not be displayed. Try opening it in a new tab or downloading it.', version);
                frame.hidden = false;
                frame.src = url;
            }
        }

        async function open(options, retry = false) {
            if (!retry) {
                if (!modal.classList.contains('open')) {
                    opener = document.activeElement;
                    previousOverflow = document.body.style.overflow;
                }
                if (suppliedBlobUrl && suppliedBlobUrl !== options.previewUrl) URL.revokeObjectURL(suppliedBlobUrl);
                suppliedBlobUrl = options.isBlob ? options.previewUrl : null;
                currentOptions = options;
            }
            reset();
            const version = generation;
            control('title').textContent = options.title || 'Document preview';
            control('subtitle').textContent = [options.vehicle, options.filename].filter(Boolean).join(' · ');
            control('audit').textContent = options.audit || '';
            const previewUrl = documentUrl(options.previewUrl, options.isBlob);
            const downloadUrl = documentUrl(options.downloadUrl || options.previewUrl, options.isBlob);
            control('new-tab').href = previewUrl || '#';
            control('new-tab').hidden = !previewUrl || options.previewSupported === false;
            control('download').href = downloadUrl || '#';
            control('download').download = options.filename || 'registration-document';
            control('download').hidden = !downloadUrl;
            const undoBtn = control('undo');
            if (undoBtn) {
                const undoFormId = options.undoForm || '';
                const undoFormEl = undoFormId ? document.getElementById(undoFormId) : null;
                if (undoFormEl) {
                    undoBtn.setAttribute('form', undoFormId);
                    undoBtn.hidden = false;
                } else {
                    undoBtn.removeAttribute('form');
                    undoBtn.hidden = true;
                }
            }
            loading.hidden = false;
            body.setAttribute('aria-busy', 'true');
            if (typeof window.GLSBackgroundLoading?.keepAlive === 'function') {
                releaseKeepAlive = window.GLSBackgroundLoading.keepAlive();
            }
            if (modal.parentElement && modal.parentElement !== document.body && typeof document.body?.appendChild === 'function') {
                document.body.appendChild(modal);
            }
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            control('close').focus();

            if (options.previewSupported === false) {
                if (!downloadUrl) return fail('This document does not have a valid download link. Refresh the page and try again.', version);
                endKeepAlive();
                loading.hidden = true;
                unsupported.hidden = false;
                body.setAttribute('aria-busy', 'false');
                return;
            }
            if (!previewUrl) return fail('This document does not have a valid preview link. Refresh the page and try again.', version);
            try {
                request = new AbortController();
                const response = await fetch(previewUrl, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/pdf,image/jpeg,image/png', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: request.signal,
                    cache: 'no-store',
                });
                if (version !== generation) return;
                if (response.status === 404) throw new Error('The saved file is missing from document storage. Ask the LTO team to restore it from a backup or upload it again.');
                if (response.status === 401 || response.status === 419 || response.redirected) throw new Error('Your session may have expired. Refresh the page, sign in, and try again.');
                if (response.status === 403) throw new Error('Your account does not have permission to preview this document.');
                if (!response.ok) throw new Error('Document storage is unavailable. Try again in a moment.');
                const blob = await response.blob();
                if (version !== generation) return;
                let mime = (blob.type || response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
                if (options.isBlob && (!mime || mime === 'application/octet-stream')) {
                    // Some browsers leave the MIME type of a locally selected
                    // file empty. Only staged files may use this fallback.
                    const extension = (options.filename || '').split('.').pop().toLowerCase();
                    mime = options.mime || ({ pdf: 'application/pdf', jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png' })[extension];
                }
                if (!allowedTypes.has(mime)) throw new Error('The server did not return a supported PDF, JPG or PNG document. Refresh the page and try again.');
                if (!blob.size) throw new Error('The saved file is empty. Ask the LTO team to upload it again.');
                objectUrl = URL.createObjectURL(blob.type === mime ? blob : blob.slice(0, blob.size, mime));
                show(objectUrl, mime, version);
            } catch (exception) {
                if (exception.name !== 'AbortError') fail(exception instanceof TypeError
                    ? 'The document could not be fetched. Check your connection and try again.'
                    : exception.message, version);
            }
        }

        function close() {
            if (!modal.classList.contains('open')) return;
            reset();
            loading.hidden = true;
            body.setAttribute('aria-busy', 'false');
            if (suppliedBlobUrl) URL.revokeObjectURL(suppliedBlobUrl);
            suppliedBlobUrl = null;
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = previousOverflow || '';
            if (opener?.isConnected) opener.focus();
        }

        modal.querySelectorAll('[data-viewer-close]').forEach(button => button.addEventListener('click', close));
        control('retry').addEventListener('click', () => open(currentOptions, true));
        image.addEventListener('click', () => images.classList.toggle('is-zoomed'));
        const instance = { open, close, isOpen: () => modal.classList.contains('open') };
        modalInstances.set(modal, instance);
        viewers.set(context, instance);
        return instance;
    }

    // Staged OR/CR attachments use this existing API as well as saved documents.
    window.openRfpDocumentViewer = options => viewer('rfp')?.open(options);
    window.closeRfpDocumentViewer = () => viewer('rfp')?.close();
    window.openLtoDocumentViewer = options => viewer('lto')?.open(options);

    document.addEventListener('click', event => {
        const closeButton = event.target?.closest?.('[data-viewer-close]');
        if (closeButton) {
            const modal = closeButton.closest?.('[data-document-viewer]');
            if (modal && modal.classList?.contains?.('open')) {
                event.preventDefault();
                const instance = modalInstances.get(modal) || viewer(modal.dataset?.documentViewer || 'lto');
                if (instance?.isOpen?.()) {
                    instance.close();
                } else {
                    modal.classList.remove('open');
                    modal.setAttribute('aria-hidden', 'true');
                    document.body.style.overflow = '';
                }
                return;
            }
        }
        const trigger = event.target?.closest?.('.rfp-doc-preview-trigger, .lto-doc-preview-trigger, .transfer-doc-preview-trigger, .dealer-receipt-doc-preview-trigger');
        if (!trigger) return;
        const context = trigger.classList.contains('dealer-receipt-doc-preview-trigger') ? 'dealer-receipt'
            : trigger.classList.contains('rfp-doc-preview-trigger') ? 'rfp'
            : (trigger.classList.contains('transfer-doc-preview-trigger') ? 'transfer' : 'lto');
        const instance = viewer(context);
        if (!instance) return;
        event.preventDefault();
        instance.open({
            previewUrl: trigger.dataset.previewUrl || trigger.href,
            downloadUrl: trigger.dataset.downloadUrl,
            title: trigger.dataset.docTitle,
            filename: trigger.dataset.filename,
            vehicle: trigger.dataset.docVehicle,
            audit: trigger.dataset.audit,
            undoForm: trigger.dataset.undoForm || '',
            previewSupported: trigger.dataset.previewSupported !== 'false',
            isBlob: false,
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        let closedAny = false;
        viewers.forEach(instance => {
            if (instance.isOpen?.()) {
                instance.close();
                closedAny = true;
            }
        });
        if (closedAny) {
            event.preventDefault?.();
            event.stopImmediatePropagation?.();
        }
    });
})();
