import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/rfp/create.blade.php', import.meta.url), 'utf8');
const script = view.slice(view.indexOf('<script>') + '<script>'.length, view.indexOf('</script>'));
const wordFunctions = script.slice(script.indexOf('    const numberWords ='), script.indexOf('    let accountRowCount ='));
const previewFunctions = script.slice(script.indexOf('    function shortPaymentAmountCents('), script.indexOf('    function syncPreviewFields('));
const totalFunctions = script.slice(script.indexOf('    function applyProcessingChannelFees('), script.indexOf("    master.addEventListener('change'"));
const plateRequestSelectionFunction = script.slice(script.indexOf('    function plateRequestSelectionComplete('), script.indexOf('    function refreshShortPaymentRemoveButtons('));

class Element {
    constructor(properties = {}) {
        Object.assign(this, { style: {}, children: [], dataset: {}, value: '', textContent: '', classList: { toggle() {} } }, properties);
    }
    set innerHTML(value) { this.html = value; this.children = []; }
    get innerHTML() { return this.html || ''; }
    appendChild(child) { this.children.push(child); }
    replaceChildren(...nodes) { this.children = [...nodes]; }
    addEventListener() {}
}

function unit(id, baseAmount, baseConvenience, checked = true) {
    const baseLto = (Number(baseAmount) - Number(baseConvenience) - 150).toFixed(2);
    const amountCell = new Element();
    const row = new Element();
    row.querySelectorAll = selector => selector === '[data-unit-fee-amount]' ? [amountCell] : [];
    const box = new Element({ value: String(id), checked, dataset: {
        baseAmount, baseConvenience, liaisonConvenience: baseConvenience, amount: baseAmount, convenience: baseConvenience,
        baseLto, basePnp: '100.00', baseMisc: '50.00',
        description: `Registration (LTO 1,000.00; Convenience ${baseConvenience}; Service 150.00)`,
        lto: baseLto, pnp: '100', misc: '50', service: '150',
        cs: `CS-${id}`, customer: `Customer ${id}`, branch: 'HONDA MAKATI', model: 'CITY',
    } });
    box.closest = () => row;
    box.amountCell = amountCell;
    return box;
}

function setup({ isRegistration = true, inlinePlateRequestComposer = false, payee = 'REHISTRO PH', fee = '12.34', shortAmounts = [], shortTypes = [], shortPlates = [] } = {}) {
    const elements = new Map();
    const get = id => {
        if (!elements.has(id)) elements.set(id, new Element());
        return elements.get(id);
    };
    get('checkPayTo').value = payee;
    get('convenienceFee').value = fee;
    get('serviceFee').value = '150.00';
    get('brandSelect').value = 'HONDA';
    for (const id of ['previewScheduleAdditionalTotalRow', 'previewScheduleGrandTotalRow']) {
        get(id).firstElementChild = new Element();
    }
    let availableBoxes = [unit(1, '1360.10', '60.00'), unit(2, '2520.20', '120.00')];
    const cardFields = shortAmounts.map((amount, index) => Object.fromEntries(Object.entries({
        '.sp-unit-select': String(index + 1), '.sp-item-name-select': shortTypes[index] || 'Fees & Penalties',
        '.sp-plate-number-input': shortPlates[index] || '', '.sp-amount-input': amount, '.sp-desc-input': '',
    }).map(([selector, value]) => [selector, { value }])));
    const cards = cardFields.map(fields => ({ querySelector: selector => fields[selector] || null }));
    const document = {
        getElementById: get,
        querySelector: () => null,
        querySelectorAll: selector => ({ '.unit-checkbox': availableBoxes, '#shortPaymentItemsList .sp-item-card': cards })[selector] || [],
        createElement: () => new Element(),
    };
    const context = vm.createContext({
        document, boxes: availableBoxes, master: new Element(), isRegistration, inlinePlateRequestComposer,
        currentAreaRate: {service_fee: 150, convenience_fee: 60, lto_convenience_fee: 60, pnp_fee: 100, misc_fee: 50},
        syncPreviewFields() {}, syncPrimaryAccountAmount() {},
        cleanText: text => String(text || '').trim(),
    });
    vm.runInContext(wordFunctions + '\n' + previewFunctions + '\n' + totalFunctions + '\n' + plateRequestSelectionFunction, context);
    const recalc = () => context.recalc();
    const setPayee = value => { get('checkPayTo').value = value; recalc(); };
    return { context, get, recalc, setPayee, cardFields, cards,
        get boxes() { return availableBoxes; },
        replaceLoadedUnits(boxes) { availableBoxes = boxes; context.refreshCheckboxes(); recalc(); },
    };
}

test('plate request columns and summaries follow entered fees when adding, clearing, removing or deselecting requests', () => {
    const state = setup({ inlinePlateRequestComposer: true });
    const table = state.get('previewVehicleScheduleTable');
    table.dataset.plateRequestColumn = 'false';
    let headNodes = [];
    const headNode = (tag, columns) => ({ tag, columns,
        remove() { headNodes = headNodes.filter(node => node !== this); },
        cloneNode() { return headNode(tag, columns); },
    });
    headNodes = [headNode('colgroup', 11), headNode('thead', 11)];
    table.querySelector = tag => headNodes.find(node => node.tag === tag);
    table.prepend = (...nodes) => headNodes.unshift(...nodes);
    for (const [id, columns] of [['previewScheduleHeadWithoutPlateRequestsRehistro', 11], ['previewScheduleHeadWithPlateRequestsRehistro', 12]]) {
        state.get(id).content = { querySelector: () => ({ children: [headNode('colgroup', columns), headNode('thead', columns)] }) };
    }
    state.boxes[0].dataset.plate = 'ABC 1234';
    const assertColumns = (columns, hasRequests) => {
        assert.equal(table.querySelector('colgroup').columns, columns);
        assert.equal(table.querySelector('thead').columns, columns);
        assert.equal(state.get('previewScheduleSubtotalPlateRequest').hidden, !hasRequests);
        for (const row of state.get('previewScheduleBody').children) {
            assert.equal((row.innerHTML.match(/<td\b/g) || []).length, columns);
        }
    };
    state.recalc();
    assertColumns(11, false);
    assert.match(state.get('previewScheduleBody').children[0].innerHTML, /Plate \/ Ending: ABC 1234/);
    const fields = Object.fromEntries(Object.entries({
        '.sp-unit-select': '2', '.sp-item-name-select': '', '.sp-plate-number-input': '', '.sp-amount-input': '', '.sp-desc-input': '',
    }).map(([selector, value]) => [selector, { value }]));
    state.cards.push({ querySelector: selector => fields[selector] });
    state.recalc();
    assertColumns(11, false);
    fields['.sp-item-name-select'].value = 'Regular Plate Request';
    fields['.sp-amount-input'].value = '123.45';
    state.recalc();
    assertColumns(12, true);
    assert.equal(state.get('previewScheduleSubtotalPlateRequest').textContent, '123.45');
    const totalWithRequest = state.get('previewTotalAmount').textContent;
    fields['.sp-amount-input'].value = '';
    state.recalc();
    assertColumns(11, false);
    fields['.sp-amount-input'].value = '123.45';
    state.recalc();
    assertColumns(12, true);
    assert.equal(state.get('previewTotalAmount').textContent, totalWithRequest);
    state.boxes[1].checked = false;
    state.recalc();
    assertColumns(11, false);
    state.boxes[1].checked = true;
    state.recalc();
    assertColumns(12, true);
    state.cards.pop();
    state.recalc();
    assertColumns(11, false);
});

test('registration preview totals multiple units with per-vehicle convenience fee and updates ruled amount words', () => {
    const state = setup();
    state.recalc();
    assert.deepEqual(state.boxes.map(box => box.dataset.convenience), ['12.34', '12.34']);
    assert.deepEqual(state.boxes.map(box => box.dataset.amount), ['1312.44', '2412.54']);
    assert.equal(state.get('rfpTotalAmount').textContent, '₱3,724.98');
    assert.equal(state.get('previewTotalAmount').textContent, '3,724.98');
    assert.equal(state.get('previewTableTotal').textContent, 'P 3,724.98');
    assert.equal(state.get('previewScheduleSubtotalConvenience').textContent, '24.68');
    assert.equal(state.get('previewScheduleSubtotalTotal').textContent, '3,724.98');
    assert.equal(state.get('rateCardConvenience').textContent, '₱24.68');
    assert.equal(state.get('rateCardTotal').textContent, '₱3,724.98');
    assert.equal(state.get('rfpAmountWords').textContent, 'THREE THOUSAND SEVEN HUNDRED TWENTY FOUR AND 98/100 PESOS');
    assert.equal(state.get('previewAmountLine1').textContent, 'THREE THOUSAND SEVEN HUNDRED TWENTY FOUR');
    assert.equal(state.get('previewAmountLine2').textContent, 'AND 98/100 PESOS');
    assert.equal(state.get('previewAmountLine3').textContent, '\u00a0');
    assert.equal(state.get('previewScheduleBody').children.length, 2);

    state.get('convenienceFee').value = '12.35';
    state.recalc();
    assert.equal(state.get('previewTotalAmount').textContent, '3,725.00');
    assert.equal(state.get('rfpAmountWords').textContent, 'THREE THOUSAND SEVEN HUNDRED TWENTY FIVE PESOS');
    assert.equal(state.get('previewAmountLine1').textContent, 'THREE THOUSAND SEVEN HUNDRED TWENTY FIVE');
    assert.equal(state.get('previewAmountLine2').textContent, 'PESOS');
    assert.equal(state.get('previewAmountLine3').textContent, '\u00a0');

    state.boxes.forEach(box => { box.checked = false; });
    state.recalc();
    assert.equal(state.get('rfpAmountWords').textContent, 'ZERO PESOS');
    assert.equal(state.get('previewAmountLine1').textContent, 'ZERO PESOS');
    assert.equal(state.get('previewAmountLine2').textContent, '\u00a0');
    assert.equal(state.get('previewAmountLine3').textContent, '\u00a0');
});

test('third-party service fee stays locked to the provider preset while Liaison keeps its per-vehicle convenience fee', () => {
    const state = setup();
    state.context.thirdPartyPayees = ['REHISTRO PH', 'ABC PH'];
    state.boxes[0].dataset.providerPresets = JSON.stringify({
        'REHISTRO PH': { lto_fee: 1150.10, service_fee: 150.00, convenience_fee: 60.00 },
        'ABC PH': { lto_fee: 1200.00, service_fee: 250.00, convenience_fee: 95.00 },
    });
    state.boxes[1].dataset.providerPresets = JSON.stringify({
        'REHISTRO PH': { lto_fee: 2250.20, service_fee: 150.00, convenience_fee: 60.00 },
        'ABC PH': { lto_fee: 2300.00, service_fee: 300.00, convenience_fee: 95.00 },
    });
    state.recalc();
    assert.deepEqual(state.boxes.map(box => box.dataset.service), ['150.00', '150.00']);
    assert.deepEqual(state.boxes.map(box => box.dataset.convenience), ['12.34', '12.34']);
    assert.deepEqual(state.boxes.map(box => box.dataset.amount), ['1312.44', '2412.54']);
    assert.equal(state.get('previewTotalAmount').textContent, '3,724.98');
    for (let index = 0; index < 3; index++) state.recalc();
    assert.equal(state.get('previewTotalAmount').textContent, '3,724.98');
    state.setPayee('ABC PH');
    assert.deepEqual(state.boxes.map(box => box.dataset.service), ['250.00', '300.00']);
    assert.deepEqual(state.boxes.map(box => box.dataset.amount), ['1462.34', '2612.34']);
    assert.equal(state.get('previewTotalAmount').textContent, '4,074.68');
    state.setPayee('AUGUSTO CEASAR CRUZ');
    assert.deepEqual(state.boxes.map(box => box.dataset.convenience), ['60.00', '120.00']);
    assert.equal(state.get('previewTotalAmount').textContent, '3,880.30');
    assert.equal(state.get('previewScheduleSubtotalConvenience').textContent, '180.00');
    assert.deepEqual(state.boxes.map(box => box.dataset.service), ['0.00', '0.00']);
    state.setPayee('REHISTRO PH');
    assert.equal(state.get('previewTotalAmount').textContent, '3,724.98');
    state.boxes[1].checked = false;
    state.recalc();
    assert.equal(state.get('previewTotalAmount').textContent, '1,312.44');
});

test('repeated payee switches preserve manual 3rd-party fees and Liaison convenience fees without accumulating', () => {
    const state = setup();
    for (let index = 0; index < 3; index++) {
        state.setPayee('REHISTRO PH');
        assert.equal(state.get('rfpTotalAmount').textContent, '₱3,724.98');
        assert.equal(state.get('previewScheduleSubtotalConvenience').textContent, '24.68');
        state.setPayee('MARIA SANTOS');
        assert.equal(state.get('rfpTotalAmount').textContent, '₱3,880.30');
        assert.equal(state.get('previewScheduleSubtotalConvenience').textContent, '180.00');
        assert.equal(state.get('convenienceFee').value, '12.34');
        assert.deepEqual(state.boxes.map(box => box.dataset.baseAmount), ['1360.10', '2520.20']);
    }
});

test('a liaison registration draft can override or restore its vehicle convenience presets in preview', () => {
    const state = setup({ inlinePlateRequestComposer: true, payee: 'AUGUSTO CEASAR CRUZ', fee: '25.50' });
    state.recalc();
    assert.deepEqual(state.boxes.map(box => box.dataset.convenience), ['25.50', '25.50']);
    assert.equal(state.get('previewTotalAmount').textContent, '3,751.30');

    state.get('convenienceFee').value = '0';
    state.recalc();
    assert.equal(state.get('previewTotalAmount').textContent, '3,700.30');

    state.get('convenienceFee').value = '';
    state.recalc();
    assert.deepEqual(state.boxes.map(box => box.dataset.convenience), ['60.00', '120.00']);
    assert.equal(state.get('previewTotalAmount').textContent, '3,880.30');
});

test('newly loaded AJAX unit rows recalculate from their own base fees and accept a zero convenience fee', () => {
    const state = setup();
    state.recalc();
    const loaded = [unit(3, '1650.75', '50.00'), unit(4, '800.00', '25.00', false)];
    state.replaceLoadedUnits(loaded);
    assert.equal(state.get('rfpTotalAmount').textContent, '₱1,613.09');
    assert.equal(state.get('rfpSelectedCount').textContent, 1);
    assert.deepEqual(loaded.map(box => box.dataset.amount), ['1613.09', '787.34']);
    assert.equal(loaded[0].amountCell.textContent, '₱1,613.09');
    state.get('convenienceFee').value = '0.00';
    state.recalc();
    assert.equal(state.get('rfpTotalAmount').textContent, '₱1,600.75');
    assert.equal(state.get('previewScheduleSubtotalConvenience').textContent, '0.00');
    assert.equal(state.get('previewScheduleSubtotalTotal').textContent, '1,600.75');
    assert.equal(state.get('previewTotalAmount').textContent, '1,600.75');
    assert.equal(state.get('createRfpButton').disabled, false);
});

test('short payment voucher and schedule totals add the request fee once to manual item amounts', () => {
    const state = setup({ isRegistration: false, shortAmounts: ['0.10', '0.20'] });
    state.recalc();
    assert.equal(state.get('rfpTotalAmount').textContent, '₱12.64');
    assert.equal(state.get('previewTotalAmount').textContent, '12.64');
    assert.equal(state.get('previewTableTotal').textContent, 'P 12.64');
    assert.equal(state.get('previewScheduleSubtotalTotal').textContent, '12.64');
    assert.equal(state.get('previewScheduleBody').children.length, 2);
    state.setPayee('Other Processor');
    assert.equal(state.get('previewScheduleSubtotalTotal').textContent, '0.30');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱0.30');
});

test('registration additional fees add to their own vehicle and request totals once across payee switches', () => {
    const state = setup({ shortAmounts: ['0.10', '0.20'] });
    state.recalc();
    assert.equal(state.get('rfpTotalAmount').textContent, '₱3,725.28');
    assert.equal(state.get('previewScheduleSubtotalTotal').textContent, '3,724.98');
    assert.equal(state.get('previewScheduleGrandTotal').textContent, '3,725.28');
    assert.equal(state.get('rateCardTotal').textContent, '₱3,725.28');
    assert.equal(state.get('previewAdditionalFeesTotal').textContent, '0.30');
    const feeRows = state.get('previewAdditionalFeesBody').children.slice(2);
    assert.equal(feeRows.length, 2);
    assert.equal(feeRows[0].children.length, 7);
    assert.equal(state.get('rateCardPenalties').textContent, '₱0.30');
    assert.equal(state.get('rateCardPlateEnding').textContent, '₱0.00');
    assert.match(state.get('previewScheduleBody').children[0].innerHTML, /1,312\.44/);
    assert.match(state.get('previewScheduleBody').children[1].innerHTML, /2,412\.54/);
    assert.equal(feeRows[0].children.at(-1).textContent, '0.10');
    assert.equal(feeRows[1].children.at(-1).textContent, '0.20');
    state.setPayee('MARIA SANTOS');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱3,880.60');
    state.setPayee('REHISTRO PH');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱3,725.28');
});

test('editing a plate fee syncs the vehicle preview and fee breakdown, then restores the saved plate on a type change', () => {
    const state = setup({ shortAmounts: ['50.25', '25.10'], shortTypes: ['Plate Ending', 'Fees & Penalties'], shortPlates: ['ABC 1234'] });
    state.boxes[0].dataset.plate = 'OLD 9997';
    state.recalc();
    assert.match(state.get('previewScheduleBody').children[0].innerHTML, /Plate \/ Ending: ABC 1234/);
    assert.equal(state.get('rateCardPlateEnding').textContent, '₱50.25');
    assert.equal(state.get('rateCardPenalties').textContent, '₱25.10');
    assert.equal(state.get('previewTotalAmount').textContent, '3,800.33');
    state.cardFields[0]['.sp-plate-number-input'].value = 'XYZ 5678';
    state.recalc();
    assert.match(state.get('previewScheduleBody').children[0].innerHTML, /Plate \/ Ending: XYZ 5678/);
    state.cardFields[0]['.sp-item-name-select'].value = 'Fees & Penalties';
    state.recalc();
    assert.match(state.get('previewScheduleBody').children[0].innerHTML, /Plate \/ Ending: OLD 9997/);
    assert.equal(state.get('rateCardPlateEnding').textContent, '₱0.00');
    assert.equal(state.get('rateCardPenalties').textContent, '₱75.35');
    assert.equal(state.get('previewTotalAmount').textContent, '3,800.33');
});
