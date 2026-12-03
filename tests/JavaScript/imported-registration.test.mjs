import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/imported-registration.js', import.meta.url), 'utf8');
const validationScript = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8');
const types = ['official_receipt', 'certificate_of_registration'];

function element(properties = {}) {
    const classes = new Set();
    return Object.assign({
        hidden: false, disabled: false, dataset: {}, listeners: {}, textContent: '', attributes: {},
        classList: {
            add(name) { classes.add(name); },
            remove(name) { classes.delete(name); },
            toggle(name, value) { value ? classes.add(name) : classes.delete(name); },
            contains(name) { return classes.has(name); },
        },
        addEventListener(name, callback) { this.listeners[name] = callback; },
        setAttribute(name, value) { this.attributes[name] = value; },
    }, properties);
}

function uploader({ saved = [false, false], fail = false, deferred = false, errors = { registration: ['The change was rejected.'] }, initialErrors = null } = {}) {
    const requests = [];
    const modalOpens = [];
    const mismatchPrompts = [];
    const settings = { fail, deferred, errors, mismatches: [], mismatchAnswers: [], values: {} };
    const save = element(), status = element(), error = element({ hidden: true }), reviewErrors = element({ hidden: true });
    const registrationStatus = element();
    const documents = types.map((type, index) => {
        const input = element({ name: type, files: [] });
        Object.defineProperty(input, 'value', { set(value) { if (value === '') this.files = []; } });
        const currentName = element({ textContent: saved[index] ? `${type}.pdf` : 'No document uploaded' });
        const undo = element({ form: {}, dataset: { undoUrl: `/lto/554/documents/${type}/undo` } });
        const selection = element(), selectedName = element(), clear = element(), hint = element(), error = element({ hidden: true });
        const nodes = {
            'input[type="file"]': input, '[data-current-filename]': currentName,
            '[data-undo-imported-document]': undo, '[data-selected-document]': selection,
            '[data-selected-filename]': selectedName, '[data-undo-selected-document]': clear,
            '[data-document-hint]': hint, '[data-document-error]': error,
        };
        const zone = element({ dataset: { saved: String(saved[index]), documentType: type }, querySelector(selector) { return nodes[selector]; } });
        return { zone, input, currentName, undo, selection, selectedName, clear, hint, error };
    });
    const form = element({
        action: '/lto/554/imported-registration-documents', dataset: { vehicleLabel: 'Vehicle: CS-554' }, controls: documents.map(item => item.input),
        querySelector(selector) {
            return { '[data-save-imported-documents]': save, '[data-upload-status]': status, '[data-registration-validation-details]': reviewErrors }[selector];
        },
        querySelectorAll() { return documents.map(item => item.zone); },
    });
    class FormData {
        constructor(form) {
            this.data = { _token: 'csrf', return_to_edit: '1' };
            form.controls.filter(input => !input.disabled).forEach(input => {
                if (input.files?.length) this.set(input.name, input.files[0]);
                else if (!input.files) this.set(input.name, input.value);
            });
        }
        delete(name) { delete this.data[name]; }
        set(name, file) { this.data[name] = file; }
        append(name, value) { (this.data[name] ||= []).push(value); }
    }
    const fetch = async (url, options) => {
        const request = { url, ...options, body: { data: structuredClone(options.body.data) } };
        requests.push(request);
        if (settings.deferred) await new Promise(resolve => { request.release = resolve; });
        const mismatches = options.body.data.mismatch_acknowledged === '1' ? [] : settings.mismatches;
        const failed = settings.fail || mismatches.length > 0;
        return {
            ok: !failed,
            async json() {
                if (settings.jsonError) throw new Error('Unexpected token');
                if (failed) return { errors: settings.errors, mismatch_required: mismatches.length > 0, mismatches };
                const documents = {};
                types.filter(type => options.body.data[type]).forEach(type => {
                    documents[type] = { original_name: options.body.data[type].name, undo_url: `/lto/554/new-${type}/undo` };
                });
                return { success: true, message: 'Change saved.', documents, values: settings.values };
            },
        };
    };
    // Vehicle fields belong to a separate form and must survive uploads and Undo.
    const vehicleInput = element({ value: 'Unsaved customer edit' });
    const vehicleFields = Object.fromEntries(['model', 'color', 'address'].map(field => [field, element({ value: `Unsaved ${field}` })]));
    Object.assign(vehicleFields.model, {
        tagName: 'SELECT', options: [{ value: 'Unsaved model' }],
        appendChild(option) { this.options.push(option); },
    });
    const document = {
        querySelector(selector) { return selector === '[data-imported-registration-status]' ? registrationStatus : form; },
        getElementById(id) {
            if (id === 'imported-registration-initial-errors') return initialErrors ? { textContent: JSON.stringify(initialErrors) } : null;
            return vehicleFields[id.replace(/^vehicle_/, '')] || null;
        },
        createElement() { return element(); },
    };
    const context = vm.createContext({ document, window: { fetch }, fetch, FormData });
    vm.runInContext(validationScript, context);
    context.window.GLSRegistrationValidation.open = entry => { modalOpens.push(entry); return true; };
    context.window.GLSRegistrationValidation.requestMismatchConfirmation = async proposals => {
        mismatchPrompts.push(proposals);
        return settings.mismatchAnswers.shift() === true;
    };
    vm.runInContext(script, context);
    return { documents, form, save, status, error, reviewErrors, modalOpens, requests, settings, vehicleInput, vehicleFields, mismatchPrompts, registrationStatus };
}

const file = (name = 'OR.pdf', size = 100, type = 'application/pdf') => ({ name, size, type });
const event = files => ({ dataTransfer: { files }, preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; } });
function choose(document, selected = file()) {
    document.input.files = [selected];
    document.input.listeners.change();
}
const drop = (document, files = [file()]) => document.zone.listeners.drop(event(files));
const submit = review => review.form.listeners.submit(event());
const undo = document => document.undo.listeners.click(event());

test('vehicle status requires both saved OR and CR documents', () => {
    for (const saved of [[false, false], [true, false], [false, true], [true, true]]) {
        const review = uploader({ saved });
        const complete = saved.every(Boolean);
        assert.equal(review.registrationStatus.textContent, complete ? 'Closed' : 'On Going');
        assert.equal(review.registrationStatus.classList.contains('tone-amber'), !complete);
        assert.equal(review.registrationStatus.classList.contains('tone-cyan'), complete);
    }
});

test('dropping and choosing files lock only their own container until selection Undo', () => {
    const review = uploader();
    const [receipt, certificate] = review.documents;
    drop(receipt);
    assert.equal(receipt.selectedName.textContent, 'OR.pdf');
    assert.equal(receipt.input.disabled, true);
    assert.equal(certificate.input.disabled, false);
    assert.equal(review.save.disabled, true);
    drop(receipt, [file('ignored.pdf')]);
    assert.equal(receipt.selectedName.textContent, 'OR.pdf');
    receipt.clear.listeners.click();
    assert.equal(receipt.selection.hidden, true);
    assert.equal(receipt.input.disabled, false);
    assert.equal(review.save.disabled, true);
    choose(certificate, file('CR.pdf'));
    assert.equal(certificate.selectedName.textContent, 'CR.pdf');
    assert.equal(review.requests.length, 0);
});

test('invalid types, multiple files, and oversized files leave the drop zone available', () => {
    for (const files of [[file('script.exe')], [file(), file('CR.pdf')], [file('big.pdf', 10485761)], [file('fake.pdf', 100, 'text/plain')]]) {
        const review = uploader();
        drop(review.documents[0], files);
        assert.equal(review.documents[0].input.disabled, false);
        assert.equal(review.documents[0].error.hidden, true);
        assert.equal(review.modalOpens.length, 1);
        assert.match(review.modalOpens[0].documents[0].errors[0], /PDF, JPG, JPEG or PNG/);
        assert.equal(review.save.disabled, true);
        assert.equal(review.requests.length, 0);
    }
});

test('saved documents reject drops until Undo succeeds and leave the other selection intact', async () => {
    const review = uploader({ saved: [true, false] });
    const [receipt, certificate] = review.documents;
    drop(receipt);
    assert.equal(receipt.selection.hidden, true);
    choose(certificate, file('CR.pdf'));
    await undo(receipt);
    assert.equal(review.requests[0].url, '/lto/554/documents/official_receipt/undo');
    assert.deepEqual(Object.keys(review.requests[0].body.data), ['_token', 'return_to_edit']);
    assert.equal(receipt.input.disabled, false);
    assert.equal(receipt.undo.hidden, true);
    assert.equal(certificate.selectedName.textContent, 'CR.pdf');
    assert.equal(review.vehicleInput.value, 'Unsaved customer edit');
    drop(receipt);
    assert.equal(receipt.selectedName.textContent, 'OR.pdf');
});

test('save includes disabled selected files and enables saved Undo without reloading', async () => {
    const review = uploader();
    choose(review.documents[0]);
    drop(review.documents[1], [file('CR.pdf')]);
    await submit(review);
    const data = review.requests[0].body.data;
    assert.equal(data.official_receipt.name, 'OR.pdf');
    assert.equal(data.certificate_of_registration.name, 'CR.pdf');
    assert.equal(data.has_physical_plate, undefined);
    assert.equal(review.documents[0].currentName.textContent, 'OR.pdf');
    assert.equal(review.documents[1].currentName.textContent, 'CR.pdf');
    for (const document of review.documents) {
        assert.equal(document.selection.hidden, true);
        assert.equal(document.undo.hidden, false);
        assert.equal(document.input.disabled, true);
        assert.equal(document.undo.form.action, document.undo.dataset.undoUrl);
    }
    assert.equal(review.save.disabled, true);
    assert.equal(review.vehicleInput.value, 'Unsaved customer edit');
    await undo(review.documents[0]);
    assert.equal(review.requests[1].url, '/lto/554/new-official_receipt/undo');
});

test('CR replacement after Undo uploads without another plate answer and can be retried', async () => {
    const review = uploader({ saved: [true, true] });
    const certificate = review.documents[1];
    assert.equal(review.registrationStatus.textContent, 'Closed');
    await undo(certificate);
    assert.equal(review.registrationStatus.textContent, 'On Going');
    review.settings.fail = true;
    drop(certificate, [file('NEW-CR.pdf')]);
    assert.equal(review.registrationStatus.textContent, 'On Going');
    await submit(review);
    assert.equal(review.registrationStatus.textContent, 'On Going');
    assert.equal(review.requests.length, 2);
    assert.equal(review.requests[1].body.data.certificate_of_registration.name, 'NEW-CR.pdf');
    assert.equal(review.requests[1].body.data.has_physical_plate, undefined);
    assert.match(review.modalOpens[0].generalErrors[0], /rejected/);
    assert.equal(review.error.hidden, true);
    assert.equal(certificate.selectedName.textContent, 'NEW-CR.pdf');
    assert.equal(review.vehicleInput.value, 'Unsaved customer edit');
    review.settings.fail = false;
    await submit(review);
    assert.equal(review.requests[2].body.data.has_physical_plate, undefined);
    assert.equal(certificate.selection.hidden, true);
    assert.equal(certificate.currentName.textContent, 'NEW-CR.pdf');
    assert.equal(review.registrationStatus.textContent, 'Closed');
    assert.equal(review.vehicleInput.value, 'Unsaved customer edit');
});

test('saving one file omits the other document and failed uploads can be retried', async () => {
    const review = uploader({ saved: [false, true], fail: true });
    choose(review.documents[0]);
    await submit(review);
    assert.equal(review.requests[0].body.data.certificate_of_registration, undefined);
    assert.equal(review.modalOpens[0].generalErrors[0], 'The change was rejected.');
    assert.equal(review.error.hidden, true);
    assert.equal(review.reviewErrors.hidden, false);
    review.reviewErrors.onclick();
    assert.equal(review.modalOpens.length, 2);
    assert.equal(review.documents[0].selection.hidden, false);
    assert.equal(review.save.disabled, false);
    assert.equal(review.documents[1].currentName.textContent, 'certificate_of_registration.pdf');
    review.settings.fail = false;
    await submit(review);
    assert.equal(review.documents[0].selection.hidden, true);
    assert.equal(review.documents[0].currentName.textContent, 'OR.pdf');
    assert.equal(review.reviewErrors.hidden, true);
});

test('failed Undo keeps the saved document locked and available to retry', async () => {
    const review = uploader({ saved: [true, true], fail: true });
    await undo(review.documents[0]);
    assert.equal(review.documents[0].input.disabled, true);
    assert.equal(review.documents[0].undo.hidden, false);
    assert.equal(review.documents[0].undo.disabled, false);
    assert.equal(review.documents[0].currentName.textContent, 'official_receipt.pdf');
    assert.equal(review.registrationStatus.textContent, 'Closed');
    assert.equal(review.modalOpens[0].generalErrors[0], 'The change was rejected.');
    assert.equal(review.documents[0].error.hidden, true);
    review.settings.fail = false;
    await undo(review.documents[0]);
    assert.equal(review.documents[0].input.disabled, false);
});

test('replacement errors retain every OR and CR issue, including the saved counterpart filename', async () => {
    const review = uploader({ saved: [true, false], fail: true, errors: {
        official_receipt: ['Saved OR address mismatch.', 'Saved OR address mismatch.'],
        certificate_of_registration: ['CR engine mismatch.', 'CR chassis mismatch.'],
    } });
    choose(review.documents[1], file('CUSTOMER CR.pdf'));
    await submit(review);
    const [receipt, certificate] = review.modalOpens[0].documents;
    assert.equal(review.modalOpens[0].vehicleLabel, 'Vehicle: CS-554');
    assert.equal(receipt.filename, 'official_receipt.pdf');
    assert.equal(receipt.errors.join('|'), 'Saved OR address mismatch.');
    assert.equal(certificate.filename, 'CUSTOMER CR.pdf');
    assert.equal(certificate.errors.join('|'), 'CR engine mismatch.|CR chassis mismatch.');
    assert.equal(review.documents[1].selection.hidden, false);
    assert.equal(review.vehicleInput.value, 'Unsaved customer edit');
});

test('redirected document validation opens the modal on page load', () => {
    const review = uploader({ initialErrors: { certificate_of_registration: ['CR address mismatch.'] } });
    assert.equal(review.modalOpens.length, 1);
    assert.equal(review.modalOpens[0].documents[1].errors[0], 'CR address mismatch.');
    assert.equal(review.reviewErrors.hidden, false);
    assert.equal(review.requests.length, 0);
});

test('unreadable server responses show a modal and preserve the selected file for retry', async () => {
    const review = uploader({ saved: [false, true] });
    review.settings.jsonError = true;
    choose(review.documents[0]);
    await submit(review);
    assert.equal(review.modalOpens.length, 1);
    assert.match(review.modalOpens[0].generalErrors[0], /Check your connection/);
    assert.equal(review.documents[0].selectedName.textContent, 'OR.pdf');
    assert.equal(review.save.disabled, false);
});

test('in-flight uploads block duplicate submissions, drops, and selection Undo', async () => {
    const review = uploader({ saved: [false, true], deferred: true });
    choose(review.documents[0]);
    const pending = submit(review);
    await submit(review);
    drop(review.documents[1], [file('CR.pdf')]);
    review.documents[0].clear.listeners.click();
    assert.equal(review.requests.length, 1);
    assert.equal(review.save.disabled, true);
    assert.equal(review.documents[1].selection.hidden, true);
    assert.equal(review.documents[0].selectedName.textContent, 'OR.pdf');
    review.requests[0].release();
    await pending;
    assert.equal(review.documents[0].currentName.textContent, 'OR.pdf');
    assert.equal(review.documents[1].input.disabled, true);
});

test('a single selected document cannot be checked or saved without the missing counterpart', async () => {
    const review = uploader();
    choose(review.documents[0]);
    await submit(review);
    assert.equal(review.save.disabled, true);
    assert.equal(review.requests.length, 0);
    assert.match(review.status.textContent, /both an Official Receipt/);
    assert.equal(review.documents[0].selectedName.textContent, 'OR.pdf');
});

test('continuing a mismatched upload sends acknowledgement and preserves entered vehicle values', async () => {
    const review = uploader({ saved: [false, true], errors: { official_receipt: ['Color not matched.'] } });
    review.settings.mismatches = [
        { field: 'color', current: 'Old color', proposed: 'New color' },
        { field: 'engine_no', current: 'Old engine', proposed: 'New engine' },
    ];
    review.settings.mismatchAnswers = [true];
    review.settings.values = { color: 'New color', address: 'New address', model: 'Server model' };
    choose(review.documents[0]);
    await submit(review);
    assert.equal(review.mismatchPrompts.length, 1);
    assert.equal(review.requests[0].body.data.mismatch_acknowledged, undefined);
    assert.equal(review.requests[1].body.data.mismatch_acknowledged, '1');
    assert.equal(review.requests[1].body.data['override_fields[]'], undefined);
    assert.equal(review.vehicleFields.color.value, 'Unsaved color');
    assert.equal(review.vehicleFields.address.value, 'Unsaved address');
    assert.equal(review.vehicleFields.model.value, 'Unsaved model');
    assert.equal(review.vehicleInput.value, 'Unsaved customer edit');
    assert.equal(review.documents[0].zone.classList.contains('has-validation-error'), false);
});

test('cancelling mismatch review leaves selected files available to clear or change', async () => {
    const review = uploader({ saved: [false, true], errors: { official_receipt: ['Color not matched.'] } });
    review.settings.mismatches = [{ field: 'color', current: 'White', proposed: 'Black' }];
    choose(review.documents[0]);
    await submit(review);
    assert.equal(review.requests.length, 1);
    assert.equal(review.modalOpens.length, 0);
    assert.equal(review.documents[0].selectedName.textContent, 'OR.pdf');
    assert.equal(review.documents[0].clear.disabled, false);
    assert.match(review.status.textContent, /Upload cancelled/);
    assert.equal(review.vehicleFields.color.value, 'Unsaved color');
    review.documents[0].clear.listeners.click();
    assert.equal(review.documents[0].selection.hidden, true);
    assert.equal(review.documents[0].input.disabled, false);
});

test('changing files after an accepted but rejected upload starts with fresh acknowledgement', async () => {
    const review = uploader({ saved: [false, true], fail: true });
    review.settings.mismatches = [{ field: 'color', current: 'White', proposed: 'Black' }];
    review.settings.mismatchAnswers = [true];
    choose(review.documents[0]);
    await submit(review);
    assert.equal(review.requests.length, 2);
    assert.equal(review.requests[1].body.data.mismatch_acknowledged, '1');
    review.documents[0].clear.listeners.click();
    choose(review.documents[0], file('REPLACEMENT OR.pdf'));
    review.settings.fail = false;
    await submit(review);
    assert.equal(review.requests.length, 3);
    assert.equal(review.requests[2].body.data.mismatch_acknowledged, undefined);
    assert.equal(review.mismatchPrompts.length, 2);
    assert.equal(review.documents[0].selectedName.textContent, 'REPLACEMENT OR.pdf');
});
