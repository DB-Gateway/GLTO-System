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

    function refreshKeyboardAccess() {
        cells.forEach(cell => {
            const overflowing = hasOverflow(scrollBounds(cell));
            if (overflowing) {
                cell.setAttribute('tabindex', '0');
                cell.setAttribute('role', 'group');
                cell.setAttribute('aria-label', `${headers.get(cell.parentElement.dataset.vehicleField) || 'Cell'} details. Scroll to view more.`);
            } else {
                cell.removeAttribute('tabindex');
                cell.removeAttribute('role');
                cell.removeAttribute('aria-label');
            }
        });
        resumeHover();
    }

    cells.forEach(cell => {
        const box = cell.parentElement;
        // Listen on the TD so hovering its padding or any nested control also works.
        box.addEventListener('mouseenter', event => {
            if (event.sourceCapabilities?.firesTouchEvents) return;
            hovered = cell;
            keyboardNavigation = false;
            keyboardPaused = false;
            manualPaused = false;
            resumeHover();
            resizeObserver?.observe(cell);
        });
        box.addEventListener('mouseleave', () => {
            if (hovered !== cell) return;
            stopAnimation();
            hovered = null;
            keyboardPaused = false;
            manualPaused = false;
            resizeObserver?.unobserve(cell);
            if (!keyboardNavigation || !cell.contains(document.activeElement)) {
                cell.scrollLeft = 0;
                cell.scrollTop = 0;
            }
        });
        box.addEventListener('mousedown', () => {
            if (hovered !== cell) return;
            pointerHeld = true;
            keyboardPaused = false;
            manualPaused = false;
            stopAnimation();
        });
        box.addEventListener('focusin', () => {
            if (hovered === cell && keyboardNavigation) {
                keyboardPaused = true;
                stopAnimation();
            }
        });
        box.addEventListener('focusout', event => {
            if (hovered === cell && !box.contains(event.relatedTarget)) {
                keyboardPaused = false;
                resumeAfterInteraction(200);
            }
        });
        box.addEventListener('mousemove', () => {
            if (hovered === cell && keyboardPaused && !pointerHeld) {
                keyboardNavigation = false;
                keyboardPaused = false;
                resumeHover();
            }
        });
        box.addEventListener('wheel', () => {
            if (hovered !== cell) return;
            manualPaused = true;
            stopAnimation();
        }, { passive: true });
        box.addEventListener('touchstart', () => {
            if (hovered !== cell) return;
            manualPaused = true;
            stopAnimation();
        }, { passive: true });
        box.addEventListener('keydown', () => {
            if (hovered !== cell) return;
            keyboardPaused = true;
            stopAnimation();
        });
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
    const resizeObserver = window.ResizeObserver ? new window.ResizeObserver(refreshKeyboardAccess) : null;
    resizeObserver?.observe(table);
    document.fonts?.ready.then(refreshKeyboardAccess);
    refreshKeyboardAccess();
})();
