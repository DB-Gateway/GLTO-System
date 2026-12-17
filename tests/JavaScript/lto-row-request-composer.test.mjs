import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const source = readFileSync(new URL('../../public/js/lto-request-composer.js', import.meta.url), 'utf8');
const rowScript = source.slice(0, source.indexOf('    function initializeComposer('))
    + source.slice(source.indexOf("    const card = document.querySelector('.unified-table-card--vehicles');"));
const tableScript = readFileSync(new URL('../../public/js/unified-processing.js', import.meta.url), 'utf8');

class Element extends EventTarget {
    constructor(tag = 'div', properties = {}) {
        super();
        Object.assign(this, { tag, children: [], dataset: {}, attributes: {}, hidden: false, checked: false, disabled: false, ...properties });
        this.style = { setProperty: (key, value) => { this.style[key] = value; } };
        this.classList = {
            contains: name => (this.className || '').split(' ').includes(name),
            add: name => { if (!this.classList.contains(name)) this.className = `${this.className || ''} ${name}`.trim(); },
            remove: name => { this.className = (this.className || '').split(' ').filter(value => value !== name).join(' '); },
            toggle: (name, force) => { if (force) this.classList.add(name); else this.classList.remove(name); },
        };
    }
    matches(selector) {
        if (selector.includes(',')) return selector.split(',').some(part => this.matches(part.trim()));
        if (/^(input|select|textarea)\[name\]$/.test(selector)) return this.tag === selector.split('[')[0] && !!this.name;
        if (/^[a-z]+$/.test(selector)) return this.tag === selector;
        if (selector.startsWith('#')) return this.id === selector.slice(1);
        if (selector.startsWith('.')) return selector.slice(1).split('.').every(name => this.classList.contains(name));
        if (selector === 'input[name="record_ids[]"]') return this.tag === 'input' && this.name === 'record_ids[]';
        if (selector === '[data-row-kind="unit"]') return this.dataset.rowKind === 'unit';
        const attribute = selector.match(/^\[data-([\w-]+)\]$/)?.[1];
        return attribute ? Object.hasOwn(this.dataset, attribute.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())) : false;
    }
    querySelectorAll(selector) {
        return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    contains(element) { return this === element || this.children.some(child => child.contains(element)); }
    getClientRects() { return this.hidden ? [] : [{}]; }
    closest(selector) { return this.matches(selector) ? this : this.parent?.closest(selector); }
    append(...elements) { elements.forEach(element => { element.remove(); this.children.push(element); element.parent = this; }); }
    after(element) {
        element.remove();
        this.parent.children.splice(this.parent.children.indexOf(this) + 1, 0, element);
        element.parent = this.parent;
    }
    remove() {
        if (this.parent) this.parent.children.splice(this.parent.children.indexOf(this), 1);
        this.parent = null;
        this.removed = true;
    }
    get cells() { return this.children; }
    get previousElementSibling() { return this.parent?.children[this.parent.children.indexOf(this) - 1]; }
    setAttribute(name, value) {
        this.attributes[name] = String(value);
        if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = String(value);
    }
    removeAttribute(name) { delete this.attributes[name]; }
    focus() { this.focused = true; }
    click() { this.dispatchEvent(new Event('click', { cancelable: true })); }
}

function setup({ selected = [], type = 'registration', fetchImpl, unitDatasets = [], confirmSwitch = false, withFees = false } = {}) {
    const card = new Element('div', { className: 'unified-table-card--vehicles' });
    const scroller = new Element('div', { className: 'table-responsive', clientWidth: 1000 });
    const table = new Element('table', { id: 'unifiedProcessingTable' });
    const body = new Element('tbody');
    const status = new Element('div', { hidden: true });
    status.dataset.requestComposerStatus = '';
    const root = new Element();
    const master = new Element('input', { dataset: { selectAllUnits: '' } });
    const proceedButton = new Element('button', { dataset: { vehicleRfpProceed: '' } });
    const modal = new Element('div', { id: 'emptyRequestModal', className: 'gls-modal' });
    const trigger = new Element('button', { dataset: { openEmptyRequestModal: '', openDialog: 'emptyRequestModal' } });
    const message = new Element('p', { dataset: { emptyRequestMessage: '' } });
    const keep = new Element('button', { dataset: { keepEmptyRequest: '', closeDialog: '', modalAutofocus: '' } });
    const confirm = new Element('button', { dataset: { confirmEmptyRequest: '' } });
    modal.append(message, keep, confirm);
    root.append(card, status, master, trigger, modal);
    card.append(proceedButton, scroller);
    scroller.append(table);
    table.append(body);
    const rows = [1, 2, 3].map(id => {
        const row = new Element('tr', { dataset: { rowKind: 'unit', recordId: String(id) } });
        const cell = new Element('td', { dataset: { unitSelectionCell: '' } });
        const box = new Element('input', { value: String(id), checked: selected.includes(id), dataset: {
            unitSelect: '', brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', composeType: type,
            ...unitDatasets[id - 1],
        } });
        cell.append(box);
        row.append(cell, new Element('td'));
        body.append(row);
        return { row, box };
    });
    const calls = [];
    const forms = [];
    const switchPrompts = [];
    const fetch = async (url, options) => {
        calls.push({ url: new URL(url), options });
        if (fetchImpl) return fetchImpl(url, options);
        return { ok: true, text: async () => JSON.stringify(new URL(url).searchParams.getAll('record_ids[]')) };
    };
    class DOMParser {
        parseFromString(text) {
            const page = new Element();
            const ids = JSON.parse(text);
            const rowType = rows.find(unit => unit.box.value === ids[0])?.box.dataset.composeType || type;
            const form = new Element('form', { dataset: { requestComposer: '', composeType: rowType } });
            const cancel = new Element('a', { dataset: { cancelRequestComposer: '' } });
            const date = new Element('input', { id: 'composerRequestedDate', value: '' });
            form.append(cancel, date, ...ids.map(id => new Element('input', { name: 'record_ids[]', value: id })));
            if (withFees && rowType === 'registration') {
                const section = new Element('section', { dataset: { composerInlineFees: '' } });
                const feeList = new Element('tbody', { dataset: { composerFeeList: '' } });
                const amount = new Element('input', { name: 'short_payments[0][amount]', value: '100' });
                feeList.append(amount);
                section.append(feeList);
                const footer = new Element('div', { className: 'unified-composer-footer' });
                const preview = new Element('button', { type: 'submit', dataset: { previewRequest: '' } });
                footer.append(cancel, preview);
                form.append(section, footer);
            }
            page.append(form);
            forms.push({ form, cancel, date });
            return page;
        }
    }
    const document = Object.assign(new EventTarget(), {
        querySelector: selector => root.querySelector(selector),
        querySelectorAll: selector => root.querySelectorAll(selector),
        getElementById: id => root.querySelector(`#${id}`),
        createElement: tag => new Element(tag),
        importNode: node => node,
    });
    const initialized = [];
    const context = {
        document, DOMParser, URL, URLSearchParams, AbortController, Event, fetch,
        window: { location: { href: 'http://localhost/lto?search=Customer', search: '?search=Customer' }, addEventListener() {},
            GLSDialog: {
                async confirm(message, options) {
                    switchPrompts.push({ message, options });
                    return typeof confirmSwitch === 'function' ? confirmSwitch() : confirmSwitch;
                },
                async alert() {},
            },
        },
        initializeComposer: (form, onRemove, beforeRemove) => {
            const state = { form, onRemove, disposed: false };
            initialized.push(state);
            const dispose = () => { state.disposed = true; };
            dispose.removeUnit = id => {
                if (!beforeRemove(id)) return;
                form.querySelectorAll('input[name="record_ids[]"]').forEach(input => {
                    if (input.value === id) input.remove();
                });
                onRemove(id);
            };
            state.removeUnit = dispose.removeUnit;
            return dispose;
        },
    };
    vm.runInNewContext(tableScript, context);
    vm.runInNewContext(rowScript, context);
    return { card, table, body, rows, status, calls, forms, initialized, modal, message, keep, confirm, master, document, switchPrompts, proceedButton };
}
const settle = () => new Promise(resolve => setImmediate(resolve));

test('vehicle grouping moves and collapses the inline fee row with its vehicle and never restores a removed row', () => {
    const { document, window } = parseHTML('<html><body><button data-toggle-rfp-grouping></button><table id="unifiedProcessingTable"><thead><tr><th>Customer</th></tr></thead><tbody><tr id="vehicle1" data-row-kind="unit" data-record-id="1"><td>First</td></tr><tr id="request1" data-row-composer data-anchor-id="1"><td>Request</td></tr><tr id="fees1" data-request-composer-fees data-anchor-id="1"><td>Fees</td></tr><tr id="vehicle2" data-row-kind="unit" data-record-id="2" data-transfer-group-code="TRANSFER-1"><td>Second</td></tr></tbody></table></body></html>');
    window.location = { search: '' };
    vm.runInNewContext('(() => {\n' + tableScript.slice(tableScript.indexOf('    const rfpGroupingToggle =')), { document, window, URLSearchParams });
    const toggle = document.querySelector('[data-toggle-rfp-grouping]');
    const body = document.querySelector('tbody');
    const fees = document.getElementById('fees1');
    toggle.click();
    assert.equal(toggle.getAttribute('aria-pressed'), 'true');
    assert.equal(fees.previousElementSibling.id, 'request1');
    const collapse = [...body.querySelectorAll('.unified-group-collapse-btn')].at(-1);
    collapse.click();
    assert.equal(document.getElementById('vehicle1').hidden, true);
    assert.equal(document.getElementById('request1').hidden, true);
    assert.equal(fees.hidden, true);
    collapse.click();
    assert.equal(fees.hidden, false);
    fees.remove();
    const replacement = document.createElement('tr');
    replacement.id = 'fees2';
    replacement.dataset.requestComposerFees = '';
    replacement.dataset.anchorId = '1';
    document.getElementById('request1').after(replacement);
    toggle.click();
    assert.equal(document.getElementById('fees1'), null);
    assert.deepEqual([...body.children].map(row => row.id), ['vehicle1', 'request1', 'fees2', 'vehicle2']);
});

test('the RFP toolbar button opens and keeps the selected batch composer expanded', async () => {
    for (const type of ['registration', 'short_payment']) {
        const state = setup({ type });
        state.proceedButton.click();
        assert.equal(state.calls.length, 0);

        for (const { box } of state.rows.slice(1)) {
            box.checked = true;
            box.dispatchEvent(new Event('change'));
        }
        state.proceedButton.click();
        await settle();

        assert.equal(state.calls.length, 1);
        assert.equal(state.calls[0].url.searchParams.get('compose_type'), type);
        assert.deepEqual(state.calls[0].url.searchParams.getAll('record_ids[]'), ['2', '3']);
        const composer = state.table.querySelector('[data-row-composer]');
        assert.equal(composer.hidden, false);
        state.proceedButton.click();
        assert.equal(composer.hidden, false);
        assert.equal(state.calls.length, 1);
    }
});

test('plate fees expand inside Vehicle records with form-linked fields and cancel alongside the request', async () => {
    const state = setup({ selected: [1], withFees: true });
    state.proceedButton.click();
    await settle();
    const form = state.forms[0].form;
    const composerRow = state.table.querySelector('[data-row-composer]');
    const feesRow = state.table.querySelector('[data-request-composer-fees]');
    assert.equal(feesRow.parent, state.body);
    assert.equal(feesRow.previousElementSibling, composerRow);
    assert.equal(feesRow.dataset.anchorId, '1');
    assert.equal(feesRow.cells[0].colSpan, 2);
    assert.equal(form.querySelector('[data-composer-inline-fees]'), null);
    const amount = feesRow.querySelector('input');
    assert.equal(amount.attributes.form, form.id);
    assert.equal(feesRow.querySelector('[data-preview-request]').attributes.form, form.id);
    amount.value = '250.50';
    state.proceedButton.click();
    assert.equal(composerRow.hidden, false);
    assert.equal(feesRow.hidden, false);
    assert.equal(amount.value, '250.50');
    state.forms[0].cancel.click();
    assert.equal(state.table.querySelector('[data-request-composer-fees]'), null);
    assert.deepEqual(state.body.children, state.rows.map(unit => unit.row));
});

test('changing a registration selection replaces its inline fee row without leaving old fields behind', async () => {
    const state = setup({ selected: [1], withFees: true });
    state.proceedButton.click();
    await settle();
    const oldFees = state.table.querySelector('[data-request-composer-fees]');
    checkUnit(state.rows[1]);
    await settle();
    const fees = state.table.querySelectorAll('[data-request-composer-fees]');
    assert.equal(fees.length, 1);
    assert.notEqual(fees[0], oldFees);
    assert.equal(oldFees.parent, null);
    assert.equal(fees[0].dataset.anchorId, '2');
    state.card.dispatchEvent(new Event('gls:request-composer-close'));
    assert.equal(state.table.querySelector('[data-request-composer-fees]'), null);
});

test('preparing one checked vehicle anchors the composer, groups the other vehicles, and restores order on cancel', async () => {
    const state = setup({ selected: [2] });
    state.proceedButton.click();
    await settle();
    assert.deepEqual(state.calls[0].url.searchParams.getAll('record_ids[]'), ['2']);
    assert.equal(state.calls[0].url.searchParams.has('compose_record'), false);
    assert.equal(state.calls[0].url.searchParams.get('search'), 'Customer');
    assert.deepEqual(state.body.children.filter(row => row.dataset.rowKind === 'unit'), [state.rows[1].row, state.rows[0].row, state.rows[2].row]);
    const expanded = state.table.querySelector('[data-row-composer]');
    const otherGroup = state.table.querySelector('[data-composer-other-group]');
    assert.equal(expanded.dataset.rowComposer, '');
    assert.equal(expanded.previousElementSibling, state.rows[1].row);
    assert.equal(expanded.children[0].colSpan, 2);
    assert.ok(otherGroup, 'Unselected vehicles are grouped below the composer');
    assert.equal(otherGroup.previousElementSibling, expanded);
    assert.equal(state.table.id, 'unifiedProcessingTable');
    assert.equal(state.proceedButton.attributes['aria-expanded'], 'true');
    assert.equal(state.status.hidden, true);
    assert.equal(state.card.attributes['aria-busy'], undefined);

    state.forms[0].cancel.click();
    assert.equal(state.table.querySelector('[data-composer-other-group]'), null);
    assert.deepEqual(state.body.children, state.rows.map(unit => unit.row));
});

test('preparing a batch groups checked vehicles at the top above one composer and other units below', async () => {
    const state = setup({ selected: [1, 3] });
    state.proceedButton.click();
    await settle();
    assert.deepEqual(state.calls[0].url.searchParams.getAll('record_ids[]'), ['1', '3']);
    const composer = state.table.querySelector('[data-row-composer]');
    const otherGroup = state.table.querySelector('[data-composer-other-group]');
    assert.equal(composer.previousElementSibling, state.rows[2].row);
    assert.deepEqual(state.body.children, [state.rows[0].row, state.rows[2].row, composer, otherGroup, state.rows[1].row]);
    assert.equal(state.initialized.length, 1);
    assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, false, true]);
});

test('pressing Prepare again preserves entered details and cancel returns focus to the toolbar', async () => {
    const state = setup({ selected: [1] });
    state.proceedButton.click();
    await settle();
    const expanded = state.body.children[1];
    state.forms[0].date.value = '2026-11-01';
    state.proceedButton.click();
    assert.equal(expanded.hidden, false);
    assert.equal(state.proceedButton.attributes['aria-expanded'], 'true');
    assert.equal(state.forms[0].date.value, '2026-11-01');
    assert.equal(state.calls.length, 1);
    state.forms[0].cancel.click();
    assert.equal(state.proceedButton.attributes['aria-expanded'], 'false');
    assert.deepEqual(state.body.children, state.rows.map(unit => unit.row));
    assert.equal(state.initialized[0].disposed, true);
    assert.equal(state.proceedButton.focused, true);
});

test('switching to customer transmittal closes the RFP composer and aborts unfinished loads', async () => {
    const state = setup({ selected: [1] });
    state.proceedButton.click();
    await settle();
    state.card.dispatchEvent(new Event('gls:request-composer-close'));
    assert.equal(state.table.querySelector('[data-row-composer]'), null);
    assert.equal(state.initialized[0].disposed, true);
    assert.equal(state.proceedButton.attributes['aria-expanded'], 'false');

    let finish;
    const loading = setup({ selected: [1], fetchImpl: () => new Promise(resolve => { finish = resolve; }) });
    loading.proceedButton.click();
    loading.card.dispatchEvent(new Event('gls:request-composer-close'));
    assert.equal(loading.calls[0].options.signal.aborted, true);
    finish({ ok: true, text: async () => JSON.stringify(['1']) });
    await settle();
    assert.equal(loading.table.querySelector('[data-row-composer]'), null);
});

test('changing the checked selection rebuilds one group and removing a unit keeps its original row', async () => {
    const state = setup({ selected: [1, 2] });
    state.proceedButton.click();
    await settle();
    state.master.checked = true;
    state.master.dispatchEvent(new Event('change'));
    await settle();
    assert.deepEqual(state.calls[1].url.searchParams.getAll('record_ids[]'), ['1', '2', '3']);
    assert.equal(state.body.children.length, 4);
    assert.equal(state.initialized[0].disposed, true);
    state.initialized[1].onRemove('2');
    assert.equal(state.rows[1].box.checked, false);
    assert.ok(state.body.children.includes(state.rows[1].row));
});

test('confirmed units open the same grouped flow for short payment', async () => {
    const state = setup({ selected: [1, 2], type: 'short_payment' });
    state.proceedButton.click();
    await settle();
    assert.equal(state.calls[0].url.searchParams.get('compose_type'), 'short_payment');
    assert.deepEqual(state.calls[0].url.searchParams.getAll('record_ids[]'), ['1', '2']);
});

test('checking another confirmed unit while short payment composer is open groups both units without a switch prompt', async () => {
    const state = setup({ selected: [1], type: 'short_payment' });
    state.proceedButton.click();
    await settle();
    assert.deepEqual(state.calls[0].url.searchParams.getAll('record_ids[]'), ['1']);
    assert.equal(state.switchPrompts.length, 0);

    state.rows[1].box.checked = true;
    state.rows[1].box.dispatchEvent(new Event('change'));
    await settle();

    assert.equal(state.calls.length, 2);
    assert.deepEqual(state.calls[1].url.searchParams.getAll('record_ids[]'), ['1', '2']);
    assert.equal(state.switchPrompts.length, 0);
    assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, false]);
});

test('switching between Registration and Short Payment asks before disregarding the selected vehicles', async () => {
    for (const [type, nextType, label] of [
        ['registration', 'short_payment', 'For RFP Short Payment'],
        ['short_payment', 'registration', 'For RFP Registration'],
    ]) {
        const state = setup({ selected: [1, 2], type, unitDatasets: [{}, {}, { composeType: nextType }] });
        checkUnit(state.rows[2]);
        assert.equal(state.switchPrompts.length, 1);
        assert.match(state.switchPrompts[0].message, /Disregard the 2 selected vehicles/);
        assert.ok(state.switchPrompts[0].message.includes(label));
        assert.equal(state.switchPrompts[0].options.confirmText, 'Disregard & switch');
        assert.equal(state.switchPrompts[0].options.cancelText, 'Cancel');
        await settle();
        assert.equal(state.calls.length, 0);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, false]);
        assert.equal(state.initialized.length, 0);
    }
});

function checkUnit(unit) {
    unit.box.checked = true;
    unit.box.dispatchEvent(new Event('change'));
}

test('checkbox switches ask in either direction and Cancel preserves a selection without opening a request', async () => {
    for (const [type, nextType] of [['registration', 'short_payment'], ['short_payment', 'registration']]) {
        const state = setup({ selected: [1, 2], type, unitDatasets: [{}, {}, { composeType: nextType }] });
        checkUnit(state.rows[2]);
        assert.equal(state.switchPrompts.length, 1);
        assert.match(state.switchPrompts[0].message, /Disregard the 2 selected vehicles/);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, false]);
        await settle();
        assert.equal(state.calls.length, 0);
        assert.equal(state.initialized.length, 0);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, false]);
        assert.deepEqual(state.rows.map(unit => unit.row.classList.contains('rfp-selected-row')), [true, true, false]);
    }
});

test('approved checkbox switches change only the selection when no request is open', async () => {
    for (const [type, nextType] of [['registration', 'short_payment'], ['short_payment', 'registration']]) {
        const state = setup({ selected: [1, 2], type, unitDatasets: [{}, {}, { composeType: nextType }], confirmSwitch: true });
        checkUnit(state.rows[2]);
        await settle();
        assert.equal(state.switchPrompts.length, 1);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, true]);
        assert.deepEqual(state.rows.map(unit => unit.row.classList.contains('rfp-selected-row')), [false, false, true]);
        assert.equal(state.master.checked, true);
        assert.equal(state.master.indeterminate, false);
        assert.equal(state.calls.length, 0);
        assert.equal(state.table.querySelector('[data-row-composer]'), null);
    }
});

test('Cancel on a checkbox switch preserves the open request and its entered values in either direction', async () => {
    for (const [type, nextType] of [['registration', 'short_payment'], ['short_payment', 'registration']]) {
        const state = setup({ selected: [1, 2], type, unitDatasets: [{}, {}, { composeType: nextType }] });
        state.proceedButton.click();
        await settle();
        const composer = state.table.querySelector('[data-row-composer]');
        state.forms[0].date.value = '2026-11-01';
        checkUnit(state.rows[2]);
        await settle();
        assert.equal(state.switchPrompts.length, 1);
        assert.match(state.switchPrompts[0].message, /entered details in the current request will be cleared/);
        assert.equal(state.calls.length, 1);
        assert.equal(state.table.querySelector('[data-row-composer]'), composer);
        assert.equal(state.forms[0].date.value, '2026-11-01');
        assert.equal(state.initialized[0].disposed, false);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, false]);
        assert.deepEqual(state.rows.map(unit => unit.row.classList.contains('rfp-selected-row')), [true, true, false]);
        assert.equal(state.modal.classList.contains('open'), false);
    }
});

test('confirming a type switch selects the new vehicle and waits for Prepare to open its request', async () => {
    for (const [type, nextType] of [['registration', 'short_payment'], ['short_payment', 'registration']]) {
        let finishReplacement;
        const state = setup({ selected: [1, 2], type, unitDatasets: [{}, {}, { composeType: nextType }], confirmSwitch: true,
            fetchImpl: url => new URL(url).searchParams.get('compose_type') === nextType
                ? new Promise(resolve => { finishReplacement = () => resolve({ ok: true, text: async () => JSON.stringify(['3']) }); })
                : Promise.resolve({ ok: true, text: async () => JSON.stringify(['1', '2']) }),
        });
        state.proceedButton.click();
        await settle();
        state.forms[0].date.value = '2026-11-01';
        checkUnit(state.rows[2]);
        await settle();
        assert.equal(state.switchPrompts.length, 1);
        assert.equal(state.calls.length, 1);
        assert.equal(state.table.querySelector('[data-row-composer]'), null);
        assert.equal(state.initialized[0].disposed, true);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, true]);
        state.proceedButton.click();
        assert.equal(state.calls.length, 2);
        assert.equal(state.calls[1].url.searchParams.get('compose_type'), nextType);
        assert.deepEqual(state.calls[1].url.searchParams.getAll('record_ids[]'), ['3']);
        finishReplacement();
        await settle();
        assert.equal(state.forms[1].form.dataset.composeType, nextType);
        assert.equal(state.forms[1].date.value, '');
        assert.equal(state.table.querySelectorAll('[data-row-composer]').length, 1);
        assert.equal(state.table.querySelector('[data-row-composer]').previousElementSibling, state.rows[2].row);
    }
});

test('a failed toolbar request leaves the selected vehicles available for retry', async () => {
    for (const [type, nextType] of [['registration', 'short_payment'], ['short_payment', 'registration']]) {
        const state = setup({ selected: [1, 2], type, unitDatasets: [{}, {}, { composeType: nextType }], confirmSwitch: true,
            fetchImpl: async url => new URL(url).searchParams.get('compose_type') === nextType
                ? { ok: false } : { ok: true, text: async () => JSON.stringify(['1', '2']) },
        });
        state.proceedButton.click();
        await settle();
        checkUnit(state.rows[2]);
        await settle();
        assert.equal(state.switchPrompts.length, 1);
        state.proceedButton.click();
        await settle();
        assert.equal(state.calls.length, 2);
        assert.equal(state.table.querySelector('[data-row-composer]'), null);
        assert.equal(state.initialized[0].disposed, true);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, true]);
        assert.equal(state.proceedButton.disabled, false);
        assert.match(state.status.textContent, /Unable to open/);
    }
});

test('repeated checkbox switches while confirmation is pending produce one prompt', async () => {
    for (const openRequest of [false, true]) {
        let approve;
        const state = setup({ selected: [1, 2], unitDatasets: [{}, {}, { composeType: 'short_payment' }],
            confirmSwitch: () => new Promise(resolve => { approve = resolve; }),
        });
        if (openRequest) {
            state.proceedButton.click();
            await settle();
            state.forms[0].date.value = '2026-11-01';
        }
        checkUnit(state.rows[2]);
        checkUnit(state.rows[2]);
        assert.equal(state.switchPrompts.length, 1);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, false]);
        assert.equal(state.calls.length, openRequest ? 1 : 0);
        approve(true);
        await settle();
        assert.equal(state.switchPrompts.length, 1);
        assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, true]);
        assert.equal(state.calls.length, openRequest ? 1 : 0);
    }
});

test('a single selected vehicle has a singular count and a selection of the same type needs no switch prompt', async () => {
    const state = setup({ selected: [1], unitDatasets: [{}, {}, { composeType: 'short_payment' }], confirmSwitch: true });
    checkUnit(state.rows[2]);
    await settle();
    assert.match(state.switchPrompts[0].message, /Disregard the 1 selected vehicle and switch/);
    assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, true]);
    state.proceedButton.click();
    assert.equal(state.switchPrompts.length, 1);

    const empty = setup({ unitDatasets: [{ composeType: 'short_payment' }] });
    checkUnit(empty.rows[0]);
    empty.proceedButton.click();
    await settle();
    assert.equal(empty.switchPrompts.length, 0);
    assert.deepEqual(empty.rows.map(unit => unit.box.checked), [true, false, false]);
});

test('a delayed earlier response cannot replace the most recent toolbar request', async () => {
    const pending = [];
    const state = setup({ selected: [1], fetchImpl: url => new Promise(resolve => pending.push(() => resolve({
        ok: true, text: async () => JSON.stringify(new URL(url).searchParams.getAll('record_ids[]')),
    }))) });
    state.proceedButton.click();
    state.rows[0].box.checked = false;
    state.rows[0].box.dispatchEvent(new Event('change'));
    checkUnit(state.rows[2]);
    state.proceedButton.click();
    pending[1]();
    await settle();
    pending[0]();
    await settle();
    assert.equal(state.initialized.length, 1);
    const composer = state.table.querySelector('[data-row-composer]');
    assert.equal(composer.previousElementSibling, state.rows[2].row);
    assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, true]);
});

test('incompatible area selections cannot open one request, same brand across branches can, and failed loads preserve the table', async () => {
    const multiBranch = setup({ selected: [1, 2] });
    multiBranch.rows[1].box.dataset.branch = 'HONDA ALABANG';
    multiBranch.proceedButton.click();
    await settle();
    assert.equal(multiBranch.calls.length, 1);

    const mixed = setup({ selected: [1, 2] });
    mixed.rows[1].box.dataset.area = 'CEBU';
    mixed.proceedButton.click();
    await settle();
    assert.equal(mixed.calls.length, 0);
    assert.equal(mixed.status.hidden, false);
    assert.match(mixed.status.textContent, /same brand and area/);

    const failed = setup({ selected: [1], fetchImpl: async () => ({ ok: false }) });
    failed.proceedButton.click();
    await settle();
    assert.deepEqual(failed.body.children, failed.rows.map(unit => unit.row));
    assert.equal(failed.status.hidden, false);
    assert.match(failed.status.textContent, /Unable to open/);
    assert.equal(failed.card.attributes['aria-busy'], undefined);
});

test('unchecking one selected unit removes it from the open request without reloading or clearing shared values', async () => {
    const state = setup({ selected: [1, 2, 3] });
    state.proceedButton.click();
    await settle();
    state.forms[0].date.value = '2026-11-01';
    state.rows[1].box.checked = false;
    state.rows[1].box.dispatchEvent(new Event('change'));
    assert.deepEqual(state.forms[0].form.querySelectorAll('input[name="record_ids[]"]').map(input => input.value), ['1', '3']);
    assert.equal(state.rows[1].row.classList.contains('rfp-selected-row'), false);
    assert.equal(state.forms[0].date.value, '2026-11-01');
    assert.equal(state.calls.length, 1);
    assert.equal(state.modal.classList.contains('open'), false);
    assert.ok(state.body.children.includes(state.rows[1].row));
});

test('Cancel on the last-unit modal restores the checkbox and preserves the complete request', async () => {
    const state = setup({ selected: [1] });
    state.proceedButton.click();
    await settle();
    state.forms[0].date.value = '2026-11-01';
    state.rows[0].box.checked = false;
    state.rows[0].box.dispatchEvent(new Event('change'));
    assert.equal(state.modal.classList.contains('open'), true);
    assert.match(state.message.textContent, /Registration RFP will be cancelled/);
    assert.equal(state.forms[0].form.querySelectorAll('input[name="record_ids[]"]').length, 1);
    state.keep.click();
    assert.equal(state.modal.classList.contains('open'), false);
    assert.equal(state.rows[0].box.checked, true);
    assert.equal(state.rows[0].row.classList.contains('rfp-selected-row'), true);
    assert.equal(state.forms[0].date.value, '2026-11-01');
    assert.equal(state.initialized[0].disposed, false);
    assert.equal(state.rows[0].box.focused, true);
});

test('the brand lock follows composer selection and is restored or cleared by the last-unit confirmation', async () => {
    const state = setup({ selected: [1], unitDatasets: [{}, {}, { brand: 'MG', branch: 'MG OTIS' }] });
    state.proceedButton.click();
    await settle();
    assert.equal(state.rows[2].box.disabled, true);
    state.rows[0].box.checked = false;
    state.rows[0].box.dispatchEvent(new Event('change'));
    state.keep.click();
    assert.equal(state.rows[0].box.checked, true);
    assert.equal(state.rows[2].box.disabled, true);
    state.rows[0].box.checked = false;
    state.rows[0].box.dispatchEvent(new Event('change'));
    state.confirm.click();
    assert.equal(state.rows[2].box.disabled, false);
    state.rows[2].box.checked = true;
    state.rows[2].box.dispatchEvent(new Event('change'));
    assert.equal(state.rows[0].box.disabled, true);
    assert.equal(state.rows[2].box.disabled, false);
});

test('opening a separate brand request updates the brand lock to its units', async () => {
    const state = setup({ selected: [1], unitDatasets: [{}, {}, { brand: 'MG', branch: 'MG OTIS' }] });
    assert.equal(state.rows[2].box.disabled, true);
    state.rows[0].box.checked = false;
    state.rows[0].box.dispatchEvent(new Event('change'));
    checkUnit(state.rows[2]);
    state.proceedButton.click();
    await settle();
    assert.deepEqual(state.calls[0].url.searchParams.getAll('record_ids[]'), ['3']);
    assert.equal(state.rows[2].box.checked, true);
    assert.equal(state.rows[2].box.disabled, false);
    assert.equal(state.rows[0].box.disabled, true);
});

for (const [type, label] of [['registration', 'Registration RFP'], ['short_payment', 'Short Payment RFP']]) {
    test(`Continue cancels the empty ${label} and leaves the vehicle table intact`, async () => {
        const state = setup({ type, selected: [1] });
        state.proceedButton.click();
        await settle();
        state.rows[0].box.checked = false;
        state.rows[0].box.dispatchEvent(new Event('change'));
        assert.ok(state.message.textContent.includes(`${label} will be cancelled`));
        state.confirm.click();
        assert.equal(state.modal.classList.contains('open'), false);
        assert.equal(state.rows[0].box.checked, false);
        assert.deepEqual(state.body.children, state.rows.map(unit => unit.row));
        assert.equal(state.initialized[0].disposed, true);
        assert.equal(state.calls.length, 1);
    });
}

test('Escape and backdrop dismissal keep the last unit selected', async () => {
    for (const dismiss of [state => state.modal.click(), state => {
        const event = new Event('keydown');
        event.key = 'Escape';
        state.document.dispatchEvent(event);
    }]) {
        const state = setup({ selected: [1] });
        state.proceedButton.click();
        await settle();
        state.rows[0].box.checked = false;
        state.rows[0].box.dispatchEvent(new Event('change'));
        dismiss(state);
        assert.equal(state.modal.classList.contains('open'), false);
        assert.equal(state.rows[0].box.checked, true);
        assert.equal(state.initialized[0].disposed, false);
    }
});

test('header deselect-all prompts once before clearing the request and Cancel restores all selected units', async () => {
    const state = setup({ selected: [1, 2, 3] });
    state.proceedButton.click();
    await settle();
    state.master.checked = false;
    state.master.dispatchEvent(new Event('change'));
    assert.equal(state.modal.classList.contains('open'), true);
    assert.equal(state.forms[0].form.querySelectorAll('input[name="record_ids[]"]').length, 3);
    state.keep.click();
    assert.deepEqual(state.rows.map(unit => unit.box.checked), [true, true, true]);
    assert.equal(state.master.checked, true);
    state.master.checked = false;
    state.master.dispatchEvent(new Event('change'));
    state.confirm.click();
    assert.deepEqual(state.rows.map(unit => unit.box.checked), [false, false, false]);
    assert.deepEqual(state.body.children, state.rows.map(unit => unit.row));
});

test('the minus action also confirms cancellation before removing the last unit', async () => {
    const state = setup({ selected: [1] });
    state.proceedButton.click();
    await settle();
    state.initialized[0].removeUnit('1');
    assert.equal(state.modal.classList.contains('open'), true);
    assert.equal(state.forms[0].form.querySelectorAll('input[name="record_ids[]"]').length, 1);
    state.keep.click();
    assert.equal(state.initialized[0].disposed, false);
    state.initialized[0].removeUnit('1');
    state.confirm.click();
    assert.equal(state.initialized[0].disposed, true);
    assert.equal(state.rows[0].box.checked, false);
});

test('other available vehicles group collapses/expands, updates live as units are added or unchecked, and restores original order on cancel', async () => {
    const state = setup({ selected: [2, 3] });
    state.proceedButton.click();
    await settle();

    const composer = state.table.querySelector('[data-row-composer]');
    const otherGroup = state.table.querySelector('[data-composer-other-group]');
    assert.ok(otherGroup);
    assert.deepEqual(state.body.children, [state.rows[1].row, state.rows[2].row, composer, otherGroup, state.rows[0].row]);
    assert.equal(state.rows[0].row.hidden, false);
    assert.equal(state.rows[0].row.classList.contains('unified-composer-other-row'), true);

    const toggle = otherGroup.querySelector('[data-composer-other-toggle]');
    assert.equal(toggle.attributes['aria-expanded'], 'true');
    assert.equal(otherGroup.querySelector('[data-composer-other-count]').querySelector('strong').textContent, '1');

    // Collapse the bottom group
    toggle.click();
    assert.equal(toggle.attributes['aria-expanded'], 'false');
    assert.equal(state.rows[0].row.hidden, true);
    assert.equal(state.rows[1].row.hidden, false);
    assert.equal(state.rows[2].row.hidden, false);

    // Unchecking a selected row moves it down into the bottom group (still collapsed) without reloading
    state.rows[1].box.checked = false;
    state.rows[1].box.dispatchEvent(new Event('change'));
    assert.equal(state.calls.length, 1);
    assert.deepEqual(state.body.children, [state.rows[2].row, composer, otherGroup, state.rows[0].row, state.rows[1].row]);
    assert.equal(otherGroup.querySelector('[data-composer-other-count]').querySelector('strong').textContent, '2');
    assert.equal(state.rows[0].row.hidden, true);
    assert.equal(state.rows[1].row.hidden, true);

    // Expand the bottom group
    toggle.click();
    assert.equal(toggle.attributes['aria-expanded'], 'true');
    assert.equal(state.rows[0].row.hidden, false);
    assert.equal(state.rows[1].row.hidden, false);

    // Selecting all remaining vehicles removes the bottom group bar cleanly
    state.rows[0].box.checked = true;
    state.rows[0].box.dispatchEvent(new Event('change'));
    await settle();
    state.rows[1].box.checked = true;
    state.rows[1].box.dispatchEvent(new Event('change'));
    await settle();
    assert.equal(state.table.querySelector('[data-composer-other-group]'), null);
    assert.deepEqual(
        state.body.children.filter(row => row.dataset.rowKind === 'unit'),
        [state.rows[0].row, state.rows[1].row, state.rows[2].row]
    );

    // Cancel restores original table state and removes composer
    state.forms.at(-1).cancel.click();
    assert.equal(state.table.querySelector('[data-row-composer]'), null);
    assert.equal(state.table.querySelector('[data-composer-other-group]'), null);
    assert.deepEqual(state.body.children, state.rows.map(unit => unit.row));
    assert.equal(state.rows.every(unit => !unit.row.hidden && !unit.row.classList.contains('unified-composer-other-row')), true);
});

for (const composeType of ['registration', 'short_payment']) {
    test(`scrolling into the ${composeType} composer seamlessly swaps the sticky top column header and restores the original table header on scroll back or cancel`, async () => {
        const html = `
            <html><body>
            <div data-request-composer-status hidden></div>
            <div class="unified-table-card unified-table-card--vehicles">
                <button type="button" data-vehicle-rfp-proceed>Prepare RFP</button>
                <div class="table-responsive">
                    <table id="unifiedProcessingTable" class="gls-table unified-table">
                        <thead><tr>
                            <th><input type="checkbox" data-select-all-units></th>
                            <th data-sort-field="cs_no">CS No.</th>
                            <th data-sort-field="customer">Customer</th>
                        </tr></thead>
                        <tbody>
                            <tr data-row-kind="unit" data-record-id="1">
                                <td data-unit-selection-cell><input type="checkbox" value="1" data-unit-select data-brand="HONDA" data-branch="HONDA MAKATI" data-area="NCR" data-compose-type="${composeType}"></td>
                                <td>CS-1</td>
                                <td>Customer 1</td>
                            </tr>
                            <tr data-row-kind="unit" data-record-id="2">
                                <td data-unit-selection-cell><input type="checkbox" value="2" data-unit-select data-brand="HONDA" data-branch="HONDA MAKATI" data-area="NCR" data-compose-type="${composeType}"></td>
                                <td>CS-2</td>
                                <td>Customer 2</td>
                            </tr>
                            <tr data-row-kind="unit" data-record-id="3">
                                <td data-unit-selection-cell><input type="checkbox" value="3" data-unit-select data-brand="HONDA" data-branch="HONDA MAKATI" data-area="NCR" data-compose-type="${composeType}"></td>
                                <td>CS-3</td>
                                <td>Customer 3</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            </body></html>
        `;
        const { document, window } = parseHTML(html);
        const composerMarkup = `
            <html><body>
            <form class="unified-request-composer" data-request-composer data-compose-type="${composeType}">
                <input type="hidden" name="record_ids[]" value="2">
                <div class="table-responsive">
                    <table id="composerRequestTable" class="gls-table unified-request-table lto-style-table is-resizable">
                        <thead><tr>
                            <th data-column-key="branch"><label for="composerBranch">Branch / Brand</label></th>
                            <th data-column-key="area"><label for="composerArea">Area</label></th>
                            <th data-column-key="requested-date"><label for="composerRequestedDate">Request date <span aria-hidden="true">*</span></label></th>
                            <th data-column-key="series-code"><label for="composerSeriesCode">Request Series Code <span aria-hidden="true">*</span></label></th>
                            <th data-column-key="to-department"><label for="composerToDepartment">To <span aria-hidden="true">*</span></label></th>
                            <th data-column-key="from-department"><label for="composerFromDepartment">From <span aria-hidden="true">*</span></label></th>
                            <th data-column-key="payee"><label for="composerPayee">Payee <span aria-hidden="true">*</span></label></th>
                        </tr></thead>
                        <tbody><tr>
                            <td><input id="composerBranch" value="HONDA MAKATI"></td>
                            <td><input id="composerArea" value="NCR"></td>
                            <td><input id="composerRequestedDate" value="2026-11-27"></td>
                            <td><input id="composerSeriesCode" value="HON NCR 11 001 26"></td>
                            <td><input id="composerToDepartment" value="Finance Department"></td>
                            <td><input id="composerFromDepartment" value="LTO NCR Department"></td>
                            <td><select id="composerPayee"><option value="REHISTRO PH">REHISTRO PH</option></select></td>
                        </tr></tbody>
                    </table>
                </div>
                <div class="unified-composer-footer"><a href="http://localhost/lto" data-cancel-request-composer>Cancel</a></div>
            </form>
            </body></html>
        `;

        const scroller = document.querySelector('.unified-table-card--vehicles > .table-responsive');
        const table = document.getElementById('unifiedProcessingTable');
        const mainThead = table.querySelector('thead');
        let scrollTop = 0;
        let composerScrollLeft = 0;

        Object.defineProperty(scroller, 'clientWidth', { get: () => 1000 });
        Object.defineProperty(scroller, 'scrollTop', { get: () => scrollTop, set: value => { scrollTop = value; } });
        scroller.getBoundingClientRect = () => ({ top: 100, left: 20, width: 1000, height: 500, bottom: 600, right: 1020 });
        mainThead.getBoundingClientRect = () => ({ top: 100, left: 20, width: 1000, height: 42, bottom: 142, right: 1020 });

        const context = {
            document,
            window: Object.assign(window, {
                location: { href: 'http://localhost/lto', search: '' },
                requestAnimationFrame: cb => { cb(); return 1; },
                cancelAnimationFrame: () => {},
                GLSDialog: { confirm: async () => true, alert: async () => {} },
            }),
            DOMParser: class { parseFromString(str) { return parseHTML(str).document; } },
            URL,
            URLSearchParams,
            AbortController,
            Event: window.Event,
            CustomEvent: window.CustomEvent,
            fetch: async () => ({ ok: true, text: async () => composerMarkup }),
            initializeComposer: () => {
                const dispose = () => {};
                dispose.removeUnit = () => {};
                return dispose;
            },
        };

        vm.runInNewContext(rowScript, context);

        table.querySelector('tr[data-record-id="2"] [data-unit-select]').checked = true;
        document.querySelector('[data-vehicle-rfp-proceed]').click();
        await settle();

        const composerRow = document.getElementById('unitRequestComposer');
        const composerTable = document.getElementById('composerRequestTable');
        const composerThead = composerTable.querySelector('thead');
        const composerScroller = composerTable.closest('.table-responsive');
        Object.defineProperty(composerScroller, 'scrollLeft', { get: () => composerScrollLeft, set: v => { composerScrollLeft = v; } });

        // Geometry helper relative to scroller scrollTop:
        // mainThead: 0..42 | Selected row #2: 42..142 | composerRow: 142..520 (thead at 224..266)
        const widths = [160, 110, 160, 210, 180, 190, 260];
        composerRow.getBoundingClientRect = () => ({ top: 100 + 142 - scrollTop, bottom: 100 + 520 - scrollTop, left: 20, width: 1000, height: 378 });
        composerScroller.getBoundingClientRect = () => ({ top: 100 + 224 - scrollTop, bottom: 100 + 500 - scrollTop, left: 33, width: 974, height: 276 });
        composerTable.getBoundingClientRect = () => ({ top: 100 + 224 - scrollTop, bottom: 100 + 480 - scrollTop, left: 33 - composerScrollLeft, width: 1270, height: 256 });
        composerThead.getBoundingClientRect = () => ({ top: 100 + 224 - scrollTop, bottom: 100 + 266 - scrollTop, left: 33 - composerScrollLeft, width: 1270, height: 42 });
        [...composerThead.querySelectorAll('th')].forEach((th, i) => {
            th.getBoundingClientRect = () => ({ width: widths[i], height: 42, top: 100 + 224 - scrollTop, left: 33 });
        });

        // 1. At scrollTop = 0 (viewing selected row at top): original vehicle thead is at top, sticky composer header hidden
        scroller.dispatchEvent(new window.Event('scroll'));
        assert.equal(table.classList.contains('has-composer-scroll-header'), false);
        assert.equal(table.classList.contains('is-main-thead-parked'), false);
        assert.equal(composerTable.classList.contains('is-header-docked'), false);
        const stickyHostBefore = scroller.querySelector('[data-composer-sticky-header]');
        assert.ok(!stickyHostBefore || stickyHostBefore.hidden === true);

        // 2. Mid-transition (scrollTop = 120, composerRowTop = 122 between 100 and 142): vehicle thead slides smoothly up
        scrollTop = 120;
        scroller.dispatchEvent(new window.Event('scroll'));
        assert.equal(table.classList.contains('has-composer-scroll-header'), true);
        assert.equal(table.classList.contains('is-main-thead-parked'), false);
        assert.equal(table.style.getPropertyValue('--main-thead-offset'), '-20px');

        // 3. Scrolled into RFP Registration/Short Payment columns (scrollTop = 260, composerThead top <= scroller top):
        //    main column header at the top seamlessly swaps to the 7 composer columns!
        scrollTop = 260;
        scroller.dispatchEvent(new window.Event('scroll'));
        const stickyHost = scroller.querySelector('[data-composer-sticky-header]');
        assert.ok(stickyHost, 'Sticky header host created inside scroller');
        assert.equal(stickyHost.hidden, false);
        assert.equal(stickyHost.dataset.active, 'true');
        assert.equal(table.classList.contains('is-main-thead-parked'), true);
        assert.equal(composerTable.classList.contains('is-header-docked'), true);
        const dockedColumns = [...stickyHost.querySelectorAll('.unified-composer-sticky-cell')].map(cell => cell.textContent.trim());
        assert.deepEqual(dockedColumns, [
            'Branch / Brand',
            'Area',
            'Request date *',
            'Request Series Code *',
            'To *',
            'From *',
            'Payee *',
        ]);
        assert.equal(stickyHost.querySelector('[data-composer-sticky-clip]').style.marginLeft, '13px');
        assert.equal(stickyHost.querySelector('[data-composer-sticky-clip]').style.width, '974px');

        // Horizontal scrolling of composer table stays synced with docked header
        composerScrollLeft = 145;
        composerScroller.dispatchEvent(new window.Event('scroll'));
        assert.equal(stickyHost.querySelector('[data-composer-sticky-track]').style.transform, 'translateX(-145px)');

        // Clicking a docked column header focuses its corresponding input
        let focusedPayee = false;
        document.getElementById('composerPayee').focus = () => { focusedPayee = true; };
        stickyHost.querySelector('[data-focus-target="composerPayee"]').dispatchEvent(new window.Event('click', { bubbles: true }));
        assert.equal(focusedPayee, true);

        // 4. Scrolled past composer into the bottom "Other requests available" group (scrollTop = 560, composerBottom < scrollerTop):
        //    sticky composer header hides and original vehicle thead returns to top!
        scrollTop = 560;
        scroller.dispatchEvent(new window.Event('scroll'));
        assert.equal(stickyHost.hidden, true);
        assert.equal(composerTable.classList.contains('is-header-docked'), false);
        assert.equal(table.classList.contains('has-composer-scroll-header'), false);
        assert.equal(table.classList.contains('is-main-thead-parked'), false);

        // 5. Scroll back into composer, then click Cancel -> sticky header hides & original table columns + row order fully restored!
        scrollTop = 260;
        scroller.dispatchEvent(new window.Event('scroll'));
        assert.equal(stickyHost.hidden, false);
        assert.equal(table.classList.contains('is-main-thead-parked'), true);

        composerRow.querySelector('[data-cancel-request-composer]').dispatchEvent(new window.Event('click', { bubbles: true, cancelable: true }));
        assert.equal(stickyHost.hidden, true);
        assert.equal(table.classList.contains('has-composer-scroll-header'), false);
        assert.equal(table.classList.contains('is-main-thead-parked'), false);
        assert.equal(table.style.getPropertyValue('--main-thead-offset'), '');
        assert.equal(document.getElementById('unitRequestComposer'), null);
        assert.equal(table.querySelector('[data-composer-other-group]'), null);
        assert.deepEqual([...table.querySelectorAll('tbody > tr[data-row-kind="unit"]')].map(r => r.dataset.recordId), ['1', '2', '3']);
        assert.deepEqual([...mainThead.querySelectorAll('th')].map(th => th.textContent.trim()), ['', 'CS No.', 'Customer']);
    });
}
