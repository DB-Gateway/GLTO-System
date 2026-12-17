(() => {
    const STORAGE_KEY = 'gls:view-snap:pending';
    const DEFAULT_DURATION = 2200;
    const FADE_OUT_DURATION = 550;
    const TTL_MS = 30000;
    const HIGHLIGHT_CLASS = 'gls-snap-highlight';
    const TRANSITION_CLASS = 'gls-snap-transition';
    const FADE_OUT_CLASS = 'gls-snap-transition--out';
    const LEGACY_HIGHLIGHT_CLASS = 'is-highlighted';
    const timers = new WeakMap();
    const fadeTimers = new WeakMap();

    function prefersReducedMotion() {
        try {
            return Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        } catch {
            return false;
        }
    }

    function isInsideTable(el) {
        if (!el || el.nodeType !== 1) return false;
        const tag = (el.tagName || '').toUpperCase();
        if (
            tag === 'TABLE'
            || tag === 'THEAD'
            || tag === 'TBODY'
            || tag === 'TFOOT'
            || tag === 'TR'
            || tag === 'TD'
            || tag === 'TH'
            || tag === 'CAPTION'
            || tag === 'COLGROUP'
            || tag === 'COL'
        ) {
            return true;
        }
        if (typeof el.closest === 'function' && el.closest('table')) {
            return true;
        }
        return false;
    }

    function isElementVisible(el) {
        if (!el || el.nodeType !== 1 || !el.isConnected) return false;
        if (el.hidden) return false;
        if (typeof el.closest === 'function' && el.closest('[hidden]')) return false;
        if (typeof window.getComputedStyle === 'function') {
            try {
                const style = window.getComputedStyle(el);
                if (style && (style.display === 'none' || style.visibility === 'hidden')) return false;
            } catch {
                // Ignore mock environments with incomplete getComputedStyle
            }
        }
        return true;
    }

    function querySelectorSafe(selector) {
        if (typeof selector !== 'string') return null;
        const trimmed = selector.trim();
        if (!trimmed) return null;
        if (trimmed.startsWith('#') && !/[\s>+~[\].:]/.test(trimmed.slice(1))) {
            return document.getElementById(trimmed.slice(1));
        }
        try {
            return document.querySelector(trimmed);
        } catch {
            return null;
        }
    }

    function resolveElements(target) {
        if (!target) return [];
        const items = Array.isArray(target) || (typeof NodeList !== 'undefined' && target instanceof NodeList)
            ? [...target]
            : [target];
        const out = [];
        for (const item of items) {
            if (!item) continue;
            if (typeof item === 'string') {
                const found = querySelectorSafe(item);
                if (found && !out.includes(found)) out.push(found);
            } else if (item.nodeType === 1) {
                if (!out.includes(item)) out.push(item);
            }
        }
        return out.filter(el => isElementVisible(el) && !isInsideTable(el));
    }

    function cancelFadeTimer(el) {
        const fadeTimer = fadeTimers.get(el);
        if (fadeTimer) {
            clearTimeout(fadeTimer);
            fadeTimers.delete(el);
        }
    }

    function clearHighlight(el, options = {}) {
        const timer = timers.get(el);
        if (timer) {
            clearTimeout(timer);
            timers.delete(el);
        }
        cancelFadeTimer(el);

        const wasHighlighted = el.classList.contains(HIGHLIGHT_CLASS)
            || (el.classList.contains('rfp-registration-vehicle') && el.classList.contains(LEGACY_HIGHLIGHT_CLASS));
        const shouldFadeOut = options.fade !== false
            && wasHighlighted
            && el.classList.contains(TRANSITION_CLASS)
            && !prefersReducedMotion();

        if (shouldFadeOut) {
            el.classList.add(FADE_OUT_CLASS);
        } else {
            el.classList.remove(TRANSITION_CLASS, FADE_OUT_CLASS);
        }

        el.classList.remove(HIGHLIGHT_CLASS);
        if (el.classList.contains('rfp-registration-vehicle')) {
            el.classList.remove(LEGACY_HIGHLIGHT_CLASS);
        }

        if (shouldFadeOut) {
            const fadeTimer = setTimeout(() => {
                fadeTimers.delete(el);
                el.classList.remove(TRANSITION_CLASS, FADE_OUT_CLASS);
            }, FADE_OUT_DURATION);
            fadeTimers.set(el, fadeTimer);
        }
    }

    function highlight(target, options = {}) {
        const elements = resolveElements(target);
        if (!elements.length) return [];
        const duration = typeof options.duration === 'number' ? options.duration : DEFAULT_DURATION;
        const reducedMotion = prefersReducedMotion();

        // Phase 1: clear any active highlight/fade-out timers and prepare resting state
        for (const el of elements) {
            const existing = timers.get(el);
            if (existing) {
                clearTimeout(existing);
                timers.delete(el);
            }
            cancelFadeTimer(el);

            const isAlreadyHighlighted = el.classList.contains(HIGHLIGHT_CLASS)
                || (el.classList.contains('rfp-registration-vehicle') && el.classList.contains(LEGACY_HIGHLIGHT_CLASS));
            if (isAlreadyHighlighted) {
                el.classList.remove(TRANSITION_CLASS, FADE_OUT_CLASS, HIGHLIGHT_CLASS);
                if (el.classList.contains('rfp-registration-vehicle')) {
                    el.classList.remove(LEGACY_HIGHLIGHT_CLASS);
                }
            } else {
                el.classList.remove(FADE_OUT_CLASS);
            }
        }

        // Phase 2: commit resting style before applying highlight so fade-in animates on existing, newly inserted, and newly unhidden targets
        if (!reducedMotion) {
            for (const el of elements) {
                void el.offsetWidth;
            }
        }

        // Phase 3: apply smooth fade transition + blue highlight ring in sync across all targets
        for (const el of elements) {
            if (!reducedMotion) {
                el.classList.add(TRANSITION_CLASS);
            }
            el.classList.add(HIGHLIGHT_CLASS);
            if (el.classList.contains('rfp-registration-vehicle')) {
                el.classList.add(LEGACY_HIGHLIGHT_CLASS);
            }
            if (duration > 0) {
                const timer = setTimeout(() => {
                    clearHighlight(el, { fade: true });
                }, duration);
                timers.set(el, timer);
            }
        }
        return elements;
    }

    function isScrollableY(el) {
        if (!el || el === document.body || el === document.documentElement) return false;
        if (el.scrollHeight <= el.clientHeight + 1) return false;
        if (typeof window.getComputedStyle !== 'function') return false;
        try {
            const overflowY = window.getComputedStyle(el).overflowY;
            return overflowY === 'auto' || overflowY === 'scroll' || overflowY === 'overlay';
        } catch {
            return false;
        }
    }

    function isScrollableX(el) {
        if (!el || el === document.body || el === document.documentElement) return false;
        if (el.scrollWidth <= el.clientWidth + 1) return false;
        if (typeof window.getComputedStyle !== 'function') return false;
        try {
            const overflowX = window.getComputedStyle(el).overflowX;
            return overflowX === 'auto' || overflowX === 'scroll' || overflowX === 'overlay';
        } catch {
            return false;
        }
    }

    function getStickyHeaderOffset(container) {
        if (!container || typeof container.querySelector !== 'function') return 12;
        const thead = container.querySelector('table > thead');
        if (!thead) return 12;
        const th = thead.querySelector('th');
        if (!th || typeof window.getComputedStyle !== 'function') return 12;
        try {
            const pos = window.getComputedStyle(th).position;
            if (pos === 'sticky' || pos === 'fixed') {
                const rect = thead.getBoundingClientRect();
                if (rect && rect.height > 0) return Math.ceil(rect.height) + 12;
                return 54;
            }
        } catch {
            return 12;
        }
        return 12;
    }

    function getViewportStickyTopOffset() {
        if (typeof window.getComputedStyle !== 'function') return 16;
        try {
            const root = document.scrollingElement || document.documentElement;
            const scrollPadding = parseFloat(window.getComputedStyle(root).scrollPaddingTop) || 0;
            const topbar = document.querySelector('.gateway-topbar');
            const position = topbar && window.getComputedStyle(topbar).position;
            if (position === 'sticky' || position === 'fixed') {
                const topbarHeight = topbar.getBoundingClientRect().height;
                return Math.ceil(Math.max(scrollPadding, topbarHeight)) + 16;
            }
            return Math.ceil(scrollPadding) + 16;
        } catch {
            return 16;
        }
    }

    function isElementSticky(el) {
        if (!el || typeof window.getComputedStyle !== 'function') return false;
        try {
            const pos = window.getComputedStyle(el).position;
            return pos === 'sticky' || pos === 'fixed';
        } catch {
            return false;
        }
    }

    function scrollElementTo(container, top, left, behavior) {
        if (typeof container.scrollTo === 'function') {
            try {
                container.scrollTo({ top, left, behavior });
                return;
            } catch {
                // Fall back to direct property assignment in older/mock engines
            }
        }
        container.scrollTop = top;
        if (typeof left === 'number') container.scrollLeft = left;
    }

    function clamp(value, min, max) {
        return Math.max(min, Math.min(max, value));
    }

    function scrollToElement(el, options = {}) {
        if (!el) return;
        const behavior = prefersReducedMotion() || options.instant ? 'auto' : (options.behavior || 'smooth');
        const block = options.block || 'start';
        const padding = typeof options.padding === 'number' ? options.padding : 12;

        const hasRect = typeof el.getBoundingClientRect === 'function';
        const rect = hasRect ? el.getBoundingClientRect() : null;
        const hasRealLayout = Boolean(rect && (rect.height > 0 || rect.width > 0 || rect.top !== 0 || rect.bottom !== 0));

        if (!hasRealLayout) {
            if (typeof el.scrollIntoView === 'function') {
                try {
                    el.scrollIntoView({ behavior, block: block === 'nearest' ? 'nearest' : block });
                } catch {
                    el.scrollIntoView();
                }
            }
            return;
        }

        const ancestors = [];
        let node = el.parentElement;
        while (node && node !== document.body && node !== document.documentElement) {
            if (isScrollableY(node) || isScrollableX(node)) {
                ancestors.push(node);
            }
            node = node.parentElement;
        }

        let projectedDeltaY = 0;
        for (const ancestor of ancestors) {
            const ancestorRect = ancestor.getBoundingClientRect();
            let nextTop = ancestor.scrollTop;
            let nextLeft = ancestor.scrollLeft;

            if (isScrollableY(ancestor)) {
                const stickyTop = getStickyHeaderOffset(ancestor);
                const elTopInAncestor = (rect.top - projectedDeltaY) - ancestorRect.top;
                const elBottomInAncestor = (rect.bottom - projectedDeltaY) - ancestorRect.top;
                const availHeight = Math.max(40, ancestor.clientHeight - stickyTop - padding);
                const maxScrollTop = Math.max(0, ancestor.scrollHeight - ancestor.clientHeight);

                let desiredTop = stickyTop;
                if (block === 'center' && rect.height < availHeight) {
                    desiredTop = stickyTop + Math.floor((availHeight - rect.height) / 2);
                } else if (block === 'nearest') {
                    if (elTopInAncestor >= stickyTop && elBottomInAncestor <= ancestor.clientHeight - padding) {
                        desiredTop = elTopInAncestor;
                    } else if (elBottomInAncestor > ancestor.clientHeight - padding && rect.height < availHeight) {
                        desiredTop = ancestor.clientHeight - padding - rect.height;
                    }
                }

                const deltaY = elTopInAncestor - desiredTop;
                nextTop = clamp(ancestor.scrollTop + deltaY, 0, maxScrollTop);
                const actualDeltaY = nextTop - ancestor.scrollTop;
                projectedDeltaY += actualDeltaY;
            }

            if (isScrollableX(ancestor) && !isElementSticky(el)) {
                const elLeftInAncestor = rect.left - ancestorRect.left;
                const maxScrollLeft = Math.max(0, ancestor.scrollWidth - ancestor.clientWidth);
                if (elLeftInAncestor < padding || elLeftInAncestor > ancestor.clientWidth - 80) {
                    nextLeft = clamp(ancestor.scrollLeft + (elLeftInAncestor - padding), 0, maxScrollLeft);
                }
            }

            if (Math.abs(nextTop - ancestor.scrollTop) > 1 || Math.abs(nextLeft - ancestor.scrollLeft) > 1) {
                scrollElementTo(ancestor, nextTop, nextLeft, behavior);
            }
        }

        // Now coordinate window viewport scroll so the target (and its container) are clearly visible.
        const viewportHeight = window.innerHeight || document.documentElement.clientHeight || 0;
        if (viewportHeight > 0 && typeof window.scrollTo === 'function') {
            const topSafe = getViewportStickyTopOffset();
            const bottomSafe = viewportHeight - 24;
            const projectedTop = rect.top - projectedDeltaY;
            const visibleHeight = Math.min(rect.height || 160, Math.max(120, viewportHeight - topSafe - 48));
            const projectedVisibleBottom = projectedTop + visibleHeight;
            const currentWinY = window.scrollY ?? window.pageYOffset ?? 0;

            let desiredViewportTop = topSafe;
            if (block === 'center' && rect.height < (bottomSafe - topSafe)) {
                desiredViewportTop = topSafe + Math.floor(((bottomSafe - topSafe) - rect.height) / 2);
            }

            const outOfView = projectedTop < topSafe || projectedVisibleBottom > bottomSafe;
            const shouldScrollViewport = block === 'nearest'
                ? outOfView
                : (outOfView || Math.abs(projectedTop - desiredViewportTop) > 48);

            if (shouldScrollViewport) {
                const nextWinY = Math.max(0, Math.round(currentWinY + (projectedTop - desiredViewportTop)));
                if (Math.abs(nextWinY - currentWinY) > 2) {
                    try {
                        window.scrollTo({ top: nextWinY, behavior });
                    } catch {
                        window.scrollTo(0, nextWinY);
                    }
                }
            }
        }
    }

    function snap(target, options = {}) {
        const targets = resolveElements(target);
        if (!targets.length) return [];
        const scrollCandidates = options.scrollTarget ? resolveElements(options.scrollTarget) : targets;
        const primary = scrollCandidates[0] || targets[0];

        const runScroll = () => {
            if (!isElementVisible(primary)) return;
            scrollToElement(primary, options);
        };

        if (options.highlight !== false) {
            highlight(targets, options);
        }

        const delay = typeof options.delay === 'number' ? options.delay : 0;
        if (delay > 0) {
            setTimeout(runScroll, delay);
        } else if (options.immediate || typeof window.requestAnimationFrame !== 'function') {
            runScroll();
        } else {
            window.requestAnimationFrame(runScroll);
        }

        return targets;
    }

    function remember(target, options = {}) {
        const list = (Array.isArray(target) ? target : [target])
            .filter(item => typeof item === 'string' && item.trim() !== '')
            .map(item => item.trim());
        if (!list.length) return false;
        try {
            const payload = {
                targets: list,
                path: options.path !== undefined ? options.path : (window.location?.pathname || ''),
                matchAnyPath: Boolean(options.matchAnyPath),
                ts: Date.now(),
                options: {
                    block: options.block || 'start',
                    duration: typeof options.duration === 'number' ? options.duration : DEFAULT_DURATION,
                },
            };
            window.sessionStorage?.setItem(STORAGE_KEY, JSON.stringify(payload));
            return true;
        } catch {
            return false;
        }
    }

    function clearRemembered() {
        try {
            window.sessionStorage?.removeItem(STORAGE_KEY);
        } catch {
            // Ignore storage errors
        }
    }

    function consume() {
        let raw;
        try {
            raw = window.sessionStorage?.getItem(STORAGE_KEY);
        } catch {
            return false;
        }
        if (!raw) return false;
        let payload;
        try {
            payload = JSON.parse(raw);
        } catch {
            clearRemembered();
            return false;
        }
        if (!payload || !Array.isArray(payload.targets) || !payload.targets.length) {
            clearRemembered();
            return false;
        }
        if (Date.now() - (payload.ts || 0) > TTL_MS) {
            clearRemembered();
            return false;
        }
        const currentPath = window.location?.pathname || '';
        if (!payload.matchAnyPath && payload.path && payload.path !== currentPath) {
            return false;
        }
        clearRemembered();
        const elements = resolveElements(payload.targets);
        if (!elements.length) return false;
        snap(elements, payload.options || {});
        return true;
    }

    function snapHash(hash, options = {}) {
        const raw = (hash || '').replace(/^#/, '').trim();
        if (!raw) return false;
        let id = raw;
        try {
            id = decodeURIComponent(raw);
        } catch {
            id = raw;
        }
        const target = document.getElementById(id);
        if (!target || target.hasAttribute('data-no-snap') || !isElementVisible(target) || isInsideTable(target)) return false;
        snap(target, { block: 'start', ...options });
        return true;
    }

    function runInitialSnap() {
        if (consume()) return;
        if (window.location?.hash && snapHash(window.location.hash)) return;
        const initial = document.querySelector('[data-snap-initial]');
        if (initial && isElementVisible(initial) && !isInsideTable(initial)) {
            const block = initial.dataset.snapBlock || 'start';
            snap(initial, { block });
        }
    }

    function bindGlobalListeners() {
        window.addEventListener('hashchange', () => {
            if (window.location?.hash) {
                snapHash(window.location.hash);
            }
        });

        document.addEventListener('click', event => {
            if (event.defaultPrevented) return;
            const link = event.target?.closest?.('a[href^="#"]');
            if (!link || link.hasAttribute('data-no-snap')) return;
            const href = link.getAttribute('href');
            if (!href || href === '#') return;
            const id = href.slice(1);
            let decodedId = id;
            try {
                decodedId = decodeURIComponent(id);
            } catch {
                decodedId = id;
            }
            const target = document.getElementById(decodedId);
            if (!target || !isElementVisible(target) || isInsideTable(target)) return;
            event.preventDefault();
            if (window.history?.replaceState) {
                try {
                    window.history.replaceState(null, '', href);
                } catch {
                    // Ignore history errors
                }
            }
            snap(target, { block: link.dataset.snapBlock || 'start' });
        });

        document.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            const form = event.target?.closest?.('form[data-snap-on-submit]');
            if (!form) return;
            const selector = form.dataset.snapOnSubmit;
            if (!selector) return;
            remember(selector, {
                path: form.dataset.snapPath || undefined,
                matchAnyPath: form.dataset.snapAnyPath === 'true',
                block: form.dataset.snapBlock || 'start',
            });
        });

        const handleDetailsToggle = details => {
            if (!details || details.tagName !== 'DETAILS' || !details.open) return;
            if (!details.hasAttribute('data-snap-on-toggle')) return;
            const selector = details.dataset.snapOnToggle;
            const target = selector ? (details.querySelector(selector) || details) : details;
            snap(target, { block: details.dataset.snapBlock || 'nearest' });
        };

        document.addEventListener('toggle', event => {
            handleDetailsToggle(event.target);
        }, true);

        const bindExistingDetails = () => {
            document.querySelectorAll('details[data-snap-on-toggle]').forEach(details => {
                if (details.dataset.snapToggleBound === 'true') return;
                details.dataset.snapToggleBound = 'true';
                details.addEventListener('toggle', () => handleDetailsToggle(details));
            });
        };
        bindExistingDetails();

        const scheduleInitial = () => {
            bindExistingDetails();
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(runInitialSnap);
            } else {
                setTimeout(runInitialSnap, 0);
            }
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', scheduleInitial, { once: true });
        } else {
            scheduleInitial();
        }
    }

    window.GLSViewSnap = {
        snap,
        highlight,
        clearHighlight,
        scrollTo: scrollToElement,
        remember,
        consume,
        clearRemembered,
        snapHash,
        DEFAULT_DURATION,
        FADE_OUT_DURATION,
    };

    bindGlobalListeners();
})();
