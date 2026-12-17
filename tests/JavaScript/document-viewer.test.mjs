import assert from 'node:assert/strict';
import { Blob } from 'node:buffer';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/document-viewer.js', import.meta.url), 'utf8');

function element() {
    const classes = new Set(), listeners = new Map(), attributes = new Map();
    return {
        hidden: true, textContent: '', isConnected: true, assignments: [],
        classList: {
            add: value => classes.add(value), remove: value => classes.delete(value),
            contains: value => classes.has(value),
            toggle(value) { if (classes.has(value)) { classes.delete(value); return false; } classes.add(value); return true; },
        },
        setAttribute(name, value) { attributes.set(name, String(value)); },
        getAttribute: name => attributes.get(name) ?? null,
        removeAttribute(name) { attributes.delete(name); if (name === 'src') this._src = undefined; },
        set src(value) { this.assignments.push(value); this._src = value; attributes.set('src', value); },
        get src() { return this._src; },
        addEventListener(name, callback) { if (!listeners.has(name)) listeners.set(name, []); listeners.get(name).push(callback); },
        fire(name, event = {}) { return Promise.all((listeners.get(name) || []).map(callback => callback({ target: this, ...event }))); },
        focus() { this.focused = true; },
    };
}

function fixture(fetcher = async () => response()) {
    const controls = Object.fromEntries(['frame', 'image', 'images', 'loading', 'error', 'unsupported', 'body', 'error-message',
        'title', 'subtitle', 'audit', 'new-tab', 'download', 'close', 'retry'].map(name => [name, element()]));
    const modal = element(), opener = element(), document = element(), calls = [], created = [], revoked = [], modalQueries = [];
    modal.querySelector = selector => controls[selector.match(/\[data-viewer-(.+)\]/)[1]];
    modal.querySelectorAll = () => [controls.close];
    document.querySelector = selector => {
        modalQueries.push(selector);
        return ['rfp', 'lto', 'transfer', 'dealer-receipt'].some(context => selector.includes(context)) ? modal : null;
    };
    document.activeElement = opener;
    document.body = { style: { overflow: 'auto' } };
    const window = { location: new URL('https://example.test/GLPS/public/rfp/12') };
    class ObjectURL extends URL {
        static createObjectURL(blob) { const url = `blob:https://example.test/preview-${created.length + 1}`; created.push({ url, blob }); return url; }
        static revokeObjectURL(url) { revoked.push(url); }
    }
    vm.runInNewContext(script, { window, document, URL: ObjectURL, AbortController, TypeError,
        fetch: (url, options) => { calls.push({ url, options }); return fetcher(url, options); } });
    return { ...controls, controls, modal, opener, document, window, calls, created, revoked, modalQueries,
        open: (options = {}) => window.openRfpDocumentViewer({ previewUrl: '/rfp/12/preview', filename: 'OR.png', ...options }),
        close: () => window.closeRfpDocumentViewer() };
}

function response({ status = 200, mime = 'image/png', content = 'image bytes', redirected = false } = {}) {
    return { status, ok: status >= 200 && status < 300, redirected,
        headers: { get: () => mime }, blob: async () => new Blob([content], { type: mime }) };
}

function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
}

test('saved images are fetched with session credentials and displayed from the returned bytes', async () => {
    const f = fixture();
    await f.open({ title: 'Official Receipt', vehicle: 'HONDA CITY', audit: 'Uploaded by staff' });
    assert.equal(f.calls[0].url, 'https://example.test/rfp/12/preview');
    assert.equal(f.calls[0].options.credentials, 'same-origin');
    assert.equal(f.calls[0].options.cache, 'no-store');
    assert.equal(f.calls[0].options.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(await f.created[0].blob.text(), 'image bytes');
    assert.equal(f.image.src, f.created[0].url);
    assert.equal(f.images.hidden, true);
    assert.equal(f.loading.hidden, false);
    f.image.onload();
    assert.equal(f.images.hidden, false);
    assert.equal(f.loading.hidden, true);
    assert.equal(f.body.getAttribute('aria-busy'), 'false');
    assert.equal(f.title.textContent, 'Official Receipt');
    assert.equal(f.audit.textContent, 'Uploaded by staff');
    assert.equal(f.modal.getAttribute('aria-hidden'), 'false');
    assert.equal(f.document.body.style.overflow, 'hidden');
    assert.equal(f.controls.close.focused, true);
});

test('PDFs use the frame after their MIME and nonempty bytes are checked', async () => {
    const f = fixture(async () => response({ mime: 'application/pdf', content: '%PDF-1.4' }));
    await f.open({ filename: 'CR.pdf' });
    assert.equal(f.frame.src, f.created[0].url);
    assert.equal(f.frame.hidden, false);
    assert.equal(f.image.src, undefined);
    assert.equal(f.loading.hidden, false);
    f.frame.onload();
    assert.equal(f.loading.hidden, true);
    assert.equal(f.body.getAttribute('aria-busy'), 'false');
});

for (const [label, options, message] of [
    ['missing file', { status: 404 }, /missing from document storage/],
    ['forbidden account', { status: 403 }, /permission/],
    ['unauthenticated account', { status: 401 }, /session may have expired/],
    ['expired session', { status: 419 }, /session may have expired/],
    ['login redirect', { redirected: true }, /session may have expired/],
    ['HTML response', { mime: 'text/html', content: '<html>Login</html>' }, /supported PDF, JPG or PNG/],
    ['empty document', { content: '' }, /file is empty/],
    ['server failure', { status: 500 }, /storage is unavailable/],
]) {
    test(`${label} shows an actionable error and creates no preview URL`, async () => {
        const f = fixture(async () => response(options));
        await f.open();
        assert.equal(f.error.hidden, false);
        assert.match(f.controls['error-message'].textContent, message);
        assert.equal(f.loading.hidden, true);
        assert.equal(f.frame.hidden, true);
        assert.equal(f.images.hidden, true);
        assert.equal(f.created.length, 0);
        assert.equal(f.body.getAttribute('aria-busy'), 'false');
    });
}

test('network failure is recoverable with the retry button and original preview options', async () => {
    let attempts = 0;
    const f = fixture(async () => { if (++attempts === 1) throw new TypeError('Failed to fetch'); return response(); });
    await f.open({ previewUrl: '/lto/42/preview', title: 'OR preview' });
    assert.match(f.controls['error-message'].textContent, /could not be fetched/);
    await f.retry.fire('click');
    assert.equal(f.calls.length, 2);
    assert.equal(f.calls[1].url, f.calls[0].url);
    assert.equal(f.title.textContent, 'OR preview');
    f.image.onload();
    assert.equal(f.error.hidden, true);
    assert.equal(f.images.hidden, false);
});

test('closing aborts the request and ignores a response which arrives after the modal closes', async () => {
    const pending = deferred(), f = fixture(() => pending.promise);
    const opening = f.open();
    const signal = f.calls[0].options.signal;
    f.close();
    assert.equal(signal.aborted, true);
    pending.resolve(response());
    await opening;
    assert.equal(f.created.length, 0);
    assert.equal(f.modal.classList.contains('open'), false);
    assert.equal(f.modal.getAttribute('aria-hidden'), 'true');
    assert.equal(f.document.body.style.overflow, 'auto');
    assert.equal(f.opener.focused, true);
});

test('backdrop clicks keep the preview and request open until the close button is used', async () => {
    const pending = deferred(), f = fixture(() => pending.promise);
    const opening = f.open();
    const signal = f.calls[0].options.signal;
    await f.modal.fire('click');
    assert.equal(f.modal.classList.contains('open'), true);
    assert.equal(signal.aborted, false);
    assert.equal(f.document.body.style.overflow, 'hidden');
    pending.resolve(response());
    await opening;
    assert.equal(f.created.length, 1);
    await f.controls.close.fire('click');
    assert.equal(f.modal.classList.contains('open'), false);
    assert.equal(f.revoked.length, 1);
    assert.equal(f.document.body.style.overflow, 'auto');
});

test('opening another document prevents an older fetch or media event from replacing the new preview', async () => {
    const pending = deferred();
    const f = fixture(url => url.includes('slow') ? pending.promise : Promise.resolve(response()));
    const staleOpening = f.open({ previewUrl: '/slow-preview' });
    const firstSignal = f.calls[0].options.signal;
    await f.open({ previewUrl: '/current-preview' });
    const currentUrl = f.image.src, staleLoad = f.image.onload;
    assert.equal(firstSignal.aborted, true);
    pending.resolve(response({ mime: 'application/pdf' }));
    await staleOpening;
    assert.equal(f.created.length, 1);
    assert.equal(f.image.src, currentUrl);
    f.close();
    await f.open({ previewUrl: '/next-preview' });
    staleLoad();
    assert.equal(f.images.hidden, true);
    assert.equal(f.loading.hidden, false);
    f.image.onload();
    assert.equal(f.images.hidden, false);
});

test('closing while response bytes are pending does not allocate a stale object URL', async () => {
    const bytes = deferred(), f = fixture(async () => ({ ...response(), blob: () => bytes.promise }));
    const opening = f.open();
    await Promise.resolve();
    f.close();
    bytes.resolve(new Blob(['late image'], { type: 'image/png' }));
    await opening;
    assert.equal(f.created.length, 0);
    assert.equal(f.images.hidden, true);
});

test('staged same-origin blobs are fetched and both supplied and generated URLs are released on close', async () => {
    const f = fixture();
    const staged = 'blob:https://example.test/staged-upload';
    await f.open({ previewUrl: staged, isBlob: true });
    assert.equal(f.calls[0].url, staged);
    assert.equal(f.controls['new-tab'].href, staged);
    f.close();
    assert.deepEqual(f.revoked.sort(), [staged, f.created[0].url].sort());
    assert.equal(f.image.getAttribute('src'), null);
    assert.equal(f.frame.getAttribute('src'), null);
    assert.equal(f.image.onload, null);
    assert.equal(f.frame.onload, null);
    assert.equal(f.image.assignments.includes(''), false);
    assert.equal(f.frame.assignments.includes(''), false);
});

test('a staged PNG with blank MIME is retagged using its filename before display', async () => {
    const f = fixture(async () => response({ mime: '', content: 'local PNG bytes' }));
    await f.open({ previewUrl: 'blob:https://example.test/local-png', isBlob: true, filename: 'RECEIPT.PNG' });
    assert.equal(f.created.length, 1);
    assert.equal(f.created[0].blob.type, 'image/png');
    assert.equal(await f.created[0].blob.text(), 'local PNG bytes');
    assert.equal(f.image.src, f.created[0].url);
    f.image.onload();
    assert.equal(f.images.hidden, false);
});

test('HTML never uses a staged filename or supplied MIME to bypass response validation', async () => {
    const f = fixture(async () => response({ mime: 'text/html', content: '<html>Sign in</html>' }));
    await f.open({ previewUrl: 'blob:https://example.test/unexpected-html', isBlob: true,
        filename: 'RECEIPT.PNG', mime: 'image/png' });
    assert.equal(f.created.length, 0);
    assert.equal(f.error.hidden, false);
    assert.match(f.controls['error-message'].textContent, /supported PDF, JPG or PNG/);
});

for (const previewUrl of ['https://other.test/document.png', 'https://user:secret@example.test/document.png',
    'javascript:alert(1)', 'data:image/png;base64,AA==', 'blob:https://other.test/staged']) {
    test(`unsafe preview URL is rejected: ${previewUrl}`, async () => {
        const f = fixture();
        await f.open({ previewUrl, isBlob: true, downloadUrl: previewUrl });
        assert.equal(f.calls.length, 0);
        assert.equal(f.error.hidden, false);
        assert.match(f.controls['error-message'].textContent, /valid preview link/);
        assert.equal(f.controls['new-tab'].hidden, true);
        assert.equal(f.controls.download.hidden, true);
    });
}

test('stored documents cannot opt into blob URLs; unsafe download links are hidden', async () => {
    const f = fixture();
    await f.open({ previewUrl: 'blob:https://example.test/untrusted', isBlob: false });
    assert.equal(f.calls.length, 0);
    await f.open({ downloadUrl: 'https://external.test/download' });
    assert.equal(f.calls.length, 1);
    assert.equal(f.controls.download.hidden, true);
});

test('LTO preview triggers use the same fetch-based viewer and Escape releases its preview', async () => {
    const f = fixture();
    const trigger = element();
    trigger.classList.add('lto-doc-preview-trigger');
    trigger.dataset = { previewUrl: '/GLPS/public/lto/7/imported-registration-documents/2/preview', filename: 'OR.png' };
    trigger.closest = () => trigger;
    let prevented = false;
    await f.document.fire('click', { target: trigger, preventDefault() { prevented = true; } });
    // The document event starts the asynchronous fetch without returning its promise.
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(prevented, true);
    assert.equal(f.calls[0].url, 'https://example.test/GLPS/public/lto/7/imported-registration-documents/2/preview');
    assert.equal(f.image.src, f.created[0].url);
    await f.document.fire('keydown', { key: 'Escape' });
    assert.equal(f.modal.classList.contains('open'), false);
    assert.deepEqual(f.revoked, [f.created[0].url]);
});

test('transfer PDF links open the transfer modal and retain their protected download link', async () => {
    const f = fixture(async () => response({ mime: 'application/pdf', content: '%PDF-1.4' }));
    const trigger = element();
    trigger.classList.add('transfer-doc-preview-trigger');
    trigger.dataset = {
        previewUrl: '/transfers/7/documents/2/preview', downloadUrl: '/transfers/7/documents/2/download',
        filename: 'transfer-letter.pdf', docTitle: 'Transfer attachment', previewSupported: 'true',
    };
    trigger.closest = () => trigger;
    await f.document.fire('click', { target: trigger, preventDefault() {} });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(f.modalQueries[0], '[data-document-viewer="transfer"]');
    assert.equal(f.calls[0].url, 'https://example.test/transfers/7/documents/2/preview');
    assert.equal(f.controls.download.href, 'https://example.test/transfers/7/documents/2/download');
    assert.equal(f.controls.download.download, 'transfer-letter.pdf');
    assert.equal(f.frame.hidden, false);
    assert.equal(f.unsupported.hidden, true);
});

for (const mime of ['application/pdf', 'image/png', 'image/jpeg']) {
    test(`dealer receipt ${mime} opens its modal and preserves the protected download link`, async () => {
        const f = fixture(async () => response({ mime, content: mime === 'application/pdf' ? '%PDF-1.4' : 'receipt scan bytes' }));
        const trigger = element();
        trigger.classList.add('dealer-receipt-doc-preview-trigger');
        trigger.dataset = {
            previewUrl: '/lto/7/receipt-documents/2/preview', downloadUrl: '/lto/7/receipt-documents/2',
            filename: 'signed-receipt.pdf', docTitle: 'Signed printed receipt', docVehicle: 'CS DEALER-123',
        };
        trigger.closest = selector => selector.includes('.dealer-receipt-doc-preview-trigger') ? trigger : null;
        let prevented = false;
        await f.document.fire('click', { target: trigger, preventDefault() { prevented = true; } });
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(prevented, true);
        assert.equal(f.modalQueries[0], '[data-document-viewer="dealer-receipt"]');
        assert.equal(f.calls[0].url, 'https://example.test/lto/7/receipt-documents/2/preview');
        assert.equal(f.calls[0].options.credentials, 'same-origin');
        assert.equal(f.controls.download.href, 'https://example.test/lto/7/receipt-documents/2');
        assert.equal(f.title.textContent, 'Signed printed receipt');
        assert.match(f.subtitle.textContent, /CS DEALER-123/);
        if (mime === 'application/pdf') {
            assert.equal(f.frame.src, f.created[0].url);
            f.frame.onload();
        } else {
            assert.equal(f.image.src, f.created[0].url);
            f.image.onload();
            assert.equal(f.images.hidden, false);
        }
        assert.equal(f.loading.hidden, true);
        await f.document.fire('keydown', { key: 'Escape' });
        assert.equal(f.modal.classList.contains('open'), false);
        assert.deepEqual(f.revoked, [f.created[0].url]);
    });
}

test('Word and Excel transfer links show download instructions without fetching a preview or reporting an error', async () => {
    const f = fixture();
    const trigger = element();
    trigger.classList.add('transfer-doc-preview-trigger');
    trigger.dataset = {
        previewUrl: '/transfers/7/documents/3/preview', downloadUrl: '/transfers/7/documents/3/download',
        filename: 'supporting.xlsx', previewSupported: 'false',
    };
    trigger.closest = () => trigger;
    let prevented = false;
    await f.document.fire('click', { target: trigger, preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(f.calls.length, 0);
    assert.equal(f.modal.classList.contains('open'), true);
    assert.equal(f.unsupported.hidden, false);
    assert.equal(f.error.hidden, true);
    assert.equal(f.loading.hidden, true);
    assert.equal(f.body.getAttribute('aria-busy'), 'false');
    assert.equal(f.controls.download.hidden, false);
    assert.equal(f.controls.download.href, 'https://example.test/transfers/7/documents/3/download');
    assert.equal(f.controls['new-tab'].hidden, true);
});

test('opening a supported file clears prior Office download instructions', async () => {
    const f = fixture();
    await f.open({ filename: 'support.docx', previewSupported: false });
    assert.equal(f.unsupported.hidden, false);
    await f.open({ filename: 'letter.png' });
    assert.equal(f.unsupported.hidden, true);
    assert.equal(f.calls.length, 1);
    f.image.onload();
    assert.equal(f.images.hidden, false);
    assert.equal(f.controls['new-tab'].hidden, false);
});

test('Office download instructions cannot expose an unsafe download link', async () => {
    const f = fixture();
    await f.open({ filename: 'support.docx', previewSupported: false, downloadUrl: 'https://other.test/file.docx' });
    assert.equal(f.calls.length, 0);
    assert.equal(f.unsupported.hidden, true);
    assert.equal(f.controls.download.hidden, true);
    assert.equal(f.error.hidden, false);
    assert.match(f.controls['error-message'].textContent, /valid download link/);
});

test('nested document viewer modal is portaled directly onto document.body when opened so section stacking contexts cannot cover it', async () => {
    const f = fixture();
    const sectionWrapper = element();
    const appended = [];
    f.modal.parentElement = sectionWrapper;
    f.document.body.appendChild = node => {
        appended.push(node);
        node.parentElement = f.document.body;
        return node;
    };

    await f.open({ previewUrl: '/rfp/12/preview', filename: 'signed.png', title: 'Signed Scan' });
    f.image.onload();

    assert.deepEqual(appended, [f.modal]);
    assert.equal(f.modal.parentElement, f.document.body);
    assert.equal(f.modal.classList.contains('open'), true);
    assert.equal(f.images.hidden, false);
    assert.equal(f.loading.hidden, true);
});

test('delegated clicks on any [data-viewer-close] control close an open document viewer modal', async () => {
    const f = fixture();
    await f.open({ previewUrl: '/rfp/12/preview', filename: 'OR.png', title: 'Official Receipt' });
    assert.equal(f.modal.classList.contains('open'), true);

    const footerClose = element();
    footerClose.closest = selector => {
        if (selector === '[data-viewer-close]') return footerClose;
        if (selector === '[data-document-viewer]') return f.modal;
        return null;
    };
    let prevented = false;
    await f.document.fire('click', { target: footerClose, preventDefault() { prevented = true; } });

    assert.equal(prevented, true);
    assert.equal(f.modal.classList.contains('open'), false);
    assert.equal(f.modal.getAttribute('aria-hidden'), 'true');
});
