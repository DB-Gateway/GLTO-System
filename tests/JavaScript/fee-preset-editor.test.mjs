import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/fee-preset-editor.js', import.meta.url), 'utf8');

class Control extends EventTarget {
    constructor(properties = {}) {
        super();
        this.attributes = {};
        this.classList = {
            classes: new Set(),
            toggle(cls, force) {
                if (force === undefined) {
                    if (this.classes.has(cls)) { this.classes.delete(cls); return false; }
                    this.classes.add(cls); return true;
                }
                if (force) this.classes.add(cls);
                else this.classes.delete(cls);
                return Boolean(force);
            },
            contains(cls) { return this.classes.has(cls); },
        };
        Object.assign(this, { value: '', textContent: '', dataset: {}, hidden: false, disabled: false, required: false, ...properties });
    }
    setAttribute(name, val) { this.attributes[name] = val; }
    querySelector(selector) { return this.selectors?.[selector] || null; }
    querySelectorAll(selector) { return this.selectorLists?.[selector] || []; }
}

function setup({ readOnly = false, selectedPayee = '', providerSchedules = null } = {}) {
    const config = {
        channel: 'lto',
        areas: {
            NCR: {
                pnp_fee: 200,
                misc_fee: 150,
                pnp_sop: 100,
                lto_sop: 50,
                lto_convenience_fee: 10,
                third_party_pnp_fee: 25,
                service_fee: 1399,
                convenience_fee: 60,
            },
            CEBU: {
                pnp_fee: 220,
                misc_fee: 280,
                pnp_sop: 0,
                lto_sop: 0,
                lto_convenience_fee: 0,
                third_party_pnp_fee: 0,
                service_fee: 1450,
                convenience_fee: 60,
            },
        },
        payees: {
            NCR: { lto: 'AUGUSTO CEASAR CRUZ', third_party: 'REHISTRO PH' },
            CEBU: { lto: 'CEBU LIAISON', third_party: 'REHISTRO PH' },
        },
        overrides: [
            {
                area: 'NCR',
                brand: 'HONDA',
                branch: '',
                pnp_fee: '50.00',
                misc_fee: '10.00',
                pnp_sop: '120.00',
                lto_sop: '30.00',
                lto_convenience_fee: '5.00',
                third_party_pnp_fee: '40.00',
                service_fee: '1550.00',
                convenience_fee: '70.00',
                lto_payee: 'HONDA NCR LIAISON',
                third_party_payee: 'REHISTRO PH HONDA',
            },
            {
                area: 'NCR',
                brand: 'MG',
                branch: '',
                pnp_fee: '0.00',
                misc_fee: '12.34',
                pnp_sop: '0.00',
                lto_sop: '0.00',
                lto_convenience_fee: '0.00',
                third_party_pnp_fee: '0.00',
                service_fee: '1399.00',
                convenience_fee: '60.00',
                lto_payee: null,
                third_party_payee: null,
            },
            {
                area: 'CEBU',
                brand: 'HONDA',
                branch: '',
                pnp_fee: '60.00',
                misc_fee: '70.00',
                pnp_sop: '15.00',
                lto_sop: '25.00',
                lto_convenience_fee: '0.00',
                third_party_pnp_fee: '10.00',
                service_fee: '1499.00',
                convenience_fee: '65.00',
                lto_payee: null,
                third_party_payee: null,
            },
        ],
    };

    if (readOnly) {
        config.areas = { NCR: config.areas.NCR };
        config.overrides = config.overrides.filter(rate => rate.area === 'NCR');
    }

    const cards = Object.entries(config.areas).map(([area], index) => {
        const card = new Control({ dataset: { feeArea: area, preserveValues: 'false', activeChannel: 'lto' }, hidden: index !== 0 });
        card.channel = new Control({ value: 'lto' });
        card.ltoTab = new Control({ dataset: { channelTab: 'lto' } });
        card.tpTab = new Control({ dataset: { channelTab: 'third_party' } });
        card.scope = new Control({ value: 'area' });
        card.area = new Control({ value: area });
        card.brand = new Control({ value: '' });
        card.brandField = new Control();

        card.ltoPayee = new Control({ readOnly });
        card.pnp = new Control({ readOnly });
        card.misc = new Control({ readOnly });
        card.pnpSop = new Control({ readOnly });
        card.ltoSop = new Control({ readOnly });
        card.ltoConv = new Control({ readOnly });
        card.ltoGroup = new Control({
            selectorLists: { 'input': [card.ltoPayee, card.pnp, card.misc, card.pnpSop, card.ltoSop, card.ltoConv] },
        });

        card.tpPayee = new Control({ readOnly });
        card.tpService = new Control({ readOnly });
        card.tpConv = new Control({ readOnly });
        card.tpGroup = new Control({
            hidden: true,
            selectorLists: { 'input': [card.tpPayee, card.tpService, card.tpConv] },
        });

        card.save = readOnly ? null : new Control();
        card.target = new Control();
        card.tag = new Control();
        card.heading = new Control();
        card.totalLabel = new Control();
        card.note = new Control();
        card.sum = new Control();
        card.filter = new Control({ href: `http://localhost/fees?region=${area}&search=CITY&page=2`, textContent: 'Filter models' });

        card.selectors = {
            '[data-preset-channel]': card.channel,
            '[data-preset-scope]': card.scope,
            '[data-preset-brand]': card.brand,
            '[data-preset-area]': readOnly ? null : card.area,
            '[data-preset-brand-field]': card.brandField,
            '[data-channel-fields="lto"]': card.ltoGroup,
            '[data-channel-fields="third_party"]': card.tpGroup,
            '[name="lto_payee"]': card.ltoPayee,
            '[name="pnp_fee"]': card.pnp,
            '[name="misc_fee"]': card.misc,
            '[name="pnp_sop"]': card.pnpSop,
            '[name="lto_sop"]': card.ltoSop,
            '[name="lto_convenience_fee"]': card.ltoConv,
            '[name="third_party_payee"]': card.tpPayee,
            '[name="service_fee"]': card.tpService,
            '[name="convenience_fee"]': card.tpConv,
            '[data-save-preset]': card.save,
            '[data-preset-model-filter]': card.filter,
            '[data-preset-target]': card.target,
            '[data-preset-channel-tag]': card.tag,
            '[data-preset-heading]': card.heading,
            '[data-preset-total-label]': card.totalLabel,
            '[data-preset-channel-note]': card.note,
            '.area-fee-sum': card.sum,
        };
        card.selectorLists = {
            '[data-channel-tab]': [card.ltoTab, card.tpTab],
        };
        return card;
    });

    const ltoCol = new Control({ dataset: { colChannel: 'lto' }, hidden: false });
    const tpCol = new Control({ dataset: { colChannel: 'third_party' }, hidden: true });
    const tableBadge = new Control();

    const rows = [['NCR', 'HONDA', 1000], ['NCR', 'MG', 1500], ['CEBU', 'HONDA', 1000]]
        .filter(([area]) => area in config.areas)
        .map(([area, brand, ltoAmount]) => {
            const row = new Control({ dataset: { feeArea: area, feeBrand: brand, ltoFee: String(ltoAmount) } });
            if (providerSchedules) row.dataset.tpSchedules = JSON.stringify(providerSchedules);
            row.payee = new Control();
            row.lto = new Control();
            row.pnp = new Control();
            row.misc = new Control();
            row.pnpSop = new Control();
            row.ltoSop = new Control();
            row.ltoConv = new Control();
            row.tpPnp = new Control();
            row.tpService = new Control();
            row.tpConv = new Control();
            row.total = new Control();
            row.selectors = {
                '[data-preset-payee]': row.payee,
                '[data-preset-lto]': row.lto,
                '[data-preset-pnp]': row.pnp,
                '[data-preset-misc]': row.misc,
                '[data-preset-pnp-sop]': row.pnpSop,
                '[data-preset-lto-sop]': row.ltoSop,
                '[data-preset-lto-conv]': row.ltoConv,
                '[data-preset-tp-pnp]': row.tpPnp,
                '[data-preset-tp-service]': row.tpService,
                '[data-preset-tp-conv]': row.tpConv,
                '[data-preset-total]': row.total,
            };
            return row;
        });

    const filters = Object.fromEntries(['channel', 'area', 'scope', 'brand'].map(key => [key, new Control()]));
    const windowObj = { glsFeePresets: config, location: { href: 'http://localhost/fees' } };
    const payeeFilter = new Control({ value: selectedPayee });
    const document = {
        querySelectorAll: selector => ({
            '.area-fee-card[data-fee-area]': cards,
            '[data-preset-row]': rows,
            '[data-col-channel]': [ltoCol, tpCol],
            '.gls-pagination-footer a[href]': [],
        })[selector] || [],
        querySelector: selector => ({
            '#feePayee': payeeFilter,
            '[data-preset-table-channel-badge]': tableBadge,
            ...Object.fromEntries(Object.entries(filters).map(([key, field]) => [`[data-filter-preset-${key}]`, field])),
        })[selector] || null,
    };

    vm.runInNewContext(script, { document, window: windowObj, URL, Event });
    const select = (field, value) => { field.value = value; field.dispatchEvent(new Event('change')); };
    const input = (field, value) => { field.value = value; field.dispatchEvent(new Event('input')); };
    const click = field => { field.dispatchEvent(new Event('click')); };
    return { cards, rows, ltoCol, tpCol, tableBadge, filters, windowObj, select, input, click };
}

test('LTO Area only edits strictly LTO liaison rates while disabling 3rd-Party inputs', () => {
    const { cards: [card], rows, ltoCol, tpCol } = setup();
    assert.equal(card.ltoPayee.value, 'AUGUSTO CEASAR CRUZ');
    assert.equal(card.pnp.value, '200.00');
    assert.equal(card.misc.value, '150.00');
    assert.equal(card.pnpSop.value, '100.00');
    assert.equal(card.ltoSop.value, '50.00');
    assert.equal(card.ltoConv.value, '10.00');
    assert.equal(card.sum.textContent, '₱510.00');
    assert.equal(card.ltoGroup.hidden, false);
    assert.equal(card.tpGroup.hidden, true);
    assert.equal(card.tpService.disabled, true);
    assert.equal(card.pnp.disabled, false);
    assert.equal(card.brand.disabled, true);
    assert.equal(card.save.textContent, 'Save LTO area rates');
    assert.equal(ltoCol.hidden, false);
    assert.equal(tpCol.hidden, true);
    assert.equal(rows[0].payee.textContent, 'HONDA NCR LIAISON');
    assert.equal(rows[0].pnp.textContent, '₱50.00');
    assert.equal(rows[0].total.textContent, '₱1,215.00');
});

test('switching to 3rd-Party channel switches horizontal card and table strictly to REHISTRO PH fields', () => {
    const state = setup();
    const card = state.cards[0];
    state.click(card.tpTab);

    assert.equal(card.channel.value, 'third_party');
    assert.equal(state.windowObj.glsFeeActiveChannel, 'third_party');
    assert.equal(card.ltoGroup.hidden, true);
    assert.equal(card.tpGroup.hidden, false);
    assert.equal(card.pnp.disabled, true);
    assert.equal(card.tpService.disabled, false);
    assert.equal(card.tpPayee.value, 'REHISTRO PH');
    assert.equal(card.tpService.value, '1399.00');
    assert.equal(card.tpConv.value, '60.00');
    assert.equal(card.sum.textContent, '₱1,459.00');
    assert.equal(card.save.textContent, 'Save 3rd-Party area rates');
    assert.equal(state.ltoCol.hidden, true);
    assert.equal(state.tpCol.hidden, false);
    assert.equal(state.tableBadge.textContent, '3rd-Party (REHISTRO PH)');

    // Third-party schedules charge LTO, service and convenience only (no PNP).
    assert.equal(state.rows[0].payee.textContent, 'REHISTRO PH');
    assert.equal(state.rows[0].tpService.textContent, '₱1,550.00');
    assert.equal(state.rows[0].tpConv.textContent, '₱70.00');
    assert.equal(state.rows[0].total.textContent, '₱2,620.00');
    assert.equal(state.filters.channel.value, 'third_party');
});

test('Area + Brand loads brand-specific rates without any branch options', () => {
    const state = setup();
    const card = state.cards[0];
    state.select(card.scope, 'area_brand');
    assert.equal(card.save.disabled, true);
    assert.equal(card.pnp.value, '');

    state.select(card.brand, 'MG');
    assert.equal(card.save.disabled, false);
    assert.equal(card.pnp.value, '0.00');
    assert.equal(card.misc.value, '12.34');
    assert.equal(card.sum.textContent, '₱12.34');
    assert.equal(card.save.textContent, 'Save LTO area + brand rates');

    const url = new URL(card.filter.href);
    assert.equal(url.searchParams.get('rate_channel'), 'lto');
    assert.equal(url.searchParams.get('rate_scope'), 'area_brand');
    assert.equal(url.searchParams.get('rate_brand'), 'MG');
    assert.equal(url.searchParams.has('rate_branch'), false);
    assert.equal(url.searchParams.has('page'), false);
});

test('changing areas carries channel, scope, and brand cleanly across cards', () => {
    const state = setup();
    const ncr = state.cards[0];
    state.click(ncr.tpTab);
    state.select(ncr.scope, 'area_brand');
    state.select(ncr.brand, 'HONDA');
    state.select(ncr.area, 'CEBU');

    const cebu = state.cards[1];
    assert.equal(ncr.hidden, true);
    assert.equal(cebu.hidden, false);
    assert.equal(cebu.channel.value, 'third_party');
    assert.equal(cebu.scope.value, 'area_brand');
    assert.equal(cebu.brand.value, 'HONDA');
    assert.equal(cebu.tpService.value, '1499.00');
    assert.equal(cebu.tpConv.value, '65.00');
    assert.equal(cebu.sum.textContent, '₱1,564.00');
    assert.equal(state.filters.area.value, 'CEBU');
});

test('read-only viewers can toggle channels and scopes without save buttons', () => {
    const state = setup({ readOnly: true });
    const card = state.cards[0];
    assert.equal(card.save, null);
    assert.match(card.target.textContent, /Viewing LTO/);
    state.click(card.tpTab);
    assert.match(card.target.textContent, /Viewing 3rd-Party/);
    state.select(card.scope, 'area_brand');
    state.select(card.brand, 'HONDA');
    assert.equal(card.tpService.value, '1550.00');
    assert.equal(card.tpService.readOnly, true);
});


test('payee filter keeps ABC PH selected and loads only its three stored fees', () => {
    const state = setup({ selectedPayee: '3rdParty|ABC PH', providerSchedules: {
        'ABC PH': { payee: 'ABC PH', lto_fee: 9200, service_fee: 0, convenience_fee: 85 },
        'REHISTRO PH': { payee: 'REHISTRO PH', lto_fee: 8000, service_fee: 1399, convenience_fee: 60 },
    } });
    state.click(state.cards[0].ltoTab);
    assert.equal(state.windowObj.glsFeeActiveChannel, 'third_party');
    assert.equal(state.rows[0].payee.textContent, 'ABC PH');
    assert.equal(state.rows[0].lto.textContent, '\u20b19,200.00');
    assert.equal(state.rows[0].tpService.textContent, '\u20b10.00');
    assert.equal(state.rows[0].total.textContent, '\u20b19,285.00');
});
