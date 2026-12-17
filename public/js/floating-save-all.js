(() => {
    'use strict';

    const FLOATING_SELECTOR = '.gls-save-all-floating';
    const PROGRESS_DIALOG_SELECTOR = 'dialog.rfp-upload-progress-modal[open], dialog.gls-global-upload-modal[open]';
    const STACK_GAP = 12;

    function isFloatingVisible(el) {
        if (!el || !el.isConnected || el.hidden) return false;
        if (el.closest && el.closest('[hidden]')) return false;
        if (el.style?.display === 'none') return false;
        if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function') {
            try {
                const style = window.getComputedStyle(el);
                if (style && (style.display === 'none' || style.visibility === 'hidden')) {
                    return false;
                }
            } catch {
                // Ignore incomplete getComputedStyle in synthetic DOMs.
            }
        }
        return true;
    }

    function hasOpenProgressDialog() {
        try {
            return Boolean(document.querySelector(PROGRESS_DIALOG_SELECTOR));
        } catch {
            return false;
        }
    }

    function syncStack() {
        const modals = Array.from(document.querySelectorAll(FLOATING_SELECTOR));
        if (!modals.length) return;
        const progressOpen = hasOpenProgressDialog();
        const visible = [];
        const hidden = [];
        for (const el of modals) {
            if (isFloatingVisible(el)) visible.push(el);
            else hidden.push(el);
        }
        // Batch DOM height reads before writes to avoid forced synchronous reflows.
        const heights = visible.map(el => (typeof el.getBoundingClientRect === 'function'
            ? Math.round(el.getBoundingClientRect().height || 0)
            : 0));
        hidden.forEach(el => {
            if (el.classList.contains('is-yielded')) el.classList.remove('is-yielded');
            if (el.style?.getPropertyValue?.('--gls-floating-offset')) {
                el.style.removeProperty('--gls-floating-offset');
            }
        });
        let offset = 0;
        visible.forEach((el, idx) => {
            if (el.classList.contains('is-yielded') !== progressOpen) {
                el.classList.toggle('is-yielded', progressOpen);
            }
            const nextOffset = `${offset}px`;
            if (el.style?.getPropertyValue?.('--gls-floating-offset') !== nextOffset) {
                el.style.setProperty('--gls-floating-offset', nextOffset);
            }
            const height = heights[idx];
            offset += (height > 0 ? height : 104) + STACK_GAP;
        });
    }

    function toggleMinimize(button) {
        const floating = button.closest(FLOATING_SELECTOR);
        if (!floating) return;
        const minimized = floating.classList.toggle('is-minimized');
        button.setAttribute('aria-expanded', String(!minimized));
        button.textContent = minimized ? '+' : '−';
        const label = minimized ? 'Expand Save all panel' : 'Minimize Save all panel';
        button.setAttribute('aria-label', label);
        button.title = label;
        syncStack();
    }

    document.addEventListener('click', event => {
        const btn = event.target?.closest?.('[data-floating-save-all-minimize]');
        if (!btn) return;
        event.preventDefault();
        toggleMinimize(btn);
    });

    let syncScheduled = false;
    function scheduleSync() {
        if (syncScheduled) return;
        syncScheduled = true;
        const run = () => {
            syncScheduled = false;
            syncStack();
        };
        if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
            window.requestAnimationFrame(run);
        } else {
            setTimeout(run, 0);
        }
    }

    let observerStarted = false;
    function initFloatingObserver() {
        syncStack();
        if (observerStarted || !document.querySelector(FLOATING_SELECTOR)) return;
        if (typeof MutationObserver === 'function' && document.documentElement) {
            observerStarted = true;
            const observer = new MutationObserver(mutations => {
                for (const mutation of mutations) {
                    const target = mutation.target;
                    if (!target || target.nodeType !== 1) continue;
                    if (
                        target.matches?.(FLOATING_SELECTOR)
                        || target.matches?.('dialog.rfp-upload-progress-modal, dialog.gls-global-upload-modal')
                    ) {
                        scheduleSync();
                        return;
                    }
                }
            });
            observer.observe(document.documentElement, {
                subtree: true,
                attributes: true,
                attributeFilter: ['style', 'hidden', 'class', 'open'],
            });
        }
    }

    if (typeof window !== 'undefined') {
        window.addEventListener('resize', scheduleSync, { passive: true });
        window.GLSFloatingSaveAll = Object.freeze({
            syncStack,
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initFloatingObserver, { once: true });
    } else {
        initFloatingObserver();
    }
})();
