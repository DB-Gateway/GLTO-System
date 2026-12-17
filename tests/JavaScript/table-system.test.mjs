import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const scriptUrl = new URL('../../public/js/lto-table-columns.js', import.meta.url);

function setup({ preferences = {}, failingSave = false, reorder = true, groupedFooter = false, withInput = false, storedLayouts = {}, emptyFirst = false, withReference = false, firstColumnSizing = {}, fillWidth = false, hiddenHead = false, naturalRows = false, withEndControl = false, withComposerHeading = false, plateRequests = false } = {}) {
    const { document, window: domWindow } = parseHTML(`<!doctype html><html><head>
        <meta name="csrf-token" content="table-test-csrf">
        <script type="application/json" id="table-layout-config">${JSON.stringify({
            userId: 17, preferences, saveUrl: '/profile/table-preferences/__table__',
        })}</script></head><body>
        ${withReference ? `<div class="table-card"><div class="unified-table-heading"><div class="unified-table-tools">
            <button data-reset-table hidden>Reset table</button><span data-table-preferences-status hidden></span><button data-retry-table-preferences hidden>Retry save</button>
            </div></div><div class="table-responsive"><table id="reference-table" data-table-reference="true" data-resizable-columns data-preferences-url="/profile/lto-table-preferences" data-table-preferences='{"column_widths":{"customer":300},"row_height":120,"row_heights":{"7":72}}'>
            <thead><tr><th data-width="54">Select</th><th data-sort-field="customer" data-width="220"><a class="unified-sort-link"><span>Customer</span></a></th></tr></thead>
            <tbody><tr data-row-kind="unit" data-record-id="7"><td><span data-row-resizer hidden></span></td><td data-vehicle-field="customer"><div class="unified-cell-content">Reference vehicle</div></td></tr></tbody>
            </table></div></div>` : ''}
        <div class="table-responsive" id="first-scroll"><table id="first" class="gls-table" data-resizable-columns data-table-key="transfers" data-table-label="Transfers" ${reorder ? '' : 'data-table-reorder="false"'}>
            <thead><tr><th data-column-key="customer" data-width="220"><a href="/sort/customer">Customer</a></th><th data-column-key="status" data-width="140">Status</th></tr></thead>
            <tbody><tr data-table-row-key="unit:12" data-record-id="12"><td>Customer one${withInput ? '<input id="native-edit" name="reference" value="Original">' : ''}</td><td>Pending</td></tr>
                <tr id="detail-row"><td colspan="2"><button id="detail-action">Review transfer</button></td></tr>
                <tr data-table-row-key="unit:24" data-record-id="24"><td>Customer two</td><td>Accepted</td></tr></tbody>
            ${groupedFooter ? '<tfoot><tr><td colspan="2" id="grouped-total">Total: 2</td></tr></tfoot>' : ''}
        </table></div>
        <div class="table-responsive" id="second-scroll"><table id="second" class="gls-table" data-resizable-columns data-table-key="users" data-table-label="Users">
            <thead><tr><th data-column-key="name" data-width="180">Name</th><th data-column-key="email" data-width="260">Email</th></tr></thead>
            <tbody><tr data-table-row-key="user:3"><td>Sample user</td><td>user@example.test</td></tr></tbody>
        </table></div>
        <table id="printed-form"><thead><tr><th>Account</th><th>Amount</th></tr></thead><tbody><tr><td>Registration</td><td>5000</td></tr></tbody></table>
        </body></html>`);
    if (plateRequests) {
        const view = readFileSync(new URL('../../resources/views/lto/_request-composer.blade.php', import.meta.url), 'utf8');
        const markup = view.match(/<table[^>]*data-table-key="lto-composer-plate-requests"[\s\S]*?<\/table>/)?.[0];
        assert.ok(markup, 'Plate request table is present in the composer view');
        const holder = document.createElement('div');
        holder.innerHTML = markup;
        const table = holder.querySelector('table');
        table.id = 'first';
        table.querySelector('thead').hidden = false;
        table.querySelector('tbody').innerHTML = '<tr data-table-row-key="plate-request:0"><td data-lto-column-key="vehicle-customer">CS 001</td><td data-lto-column-key="plate-request-type">Plate Ending</td><td data-lto-column-key="plate-details">8</td><td data-lto-column-key="amount"><input value="100"></td><td data-lto-column-key="actions"><button type="button">Remove</button></td></tr>';
        document.getElementById('first').replaceWith(table);
    }
    const window = {
        Event: domWindow.Event, HTMLElement: domWindow.HTMLElement, Node: domWindow.Node,
        addEventListener: (...args) => document.addEventListener(...args),
    };
    const elementPrototype = window.HTMLElement.prototype;
    const getters = {
        tHead() { return [...this.children].find(child => child.tagName === 'THEAD') || null; },
        tBodies() { return [...this.children].filter(child => child.tagName === 'TBODY'); },
        tFoot() { return [...this.children].find(child => child.tagName === 'TFOOT') || null; },
        rows() { return this.tagName === 'TABLE' ? [...this.querySelectorAll(':scope > thead > tr, :scope > tbody > tr, :scope > tfoot > tr')] : [...this.children].filter(child => child.tagName === 'TR'); },
        cells() { return [...this.children].filter(child => ['TD', 'TH'].includes(child.tagName)); },
        colSpan() { return Number(this.getAttribute('colspan')) || 1; },
        rowSpan() { return Number(this.getAttribute('rowspan')) || 1; },
        cellIndex() { return this.parentElement.cells.indexOf(this); },
        rowIndex() { return this.closest('table').rows.indexOf(this); },
        offsetWidth() { return this.getBoundingClientRect().width; },
        offsetHeight() { return this.getBoundingClientRect().height; },
        clientWidth() { return this.getBoundingClientRect().width; },
        clientHeight() { return this.getBoundingClientRect().height; },
    };
    for (const [name, get] of Object.entries(getters)) Object.defineProperty(elementPrototype, name, { configurable: true, get });
    elementPrototype.getBoundingClientRect = function () {
        if (this.tagName === 'TH' && this.closest('thead')?.hidden) {
            return { left: 0, right: 0, width: 0, top: 0, bottom: 0, height: 0 };
        }
        const table = this.closest('table');
        const head = table?.tHead?.rows[0];
        const headers = head?.cells || [];
        const columns = [...(table?.querySelector(':scope > colgroup')?.children || [])];
        const widths = headers.map((header, index) => Number.parseFloat(columns[index]?.style.width) || Number(header.dataset.width) || 180);
        const total = widths.reduce((sum, width) => sum + width, 0) || 480;
        const index = this.tagName === 'TH' ? headers.indexOf(this) : 0;
        const left = this.tagName === 'TH' ? widths.slice(0, index).reduce((sum, width) => sum + width, 0) : 0;
        const width = this.tagName === 'TH' ? widths[index] : this.classList.contains('table-responsive') ? 480 : total;
        const height = this.tagName === 'TR' && this.parentElement?.tagName === 'TBODY' ? Number.parseInt(this.style.getPropertyValue('--lto-row-height')) || 100 : 36;
        return { x: left, y: 40, left, right: left + width, top: 40, bottom: 40 + height, width, height, toJSON() { return this; } };
    };
    elementPrototype.scrollIntoView = function () { this.revealed = true; };
    elementPrototype.focus = function () { this.focused = true; };
    elementPrototype.setPointerCapture = function (pointerId) { this.pointerId = pointerId; };
    elementPrototype.hasPointerCapture = function (pointerId) { return this.pointerId === pointerId; };
    elementPrototype.releasePointerCapture = function () { this.pointerId = null; };

    const requests = [];
    const storage = new Map(Object.entries(storedLayouts).map(([key, layout]) => [key, JSON.stringify(layout)]));
    const timers = new Map();
    const save = { failing: failingSave };
    let nextTimer = 0;
    const localStorage = {
        getItem: key => storage.get(key) ?? null,
        setItem: (key, value) => storage.set(String(key), String(value)),
        removeItem: key => storage.delete(key),
    };
    const fetch = async (url, options = {}) => {
        requests.push({ url, ...options, body: options.body ? JSON.parse(options.body) : null });
        return { ok: !save.failing, status: save.failing ? 503 : 200, redirected: false, json: async () => ({ preferences: requests.at(-1).body }) };
    };
    const setTimeout = (callback, delay) => { const id = ++nextTimer; timers.set(id, { callback, delay }); return id; };
    const clearTimeout = id => timers.delete(id);
    class MutationObserver { observe() {} disconnect() {} }
    const getComputedStyle = element => ({ getPropertyValue: name => element.style.getPropertyValue(name) || (['--lto-row-height', '--lto-row-height'].includes(name) ? '100px' : '') });
    Object.assign(window, {
        fetch, localStorage, setTimeout, clearTimeout, getComputedStyle, MutationObserver,
        requestAnimationFrame: callback => setTimeout(callback, 16), cancelAnimationFrame: clearTimeout,
    });
    const nativeValues = [];
    let sortClicks = 0;
    const nativeInput = document.getElementById('native-edit');
    nativeInput?.addEventListener('input', () => nativeValues.push(nativeInput.value));
    document.querySelector('#first thead a')?.addEventListener('click', () => sortClicks++);
    if (emptyFirst) document.querySelector('#first tbody').replaceChildren();
    if (fillWidth) document.querySelector('#first').dataset.tableFillWidth = 'true';
    if (hiddenHead) document.querySelector('#first thead').hidden = true;
    if (naturalRows) document.querySelector('#first').dataset.tableRowHeight = 'auto';
    if (withEndControl) {
        const heading = document.createElement('div');
        heading.className = 'lto-table-heading';
        heading.innerHTML = '<h2>Recent vehicles</h2><div class="unified-table-tools"><a id="view-all" data-table-tools-end href="/lto">View All Vehicles →</a></div>';
        document.getElementById('first-scroll').before(heading);
    }
    if (withComposerHeading) {
        const composer = readFileSync(new URL('../../resources/views/lto/_request-composer.blade.php', import.meta.url), 'utf8');
        const heading = composer.match(/<div class="unified-table-heading unified-composer-review-heading">[\s\S]*?\n    <\/div>/)?.[0];
        assert.ok(heading, 'Missing composer review heading in the Blade view');
        const container = document.createElement('div');
        container.innerHTML = heading;
        document.getElementById('first-scroll').before(container.firstElementChild);
    }
    for (const [key, sizing] of Object.entries(firstColumnSizing)) {
        const header = document.querySelector(`#first thead [data-column-key="${key}"]`);
        for (const [name, value] of Object.entries(sizing)) header.dataset[name] = String(value);
    }
    vm.runInNewContext(readFileSync(scriptUrl, 'utf8'), {
        window, document, fetch, localStorage, setTimeout, clearTimeout, MutationObserver, getComputedStyle,
        URL, CSS: { escape: value => String(value).replace(/[^a-zA-Z0-9_-]/g, character => `\\${character}`) },
        HTMLElement: window.HTMLElement, Node: window.Node, console,
    });
    const first = document.getElementById('first');
    const second = document.getElementById('second');
    const toolbar = table => document.querySelector(`[data-table-tools="${table.dataset.tableKey}"]`) || table.closest('.table-responsive')?.previousElementSibling;
    return {
        document, window, first, second, requests, storage, save, toolbar, nativeInput, nativeValues,
        sortClicks: () => sortClicks,
        rows: table => table.querySelectorAll('tbody > tr.lto-table-data-row'),
        header: (table, key) => table.querySelector(`thead [data-column-key="${key}"]`),
        order: table => [...table.tHead.rows[0].cells].map(header => header.dataset.columnKey),
        flush: () => window.LTOTables.flush(),
        async flushTimers() { for (const [id, timer] of [...timers.entries()]) { if (timer.delay === 300) { timers.delete(id); await timer.callback(); } } },
    };
}

function fire(state, element, type, values = {}) {
    assert.ok(element, `Missing ${type} interaction target`);
    const event = new state.window.Event(type, { bubbles: true, cancelable: true });
    Object.assign(event, { key: '', button: 0, pointerId: 1, clientX: 0, clientY: 50, ...values });
    element.dispatchEvent(event);
    return event;
}

function enableEditing(state, table) {
    assert.ok(state.toolbar(table).querySelector('[data-reset-table]'));
    assert.equal(table.querySelector('.gls-table-layout-toggle'), null);
}

test('the plate request table moves and resizes columns, saves its layout and aligns newly added fee rows', async () => {
    const state = setup({ plateRequests: true });
    const table = state.first;
    assert.equal(table.dataset.tableKey, 'lto-composer-plate-requests');
    assert.equal(table.dataset.tableFillWidth, 'true');
    assert.equal(table.style.minWidth, '100%');
    assert.deepEqual(state.order(table), ['vehicle-customer', 'plate-request-type', 'plate-details', 'amount', 'actions']);
    fire(state, state.header(table, 'amount').querySelector('.unified-column-mover'), 'keydown', { key: 'ArrowLeft' });
    assert.deepEqual(state.order(table), ['vehicle-customer', 'plate-request-type', 'amount', 'plate-details', 'actions']);
    assert.equal(state.header(table, 'actions').querySelector('.unified-column-mover'), null);
    fire(state, state.header(table, 'amount').querySelector('.unified-column-resizer'), 'keydown', { key: 'ArrowRight' });
    const row = state.document.createElement('tr');
    row.dataset.tableRowKey = 'plate-request:1';
    row.innerHTML = '<td data-lto-column-key="vehicle-customer">CS 002</td><td data-lto-column-key="plate-request-type">Special Plate</td><td data-lto-column-key="plate-details">ABC 1234</td><td data-lto-column-key="amount"><input value="250"></td><td data-lto-column-key="actions">Remove</td>';
    table.tBodies[0].append(row);
    state.window.LTOTables.refresh();
    assert.deepEqual([...row.cells].map(cell => cell.dataset.ltoColumnKey), state.order(table));
    assert.equal(row.cells[2].querySelector('input').value, '250');
    fire(state, row.querySelector('[data-row-resizer]'), 'keydown', { key: 'ArrowDown' });
    await state.flush();
    const saved = state.requests.find(request => request.url.endsWith('/lto-composer-plate-requests'));
    assert.equal(saved.body.column_widths.amount, 190);
    assert.equal(saved.body.row_heights['plate-request:1'], 110);
    assert.deepEqual(saved.body.column_order, state.order(table));
    fire(state, state.toolbar(table).querySelector('[data-reset-table]'), 'click');
    assert.deepEqual(state.order(table), ['vehicle-customer', 'plate-request-type', 'plate-details', 'amount', 'actions']);
});

test('preview rows fit their contents by default and the View All link remains last beside editor controls', async () => {
    const state = setup({ naturalRows: true, withEndControl: true, preferences: {
        transfers: { column_order: [], column_widths: {}, row_height: 180, row_heights: {} },
    } });
    const tools = state.toolbar(state.first);
    const viewAll = state.document.getElementById('view-all');
    assert.equal(tools.lastElementChild, viewAll);
    assert.equal(state.first.dataset.tableNaturalRows, 'true');
    assert.equal(state.second.dataset.tableNaturalRows, 'false');
    const row = state.rows(state.first)[0];
    assert.equal(row.classList.contains('lto-row-custom-height'), false);

    const resizer = state.header(state.first, 'customer').querySelector('.unified-column-resizer');
    fire(state, resizer, 'keydown', { key: 'ArrowRight' });
    assert.equal(tools.querySelector('[data-reset-table]').hidden, false);
    assert.equal(tools.lastElementChild, viewAll);
    const rowResizer = row.querySelector('[data-row-resizer]');
    fire(state, rowResizer, 'keydown', { key: 'ArrowDown' });
    assert.equal(row.classList.contains('lto-row-custom-height'), true);
    fire(state, rowResizer, 'keydown', { key: 'Home' });
    assert.equal(row.classList.contains('lto-row-custom-height'), false);
    assert.equal(state.first.dataset.tableNaturalRows, 'true');
    await state.flush();
    assert.equal(state.requests.length, 1);
});

test('the composer review heading omits the review badge while table controls appear, refresh and retry a failed layout save', async () => {
    const state = setup({ withComposerHeading: true, failingSave: true });
    const heading = state.document.querySelector('.unified-composer-review-heading');
    assert.equal(heading.querySelector('.unified-composer-review-badge'), null);
    const tools = state.toolbar(state.first);
    const assertToolsOrder = () => {
        assert.equal(heading.lastElementChild, tools);
        assert.deepEqual([...tools.children].map(child => child.hasAttribute('data-reset-table') ? 'reset'
            : child.hasAttribute('data-table-preferences-status') ? 'status'
                : child.hasAttribute('data-retry-table-preferences') ? 'retry' : 'unexpected'),
        ['reset', 'status', 'retry']);
    };
    assertToolsOrder();
    fire(state, state.header(state.first, 'customer').querySelector('.unified-column-resizer'), 'keydown', { key: 'ArrowRight' });
    assert.equal(tools.querySelector('[data-reset-table]').hidden, false);
    await state.flush();
    const retry = tools.querySelector('[data-retry-table-preferences]');
    assert.equal(retry.hidden, false);
    assertToolsOrder();
    state.window.LTOTables.refresh(state.first);
    state.window.LTOTables.refresh(state.first);
    assertToolsOrder();
    state.save.failing = false;
    fire(state, retry, 'click');
    await state.flush();
    assert.equal(retry.hidden, true);
    assert.equal(state.requests.length, 2);
    assertToolsOrder();
});

test('a fee table fills its container with a hidden header and can grow beyond it for horizontal scrolling', async () => {
    const state = setup({ fillWidth: true, hiddenHead: true, emptyFirst: true, groupedFooter: true,
        firstColumnSizing: { customer: { defaultWidth: 220 }, status: { defaultWidth: 140 } },
    });
    assert.equal(state.first.style.minWidth, '100%');
    assert.equal(state.first.style.width, '360px');
    assert.equal(state.second.style.minWidth, '0');
    state.first.tHead.hidden = false;
    const row = state.document.createElement('tr');
    row.innerHTML = '<td><select><option>Vehicle one</option></select></td><td><input name="amount" value="100"></td>';
    state.first.tBodies[0].append(row);
    state.window.LTOTables.refresh();
    const handle = state.header(state.first, 'customer').querySelector('.unified-column-resizer');
    for (let index = 0; index < 10; index++) fire(state, handle, 'keydown', { key: 'ArrowRight', shiftKey: true });
    assert.equal(state.first.style.width, '860px');
    assert.equal(state.first.style.minWidth, '100%');
    assert.equal(row.querySelector('input').value, '100');
    state.toolbar(state.first).querySelector('[data-reset-table]').click();
    assert.equal(state.first.style.width, '360px');
    assert.equal(state.first.style.minWidth, '100%');
    await state.flush();
    assert.equal(state.requests.length, 0);
});

test('LTO resize handles are available directly without an editing mode or saving untouched tables', async () => {
    const state = setup();
    enableEditing(state, state.first);
    assert.equal(state.first.querySelectorAll('thead .unified-column-mover').length, 2);
    assert.equal(state.first.querySelectorAll('thead .unified-column-resizer').length, 2);
    await state.flush();
    assert.equal(state.requests.length, 0);
});

test('the original LTO table retains its existing settings and editor beside other tables', async () => {
    const state = setup({ withReference: true });
    const reference = state.document.getElementById('reference-table');
    assert.equal(reference.classList.contains('lto-style-table'), false);
    assert.equal(reference.querySelectorAll('thead .unified-column-mover').length, 1);
    assert.equal(reference.querySelectorAll('thead .unified-column-resizer').length, 1);
    assert.equal(reference.querySelector('tr[data-record-id="7"]').style.getPropertyValue('--lto-row-height'), '72px');
    assert.equal(reference.style.getPropertyValue('--lto-row-height'), '120px');
    assert.equal(reference.querySelector('[data-column-key]'), null);
    assert.equal(state.first.querySelectorAll('thead .unified-column-mover').length, 2);
    fire(state, reference.querySelector('.unified-column-resizer'), 'keydown', { key: 'ArrowRight' });
    fire(state, state.header(state.first, 'status').querySelector('.unified-column-resizer'), 'keydown', { key: 'ArrowRight' });
    await state.flushTimers();
    await state.flush();
    assert.equal(state.requests.length, 2);
    assert.equal(state.requests.find(request => request.url === '/profile/lto-table-preferences').body.column_widths.customer, 310);
    assert.equal(state.requests.find(request => request.url === '/profile/table-preferences/transfers').body.column_widths.status, 150);
});

test('tables restore independent layouts and reset only their own preferences', async () => {
    const state = setup({ preferences: {
        transfers: { column_order: ['status', 'customer'], column_widths: { customer: 300 }, row_height: 72, row_heights: {} },
        users: { column_order: ['email', 'name'], column_widths: { email: 360 }, row_height: 88, row_heights: {} },
    } });
    assert.deepEqual(state.order(state.first), ['status', 'customer']);
    assert.deepEqual(state.order(state.second), ['email', 'name']);
    enableEditing(state, state.first);
    fire(state, state.toolbar(state.first).querySelector('[data-reset-table]'), 'click');
    await state.flush();
    assert.deepEqual(state.order(state.first), ['customer', 'status']);
    assert.deepEqual(state.order(state.second), ['email', 'name']);
    assert.equal(state.requests.length, 1);
    assert.equal(state.requests[0].url, '/profile/table-preferences/transfers');
    assert.deepEqual(state.requests[0].body, { column_order: ['customer', 'status'], column_widths: {}, row_height: null, row_heights: {} });
    assert.equal(state.document.querySelector('#printed-form .unified-column-mover'), null);
});

test('column defaults use explicit readable widths instead of compressed header measurements', async () => {
    const state = setup({ firstColumnSizing: {
        customer: { width: 80, defaultWidth: 300, minWidth: 260 },
        status: { width: 80, defaultWidth: 140, minWidth: 180 },
    } });
    assert.equal(state.header(state.first, 'customer').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '300');
    assert.equal(state.header(state.first, 'status').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '180');
    assert.equal(state.first.style.width, '480px');
    assert.equal(state.header(state.second, 'name').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '180');
    await state.flush();
    assert.equal(state.requests.length, 0);
});

test('readable minimums widen previous narrow layouts and preserve wider saved preferences', () => {
    const state = setup({
        firstColumnSizing: {
            customer: { defaultWidth: 300, minWidth: 260 },
            status: { defaultWidth: 180, minWidth: 160 },
        },
        preferences: { transfers: { column_widths: { customer: 120, status: 340 } } },
    });
    assert.equal(state.header(state.first, 'customer').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '260');
    assert.equal(state.header(state.first, 'status').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '340');

    const local = setup({
        firstColumnSizing: { customer: { defaultWidth: 300, minWidth: 260 } },
        storedLayouts: { 'lto-table-layout:17:transfers': { column_widths: { customer: 110 } } },
    });
    assert.equal(local.header(local.first, 'customer').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '260');
});

test('column resizing respects readable minimums and resets to the explicit default', async () => {
    const state = setup({ firstColumnSizing: { customer: { defaultWidth: 300, minWidth: 260 } } });
    const resizer = state.header(state.first, 'customer').querySelector('.unified-column-resizer');
    assert.equal(resizer.getAttribute('aria-valuemin'), '260');
    fire(state, resizer, 'keydown', { key: 'ArrowLeft', shiftKey: true });
    fire(state, resizer, 'keydown', { key: 'ArrowLeft', shiftKey: true });
    assert.equal(resizer.getAttribute('aria-valuenow'), '260');
    fire(state, resizer, 'keydown', { key: 'Home' });
    assert.equal(resizer.getAttribute('aria-valuenow'), '300');
    fire(state, resizer, 'pointerdown', { pointerId: 7, clientX: 300 });
    fire(state, resizer, 'pointermove', { pointerId: 7, clientX: 10 });
    fire(state, resizer, 'pointerup', { pointerId: 7, clientX: 10 });
    assert.equal(resizer.getAttribute('aria-valuenow'), '260');
    await state.flush();
    assert.equal(state.requests.at(-1).body.column_widths.customer, 260);
    fire(state, state.toolbar(state.first).querySelector('[data-reset-table]'), 'click');
    assert.equal(resizer.getAttribute('aria-valuenow'), '300');
    await state.flush();
    assert.deepEqual(state.requests.at(-1).body.column_widths, {});
});

test('invalid column sizing attributes retain measured defaults and standard minimums', () => {
    for (const minWidth of [99, 3001, 'invalid', '']) {
        const state = setup({ firstColumnSizing: { customer: { defaultWidth: 'invalid', minWidth } } });
        const resizer = state.header(state.first, 'customer').querySelector('.unified-column-resizer');
        assert.equal(resizer.getAttribute('aria-valuenow'), '220');
        assert.equal(resizer.getAttribute('aria-valuemin'), '100');
    }
});

test('keyboard column moves keep data cells aligned and leave expanded detail rows intact', async () => {
    const state = setup();
    enableEditing(state, state.first);
    const originalAction = state.document.getElementById('detail-action');
    const mover = state.header(state.first, 'status').querySelector('.unified-column-mover');
    fire(state, mover, 'keydown', { key: 'Home' });
    assert.deepEqual(state.order(state.first), ['status', 'customer']);
    assert.deepEqual([...state.rows(state.first)[0].cells].map(cell => cell.textContent.trim()), ['Pending', 'Customer one']);
    assert.equal(state.document.getElementById('detail-row').cells.length, 1);
    assert.equal(state.document.getElementById('detail-row').cells[0].colSpan, 2);
    assert.equal(state.document.getElementById('detail-action'), originalAction);
    assert.equal(state.header(state.first, 'customer').querySelector('a').getAttribute('href'), '/sort/customer');
    fire(state, mover, 'keydown', { key: 'End' });
    assert.deepEqual(state.order(state.first), ['customer', 'status']);
});

test('keyboard resizing saves width and individual row height with accessible values', async () => {
    const state = setup();
    enableEditing(state, state.first);
    const resizer = state.header(state.first, 'customer').querySelector('.unified-column-resizer');
    fire(state, resizer, 'keydown', { key: 'ArrowRight' });
    fire(state, resizer, 'keydown', { key: 'ArrowRight', shiftKey: true });
    assert.equal(resizer.getAttribute('aria-valuenow'), '280');
    const rowResizer = state.rows(state.first)[0].querySelector('.unified-row-resizer');
    fire(state, rowResizer, 'keydown', { key: 'ArrowDown' });
    assert.equal(rowResizer.getAttribute('aria-valuenow'), '110');
    await state.flush();
    assert.equal(state.requests.at(-1).body.column_widths.customer, 280);
    assert.equal(state.requests.at(-1).body.row_heights['unit:12'], 110);
    assert.equal(state.requests.at(-1).headers['X-CSRF-TOKEN'], 'table-test-csrf');
    fire(state, rowResizer, 'keydown', { key: 'Home' });
    fire(state, resizer, 'keydown', { key: 'Home' });
    await state.flush();
    assert.deepEqual(state.requests.at(-1).body.row_heights, {});
    assert.deepEqual(state.requests.at(-1).body.column_widths, {});
});

test('failed account saves retain the browser layout and Retry sends the current table settings', async () => {
    const state = setup({ failingSave: true });
    enableEditing(state, state.second);
    const resizer = state.header(state.second, 'email').querySelector('.unified-column-resizer');
    fire(state, resizer, 'keydown', { key: 'ArrowRight' });
    await state.flush();
    assert.equal(state.toolbar(state.second).querySelector('[data-retry-table-preferences]').hidden, false);
    assert.ok([...state.storage.values()].some(value => value.includes('270')));
    state.save.failing = false;
    fire(state, state.toolbar(state.second).querySelector('[data-retry-table-preferences]'), 'click');
    await state.flush();
    assert.equal(state.requests.length, 2);
    assert.equal(state.requests.at(-1).url, '/profile/table-preferences/users');
    assert.equal(state.requests.at(-1).body.column_widths.email, 270);
    assert.equal(state.toolbar(state.second).querySelector('[data-retry-table-preferences]').hidden, true);
});

test('refreshing cloned rows preserves current column order without duplicating resize handles', () => {
    const state = setup({ preferences: {
        transfers: { column_order: ['status', 'customer'], column_widths: {}, row_height: null, row_heights: {} },
    } });
    enableEditing(state, state.first);
    const row = state.rows(state.first)[0];
    const clone = row.cloneNode(true);
    clone.dataset.tableRowKey = 'unit:99';
    clone.dataset.recordId = '99';
    state.first.tBodies[0].append(clone);
    state.window.LTOTables.refresh(state.first);
    state.window.LTOTables.refresh(state.first);
    assert.equal(clone.querySelectorAll('.unified-row-resizer').length, 1);
    assert.deepEqual([...clone.cells].map(cell => cell.textContent.trim()), ['Pending', 'Customer one']);
    assert.equal(state.first.querySelectorAll('thead .unified-column-mover').length, 2);
    assert.equal(state.first.querySelectorAll('thead .unified-column-resizer').length, 2);
    fire(state, clone.querySelector('.unified-row-resizer'), 'keydown', { key: 'ArrowDown' });
    assert.equal(clone.querySelector('.unified-row-resizer').getAttribute('aria-valuenow'), '110');
});

test('pointer resize cancellation restores width and completed drags persist only their table', async () => {
    const state = setup();
    enableEditing(state, state.first);
    const resizer = state.header(state.first, 'customer').querySelector('.unified-column-resizer');
    fire(state, resizer, 'pointerdown', { clientX: 100 });
    fire(state, resizer, 'pointermove', { clientX: 170 });
    assert.equal(resizer.getAttribute('aria-valuenow'), '290');
    fire(state, resizer, 'pointercancel');
    assert.equal(resizer.getAttribute('aria-valuenow'), '220');
    await state.flush();
    assert.equal(state.requests.length, 0);
    fire(state, resizer, 'pointerdown', { clientX: 100 });
    fire(state, resizer, 'pointermove', { clientX: 170 });
    fire(state, resizer, 'pointerup');
    await state.flush();
    assert.equal(state.requests.length, 1);
    assert.equal(state.requests[0].body.column_widths.customer, 290);
    assert.equal(state.document.documentElement.classList.contains('is-resizing-columns'), false);
});

test('pointer moves reorder data columns and Escape leaves the previous order intact', async () => {
    const state = setup();
    enableEditing(state, state.first);
    const mover = state.header(state.first, 'customer').querySelector('.unified-column-mover');
    fire(state, mover, 'pointerdown', { clientX: 12 });
    fire(state, mover, 'pointermove', { clientX: 350 });
    fire(state, mover, 'keydown', { key: 'Escape' });
    assert.deepEqual(state.order(state.first), ['customer', 'status']);
    fire(state, mover, 'pointerdown', { clientX: 12 });
    fire(state, mover, 'pointermove', { clientX: 350 });
    fire(state, mover, 'pointerup');
    assert.deepEqual(state.order(state.first), ['status', 'customer']);
    assert.deepEqual([...state.rows(state.first)[1].cells].map(cell => cell.textContent.trim()), ['Accepted', 'Customer two']);
    await state.flush();
    assert.deepEqual(state.requests[0].body.column_order, ['status', 'customer']);
    assert.equal(state.document.documentElement.classList.contains('is-reordering-columns'), false);
});

test('native sort links and existing form input listeners survive enhancement and reordering', () => {
    const state = setup({ withInput: true });
    enableEditing(state, state.first);
    fire(state, state.header(state.first, 'status').querySelector('.unified-column-mover'), 'keydown', { key: 'Home' });
    assert.equal(state.document.getElementById('native-edit'), state.nativeInput);
    assert.equal(state.nativeInput.closest('td').dataset.ltoColumnKey, 'customer');
    state.nativeInput.value = 'Updated reference';
    fire(state, state.nativeInput, 'input');
    assert.deepEqual(state.nativeValues, ['Updated reference']);
    const keyEvent = fire(state, state.nativeInput, 'keydown', { key: 'ArrowRight' });
    assert.equal(keyEvent.defaultPrevented, false);
    const sortEvent = fire(state, state.header(state.first, 'customer').querySelector('a'), 'click');
    assert.equal(sortEvent.defaultPrevented, false);
    assert.equal(state.sortClicks(), 1);
});

test('form tables with reordering disabled still resize without moving grouped totals', async () => {
    for (const options of [{ reorder: false }, { groupedFooter: true }]) {
        const state = setup({ ...options, preferences: {
            transfers: { column_order: ['status', 'customer'], column_widths: {}, row_height: null, row_heights: {} },
        } });
        enableEditing(state, state.first);
        assert.deepEqual(state.order(state.first), ['customer', 'status']);
        assert.equal(state.first.querySelectorAll('thead .unified-column-mover').length, 0);
        const total = state.document.getElementById('grouped-total');
        fire(state, state.header(state.first, 'status').querySelector('.unified-column-resizer'), 'keydown', { key: 'ArrowRight' });
        await state.flush();
        assert.equal(state.requests[0].body.column_widths.status, 150);
        if (total) {
            assert.equal(total.colSpan, 2);
            assert.equal(total.textContent, 'Total: 2');
        }
    }
});

test('pending browser layouts resume syncing for their own account without applying another user layout', async () => {
    const layout = { column_order: ['status', 'customer'], column_widths: { customer: 320 }, row_height: null, row_heights: {} };
    const state = setup({ storedLayouts: {
        'lto-table-layout:17:transfers': layout,
        'lto-table-layout:99:users': { ...layout, column_widths: { email: 600 } },
    } });
    assert.deepEqual(state.order(state.first), ['status', 'customer']);
    assert.equal(state.header(state.first, 'customer').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '320');
    assert.equal(state.header(state.second, 'email').querySelector('.unified-column-resizer').getAttribute('aria-valuenow'), '260');
    await state.flush();
    assert.equal(state.requests.length, 1);
    assert.equal(state.requests[0].url, '/profile/table-preferences/transfers');
    assert.deepEqual(state.requests[0].body, layout);
    assert.equal(state.storage.has('lto-table-layout:17:transfers'), false);
    assert.equal(state.storage.has('lto-table-layout:99:users'), true);
});

test('refresh restores scrolling wrappers and exactly one resize handle after a cell update', async () => {
    const state = setup({ preferences: {
        transfers: { column_order: ['status', 'customer'], column_widths: {}, row_height: null, row_heights: {} },
    } });
    enableEditing(state, state.first);
    const row = state.rows(state.first)[0];
    const statusCell = row.cells[0];
    statusCell.textContent = 'Transferred';
    assert.equal(row.querySelectorAll('.unified-row-resizer').length, 0);
    state.window.LTOTables.refresh(state.first);
    state.window.LTOTables.refresh(state.first);
    assert.deepEqual(state.order(state.first), ['status', 'customer']);
    assert.deepEqual([...row.cells].map(cell => cell.dataset.ltoColumnKey), ['status', 'customer']);
    assert.deepEqual([...row.cells].map(cell => cell.textContent.trim()), ['Transferred', 'Customer one']);
    assert.equal(statusCell.querySelectorAll(':scope > .unified-cell-content').length, 1);
    assert.equal(row.querySelectorAll('.unified-row-resizer').length, 1);
    const handle = row.querySelector('.unified-row-resizer');
    assert.equal(handle.parentElement, statusCell);
    fire(state, handle, 'keydown', { key: 'ArrowDown' });
    assert.equal(handle.getAttribute('aria-valuenow'), '110');
    await state.flush();
    assert.equal(state.requests[0].body.row_heights['unit:12'], 110);
});

test('new form rows use natural height while controls in a colspan drawer do not change table density', async () => {
    const state = setup({ emptyFirst: true, groupedFooter: true });
    assert.equal(state.first.dataset.tableNaturalRows, 'false');
    const body = state.first.tBodies[0];
    const drawer = state.document.createElement('tr');
    drawer.innerHTML = '<td colspan="2"><select><option>Assign staff</option></select></td>';
    body.append(drawer);
    state.window.LTOTables.refresh(state.first);
    assert.equal(state.first.dataset.tableNaturalRows, 'false');
    assert.equal(drawer.classList.contains('lto-table-detail-row'), true);
    assert.equal(drawer.querySelector('.unified-row-resizer'), null);

    const row = state.document.createElement('tr');
    row.dataset.tableRowKey = 'form:1';
    row.innerHTML = '<td><input name="reference" value="RFP-1"></td><td><select name="state"><option>Pending</option></select></td>';
    const input = row.querySelector('input');
    const select = row.querySelector('select');
    body.append(row);
    state.window.LTOTables.refresh(state.first);
    assert.equal(state.first.dataset.tableNaturalRows, 'true');
    assert.equal(row.classList.contains('lto-table-data-row'), true);
    assert.equal(row.classList.contains('lto-row-custom-height'), false);
    assert.equal(row.querySelector('input'), input);
    assert.equal(row.querySelector('select'), select);
    assert.equal(row.querySelectorAll(':scope > td > .unified-cell-content').length, 2);
    enableEditing(state, state.first);
    const handle = row.querySelector('.unified-row-resizer');
    fire(state, handle, 'keydown', { key: 'ArrowDown' });
    assert.equal(row.classList.contains('lto-row-custom-height'), true);
    assert.equal(handle.getAttribute('aria-valuenow'), '110');
    await state.flush();
    assert.equal(state.requests[0].body.row_heights['form:1'], 110);
    fire(state, handle, 'keydown', { key: 'Home' });
    assert.equal(row.classList.contains('lto-row-custom-height'), false);
    assert.equal(state.first.dataset.tableNaturalRows, 'true');
});

test('tables with data-resizable-table resize width, height and corner and persist to account', async () => {
    const state = setup({
        preferences: {
            transfers: { column_order: ['customer', 'status'], column_widths: {}, row_height: null, row_heights: {}, table_width: 760, table_height: 520 },
        },
    });
    const host = state.document.createElement('div');
    host.getBoundingClientRect = () => ({ left: 0, right: 1280, width: 1280, top: 0, bottom: 900, height: 900 });
    const card = state.document.createElement('div');
    card.className = 'table-card';
    card.getBoundingClientRect = () => ({ left: 0, right: 1280, width: 1280, top: 0, bottom: 560, height: 560 });
    const scroll = state.document.createElement('div');
    scroll.className = 'table-responsive';
    scroll.getBoundingClientRect = () => ({ left: 0, right: 1280, width: 1280, top: 40, bottom: 480, height: 440 });
    const table = state.document.createElement('table');
    table.id = 'area-transfers-table';
    table.className = 'gls-table lto-style-table';
    table.setAttribute('data-table-key', 'transfers');
    table.setAttribute('data-table-label', 'Area transfers');
    table.setAttribute('data-resizable-columns', '');
    table.setAttribute('data-resizable-table', '');
    table.innerHTML = '<thead><tr><th data-column-key="customer" data-width="220">Customer</th><th data-column-key="status" data-width="140">Status</th></tr></thead><tbody><tr data-table-row-key="t:1"><td>Alice</td><td>Accepted</td></tr></tbody>';
    scroll.append(table);
    card.append(scroll);
    host.append(card);
    state.document.body.append(host);

    state.window.LTOTables.refresh();

    // Restores saved account table_width and table_height.
    assert.equal(card.classList.contains('is-table-width-resized'), true);
    assert.equal(card.style.getPropertyValue('--lto-table-width'), '760px');
    assert.equal(scroll.classList.contains('is-table-height-resized'), true);
    assert.equal(scroll.style.getPropertyValue('--lto-table-height'), '520px');

    const handleX = card.querySelector('[data-table-resizer="width"]');
    const handleY = card.querySelector('[data-table-resizer="height"]');
    const handleCorner = card.querySelector('[data-table-resizer="both"]');
    assert.ok(handleX && handleY && handleCorner);

    // Dragging corner resizes both dimensions and saves to /profile/table-preferences/transfers.
    fire(state, handleCorner, 'pointerdown', { pointerId: 11, clientX: 500, clientY: 500 });
    fire(state, handleCorner, 'pointermove', { pointerId: 11, clientX: 640, clientY: 610 });
    fire(state, handleCorner, 'pointerup', { pointerId: 11, clientX: 640, clientY: 610 });
    assert.equal(card.style.getPropertyValue('--lto-table-width'), '900px');
    assert.equal(scroll.style.getPropertyValue('--lto-table-height'), '630px');
    await state.flush();
    const saved = state.requests.findLast(req => req.url === '/profile/table-preferences/transfers');
    assert.equal(saved.body.table_width, 900);
    assert.equal(saved.body.table_height, 630);

    // Dragging right edge all the way to full container width snaps back to default responsive width.
    fire(state, handleX, 'pointerdown', { pointerId: 12, clientX: 900, clientY: 200 });
    fire(state, handleX, 'pointermove', { pointerId: 12, clientX: 1400, clientY: 200 });
    fire(state, handleX, 'pointerup', { pointerId: 12, clientX: 1400, clientY: 200 });
    assert.equal(card.classList.contains('is-table-width-resized'), false);
    await state.flush();
    const snapped = state.requests.findLast(req => req.url === '/profile/table-preferences/transfers');
    assert.equal(snapped.body.table_width, null);
    assert.equal(snapped.body.table_height, 630);

    // Reset button clears height too and persists nulls.
    const resetBtn = card.querySelector('[data-reset-table]');
    assert.equal(resetBtn.hidden, false);
    fire(state, resetBtn, 'click');
    assert.equal(scroll.classList.contains('is-table-height-resized'), false);
    assert.equal(resetBtn.hidden, true);
    await state.flush();
    const resetReq = state.requests.findLast(req => req.url === '/profile/table-preferences/transfers');
    assert.equal(resetReq.body.table_width, null);
    assert.equal(resetReq.body.table_height, null);
});

test('fit-width tables stay within their container without counting hidden columns and only overflow when widened', async () => {
    const state = setup();
    const card = state.document.createElement('div');
    card.className = 'table-card';
    const scroll = state.document.createElement('div');
    scroll.className = 'table-responsive';
    scroll.getBoundingClientRect = () => ({ left: 0, right: 1000, width: 1000, top: 0, bottom: 400, height: 400 });
    const table = state.document.createElement('table');
    table.className = 'gls-table lto-style-table';
    table.setAttribute('data-table-key', 'model-fee-references');
    table.setAttribute('data-table-label', 'Schedule Of Fees');
    table.setAttribute('data-table-fit-width', 'true');
    table.setAttribute('data-resizable-columns', '');
    table.innerHTML = `
        <thead>
            <tr>
                <th data-column-key="brand" data-col-weight="10">Brand</th>
                <th data-column-key="vehicle-model" data-col-weight="20">Vehicle model</th>
                <th data-column-key="payee" data-col-weight="15" hidden>Payee</th>
                <th data-column-key="lto" data-col-weight="15">LTO</th>
                <th data-column-key="pnp" data-col-weight="15">PNP</th>
                <th data-column-key="service-fee" data-col-weight="15" hidden>SERVICE FEE</th>
                <th data-column-key="total" data-col-weight="20">Total</th>
                <th data-column-key="updated" data-col-weight="20">Updated</th>
            </tr>
        </thead>
        <tbody>
            <tr data-table-row-key="fee:1">
                <td>HONDA</td><td>CITY</td><td hidden>REHISTRO PH</td><td>4000</td><td>200</td><td hidden>1399</td><td>4200</td><td>Dec 03, 2026</td>
            </tr>
        </tbody>
    `;
    scroll.append(table);
    card.append(scroll);
    state.document.body.append(card);

    state.window.LTOTables.refresh();

    const cols = () => [...table.querySelectorAll(':scope > colgroup > col')];
    const headers = () => [...table.tHead.rows[0].cells];

    // Unedited: table fits 100%, hidden columns hide their <col> and contribute 0 width.
    assert.equal(table.style.width, '100%');
    assert.equal(table.style.minWidth, '100%');
    assert.equal(cols()[2].hidden, true);
    assert.equal(cols()[2].style.width, '');
    assert.equal(cols()[5].hidden, true);
    assert.equal(cols()[5].style.width, '');
    const visiblePctTotal = cols().filter(col => !col.hidden).reduce((sum, col) => sum + Number.parseFloat(col.style.width), 0);
    assert.ok(Math.abs(visiblePctTotal - 100) < 0.01, `Expected visible % widths to sum to 100, got ${visiblePctTotal}`);

    // Switching channel visibility keeps <col> hidden states synced and table fitted at 100%.
    headers()[2].hidden = false; // Payee visible
    headers()[5].hidden = false; // Service Fee visible
    headers()[4].hidden = true;  // PNP hidden
    state.window.LTOTables.refresh();
    assert.equal(table.style.width, '100%');
    assert.equal(cols()[2].hidden, false);
    assert.equal(cols()[5].hidden, false);
    assert.equal(cols()[4].hidden, true);
    assert.equal(cols()[4].style.width, '');
    const switchedPctTotal = cols().filter(col => !col.hidden).reduce((sum, col) => sum + Number.parseFloat(col.style.width), 0);
    assert.ok(Math.abs(switchedPctTotal - 100) < 0.01, `Expected switched % widths to sum to 100, got ${switchedPctTotal}`);

    // Keyboard column move skips hidden column (LTO moves right past hidden PNP to SERVICE FEE).
    const ltoMover = state.header(table, 'lto').querySelector('.unified-column-mover');
    fire(state, ltoMover, 'keydown', { key: 'ArrowRight' });
    const visibleOrder = state.order(table).filter(key => !state.header(table, key).hidden);
    assert.equal(visibleOrder.indexOf('lto'), visibleOrder.indexOf('service-fee') + 1);

    // Cancelling a pointer resize on an unedited column restores 100% fit without persisting custom widths.
    const modelResizer = state.header(table, 'vehicle-model').querySelector('.unified-column-resizer');
    const baselineModelWidth = Number(modelResizer.getAttribute('aria-valuenow'));
    fire(state, modelResizer, 'pointerdown', { pointerId: 21, clientX: 200 });
    fire(state, modelResizer, 'pointermove', { pointerId: 21, clientX: 450 });
    assert.equal(table.style.width, `${1000 + 250}px`);
    fire(state, modelResizer, 'keydown', { key: 'Escape' });
    assert.equal(table.style.width, '100%');

    // Widening a column beyond container width switches to explicit px > container width (horizontally scrollable).
    fire(state, modelResizer, 'pointerdown', { pointerId: 22, clientX: 200 });
    fire(state, modelResizer, 'pointermove', { pointerId: 22, clientX: 400 });
    fire(state, modelResizer, 'pointerup', { pointerId: 22, clientX: 400 });
    assert.equal(table.style.width, '1200px');
    assert.equal(Number(modelResizer.getAttribute('aria-valuenow')), baselineModelWidth + 200);
    await state.flush();
    const widenedReq = state.requests.findLast(req => req.url.endsWith('/model-fee-references'));
    assert.deepEqual(widenedReq.body.column_widths, { 'vehicle-model': baselineModelWidth + 200 });

    // Pressing Home resets that column back to 100% fit (no horizontal scroll).
    fire(state, modelResizer, 'keydown', { key: 'Home' });
    assert.equal(table.style.width, '100%');
    await state.flush();
    const homeReq = state.requests.findLast(req => req.url.endsWith('/model-fee-references'));
    assert.deepEqual(homeReq.body.column_widths, {});
});

test('tables use fixed viewport-responsive default sizing even when empty and still stretch in and out cleanly', async () => {
    const tableSystemCss = readFileSync(new URL('../../public/css/table-system.css', import.meta.url), 'utf8');
    const unifiedCss = readFileSync(new URL('../../public/css/unified-processing.css', import.meta.url), 'utf8');

    // Default height is viewport-responsive (not content-sized) and still overridden when resized.
    assert.match(tableSystemCss, /--lto-table-default-height:\s*clamp\(320px,\s*calc\(100vh - 360px\),\s*660px\)/);
    assert.match(tableSystemCss, /--lto-table-default-height:\s*clamp\(320px,\s*calc\(100dvh - 360px\),\s*660px\)/);
    assert.match(tableSystemCss, /height:\s*var\(--lto-table-default-height\)/);
    assert.match(unifiedCss, /\.unified-table-card \.table-responsive\s*\{[^}]*height:\s*var\(--lto-table-default-height/);
    assert.doesNotMatch(tableSystemCss, /\.lto-table-scroll\[data-table-natural-rows="true"\]\s*\{\s*max-height:\s*none;/);
    assert.match(tableSystemCss, /\.lto-table-scroll\.is-table-height-resized\s*\{[^}]*height:\s*var\(--lto-table-height\)/);
    assert.match(tableSystemCss, /\.lto-table-empty-state\s*\{[^}]*position:\s*sticky;/);

    // An empty resizable table starts from its rendered viewport default size, stretches in/out, and resets cleanly.
    const state = setup();
    const host = state.document.createElement('div');
    host.getBoundingClientRect = () => ({ left: 0, right: 1280, width: 1280, top: 0, bottom: 900, height: 900 });
    const card = state.document.createElement('div');
    card.className = 'table-card';
    card.getBoundingClientRect = () => ({ left: 0, right: 1280, width: 1280, top: 0, bottom: 640, height: 640 });
    const scroll = state.document.createElement('div');
    scroll.className = 'table-responsive';
    scroll.getBoundingClientRect = () => ({ left: 0, right: 1280, width: 1280, top: 40, bottom: 640, height: 600 });
    Object.defineProperty(scroll, 'clientWidth', { configurable: true, get: () => 1264 });
    Object.defineProperty(scroll, 'clientHeight', { configurable: true, get: () => 600 });
    const table = state.document.createElement('table');
    table.id = 'empty-fees-table';
    table.className = 'gls-table lto-style-table';
    table.setAttribute('data-table-key', 'model-fee-references');
    table.setAttribute('data-table-label', 'Schedule Of Fees');
    table.setAttribute('data-table-fill-width', 'true');
    table.setAttribute('data-resizable-columns', '');
    table.setAttribute('data-resizable-table', '');
    table.innerHTML = '<thead><tr><th data-column-key="brand" data-width="180">Brand</th><th data-column-key="model" data-width="240">Model</th></tr></thead><tbody><tr><td colspan="2" class="rfp-empty"><div class="lto-table-empty-state">No records</div></td></tr></tbody>';
    scroll.append(table);
    card.append(scroll);
    host.append(card);
    state.document.body.append(host);

    state.window.LTOTables.refresh();

    assert.equal(card.classList.contains('is-table-width-resized'), false);
    assert.equal(scroll.classList.contains('is-table-height-resized'), false);
    assert.equal(card.style.getPropertyValue('--vehicle-table-viewport'), '1264px');
    assert.equal(card.style.getPropertyValue('--vehicle-table-viewport-height'), '600px');
    assert.equal(table.style.minWidth, '100%');

    const handleX = card.querySelector('[data-table-resizer="width"]');
    const handleY = card.querySelector('[data-table-resizer="height"]');
    const handleCorner = card.querySelector('[data-table-resizer="both"]');
    assert.equal(handleY.getAttribute('aria-valuenow'), '600');

    // Stretch height in (shorter) then out (taller) starting smoothly from the 600px viewport default.
    fire(state, handleY, 'pointerdown', { pointerId: 21, clientX: 300, clientY: 640 });
    fire(state, handleY, 'pointermove', { pointerId: 21, clientX: 300, clientY: 490 });
    fire(state, handleY, 'pointerup', { pointerId: 21, clientX: 300, clientY: 490 });
    assert.equal(scroll.classList.contains('is-table-height-resized'), true);
    assert.equal(scroll.style.getPropertyValue('--lto-table-height'), '450px');

    fire(state, handleCorner, 'pointerdown', { pointerId: 22, clientX: 1280, clientY: 490 });
    fire(state, handleCorner, 'pointermove', { pointerId: 22, clientX: 980, clientY: 790 });
    fire(state, handleCorner, 'pointerup', { pointerId: 22, clientX: 980, clientY: 790 });
    assert.equal(card.classList.contains('is-table-width-resized'), true);
    assert.equal(card.style.getPropertyValue('--lto-table-width'), '980px');
    assert.equal(scroll.style.getPropertyValue('--lto-table-height'), '750px');
    await state.flush();
    const saved = state.requests.findLast(req => req.url === '/profile/table-preferences/model-fee-references');
    assert.equal(saved.body.table_width, 980);
    assert.equal(saved.body.table_height, 750);

    // Double-clicking the corner handle resets both width and height back to viewport defaults.
    fire(state, handleCorner, 'dblclick');
    assert.equal(card.classList.contains('is-table-width-resized'), false);
    assert.equal(scroll.classList.contains('is-table-height-resized'), false);
    assert.ok(handleX);
});

test('show view vehicle-detail tables size to their contents instead of using the default viewport height', () => {
    const tableSystemCss = readFileSync(new URL('../../public/css/table-system.css', import.meta.url), 'utf8');
    const transmittalShow = readFileSync(new URL('../../resources/views/customer-transmittals/_show-content.blade.php', import.meta.url), 'utf8');
    const rfpIncluded = readFileSync(new URL('../../resources/views/rfp/_included-vehicles.blade.php', import.meta.url), 'utf8');
    const rfpFeeSummary = readFileSync(new URL('../../resources/views/rfp/_fee-summary.blade.php', import.meta.url), 'utf8');

    assert.match(tableSystemCss, /\.rfp-vehicle-details \.lto-table-scroll:not\(\.is-table-height-resized\)/);
    assert.match(tableSystemCss, /\.rfp-vehicle-details \.table-responsive:not\(\.is-table-height-resized\):has\(> table\.lto-style-table\)/);
    assert.match(tableSystemCss, /\.table-responsive\[data-table-compact="true"\]:not\(\.is-table-height-resized\):has\(> table\.lto-style-table\)/);

    assert.match(transmittalShow, /data-transmittal-included-vehicles[\s\S]*?<div class="table-responsive[^"]*" data-table-compact="true"[\s\S]*?data-table-key="customer-transmittal-vehicles"[^>]*data-table-row-height="auto"/);
    assert.match(rfpIncluded, /data-rfp-included-vehicles[\s\S]*?<div class="table-responsive[^"]*" data-table-compact="true"[\s\S]*?data-table-key="rfp-included-vehicles"[^>]*data-table-row-height="auto"/);
    assert.match(rfpFeeSummary, /data-rfp-fee-summary[\s\S]*?<div class="table-responsive" data-table-compact="true"/);
});

test('registration composer additional fees table fills viewport width and avoids nested vertical scroll traps', () => {
    const unifiedCss = readFileSync(new URL('../../public/css/unified-processing.css', import.meta.url), 'utf8');
    const composerView = readFileSync(new URL('../../resources/views/lto/_request-composer.blade.php', import.meta.url), 'utf8');

    assert.match(composerView, /<table[^>]*data-table-key="lto-composer-plate-requests"[^>]*data-table-fill-width="true"/);
    assert.match(unifiedCss, /\.unified-composer-additional-fees\s*\{[^}]*width:\s*100%/);
    assert.match(unifiedCss, /\.unified-composer-fee-scroll\.table-responsive:has\(> table\.lto-style-table\)\s*\{[^}]*width:\s*100%/);
    assert.doesNotMatch(unifiedCss, /\.unified-composer-fee-scroll[^}]*width:\s*fit-content/);
    assert.doesNotMatch(unifiedCss, /\.unified-row-composer-fees \.unified-row-composer-content\s*\{[^}]*max-height:/);
});
