import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML, Event } from 'linkedom';

const uploadFeedbackScript = readFileSync(new URL('../../public/js/upload-feedback.js', import.meta.url), 'utf8');
const systemDialogsView = readFileSync(new URL('../../resources/views/layouts/system-dialogs.blade.php', import.meta.url), 'utf8');
const rfpRegView = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const ltoImportedView = readFileSync(new URL('../../resources/views/lto/_imported-registration.blade.php', import.meta.url), 'utf8');
const importReviewView = readFileSync(new URL('../../resources/views/lto/import-review.blade.php', import.meta.url), 'utf8');
const feesView = readFileSync(new URL('../../resources/views/fees/index.blade.php', import.meta.url), 'utf8');
const manualEntryScript = readFileSync(new URL('../../public/js/lto-manual-entry.js', import.meta.url), 'utf8');

function mountEnv(html = '<!doctype html><html><body><button id="pageBtn">Click me</button></body></html>') {
    const { document } = parseHTML(html);
    let now = 5000;
    let nextTimer = 1;
    const timers = new Map();

    const fakeSetTimeout = (cb, delay = 0) => {
        const id = nextTimer++;
        timers.set(id, { kind: 'timeout', cb, at: now + Math.max(0, Number(delay) || 0) });
        return id;
    };
    const fakeClearTimeout = id => timers.delete(id);
    const fakeSetInterval = (cb, delay = 45) => {
        const id = nextTimer++;
        const d = Math.max(10, Number(delay) || 45);
        timers.set(id, { kind: 'interval', cb, at: now + d, delay: d });
        return id;
    };
    const fakeClearInterval = id => timers.delete(id);

    // Patch <dialog> showModal/close on linkedom elements.
    const patchDialog = el => {
        if (!el || el.tagName?.toUpperCase() !== 'DIALOG' || el._dialogPatched) return el;
        el._dialogPatched = true;
        Object.defineProperty(el, 'open', {
            get() { return el.hasAttribute('open'); },
            set(val) {
                if (val) el.setAttribute('open', '');
                else el.removeAttribute('open');
            },
            configurable: true,
        });
        el.showModal = () => { el.open = true; };
        el.close = () => { el.open = false; };
        return el;
    };

    const origCreateElement = document.createElement.bind(document);
    document.createElement = tag => patchDialog(origCreateElement(tag));
    document.querySelectorAll('dialog').forEach(patchDialog);

    class FakeDate extends Date { static now() { return now; } }

    const winListeners = new Map();
    const window = {
        document,
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        setInterval: fakeSetInterval,
        clearInterval: fakeClearInterval,
        addEventListener(type, cb) {
            if (!winListeners.has(type)) winListeners.set(type, new Set());
            winListeners.get(type).add(cb);
        },
        removeEventListener(type, cb) {
            winListeners.get(type)?.delete(cb);
        },
        dispatchEvent(event) {
            for (const cb of [...(winListeners.get(event.type) || [])]) cb(event);
            return !event.defaultPrevented;
        },
    };

    const context = vm.createContext({
        window,
        document,
        Date: FakeDate,
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        setInterval: fakeSetInterval,
        clearInterval: fakeClearInterval,
        queueMicrotask,
        Event,
        Promise,
        Math,
        Number,
        Array,
        Object,
        console,
    });

    vm.runInContext(uploadFeedbackScript, context);

    function advance(ms) {
        const end = now + ms;
        for (;;) {
            const next = [...timers.entries()]
                .filter(([, entry]) => entry.at <= end)
                .sort((a, b) => a[1].at - b[1].at)[0];
            if (!next) break;
            const [id, entry] = next;
            now = entry.at;
            if (entry.kind === 'timeout') {
                timers.delete(id);
            } else {
                entry.at = now + entry.delay;
            }
            entry.cb();
        }
        now = end;
    }

    return { window, document, api: window.GLSUploadFeedback, advance, timers };
}

test('system-dialogs layout loads upload-feedback CSS and JS globally', () => {
    assert.match(systemDialogsView, /css\/upload-feedback\.css/);
    assert.match(systemDialogsView, /js\/upload-feedback\.js/);
});

test('upload modals omit the removed gls-upload-graphic banner while manual entry wires into GLSUploadFeedback', () => {
    assert.doesNotMatch(rfpRegView, /gls-upload-graphic/);
    assert.doesNotMatch(ltoImportedView, /gls-upload-graphic/);
    assert.doesNotMatch(importReviewView, /gls-upload-graphic/);
    assert.doesNotMatch(feesView, /gls-upload-graphic/);
    assert.doesNotMatch(uploadFeedbackScript, /gls-upload-graphic/);
    assert.match(manualEntryScript, /window\.GLSUploadFeedback\?\.open/);
});

test('clicking outside an open RFP upload modal shows the bottom-left wait toast modal inside the top-layer dialog', () => {
    const env = mountEnv(`<!doctype html><html><body>
        <button id="outsideBtn">Other website action</button>
        <dialog id="rfp-upload-progress-modal" class="rfp-upload-progress-modal" open>
            <div class="closed-import-upload-card">
                <button type="button" id="rfp-upload-minimize-btn">−</button>
                <button type="button" id="rfp-upload-cancel-btn">Stop Upload</button>
            </div>
        </dialog>
    </body></html>`);

    const dialog = env.document.getElementById('rfp-upload-progress-modal');
    const stopBtn = env.document.getElementById('rfp-upload-cancel-btn');
    const outsideBtn = env.document.getElementById('outsideBtn');

    // Clicking inside the upload card (e.g. Stop Upload) must remain permitted and NOT show the wait toast.
    let stopClicked = false;
    stopBtn.addEventListener('click', () => { stopClicked = true; });
    const innerEvent = new Event('click', { bubbles: true, cancelable: true });
    stopBtn.dispatchEvent(innerEvent);
    assert.equal(innerEvent.defaultPrevented, false);
    assert.equal(stopClicked, true);
    assert.equal(env.document.getElementById('gls-upload-wait-toast'), null);

    // Clicking the dialog backdrop (outside the card) blocks interaction and displays the bottom-left toast modal.
    const backdropEvent = new Event('click', { bubbles: true, cancelable: true });
    dialog.dispatchEvent(backdropEvent);
    assert.equal(backdropEvent.defaultPrevented, true);

    const toast = env.document.getElementById('gls-upload-wait-toast');
    assert.ok(toast, 'wait toast modal should be created');
    assert.equal(toast.hidden, false);
    assert.equal(toast.classList.contains('is-visible'), true);
    assert.equal(toast.parentNode, dialog, 'toast should mount inside the open top-layer dialog so it renders above backdrop and stays interactive');
    assert.match(toast.textContent, /Upload in progress/);
    assert.match(toast.textContent, /Gateway New Vehicle Registration System/);

    // Clicking another element on the website is also prevented and keeps the toast visible.
    const outsideEvent = new Event('click', { bubbles: true, cancelable: true });
    outsideBtn.dispatchEvent(outsideEvent);
    assert.equal(outsideEvent.defaultPrevented, true);
    assert.equal(toast.hidden, false);

    // Dismissing via the close button hides the toast cleanly.
    const closeBtn = toast.querySelector('[data-upload-toast-close]');
    closeBtn.dispatchEvent(new Event('click', { bubbles: true, cancelable: true }));
    assert.equal(toast.hidden, true);
    assert.equal(toast.parentNode, env.document.body);
});

test('wait toast auto-dismisses after 3.8 seconds and hides immediately on upload close', () => {
    const env = mountEnv();
    const session = env.api.open({
        title: 'Uploading Signed printed receipt',
        files: [{ name: 'receipt.pdf', size: 204800, meta: 'Signed printed receipt' }],
    });

    const pageBtn = env.document.getElementById('pageBtn');
    const clickEv = new Event('click', { bubbles: true, cancelable: true });
    pageBtn.dispatchEvent(clickEv);
    assert.equal(clickEv.defaultPrevented, true);

    const toast = env.document.getElementById('gls-upload-wait-toast');
    assert.equal(toast.hidden, false);

    env.advance(3500);
    assert.equal(toast.hidden, false);
    env.advance(400);
    assert.equal(toast.hidden, true);

    // Re-trigger and verify closing the upload modal immediately hides the toast.
    pageBtn.dispatchEvent(new Event('click', { bubbles: true, cancelable: true }));
    assert.equal(toast.hidden, false);
    session.close();
    assert.equal(toast.hidden, true);
    assert.equal(env.api.active, false);
});

test('submitting dealer receipt or any multipart form with a file automatically opens the upload graphic modal', async () => {
    const env = mountEnv(`<!doctype html><html><body>
        <form method="POST" action="/lto/6/receipt-documents" enctype="multipart/form-data" data-dealer-receipt-upload>
            <input type="hidden" name="document_type" value="signed_receipt">
            <input type="file" name="document" id="dealer-receipt-signed_receipt">
            <button type="submit">Upload</button>
        </form>
    </body></html>`);

    const form = env.document.querySelector('form');
    const input = env.document.getElementById('dealer-receipt-signed_receipt');
    input.files = [{ name: 'CUSTOMER_SIGNED_RECEIPT.pdf', size: 153600 }];

    const submitEvent = new Event('submit', { bubbles: true, cancelable: true });
    form.dispatchEvent(submitEvent);
    // Must not prevent native submission!
    assert.equal(submitEvent.defaultPrevented, false);

    await new Promise(resolve => setImmediate(resolve));

    const modal = env.document.getElementById('gls-global-upload-modal');
    assert.ok(modal, 'global upload modal should be created');
    assert.equal(modal.open, true);
    assert.match(modal.textContent, /Uploading Signed printed receipt/);
    assert.match(modal.textContent, /CUSTOMER_SIGNED_RECEIPT\.pdf/);
    assert.equal(modal.querySelector('.gls-upload-graphic'), null, 'modal should not render gls-upload-graphic');

    // Progress advances automatically over time.
    const bar = modal.querySelector('progress');
    assert.equal(bar.value, 1);
    env.advance(1500);
    assert.ok(bar.value > 15, `expected upload graphic bar to advance, got ${bar.value}%`);

    // pageshow resets modal cleanly.
    env.window.dispatchEvent(new Event('pageshow'));
    assert.equal(modal.open, false);
});

test('prevented AJAX form submissions do not spawn a duplicate global upload modal', async () => {
    const env = mountEnv(`<!doctype html><html><body>
        <form method="POST" enctype="multipart/form-data">
            <input type="file" name="official_receipt">
        </form>
    </body></html>`);

    const form = env.document.querySelector('form');
    form.querySelector('input').files = [{ name: 'OR.pdf', size: 12000 }];
    form.addEventListener('submit', e => e.preventDefault());

    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(env.document.getElementById('gls-global-upload-modal'), null);
});
