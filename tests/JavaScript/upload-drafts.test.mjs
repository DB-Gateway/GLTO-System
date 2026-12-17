import assert from 'node:assert/strict';
import { File } from 'node:buffer';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML, Event } from 'linkedom';

const uploadDraftsScript = readFileSync(new URL('../../public/js/upload-drafts.js', import.meta.url), 'utf8');
const transmittalUploadScript = readFileSync(new URL('../../public/js/customer-transmittal-upload.js', import.meta.url), 'utf8');
const dealerReceiptScript = readFileSync(new URL('../../public/js/dealer-receipt-documents.js', import.meta.url), 'utf8');
const manualEntryScript = readFileSync(new URL('../../public/js/lto-manual-entry.js', import.meta.url), 'utf8');
const transferDocsScript = readFileSync(new URL('../../public/js/transfer-documents.js', import.meta.url), 'utf8');
const transmittalIndexScript = readFileSync(new URL('../../public/js/customer-transmittal-index.js', import.meta.url), 'utf8');

class MockDataTransfer {
    constructor() {
        this.files = [];
        this.items = {
            add: file => { this.files.push(file); },
        };
    }
}

function createSessionStorage() {
    const map = new Map();
    return {
        getItem: key => (map.has(key) ? map.get(key) : null),
        setItem: (key, value) => { map.set(key, String(value)); },
        removeItem: key => { map.delete(key); },
        clear: () => { map.clear(); },
    };
}

function createIndexedDBFixture() {
    const databases = new Map();
    return {
        records(dbName = 'GLS_UploadDrafts') {
            return databases.get(dbName)?.records || new Map();
        },
        indexedDB: {
            open(name) {
                const request = {};
                queueMicrotask(() => {
                    const fresh = !databases.has(name);
                    if (fresh) {
                        databases.set(name, { records: new Map(), stores: new Set() });
                    }
                    const data = databases.get(name);
                    const db = {
                        objectStoreNames: { contains: store => data.stores.has(store) },
                        close() { this.closed = true; },
                        createObjectStore(store) {
                            data.stores.add(store);
                            return { createIndex() {} };
                        },
                        transaction(storeName, mode) {
                            assert.equal(data.stores.has(storeName), true);
                            let pending = 0;
                            let aborted = false;
                            let completed = false;
                            const records = new Map(data.records);
                            const tx = {
                                objectStore() {
                                    return {
                                        getAll: () => operation(() => [...records.values()]),
                                        get: key => operation(() => records.get(key)),
                                        put: record => operation(() => { records.set(record.storage_key, record); }),
                                        delete: key => operation(() => { records.delete(key); }),
                                        clear: () => operation(() => { records.clear(); }),
                                    };
                                },
                            };
                            function checkComplete() {
                                queueMicrotask(() => {
                                    if (pending || aborted || completed) return;
                                    completed = true;
                                    if (mode === 'readwrite') data.records = records;
                                    tx.oncomplete?.();
                                });
                            }
                            function operation(action) {
                                const result = {};
                                pending++;
                                queueMicrotask(() => {
                                    if (aborted) return;
                                    try {
                                        result.result = action();
                                        result.onsuccess?.({ target: result });
                                    } catch (error) {
                                        aborted = true;
                                        result.error = tx.error = error;
                                        result.onerror?.({ target: result });
                                        tx.onerror?.();
                                    }
                                    pending--;
                                    checkComplete();
                                });
                                return result;
                            }
                            checkComplete();
                            return tx;
                        },
                    };
                    request.result = db;
                    if (fresh) request.onupgradeneeded?.({ target: request });
                    request.onsuccess?.({ target: request });
                });
                return request;
            },
        },
    };
}

async function flushAsync(turns = 8) {
    for (let i = 0; i < turns; i++) {
        await new Promise(resolve => setImmediate(resolve));
    }
}

function loadDrafts({ idbFixture, sessionStorage, userId = '7', pathname = '/lto/9' }) {
    const window = {
        indexedDB: idbFixture.indexedDB,
        sessionStorage,
        location: { origin: 'http://localhost', pathname },
    };
    const document = {
        currentScript: { dataset: { uploadDraftsUser: userId } },
    };
    vm.runInNewContext(uploadDraftsScript, {
        window,
        document,
        URL,
        File,
        Blob,
        DataTransfer: MockDataTransfer,
    });
    return window.GLSUploadDrafts;
}

test('GLSUploadDrafts persists files scoped per user and clears submitted keys across reload', async () => {
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();

    const user7 = loadDrafts({ idbFixture: idb, sessionStorage: session, userId: '7' });
    const fileA = new File(['file-a-bytes'], 'transmittal-a.pdf', { type: 'application/pdf' });
    const fileB = new File(['file-b-bytes'], 'transmittal-b.pdf', { type: 'application/pdf' });

    const keyA = user7.formKey({ action: 'http://localhost/customer-transmittals/1/signed-scan?foo=1' }, { name: 'document' }, 'transmittal');
    const keyB = user7.formKey({ action: '/customer-transmittals/2/signed-scan' }, { name: 'document' }, 'transmittal');
    assert.equal(keyA, 'transmittal|/customer-transmittals/1/signed-scan|document');
    assert.equal(keyB, 'transmittal|/customer-transmittals/2/signed-scan|document');

    await user7.save(keyA, fileA);
    await user7.save(keyB, fileB);

    // Another user on the same browser does not see User 7's drafts.
    const user99 = loadDrafts({ idbFixture: idb, sessionStorage: createSessionStorage(), userId: '99' });
    assert.equal(await user99.load(keyA), null);

    // Submitting form A marks only keyA as submitted; keyB remains intact across reload.
    user7.markSubmitted(keyA);
    const reloadedUser7 = loadDrafts({ idbFixture: idb, sessionStorage: session, userId: '7' });
    await flushAsync();

    assert.equal(await reloadedUser7.load(keyA), null);
    const restoredB = await reloadedUser7.load(keyB);
    assert.ok(restoredB?.file);
    assert.equal(restoredB.file.name, 'transmittal-b.pdf');
    assert.equal(await restoredB.file.text(), 'file-b-bytes');
});

test('multi-card transmittal upload preserves the other attached file when one card is uploaded and reloads', async () => {
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();

    const renderPage = ({ card1Uploaded = false, query = '?section=transmittal&transmittal_id=1&from=transmittals' } = {}) => {
        const card1Html = card1Uploaded
            ? `<section class="transmittal-step-container rfp-registration-file has-document" data-transmittal-document-step="dealer">
                    <form method="POST" action="/customer-transmittals/1/signed-scan/undo"><button type="submit">Undo</button></form>
               </section>`
            : `<section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="dealer">
                    <form action="/customer-transmittals/1/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                        <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" required>
                        <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                        <button type="submit">Upload Signed Transmittal</button>
                    </form>
               </section>`;

        const html = `<!doctype html><html><body>
            <section id="section-transmittal">
                <div class="rfp-registration-files rfp-registration-files--multi">
                    ${card1Html}
                    <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="cnc">
                        <form action="/customer-transmittals/2/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form">
                            <input type="file" name="document" id="signedTransmittalFile-2" class="form-control transmittal-file-input" required>
                            <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                            <button type="submit">Upload Signed Transmittal</button>
                        </form>
                    </section>
                </div>
            </section>
        </body></html>`;

        const { document } = parseHTML(html);
        const window = {
            document,
            indexedDB: idb.indexedDB,
            sessionStorage: session,
            location: { origin: 'http://localhost', pathname: '/lto/9', search: query, hash: '#section-transmittal' },
            addEventListener() {},
            GLSViewSnap: { snap() {}, remember() {} },
        };
        document.currentScript = { dataset: { uploadDraftsUser: '12' } };

        const context = vm.createContext({
            window,
            document,
            Event,
            URL,
            File,
            Blob,
            DataTransfer: MockDataTransfer,
            console,
        });
        vm.runInContext(uploadDraftsScript, context);
        vm.runInContext(transmittalUploadScript, context);
        return { document, window };
    };

    // Initial load: attach files to BOTH Card 1 and Card 2.
    const firstLoad = renderPage({ card1Uploaded: false });
    const input1 = firstLoad.document.getElementById('signedTransmittalFile');
    const input2 = firstLoad.document.getElementById('signedTransmittalFile-2');
    const form1 = firstLoad.document.getElementById('signedTransmittalForm');

    const file1 = new File(['dealer-pdf-bytes'], 'dealer-transmittal.pdf', { type: 'application/pdf' });
    const file2 = new File(['cnc-pdf-bytes'], 'cnc-transmittal.pdf', { type: 'application/pdf' });

    Object.defineProperty(input1, 'files', { value: [file1], configurable: true, writable: true });
    input1.dispatchEvent(new Event('change', { bubbles: true }));
    Object.defineProperty(input2, 'files', { value: [file2], configurable: true, writable: true });
    input2.dispatchEvent(new Event('change', { bubbles: true }));
    await flushAsync();

    // User submits Card 1.
    form1.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

    // Page reloads after Card 1 is saved (even with a different transmittal_id in query string).
    const secondLoad = renderPage({ card1Uploaded: true, query: '?section=transmittal&transmittal_id=2&from=transmittals' });
    await flushAsync();

    const restoredInput2 = secondLoad.document.getElementById('signedTransmittalFile-2');
    const restoredStatus2 = restoredInput2.closest('form').querySelector('[data-transmittal-upload-status]');
    assert.equal(restoredInput2.files.length, 1, 'Card 2 must still have its attached file after Card 1 uploads');
    assert.equal(restoredInput2.files[0].name, 'cnc-transmittal.pdf');
    assert.equal(await restoredInput2.files[0].text(), 'cnc-pdf-bytes');
    assert.equal(restoredStatus2.textContent, 'Selected: cnc-transmittal.pdf');

    // If Card 1 is later undone and its form returns, Card 1's previously uploaded file must NOT reappear.
    const afterUndoLoad = renderPage({ card1Uploaded: false });
    await flushAsync();
    const freshInput1 = afterUndoLoad.document.getElementById('signedTransmittalFile');
    assert.equal(freshInput1.files?.length || 0, 0, 'Already-uploaded Card 1 must not restore an old draft after Undo');
    assert.equal(afterUndoLoad.document.getElementById('signedTransmittalFile-2').files[0].name, 'cnc-transmittal.pdf');
});

test('dealer receipt authorization letter draft survives reload until uploaded or undone', async () => {
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();

    const renderDealer = () => {
        const { document } = parseHTML(`<!doctype html><html><body>
            <section id="dealer-receipt-documents" data-record-id="9" data-transmittal-stage="combined" data-eligible="true" data-received-by="representative">
                <div data-dealer-receipt-document data-document-type="authorization_letter" data-saved="false" data-receiving-locked="false">
                    <form method="POST" action="/lto/9/receipt-documents" data-dealer-receipt-upload>
                        <fieldset>
                            <label data-dealer-receipt-drop-zone>
                                <strong data-dealer-receipt-file-name>Drag and drop a document</strong>
                                <span data-dealer-receipt-file-hint>or choose a file</span>
                                <input type="file" name="document" required>
                            </label>
                        </fieldset>
                        <button type="submit" data-dealer-receipt-upload-button>Upload document</button>
                        <button type="button" data-dealer-receipt-clear hidden>Undo</button>
                        <p data-dealer-receipt-error hidden></p>
                    </form>
                </div>
            </section>
        </body></html>`);
        const window = {
            document,
            indexedDB: idb.indexedDB,
            sessionStorage: session,
            location: { origin: 'http://localhost', pathname: '/lto/9' },
            addEventListener() {},
        };
        document.currentScript = { dataset: { uploadDraftsUser: '5' } };
        const context = vm.createContext({
            window, document, Event, URL, File, Blob, DataTransfer: MockDataTransfer, queueMicrotask,
        });
        vm.runInNewContext(uploadDraftsScript, context);
        vm.runInNewContext(dealerReceiptScript, context);
        return { document };
    };

    const page1 = renderDealer();
    const input1 = page1.document.querySelector('input[type="file"]');
    const authFile = new File(['auth-bytes'], 'auth-letter.pdf', { type: 'application/pdf' });
    Object.defineProperty(input1, 'files', { value: [authFile], configurable: true, writable: true });
    input1.dispatchEvent(new Event('change'));
    await flushAsync();

    // Reload page (e.g. after another upload on the page).
    const page2 = renderDealer();
    await flushAsync();

    const input2 = page2.document.querySelector('input[type="file"]');
    const uploadBtn2 = page2.document.querySelector('[data-dealer-receipt-upload-button]');
    const fileName2 = page2.document.querySelector('[data-dealer-receipt-file-name]');
    assert.equal(input2.files.length, 1);
    assert.equal(input2.files[0].name, 'auth-letter.pdf');
    assert.equal(fileName2.textContent, 'auth-letter.pdf');
    assert.equal(uploadBtn2.disabled, false);

    // Submitting clears the draft.
    page2.document.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }));
    const page3 = renderDealer();
    await flushAsync();
    assert.equal(page3.document.querySelector('input[type="file"]').files?.length || 0, 0);
});

test('manual entry preserves attached OR when reloaded before reading documents', async () => {
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();

    const renderManual = () => {
        const { document } = parseHTML(`<!doctype html><html><body>
            <div data-manual-entry data-extract-url="/lto/manual-document/extract" data-source-values="{}">
                <form data-entry-form>
                    <input type="hidden" name="_token" value="tok">
                    <input type="hidden" data-document-token value="">
                    <input type="hidden" data-entry-reviewed value="0">
                    <div data-document-slot="official_receipt">
                        <div data-dropzone><input type="file" data-source-file></div>
                        <div data-file-selection hidden>
                            <a data-open-source href="#"><svg data-source-icon></svg><strong data-source-name></strong></a>
                            <button type="button" data-remove-document>Undo</button>
                        </div>
                        <p data-file-error hidden></p>
                    </div>
                    <div data-document-slot="certificate_of_registration">
                        <div data-dropzone><input type="file" data-source-file></div>
                        <div data-file-selection hidden>
                            <a data-open-source href="#"><svg data-source-icon></svg><strong data-source-name></strong></a>
                            <button type="button" data-remove-document>Undo</button>
                        </div>
                        <p data-file-error hidden></p>
                    </div>
                    <button type="button" data-read-document disabled>Read</button>
                    <p data-extraction-message></p>
                    <section data-details-panel><div data-details-content><fieldset data-details-fields><button type="button" data-preview-entry>Preview</button></fieldset></div><div data-details-lock></div></section>
                    <dialog data-entry-dialog><dl data-entry-summary></dl><input type="checkbox" data-review-confirm><button type="button" data-close-preview>Back</button><button type="button" data-save-entry disabled>Save</button></dialog>
                </form>
            </div>
        </body></html>`);
        const window = {
            document,
            indexedDB: idb.indexedDB,
            sessionStorage: session,
            location: { origin: 'http://localhost', pathname: '/lto/create' },
        };
        document.currentScript = { dataset: { uploadDraftsUser: '3' } };
        const context = vm.createContext({
            window, document, Event, URL, File, Blob, DataTransfer: MockDataTransfer,
        });
        vm.runInNewContext(uploadDraftsScript, context);
        vm.runInNewContext(manualEntryScript, context);
        return { document };
    };

    const page1 = renderManual();
    const orInput = page1.document.querySelector('[data-document-slot="official_receipt"] [data-source-file]');
    const orFile = new File(['or-bytes'], 'manual-or.pdf', { type: 'application/pdf' });
    Object.defineProperty(orInput, 'files', { value: [orFile], configurable: true, writable: true });
    orInput.dispatchEvent(new Event('change'));
    await flushAsync();

    const page2 = renderManual();
    await flushAsync();
    const orSlot = page2.document.querySelector('[data-document-slot="official_receipt"]');
    assert.equal(orSlot.querySelector('[data-source-name]').textContent, 'manual-or.pdf');
    assert.equal(orSlot.querySelector('[data-file-selection]').hidden, false);
});

test('transfer documents restores selected supporting files across reload', async () => {
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();

    const renderTransferDocs = () => {
        const { document } = parseHTML(`<!doctype html><html><body>
            <form action="/transfers/9/resubmit" method="POST">
                <div data-transfer-documents>
                    <input id="rejected_transfer_documents" type="file" name="documents[]" multiple accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx" data-max-files="10" data-existing-count="0" data-max-size="${10 * 1024 * 1024}">
                    <div data-document-count></div>
                    <ul data-document-list></ul>
                    <div data-document-error hidden></div>
                </div>
            </form>
        </body></html>`);
        const fileInput = document.getElementById('rejected_transfer_documents');
        fileInput.accept = fileInput.getAttribute('accept');
        fileInput.setCustomValidity = () => {};
        const window = {
            document,
            indexedDB: idb.indexedDB,
            sessionStorage: session,
            location: { origin: 'http://localhost', pathname: '/lto/9' },
        };
        document.currentScript = { dataset: { uploadDraftsUser: '8' } };
        const context = vm.createContext({
            window, document, Event, URL, File, Blob, DataTransfer: MockDataTransfer,
        });
        vm.runInNewContext(uploadDraftsScript, context);
        vm.runInNewContext(transferDocsScript, context);
        return { document };
    };

    const page1 = renderTransferDocs();
    const input1 = page1.document.getElementById('rejected_transfer_documents');
    const files = [
        new File(['a'], 'doc-one.pdf', { type: 'application/pdf' }),
        new File(['b'], 'doc-two.pdf', { type: 'application/pdf' }),
    ];
    Object.defineProperty(input1, 'files', { value: files, configurable: true, writable: true });
    input1.dispatchEvent(new Event('change'));
    await flushAsync();

    const page2 = renderTransferDocs();
    await flushAsync();
    const input2 = page2.document.getElementById('rejected_transfer_documents');
    assert.deepEqual(Array.from(input2.files, f => f.name), ['doc-one.pdf', 'doc-two.pdf']);
    assert.equal(page2.document.querySelector('[data-document-count]').textContent, '2 of 10 documents selected');
});

test('bank transmittal receipt modal preserves another vehicle attached file across tab switches and uploads', async () => {
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();
    const uploadedPayloads = [];

    const { document } = parseHTML(`<!doctype html><html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units">
            <button type="button" data-bank-transmittal-batch-url="/customer-transmittals/bank-transmittal" data-bank-transmittal-completed="true" disabled>
                <span data-bank-transmittal-selected-count>0</span>
            </button>
            <p data-transmittal-message></p>
            <input type="checkbox" data-bank-transmittal-select-all>
            <input type="checkbox" data-bank-transmittal-unit-box value="101" data-cs-no="CS101" data-customer="Alice" data-bank="BDO" data-transmittal-ref="TR-1" checked>
            <input type="checkbox" data-bank-transmittal-unit-box value="102" data-cs-no="CS102" data-customer="Bob" data-bank="BPI" data-transmittal-ref="TR-2" checked>
            <div id="bank-transmittal-receipt-modal">
                <div data-bank-receipt-switcher hidden>
                    <button type="button" data-bank-receipt-prev>Prev</button>
                    <div data-bank-receipt-tabs></div>
                    <span data-bank-receipt-counter></span>
                    <button type="button" data-bank-receipt-next>Next</button>
                </div>
                <p data-bank-receipt-modal-subtitle></p>
                <p data-bank-receipt-modal-meta></p>
                <span data-bank-receipt-modal-badge></span>
                <p data-bank-receipt-saved-info hidden></p>
                <div data-bank-receipt-drop-zone>
                    <label data-bank-receipt-drop-label>
                        <strong data-bank-receipt-file-name></strong>
                        <span data-bank-receipt-file-hint></span>
                    </label>
                    <form action="/customer-transmittals/bank-transmittal" data-bank-receipt-modal-form>
                        <input type="file" name="bank_receipt" data-bank-receipt-modal-input>
                        <p data-bank-receipt-modal-status></p>
                        <p data-bank-receipt-modal-error hidden></p>
                        <button type="submit" data-bank-receipt-modal-submit>Upload Transmittal Receipt</button>
                        <button type="button" data-bank-receipt-modal-undo hidden>Undo</button>
                        <button type="button" data-bank-receipt-modal-close>Close</button>
                    </form>
                </div>
                <p data-bank-receipt-footer-status></p>
            </div>
        </div>
    </body></html>`);

    const form = document.querySelector('[data-bank-receipt-modal-form]');
    form.reset = () => {
        const input = form.querySelector('[data-bank-receipt-modal-input]');
        input.files = [];
    };
    const actionBtn = document.querySelector('[data-bank-transmittal-batch-url]');
    actionBtn.disabled = false;
    document.querySelectorAll('[data-bank-transmittal-unit-box]').forEach(box => {
        box.checked = true;
    });

    const window = {
        document,
        indexedDB: idb.indexedDB,
        sessionStorage: session,
        location: { origin: 'http://localhost', pathname: '/customer-transmittals', reload() {} },
        addEventListener() {},
    };
    document.currentScript = { dataset: { uploadDraftsUser: '11' } };

    class MockFormData {
        constructor() { this.entries = []; }
        append(k, v) { this.entries.push([k, v]); }
    }

    const context = vm.createContext({
        window,
        document,
        Event,
        URL,
        File,
        Blob,
        DataTransfer: MockDataTransfer,
        FormData: MockFormData,
        fetch: async (_url, options) => {
            uploadedPayloads.push(options.body.entries);
            return { ok: true, json: async () => ({ completed: true }) };
        },
        console,
    });
    vm.runInNewContext(uploadDraftsScript, context);
    vm.runInNewContext(transmittalIndexScript, context);

    // Open modal with CS101 and CS102.
    document.querySelector('[data-bank-transmittal-batch-url]').dispatchEvent(new Event('click', { bubbles: true }));
    await flushAsync();

    const input = document.querySelector('[data-bank-receipt-modal-input]');
    const status = document.querySelector('[data-bank-receipt-modal-status]');
    const file101 = new File(['r101'], 'receipt-101.pdf', { type: 'application/pdf' });
    const file102 = new File(['r102'], 'receipt-102.pdf', { type: 'application/pdf' });

    // Attach receipt-101 on Tab 1 (CS101).
    Object.defineProperty(input, 'files', { value: [file101], configurable: true, writable: true });
    input.dispatchEvent(new Event('change'));
    await flushAsync();

    // Switch to Tab 2 (CS102), attach receipt-102, and upload Tab 2.
    document.querySelector('[data-bank-receipt-next]').dispatchEvent(new Event('click'));
    Object.defineProperty(input, 'files', { value: [file102], configurable: true, writable: true });
    input.dispatchEvent(new Event('change'));
    await flushAsync();

    form.dispatchEvent(new Event('submit', { cancelable: true }));
    await flushAsync();

    // Modal auto-advances back to CS101; receipt-101 must STILL be attached!
    assert.equal(uploadedPayloads.length, 1);
    assert.equal(input.files.length, 1, 'CS101 attached receipt must be preserved after uploading CS102');
    assert.equal(input.files[0].name, 'receipt-101.pdf');
    assert.equal(status.textContent, 'Selected: receipt-101.pdf');
});

test('imported registration replacement preserves an attached OR file across reload', async () => {
    const importedRegScript = readFileSync(new URL('../../public/js/imported-registration.js', import.meta.url), 'utf8');
    const validationScript = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8');
    const idb = createIndexedDBFixture();
    const session = createSessionStorage();

    const renderReplacement = () => {
        const { document } = parseHTML(`<!doctype html><html><body>
            <form action="/lto/9/imported-registration-documents" data-imported-registration-form data-vehicle-label="Vehicle: CS-9">
                <div data-imported-document-zone data-document-type="official_receipt" data-saved="false">
                    <span data-current-filename>No document uploaded</span>
                    <button type="button" data-undo-imported-document hidden>Undo</button>
                    <label data-document-label>Choose OR</label>
                    <p data-document-hint></p>
                    <input type="file" name="official_receipt">
                    <div data-selected-document hidden>
                        <span data-selected-filename></span>
                        <button type="button" data-undo-selected-document>Undo</button>
                    </div>
                </div>
                <div data-imported-document-zone data-document-type="certificate_of_registration" data-saved="false">
                    <span data-current-filename>No document uploaded</span>
                    <button type="button" data-undo-imported-document hidden>Undo</button>
                    <label data-document-label>Choose CR</label>
                    <p data-document-hint></p>
                    <input type="file" name="certificate_of_registration">
                    <div data-selected-document hidden>
                        <span data-selected-filename></span>
                        <button type="button" data-undo-selected-document>Undo</button>
                    </div>
                </div>
                <button type="button" data-registration-validation-details hidden>Review</button>
                <p data-upload-status hidden></p>
                <button type="submit" data-save-imported-documents>Save</button>
            </form>
        </body></html>`);
        const window = {
            document,
            indexedDB: idb.indexedDB,
            sessionStorage: session,
            location: { origin: 'http://localhost', pathname: '/lto/9/edit' },
            fetch: async () => ({ ok: true, json: async () => ({ success: true, validated: true }) }),
            addEventListener() {},
        };
        document.currentScript = { dataset: { uploadDraftsUser: '15' } };
        const context = vm.createContext({
            window, document, Event, URL, File, Blob, DataTransfer: MockDataTransfer, fetch: window.fetch,
        });
        vm.runInNewContext(validationScript, context);
        vm.runInNewContext(uploadDraftsScript, context);
        vm.runInNewContext(importedRegScript, context);
        return { document };
    };

    const page1 = renderReplacement();
    const orInput = page1.document.querySelector('input[name="official_receipt"]');
    const orFile = new File(['or-edit-bytes'], 'edit-or.pdf', { type: 'application/pdf' });
    Object.defineProperty(orInput, 'files', { value: [orFile], configurable: true, writable: true });
    orInput.dispatchEvent(new Event('change'));
    await flushAsync();

    const page2 = renderReplacement();
    await flushAsync();
    const restoredZone = page2.document.querySelector('[data-document-type="official_receipt"]');
    assert.equal(restoredZone.querySelector('[data-selected-filename]').textContent, 'edit-or.pdf');
    assert.equal(restoredZone.querySelector('[data-selected-document]').hidden, false);
    assert.equal(restoredZone.querySelector('input[type="file"]').files[0].name, 'edit-or.pdf');
});
