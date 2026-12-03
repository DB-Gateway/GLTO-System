(() => {
    document.querySelectorAll('.transmittal-signed-upload-form').forEach(form => {
        if (form.dataset.transmittalUploadBound === 'true') return;
        form.dataset.transmittalUploadBound = 'true';

        const input = form.querySelector('input[type="file"][name="document"]');
        const zone = form.closest('.rfp-registration-file');
        const status = form.querySelector('[data-transmittal-upload-status]');
        if (!input || !zone || !status) return;

        let depth = 0;
        const isFileDrag = event => Array.from(event.dataTransfer?.types || []).includes('Files');
        const reset = () => {
            depth = 0;
            zone.classList.remove('is-dragging');
        };
        const showStatus = (message, error = false) => {
            status.textContent = message;
            status.classList.toggle('rfp-registration-drop-error', error);
        };
        input.addEventListener('change', () => {
            showStatus(input.files?.[0] ? `Selected: ${input.files[0].name}` : '');
            if (input.files?.[0]) {
                globalThis.window?.GLSViewSnap?.snap?.(zone, { block: 'nearest' });
            }
        });
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            const stepContainer = form.closest?.('[data-transmittal-document-step]');
            const plateStep = form.closest?.('[data-transmittal-plate-step]');
            const selector = stepContainer
                ? `[data-transmittal-document-step="${stepContainer.dataset.transmittalDocumentStep}"]`
                : (plateStep ? '[data-transmittal-plate-step]' : '#signedTransmittal');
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
                showStatus('Please drop one signed scan at a time.', true);
                return;
            }
            const file = files[0];
            if (!/\.(pdf|jpe?g|png)$/i.test(file.name) ||
                (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
                showStatus('Please choose a PDF, JPG, or PNG file.', true);
                return;
            }
            if (file.size > 10 * 1024 * 1024) {
                showStatus('The signed scan must be no larger than 10 MB.', true);
                return;
            }
            input.files = files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    });

    document.querySelectorAll('.transmittal-step-container--locked').forEach(lockedStep => {
        lockedStep.addEventListener('click', () => {
            globalThis.window?.GLSViewSnap?.snap?.(lockedStep, { block: 'center' });
        });
    });
})();
