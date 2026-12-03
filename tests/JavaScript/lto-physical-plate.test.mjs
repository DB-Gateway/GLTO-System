import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/lto-physical-plate.js', import.meta.url), 'utf8');

function setup({ approve = true, editable = true, checked = false, withUndo = true, documentLink = false, confirmationWait = null, saveWait = null, response = null, networkError = false } = {}) {
    let click;
    let undoClick;
    const box = { checked };
    const attributes = {};
    const status = {
        hidden: true, textContent: '',
        setAttribute(name, value) { attributes[`status:${name}`] = value; },
        removeAttribute(name) { delete attributes[`status:${name}`]; },
    };
    const undoButton = {
        hidden: true,
        disabled: false,
        addEventListener(type, callback) { undoClick = callback; },
    };
    const button = {
        dataset: {
            vehicleCs: 'CS-590',
            ...(editable ? { updateUrl: '/lto/590/physical-plate' } : {}),
            ...(documentLink ? { documentAvailable: String(checked) } : {}),
        },
        disabled: false,
        querySelector(selector) {
            if (selector === '[data-physical-plate]') return box;
            return null;
        },
        parentElement: {
            querySelector(selector) {
                if (selector === '[data-physical-plate-status]') return status;
                if (selector === '[data-undo-physical-plate-table]') return withUndo ? undoButton : null;
                return null;
            },
        },
        setAttribute(name, value) { attributes[name] = value; },
        removeAttribute(name) { delete attributes[name]; },
        addEventListener(type, callback) { click = callback; },
    };
    const prompts = [];
    const alerts = [];
    const requests = [];
    const rowBadge = { textContent: '', className: '' };
    const requestBadge = { textContent: '' };
    const row = {
        dataset: {},
        querySelector() { return rowBadge; },
    };
    button.closest = () => row;
    vm.runInNewContext(source, {
        document: {
            querySelectorAll(selector) { return selector === '[data-physical-plate-edit]' ? [button] : [requestBadge]; },
            querySelector() { return { content: 'csrf-test' }; },
        },
        window: {
            GLSDialog: {
                async confirm(message, options) { prompts.push({ message, options }); return confirmationWait || approve; },
                async alert(message, options) { alerts.push({ message, options }); },
            },
        },
        async fetch(url, options) {
            const body = JSON.parse(options.body);
            requests.push({ url, options });
            if (networkError) throw new Error('Network unavailable.');
            if (saveWait) await saveWait;
            return response || { ok: true, async json() { return { has_physical_plate: body.has_physical_plate }; } };
        },
    });
    return { prompts, alerts, requests, box, button, status, undoButton, attributes, row, rowBadge, requestBadge, click: () => click(), undoClick: () => undoClick() };
}

test('saving a plate answer refreshes the vehicle and linked request badges', async () => {
    for (const [displayStatus, displayLabel, tone] of [
        ['On Going', 'On Going', 'amber'],
        ['CLOSED', 'Completed Registration', 'cyan'],
        ['Pending Transmittal', 'Pending Transmittal', 'amber'],
    ]) {
        const state = setup({ response: { ok: true, async json() {
            return {
                has_physical_plate: true,
                display_status: displayStatus,
                display_status_label: displayLabel,
                request_statuses: { 123: displayStatus },
                request_status_labels: { 123: displayLabel },
            };
        } } });
        await state.click();
        assert.equal(state.row.dataset.exportPhysicalPlate, 'Yes');
        assert.equal(state.rowBadge.textContent, displayLabel);
        assert.equal(state.requestBadge.textContent, displayLabel);
        assert.equal(state.rowBadge.className, `badge status-card-tone-badge tone-${tone}`);
    }
});

test('indicator confirms both changes and saves without leaving the table', async () => {
    for (const checked of [false, true]) {
        const state = setup({ checked });
        await state.click();
        assert.equal(state.prompts[0].message, '');
        assert.equal(state.prompts[0].options.title, 'Physical Plate Available?');
        assert.equal(state.prompts[0].options.confirmText, checked ? 'Undo' : 'Confirm');
        assert.equal(state.requests.length, 1);
        assert.equal(state.requests[0].url, '/lto/590/physical-plate');
        assert.equal(state.requests[0].options.method, 'PATCH');
        assert.equal(state.requests[0].options.headers['X-CSRF-TOKEN'], 'csrf-test');
        assert.deepEqual(JSON.parse(state.requests[0].options.body), { has_physical_plate: !checked, physical_plate_confirmed: true });
        assert.equal(state.box.checked, !checked);
        assert.equal(state.attributes['aria-checked'], String(!checked));
        assert.match(state.status.textContent, /Saved:/);
        assert.equal(state.button.disabled, false);
        assert.equal(state.undoButton.hidden, checked);
    }
});

test('undo button reverts physical plate and re-enables indicator button', async () => {
    const state = setup({ checked: false });
    await state.click();
    assert.equal(state.box.checked, true);
    assert.equal(state.button.disabled, false);
    assert.equal(state.undoButton.hidden, false);

    await state.undoClick();
    assert.equal(state.prompts.length, 2);
    assert.equal(state.prompts[1].options.confirmText, 'Undo');
    assert.equal(state.requests.length, 2);
    assert.deepEqual(JSON.parse(state.requests[1].options.body), { has_physical_plate: false, physical_plate_confirmed: true });
    assert.equal(state.button.disabled, false);
    assert.equal(state.undoButton.hidden, true);
});

test('cancelling preserves the previous value and never sends an update', async () => {
    for (const checked of [false, true]) {
        const state = setup({ approve: false, checked });
        await state.click();
        assert.equal(state.box.checked, checked);
        assert.equal(state.requests.length, 0);
        assert.equal(state.status.hidden, true);
        assert.equal(state.button.disabled, false);
        await state.click();
        assert.equal(state.prompts.length, 2);
        assert.equal(state.requests.length, 0);
    }
});

test('read-only viewers get editing information without an update', async () => {
    const state = setup({ editable: false });
    await state.click();
    assert.match(state.alerts[0].message, /Only LTO Staff and Supervisors/);
    assert.equal(state.alerts[0].options.title, 'Physical Plate Available?');
    assert.equal(state.prompts.length, 0);
    assert.equal(state.requests.length, 0);
});

test('repeated clicks do not open duplicate dialogs or change status before confirmation', async () => {
    let resolve;
    const state = setup({ confirmationWait: new Promise(done => { resolve = done; }) });
    const pending = state.click();
    await state.click();
    assert.equal(state.prompts.length, 1);
    assert.equal(state.requests.length, 0);
    assert.equal(state.box.checked, false);
    resolve(false);
    await pending;
    assert.equal(state.requests.length, 0);
});

test('saving keeps the old checkbox value and ignores duplicate clicks until the response arrives', async () => {
    let resolve;
    const state = setup({ saveWait: new Promise(done => { resolve = done; }) });
    const pending = state.click();
    await new Promise(done => setImmediate(done));
    await state.click();
    assert.equal(state.button.disabled, true);
    assert.equal(state.box.checked, false);
    assert.equal(state.requests.length, 1);
    assert.equal(state.status.textContent, 'Saving...');
    resolve();
    await pending;
    assert.equal(state.box.checked, true);
    assert.equal(state.button.disabled, false);
});

test('the Documents button updates its color, checkbox and accessible status after confirmation or undo', async () => {
    const state = setup({ withUndo: false, documentLink: true });
    for (let count = 0; count < 6; count++) {
        await state.click();
        const available = count % 2 === 0;
        assert.equal(state.button.dataset.documentAvailable, String(available));
        assert.equal(state.box.checked, available);
        assert.equal(state.attributes['aria-checked'], String(available));
        assert.equal(state.attributes['aria-label'], `Physical Plate for vehicle CS-590 (${available ? 'available' : 'unavailable'})`);
        assert.equal(state.requests.length, count + 1);
        assert.equal(state.prompts.length, count + 1);
        assert.match(state.prompts[count].message, /vehicle CS-590/);
        assert.equal(state.prompts[count].options.confirmText, available ? 'Confirm' : 'Undo');
        assert.equal(JSON.parse(state.requests[count].options.body).has_physical_plate, available);
        assert.equal(state.button.disabled, false);
        assert.equal(state.attributes['aria-busy'], undefined);
        assert.equal(state.row.dataset.exportPhysicalPlate, available ? 'Yes' : 'No');
        assert.equal(state.status.textContent, available ? 'Physical plate confirmed.' : 'Physical plate confirmation undone.');
    }
});

test('failed requests preserve the checkbox and display an error while allowing retry', async () => {
    for (const options of [
        { networkError: true },
        { response: { ok: false, async json() { return { errors: { physical_plate_confirmed: ['Confirmation required.'] } }; } } },
        { response: { ok: true, async json() { throw new Error('Invalid JSON'); } } },
    ]) {
        const state = setup({ checked: true, ...options });
        await state.click();
        assert.equal(state.box.checked, true);
        assert.equal(state.status.hidden, false);
        assert.ok('status:data-error' in state.attributes);
        assert.match(state.status.textContent, /Network unavailable|Confirmation required|Unable to save/);
        assert.equal(state.button.disabled, false);
        await state.click();
        assert.equal(state.requests.length, 2);
    }
});
