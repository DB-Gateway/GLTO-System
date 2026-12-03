(() => {
    'use strict';

    const INTERACTIVE_SELECTOR = [
        'a[href]',
        'button',
        'input',
        'select',
        'textarea',
        'label',
        'summary',
        'details',
        'form',
        '[role="button"]',
        '[role="switch"]',
        '[role="checkbox"]',
        '[role="menuitem"]',
        '[role="separator"]',
        '[data-row-resizer]',
        '[data-static-status-badge]',
        '[data-transmittal-dropdown]',
        '[data-bank-transmittal-control]',
        '.unified-row-actions',
    ].join(', ');

    let pointerStart = null;

    function isInteractiveTarget(target, row) {
        if (!target || typeof target.closest !== 'function') return false;
        const interactive = target.closest(INTERACTIVE_SELECTOR);
        if (interactive && interactive !== row && row.contains(interactive)) {
            return true;
        }
        const selectionCell = target.closest('td[data-unit-selection-cell]');
        if (selectionCell && row.contains(selectionCell) && selectionCell.querySelector?.('input[type="checkbox"]')) {
            return true;
        }
        return false;
    }

    function hasTextSelection() {
        const selection = window.getSelection?.();
        return Boolean(selection && !selection.isCollapsed && String(selection.toString() || '').trim().length > 0);
    }

    function isResizingOrReordering() {
        const root = document.documentElement;
        if (!root?.classList) return false;
        return Boolean(
            root.classList.contains('is-resizing-rows')
            || root.classList.contains('is-resizing-columns')
            || root.classList.contains('is-reordering-columns')
            || root.classList.contains('is-resizing-table-width')
            || root.classList.contains('is-resizing-table-height')
            || root.classList.contains('is-resizing-table-both')
        );
    }

    function navigate(row, openInNewTab) {
        const href = row.dataset?.rowHref || row.getAttribute('data-row-href');
        if (!href || href === '#') return;

        if (openInNewTab) {
            window.open(href, '_blank', 'noopener');
            return;
        }

        if (window.GLSLoading && !window.GLSLoading.navigation('Loading the next page...', row)) {
            return;
        }

        window.location.href = href;
    }

    document.addEventListener('pointerdown', event => {
        if (event.button !== 0 && event.button !== 1) {
            pointerStart = null;
            return;
        }
        pointerStart = { x: event.clientX, y: event.clientY };
    }, true);

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.shiftKey || event.altKey) return;
        const row = event.target?.closest?.('tr[data-row-href]');
        if (!row) return;
        const href = row.dataset?.rowHref || row.getAttribute('data-row-href');
        if (!href || href === '#') return;
        if (isResizingOrReordering() || isInteractiveTarget(event.target, row)) return;

        if (pointerStart && Math.hypot(event.clientX - pointerStart.x, event.clientY - pointerStart.y) > 5) {
            return;
        }
        if (hasTextSelection()) return;

        navigate(row, event.ctrlKey || event.metaKey);
    });

    document.addEventListener('auxclick', event => {
        if (event.defaultPrevented || event.button !== 1) return;
        const row = event.target?.closest?.('tr[data-row-href]');
        if (!row) return;
        const href = row.dataset?.rowHref || row.getAttribute('data-row-href');
        if (!href || href === '#') return;
        if (isResizingOrReordering() || isInteractiveTarget(event.target, row)) return;

        event.preventDefault();
        navigate(row, true);
    });

    document.addEventListener('keydown', event => {
        if (event.defaultPrevented || event.key !== 'Enter') return;
        const row = event.target;
        if (!row || row.tagName !== 'TR' || !row.hasAttribute('data-row-href')) return;
        if (event.shiftKey || event.altKey) return;
        navigate(row, event.ctrlKey || event.metaKey);
    });
})();
