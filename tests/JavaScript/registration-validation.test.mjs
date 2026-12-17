import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8');
const registrationView = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const checkWorkflow = registrationView.slice(
    registrationView.indexOf('    function payloadDocumentTypes('),
    registrationView.indexOf('    function queueAcceptedAutoSave('),
);
const plain = value => JSON.parse(JSON.stringify(value));
const settle = () => new Promise(resolve => setImmediate(resolve));

function load(document, window = {}) {
    vm.runInNewContext(script, { window, document, CustomEvent: globalThis.CustomEvent });
    return window.GLSRegistrationValidation;
}

function modal(window = {}) {
    const document = { activeElement: null, events: [], dispatchEvent(event) { this.events.push(event); } };
    function element(tag = 'div') {
        const attributes = new Map();
        const listeners = new Map();
        let text = '';
        const item = {
            tagName: tag.toUpperCase(), children: [], dataset: {}, hidden: false, value: '', isConnected: true,
            get textContent() { return this.children.length ? this.children.map(child => child.textContent).join('') : text; },
            set textContent(value) { text = String(value); this.children = []; },
            appendChild(child) { this.children.push(child); return child; },
            replaceChildren(...children) { text = ''; this.children = children; },
            setAttribute(name, value) { attributes.set(name, String(value)); },
            removeAttribute(name) { attributes.delete(name); },
            getAttribute(name) { return attributes.get(name); },
            addEventListener(name, listener) {
                if (!listeners.has(name)) listeners.set(name, []);
                listeners.get(name).push(listener);
            },
            dispatch(name, properties = {}) {
                const event = { target: item, prevented: false, preventDefault() { this.prevented = true; }, ...properties };
                (listeners.get(name) || []).forEach(listener => listener(event));
                item[`on${name}`]?.(event);
                return event;
            },
            focus() { document.activeElement = this; },
            querySelectorAll(selector) {
                const parts = selector.split(',').map(s => s.trim());
                const matches = child => {
                    return parts.some(sel => {
                        if (sel === '[data-registration-validation-close]' && child.isClose) return true;
                        if (sel === '[data-registration-validation-cancel]' && child.isCancel) return true;
                        if (sel.startsWith('.') && (child.className || '').split(/\s+/).includes(sel.slice(1))) return true;
                        const attribute = sel.match(/^\[([^=]+)="([^"]+)"\]$/);
                        return attribute && child.getAttribute(attribute[1]) === attribute[2];
                    });
                };
                const descendants = node => node.children.flatMap(child => [child, ...descendants(child)]);
                return descendants(this).filter(matches);
            },
            querySelector(selector) { return this.querySelectorAll(selector)[0] || null; },
        };
        return item;
    }
    document.createElement = element;
    const trigger = element('button');
    document.activeElement = trigger;
    const dialog = element('dialog');
    dialog.open = false;
    dialog.openings = 0;
    dialog.showModal = () => { dialog.open = true; dialog.openings++; };
    dialog.close = () => { dialog.open = false; dialog.dispatch('close'); };
    dialog.getBoundingClientRect = () => ({ left: 100, right: 700, top: 100, bottom: 600 });
    const names = ['vehicle-picker', 'vehicle', 'vehicle-label', 'tabs', 'document', 'document-title', 'filename', 'document-errors', 'empty', 'general', 'general-errors',
        'heading', 'description', 'mismatch-fields', 'inline-alert', 'default-actions', 'mismatch-actions', 'mismatch-confirm', 'mismatch-cancel',
        'checking', 'check-status', 'check-progress'];
    const nodes = Object.fromEntries(names.map(name => [name, element(name === 'vehicle' ? 'select' : 'div')]));
    nodes['mismatch-actions'].hidden = true;
    nodes['mismatch-fields'].hidden = true;
    nodes['inline-alert'].hidden = true;
    nodes.checking.hidden = true;
    nodes['mismatch-cancel'].isCancel = true;
    const close = element('button');
    close.isClose = true;
    const footerClose = element('button');
    footerClose.isClose = true;
    dialog.appendChild(close);
    dialog.appendChild(footerClose);
    Object.values(nodes).forEach(node => dialog.appendChild(node));
    const query = dialog.querySelector.bind(dialog);
    dialog.querySelector = selector => {
        const name = selector.match(/^\[data-validation-([^\]]+)\]$/)?.[1];
        return name ? nodes[name] : query(selector);
    };
    let legacyMismatchLookups = 0;
    document.getElementById = id => {
        if (id === 'registration-mismatch-modal') legacyMismatchLookups++;
        return ({ 'rfp-registration-validation-modal': dialog })[id] || null;
    };
    return {
        api: load(document, window), window, document, dialog, trigger, close, footerClose, nodes,
        mismatchFields: nodes['mismatch-fields'], mismatchTabs: nodes.tabs, mismatchConfirm: nodes['mismatch-confirm'], mismatchCancel: nodes['mismatch-cancel'],
        get legacyMismatchLookups() { return legacyMismatchLookups; },
    };
}

function checkingUploads(ui) {
    const types = ['official_receipt', 'certificate_of_registration'];
    const inputs = types.map(type => ({ name: type, dataset: { docType: type }, file: { name: type + '.pdf' } }));
    const form = { action: '/rfp/88/registration', dataset: { itemId: '88', vehicleCs: 'CS-88' }, querySelectorAll: () => inputs };
    const checks = new Map(), requests = [], saves = [];
    const context = {
        window: ui.window,
        pendingDocumentChecks: new Set(), uploadAttempts: new WeakMap(), rfpIsLockedByOther: false,
        getSelectedFile: input => input.file,
        documentInput: (form, type) => inputs.find(input => input.dataset.docType === type),
        getDocumentCheck: (form, type) => checks.get(type),
        setDocumentCheck: (form, type, check) => checks.set(type, check),
        isCurrentDocumentCheck: () => true,
        clearValidationFailure() {}, updatePendingBannerAndButtons() {}, showZoneStatus() {}, csrfToken: () => 'token',
        async undoStagedFile(input) { input.file = null; },
        registrationPayload(form, type) {
            const fields = new Map(inputs.filter(input => !type || input.dataset.docType === type).map(input => [input.name, input.file]));
            return { get: key => fields.get(key), append: (key, value) => fields.set(key, value), set: (key, value) => fields.set(key, value), delete: key => fields.delete(key) };
        },
        recordValidationFailure(form, result, message) {
            return ui.api.buildEntry({ itemId: form.dataset.itemId, vehicleLabel: 'Vehicle: CS-88',
                documents: inputs.map(input => ({ type: input.dataset.docType, filename: input.file.name })), errors: result?.errors, message });
        },
        autoSaveVehicle(form, type) { saves.push(type); },
        fetch(url, options) { return new Promise((resolve, reject) => { requests.push({ type: types.find(type => options.body.get(type)), resolve, reject }); }); },
        setTimeout,
    };
    vm.runInNewContext(checkWorkflow, context);
    return {
        requests, saves,
        check: type => context.checkRegistrationDocuments(form, false, type),
        respond(type, result, ok = false) {
            const request = requests.find(request => request.type === type && !request.finished);
            assert.ok(request, 'Expected a pending ' + type + ' request');
            request.finished = true;
            if (result instanceof Error && !(result instanceof SyntaxError)) request.reject(result);
            else request.resolve({ ok, async json() { if (result instanceof SyntaxError) throw result; return result; } });
        },
    };
}

test('groups and deduplicates OR and CR issues independently', () => {
    const api = load();
    const shared = 'Engine number does not match.';
    const entry = api.buildEntry({
        vehicleLabel: 'Honda ABC 123',
        documents: [{ type: 'official_receipt', filename: 'receipt.pdf' }, { type: 'certificate_of_registration', filename: 'registration.pdf' }],
        errors: {
            official_receipt: [shared, shared, 'Receipt date is missing.'],
            'certificate_of_registration.number': [shared, 'Plate number does not match.'],
        },
        message: 'Generic response summary should not repeat the detailed issues.',
    });
    assert.deepEqual(plain(entry), {
        vehicleLabel: 'Honda ABC 123',
        documents: [
            { type: 'official_receipt', filename: 'receipt.pdf', errors: [shared, 'Receipt date is missing.'] },
            { type: 'certificate_of_registration', filename: 'registration.pdf', errors: [shared, 'Plate number does not match.'] },
        ],
        generalErrors: [],
    });
});

test('retains saved-document errors and maps physical plate issues to CR', () => {
    const api = load();
    const entry = api.buildEntry({
        documents: [{ type: 'certificate_of_registration', filename: 'new-cr.png' }],
        errors: {
            'documents[official_receipt]': ['Previously saved OR has the wrong engine number.'],
            documents: { certificate_of_registration: ['Unreadable chassis number.'] },
            has_physical_plate: ['Choose whether the vehicle has a physical plate.'],
            registration: ['Registration review is unavailable.'],
            unrelated_field: ['Registration review is unavailable.'],
        },
    });
    assert.deepEqual(plain(entry.documents), [
        { type: 'official_receipt', filename: '', errors: ['Previously saved OR has the wrong engine number.'] },
        { type: 'certificate_of_registration', filename: 'new-cr.png', errors: ['Unreadable chassis number.', 'Choose whether the vehicle has a physical plate.'] },
    ]);
    assert.deepEqual(plain(entry.generalErrors), ['Registration review is unavailable.']);
});

test('keeps unrelated issues general and uses the response message only when no detail exists', () => {
    const api = load();
    const documents = [{ type: 'official_receipt', filename: 'or.pdf' }];
    const entry = api.buildEntry({ documents, errors: { vehicle: ['Vehicle cannot be edited.'] }, message: 'Upload failed.' });
    assert.deepEqual(plain(entry.documents[0].errors), []);
    assert.deepEqual(plain(entry.generalErrors), ['Vehicle cannot be edited.']);
    assert.deepEqual(plain(api.buildEntry({ documents, message: 'Connection interrupted.' }).generalErrors), ['Connection interrupted.']);
    assert.ok(api.buildEntry().generalErrors.length);
    assert.equal(api.open(entry), false);
});

test('the document switch shows only the selected document errors and escapes uploaded text', () => {
    const ui = modal();
    const entry = ui.api.buildEntry({
        vehicleLabel: '<img src=x onerror=alert(1)>',
        documents: [{ type: 'official_receipt', filename: '<or>.pdf' }, { type: 'certificate_of_registration', filename: 'cr.pdf' }],
        errors: { official_receipt: ['OR engine mismatch.', 'OR address mismatch.'], certificate_of_registration: ['<script>alert(1)</script>'] },
    });
    assert.equal(ui.api.open(entry), true);
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].textContent, '<img src=x onerror=alert(1)>');
    assert.equal(ui.nodes.filename.textContent, '<or>.pdf');
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['OR engine mismatch.', 'OR address mismatch.']);
    const [or, cr] = ui.nodes.tabs.children;
    assert.equal(or.getAttribute('aria-selected'), 'true');
    assert.equal(or.children[1].textContent, '2');
    cr.dispatch('click');
    assert.equal(cr.getAttribute('aria-selected'), 'true');
    assert.equal(or.tabIndex, -1);
    assert.equal(ui.nodes.filename.textContent, 'cr.pdf');
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['<script>alert(1)</script>']);
    assert.equal(ui.nodes['document-errors'].children[0].children.length, 0);
    assert.equal(ui.nodes.document.getAttribute('aria-labelledby'), 'rfp-validation-tab-certificate_of_registration');
    const event = cr.dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(event.prevented, true);
    assert.equal(ui.document.activeElement, or);
    assert.equal(or.getAttribute('aria-selected'), 'true');
});

test('batch uploads select vehicles without combining their document errors', () => {
    const ui = modal();
    const first = ui.api.buildEntry({ vehicleLabel: 'Vehicle one', documents: [{ type: 'official_receipt', filename: 'one.pdf' }], errors: { official_receipt: ['Vehicle one issue.'] } });
    const second = ui.api.buildEntry({ vehicleLabel: 'Vehicle two', documents: [{ type: 'official_receipt', filename: 'two.pdf' }, { type: 'certificate_of_registration', filename: 'two-cr.pdf' }], errors: { certificate_of_registration: ['Vehicle two issue.'], registration: ['General vehicle two issue.'] } });
    ui.api.open([first, second]);
    assert.equal(ui.nodes['vehicle-picker'].hidden, false);
    assert.deepEqual(ui.nodes.vehicle.children.map(item => item.textContent), ['Vehicle one', 'Vehicle two']);
    ui.nodes.vehicle.value = '1';
    ui.nodes.vehicle.dispatch('change');
    assert.equal(ui.nodes.filename.textContent, 'two-cr.pdf');
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Vehicle two issue.']);
    assert.deepEqual(ui.nodes['general-errors'].children.map(item => item.textContent), ['General vehicle two issue.']);
    ui.nodes.tabs.children[0].dispatch('click');
    assert.equal(ui.nodes.empty.hidden, false);
    assert.deepEqual(ui.nodes['document-errors'].children, []);
    assert.equal(ui.nodes.filename.textContent, 'two.pdf');
});

test('close buttons and Escape dismiss the dialog while backdrop clicks keep it open', () => {
    const ui = modal();
    const entry = ui.api.buildEntry({ errors: { registration: ['Upload rejected.'] } });
    ui.api.open(entry);
    assert.equal(ui.nodes.tabs.hidden, true);
    assert.equal(ui.nodes.document.hidden, true);
    assert.equal(ui.nodes.general.hidden, false);
    assert.equal(ui.document.activeElement, ui.close);
    ui.footerClose.dispatch('click');
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.document.activeElement, ui.trigger);
    ui.api.open(entry);
    const escape = ui.dialog.dispatch('cancel');
    assert.equal(escape.prevented, true);
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.document.activeElement, ui.trigger);
    ui.api.open(entry);
    ui.dialog.dispatch('click', { clientX: 150, clientY: 150 });
    assert.equal(ui.dialog.open, true);
    ui.dialog.dispatch('click', { clientX: 5, clientY: 5 });
    assert.equal(ui.dialog.open, true);
    ui.close.dispatch('click');
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.document.activeElement, ui.trigger);
});


test('mismatch review uses the OR/CR switch modal, shows every value safely and confirms only the active document', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'model', label: 'Model', current: 'OLD', proposed: 'IGNORED' },
        { field: 'color', label: 'Color', current: 'WHITE', proposed: '<RED>', document_type: 'official_receipt' },
        { field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'certificate_of_registration' },
        { field: 'engine_no', label: 'Engine', current: 'OLD', proposed: 'NEW' },
    ]);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.legacyMismatchLookups, 0);
    assert.equal(ui.nodes['default-actions'].hidden, true);
    assert.equal(ui.nodes['mismatch-actions'].hidden, false);
    assert.equal(ui.nodes['document-errors'].hidden, true);
    const [orTab, crTab] = ui.mismatchTabs.children;
    assert.equal(orTab.dataset.documentType, 'official_receipt');
    assert.equal(crTab.dataset.documentType, 'certificate_of_registration');
    assert.equal(orTab.getAttribute('aria-selected'), 'true');
    assert.equal(ui.nodes['document-title'].textContent, 'Official Receipt (OR)');
    assert.equal(ui.mismatchFields.children.length, 2);
    assert.equal(ui.mismatchFields.children[0].children[2].children[0].textContent, 'OR value');
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, '<RED>');
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].children.length, 0);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept OR and upload');
    assert.equal(ui.document.activeElement, ui.mismatchCancel);

    crTab.dispatch('click');
    assert.equal(crTab.getAttribute('aria-selected'), 'true');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchFields.children[0].children[2].children[0].textContent, 'CR value');
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, 'BLUE');
    assert.equal(ui.mismatchConfirm.textContent, 'Accept CR and upload');

    orTab.dispatch('click');
    ui.mismatchConfirm.dispatch('click');
    const result = await answer;
    assert.equal(result.accepted, true);
    assert.equal(result.docType, 'official_receipt');
    assert.equal(result.remainingMismatches.length, 1);
    assert.equal(result.remainingMismatches[0].document_type, 'certificate_of_registration');
    // Multi-document in-modal flow: modal remains open for the counterpart document,
    // places a check mark icon at the resolved switch, and switches to the pending tab.
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchTabs.children[0].querySelector('.rfp-validation-count').textContent, '✓');
    assert.equal(ui.mismatchTabs.children[0].querySelector('.rfp-validation-count').className.includes('rfp-count-accepted'), true);
    assert.equal(ui.mismatchTabs.children[1].getAttribute('aria-selected'), 'true');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept CR and upload');

    // Confirming the counterpart document completes the session and closes the modal.
    ui.mismatchConfirm.dispatch('click');
    assert.equal(ui.mismatchTabs.children[1].querySelector('.rfp-validation-count').textContent, '✓');
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.document.activeElement, ui.trigger);
    assert.equal(ui.nodes['default-actions'].hidden, false);
    assert.equal(ui.nodes['mismatch-actions'].hidden, true);
});

test('cancelling mismatch review does not acknowledge the upload', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([{ field: 'address', current: 'OLD', proposed: 'NEW' }]);
    await Promise.resolve();
    await Promise.resolve();
    ui.mismatchCancel.dispatch('click');
    const res = await answer;
    assert.equal(res.accepted, false);
    assert.equal(res.cancelled, true);
    assert.equal(res.docType, 'official_receipt');
    assert.equal(ui.dialog.open, false);
    assert.equal(await ui.api.requestMismatchConfirmation([{ field: 'model', proposed: 'OTHER MODEL' }]), false);
});

test('Escape and the header close button dismiss mismatch review without acknowledging it', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([{ field: 'customer', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' }]);
    await Promise.resolve();
    await Promise.resolve();
    ui.dialog.dispatch('cancel');
    const res = await answer;
    assert.equal(res.accepted, false);
    assert.equal(res.cancelled, true);
    assert.equal(res.docType, 'certificate_of_registration');
    assert.equal(ui.document.activeElement, ui.trigger);

    const second = ui.api.requestMismatchConfirmation([{ field: 'color', current: 'OLD', proposed: 'NEW' }]);
    await Promise.resolve();
    await Promise.resolve();
    ui.close.dispatch('click');
    assert.equal((await second).cancelled, true);
});

test('cancelling mismatch review after switching to CR cancels CR specifically', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'RED', document_type: 'official_receipt' },
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'certificate_of_registration' }
    ]);
    await Promise.resolve();
    await Promise.resolve();
    ui.mismatchTabs.children[1].dispatch('click');
    ui.mismatchCancel.dispatch('click');
    const res = await answer;
    assert.equal(res.accepted, false);
    assert.equal(res.cancelled, true);
    assert.equal(res.docType, 'certificate_of_registration');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchTabs.children[1].querySelector('.rfp-validation-count').textContent, '✕');
    assert.equal(ui.mismatchTabs.children[1].querySelector('.rfp-validation-count').className.includes('rfp-count-cancelled'), true);
    // Dismissing the remaining OR concludes the session
    ui.mismatchCancel.dispatch('click');
    assert.equal(ui.dialog.open, false);
});

test('appending mismatches in real-time enables the CR switch while the modal is open', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'RED', document_type: 'official_receipt' }
    ]);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.api.isMismatchModalOpen(), true);
    // Both switches are always shown: OR on the left, CR on the right (disabled until it has issues).
    assert.equal(ui.mismatchTabs.hidden, false);
    assert.equal(ui.mismatchTabs.children.length, 2);
    assert.equal(ui.mismatchTabs.children[1].disabled, true);
    assert.equal(ui.mismatchFields.children.length, 1);

    const crAnswer = ui.api.requestMismatchConfirmation([
        { field: 'engine_no', current: 'ENG-OLD', proposed: 'ENG-NEW', document_type: 'certificate_of_registration' }
    ]);
    assert.equal(ui.mismatchTabs.children[0].textContent, 'OR1');
    assert.equal(ui.mismatchTabs.children[1].textContent, 'CR1');
    assert.equal(ui.mismatchTabs.children[1].disabled, false);
    // The active OR selection is kept.
    assert.equal(ui.mismatchTabs.children[0].getAttribute('aria-selected'), 'true');

    ui.mismatchTabs.children[1].dispatch('click');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchFields.children[0].children[2].children[0].textContent, 'CR value');
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, 'ENG-NEW');

    ui.mismatchConfirm.dispatch('click');
    const crResult = await crAnswer;
    assert.equal(crResult.accepted, true);
    assert.equal(crResult.docType, 'certificate_of_registration');
    assert.equal(crResult.otherDocType, 'official_receipt');
    assert.equal(crResult.remainingMismatches.length, 1);
    assert.equal(crResult.remainingMismatches[0].document_type, 'official_receipt');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchTabs.children[1].querySelector('.rfp-validation-count').textContent, '✓');

    ui.mismatchConfirm.dispatch('click');
    assert.equal(ui.dialog.open, false);
});

test('validation errors raised during a mismatch review wait until the decision is made', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([{ field: 'color', current: 'A', proposed: 'B', document_type: 'official_receipt' }]);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(ui.api.open(ui.api.buildEntry({ documents: [{ type: 'certificate_of_registration', filename: 'cr.pdf' }], errors: { certificate_of_registration: ['CR unreadable.'] } })), true);
    assert.equal(ui.nodes['mismatch-actions'].hidden, false);
    assert.equal(ui.mismatchFields.children.length, 1);
    ui.mismatchConfirm.dispatch('click');
    assert.equal((await answer).accepted, true);
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['mismatch-actions'].hidden, true);
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['CR unreadable.']);
});

test('a mismatch review requested while validation details are open waits for them to close', async () => {
    const ui = modal();
    ui.api.open(ui.api.buildEntry({ errors: { registration: ['Upload rejected.'] } }));
    const answer = ui.api.requestMismatchConfirmation([{ field: 'color', current: 'A', proposed: 'B', document_type: 'certificate_of_registration' }]);
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(ui.nodes['mismatch-actions'].hidden, true);
    ui.footerClose.dispatch('click');
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['mismatch-actions'].hidden, false);
    ui.mismatchCancel.dispatch('click');
    assert.equal((await answer).docType, 'certificate_of_registration');
});

test('CR upload shows issues first, simultaneous OR upload updates in real time, and deciding one marks check/X and leaves counterpart in same modal', async () => {
    const ui = modal();

    // 1. CR uploaded first -> modal opens for CR
    const crAnswer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'certificate_of_registration' }
    ]);
    await Promise.resolve();
    await Promise.resolve();

    assert.equal(ui.dialog.open, true);
    // OR tab on left (disabled, count 0), CR tab on right (active, count 1)
    const [orTab, crTab] = ui.mismatchTabs.children;
    assert.equal(orTab.textContent, 'OR0');
    assert.equal(orTab.disabled, true);
    assert.equal(crTab.textContent, 'CR1');
    assert.equal(crTab.getAttribute('aria-selected'), 'true');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept CR and upload');

    // 2. OR finishes validation simultaneously while CR modal is open -> OR issues update in real time
    const orAnswer = ui.api.requestMismatchConfirmation([
        { field: 'engine_no', current: 'ENG-OLD', proposed: 'ENG-NEW', document_type: 'official_receipt' }
    ]);
    await Promise.resolve();

    // Real-time update: OR tab enabled and shows count 1 without opening another modal
    assert.equal(ui.mismatchTabs.children[0].textContent, 'OR1');
    assert.equal(ui.mismatchTabs.children[0].disabled, false);
    // User is still viewing CR
    assert.equal(ui.mismatchTabs.children[1].getAttribute('aria-selected'), 'true');

    // 3. User accepts CR and uploads
    ui.mismatchConfirm.dispatch('click');
    const crResult = await crAnswer;
    assert.equal(crResult.accepted, true);
    assert.equal(crResult.docType, 'certificate_of_registration');

    // Modal STAYS OPEN in the same modal!
    assert.equal(ui.dialog.open, true);
    // CR switch tab now has a check icon '✓'
    assert.equal(ui.mismatchTabs.children[1].querySelector('.rfp-validation-count').textContent, '✓');
    assert.equal(ui.mismatchTabs.children[1].querySelector('.rfp-validation-count').className.includes('rfp-count-accepted'), true);
    // Modal automatically switched to OR tab
    assert.equal(ui.mismatchTabs.children[0].getAttribute('aria-selected'), 'true');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept OR and upload');

    // If user clicks back to CR tab, CR's mismatches are gone and show resolved status
    ui.mismatchTabs.children[1].dispatch('click');
    assert.equal(ui.mismatchFields.children.length, 0);
    assert.equal(ui.nodes.empty.hidden, false);
    assert.equal(ui.nodes.empty.textContent.includes('accepted'), true);
    assert.equal(ui.mismatchConfirm.disabled, true);

    // Switch back to OR and accept its upload.
    ui.mismatchTabs.children[0].dispatch('click');
    ui.mismatchConfirm.dispatch('click');
    const orResult = await orAnswer;
    assert.equal(orResult.accepted, true);
    assert.equal(orResult.docType, 'official_receipt');

    // Both documents are now resolved -> modal closes!
    assert.equal(ui.dialog.open, false);
});

for (const [docType, siblingType, short, siblingShort] of [
    ['official_receipt', 'certificate_of_registration', 'OR', 'CR'],
    ['certificate_of_registration', 'official_receipt', 'CR', 'OR'],
]) {
    for (const accept of [true, false]) {
        test(`${accept ? 'accepting' : 'cancelling'} ${short} asks before proceeding while ${siblingShort} is checking`, async () => {
            const prompts = [];
            let confirm;
            const ui = modal({ GLSDialog: { confirm(message, options) {
                prompts.push({ message, options });
                return new Promise(resolve => { confirm = resolve; });
            } } });
            const token = ui.api.beginMismatchCheck(siblingType);
            let settled = false;
            const answer = ui.api.requestMismatchConfirmation([
                { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: docType },
            ]).then(outcome => { settled = true; return outcome; });
            const button = accept ? ui.mismatchConfirm : ui.mismatchCancel;

            button.dispatch('click');
            button.dispatch('click');
            await Promise.resolve();
            assert.equal(prompts.length, 1);
            assert.match(prompts[0].message, new RegExp(`${siblingShort} is still being checked`));
            assert.equal(prompts[0].options.cancelText, 'Keep waiting');
            assert.equal(settled, false);
            assert.equal(ui.document.events.length, 0);
            assert.equal(ui.api.hasCancelledHistory(), false);

            confirm(false);
            await settle();
            assert.equal(settled, false);
            assert.equal(ui.dialog.open, true);
            assert.equal(button.disabled, false);
            assert.equal(ui.api.hasCancelledHistory(), false);

            button.dispatch('click');
            assert.equal(prompts.length, 2);
            confirm(true);
            const outcome = await answer;
            assert.equal(outcome.accepted, accept);
            assert.equal(outcome.docType, docType);
            assert.equal(outcome.proceedWithoutWaiting, true);
            assert.equal(ui.api.hasCancelledHistory(), !accept);
            assert.equal(ui.document.events.length, accept ? 0 : 1);
            assert.equal(ui.dialog.open, true);
            assert.equal(ui.mismatchTabs.children.find(tab => tab.dataset.documentType === siblingType).getAttribute('aria-busy'), 'true');
            ui.api.endMismatchCheck(token);
            assert.equal(ui.dialog.open, false);
        });
    }
}

test('late CR issues keep updating during confirmation and approval applies only to the chosen OR', async () => {
    let confirm;
    const ui = modal({ GLSDialog: { confirm() { return new Promise(resolve => { confirm = resolve; }); } } });
    const token = ui.api.beginMismatchCheck('certificate_of_registration');
    const orAnswer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
    ]);
    ui.mismatchConfirm.dispatch('click');

    const crAnswer = ui.api.requestMismatchConfirmation([
        { field: 'engine_no', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' },
    ]);
    ui.api.endMismatchCheck(token);
    assert.equal(ui.mismatchTabs.children[1].disabled, false);
    assert.equal(ui.mismatchTabs.children[1].textContent, 'CR1');
    ui.mismatchTabs.children[1].dispatch('click');

    confirm(true);
    assert.equal((await orAnswer).docType, 'official_receipt');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept CR and upload');
    ui.mismatchCancel.dispatch('click');
    assert.equal((await crAnswer).accepted, false);
    assert.equal(ui.dialog.open, false);
});

test('finished checks do not add a confirmation to the existing footer actions', async () => {
    let prompts = 0;
    const ui = modal({ GLSDialog: { confirm() { prompts++; return Promise.resolve(true); } } });
    const token = ui.api.beginMismatchCheck('certificate_of_registration');
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
    ]);
    ui.api.endMismatchCheck(token);
    ui.mismatchConfirm.dispatch('click');
    assert.equal((await answer).accepted, true);
    assert.equal(prompts, 0);
    assert.equal(ui.dialog.open, false);
});

test('cancelling validation errors waits for confirmation and targets only the selected vehicle document', async () => {
    let confirm;
    const ui = modal({ GLSDialog: { confirm() { return new Promise(resolve => { confirm = resolve; }); } } });
    const token = ui.api.beginMismatchCheck('certificate_of_registration');
    ui.api.open({ itemId: '88', documents: [{ type: 'official_receipt', filename: 'OR.pdf' }], errors: { official_receipt: ['Unreadable OR.'] } });
    ui.mismatchCancel.dispatch('click');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.document.events.length, 0);
    confirm(false);
    await settle();
    assert.equal(ui.document.events.length, 0);

    ui.mismatchCancel.dispatch('click');
    confirm(true);
    await settle();
    assert.equal(ui.dialog.open, false);
    assert.deepEqual(plain(ui.document.events[0].detail), { docType: 'official_receipt', vehicleIndex: 0, itemId: '88' });
    ui.api.endMismatchCheck(token);
});

test('a late mismatch review preserves an earlier cancellation awaiting confirmation', async () => {
    let confirm;
    const ui = modal({ GLSDialog: { confirm() { return new Promise(resolve => { confirm = resolve; }); } } });
    const token = ui.api.beginMismatchCheck('certificate_of_registration');
    ui.api.open({ itemId: '88', documents: [{ type: 'official_receipt', filename: 'OR.pdf' }], errors: { official_receipt: ['Unreadable OR.'] } });
    ui.mismatchCancel.dispatch('click');
    const crAnswer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'certificate_of_registration' },
    ], { itemId: '88' });
    ui.api.endMismatchCheck(token);

    confirm(true);
    await settle();
    assert.equal(ui.document.events[0].detail.docType, 'official_receipt');
    assert.equal(ui.api.getCancelledHistory('88')[0].docType, 'official_receipt');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept CR and upload');
    ui.mismatchConfirm.dispatch('click');
    assert.equal((await crAnswer).accepted, true);
});

test('starting document checks does not automatically open the validation modal', () => {
    const ui = modal();
    const or = ui.api.beginMismatchCheck('official_receipt');
    const cr = ui.api.beginMismatchCheck('certificate_of_registration');
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.dialog.openings, 0);
    ui.api.endMismatchCheck(or);
    ui.api.endMismatchCheck(cr);
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.dialog.openings, 0);
});

test('reviewing the first result shows the sibling checking indicator inside the modal', async () => {
    const ui = modal();
    const or = ui.api.beginMismatchCheck('official_receipt');
    const cr = ui.api.beginMismatchCheck('certificate_of_registration');
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
    ]);
    ui.api.endMismatchCheck(or);
    assert.equal(ui.dialog.openings, 1);
    assert.equal(ui.nodes.checking.hidden, false);
    assert.equal(ui.nodes['check-status'].textContent, 'Checking CR...');
    assert.equal(ui.nodes['mismatch-actions'].hidden, false);
    assert.equal(ui.mismatchConfirm.textContent, 'Accept OR and upload');
    ui.dialog.dispatch('click', { clientX: 5, clientY: 5 });
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.api.hasCancelledHistory(), false);

    ui.api.endMismatchCheck(cr);
    assert.equal(ui.nodes.checking.hidden, true);
    assert.equal(ui.dialog.open, true);
    ui.mismatchConfirm.dispatch('click');
    assert.equal((await answer).accepted, true);
    assert.equal(ui.dialog.open, false);
});

test('the checking indicator also appears alongside validation errors and updates as each file finishes', () => {
    const ui = modal();
    const or = ui.api.beginMismatchCheck('official_receipt');
    const cr = ui.api.beginMismatchCheck('certificate_of_registration');
    ui.api.open({ documents: [{ type: 'official_receipt', filename: 'OR.pdf' }], errors: { official_receipt: ['Unreadable OR.'] } });
    assert.equal(ui.dialog.openings, 1);
    assert.equal(ui.nodes['check-status'].textContent, 'Checking OR and CR...');
    ui.api.endMismatchCheck(or);
    assert.equal(ui.nodes['check-status'].textContent, 'Checking CR...');
    assert.equal(ui.nodes.checking.hidden, false);
    assert.equal(ui.nodes.document.hidden, false);
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Unreadable OR.']);
    ui.api.endMismatchCheck(cr);
    assert.equal(ui.nodes.checking.hidden, true);
    assert.equal(ui.dialog.open, true);
    ui.close.dispatch('click');
});

for (const [first, second] of [
    ['official_receipt', 'certificate_of_registration'],
    ['certificate_of_registration', 'official_receipt'],
]) {
    test(`late ${second} validation errors update its count without erasing ${first} results`, async () => {
        const ui = modal();
        const uploads = checkingUploads(ui);
        const firstCheck = uploads.check(first), secondCheck = uploads.check(second);
        uploads.respond(first, { errors: { [first]: ['First issue.', 'Another issue.'] } });
        await firstCheck;
        assert.equal(ui.nodes['check-status'].textContent, `Checking ${second === 'official_receipt' ? 'OR' : 'CR'}...`);
        assert.equal(ui.nodes.tabs.children.find(tab => tab.dataset.documentType === first).textContent.endsWith('2'), true);
        const selectedTab = ui.nodes.tabs.children.find(tab => tab.dataset.documentType === first);
        selectedTab.dispatch('click');
        selectedTab.focus();

        uploads.respond(second, { errors: { [second]: ['Late issue.'] } });
        await secondCheck;
        assert.equal(ui.dialog.openings, 1);
        assert.equal(ui.nodes.tabs.children.find(tab => tab.dataset.documentType === first).textContent.endsWith('2'), true);
        assert.equal(ui.nodes.tabs.children.find(tab => tab.dataset.documentType === second).textContent.endsWith('1'), true);
        assert.equal(ui.nodes.tabs.children.find(tab => tab.dataset.documentType === first).getAttribute('aria-selected'), 'true');
        assert.equal(ui.document.activeElement.dataset.documentType, first);
        assert.equal(ui.nodes.checking.hidden, true);
        ui.nodes.tabs.children.find(tab => tab.dataset.documentType === second).dispatch('click');
        assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Late issue.']);
    });
}

test('a late failed check updates the live review after its sibling was accepted without closing it', async () => {
    const ui = modal({ GLSDialog: { confirm: async () => true } });
    const uploads = checkingUploads(ui);
    const orCheck = uploads.check('official_receipt'), crCheck = uploads.check('certificate_of_registration');
    uploads.respond('official_receipt', { mismatch_required: true, mismatches: [
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
    ] });
    await settle();
    ui.mismatchConfirm.dispatch('click');
    await settle();
    uploads.respond('official_receipt', { success: true, validated: true }, true);
    await orCheck;
    assert.deepEqual(uploads.saves, ['official_receipt']);
    assert.equal(ui.dialog.open, true);

    uploads.respond('certificate_of_registration', { errors: { certificate_of_registration: ['Unreadable chassis number.'] } });
    await crCheck;
    assert.equal(ui.dialog.openings, 1);
    assert.equal(ui.nodes.tabs.children[0].querySelector('.rfp-validation-count').textContent, '✓');
    assert.equal(ui.nodes.tabs.children[1].querySelector('.rfp-validation-count').textContent, '1');
    assert.equal(ui.nodes.tabs.children[1].getAttribute('aria-selected'), 'true');
    assert.equal(ui.nodes.checking.hidden, true);
    ui.mismatchCancel.dispatch('click');
    assert.equal(ui.dialog.open, false);
});

for (const failure of [new Error('Connection interrupted.'), new SyntaxError('Invalid server response.')]) {
    test(`late ${failure.name} keeps its message in the same review and stops the loading indicator`, async () => {
        const ui = modal({ GLSDialog: { confirm: async () => true } });
        const uploads = checkingUploads(ui);
        const orCheck = uploads.check('official_receipt'), crCheck = uploads.check('certificate_of_registration');
        uploads.respond('official_receipt', { mismatch_required: true, mismatches: [
            { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
        ] });
        await settle();
        ui.mismatchConfirm.dispatch('click');
        await settle();
        uploads.respond('official_receipt', { success: true, validated: true }, true);
        await orCheck;
        uploads.respond('certificate_of_registration', failure);
        await crCheck;
        assert.equal(ui.dialog.openings, 1);
        assert.equal(ui.dialog.open, true);
        assert.equal(ui.nodes.general.hidden, false);
        assert.equal(ui.nodes['general-errors'].children.length, 1);
        assert.equal(ui.nodes.checking.hidden, true);
        ui.close.dispatch('click');
    });
}

test('live counts replace a document result, deduplicate messages, and keep the sibling count', () => {
    const ui = modal();
    const documents = [{ type: 'official_receipt', filename: 'OR.pdf' }, { type: 'certificate_of_registration', filename: 'CR.pdf' }];
    ui.api.open({ itemId: '88', documents, errors: { official_receipt: ['Issue A.', 'Issue B.'], certificate_of_registration: ['CR issue.'] } });
    ui.api.open({ itemId: '88', documents, errors: { official_receipt: ['Replacement issue.', 'Replacement issue.'] } });
    assert.equal(ui.nodes.tabs.children[0].querySelector('.rfp-validation-count').textContent, '1');
    assert.equal(ui.nodes.tabs.children[1].querySelector('.rfp-validation-count').textContent, '1');
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Replacement issue.']);
    assert.equal(ui.dialog.openings, 1);
});

test('validation from another vehicle does not inherit the open vehicle document counts', () => {
    const ui = modal();
    const documents = [{ type: 'official_receipt', filename: 'OR.pdf' }, { type: 'certificate_of_registration', filename: 'CR.pdf' }];
    ui.api.open({ itemId: '88', documents, errors: { official_receipt: ['Vehicle 88 issue.'] } });
    ui.api.open({ itemId: '89', documents, errors: { certificate_of_registration: ['Vehicle 89 issue.'] } });
    assert.equal(ui.nodes.tabs.children[0].querySelector('.rfp-validation-count').textContent, '0');
    assert.equal(ui.nodes.tabs.children[1].querySelector('.rfp-validation-count').textContent, '1');
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Vehicle 89 issue.']);
});

test('a clean sibling check completed before review is shown as checked instead of a disabled zero', async () => {
    const ui = modal();
    const uploads = checkingUploads(ui);
    const orCheck = uploads.check('official_receipt'), crCheck = uploads.check('certificate_of_registration');
    uploads.respond('certificate_of_registration', { success: true, validated: true }, true);
    await crCheck;
    assert.equal(ui.dialog.open, false);
    uploads.respond('official_receipt', { mismatch_required: true, mismatches: [
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
    ] });
    await settle();
    const cr = ui.nodes.tabs.children[1];
    assert.equal(cr.dataset.documentState, 'checked');
    assert.equal(cr.disabled, false);
    cr.dispatch('click');
    assert.match(ui.nodes.empty.textContent, /checked.*ready to upload/i);
    ui.nodes.tabs.children[0].dispatch('click');
    ui.mismatchCancel.dispatch('click');
    await orCheck;
});

test('a clean late result and successful save both publish into the open modal', async () => {
    const ui = modal();
    const uploads = checkingUploads(ui);
    const orCheck = uploads.check('official_receipt'), crCheck = uploads.check('certificate_of_registration');
    uploads.respond('official_receipt', { mismatch_required: true, mismatches: [
        { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
    ] });
    await settle();
    assert.equal(ui.nodes.tabs.children[1].disabled, true);
    uploads.respond('certificate_of_registration', { success: true, validated: true }, true);
    await crCheck;
    assert.equal(ui.nodes.tabs.children[1].dataset.documentState, 'checked');
    assert.equal(ui.nodes.tabs.children[1].disabled, false);
    ui.api.reportDocumentState('certificate_of_registration', 'saved', { itemId: '88', filename: 'certificate_of_registration.pdf' });
    ui.nodes.tabs.children[1].dispatch('click');
    assert.equal(ui.nodes.tabs.children[1].dataset.documentState, 'saved');
    assert.match(ui.nodes.empty.textContent, /uploaded/i);
    assert.equal(ui.mismatchCancel.disabled, true);
    ui.nodes.tabs.children[0].dispatch('click');
    ui.mismatchCancel.dispatch('click');
    await orCheck;
});

test('plate number mismatch hides and disables Accept button even alongside other mismatches', async () => {
    const ui = modal();
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
        { field: 'plate_assignment', label: 'Special plate request', current: 'ABC1234', proposed: 'XYZ9999', document_type: 'official_receipt' },
    ]);

    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchConfirm.hidden, true);
    assert.equal(ui.mismatchConfirm.disabled, true);

    // Attempting to trigger click on the hidden/disabled Accept button must not resolve as accepted
    ui.mismatchConfirm.dispatch('click');
    assert.equal(ui.dialog.open, true);

    // Cancelling still works cleanly
    ui.mismatchCancel.dispatch('click');
    const result = await answer;
    assert.equal(result.accepted, false);
    assert.equal(result.cancelled, true);
    assert.equal(ui.dialog.open, false);
});

test('non-overridable customer name error shows System value and OR/CR value cards with soft-disabled Accept that alerts inline inside the modal', () => {
    const alerts = [];
    const ui = modal({
        GLSDialog: {
            alert(message, options) {
                alerts.push({ message, options });
                return Promise.resolve();
            },
        },
    });
    const entry = ui.api.buildEntry({
        vehicleLabel: 'Vehicle: CS-88',
        documents: [
            { type: 'official_receipt', filename: 'SAMPLE CUSTOMER OR.jpg' },
            { type: 'certificate_of_registration', filename: 'SAMPLE CUSTOMER CR.jpg' },
        ],
        errors: {
            official_receipt: ['Customer name not matched.'],
        },
        mismatches: [
            {
                field: 'customer',
                label: 'Customer name',
                current: 'SAMPLE CUSTOMER',
                proposed: 'Sample Customer',
                document_type: 'official_receipt',
            },
        ],
    });

    assert.equal(ui.api.open(entry), true);
    assert.equal(ui.dialog.open, true);
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Customer name not matched.']);
    assert.equal(ui.mismatchFields.hidden, false);
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchFields.children[0].children[0].textContent, 'Customer name');
    assert.equal(ui.mismatchFields.children[0].children[1].children[0].textContent, 'System value');
    assert.equal(ui.mismatchFields.children[0].children[1].children[1].textContent, 'SAMPLE CUSTOMER');
    assert.equal(ui.mismatchFields.children[0].children[2].children[0].textContent, 'OR value');
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, 'Sample Customer');
    assert.equal(ui.mismatchConfirm.hidden, false);
    assert.equal(ui.mismatchConfirm.getAttribute('aria-disabled'), 'true');
    assert.equal(ui.mismatchConfirm.textContent, 'Accept OR and upload');
    assert.equal(ui.nodes['inline-alert'].hidden, true);

    ui.mismatchConfirm.dispatch('click');
    assert.equal(ui.dialog.open, true);
    assert.equal(alerts.length, 0);
    assert.equal(ui.nodes['inline-alert'].hidden, false);
    assert.equal(ui.nodes['inline-alert'].textContent, 'Customer Name must be correct to accept file');
});

test('validation error with customer comparison during open mismatch review shows soft-disabled Accept and alerts inline inside the modal', async () => {
    const alerts = [];
    const ui = modal({
        GLSDialog: {
            alert(message, options) {
                alerts.push({ message, options });
                return Promise.resolve();
            },
        },
    });
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'certificate_of_registration' },
    ]);
    await Promise.resolve();
    await Promise.resolve();

    ui.api.open(ui.api.buildEntry({
        documents: [{ type: 'official_receipt', filename: 'SAMPLE CUSTOMER OR.jpg' }],
        errors: { official_receipt: ['Customer name not matched.'] },
        mismatches: [
            {
                field: 'customer',
                label: 'Customer name',
                current: 'SAMPLE CUSTOMER',
                proposed: 'Not found on document',
                document_type: 'official_receipt',
            },
        ],
    }));

    // Accept the CR mismatch; the modal should move to the OR validation error with its comparison card.
    ui.mismatchConfirm.dispatch('click');
    assert.equal((await answer).accepted, true);
    assert.equal(ui.dialog.open, true);
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Customer name not matched.']);
    assert.equal(ui.mismatchFields.hidden, false);
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchFields.children[0].children[1].children[1].textContent, 'SAMPLE CUSTOMER');
    assert.equal(ui.mismatchFields.children[0].children[2].children[0].textContent, 'OR value');
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, 'Not found on document');
    assert.equal(ui.mismatchConfirm.hidden, false);
    assert.equal(ui.mismatchConfirm.getAttribute('aria-disabled'), 'true');
    assert.equal(ui.mismatchConfirm.textContent, 'Accept OR and upload');

    ui.mismatchConfirm.dispatch('click');
    assert.equal(ui.dialog.open, true);
    assert.equal(alerts.length, 0);
    assert.equal(ui.nodes['inline-alert'].hidden, false);
    assert.equal(ui.nodes['inline-alert'].textContent, 'Customer Name must be correct to accept file');
});

test('customer name mismatch disables Accept button even alongside other mismatches and shows inline notice inside modal when clicked', async () => {
    const alerts = [];
    const ui = modal({
        GLSDialog: {
            alert(message, options) {
                alerts.push({ message, options });
                return Promise.resolve();
            },
        },
    });
    const answer = ui.api.requestMismatchConfirmation([
        { field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
        { field: 'customer', label: 'Customer name', current: 'SAMPLE CUSTOMER', proposed: 'OTHER CUSTOMER', document_type: 'official_receipt' },
    ]);

    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchConfirm.hidden, false);
    assert.equal(ui.mismatchConfirm.getAttribute('aria-disabled'), 'true');
    assert.equal(ui.mismatchConfirm.textContent, 'Accept OR and upload');
    assert.equal(ui.mismatchFields.children.length, 2);

    // Clicking the disabled Accept button must not accept or open a second modal; it must show the inline notice.
    ui.mismatchConfirm.dispatch('click');
    assert.equal(ui.dialog.open, true);
    assert.equal(alerts.length, 0);
    assert.equal(ui.nodes['inline-alert'].hidden, false);
    assert.equal(ui.nodes['inline-alert'].textContent, 'Customer Name must be correct to accept file');

    // Cancelling still works cleanly.
    ui.mismatchCancel.dispatch('click');
    const result = await answer;
    assert.equal(result.accepted, false);
    assert.equal(result.cancelled, true);
    assert.equal(ui.dialog.open, false);
});

test('customer name mismatch while waiting for sibling file shows all issues and alerts inline inside the same modal without opening another modal', async () => {
    const prompts = [];
    const ui = modal({
        GLSDialog: {
            alert(message) { prompts.push({ type: 'alert', message }); return Promise.resolve(); },
            confirm(message) { prompts.push({ type: 'confirm', message }); return Promise.resolve(true); },
        },
    });
    const uploads = checkingUploads(ui);
    const orCheck = uploads.check('official_receipt');
    const crCheck = uploads.check('certificate_of_registration');

    uploads.respond('official_receipt', {
        mismatch_required: true,
        mismatches: [
            { field: 'customer', label: 'Customer name', current: 'SAMPLE CUSTOMER', proposed: 'OTHER CUSTOMER', document_type: 'official_receipt' },
            { field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
        ],
    });
    await settle();

    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes.checking.hidden, false);
    assert.equal(ui.mismatchFields.children.length, 2);
    assert.equal(ui.mismatchConfirm.hidden, false);
    assert.equal(ui.mismatchConfirm.getAttribute('aria-disabled'), 'true');

    // Clicking disabled Accept while CR is still checking must NOT open confirm or alert modal;
    // it must show the inline alert inside #rfp-registration-validation-modal.
    ui.mismatchConfirm.dispatch('click');
    assert.equal(prompts.length, 0);
    assert.equal(ui.nodes['inline-alert'].hidden, false);
    assert.equal(ui.nodes['inline-alert'].textContent, 'Customer Name must be correct to accept file');

    // Sibling CR finishes cleanly in the same reactive modal.
    uploads.respond('certificate_of_registration', { success: true, validated: true }, true);
    await crCheck;
    assert.equal(ui.nodes.tabs.children[1].dataset.documentState, 'checked');

    // Cancelling OR finishes cleanly.
    ui.mismatchCancel.dispatch('click');
    await orCheck;
    assert.equal(ui.dialog.open, false);
});

test('each vehicle gets its own dedicated modal so cancelling or accepting only affects that specific vehicle', async () => {
    const ui = modal();
    let v89OrResolved = false;
    let v89CrResolved = false;

    const v88Or = ui.api.requestMismatchConfirmation(
        [{ field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' }],
        { itemId: '88', vehicleLabel: 'Vehicle: CS-88', filenames: { official_receipt: 'v88-or.pdf', certificate_of_registration: 'v88-cr.pdf' } },
    );
    const v88Cr = ui.api.requestMismatchConfirmation(
        [{ field: 'engine_no', label: 'Engine number', current: 'ENG-88', proposed: 'ENG-88-X', document_type: 'certificate_of_registration' }],
        { itemId: '88', vehicleLabel: 'Vehicle: CS-88', filenames: { official_receipt: 'v88-or.pdf', certificate_of_registration: 'v88-cr.pdf' } },
    );

    // Vehicle 89 mismatches arrive while Vehicle 88's modal is still open — must queue, never merge into Vehicle 88.
    const v89Or = ui.api.requestMismatchConfirmation(
        [{ field: 'color', label: 'Color', current: 'RED', proposed: 'GREEN', document_type: 'official_receipt' }],
        { itemId: '89', vehicleLabel: 'Vehicle: CS-89', filenames: { official_receipt: 'v89-or.pdf', certificate_of_registration: 'v89-cr.pdf' } },
    ).then(result => { v89OrResolved = true; return result; });
    const v89Cr = ui.api.requestMismatchConfirmation(
        [{ field: 'chassis_no', label: 'Chassis number', current: 'CHS-89', proposed: 'CHS-89-X', document_type: 'certificate_of_registration' }],
        { itemId: '89', vehicleLabel: 'Vehicle: CS-89', filenames: { official_receipt: 'v89-or.pdf', certificate_of_registration: 'v89-cr.pdf' } },
    ).then(result => { v89CrResolved = true; return result; });

    await settle();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].hidden, false);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-88');
    assert.equal(ui.nodes.filename.textContent, 'v88-or.pdf');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, 'BLUE');

    // Vehicle 88: cancel OR, accept CR.
    ui.mismatchCancel.dispatch('click');
    const v88OrResult = await v88Or;
    assert.equal(v88OrResult.cancelled, true);
    assert.equal(v88OrResult.docType, 'official_receipt');
    assert.equal(ui.document.events.length, 1);
    assert.equal(ui.document.events[0].detail.itemId, '88');
    assert.equal(ui.document.events[0].detail.docType, 'official_receipt');
    assert.equal(v89OrResolved, false);
    assert.equal(v89CrResolved, false);

    // Still inside Vehicle 88's modal, now on CR tab.
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-88');
    assert.equal(ui.nodes.filename.textContent, 'v88-cr.pdf');
    ui.mismatchConfirm.dispatch('click');
    const v88CrResult = await v88Cr;
    assert.equal(v88CrResult.accepted, true);
    assert.equal(v88CrResult.docType, 'certificate_of_registration');

    // Closing Vehicle 88 automatically opens Vehicle 89's own dedicated modal.
    await settle();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.dialog.openings, 2);
    assert.equal(ui.nodes['vehicle-label'].hidden, false);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-89');
    assert.equal(ui.nodes.filename.textContent, 'v89-or.pdf');
    assert.equal(ui.mismatchFields.children.length, 1);
    assert.equal(ui.mismatchFields.children[0].children[2].children[1].textContent, 'GREEN');

    // Vehicle 89: accept OR, cancel CR.
    ui.mismatchConfirm.dispatch('click');
    const v89OrResult = await v89Or;
    assert.equal(v89OrResult.accepted, true);
    assert.equal(v89OrResult.docType, 'official_receipt');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes.filename.textContent, 'v89-cr.pdf');

    ui.mismatchCancel.dispatch('click');
    const v89CrResult = await v89Cr;
    assert.equal(v89CrResult.cancelled, true);
    assert.equal(v89CrResult.docType, 'certificate_of_registration');
    assert.equal(ui.dialog.open, false);

    // Cancel events and cancelled history stay strictly scoped to each vehicle.
    assert.equal(ui.document.events.length, 2);
    assert.equal(ui.document.events[1].detail.itemId, '89');
    assert.equal(ui.document.events[1].detail.docType, 'certificate_of_registration');
    assert.equal(ui.api.getCancelledHistory('88').length, 1);
    assert.equal(ui.api.getCancelledHistory('88')[0].docType, 'official_receipt');
    assert.equal(ui.api.getCancelledHistory('89').length, 1);
    assert.equal(ui.api.getCancelledHistory('89')[0].docType, 'certificate_of_registration');
});

test('validation errors and pending checks from another vehicle stay isolated and open in a dedicated queued modal', async () => {
    let confirmCalls = 0;
    const ui = modal({ GLSDialog: { confirm: async () => { confirmCalls++; return true; } } });

    // Vehicle 89 is checking in the background while Vehicle 88 has an open mismatch review.
    const v89Token = ui.api.beginMismatchCheck('certificate_of_registration', { itemId: '89', vehicleLabel: 'Vehicle: CS-89' });
    const v88Answer = ui.api.requestMismatchConfirmation(
        [{ field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' }],
        { itemId: '88', vehicleLabel: 'Vehicle: CS-88', filenames: { official_receipt: 'v88-or.pdf' } },
    );

    // Vehicle 89's background check must not show "Checking..." in Vehicle 88's modal.
    assert.equal(ui.nodes.checking.hidden, true);

    // Vehicle 89 hits a hard validation error while Vehicle 88's mismatch modal is open — must queue, not mix into Vehicle 88.
    ui.api.open({
        itemId: '89',
        vehicleLabel: 'Vehicle: CS-89',
        documents: [
            { type: 'official_receipt', filename: 'v89-or.pdf' },
            { type: 'certificate_of_registration', filename: 'v89-cr.pdf' },
        ],
        errors: {
            official_receipt: ['Customer name not matched.'],
            certificate_of_registration: ['Chassis number not matched.'],
        },
    });
    ui.api.endMismatchCheck(v89Token);

    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-88');
    assert.equal(ui.mismatchTabs.children[1].disabled, true);

    // Accepting Vehicle 88 must not prompt about Vehicle 89's check and must immediately open Vehicle 89's dedicated modal.
    ui.mismatchConfirm.dispatch('click');
    assert.equal((await v88Answer).accepted, true);
    assert.equal(confirmCalls, 0);

    await settle();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-89');
    assert.equal(ui.mismatchCancel.textContent, 'Cancel OR upload');

    // Cancelling OR in Vehicle 89's validation modal cancels only OR and stays open for Vehicle 89's CR error.
    ui.mismatchCancel.dispatch('click');
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.document.events.length, 1);
    assert.equal(ui.document.events[0].detail.itemId, '89');
    assert.equal(ui.document.events[0].detail.docType, 'official_receipt');
    assert.equal(ui.mismatchCancel.textContent, 'Cancel CR upload');
    assert.deepEqual(ui.nodes['document-errors'].children.map(item => item.textContent), ['Chassis number not matched.']);

    ui.mismatchCancel.dispatch('click');
    assert.equal(ui.dialog.open, false);
    assert.equal(ui.document.events.length, 2);
    assert.equal(ui.document.events[1].detail.itemId, '89');
    assert.equal(ui.document.events[1].detail.docType, 'certificate_of_registration');
});

test('queued validation modals dispatch cancel for the current vehicle before opening the next and reset button state', async () => {
    const ui = modal();
    const trace = [];
    const origDispatch = ui.document.dispatchEvent.bind(ui.document);
    ui.document.dispatchEvent = event => {
        trace.push(`cancel:${event.detail.itemId}:${event.detail.docType}`);
        return origDispatch(event);
    };
    const origShowModal = ui.dialog.showModal.bind(ui.dialog);
    ui.dialog.showModal = () => {
        trace.push(`open:${ui.nodes['vehicle-label'].textContent}`);
        return origShowModal();
    };

    // Vehicle 91 fails validation first; Vehicle 92 fails while Vehicle 91 is open and queues cleanly.
    ui.api.open({
        itemId: '91',
        vehicleLabel: 'Vehicle: CS-91',
        documents: [{ type: 'official_receipt', filename: 'v91-or.pdf' }],
        errors: { official_receipt: ['Document not clear.'] },
    }, { queueIfOpen: true });
    ui.api.open({
        itemId: '92',
        vehicleLabel: 'Vehicle: CS-92',
        documents: [{ type: 'certificate_of_registration', filename: 'v92-cr.pdf' }],
        errors: { certificate_of_registration: ['Color not matched.'] },
    }, { queueIfOpen: true });

    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-91');
    assert.equal(ui.mismatchCancel.textContent, 'Cancel OR upload');
    assert.equal(ui.mismatchCancel.disabled, false);

    ui.mismatchCancel.dispatch('click');
    await settle();

    // Vehicle 91 cancel must fire before Vehicle 92's modal opens.
    assert.deepEqual(trace, ['open:Vehicle: CS-91', 'cancel:91:official_receipt', 'open:Vehicle: CS-92']);
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-92');
    assert.equal(ui.mismatchCancel.textContent, 'Cancel CR upload');
    assert.equal(ui.mismatchCancel.disabled, false);

    ui.mismatchCancel.dispatch('click');
    await settle();
    assert.equal(ui.dialog.open, false);

    // After a cancelled mismatch modal on Vehicle 93, a queued general-error modal on Vehicle 94 resets cancel button state.
    const v93 = ui.api.requestMismatchConfirmation(
        [{ field: 'color', label: 'Color', current: 'WHITE', proposed: 'RED', document_type: 'official_receipt' }],
        { itemId: '93', vehicleLabel: 'Vehicle: CS-93', filenames: { official_receipt: 'v93-or.pdf' } },
    );
    ui.api.open({
        itemId: '94',
        vehicleLabel: 'Vehicle: CS-94',
        documents: [],
        generalErrors: ['The documents could not be checked.'],
    }, { queueIfOpen: true });

    ui.mismatchCancel.dispatch('click');
    assert.equal((await v93).cancelled, true);
    await settle();

    assert.equal(ui.dialog.open, true);
    assert.equal(ui.nodes['vehicle-label'].textContent, 'Vehicle: CS-94');
    assert.equal(ui.mismatchCancel.disabled, false);
    assert.equal(ui.mismatchCancel.textContent, 'Cancel upload');
});

test('opening a mismatch review focuses the document with issues instead of an already-checked sibling tab', async () => {
    const ui = modal();

    // CR already passed validation, then OR is uploaded with a mismatch.
    ui.api.reportDocumentState('certificate_of_registration', 'checked', {
        itemId: '95',
        vehicleLabel: 'Vehicle: CS-95',
        filename: 'v95-cr.pdf',
    });
    const orDecision = ui.api.requestMismatchConfirmation(
        [{ field: 'color', label: 'Color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' }],
        { itemId: '95', vehicleLabel: 'Vehicle: CS-95', filenames: { official_receipt: 'v95-or.pdf', certificate_of_registration: 'v95-cr.pdf' } },
    );

    await settle();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchTabs.children[0].getAttribute('aria-selected'), 'true');
    assert.equal(ui.mismatchTabs.children[1].getAttribute('aria-selected'), 'false');
    assert.equal(ui.nodes['document-title'].textContent, 'Official Receipt (OR)');
    assert.equal(ui.nodes.filename.textContent, 'v95-or.pdf');
    assert.equal(ui.mismatchFields.hidden, false);

    // User can still switch manually to the checked CR tab to inspect it.
    ui.mismatchTabs.children[1].dispatch('click');
    assert.equal(ui.mismatchTabs.children[1].getAttribute('aria-selected'), 'true');
    assert.equal(ui.nodes['document-title'].textContent, 'Certificate of Registration (CR)');

    ui.mismatchTabs.children[0].dispatch('click');
    ui.mismatchCancel.dispatch('click');
    assert.equal((await orDecision).cancelled, true);

    // Reverse: OR already passed validation, then CR is uploaded with a mismatch -> must default to CR.
    ui.api.reportDocumentState('official_receipt', 'checked', {
        itemId: '96',
        vehicleLabel: 'Vehicle: CS-96',
        filename: 'v96-or.pdf',
    });
    const crDecision = ui.api.requestMismatchConfirmation(
        [{ field: 'color', label: 'Color', current: 'RED', proposed: 'GREEN', document_type: 'certificate_of_registration' }],
        { itemId: '96', vehicleLabel: 'Vehicle: CS-96', filenames: { official_receipt: 'v96-or.pdf', certificate_of_registration: 'v96-cr.pdf' } },
    );

    await settle();
    assert.equal(ui.dialog.open, true);
    assert.equal(ui.mismatchTabs.children[0].getAttribute('aria-selected'), 'false');
    assert.equal(ui.mismatchTabs.children[1].getAttribute('aria-selected'), 'true');
    assert.equal(ui.nodes['document-title'].textContent, 'Certificate of Registration (CR)');
    assert.equal(ui.nodes.filename.textContent, 'v96-cr.pdf');

    ui.mismatchCancel.dispatch('click');
    assert.equal((await crDecision).cancelled, true);
});





