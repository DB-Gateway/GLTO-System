import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/transfer-resolution.js', import.meta.url), 'utf8');

function resolution({ present = true, reopen = false } = {}) {
    const control = () => ({
        listeners: {}, focused: 0,
        addEventListener(name, listener) { this.listeners[name] = listener; },
        focus() { this.focused++; },
    });
    const opener = control();
    const close = control();
    const remarks = { ...control(), value: 'New correction remarks' };
    const modal = {
        ...control(), open: false, showCount: 0,
        showModal() { this.open = true; this.showCount++; },
        close() { this.open = false; this.listeners.close?.(); },
        hasAttribute(name) { return name === 'data-reopen' && reopen; },
        querySelector(selector) { return selector === 'textarea' ? remarks : null; },
        querySelectorAll(selector) { return selector === '[data-transfer-resolution-close]' ? [close] : []; },
    };
    vm.runInNewContext(script, {
        document: {
            querySelector(selector) {
                return selector === '[data-transfer-resolution-modal]' ? (present ? modal : null)
                    : (selector === '[data-transfer-resolution-open]' ? opener : null);
            },
            querySelectorAll(selector) { return selector === '[data-transfer-resolution-open]' ? [opener] : []; },
        },
    });
    return { opener, close, remarks, modal };
}

test('read-only transfer pages have no resolution dialog behavior', () => {
    const page = resolution({ present: false });
    assert.equal(page.opener.listeners.click, undefined);
    assert.equal(page.modal.showCount, 0);
});

test('fix and continue opens one dialog and focuses the new remarks field', () => {
    const page = resolution();
    page.opener.listeners.click();
    assert.equal(page.modal.open, true);
    assert.equal(page.modal.showCount, 1);
    assert.equal(page.remarks.focused, 1);
    page.opener.listeners.click();
    assert.equal(page.modal.showCount, 1);
});

test('back and native dialog close restore focus while retaining correction input', () => {
    const page = resolution();
    page.opener.listeners.click();
    page.close.listeners.click();
    assert.equal(page.modal.open, false);
    assert.equal(page.opener.focused, 1);
    assert.equal(page.remarks.value, 'New correction remarks');
    page.opener.listeners.click();
    page.modal.close();
    assert.equal(page.opener.focused, 2);
    assert.equal(page.modal.showCount, 2);
});

test('server validation errors reopen the correction dialog and focus its remarks', () => {
    const page = resolution({ reopen: true });
    assert.equal(page.modal.open, true);
    assert.equal(page.modal.showCount, 1);
    assert.equal(page.remarks.focused, 1);
    page.close.listeners.click();
    assert.equal(page.opener.focused, 1);
});
