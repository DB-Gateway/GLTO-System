import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/vehicle-receipt.js', import.meta.url), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));
const deferred = () => {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
};

class Target {
    listeners = new Map();
    addEventListener(type, callback, options = {}) {
        const entries = this.listeners.get(type) || [];
        entries.push({ callback, once: Boolean(options.once) });
        this.listeners.set(type, entries);
    }
    dispatchEvent(event) {
        event.target ??= this;
        event.preventDefault ??= () => { event.defaultPrevented = true; };
        event.stopImmediatePropagation ??= () => { event.stoppedImmediately = true; };
        const pending = [];
        for (const entry of [...(this.listeners.get(event.type) || [])]) {
            if (entry.once) this.listeners.set(event.type, this.listeners.get(event.type).filter(value => value !== entry));
            pending.push(entry.callback(event));
            if (event.stoppedImmediately) break;
        }
        return Promise.all(pending);
    }
}

class Element extends Target {
    constructor(document, tag = 'div') {
        super();
        Object.assign(this, { ownerDocument: document, tag, attributes: {}, style: {}, dataset: {}, disabled: false, textContent: '' });
        const classes = new Set();
        this.classList = {
            add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name),
        };
    }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    getAttribute(name) { return this.attributes[name] ?? null; }
    removeAttribute(name) { delete this.attributes[name]; }
    hasAttribute(name) { return Object.hasOwn(this.attributes, name); }
    get href() { return this.getAttribute('href'); }
    set href(value) { this.setAttribute('href', value); }
    get src() { return this.getAttribute('src'); }
    set src(value) { this.setAttribute('src', value); }
    closest(selector) {
        if (selector === '[data-receipt-open]' && this.hasAttribute('data-receipt-open')) return this;
        return this.parentNode?.closest?.(selector) || null;
    }
    focus() { this.ownerDocument.activeElement = this; }
}

function setup() {
    const document = new Target();
    document.URL = 'http://gls.test/lto';
    document.baseURI = document.URL;
    document.body = new Element(document, 'body');
    document.body.style.overflow = 'scroll';
    const modal = new Element(document);
    modal.setAttribute('aria-hidden', 'true');
    const frame = new Element(document, 'iframe');
    frame.src = 'about:blank';
    const print = new Element(document, 'button');
    print.disabled = true;
    const download = new Element(document, 'a');
    const documents = new Element(document, 'a');
    download.setAttribute('aria-disabled', 'true');
    const close = new Element(document, 'button');
    const footerClose = new Element(document, 'button');
    const status = new Element(document, 'p');
    const subtitle = new Element(document, 'p');
    const loadingOverlay = new Element(document, 'div');
    loadingOverlay.hidden = true;
    const loadingText = new Element(document, 'span');
    const controls = [close, frame, footerClose, documents, download, print];
    const nodes = {
        '[data-receipt-frame]': frame, '[data-receipt-print]': print, '[data-receipt-download]': download,
        '[data-receipt-status]': status, '[data-receipt-subtitle]': subtitle, '[data-receipt-close]': close,
        '[data-receipt-documents]': documents, '[data-receipt-loading]': loadingOverlay,
        '[data-receipt-loading-text]': loadingText,
    };
    modal.querySelector = selector => nodes[selector] || null;
    modal.querySelectorAll = selector => selector === '[data-receipt-close]'
        ? [close, footerClose]
        : controls.filter(node => node.tag === 'iframe' || (node.tag === 'button' && !node.disabled) || (node.tag === 'a' && node.href));
    document.getElementById = id => id === 'vehicle-receipt-modal' ? modal : null;
    const timers = new Map();
    let nextTimer = 0;
    const printCalls = { focus: 0, print: 0 };
    frame.contentWindow = {
        location: { href: 'about:blank' },
        focus() { printCalls.focus++; }, print() { printCalls.print++; },
    };
    const window = { location: { href: document.URL } };
    vm.runInNewContext(source, {
        document, window, URL,
        setTimeout(callback) { const id = ++nextTimer; timers.set(id, callback); return id; },
        clearTimeout(id) { timers.delete(id); },
    });
    function trigger(id = 11) {
        const link = new Element(document, 'a');
        link.setAttribute('data-receipt-open', '');
        link.setAttribute('aria-expanded', 'false');
        link.href = `http://gls.test/lto/${id}/receipt`;
        link.dataset = { receiptLabel: `CS-${id}`, receiptPdf: `${link.href}/pdf?download=1`, receiptDocumentsUrl: `http://gls.test/lto/${id}#dealer-receipt-documents` };
        return link;
    }
    function open(link, properties = {}) {
        const icon = new Element(document, 'svg');
        icon.parentNode = link;
        const event = { type: 'click', button: 0, target: icon, defaultPrevented: false, ...properties };
        document.dispatchEvent(event);
        return event;
    }
    function receipt(link, { valid = true, url = link.href, images = [], fonts = Promise.resolve() } = {}) {
        const receiptDocument = new Target();
        receiptDocument.URL = url;
        receiptDocument.location = { href: url };
        receiptDocument.images = images;
        receiptDocument.fonts = { ready: fonts };
        receiptDocument.querySelector = selector => valid && selector === '[data-vehicle-receipt]' ? {} : null;
        return receiptDocument;
    }
    function load(receiptDocument) {
        frame.contentDocument = receiptDocument;
        frame.contentWindow.document = receiptDocument;
        frame.contentWindow.location.href = receiptDocument.URL;
        return frame.dispatchEvent({ type: 'load' });
    }
    function key(key, target = document, shiftKey = false) {
        const event = { type: 'keydown', key, shiftKey, defaultPrevented: false };
        target.dispatchEvent(event);
        return event;
    }
    return { document, window, modal, frame, print, download, documents, close, footerClose, status, subtitle, loadingOverlay, loadingText, timers, printCalls, trigger, open, receipt, load, key };
}

test('the upload link always points to the selected vehicles receipt documents', () => {
    const state = setup();
    const first = state.trigger(11);
    const second = state.trigger(22);
    state.open(first);
    assert.equal(state.documents.href, first.dataset.receiptDocumentsUrl);
    state.open(second);
    assert.equal(state.documents.href, second.dataset.receiptDocumentsUrl);
});

function assertDisabled(state) {
    assert.equal(state.print.disabled, true);
    assert.equal(state.download.getAttribute('href'), null);
    assert.equal(state.download.getAttribute('aria-disabled'), 'true');
}

function assertClosed(state, opener) {
    assert.equal(state.modal.classList.contains('open'), false);
    assert.equal(state.modal.getAttribute('aria-hidden'), 'true');
    assert.equal(state.frame.src, 'about:blank');
    assert.equal(state.document.body.style.overflow, 'scroll');
    assert.equal(state.document.activeElement, opener);
    assert.equal(opener.getAttribute('aria-expanded'), 'false');
    assert.equal(state.timers.size, 0);
    assertDisabled(state);
}

test('ordinary receipt clicks keep the page open and load the selected receipt in the modal', () => {
    const state = setup();
    const link = state.trigger();
    const click = state.open(link);
    assert.equal(click.defaultPrevented, true);
    assert.equal(state.window.location.href, 'http://gls.test/lto');
    assert.equal(state.modal.classList.contains('open'), true);
    assert.equal(state.modal.getAttribute('aria-hidden'), 'false');
    assert.equal(link.getAttribute('aria-expanded'), 'true');
    assert.equal(state.frame.src, link.href);
    assert.equal(state.document.body.style.overflow, 'hidden');
    assert.equal(state.document.activeElement, state.close);
    assert.match(state.subtitle.textContent, /CS-11/);
    assert.match(state.status.textContent, /Loading/);
    assertDisabled(state);
});

test('Step 3 posts the same checklist and remarks to the preview and PDF', async () => {
    const state = setup();
    const link = state.trigger();
    link.dataset.receiptDraftForm = 'dealer-receiving-form-11';
    state.frame.name = 'vehicle-receipt-preview';
    const remarks = { value: 'OR and CR handed to A & B\n' + 'Customer acknowledgment details. '.repeat(10) };
    const fieldset = {
        disabled: false,
        querySelectorAll: () => [
            { name: 'received_plate', checked: true },
        ],
    };
    const getById = state.document.getElementById;
    state.document.getElementById = id => id === link.dataset.receiptDraftForm ? {
        elements: { namedItem: name => name === 'receipt_remarks' ? remarks : null },
        querySelector: selector => selector === '[data-checklist-fieldset]' ? fieldset : { value: 'csrf-token' },
    } : getById(id);
    const submissions = [];
    state.document.body.append = () => {};
    state.document.createElement = tag => {
        if (tag === 'input') return {};
        return {
            attributes: {},
            fields: [],
            setAttribute(name, value) { this.attributes[name] = String(value); },
            append(input) { this.fields.push(input); },
            submit() {
                submissions.push({ method: this.method, url: this.action, target: this.target,
                    loadingSkip: Object.hasOwn(this.attributes, 'data-loading-skip'),
                    data: Object.fromEntries(this.fields.map(input => [input.name, input.value])) });
            },
            remove() {},
        };
    };

    state.open(link);
    const [preview] = submissions;
    assert.equal(preview.method, 'POST');
    assert.equal(preview.target, state.frame.name);
    assert.equal(preview.loadingSkip, true);
    assert.equal(preview.url.split('?')[0], link.href);
    assert.deepEqual(preview.data, {
        _token: 'csrf-token', receipt_remarks: remarks.value,
        received_or: '0', received_cr_photocopy: '0', received_cr: '0', received_plate: '1',
    });
    await state.load(state.receipt(link, { url: preview.url }));
    assert.equal(state.print.disabled, false);

    remarks.value = 'Changed after preview';
    const click = { type: 'click' };
    await state.download.dispatchEvent(click);
    assert.equal(click.defaultPrevented, true);
    assert.deepEqual(submissions[1], { ...preview, url: link.dataset.receiptPdf, target: '_self', loadingSkip: true });

    fieldset.disabled = true;
    state.open(link);
    assert.equal(submissions.length, 2);
    assert.equal(state.frame.src, link.href);
});

test('printing and PDF download remain disabled until the receipt images and fonts finish loading', async () => {
    const state = setup();
    const link = state.trigger();
    state.open(link);
    const image = new Target();
    image.complete = false;
    const fonts = deferred();
    const pending = state.load(state.receipt(link, { images: [image], fonts: fonts.promise }));
    assertDisabled(state);
    await image.dispatchEvent({ type: 'load' });
    await settle();
    assertDisabled(state);
    fonts.resolve();
    await pending;
    assert.equal(state.print.disabled, false);
    assert.equal(state.download.href, link.dataset.receiptPdf);
    assert.equal(state.download.getAttribute('aria-disabled'), null);
    assert.match(state.status.textContent, /Receipt ready/);
    assert.equal(state.timers.size, 0);
});

test('Print now calls the loaded frame print dialog only after the receipt is ready', async () => {
    const state = setup();
    const link = state.trigger();
    state.open(link);
    await state.print.dispatchEvent({ type: 'click' });
    assert.deepEqual(state.printCalls, { focus: 0, print: 0 });
    await state.load(state.receipt(link));
    await state.print.dispatchEvent({ type: 'click' });
    assert.deepEqual(state.printCalls, { focus: 1, print: 1 });
});

test('denied and login responses cannot enable printing or PDF download', async () => {
    for (const redirect of [false, true]) {
        const state = setup();
        const link = state.trigger();
        state.open(link);
        await state.load(state.receipt(link, { valid: false, url: redirect ? 'http://gls.test/login' : link.href }));
        assertDisabled(state);
        assert.match(state.status.textContent, /Receipt unavailable/);
    }
});

test('a failed frame load revokes controls previously enabled for a ready receipt', async () => {
    const state = setup();
    const link = state.trigger();
    state.open(link);
    await state.load(state.receipt(link));
    assert.equal(state.print.disabled, false);
    await state.load(state.receipt(link, { valid: false, url: 'http://gls.test/login' }));
    assertDisabled(state);
    assert.match(state.status.textContent, /Receipt unavailable/);
});

for (const dismissal of ['close button', 'Escape', 'Escape inside frame', 'shared dialog close']) {
    test(`${dismissal} clears the frame and restores body overflow and opener focus`, async () => {
        const state = setup();
        const link = state.trigger();
        state.open(link);
        const receipt = state.receipt(link);
        await state.load(receipt);
        if (dismissal === 'close button') await state.close.dispatchEvent({ type: 'click' });
        if (dismissal === 'Escape') assert.equal(state.key('Escape').defaultPrevented, true);
        if (dismissal === 'Escape inside frame') assert.equal(state.key('Escape', receipt).defaultPrevented, true);
        if (dismissal === 'shared dialog close') {
            state.modal.classList.remove('open');
            await state.modal.dispatchEvent({ type: 'gls:dialog-closed' });
        }
        assertClosed(state, link);
        await state.load(receipt);
        assertDisabled(state);
    });
}

test('backdrop clicks preserve the receipt, loading state, and body scroll lock', async () => {
    const state = setup();
    const link = state.trigger();
    state.open(link);
    const receipt = state.receipt(link);
    await state.load(receipt);
    const src = state.frame.src;
    await state.modal.dispatchEvent({ type: 'click' });
    assert.equal(state.modal.classList.contains('open'), true);
    assert.equal(state.frame.src, src);
    assert.equal(state.print.disabled, false);
    assert.equal(state.document.body.style.overflow, 'hidden');
    await state.close.dispatchEvent({ type: 'click' });
    assertClosed(state, link);
});

test('modified and non-primary clicks preserve the receipt link normal browser behavior', () => {
    for (const modifiers of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }, { button: 2 }]) {
        const state = setup();
        const event = state.open(state.trigger(), modifiers);
        assert.equal(event.defaultPrevented, false);
        assert.equal(state.modal.classList.contains('open'), false);
        assert.equal(state.frame.src, 'about:blank');
        assert.equal(state.document.body.style.overflow, 'scroll');
        assert.equal(state.timers.size, 0);
    }
});

test('a stale receipt load event cannot enable print or wire a different vehicles PDF', async () => {
    const state = setup();
    const first = state.trigger(11);
    const second = state.trigger(12);
    state.open(first);
    state.open(second);
    assert.equal(first.getAttribute('aria-expanded'), 'false');
    assert.equal(state.frame.src, second.href);
    await state.load(state.receipt(first));
    assertDisabled(state);
    assert.match(state.status.textContent, /Loading/);
    await state.load(state.receipt(second));
    assert.equal(state.print.disabled, false);
    assert.equal(state.download.href, second.dataset.receiptPdf);
});

test('an earlier receipts pending fonts cannot overwrite the newly selected ready receipt', async () => {
    const state = setup();
    const first = state.trigger(11);
    const second = state.trigger(12);
    state.open(first);
    const fonts = deferred();
    const pending = state.load(state.receipt(first, { fonts: fonts.promise }));
    await settle();
    state.open(second);
    assertDisabled(state);
    await state.load(state.receipt(second));
    fonts.resolve();
    await pending;
    assert.equal(state.frame.src, second.href);
    assert.equal(state.print.disabled, false);
    assert.equal(state.download.href, second.dataset.receiptPdf);
    assert.match(state.status.textContent, /Receipt ready/);
});

test('closing during a pending receipt load prevents late readiness from reactivating controls', async () => {
    const state = setup();
    const link = state.trigger();
    const fonts = deferred();
    state.open(link);
    const pending = state.load(state.receipt(link, { fonts: fonts.promise }));
    await settle();
    await state.footerClose.dispatchEvent({ type: 'click' });
    fonts.resolve();
    await pending;
    assertClosed(state, link);
});

test('clicking Download PDF shows loading screen while generating PDF and hides it when download finishes', async () => {
    const document = new Target();
    document.URL = 'http://gls.test/lto/11?modal=1';
    document.baseURI = document.URL;
    document.body = new Element(document, 'body');
    document.body.style.overflow = 'scroll';
    const createdLinks = [];
    document.body.append = () => {};
    document.createElement = tag => {
        const el = new Element(document, tag);
        el.clicked = false;
        el.click = () => { el.clicked = true; };
        el.remove = () => {};
        if (tag === 'a') createdLinks.push(el);
        return el;
    };

    const modal = new Element(document);
    modal.setAttribute('aria-hidden', 'true');
    const frame = new Element(document, 'iframe');
    frame.src = 'about:blank';
    const print = new Element(document, 'button');
    print.disabled = true;
    const download = new Element(document, 'a');
    download.setAttribute('aria-disabled', 'true');
    const close = new Element(document, 'button');
    const status = new Element(document, 'p');
    const subtitle = new Element(document, 'p');
    const loadingOverlay = new Element(document, 'div');
    loadingOverlay.hidden = true;
    const loadingText = new Element(document, 'span');
    const nodes = {
        '[data-receipt-frame]': frame, '[data-receipt-print]': print, '[data-receipt-download]': download,
        '[data-receipt-status]': status, '[data-receipt-subtitle]': subtitle, '[data-receipt-close]': close,
        '[data-receipt-loading]': loadingOverlay, '[data-receipt-loading-text]': loadingText,
    };
    modal.querySelector = selector => nodes[selector] || null;
    modal.querySelectorAll = selector => selector === '[data-receipt-close]' ? [close] : [];
    document.getElementById = id => id === 'vehicle-receipt-modal' ? modal : null;
    frame.contentWindow = { location: { href: 'about:blank' }, focus() {}, print() {} };

    const fetchDeferred = deferred();
    const fetchCalls = [];
    const revokedUrls = [];
    class FakeURL extends URL {
        static createObjectURL() { return 'blob:http://gls.test/pdf-1'; }
        static revokeObjectURL(url) { revokedUrls.push(url); }
    }
    const timers = [];
    vm.runInNewContext(source, {
        document,
        window: { location: { href: document.URL } },
        URL: FakeURL,
        URLSearchParams,
        AbortController,
        fetch(url, options) {
            fetchCalls.push({ url, options });
            return fetchDeferred.promise;
        },
        setTimeout(cb) { timers.push(cb); return timers.length; },
        clearTimeout() {},
    });

    const opener = new Element(document, 'a');
    opener.setAttribute('data-receipt-open', '');
    opener.href = 'http://gls.test/lto/11/receipt';
    opener.dataset = { receiptLabel: 'CS-11', receiptPdf: 'http://gls.test/lto/11/receipt/pdf?download=1' };

    document.dispatchEvent({ type: 'click', button: 0, target: opener, defaultPrevented: false });
    const receiptDoc = new Target();
    receiptDoc.URL = opener.href;
    receiptDoc.images = [];
    receiptDoc.fonts = { ready: Promise.resolve() };
    receiptDoc.querySelector = selector => selector === '[data-vehicle-receipt]' ? {} : null;
    frame.contentDocument = receiptDoc;
    await frame.dispatchEvent({ type: 'load' });

    assert.equal(loadingOverlay.hidden, true);
    assert.equal(download.getAttribute('aria-disabled'), null);

    // Clicking Download PDF immediately shows loading screen and marks button busy.
    const click = { type: 'click', defaultPrevented: false };
    const downloadPromise = download.dispatchEvent(click);
    assert.equal(click.defaultPrevented, true);
    assert.equal(loadingOverlay.hidden, false);
    assert.match(loadingText.textContent, /Generating PDF/);
    assert.equal(download.getAttribute('data-gls-loading'), 'true');
    assert.equal(download.getAttribute('aria-disabled'), 'true');
    assert.equal(fetchCalls.length, 1);
    assert.equal(fetchCalls[0].url, 'http://gls.test/lto/11/receipt/pdf?download=1');
    assert.equal(fetchCalls[0].options.glsLoading, false);

    // Resolve PDF fetch -> triggers blob download and hides loading screen.
    fetchDeferred.resolve({
        ok: true,
        headers: {
            get(name) {
                if (name.toLowerCase() === 'content-type') return 'application/pdf';
                if (name.toLowerCase() === 'content-disposition') return 'attachment; filename="receipt-CS-11.pdf"';
                return null;
            },
        },
        blob: async () => ({ type: 'application/pdf' }),
    });
    await downloadPromise;

    assert.equal(loadingOverlay.hidden, true);
    assert.equal(download.getAttribute('data-gls-loading'), null);
    assert.equal(download.getAttribute('aria-disabled'), null);
    assert.match(status.textContent, /PDF downloaded/);
    assert.equal(createdLinks.length, 1);
    assert.equal(createdLinks[0].clicked, true);
    assert.equal(createdLinks[0].getAttribute('download'), 'receipt-CS-11.pdf');
    assert.equal(createdLinks[0].getAttribute('data-loading-skip'), '');
});
