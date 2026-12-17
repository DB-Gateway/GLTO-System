import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML, Event } from 'linkedom';

const rfpBlade = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const importedBlade = readFileSync(new URL('../../resources/views/lto/_imported-registration.blade.php', import.meta.url), 'utf8');
const transmittalUploadScript = readFileSync(new URL('../../public/js/customer-transmittal-upload.js', import.meta.url), 'utf8');

const rfpUploadScript = rfpBlade.match(/<script>\s*(\(function\(\) \{\s*'use strict';\s*const STORE_NAME[\s\S]*?)<\/script>/)[1]
    .replace('@json((string) $rfp->id)', '"14"')
    .replace('    initRegistrationDraftStorage();', '    setupFileInputListeners(); updatePendingBannerAndButtons();');

const rfpNavScript = rfpBlade.match(/<script id="rfp-registration-vehicle-navigation-script">\s*([\s\S]*?)<\/script>/)[1];

const importedUploadScript = importedBlade.match(/<script>\s*(\(function\(\) \{\s*'use strict';\s*const STORE_NAME[\s\S]*?)<\/script>/)[1]
    .replace('@json((string) $record->id)', '"9"')
    .replace('        init();', '        setupListeners(); updateButtonsAndStatus();');

test('unified show page keeps transmittal file input enabled and isolated from registration upload JS', async () => {
    const html = `<!doctype html>
    <html>
    <body>
        <div class="unified-show-page">
            <section id="section-request">
                <section id="registration-documents" data-activity-url="/rfp/14/activity" data-activity-acquire-url="/rfp/14/activity/acquire" data-activity-release-url="/rfp/14/activity/release">
                    <div id="rfp-pending-uploads-bar" style="display:none"><span id="rfp-pending-uploads-title"><span class="rfp-pending-count">0</span></span></div>
                    <dialog id="rfp-upload-progress-modal"><button id="rfp-upload-minimize-btn" type="button">−</button><ol id="rfp-upload-progress-files"></ol><p id="rfp-upload-progress-message"></p></dialog>
                    <p id="rfp-upload-progress-status"></p>
                    <article class="rfp-registration-vehicle" data-item-id="52">
                        <form class="rfp-registration-upload" action="/rfp/14/items/52/registration" data-item-id="52" data-vehicle-cs="CS-52">
                            <div class="rfp-registration-files">
                                <div class="rfp-registration-file" data-registration-drop-zone="official_receipt">
                                    <div class="rfp-registration-file-heading"><strong>Official receipt (OR)</strong><span>Required</span></div>
                                    <div data-registration-file-picker>
                                        <p id="registration-file-help-52-official_receipt"></p>
                                        <input type="file" id="registration-52-official_receipt" name="official_receipt" class="form-control rfp-registration-file-input" data-item-id="52" data-doc-type="official_receipt" data-server-locked="false">
                                    </div>
                                    <p data-registration-drop-status hidden></p>
                                    <p data-registration-drop-error hidden></p>
                                </div>
                            </div>
                            <p data-registration-check-status></p>
                            <button type="submit" data-vehicle-upload-submit disabled>Save Request</button>
                        </form>
                    </article>
                </section>
            </section>
            <section id="section-transmittal">
                <section id="signedTransmittal">
                    <div class="rfp-registration-vehicle">
                        <div class="rfp-registration-files rfp-registration-files--three-step">
                            <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="1">
                                <div class="transmittal-step-entries">
                                    <form action="/customer-transmittals/9/upload" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                        <input type="hidden" name="return_record_id" value="9">
                                        <div>
                                            <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" required>
                                            <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                        </div>
                                        <button type="submit">Upload Signed Transmittal</button>
                                    </form>
                                </div>
                            </section>
                        </div>
                    </div>
                </section>
            </section>
        </div>
    </body>
    </html>`;

    const { document } = parseHTML(html);
    const window = {
        document,
        addEventListener() {},
        location: { pathname: '/lto/9', search: '?section=transmittal', hash: '#section-transmittal' },
        URL: { createObjectURL: () => 'blob:mock' },
        GLSRegistrationDrafts: { openDatabase: () => Promise.reject(new Error('not needed')) },
        GLSViewSnap: { snap() {}, remember() {} },
    };

    const context = vm.createContext({
        window,
        document,
        Event,
        console,
        setTimeout,
        clearTimeout,
        setInterval: () => 0,
        clearInterval() {},
        fetch: async () => ({ ok: true, json: async () => ({ success: true, validated: true }) }),
        FormData: class { append() {} },
        AbortController,
    });

    vm.runInContext(rfpUploadScript, context);
    vm.runInContext(transmittalUploadScript, context);

    const txInput = document.getElementById('signedTransmittalFile');
    const txStatus = document.querySelector('#section-transmittal [data-transmittal-upload-status]');
    const pendingCount = document.querySelector('.rfp-pending-count');
    const signedFile = { name: 'signed-transmittal.pdf', size: 12345, type: 'application/pdf' };

    Object.defineProperty(txInput, 'files', { value: [signedFile], configurable: true });
    txInput.dispatchEvent(new Event('change', { bubbles: true }));
    await new Promise(resolve => setImmediate(resolve));

    // Critical assertions: Transmittal file input remains enabled (so POST sends `document`) and no RFP staged pill is injected
    assert.equal(txInput.disabled, false, 'Transmittal file input must NEVER be disabled when a file is chosen');
    assert.equal(txInput.dataset.stagedLocked, undefined, 'RFP script must not lock transmittal file inputs');
    assert.equal(document.querySelectorAll('#section-transmittal .rfp-staged-file-info').length, 0, 'No overlapping .rfp-staged-file-info pill should be injected into transmittal form');
    assert.equal(txStatus.textContent, 'Selected: signed-transmittal.pdf');
    assert.equal(pendingCount.textContent, '0', 'RFP pending file count must ignore transmittal selections');
});

test('unified show page isolates imported registration upload JS and RFP minimize-all from transmittal section', async () => {
    const html = `<!doctype html>
    <html>
    <body>
        <div class="unified-show-page">
            <section id="section-vehicle">
                <section id="imported-registration-documents">
                    <article class="rfp-registration-vehicle" data-item-id="9">
                        <form class="rfp-registration-upload" action="/lto/9/imported-registration-documents" data-item-id="9">
                            <div class="rfp-registration-files">
                                <div class="rfp-registration-file" data-registration-drop-zone="official_receipt">
                                    <div data-registration-file-picker>
                                        <p id="registration-file-help-9-official_receipt"></p>
                                        <input type="file" id="registration-9-official_receipt" name="official_receipt" class="form-control rfp-registration-file-input" data-item-id="9" data-doc-type="official_receipt" data-server-locked="false">
                                    </div>
                                    <p data-registration-drop-status hidden></p>
                                    <p data-registration-drop-error hidden></p>
                                </div>
                            </div>
                        </form>
                    </article>
                </section>
            </section>
            <section id="section-request">
                <section id="registration-documents">
                    <button type="button" id="rfp-toggle-all-identities-btn" aria-expanded="false"></button>
                    <article class="rfp-registration-vehicle is-minimized" id="rfp-vehicle-card" data-item-id="52"></article>
                </section>
            </section>
            <section id="section-transmittal">
                <section id="signedTransmittal">
                    <div class="rfp-registration-vehicle" id="tx-vehicle-card">
                        <div class="rfp-registration-files rfp-registration-files--two-step">
                            <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="1">
                                <form action="/customer-transmittals/9/upload" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                    <div>
                                        <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" required>
                                        <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                    </div>
                                    <button type="submit">Upload Signed Transmittal</button>
                                </form>
                            </section>
                        </div>
                    </div>
                </section>
            </section>
        </div>
    </body>
    </html>`;

    const { document } = parseHTML(html);
    const window = {
        document,
        addEventListener() {},
        location: { pathname: '/lto/9', search: '?section=transmittal', hash: '#section-transmittal' },
        URL: { createObjectURL: () => 'blob:mock' },
        GLSRegistrationDrafts: { openDatabase: () => Promise.reject(new Error('not needed')) },
        GLSViewSnap: { snap() {}, remember() {} },
    };

    const context = vm.createContext({
        window,
        document,
        Event,
        console,
        setTimeout,
        clearTimeout,
        fetch: async () => ({ ok: true, json: async () => ({ success: true, validated: true }) }),
        FormData: class { append() {} },
        history: { replaceState() {} },
    });

    vm.runInContext(importedUploadScript, context);
    vm.runInContext(rfpNavScript, context);
    vm.runInContext(transmittalUploadScript, context);

    const txInput = document.getElementById('signedTransmittalFile');
    const txStatus = document.querySelector('#section-transmittal [data-transmittal-upload-status]');
    const signedFile = { name: 'step1-signed.pdf', size: 8192, type: 'application/pdf' };

    Object.defineProperty(txInput, 'files', { value: [signedFile], configurable: true });
    txInput.dispatchEvent(new Event('change', { bubbles: true }));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(txInput.disabled, false, 'Imported registration JS must not disable transmittal file input');
    assert.equal(document.querySelectorAll('#section-transmittal .rfp-staged-file-info').length, 0);
    assert.equal(txStatus.textContent, 'Selected: step1-signed.pdf');

    // Clicking #rfp-toggle-all-identities-btn when default-minimized expands RFP vehicle cards and toggles back without affecting #section-transmittal
    const toggleAllBtn = document.getElementById('rfp-toggle-all-identities-btn');
    toggleAllBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(document.getElementById('rfp-vehicle-card').classList.contains('is-minimized'), false);
    assert.equal(toggleAllBtn.getAttribute('aria-expanded'), 'true');
    assert.equal(document.getElementById('tx-vehicle-card').classList.contains('is-minimized'), false);

    toggleAllBtn.dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(document.getElementById('rfp-vehicle-card').classList.contains('is-minimized'), true);
    assert.equal(toggleAllBtn.getAttribute('aria-expanded'), 'false');
    assert.equal(document.getElementById('tx-vehicle-card').classList.contains('is-minimized'), false);
});

test('transmittal Save all bar stays hidden when only a single upload form exists', async () => {
    const html = `<!doctype html>
    <html>
    <body>
        <section id="section-transmittal">
            <section id="signedTransmittal">
                <div id="transmittal-pending-uploads-bar" class="rfp-pending-bar" data-transmittal-pending-bar>
                    <strong data-transmittal-pending-title>Documents selected for upload (<span data-transmittal-pending-count>0</span>)</strong>
                    <button type="button" id="transmittal-banner-save-all-btn" data-transmittal-save-all-btn disabled>Save all (<span data-transmittal-pending-count>0</span>)</button>
                    <button type="button" id="transmittal-clear-all-drafts-btn" data-transmittal-clear-all-btn>Clear all staged</button>
                </div>
                <div class="rfp-registration-vehicle">
                    <div class="rfp-registration-files rfp-registration-files--single">
                        <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="dealer">
                            <form action="/customer-transmittals/8/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form">
                                <input type="hidden" name="_token" value="csrf-1">
                                <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" required>
                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                <button type="submit">Upload Signed Transmittal</button>
                            </form>
                        </section>
                    </div>
                </div>
            </section>
        </section>
    </body>
    </html>`;

    const { document } = parseHTML(html);
    const window = {
        document,
        addEventListener() {},
        location: { href: 'http://127.0.0.1:8006/lto/9?section=transmittal&transmittal_id=8#section-transmittal', reload() {} },
        GLSViewSnap: { snap() {}, remember() {} },
    };

    const context = vm.createContext({
        window,
        document,
        Event,
        console,
        URL,
        FormData: class { constructor() {} },
        fetch: async () => ({ ok: true, json: async () => ({ success: true }) }),
    });

    vm.runInContext(transmittalUploadScript, context);

    const input = document.getElementById('signedTransmittalFile');
    const bar = document.getElementById('transmittal-pending-uploads-bar');
    const saveAllBtn = document.getElementById('transmittal-banner-save-all-btn');

    Object.defineProperty(input, 'files', { value: [{ name: 'dealer.pdf', size: 2048, type: 'application/pdf' }], configurable: true });
    input.dispatchEvent(new Event('change', { bubbles: true }));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(bar.style.display, 'none', 'Save all bar should remain hidden for a single upload form');
    assert.equal(saveAllBtn.disabled, true);
});

test('transmittal Save all bar uploads multiple selected files sequentially and supports Clear all staged', async () => {
    const html = `<!doctype html>
    <html>
    <body>
        <section id="section-request">
            <span class="rfp-pending-count">0</span>
        </section>
        <section id="section-transmittal">
            <section id="signedTransmittal">
                <div id="transmittal-pending-uploads-bar" class="rfp-pending-bar" data-transmittal-pending-bar>
                    <strong data-transmittal-pending-title>Documents selected for upload (<span data-transmittal-pending-count>0</span>)</strong>
                    <button type="button" id="transmittal-banner-save-all-btn" data-transmittal-save-all-btn disabled>Save all (<span data-transmittal-pending-count>0</span>)</button>
                    <button type="button" id="transmittal-clear-all-drafts-btn" data-transmittal-clear-all-btn>Clear all staged</button>
                </div>
                <div class="rfp-registration-vehicle">
                    <div class="rfp-registration-files rfp-registration-files--multi">
                        <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="dealer">
                            <form action="/customer-transmittals/8/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                <input type="hidden" name="_token" value="csrf-token">
                                <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" required>
                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                <button type="submit">Upload Signed Transmittal</button>
                            </form>
                        </section>
                        <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="cnc">
                            <form action="/customer-transmittals/9/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form">
                                <input type="hidden" name="_token" value="csrf-token">
                                <input type="file" name="document" id="signedTransmittalFile-9" class="form-control transmittal-file-input" required>
                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                <button type="submit">Upload Signed Transmittal</button>
                            </form>
                        </section>
                    </div>
                </div>
            </section>
        </section>
    </body>
    </html>`;

    const { document } = parseHTML(html);
    const removedDrafts = [];
    const submittedDrafts = [];
    const fetchedRequests = [];
    let reloadCount = 0;

    const window = {
        document,
        addEventListener() {},
        location: {
            href: 'http://127.0.0.1:8006/lto/9?section=transmittal&transmittal_id=8&from=transmittals#section-transmittal',
            assign() { throw new Error('Should reload instead of assign when redirect URL matches current href'); },
            reload() { reloadCount++; },
        },
        GLSDialog: {
            confirm: async () => true,
            alert: async () => {},
        },
        GLSUploadDrafts: {
            formKey: (form, input) => `${form.getAttribute ? form.getAttribute('action') : form.action}:${input.name}`,
            save: async () => {},
            load: async () => null,
            remove: async key => { removedDrafts.push(key); },
            markSubmitted: key => { submittedDrafts.push(key); },
            assignFiles: () => false,
        },
        GLSViewSnap: { snap() {}, remember() {} },
    };

    const context = vm.createContext({
        window,
        document,
        Event,
        console,
        URL,
        FormData: class { constructor(form) { this.form = form; } },
        fetch: async (url, options) => {
            fetchedRequests.push({ url, options });
            return {
                ok: true,
                json: async () => ({
                    success: true,
                    message: 'Uploaded',
                    redirect_url: 'http://127.0.0.1:8006/lto/9?section=transmittal&transmittal_id=8&from=transmittals#section-transmittal',
                }),
            };
        },
    });

    vm.runInContext(transmittalUploadScript, context);

    const input1 = document.getElementById('signedTransmittalFile');
    const input2 = document.getElementById('signedTransmittalFile-9');
    const bar = document.getElementById('transmittal-pending-uploads-bar');
    const saveAllBtn = document.getElementById('transmittal-banner-save-all-btn');
    const clearAllBtn = document.getElementById('transmittal-clear-all-drafts-btn');
    const rfpCount = document.querySelector('.rfp-pending-count');

    Object.defineProperty(input1, 'files', { value: [{ name: 'dealer.pdf', size: 2048, type: 'application/pdf' }], configurable: true });
    input1.dispatchEvent(new Event('change', { bubbles: true }));
    Object.defineProperty(input2, 'files', { value: [{ name: 'cnc.pdf', size: 4096, type: 'application/pdf' }], configurable: true });
    input2.dispatchEvent(new Event('change', { bubbles: true }));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(bar.style.display, 'flex');
    assert.equal(saveAllBtn.disabled, false);
    assert.equal(saveAllBtn.textContent.trim(), 'Save all (2)');
    assert.equal(rfpCount.textContent, '0', 'RFP pending count must stay isolated from transmittal selections');

    // Test Clear all staged
    clearAllBtn.dispatchEvent(new Event('click', { bubbles: true }));
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(bar.style.display, 'none');
    assert.equal(input1.files.length, 0);
    assert.equal(input2.files.length, 0);
    assert.deepEqual(removedDrafts, ['/customer-transmittals/8/signed-scan:document', '/customer-transmittals/9/signed-scan:document']);

    // Re-select both files and click Save all
    Object.defineProperty(input1, 'files', { value: [{ name: 'dealer.pdf', size: 2048, type: 'application/pdf' }], configurable: true });
    input1.dispatchEvent(new Event('change', { bubbles: true }));
    Object.defineProperty(input2, 'files', { value: [{ name: 'cnc.pdf', size: 4096, type: 'application/pdf' }], configurable: true });
    input2.dispatchEvent(new Event('change', { bubbles: true }));

    saveAllBtn.dispatchEvent(new Event('click', { bubbles: true }));
    await new Promise(resolve => setTimeout(resolve, 30));

    assert.equal(fetchedRequests.length, 2);
    assert.equal(fetchedRequests[0].url, '/customer-transmittals/8/signed-scan');
    assert.equal(fetchedRequests[0].options.headers.Accept, 'application/json');
    assert.equal(fetchedRequests[0].options.headers['X-CSRF-TOKEN'], 'csrf-token');
    assert.equal(fetchedRequests[1].url, '/customer-transmittals/9/signed-scan');
    assert.deepEqual(submittedDrafts, ['/customer-transmittals/8/signed-scan:document', '/customer-transmittals/9/signed-scan:document']);
    assert.equal(reloadCount, 1, 'Page should reload when redirect URL matches current URL with hash');
});

test('transmittal upload and Save all remember top-bar signed scan buttons for GLSViewSnap', async () => {
    const html = `<!doctype html>
    <html>
    <body>
        <div class="vehicle-show-header-bar">
            <div class="vehicle-show-actions rfp-actions"></div>
        </div>
        <section id="section-transmittal">
            <section id="signedTransmittal">
                <div id="transmittal-pending-uploads-bar" class="rfp-pending-bar" data-transmittal-pending-bar>
                    <strong data-transmittal-pending-title>Documents selected for upload (<span data-transmittal-pending-count>0</span>)</strong>
                    <button type="button" id="transmittal-banner-save-all-btn" data-transmittal-save-all-btn disabled>Save all (<span data-transmittal-pending-count>0</span>)</button>
                    <button type="button" id="transmittal-clear-all-drafts-btn" data-transmittal-clear-all-btn>Clear all staged</button>
                </div>
                <div class="rfp-registration-vehicle">
                    <div class="rfp-registration-files rfp-registration-files--multi">
                        <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="dealer">
                            <button type="button" data-transmittal-document-open="transmittal-document-modal">Transmittal to Dealer</button>
                            <form action="/customer-transmittals/8/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                <input type="hidden" name="_token" value="csrf-token">
                                <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" required>
                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                <button type="submit">Upload Signed Transmittal</button>
                            </form>
                        </section>
                        <section class="transmittal-step-container rfp-registration-file" data-transmittal-document-step="cnc">
                            <button type="button" data-transmittal-document-open="transmittal-document-modal-9">Transmittal to C&amp;C</button>
                            <form action="/customer-transmittals/9/signed-scan" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm-9">
                                <input type="hidden" name="_token" value="csrf-token">
                                <input type="file" name="document" id="signedTransmittalFile-9" class="form-control transmittal-file-input" required>
                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status></p>
                                <button type="submit">Upload Signed Transmittal</button>
                            </form>
                        </section>
                    </div>
                </div>
            </section>
        </section>
    </body>
    </html>`;

    const { document } = parseHTML(html);
    const remembered = [];
    const window = {
        document,
        addEventListener() {},
        location: {
            href: 'http://127.0.0.1:8006/lto/9?section=transmittal&transmittal_id=8&from=transmittals#section-transmittal',
            reload() {},
        },
        GLSDialog: {
            confirm: async () => true,
            alert: async () => {},
        },
        GLSViewSnap: {
            snap() {},
            remember(targets, options) {
                remembered.push({ targets, options });
            },
        },
    };

    const context = vm.createContext({
        window,
        document,
        Event,
        console,
        URL,
        FormData: class { constructor(form) { this.form = form; } },
        fetch: async () => ({
            ok: true,
            json: async () => ({
                success: true,
                redirect_url: 'http://127.0.0.1:8006/lto/9?section=transmittal&transmittal_id=8&from=transmittals#section-transmittal',
            }),
        }),
    });

    vm.runInContext(transmittalUploadScript, context);

    // 1. Single-form submit remembers that form's top-bar signed scan button
    const form1 = document.getElementById('signedTransmittalForm');
    form1.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    assert.deepEqual(JSON.parse(JSON.stringify(remembered[0])), {
        targets: ['.vehicle-show-header-bar [data-transmittal-document-open="transmittal-document-modal"]'],
        options: { block: 'start' },
    });

    // 2. Save all remembers all uploaded forms' top-bar signed scan buttons
    const input1 = document.getElementById('signedTransmittalFile');
    const input2 = document.getElementById('signedTransmittalFile-9');
    const saveAllBtn = document.getElementById('transmittal-banner-save-all-btn');

    Object.defineProperty(input1, 'files', { value: [{ name: 'dealer.pdf', size: 2048, type: 'application/pdf' }], configurable: true });
    input1.dispatchEvent(new Event('change', { bubbles: true }));
    Object.defineProperty(input2, 'files', { value: [{ name: 'cnc.pdf', size: 4096, type: 'application/pdf' }], configurable: true });
    input2.dispatchEvent(new Event('change', { bubbles: true }));

    saveAllBtn.dispatchEvent(new Event('click', { bubbles: true }));
    await new Promise(resolve => setTimeout(resolve, 30));

    assert.deepEqual(JSON.parse(JSON.stringify(remembered[1])), {
        targets: [
            '.vehicle-show-header-bar [data-transmittal-document-open="transmittal-document-modal"]',
            '.vehicle-show-header-bar [data-transmittal-document-open="transmittal-document-modal-9"]',
        ],
        options: { block: 'start' },
    });
});
