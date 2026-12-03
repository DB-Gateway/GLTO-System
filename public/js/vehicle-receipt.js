(() => {
    'use strict';

    const modal = document.getElementById('vehicle-receipt-modal');
    if (!modal) return;
    const frame = modal.querySelector('[data-receipt-frame]');
    const printButton = modal.querySelector('[data-receipt-print]');
    const download = modal.querySelector('[data-receipt-download]');
    const status = modal.querySelector('[data-receipt-status]');
    let opener;
    let previousOverflow;
    let loadTimer;
    let generation = 0;
    let isOpen = false;
    let expectedUrl;
    let draft;

    function readDraft(trigger) {
        if (!trigger.dataset.receiptDraftForm) return null;
        const form = document.getElementById(trigger.dataset.receiptDraftForm);
        const fields = form?.querySelector('[data-checklist-fieldset]');
        if (!fields || fields.disabled) return null;

        return {
            _token: form.querySelector('[name="_token"]').value,
            receipt_remarks: form.elements.namedItem('receipt_remarks').value,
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
    download.addEventListener('click', event => {
        if (!draft || !download.href) return;
        event.preventDefault();
        submitDraft(download.href, '_self');
    });
    modal.querySelectorAll('[data-receipt-close]').forEach(button => button.addEventListener('click', close));
    modal.addEventListener('gls:dialog-closed', close);
    document.addEventListener('keydown', handleKey, true);
})();
