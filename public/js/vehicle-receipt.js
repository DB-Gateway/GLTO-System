(() => {
    'use strict';

    const modal = document.getElementById('vehicle-receipt-modal');
    if (!modal) return;
    const frame = modal.querySelector('[data-receipt-frame]');
    const printButton = modal.querySelector('[data-receipt-print]');
    const download = modal.querySelector('[data-receipt-download]');
    const status = modal.querySelector('[data-receipt-status]');
    const loadingOverlay = modal.querySelector('[data-receipt-loading]');
    const loadingText = modal.querySelector('[data-receipt-loading-text]');
    let opener;
    let previousOverflow;
    let loadTimer;
    let downloadTimer;
    let downloadAbortController = null;
    let downloading = false;
    let generation = 0;
    let isOpen = false;
    let expectedUrl;
    let draft;

    function setDownloadLoading(active, message = 'Generating PDF receipt...') {
        downloading = active;
        if (loadingOverlay) {
            loadingOverlay.hidden = !active;
        }
        if (loadingText && message) {
            loadingText.textContent = message;
        }
        if (active) {
            download.setAttribute('aria-disabled', 'true');
            download.setAttribute('data-gls-loading', 'true');
            download.setAttribute('aria-busy', 'true');
            status.textContent = message;
        } else {
            download.removeAttribute('data-gls-loading');
            download.removeAttribute('aria-busy');
            if (download.href && isOpen && !printButton.disabled) {
                download.removeAttribute('aria-disabled');
            }
        }
    }

    function parseDownloadFilename(headerValue) {
        if (!headerValue) return 'vehicle-receipt.pdf';
        const utfMatch = /filename\*=UTF-8''([^;]+)/i.exec(headerValue);
        if (utfMatch?.[1]) {
            try { return decodeURIComponent(utfMatch[1]).replace(/["/\\]/g, '').trim() || 'vehicle-receipt.pdf'; } catch {}
        }
        const basicMatch = /filename="?([^";]+)"?/i.exec(headerValue);
        if (basicMatch?.[1]) {
            return basicMatch[1].replace(/["/\\]/g, '').trim() || 'vehicle-receipt.pdf';
        }
        return 'vehicle-receipt.pdf';
    }

    function readDraft(trigger) {
        if (!trigger.dataset.receiptDraftForm) return null;
        const form = document.getElementById(trigger.dataset.receiptDraftForm);
        const fields = form?.querySelector('[data-checklist-fieldset]');
        if (!fields || fields.disabled) return null;
        const remarksField = form.elements.namedItem('receipt_remarks');

        return {
            _token: form.querySelector('[name="_token"]').value,
            receipt_remarks: remarksField ? remarksField.value : '',
            received_or: '0',
            received_cr_photocopy: '0',
            received_cr: '0',
            received_plate: '0',
            ...Object.fromEntries([...fields.querySelectorAll('[data-checklist-input]')]
                .map(input => [input.name, input.checked ? '1' : '0'])),
        };
    }

    function submitDraft(url, target) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = url;
        form.target = target;
        form.hidden = true;
        form.setAttribute?.('data-loading-skip', '');
        for (const [name, value] of Object.entries(draft)) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.append(input);
        }
        document.body.append(form);
        form.submit();
        form.remove();
    }

    function close() {
        if (!isOpen) return;
        isOpen = false;
        generation++;
        clearTimeout(loadTimer);
        clearTimeout(downloadTimer);
        if (downloadAbortController) {
            try { downloadAbortController.abort(); } catch {}
            downloadAbortController = null;
        }
        setDownloadLoading(false);
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = previousOverflow;
        frame.src = 'about:blank';
        draft = null;
        printButton.disabled = true;
        download.removeAttribute('href');
        download.setAttribute('aria-disabled', 'true');
        opener?.setAttribute('aria-expanded', 'false');
        opener?.focus({ preventScroll: true });
    }

    function handleKey(event) {
        if (!isOpen) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            close();
        } else if (event.key === 'Tab') {
            // Handle this dialog before the shared table-dialog keyboard handler.
            event.stopImmediatePropagation();
            const controls = [...modal.querySelectorAll('button:not([disabled]), a[href], iframe')];
            const first = controls[0], last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    }

    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-receipt-open]');
        if (!trigger || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (isOpen) close();
        opener = trigger;
        const documentsLink = modal.querySelector('[data-receipt-documents]');
        if (documentsLink) documentsLink.href = trigger.dataset.receiptDocumentsUrl;
        expectedUrl = trigger.href;
        draft = readDraft(trigger);
        previousOverflow = document.body.style.overflow;
        modal.querySelector('[data-receipt-subtitle]').textContent = `Vehicle ${trigger.dataset.receiptLabel} · Gateway New Vehicle Registration System`;
        status.textContent = 'Loading receipt...';
        printButton.disabled = true;
        download.removeAttribute('href');
        download.setAttribute('aria-disabled', 'true');
        modal.classList.add('open');
        isOpen = true;
        modal.setAttribute('aria-hidden', 'false');
        trigger.setAttribute('aria-expanded', 'true');
        document.body.style.overflow = 'hidden';
        modal.querySelector('[data-receipt-close]').focus();
        const currentGeneration = ++generation;
        clearTimeout(loadTimer);
        loadTimer = setTimeout(() => {
            if (currentGeneration === generation) status.textContent = 'The receipt is taking longer to load. Close and reopen the preview to try again.';
        }, 20000);
        if (draft) {
            const url = new URL(expectedUrl);
            url.searchParams.set('preview', currentGeneration);
            expectedUrl = url.href;
            submitDraft(expectedUrl, frame.name);
        } else {
            frame.src = expectedUrl;
        }
    });

    frame.addEventListener('load', async () => {
        if (!isOpen) return;
        const currentGeneration = generation;
        try {
            const receiptDocument = frame.contentDocument;
            // A previous receipt can finish loading after another row is opened.
            // Only the document requested by the current trigger may enable print.
            if (receiptDocument?.URL === 'about:blank') return;
            if (receiptDocument?.URL !== expectedUrl && receiptDocument?.querySelector('[data-vehicle-receipt]')) return;
            clearTimeout(loadTimer);
            if (!receiptDocument?.querySelector('[data-vehicle-receipt]')) throw new Error('Receipt unavailable');
            await Promise.all([...receiptDocument.images].map(img => img.complete ? Promise.resolve() : new Promise(resolve => {
                img.addEventListener('load', resolve, { once: true });
                img.addEventListener('error', resolve, { once: true });
            })));
            if (receiptDocument.fonts?.ready) await receiptDocument.fonts.ready;
            if (currentGeneration !== generation || !isOpen) return;
            receiptDocument.addEventListener('keydown', event => {
                if (event.key === 'Escape') handleKey(event);
            });
            printButton.disabled = false;
            download.href = opener.dataset.receiptPdf;
            download.removeAttribute('aria-disabled');
            status.textContent = 'Receipt ready. Download a PDF or print now.';
        } catch {
            if (currentGeneration !== generation || !isOpen) return;
            printButton.disabled = true;
            download.removeAttribute('href');
            download.setAttribute('aria-disabled', 'true');
            status.textContent = 'Receipt unavailable. Printing requires a registered request, physical plate availability, and both OR and CR on file. Close and reopen the preview to try again.';
        }
    });

    printButton.addEventListener('click', () => {
        if (printButton.disabled) return;
        try {
            frame.contentWindow.focus();
            frame.contentWindow.print();
        } catch {
            status.textContent = 'Printing could not start. Download the PDF to print your receipt.';
        }
    });
    download.addEventListener('click', async event => {
        if (!download.href || download.getAttribute('aria-disabled') === 'true' || downloading) {
            event.preventDefault();
            return;
        }

        const currentGeneration = generation;
        const canFetchBlob = typeof fetch === 'function' && typeof URL?.createObjectURL === 'function';
        if (!canFetchBlob) {
            if (!draft) return;
            event.preventDefault();
            setDownloadLoading(true);
            clearTimeout(downloadTimer);
            downloadTimer = setTimeout(() => {
                if (currentGeneration === generation && isOpen) {
                    setDownloadLoading(false);
                    status.textContent = 'Receipt ready. Download a PDF or print now.';
                }
            }, 4000);
            submitDraft(download.href, '_self');
            return;
        }

        event.preventDefault();
        setDownloadLoading(true);
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        downloadAbortController = controller;

        try {
            const headers = { Accept: 'application/pdf' };
            const options = {
                method: draft ? 'POST' : 'GET',
                credentials: 'same-origin',
                headers,
                glsLoading: false,
            };
            if (controller) options.signal = controller.signal;
            if (draft) {
                if (draft._token) headers['X-CSRF-TOKEN'] = draft._token;
                const body = new URLSearchParams();
                for (const [name, value] of Object.entries(draft)) {
                    body.append(name, value);
                }
                options.body = body;
            }

            const response = await fetch(download.href, options);
            const contentType = response.headers?.get?.('content-type') || '';
            if (!response.ok || (contentType && !contentType.toLowerCase().includes('pdf'))) {
                throw new Error('Receipt PDF download failed');
            }

            const blob = await response.blob();
            if (currentGeneration !== generation || !isOpen) return;

            const filename = parseDownloadFilename(response.headers?.get?.('content-disposition') || '');
            const objectUrl = URL.createObjectURL(blob);
            const tempLink = document.createElement('a');
            tempLink.href = objectUrl;
            tempLink.setAttribute('download', filename);
            tempLink.setAttribute('data-loading-skip', '');
            tempLink.hidden = true;
            document.body.append(tempLink);
            tempLink.click();
            tempLink.remove();
            setTimeout(() => {
                try { URL.revokeObjectURL?.(objectUrl); } catch {}
            }, 1000);

            setDownloadLoading(false);
            status.textContent = 'PDF downloaded.';
        } catch (error) {
            if (error?.name === 'AbortError' || currentGeneration !== generation || !isOpen) return;
            setDownloadLoading(false);
            status.textContent = 'Unable to download the PDF receipt. Please try again.';
        } finally {
            if (downloadAbortController === controller) {
                downloadAbortController = null;
            }
        }
    });
    modal.querySelectorAll('[data-receipt-close]').forEach(button => button.addEventListener('click', close));
    modal.addEventListener('gls:dialog-closed', close);
    document.addEventListener('keydown', handleKey, true);
})();
