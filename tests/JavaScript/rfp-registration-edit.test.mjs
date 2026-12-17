import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const script = readFileSync(new URL('../../public/js/rfp-registration-edit.js', import.meta.url), 'utf8');
const originalCrScript = readFileSync(new URL('../../public/js/original-cr-confirmation.js', import.meta.url), 'utf8');

function setup({ storage = new Map(), ids = ['10', '11'], saved = true, plateAvailable = true, server = false, reopened = false } = {}) {
    const { window, document } = parseHTML(`<html><body>${[1, 2].map(id => `
        <form class="rfp-registration-upload" data-registration-edit-key="rfp:14:${id}"
              data-registration-saved="${saved}" data-registration-editing="false">
            <button data-undo-registration-document="official_receipt">Undo OR</button>
            <button data-undo-registration-document="certificate_of_registration">Undo CR</button>
            <input data-physical-plate-select value="${plateAvailable ? '1' : '0'}">
            <button data-confirm-physical-plate>Confirm</button>
            <button data-undo-physical-plate>Undo plate</button>
            <button data-vehicle-upload-submit disabled>Save Request</button>
            <button type="button" data-undo-registration-request>Undo Request</button>
            <p data-registration-edit-help></p>
        </form>`).join('')}</body></html>`);
    Object.defineProperty(window, 'sessionStorage', { configurable: true, value: {
        getItem(key) { return storage.get(key) ?? null; },
        setItem(key, value) { storage.set(key, value); },
        removeItem(key) { storage.delete(key); },
    } });
    const forms = [...document.querySelectorAll('form')];
    forms.forEach(form => { form.dataset.registrationDocumentIds = JSON.stringify(ids); });
    const requests = [];
    let reloads = 0;
    if (server) forms.forEach(form => {
        form.dataset.registrationReopenUrl = '/registration/reopen';
        form.dataset.registrationSaveUrl = '/registration/save';
        form.dataset.registrationReopened = String(reopened);
        form.dataset.itemId = '1';
    });
    window.location = { hash: '', reload() { reloads++; } };
    const fetch = async (url, options) => {
        requests.push({ url, options });
        return { ok: true, async json() { return { success: true }; } };
    };
    let changes = 0;
    document.addEventListener('rfp:registration-edit-state', () => { changes++; });
    vm.runInNewContext(script, { window, document, fetch, CustomEvent: window.CustomEvent });
    return { window, forms, storage, requests, get reloads() { return reloads; }, get changes() { return changes; } };
}

test('saved requests keep Save Request visible and hide document and plate Undo until Undo Request', () => {
    const state = setup();
    const [first, second] = state.forms;
    const docUndoButtons = form => [...form.querySelectorAll('[data-undo-registration-document]')];
    assert.ok(docUndoButtons(first).every(button => button.hidden && button.disabled));
    assert.equal(first.querySelector('[data-undo-physical-plate]').hidden, true);
    assert.equal(first.querySelector('[data-undo-physical-plate]').disabled, true);
    assert.equal(first.querySelector('[data-vehicle-upload-submit]').hidden, false);
    assert.equal(first.querySelector('[data-vehicle-upload-submit]').disabled, true);
    first.querySelector('[data-undo-registration-request]').click();
    assert.equal(first.dataset.registrationEditing, 'true');
    assert.ok(docUndoButtons(first).every(button => !button.hidden && !button.disabled));
    assert.ok(docUndoButtons(second).every(button => button.hidden && button.disabled));
    assert.equal(first.querySelector('[data-undo-physical-plate]').hidden, false);
    assert.equal(first.querySelector('[data-undo-physical-plate]').disabled, false);
    assert.equal(second.querySelector('[data-undo-physical-plate]').hidden, true);
    assert.equal(first.querySelector('[data-undo-registration-request]').hidden, true);
    assert.equal(state.changes, 3);
});

test('request editing survives document undo reloads and saving locks it again', () => {
    const state = setup();
    state.forms[0].querySelector('[data-undo-registration-request]').click();
    const reloaded = setup({ storage: state.storage, ids: ['11'], saved: false });
    assert.equal(reloaded.forms[0].dataset.registrationEditing, 'true');
    reloaded.window.GLSRfpRegistrationEdit.lock(reloaded.forms[0]);
    assert.equal(reloaded.forms[0].dataset.registrationEditing, 'false');
    assert.equal(reloaded.forms[0].querySelector('[data-vehicle-upload-submit]').disabled, true);
    assert.equal(state.storage.has('rfp:14:1'), false);
});

test('newly uploaded document IDs discard a previous editing unlock', () => {
    const state = setup();
    state.forms[0].querySelector('[data-undo-registration-request]').click();
    const reloaded = setup({ storage: state.storage, ids: ['12', '13'] });
    assert.equal(reloaded.forms[0].dataset.registrationEditing, 'false');
    assert.equal(reloaded.forms[0].querySelector('[data-undo-registration-request]').hidden, false);
});

test('unsaved requests retain their individual draft controls', () => {
    const state = setup({ ids: [], saved: false });
    assert.equal(state.forms[0].querySelector('[data-undo-registration-request]').hidden, true);
    assert.equal(state.forms[0].querySelector('[data-undo-registration-document]').hidden, false);
});

test('Undo Request enables the appropriate plate action for each saved answer', () => {
    for (const plateAvailable of [false, true]) {
        const state = setup({ plateAvailable });
        const form = state.forms[0];
        const confirm = form.querySelector('[data-confirm-physical-plate]');
        const undo = form.querySelector('[data-undo-physical-plate]');
        assert.equal(confirm.hidden, false);
        assert.equal(confirm.disabled, plateAvailable);
        form.querySelector('[data-undo-registration-request]').click();
        assert.equal(confirm.textContent, plateAvailable ? 'Yes' : 'Confirm');
        assert.equal(confirm.classList.contains('is-confirmed-yes'), plateAvailable);
        assert.equal(confirm.hidden, false);
        assert.equal(confirm.disabled, plateAvailable);
        assert.equal(undo.hidden, !plateAvailable);
        assert.equal((plateAvailable ? undo : confirm).disabled, false);
    }
});

test('Undo Request posts a real reopen action before refreshing the vehicle status', async () => {
    const state = setup({ server: true });
    state.forms[0].querySelector('[data-undo-registration-request]').click();
    assert.equal(state.forms[0].dataset.registrationEditing, 'false');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(state.requests.length, 1);
    assert.equal(state.requests[0].url, '/registration/reopen');
    assert.equal(state.requests[0].options.method, 'POST');
    assert.equal(state.reloads, 1);
});

test('server reopened state persists editing and Save Request posts the saved state', async () => {
    const state = setup({ server: true, reopened: true });
    assert.equal(state.forms[0].dataset.registrationEditing, 'true');
    const plateUndo = state.forms[0].querySelector('[data-undo-physical-plate]');
    assert.equal(plateUndo.hidden, false);
    assert.equal(plateUndo.disabled, false);
    await state.window.GLSRfpRegistrationEdit.save(state.forms[0]);
    assert.equal(state.requests[0].url, '/registration/save');
    assert.equal(state.forms[0].dataset.registrationEditing, 'false');
    assert.equal(plateUndo.hidden, true);
    assert.equal(plateUndo.disabled, true);
    assert.equal(state.reloads, 1);
});

test('Original CR can be confirmed before saving and stays visible as Confirmed after saving', async () => {
    const { window, forms } = setup({ saved: false });
    const [first] = forms;
    for (const [index, form] of forms.entries()) {
        form.insertAdjacentHTML('beforeend', `
            <div class="rfp-registration-confirmations">
                <div data-saved-original-cr data-update-url="/original-cr/${index}" data-original-cr-confirmed="false">
                    <button data-confirm-original-cr type="button">Confirm</button>
                    <button data-undo-original-cr type="button">Undo</button>
                    <span data-original-cr-status hidden></span>
                </div>
            </div>`);
    }
    const prompts = [];
    window.GLSDialog = { confirm: async message => {
        prompts.push(message);
        return prompts.length > 1;
    } };
    const requests = [];
    const fetch = async (url, options) => {
        requests.push(url);
        return { ok: true, async json() { return JSON.parse(options.body); } };
    };
    vm.runInNewContext(originalCrScript, { window, document: first.ownerDocument, fetch });

    const undo = first.querySelector('[data-undo-original-cr]');
    const confirm = first.querySelector('[data-confirm-original-cr]');
    assert.equal(confirm.disabled, false);
    assert.equal(undo.hidden, true);
    confirm.click();
    await new Promise(resolve => setImmediate(resolve));
    assert.match(prompts[0], /only to CNC for bank transmittal/);
    assert.deepEqual(requests, []);
    assert.equal(confirm.disabled, false);
    confirm.click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(undo.hidden, false);
    window.GLSRfpRegistrationEdit.lock(first);
    assert.equal(confirm.textContent, 'Yes');
    assert.equal(confirm.classList.contains('is-confirmed-yes'), true);
    assert.equal(confirm.hidden, false);
    assert.equal(confirm.disabled, true);
    assert.equal(undo.hidden, true);
    confirm.click();
    undo.click();
    assert.deepEqual(requests, ['/original-cr/0']);
    first.querySelector('[data-undo-registration-request]').click();
    undo.click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(confirm.textContent, 'Confirm');
    assert.equal(confirm.disabled, false);
    assert.equal(undo.hidden, true);
    window.GLSRfpRegistrationEdit.lock(first);
    assert.equal(confirm.textContent, 'Confirm');
    assert.equal(confirm.hidden, false);
    assert.equal(confirm.disabled, true);
    confirm.click();

    assert.deepEqual(requests, ['/original-cr/0', '/original-cr/0']);
});
