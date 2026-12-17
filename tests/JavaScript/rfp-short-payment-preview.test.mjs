import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/rfp/create.blade.php', import.meta.url), 'utf8');
const script = view.slice(view.indexOf('<script>') + '<script>'.length, view.indexOf('</script>'));

test('RFP composer script is valid JavaScript after Blade expressions are rendered', () => {
    assert.doesNotThrow(() => new vm.Script(script.replace(/\{\{[\s\S]*?\}\}/g, 'null')));
});

test('short payment preview displays entered MVUC and penalty particulars with manual amounts', () => {
    const elements = new Map();
    const element = () => ({ style: {}, children: [], appendChild(child) { this.children.push(child); } });
    for (const id of ['previewPage2', 'previewScheduleBody', 'previewScheduleSubtotalTotal']) {
        elements.set(id, element());
    }
    const cards = [
        { unit: '14', type: 'MVUC Fees', amount: '1250.50', particulars: '<quoted & safe>' },
        { unit: '15', type: 'Penalty Fees', amount: '789.25', particulars: 'Late payment fees' },
    ].map(row => ({
        querySelector(selector) {
            return { value: row[({ '.sp-unit-select': 'unit', '.sp-item-name-select': 'type', '.sp-plate-number-input': 'plate', '.sp-amount-input': 'amount', '.sp-desc-input': 'particulars' })[selector]] };
        },
    }));
    const document = {
        getElementById(id) { return elements.get(id); },
        querySelectorAll(selector) { return selector === '#shortPaymentItemsList .sp-item-card' ? cards : []; },
        createElement() { return element(); },
    };
    const boxes = [
        { value: '14', dataset: { cs: 'CS-14', customer: 'Customer A', amount: '99999.00' } },
        { value: '15', dataset: { cs: 'CS-15', customer: 'Customer B', amount: '99999.00' } },
    ];
    const previewCode = script.slice(script.indexOf('    function shortPaymentAmountCents('), script.indexOf('    function syncPreviewFields('));
    vm.runInNewContext(previewCode + '\nrenderVehicleSchedule(boxes);', {
        document, boxes, isRegistration: false, requestConvenienceFeeCents: () => 0,
    });

    const rows = elements.get('previewScheduleBody').children.map(row => row.children.map(cell => cell.textContent));
    assert.deepEqual(rows[0], [1, 'CS-14', 'Customer A', 'MVUC Fees', '<quoted & safe>', '1,250.50']);
    assert.deepEqual(rows[1], [2, 'CS-15', 'Customer B', 'Penalty Fees', 'Late payment fees', '789.25']);
    assert.equal(elements.get('previewScheduleSubtotalTotal').textContent, '2,039.75');
});

test('short payment totals reject partial, negative and over-limit amounts', () => {
    const amountCode = script.slice(script.indexOf('    function shortPaymentAmountCents('), script.indexOf('    function renderVehicleSchedule('));
    const context = vm.createContext({});
    vm.runInContext(amountCode, context);
    assert.equal(context.shortPaymentAmountCents('0.01'), 1);
    assert.equal(context.shortPaymentAmountCents('99999999.99'), 9999999999);
    for (const value of ['', 'abc', '25abc', '-10', '0', '2.555', '100000000.00']) {
        assert.equal(context.shortPaymentAmountCents(value), 0, value);
    }
});

test('registration preview accepts zero or some plate requests while rejecting duplicate or unselected assignments', () => {
    const boxes = [{ value: '1', checked: true }, { value: '2', checked: true }];
    let cards = [];
    const document = { querySelectorAll: () => cards };
    const code = script.slice(script.indexOf('    function plateRequestSelectionComplete('), script.indexOf('    function refreshShortPaymentRemoveButtons('));
    const context = vm.createContext({ boxes, document, inlinePlateRequestComposer: true });
    vm.runInContext(code, context);
    const card = unit => ({ querySelector: () => ({ value: unit }) });
    assert.equal(context.plateRequestSelectionComplete(), true);
    cards = [card('2')];
    assert.equal(context.plateRequestSelectionComplete(), true);
    cards = [card('2'), card('2')];
    assert.equal(context.plateRequestSelectionComplete(), false);
    cards = [card('3')];
    assert.equal(context.plateRequestSelectionComplete(), false);
    cards = [card('')];
    assert.equal(context.plateRequestSelectionComplete(), false);
});

test('registration preview retains plate request charges without a plate number and shows no ending digit', () => {
    const fields = { '.sp-unit-select': '1', '.sp-item-name-select': 'Regular Plate Request', '.sp-plate-number-input': '', '.sp-amount-input': '123.45' };
    const card = { querySelector: selector => ({ value: fields[selector] }) };
    const document = { querySelectorAll: () => [card] };
    const code = script.slice(script.indexOf('    function shortPaymentAmountCents('), script.indexOf('    function renderAdditionalFees('));
    const context = vm.createContext({ document });
    vm.runInContext(code, context);
    assert.equal(context.registrationPlateRequestCents('1'), 12345);
    assert.equal(context.registrationPlateRequestLabel('1'), 'Regular Plate Request: ');
    fields['.sp-plate-number-input'] = '0';
    assert.equal(context.registrationPlateRequestLabel('1'), 'Regular Plate Request: Plate Ending Number is: 0');
    assert.equal(context.registrationPlateFor({ value: '1', dataset: {} }), 'Ending 0');
    fields['.sp-plate-number-input'] = 'ABC 1234';
    assert.equal(context.registrationPlateRequestLabel('1'), 'Regular Plate Request: ABC 1234 · Plate Ending Number is: 4');
});

test('registration preview includes Balance Plate and Penalty in the Other Request column and label', () => {
    const cards = [
        { '.sp-unit-select': '1', '.sp-item-name-select': 'Balance Plate', '.sp-desc-input': 'Remaining plate balance', '.sp-plate-number-input': '', '.sp-amount-input': '1500.50' },
        { '.sp-unit-select': '2', '.sp-item-name-select': 'Penalty', '.sp-desc-input': 'Late renewal fee', '.sp-plate-number-input': '', '.sp-amount-input': '750.25' },
    ].map(fields => ({ querySelector: selector => ({ value: fields[selector] ?? '' }) }));
    const document = { querySelectorAll: () => cards };
    const code = script.slice(script.indexOf('    function shortPaymentAmountCents('), script.indexOf('    function renderAdditionalFees('));
    const context = vm.createContext({ document });
    vm.runInContext(code, context);
    assert.equal(context.registrationPlateRequestCents('1'), 150050);
    assert.equal(context.registrationPlateRequestLabel('1'), 'Balance Plate: Remaining plate balance');
    assert.equal(context.registrationPlateRequestCents('2'), 75025);
    assert.equal(context.registrationPlateRequestLabel('2'), 'Penalty: Late renewal fee');
});
