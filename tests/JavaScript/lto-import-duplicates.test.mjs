import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/lto-import-duplicates.js', import.meta.url), 'utf8');

function review({ allDuplicates = false, documents = false, unknown = false } = {}) {
    const element = () => ({
        style: {}, listeners: {}, focused: false,
        addEventListener(type, callback) { this.listeners[type] = callback; },
        focus() { this.focused = true; },
    });
    const cancel = element();
    const proceed = allDuplicates ? null : element();
    const modal = Object.assign(element(), { querySelector: () => cancel });
    const field = element();
    const docs = documents ? { scrollIntoView() {}, querySelector: () => field } : null;
    const unknownButton = element();
    const form = Object.assign(element(), {
        submitted: 0,
        requestSubmit() {
            const event = { prevented: false, preventDefault() { this.prevented = true; } };
            this.listeners.submit(event);
            if (!event.prevented) this.submitted++;
        },
    });
    const nodes = {
        duplicateImportModal: modal, confirmYanaImport: form, continueNonDuplicateImport: proceed,
        'closed-import-documents': docs, unrecognizedModal: unknown ? { style: {} } : null,
        unrecognizedContinue: unknownButton,
    };
    vm.runInNewContext(script, { document: {
        getElementById: id => nodes[id] || null,
        querySelectorAll: () => [],
    } });
    return { modal, form, proceed, cancel, field, unknownButton };
}

test('duplicate modal blocks submission until Continue is selected', () => {
    const page = review();
    assert.equal(page.modal.style.display, 'flex');
    page.form.requestSubmit();
    assert.equal(page.form.submitted, 0);
    page.proceed.listeners.click();
    assert.equal(page.modal.style.display, 'none');
    assert.equal(page.form.submitted, 1);
});

test('all-duplicate uploads cannot be submitted', () => {
    const page = review({ allDuplicates: true });
    page.form.requestSubmit();
    assert.equal(page.form.submitted, 0);
    assert.equal(page.cancel.focused, true);
});

test('Continue imports new YANA records without a legacy document step', () => {
    const page = review({ documents: true });
    page.proceed.listeners.click();
    assert.equal(page.field.focused, false);
    assert.equal(page.form.submitted, 1);
});

test('Continue imports YANA product descriptions without a legacy model dialog', () => {
    const page = review({ unknown: true });
    page.proceed.listeners.click();
    assert.equal(page.unknownButton.focused, false);
    assert.equal(page.form.submitted, 1);
});

test('View Duplicate toggles individual and all previously uploaded copy panels', () => {
    const makeNode = (props = {}) => ({
        style: {}, listeners: {}, dataset: {}, attributes: {}, hidden: false, textContent: '',
        addEventListener(type, callback) { this.listeners[type] = callback; },
        setAttribute(name, value) { this.attributes[name] = value; },
        focus() { this.focused = true; },
        scrollIntoView() { this.scrolled = true; },
        ...props,
    });
    const cancel = makeNode();
    const proceed = makeNode();
    const toggleAll = makeNode({ textContent: 'View Duplicates' });
    const rowBtn2 = makeNode({ dataset: { viewDuplicateRow: '2' }, textContent: 'View Duplicate' });
    const rowBtn3 = makeNode({ dataset: { viewDuplicateRow: '3' }, textContent: 'View Duplicate' });
    const panel2 = makeNode({ dataset: { duplicateCopyPanel: '2' }, hidden: true });
    const panel3 = makeNode({ dataset: { duplicateCopyPanel: '3' }, hidden: true });
    const tableTrigger = makeNode({ dataset: { focusDuplicateRow: '3' } });
    const modal = makeNode({
        querySelector: selector => (selector === '[form="cancelYanaImport"]' ? cancel : null),
        querySelectorAll: selector => ({
            '[data-view-duplicate-row]': [rowBtn2, rowBtn3],
            '[data-duplicate-copy-panel]': [panel2, panel3],
        }[selector] || []),
    });
    const form = makeNode({
        submitted: 0,
        requestSubmit() {
            const event = { prevented: false, preventDefault() { this.prevented = true; } };
            this.listeners.submit(event);
            if (!event.prevented) this.submitted++;
        },
    });
    const nodes = {
        duplicateImportModal: modal,
        confirmYanaImport: form,
        continueNonDuplicateImport: proceed,
        toggleAllDuplicateCopies: toggleAll,
    };
    vm.runInNewContext(script, {
        document: {
            getElementById: id => nodes[id] || null,
            querySelectorAll: selector => (selector === '[data-review-duplicates]' ? [tableTrigger] : []),
        },
    });

    assert.equal(panel2.hidden, true);
    assert.equal(panel3.hidden, true);
    rowBtn2.listeners.click();
    assert.equal(panel2.hidden, false);
    assert.equal(rowBtn2.textContent, 'Hide Duplicate');
    assert.equal(rowBtn2.attributes['aria-expanded'], 'true');
    assert.equal(toggleAll.textContent, 'View Duplicates');

    toggleAll.listeners.click();
    assert.equal(panel2.hidden, false);
    assert.equal(panel3.hidden, false);
    assert.equal(toggleAll.textContent, 'Hide Duplicates');
    assert.equal(toggleAll.attributes['aria-expanded'], 'true');

    toggleAll.listeners.click();
    assert.equal(panel2.hidden, true);
    assert.equal(panel3.hidden, true);
    assert.equal(toggleAll.textContent, 'View Duplicates');

    modal.style.display = 'none';
    tableTrigger.listeners.click();
    assert.equal(modal.style.display, 'flex');
    assert.equal(panel3.hidden, false);
    assert.equal(panel3.scrolled, true);
});
