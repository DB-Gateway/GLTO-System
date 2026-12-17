import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

function createElement(tag, attrs = {}) {
    const listeners = new Map();
    const classes = new Set();
    const styleProps = new Map();
    const children = [];
    const el = {
        tagName: tag.toUpperCase(),
        nodeType: 1,
        attributes: {},
        dataset: {},
        children,
        parentNode: null,
        hidden: false,
        disabled: false,
        checked: false,
        indeterminate: false,
        value: '',
        title: '',
        href: '',
        textContent: '',
        _innerHTML: '',
        isConnected: true,
        classList: {
            add: (...names) => names.filter(Boolean).forEach(n => classes.add(n)),
            remove: (...names) => names.forEach(n => classes.delete(n)),
            toggle: (n, force) => (force === undefined ? (classes.has(n) ? (classes.delete(n), false) : (classes.add(n), true)) : (force ? (classes.add(n), true) : (classes.delete(n), false))),
            contains: n => classes.has(n),
        },
        style: {
            setProperty: (k, v) => styleProps.set(k, v),
            removeProperty: k => styleProps.delete(k),
        },
        setAttribute(name, value) {
            this.attributes[name] = String(value);
            if (name === 'class') {
                classes.clear();
                String(value).split(/\s+/).filter(Boolean).forEach(n => classes.add(n));
            } else if (name === 'href') {
                this.href = String(value);
            } else if (name === 'value') {
                this.value = String(value);
            } else if (name.startsWith('data-')) {
                const key = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                this.dataset[key] = String(value);
            }
        },
        getAttribute(name) {
            if (name === 'href') return this.href || this.attributes.href || null;
            if (name.startsWith('data-')) {
                const key = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                return key in this.dataset ? this.dataset[key] : null;
            }
            return name in this.attributes ? this.attributes[name] : null;
        },
        hasAttribute(name) {
            return this.getAttribute(name) !== null;
        },
        removeAttribute(name) {
            delete this.attributes[name];
            if (name === 'href') this.href = '';
            if (name.startsWith('data-')) {
                const key = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                delete this.dataset[key];
            }
        },
        toggleAttribute(name, force) {
            const on = force === undefined ? !this.hasAttribute(name) : Boolean(force);
            if (on) this.setAttribute(name, '');
            else this.removeAttribute(name);
            return on;
        },
        appendChild(child) {
            if (child.parentNode && child.parentNode.children) {
                const idx = child.parentNode.children.indexOf(child);
                if (idx >= 0) child.parentNode.children.splice(idx, 1);
            }
            child.parentNode = this;
            this.children.push(child);
            return child;
        },
        remove() {
            if (this.parentNode && this.parentNode.children) {
                const idx = this.parentNode.children.indexOf(this);
                if (idx >= 0) this.parentNode.children.splice(idx, 1);
            }
            this.parentNode = null;
        },
        replaceChildren(...nodes) {
            this.children.splice(0, this.children.length);
            nodes.forEach(n => this.appendChild(n));
        },
        after(node) {
            if (!this.parentNode) return;
            const list = this.parentNode.children;
            const existing = list.indexOf(node);
            if (existing >= 0) list.splice(existing, 1);
            const idx = list.indexOf(this);
            node.parentNode = this.parentNode;
            list.splice(idx + 1, 0, node);
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        dispatchEvent(event) {
            event.target = event.target || this;
            (listeners.get(event.type) || []).forEach(fn => fn(event));
            return true;
        },
        matches(selector) {
            return selector.split(',').map(s => s.trim()).some(part => {
                const clean = part.replace(/^:scope\s*>\s*/, '');
                if (clean === 'tr[data-row-kind="unit"]') return this.tagName === 'TR' && this.dataset.rowKind === 'unit';
                if (clean === '.unified-request-group-row') return classes.has('unified-request-group-row');
                if (clean === '.unified-group-collapse-btn') return classes.has('unified-group-collapse-btn');
                if (clean === '[data-group-badge-cell]') return 'groupBadgeCell' in this.dataset;
                if (clean === '[data-group-slot]') return 'groupSlot' in this.dataset;
                if (clean === '[data-composer-other-group]') return 'composerOtherGroup' in this.dataset;
                if (clean === '[data-transmittal-unit-box]') return 'transmittalUnitBox' in this.dataset;
                if (clean === '[data-transmittal-select-all]') return 'transmittalSelectAll' in this.dataset;
                if (clean === '[data-transmittal-group-controls]') return 'transmittalGroupControls' in this.dataset;
                if (clean === '[data-transmittal-group-destination]') return 'transmittalGroupDestination' in this.dataset;
                if (clean === '[data-transmittal-group-prepare]') return 'transmittalGroupPrepare' in this.dataset;
                if (clean === '[data-transmittal-group-prepare-label]') return 'transmittalGroupPrepareLabel' in this.dataset;
                if (clean === '[data-transmittal-selected-count]') return 'transmittalSelectedCount' in this.dataset;
                if (clean === 'option') return this.tagName === 'OPTION';
                if (clean === 'tr') return this.tagName === 'TR';
                return false;
            });
        },
        closest(selector) {
            let cur = this;
            while (cur) {
                if (cur.matches?.(selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        },
        querySelectorAll(selector) {
            const directOnly = selector.trim().startsWith(':scope >');
            const out = [];
            const walk = node => {
                for (const c of node.children) {
                    if (c.matches?.(selector)) out.push(c);
                    if (!directOnly) walk(c);
                }
            };
            walk(this);
            return out;
        },
        querySelector(selector) {
            if (selector === '.unified-group-collapse-btn') {
                return createElement('button', { class: 'unified-group-collapse-btn' });
            }
            if (selector === 'thead tr') return this._theadRow || null;
            return this.querySelectorAll(selector)[0] || null;
        },
    };
    Object.defineProperty(el, 'className', {
        get: () => [...classes].join(' '),
        set: v => el.setAttribute('class', v),
    });
    Object.defineProperty(el, 'innerHTML', {
        get: () => el._innerHTML,
        set: v => { el._innerHTML = String(v); },
    });
    Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, v));
    return el;
}

test('Req 4: grouped Vehicle Records rows and group header navigate to section=request#section-request and restore on ungroup', () => {
    const toggle = createElement('button', { 'data-toggle-rfp-grouping': '' });
    const table = createElement('table', { id: 'unifiedProcessingTable' });
    const theadRow = createElement('tr');
    theadRow.appendChild(createElement('th'));
    table._theadRow = theadRow;
    const tbody = createElement('tbody');
    table.appendChild(tbody);

    const singleRfpRow = createElement('tr', {
        'data-row-kind': 'unit',
        'data-record-id': '8',
        'data-row-href': 'http://localhost/lto/8?section=vehicle#section-vehicle',
        'data-can-view-request-section': 'true',
        'data-linked-requests': JSON.stringify([{
            id: 10, code: 'HON NCR 12 010 26', status: 'Processing', status_slug: 'processing',
            is_short_payment: false, items_count: 2, url: 'http://localhost/rfp/10',
        }]),
    });
    const multiRfpRow = createElement('tr', {
        'data-row-kind': 'unit',
        'data-record-id': '9',
        'data-row-href': 'http://localhost/lto/9?section=vehicle#section-vehicle',
        'data-can-view-request-section': 'true',
        'data-linked-requests': JSON.stringify([
            { id: 10, code: 'HON NCR 12 010 26', status: 'Processing', status_slug: 'processing', is_short_payment: false, items_count: 2, url: 'http://localhost/rfp/10' },
            { id: 22, code: 'SP HON NCR 12 022 26', status: 'Processing', status_slug: 'processing', is_short_payment: true, items_count: 1, url: 'http://localhost/rfp/22' },
        ]),
    });
    const dealerRow = createElement('tr', {
        'data-row-kind': 'unit',
        'data-record-id': '10',
        'data-row-href': 'http://localhost/lto/10?section=vehicle#section-vehicle',
        'data-can-view-request-section': 'false',
        'data-linked-requests': JSON.stringify([{
            id: 10, code: 'HON NCR 12 010 26', status: 'Processing', status_slug: 'processing',
            is_short_payment: false, items_count: 2, url: 'http://localhost/rfp/10',
        }]),
    });
    tbody.appendChild(singleRfpRow);
    tbody.appendChild(multiRfpRow);
    tbody.appendChild(dealerRow);

    const documentMock = {
        body: createElement('body'),
        createElement: tag => createElement(tag),
        getElementById: id => (id === 'unifiedProcessingTable' ? table : null),
        querySelector: sel => {
            if (sel === '[data-toggle-rfp-grouping]') return toggle;
            if (sel === '#unifiedProcessingTable') return table;
            return null;
        },
        querySelectorAll: () => [],
        addEventListener: () => {},
    };
    table.querySelector = sel => (sel === 'tbody' ? tbody : (sel === 'thead tr' ? theadRow : null));

    const src = fs.readFileSync('public/js/unified-processing.js', 'utf8');
    const context = {
        window: { location: { origin: 'http://localhost', search: '', href: 'http://localhost/lto' }, GLSDialog: { alert: () => {} }, setTimeout },
        document: documentMock,
        URL,
        URLSearchParams,
        CustomEvent: class { constructor(t, d) { this.type = t; this.detail = d?.detail; } },
        setTimeout,
        clearTimeout,
        console,
    };
    vm.runInNewContext(src, context);

    // Group rows
    toggle.dispatchEvent({ type: 'click' });
    assert.equal(singleRfpRow.dataset.rowHref, '/lto/8?section=request#section-request');
    assert.equal(multiRfpRow.dataset.rowHref, '/lto/9?section=request&rfp_id=10#section-request');
    assert.equal(dealerRow.dataset.rowHref, 'http://localhost/lto/10?section=vehicle#section-vehicle');

    const groupHeaderRow = tbody.children.find(c => c.classList.contains('unified-request-group-row'));
    assert.ok(groupHeaderRow);
    assert.match(groupHeaderRow.innerHTML, /href="\/lto\/8\?section=request#section-request"/);

    // Ungroup restores original hrefs
    toggle.dispatchEvent({ type: 'click' });
    assert.equal(singleRfpRow.dataset.rowHref, 'http://localhost/lto/8?section=vehicle#section-vehicle');
    assert.equal(multiRfpRow.dataset.rowHref, 'http://localhost/lto/9?section=vehicle#section-vehicle');
});

test('Req 6 & Req 7: Dealer Select All includes both Cash and Financing; CNC Select All selects all independent CNC vehicles across stages', () => {
    const alerts = [];
    function setupTransmittalIndex(destinationValue, boxConfigs) {
        alerts.length = 0;
        const root = createElement('div', { 'data-customer-transmittal-index': '', 'data-transmittal-mode': 'units' });
        const controls = createElement('div', { 'data-transmittal-group-controls': '', 'data-preview-base-url': 'http://localhost/customer-transmittals/create?configure=1' });
        const select = createElement('select', { 'data-transmittal-group-destination': '' });
        ['', 'cash', 'financing'].forEach(v => {
            const opt = createElement('option', { value: v });
            if (v === destinationValue) opt.selected = true;
            select.appendChild(opt);
        });
        select.value = destinationValue;
        const prepare = createElement('a', { 'data-transmittal-group-prepare': '' });
        const label = createElement('span', { 'data-transmittal-group-prepare-label': '' });
        const count = createElement('span', { 'data-transmittal-selected-count': '' });
        prepare.appendChild(label);
        prepare.appendChild(count);
        controls.appendChild(select);
        controls.appendChild(prepare);
        root.appendChild(controls);

        const selectAll = createElement('input', { 'data-transmittal-select-all': '' });
        root.appendChild(selectAll);

        const boxes = boxConfigs.map(cfg => {
            const tr = createElement('tr', { 'data-row-kind': 'unit', 'data-record-id': String(cfg.id) });
            const box = createElement('input', {
                'data-transmittal-unit-box': '',
                value: String(cfg.id),
                ...cfg.attrs,
            });
            tr.appendChild(box);
            root.appendChild(tr);
            return box;
        });

        const src = fs.readFileSync('public/js/customer-transmittal-index.js', 'utf8');
        const documentMock = {
            querySelector: sel => (sel === '[data-customer-transmittal-index]' ? root : null),
            querySelectorAll: () => [],
            addEventListener: () => {},
        };
        vm.runInNewContext(src, {
            window: {
                location: { origin: 'http://localhost', href: `http://localhost/customer-transmittals?type=${destinationValue}` },
                GLSDialog: { alert: msg => alerts.push(msg) },
            },
            document: documentMock,
            URL,
            console,
        });
        return { selectAll, boxes, prepare, count };
    }

    // Req 6: Dealer Select All selects BOTH Cash (id 1) and Financing (id 2) with NO warning!
    const dealer = setupTransmittalIndex('cash', [
        { id: 1, attrs: { 'data-transmittal-stage': 'initial', 'data-transmittal-type': 'cash', 'data-has-outstanding': 'false', 'data-has-original-cr': 'true', 'data-allows-dealer-initial': 'true', 'data-allows-cnc-independent': 'false' } },
        { id: 2, attrs: { 'data-transmittal-stage': 'initial', 'data-transmittal-type': 'financing', 'data-has-outstanding': 'true', 'data-has-original-cr': 'true', 'data-allows-dealer-initial': 'true', 'data-allows-cnc-independent': 'true' } },
    ]);
    dealer.selectAll.checked = true;
    dealer.selectAll.dispatchEvent({ type: 'change' });
    assert.deepEqual(dealer.boxes.map(b => b.checked), [true, true]);
    assert.equal(alerts.length, 0);
    assert.equal(dealer.prepare.getAttribute('aria-disabled'), 'false');
    assert.match(dealer.prepare.href, /record_ids%5B%5D=1/);
    assert.match(dealer.prepare.href, /record_ids%5B%5D=2/);
    assert.match(dealer.prepare.href, /type=cash/);

    // Req 7: CNC Select All selects BOTH an unstarted Financing vehicle (id 11) AND a Dealer-Step-1-done Financing vehicle (id 12)!
    const cnc = setupTransmittalIndex('financing', [
        { id: 11, attrs: { 'data-transmittal-stage': 'initial', 'data-transmittal-type': 'financing', 'data-has-outstanding': 'true', 'data-has-original-cr': 'true', 'data-allows-dealer-initial': 'true', 'data-allows-cnc-independent': 'true' } },
        { id: 12, attrs: { 'data-transmittal-stage': 'follow_up', 'data-transmittal-type': 'original_cr', 'data-has-outstanding': 'true', 'data-has-original-cr': 'true', 'data-allows-dealer-initial': 'false', 'data-allows-cnc-independent': 'true', 'data-ready-follow-ups': JSON.stringify({ original_cr: { type: 'original_cr', step: 1, destination: 'cnc', independent: true, documents: ['original_cr'], label: 'Original CR' } }) } },
    ]);
    cnc.selectAll.checked = true;
    cnc.selectAll.dispatchEvent({ type: 'change' });
    assert.deepEqual(cnc.boxes.map(b => b.checked), [true, true]);
    assert.equal(alerts.length, 0);
    assert.equal(cnc.prepare.getAttribute('aria-disabled'), 'false');
    assert.match(cnc.prepare.href, /record_ids%5B%5D=11/);
    assert.match(cnc.prepare.href, /record_ids%5B%5D=12/);
    assert.match(cnc.prepare.href, /type=original_cr/);
});

test('Mixed Cash + Financing create preview sets CR Original Yes ONLY for zero-balance Cash vehicle', async () => {
    const { parseHTML } = await import('linkedom');
    const createSource = fs.readFileSync(new URL('../../public/js/customer-transmittal-create.js', import.meta.url), 'utf8');
    const { document, Event } = parseHTML(`<html><body>
        <form id="rfpForm" data-transmittal-document-flow>
            <input type="hidden" name="type" value="cash">
            <fieldset data-transmittal-step-one-documents
                      data-allows-original-cr="true"
                      data-allows-original-cr-for-dealer="true"
                      data-allows-physical-plate="true"
                      data-allows-cnc-priority="false"
                      data-has-outstanding="true"
                      data-all-with-balance="false">
                <select data-transmittal-step-destination><option value="dealer" selected>Dealer</option></select>
                <div data-transmittal-dealer-doc-options>
                    <input type="checkbox" data-transmittal-include-original-cr checked>
                    <input type="checkbox" data-transmittal-include-physical-plate checked>
                </div>
                <p data-transmittal-document-routing></p>
            </fieldset>
            <input type="checkbox" data-transmittal-create-unit value="7" data-has-plate="true" data-has-original-cr="true" data-has-outstanding="false" checked>
            <input type="checkbox" data-transmittal-create-unit value="8" data-has-plate="true" data-has-original-cr="true" data-has-outstanding="true" checked>
            <input type="checkbox" data-transmittal-create-unit value="9" data-has-plate="true" data-has-original-cr="false" data-has-outstanding="true" checked>
        </form>
        <div id="rfpLivePreview">
            <article class="transmittal-paper" data-customer-transmittal data-paper-type="cash">
                <h1></h1>
                <span data-transmittal-paper-destination></span>
                <table>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="7"><tr><td data-transmittal-row-number>1</td><td data-preview-doc="received_or">Yes</td><td data-preview-doc="received_cr_photocopy">Yes</td><td data-preview-doc="received_cr" data-preview-original-cr-confirmed="true" data-preview-has-outstanding="false">Yes</td><td data-preview-doc="received_plate">Yes</td></tr></tbody>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="8"><tr><td data-transmittal-row-number>2</td><td data-preview-doc="received_or">Yes</td><td data-preview-doc="received_cr_photocopy">Yes</td><td data-preview-doc="received_cr" data-preview-original-cr-confirmed="true" data-preview-has-outstanding="true">No</td><td data-preview-doc="received_plate">Yes</td></tr></tbody>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="9"><tr><td data-transmittal-row-number>3</td><td data-preview-doc="received_or">Yes</td><td data-preview-doc="received_cr_photocopy">Yes</td><td data-preview-doc="received_cr" data-preview-original-cr-confirmed="false" data-preview-has-outstanding="true">No</td><td data-preview-doc="received_plate">Yes</td></tr></tbody>
                </table>
            </article>
        </div>
    </body></html>`);

    document.querySelectorAll('input[type="checkbox"]').forEach(box => {
        if (box.hasAttribute('checked')) box.checked = true;
    });
    vm.runInNewContext(createSource, { document });

    const crCheckbox = document.querySelector('[data-transmittal-include-original-cr]');
    const crCell = id => document.querySelector(`[data-transmittal-vehicle-id="${id}"] [data-preview-doc="received_cr"]`).textContent;

    assert.equal(crCheckbox.disabled, false);
    assert.equal(crCell('7'), 'Yes');
    assert.equal(crCell('8'), 'No');
    assert.equal(crCell('9'), 'No');

    // Toggling Include Original CR off and back on toggles ONLY Cash vehicle 7
    crCheckbox.checked = false;
    crCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(crCell('7'), 'No');
    assert.equal(crCell('8'), 'No');
    assert.equal(crCell('9'), 'No');

    crCheckbox.checked = true;
    crCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(crCell('7'), 'Yes');
    assert.equal(crCell('8'), 'No');
    assert.equal(crCell('9'), 'No');

    // Unchecking Cash vehicle 7 leaves only Financing vehicles -> Include Original CR becomes disabled & all No
    const cashBox = document.querySelector('[data-transmittal-create-unit][value="7"]');
    cashBox.checked = false;
    cashBox.dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(crCheckbox.disabled, true);
    assert.equal(crCheckbox.checked, false);
    assert.equal(crCell('8'), 'No');
    assert.equal(crCell('9'), 'No');
});

test('Dealer transmittals vehicle selection and Confirm Received by Customer modal switcher', async () => {
    const { parseHTML } = await import('linkedom');
    const indexSource = fs.readFileSync(new URL('../../public/js/customer-transmittal-index.js', import.meta.url), 'utf8');
    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units" data-user-id="42">
            <div class="unified-table-heading">
                <div class="transmittal-group-controls" data-dealer-receipt-controls>
                    <button type="button" data-dealer-receipt-open disabled>
                        <span data-dealer-receipt-open-label>Confirm Received by Customer</span><span data-dealer-receipt-selected-count></span>
                    </button>
                </div>
            </div>
            <table>
                <thead><tr><th><input type="checkbox" data-dealer-receipt-select-all disabled></th></tr></thead>
                <tbody>
                    <tr data-record-id="201"><td><input type="checkbox" value="201" data-dealer-receipt-unit-box data-cs-no="CS201" data-customer="Alice" data-modal-url="http://localhost/lto/201?section=vehicle&from=transmittals&modal=1" data-full-url="http://localhost/lto/201?section=vehicle&from=transmittals#section-vehicle"></td></tr>
                    <tr data-record-id="202"><td><input type="checkbox" value="202" data-dealer-receipt-unit-box data-cs-no="CS202" data-customer="Bob" data-modal-url="http://localhost/lto/202?section=vehicle&from=transmittals&modal=1" data-full-url="http://localhost/lto/202?section=vehicle&from=transmittals#section-vehicle"></td></tr>
                    <tr data-record-id="203"><td><input type="checkbox" value="203" data-dealer-receipt-unit-box data-cs-no="CS203" data-modal-url="http://localhost/lto/203?modal=1" disabled></td></tr>
                </tbody>
            </table>
        </div>
        <div id="dealer-receipt-confirm-modal" class="gls-modal" data-dealer-receipt-modal aria-hidden="true">
            <div class="modal-card">
                <div class="modal-header">
                    <p data-dealer-receipt-subtitle></p>
                    <button type="button" data-dealer-receipt-close>&times;</button>
                </div>
                <div data-dealer-receipt-switcher hidden>
                    <button type="button" data-dealer-receipt-prev>Prev</button>
                    <div data-dealer-receipt-tabs></div>
                    <span data-dealer-receipt-counter></span>
                    <button type="button" data-dealer-receipt-next>Next</button>
                </div>
                <div class="modal-body">
                    <div data-dealer-receipt-loading hidden></div>
                    <iframe data-dealer-receipt-frame></iframe>
                </div>
                <div class="modal-footer">
                    <p data-dealer-receipt-status></p>
                    <a href="#" data-dealer-receipt-full-link hidden>Open full page</a>
                    <button type="button" data-dealer-receipt-close>Close</button>
                </div>
            </div>
        </div>
    </body></html>`);

    let reloadCount = 0;
    const messageListeners = [];
    const windowMock = {
        location: {
            origin: 'http://localhost',
            reload: () => { reloadCount += 1; },
        },
        addEventListener: (type, fn) => {
            if (type === 'message') messageListeners.push(fn);
        },
        GLSDialog: { alert: () => {} },
    };

    vm.runInNewContext(indexSource, { window: windowMock, document, URL, console });

    const openBtn = document.querySelector('[data-dealer-receipt-open]');
    const countEl = document.querySelector('[data-dealer-receipt-selected-count]');
    const selectAll = document.querySelector('[data-dealer-receipt-select-all]');
    const boxes = [...document.querySelectorAll('[data-dealer-receipt-unit-box]')];
    const modal = document.getElementById('dealer-receipt-confirm-modal');
    const frame = modal.querySelector('[data-dealer-receipt-frame]');
    const subtitle = modal.querySelector('[data-dealer-receipt-subtitle]');
    const switcher = modal.querySelector('[data-dealer-receipt-switcher]');
    const counter = modal.querySelector('[data-dealer-receipt-counter]');
    const nextBtn = modal.querySelector('[data-dealer-receipt-next]');
    const closeBtn = modal.querySelector('[data-dealer-receipt-close]');
    const fullLink = modal.querySelector('[data-dealer-receipt-full-link]');

    // Initial state
    assert.equal(openBtn.disabled, true);
    assert.equal(selectAll.disabled, false);
    assert.equal(countEl.textContent, '');

    // Single selection enables button and sets count (1)
    boxes[0].checked = true;
    boxes[0].dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(openBtn.disabled, false);
    assert.equal(countEl.textContent, ' (1)');
    assert.equal(selectAll.indeterminate, true);
    assert.equal(boxes[0].closest('tr').classList.contains('rfp-selected-row'), true);

    // Open single vehicle modal & close without changes (should NOT reload)
    openBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(modal.classList.contains('open'), true);
    assert.equal(modal.getAttribute('aria-hidden'), 'false');
    assert.equal(switcher.hidden, true);
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/201?section=vehicle&from=transmittals&modal=1');
    assert.equal(subtitle.textContent, 'CS #CS201 · Alice');
    assert.equal(fullLink.getAttribute('href'), 'http://localhost/lto/201?section=vehicle&from=transmittals#section-vehicle');
    closeBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(modal.classList.contains('open'), false);
    assert.equal(reloadCount, 0);

    // Select All enables count (2) and multi-vehicle modal switcher
    selectAll.checked = true;
    selectAll.dispatchEvent(new Event('change', { bubbles: true }));
    assert.deepEqual(boxes.map(b => Boolean(b.checked)), [true, true, false]);
    assert.equal(countEl.textContent, ' (2)');

    openBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(switcher.hidden, false);
    assert.equal(counter.textContent, '1 / 2');
    nextBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(counter.textContent, '2 / 2');
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/202?section=vehicle&from=transmittals&modal=1');
    assert.equal(subtitle.textContent, 'CS #CS202 · Bob');

    const updateReceipt = (recordId, receiptComplete) => messageListeners.forEach(fn => fn({
        origin: 'http://localhost',
        data: { type: 'gls:dealer-receipt-updated', recordId, receiptComplete },
    }));

    updateReceipt(202, false);
    assert.equal(boxes[1].disabled, false);
    assert.equal(countEl.textContent, ' (2)');
    assert.equal(counter.textContent, '2 / 2');

    // Saving CS202 when CS201 is still unsaved automatically advances to CS201
    updateReceipt(202, true);
    assert.equal(boxes[1].disabled, true);
    assert.equal(boxes[1].checked, false);
    assert.equal(countEl.textContent, ' (1)');
    assert.equal(counter.textContent, '1 / 2');
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/201?section=vehicle&from=transmittals&modal=1');
    assert.equal(subtitle.textContent, 'CS #CS201 · Alice');
    const tabs = [...modal.querySelectorAll('[data-dealer-receipt-tab-index]')];
    assert.equal(tabs[1].classList.contains('is-updated'), true);
    assert.equal(tabs[1].textContent, '✓ CS202');

    // Saving the last remaining vehicle (CS201) stays on CS201
    updateReceipt(201, true);
    assert.equal(openBtn.disabled, true);
    assert.equal(selectAll.disabled, true);
    assert.equal(countEl.textContent, '');
    assert.equal(counter.textContent, '1 / 2');
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/201?section=vehicle&from=transmittals&modal=1');

    updateReceipt(202, false);
    assert.equal(boxes[1].disabled, false);
    assert.equal(selectAll.disabled, false);
    assert.equal(openBtn.disabled, true);

    closeBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(reloadCount, 1);
});
