import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/lto-import-review.js', import.meta.url), 'utf8');

function setupPage() {
    const makeNode = (props = {}) => ({
        style: {},
        listeners: {},
        dataset: {},
        hidden: false,
        focused: false,
        addEventListener(type, cb) { this.listeners[type] = cb; },
        focus() { this.focused = true; },
        ...props,
    });

    const opener = makeNode();
    const closer = makeNode();
    const modal = makeNode({
        hidden: true,
        querySelectorAll: selector => (selector === '[data-close-unmatched-modal]' ? [closer] : []),
    });

    const nodes = {
        unmatchedVariantsModal: modal,
        closeUnmatchedVariantsModal: closer,
    };

    vm.runInNewContext(script, {
        document: {
            readyState: 'complete',
            activeElement: opener,
            getElementById: id => nodes[id] || null,
            querySelectorAll: selector => (selector === '[data-open-unmatched-modal]' ? [opener] : []),
            addEventListener() {},
        },
        window: {
            addEventListener() {},
            setInterval: () => 1,
            clearInterval() {},
            setTimeout: () => 1,
            clearTimeout() {},
        },
        setInterval: () => 1,
        clearInterval() {},
    });

    return { opener, closer, modal };
}

test('unmatched variants modal opens from button and closes via close button, backdrop, or Escape', () => {
    const { opener, closer, modal } = setupPage();

    assert.equal(modal.hidden, true);

    // Open via button
    opener.listeners.click();
    assert.equal(modal.hidden, false);
    assert.equal(modal.style.display, 'flex');
    assert.equal(closer.focused, true);

    // Close via Close button
    closer.listeners.click();
    assert.equal(modal.hidden, true);
    assert.equal(modal.style.display, 'none');
    assert.equal(opener.focused, true);

    // Reopen and close via backdrop click
    opener.focused = false;
    opener.listeners.click();
    assert.equal(modal.hidden, false);
    modal.listeners.click({ target: modal });
    assert.equal(modal.hidden, true);
    assert.equal(opener.focused, true);

    // Reopen and close via Escape key
    opener.focused = false;
    opener.listeners.click();
    assert.equal(modal.hidden, false);
    let prevented = false;
    modal.listeners.keydown({ key: 'Escape', preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(modal.hidden, true);
    assert.equal(opener.focused, true);
});
