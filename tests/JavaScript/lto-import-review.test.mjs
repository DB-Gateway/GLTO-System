import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/lto-import-review.js', import.meta.url), 'utf8');
const duplicates = readFileSync(new URL('../../public/js/lto-import-duplicates.js', import.meta.url), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

function element(properties = {}) {
    const classes = new Set();
    return Object.assign({
        listeners: {}, dataset: {}, attributes: {}, hidden: false, disabled: false,
        classList: { add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name) },
        addEventListener(type, callback) { (this.listeners[type] ||= []).push(callback); },
        dispatch(type, event = {}) { (this.listeners[type] || []).forEach(callback => callback(event)); return event; },
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; },
        focus() { this.focused = true; },
        scrollIntoView() { this.scrolled = true; },
    }, properties);
}

function page({ duplicate = false, nativeDialog = true, missingForm = false } = {}) {
    const button = element();
    const notice = element({ hidden: true });
    const message = element();
    const loading = element({
        open: false, opens: 0,
        showModal: nativeDialog ? function () { this.open = true; this.opens++; } : undefined,
        close() { this.open = false; },
    });
    const form = element({
        submitted: 0, dataset: { importActivityUrl: '/lto/import/activity' },
        requestSubmit() {
            const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
            this.dispatch('submit', event);
            if (!event.defaultPrevented) this.submitted++;
            return event;
        },
    });
    const cancel = element();
    const proceed = element();
    const modal = element({ style: {}, querySelector: () => cancel });
    const nodes = {
        confirmYanaImport: missingForm ? null : form, confirmYanaImportButton: button,
        'lto-review-concurrency-alert': notice, 'lto-review-concurrency-message': message,
        'confirm-import-loading-modal': loading, duplicateImportModal: duplicate ? modal : null,
        continueNonDuplicateImport: proceed,
    };
    const state = { activity: { in_conflict: false }, requests: [], cleared: [] };
    const window = element();
    const context = vm.createContext({
        document: { getElementById: id => nodes[id] || null, querySelectorAll: () => [] },
        window,
        fetch: async url => {
            state.requests.push(url);
            return { ok: true, json: async () => state.activity };
        },
        setInterval: callback => { state.poll = callback; return 12; },
        clearInterval: id => state.cleared.push(id),
    });
    if (duplicate) vm.runInContext(duplicates, context);
    vm.runInContext(script, context);
    return { button, notice, message, form, loading, modal, proceed, window, state };
}

test('YANA confirmation submits once and shows progress without document uploads', async () => {
    const app = page();
    await settle();
    assert.equal(app.form.requestSubmit().defaultPrevented, false);
    assert.equal(app.form.submitted, 1);
    assert.equal(app.button.disabled, true);
    assert.equal(app.loading.open, true);
    assert.equal(app.form.attributes['aria-busy'], 'true');
    assert.equal(app.form.requestSubmit().defaultPrevented, true);
    assert.equal(app.form.submitted, 1);
    assert.equal(app.loading.opens, 1);
    assert.deepEqual(app.state.requests, ['/lto/import/activity']);
});

test('duplicate review keeps loading hidden until the user continues', async () => {
    const app = page({ duplicate: true });
    await settle();
    assert.equal(app.modal.style.display, 'flex');
    assert.equal(app.form.requestSubmit().defaultPrevented, true);
    assert.equal(app.loading.open, false);
    assert.equal(app.button.disabled, false);
    app.proceed.dispatch('click');
    assert.equal(app.modal.style.display, 'none');
    assert.equal(app.form.submitted, 1);
    assert.equal(app.loading.open, true);
});

test('an area import conflict prevents submission until the area is available', async () => {
    const app = page();
    await settle();
    app.state.activity = { in_conflict: true, area: 'NCR', conflict: { user_name: 'Staff B', action: 'importing' } };
    await app.state.poll();
    assert.equal(app.notice.hidden, false);
    assert.match(app.message.textContent, /Staff B.*NCR/);
    assert.equal(app.button.disabled, true);
    assert.equal(app.form.requestSubmit().defaultPrevented, true);
    assert.equal(app.notice.scrolled, true);
    assert.equal(app.loading.open, false);
    app.state.activity = { in_conflict: false };
    app.window.dispatch('focus');
    await settle();
    assert.equal(app.notice.hidden, true);
    assert.equal(app.button.disabled, false);
    assert.equal(app.form.requestSubmit().defaultPrevented, false);
});

test('polling does not re-enable a submit button while importing', async () => {
    const app = page();
    await settle();
    app.form.requestSubmit();
    const count = app.state.requests.length;
    await app.state.poll();
    assert.equal(app.button.disabled, true);
    assert.equal(app.state.requests.length, count);
    const cancel = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    app.loading.dispatch('cancel', cancel);
    assert.equal(cancel.defaultPrevented, true);
});

test('history navigation restores confirmation controls and clears loading', async () => {
    const app = page({ nativeDialog: false });
    await settle();
    app.form.requestSubmit();
    assert.equal(app.loading.classList.contains('is-active'), true);
    app.window.dispatch('pageshow');
    await settle();
    assert.equal(app.button.disabled, false);
    assert.equal(app.loading.classList.contains('is-active'), false);
    assert.equal(app.form.attributes['aria-busy'], undefined);
    app.window.dispatch('pagehide');
    assert.deepEqual(app.state.cleared, [12]);
});

test('script is safe on pages without an import confirmation form', () => {
    const app = page({ missingForm: true });
    assert.deepEqual(app.state.requests, []);
    assert.equal(app.state.poll, undefined);
});

