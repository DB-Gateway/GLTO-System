import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/unified-processing.js', import.meta.url), 'utf8');

class Element extends EventTarget {
    constructor(document, attributes = {}) {
        super();
        Object.assign(this, { document, dataset: {}, hidden: false, value: '', textContent: '', children: [], attributes: {}, ...attributes });
        const classes = new Set();
        this.classList = {
            add: name => classes.add(name),
            remove: name => classes.delete(name),
            contains: name => classes.has(name),
        };
    }

    focus() { this.document.activeElement = this; }
    click() { this.focus(); this.dispatchEvent(new Event('click')); }
    setAttribute(name, value) { this.attributes[name] = value; }
    getClientRects() { return this.hidden ? [] : [{}]; }
    contains(element) { return this === element || this.children.some(child => child.contains(element)); }
    closest() { return this.parent || null; }
    querySelector(selector) { return this.selectors?.[selector] || null; }
    querySelectorAll(selector) { return this.allSelectors?.[selector] || []; }
}

function setup({ automatic = true, search = '', withPresets = false } = {}) {
    const document = new EventTarget();
    const element = attributes => new Element(document, attributes);
    const trigger = element({ dataset: { openDialog: 'importModal' } });
    document.activeElement = trigger;
    const importClose = element();
    const upload = element();
    const importModal = element({ id: 'importModal', children: [importClose, upload] });
    const errorClose = element();
    const reupload = element({ dataset: { openDialog: 'importModal' } });
    const heading = element();
    const errorModal = element({ id: 'importErrorsModal', children: [heading, errorClose, reupload] });
    for (const modal of [importModal, errorModal]) {
        modal.children.forEach(child => { child.parent = modal; });
        modal.allSelectors = new Proxy({}, { get: () => modal.children.filter(child => child !== heading) });
    }
    importModal.selectors = { 'input:not([type=hidden]), select, textarea, button': upload };
    errorModal.selectors = { '[data-modal-autofocus]': heading };
    const dialogs = [importModal, errorModal];

    const brand = element();
    const area = element();
    const count = element();
    const empty = element();
    const entries = [
        element({ dataset: { brand: 'HONDA', area: 'NCR' } }),
        element({ dataset: { brand: 'HONDA', area: 'CEBU' } }),
        element({ dataset: { brand: 'VINFAST', area: 'CEBU' } }),
    ];
    const groups = [element(), element()];
    groups[0].allSelectors = { '[data-import-preset-entry]': [entries[0]] };
    groups[1].allSelectors = { '[data-import-preset-entry]': entries.slice(1) };
    const presets = element({
        selectors: {
            '[data-import-preset-brand]': brand,
            '[data-import-preset-area]': area,
            '[data-import-preset-count]': count,
            '[data-import-preset-empty]': empty,
        },
        allSelectors: {
            '[data-import-preset-entry]': entries,
            '[data-import-preset-group]': groups,
        },
    });
    document.getElementById = id => dialogs.find(dialog => dialog.id === id) || null;
    document.querySelectorAll = selector => ({
        '[data-open-dialog]': [trigger, reupload],
        '[data-close-dialog]': [importClose, errorClose],
        '.gls-modal': dialogs,
        '.gls-modal.open': dialogs.filter(dialog => dialog.classList.contains('open')),
        '[data-import-presets]': withPresets ? [presets] : [],
    })[selector] || [];
    document.querySelector = selector => {
        if (selector === '[data-auto-open-dialog]') return automatic ? errorModal : null;
        if (selector === '.gls-modal.open') return dialogs.find(dialog => dialog.classList.contains('open')) || null;
        return null;
    };
    vm.runInNewContext(script, { document, window: { location: { search } }, URLSearchParams, WeakMap, Event });
    const key = (key, shiftKey = false) => {
        const event = new Event('keydown', { cancelable: true });
        Object.assign(event, { key, shiftKey });
        document.dispatchEvent(event);
        return event;
    };
    return { document, trigger, importClose, importModal, errorClose, errorModal, reupload, heading, upload, key, brand, area, count, empty, entries, groups };
}

test('failed upload auto-opens its error dialog before any open-import URL request', () => {
    const state = setup({ search: '?open_import=1' });
    assert.equal(state.errorModal.classList.contains('open'), true);
    assert.equal(state.errorModal.attributes['aria-hidden'], 'false');
    assert.equal(state.importModal.classList.contains('open'), false);
    assert.equal(state.document.activeElement, state.heading);
});

test('error modal contains keyboard focus and Escape returns focus to the opener', () => {
    const state = setup();
    assert.equal(state.key('Tab').defaultPrevented, true);
    assert.equal(state.document.activeElement, state.errorClose);
    state.key('Tab', true);
    assert.equal(state.document.activeElement, state.reupload);
    state.key('Tab');
    assert.equal(state.document.activeElement, state.errorClose);
    state.key('Escape');
    assert.equal(state.errorModal.classList.contains('open'), false);
    assert.equal(state.errorModal.attributes['aria-hidden'], 'true');
    assert.equal(state.document.activeElement, state.trigger);
});

test('reupload switches from the error modal to import and preserves the original return focus', () => {
    const state = setup();
    state.reupload.click();
    assert.equal(state.errorModal.classList.contains('open'), false);
    assert.equal(state.importModal.classList.contains('open'), true);
    assert.equal(state.document.activeElement, state.upload);
    state.importClose.click();
    assert.equal(state.importModal.classList.contains('open'), false);
    assert.equal(state.document.activeElement, state.trigger);
});

test('import modal opens from the URL trigger, ignores backdrop clicks, and closes from its button', () => {
    const state = setup({ automatic: false, search: '?open_import=1' });
    assert.equal(state.importModal.classList.contains('open'), true);
    state.importModal.dispatchEvent(new Event('click'));
    assert.equal(state.importModal.classList.contains('open'), true);
    state.importClose.click();
    assert.equal(state.importModal.classList.contains('open'), false);
    assert.equal(state.document.activeElement, state.trigger);
});

test('website presets filter by both brand and area, with an empty state for invalid combinations', () => {
    const state = setup({ automatic: false, withPresets: true });
    assert.equal(state.count.textContent, '3 approved branches');
    state.brand.value = 'HONDA';
    state.brand.dispatchEvent(new Event('change'));
    assert.equal(state.count.textContent, '2 approved branches');
    assert.deepEqual(state.entries.map(entry => entry.hidden), [false, false, true]);
    assert.equal(state.groups[0].open, true);
    state.area.value = 'CEBU';
    state.area.dispatchEvent(new Event('change'));
    assert.equal(state.count.textContent, '1 approved branch');
    assert.deepEqual(state.entries.map(entry => entry.hidden), [true, false, true]);
    assert.equal(state.groups[0].hidden, true);
    state.brand.value = 'MITSUBISHI';
    state.brand.dispatchEvent(new Event('change'));
    assert.equal(state.count.textContent, '0 approved branches');
    assert.equal(state.empty.hidden, false);
    state.brand.value = '';
    state.area.value = '';
    state.area.dispatchEvent(new Event('change'));
    assert.equal(state.count.textContent, '3 approved branches');
    assert.equal(state.empty.hidden, true);
});
