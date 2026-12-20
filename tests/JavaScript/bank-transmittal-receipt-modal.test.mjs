import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const scriptSource = fs.readFileSync(new URL('../../public/js/customer-transmittal-index.js', import.meta.url), 'utf8');

function makeElement(tag, initial = {}) {
    const listeners = new Map();
    const classes = new Set(initial.classes || []);
    const attrs = new Map(Object.entries(initial.attrs || {}));
    const el = {
        tagName: tag.toUpperCase(),
        dataset: { ...(initial.dataset || {}) },
        style: {},
        hidden: Boolean(initial.hidden),
        disabled: Boolean(initial.disabled),
        checked: Boolean(initial.checked),
        indeterminate: false,
        value: initial.value ?? '',
        textContent: initial.textContent ?? '',
        innerHTML: '',
        files: initial.files ?? [],
        children: [],
        classList: {
            add: (...names) => names.forEach(n => classes.add(n)),
            remove: (...names) => names.forEach(n => classes.delete(n)),
            toggle: (name, force) => {
                const on = force === undefined ? !classes.has(name) : Boolean(force);
                if (on) classes.add(name);
                else classes.delete(name);
                return on;
            },
            contains: name => classes.has(name),
        },
        setAttribute: (k, v) => attrs.set(k, String(v)),
        getAttribute: k => attrs.get(k) ?? null,
        addEventListener: (type, fn) => {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        dispatch: async (type, event = {}) => {
            const evt = {
                type,
                target: el,
                defaultPrevented: false,
                preventDefault() { this.defaultPrevented = true; },
                stopPropagation() {},
                ...event,
            };
            for (const fn of listeners.get(type) || []) {
                await fn(evt);
            }
            return evt;
        },
        appendChild: child => { el.children.push(child); return child; },
        append: (...nodes) => { el.children.push(...nodes); },
        replaceChildren: (...nodes) => { el.children = [...nodes]; },
        closest: () => initial.closestRow ?? null,
        focus: () => { el.focused = true; },
        reset: () => { el.resetCount = (el.resetCount || 0) + 1; },
        querySelector: initial.querySelector ?? (() => null),
        querySelectorAll: initial.querySelectorAll ?? (() => []),
    };
    return el;
}

test('Confirm Bank Transmittal opens Dealer-style modal with Prev/Next switcher and snaps to next vehicle on upload', async () => {
    const row1 = makeElement('tr');
    const row2 = makeElement('tr');
    const box1 = makeElement('input', {
        value: '11',
        checked: true,
        closestRow: row1,
        dataset: {
            csNo: 'CS-001',
            customer: 'Alice',
            bank: 'BDO',
            transmittalRef: 'TR-0001',
            bankReceiptPreviewUrl: 'http://127.0.0.1:8006/customer-transmittals/101/bank-receipt',
            bankReceiptDownloadUrl: 'http://127.0.0.1:8006/customer-transmittals/101/bank-receipt?download=1',
        },
    });
    const box2 = makeElement('input', {
        value: '12',
        checked: true,
        closestRow: row2,
        dataset: {
            csNo: 'CS-002',
            customer: 'Bob',
            bank: 'BPI',
            transmittalRef: 'TR-0002',
            bankReceiptPreviewUrl: 'http://127.0.0.1:8006/customer-transmittals/102/bank-receipt',
            bankReceiptDownloadUrl: 'http://127.0.0.1:8006/customer-transmittals/102/bank-receipt?download=1',
        },
    });
    const selectAll = makeElement('input');
    const selectedCount = makeElement('span');
    const actionBtn = makeElement('button', {
        dataset: {
            bankTransmittalBatchUrl: 'http://127.0.0.1:8006/customer-transmittals/bank-transmittal',
            bankTransmittalCompleted: 'true',
        },
        querySelector: sel => sel === '[data-bank-transmittal-selected-count]' ? selectedCount : null,
    });
    const messageEl = makeElement('p', { hidden: true });

    const root = makeElement('div', {
        dataset: { transmittalMode: 'units', transmittalStatus: 'pending_transit' },
        querySelector: sel => ({
            '[data-bank-transmittal-batch-url]': actionBtn,
            '[data-bank-transmittal-select-all]': selectAll,
            '[data-transmittal-message]': messageEl,
        }[sel] ?? null),
        querySelectorAll: sel => sel === '[data-bank-transmittal-unit-box]' ? [box1, box2] : [],
    });

    const inputEl = makeElement('input');
    const statusEl = makeElement('p');
    const errorEl = makeElement('p', { hidden: true });
    const subtitleEl = makeElement('p');
    const metaEl = makeElement('p');
    const badgeEl = makeElement('span');
    const savedInfoEl = makeElement('p', { hidden: true });
    const dropLabelEl = makeElement('label');
    const fileNameEl = makeElement('strong');
    const fileHintEl = makeElement('span');
    const footerStatusEl = makeElement('p');
    const switcherEl = makeElement('div', { hidden: true });
    const tabsEl = makeElement('div');
    const counterEl = makeElement('span');
    const prevBtn = makeElement('button');
    const nextBtn = makeElement('button');
    const undoBtn = makeElement('button', { hidden: true, textContent: 'Undo' });
    const submitBtn = makeElement('button', { textContent: 'Upload Transmittal Receipt' });
    const closeBtn = makeElement('button');
    const dropZone = makeElement('div');
    const formEl = makeElement('form', {
        attrs: { action: 'http://127.0.0.1:8006/customer-transmittals/bank-transmittal' },
    });

    const modalEl = makeElement('div', {
        querySelector: sel => ({
            '[data-bank-receipt-modal-form]': formEl,
            '[data-bank-receipt-drop-zone]': dropZone,
            '[data-bank-receipt-drop-label]': dropLabelEl,
            '[data-bank-receipt-modal-input]': inputEl,
            '[data-bank-receipt-modal-status]': statusEl,
            '[data-bank-receipt-modal-error]': errorEl,
            '[data-bank-receipt-modal-subtitle]': subtitleEl,
            '[data-bank-receipt-modal-meta]': metaEl,
            '[data-bank-receipt-modal-badge]': badgeEl,
            '[data-bank-receipt-saved-info]': savedInfoEl,
            '[data-bank-receipt-file-name]': fileNameEl,
            '[data-bank-receipt-file-hint]': fileHintEl,
            '[data-bank-receipt-footer-status]': footerStatusEl,
            '[data-bank-receipt-switcher]': switcherEl,
            '[data-bank-receipt-tabs]': tabsEl,
            '[data-bank-receipt-counter]': counterEl,
            '[data-bank-receipt-prev]': prevBtn,
            '[data-bank-receipt-next]': nextBtn,
            '[data-bank-receipt-modal-undo]': undoBtn,
            '[data-bank-receipt-modal-submit]': submitBtn,
        }[sel] ?? null),
        querySelectorAll: sel => sel === '[data-bank-receipt-modal-close]' ? [closeBtn] : [],
    });

    let confirmCalled = false;
    let reloaded = false;
    const fetchCalls = [];
    class FakeFormData {
        constructor() { this.entries = []; }
        append(k, v) { this.entries.push([k, v]); }
    }

    const sandbox = {
        console,
        FormData: FakeFormData,
        Event: class FakeEvent { constructor(type) { this.type = type; } },
        document: {
            activeElement: actionBtn,
            querySelector: sel => {
                if (sel === '[data-customer-transmittal-index]') return root;
                if (sel === 'meta[name="csrf-token"]') return { content: 'csrf-tok' };
                return null;
            },
            getElementById: id => id === 'bank-transmittal-receipt-modal' ? modalEl : null,
            createElement: tag => makeElement(tag),
            addEventListener: () => {},
        },
        window: {
            GLSDialog: {
                confirm: async () => { confirmCalled = true; return true; },
            },
            confirm: () => { confirmCalled = true; return true; },
            location: { reload: () => { reloaded = true; } },
        },
        fetch: async (url, options) => {
            fetchCalls.push({ url, options });
            const isUndo = options.method === 'PATCH';
            if (isUndo) {
                return { ok: true, json: async () => ({ completed: false }) };
            }
            const recordEntry = options.body.entries.find(([k]) => k === 'record_ids[]');
            const fileEntry = options.body.entries.find(([k]) => k === 'bank_receipt');
            const recId = recordEntry?.[1] || '';
            const transmittalId = recId === '11' ? '101' : '102';
            const filename = fileEntry?.[1]?.name || 'bank-transmittal-receipt.pdf';
            const receipt = {
                transmittal_id: Number(transmittalId),
                transmittal_ref: recId === '11' ? 'TR-0001' : 'TR-0002',
                preview_url: `http://127.0.0.1:8006/customer-transmittals/${transmittalId}/bank-receipt`,
                download_url: `http://127.0.0.1:8006/customer-transmittals/${transmittalId}/bank-receipt?download=1`,
                filename,
                mime_type: fileEntry?.[1]?.type || 'application/pdf',
                audit: 'Uploaded by CNC Tester on Dec 15, 2026, 9:55 AM PHT',
            };
            return {
                ok: true,
                json: async () => ({
                    completed: true,
                    receipt,
                    receipts_by_record: { [recId]: receipt },
                }),
            };
        },
    };

    vm.runInNewContext(scriptSource, sandbox);

    // Click "Confirm Transmittal" -> opens modal with switcher for 2 selected vehicles
    await actionBtn.dispatch('click');
    assert.equal(confirmCalled, false);
    assert.equal(modalEl.classList.contains('open'), true);
    assert.equal(switcherEl.hidden, false);
    assert.equal(counterEl.textContent, '1 / 2');
    assert.equal(subtitleEl.textContent, 'CS #CS-001 · Alice');
    assert.equal(metaEl.textContent, 'BDO · TR-0001');
    assert.equal(prevBtn.disabled, true);
    assert.equal(nextBtn.disabled, false);
    assert.equal(tabsEl.children.length, 2);
    assert.equal(tabsEl.children[0].textContent, 'CS-001');
    assert.equal(tabsEl.children[1].textContent, 'CS-002');

    // Before upload: Undo is hidden & disabled, Upload button is enabled, saved file container is hidden.
    assert.equal(undoBtn.hidden, true);
    assert.equal(undoBtn.disabled, true);
    assert.equal(submitBtn.disabled, false);
    assert.equal(savedInfoEl.hidden, true);

    // Next & Prev navigation works
    await nextBtn.dispatch('click');
    assert.equal(counterEl.textContent, '2 / 2');
    assert.equal(subtitleEl.textContent, 'CS #CS-002 · Bob');
    assert.equal(prevBtn.disabled, false);
    assert.equal(nextBtn.disabled, true);
    await prevBtn.dispatch('click');
    assert.equal(counterEl.textContent, '1 / 2');
    assert.equal(subtitleEl.textContent, 'CS #CS-001 · Alice');

    // Submitting without a file shows an inline error and does not call fetch.
    await formEl.dispatch('submit');
    assert.equal(fetchCalls.length, 0);
    assert.equal(errorEl.hidden, false);

    // Uploading receipt for CS-001 posts only record 11 and snaps to CS-002!
    const fakePdf1 = { name: 'cs001-receipt.pdf', type: 'application/pdf', size: 1024 };
    inputEl.files = [fakePdf1];
    await inputEl.dispatch('change');
    assert.equal(statusEl.textContent, 'Selected: cs001-receipt.pdf');

    await formEl.dispatch('submit');
    assert.equal(fetchCalls.length, 1);
    assert.deepEqual(fetchCalls[0].options.body.entries, [
        ['_method', 'PATCH'],
        ['completed', '1'],
        ['confirmed', '1'],
        ['bank_receipt', fakePdf1],
        ['record_ids[]', '11'],
    ]);
    assert.equal(box1.disabled, true);
    assert.equal(box1.checked, false);
    assert.equal(row1.hidden, true);
    assert.equal(reloaded, false);
    // Snapped to CS-002 (2 / 2)
    assert.equal(counterEl.textContent, '2 / 2');
    assert.equal(subtitleEl.textContent, 'CS #CS-002 · Bob');
    assert.equal(tabsEl.children[0].textContent, '✓ CS-001');
    assert.equal(tabsEl.children[0].classList.contains('is-updated'), true);
    assert.equal(tabsEl.children[1].classList.contains('is-active'), true);

    // Uploading receipt for CS-002 posts only record 12 and marks all vehicles confirmed
    const fakePdf2 = { name: 'cs002-receipt.pdf', type: 'application/pdf', size: 2048 };
    inputEl.files = [fakePdf2];
    await inputEl.dispatch('change');
    await formEl.dispatch('submit');
    assert.equal(fetchCalls.length, 2);
    assert.deepEqual(fetchCalls[1].options.body.entries, [
        ['_method', 'PATCH'],
        ['completed', '1'],
        ['confirmed', '1'],
        ['bank_receipt', fakePdf2],
        ['record_ids[]', '12'],
    ]);
    assert.equal(tabsEl.children[1].textContent, '✓ CS-002');
    assert.equal(badgeEl.textContent, 'Uploaded');
    assert.equal(submitBtn.disabled, true);
    assert.equal(submitBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(undoBtn.hidden, false);
    assert.equal(undoBtn.disabled, false);
    assert.equal(savedInfoEl.hidden, false);
    assert.equal(row2.hidden, true);
    assert.equal(savedInfoEl.children.length, 1);
    const savedRow = savedInfoEl.children[0];
    assert.equal(savedRow.className, 'rfp-registration-file-row');
    const previewLink = savedRow.children[0];
    assert.equal(previewLink.tagName, 'A');
    assert.equal(previewLink.className, 'rfp-registration-download lto-doc-preview-trigger');
    assert.equal(previewLink.getAttribute('href'), 'http://127.0.0.1:8006/customer-transmittals/102/bank-receipt');
    assert.equal(previewLink.dataset.previewUrl, 'http://127.0.0.1:8006/customer-transmittals/102/bank-receipt');
    assert.equal(previewLink.dataset.downloadUrl, 'http://127.0.0.1:8006/customer-transmittals/102/bank-receipt?download=1');
    assert.equal(previewLink.dataset.filename, 'cs002-receipt.pdf');
    assert.equal(previewLink.getAttribute('aria-controls'), 'lto-document-viewer-modal');
    assert.equal(previewLink.children[2].textContent, 'cs002-receipt.pdf');
    const directDownloadLink = savedRow.children[1];
    assert.equal(directDownloadLink.tagName, 'A');
    assert.equal(directDownloadLink.className, 'rfp-direct-download-icon');
    assert.equal(directDownloadLink.getAttribute('href'), 'http://127.0.0.1:8006/customer-transmittals/102/bank-receipt?download=1');
    assert.equal(footerStatusEl.textContent, 'All selected vehicles confirmed. Closing this modal will refresh the table.');

    // Switching back to CS-001 also shows its clickable uploaded file, disabled Upload button, and visible Undo button
    await prevBtn.dispatch('click');
    assert.equal(savedInfoEl.hidden, false);
    assert.equal(savedInfoEl.children[0].children[0].dataset.previewUrl, 'http://127.0.0.1:8006/customer-transmittals/101/bank-receipt');
    assert.equal(savedInfoEl.children[0].children[0].dataset.filename, 'cs001-receipt.pdf');
    assert.equal(submitBtn.disabled, true);
    assert.equal(undoBtn.hidden, false);
    await nextBtn.dispatch('click');

    // Clicking Undo reverts CS-002, hides Undo, clears clickable file, and re-enables Upload button
    await undoBtn.dispatch('click');
    assert.equal(fetchCalls.length, 3);
    assert.equal(fetchCalls[2].options.method, 'PATCH');
    assert.equal(JSON.parse(fetchCalls[2].options.body).completed, false);
    assert.deepEqual(JSON.parse(fetchCalls[2].options.body).record_ids, ['12']);
    assert.equal(undoBtn.hidden, true);
    assert.equal(undoBtn.disabled, true);
    assert.equal(savedInfoEl.hidden, true);
    assert.equal(savedInfoEl.children.length, 0);
    assert.equal(submitBtn.disabled, false);
    assert.equal(badgeEl.textContent, 'Required');
    assert.equal(tabsEl.children[1].textContent, 'CS-002');
    assert.equal(box2.disabled, false);
    assert.equal(row2.hidden, false);

    // Closing the modal after changes reloads the page
    await closeBtn.dispatch('click');
    assert.equal(reloaded, true);
});

test('Bank transmittal receipt modal CSS enforces [hidden] and disabled submit styling', () => {
    const cssSource = fs.readFileSync(new URL('../../public/css/customer-transmittal.css', import.meta.url), 'utf8');
    assert.match(cssSource, /\.bank-transmittal-receipt-modal\s+\[hidden\]\s*\{\s*display:\s*none\s*!important;\s*\}/);
    assert.match(cssSource, /\.bank-receipt-modal-actions\s+\.btn:disabled/);
});
