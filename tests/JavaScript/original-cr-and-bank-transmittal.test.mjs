import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const root = path.resolve(import.meta.dirname, '../..');
const origCrScript = fs.readFileSync(path.join(root, 'public/js/original-cr-confirmation.js'), 'utf8');
const ltoOrigCrScript = fs.readFileSync(path.join(root, 'public/js/lto-original-cr.js'), 'utf8');
const bankTransmittalScript = fs.readFileSync(path.join(root, 'public/js/bank-transmittal-confirmation.js'), 'utf8');
const transmittalIndexScript = fs.readFileSync(path.join(root, 'public/js/customer-transmittal-index.js'), 'utf8');

function makeEl(tag, attrs = {}) {
    const listeners = new Map();
    const classes = new Set((attrs.className || '').split(/\s+/).filter(Boolean));
    const el = {
        tagName: tag.toUpperCase(),
        dataset: { ...(attrs.dataset || {}) },
        attributes: new Map(Object.entries(attrs.attributes || {})),
        disabled: Boolean(attrs.disabled),
        hidden: Boolean(attrs.hidden),
        checked: Boolean(attrs.checked),
        value: attrs.value ?? '',
        href: attrs.href ?? '',
        textContent: attrs.textContent ?? '',
        title: attrs.title ?? '',
        style: {},
        parentElement: null,
        children: [],
        className: attrs.className || '',
        classList: {
            add: (...names) => names.forEach(n => classes.add(n)),
            remove: (...names) => names.forEach(n => classes.delete(n)),
            toggle: (name, force) => {
                const on = force === undefined ? !classes.has(name) : Boolean(force);
                if (on) classes.add(name); else classes.delete(name);
                return on;
            },
            contains: name => classes.has(name),
        },
        setAttribute(k, v) { this.attributes.set(k, String(v)); if (k === 'href') this.href = String(v); },
        getAttribute(k) { if (k === 'href') return this.href; return this.attributes.get(k) ?? null; },
        removeAttribute(k) { this.attributes.delete(k); if (k === 'title') this.title = ''; },
        hasAttribute(k) { return this.attributes.has(k); },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        async dispatch(type, event = {}) {
            const evt = {
                type,
                defaultPrevented: false,
                preventDefault() { this.defaultPrevented = true; },
                stopPropagation() {},
                target: el,
                ...event,
            };
            for (const fn of (listeners.get(type) || [])) {
                await fn(evt);
            }
            return evt;
        },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        closest() { return null; },
    };
    return el;
}

test('original-cr-confirmation confirms and undoes via PATCH with dialog', async () => {
    const confirmBtn = makeEl('button');
    const undoBtn = makeEl('button', { hidden: true });
    const status = makeEl('span', { hidden: true });
    const value = makeEl('span', { textContent: 'Not yet confirmed' });
    const control = makeEl('div', { dataset: { updateUrl: '/lto/5/original-cr' } });
    control.querySelector = sel => ({
        '[data-confirm-original-cr]': confirmBtn,
        '[data-undo-original-cr]': undoBtn,
        '[data-original-cr-status]': status,
        '[data-original-cr-value]': value,
    }[sel] || null);

    const requests = [];
    let reloaded = 0;
    const context = {
        document: {
            querySelectorAll: sel => sel === '[data-saved-original-cr][data-update-url]' ? [control] : [],
            querySelector: sel => sel === 'meta[name="csrf-token"]' ? { content: 'tok-cr' } : null,
        },
        window: {
            GLSDialog: { confirm: async () => true, alert: async () => {} },
            location: { reload: () => { reloaded++; } },
        },
        fetch: async (url, init) => {
            const body = JSON.parse(init.body);
            requests.push({ url, method: init.method, body });
            return { ok: true, json: async () => ({ has_original_cr: body.has_original_cr }) };
        },
    };
    vm.runInNewContext(origCrScript, context);

    await confirmBtn.dispatch('click');
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, '/lto/5/original-cr');
    assert.equal(requests[0].method, 'PATCH');
    assert.deepEqual(requests[0].body, { has_original_cr: true, original_cr_confirmed: true });
    assert.equal(confirmBtn.disabled, true);
    assert.equal(undoBtn.hidden, false);
    assert.equal(reloaded, 1);

    await undoBtn.dispatch('click');
    assert.equal(requests.length, 2);
    assert.deepEqual(requests[1].body, { has_original_cr: false, original_cr_confirmed: true });
    assert.equal(confirmBtn.disabled, false);
    assert.equal(undoBtn.hidden, true);
    assert.equal(reloaded, 2);
});

test('lto-original-cr updates the Documents button and checkbox after confirmation or undo', async () => {
    const status = makeEl('span', { hidden: true });
    const checkbox = makeEl('input', { checked: false });

    const wrap = makeEl('div');
    wrap.querySelector = sel => sel === '[data-original-cr-status]' ? status : null;

    const btn = makeEl('button', {
        dataset: { updateUrl: '/lto/11/original-cr', vehicleCs: 'CS-ORIG-11', documentAvailable: 'false' },
    });
    const badge = makeEl('span', { className: 'badge status-card-tone-badge tone-amber', textContent: 'Pending Transmittal (LTO)' });
    const linkedStatus = makeEl('span', { textContent: 'Pending Transmittal (LTO)' });
    const row = makeEl('tr', { dataset: { recordId: '11' } });
    row.querySelector = sel => sel === '[data-vehicle-status-badge] .badge' ? badge : null;
    btn.closest = sel => sel === '[data-record-id]' ? row : null;
    btn.querySelector = sel => sel === '[data-original-cr]' ? checkbox : null;
    btn.parentElement = wrap;

    const prompts = [];
    const context = {
        document: {
            querySelectorAll: sel => sel === '[data-original-cr-edit]' ? [btn]
                : (sel === '[data-linked-request-status="77"]' ? [linkedStatus] : []),
            querySelector: sel => sel === 'meta[name="csrf-token"]' ? { content: 'tok-inline' } : null,
        },
        window: { confirm: message => { prompts.push(message); return true; } },
        fetch: async (_url, init) => {
            const body = JSON.parse(init.body);
            return {
                ok: true,
                json: async () => ({
                    has_original_cr: body.has_original_cr,
                    display_status: body.has_original_cr ? 'REGISTERED' : 'Pending Transmittal (LTO)',
                    display_status_label: body.has_original_cr ? 'Completed Registration' : 'Pending Transmittal (LTO)',
                    request_status_labels: { 77: body.has_original_cr ? 'Completed Registration' : 'Pending Transmittal (LTO)' },
                }),
            };
        },
    };
    vm.runInNewContext(ltoOrigCrScript, context);

    await btn.dispatch('click');
    assert.match(prompts[0], /only to CNC for bank transmittal/);
    assert.equal(btn.dataset.documentAvailable, 'true');
    assert.equal(checkbox.checked, true);
    assert.equal(btn.getAttribute('aria-checked'), 'true');
    assert.equal(btn.getAttribute('aria-label'), 'CR Original for vehicle CS-ORIG-11 (available)');
    assert.equal(badge.textContent, 'Completed Registration');
    assert.equal(badge.className, 'badge status-card-tone-badge tone-cyan');
    assert.equal(linkedStatus.textContent, 'Completed Registration');
    await btn.dispatch('click');
    assert.match(prompts[1], /Undo Original CR copy confirmation/);
    assert.equal(btn.dataset.documentAvailable, 'false');
    assert.equal(checkbox.checked, false);
    assert.equal(btn.getAttribute('aria-checked'), 'false');
    assert.equal(btn.getAttribute('aria-label'), 'CR Original for vehicle CS-ORIG-11 (unavailable)');
    assert.equal(badge.textContent, 'Pending Transmittal (LTO)');
    assert.equal(badge.className, 'badge status-card-tone-badge tone-amber');
    assert.equal(linkedStatus.textContent, 'Pending Transmittal (LTO)');
});

async function verifyBankTransmittalButtons(iconOnly) {
    const confirmBtn = makeEl('button', {
        hidden: false,
        attributes: iconOnly ? { role: 'switch', 'aria-haspopup': 'dialog' } : {},
    });
    const undoBtn = iconOnly ? null : makeEl('button', { hidden: true });
    const status = makeEl('span', { hidden: true });
    const value = makeEl('span', { textContent: 'Pending Transmittal' });
    const badge = makeEl('span', { textContent: 'Pending Transmittal' });
    const row = makeEl('tr', { dataset: { recordId: '22' } });
    row.querySelector = sel => sel === '[data-vehicle-status-badge] .badge' ? badge : null;

    const control = makeEl('div', {
        dataset: { updateUrl: '/lto/22/bank-transmittal', vehicleCs: 'CS-BNK-22', completed: 'false', iconOnly: String(iconOnly) },
    });
    control.closest = sel => sel === '[data-record-id]' ? row : null;
    control.querySelector = sel => ({
        '[data-confirm-bank-transmittal]': confirmBtn,
        '[data-undo-bank-transmittal]': undoBtn,
        '[data-bank-transmittal-status]': status,
        '[data-bank-transmittal-value]': value,
    }[sel] || null);

    const calls = [];
    const prompts = [];
    const context = {
        document: {
            querySelectorAll: sel => sel === '[data-bank-transmittal-control][data-update-url]' ? [control] : [],
            querySelector: sel => sel === 'meta[name="csrf-token"]' ? { content: 'tok-bank' } : null,
        },
        window: {
            GLSDialog: {
                async confirm(message, options) {
                    prompts.push(options.confirmText);
                    return true;
                },
                async alert() {},
            },
        },
        fetch: async (url, init) => {
            const body = JSON.parse(init.body);
            calls.push({ url, body });
            return {
                ok: true,
                json: async () => ({
                    completed: body.completed,
                    display_status: body.completed ? 'Transmitted' : 'Pending Transmittal (CNC)',
                    display_status_label: body.completed ? 'Completed Transmittal' : 'Pending Transmittal (CNC)',
                }),
            };
        },
    };
    vm.runInNewContext(bankTransmittalScript, context);

    await confirmBtn.dispatch('click');
    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0].body, { completed: true, confirmed: true });
    assert.equal(confirmBtn.hidden, false);
    assert.equal(confirmBtn.disabled, !iconOnly);
    assert.equal(confirmBtn.classList.contains('is-confirmed-yes'), true);
    if (iconOnly) {
        assert.equal(confirmBtn.getAttribute('aria-checked'), 'true');
        assert.equal(confirmBtn.getAttribute('aria-haspopup'), 'dialog');
        assert.match(confirmBtn.title, /^Undo Bank Transmittal/);
    } else {
        assert.equal(confirmBtn.textContent, 'Yes');
        assert.equal(undoBtn.hidden, false);
    }
    assert.equal(badge.textContent, 'Completed Transmittal');
    assert.equal(value.textContent, 'Completed Transmittal');

    await (undoBtn ?? confirmBtn).dispatch('click');
    assert.equal(calls.length, 2);
    assert.deepEqual(calls[1].body, { completed: false, confirmed: true });
    assert.equal(confirmBtn.hidden, false);
    assert.equal(confirmBtn.disabled, false);
    assert.equal(confirmBtn.classList.contains('is-confirmed-yes'), false);
    if (iconOnly) {
        assert.equal(confirmBtn.getAttribute('aria-checked'), 'false');
        assert.match(confirmBtn.title, /^Confirm Bank Transmittal/);
    } else {
        assert.equal(confirmBtn.textContent, 'Confirm');
        assert.equal(undoBtn.hidden, true);
    }
    assert.deepEqual(prompts, ['Confirm', 'Undo']);
    assert.equal(badge.textContent, 'Pending Transmittal (CNC)');
    assert.equal(value.textContent, 'Pending Transmittal (CNC)');
}

test('bank-transmittal-confirmation confirms and undoes CNC Bank Transmittal on detail views', () => verifyBankTransmittalButtons(false));

test('the CNC table icon confirms and undoes Bank Transmittal with the same button', () => verifyBankTransmittalButtons(true));

test('customer-transmittal-index top Dealer/CNC grouping dropdown enforces complete vs partial destination rules', async () => {
    const partialBox = makeEl('input', { value: '101', dataset: { transmittalType: 'financing', hasOutstanding: 'true', hasOriginalCr: 'true', hasPhysicalPlate: 'false', csNo: 'CS-101' } });
    const noOrigCrBox = makeEl('input', { value: '105', dataset: { transmittalType: 'financing', hasOutstanding: 'true', hasOriginalCr: 'false', hasPhysicalPlate: 'false', csNo: 'CS-105' } });
    const dealerOnlyBox = makeEl('input', { value: '102', dataset: { transmittalType: 'cash', hasOutstanding: 'false', hasOriginalCr: 'true', hasPhysicalPlate: 'true', csNo: 'CS-102' } });
    const cncOnlyBox = makeEl('input', { value: '104', dataset: { transmittalType: 'financing', hasOutstanding: 'true', hasOriginalCr: 'true', hasPhysicalPlate: 'true', csNo: 'CS-104' } });
    const plateBox = makeEl('input', { value: '103', dataset: { transmittalType: 'physical_plate', transmittalDestination: 'cash', hasOutstanding: 'false', hasOriginalCr: 'true', hasPhysicalPlate: 'true', csNo: 'CS-103' } });

    const destination = makeEl('select', { value: 'cash' });

    const prepareLabel = makeEl('span', { textContent: 'Proceed Transmittal' });
    const countSpan = makeEl('span');
    const prepareLink = makeEl('a', { href: 'http://localhost/customer-transmittals/create' });
    const groupControls = makeEl('div', { dataset: { previewBaseUrl: 'http://localhost/customer-transmittals/create' } });
    const alerts = [];

    const container = makeEl('div', { dataset: { transmittalMode: 'units' } });
    container.querySelectorAll = sel => sel === '[data-transmittal-unit-box]' ? [partialBox, noOrigCrBox, dealerOnlyBox, cncOnlyBox, plateBox] : [];
    container.querySelector = sel => ({
        '[data-transmittal-group-controls]': groupControls,
        '[data-transmittal-group-destination]': destination,
        '[data-transmittal-group-prepare]': prepareLink,
        '[data-transmittal-group-prepare-label]': prepareLabel,
        '[data-transmittal-selected-count]': countSpan,
    }[sel] || null);

    const context = {
        URL,
        document: {
            querySelector: sel => sel === '[data-customer-transmittal-index]' ? container : null,
            addEventListener() {},
        },
        window: {
            location: { origin: 'http://localhost' },
            addEventListener() {},
            GLSDialog: { alert: (message, options) => alerts.push({ message, options }) },
        },
    };
    vm.runInNewContext(transmittalIndexScript, context);

    // An empty selection opens a caution modal.
    const emptyEvt = await prepareLink.dispatch('click');
    assert.equal(emptyEvt.defaultPrevented, true);
    assert.match(alerts.at(-1).message, /Select at least one vehicle/);

    // Vehicle without CR Original cannot proceed to CNC on Step 1
    noOrigCrBox.checked = true;
    await noOrigCrBox.dispatch('change');
    destination.value = 'financing';
    await destination.dispatch('change');
    assert.equal(prepareLink.getAttribute('aria-disabled'), 'true');
    assert.match(alerts.at(-1).message, /CNC is always the final step/i);
    const alertCount = alerts.length;
    const blockedCncEvt = await prepareLink.dispatch('click');
    assert.equal(blockedCncEvt.defaultPrevented, true);
    assert.equal(alerts.length, alertCount + 1);
    noOrigCrBox.checked = false;
    await noOrigCrBox.dispatch('change');

    // Step 1 always goes to Dealer first (CNC is always final)
    partialBox.checked = true;
    await partialBox.dispatch('change');
    destination.value = 'cash';
    await destination.dispatch('change');
    assert.equal(prepareLabel.textContent, 'Proceed Transmittal');
    assert.equal(countSpan.textContent, '(1)');
    assert.equal(prepareLink.href, 'http://localhost/customer-transmittals/create?record_ids%5B%5D=101&type=cash');

    // Mixing an outstanding-balance vehicle with a no-outstanding-balance vehicle is rejected.
    dealerOnlyBox.checked = true;
    await dealerOnlyBox.dispatch('change');
    assert.equal(dealerOnlyBox.checked, false);
    assert.equal(countSpan.textContent, '(1)');
    assert.match(alerts.at(-1).message, /no outstanding balance.*outstanding balance/i);

    // Selecting a Dealer-only (no outstanding) vehicle alone while CNC is chosen blocks preview with Dealer-only warning.
    partialBox.checked = false;
    await partialBox.dispatch('change');
    dealerOnlyBox.checked = true;
    await dealerOnlyBox.dispatch('change');
    destination.value = 'financing';
    await destination.dispatch('change');
    assert.equal(destination.value, 'financing');
    assert.equal(countSpan.textContent, '(1)');
    assert.equal(prepareLink.getAttribute('aria-disabled'), 'true');
    assert.match(alerts.at(-1).message, /Dealer only/);
    assert.equal((await prepareLink.dispatch('click')).defaultPrevented, true);
    destination.value = 'cash';
    await destination.dispatch('change');
    assert.equal(prepareLink.getAttribute('aria-disabled'), 'false');
    assert.equal(prepareLink.href, 'http://localhost/customer-transmittals/create?record_ids%5B%5D=102&type=cash');

    // Outstanding-balance Step 1 vehicles can be grouped for Dealer first, while CNC is blocked on Step 1
    dealerOnlyBox.checked = false;
    await dealerOnlyBox.dispatch('change');
    partialBox.checked = true;
    await partialBox.dispatch('change');
    cncOnlyBox.checked = true;
    await cncOnlyBox.dispatch('change');
    assert.equal(destination.value, 'cash');
    assert.equal(prepareLink.getAttribute('aria-disabled'), 'false');
    assert.equal(prepareLink.href, 'http://localhost/customer-transmittals/create?record_ids%5B%5D=101&record_ids%5B%5D=104&type=cash');
    destination.value = 'financing';
    await destination.dispatch('change');
    assert.equal(prepareLink.getAttribute('aria-disabled'), 'true');
    assert.match(alerts.at(-1).message, /CNC is always the final step/i);

    // Mixing physical_plate with initial vehicles is rejected
    plateBox.checked = true;
    await plateBox.dispatch('change');
    assert.equal(plateBox.checked, false);
    assert.match(alerts.at(-1).message, /TRANSMITTAL - Physical Plate/);
    assert.equal(alerts.at(-1).options.tone, 'warning');
});
