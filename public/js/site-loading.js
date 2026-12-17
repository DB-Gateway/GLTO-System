(() => {
    'use strict';
    if (window.GLSLoading) return;

    const tasks = new Set();
    const indicators = new Map();
    let activations = new WeakMap();
    const navigationToken = { control: null };
    let navigating = false;
    let sidebarNavigationPending = false;
    let lastAction = null;
    let releaseBackgroundKeepAlive = null;

    let beforeUnloadBound = false;
    let navBarEl = null;

    function showNavBar() {
        try {
            if (!document.body || typeof document.createElement !== 'function') return;
            if (!navBarEl || !navBarEl.isConnected) {
                navBarEl = document.getElementById('glsTopNavProgress');
                if (!navBarEl) {
                    navBarEl = document.createElement('div');
                    navBarEl.id = 'glsTopNavProgress';
                    navBarEl.className = 'gls-nav-progress';
                    navBarEl.setAttribute('aria-hidden', 'true');
                    document.body.appendChild(navBarEl);
                }
            }
            navBarEl.classList.remove('is-done');
            navBarEl.classList.add('is-active');
        } catch (_) {
            // Synthetic DOM environments may omit body/classList.
        }
    }

    function hideNavBar() {
        if (!navBarEl) return;
        navBarEl.classList.remove('is-active', 'is-done');
    }

    function onBeforeUnload(event) {
        // A browser Leave/Stay warning owns interaction while open. Staying on
        // an import with unsaved files emits no pageshow, so release that navigation.
        queueMicrotask(() => { if (event.defaultPrevented && (navigating || sidebarNavigationPending)) cancelNavigation(); });
    }

    function syncBeforeUnloadListener() {
        const shouldListen = navigating || sidebarNavigationPending;
        if (shouldListen && !beforeUnloadBound) {
            window.addEventListener('beforeunload', onBeforeUnload);
            beforeUnloadBound = true;
        } else if (!shouldListen && beforeUnloadBound) {
            window.removeEventListener('beforeunload', onBeforeUnload);
            beforeUnloadBound = false;
        }
    }

    function busy() {
        return navigating || tasks.size > 0;
    }

    function hasBackgroundWork() {
        // Only hold a Web Lock for active mutations/uploads, NOT for plain page navigations
        // (an active Web Lock during unload disables Chromium/Firefox BFCache).
        return tasks.size > (tasks.has(navigationToken) ? 1 : 0);
    }

    function syncBackgroundKeepAlive() {
        if (hasBackgroundWork()) {
            if (!releaseBackgroundKeepAlive && typeof window.GLSBackgroundLoading?.keepAlive === 'function') {
                releaseBackgroundKeepAlive = window.GLSBackgroundLoading.keepAlive();
            }
        } else if (releaseBackgroundKeepAlive) {
            const release = releaseBackgroundKeepAlive;
            releaseBackgroundKeepAlive = null;
            release();
        }
    }

    function scheduleMacrotask(callback) {
        if (typeof window.GLSBackgroundLoading?.setTimeout === 'function') {
            window.GLSBackgroundLoading.setTimeout(callback, 0);
            return;
        }
        setTimeout(callback, 0);
    }

    function exempt(target) {
        return Boolean(target?.closest?.('[data-loading-exempt], #gatewaySidebar, .gateway-topbar, #mobileMenuButton, #mobileMenuOverlay'));
    }

    function nonNavigatingRowChild(target, row) {
        if (!target?.closest) return false;
        const ignored = target.closest('input, select, textarea, label, summary, details, form, [role="button"], [role="switch"], [role="checkbox"], [role="menuitem"], [role="separator"], [data-row-resizer], [data-static-status-badge], [data-transmittal-dropdown], [data-bank-transmittal-control], .unified-row-actions');
        if (ignored && ignored !== row && row.contains(ignored)) return true;
        const selectionCell = target.closest('td[data-unit-selection-cell]');
        return Boolean(selectionCell && row.contains(selectionCell) && selectionCell.querySelector?.('input[type="checkbox"]'));
    }

    function actionControl(preferred) {
        const control = preferred || lastAction || document.activeElement?.closest?.('button, a[href], input[type="submit"]');
        if (!control || exempt(control)) return null;
        if (control.tagName === 'TR') {
            return control.hasAttribute('data-row-href') ? control : control.querySelector('a[href]');
        }
        return control;
    }

    function render() {
        const active = new Set(Array.from(tasks, token => token.control).filter(Boolean));
        for (const [control, previousBusy] of indicators) {
            if (active.has(control)) continue;
            control.removeAttribute('data-gls-loading');
            if (control.getAttribute('aria-busy') === 'true') {
                if (previousBusy === null) control.removeAttribute('aria-busy');
                else control.setAttribute('aria-busy', previousBusy);
            }
            indicators.delete(control);
        }
        for (const control of active) {
            if (indicators.has(control)) continue;
            indicators.set(control, control.getAttribute('aria-busy'));
            control.setAttribute('data-gls-loading', 'true');
            control.setAttribute('aria-busy', 'true');
        }
        syncBackgroundKeepAlive();
    }

    function begin(message, preferred) {
        const token = { control: actionControl(preferred) };
        tasks.add(token);
        render();
        return () => {
            if (tasks.delete(token)) render();
        };
    }

    function navigation(message, preferred) {
        if (navigating) return false;
        navigating = true;
        navigationToken.control = actionControl(preferred);
        tasks.add(navigationToken);
        syncBeforeUnloadListener();
        showNavBar();
        render();
        return true;
    }

    function cancelNavigation() {
        navigating = false;
        sidebarNavigationPending = false;
        tasks.delete(navigationToken);
        syncBeforeUnloadListener();
        hideNavBar();
        render();
    }

    function reset() {
        navigating = false;
        sidebarNavigationPending = false;
        tasks.clear();
        activations = new WeakMap();
        lastAction = null;
        syncBeforeUnloadListener();
        hideNavBar();
        render();
    }

    window.GLSLoading = Object.freeze({ begin, navigation, reset, get busy() { return busy(); }, get leaving() { return navigating || sidebarNavigationPending; } });

    function stop(event) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }

    function safeDialogControl(target) {
        if (target?.closest?.('.gls-system-dialog[open], .rfp-validation-modal[open]')) return true;
        const viewerClose = target?.closest?.('[data-viewer-close]');
        return Boolean(viewerClose && viewerClose.closest?.('.document-viewer')?.classList?.contains?.('open'));
    }

    function modified(event) {
        return (event.button !== undefined && event.button !== 0)
            || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey;
    }

    // Suppress rapid repeated activation before any page-specific click handlers run.
    document.addEventListener('click', event => {
        if (exempt(event.target)) return;
        // Export handlers activate their download link immediately after reading the response body.
        if (event.isTrusted === false && event.target?.closest?.('a[download]')) return;
        if (busy() && !safeDialogControl(event.target)) {
            stop(event);
            return;
        }
        if (modified(event)) return;
        let control = event.target?.closest?.('a[href], button, input[type="submit"], input[type="image"], [data-row-href]');
        if (control?.hasAttribute?.('data-row-href') && nonNavigatingRowChild(event.target, control)) {
            control = null;
        }
        if (!safeDialogControl(event.target)) lastAction = control || null;
        if (!control || control.closest('[data-allow-repeat]')) return;
        const now = performance.now();
        const last = activations.get(control);
        if (last !== undefined && now - last < 500) {
            stop(event);
            return;
        }
        activations.set(control, now);
    }, true);

    function internalUrl(value) {
        try {
            const url = new URL(value, window.location.href);
            return /^https?:$/.test(url.protocol) && url.origin === window.location.origin ? url : null;
        } catch (_) {
            return null;
        }
    }

    function isDownloadUrl(url) {
        if (!url) return false;
        return /(?:^|\/)(?:export|download|pdf)(?:\/|$)/i.test(url.pathname)
            || url.searchParams.get('download') === '1';
    }

    function navigatesHere(target) {
        return !target || target.toLowerCase() === '_self';
    }

    document.addEventListener('click', event => {
        if (event.defaultPrevented || modified(event)) return;
        const link = event.target?.closest?.('a[href]');
        if (!link || link.closest('[data-loading-skip]') || link.hasAttribute('download') || !navigatesHere(link.target)) return;
        const href = link.getAttribute('href');
        if (!href || href.startsWith('#')) return;
        const url = internalUrl(link.href);
        const current = new URL(window.location.href);
        if (!url || isDownloadUrl(url) || (url.pathname === current.pathname && url.search === current.search && url.hash)) return;
        if (exempt(event.target)) {
            sidebarNavigationPending = true;
            syncBeforeUnloadListener();
            showNavBar();
            return;
        }
        if (!navigation('Loading the next page...', link)) {
            stop(event);
            return;
        }
        // A later delegated handler may turn this link into an in-page action.
        queueMicrotask(() => { if (event.defaultPrevented && navigating) reset(); });
    });

    document.addEventListener('submit', event => {
        // Confirmations/validation can resubmit only after the previous request completes.
        if (busy() && !exempt(event.target)) stop(event);
    }, true);

    function ordinaryForm(form, submitter) {
        const target = submitter?.getAttribute('formtarget') || form.target;
        const method = submitter?.getAttribute('formmethod') || form.method;
        const action = submitter?.getAttribute('formaction') || form.getAttribute?.('action') || form.action;
        const url = action ? internalUrl(action) : null;
        return !exempt(form) && !form.closest('[data-loading-skip]') && !isDownloadUrl(url) && navigatesHere(target) && String(method).toLowerCase() !== 'dialog';
    }

    document.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (exempt(event.target)) {
            sidebarNavigationPending = true;
            syncBeforeUnloadListener();
            showNavBar();
            return;
        }
        if (!ordinaryForm(event.target, event.submitter)) return;
        if (!navigation('Generating your request...', event.submitter || event.target.querySelector('button[type="submit"], input[type="submit"]'))) {
            stop(event);
            return;
        }
        // Keep all successful controls intact, including the clicked button's name/value.
        queueMicrotask(() => { if (event.defaultPrevented && navigating) reset(); });
    });

    // Legacy code and auto-submitting filters use submit(), which emits no submit event.
    const nativeSubmit = window.HTMLFormElement?.prototype.submit;
    if (nativeSubmit) {
        window.HTMLFormElement.prototype.submit = function(...args) {
            if (exempt(this)) {
                sidebarNavigationPending = true;
                syncBeforeUnloadListener();
                showNavBar();
            }
            if (ordinaryForm(this) && !navigation('Generating your request...', this.querySelector('button[type="submit"], input[type="submit"]'))) return;
            try {
                return nativeSubmit.apply(this, args);
            } catch (error) {
                reset();
                throw error;
            }
        };
    }

    // Track user-facing writes. Searches and saved layout preferences stay interactive.
    const originalFetch = window.fetch;
    if (typeof originalFetch === 'function') {
        window.fetch = function(input, options = {}) {
            const method = String(options.method || input?.method || 'GET').toUpperCase();
            const url = internalUrl(typeof input === 'string' || input instanceof URL ? input : input?.url);
            if (!url || ['GET', 'HEAD', 'OPTIONS'].includes(method) || options.keepalive || input?.keepalive || options.glsLoading === false) {
                return originalFetch.call(this, input, options);
            }
            const finish = begin('Saving your changes...');
            let readers = 0;
            const release = () => scheduleMacrotask(() => { if (readers === 0) finish(); });
            let request;
            try {
                request = originalFetch.call(this, input, options);
            } catch (error) {
                finish();
                throw error;
            }
            return Promise.resolve(request).then(response => {
                // fetch resolves at headers; keep the lock while callers consume JSON/files.
                for (const name of ['json', 'text', 'blob', 'arrayBuffer', 'formData']) {
                    const read = response[name];
                    if (typeof read !== 'function') continue;
                    try {
                        response[name] = function(...args) {
                            readers++;
                            let body;
                            try { body = read.apply(this, args); }
                            catch (error) { readers--; release(); throw error; }
                            return Promise.resolve(body).finally(() => { readers--; release(); });
                        };
                    } catch (_) {
                        // A non-extensible response still releases after the network request.
                    }
                }
                release();
                return response;
            }, error => {
                finish();
                throw error;
            });
        };
    }

    window.addEventListener('pageshow', reset);
    window.addEventListener('pagehide', reset);
})();
