import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/lto-request-composer.js', import.meta.url), 'utf8');
const script = source.slice(0, source.indexOf("    const card = document.querySelector(")) + '\n    globalThis.composer = initializeComposer(form, onRemoveUnit, beforeRemoveUnit);\n})();';

class Control extends EventTarget {
    constructor(properties = {}) {
        super();
        Object.assign(this, { dataset: {}, attributes: {}, value: '', disabled: false, hidden: false, name: '', ...properties });
    }
    querySelector(selector) { return this.selectors?.[selector] || null; }
    querySelectorAll(selector) { return this.allSelectors?.[selector]?.filter(element => !element.removed) || []; }
    setAttribute(name, value) { this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
    setCustomValidity(message) { this.validationMessage = message; }
    checkValidity() {
        return this.disabled || this.parentRow?.removed || (!this.validationMessage
            && (!this.required || this.value !== '') && this.validity?.valid !== false);
    }
    remove() { this.removed = true; }
    focus() { this.focused = true; }
    click() {
        const event = new Event('click', { cancelable: true });
        if (!this.disabled) this.dispatchEvent(event);
        return event;
    }
}

function setup({ beforeRemoveUnit = () => true, onRemoveUnit = () => {}, count = 2, valid = true, shortPayments = null, registrationFees = null, inlineFees = false, selectedPayee = 'REHISTRO PH', convenienceFee = '0', serviceFeeValue = '0.00', unitDatasets = [], feePresets = null, modelErrorIds = null, storage = new Map(), resume = '', fetch = async () => ({ ok: true, json: async () => ({ request_series_code: 'HON NCR 11 002 26' }) }) } = {}) {
    const date = new Control({ name: 'requested_date', value: '2026-10-21', validity: { valid: true } });
    const series = new Control({ name: 'request_series_code', value: 'HON NCR 10 001 26', dataset: { suggestedSeries: 'HON NCR 10 001 26' } });
    const hint = new Control();
    const suggestion = new Control();
    const to = new Control({ name: 'to_department', value: 'Finance Department' });
    const from = new Control({ name: 'from_department', value: 'LTO NCR Department' });
    const payee = new Control({ name: 'check_pay_to', value: selectedPayee });
    const otherPayee = new Control();
    const otherName = new Control({ name: 'liaison_officer_other', disabled: true });
    const feeField = new Control();
    const fee = new Control({ name: 'convenience_fee', value: convenienceFee, dataset: {
        followsLiaisonPreset: String(selectedPayee === ''),
    } });
    const preview = new Control({ disabled: true });
    const status = new Control();
    const empty = new Control({ hidden: true });
    const branch = new Control();
    const branchInput = new Control({ name: 'branch' });
    const rows = Array.from({ length: count }, (_, index) => new Control({
        dataset: { recordId: String(index + 1), branch: `HONDA BRANCH ${index + 1}`, ...(unitDatasets[index] || {}) },
        selectors: {
            '[data-remove-composer-unit]': new Control(),
            '[data-edit-composer-unit]': new Control({ href: `http://localhost/lto/${index + 1}/edit` }),
        },
    }));
    const inputs = rows.map(row => new Control({ name: 'record_ids[]', value: row.dataset.recordId }));
    const shortTotal = new Control();
    const shortRows = shortPayments ? rows.map((unit, index) => {
        const values = shortPayments[index] || {};
        const row = new Control({ dataset: { recordId: unit.dataset.recordId } });
        row.type = new Control({ name: `short_payments[${unit.dataset.recordId}][item_name]`, value: values.type || '', required: true, parentRow: row });
        row.plate = new Control({ name: `short_payments[${unit.dataset.recordId}][plate_number]`, value: values.plate || '', parentRow: row });
        row.amount = new Control({ name: `short_payments[${unit.dataset.recordId}][amount]`, value: values.amount || '', required: true, parentRow: row });
        row.plateField = new Control();
        row.noPlate = new Control();
        row.selectors = {
            '[data-composer-short-type]': row.type, '[data-composer-plate-number]': row.plate,
            '[data-composer-plate-field]': row.plateField, '[data-composer-no-plate]': row.noPlate,
            '[data-composer-short-amount]': row.amount,
        };
        return row;
    }) : (registrationFees || []).map((values, index) => {
        const row = new Control({ dataset: { recordId: values.unit || '1' } });
        row.unit = new Control({ value: values.unit || '1', name: `short_payments[${index}][lto_record_id]`, required: true, parentRow: row,
            options: [{ value: '' }, ...rows.map(unit => ({ value: unit.dataset.recordId }))] });
        row.type = new Control({ value: values.type || 'Regular Plate Request', name: `short_payments[${index}][item_name]`, required: true, parentRow: row });
        row.plate = new Control({ value: values.plate || '', name: `short_payments[${index}][plate_number]`, parentRow: row });
        row.specificText = new Control({ value: values.details || '', name: `short_payments[${index}][item_description]`, parentRow: row });
        row.plateField = new Control();
        row.specificTextField = new Control();
        row.amount = new Control({ value: values.amount || '100', name: `short_payments[${index}][amount]`, required: true, parentRow: row });
        row.ending = new Control();
        row.removeButton = new Control();
        row.selectors = {
            '[data-composer-fee-unit]': row.unit, '[data-composer-short-type]': row.type,
            '[data-composer-plate-request-type]': row.type, '[data-composer-plate-number]': row.plate,
            '[data-composer-specific-text]': row.specificText, '[data-composer-specific-text-field]': row.specificTextField,
            '[data-composer-short-amount]': row.amount, '[data-composer-plate-field]': row.plateField,
            '[data-composer-plate-hint]': row.ending, '[data-remove-composer-fee]': row.removeButton,
        };
        row.allSelectors = { '[data-composer-shared-field]': [row.unit, row.type, row.plate, row.specificText, row.amount] };
        return row;
    });
    const presetRows = feePresets ? rows.map(row => {
        const presetRow = new Control({ dataset: { registrationFeeRow: row.dataset.recordId, inHousePreset: JSON.stringify({ lto_fee: 8000, pnp_fee: 200, misc_fee: 150, pnp_sop: 0, lto_sop: 0 }), providerPresets: JSON.stringify(feePresets) } });
        presetRow.fields = [].map(field => {
            const td = new Control();
            const input = new Control({ dataset: { registrationFeeInput: field }, name: 'registration_fees[' + row.dataset.recordId + '][' + field + ']', value: field === 'lto_fee' ? '8000' : '0' });
            input.closest = () => td;
            return input;
        });
        presetRow.allSelectors = { '[data-registration-fee-input]': presetRow.fields };
        return presetRow;
    }) : [];
    const presetInputs = presetRows.flatMap(row => row.fields);
    const sharedFields = [date, series, to, from, payee, otherName, fee];
    sharedFields.push(...presetInputs);
    sharedFields.push(...shortRows.flatMap(row => [row.type, row.plate, row.specificText, row.amount].filter(Boolean)));
    if (registrationFees) sharedFields.push(...shortRows.map(row => row.unit));
    const feeHead = new Control();
    const additionalTotalCell = new Control();
    const modelErrorItems = (modelErrorIds || []).map(id => new Control({ dataset: { recordId: String(id) }, hidden: false }));
    const modelErrorsBanner = modelErrorIds ? new Control({
        hidden: false,
        allSelectors: { '[data-record-id]': modelErrorItems },
    }) : null;
    const form = new Control({
        dataset: { seriesUrl: '/rfp/series', brand: 'HONDA', area: 'NCR', composeType: shortPayments ? 'short_payment' : 'registration', defaultServiceFee: serviceFeeValue, userId: '123', composerResume: resume },
        selectors: {
            '[data-registration-fee-row]': presetRows[0] || null,
            '#composerRequestedDate': date, '#composerSeriesCode': series, '#composerSeriesHint': hint,
            '[data-use-suggested-series]': suggestion, '#composerPayee': payee,
            '[data-other-payee]': otherPayee, '#composerOtherPayee': otherName,
            '[data-composer-convenience-fee]': feeField, '#composerConvenienceFee': fee,
            '[data-preview-request]': preview, '[data-composer-selection-status]': status,
            '[data-composer-model-errors]': modelErrorsBanner,
            '[data-composer-empty-row]': empty, '[name="branch"]': branchInput, '#composerBranch': branch,
            '[data-composer-short-total]': shortTotal,
            '[data-composer-fee-list]': registrationFees ? new Control({ replaceChildren() {} }) : null,
            '[data-composer-fee-template]': registrationFees ? { innerHTML: '' } : null,
            '[data-composer-fee-head]': registrationFees ? feeHead : null,
            '[data-composer-additional-total-cell]': registrationFees ? additionalTotalCell : null,
        },
        allSelectors: {
            '[data-registration-fee-row]': presetRows,
            '[data-registration-fee-input]': presetInputs,
            '[data-registration-fee-input="service_fee"]': presetInputs.filter(input => input.dataset.registrationFeeInput === 'service_fee'),
            '[data-composer-unit-row]': rows, '[data-composer-shared-field]': sharedFields,
            'input[name="record_ids[]"]': inputs,
            '[data-composer-short-payment]': shortRows,
        },
    });
    for (const row of presetRows) form.selectors['[data-registration-fee-row="' + row.dataset.registrationFeeRow + '"]'] = row;
    if (inlineFees) {
        const selectors = {};
        for (const key of ['[data-composer-fee-list]', '[data-composer-fee-template]', '[data-composer-fee-head]', '[data-composer-additional-total-cell]', '[data-composer-short-total]', '[data-preview-request]', '[data-composer-selection-status]']) {
            selectors[key] = form.selectors[key];
            delete form.selectors[key];
        }
        const feeFields = shortRows.flatMap(row => [row.unit, row.type, row.plate, row.amount].filter(Boolean));
        form.allSelectors['[data-composer-shared-field]'] = sharedFields.filter(field => !feeFields.includes(field));
        form.allSelectors['[data-composer-short-payment]'] = [];
        form.composerFeesRow = new Control({ selectors, allSelectors: {
            '[data-composer-shared-field]': feeFields, '[data-composer-short-payment]': shortRows,
        } });
    }
    form.valid = valid;
    form.checkValidity = () => form.valid && sharedFields.every(field => field.checkValidity());
    form.reportValidity = form.checkValidity;
    const document = new EventTarget();
    document.querySelectorAll = selector => selector === '[data-request-composer]' ? [form] : [];
    document.querySelector = () => null;
    document.createElement = () => { throw new Error('Plate rows must be added by the user.'); };
    const context = { form, onRemoveUnit, beforeRemoveUnit,
        document, window: {
            addEventListener() {}, location: { href: 'http://localhost/lto' }, crypto: { randomUUID: () => 'context-token' },
            sessionStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) },
        }, URL, AbortController, fetch,
    };
    vm.runInNewContext(script, context);
    const remove = index => rows[index].querySelector('[data-remove-composer-unit]').click();
    const submit = () => {
        const event = new Event('submit', { cancelable: true });
        form.dispatchEvent(event);
        return event;
    };
    const edit = (field, value, event = 'input') => {
        field.value = value;
        field.dispatchEvent(new Event(event));
    };
    return { presetRows, presetInputs, rows, inputs, shortRows, shortTotal, form, date, series, hint, suggestion, to, from, payee, otherName, otherPayee, feeField, fee, preview, status, modelErrorsBanner, modelErrorItems, composer: context.composer, empty, branch, remove, submit, edit, storage, feeHead, additionalTotalCell };
}

test('registration can proceed without any plate request rows', () => {
    const state = setup({ registrationFees: [] });
    assert.equal(state.preview.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);
    assert.equal(state.shortRows.length, 0);
});

test('plate request headers and additional totals follow the presence of fees', () => {
    const empty = setup({ registrationFees: [] });
    assert.equal(empty.feeHead.hidden, true);
    assert.equal(empty.additionalTotalCell.hidden, true);

    const state = setup({ registrationFees: [{ unit: '1', amount: '100' }] });
    assert.equal(state.feeHead.hidden, false);
    assert.equal(state.additionalTotalCell.hidden, false);
    state.shortRows[0].removeButton.click();
    assert.equal(state.feeHead.hidden, true);
    assert.equal(state.additionalTotalCell.hidden, true);
});

test('fees in a sibling Vehicle records row still validate, recalculate and submit with the request form', () => {
    const state = setup({ inlineFees: true, registrationFees: [{ unit: '1', amount: '100' }], selectedPayee: 'Gateway Liason' });
    assert.equal(state.preview.disabled, false);
    assert.equal(state.shortTotal.textContent, '₱100.00');
    state.edit(state.shortRows[0].amount, '250.50');
    assert.equal(state.shortTotal.textContent, '₱250.50');
    state.edit(state.shortRows[0].amount, 'invalid');
    assert.equal(state.preview.disabled, true);
    assert.equal(state.submit().defaultPrevented, true);
    state.edit(state.shortRows[0].amount, '250.50');
    assert.equal(state.submit().defaultPrevented, false);
    state.shortRows[0].removeButton.click();
    assert.equal(state.shortTotal.textContent, '₱0.00');
    assert.equal(state.preview.disabled, false);
});

test('regular plate requests accept only one ending digit and remain optional', () => {
    const state = setup({ count: 2, registrationFees: [{ unit: '2', amount: '123.45' }] });
    const row = state.shortRows[0];
    assert.equal(state.preview.disabled, false);
    assert.equal(state.shortTotal.textContent, '₱123.45');
    assert.equal(row.plate.required, false);
    assert.equal(row.plate.validationMessage, '');
    assert.equal(row.plate.maxLength, 1);
    assert.equal(row.plate.inputMode, 'numeric');
    assert.equal(row.plate.attributes.pattern, '[0-9]');
    assert.equal(row.removeButton.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);

    for (const value of ['INVALID', '12', '1.5', '-1', 'ABC 1234']) {
        state.edit(row.plate, value);
        assert.equal(state.preview.disabled, true, value);
    }
    for (const value of ['0', '4', '9']) {
        state.edit(row.plate, value);
        assert.equal(state.preview.disabled, false, value);
        assert.equal(state.submit().defaultPrevented, false);
    }
    state.edit(row.plate, '');
    assert.equal(state.preview.disabled, false);
    row.removeButton.click();
    assert.equal(row.removed, true);
    assert.equal(state.shortTotal.textContent, '₱0.00');
    assert.equal(state.preview.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);
});

test('special plate requests accept optional free-text plate details', () => {
    const state = setup({ registrationFees: [{ type: 'Special Plate Request' }] });
    const row = state.shortRows[0];
    assert.equal(state.preview.disabled, false);
    assert.equal(row.plate.maxLength, 255);
    assert.equal(row.plate.inputMode, 'text');
    assert.equal(row.plate.attributes.pattern, undefined);
    assert.equal(row.plate.attributes['aria-label'], 'Details');
    for (const details of ['A', 'ABCDE', 'CUSTOM', 'ABC123', 'ABCDEFG', 'ABC 1234', 'A'.repeat(255)]) {
        state.edit(row.plate, details);
        assert.equal(state.preview.disabled, false);
        assert.equal(state.submit().defaultPrevented, false);
    }
    state.edit(row.plate, '');
    assert.equal(state.preview.disabled, false);
});

test('switching plate types resets the requested value and changes the input constraints', () => {
    const state = setup({ registrationFees: [{ plate: '0' }] });
    const row = state.shortRows[0];
    state.edit(row.type, 'Special Plate Request', 'change');
    assert.equal(row.plate.value, '');
    assert.equal(row.plate.maxLength, 255);
    assert.equal(row.plate.attributes.pattern, undefined);
    assert.equal(row.plate.inputMode, 'text');
    state.edit(row.plate, 'CUSTOM');
    assert.equal(state.preview.disabled, false);
    state.edit(row.type, 'Regular Plate Request', 'change');
    assert.equal(row.plate.value, '');
    assert.equal(row.plate.maxLength, 1);
    assert.equal(row.plate.attributes.pattern, '[0-9]');
    assert.equal(row.plate.inputMode, 'numeric');
    assert.equal(state.preview.disabled, false);
});

test('Balance Plate and Penalty use free-text details textbox with amount and hide plate input', () => {
    for (const type of ['Balance Plate', 'Penalty']) {
        const state = setup({ registrationFees: [{ type, amount: '350.00' }] });
        const row = state.shortRows[0];
        assert.equal(row.plateField.hidden, true);
        assert.equal(row.plate.disabled, true);
        assert.equal(row.specificTextField.hidden, false);
        assert.equal(row.specificText.disabled, false);
        assert.equal(row.specificText.maxLength, 255);
        assert.equal(row.specificText.attributes['aria-label'], 'Details');
        state.edit(row.specificText, `${type} note 123`);
        assert.equal(state.shortTotal.textContent, '₱350.00');
        assert.equal(state.preview.disabled, false);
        assert.equal(state.submit().defaultPrevented, false);
    }
});

test('liaison convenience replaces each vehicle preset and service uses the configured third-party preset only', () => {
    const state = setup({ count: 2, registrationFees: [], convenienceFee: '', serviceFeeValue: '123.45', selectedPayee: 'AUGUSTO CEASAR CRUZ', unitDatasets: [
        { ltoAmount: '1000', serviceAmount: '123.45', registrationAmount: '1060', liaisonConvenienceFee: '60' },
        { ltoAmount: '2000', serviceAmount: '123.45', registrationAmount: '2120', liaisonConvenienceFee: '120' },
    ] });
    assert.equal(state.shortTotal.textContent, '₱3,180.00');
    assert.equal(state.fee.disabled, false);
    assert.equal(state.fee.required, false);
    assert.equal(state.feeField.hidden, false);
    state.edit(state.fee, '12.34');
    assert.equal(state.shortTotal.textContent, '₱3,024.68');
    state.edit(state.fee, '0');
    assert.equal(state.shortTotal.textContent, '₱3,000.00');
    state.edit(state.fee, '');
    assert.equal(state.shortTotal.textContent, '₱3,180.00');
    assert.equal(state.submit().defaultPrevented, false);
    state.edit(state.payee, 'REHISTRO PH', 'change');
    assert.equal(state.fee.disabled, false);
    assert.equal(state.feeField.hidden, false);
    assert.equal(state.shortTotal.textContent, '₱3,366.90');
    state.edit(state.payee, 'AUGUSTO CEASAR CRUZ', 'change');
    assert.equal(state.shortTotal.textContent, '₱3,180.00');
    state.edit(state.payee, 'REHISTRO PH', 'change');
    state.remove(0);
    assert.equal(state.shortTotal.textContent, '₱2,183.45');
    state.edit(state.fee, '0');
    assert.equal(state.shortTotal.textContent, '₱2,123.45');
});

test('liaison convenience prefills the common Fees preset and keeps manual edits after resuming', () => {
    const zeroPreset = { registrationAmount: '1000', liaisonConvenienceFee: '0' };
    const otherPreset = { registrationAmount: '2054.25', liaisonConvenienceFee: '54.25' };
    const state = setup({ selectedPayee: '', registrationFees: [], unitDatasets: [zeroPreset, otherPreset] });
    state.edit(state.payee, 'AUGUSTO CEASAR CRUZ', 'change');
    assert.equal(state.fee.value, '');
    assert.equal(state.shortTotal.textContent, '₱3,054.25');

    state.remove(1);
    assert.equal(state.fee.value, '0.00');
    const link = state.rows[0].querySelector('[data-edit-composer-unit]');
    link.click();
    const resumed = setup({ count: 1, selectedPayee: '', registrationFees: [], unitDatasets: [otherPreset], storage: state.storage, resume: 'context-token' });
    assert.equal(resumed.fee.value, '54.25');

    resumed.edit(resumed.fee, '12.75');
    resumed.rows[0].querySelector('[data-edit-composer-unit]').click();
    const edited = setup({ count: 1, selectedPayee: '', registrationFees: [], unitDatasets: [zeroPreset], storage: state.storage, resume: 'context-token' });
    assert.equal(edited.fee.value, '12.75');
});

test('convenience fee accepts zero and only the active payee can block registration', () => {
    const state = setup({ selectedPayee: 'REHISTRO PH', convenienceFee: '0' });
    assert.equal(state.preview.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);
    state.edit(state.fee, 'invalid');
    assert.equal(state.preview.disabled, true);
    state.edit(state.payee, 'AUGUSTO CEASAR CRUZ', 'change');
    assert.equal(state.fee.disabled, false);
    assert.equal(state.fee.validationMessage, '');
    assert.equal(state.preview.disabled, false);
    state.edit(state.fee, '-1');
    assert.equal(state.preview.disabled, true);
    state.edit(state.fee, '0');
    assert.equal(state.submit().defaultPrevented, false);
    state.edit(state.payee, '  Rehistro PH  ', 'change');
    state.edit(state.fee, '');
    assert.equal(state.preview.disabled, true);
    state.edit(state.fee, '0');
    assert.equal(state.preview.disabled, false);
});

const settle = () => new Promise(resolve => setImmediate(resolve));

test('minus removes only the selected row and submitted ID, updates branches and edit links', () => {
    const state = setup({ count: 3 });
    state.remove(1);
    assert.equal(state.rows[1].removed, true);
    assert.deepEqual(state.inputs.filter(input => !input.removed).map(input => input.value), ['1', '3']);
    assert.equal(state.branch.value, 'HONDA BRANCH 1, HONDA BRANCH 3');
    const url = new URL(state.rows[0].querySelector('[data-edit-composer-unit]').href);
    assert.deepEqual(url.searchParams.getAll('record_ids[]'), ['1', '3']);
    assert.equal(state.preview.disabled, false);
    state.remove(0);
    state.remove(2);
    assert.equal(state.empty.hidden, false);
    assert.equal(state.preview.disabled, true);
    assert.equal(state.submit().defaultPrevented, true);
});

test('edit carries remaining IDs and restores entered request details on return', () => {
    const state = setup();
    state.remove(1);
    state.edit(state.to, 'Treasury Department');
    state.edit(state.series, 'HON NCR 10 099 26');
    state.edit(state.payee, 'Others', 'change');
    state.edit(state.otherName, 'Maria Santos');
    const link = state.rows[0].querySelector('[data-edit-composer-unit]');
    assert.equal(link.click().defaultPrevented, false);
    const url = new URL(link.href);
    assert.equal(url.pathname, '/lto/1/edit');
    assert.equal(url.searchParams.get('compose_type'), 'registration');
    assert.deepEqual(url.searchParams.getAll('record_ids[]'), ['1']);
    assert.equal(url.searchParams.get('composer_resume'), 'context-token');
    const returned = setup({ count: 1, storage: state.storage, resume: 'context-token' });
    assert.equal(returned.to.value, 'Treasury Department');
    assert.equal(returned.series.value, 'HON NCR 10 099 26');
    assert.equal(returned.otherName.value, 'Maria Santos');
    assert.equal(returned.otherName.required, true);
    assert.equal(returned.otherName.disabled, false);
    assert.equal(returned.preview.disabled, false);
    assert.equal(returned.storage.size, 0);
});

test('invalid request details block preview and expired browser state is discarded', () => {
    const state = setup({ valid: false });
    assert.equal(state.preview.disabled, true);
    assert.equal(state.submit().defaultPrevented, true);
    state.form.valid = true;
    state.edit(state.to, 'Finance');
    assert.equal(state.preview.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);
    const storage = new Map([['gls:rfp-composer:123:expired', JSON.stringify({
        brand: 'HONDA', area: 'NCR', type: 'registration', createdAt: Date.now() - 31 * 60 * 1000, values: { to_department: 'Expired details' },
    })]]);
    const returned = setup({ storage, resume: 'expired' });
    assert.equal(returned.to.value, 'Finance Department');
    assert.equal(storage.size, 0);
});

test('a request started before the GLS rename restores its legacy composer details', () => {
    const storage = new Map([['glps:rfp-composer:123:legacy', JSON.stringify({
        brand: 'HONDA', area: 'NCR', type: 'registration', createdAt: Date.now(),
        values: { to_department: 'Legacy Treasury Department' },
    })]]);
    const returned = setup({ storage, resume: 'legacy' });
    assert.equal(returned.to.value, 'Legacy Treasury Department');
    assert.equal(storage.size, 0);
});

test('current composer details take precedence and consumed legacy values cannot return', () => {
    const values = to => JSON.stringify({ brand: 'HONDA', area: 'NCR', type: 'registration', createdAt: Date.now(), values: { to_department: to } });
    const storage = new Map([
        ['gls:rfp-composer:123:both', values('Current Treasury')],
        ['glps:rfp-composer:123:both', values('Old Treasury')],
    ]);
    assert.equal(setup({ storage, resume: 'both' }).to.value, 'Current Treasury');
    assert.equal(storage.size, 0);
    assert.equal(setup({ storage, resume: 'both' }).to.value, 'Finance Department');
});

test('short-payment convenience applies only to a third-party payee', () => {
    const state = setup({ selectedPayee: 'Other Processor', convenienceFee: 'invalid', shortPayments: [
        { type: 'Fees & Penalties', amount: '10.00' }, { type: 'Fees & Penalties', amount: '20.00' },
    ] });
    assert.equal(state.feeField.hidden, true);
    assert.equal(state.fee.disabled, true);
    assert.equal(state.fee.required, false);
    assert.equal(state.fee.validationMessage, '');
    assert.equal(state.preview.disabled, false);

    state.edit(state.payee, '  Rehistro Ph  ', 'change');
    assert.equal(state.feeField.hidden, false);
    assert.equal(state.fee.disabled, false);
    assert.equal(state.fee.required, true);
    assert.equal(state.preview.disabled, true);
    assert.equal(state.submit().defaultPrevented, true);

    state.edit(state.payee, 'Others', 'change');
    state.edit(state.otherName, 'Rehistro PH');
    assert.equal(state.feeField.hidden, true);
    assert.equal(state.fee.disabled, true);
    assert.equal(state.fee.validationMessage, '');
    assert.equal(state.preview.disabled, false);
});

test('Rehistro PH requires a nonnegative convenience fee with at most two decimal places', () => {
    const state = setup({ convenienceFee: '' });
    for (const value of ['', '   ', '-0.01', '1.234', '100000000.00', '1,000', '1e2', 'amount']) {
        state.edit(state.fee, value);
        assert.equal(state.preview.disabled, true, `Preview must reject ${JSON.stringify(value)}`);
        assert.equal(state.submit().defaultPrevented, true, `Submit must reject ${JSON.stringify(value)}`);
    }
    for (const value of ['0', '0.00', '0.10', ' 10.5 ', '99999999.99']) {
        state.edit(state.fee, value);
        assert.equal(state.fee.validationMessage, '');
        assert.equal(state.preview.disabled, false, `Preview must accept ${JSON.stringify(value)}`);
        assert.equal(state.submit().defaultPrevented, false);
    }
});

test('short request total includes one convenience fee and ignores it when switching payees', () => {
    const state = setup({ convenienceFee: '12.34', shortPayments: [
        { type: 'Fees & Penalties', amount: '0.10' },
        { type: 'Fees & Penalties', amount: '0.20' },
    ] });
    assert.equal(state.shortTotal.textContent, '₱12.64');
    assert.equal(state.preview.disabled, false);
    state.edit(state.payee, 'Other Processor', 'change');
    assert.equal(state.shortTotal.textContent, '₱0.30');
    assert.equal(state.fee.value, '12.34');
    state.edit(state.payee, 'REHISTRO PH', 'change');
    assert.equal(state.shortTotal.textContent, '₱12.64');
    state.remove(1);
    assert.equal(state.shortTotal.textContent, '₱12.44');
    state.edit(state.fee, '0');
    assert.equal(state.shortTotal.textContent, '₱0.10');
});

test('editing a unit and resuming restores the convenience fee for registration and short requests', () => {
    for (const shortPayments of [null, [{ type: 'Fees & Penalties', amount: '10.00' }]]) {
        const state = setup({ count: 1, shortPayments, convenienceFee: '' });
        state.edit(state.fee, '123.45');
        state.rows[0].querySelector('[data-edit-composer-unit]').click();
        const returned = setup({ count: 1, shortPayments, convenienceFee: '', storage: state.storage, resume: 'context-token' });
        assert.equal(returned.fee.value, '123.45');
        assert.equal(returned.feeField.hidden, false);
        assert.equal(returned.fee.disabled, false);
        assert.equal(returned.fee.required, true);
        assert.equal(returned.preview.disabled, false);
        assert.equal(returned.storage.size, 0);
        if (shortPayments) assert.equal(returned.shortTotal.textContent, '₱133.45');
    }
});

test('Plate Ending requires the actual plate number and Fees & Penalties hides and disables it', () => {
    const state = setup({ count: 1, shortPayments: [{ type: 'Fees & Penalties', amount: '125.50' }] });
    const row = state.shortRows[0];
    assert.equal(row.plateField.hidden, true);
    assert.equal(row.noPlate.hidden, false);
    assert.equal(row.plate.disabled, true);
    assert.equal(row.plate.required, false);
    assert.equal(state.preview.disabled, false);

    state.edit(row.type, 'Plate Ending', 'change');
    assert.equal(row.plateField.hidden, false);
    assert.equal(row.noPlate.hidden, true);
    assert.equal(row.plate.disabled, false);
    assert.equal(row.plate.required, true);
    assert.equal(state.preview.disabled, true);
    assert.equal(state.submit().defaultPrevented, true);
    state.edit(row.plate, '   ');
    assert.equal(state.preview.disabled, true);
    state.edit(row.plate, 'ABC 1234');
    assert.equal(row.plate.validationMessage, '');
    assert.equal(state.preview.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);

    state.edit(row.plate, '');
    state.edit(row.type, 'Fees & Penalties', 'change');
    assert.equal(row.plate.disabled, true);
    assert.equal(row.plate.required, false);
    assert.equal(row.plate.validationMessage, '');
    assert.equal(state.preview.disabled, false);
    state.edit(row.type, '', 'change');
    assert.equal(state.preview.disabled, true);
});

test('short amounts total in cents and invalid or missing amounts block preview and submission', () => {
    const state = setup({ shortPayments: [
        { type: 'Fees & Penalties', amount: '0.10' },
        { type: 'Plate Ending', plate: 'XYZ 5678', amount: '0.20' },
    ] });
    const amount = state.shortRows[0].amount;
    assert.equal(state.shortTotal.textContent, '₱0.30');
    assert.equal(state.preview.disabled, false);
    for (const value of ['0', '-1', '1.234', '100000000.00', '1,000', '1e2', '']) {
        state.edit(amount, value);
        assert.equal(state.preview.disabled, true, `Preview must reject ${JSON.stringify(value)}`);
        assert.equal(state.submit().defaultPrevented, true, `Submit must reject ${JSON.stringify(value)}`);
        assert.equal(state.shortTotal.textContent, '₱0.20');
    }
    state.edit(amount, '99999999.99');
    assert.equal(state.preview.disabled, false);
    assert.equal(state.shortTotal.textContent, '₱100,000,000.19');
    state.edit(amount, ' 10.5 ');
    assert.equal(amount.validationMessage, '');
    assert.equal(state.preview.disabled, false);
    assert.equal(state.shortTotal.textContent, '₱10.70');
});

test('removing a unit removes its short payment, recalculates the total and clears its validation blocker', () => {
    const state = setup({ shortPayments: [
        { type: 'Fees & Penalties', amount: '100.25' },
        { type: 'Plate Ending', amount: '50.75' },
    ] });
    assert.equal(state.shortTotal.textContent, '₱151.00');
    assert.equal(state.preview.disabled, true);
    state.remove(1);
    assert.equal(state.shortRows[1].removed, true);
    assert.equal(state.shortRows[0].removed, undefined);
    assert.equal(state.shortTotal.textContent, '₱100.25');
    assert.equal(state.preview.disabled, false);
    assert.equal(state.submit().defaultPrevented, false);
    state.remove(0);
    assert.equal(state.shortTotal.textContent, '₱0.00');
    assert.equal(state.preview.disabled, true);
});

test('edit and resume restore each unit’s short type, plate and amount by its named fields', () => {
    const state = setup({ shortPayments: [{}, {}] });
    state.edit(state.shortRows[0].type, 'Plate Ending', 'change');
    state.edit(state.shortRows[0].plate, 'ABC 1234');
    state.edit(state.shortRows[0].amount, '123.45');
    state.edit(state.shortRows[1].type, 'Fees & Penalties', 'change');
    state.edit(state.shortRows[1].amount, '67.89');
    const link = state.rows[0].querySelector('[data-edit-composer-unit]');
    link.click();
    assert.equal(new URL(link.href).searchParams.get('compose_type'), 'short_payment');

    const returned = setup({ shortPayments: [{}, {}], storage: state.storage, resume: 'context-token' });
    assert.equal(returned.shortRows[0].type.value, 'Plate Ending');
    assert.equal(returned.shortRows[0].plate.value, 'ABC 1234');
    assert.equal(returned.shortRows[0].plate.disabled, false);
    assert.equal(returned.shortRows[0].plate.required, true);
    assert.equal(returned.shortRows[0].amount.value, '123.45');
    assert.equal(returned.shortRows[1].type.value, 'Fees & Penalties');
    assert.equal(returned.shortRows[1].plate.disabled, true);
    assert.equal(returned.shortRows[1].amount.value, '67.89');
    assert.equal(returned.shortTotal.textContent, '₱191.34');
    assert.equal(returned.preview.disabled, false);
    assert.equal(returned.storage.size, 0);
});

test('date lookup blocks preview until complete and ignores an older response', async () => {
    const requests = [];
    const state = setup({ fetch: (url, options) => new Promise(resolve => requests.push({ url, options, resolve })) });
    state.edit(state.date, '2026-11-01', 'change');
    assert.equal(state.preview.disabled, true);
    state.edit(state.date, '2026-12-01', 'change');
    assert.equal(requests[0].options.signal.aborted, true);
    requests[1].resolve({ ok: true, json: async () => ({ request_series_code: 'HON NCR 12 003 26' }) });
    await settle();
    requests[0].resolve({ ok: true, json: async () => ({ request_series_code: 'HON NCR 11 002 26' }) });
    await settle();
    assert.equal(state.series.value, 'HON NCR 12 003 26');
    assert.equal(state.preview.disabled, false);
});

test('programmatic deselection removes the submitted ID, its short payment and its total while keeping shared fields', () => {
    const removed = [];
    const state = setup({
        shortPayments: [{ type: 'Fees & Penalties', amount: '100.00' }, { type: 'Fees & Penalties', amount: '250.00' }],
        onRemoveUnit: id => removed.push(id),
    });
    state.edit(state.to, 'Treasury Department');
    state.composer.removeUnit('2');
    assert.deepEqual(state.inputs.filter(input => !input.removed).map(input => input.value), ['1']);
    assert.equal(state.shortRows[1].removed, true);
    assert.equal(state.shortTotal.textContent, '\u20b1100.00');
    assert.equal(state.to.value, 'Treasury Department');
    assert.equal(state.preview.disabled, false);
    assert.deepEqual(removed, ['2']);
});

test('a guarded last-unit removal leaves IDs, fees and entered request details intact', () => {
    const state = setup({ count: 1, beforeRemoveUnit: () => false, shortPayments: [{ type: 'Fees & Penalties', amount: '100.00' }] });
    state.edit(state.to, 'Treasury Department');
    state.composer.removeUnit('1');
    assert.equal(state.rows[0].removed, undefined);
    assert.equal(state.inputs[0].removed, undefined);
    assert.equal(state.shortRows[0].removed, undefined);
    assert.equal(state.to.value, 'Treasury Department');
    assert.equal(state.preview.disabled, false);
});

test('unconfigured models block registration preview and do not accrue service fees until removed', () => {
    const state = setup({
        count: 2,
        registrationFees: [],
        selectedPayee: 'REHISTRO PH',
        convenienceFee: '60.00',
        serviceFeeValue: '1399.00',
        modelErrorIds: ['2'],
        unitDatasets: [
            { modelUnconfigured: '0', ltoAmount: '5817.18', registrationAmount: '12184.93' },
            { modelUnconfigured: '1', ltoAmount: '0.00', registrationAmount: '0.00' },
        ],
    });
    assert.equal(state.preview.disabled, true);
    assert.equal(state.modelErrorsBanner.hidden, false);
    assert.equal(state.shortTotal.textContent, '₱7,276.18');
    state.remove(1);
    assert.equal(state.modelErrorsBanner.hidden, true);
    assert.equal(state.modelErrorItems[0].hidden, true);
    assert.equal(state.preview.disabled, false);
    assert.equal(state.shortTotal.textContent, '₱7,276.18');
});



test('LTO and service charges stay fixed to the provider preset while convenience is editable', () => {
    const state = setup({ count: 1, registrationFees: [], selectedPayee: '',
        unitDatasets: [{ registrationAmount: '6767.18' }], feePresets: {
        'ABC PH': { lto_fee: 9000, service_fee: 2000, convenience_fee: 95 },
        'REHISTRO PH': { lto_fee: 8000, service_fee: 1399, convenience_fee: 60 },
    } });
    state.form.dataset.thirdPartyPayees = JSON.stringify(['ABC PH', 'REHISTRO PH']);
    state.edit(state.payee, 'ABC PH', 'change');
    assert.equal(state.presetInputs.length, 0);
    assert.equal(state.shortTotal.textContent, '\u20b111,095.00');
    state.edit(state.fee, '85.00');
    assert.equal(state.shortTotal.textContent, '\u20b111,085.00');
    state.edit(state.payee, 'REHISTRO PH', 'change');
    assert.equal(state.shortTotal.textContent, '\u20b19,459.00');
    state.edit(state.payee, 'AUGUSTO CEASAR CRUZ', 'change');
    assert.equal(state.fee.disabled, false);
    assert.equal(state.fee.value, '');
    assert.equal(state.shortTotal.textContent, '\u20b16,767.18');
});

test('series suggestion updates the code cleanly without rendering the Editable Format hint', async () => {
    const state = setup({
        fetch: async () => ({ ok: true, json: async () => ({ request_series_code: 'HON NCR 12 009 26' }) }),
    });
    state.form.selectors['#composerSeriesHint'] = null;
    state.edit(state.date, '2026-12-03', 'change');
    await settle();
    assert.equal(state.series.value, 'HON NCR 12 009 26');
    assert.equal(state.hint.textContent || '', '');
});
