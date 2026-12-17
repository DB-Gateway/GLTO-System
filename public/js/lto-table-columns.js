(() => {
    const MIN_TABLE_WIDTH = 360;
    const MAX_TABLE_WIDTH = 3000;
    const MIN_TABLE_HEIGHT = 180;
    const MAX_TABLE_HEIGHT = 2000;

    function initTableContainerResize({ table, scroller, initialWidth, initialHeight, onChange, onCommit }) {
        const enabled = Boolean(table && (table.hasAttribute?.('data-resizable-table') || 'resizableTable' in (table.dataset || {})));
        if (!enabled || !scroller) return null;
        const parent = scroller.parentElement;
        if (!parent || typeof parent.insertBefore !== 'function') return null;

        const clampNum = (value, min, max) => Math.max(min, Math.min(max, Math.round(value)));
        const clearCssVar = (element, name) => {
            if (typeof element.style.removeProperty === 'function') element.style.removeProperty(name);
            else delete element.style[name];
        };

        const alreadyFramed = Boolean(parent.matches?.('[data-table-resize-frame]'));
        const card = (alreadyFramed ? parent.parentElement : parent)?.closest?.('.table-card, .timeline-table-card, .rfp-section')
            || (alreadyFramed ? parent.parentElement : parent)
            || scroller;
        card.classList?.add('unified-table-resizable-card');

        let frame = alreadyFramed ? parent : null;
        if (!frame) {
            frame = document.createElement('div');
            frame.className = 'unified-table-resize-frame';
            frame.setAttribute('data-table-resize-frame', '');
            parent.insertBefore(frame, scroller);
            frame.append(scroller);
        }

        let width = Number.isFinite(initialWidth) ? clampNum(initialWidth, MIN_TABLE_WIDTH, MAX_TABLE_WIDTH) : null;
        let height = Number.isFinite(initialHeight) ? clampNum(initialHeight, MIN_TABLE_HEIGHT, MAX_TABLE_HEIGHT) : null;

        const makeHandle = (className, mode, orientation, label, min, max, title) => {
            const node = document.createElement('span');
            node.className = `unified-table-resizer ${className}`;
            node.tabIndex = 0;
            node.dataset.tableResizer = mode;
            node.setAttribute('role', 'separator');
            if (orientation) node.setAttribute('aria-orientation', orientation);
            node.setAttribute('aria-label', label);
            if (table.id) node.setAttribute('aria-controls', table.id);
            if (min !== null) node.setAttribute('aria-valuemin', String(min));
            if (max !== null) node.setAttribute('aria-valuemax', String(max));
            node.setAttribute('data-export-content-ignore', '');
            node.title = title;
            return node;
        };

        const handleX = makeHandle(
            'unified-table-resizer-x', 'width', 'vertical', 'Resize table width',
            MIN_TABLE_WIDTH, MAX_TABLE_WIDTH,
            'Drag left or right to resize table width. Use Left/Right arrow keys (Shift for larger steps). Double-click or press Home to reset.'
        );
        const handleY = makeHandle(
            'unified-table-resizer-y', 'height', 'horizontal', 'Resize table height',
            MIN_TABLE_HEIGHT, MAX_TABLE_HEIGHT,
            'Drag up or down to resize table height. Use Up/Down arrow keys (Shift for larger steps). Double-click or press Home to reset.'
        );
        const handleCorner = makeHandle(
            'unified-table-resizer-corner', 'both', null, 'Resize table width and height',
            null, null,
            'Drag to resize table width and height. Use arrow keys (Shift for larger steps). Double-click or press Home to reset.'
        );
        handleCorner.innerHTML = '<svg viewBox="0 0 10 10" width="8" height="8" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" aria-hidden="true"><path d="M9 3 3 9M9 6.5 6.5 9"/></svg>';
        frame.append(handleX, handleY, handleCorner);

        function getAvailableWidth() {
            const host = card.parentElement;
            if (!host) return MAX_TABLE_WIDTH;
            const style = window.getComputedStyle?.(host);
            const padLeft = Number.parseFloat(style?.paddingLeft) || 0;
            const padRight = Number.parseFloat(style?.paddingRight) || 0;
            const raw = Number(host.clientWidth) || host.getBoundingClientRect?.().width || 0;
            const content = Math.round(raw - padLeft - padRight);
            return content > MIN_TABLE_WIDTH ? Math.min(MAX_TABLE_WIDTH, content) : MAX_TABLE_WIDTH;
        }

        function currentRenderedWidth() {
            if (width !== null) return Math.min(width, getAvailableWidth());
            const measured = Math.round(card.getBoundingClientRect?.().width || Number(card.clientWidth) || 0);
            if (measured > 0) return clampNum(measured, MIN_TABLE_WIDTH, MAX_TABLE_WIDTH);
            return 960;
        }

        function currentRenderedHeight() {
            if (height !== null) return height;
            const measured = Math.round(scroller.getBoundingClientRect?.().height || Number(scroller.clientHeight) || 0);
            if (measured > 0) return clampNum(measured, MIN_TABLE_HEIGHT, MAX_TABLE_HEIGHT);
            return 480;
        }

        function render() {
            if (width !== null) {
                card.classList?.add('is-table-width-resized');
                card.style.setProperty('--lto-table-width', `${width}px`);
            } else {
                card.classList?.remove('is-table-width-resized');
                clearCssVar(card, '--lto-table-width');
            }
            if (height !== null) {
                scroller.classList?.add('is-table-height-resized');
                scroller.style.setProperty('--lto-table-height', `${height}px`);
            } else {
                scroller.classList?.remove('is-table-height-resized');
                clearCssVar(scroller, '--lto-table-height');
            }
            if (Number(scroller.clientWidth) > 0) {
                card.style.setProperty('--vehicle-table-viewport', `${scroller.clientWidth}px`);
            }
            if (Number(scroller.clientHeight) > 0) {
                card.style.setProperty('--vehicle-table-viewport-height', `${scroller.clientHeight}px`);
            }
            const displayWidth = width ?? currentRenderedWidth();
            const displayHeight = height ?? currentRenderedHeight();
            handleX.setAttribute('aria-valuenow', String(displayWidth));
            handleX.setAttribute('aria-valuetext', width === null ? `${displayWidth} pixels (default)` : `${displayWidth} pixels`);
            handleY.setAttribute('aria-valuenow', String(displayHeight));
            handleY.setAttribute('aria-valuetext', height === null ? `${displayHeight} pixels (default)` : `${displayHeight} pixels`);
            handleCorner.setAttribute('aria-valuetext', `${displayWidth} by ${displayHeight} pixels`);
        }

        function normalizeWidth(candidate) {
            if (candidate === null) return null;
            const available = getAvailableWidth();
            const clamped = clampNum(candidate, MIN_TABLE_WIDTH, Math.min(MAX_TABLE_WIDTH, available));
            if (available < MAX_TABLE_WIDTH && clamped >= available) return null;
            return clamped;
        }

        function normalizeHeight(candidate) {
            if (candidate === null) return null;
            return clampNum(candidate, MIN_TABLE_HEIGHT, MAX_TABLE_HEIGHT);
        }

        function applySize(nextWidth, nextHeight) {
            width = normalizeWidth(nextWidth);
            height = normalizeHeight(nextHeight);
            render();
            onChange({ width, height });
        }

        function bindHandle(handle, mode) {
            let drag = null;
            const rootClass = mode === 'x' ? 'is-resizing-table-width'
                : mode === 'y' ? 'is-resizing-table-height'
                    : 'is-resizing-table-both';
            const stopEvent = event => { event.preventDefault(); event.stopPropagation(); };

            function finish(event, cancelled = false) {
                if (!drag || event.pointerId !== drag.pointerId) return;
                const previous = drag;
                drag = null;
                if (cancelled) {
                    width = previous.savedWidth;
                    height = previous.savedHeight;
                    render();
                    onChange({ width, height });
                } else {
                    onCommit();
                }
                handle.classList.remove('is-resizing');
                document.documentElement.classList.remove(rootClass);
                if (handle.hasPointerCapture?.(previous.pointerId)) handle.releasePointerCapture(previous.pointerId);
            }

            handle.addEventListener('pointerdown', event => {
                if (event.button !== 0 || drag) return;
                stopEvent(event);
                handle.focus?.({ preventScroll: true });
                drag = {
                    pointerId: event.pointerId,
                    startX: event.clientX,
                    startY: event.clientY,
                    startWidth: currentRenderedWidth(),
                    startHeight: currentRenderedHeight(),
                    savedWidth: width,
                    savedHeight: height,
                };
                handle.setPointerCapture?.(event.pointerId);
                handle.classList.add('is-resizing');
                document.documentElement.classList.add(rootClass);
            });
            handle.addEventListener('pointermove', event => {
                if (!drag || event.pointerId !== drag.pointerId) return;
                const nextWidth = mode === 'y' ? width : drag.startWidth + (event.clientX - drag.startX);
                const nextHeight = mode === 'x' ? height : drag.startHeight + (event.clientY - drag.startY);
                applySize(nextWidth, nextHeight);
            });
            handle.addEventListener('pointerup', event => finish(event));
            handle.addEventListener('pointercancel', event => finish(event, true));
            handle.addEventListener('lostpointercapture', event => finish(event, true));
            handle.addEventListener('click', stopEvent);
            handle.addEventListener('dblclick', event => {
                stopEvent(event);
                applySize(mode === 'y' ? width : null, mode === 'x' ? height : null);
                onCommit();
            });
            handle.addEventListener('keydown', event => {
                if (event.key === 'Escape' && drag) {
                    stopEvent(event);
                    finish({ pointerId: drag.pointerId }, true);
                    return;
                }
                const step = event.shiftKey ? 50 : 10;
                if (event.key === 'Home') {
                    stopEvent(event);
                    applySize(mode === 'y' ? width : null, mode === 'x' ? height : null);
                    onCommit();
                    return;
                }
                if ((mode === 'x' || mode === 'both') && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
                    stopEvent(event);
                    applySize(currentRenderedWidth() + (event.key === 'ArrowRight' ? step : -step), height);
                    onCommit();
                    return;
                }
                if ((mode === 'y' || mode === 'both') && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
                    stopEvent(event);
                    applySize(width, currentRenderedHeight() + (event.key === 'ArrowDown' ? step : -step));
                    onCommit();
                }
            });
        }

        bindHandle(handleX, 'x');
        bindHandle(handleY, 'y');
        bindHandle(handleCorner, 'both');
        window.addEventListener?.('resize', render);
        if (typeof window.ResizeObserver === 'function') {
            new window.ResizeObserver(() => {
                if (Number(scroller.clientWidth) > 0) {
                    card.style.setProperty('--vehicle-table-viewport', `${scroller.clientWidth}px`);
                }
                if (Number(scroller.clientHeight) > 0) {
                    card.style.setProperty('--vehicle-table-viewport-height', `${scroller.clientHeight}px`);
                }
            }).observe(scroller);
        }
        render();

        return {
            getWidth: () => width,
            getHeight: () => height,
            isDefault: () => width === null && height === null,
            reset() {
                width = null;
                height = null;
                render();
                onChange({ width, height });
            },
            render,
        };
    }

(() => {
    const table = document.querySelector('[data-table-reference="true"][data-resizable-columns]') || document.querySelector('[data-resizable-columns]');
    if (!table?.tHead?.rows.length || table.dataset.ltoEditorInitialized || (table.dataset.tableKey && table.dataset.tableReference !== 'true')) return;
    table.dataset.ltoEditorInitialized = 'true';

    const minWidth = 100;
    const maxWidth = 3000;
    const clampWidth = width => Math.min(maxWidth, Math.max(minWidth, Math.round(width)));
    const headers = [...table.tHead.rows[0].cells];
    const reset = document.querySelector('[data-reset-table]');
    const rows = [...table.querySelectorAll(':scope > tbody > tr[data-row-kind="unit"][data-record-id]')];
    const saveStatus = document.querySelector('[data-table-preferences-status]');
    const retrySave = document.querySelector('[data-retry-table-preferences]');
    const defaultHeight = Number.parseInt(window.getComputedStyle(table).getPropertyValue('--lto-row-height'), 10) || 100;
    const clampHeight = height => Math.min(400, Math.max(30, Math.round(height)));
    const defaultWidths = headers.map(header => {
        const width = Math.ceil(header.getBoundingClientRect().width);
        return header.dataset.sortField ? clampWidth(width) : width;
    });
    let preferences = {};
    try {
        const stored = JSON.parse(table.dataset.tablePreferences || '{}');
        if (stored && typeof stored === 'object' && !Array.isArray(stored)) preferences = stored;
    } catch {
        // A malformed preference must not disable table controls.
    }
    const customWidths = {};
    const widths = defaultWidths.map((width, index) => {
        const field = headers[index].dataset.sortField;
        const saved = preferences.column_widths?.[field];
        if (!field || !Number.isFinite(saved)) return width;
        customWidths[field] = clampWidth(saved);
        return customWidths[field];
    });
    let baseHeight = Number.isFinite(preferences.row_height) ? clampHeight(preferences.row_height) : defaultHeight;
    const customRowHeights = Object.fromEntries(Object.entries(preferences.row_heights || {})
        .filter(([id, height]) => /^[1-9][0-9]{0,19}$/.test(id) && Number.isFinite(height))
        .map(([id, height]) => [id, clampHeight(height)]));
    const colgroup = document.createElement('colgroup');
    const columns = headers.map(() => colgroup.appendChild(document.createElement('col')));
    table.prepend(colgroup);
    table.classList.add('is-resizable');
    const fieldHeaders = headers.filter(header => header.dataset.sortField);
    const initialOrder = fieldHeaders.map(header => header.dataset.sortField);
    let defaultOrder = initialOrder;
    try {
        const stored = JSON.parse(table.dataset.defaultColumnOrder || 'null');
        if (Array.isArray(stored) && stored.length === initialOrder.length
            && new Set(stored).size === initialOrder.length && stored.every(field => initialOrder.includes(field))) {
            defaultOrder = stored;
        }
    } catch {
        // Retain the rendered order if the default-order metadata is malformed.
    }
    let columnOrder = [...initialOrder];
    const columnParts = new Map(fieldHeaders.map(header => [header.dataset.sortField, {
        header, column: columns[headers.indexOf(header)],
        cells: rows.map(row => row.querySelector(`[data-vehicle-field="${header.dataset.sortField}"]`)),
    }]));
    const moveHandles = new Map();
    const documentsIndex = headers.findIndex(header => 'vehicleDocuments' in header.dataset);
    const documentsCells = documentsIndex < 0 ? [] : rows.map(row => row.cells[documentsIndex]);
    const scroller = table.closest?.('.table-responsive') || null;
    const tableResizer = initTableContainerResize({
        table,
        scroller,
        initialWidth: preferences.table_width,
        initialHeight: preferences.table_height,
        onChange: () => { refreshResetButton(); },
        onCommit: () => { savePreferences(); },
    });

    function renderColumnOrder(skipDomIfDefault = false) {
        const isDefault = columnOrder.every((field, index) => field === defaultOrder[index]);
        if (!skipDomIfDefault || !isDefault) {
            columnOrder.forEach(field => {
                const { header, column, cells } = columnParts.get(field);
                table.tHead.rows[0].append(header);
                colgroup.append(column);
                cells.forEach((cell, rowIndex) => { if (cell) rows[rowIndex].append(cell); });
                if (field === 'cs_no' && documentsIndex >= 0) {
                    header.after(headers[documentsIndex]);
                    column.after(columns[documentsIndex]);
                    cells.forEach((cell, rowIndex) => { if (cell && documentsCells[rowIndex]) cell.after(documentsCells[rowIndex]); });
                }
            });
        }
        columnOrder.forEach((field, index) => {
            const handle = moveHandles.get(field);
            if (handle) handle.setAttribute('aria-label', `Move ${handle.dataset.columnLabel} column, position ${index + 1} of ${columnOrder.length}`);
        });
        refreshResetButton();
    }

    function refreshResetButton() {
        if (reset) reset.hidden = Object.keys(customWidths).length === 0
            && Object.keys(customRowHeights).length === 0 && baseHeight === defaultHeight
            && columnOrder.every((field, index) => field === defaultOrder[index])
            && (!tableResizer || tableResizer.isDefault());
    }

    function renderWidths() {
        columns.forEach((column, index) => {
            column.style.width = `${widths[index]}px`;
            const handle = headers[index].querySelector('[role="separator"]');
            handle?.setAttribute('aria-valuenow', String(widths[index]));
            handle?.setAttribute('aria-valuetext', `${widths[index]} pixels`);
        });
        table.style.width = `${widths.reduce((total, width) => total + width, 0)}px`;
        refreshResetButton();
    }

    function renderRowHeight(row, skipResetRefresh = false) {
        const height = customRowHeights[row.dataset.recordId] ?? baseHeight;
        row.style.setProperty('--lto-row-height', `${height}px`);
        const handle = row.querySelector('[data-row-resizer]');
        handle?.setAttribute('aria-valuenow', String(height));
        handle?.setAttribute('aria-valuetext', `${height} pixels`);
        if (!skipResetRefresh) refreshResetButton();
    }

    const preferenceBody = () => {
        const payload = {
            column_order: columnOrder,
            column_widths: customWidths,
            row_height: baseHeight === defaultHeight ? null : baseHeight,
            row_heights: customRowHeights,
        };
        if (tableResizer) {
            payload.table_width = tableResizer.getWidth();
            payload.table_height = tableResizer.getHeight();
        }
        return JSON.stringify(payload);
    };
    let lastSaved = preferenceBody();
    let saveTimer = null;
    let statusTimer = null;
    let saving = false;
    let saveAgain = false;

    function showSaveStatus(message, error = false) {
        window.clearTimeout(statusTimer);
        if (saveStatus) {
            saveStatus.textContent = message;
            saveStatus.hidden = !message;
            saveStatus.toggleAttribute('data-error', error);
        }
        if (retrySave) retrySave.hidden = !error;
    }

    async function flushSave() {
        window.clearTimeout(saveTimer);
        saveTimer = null;
        if (saving) return;
        const body = preferenceBody();
        saveAgain = false;
        if (body === lastSaved) return;
        saving = true;
        showSaveStatus('Saving table settings…');
        try {
            const response = await fetch(table.dataset.preferencesUrl, {
                method: 'PATCH',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body,
            });
            if (!response.ok || response.redirected) throw new Error('Table settings could not be saved.');
            await response.json();
            lastSaved = body;
            if (body === preferenceBody()) {
                showSaveStatus('Table settings saved');
                statusTimer = window.setTimeout(() => showSaveStatus(''), 2500);
            }
        } catch {
            lastSaved = null;
            showSaveStatus('Could not save table settings.', true);
        } finally {
            saving = false;
            if (saveAgain) void flushSave();
        }
    }

    function savePreferences() {
        saveAgain = true;
        window.clearTimeout(saveTimer);
        saveTimer = window.setTimeout(flushSave, 300);
    }

    function moveColumn(field, destination) {
        const from = columnOrder.indexOf(field);
        const to = Math.max(0, Math.min(columnOrder.length - 1, destination));
        if (from === to) return;
        columnOrder.splice(from, 1);
        columnOrder.splice(to, 0, field);
        renderColumnOrder();
        moveHandles.get(field).focus({ preventScroll: true });
        moveHandles.get(field).scrollIntoView({ block: 'nearest', inline: 'nearest' });
        showSaveStatus(`${moveHandles.get(field).dataset.columnLabel} moved to column ${to + 1}.`);
        savePreferences();
    }

    let columnDrag = null;
    let dragFrame = null;

    function clearDropMarker() {
        fieldHeaders.forEach(header => header.classList.remove('is-column-drop-before', 'is-column-drop-after'));
    }

    function updateDropTarget() {
        clearDropMarker();
        columnDrag.target = null;
        const { x, y } = columnDrag;
        const bounds = table.tHead.getBoundingClientRect();
        if (y < bounds.top - 20 || y > bounds.bottom + 20) return;
        const target = fieldHeaders.find(header => {
            const rect = header.getBoundingClientRect();
            return x >= rect.left && x <= rect.right;
        });
        if (!target) return;
        const rect = target.getBoundingClientRect();
        const after = x > rect.left + rect.width / 2;
        columnDrag.target = { field: target.dataset.sortField, after };
        target.classList.add(after ? 'is-column-drop-after' : 'is-column-drop-before');
    }

    function scrollWhileDragging() {
        if (!columnDrag?.moved) return;
        if (scroller) {
            const bounds = scroller.getBoundingClientRect();
            const head = table.tHead.getBoundingClientRect();
            if (columnDrag.y >= head.top - 20 && columnDrag.y <= head.bottom + 20) {
                const edge = 48;
                const direction = columnDrag.x > bounds.right - edge ? 1 : columnDrag.x < bounds.left + edge ? -1 : 0;
                scroller.scrollLeft += direction * 14;
            }
        }
        updateDropTarget();
        dragFrame = window.requestAnimationFrame(scrollWhileDragging);
    }

    function finishColumnDrag(event, cancelled = false) {
        if (!columnDrag || event.pointerId !== columnDrag.pointerId) return;
        const { field, pointerId, moved, target } = columnDrag;
        const handle = moveHandles.get(field);
        columnDrag = null;
        if (dragFrame !== null) window.cancelAnimationFrame(dragFrame);
        dragFrame = null;
        clearDropMarker();
        columnParts.get(field).header.classList.remove('is-column-dragging');
        document.documentElement.classList.remove('is-reordering-columns');
        if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
        if (!cancelled && moved && target) {
            const from = columnOrder.indexOf(field);
            const targetIndex = columnOrder.indexOf(target.field);
            const insertion = targetIndex + (target.after ? 1 : 0);
            moveColumn(field, insertion - (from < insertion ? 1 : 0));
        }
    }

    fieldHeaders.forEach(header => {
        const field = header.dataset.sortField;
        const label = header.querySelector('.unified-sort-link > span').textContent.trim();
        const handle = document.createElement('button');
        handle.type = 'button';
        handle.className = 'unified-column-mover';
        handle.dataset.columnLabel = label;
        handle.setAttribute('data-export-content-ignore', '');
        handle.setAttribute('aria-controls', table.id);
        handle.setAttribute('aria-keyshortcuts', 'ArrowLeft ArrowRight Home End');
        handle.title = 'Drag to move this column. Use Left/Right arrow keys, or Home/End to move to the first/last position.';
        handle.innerHTML = '<svg viewBox="0 0 12 16" width="12" height="16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="3" r="1.3"/><circle cx="9" cy="3" r="1.3"/><circle cx="3" cy="8" r="1.3"/><circle cx="9" cy="8" r="1.3"/><circle cx="3" cy="13" r="1.3"/><circle cx="9" cy="13" r="1.3"/></svg>';
        header.prepend(handle);
        moveHandles.set(field, handle);
        handle.addEventListener('click', event => { event.preventDefault(); event.stopPropagation(); });
        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0 || columnDrag) return;
            event.preventDefault();
            event.stopPropagation();
            handle.focus({ preventScroll: true });
            columnDrag = { field, pointerId: event.pointerId, startX: event.clientX, x: event.clientX, y: event.clientY, moved: false, target: null };
            handle.setPointerCapture(event.pointerId);
        });
        handle.addEventListener('pointermove', event => {
            if (!columnDrag || event.pointerId !== columnDrag.pointerId) return;
            columnDrag.x = event.clientX;
            columnDrag.y = event.clientY;
            if (!columnDrag.moved && Math.abs(event.clientX - columnDrag.startX) >= 4) {
                columnDrag.moved = true;
                header.classList.add('is-column-dragging');
                document.documentElement.classList.add('is-reordering-columns');
                scrollWhileDragging();
            } else if (columnDrag.moved) updateDropTarget();
        });
        handle.addEventListener('pointerup', finishColumnDrag);
        handle.addEventListener('pointercancel', event => finishColumnDrag(event, true));
        handle.addEventListener('lostpointercapture', event => finishColumnDrag(event, true));
        handle.addEventListener('keydown', event => {
            if (event.key === 'Escape' && columnDrag) {
                event.preventDefault();
                event.stopPropagation();
                finishColumnDrag({ pointerId: columnDrag.pointerId }, true);
                return;
            }
            if (columnDrag || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            event.stopPropagation();
            const index = columnOrder.indexOf(field);
            moveColumn(field, event.key === 'Home' ? 0 : event.key === 'End' ? columnOrder.length - 1
                : index + (event.key === 'ArrowRight' ? 1 : -1));
        });
    });
    renderColumnOrder(true);

    headers.forEach((header, index) => {
        if (!header.dataset.sortField) return;
        const handle = document.createElement('span');
        const label = header.querySelector('.unified-sort-link > span').textContent.trim();
        handle.className = 'unified-column-resizer';
        handle.tabIndex = 0;
        handle.setAttribute('role', 'separator');
        handle.setAttribute('aria-orientation', 'vertical');
        handle.setAttribute('aria-label', `Resize ${label} column`);
        handle.setAttribute('aria-controls', table.id);
        handle.setAttribute('aria-valuemin', String(minWidth));
        handle.setAttribute('aria-valuemax', String(maxWidth));
        handle.setAttribute('data-export-content-ignore', '');
        handle.title = 'Drag to resize. Use Left/Right arrow keys (Shift for larger steps). Double-click or press Home to reset.';
        header.append(handle);
        let drag = null;

        function setWidth(width) {
            widths[index] = clampWidth(width);
            if (widths[index] === defaultWidths[index]) delete customWidths[header.dataset.sortField];
            else customWidths[header.dataset.sortField] = widths[index];
            renderWidths();
        }

        function finishDrag(event, cancelled = false) {
            if (!drag || event.pointerId !== drag.pointerId) return;
            const { pointerId, startWidth, startCustomWidth } = drag;
            drag = null;
            if (cancelled) {
                widths[index] = startWidth;
                if (Number.isFinite(startCustomWidth)) customWidths[header.dataset.sortField] = startCustomWidth;
                else delete customWidths[header.dataset.sortField];
                renderWidths();
            }
            handle.classList.remove('is-resizing');
            document.documentElement.classList.remove('is-resizing-columns');
            if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
            savePreferences();
        }

        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0 || drag) return;
            event.preventDefault();
            event.stopPropagation();
            drag = { pointerId: event.pointerId, startX: event.clientX, startWidth: widths[index], startCustomWidth: customWidths[header.dataset.sortField] };
            handle.setPointerCapture(event.pointerId);
            handle.classList.add('is-resizing');
            document.documentElement.classList.add('is-resizing-columns');
        });
        handle.addEventListener('pointermove', event => {
            if (drag && event.pointerId === drag.pointerId) {
                setWidth(drag.startWidth + event.clientX - drag.startX);
            }
        });
        handle.addEventListener('pointerup', finishDrag);
        handle.addEventListener('pointercancel', event => finishDrag(event, true));
        handle.addEventListener('lostpointercapture', finishDrag);
        handle.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();
        });
        handle.addEventListener('dblclick', event => {
            event.preventDefault();
            event.stopPropagation();
            setWidth(defaultWidths[index]);
            savePreferences();
        });
        handle.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home'].includes(event.key)) return;
            event.preventDefault();
            event.stopPropagation();
            const step = event.shiftKey ? 50 : 10;
            setWidth(event.key === 'Home' ? defaultWidths[index]
                : widths[index] + (event.key === 'ArrowRight' ? step : -step));
            savePreferences();
        });
    });

    rows.forEach(row => {
        const handle = row.querySelector('[data-row-resizer]');
        if (!handle) return;
        const recordId = row.dataset.recordId;
        let drag = null;

        function setHeight(height) {
            const next = clampHeight(height);
            if (next === baseHeight) delete customRowHeights[recordId];
            else customRowHeights[recordId] = next;
            renderRowHeight(row);
        }

        function finishDrag(event, cancelled = false) {
            if (!drag || event.pointerId !== drag.pointerId) return;
            const { pointerId, startCustomHeight } = drag;
            drag = null;
            if (cancelled) {
                if (Number.isFinite(startCustomHeight)) customRowHeights[recordId] = startCustomHeight;
                else delete customRowHeights[recordId];
                renderRowHeight(row);
            }
            handle.classList.remove('is-resizing');
            document.documentElement.classList.remove('is-resizing-rows');
            if (handle.hasPointerCapture(pointerId)) handle.releasePointerCapture(pointerId);
            savePreferences();
        }

        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0 || drag) return;
            event.preventDefault();
            event.stopPropagation();
            drag = {
                pointerId: event.pointerId, startY: event.clientY,
                startHeight: customRowHeights[recordId] ?? baseHeight,
                startCustomHeight: customRowHeights[recordId],
            };
            handle.setPointerCapture(event.pointerId);
            handle.classList.add('is-resizing');
            document.documentElement.classList.add('is-resizing-rows');
        });
        handle.addEventListener('pointermove', event => {
            if (drag && event.pointerId === drag.pointerId) setHeight(drag.startHeight + event.clientY - drag.startY);
        });
        handle.addEventListener('pointerup', finishDrag);
        handle.addEventListener('pointercancel', event => finishDrag(event, true));
        handle.addEventListener('lostpointercapture', finishDrag);
        handle.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();
        });
        handle.addEventListener('dblclick', event => {
            event.preventDefault();
            event.stopPropagation();
            setHeight(baseHeight);
            savePreferences();
        });
        handle.addEventListener('keydown', event => {
            if (event.key === 'Escape' && drag) {
                event.preventDefault();
                event.stopPropagation();
                finishDrag({ pointerId: drag.pointerId }, true);
                return;
            }
            if (!['ArrowUp', 'ArrowDown', 'Home'].includes(event.key)) return;
            event.preventDefault();
            event.stopPropagation();
            const current = customRowHeights[recordId] ?? baseHeight;
            const step = event.shiftKey ? 50 : 10;
            setHeight(event.key === 'Home' ? baseHeight : current + (event.key === 'ArrowDown' ? step : -step));
            savePreferences();
        });
        handle.hidden = false;
    });

    reset?.addEventListener('click', () => {
        columnOrder = [...defaultOrder];
        renderColumnOrder();
        Object.keys(customWidths).forEach(field => { delete customWidths[field]; });
        Object.keys(customRowHeights).forEach(recordId => { delete customRowHeights[recordId]; });
        baseHeight = defaultHeight;
        table.style.setProperty('--lto-row-height', `${baseHeight}px`);
        widths.splice(0, widths.length, ...defaultWidths);
        tableResizer?.reset();
        renderWidths();
        rows.forEach(row => renderRowHeight(row, true));
        refreshResetButton();
        savePreferences();
    });
    retrySave?.addEventListener('click', () => { void flushSave(); });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) void flushSave();
    });
    window.addEventListener('pagehide', () => { void flushSave(); });
    renderWidths();
    table.style.setProperty('--lto-row-height', `${baseHeight}px`);
    rows.forEach(row => renderRowHeight(row, true));
    refreshResetButton();
})();

// Apply the established LTO handles and saved-layout behavior to other data tables.
(() => {
    if (!document.querySelectorAll) return;
    if (window.LTOTables) { window.LTOTables.refresh(); return; }
    let config = {};
    try { config = JSON.parse(document.getElementById('table-layout-config')?.textContent || '{}'); } catch { /* Defaults remain usable. */ }
    const layouts = Object.assign(Object.create(null), config.preferences || {});
    const states = new Map();
    const clamp = (value, minimum, maximum) => Math.max(minimum, Math.min(maximum, Math.round(value)));
    const safeKey = value => /^[A-Za-z0-9][A-Za-z0-9_:-]{0,99}$/.test(String(value));
    const hash = value => { let result = 2166136261; for (const character of value) result = Math.imul(result ^ character.charCodeAt(0), 16777619); return (result >>> 0).toString(36); };
    const stop = event => { event.preventDefault(); event.stopPropagation(); };
    const button = label => { const node = document.createElement('button'); node.type = 'button'; node.className = 'btn btn-secondary btn-sm'; node.textContent = label; return node; };
    const allRows = table => [...table.tBodies].flatMap(body => [...body.rows]);
    const gripIcon = '<svg viewBox="0 0 12 16" width="12" height="16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="3" r="1.3"/><circle cx="9" cy="3" r="1.3"/><circle cx="3" cy="8" r="1.3"/><circle cx="9" cy="8" r="1.3"/><circle cx="3" cy="13" r="1.3"/><circle cx="9" cy="13" r="1.3"/></svg>';

    function initialize(table) {
        if (states.has(table) || table.dataset.tableReference === 'true' || table.tHead?.rows.length !== 1) return;
        const tableKey = table.dataset.tableKey;
        if (!/^[a-z][a-z0-9_-]{0,79}$/.test(tableKey)) return;
        const headers = [...table.tHead.rows[0].cells];
        if (!headers.length || headers.some(header => header.colSpan !== 1 || header.rowSpan !== 1)) return;
        table.id ||= `lto-table-${tableKey}`;
        table.classList.add('lto-style-table', 'is-resizable');
        const scroller = table.closest('.table-responsive, .timeline-table-scroll') || table.parentElement;
        scroller.classList.add('lto-table-scroll');
        const scope = scroller.parentElement;
        if (scope.matches('.table-card, .timeline-table-card')) scope.classList.add('lto-table-card');
        let heading = null;
        for (let node = scroller.previousElementSibling; node; node = node.previousElementSibling) {
            if (node.matches('.table-responsive, .timeline-table-scroll, .lto-table-scroll')) break;
            if (node.matches('.unified-table-heading, .lto-table-heading, .timeline-table-heading')) { heading = node; break; }
        }
        if (!heading) {
            heading = document.createElement('div'); heading.className = 'lto-table-heading';
            const title = document.createElement('h2'); title.textContent = table.dataset.tableLabel || 'Records'; heading.append(title); scroller.before(heading);
        }
        let tools = heading.querySelector(':scope > .unified-table-tools');
        if (!tools) {
            tools = document.createElement('div'); tools.className = 'unified-table-tools no-print'; heading.append(tools);
        }
        tools.setAttribute('data-table-tools', tableKey);
        tools.setAttribute('role', 'group'); tools.setAttribute('aria-label', `${table.dataset.tableLabel || 'Table'} layout`);
        const reset = button('Reset table'); reset.setAttribute('data-reset-table', ''); reset.hidden = true;
        const status = document.createElement('span'); status.className = 'unified-table-save-status'; status.hidden = true;
        status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite'); status.setAttribute('data-table-preferences-status', '');
        const retry = button('Retry save'); retry.setAttribute('data-retry-table-preferences', ''); retry.hidden = true;
        const endControl = tools.querySelector('[data-table-tools-end]');
        [reset, status, retry].forEach(control => tools.insertBefore(control, endControl));

        const fitWidth = table.dataset.tableFitWidth === 'true';
        const isHidden = column => Boolean(column.header.hidden);
        const minAllowedWidth = fitWidth ? 40 : 100;
        const keys = new Set();
        const columns = headers.map((header, index) => {
            const label = (header.querySelector('.unified-sort-link > span')?.textContent || header.textContent).trim().replace(/\s+/g, ' ');
            let key = header.dataset.columnKey || header.dataset.sortField || label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 70) || `column-${index + 1}`;
            if (!/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/.test(key) || keys.has(key)) key = `column-${index + 1}`;
            keys.add(key); header.dataset.columnKey = key;
            const selection = Boolean(header.querySelector('input[type="checkbox"]')) || /^(select|selection)$/.test(key);
            const pinned = selection || header.hasAttribute('data-table-pinned') || /^(action|actions|processing-steps)$/.test(key);
            const requestedMinimum = Number(header.dataset.minWidth);
            const minimum = Number.isFinite(requestedMinimum) && requestedMinimum >= minAllowedWidth && requestedMinimum <= 3000 ? requestedMinimum : minAllowedWidth;
            const requestedDefault = Number(header.dataset.defaultWidth);
            const defaultWidth = Number.isFinite(requestedDefault) && requestedDefault > 0 ? clamp(requestedDefault, minimum, 3000) : null;
            const requestedWeight = Number(header.dataset.colWeight);
            const weight = Number.isFinite(requestedWeight) && requestedWeight > 0 ? requestedWeight : 1;
            return { key, header, label: label || `Column ${index + 1}`, pinned, selection, minimum, defaultWidth, weight };
        });
        const byKey = new Map(columns.map(column => [column.key, column]));
        const defaultOrder = columns.map(column => column.key);
        const canReorder = table.dataset.tableReorder !== 'false' && ![...(table.tFoot?.rows || [])].some(row => [...row.cells].some(cell => cell.colSpan !== 1));
        const normalize = candidate => {
            if (!canReorder) return [...defaultOrder];
            const movable = [...new Set([...candidate, ...defaultOrder])].filter(key => byKey.has(key) && !byKey.get(key).pinned);
            return defaultOrder.map(key => byKey.get(key).pinned ? key : movable.shift());
        };
        const storageKey = `lto-table-layout:${config.userId || 'guest'}:${tableKey}`;
        let saved = layouts[tableKey] || {}, pendingLocal = false;
        try { const local = JSON.parse(window.localStorage.getItem(storageKey)); if (local) { saved = local; pendingLocal = true; } } catch { /* Account settings still work. */ }
        let order = normalize(Array.isArray(saved.column_order) ? saved.column_order : defaultOrder);
        const defaultHeight = parseInt(window.getComputedStyle(table).getPropertyValue('--lto-row-height'), 10) || 100;
        let baseHeight = Number.isFinite(saved.row_height) ? clamp(saved.row_height, 30, 400) : defaultHeight;
        const rowHeights = Object.assign(Object.create(null), Object.fromEntries(Object.entries(saved.row_heights || {}).filter(([key, value]) => safeKey(key) && Number.isFinite(value)).map(([key, value]) => [key, clamp(value, 30, 400)])));
        const widths = Object.create(null), defaults = Object.create(null), customWidths = Object.create(null);
        const autoWidth = table.dataset.tableAutoWidth === 'true';
        const measuredAutoWidths = Object.create(null);
        if (autoWidth) {
            const prevLayout = table.style.tableLayout;
            const prevWidth = table.style.width;
            const prevMinWidth = table.style.minWidth;
            table.style.tableLayout = 'auto';
            table.style.width = 'max-content';
            table.style.minWidth = '0';
            const bodyRows = allRows(table).filter(row => row.cells.length === columns.length);
            columns.forEach((column, index) => {
                const headerRect = Math.ceil(column.header.getBoundingClientRect().width || 0);
                // Reserve space for the reorder grip and resize handle added once .is-resizable is active.
                const headerWithControls = headerRect > 0 ? headerRect + (column.pinned ? 18 : 42) : 0;
                let maxCell = 0;
                for (const row of bodyRows) {
                    const cell = row.cells[index];
                    if (!cell) continue;
                    const rectW = Math.ceil(cell.getBoundingClientRect().width || 0);
                    const scrollW = Math.ceil(cell.scrollWidth || 0);
                    maxCell = Math.max(maxCell, rectW, scrollW);
                }
                const natural = Math.max(headerWithControls, maxCell);
                if (natural > 0) {
                    measuredAutoWidths[column.key] = clamp(natural + 8, column.minimum, 3000);
                }
            });
            table.style.tableLayout = prevLayout;
            table.style.width = prevWidth;
            table.style.minWidth = prevMinWidth;
        }
        // Batch all header width measurements before mutating header DOM to avoid forced reflows.
        const measuredHeaderWidths = columns.map(column => (
            column.defaultWidth !== null || measuredAutoWidths[column.key] !== undefined
                ? 0
                : (column.header.getBoundingClientRect().width || 0)
        ));
        columns.forEach((column, idx) => {
            defaults[column.key] = column.defaultWidth
                ?? measuredAutoWidths[column.key]
                ?? (column.selection ? Math.max(54, Math.ceil(measuredHeaderWidths[idx])) : clamp(measuredHeaderWidths[idx] || 160, column.minimum, 3000));
            const hasSaved = !column.selection && Number.isFinite(saved.column_widths?.[column.key]);
            if (hasSaved) customWidths[column.key] = clamp(saved.column_widths[column.key], column.minimum, 3000);
            widths[column.key] = hasSaved ? customWidths[column.key] : defaults[column.key];
            const label = document.createElement('div'); label.className = 'lto-table-header-label'; label.append(...column.header.childNodes); column.header.append(label);
        });
        const colgroup = document.createElement('colgroup');
        columns.forEach(column => { column.col = document.createElement('col'); colgroup.append(column.col); });
        table.prepend(colgroup); table.style.tableLayout = 'fixed'; table.style.minWidth = table.dataset.tableFillWidth === 'true' ? '100%' : '0';
        const rows = new Map(), boundHandles = new WeakSet();
        let saveTimer = null, saving = null, saveAgain = false, statusTimer = null;
        const tableResizer = initTableContainerResize({
            table,
            scroller,
            initialWidth: saved.table_width,
            initialHeight: saved.table_height,
            onChange: () => { refreshReset(); },
            onCommit: () => { save(); },
        });
        const hasCustomWidth = column => (fitWidth ? Object.hasOwn(customWidths, column.key) : widths[column.key] !== defaults[column.key]);
        const containerWidth = () => {
            const raw = Math.floor(Number(scroller.clientWidth) || scroller.getBoundingClientRect?.().width || 0);
            return raw > 0 ? raw : 0;
        };
        function fittedBaseline(visibleColumns) {
            const available = containerWidth();
            const result = Object.create(null);
            if (!visibleColumns.length) return result;
            if (available <= 0) {
                visibleColumns.forEach(column => { result[column.key] = defaults[column.key]; });
                return result;
            }
            const totalWeight = visibleColumns.reduce((sum, column) => sum + column.weight, 0) || visibleColumns.length;
            let assigned = 0;
            visibleColumns.forEach((column, index) => {
                const value = index === visibleColumns.length - 1
                    ? Math.max(column.minimum, available - assigned)
                    : Math.max(column.minimum, Math.round((available * column.weight) / totalWeight));
                result[column.key] = value;
                assigned += value;
            });
            if (assigned > available) {
                let excess = assigned - available;
                const byWidth = [...visibleColumns].sort((a, b) => result[b.key] - result[a.key]);
                for (const column of byWidth) {
                    if (excess <= 0) break;
                    const reducible = Math.max(0, result[column.key] - column.minimum);
                    const cut = Math.min(excess, reducible);
                    result[column.key] -= cut;
                    excess -= cut;
                }
            }
            return result;
        }
        const body = () => {
            const payload = {
                column_order: order,
                column_widths: Object.fromEntries(columns.filter(column => hasCustomWidth(column)).map(column => [column.key, fitWidth ? customWidths[column.key] : widths[column.key]])),
                row_height: baseHeight === defaultHeight ? null : baseHeight,
                row_heights: Object.fromEntries(Object.entries(rowHeights).slice(-1000)),
            };
            if (tableResizer) {
                payload.table_width = tableResizer.getWidth();
                payload.table_height = tableResizer.getHeight();
            }
            return payload;
        };
        let lastSaved = pendingLocal ? null : JSON.stringify(body());
        function showStatus(message, error = false) {
            window.clearTimeout(statusTimer); if (status.textContent !== message) status.textContent = message;
            status.hidden = !message; status.toggleAttribute('data-error', error); retry.hidden = !error;
        }
        function refreshReset() { reset.hidden = order.every((key, index) => key === defaultOrder[index]) && baseHeight === defaultHeight && !Object.keys(rowHeights).length && columns.every(column => !hasCustomWidth(column)) && (!tableResizer || tableResizer.isDefault()); }
        function renderWidths() {
            const visibleColumns = order.map(key => byKey.get(key)).filter(column => !isHidden(column));
            for (const column of columns) {
                column.col.hidden = isHidden(column);
            }
            if (fitWidth) {
                const anyVisibleCustom = visibleColumns.some(column => Object.hasOwn(customWidths, column.key));
                const baseline = fittedBaseline(visibleColumns);
                const totalWeight = visibleColumns.reduce((sum, column) => sum + column.weight, 0) || visibleColumns.length || 1;
                if (!anyVisibleCustom) {
                    for (const column of columns) {
                        if (isHidden(column)) {
                            if (column.col.style.width !== '') column.col.style.width = '';
                            continue;
                        }
                        const pct = `${(column.weight / totalWeight) * 100}%`;
                        if (column.col.style.width !== pct) column.col.style.width = pct;
                        const px = baseline[column.key] ?? defaults[column.key];
                        widths[column.key] = px;
                        const handle = column.header.querySelector('.unified-column-resizer');
                        handle?.setAttribute('aria-valuenow', String(px));
                        handle?.setAttribute('aria-valuetext', `${px} pixels`);
                    }
                    if (table.style.width !== '100%') table.style.width = '100%';
                    if (table.style.minWidth !== '100%') table.style.minWidth = '100%';
                } else {
                    let totalPx = 0;
                    for (const column of columns) {
                        if (isHidden(column)) {
                            if (column.col.style.width !== '') column.col.style.width = '';
                            continue;
                        }
                        const px = Object.hasOwn(customWidths, column.key) ? customWidths[column.key] : (baseline[column.key] ?? defaults[column.key]);
                        widths[column.key] = px;
                        totalPx += px;
                        const width = `${px}px`;
                        if (column.col.style.width !== width) column.col.style.width = width;
                        const handle = column.header.querySelector('.unified-column-resizer');
                        handle?.setAttribute('aria-valuenow', String(px));
                        handle?.setAttribute('aria-valuetext', `${px} pixels`);
                    }
                    const width = `${totalPx}px`;
                    if (table.style.width !== width) table.style.width = width;
                    if (table.style.minWidth !== '0') table.style.minWidth = '0';
                }
                refreshReset();
                return;
            }
            for (const column of columns) {
                if (isHidden(column)) {
                    if (column.col.style.width !== '') column.col.style.width = '';
                    continue;
                }
                const width = `${widths[column.key]}px`; if (column.col.style.width !== width) column.col.style.width = width;
                const handle = column.header.querySelector('.unified-column-resizer'); handle?.setAttribute('aria-valuenow', String(widths[column.key])); handle?.setAttribute('aria-valuetext', `${widths[column.key]} pixels`);
            }
            const width = `${visibleColumns.reduce((sum, column) => sum + widths[column.key], 0)}px`; if (table.style.width !== width) table.style.width = width;
            refreshReset();
        }
        function renderRow(row) {
            const height = rowHeights[row.dataset.tableRowKey] ?? baseHeight;
            if (row.style.getPropertyValue('--lto-row-height') !== `${height}px`) row.style.setProperty('--lto-row-height', `${height}px`);
            row.classList.toggle('lto-row-custom-height', Object.hasOwn(rowHeights, row.dataset.tableRowKey));
            const handle = row.querySelector('[data-row-resizer]'); handle?.setAttribute('aria-valuenow', String(height)); handle?.setAttribute('aria-valuetext', `${height} pixels`);
        }
        function renderOrder() {
            const firstVisibleKey = order.find(key => !isHidden(byKey.get(key))) ?? order[0];
            order.forEach((key, index) => {
                const column = byKey.get(key);
                if (table.tHead.rows[0].cells[index] !== column.header) table.tHead.rows[0].insertBefore(column.header, table.tHead.rows[0].cells[index] || null);
                if (colgroup.children[index] !== column.col) colgroup.insertBefore(column.col, colgroup.children[index] || null);
                for (const [row, cells] of rows) if (row.cells[index] !== cells.get(key)) row.insertBefore(cells.get(key), row.cells[index] || null);
                column.header.querySelector('.unified-column-mover')?.setAttribute('aria-label', `Move ${column.label} column, position ${index + 1} of ${order.length}`);
            });
            for (const [row, cells] of rows) {
                const handle = row.querySelector('[data-row-resizer]');
                if (handle && handle.parentElement !== cells.get(firstVisibleKey)) cells.get(firstVisibleKey).append(handle);
            }
            renderWidths();
        }
        async function flush() {
            window.clearTimeout(saveTimer);
            if (saving) { saveAgain = true; await saving; return; }
            const preferences = body(), json = JSON.stringify(preferences); if (json === lastSaved) return;
            layouts[tableKey] = preferences;
            try { window.localStorage.setItem(storageKey, json); } catch { /* Account persistence is independent. */ }
            showStatus('Saving table settings…');
            saving = (async () => {
                try {
                    const url = table.dataset.preferencesUrl || config.saveUrl?.replace('__table__', encodeURIComponent(tableKey));
                    if (!url) throw new Error('Missing preferences URL');
                    const response = await fetch(url, { method: 'PATCH', credentials: 'same-origin', keepalive: true, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' }, body: json });
                    if (!response.ok || response.redirected) throw new Error('Save failed');
                    await response.json(); lastSaved = json; try { window.localStorage.removeItem(storageKey); } catch { /* Already saved to account. */ }
                    showStatus('Table settings saved'); statusTimer = window.setTimeout(() => showStatus(''), 2500);
                } catch { showStatus('Could not save table settings.', true); }
            })();
            await saving; saving = null;
            if (saveAgain || JSON.stringify(body()) !== json) { saveAgain = false; await flush(); }
        }
        function save() { layouts[tableKey] = body(); window.clearTimeout(saveTimer); saveTimer = window.setTimeout(() => { void flush(); }, 300); }
        function move(key, destination) {
            const movable = order.filter(field => !byKey.get(field).pinned), from = movable.indexOf(key); if (from < 0) return;
            movable.splice(from, 1); movable.splice(clamp(destination, 0, movable.length), 0, key); order = normalize(movable); renderOrder(); save();
            const handle = byKey.get(key).header.querySelector('.unified-column-mover'); handle?.focus({ preventScroll: true }); handle?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
        function separator(className, label, orientation, minimum, maximum) {
            const node = document.createElement('span'); node.className = className; node.tabIndex = 0;
            node.setAttribute('role', 'separator'); node.setAttribute('aria-orientation', orientation); node.setAttribute('aria-label', label); node.setAttribute('aria-controls', table.id); node.setAttribute('aria-valuemin', String(minimum)); node.setAttribute('aria-valuemax', String(maximum)); node.setAttribute('data-export-content-ignore', '');
            node.title = 'Drag to resize. Use arrow keys (Shift for larger steps). Double-click or press Home to reset.'; return node;
        }
        function bindResize(handle, axis, read, write, resetValue, minimum, maximum, onReset = null) {
            boundHandles.add(handle); let drag = null;
            const className = axis === 'x' ? 'is-resizing-columns' : 'is-resizing-rows';
            const update = value => { write(clamp(value, minimum, maximum)); refreshReset(); };
            const resetControl = () => { if (onReset) { onReset(); refreshReset(); } else update(resetValue()); };
            function finish(event, cancel = false) {
                if (!drag || event.pointerId !== drag.id) return; const previous = drag; drag = null;
                if (cancel) { if (previous.wasDefault && onReset) { onReset(); refreshReset(); } else update(previous.value); }
                else save();
                handle.classList.remove('is-resizing'); document.documentElement.classList.remove(className);
                if (handle.hasPointerCapture?.(previous.id)) handle.releasePointerCapture(previous.id);
            }
            handle.addEventListener('pointerdown', event => { if (event.button !== 0 || drag) return; stop(event); drag = { id: event.pointerId, coordinate: event[axis === 'x' ? 'clientX' : 'clientY'], value: read(), wasDefault: Boolean(onReset && !Object.hasOwn(customWidths, handle.dataset.resizeKey || '')) }; handle.setPointerCapture?.(event.pointerId); handle.classList.add('is-resizing'); document.documentElement.classList.add(className); });
            handle.addEventListener('pointermove', event => { if (drag && event.pointerId === drag.id) update(drag.value + event[axis === 'x' ? 'clientX' : 'clientY'] - drag.coordinate); });
            handle.addEventListener('pointerup', event => finish(event)); handle.addEventListener('pointercancel', event => finish(event, true)); handle.addEventListener('lostpointercapture', event => finish(event, true)); handle.addEventListener('click', stop);
            handle.addEventListener('dblclick', event => { stop(event); resetControl(); save(); });
            handle.addEventListener('keydown', event => {
                if (event.key === 'Escape' && drag) { stop(event); finish({ pointerId: drag.id }, true); return; }
                const negative = axis === 'x' ? 'ArrowLeft' : 'ArrowUp', positive = axis === 'x' ? 'ArrowRight' : 'ArrowDown';
                if (!['Home', negative, positive].includes(event.key)) return; stop(event);
                if (event.key === 'Home') resetControl();
                else update(read() + (event.key === positive ? 1 : -1) * (event.shiftKey ? 50 : 10));
                save();
            });
        }
        function bindMover(column) {
            if (!canReorder || column.pinned) return;
            const handle = document.createElement('button'); handle.type = 'button'; handle.className = 'unified-column-mover'; handle.innerHTML = gripIcon;
            handle.setAttribute('data-export-content-ignore', ''); handle.setAttribute('aria-controls', table.id); handle.setAttribute('aria-keyshortcuts', 'ArrowLeft ArrowRight Home End'); handle.title = 'Drag to move this column. Use Left/Right arrow keys, or Home/End to move to the first/last position.';
            column.header.prepend(handle); let drag = null, frame = null;
            const clearMarkers = () => columns.forEach(value => value.header.classList.remove('is-column-drop-before', 'is-column-drop-after'));
            function findTarget() {
                clearMarkers(); drag.target = null; const bounds = table.tHead.getBoundingClientRect(); if (drag.y < bounds.top - 20 || drag.y > bounds.bottom + 20) return;
                const target = columns.find(value => { if (value.pinned || isHidden(value)) return false; const rect = value.header.getBoundingClientRect(); return drag.x >= rect.left && drag.x <= rect.right; }); if (!target) return;
                const rect = target.header.getBoundingClientRect(); drag.target = { key: target.key, after: drag.x > rect.left + rect.width / 2 }; target.header.classList.add(drag.target.after ? 'is-column-drop-after' : 'is-column-drop-before');
            }
            function scroll() { if (!drag?.moved) return; const rect = scroller.getBoundingClientRect(); if (drag.x > rect.right - 48) scroller.scrollLeft += 14; else if (drag.x < rect.left + 48) scroller.scrollLeft -= 14; findTarget(); frame = window.requestAnimationFrame(scroll); }
            function finish(event, cancel = false) {
                if (!drag || event.pointerId !== drag.id) return; const previous = drag; drag = null; if (frame !== null) window.cancelAnimationFrame(frame); frame = null; clearMarkers();
                column.header.classList.remove('is-column-dragging'); document.documentElement.classList.remove('is-reordering-columns'); if (handle.hasPointerCapture?.(previous.id)) handle.releasePointerCapture(previous.id);
                if (!cancel && previous.moved && previous.target) { const movable = order.filter(key => !byKey.get(key).pinned), from = movable.indexOf(column.key), target = movable.indexOf(previous.target.key), insertion = target + (previous.target.after ? 1 : 0); move(column.key, insertion - (from < insertion ? 1 : 0)); }
            }
            handle.addEventListener('pointerdown', event => { if (event.button !== 0 || drag) return; stop(event); handle.focus({ preventScroll: true }); drag = { id: event.pointerId, startX: event.clientX, x: event.clientX, y: event.clientY, moved: false }; handle.setPointerCapture?.(event.pointerId); });
            handle.addEventListener('pointermove', event => { if (!drag || event.pointerId !== drag.id) return; drag.x = event.clientX; drag.y = event.clientY; if (!drag.moved && Math.abs(drag.x - drag.startX) >= 4) { drag.moved = true; column.header.classList.add('is-column-dragging'); document.documentElement.classList.add('is-reordering-columns'); scroll(); } else if (drag.moved) findTarget(); });
            handle.addEventListener('pointerup', event => finish(event)); handle.addEventListener('pointercancel', event => finish(event, true)); handle.addEventListener('lostpointercapture', event => finish(event, true)); handle.addEventListener('click', stop);
            handle.addEventListener('keydown', event => {
                if (event.key === 'Escape' && drag) { stop(event); finish({ pointerId: drag.id }, true); return; }
                if (drag || !['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
                stop(event);
                const visibleMovable = order.filter(key => !byKey.get(key).pinned && !isHidden(byKey.get(key)));
                const visibleIndex = visibleMovable.indexOf(column.key);
                if (visibleIndex < 0) return;
                const targetVisibleIndex = event.key === 'Home' ? 0 : event.key === 'End' ? visibleMovable.length - 1 : clamp(visibleIndex + (event.key === 'ArrowRight' ? 1 : -1), 0, visibleMovable.length - 1);
                if (targetVisibleIndex === visibleIndex) return;
                const movable = order.filter(key => !byKey.get(key).pinned);
                move(column.key, movable.indexOf(visibleMovable[targetVisibleIndex]));
            });
        }
        columns.forEach(column => {
            bindMover(column); if (column.selection) return;
            const handle = separator('unified-column-resizer', `Resize ${column.label} column`, 'vertical', column.minimum, 3000); column.header.append(handle);
            if (fitWidth) {
                handle.dataset.resizeKey = column.key;
                bindResize(
                    handle, 'x',
                    () => {
                        if (Object.hasOwn(customWidths, column.key)) return customWidths[column.key];
                        const visible = order.map(key => byKey.get(key)).filter(col => !isHidden(col));
                        return fittedBaseline(visible)[column.key] ?? widths[column.key];
                    },
                    value => { customWidths[column.key] = value; widths[column.key] = value; renderWidths(); },
                    () => widths[column.key],
                    column.minimum, 3000,
                    () => { delete customWidths[column.key]; renderWidths(); }
                );
            } else {
                bindResize(handle, 'x', () => widths[column.key], value => { widths[column.key] = value; renderWidths(); }, () => defaults[column.key], column.minimum, 3000);
            }
        });
        function refresh() {
            const currentRows = allRows(table), connected = new Set(currentRows); for (const row of rows.keys()) if (!connected.has(row)) rows.delete(row);
            const dataRows = currentRows.filter(row => row.cells.length === columns.length && [...row.cells].every(cell => cell.colSpan === 1 && cell.rowSpan === 1));
            const natural = table.dataset.tableRowHeight === 'auto'
                || dataRows.some(row => row.querySelector('input:not([type="checkbox"]):not([type="hidden"]), select, textarea'));
            table.dataset.tableNaturalRows = String(natural); scroller.dataset.tableNaturalRows = String(natural);
            const firstVisibleKey = order.find(key => !isHidden(byKey.get(key))) ?? order[0];
            const rowKeys = new Set();
            currentRows.forEach(row => {
                if (!dataRows.includes(row)) { row.classList.add('lto-table-detail-row'); return; }
                row.classList.add('lto-table-data-row');
                let key = row.dataset.tableRowKey || row.dataset.transferId || row.dataset.recordId || row.dataset.rfpId || row.id;
                if (key && !safeKey(key)) key = `row-${hash(String(key))}`;
                if (!key || rowKeys.has(key)) { const text = [...row.cells].map(cell => cell.textContent.trim()).join('|'); key = `row-${hash(text)}`; let suffix = 1; while (rowKeys.has(key)) key = `row-${hash(text)}-${suffix++}`; }
                row.dataset.tableRowKey = key; rowKeys.add(key);
                const known = rows.get(row);
                if (!known || [...row.cells].some(cell => ![...known.values()].includes(cell))) rows.set(row, new Map([...row.cells].map((cell, index) => { const field = byKey.has(cell.dataset.ltoColumnKey) ? cell.dataset.ltoColumnKey : (known ? order[index] : defaultOrder[index]); cell.dataset.ltoColumnKey = field; return [field, cell]; })));
                for (const cell of rows.get(row).values()) {
                    cell.querySelectorAll('[data-row-resizer]').forEach(handle => { if (!boundHandles.has(handle)) handle.remove(); });
                    if (!cell.querySelector(':scope > .unified-cell-content')) { const wrapper = document.createElement('div'); wrapper.className = 'unified-cell-content'; wrapper.append(...[...cell.childNodes].filter(node => !node.matches?.('[data-row-resizer]'))); cell.prepend(wrapper); }
                }
                const first = rows.get(row).get(firstVisibleKey); let handle = row.querySelector('[data-row-resizer]');
                if (!handle) { handle = separator('unified-row-resizer', `Resize row ${key}`, 'horizontal', 30, 400); handle.setAttribute('data-row-resizer', ''); first.append(handle); bindResize(handle, 'y', () => rowHeights[row.dataset.tableRowKey] ?? baseHeight, value => { if (value === baseHeight) delete rowHeights[row.dataset.tableRowKey]; else rowHeights[row.dataset.tableRowKey] = value; renderRow(row); }, () => baseHeight, 30, 400); }
                else if (handle.parentElement !== first) first.append(handle);
                renderRow(row);
            });
            renderOrder();
        }
        if (fitWidth) {
            let resizeRaf = 0;
            const scheduleRenderWidths = () => {
                if (resizeRaf) return;
                const run = () => { resizeRaf = 0; if (table.isConnected) renderWidths(); };
                if (typeof window.requestAnimationFrame === 'function') resizeRaf = window.requestAnimationFrame(run);
                else run();
            };
            if (typeof window.ResizeObserver === 'function') {
                new window.ResizeObserver(scheduleRenderWidths).observe(scroller);
            } else {
                window.addEventListener?.('resize', scheduleRenderWidths);
            }
        }
        reset.addEventListener('click', () => { order = [...defaultOrder]; baseHeight = defaultHeight; Object.keys(rowHeights).forEach(key => delete rowHeights[key]); Object.keys(customWidths).forEach(key => delete customWidths[key]); columns.forEach(column => { widths[column.key] = defaults[column.key]; }); tableResizer?.reset(); renderOrder(); refresh(); save(); });
        retry.addEventListener('click', () => { void flush(); });
        states.set(table, { refresh, flush }); refresh(); if (pendingLocal) showStatus('Could not save table settings.', true);
        return true;
    }
    function refresh(root = document) {
        const justInitialized = new Set();
        const tryInit = tbl => {
            if (!states.has(tbl) && initialize(tbl)) justInitialized.add(tbl);
        };
        if (root.matches?.('[data-table-key][data-resizable-columns]')) tryInit(root);
        root.querySelectorAll('[data-table-key][data-resizable-columns]').forEach(tryInit);
        for (const [table, state] of states) {
            if (!table.isConnected) { void state.flush(); states.delete(table); continue; }
            if (!justInitialized.has(table)) state.refresh();
        }
    }
    window.LTOTables = { refresh, flush: () => Promise.all([...states.values()].map(state => state.flush())) }; refresh();
    let scheduled = false;
    if (window.MutationObserver) new window.MutationObserver(records => {
        const relevant = records.some(record => [...record.addedNodes, ...record.removedNodes].some(node => node.nodeType === 1 && !node.matches?.('.unified-column-mover, .unified-column-resizer, .unified-row-resizer, .unified-table-resize-frame, .unified-table-resizer') && (record.target.closest?.('[data-table-key][data-resizable-columns]') || node.matches?.('[data-table-key][data-resizable-columns]') || node.querySelector?.('[data-table-key][data-resizable-columns]'))));
        if (relevant && !scheduled) { scheduled = true; window.requestAnimationFrame(() => { scheduled = false; refresh(); }); }
    }).observe(document.body, { childList: true, subtree: true });
    document.addEventListener('visibilitychange', () => { if (document.hidden) void window.LTOTables.flush(); }); window.addEventListener('pagehide', () => { void window.LTOTables.flush(); });
})();
})();
