import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/lto-table-columns.js', import.meta.url), 'utf8');
const defaultOrder = ['customer', 'branch', 'plate_assignment', 'region'];

class Element {
    constructor(tagName, dataset = {}) {
        this.tagName = tagName;
        this.dataset = { ...dataset };
        this.children = [];
        this.attributes = {};
        this.listeners = new Map();
        this.captures = new Set();
        this.hidden = false;
        this.textContent = '';
        this.style = { setProperty(name, value) { this[name] = value; }, removeProperty(name) { delete this[name]; } };
        const classes = new Set();
        this.classList = {
            add: (...names) => names.forEach(name => classes.add(name)),
            remove: (...names) => names.forEach(name => classes.delete(name)),
            contains: name => classes.has(name),
        };
    }
    get cells() { return this.children; }
    append(...children) {
        children.forEach(child => {
            if (child.parentElement) child.parentElement.children = child.parentElement.children.filter(other => other !== child);
            child.parentElement = this;
            this.children.push(child);
        });
    }
    insertBefore(child, reference) {
        if (child.parentElement) child.parentElement.children = child.parentElement.children.filter(other => other !== child);
        child.parentElement = this;
        const idx = reference ? this.children.indexOf(reference) : -1;
        if (idx >= 0) this.children.splice(idx, 0, child);
        else this.children.push(child);
        return child;
    }
    appendChild(child) { this.append(child); return child; }
    after(sibling) {
        const parent = this.parentElement;
        parent.append(sibling);
        parent.children.pop();
        parent.children.splice(parent.children.indexOf(this) + 1, 0, sibling);
    }
    prepend(child) { this.append(child); this.children.unshift(this.children.pop()); }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    toggleAttribute(name, active) { if (active) this.setAttribute(name, ''); else this.removeAttribute(name); }
    removeAttribute(name) { delete this.attributes[name]; }
    addEventListener(type, callback) {
        if (!this.listeners.has(type)) this.listeners.set(type, []);
        this.listeners.get(type).push(callback);
    }
    async fire(type, values = {}) {
        const event = { button: 0, pointerId: 1, clientX: 0, clientY: 60,
            preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; }, ...values };
        for (const callback of this.listeners.get(type) || []) await callback(event);
        return event;
    }
    querySelector(selector) {
        if (selector === '.unified-sort-link > span') return this.label;
        const field = selector.match(/^\[data-vehicle-field="(.+)"\]$/)?.[1];
        if (field) return this.children.find(child => child.dataset.vehicleField === field) || null;
        const descendants = this.children.flatMap(child => [child, ...child.descendants()]);
        if (selector === '[data-row-resizer]') return descendants.find(child => 'rowResizer' in child.dataset) || null;
        if (selector === '[role="separator"]') return descendants.find(child => child.attributes.role === 'separator') || null;
        return null;
    }
    descendants() { return this.children.flatMap(child => [child, ...child.descendants()]); }
    focus() { this.focused = true; }
    scrollIntoView() { this.revealed = true; }
    setPointerCapture(id) { this.captures.add(id); }
    hasPointerCapture(id) { return this.captures.has(id); }
    releasePointerCapture(id) { this.captures.delete(id); }
    getBoundingClientRect() { return this.rect || { left: 0, right: 200, width: 200, top: 40, bottom: 80 }; }
}

function setup({ order, withDocuments = false, preferences = {}, failingSave = false } = {}) {
    const canonicalOrder = withDocuments ? ['customer', 'cs_no', ...defaultOrder.slice(1)] : defaultOrder;
    order ??= canonicalOrder;
    const table = new Element('table', { tablePreferences: JSON.stringify(preferences),
        defaultColumnOrder: JSON.stringify(canonicalOrder), preferencesUrl: '/profile/lto-table-preferences' });
    table.id = 'unifiedProcessingTable';
    const headerRow = new Element('tr');
    const selectionHeader = new Element('th');
    selectionHeader.naturalWidth = 54;
    headerRow.append(selectionHeader);
    const naturalWidths = { customer: 240, cs_no: 140, branch: 210, plate_assignment: 180, region: 120 };
    const headers = new Map(order.map(field => {
        const header = new Element('th', { sortField: field });
        header.naturalWidth = naturalWidths[field];
        header.label = { textContent: field.toUpperCase() };
        headerRow.append(header);
        if (field === 'cs_no') {
            const documentsHeader = new Element('th', { vehicleDocuments: '' });
            documentsHeader.naturalWidth = 190;
            headerRow.append(documentsHeader);
        }
        return [field, header];
    }));
    const thead = new Element('thead');
    thead.rows = [headerRow];
    thead.append(headerRow);
    table.tHead = thead;
    const body = new Element('tbody');
    const rows = ['12', '24'].map(recordId => {
        const row = new Element('tr', { recordId, rowKind: 'unit' });
        const selection = new Element('td', { unitSelectionCell: '' });
        const resizer = new Element('span', { rowResizer: '' });
        selection.append(resizer);
        row.append(selection);
        order.forEach(field => {
            const cell = new Element('td', { vehicleField: field });
            cell.textContent = `${recordId}:${field}`;
            row.append(cell);
            if (field === 'cs_no') row.append(new Element('td', { vehicleDocuments: '' }));
        });
        body.append(row);
        return row;
    });
    const composer = new Element('tr', { rowComposer: '' });
    const composerCell = new Element('td');
    composerCell.setAttribute('colspan', String(headerRow.cells.length));
    composer.append(composerCell);
    body.append(composer);
    table.append(thead, body);
    table.querySelectorAll = () => rows;
    const scroller = { scrollLeft: 0, getBoundingClientRect: () => ({ left: 0, right: 2000 }) };
    table.closest = () => scroller;
    headerRow.children.forEach(header => {
        header.getBoundingClientRect = () => {
            const group = table.children.find(child => child.tagName === 'colgroup');
            const position = headerRow.children.indexOf(header);
            const widthAt = index => Number.parseFloat(group?.children[index]?.style.width) || headerRow.children[index].naturalWidth;
            const left = headerRow.children.slice(0, position).reduce((sum, _, index) => sum + widthAt(index), 0) - scroller.scrollLeft;
            const width = widthAt(position);
            return { left, right: left + width, width, top: 40, bottom: 80 };
        };
    });
    const reset = new Element('button');
    const status = new Element('span');
    const retry = new Element('button');
    const help = new Element('p');
    const documentElement = new Element('html');
    const document = new Element('document');
    document.documentElement = documentElement;
    document.createElement = tagName => new Element(tagName);
    document.querySelector = selector => ({
        '[data-resizable-columns]': table, '[data-reset-table]': reset,
        '[data-table-preferences-status]': status, '[data-retry-table-preferences]': retry,
        '[data-column-resize-help]': help, 'meta[name="csrf-token"]': { content: 'test-csrf' },
    })[selector] || null;
    const timers = new Map();
    const frames = new Map();
    let nextId = 0;
    const requests = [];
    const save = { failing: failingSave };
    const window = new Element('window');
    Object.assign(window, {
        getComputedStyle: () => ({ getPropertyValue: () => '100' }),
        setTimeout(callback, delay) { const id = ++nextId; timers.set(id, { callback, delay }); return id; },
        clearTimeout: id => timers.delete(id),
        requestAnimationFrame(callback) { const id = ++nextId; frames.set(id, callback); return id; },
        cancelAnimationFrame: id => frames.delete(id),
    });
    vm.runInNewContext(source, { document, window, async fetch(url, options) {
        requests.push({ url, ...options, body: JSON.parse(options.body) });
        return { ok: !save.failing, redirected: false, json: async () => ({}) };
    } });
    const handle = field => headers.get(field).children.find(child => child.className === 'unified-column-mover');
    return {
        table, headerRow, headers, rows, composer, reset, status, retry, requests, save, documentElement, scroller, frames,
        handle, order: () => headerRow.children.filter(header => header.dataset.sortField).map(header => header.dataset.sortField),
        columns: () => table.children.find(child => child.tagName === 'colgroup').children,
        async flush() {
            const scheduled = [...timers.entries()].filter(([, timer]) => timer.delay === 300);
            for (const [id, timer] of scheduled) { timers.delete(id); await timer.callback(); }
        },
        async drag(field, target, { after = false, cancel = false, key = null, y = 60 } = {}) {
            const grip = handle(field);
            await grip.fire('pointerdown', { clientX: headers.get(field).getBoundingClientRect().left + 8 });
            const bounds = headers.get(target).getBoundingClientRect();
            await grip.fire('pointermove', { clientX: after ? bounds.right - 8 : bounds.left + 8, clientY: y });
            if (key) await grip.fire('keydown', { key });
            else await grip.fire(cancel ? 'pointercancel' : 'pointerup');
        },
    };
}

function assertAligned(state, order) {
    assert.deepEqual(state.order(), order);
    state.rows.forEach(row => {
        assert.ok('unitSelectionCell' in row.cells[0].dataset);
        assert.deepEqual(row.cells.slice(1).map(cell => cell.dataset.vehicleField), order);
        assert.deepEqual(row.cells.slice(1).map(cell => cell.textContent), order.map(field => `${row.dataset.recordId}:${field}`));
    });
    assert.equal(state.composer.cells.length, 1);
    assert.equal(state.composer.cells[0].attributes.colspan, '5');
}

test('Documents follows CS No when it moves and when the columns reset', async () => {
    const state = setup({ withDocuments: true });
    const documentsHeader = state.headerRow.cells[3];
    const documentsColumn = state.columns()[3];
    const documentsCells = state.rows.map(row => row.cells[3]);
    for (const move of [() => state.handle('cs_no').fire('keydown', { key: 'End' }), () => state.reset.fire('click')]) {
        await move();
        const csIndex = state.headerRow.cells.indexOf(state.headers.get('cs_no'));
        assert.equal(state.headerRow.cells[csIndex + 1], documentsHeader);
        assert.equal(state.columns()[csIndex + 1], documentsColumn);
        state.rows.forEach((row, index) => {
            assert.equal(row.cells[csIndex].dataset.vehicleField, 'cs_no');
            assert.equal(row.cells[csIndex + 1], documentsCells[index]);
        });
        await state.flush();
        assert.ok(!state.requests.at(-1).body.column_order.includes('documents'));
    }
});

test('dragging moves headers, data cells and column widths together and saves the new order', async () => {
    const state = setup({ preferences: { column_widths: { customer: 360 }, row_heights: { 12: 72 } } });
    await state.drag('customer', 'plate_assignment', { after: true });
    assertAligned(state, ['branch', 'plate_assignment', 'customer', 'region']);
    assert.deepEqual(state.columns().map(col => col.style.width), ['54px', '210px', '180px', '360px', '120px']);
    assert.equal(state.rows[0].style['--lto-row-height'], '72px');
    assert.equal(state.reset.hidden, false);
    await state.flush();
    assert.deepEqual(state.requests[0].body, {
        column_order: ['branch', 'plate_assignment', 'customer', 'region'],
        column_widths: { customer: 360 }, row_height: null, row_heights: { 12: 72 },
    });
    assert.equal(state.requests[0].headers['X-CSRF-TOKEN'], 'test-csrf');
    assert.equal(state.status.textContent, 'Table settings saved');
});

test('a column can move in either direction and into the first or last data position', async () => {
    const state = setup();
    await state.drag('region', 'customer');
    assertAligned(state, ['region', 'customer', 'branch', 'plate_assignment']);
    await state.drag('region', 'plate_assignment', { after: true });
    assertAligned(state, defaultOrder);
    await state.flush();
    assert.equal(state.requests.length, 0);
    assert.equal(state.reset.hidden, true);
});

test('cancelling, Escape, loss of pointer capture and dropping away from the header preserve the layout', async () => {
    for (const options of [{ cancel: true }, { key: 'Escape' }, { y: 200 }]) {
        const state = setup();
        await state.drag('customer', 'region', { after: true, ...options });
        assertAligned(state, defaultOrder);
        await state.flush();
        assert.equal(state.requests.length, 0);
        assert.equal(state.frames.size, 0);
        assert.equal(state.documentElement.classList.contains('is-reordering-columns'), false);
    }
    const state = setup();
    await state.handle('customer').fire('pointerdown', { clientX: 60 });
    await state.handle('customer').fire('pointermove', { clientX: 800 });
    await state.handle('customer').fire('lostpointercapture');
    assertAligned(state, defaultOrder);
    assert.equal(state.frames.size, 0);
});

test('keyboard moves preserve sorting controls and resizing still follows the same field after reordering', async () => {
    const state = setup();
    const grip = state.handle('branch');
    const event = await grip.fire('keydown', { key: 'ArrowRight' });
    assert.equal(event.defaultPrevented, true);
    assert.equal(event.stopped, true);
    assertAligned(state, ['customer', 'plate_assignment', 'branch', 'region']);
    const resizer = state.headers.get('branch').querySelector('[role="separator"]');
    await resizer.fire('keydown', { key: 'ArrowRight' });
    assert.equal(state.columns()[3].style.width, '220px');
    assert.equal(state.columns()[1].style.width, '240px');
    await grip.fire('keydown', { key: 'Home' });
    assertAligned(state, ['branch', 'customer', 'plate_assignment', 'region']);
    assert.equal(state.columns()[1].style.width, '220px');
    await grip.fire('keydown', { key: 'End' });
    assertAligned(state, ['customer', 'plate_assignment', 'region', 'branch']);
    assert.match(grip.attributes['aria-label'], /position 4 of 4/);
    assert.equal(grip.revealed, true);
    await state.flush();
    assert.deepEqual(state.requests[0].body.column_widths, { branch: 220 });
});

test('reset restores canonical order, dimensions and row heights after loading a saved order', async () => {
    const state = setup({ order: [...defaultOrder].reverse(), preferences: {
        column_widths: { customer: 360 }, row_height: 140, row_heights: { 12: 72 },
    } });
    assert.equal(state.reset.hidden, false);
    await state.reset.fire('click');
    assertAligned(state, defaultOrder);
    assert.deepEqual(state.columns().map(col => col.style.width), ['54px', '240px', '210px', '180px', '120px']);
    assert.equal(state.rows[0].style['--lto-row-height'], '100px');
    assert.equal(state.reset.hidden, true);
    await state.flush();
    assert.deepEqual(state.requests[0].body, { column_order: defaultOrder, column_widths: {}, row_height: null, row_heights: {} });
});

test('dragging at a viewport edge scrolls horizontally and stops scrolling after the drop', async () => {
    const state = setup();
    state.scroller.getBoundingClientRect = () => ({ left: 0, right: 500 });
    await state.handle('customer').fire('pointerdown', { clientX: 65 });
    await state.handle('customer').fire('pointermove', { clientX: 490 });
    assert.ok(state.scroller.scrollLeft > 0);
    assert.equal(state.frames.size, 1);
    await state.handle('customer').fire('pointercancel');
    assert.equal(state.frames.size, 0);
    assertAligned(state, defaultOrder);
});

test('failed preference saves keep the visible order and Retry saves that order', async () => {
    const state = setup({ failingSave: true });
    await state.handle('customer').fire('keydown', { key: 'End' });
    await state.flush();
    const order = ['branch', 'plate_assignment', 'region', 'customer'];
    assertAligned(state, order);
    assert.equal(state.retry.hidden, false);
    assert.equal(state.status.textContent, 'Could not save table settings.');
    state.save.failing = false;
    await state.retry.fire('click');
    await new Promise(done => setImmediate(done));
    assert.deepEqual(state.requests.at(-1).body.column_order, order);
    assert.equal(state.retry.hidden, true);
    assert.equal(state.status.textContent, 'Table settings saved');
});

test('resizable reference table resizes width, height and corner, cancels on Escape, resets and saves to account', async () => {
    const host = new Element('div');
    host.clientWidth = 1400;
    const card = new Element('div');
    card.classList.add('table-card');
    card.rect = { left: 0, right: 1400, width: 1400, top: 0, bottom: 520, height: 520 };
    const scrollerEl = new Element('div');
    scrollerEl.classList.add('table-responsive');
    scrollerEl.rect = { left: 0, right: 1400, width: 1400, top: 40, bottom: 480, height: 440 };
    scrollerEl.clientWidth = 1390;
    scrollerEl.closest = selector => selector.includes('.table-card') ? card : null;
    host.append(card);
    card.append(scrollerEl);

    const canonicalOrder = defaultOrder;
    const table = new Element('table', {
        resizableTable: '',
        tablePreferences: JSON.stringify({ column_widths: {}, row_height: null, row_heights: {}, table_width: 1000, table_height: 500 }),
        defaultColumnOrder: JSON.stringify(canonicalOrder),
        preferencesUrl: '/profile/lto-table-preferences',
    });
    table.id = 'unifiedProcessingTable';
    table.hasAttribute = name => name === 'data-resizable-table';
    const headerRow = new Element('tr');
    const selectionHeader = new Element('th');
    selectionHeader.naturalWidth = 54;
    headerRow.append(selectionHeader);
    const naturalWidths = { customer: 240, branch: 210, plate_assignment: 180, region: 120 };
    canonicalOrder.forEach(field => {
        const header = new Element('th', { sortField: field });
        header.naturalWidth = naturalWidths[field];
        header.label = { textContent: field.toUpperCase() };
        headerRow.append(header);
    });
    const thead = new Element('thead');
    thead.rows = [headerRow];
    thead.append(headerRow);
    table.tHead = thead;
    const body = new Element('tbody');
    table.append(thead, body);
    table.querySelectorAll = () => [];
    table.closest = () => scrollerEl;
    scrollerEl.append(table);

    const reset = new Element('button');
    const status = new Element('span');
    const retry = new Element('button');
    const documentElement = new Element('html');
    const document = new Element('document');
    document.documentElement = documentElement;
    document.createElement = tagName => new Element(tagName);
    document.querySelector = selector => ({
        '[data-resizable-columns]': table,
        '[data-reset-table]': reset,
        '[data-table-preferences-status]': status,
        '[data-retry-table-preferences]': retry,
        'meta[name="csrf-token"]': { content: 'test-csrf' },
    })[selector] || null;
    const timers = new Map();
    let nextId = 0;
    const requests = [];
    const window = new Element('window');
    Object.assign(window, {
        getComputedStyle: () => ({ getPropertyValue: () => '100', paddingLeft: '0px', paddingRight: '0px' }),
        setTimeout(callback, delay) { const id = ++nextId; timers.set(id, { callback, delay }); return id; },
        clearTimeout: id => timers.delete(id),
        requestAnimationFrame: () => ++nextId,
        cancelAnimationFrame: () => {},
    });
    vm.runInNewContext(source, { document, window, async fetch(url, options) {
        requests.push({ url, ...options, body: JSON.parse(options.body) });
        return { ok: true, redirected: false, json: async () => ({}) };
    } });
    const flush = async () => {
        for (const [id, timer] of [...timers.entries()]) {
            if (timer.delay === 300) { timers.delete(id); await timer.callback(); }
        }
    };

    // Initial saved size is restored immediately and Reset table is visible.
    assert.equal(card.classList.contains('is-table-width-resized'), true);
    assert.equal(card.style['--lto-table-width'], '1000px');
    assert.equal(scrollerEl.classList.contains('is-table-height-resized'), true);
    assert.equal(scrollerEl.style['--lto-table-height'], '500px');
    assert.equal(reset.hidden, false);

    const frame = card.children.find(child => child.className === 'unified-table-resize-frame');
    assert.ok(frame);
    const handleX = frame.children.find(child => child.dataset.tableResizer === 'width');
    const handleY = frame.children.find(child => child.dataset.tableResizer === 'height');
    const handleCorner = frame.children.find(child => child.dataset.tableResizer === 'both');
    assert.ok(handleX && handleY && handleCorner);

    // Dragging corner resizes both dimensions, and Escape cancels without saving.
    await handleCorner.fire('pointerdown', { pointerId: 3, clientX: 500, clientY: 500 });
    await handleCorner.fire('pointermove', { pointerId: 3, clientX: 620, clientY: 640 });
    assert.equal(card.style['--lto-table-width'], '1120px');
    assert.equal(scrollerEl.style['--lto-table-height'], '640px');
    await handleCorner.fire('keydown', { key: 'Escape' });
    assert.equal(card.style['--lto-table-width'], '1000px');
    assert.equal(scrollerEl.style['--lto-table-height'], '500px');
    assert.equal(documentElement.classList.contains('is-resizing-table-both'), false);
    await flush();
    assert.equal(requests.length, 0);

    // Dragging height handle persists new height and preserves width.
    await handleY.fire('pointerdown', { pointerId: 4, clientX: 200, clientY: 400 });
    await handleY.fire('pointermove', { pointerId: 4, clientX: 200, clientY: 560 });
    await handleY.fire('pointerup', { pointerId: 4, clientX: 200, clientY: 560 });
    assert.equal(scrollerEl.style['--lto-table-height'], '660px');
    await flush();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].body.table_width, 1000);
    assert.equal(requests[0].body.table_height, 660);

    // Keyboard resize on width handle and double-click reset on width only.
    await handleX.fire('keydown', { key: 'ArrowLeft', shiftKey: true });
    assert.equal(card.style['--lto-table-width'], '950px');
    await handleX.fire('dblclick');
    assert.equal(card.classList.contains('is-table-width-resized'), false);
    assert.equal(scrollerEl.style['--lto-table-height'], '660px');
    await flush();
    assert.equal(requests.at(-1).body.table_width, null);
    assert.equal(requests.at(-1).body.table_height, 660);

    // Reset table button resets table height as well and hides itself.
    await reset.fire('click');
    assert.equal(scrollerEl.classList.contains('is-table-height-resized'), false);
    assert.equal(reset.hidden, true);
    await flush();
    assert.equal(requests.at(-1).body.table_width, null);
    assert.equal(requests.at(-1).body.table_height, null);
});
