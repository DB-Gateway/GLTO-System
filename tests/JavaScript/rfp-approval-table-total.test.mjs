import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/rfp/create.blade.php', import.meta.url), 'utf8');
const script = view.slice(view.indexOf('<script>') + '<script>'.length, view.indexOf('</script>'));
const wordFunctions = script.slice(script.indexOf('    const numberWords ='), script.indexOf('    function shortPaymentAmountCents('));
const previewFunctions = script.slice(script.indexOf('    function shortPaymentAmountCents('), script.indexOf('    function syncPreviewFields('));
const totalFunctions = script.slice(script.indexOf('    function applyProcessingChannelFees('), script.indexOf("    master.addEventListener('change'"));
const plateRequestSelectionFunction = script.slice(script.indexOf('    function plateRequestSelectionComplete('), script.indexOf('    function refreshShortPaymentRemoveButtons('));

class MockElement {
    constructor(tag = 'div', properties = {}) {
        this.tag = tag;
        this.style = {};
        this.children = [];
        this.dataset = {};
        this.value = '';
        this.textContent = '';
        this.listeners = new Map();
        this.parentNode = null;
        this.classList = { toggle() {} };
        Object.assign(this, properties);
    }
    set innerHTML(value) {
        this._html = value;
        this.children = [];
        if (this.tag === 'tr' && value.includes('account-amount-field')) {
            this._accountNo = new MockElement('input', { className: 'rfp-account-input account-no-field' });
            this._accountDesc = new MockElement('input', { className: 'rfp-account-input account-desc-field' });
            this._accountAmount = new MockElement('input', { className: 'rfp-account-input text-right account-amount-field' });
            this._delBtn = new MockElement('button', { className: 'no-print sp-row-del-btn' });
        }
    }
    get innerHTML() { return this._html || ''; }
    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }
    remove() {
        if (!this.parentNode) return;
        this.parentNode.children = this.parentNode.children.filter(c => c !== this);
        this.parentNode = null;
    }
    replaceChildren(...nodes) {
        this.children = [...nodes];
        nodes.forEach(n => { n.parentNode = this; });
    }
    addEventListener(type, fn) {
        if (!this.listeners.has(type)) this.listeners.set(type, []);
        this.listeners.get(type).push(fn);
    }
    dispatchEvent(type) {
        (this.listeners.get(type) || []).forEach(fn => fn({ target: this }));
    }
    querySelector(selector) {
        const map = {
            '.account-no-field': this._accountNo,
            '.account-desc-field': this._accountDesc,
            '.account-amount-field': this._accountAmount,
            '.sp-row-del-btn': this._delBtn,
        };
        return map[selector] || null;
    }
}

function unit(id, baseAmount, baseConvenience, checked = true) {
    const baseLto = (Number(baseAmount) - Number(baseConvenience) - 150).toFixed(2);
    const row = new MockElement('tr');
    row.querySelectorAll = () => [];
    const box = new MockElement('input', {
        value: String(id),
        checked,
        dataset: {
            baseAmount, baseConvenience, liaisonConvenience: baseConvenience, amount: baseAmount, convenience: baseConvenience,
            baseLto, basePnp: '100.00', baseMisc: '50.00',
            lto: baseLto, pnp: '100', misc: '50', service: '150',
            cs: `CS-${id}`, customer: `Customer ${id}`, branch: 'HONDA MAKATI', model: 'CITY',
        },
    });
    box.closest = () => row;
    return box;
}

function setup({ isRegistration = true, payee = 'REHISTRO PH', fee = '60.00', shortAmounts = [], initialAccountRows = [] } = {}) {
    const elements = new Map();
    const get = id => {
        if (!elements.has(id)) elements.set(id, new MockElement(id === 'previewAccountsBody' ? 'tbody' : 'div'));
        return elements.get(id);
    };
    get('checkPayTo').value = payee;
    get('convenienceFee').value = fee;
    get('brandSelect').value = 'HONDA';
    for (const id of ['previewScheduleAdditionalTotalRow', 'previewScheduleGrandTotalRow']) {
        get(id).firstElementChild = new MockElement();
    }
    const availableBoxes = [unit(1, '1360.00', '60.00')];
    const cards = shortAmounts.map((amount, index) => {
        const fields = {
            '.sp-unit-select': { value: String(index + 1) },
            '.sp-item-name-select': { value: 'Penalty' },
            '.sp-plate-number-input': { value: '' },
            '.sp-amount-input': { value: amount },
            '.sp-desc-input': { value: 'Penalty fee' },
        };
        return { querySelector: selector => fields[selector] || null };
    });

    const document = {
        getElementById: get,
        querySelector(selector) {
            if (selector === '#previewAccountsBody .account-amount-field') {
                return get('previewAccountsBody').children.map(tr => tr._accountAmount).find(Boolean) || null;
            }
            return null;
        },
        querySelectorAll(selector) {
            if (selector === '.unit-checkbox') return availableBoxes;
            if (selector === '#shortPaymentItemsList .sp-item-card') return cards;
            if (selector === '#previewAccountsBody .account-amount-field') {
                return get('previewAccountsBody').children.map(tr => tr._accountAmount).filter(Boolean);
            }
            return [];
        },
        createElement: tag => new MockElement(tag),
    };

    const context = vm.createContext({
        document,
        boxes: availableBoxes,
        master: new MockElement('input'),
        isRegistration,
        inlinePlateRequestComposer: false,
        initialAccountRows,
        currentAreaRate: { service_fee: 150, convenience_fee: 60, lto_convenience_fee: 60, pnp_fee: 100, misc_fee: 50 },
        syncPreviewFields() {},
        cleanText: text => String(text || '').trim(),
    });
    vm.runInContext(wordFunctions + '\n' + previewFunctions + '\n' + totalFunctions + '\n' + plateRequestSelectionFunction, context);
    context.initAccountRows();
    context.recalc();

    const rows = () => get('previewAccountsBody').children;
    const setRowAmount = (index, value) => {
        const input = rows()[index]._accountAmount;
        input.value = value;
        input.dispatchEvent('input');
    };

    return { context, get, rows, setRowAmount };
}

test('registration mode reflects whatever amounts are entered in the rfp-approval-container table', () => {
    const state = setup({ isRegistration: true });

    // Initial auto-synced total: 1,150.00 (LTO) + 150.00 (Service) + 60.00 (Convenience) = 1,360.00
    assert.equal(state.rows()[0]._accountAmount.value, '1,360.00');
    assert.equal(state.get('previewTableTotal').textContent, 'P 1,360.00');
    assert.equal(state.get('previewTotalAmount').textContent, '1,360.00');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱1,360.00');

    // User adds an amount in row 2 while keeping row 1 auto-synced
    state.setRowAmount(1, '240.50');
    assert.equal(state.get('previewTableTotal').textContent, 'P 1,600.50');
    assert.equal(state.get('previewTotalAmount').textContent, '1,600.50');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱1,600.50');
    assert.equal(state.get('rfpAmountWords').textContent, 'ONE THOUSAND SIX HUNDRED AND 50/100 PESOS');

    // User edits row 1 directly and adds a 7th row
    state.setRowAmount(0, '2,000.00');
    state.context.createAccountRow();
    state.setRowAmount(6, 'P 500.25');
    assert.equal(state.get('previewTableTotal').textContent, 'P 2,740.75');
    assert.equal(state.get('previewTotalAmount').textContent, '2,740.75');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱2,740.75');

    // Removing the 7th row immediately recalculates the total
    state.rows()[6]._delBtn.dispatchEvent('click');
    assert.equal(state.get('previewTableTotal').textContent, 'P 2,240.50');
    assert.equal(state.get('previewTotalAmount').textContent, '2,240.50');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱2,240.50');

    // Re-running recalc preserves manually entered approval table totals
    state.context.recalc();
    assert.equal(state.get('previewTableTotal').textContent, 'P 2,240.50');
    assert.equal(state.get('previewTotalAmount').textContent, '2,240.50');
});

test('short payment mode reflects whatever amounts are entered in the rfp-approval-container table', () => {
    const state = setup({ isRegistration: false, payee: 'REHISTRO PH', fee: '60.00', shortAmounts: ['500.00'] });

    // Initial auto-synced total: 500.00 + 60.00 = 560.00
    assert.equal(state.rows()[0]._accountAmount.value, '560.00');
    assert.equal(state.get('previewTableTotal').textContent, 'P 560.00');
    assert.equal(state.get('previewTotalAmount').textContent, '560.00');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱560.00');

    // User edits row 1 and row 2 in the approval table
    state.setRowAmount(0, '300');
    state.setRowAmount(1, '450.75');
    assert.equal(state.get('previewTableTotal').textContent, 'P 750.75');
    assert.equal(state.get('previewTotalAmount').textContent, '750.75');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱750.75');
    assert.equal(state.get('rfpAmountWords').textContent, 'SEVEN HUNDRED FIFTY AND 75/100 PESOS');

    // Clearing both rows reflects 0.00
    state.setRowAmount(0, '');
    state.setRowAmount(1, '');
    assert.equal(state.get('previewTableTotal').textContent, 'P 0.00');
    assert.equal(state.get('previewTotalAmount').textContent, '0.00');
    assert.equal(state.get('rfpTotalAmount').textContent, '₱0.00');
    assert.equal(state.get('rfpAmountWords').textContent, 'ZERO PESOS');
});
