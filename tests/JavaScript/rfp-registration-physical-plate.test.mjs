import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { File } from 'node:buffer';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const validationScript = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8');
const uploadScript = blade.match(/<script>\s*(\(function\(\) \{\s*'use strict';\s*const STORE_NAME[\s\S]*?)<\/script>/)[1]
    .replace('@json((string) $rfp->id)', '"14"')
    .replace('    initRegistrationDraftStorage();', '')
    .replace(/\}\)\(\);\s*$/, `
        openDatabase = async function() { return testDatabase; };
        globalThis.uploads = { handleFileSelection, saveFileToIndexedDB, restoreFilesFromIndexedDB, autoSaveVehicle, handleUploadAll, setupFileInputListeners, checkRegistrationDocuments, updatePendingBannerAndButtons, updatePhysicalPlateQuestion };
    })();`);
const settle = async () => { await new Promise(resolve => setImmediate(resolve)); };

function element(properties = {}) {
    const classes = new Set();
    return Object.assign({
        dataset: {}, style: {}, listeners: {}, attributes: {}, children: [], hidden: false, disabled: false, value: '',
        classList: {
            add(value) { classes.add(value); },
            remove(value) { classes.delete(value); },
            contains(value) { return classes.has(value); },
            toggle(value, force) {
                const add = force === undefined ? !classes.has(value) : force;
                if (add) classes.add(value);
                else classes.delete(value);
                return add;
            },
        },
        addEventListener(type, listener) { this.listeners[type] = listener; },
        setAttribute(name, value) {
            this.attributes[name] = String(value);
            if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = String(value);
        },
        removeAttribute(name) {
            delete this.attributes[name];
            if (name.startsWith('data-')) delete this.dataset[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())];
        },
        scrollIntoView() {}, focus() { this.focused = true; }, reportValidity() {},
        closest() { return null; },
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; },
        querySelectorAll(selector) {
            const attribute = selector.match(/^\[([^=\]]+)(?:="([^"]*)")?\]$/);
            const matches = node => {
                if (attribute) {
                    const key = attribute[1].replace(/^data-/, '').replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
                    const value = attribute[1].startsWith('data-') ? node.dataset[key] : node.attributes[attribute[1]];
                    return value !== undefined && (attribute[2] === undefined || String(value) === attribute[2]);
                }
                return node.tagName?.toLowerCase() === selector.toLowerCase();
            };
            return this.children.flatMap(child => [ ...(matches(child) ? [child] : []), ...(child.querySelectorAll?.(selector) || []) ]);
        },
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; },
        append(...children) { children.forEach(child => this.appendChild(child)); },
        replaceChildren(...children) { this.children = []; this.append(...children); },
        remove() { if (this.parentNode) this.parentNode.children = this.parentNode.children.filter(child => child !== this); },
    }, properties);
}

function setup({ stored = new Map(), fail = false, errors = { registration: ['Document rejected.'] }, vehicleCount = 1 } = {}) {
    const requests = [];
    const checks = [];
    const settings = { fail, errors, approvePlate: true };
    const platePrompts = [];
    const modalOpens = [];
    const validationProgressStates = [];
    function createVehicle(itemId) {
        const values = Object.fromEntries(['model', 'color', 'address'].map(field => [field, element({ textContent: `OLD ${field}` })]));
        const article = element({ querySelectorAll(selector) {
            const field = selector.match(/data-registration-field="([^"]+)"/)?.[1];
            return values[field] ? [values[field]] : [];
        } });
        const confirmPlate = element({ disabled: true });
        const undoPlate = element({ hidden: true });
        const plateConfirmation = element({ value: '0' });
        const question = element({ hidden: true, querySelector(selector) {
            return { '[data-confirm-physical-plate]': confirmPlate, '[data-undo-physical-plate]': undoPlate, '[data-physical-plate-confirmed]': plateConfirmation }[selector] || null;
        } });
        const plate = element({ name: 'has_physical_plate', disabled: true, closest() { return question; } });
        const submit = element({ textContent: `Upload documents for vehicle ${Number(itemId) - 51}` });
        const validationSummary = element({ hidden: true });
        const validationDetails = element({ hidden: true });
        const checkStatus = element();
        const checkProgress = element({ hidden: true });
        const retryCheck = element({ hidden: true });
        const form = element({
            action: `/rfp/14/items/${itemId}/registration`, dataset: { itemId, vehicleCs: `CS-${itemId}` }, plate,
            querySelector(selector) {
                if (selector === '[data-vehicle-upload-submit]') return submit;
                if (selector === '[data-registration-validation-summary]') return validationSummary;
                if (selector === '[data-registration-validation-details]') return validationDetails;
                if (selector === '[data-registration-check-status]') return checkStatus;
                if (selector === '[data-registration-check-progress]') return checkProgress;
                if (selector === '[data-registration-check-retry]') return retryCheck;
                if (selector === 'input[data-doc-type="certificate_of_registration"]') return inputs[1];
                return null;
            },
            querySelectorAll() { return inputs; },
        });
        const inputs = ['official_receipt', 'certificate_of_registration'].map(type => {
            const status = element(), error = element();
            const picker = element();
            const savedFileName = element();
            const savedFile = element({ hidden: true, querySelector(selector) {
                return selector === '[data-registration-saved-file-name]' ? savedFileName : null;
            } });
            const zone = element({ querySelector(selector) {
                return { '[data-physical-plate-select]': type === 'certificate_of_registration' ? plate : null,
                    '[data-registration-drop-status]': status, '[data-registration-drop-error]': error,
                    '[data-registration-file-picker]': picker, '[data-registration-saved-file]': savedFile }[selector] || null;
            } });
            zone.picker = picker;
            zone.savedFile = savedFile;
            zone.savedFileName = savedFileName;
            let badge = element();
            const parentNode = element({
                querySelector() { return badge; },
                appendChild(node) { badge = node; },
            });
            const input = element({
                name: type, files: [], parentNode, zone, error,
                dataset: { itemId, docType: type, serverLocked: 'false' },
                closest(selector) { return selector === 'form' ? form : zone; },
            });
            Object.defineProperty(input, 'value', {
                get() { return this.files.length ? this.files[0].name : ''; },
                set(value) { if (value === '') this.files = []; },
            });
            return input;
        });
        return { form, inputs, plate, confirmPlate, undoPlate, question, submit, validationSummary, validationDetails, article, values, checkStatus, checkProgress, retryCheck };
    }
    const vehicles = Array.from({ length: vehicleCount }, (_, index) => createVehicle(String(52 + index)));
    const inputs = vehicles.flatMap(vehicle => vehicle.inputs);
    const progressElements = Object.fromEntries(['status', 'message', 'files'].map(name => [
        `rfp-upload-progress-${name}`, element(),
    ]));
    const progressDialog = element({
        open: false,
        openings: 0,
        showModal() { this.open = true; this.openings++; document.activeElement = this; },
        close() { this.open = false; },
    });
    const minimizeButton = element({ textContent: '−' });
    const batchButton = element({ textContent: 'Upload all' });
    const document = {
        readyState: 'complete',
        activeElement: vehicles[0].submit,
        documentElement: element({ style: { overflow: 'auto' } }),
        listeners: {},
        addEventListener(type, listener) { this.listeners[type] = listener; },
        getElementById(id) {
            if (id === 'rfp-upload-progress-modal') return progressDialog;
            if (id === 'rfp-upload-minimize-btn') return minimizeButton;
            if (id === 'rfp-banner-upload-all-btn') return batchButton;
            if (progressElements[id]) return progressElements[id];
            const articleVehicle = vehicles.find(vehicle => id === `vehicle-registration-${vehicle.form.dataset.itemId}`);
            if (articleVehicle) return articleVehicle.article;
            const vehicle = vehicles.find(vehicle => id === `registration-physical-plate-${vehicle.form.dataset.itemId}`);
            if (vehicle) return vehicle.plate;
            return inputs.find(input => id === `registration-${input.dataset.itemId}-${input.name}`) || null;
        },
        querySelector() { return null; },
        querySelectorAll(selector) {
            if (selector === '.rfp-registration-file-input') return inputs;
            if (selector === 'form.rfp-registration-upload') return vehicles.map(vehicle => vehicle.form);
            return [];
        },
        createElement(tagName) { return element({ tagName: String(tagName).toUpperCase() }); },
    };
    const testDatabase = {
        close() {},
        transaction() {
            let deleting = false;
            const tx = { objectStore() { return {
                put(record) { stored.set(record.storage_key, { ...record }); },
                delete(key) { deleting = true; stored.delete(key); },
                index() { return { getAll() {
                    const request = { result: [...stored.values()] };
                    queueMicrotask(() => request.onsuccess?.());
                    return request;
                } }; },
            }; } };
            queueMicrotask(() => {
                const complete = () => tx.oncomplete?.();
                if (deleting && settings.deferCleanup) settings.deferCleanup(complete);
                else complete();
            });
            return tx;
        },
    };
    class FormData {
        constructor(source) {
            this.values = new Map();
            if (source && !source.plate.disabled) this.set('has_physical_plate', source.plate.value);
        }
        append(key, value) { this.values.set(key, value); }
        set(key, value) { this.values.set(key, value); }
        delete(key) { this.values.delete(key); }
        get(key) { return this.values.get(key); }
        entries() { return this.values.entries(); }
        [Symbol.iterator]() { return this.entries(); }
    }
    const fetch = async (url, options = {}) => {
        if (String(url).includes('/registration/cancelled-history') && options.method === 'GET') {
            return { ok: true, async json() { return { entries: [] }; } };
        }
        if (url && String(url).includes('/activity')) {
            return { ok: true, async json() { return { in_conflict: false, success: true }; } };
        }
        if (typeof options?.body?.get === 'function' && options.body.get('validation_only') === '1') {
            checks.push({ url, ...options });
            const outcome = settings.checkRespond ? await settings.checkRespond(url, options)
                : { fail: settings.checkFail, errors: settings.checkErrors };
            return { ok: !outcome.fail, async json() {
                return outcome.fail ? { errors: outcome.errors, mismatch_required: Boolean(outcome.mismatches?.length), mismatches: outcome.mismatches } : { success: true, validated: true };
            } };
        }
        requests.push({ url, ...options });
        const outcome = settings.respond ? await settings.respond(url) : settings;
        return { ok: !outcome.fail, async json() {
            if (settings.readResult) return settings.readResult();
            return outcome.fail ? { errors: outcome.errors, mismatch_required: Boolean(outcome.mismatches?.length), mismatches: outcome.mismatches } : { success: true, values: outcome.values };
        } };
    };
    let reloads = 0;
    const window = {
        addEventListener() {},
        fetch, FormData, location: { pathname: '/rfp/14', search: '', reload() { reloads++; } },
        GLSRegistrationUpload: { async send(url, payload, options = {}) {
            if (settings.send) return settings.send(url, payload, options);
            const files = Array.from(payload.entries()).filter(([, file]) => file instanceof Blob).map(([field, file]) => ({
                field, filename: file.name, size: file.size, loaded: file.size, total: file.size, percent: 100, state: 'uploaded',
            }));
            options.onProgress?.({ files, uploaded: true, lengthComputable: true });
            return fetch(url, { method: 'POST', body: payload, ...options });
        } },
        GLSDialog: { async confirm(message, options) { platePrompts.push({ message, options }); return settings.confirmPlate ? settings.confirmPlate() : settings.approvePlate; } },
    };
    const context = vm.createContext({
        document, window, fetch, FormData, testDatabase, File, Blob, console, AbortController,
        IDBKeyRange: { only(value) { return value; } },
        history: { replaceState() {} },
        setTimeout(callback, delay) { if (delay === 800) callback(); },
        setInterval: globalThis.setInterval,
        clearInterval: globalThis.clearInterval,
    });
    vm.runInContext(validationScript, context);
    window.GLSRegistrationValidation.open = entry => {
        modalOpens.push(entry);
        validationProgressStates.push(progressDialog.open);
        return true;
    };
    vm.runInContext(uploadScript, context);
    context.uploads.setupFileInputListeners();
    context.uploads.updatePendingBannerAndButtons();
    return {
        ...context.uploads, ...vehicles[0], vehicles, stored, requests, checks, settings, platePrompts, modalOpens, validationProgressStates,
        progressDialog, progressElements, minimizeButton, batchButton, document, window, get reloads() { return reloads; },
    };
}

test('upload progress can be minimized and restored without closing the dialog', () => {
    const uploader = setup();
    uploader.progressDialog.showModal();
    uploader.minimizeButton.listeners.click();
    assert.equal(uploader.progressDialog.classList.contains('is-minimized'), true);
    assert.equal(uploader.minimizeButton.textContent, '+');
    assert.equal(uploader.minimizeButton.attributes['aria-expanded'], 'false');
    assert.equal(uploader.progressDialog.open, true);

    uploader.minimizeButton.listeners.click();
    assert.equal(uploader.progressDialog.classList.contains('is-minimized'), false);
    assert.equal(uploader.minimizeButton.textContent, '−');
    assert.equal(uploader.minimizeButton.attributes['aria-expanded'], 'true');
});

// Upload lifecycle tests use a saved counterpart when replacing a single document.
async function savedCounterparts(uploader) {
    for (const vehicle of uploader.vehicles) {
        if (!vehicle.inputs.some(input => input._droppedFile || input.files.length)) continue;
        for (const input of vehicle.inputs) {
            if (!input._droppedFile && !input.files.length) input.dataset.serverLocked = 'true';
        }
        await uploader.checkRegistrationDocuments(vehicle.form);
    }
}

function progressRow(uploader, key) {
    return uploader.progressElements['rfp-upload-progress-files'].querySelector(`[data-upload-file-key="${key}"]`);
}

function fileProgress(field, file, loaded, state = 'uploading') {
    return { field, filename: file.name, size: file.size, total: file.size, loaded,
        percent: file.size ? loaded / file.size * 100 : 0, state };
}

test('OR/CR validation starts immediately for either document without its counterpart', async () => {
    for (const index of [0, 1]) {
        const uploader = setup();
        const input = uploader.inputs[index];
        await uploader.handleFileSelection(input, [new File(['document'], index ? 'CUSTOMER CR.pdf' : 'CUSTOMER OR.pdf')]);
        assert.equal(uploader.checks.length, 1);
        assert.equal(uploader.checks[0].body.get('validation_only'), '1');
        assert.equal(uploader.checks[0].body.get(input.name).name, index ? 'CUSTOMER CR.pdf' : 'CUSTOMER OR.pdf');
        assert.equal(uploader.requests.length, 0);
        assert.equal(uploader.submit.disabled, true);
    }
});

test('OR/CR validation reports a single document failure before its counterpart is selected', async () => {
    const uploader = setup();
    uploader.settings.checkFail = true;
    uploader.settings.checkErrors = { official_receipt: ['Incorrect engine number.'] };
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    assert.equal(uploader.checks.length, 1);
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.retryCheck.hidden, false);
});

test('physical plate confirmation is enabled before files are selected and carried into the CR draft', async () => {
    const uploader = setup();
    assert.equal(uploader.confirmPlate.disabled, false);
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.plate.value, '1');
    assert.equal(uploader.requests.length, 0);
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    assert.equal(uploader.plate.value, '1');
    assert.equal([...uploader.stored.values()][0].has_physical_plate, '1');
});

test('physical plate confirmation stays available while OR and CR checking is pending', async () => {
    const uploader = setup();
    const checks = [];
    uploader.settings.checkRespond = () => new Promise(resolve => { checks.push(resolve); });
    const orChecking = uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    const checking = uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    await settle();
    assert.equal(checks.length, 2);
    assert.equal(uploader.confirmPlate.disabled, false);
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.plate.value, '1');
    assert.equal(uploader.requests.length, 0);
    checks.forEach(resolve => resolve({ fail: false }));
    await Promise.all([orChecking, checking]);
    assert.equal(uploader.plate.value, '1');
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    assert.equal(uploader.requests[0].body.get('has_physical_plate'), '1');
    assert.equal(uploader.requests[0].body.get('physical_plate_confirmed'), '1');
});

test('physical plate confirmation stays clickable and saves even after the request is saved', async () => {
    const uploader = setup();
    uploader.form.dataset.registrationSaved = 'true';
    uploader.form.dataset.registrationEditing = 'false';
    uploader.question.dataset.updateUrl = '/rfp/14/vehicles/52/physical-plate';
    uploader.question.dataset.transmittalFiled = 'false';
    for (const input of uploader.inputs) input.dataset.serverLocked = 'true';
    uploader.plate.dataset.savedValue = '0';
    uploader.settings.readResult = () => ({ success: true, has_physical_plate: true });
    uploader.updatePhysicalPlateQuestion(uploader.inputs[1], null);
    assert.equal(uploader.confirmPlate.disabled, false);
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.platePrompts.length, 1);
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.requests[0].method, 'PATCH');
    assert.equal(JSON.parse(uploader.requests[0].body).has_physical_plate, true);
    assert.equal(uploader.plate.value, '1');
    assert.equal(uploader.confirmPlate.textContent, 'Yes');
    assert.equal(uploader.confirmPlate.disabled, true);
});

test('physical plate confirmation persists immediately without OR or CR and keeps file selections independent', async () => {
    const uploader = setup();
    uploader.question.dataset.updateUrl = '/rfp/14/vehicles/52/physical-plate';
    uploader.settings.readResult = () => ({ success: true, has_physical_plate: true });
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.requests[0].method, 'PATCH');
    assert.equal(JSON.parse(uploader.requests[0].body).has_physical_plate, true);
    assert.equal(uploader.plate.dataset.savedValue, '1');
    assert.equal(uploader.plate.value, '1');
    assert.equal(uploader.confirmPlate.textContent, 'Yes');
    assert.equal(uploader.confirmPlate.hidden, false);
    assert.equal(uploader.confirmPlate.disabled, true);
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.reloads, 0);
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    await uploader.handleFileSelection(uploader.inputs[1], []);
    assert.equal(uploader.plate.value, '1');
    uploader.settings.readResult = () => ({ success: true, has_physical_plate: false });
    await uploader.undoPlate.listeners.click();
    assert.equal(uploader.plate.dataset.savedValue, '0');
    assert.equal(uploader.confirmPlate.textContent, 'Confirm');
    assert.equal(uploader.confirmPlate.disabled, false);
});

test('physical plate confirmation uses its saved server value when restoring an older CR draft', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    const restored = setup({ stored: uploader.stored });
    restored.question.dataset.updateUrl = '/rfp/14/vehicles/52/physical-plate';
    restored.plate.dataset.savedValue = '1';
    await restored.restoreFilesFromIndexedDB();
    assert.equal(restored.plate.value, '1');
});

test('saved confirmed plate can be undone and confirmed without unlocking the request', async () => {
    const uploader = setup();
    uploader.form.dataset.registrationSaved = 'true';
    uploader.form.dataset.registrationEditing = 'false';
    uploader.question.dataset.updateUrl = '/rfp/14/vehicles/52/physical-plate';
    uploader.question.dataset.transmittalFiled = 'false';
    uploader.plate.value = '1';
    uploader.plate.dataset.savedValue = '1';
    for (const input of uploader.inputs) input.dataset.serverLocked = 'true';
    uploader.updatePhysicalPlateQuestion(uploader.inputs[1], null);
    assert.equal(uploader.undoPlate.hidden, false);
    assert.equal(uploader.undoPlate.disabled, false);
    assert.equal(uploader.confirmPlate.hidden, false);
    assert.equal(uploader.confirmPlate.textContent, 'Yes');
    assert.equal(uploader.confirmPlate.disabled, true);
    uploader.settings.readResult = () => ({ success: true, has_physical_plate: false });
    await uploader.undoPlate.listeners.click();
    assert.equal(uploader.requests.length, 1);
    assert.equal(JSON.parse(uploader.requests[0].body).has_physical_plate, false);
    assert.equal(uploader.undoPlate.hidden, true);
    assert.equal(uploader.confirmPlate.disabled, false);
    uploader.settings.readResult = () => ({ success: true, has_physical_plate: true });
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.requests.length, 2);
    assert.equal(JSON.parse(uploader.requests[1].body).has_physical_plate, true);
    assert.equal(uploader.confirmPlate.textContent, 'Yes');
});

test('saved unconfirmed plates can be confirmed without unlocking the request', () => {
    const uploader = setup();
    uploader.form.dataset.registrationSaved = 'true';
    uploader.form.dataset.registrationEditing = 'false';
    uploader.question.dataset.plateLocked = 'true';
    uploader.plate.value = '0';
    uploader.plate.dataset.savedValue = '0';
    for (const input of uploader.inputs) input.dataset.serverLocked = 'true';
    uploader.updatePhysicalPlateQuestion(uploader.inputs[1], null);
    assert.equal(uploader.confirmPlate.disabled, false);
    uploader.form.dataset.registrationEditing = 'true';
    uploader.updatePhysicalPlateQuestion(uploader.inputs[1], null);
    assert.equal(uploader.confirmPlate.hidden, false);
    assert.equal(uploader.confirmPlate.disabled, false);
    assert.equal(uploader.undoPlate.hidden, true);
});

test('Save Request relocks unchanged saved documents after Undo Request without uploading again', () => {
    const uploader = setup();
    uploader.form.dataset.registrationSaved = 'true';
    uploader.form.dataset.registrationEditing = 'true';
    for (const input of uploader.inputs) input.dataset.serverLocked = 'true';
    let locks = 0;
    uploader.window.GLSRfpRegistrationEdit = { lock(form) {
        locks++;
        form.dataset.registrationEditing = 'false';
    } };
    uploader.updatePendingBannerAndButtons();
    assert.equal(uploader.submit.disabled, false);
    uploader.form.listeners.submit({ preventDefault() {} });
    assert.equal(locks, 1);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.requests.length, 0);
});

test('RFP CR drafts restore the file and explicit Yes or No answer together', async () => {
    for (const answer of ['1', '0']) {
        const uploader = setup();
        const file = new File(['CR'], 'CUSTOMER CR.pdf', { type: 'application/pdf' });
        await uploader.handleFileSelection(uploader.inputs[1], [file]);
        assert.equal(uploader.question.hidden, false);
        assert.equal(uploader.plate.value, '0');
        assert.equal(uploader.undoPlate.hidden, true);
        assert.equal(uploader.confirmPlate.disabled, false);
        if (answer === '1') await uploader.confirmPlate.listeners.click();
        const restored = setup({ stored: uploader.stored });
        await restored.restoreFilesFromIndexedDB();
        assert.equal(restored.inputs[1]._droppedFile.name, 'CUSTOMER CR.pdf');
        assert.equal(restored.plate.value, answer);
        assert.equal(restored.question.hidden, false);
        assert.equal(restored.undoPlate.hidden, answer !== '1');
        assert.equal(restored.confirmPlate.textContent, answer === '1' ? 'Confirmed' : 'Confirm');
        assert.equal(restored.confirmPlate.disabled, answer === '1');
        assert.equal(restored.plate.disabled, false);
    }
});

test('restoration preserves a locked document draft as a recovery copy without selecting or uploading it', async () => {
    const file = new File(['only remaining OR bytes'], 'CUSTOMER OR.pdf', { type: 'application/pdf' });
    const key = 'rfp_14_52_official_receipt';
    const stored = new Map([[key, {
        storage_key: key, rfp_id: '14', item_id: '52', doc_type: 'official_receipt',
        name: file.name, type: file.type, file,
    }]]);
    const uploader = setup({ stored });
    uploader.inputs[0].dataset.serverLocked = 'true';
    uploader.inputs[0].disabled = true;

    await uploader.restoreFilesFromIndexedDB();
    await settle();

    assert.equal(stored.size, 1);
    assert.equal(await stored.get(key).file.text(), 'only remaining OR bytes');
    assert.equal(uploader.inputs[0]._droppedFile, undefined);
    assert.equal(uploader.inputs[0].files.length, 0);
    assert.equal(uploader.inputs[0].disabled, true);
    assert.equal(uploader.inputs[0].dataset.serverLocked, 'true');
    assert.equal(uploader.requests.length, 0);
});

test('RFP per-vehicle CR uploads submit both plate answers and preserve them on retries', async () => {
    for (const answer of ['1', '0']) {
        const uploader = setup({ fail: true });
        await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
        assert.equal(uploader.requests.length, 0);
        if (answer === '1') await uploader.confirmPlate.listeners.click();
        await savedCounterparts(uploader);
        assert.equal(uploader.autoSaveVehicle(uploader.form), true);
        assert.equal(uploader.confirmPlate.disabled, true);
        assert.equal(uploader.undoPlate.disabled, true);
        assert.equal(uploader.submit.disabled, true);
        assert.equal(uploader.submit.textContent, 'Uploading documents...');
        assert.equal(uploader.progressDialog.open, true);
        await settle();
        assert.equal(uploader.requests[0].body.get('has_physical_plate'), answer);
        assert.equal(uploader.plate.disabled, false);
        assert.equal(uploader.plate.value, answer);
        assert.equal(uploader.undoPlate.hidden, answer !== '1');
        assert.equal(uploader.confirmPlate.disabled, answer === '1');
        assert.equal(uploader.undoPlate.disabled, false);
        assert.equal(uploader.submit.disabled, false);
        assert.equal(uploader.submit.textContent, 'Upload documents for vehicle 1');
        assert.equal(uploader.progressDialog.open, false);
        assert.equal(uploader.validationProgressStates[0], false);
        assert.equal(uploader.document.documentElement.style.overflow, 'auto');
        assert.equal(uploader.inputs[1]._droppedFile.name, 'CUSTOMER CR.pdf');
        uploader.settings.fail = false;
        await savedCounterparts(uploader);
        uploader.autoSaveVehicle(uploader.form);
        assert.equal(uploader.submit.textContent, 'Uploading documents...');
        await settle();
        assert.equal(uploader.requests[1].body.get('has_physical_plate'), answer);
        assert.equal(uploader.reloads, 1);
        assert.equal(uploader.submit.textContent, 'Upload documents for vehicle 1');
    }
});

test('uploading vehicles one by one preserves every remaining attachment and physical plate answer', async () => {
    const uploader = setup({ vehicleCount: 3 });
    for (const [index, vehicle] of uploader.vehicles.entries()) {
        for (const input of vehicle.inputs) {
            await uploader.handleFileSelection(input, [new File([`vehicle ${index} ${input.name}`], `${index} ${input.name}.pdf`)]);
        }
        if (index === 1) await vehicle.confirmPlate.listeners.click();
    }

    for (const [index, vehicle] of uploader.vehicles.entries()) {
        let prevented = false;
        await savedCounterparts(uploader);
        vehicle.form.listeners.submit({ preventDefault() { prevented = true; } });
        await settle();
        assert.equal(prevented, true);
        assert.equal(uploader.requests.length, index + 1);
        assert.equal(uploader.requests[index].body.get('has_physical_plate'), index === 1 ? '1' : '0');
        assert.equal(uploader.stored.size, (2 - index) * 2);
        assert.equal(uploader.reloads, index === 2 ? 1 : 0);
        for (const input of vehicle.inputs) {
            assert.equal(input.dataset.serverLocked, 'true');
            assert.equal(input._droppedFile, null);
        }
        for (const [remainingIndex, remaining] of uploader.vehicles.entries()) {
            if (remainingIndex <= index) continue;
            for (const input of remaining.inputs) {
                assert.equal(await input._droppedFile.text(), `vehicle ${remainingIndex} ${input.name}`);
                assert.equal(input.dataset.serverLocked, 'false');
                assert.equal(input.dataset.stagedLocked, 'true');
            }
            assert.equal(remaining.plate.value, remainingIndex === 1 ? '1' : '0');
        }
    }
});

test('successful uploads leave other vehicles ready even when their browser draft is still saving', async () => {
    const uploader = setup({ vehicleCount: 2 });
    const [first, second] = uploader.vehicles;
    await uploader.handleFileSelection(first.inputs[0], [new File(['FIRST OR'], 'FIRST OR.pdf')]);
    // File selection is visible before the asynchronous browser draft write completes.
    second.inputs[1].files = [new File(['SECOND CR'], 'SECOND CR.pdf')];
    second.plate.value = '1';
    await savedCounterparts(uploader);
    first.form.listeners.submit({ preventDefault() {} });
    await settle();

    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.reloads, 0);
    assert.equal(await second.inputs[1].files[0].text(), 'SECOND CR');
    assert.equal(second.plate.value, '1');
    await savedCounterparts(uploader);
    second.form.listeners.submit({ preventDefault() {} });
    await settle();
    assert.equal(uploader.requests.length, 2);
    assert.equal(uploader.requests[1].body.get('has_physical_plate'), '1');
    assert.equal(uploader.reloads, 1);
});

test('a later vehicle can retry validation without reattaching its documents', async () => {
    const uploader = setup({ vehicleCount: 2 });
    for (const vehicle of uploader.vehicles) {
        await uploader.handleFileSelection(vehicle.inputs[0], [new File(['OR'], `${vehicle.form.dataset.vehicleCs} OR.pdf`)]);
    }
    await savedCounterparts(uploader);
    uploader.vehicles[0].form.listeners.submit({ preventDefault() {} });
    await settle();
    uploader.settings.fail = true;
    const second = uploader.vehicles[1];
    await savedCounterparts(uploader);
    second.form.listeners.submit({ preventDefault() {} });
    await settle();
    assert.equal(uploader.reloads, 0);
    assert.equal(uploader.stored.size, 1);
    assert.equal(second.inputs[0]._droppedFile.name, 'CS-53 OR.pdf');

    uploader.settings.fail = false;
    await savedCounterparts(uploader);
    second.form.listeners.submit({ preventDefault() {} });
    await settle();
    assert.equal(uploader.requests[2].body.get('official_receipt').name, 'CS-53 OR.pdf');
    assert.equal(uploader.stored.size, 0);
    assert.equal(uploader.reloads, 1);
});

test('RFP Upload all includes the CR physical plate answer when replacing one document', async () => {
    for (const type of [0, 1]) {
        const uploader = setup();
        await uploader.handleFileSelection(uploader.inputs[type], [new File(['document'], type ? 'CUSTOMER CR.pdf' : 'CUSTOMER OR.pdf')]);
        if (type === 1) {
            assert.equal(uploader.requests.length, 0);
            assert.equal(uploader.undoPlate.hidden, true);
            assert.equal(uploader.plate.value, '0');
        }
        await savedCounterparts(uploader);
        await uploader.handleUploadAll();
        assert.equal(uploader.requests.length, 1);
        assert.equal(uploader.requests[0].body.get(uploader.inputs[type].name).name, type ? 'CUSTOMER CR.pdf' : 'CUSTOMER OR.pdf');
        assert.equal(uploader.requests[0].body.get('has_physical_plate'), type ? '0' : undefined);
        assert.equal(uploader.stored.size, 0);
    }
});

test('Upload all keeps a file selected for another vehicle while the batch is uploading', async () => {
    const uploader = setup({ vehicleCount: 2 });
    const [first, second] = uploader.vehicles;
    await uploader.handleFileSelection(first.inputs[0], [new File(['FIRST OR'], 'FIRST OR.pdf')]);
    let finishUpload;
    uploader.settings.respond = () => new Promise(resolve => { finishUpload = resolve; });
    await savedCounterparts(uploader);
    const batch = uploader.handleUploadAll();
    await settle();
    await uploader.handleFileSelection(second.inputs[1], [new File(['SECOND CR'], 'SECOND CR.pdf')]);
    finishUpload({ fail: false });
    await batch;

    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.reloads, 0);
    assert.equal(uploader.stored.size, 1);
    assert.equal(second.inputs[1]._droppedFile.name, 'SECOND CR.pdf');
    const restored = setup({ stored: uploader.stored, vehicleCount: 2 });
    await restored.restoreFilesFromIndexedDB();
    assert.equal(await restored.vehicles[1].inputs[1]._droppedFile.text(), 'SECOND CR');
    assert.equal(restored.vehicles[1].plate.value, '0');
});

test('RFP plate Confirm opens the table modal and Undo restores No; clearing CR resets both buttons', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    for (const checked of [true, false]) {
        await (checked ? uploader.confirmPlate : uploader.undoPlate).listeners.click();
        assert.equal(uploader.plate.value, checked ? '1' : '0');
        assert.equal(uploader.confirmPlate.textContent, checked ? 'Confirmed' : 'Confirm');
        assert.equal([...uploader.stored.values()][0].has_physical_plate, checked ? '1' : '0');
        assert.equal(uploader.requests.length, 0);
    }
    assert.equal(uploader.platePrompts.length, 1);
    assert.equal(uploader.platePrompts[0].message, 'Physical Plate Available?');
    assert.equal(uploader.platePrompts[0].options.confirmText, 'Confirm');
    await uploader.handleFileSelection(uploader.inputs[1], []);
    assert.equal(uploader.plate.value, '0');
    assert.equal(uploader.undoPlate.hidden, true);
    assert.equal(uploader.confirmPlate.disabled, false);
    assert.equal(uploader.question.hidden, false);
    assert.equal(uploader.stored.size, 0);
});

test('cancelling physical plate confirmation leaves the draft answer unchanged and Undo hidden', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    uploader.settings.approvePlate = false;
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.plate.value, '0');
    assert.equal(uploader.undoPlate.hidden, true);
    assert.equal(uploader.confirmPlate.disabled, false);
    assert.equal([...uploader.stored.values()][0].has_physical_plate, '0');
    assert.equal(uploader.requests.length, 0);
});

test('repeated Confirm clicks open one modal and keep the old plate answer until approval', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    let approve;
    uploader.settings.confirmPlate = () => new Promise(resolve => { approve = resolve; });
    const confirming = uploader.confirmPlate.listeners.click();
    await uploader.confirmPlate.listeners.click();
    assert.equal(uploader.platePrompts.length, 1);
    assert.equal(uploader.plate.value, '0');
    assert.equal(uploader.confirmPlate.disabled, true);
    assert.equal(uploader.undoPlate.hidden, true);
    approve(true);
    await confirming;
    assert.equal(uploader.plate.value, '1');
    assert.equal(uploader.confirmPlate.disabled, true);
    assert.equal(uploader.undoPlate.hidden, false);
    assert.equal([...uploader.stored.values()][0].has_physical_plate, '1');
});

test('clearing CR while its plate confirmation is open prevents a stale answer from being saved', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    let approve;
    uploader.settings.confirmPlate = () => new Promise(resolve => { approve = resolve; });
    const confirming = uploader.confirmPlate.listeners.click();
    await uploader.handleFileSelection(uploader.inputs[1], []);
    approve(true);
    await confirming;
    assert.equal(uploader.plate.value, '0');
    assert.equal(uploader.question.hidden, false);
    assert.equal(uploader.undoPlate.hidden, true);
    assert.equal(uploader.stored.size, 0);
});

test('a selected CR inherits saved plate availability and supports Undo before uploading', async () => {
    const uploader = setup();
    uploader.plate.dataset.savedValue = '1';
    uploader.plate.value = '1';
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    assert.equal(uploader.plate.value, '1');
    assert.equal(uploader.undoPlate.hidden, false);
    assert.equal(uploader.confirmPlate.disabled, true);
    await uploader.undoPlate.listeners.click();
    assert.equal(uploader.plate.value, '0');
    assert.equal([...uploader.stored.values()][0].has_physical_plate, '0');
});

test('RFP upload validation opens one modal with separate deduplicated OR and CR errors', async () => {
    const uploader = setup({ fail: true, errors: {
        official_receipt: ['OR engine mismatch.', 'OR engine mismatch.'],
        certificate_of_registration: ['CR chassis mismatch.', 'CR address mismatch.'],
    } });
    for (const input of uploader.inputs) {
        await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    }
    await savedCounterparts(uploader);
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    assert.equal(uploader.modalOpens.length, 1);
    const entry = uploader.modalOpens[0];
    assert.equal(entry.documents[0].errors.join('|'), 'OR engine mismatch.');
    assert.equal(entry.documents[1].errors.join('|'), 'CR chassis mismatch.|CR address mismatch.');
    assert.equal(entry.generalErrors.length, 0);
    assert.equal(uploader.validationSummary.hidden, false);
    assert.equal(uploader.validationDetails.hidden, false);
    for (const input of uploader.inputs) assert.equal(input.error.textContent, '');
    uploader.validationDetails.onclick();
    assert.equal(uploader.modalOpens.length, 2);
    assert.equal(uploader.modalOpens[1], entry);
    await uploader.handleFileSelection(uploader.inputs[0], []);
    assert.equal(uploader.validationDetails.hidden, true);
});

test('RFP CR upload errors can identify the previously saved OR by filename', async () => {
    const uploader = setup({ fail: true, errors: {
        official_receipt: ['Previously uploaded OR does not match.'],
        has_physical_plate: ['Choose a physical plate status.'],
    } });
    uploader.inputs[0].zone.dataset.savedFilename = 'CUSTOMER OR.pdf';
    uploader.inputs[0].dataset.serverLocked = 'true';
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    await savedCounterparts(uploader);
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    const entry = uploader.modalOpens[0];
    assert.equal(entry.documents[0].filename, 'CUSTOMER OR.pdf');
    assert.equal(entry.documents[0].errors[0], 'Previously uploaded OR does not match.');
    assert.equal(entry.documents[1].errors[0], 'Choose a physical plate status.');
});

test('RFP Upload all shows grouped validation details and keeps failed drafts for correction', async () => {
    const uploader = setup({ fail: true, errors: { certificate_of_registration: ['CR plate mismatch.'] } });
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    await savedCounterparts(uploader);
    await uploader.handleUploadAll();
    assert.equal(uploader.modalOpens.length, 1);
    assert.equal(uploader.modalOpens[0].length, 1);
    assert.equal(uploader.modalOpens[0][0].documents[1].errors[0], 'CR plate mismatch.');
    assert.equal(uploader.stored.size, 1);
    assert.equal(uploader.reloads, 0);
    assert.equal(uploader.batchButton.disabled, false);
    assert.equal(uploader.batchButton.attributes['aria-busy'], 'false');
    assert.equal(uploader.progressDialog.open, false);
    assert.deepEqual(uploader.validationProgressStates, [false]);
    assert.equal(uploader.document.documentElement.style.overflow, 'auto');
});

test('RFP invalid file selections show only that document validation in the modal', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['text'], 'CUSTOMER OR.txt')]);
    const entry = uploader.modalOpens[0];
    assert.equal(entry.documents[0].filename, 'CUSTOMER OR.txt');
    assert.match(entry.documents[0].errors[0], /PDF, JPG, JPEG or PNG/);
    assert.equal(entry.documents[1].errors.length, 0);
    assert.equal(uploader.inputs[0].error.textContent, '');
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.stored.size, 0);
});

test('individual uploads block the page until completion and preserve other attachments', async () => {
    const uploader = setup({ vehicleCount: 2 });
    const [first, second] = uploader.vehicles;
    await uploader.handleFileSelection(first.inputs[0], [new File(['FIRST OR'], 'FIRST OR.pdf')]);
    await uploader.handleFileSelection(second.inputs[1], [new File(['SECOND CR'], 'SECOND CR.pdf')]);
    let finishUpload;
    uploader.settings.respond = () => new Promise(resolve => { finishUpload = resolve; });
    await savedCounterparts(uploader);
    first.form.listeners.submit({ preventDefault() {} });

    assert.equal(uploader.progressDialog.open, true);
    assert.equal(uploader.progressDialog.openings, 1);
    assert.match(uploader.progressElements['rfp-upload-progress-status'].textContent, /CS-52/);
    assert.match(uploader.progressElements['rfp-upload-progress-message'].textContent, /CS-52/);
    assert.equal(first.submit.disabled, true);
    assert.equal(first.submit.textContent, 'Uploading documents...');
    assert.equal(uploader.document.documentElement.style.overflow, 'hidden');

    let cancelPrevented = false;
    uploader.progressDialog.listeners.cancel({ preventDefault() { cancelPrevented = true; } });
    assert.equal(cancelPrevented, true);
    assert.equal(uploader.progressDialog.open, true);

    let duplicatePrevented = false;
    await savedCounterparts(uploader);
    second.form.listeners.submit({ preventDefault() { duplicatePrevented = true; } });
    assert.equal(duplicatePrevented, true);
    await savedCounterparts(uploader);
    assert.equal(uploader.autoSaveVehicle(second.form), false);
    await savedCounterparts(uploader);
    await uploader.handleUploadAll();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.progressDialog.openings, 1);
    finishUpload({ fail: false });
    await settle();

    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.document.documentElement.style.overflow, 'auto');
    assert.equal(first.submit.focused, undefined);
    assert.equal(first.inputs[0].dataset.serverLocked, 'true');
    assert.equal(second.inputs[1]._droppedFile.name, 'SECOND CR.pdf');
    assert.equal(uploader.stored.size, 1);
    assert.equal(uploader.reloads, 0);
});

test('network errors clear button loading before validation and allow retrying the retained file', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    uploader.settings.respond = async () => { throw new Error('Connection lost.'); };
    await savedCounterparts(uploader);
    uploader.autoSaveVehicle(uploader.form);
    await settle();

    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.document.documentElement.style.overflow, 'auto');
    assert.equal(uploader.modalOpens.length, 1);
    assert.equal(uploader.validationProgressStates[0], false);
    assert.equal(uploader.inputs[0]._droppedFile.name, 'CUSTOMER OR.pdf');
    assert.equal(uploader.reloads, 0);
    uploader.settings.respond = null;
    await savedCounterparts(uploader);
    assert.equal(uploader.autoSaveVehicle(uploader.form), true);
    await settle();
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.requests.length, 2);
    assert.equal(uploader.reloads, 1);
    assert.equal(uploader.progressDialog.openings, 2);
});

test('finishing an upload does not override navigation chosen from the sidebar', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    let finish;
    uploader.settings.respond = () => new Promise(resolve => { finish = resolve; });
    await savedCounterparts(uploader);
    uploader.autoSaveVehicle(uploader.form);
    uploader.window.GLSLoading = { leaving: true };
    finish({ fail: false });
    await settle();
    assert.equal(uploader.inputs[0].dataset.serverLocked, 'true');
    assert.equal(uploader.reloads, 0);
    assert.equal(uploader.submit.textContent, 'Upload documents for vehicle 1');
});

test('Upload all keeps one blocking modal open for the entire batch', async () => {
    const uploader = setup({ vehicleCount: 2 });
    for (const vehicle of uploader.vehicles) {
        await uploader.handleFileSelection(vehicle.inputs[0], [new File(['OR'], `${vehicle.form.dataset.vehicleCs} OR.pdf`)]);
    }
    const responses = [];
    uploader.settings.respond = () => new Promise(resolve => { responses.push(resolve); });
    await savedCounterparts(uploader);
    const batch = uploader.handleUploadAll();
    await settle();
    assert.equal(uploader.progressDialog.open, true);
    assert.equal(uploader.progressDialog.openings, 1);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.batchButton.attributes['aria-busy'], 'true');
    assert.equal(uploader.document.documentElement.style.overflow, 'hidden');
    await savedCounterparts(uploader);
    assert.equal(uploader.autoSaveVehicle(uploader.vehicles[1].form), false);
    await savedCounterparts(uploader);
    await uploader.handleUploadAll();
    assert.equal(uploader.requests.length, 2);

    responses[0]({ fail: false });
    await settle();
    assert.equal(uploader.requests.length, 2);
    assert.equal(uploader.progressDialog.open, true);
    assert.equal(uploader.progressDialog.openings, 1);
    assert.equal(uploader.batchButton.disabled, true);
    assert.match(uploader.progressElements['rfp-upload-progress-status'].textContent, /1 of 2 done/);
    assert.match(uploader.progressElements['rfp-upload-progress-message'].textContent, /1 of 2 done/);
    responses[1]({ fail: false });
    await batch;
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.batchButton.attributes['aria-busy'], 'false');
    assert.equal(uploader.document.documentElement.style.overflow, 'auto');
    assert.equal(uploader.reloads, 1);
});

test('the modal stays open while the server response body is still processing', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    let finishBody;
    uploader.settings.readResult = () => new Promise(resolve => { finishBody = resolve; });
    await savedCounterparts(uploader);
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    assert.equal(uploader.progressDialog.open, true);
    assert.equal(uploader.inputs[0].dataset.serverLocked, 'false');
    assert.equal(uploader.reloads, 0);
    finishBody({ success: true });
    await settle();
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.document.documentElement.style.overflow, 'auto');
    assert.equal(uploader.reloads, 1);
});

test('a mixed batch closes the modal before reporting errors and can retry failed files', async () => {
    const uploader = setup({ vehicleCount: 2 });
    for (const vehicle of uploader.vehicles) {
        await uploader.handleFileSelection(vehicle.inputs[0], [new File(['OR'], `${vehicle.form.dataset.vehicleCs} OR.pdf`)]);
    }
    const responses = [];
    uploader.settings.respond = () => new Promise(resolve => { responses.push(resolve); });
    await savedCounterparts(uploader);
    const batch = uploader.handleUploadAll();
    await settle();
    responses[0]({ fail: true, errors: { official_receipt: ['OR engine mismatch.'] } });
    await settle();
    assert.equal(uploader.progressDialog.open, true);
    assert.equal(uploader.modalOpens.length, 0);
    responses[1]({ fail: false });
    await batch;
    assert.equal(uploader.progressDialog.open, false);
    assert.deepEqual(uploader.validationProgressStates, [false]);
    assert.equal(uploader.document.documentElement.style.overflow, 'auto');
    assert.equal(uploader.stored.size, 1);
    assert.equal(uploader.reloads, 0);
    uploader.settings.respond = null;
    await savedCounterparts(uploader);
    await uploader.handleUploadAll();
    assert.equal(uploader.progressDialog.openings, 2);
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.stored.size, 0);
    assert.equal(uploader.reloads, 1);
});

test('RFP checks and uploads OR and CR independently without waiting for both', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    assert.equal(uploader.checks.length, 1);
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.submit.disabled, false);
    assert.equal(uploader.batchButton.disabled, false);
    assert.equal(uploader.stored.size, 1);
    assert.equal(uploader.autoSaveVehicle(uploader.form), true);
    await settle();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.requests[0].body.get('official_receipt').name, 'CUSTOMER OR.pdf');
    assert.equal(uploader.requests[0].body.get('certificate_of_registration'), undefined);
});

test('a saved RFP document hides its chooser and displays the uploaded filename', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    assert.equal(uploader.autoSaveVehicle(uploader.form), true);
    await settle();

    assert.equal(uploader.inputs[0].zone.picker.hidden, true);
    assert.equal(uploader.inputs[0].zone.savedFile.hidden, false);
    assert.equal(uploader.inputs[0].zone.savedFileName.textContent, 'CUSTOMER OR.pdf');
});

test('automatic pair checking keeps upload disabled until the response finishes and does not save documents', async () => {
    const uploader = setup();
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    let finishCheck;
    uploader.settings.checkRespond = () => new Promise(resolve => { finishCheck = resolve; });
    const selecting = uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    await settle();

    assert.equal(uploader.checks.length, 1);
    assert.equal(uploader.checks[0].body.get('validation_only'), '1');
    assert.equal(uploader.checks[0].body.get('official_receipt').name, 'CUSTOMER OR.pdf');
    assert.equal(uploader.checkProgress.hidden, false);
    assert.match(uploader.checkStatus.textContent, /Checking/);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    uploader.form.listeners.submit({ preventDefault() {} });
    await uploader.handleUploadAll();
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.progressDialog.open, false);

    finishCheck({ fail: false });
    await selecting;
    assert.equal(uploader.checkProgress.hidden, true);
    assert.match(uploader.checkStatus.textContent, /checked/);
    assert.equal(uploader.submit.disabled, false);
    assert.equal(uploader.batchButton.disabled, false);
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.stored.size, 1);
    assert.equal(uploader.inputs[0].dataset.serverLocked, 'false');
    uploader.form.listeners.submit({ preventDefault() {} });
    await settle();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.requests[0].body.get('validation_only'), undefined);
    assert.equal(uploader.requests[0].body.get('official_receipt').name, 'CUSTOMER OR.pdf');
    assert.equal(uploader.checks.length, 1);
});

test('failed automatic checks keep both upload actions disabled and can retry the retained pair', async () => {
    const uploader = setup();
    uploader.settings.checkFail = true;
    uploader.settings.checkErrors = { certificate_of_registration: ['CR engine mismatch.'] };
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['document'], 'CR.pdf')]);
    assert.equal(uploader.checks.length, 1);
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.retryCheck.hidden, false);
    assert.equal(uploader.modalOpens[0].documents[1].errors[0], 'CR engine mismatch.');
    assert.equal(uploader.inputs[1].zone.classList.contains('has-validation-error'), true);
    uploader.form.listeners.submit({ preventDefault() {} });
    await uploader.handleUploadAll();
    assert.equal(uploader.requests.length, 0);

    uploader.settings.checkFail = false;
    uploader.retryCheck.listeners.click();
    await settle();
    assert.equal(uploader.checks.length, 2);
    assert.equal(uploader.submit.disabled, false);
    assert.equal(uploader.retryCheck.hidden, true);
    assert.equal(uploader.validationDetails.hidden, true);
    assert.equal(uploader.stored.size, 1);

    await uploader.handleFileSelection(uploader.inputs[1], []);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.checks.length, 2);
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['replacement'], 'REPLACEMENT CR.pdf')]);
    assert.equal(uploader.checks.length, 3);
    assert.equal(uploader.submit.disabled, false);
});

test('undoing a file while a check is pending discards its response and rechecks the new pair', async () => {
    const uploader = setup();
    let finishCheck;
    uploader.settings.checkRespond = () => new Promise(resolve => { finishCheck = resolve; });
    const selecting = uploader.handleFileSelection(uploader.inputs[1], [new File(['OLD CR'], 'CUSTOMER CR.pdf')]);
    await settle();
    await uploader.handleFileSelection(uploader.inputs[1], []);
    finishCheck({ fail: false });
    await selecting;
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.checkProgress.hidden, true);
    assert.equal(uploader.modalOpens.length, 0);
    assert.equal(uploader.stored.size, 0);

    uploader.settings.checkRespond = null;
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['NEW CR'], 'NEW CR.pdf')]);
    assert.equal(uploader.checks.length, 2);
    assert.equal(uploader.checks[1].body.get('certificate_of_registration').name, 'NEW CR.pdf');
    assert.equal(uploader.submit.disabled, false);
    assert.equal(uploader.requests.length, 0);
});

test('restored pairs are checked again before upload becomes available', async () => {
    const uploader = setup();
    for (const input of uploader.inputs) await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    const restored = setup({ stored: uploader.stored });
    assert.equal(restored.submit.disabled, true);
    await restored.restoreFilesFromIndexedDB();
    assert.equal(restored.checks.length, 1);
    assert.equal(restored.requests.length, 0);
    assert.equal(restored.stored.size, 2);
    assert.equal(restored.submit.disabled, false);
});

test('mismatch acknowledgement remains attached to the checked files until explicit upload', async () => {
    const uploader = setup();
    const proposals = [{ field: 'color', label: 'Color', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' }];
    let decide;
    let attempts = 0;
    uploader.settings.checkRespond = async (url, options) => {
        if (options?.body?.get('certificate_of_registration')) {
            return ++attempts === 1
                ? { fail: true, errors: { certificate_of_registration: ['Color not matched.'] }, mismatches: proposals }
                : { fail: false };
        }
        return { fail: false };
    };
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = offered => {
        assert.equal(offered, proposals);
        return new Promise(resolve => { decide = resolve; });
    };
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'CUSTOMER OR.pdf')]);
    const selecting = uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CUSTOMER CR.pdf')]);
    await settle();
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.requests.length, 0);
    decide({ accepted: true, docType: 'certificate_of_registration' });
    await selecting;
    await settle();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.requests[0].body.get('mismatch_acknowledged'), '1');
    assert.equal(uploader.values.color.textContent, 'OLD color');
    assert.equal(uploader.modalOpens.length, 0);
});

test('check connection failures preserve documents and require a successful retry before upload', async () => {
    const uploader = setup();
    uploader.settings.checkRespond = async () => { throw new Error('Connection lost.'); };
    for (const input of uploader.inputs) await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.checkProgress.hidden, true);
    assert.equal(uploader.retryCheck.hidden, false);
    assert.equal(uploader.stored.size, 2);
    uploader.settings.checkRespond = null;
    uploader.retryCheck.listeners.click();
    await settle();
    assert.equal(uploader.submit.disabled, false);
    assert.equal(uploader.checks.length, 3);
    assert.equal(uploader.requests.length, 0);
});

test('Upload all stays disabled when another staged vehicle has not passed its pair check', async () => {
    const uploader = setup({ vehicleCount: 2 });
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['document'], 'OR.pdf')]);
    const second = uploader.vehicles[1];
    uploader.settings.checkFail = true;
    uploader.settings.checkErrors = { official_receipt: ['OR mismatch.'] };
    await uploader.handleFileSelection(second.inputs[0], [new File(['SECOND OR'], 'SECOND OR.pdf')]);
    assert.equal(uploader.submit.disabled, false);
    assert.equal(second.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    await uploader.handleUploadAll();
    assert.equal(uploader.requests.length, 0);
});

test('cancelling mismatch review keeps selected documents available and upload actions disabled', async () => {
    const uploader = setup();
    uploader.settings.checkRespond = async () => ({ fail: true,
        errors: { certificate_of_registration: ['Color not matched.'] },
        mismatches: [{ field: 'color', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' }],
    });
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = async () => false;
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['document'], 'CR.pdf')]);
    assert.equal(uploader.checks.length, 1);
    assert.equal(uploader.submit.disabled, true);
    assert.equal(uploader.batchButton.disabled, true);
    assert.equal(uploader.stored.size, 0);
    assert.equal(uploader.requests.length, 0);
    assert.equal(uploader.inputs[1].dataset.serverLocked, 'false');
});

test('cancelling mismatch review for CR cancels only CR and retains the staged OR', async () => {
    const uploader = setup();
    uploader.settings.checkRespond = async () => ({
        fail: true,
        errors: { certificate_of_registration: ['Color not matched.'] },
        mismatches: [{ field: 'color', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' }],
    });
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = async () => ({
        accepted: false,
        cancelled: true,
        docType: 'certificate_of_registration',
    });
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'OR.pdf')]);
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CR.pdf')]);
    assert.equal(Boolean(uploader.inputs[0]._droppedFile), true);
    assert.equal(Boolean(uploader.inputs[1]._droppedFile), false);
});

test('cancelling validation error modal cancels only the active document type', async () => {
    const uploader = setup();
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'OR.pdf')]);
    await uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CR.pdf')]);
    uploader.document.listeners['registration:cancel-file']({ detail: { docType: 'official_receipt', vehicleIndex: 0 } });
    await settle();
    assert.equal(Boolean(uploader.inputs[0]._droppedFile), false);
    assert.equal(Boolean(uploader.inputs[1]._droppedFile), true);
});

test('cancelling a file in a multi-vehicle RFP affects only that specific vehicle and never falls back to other vehicles', async () => {
    const uploader = setup({ vehicleCount: 2 });
    const [first, second] = uploader.vehicles;
    await uploader.handleFileSelection(first.inputs[0], [new File(['OR1'], 'V1-OR.pdf')]);
    await uploader.handleFileSelection(first.inputs[1], [new File(['CR1'], 'V1-CR.pdf')]);
    await uploader.handleFileSelection(second.inputs[0], [new File(['OR2'], 'V2-OR.pdf')]);
    await uploader.handleFileSelection(second.inputs[1], [new File(['CR2'], 'V2-CR.pdf')]);

    // Cancel OR on Vehicle 1 only.
    uploader.document.listeners['registration:cancel-file']({
        detail: { docType: 'official_receipt', itemId: first.form.dataset.itemId },
    });
    await settle();
    assert.equal(Boolean(first.inputs[0]._droppedFile), false);
    assert.equal(Boolean(first.inputs[1]._droppedFile), true);
    assert.equal(Boolean(second.inputs[0]._droppedFile), true);
    assert.equal(Boolean(second.inputs[1]._droppedFile), true);

    // Unknown itemId must never fall back to cancelling every vehicle.
    uploader.document.listeners['registration:cancel-file']({
        detail: { docType: 'certificate_of_registration', itemId: '999999' },
    });
    await settle();
    assert.equal(Boolean(first.inputs[1]._droppedFile), true);
    assert.equal(Boolean(second.inputs[0]._droppedFile), true);
    assert.equal(Boolean(second.inputs[1]._droppedFile), true);

    // Cancel CR on Vehicle 2 only.
    uploader.document.listeners['registration:cancel-file']({
        detail: { docType: 'certificate_of_registration', itemId: second.form.dataset.itemId },
    });
    await settle();
    assert.equal(Boolean(first.inputs[1]._droppedFile), true);
    assert.equal(Boolean(second.inputs[0]._droppedFile), true);
    assert.equal(Boolean(second.inputs[1]._droppedFile), false);
});

test('RFP mismatch review pauses the upload, then retries without editing system fields', async () => {
    const uploader = setup({ vehicleCount: 2 });
    for (const input of uploader.inputs) await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    await uploader.handleFileSelection(uploader.vehicles[1].inputs[0], [new File(['OR'], 'SECOND OR.pdf')]);
    let decide;
    const proposals = [{ field: 'color', label: 'Color', current: 'OLD', proposed: 'NEW' }];
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = offered => {
        assert.equal(offered, proposals);
        return new Promise(resolve => { decide = resolve; });
    };
    let attempts = 0;
    uploader.settings.respond = async () => ++attempts === 1
        ? { fail: true, errors: { certificate_of_registration: ['Color not matched.'] }, mismatches: proposals }
        : { fail: false, values: { color: 'NEW', model: 'OTHER MODEL', address: 'OTHER ADDRESS' } };
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.inputs[1]._droppedFile.name, 'certificate_of_registration.pdf');
    decide({ accepted: true, docType: 'certificate_of_registration' });
    await settle();
    assert.equal(uploader.requests.length, 2);
    assert.equal(uploader.requests[1].body.get('mismatch_acknowledged'), '1');
    assert.equal(uploader.modalOpens.length, 0);
    assert.equal(uploader.reloads, 0);
    assert.equal(uploader.values.color.textContent, 'OLD color');
    assert.equal(uploader.values.model.textContent, 'OLD model');
    assert.equal(uploader.values.address.textContent, 'OLD address');
});

test('RFP error borders identify the failed document and clear when corrected', async () => {
    const uploader = setup({ fail: true, errors: { official_receipt: ['Customer name not matched.'] } });
    for (const input of uploader.inputs) await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    assert.equal(uploader.inputs[0].zone.classList.contains('has-validation-error'), true);
    assert.equal(uploader.inputs[1].zone.classList.contains('has-validation-error'), false);
    await uploader.handleFileSelection(uploader.inputs[0], []);
    assert.equal(uploader.inputs[0].zone.classList.contains('has-validation-error'), false);
    assert.equal(uploader.inputs[0].attributes['aria-invalid'], undefined);
});

test('replacement files and restored RFP drafts never inherit earlier mismatch acknowledgement', async () => {
    const uploader = setup();
    const offered = [{ field: 'color', current: 'White', proposed: 'Red' }];
    const acknowledgements = [];
    uploader.settings.checkRespond = async (url, options) => {
        const accepted = options.body.get('mismatch_acknowledged');
        acknowledgements.push(accepted);
        return accepted === '1' ? { fail: false } : { fail: true, mismatches: offered };
    };
    let prompts = 0;
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = async () => { prompts++; return true; };
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['document'], 'OR.pdf')]);
    await settle();
    uploader.inputs[0].dataset.serverLocked = 'false';
    await uploader.handleFileSelection(uploader.inputs[0], []);
    await uploader.handleFileSelection(uploader.inputs[0], [new File(['replacement'], 'REPLACEMENT OR.pdf')]);
    assert.deepEqual(acknowledgements, [undefined, '1', undefined, '1']);
    assert.equal(prompts, 2);
    const restored = setup({ stored: new Map([['52:official_receipt', { item_id: '52', doc_type: 'official_receipt', file: new File(['document'], 'OR.pdf'), name: 'OR.pdf' }]]) });
    restored.settings.checkRespond = async (url, options) => {
        assert.equal(options.body.get('mismatch_acknowledged'), undefined);
        return { fail: true, mismatches: offered };
    };
    restored.window.GLSRegistrationValidation.requestMismatchConfirmation = async () => false;
    await restored.restoreFilesFromIndexedDB();
    assert.equal(restored.checks.length, 1);
    assert.equal(restored.submit.disabled, true);
    assert.equal(restored.requests.length, 0);
});

test('cancelling an RFP upload clears a queued retry without resubmitting', async () => {
    const uploader = setup();
    for (const input of uploader.inputs) await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    let decide;
    uploader.settings.respond = async () => ({ fail: true, mismatches: [{ field: 'color', current: 'White', proposed: 'Red' }] });
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = () => new Promise(resolve => { decide = resolve; });
    uploader.autoSaveVehicle(uploader.form);
    await settle();
    uploader.form.dataset.autoSaveQueued = 'true';
    decide(false);
    await settle();
    assert.equal(uploader.requests.length, 1);
    assert.equal(uploader.form.dataset.autoSaveQueued, 'false');
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.stored.size, 0);
    assert.equal(uploader.modalOpens.length, 0);
    for (const field of ['official_receipt', 'certificate_of_registration']) {
        const row = progressRow(uploader, '52:' + field);
        assert.equal(row.dataset.uploadState, 'cancelled');
        assert.match(row.querySelector('[data-upload-file-status]').textContent, /cancelled/i);
    }
});

test('each file stays below 100 percent until the server confirms a successful save', async () => {
    const uploader = setup();
    const or = new File(['0123456789'], '<CUSTOMER> OR.pdf');
    const cr = new File(['01234567890123456789'], 'CUSTOMER CR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [or]);
    await uploader.handleFileSelection(uploader.inputs[1], [cr]);
    let report, finish;
    uploader.settings.send = (url, payload, options) => new Promise(resolve => { report = options.onProgress; finish = resolve; });
    assert.equal(uploader.autoSaveVehicle(uploader.form), true);
    const orRow = progressRow(uploader, '52:official_receipt');
    const crRow = progressRow(uploader, '52:certificate_of_registration');
    assert.ok(orRow);
    assert.ok(crRow);
    assert.equal(orRow.querySelector('[data-upload-file-name]').textContent, '<CUSTOMER> OR.pdf');
    assert.equal(orRow.querySelector('[data-upload-file-name]').children.length, 0);
    report({ files: [fileProgress('official_receipt', or, 5), fileProgress('certificate_of_registration', cr, 0, 'queued')], uploaded: false, lengthComputable: true });
    assert.equal(Number(orRow.querySelector('[data-upload-file-progress]').value), 50);
    assert.equal(Number(crRow.querySelector('[data-upload-file-progress]').value), 0);
    assert.match(orRow.querySelector('[data-upload-file-percent]').textContent, /50%/);
    assert.equal(orRow.dataset.uploadState, 'uploading');
    assert.equal(crRow.dataset.uploadState, 'queued');
    report({ files: [fileProgress('official_receipt', or, or.size, 'uploaded'), fileProgress('certificate_of_registration', cr, cr.size, 'uploaded')], uploaded: true, lengthComputable: true });
    for (const row of [orRow, crRow]) {
        assert.ok(Number(row.querySelector('[data-upload-file-progress]').value) < 100);
        assert.notEqual(row.querySelector('[data-upload-file-percent]').textContent, '100%');
        assert.equal(row.dataset.uploadState, 'processing');
        assert.match(row.querySelector('[data-upload-file-status]').textContent, /checking|saving/i);
        assert.doesNotMatch(row.querySelector('[data-upload-file-status]').textContent, /^Saved$/);
    }
    assert.equal(uploader.progressDialog.open, true);
    assert.equal(uploader.stored.size, 2);
    finish({ ok: true, status: 200, async json() { return { success: true }; } });
    await settle();
    for (const row of [orRow, crRow]) {
        assert.equal(row.dataset.uploadState, 'saved');
        assert.equal(Number(row.querySelector('[data-upload-file-progress]').value), 100);
        assert.equal(row.querySelector('[data-upload-file-percent]').textContent, '100%');
        assert.match(row.querySelector('[data-upload-file-status]').textContent, /saved/i);
    }
    assert.equal(uploader.stored.size, 0);
    assert.equal(uploader.progressDialog.open, false);
});

test('100 percent waits for browser cleanup and closes the upload dialog without further waiting', async () => {
    const uploader = setup();
    for (const input of uploader.inputs) {
        await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    }
    const completeCleanup = [];
    uploader.settings.deferCleanup = complete => completeCleanup.push(complete);
    uploader.autoSaveVehicle(uploader.form);
    await settle();

    assert.equal(completeCleanup.length, 2);
    assert.equal(uploader.progressDialog.open, true);
    for (const field of ['official_receipt', 'certificate_of_registration']) {
        const row = progressRow(uploader, '52:' + field);
        assert.ok(Number(row.querySelector('[data-upload-file-progress]').value) < 100);
        assert.equal(row.dataset.uploadState, 'processing');
    }
    completeCleanup.forEach(complete => complete());
    await settle();

    for (const field of ['official_receipt', 'certificate_of_registration']) {
        const row = progressRow(uploader, '52:' + field);
        assert.equal(Number(row.querySelector('[data-upload-file-progress]').value), 100);
        assert.equal(row.dataset.uploadState, 'saved');
    }
    assert.equal(uploader.progressDialog.open, false);
});

test('a server rejection after transferring every byte never shows 100 percent or Saved', async () => {
    const uploader = setup();
    for (const input of uploader.inputs) {
        await uploader.handleFileSelection(input, [new File(['document'], input.name + '.pdf')]);
    }
    uploader.settings.fail = true;
    uploader.autoSaveVehicle(uploader.form);
    await settle();

    for (const field of ['official_receipt', 'certificate_of_registration']) {
        const row = progressRow(uploader, '52:' + field);
        assert.ok(Number(row.querySelector('[data-upload-file-progress]').value) < 100);
        assert.notEqual(row.querySelector('[data-upload-file-percent]').textContent, '100%');
        assert.equal(row.dataset.uploadState, 'error');
    }
    assert.equal(uploader.stored.size, 2);
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.reloads, 0);
});

test('batch file progress uploads multiple vehicles concurrently and retains saved rows while others finish', async () => {
    const uploader = setup({ vehicleCount: 2 });
    const files = [];
    for (const vehicle of uploader.vehicles) {
        const file = new File(['0123456789'], `${vehicle.form.dataset.vehicleCs} OR.pdf`);
        files.push(file);
        await uploader.handleFileSelection(vehicle.inputs[0], [file]);
    }
    await savedCounterparts(uploader);
    const attempts = [];
    uploader.settings.send = (url, payload, options) => new Promise(resolve => { attempts.push({ url, payload, report: options.onProgress, finish: resolve }); });
    const batch = uploader.handleUploadAll();
    await settle();
    const first = progressRow(uploader, '52:official_receipt');
    const second = progressRow(uploader, '53:official_receipt');
    assert.ok(first);
    assert.ok(second);
    assert.equal(attempts.length, 2);
    assert.equal(first.dataset.uploadState, 'uploading');
    assert.equal(second.dataset.uploadState, 'uploading');
    assert.equal(attempts[0].payload.get('keep_activity_lock'), '1');
    assert.equal(attempts[1].payload.get('keep_activity_lock'), '1');
    attempts[0].report({ files: [fileProgress('official_receipt', files[0], files[0].size, 'uploaded')], uploaded: true, lengthComputable: true });
    assert.ok(Number(first.querySelector('[data-upload-file-progress]').value) < 100);
    attempts[0].finish({ ok: true, status: 200, async json() { return { success: true }; } });
    await settle();
    assert.equal(first.dataset.uploadState, 'saved');
    assert.equal(uploader.progressDialog.open, true);
    attempts[1].report({ files: [fileProgress('official_receipt', files[1], 4)], uploaded: false, lengthComputable: true });
    assert.equal(Number(second.querySelector('[data-upload-file-progress]').value), 40);
    assert.equal(first.dataset.uploadState, 'saved');
    assert.equal(Number(first.querySelector('[data-upload-file-progress]').value), 100);
    attempts[1].report({ files: [fileProgress('official_receipt', files[1], files[1].size, 'uploaded')], uploaded: true, lengthComputable: true });
    assert.ok(Number(second.querySelector('[data-upload-file-progress]').value) < 100);
    attempts[1].finish({ ok: true, status: 200, async json() { return { success: true }; } });
    await batch;
    assert.equal(second.dataset.uploadState, 'saved');
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.reloads, 1);
});

test('batch upload caps simultaneous vehicles at 4 and immediately starts queued vehicles as slots free', async () => {
    const uploader = setup({ vehicleCount: 6 });
    for (const vehicle of uploader.vehicles) {
        const file = new File(['0123456789'], `${vehicle.form.dataset.vehicleCs} OR.pdf`);
        await uploader.handleFileSelection(vehicle.inputs[0], [file]);
    }
    await savedCounterparts(uploader);
    const attempts = [];
    uploader.settings.send = (url, payload, options) => new Promise(resolve => { attempts.push({ url, payload, report: options.onProgress, finish: resolve }); });
    const batch = uploader.handleUploadAll();
    await settle();
    assert.equal(attempts.length, 4);
    assert.equal(progressRow(uploader, '52:official_receipt').dataset.uploadState, 'uploading');
    assert.equal(progressRow(uploader, '55:official_receipt').dataset.uploadState, 'uploading');
    assert.equal(progressRow(uploader, '56:official_receipt').dataset.uploadState, 'queued');
    assert.equal(progressRow(uploader, '57:official_receipt').dataset.uploadState, 'queued');

    attempts[0].finish({ ok: true, status: 200, async json() { return { success: true }; } });
    await settle();
    assert.equal(attempts.length, 5);
    assert.equal(progressRow(uploader, '52:official_receipt').dataset.uploadState, 'saved');
    assert.equal(progressRow(uploader, '56:official_receipt').dataset.uploadState, 'uploading');
    assert.equal(progressRow(uploader, '57:official_receipt').dataset.uploadState, 'queued');

    attempts[1].finish({ ok: true, status: 200, async json() { return { success: true }; } });
    await settle();
    assert.equal(attempts.length, 6);
    assert.equal(progressRow(uploader, '57:official_receipt').dataset.uploadState, 'uploading');

    for (let i = 2; i < 6; i++) {
        attempts[i].finish({ ok: true, status: 200, async json() { return { success: true }; } });
    }
    await batch;
    for (const vehicle of uploader.vehicles) {
        assert.equal(progressRow(uploader, `${vehicle.form.dataset.itemId}:official_receipt`).dataset.uploadState, 'saved');
    }
    assert.equal(uploader.progressDialog.open, false);
    assert.equal(uploader.reloads, 1);
});

test('a failed transfer keeps actual partial progress and drafts, then resets progress for retry', async () => {
    const uploader = setup();
    const file = new File(['0123456789'], 'CUSTOMER OR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [file]);
    await savedCounterparts(uploader);
    let report, reject;
    uploader.settings.send = (url, payload, options) => new Promise((resolve, fail) => { report = options.onProgress; reject = fail; });
    uploader.autoSaveVehicle(uploader.form);
    const row = progressRow(uploader, '52:official_receipt');
    report({ files: [fileProgress('official_receipt', file, 3)], uploaded: false, lengthComputable: true });
    reject(new Error('Connection lost.'));
    await settle();
    assert.equal(row.dataset.uploadState, 'error');
    assert.equal(Number(row.querySelector('[data-upload-file-progress]').value), 30);
    assert.match(row.querySelector('[data-upload-file-status]').textContent, /failed/i);
    assert.equal(uploader.stored.size, 1);
    assert.equal(uploader.inputs[0]._droppedFile, file);
    assert.equal(uploader.reloads, 0);
    report({ files: [fileProgress('official_receipt', file, file.size, 'uploaded')], uploaded: true, lengthComputable: true });
    assert.equal(row.dataset.uploadState, 'error');
    assert.equal(Number(row.querySelector('[data-upload-file-progress]').value), 30);
    uploader.settings.send = () => new Promise(() => {});
    assert.equal(uploader.autoSaveVehicle(uploader.form), true);
    const retry = progressRow(uploader, '52:official_receipt');
    assert.equal(Number(retry.querySelector('[data-upload-file-progress]').value), 0);
    assert.notEqual(retry.dataset.uploadState, 'error');
    report({ files: [fileProgress('official_receipt', file, 5)], uploaded: false, lengthComputable: true });
    assert.equal(Number(retry.querySelector('[data-upload-file-progress]').value), 0);
});

test('unavailable transfer totals remain indeterminate instead of inventing a percentage', async () => {
    const uploader = setup();
    const file = new File(['0123456789'], 'CUSTOMER OR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [file]);
    await savedCounterparts(uploader);
    let report;
    uploader.settings.send = (url, payload, options) => new Promise(() => { report = options.onProgress; });
    uploader.autoSaveVehicle(uploader.form);
    const row = progressRow(uploader, '52:official_receipt');
    report({ files: [{ field: 'official_receipt', filename: file.name, loaded: null, total: file.size, percent: null, state: 'uploading' }], uploaded: false, lengthComputable: false });
    const bar = row.querySelector('[data-upload-file-progress]');
    assert.equal(bar.attributes.value, undefined);
    assert.doesNotMatch(row.querySelector('[data-upload-file-percent]').textContent, /\d+%/);
    assert.equal(row.dataset.uploadState, 'uploading');
    assert.equal(uploader.progressDialog.open, true);
});

test('browsers without upload-progress support keep file bars indeterminate until saving finishes', async () => {
    const uploader = setup();
    const file = new File(['0123456789'], 'CUSTOMER OR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [file]);
    await savedCounterparts(uploader);
    uploader.window.GLSRegistrationUpload.supported = () => false;
    let finish;
    uploader.settings.respond = () => new Promise(resolve => { finish = resolve; });
    uploader.autoSaveVehicle(uploader.form);
    const row = progressRow(uploader, '52:official_receipt');
    assert.equal(row.querySelector('[data-upload-file-progress]').attributes.value, undefined);
    assert.doesNotMatch(row.querySelector('[data-upload-file-percent]').textContent, /\d+%/);
    assert.equal(uploader.progressDialog.open, true);
    finish({ fail: false });
    await settle();
    assert.equal(row.dataset.uploadState, 'saved');
    assert.equal(Number(row.querySelector('[data-upload-file-progress]').value), 100);
    assert.equal(uploader.progressDialog.open, false);
});

test('upload and validation progresses smoothly while buffering and accurately reaches 100 percent', async () => {
    const uploader = setup();
    const or = new File(['0123456789'], 'CUSTOMER OR.pdf');
    const cr = new File(['0123456789'], 'CUSTOMER CR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [or]);
    await uploader.handleFileSelection(uploader.inputs[1], [cr]);
    let report, finish;
    uploader.settings.send = (url, payload, options) => new Promise(resolve => { report = options.onProgress; finish = resolve; });
    uploader.autoSaveVehicle(uploader.form);
    const orRow = progressRow(uploader, '52:official_receipt');
    const crRow = progressRow(uploader, '52:certificate_of_registration');

    // Transfer completed, enter processing/buffering phase
    report({ files: [fileProgress('official_receipt', or, or.size, 'uploaded'), fileProgress('certificate_of_registration', cr, cr.size, 'uploaded')], uploaded: true, lengthComputable: true });
    assert.equal(orRow.dataset.uploadState, 'processing');
    assert.equal(crRow.dataset.uploadState, 'processing');
    const initialOrVal = Number(orRow.querySelector('[data-upload-file-progress]').value);
    assert.ok(initialOrVal >= 85 && initialOrVal < 100);

    // Wait a brief tick for buffering progression
    await new Promise(resolve => setTimeout(resolve, 250));
    const bufferedOrVal = Number(orRow.querySelector('[data-upload-file-progress]').value);
    assert.ok(bufferedOrVal >= initialOrVal);
    assert.ok(bufferedOrVal < 100);

    // Server validates and saves successfully -> accurately goes to 100%
    finish({ ok: true, status: 200, async json() { return { success: true }; } });
    await settle();
    assert.equal(orRow.dataset.uploadState, 'saved');
    assert.equal(crRow.dataset.uploadState, 'saved');
    assert.equal(Number(orRow.querySelector('[data-upload-file-progress]').value), 100);
    assert.equal(Number(crRow.querySelector('[data-upload-file-progress]').value), 100);
    assert.equal(orRow.querySelector('[data-upload-file-percent]').textContent, '100%');
    assert.equal(crRow.querySelector('[data-upload-file-percent]').textContent, '100%');
    assert.match(orRow.querySelector('[data-upload-file-status]').textContent, /saved/i);
    assert.match(crRow.querySelector('[data-upload-file-status]').textContent, /saved/i);
    assert.equal(uploader.progressDialog.open, false);
});

test('accepting OR in mismatch review saves OR, keeps CR staged, and prompts again to accept CR', async () => {
    const uploader = setup();
    const or = new File(['0123456789'], 'CUSTOMER OR.pdf');
    const cr = new File(['0123456789'], 'CUSTOMER CR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [or]);
    await uploader.handleFileSelection(uploader.inputs[1], [cr]);

    const mismatches = [
        { field: 'engine_no', label: 'Engine Number', current: 'OLD ENG', proposed: 'NEW ENG', document_type: 'official_receipt' },
        { field: 'color', label: 'Color', current: 'OLD COLOR', proposed: 'NEW COLOR', document_type: 'certificate_of_registration' },
    ];

    let modalDecisions = [];
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = async (offered) => {
        modalDecisions.push(offered);
        if (modalDecisions.length === 1) {
            return {
                accepted: true,
                docType: 'official_receipt',
                otherDocType: 'certificate_of_registration',
                remainingMismatches: offered.filter(f => f.document_type === 'certificate_of_registration'),
            };
        } else {
            return {
                accepted: true,
                docType: 'certificate_of_registration',
                otherDocType: null,
                remainingMismatches: [],
            };
        }
    };

    let uploadAttempts = 0;
    uploader.settings.respond = async () => {
        uploadAttempts++;
        if (uploadAttempts === 1) {
            return { fail: true, errors: { registration: ['Mismatch found'] }, mismatches, mismatch_required: true };
        }
        return { fail: false, success: true };
    };

    uploader.autoSaveVehicle(uploader.form);
    await settle();

    assert.equal(modalDecisions.length, 2);
    assert.equal(modalDecisions[0].length, 2);
    assert.equal(modalDecisions[1][0].document_type, 'certificate_of_registration');
});

test('accepting OR in mismatch review saves OR, keeps CR staged, and prompts again to cancel CR', async () => {
    const uploader = setup();
    const or = new File(['0123456789'], 'CUSTOMER OR.pdf');
    const cr = new File(['0123456789'], 'CUSTOMER CR.pdf');
    await uploader.handleFileSelection(uploader.inputs[0], [or]);
    await uploader.handleFileSelection(uploader.inputs[1], [cr]);

    const mismatches = [
        { field: 'engine_no', label: 'Engine Number', current: 'OLD ENG', proposed: 'NEW ENG', document_type: 'official_receipt' },
        { field: 'color', label: 'Color', current: 'OLD COLOR', proposed: 'NEW COLOR', document_type: 'certificate_of_registration' },
    ];

    let modalDecisions = [];
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = async (offered) => {
        modalDecisions.push(offered);
        if (modalDecisions.length === 1) {
            return {
                accepted: true,
                docType: 'official_receipt',
                otherDocType: 'certificate_of_registration',
                remainingMismatches: offered.filter(f => f.document_type === 'certificate_of_registration'),
            };
        } else {
            return {
                accepted: false,
                cancelled: true,
                docType: 'certificate_of_registration',
                otherDocType: null,
                remainingMismatches: [],
            };
        }
    };

    let uploadAttempts = 0;
    uploader.settings.respond = async () => {
        uploadAttempts++;
        if (uploadAttempts === 1) {
            return { fail: true, errors: { registration: ['Mismatch found'] }, mismatches, mismatch_required: true };
        }
        return { fail: false, success: true };
    };

    uploader.autoSaveVehicle(uploader.form);
    await settle();

    assert.equal(modalDecisions.length, 2);
    assert.equal(uploader.inputs[0].dataset.serverLocked, 'true');
    assert.equal(uploader.inputs[1]._droppedFile, null);
});

test('simultaneous upload of CR while OR mismatch modal is open appends issues in real-time', async () => {
    const uploader = setup();
    const or = new File(['0123456789'], 'CUSTOMER OR.pdf');
    const cr = new File(['0123456789'], 'CUSTOMER CR.pdf');

    let modalOpen = false;
    let appendedMismatches = [];
    uploader.window.GLSRegistrationValidation.isMismatchModalOpen = () => modalOpen;
    uploader.window.GLSRegistrationValidation.appendMismatches = (items) => {
        appendedMismatches.push(...items);
        return true;
    };

    let mismatchPromptResolvers = [];
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = (offered) => {
        if (modalOpen && mismatchPromptResolvers.length) appendedMismatches.push(...offered);
        modalOpen = true;
        return new Promise(resolve => {
            mismatchPromptResolvers.push({ offered, resolve, docType: offered[0]?.document_type });
        });
    };

    uploader.settings.checkRespond = async (url, options) => {
        if (options.body.get('official_receipt')) {
            return {
                fail: true,
                mismatch_required: true,
                mismatches: [{ field: 'engine_no', label: 'Engine Number', current: 'OLD ENG', proposed: 'NEW ENG', document_type: 'official_receipt' }]
            };
        }
        if (options.body.get('certificate_of_registration')) {
            return {
                fail: true,
                mismatch_required: true,
                mismatches: [{ field: 'color', label: 'Color', current: 'OLD COLOR', proposed: 'NEW COLOR', document_type: 'certificate_of_registration' }]
            };
        }
        return { fail: false, success: true };
    };

    // Stage OR first -> triggers check without blocking test on the open modal
    const orSelection = uploader.handleFileSelection(uploader.inputs[0], [or]);
    await settle();

    // OR mismatch modal should be open now
    assert.equal(modalOpen, true);
    assert.equal(mismatchPromptResolvers.length, 1);
    assert.equal(mismatchPromptResolvers[0].offered[0].field, 'engine_no');

    // Stage CR simultaneously while modal is open
    const crSelection = uploader.handleFileSelection(uploader.inputs[1], [cr]);
    await settle();

    // CR issues should have been appended in real-time!
    assert.equal(appendedMismatches.length, 1);
    assert.equal(appendedMismatches[0].field, 'color');
    assert.equal(appendedMismatches[0].document_type, 'certificate_of_registration');

    // Resolve each document's own switch. The CR request must wait for its
    // CR decision rather than falling out after it adds the live tab.
    mismatchPromptResolvers.find(item => item.docType === 'certificate_of_registration')
        .resolve({ accepted: true, docType: 'certificate_of_registration' });
    await settle();
    mismatchPromptResolvers.find(item => item.docType === 'official_receipt')
        .resolve({ accepted: true, docType: 'official_receipt' });
    await orSelection;
    await crSelection;
});

test('accepting both live OR and CR mismatch tabs saves both documents', async () => {
    const uploader = setup();
    const mismatchFor = type => [{
        field: type === 'official_receipt' ? 'engine_no' : 'color',
        current: 'OLD', proposed: 'NEW', document_type: type,
    }];
    let firstSave;
    let saves = 0;

    uploader.settings.checkRespond = async (url, options) => {
        const type = options.body.get('official_receipt') ? 'official_receipt' : 'certificate_of_registration';
        return options.body.get('mismatch_acknowledged') === '1'
            ? { fail: false }
            : { fail: true, mismatches: mismatchFor(type) };
    };
    uploader.window.GLSRegistrationValidation.requestMismatchConfirmation = async offered => ({
        accepted: true,
        docType: offered[0].document_type,
    });
    uploader.settings.respond = () => {
        saves++;
        return saves === 1
            ? new Promise(resolve => { firstSave = resolve; })
            : { fail: false };
    };

    const orSelection = uploader.handleFileSelection(uploader.inputs[0], [new File(['OR'], 'OR.pdf')]);
    await settle();
    assert.equal(uploader.requests.length, 1);

    const crSelection = uploader.handleFileSelection(uploader.inputs[1], [new File(['CR'], 'CR.pdf')]);
    await settle();
    assert.equal(uploader.form.dataset.autoSaveQueuedDocTypes, 'certificate_of_registration');

    firstSave({ fail: false });
    await orSelection;
    await crSelection;
    await settle();

    assert.equal(uploader.requests.length, 2);
    assert.equal(uploader.requests[0].body.get('official_receipt').name, 'OR.pdf');
    assert.equal(uploader.requests[1].body.get('certificate_of_registration').name, 'CR.pdf');
    assert.equal(uploader.inputs[0].dataset.serverLocked, 'true');
    assert.equal(uploader.inputs[1].dataset.serverLocked, 'true');
});
