@once
<script>
(() => {
    const modal = document.getElementById('rfp-document-modal');
    const modals = typeof document.querySelectorAll === 'function'
        ? [...document.querySelectorAll('[data-rfp-document-modal]')]
        : [];
    if (!modals.length && modal) modals.push(modal);
    if (!modals.length) return;

    const bindRfpModal = currentModal => {
        const openSelector = currentModal.id ? `[data-rfp-document-open="${currentModal.id}"]` : '[data-rfp-document-open]';
        const openButton = document.querySelector(openSelector) || (currentModal === modal ? document.querySelector('[data-rfp-document-open]') : null);
        if (!openButton || currentModal.dataset.rfpModalBound === '1') return;
        currentModal.dataset.rfpModalBound = '1';

        const closeButtons = currentModal.querySelectorAll('[data-rfp-document-close]');
        const orientationToggle = currentModal.querySelector('[data-rfp-orientation-toggle]');
        const orientationLabel = currentModal.querySelector('[data-rfp-orientation-label]');
        const modalCard = currentModal.querySelector('.rfp-document-modal-card');
        const documentPaper = currentModal.querySelector('.rfp-document');
        const exportLink = currentModal.querySelector('[data-rfp-export-link]');
        const printLink = currentModal.querySelector('[data-rfp-print-link]');
        let isLandscape = false;

        const toggleClass = (el, cls, active) => {
            if (!el?.classList) return;
            if (active) el.classList.add(cls);
            else el.classList.remove(cls);
        };
        const syncOrientation = () => {
            if (orientationToggle) {
                orientationToggle.setAttribute('aria-pressed', String(isLandscape));
                toggleClass(orientationToggle, 'is-landscape-active', isLandscape);
            }
            if (orientationLabel) orientationLabel.textContent = isLandscape ? 'Portrait' : 'Landscape';
            toggleClass(modalCard, 'is-landscape', isLandscape);
            toggleClass(documentPaper, 'is-landscape', isLandscape);
            [exportLink, printLink].forEach(link => {
                if (!link || typeof link.getAttribute !== 'function') return;
                const base = link.dataset?.baseUrl || link.getAttribute('href') || '';
                if (!base) return;
                try {
                    const url = new URL(base, window.location.origin);
                    if (isLandscape) url.searchParams.set('orientation', 'landscape');
                    else url.searchParams.delete('orientation');
                    link.setAttribute('href', url.toString());
                } catch {
                    link.setAttribute('href', isLandscape ? `${base}${base.includes('?') ? '&' : '?'}orientation=landscape` : base);
                }
            });
            const styleId = `rfpModalOrientationPrintStyle-${currentModal.id || 'default'}`;
            let styleEl = document.getElementById(styleId);
            if (isLandscape) {
                if (!styleEl && typeof document.createElement === 'function' && document.head) {
                    styleEl = document.createElement('style');
                    styleEl.id = styleId;
                    document.head.appendChild(styleEl);
                }
                if (styleEl) {
                    styleEl.textContent = '@media print { @page rfp-landscape { size: A4 landscape; margin: 10mm 12mm; } .rfp-document.is-landscape .rfp-page-break { page: rfp-landscape; } }';
                }
            } else {
                styleEl?.remove?.();
            }
        };

        orientationToggle?.addEventListener('click', () => {
            isLandscape = !isLandscape;
            syncOrientation();
        });

        const open = () => {
            currentModal.classList.add('open');
            openButton.setAttribute('aria-expanded', 'true');
            currentModal.querySelector('[data-rfp-document-close]')?.focus();
        };
        const close = () => {
            currentModal.classList.remove('open');
            openButton.setAttribute('aria-expanded', 'false');
            openButton.focus();
        };

        openButton.addEventListener('click', open);
        closeButtons.forEach(button => button.addEventListener('click', close));
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && currentModal.classList.contains('open')) close();
        });
    };

    modals.forEach(bindRfpModal);
})();
</script>
@endonce
