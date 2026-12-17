(() => {
    const table = document.getElementById('unifiedProcessingTable');
    if (!table) return;
    const cells = [...table.querySelectorAll(':scope > tbody > tr[data-row-kind="unit"] > td > .unified-cell-content')];
    const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)');
    const initialDelay = 120;
    const pause = 650;
    let active = null;
    let frame = null;
    let hovered = null;
    let pointerHeld = false;
    let keyboardPaused = false;
    let manualPaused = false;
    let keyboardNavigation = false;
    let resumeTimer = null;

    const scrollBounds = cell => ({
        x: Math.max(0, cell.scrollWidth - cell.clientWidth),
        y: Math.max(0, cell.scrollHeight - cell.clientHeight),
        width: cell.clientWidth,
        height: cell.clientHeight,
    });
    const hasOverflow = bounds => bounds.x > 1 || bounds.y > 1;

    function createRoute(bounds) {
        const x = bounds.x > 1 ? bounds.x : 0;
        const y = bounds.y > 1 ? bounds.y : 0;
        const points = [{ x: 0, y: 0 }];
        if (!x) return [...points, { x: 0, y }];
        points.push({ x, y: 0 });
        if (!y) return points;

        // Overlapping horizontal sweeps reveal the whole content, including its corners.
        const step = Math.max(1, Math.floor(bounds.height * 0.8));
        for (let top = 0; top < y;) {
            top = Math.min(y, top + step);
            const last = points[points.length - 1];
            points.push({ x: last.x, y: top });
            points.push({ x: last.x === 0 ? x : 0, y: top });
        }
        return points;
    }

    function configureRoute(cell, bounds) {
        const points = createRoute(bounds);
        const from = {
            x: Math.max(0, Math.min(cell.scrollLeft, bounds.x)),
            y: Math.max(0, Math.min(cell.scrollTop, bounds.y)),
        };
        const distance = point => Math.hypot(point.x - from.x, point.y - from.y);
        let index = points.reduce((nearest, point, candidate) =>
            distance(point) < distance(points[nearest]) ? candidate : nearest, 0);
        const direction = index === points.length - 1 ? -1 : 1;
        if (index === 0 || distance(points[index]) <= 1) index += direction;
        active = { cell, bounds, points, index, direction, from, to: points[index], start: null };
    }

    function stopAnimation() {
        window.clearTimeout(resumeTimer);
        resumeTimer = null;
        if (frame !== null) window.cancelAnimationFrame(frame);
        frame = null;
        active = null;
    }

    function animate(time) {
        frame = null;
        if (!active) return;
        const { cell } = active;
        const bounds = scrollBounds(cell);
        if (!cell.isConnected || document.hidden || !hasOverflow(bounds)) {
            stopAnimation();
            return;
        }
        if (Object.keys(bounds).some(key => bounds[key] !== active.bounds[key])) {
            // Rebuild from the current position when either viewport dimension changes.
            configureRoute(cell, bounds);
        }
        if (active.start === null) active.start = time + initialDelay;
        if (time >= active.start) {
            const distance = Math.hypot(active.to.x - active.from.x, active.to.y - active.from.y);
            const verticalStep = active.points.length > 2 && active.to.x === active.from.x;
            // This disclosure is explicitly triggered by hover; use gentler travel for reduced motion.
            const speed = reducedMotion?.matches ? 20 : 40;
            const duration = Math.max(verticalStep ? 250 : 700, distance / speed * 1000);
            const progress = Math.min(1, (time - active.start) / duration);
            cell.scrollLeft = active.from.x + (active.to.x - active.from.x) * progress;
            cell.scrollTop = active.from.y + (active.to.y - active.from.y) * progress;
            if (progress === 1) {
                active.from = active.to;
                if (active.index + active.direction >= active.points.length || active.index + active.direction < 0) {
                    active.direction *= -1;
                }
                active.index += active.direction;
                active.to = active.points[active.index];
                active.start = time + pause;
            }
        }
        frame = window.requestAnimationFrame(animate);
    }

    function startAnimation(cell) {
        stopAnimation();
        const bounds = scrollBounds(cell);
        if (document.hidden || !hasOverflow(bounds) || pointerHeld || keyboardPaused || manualPaused) return;
        configureRoute(cell, bounds);
        frame = window.requestAnimationFrame(animate);
    }

    function resumeHover() {
        if (hovered && !active && resumeTimer === null && !pointerHeld && !keyboardPaused && !manualPaused) startAnimation(hovered);
    }

    function resumeAfterInteraction(delay = 800) {
        window.clearTimeout(resumeTimer);
        resumeTimer = window.setTimeout(() => {
            resumeTimer = null;
            resumeHover();
        }, delay);
    }

    const headers = new Map([...table.querySelectorAll('thead [data-sort-field]')].map(header => [
        header.dataset.sortField, header.querySelector('.unified-sort-link > span')?.textContent.trim() || 'Cell',
    ]));

    let refreshFrame = null;
    function refreshKeyboardAccess() {
        // Batch all layout reads before DOM attribute mutations to prevent layout thrashing.
        const states = cells.map(cell => ({
            cell,
            overflowing: hasOverflow(scrollBounds(cell)),
        }));
        for (let i = 0; i < states.length; i++) {
            const { cell, overflowing } = states[i];
            if (overflowing) {
                if (cell.getAttribute('tabindex') !== '0') cell.setAttribute('tabindex', '0');
                if (cell.getAttribute('role') !== 'group') cell.setAttribute('role', 'group');
                const label = `${headers.get(cell.parentElement.dataset.vehicleField) || 'Cell'} details. Scroll to view more.`;
                if (cell.getAttribute('aria-label') !== label) cell.setAttribute('aria-label', label);
            } else if (cell.hasAttribute('tabindex')) {
                cell.removeAttribute('tabindex');
                cell.removeAttribute('role');
                cell.removeAttribute('aria-label');
            }
        }
        resumeHover();
    }

    function scheduleKeyboardRefresh() {
        if (refreshFrame !== null) return;
        refreshFrame = window.requestAnimationFrame(() => {
            refreshFrame = null;
            refreshKeyboardAccess();
        });
    }

    const cellByTd = new WeakMap();
    cells.forEach(cell => {
        if (cell.parentElement) cellByTd.set(cell.parentElement, cell);
    });

    function resolveCell(target) {
        const td = target?.closest?.('td');
        return td ? (cellByTd.get(td) || null) : null;
    }

    // Event delegation on the table replaces ~9 listeners per cell (~11,000+ listeners on large tables).
    table.addEventListener('mouseover', event => {
        if (event.sourceCapabilities?.firesTouchEvents) return;
        const cell = resolveCell(event.target);
        if (!cell || cell === hovered) return;
        if (hovered) {
            stopAnimation();
            resizeObserver?.unobserve(hovered);
            if (!keyboardNavigation || !hovered.contains(document.activeElement)) {
                hovered.scrollLeft = 0;
                hovered.scrollTop = 0;
            }
        }
        hovered = cell;
        keyboardNavigation = false;
        keyboardPaused = false;
        manualPaused = false;
        resumeHover();
        resizeObserver?.observe(cell);
    });

    table.addEventListener('mouseout', event => {
        if (!hovered) return;
        const fromCell = resolveCell(event.target);
        if (fromCell !== hovered) return;
        const toCell = resolveCell(event.relatedTarget);
        if (toCell === hovered) return;
        const leaving = hovered;
        stopAnimation();
        hovered = null;
        keyboardPaused = false;
        manualPaused = false;
        resizeObserver?.unobserve(leaving);
        if (!keyboardNavigation || !leaving.contains(document.activeElement)) {
            leaving.scrollLeft = 0;
            leaving.scrollTop = 0;
        }
    });

    table.addEventListener('mousedown', event => {
        const cell = resolveCell(event.target);
        if (!cell || hovered !== cell) return;
        pointerHeld = true;
        keyboardPaused = false;
        manualPaused = false;
        stopAnimation();
    });

    table.addEventListener('focusin', event => {
        const cell = resolveCell(event.target);
        if (cell && hovered === cell && keyboardNavigation) {
            keyboardPaused = true;
            stopAnimation();
        }
    });

    table.addEventListener('focusout', event => {
        const cell = resolveCell(event.target);
        if (cell && hovered === cell && !cell.parentElement?.contains(event.relatedTarget)) {
            keyboardPaused = false;
            resumeAfterInteraction(200);
        }
    });

    table.addEventListener('mousemove', event => {
        const cell = resolveCell(event.target);
        if (cell && hovered === cell && keyboardPaused && !pointerHeld) {
            keyboardNavigation = false;
            keyboardPaused = false;
            resumeHover();
        }
    }, { passive: true });

    table.addEventListener('wheel', event => {
        const cell = resolveCell(event.target);
        if (cell && hovered === cell) {
            manualPaused = true;
            stopAnimation();
        }
    }, { passive: true });

    table.addEventListener('touchstart', event => {
        const cell = resolveCell(event.target);
        if (cell && hovered === cell) {
            manualPaused = true;
            stopAnimation();
        }
    }, { passive: true });

    table.addEventListener('keydown', event => {
        const cell = resolveCell(event.target);
        if (cell && hovered === cell) {
            keyboardPaused = true;
            stopAnimation();
        }
    });

    document.addEventListener('mousedown', () => { keyboardNavigation = false; }, true);
    document.addEventListener('keydown', () => { keyboardNavigation = true; }, true);
    document.addEventListener('mouseup', () => {
        if (!pointerHeld) return;
        pointerHeld = false;
        if (!hovered) return;
        const selection = window.getSelection?.();
        if (selection?.isCollapsed === false && (hovered.contains(selection.anchorNode) || hovered.contains(selection.focusNode))) manualPaused = true;
        else resumeAfterInteraction();
    });
    reducedMotion?.addEventListener?.('change', () => {
        stopAnimation();
        resumeHover();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stopAnimation();
        else resumeHover();
    });
    window.addEventListener('blur', () => {
        pointerHeld = false;
        stopAnimation();
    });
    window.addEventListener('focus', () => resumeAfterInteraction(200));
    window.addEventListener('pagehide', stopAnimation);
    const resizeObserver = window.ResizeObserver ? new window.ResizeObserver(scheduleKeyboardRefresh) : null;
    resizeObserver?.observe(table);
    document.fonts?.ready.then(scheduleKeyboardRefresh);
    scheduleKeyboardRefresh();
})();
