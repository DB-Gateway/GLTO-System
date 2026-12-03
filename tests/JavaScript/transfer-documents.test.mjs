import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/transfer-documents.js', import.meta.url), 'utf8');

function picker(files = [], existingCount = 0) {
    const element = () => ({
        children: [], style: {}, listeners: {}, attributes: {},
        append(child) { this.children.push(child); },
        replaceChildren() { this.children = []; },
        addEventListener(type, handler) { this.listeners[type] = handler; },
        setAttribute(name, value) { this.attributes[name] = value; },
        focus() { this.focused = true; },
    });
    const input = Object.assign(element(), {
        files, dataset: { maxFiles: '10', maxSize: String(10 * 1024 * 1024), existingCount: String(existingCount) },
        accept: '.pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx',
        setCustomValidity(message) { this.validationMessage = message; },
    });
    const removalInputs = Array.from({ length: existingCount }, () => Object.assign(element(), { name: 'remove_documents[]', checked: false }));
    input.form = Object.assign(element(), { elements: removalInputs });
    const count = element();
    const list = element();
    const error = element();
    const nodes = { 'input[type="file"]': input, '[data-document-count]': count, '[data-document-list]': list, '[data-document-error]': error };
    const container = { querySelector: selector => nodes[selector] };
    vm.runInNewContext(script, {
        document: { querySelectorAll: () => [container], createElement: element },
        DataTransfer: class {
            files = [];
            items = { add: file => this.files.push(file) };
        },
    });
    return { input, count, list, error, removalInputs };
}

const file = (name = 'support.pdf', size = 1024) => ({ name, size });

test('documents are optional and ten documents are accepted', () => {
    const empty = picker();
    assert.equal(empty.input.validationMessage, '');
    assert.equal(empty.count.textContent, '0 of 10 documents selected');
    const full = picker(Array.from({ length: 10 }, () => file()));
    assert.equal(full.input.validationMessage, '');
    assert.equal(full.error.hidden, true);
    assert.equal(full.list.children.length, 10);
});

test('eleven documents block submission until an extra document is removed', () => {
    const page = picker(Array.from({ length: 11 }, () => file()));
    assert.match(page.input.validationMessage, /up to 10/);
    assert.equal(page.error.hidden, false);
    page.list.children[0].children[1].listeners.click();
    assert.equal(page.input.files.length, 10);
    assert.equal(page.input.validationMessage, '');
    assert.equal(page.input.attributes['aria-invalid'], 'false');
    assert.equal(page.count.textContent, '10 of 10 documents selected');
});

test('file size boundary is enforced', () => {
    assert.equal(picker([file('limit.pdf', 10 * 1024 * 1024)]).input.validationMessage, '');
    assert.match(picker([file('large.pdf', 10 * 1024 * 1024 + 1)]).input.validationMessage, /10 MB/);
});

test('unsupported extensions are rejected and business documents are accepted', () => {
    assert.match(picker([file('script.php')]).input.validationMessage, /Choose PDF/);
    const allowed = ['scan.JPG', 'scan.jpeg', 'scan.png', 'letter.doc', 'letter.DOCX', 'cost.xls', 'cost.xlsx'];
    assert.equal(picker(allowed.map(name => file(name))).input.validationMessage, '');
});

test('removing a selected file preserves the other files and clears its error', () => {
    const page = picker([file('keep.pdf'), file('remove.exe'), file('keep.docx')]);
    page.list.children[1].children[1].listeners.click();
    assert.deepEqual(Array.from(page.input.files, selected => selected.name), ['keep.pdf', 'keep.docx']);
    assert.equal(page.input.validationMessage, '');
    assert.equal(page.error.hidden, true);
});

test('filenames are displayed as text', () => {
    const page = picker([file('<img src=x onerror=alert(1)>.pdf')]);
    assert.equal(page.list.children[0].children[0].textContent, '<img src=x onerror=alert(1)>.pdf (1.0 KB)');
});

test('rejected transfers count retained documents together with new attachments', () => {
    const page = picker([file('replacement.pdf'), file('extra.pdf')], 9);
    assert.match(page.input.validationMessage, /Remove 1/);
    assert.equal(page.count.textContent, '9 existing + 2 new of 10 documents');
    page.removalInputs[0].checked = true;
    page.removalInputs[0].listeners.change();
    assert.equal(page.input.validationMessage, '');
    assert.equal(page.count.textContent, '8 existing + 2 new of 10 documents');
    page.removalInputs[0].checked = false;
    page.removalInputs[0].listeners.change();
    assert.match(page.input.validationMessage, /Remove 1/);
});
