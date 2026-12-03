import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>\s*\/\/ Undo a saved OR\/CR[^\n]*\n([\s\S]*?)<\/script>/)[1]
    .replace('@json((string) $rfp->id)', '"14"');
const event = () => ({ prevented: false, preventDefault() { this.prevented = true; } });
const settle = async () => new Promise(resolve => setImmediate(resolve));

function setup({ native = false, deferDraft = false, deferAlert = false, draftThrows = false, reloadThrows = false } = {}) {
    const calls = [], alerts = [], drafts = [];
    const settings = { finishDraft: null, finishAlert: null };
    const forms = [], buttons = [], zones = [];
    let reloads = 0;
    for (let index = 0; index < 4; index++) {
        const form = {
            id: 'undo-registration-document-' + index, action: '/rfp/14/documents/' + index + '/undo',
            dataset: { itemId: String(52 + Math.floor(index / 2)), docType: index % 2 ? 'certificate_of_registration' : 'official_receipt' },
            listeners: {}, addEventListener(type, listener) { this.listeners[type] = listener; },
            querySelector() { return { value: 'csrf' }; },
        };
        const zone = { error: { textContent: '', hidden: true }, attributes: {},
            setAttribute(name, value) { this.attributes[name] = value; }, querySelector() { return this.error; } };
        const button = { disabled: index === 3, textContent: 'Undo ' + index, dataset: {}, listeners: {},
            addEventListener(type, listener) { this.listeners[type] = listener; },
            getAttribute(name) { return name === 'form' ? form.id : null; }, closest() { return zone; } };
        forms.push(form); buttons.push(button); zones.push(zone);
    }
    const db = { close() {}, transaction() {
        const tx = { objectStore() { return { delete(key) { drafts.push(key); } }; } };
        queueMicrotask(() => tx.oncomplete?.());
        return tx;
    } };
    const fetch = (url, options) => new Promise((resolve, reject) => {
        calls.push({ url, options, reject, complete(result = { success: true }, ok = true) {
            resolve({ ok, async json() { return result; } });
        } });
    });
    class FormData { constructor(form) { this.form = form; } }
    const document = {
        readyState: 'complete', querySelectorAll() { return buttons; },
        getElementById(id) { return forms.find(form => form.id === id); },
        querySelector() { return { getAttribute() { return 'csrf'; } }; },
        addEventListener() {},
    };
    const window = {
        fetch: native ? undefined : fetch, FormData,
        location: { pathname: '/rfp/14', search: '', reload() {
            if (reloadThrows) throw new Error('Navigation failed.');
            reloads++;
        } },
        GLSRegistrationDrafts: { openDatabase() {
            if (draftThrows) throw new Error('Browser storage unavailable.');
            if (deferDraft) return new Promise(resolve => { settings.finishDraft = () => resolve(db); });
            return Promise.resolve(db);
        } },
        GLSDialog: { async alert(message, options) {
            alerts.push({ message, options });
            if (deferAlert) await new Promise(resolve => { settings.finishAlert = resolve; });
        } },
    };
    vm.runInNewContext(script, { document, window, fetch, FormData, history: { replaceState() {} }, setTimeout() {} });
    return { buttons, forms, zones, calls, alerts, drafts, settings, get reloads() { return reloads; } };
}

test('one Undo locks every other document Undo through server processing and cleanup until refresh', async () => {
    const state = setup({ deferDraft: true });
    const pending = state.buttons[0].listeners.click(event());
    assert.equal(state.calls.length, 1);
    assert.ok(state.buttons.every(button => button.disabled));
    assert.equal(state.buttons[0].textContent, 'Undoing…');

    for (const button of state.buttons) {
        const click = event();
        await button.listeners.click(click);
        assert.equal(click.prevented, true);
    }
    const submit = event();
    state.forms[2].listeners.submit(submit);
    assert.equal(submit.prevented, true);
    assert.equal(state.calls.length, 1);

    state.calls[0].complete();
    await settle();
    assert.ok(state.buttons.every(button => button.disabled));
    assert.equal(state.reloads, 0);
    state.settings.finishDraft();
    await pending;
    assert.equal(state.reloads, 1);
    assert.equal(state.alerts.length, 0);
    assert.ok(state.buttons.every(button => button.disabled));
    assert.equal(state.buttons[0].textContent, 'Undone');
    await state.buttons[1].listeners.click(event());
    assert.equal(state.calls.length, 1);
});

test('failed Undo keeps other buttons locked until its error closes, then restores their original states for retry', async () => {
    const state = setup({ deferAlert: true });
    const pending = state.buttons[0].listeners.click(event());
    state.calls[0].complete({ errors: { registration: ['Undo rejected.'] } }, false);
    await settle();
    assert.equal(state.alerts[0].message, 'Undo rejected.');
    assert.ok(state.buttons.every(button => button.disabled));
    await state.buttons[1].listeners.click(event());
    assert.equal(state.calls.length, 1);
    state.settings.finishAlert();
    await pending;
    assert.deepEqual(state.buttons.map(button => button.disabled), [false, false, false, true]);
    assert.deepEqual(state.buttons.map(button => button.textContent), ['Undo 0', 'Undo 1', 'Undo 2', 'Undo 3']);
    const retry = state.buttons[1].listeners.click(event());
    assert.equal(state.calls.length, 2);
    state.calls[1].complete();
    await retry;
    assert.equal(state.reloads, 1);
});

test('native form submissions also lock other Undo actions and reject overlapping submissions', async () => {
    const state = setup({ native: true });
    const click = event();
    await state.buttons[0].listeners.click(click);
    assert.equal(click.prevented, false);
    const first = event();
    state.forms[0].listeners.submit(first);
    assert.equal(first.prevented, false);
    assert.ok(state.buttons.every(button => button.disabled));
    const second = event();
    state.forms[1].listeners.submit(second);
    assert.equal(second.prevented, true);
    assert.equal(state.calls.length, 0);
});

test('draft storage failure cannot report an Undo error after the server removed the document', async () => {
    const state = setup({ draftThrows: true });
    const pending = state.buttons[0].listeners.click(event());
    state.calls[0].complete();
    await pending;
    assert.equal(state.reloads, 1);
    assert.equal(state.alerts.length, 0);
    assert.ok(state.buttons.every(button => button.disabled));
});

test('navigation failure after a successful Undo keeps stale buttons locked and asks for a refresh', async () => {
    const state = setup({ reloadThrows: true });
    const pending = state.buttons[0].listeners.click(event());
    state.calls[0].complete();
    await pending;
    assert.equal(state.alerts.length, 0);
    assert.ok(state.buttons.every(button => button.disabled));
    assert.match(state.zones[0].error.textContent, /Document removed.*Refresh/);
    assert.equal(state.zones[0].error.hidden, false);
});
