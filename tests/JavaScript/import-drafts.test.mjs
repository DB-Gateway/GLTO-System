import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/import-drafts.js', import.meta.url), 'utf8');

function setup({ duplicate = true, withControl = true } = {}) {
    const document = new EventTarget();
    const trigger = { focus() { document.activeElement = this; } };
    const close = new EventTarget();
    const continueLink = {
        href: '/lto/import/review?token=existing-draft',
        focus() { document.activeElement = this; },
    };
    const existing = { querySelector: () => continueLink };
    const control = {
        open: duplicate,
        contains: target => [trigger, close, continueLink].includes(target),
        querySelector: selector => ({
            summary: trigger,
            '[data-close-import-drafts]': close,
            '[data-existing-import-draft]': duplicate ? existing : null,
        })[selector] || null,
    };
    const prompts = [];
    const navigations = [];
    let settle;
    const window = {
        GLSDialog: {
            confirm(message, options) {
                prompts.push({ message, options });
                return new Promise(resolve => { settle = resolve; });
            },
        },
        location: { assign: url => navigations.push(url) },
    };
    document.querySelector = () => withControl ? control : null;
    vm.runInNewContext(script, { document, window });
    return { document, control, trigger, close, continueLink, prompts, navigations, settle };
}

test('duplicate upload opens the saved draft panel and asks whether to continue', () => {
    const page = setup();
    assert.equal(page.control.open, true);
    assert.equal(page.document.activeElement, page.continueLink);
    assert.equal(page.prompts.length, 1);
    assert.match(page.prompts[0].message, /filename already exists/);
    assert.equal(page.prompts[0].options.confirmText, 'Continue existing draft');
    assert.equal(page.prompts[0].options.cancelText, 'Not now');
    assert.deepEqual(page.navigations, []);
});

test('accepting resumes the saved token instead of submitting another upload', async () => {
    const page = setup();
    page.settle(true);
    await Promise.resolve();
    assert.deepEqual(page.navigations, [page.continueLink.href]);
});

test('declining keeps the matching draft visible without navigating', async () => {
    const page = setup();
    // The page outside-click listener may run when the system dialog is dismissed.
    page.control.open = false;
    page.settle(false);
    await Promise.resolve();
    assert.deepEqual(page.navigations, []);
    assert.equal(page.control.open, true);
    assert.equal(page.document.activeElement, page.continueLink);
});

test('normal draft lists do not prompt and still close with Escape', () => {
    const page = setup({ duplicate: false });
    assert.deepEqual(page.prompts, []);
    page.control.open = true;
    const event = new Event('keydown', { cancelable: true });
    Object.assign(event, { key: 'Escape' });
    page.document.dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(page.control.open, false);
    assert.equal(page.document.activeElement, page.trigger);
});

test('pages without a draft panel remain unaffected', () => {
    assert.deepEqual(setup({ withControl: false }).prompts, []);
});
