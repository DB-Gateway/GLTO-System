import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/physical-plate-confirmation.js', import.meta.url), 'utf8');

function setup({ available = false, approve = true, response, wait } = {}) {
    const element = properties => Object.assign({
        disabled: false, hidden: false, attributes: {}, listeners: {},
        addEventListener(type, listener) { this.listeners[type] = listener; },
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
    }, properties);
    const confirm = element({ disabled: available });
    const undo = element({ hidden: !available });
    const value = element({ textContent: available ? '' : '' });
    const status = element({ hidden: true });
    const control = element({ dataset: { updateUrl: '/lto/52/physical-plate' }, querySelector(selector) {
        return {
            '[data-confirm-physical-plate]': confirm, '[data-undo-physical-plate]': undo,
            '[data-physical-plate-status]': status, '[data-physical-plate-value]': value,
        }[selector];
    } });
    const requests = [], prompts = [];
    let reloads = 0;
    vm.runInNewContext(source, {
        document: { querySelectorAll() { return [control]; }, querySelector() { return { content: 'csrf' }; } },
        window: {
            GLSDialog: { async confirm(message, options) { prompts.push({ message, options }); return wait ? wait : approve; } },
            location: { reload() { reloads++; } },
        },
        async fetch(url, options) {
            requests.push({ url, ...options });
            if (response) return response;
            return { ok: true, async json() { return { has_physical_plate: JSON.parse(options.body).has_physical_plate }; } };
        },
    });
    return { confirm, undo, value, status, control, prompts, requests, get reloads() { return reloads; } };
}

test('saved plate Confirm uses the table modal, saves Yes and exposes Undo', async () => {
    const state = setup();
    await state.confirm.listeners.click();
    assert.equal(state.prompts[0].message, 'Physical Plate Available?');
    assert.equal(state.prompts[0].options.confirmText, 'Confirm');
    assert.equal(state.requests[0].url, '/lto/52/physical-plate');
    assert.equal(state.requests[0].headers['X-CSRF-TOKEN'], 'csrf');
    assert.deepEqual(JSON.parse(state.requests[0].body), { has_physical_plate: true, physical_plate_confirmed: true });
    assert.equal(state.confirm.disabled, true);
    assert.equal(state.undo.hidden, false);
    assert.equal(state.value.textContent, '');
    assert.equal(state.reloads, 1);
});

test('Undo saves No, re-enables Confirm and refreshes lifecycle and receipt state', async () => {
    const state = setup({ available: true });
    await state.undo.listeners.click();
    assert.deepEqual(JSON.parse(state.requests[0].body), { has_physical_plate: false, physical_plate_confirmed: true });
    assert.equal(state.prompts.length, 0);
    assert.equal(state.undo.hidden, true);
    assert.equal(state.confirm.disabled, false);
    assert.equal(state.value.textContent, 'No - Not yet available');
    assert.equal(state.reloads, 1);
});

test('cancelling Confirm does not save, reload or expose Undo', async () => {
    const state = setup({ approve: false });
    await state.confirm.listeners.click();
    assert.equal(state.requests.length, 0);
    assert.equal(state.reloads, 0);
    assert.equal(state.confirm.disabled, false);
    assert.equal(state.undo.hidden, true);
});

test('a pending confirmation ignores repeated clicks and preserves the current answer', async () => {
    let approve;
    const state = setup({ wait: new Promise(resolve => { approve = resolve; }) });
    const confirming = state.confirm.listeners.click();
    await state.confirm.listeners.click();
    assert.equal(state.prompts.length, 1);
    assert.equal(state.requests.length, 0);
    assert.equal(state.confirm.disabled, true);
    assert.equal(state.value.textContent, 'No - Not yet available');
    approve(true);
    await confirming;
    assert.equal(state.requests.length, 1);
});

test('failed Confirm and Undo preserve the saved answer and allow retry', async () => {
    for (const available of [false, true]) {
        const state = setup({ available, response: { ok: false, async json() { return { message: 'Please retry.' }; } } });
        await (available ? state.undo : state.confirm).listeners.click();
        assert.equal(state.status.textContent, 'Please retry.');
        assert.equal(state.confirm.disabled, available);
        assert.equal(state.undo.hidden, !available);
        assert.equal(state.undo.disabled, false);
        assert.equal(state.reloads, 0);
    }
});
