import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const checkScript = blade.slice(
    blade.indexOf('    function waitForSiblingMismatchChecks('),
    blade.indexOf('    async function sendRegistrationUpload('),
);
const settle = () => new Promise(resolve => setImmediate(resolve));

function setup(docType, proceedWithoutWaiting) {
    const siblingType = docType === 'official_receipt' ? 'certificate_of_registration' : 'official_receipt';
    const inputs = [docType, siblingType].map(type => ({ dataset: { docType: type }, file: { name: type + '.pdf' } }));
    const form = { dataset: { itemId: '88', vehicleCs: 'CS-88' }, querySelectorAll: () => inputs };
    const sibling = { status: 'checking', docTypes: [siblingType] };
    const checks = new Map([[siblingType, sibling]]);
    const pendingDocumentChecks = new Set([sibling]);
    const saves = [];
    const acceptedResult = { accepted: true, docType, ...(proceedWithoutWaiting ? { proceedWithoutWaiting: true } : {}) };
    const context = {
        pendingDocumentChecks,
        rfpIsLockedByOther: false,
        getSelectedFile: input => input.file,
        documentInput: (form, type) => inputs.find(input => input.dataset.docType === type),
        getDocumentCheck: (form, type) => checks.get(type),
        setDocumentCheck: (form, type, check) => checks.set(type, check),
        isCurrentDocumentCheck: () => true,
        updatePendingBannerAndButtons() {},
        clearValidationFailure() {},
        showZoneStatus() {},
        registrationPayload: () => ({ append() {} }),
        async sendRegistrationUpload() {
            return { response: { ok: true }, result: { success: true, validated: true }, mismatchAcknowledged: true, acceptedResult };
        },
        autoSaveVehicle(form, type, bypassCheck, decision) { saves.push({ form, type, bypassCheck, decision }); },
        window: { GLSRegistrationValidation: { open() { assert.fail('Unexpected validation failure'); } } },
        setTimeout,
    };
    vm.runInNewContext(checkScript, context);
    return { context, form, sibling, checks, pendingDocumentChecks, saves, acceptedResult };
}

function stagedPair() {
    const inputs = ['official_receipt', 'certificate_of_registration'].map(type => ({
        name: type, dataset: { docType: type, serverLocked: 'false' }, file: { name: type + '.pdf' },
    }));
    const form = { dataset: { itemId: '88', vehicleCs: 'CS-88' }, querySelectorAll: () => inputs };
    const checks = new Map(), pendingDocumentChecks = new Set(), requests = [], saves = [];
    const context = {
        pendingDocumentChecks, rfpIsLockedByOther: false,
        getSelectedFile: input => input.file,
        documentInput: (form, type) => inputs.find(input => input.dataset.docType === type),
        getDocumentCheck: (form, type) => checks.get(type),
        setDocumentCheck: (form, type, check) => checks.set(type, check),
        isCurrentDocumentCheck: () => true,
        updatePendingBannerAndButtons() {}, clearValidationFailure() {}, showZoneStatus() {},
        registrationPayload(form, type) {
            const fields = new Map(inputs.filter(input => input.dataset.docType === type).map(input => [input.name, input.file]));
            return { get: key => fields.get(key), append: (key, value) => fields.set(key, value) };
        },
        sendRegistrationUpload(form, payload, check) {
            return new Promise(resolve => {
                requests.push({ payload, check, complete(acceptedResult = null) {
                    resolve({ response: { ok: true }, result: { success: true, validated: true }, mismatchAcknowledged: Boolean(acceptedResult), acceptedResult });
                } });
            });
        },
        autoSaveVehicle(form, type) { saves.push(type); },
        window: { GLSRegistrationValidation: { open() { assert.fail('Unexpected validation failure'); } } },
        setTimeout,
    };
    vm.runInNewContext(checkScript, context);
    return { context, form, inputs, checks, pendingDocumentChecks, requests, saves };
}

test('restored OR and CR drafts are checked separately and publish each result as soon as it finishes', async () => {
    const state = stagedPair();
    let finished = false;
    const restoring = state.context.checkRegistrationDocuments(state.form).then(() => { finished = true; });
    assert.equal(state.requests.length, 2);
    assert.deepEqual(state.requests.map(request => Array.from(request.check.docTypes)), [['official_receipt'], ['certificate_of_registration']]);
    assert.notEqual(state.requests[0].check, state.requests[1].check);
    assert.equal(state.requests[0].payload.get('certificate_of_registration'), undefined);
    assert.equal(state.requests[1].payload.get('official_receipt'), undefined);
    state.requests[0].complete();
    await settle();
    assert.equal(state.checks.get('official_receipt').status, 'passed');
    assert.equal(state.checks.get('certificate_of_registration').status, 'checking');
    assert.equal(state.pendingDocumentChecks.size, 1);
    assert.equal(finished, false);
    state.requests[1].complete();
    await restoring;
    assert.equal(state.pendingDocumentChecks.size, 0);
});

test('retrying a staged pair keeps independent OR and CR decisions and saves both choices', async () => {
    const state = stagedPair();
    state.inputs.forEach(input => state.checks.set(input.dataset.docType, {
        status: 'failed', files: new Map([[input.dataset.docType, input.file]]),
    }));
    const retrying = state.context.checkRegistrationDocuments(state.form, true);
    assert.equal(state.requests.length, 2);
    state.requests[0].complete({ accepted: true, docType: 'official_receipt', proceedWithoutWaiting: true });
    await settle();
    assert.deepEqual(state.saves, ['official_receipt']);
    assert.equal(state.checks.get('certificate_of_registration').status, 'checking');
    state.requests[1].complete({ accepted: true, docType: 'certificate_of_registration' });
    await retrying;
    assert.deepEqual(state.saves, ['official_receipt', 'certificate_of_registration']);
});

test('another restore or retry does not replace a document check already in flight', async () => {
    const state = stagedPair();
    const restoring = state.context.checkRegistrationDocuments(state.form);
    const firstOr = state.checks.get('official_receipt'), firstCr = state.checks.get('certificate_of_registration');
    const retrying = state.context.checkRegistrationDocuments(state.form, true);
    assert.equal(state.requests.length, 2);
    assert.equal(state.checks.get('official_receipt'), firstOr);
    assert.equal(state.checks.get('certificate_of_registration'), firstCr);
    state.requests.forEach(request => request.complete());
    await Promise.all([restoring, retrying]);
    assert.equal(state.pendingDocumentChecks.size, 0);
});

test('a restored recovery copy of an uploaded document does not join the checking pair', async () => {
    const state = stagedPair();
    state.inputs[0].dataset.serverLocked = 'true';
    const restoring = state.context.checkRegistrationDocuments(state.form);
    assert.equal(state.requests.length, 1);
    assert.deepEqual(Array.from(state.requests[0].check.docTypes), ['certificate_of_registration']);
    state.requests[0].complete();
    await restoring;
    await state.context.checkRegistrationDocuments(state.form);
    assert.equal(state.requests.length, 1);
});

for (const docType of ['official_receipt', 'certificate_of_registration']) {
    test(`confirmed ${docType} uploads while the other file keeps checking`, async () => {
        const state = setup(docType, true);
        await state.context.checkRegistrationDocuments(state.form, false, docType);
        assert.equal(state.saves.length, 1);
        assert.equal(state.saves[0].type, docType);
        assert.equal(state.saves[0].bypassCheck, true);
        assert.equal(state.saves[0].decision, state.acceptedResult);
        assert.equal(state.checks.get(docType).status, 'passed');
        assert.equal(state.sibling.status, 'checking');
        assert.equal(state.pendingDocumentChecks.has(state.sibling), true);
    });
}

test('acceptance without early-proceed confirmation still waits for the sibling decision', async () => {
    const state = setup('official_receipt', false);
    const checking = state.context.checkRegistrationDocuments(state.form, false, 'official_receipt');
    await settle();
    assert.equal(state.saves.length, 0);
    state.sibling.status = 'passed';
    await checking;
    assert.equal(state.saves.length, 1);
    assert.equal(state.saves[0].type, 'official_receipt');
});

test('RFP tracks the selected document without requesting an automatic checking modal', () => {
    const trackingScript = blade.slice(
        blade.indexOf('    function payloadDocumentTypes('),
        blade.indexOf('    function endPayloadMismatchChecks('),
    );
    for (const [validationOnly, acknowledged] of [
        ['1', undefined],
        ['1', '1'],
        [undefined, undefined],
    ]) {
        const starts = [];
        const context = { window: { GLSRegistrationValidation: { beginMismatchCheck(type) {
            starts.push(type);
            return 'check-token';
        } } } };
        vm.runInNewContext(trackingScript, context);
        const form = { dataset: { vehicleCs: 'CS-88' }, querySelectorAll: () => [
            { name: 'official_receipt', dataset: { docType: 'official_receipt' } },
            { name: 'certificate_of_registration', dataset: { docType: 'certificate_of_registration' } },
        ] };
        const fields = { validation_only: validationOnly, mismatch_acknowledged: acknowledged, certificate_of_registration: {} };
        const tokens = context.beginPayloadMismatchChecks(form, { get: key => fields[key] });
        assert.deepEqual(Array.from(tokens), ['check-token']);
        assert.equal(starts.length, 1);
        assert.equal(starts[0], 'certificate_of_registration');
    }
});
