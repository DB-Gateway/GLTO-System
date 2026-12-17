import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML, Event } from 'linkedom';

const source = readFileSync(new URL('../../public/js/dealer-receipt-documents.js', import.meta.url), 'utf8');

function setupReceiptUpload({ saved = false, blockFirstSubmit = false } = {}) {
    const { document } = parseHTML(`<!doctype html><html><body>
        <section id="dealer-receipt-documents" data-eligible="true">
            <div data-dealer-receipt-document data-document-type="signed_receipt" data-saved="${saved}">
                <form data-dealer-receipt-upload data-dealer-receipt-auto-upload>
                    <fieldset>
                        <label data-dealer-receipt-drop-zone>
                            <strong data-dealer-receipt-file-name>Drag and drop a document</strong>
                            <span data-dealer-receipt-file-hint>or choose a file to upload</span>
                            <input type="file" name="document" required>
                        </label>
                    </fieldset>
                    <p data-dealer-receipt-error hidden></p>
                </form>
            </div>
        </section>
    </body></html>`);
    const card = document.querySelector('[data-dealer-receipt-document]');
    const form = card.querySelector('form');
    const input = form.querySelector('input');
    const zone = form.querySelector('[data-dealer-receipt-drop-zone]');
    const uploads = [];
    let blocked = blockFirstSubmit;
    form.requestSubmit = () => {
        assert.equal(input.disabled, false);
        const event = new Event('submit', { cancelable: true });
        form.dispatchEvent(event);
        if (blocked) {
            blocked = false;
            event.preventDefault();
        }
        if (!event.defaultPrevented && !input.disabled) uploads.push(input.files[0]);
    };
    vm.runInNewContext(source, {
        document, queueMicrotask,
        window: { addEventListener() {} },
        DataTransfer: class {
            files = [];
            items = { add: file => this.files.push(file) };
        },
    });
    return {
        input, card, uploads,
        hint: form.querySelector('[data-dealer-receipt-file-hint]'),
        error: form.querySelector('[data-dealer-receipt-error]'),
        choose(file) {
            input.files = [file];
            input.dispatchEvent(new Event('change'));
        },
        drop(file) {
            const event = new Event('drop', { cancelable: true });
            event.dataTransfer = { files: [file] };
            zone.dispatchEvent(event);
        },
    };
}

test('choosing or dropping a signed receipt submits it immediately and blocks duplicate uploads', () => {
    const receipt = new File(['%PDF-1.4'], 'signed-receipt.pdf', { type: 'application/pdf' });
    for (const method of ['choose', 'drop']) {
        const state = setupReceiptUpload();
        state[method](receipt);
        assert.deepEqual(state.uploads, [receipt]);
        assert.equal(state.input.disabled, true);
        assert.equal(state.card.getAttribute('aria-busy'), 'true');
        assert.match(state.hint.textContent, /Uploading document/);

        state.drop(receipt);
        assert.deepEqual(state.uploads, [receipt]);
    }
    const saved = setupReceiptUpload({ saved: true });
    saved.drop(receipt);
    assert.equal(saved.input.disabled, true);
    assert.deepEqual(saved.uploads, []);
});

test('invalid files and canceled submissions allow a signed receipt upload to be retried', async () => {
    const state = setupReceiptUpload({ blockFirstSubmit: true });
    state.choose(new File(['text'], 'receipt.txt', { type: 'text/plain' }));
    assert.equal(state.input.disabled, false);
    assert.match(state.error.textContent, /Choose one PDF, JPG or PNG/);

    const receipt = new File(['%PDF-1.4'], 'signed-receipt.pdf', { type: 'application/pdf' });
    state.choose(receipt);
    await Promise.resolve();
    assert.deepEqual(state.uploads, []);
    assert.equal(state.input.disabled, false);
    assert.match(state.error.textContent, /The upload could not start/);

    state.drop(receipt);
    assert.deepEqual(state.uploads, [receipt]);
    assert.equal(state.error.hidden, true);
});

function setup({ withPhotocopy = false, threeStep = false, eligible = true, saved = false, requiresCr = true, complete = false, financing = false, outstandingBalance = '0.00', canReceivePlate = true, plateFollowUp = false, transmittalStage = 'combined', partialComplete = false, confirmResult = true, onConfirm = null, acknowledgment = null, onFetch = null, stageItems = null } = {}) {
    const reminder = requiresCr
        ? 'Reminder: Please ensure to provide a copy of the Certificate of Registration'
        : 'Reminder: Please ensure to only issue a photocopy of the Certificate of Registration.';
    const { document } = parseHTML(`<!doctype html><html><body>
        <section id="dealer-receipt-documents" data-cr-acknowledge-url="/lto/52/cr-reminder/acknowledge" data-cr-reminder-message="${reminder}" data-eligible="${eligible}" data-can-confirm="${eligible}" data-can-receive-plate="${canReceivePlate}" data-plate-follow-up="${plateFollowUp}" data-transmittal-stage="${transmittalStage}" data-partial-complete="${partialComplete}" data-saved="${saved}" data-received-by="customer" data-requires-cr="${requiresCr}" data-financing="${financing}" data-outstanding-balance="${outstandingBalance}" data-receipt-complete="${complete}">
            <button type="button" data-cr-acknowledged-badge hidden>Acknowledged</button>
            <div data-dealer-receipt-document data-document-type="signed_receipt" data-saved="true"></div>
            <span data-step-2-pill></span>
            <form data-dealer-receipt-form data-cs-no="CS-52" data-confirm="Save received items?">
                <fieldset data-checklist-fieldset>
                    ${(withPhotocopy ? ['received_or', 'received_cr_photocopy', 'received_cr', 'received_plate'] : ['received_or', 'received_cr', 'received_plate']).map(name => `<label data-checklist-label><input type="hidden" name="${name}" value="0"><input type="checkbox" name="${name}" data-checklist-input${name === 'received_plate' && !canReceivePlate ? ' data-plate-locked="true" disabled' : ''}${plateFollowUp && name !== 'received_plate' ? ' data-preserved-input="true" checked disabled' : ''}>${withPhotocopy ? `<span class="dealer-receipt-check-label">${({received_or: 'Official Receipt', received_cr_photocopy: 'CR Photocopy', received_cr: 'CR Original Copy', received_plate: 'Physical Plate'})[name]}</span>` : ''}<span data-state-badge>Pending</span></label>`).join('')}
                </fieldset>
                <p data-checklist-hint></p>
            </form>
            <button data-dealer-receipt-save-button>Save received items</button>
        </section>
    </body></html>`);
    if (threeStep) {
        const root = document.querySelector('section');
        for (const stage of [1, 2, 3]) {
            const card = document.createElement('div');
            card.dataset.dealerStep = String(stage);
            root.appendChild(card);
        }
        root.querySelector('[data-dealer-step="3"]').appendChild(root.querySelector('[data-dealer-receipt-document]'));
    }
    if (stageItems) {
        const card = document.querySelector('[data-dealer-step="1"]');
        card.classList.add('is-readonly');
        card.append(document.querySelector('form'));
        for (const input of card.querySelectorAll('[data-checklist-input]')) {
            input.disabled = true;
            if (stageItems.includes(input.name)) {
                input.checked = true;
                input.dataset.stageItem = 'true';
            } else {
                input.checked = false;
            }
        }
    }
    const listeners = new Map();
    const alerts = [];
    const confirms = [];
    const requests = [];
    if (acknowledgment) {
        document.querySelector('section').dataset.crAcknowledgment = JSON.stringify(acknowledgment);
        document.querySelector('[data-cr-acknowledged-badge]').hidden = false;
    }
    vm.runInNewContext(source, {
        document,
        fetch: async (url, options) => {
            requests.push({ url, options });
            if (onFetch) return onFetch(url, options);
            return { ok: true, json: async () => ({ success: true, acknowledgment: {
                user_id: 24, user_name: 'Dealer User', acknowledged_at: 'Nov 21, 2026 2:30 PM',
                photocopy: !requiresCr, message: reminder,
            } }) };
        },
        window: {
            addEventListener(type, callback, capture) { listeners.set(type, { callback, capture }); },
            GLSDialog: {
                alert(message) { alerts.push(message); },
                confirm(message, options) {
                    confirms.push({ message, options });
                    return Promise.resolve(onConfirm ? onConfirm(message, options) : confirmResult);
                },
            },
        },
    });
    const form = document.querySelector('form');
    const inputs = [...form.querySelectorAll('input[type="checkbox"]')];
    if (plateFollowUp) {
        inputs[0].checked = true;
        inputs[1].checked = true;
    }
    return {
        document, form, inputs, alerts, confirms, requests,
        badge: document.querySelector('[data-cr-acknowledged-badge]'),
        save: document.querySelector('[data-dealer-receipt-save-button]'),
        hint: document.querySelector('[data-checklist-hint]'),
        pill: document.querySelector('[data-step-2-pill]'),
        submit(target = form) {
            const event = { target, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, stopImmediatePropagation() {} };
            const listener = listeners.get('submit');
            assert.equal(listener.capture, true, 'summary must be prepared before the document confirmation handler');
            listener.callback(event);
            return event;
        },
    };
}

test('a read-only transmittal checklist unlocks receiving with only the items on that step', () => {
    for (const [transmittalStage, stageItems] of [
        ['or_cr', ['received_or', 'received_cr_photocopy']],
        ['plate', ['received_plate']],
    ]) {
        const state = setup({ threeStep: true, withPhotocopy: true, transmittalStage, stageItems });
        const card = state.document.querySelector('[data-dealer-step="1"]');
        assert.equal(card.classList.contains('is-unlocked'), false);
        assert.equal(state.inputs.length, 4);
        assert.ok(state.inputs.every(input => input.disabled));
        assert.deepEqual(state.inputs.filter(input => input.checked).map(input => input.name), stageItems);
        assert.equal(state.document.querySelector('[data-dealer-step="2"]').inert, false);
        assert.equal(state.document.querySelector('[data-dealer-step="3"]').inert, false);
        assert.equal(state.submit().defaultPrevented, false);
    }
});

test('all receiving combinations stay saveable and the prompt lists selected and pending items accurately', () => {
    const labels = ['OR', 'CR', 'Physical Plate'];
    for (let mask = 0; mask < 8; mask++) {
        const state = setup();
        const received = [], pending = [];
        state.inputs.forEach((input, index) => {
            input.checked = Boolean(mask & (1 << index));
            (input.checked ? received : pending).push(labels[index]);
        });
        assert.equal(state.save.disabled, false, `combination ${mask} must remain saveable`);
        assert.equal(state.submit().defaultPrevented, false);
        assert.ok(state.form.dataset.confirm.includes('CS #CS-52'));
        assert.ok(state.form.dataset.confirm.includes(`\nReceived: ${received.join(', ') || 'None'}\n`));
        assert.ok(state.form.dataset.confirm.includes(`\nStill pending: ${pending.join(', ') || 'None'}\n`));
        assert.match(state.form.dataset.confirm, /Use Undo to edit/);
    }
});

test('OR/CR receiving previews Pending Transmittal while the plate is still outstanding', () => {
    const state = setup({ canReceivePlate: false, transmittalStage: 'or_cr' });
    state.inputs[0].checked = true;
    state.inputs[1].checked = true;
    state.submit();
    assert.match(state.form.dataset.confirm, /Completion after saving: Pending Transmittal/);
    assert.match(state.form.dataset.confirm, /Physical Plate still pending/);
    assert.doesNotMatch(state.form.dataset.confirm, /Completion after saving: Completed/);
});

test('four-item receiving keeps CR Photocopy and CR Original Copy distinct in the confirmation', () => {
    const state = setup({ withPhotocopy: true });
    state.inputs.forEach(input => { input.checked = input.name !== 'received_cr_photocopy'; });
    state.submit();
    assert.match(state.form.dataset.confirm, /Received: Official Receipt, CR Original Copy, Physical Plate/);
    assert.match(state.form.dataset.confirm, /Still pending: CR Photocopy/);
    state.inputs[1].checked = true;
    state.submit();
    assert.match(state.form.dataset.confirm, /Received: Official Receipt, CR Photocopy, CR Original Copy, Physical Plate/);
    assert.match(state.form.dataset.confirm, /Still pending: None/);
});

test('saved OR/CR receiving displays Pending Transmittal without a completed badge', () => {
    const state = setup({ saved: true, canReceivePlate: false, transmittalStage: 'or_cr', partialComplete: true });
    assert.match(state.pill.textContent, /Pending Transmittal/);
    assert.equal(state.pill.classList.contains('is-complete'), false);
});

test('three-step receiving unlocks recipient and printing only after their prerequisites', async () => {
    const state = setup({ threeStep: true });
    const second = state.document.querySelector('[data-dealer-step="2"]');
    const third = state.document.querySelector('[data-dealer-step="3"]');
    assert.equal(second.inert, true);
    assert.equal(third.inert, true);
    assert.equal(state.save.disabled, false);
    state.save.click();
    assert.match(state.alerts.at(-1), /Step 1 has not been completed/);
    assert.equal(state.submit().defaultPrevented, true);
    state.inputs[0].checked = true;
    state.inputs[0].dispatchEvent(new Event('change'));
    assert.equal(second.inert, true);
    state.inputs[1].checked = true;
    state.inputs[1].dispatchEvent(new Event('change'));
    await new Promise(resolve => setImmediate(resolve));
    state.inputs[2].checked = true;
    state.inputs[2].dispatchEvent(new Event('change'));
    assert.equal(second.inert, false);
    assert.equal(third.inert, false);
    assert.equal(state.save.disabled, false);
    state.document.querySelector('[data-dealer-receipt-document]').dataset.saved = 'false';
    state.inputs[0].dispatchEvent(new Event('change'));
    assert.equal(state.save.disabled, false);
    assert.equal(state.submit().defaultPrevented, true);
    assert.match(state.alerts.at(-1), /Step 3 has not been completed/);
});

test('the confirmation summary reflects changed selections on each save attempt', () => {
    const state = setup();
    state.inputs[0].checked = true;
    state.submit();
    assert.match(state.form.dataset.confirm, /Received: OR\nStill pending: CR, Physical Plate/);
    state.inputs[0].checked = false;
    state.inputs[1].checked = true;
    state.submit();
    assert.match(state.form.dataset.confirm, /Received: CR\nStill pending: OR, Physical Plate/);
    assert.match(state.hint.textContent, /OR, CR and Physical Plate are required for completion/);
    assert.match(state.hint.textContent, /save partial selections/);
});

test('ineligible and already saved confirmations cannot proceed to a save prompt', () => {
    for (const options of [{ eligible: false }, { saved: true }]) {
        const state = setup(options);
        assert.equal(state.save.disabled, true);
        assert.equal(state.submit().defaultPrevented, true);
        assert.equal(state.form.dataset.confirm, 'Save received items?');
        assert.equal(state.alerts.length, options.saved ? 0 : 1);
    }
});

test('submitting another form leaves its confirmation untouched', () => {
    const state = setup();
    assert.equal(state.submit({}).defaultPrevented, false);
    assert.equal(state.form.dataset.confirm, 'Save received items?');
});

test('forms without dealer confirmation controls do not gain a save prompt', () => {
    const state = setup();
    state.form.removeAttribute('data-confirm');
    state.submit();
    assert.equal(state.form.hasAttribute('data-confirm'), false);
});

for (const requiresCr of [true, false]) {
    test(`receiving preview ${requiresCr ? 'requires CR at zero balance' : 'allows pending CR while a balance remains'}`, () => {
        for (let mask = 0; mask < 8; mask++) {
            const state = setup({ requiresCr });
            state.inputs.forEach((input, index) => { input.checked = Boolean(mask & (1 << index)); });
            state.inputs[0].dispatchEvent(new Event('change'));
            const complete = Boolean(mask & 1) && Boolean(mask & 4) && (!requiresCr || Boolean(mask & 2));
            assert.equal(state.submit().defaultPrevented, false);
            assert.ok(state.form.dataset.confirm.includes(`Completion after saving: ${complete ? 'Completed' : 'Incomplete'}`));
            assert.match(state.pill.textContent, complete ? /Ready to complete/ : /Step 2 Incomplete/);
            assert.equal(state.pill.classList.contains('is-complete'), false, 'completion applies only after saving');
        }
    });
}

test('saved step 2 status follows the server completion rule after balance changes', () => {
    const financing = setup({ saved: true, requiresCr: false, complete: true });
    assert.match(financing.pill.textContent, /Step 2 Complete/);
    assert.equal(financing.pill.classList.contains('is-complete'), true);
    const settledWithoutCr = setup({ saved: true, requiresCr: true, complete: false });
    assert.match(settledWithoutCr.pill.textContent, /Step 2 Incomplete/);
    assert.equal(settledWithoutCr.pill.classList.contains('is-complete'), false);
});

test('confirmation wording distinguishes CR checked vs pending CR when balance remains and stays Incomplete if step 1 is incomplete', () => {
    const withBalance = setup({ requiresCr: false });
    withBalance.inputs[0].checked = true;
    withBalance.inputs[2].checked = true;
    withBalance.submit();
    assert.match(withBalance.form.dataset.confirm, /Completion after saving: Completed while an outstanding balance remains/);

    withBalance.inputs[1].checked = true;
    withBalance.submit();
    assert.match(withBalance.form.dataset.confirm, /Completion after saving: Completed\n/);

    const lockedStep1 = setup({ eligible: false, requiresCr: false });
    lockedStep1.inputs[0].checked = true;
    lockedStep1.inputs[2].checked = true;
    lockedStep1.inputs[0].dispatchEvent(new Event('change'));
    assert.match(lockedStep1.pill.textContent, /Step 2 Incomplete/);
});

test('checking CR with an outstanding balance saves acknowledgment before marking CR received', async () => {
    let resolveConfirm;
    const confirmedCase = setup({
        financing: true,
        requiresCr: false,
        outstandingBalance: '125,000.00',
        onConfirm: () => new Promise(resolve => { resolveConfirm = resolve; }),
    });
    const crInput = confirmedCase.inputs[1];
    const crLabel = crInput.closest('[data-checklist-label]');
    const crBadge = crLabel.querySelector('[data-state-badge]');

    crInput.checked = true;
    crInput.dispatchEvent(new Event('change'));

    assert.equal(confirmedCase.confirms.length, 1);
    assert.equal(confirmedCase.confirms[0].options.tone, 'warning');
    assert.equal(confirmedCase.confirms[0].message, 'Reminder: Please ensure to only issue a photocopy of the Certificate of Registration.');
    assert.equal(confirmedCase.confirms[0].options.confirmText, 'Yes, Acknowledge.');
    assert.equal(crInput.checked, false, 'CR must remain unchecked until acknowledgment is saved');
    assert.equal(crBadge.textContent, 'Pending');
    assert.equal(confirmedCase.save.disabled, true);
    assert.equal(confirmedCase.submit().defaultPrevented, true);
    assert.equal(confirmedCase.requests.length, 0);
    assert.equal(confirmedCase.badge.hidden, true);

    resolveConfirm(true);
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(crInput.checked, true);
    assert.equal(crLabel.classList.contains('is-checked'), true);
    assert.equal(crBadge.textContent, 'Received');
    assert.equal(confirmedCase.badge.hidden, false);
    assert.equal(confirmedCase.save.disabled, false);
    assert.deepEqual(JSON.parse(confirmedCase.requests[0].options.body), { acknowledged: true, photocopy: true });
    confirmedCase.badge.click();
    assert.match(confirmedCase.alerts[0], /Acknowledged by: Dealer User/);
    assert.match(confirmedCase.alerts[0], /Nov 21, 2026 2:30 PM/);
    assert.match(confirmedCase.alerts[0], /only issue a photocopy/);

    // Unchecking CR later should not trigger the caution prompt again
    crInput.checked = false;
    crInput.dispatchEvent(new Event('change'));
    assert.equal(confirmedCase.confirms.length, 1);
    assert.equal(crBadge.textContent, 'Pending');

    const cancelledCase = setup({
        financing: true,
        requiresCr: false,
        outstandingBalance: '50,000.00',
        confirmResult: false,
    });
    const cancelCr = cancelledCase.inputs[1];
    cancelCr.checked = true;
    cancelCr.dispatchEvent(new Event('change'));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(cancelledCase.confirms.length, 1);
    assert.equal(cancelledCase.requests.length, 0);
    assert.equal(cancelledCase.badge.hidden, true);
    assert.equal(cancelCr.checked, false);
    assert.equal(cancelCr.closest('[data-checklist-label]').classList.contains('is-checked'), false);
    assert.equal(cancelCr.closest('[data-checklist-label]').querySelector('[data-state-badge]').textContent, 'Pending');
});

test('checking CR without an outstanding balance prompts the copy reminder for either request type', async () => {
    for (const options of [
        { financing: false, requiresCr: true, outstandingBalance: '0.00' },
        { financing: true, requiresCr: true, outstandingBalance: '0.00' },
    ]) {
        const state = setup(options);
        state.inputs[1].checked = true;
        state.inputs[1].dispatchEvent(new Event('change'));
        await new Promise(resolve => setImmediate(resolve));

        assert.equal(state.confirms.length, 1);
        assert.equal(state.confirms[0].message, 'Reminder: Please ensure to provide a copy of the Certificate of Registration');
        assert.equal(state.confirms[0].options.confirmText, 'Yes, Acknowledge.');
        assert.deepEqual(JSON.parse(state.requests[0].options.body), { acknowledged: true, photocopy: false });
        assert.equal(state.badge.hidden, false);
        assert.equal(state.inputs[1].checked, true);
        assert.equal(state.inputs[1].closest('[data-checklist-label]').querySelector('[data-state-badge]').textContent, 'Received');
    }
});

test('outstanding balance reminder also applies when the request is not labeled financing', async () => {
    const state = setup({ financing: false, requiresCr: false, outstandingBalance: '100.00' });
    state.inputs[1].checked = true;
    state.inputs[1].dispatchEvent(new Event('change'));
    await new Promise(resolve => setImmediate(resolve));
    assert.match(state.confirms[0].message, /only issue a photocopy/);
    assert.equal(state.requests.length, 1);
});

test('failed acknowledgment leaves CR pending and allows retry without displaying an acknowledged badge', async () => {
    const state = setup({ onFetch: async () => ({ ok: false, json: async () => ({ message: 'The outstanding balance has changed. Refresh this page.' }) }) });
    state.inputs[1].checked = true;
    state.inputs[1].dispatchEvent(new Event('change'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(state.inputs[1].checked, false);
    assert.equal(state.inputs[1].disabled, false);
    assert.equal(state.save.disabled, false);
    assert.equal(state.badge.hidden, true);
    assert.match(state.alerts[0], /outstanding balance has changed/);
});

test('a saved acknowledgment remains clickable after refresh and displays the original user', () => {
    const state = setup({ saved: true, acknowledgment: {
        user_id: 7, user_name: '<Dealer & User>', acknowledged_at: 'Nov 20, 2026 9:00 AM',
        photocopy: true, message: 'Reminder: Please ensure to only issue a photocopy of the Certificate of Registration.',
    } });
    state.badge.click();
    assert.match(state.alerts[0], /Acknowledged by: <Dealer & User>/);
    assert.match(state.alerts[0], /Nov 20, 2026 9:00 AM/);
    assert.equal(state.requests.length, 0);
});

test('locks Physical Plate checkbox when partially registered while allowing OR and CR to be saved', () => {
    const state = setup({ canReceivePlate: false });
    const [orInput, crInput, plateInput] = state.inputs;

    assert.equal(plateInput.disabled, true);
    assert.equal(orInput.disabled, false);
    assert.equal(crInput.disabled, false);
    assert.equal(state.save.disabled, false);

    orInput.checked = true;
    crInput.checked = true;
    orInput.dispatchEvent(new Event('change'));
    assert.match(state.pill.textContent, /Step 2 Incomplete/);

    assert.equal(state.submit().defaultPrevented, false);
    assert.match(state.form.dataset.confirm, /Received: OR, CR/);
    assert.match(state.form.dataset.confirm, /Still pending: Physical Plate \(Awaiting Plate Transmittal\)/);
    assert.match(state.form.dataset.confirm, /Completion after saving: Incomplete/);

    plateInput.checked = true;
    plateInput.dispatchEvent(new Event('change'));
    assert.equal(plateInput.checked, false);
});

test('unlocks follow-up Physical Plate confirmation while preserving already saved OR and CR inputs', () => {
    const state = setup({ saved: true, canReceivePlate: true, plateFollowUp: true });
    const [orInput, crInput, plateInput] = state.inputs;

    assert.equal(state.save.disabled, false);
    assert.equal(orInput.disabled, true);
    assert.equal(crInput.disabled, true);
    assert.equal(plateInput.disabled, false);

    // Submitting without checking Physical Plate is blocked
    const blocked = state.submit();
    assert.equal(blocked.defaultPrevented, true);
    assert.equal(state.alerts.length, 1);

    // Checking Physical Plate completes receiving
    plateInput.checked = true;
    plateInput.dispatchEvent(new Event('change'));
    assert.match(state.pill.textContent, /Ready to complete/);
    assert.equal(state.submit().defaultPrevented, false);
    assert.match(state.form.dataset.confirm, /Received: OR, CR, Physical Plate/);
    assert.match(state.form.dataset.confirm, /Completion after saving: Completed/);
});

test('transmittal to customer unlocks immediately for Customer and locks only for Representative until authorization letter is uploaded', async () => {
    const { document } = parseHTML(`<!doctype html><html><body>
        <section id="dealer-receipt-documents"
            data-record-id="8" data-recipient-update-url="/lto/8/receipt-recipient"
            data-received-by="customer" data-saved="false" data-eligible="true"
            data-can-confirm="true" data-can-receive-plate="false" data-transmittal-stage="or_cr"
            data-requires-cr="true" data-document-scoped="true" data-step-1-locked="false">
            <div data-dealer-step="1" class="is-readonly">
                <span data-step-1-pill>Items on signed transmittal</span>
                <form data-dealer-receipt-form data-cs-no="LS436">
                    <fieldset data-checklist-fieldset>
                        <input type="checkbox" name="received_or" checked disabled data-checklist-input data-stage-item="true">
                        <input type="checkbox" name="received_cr_photocopy" checked disabled data-checklist-input data-stage-item="true">
                        <input type="checkbox" name="received_cr" checked disabled data-checklist-input data-stage-item="true">
                        <input type="checkbox" name="received_plate" disabled data-checklist-input data-plate-locked="true">
                    </fieldset>
                </form>
            </div>
            <div data-dealer-step="2">
                <span data-step-2-pill></span>
                <label data-recipient-label="customer"><input type="radio" name="dealer_received_by_toggle" value="customer" checked></label>
                <label data-recipient-label="representative"><input type="radio" name="dealer_received_by_toggle" value="representative"></label>
                <div data-dealer-receipt-document data-document-type="authorization_letter" data-saved="false"></div>
            </div>
            <div data-dealer-step="3">
                <span data-step-3-pill></span>
                <div data-dealer-receipt-document data-document-type="signed_receipt" data-saved="false"></div>
            </div>
            <button data-dealer-receipt-save-button>Save Received Items</button>
        </section>
    </body></html>`);
    document.querySelectorAll('input[type="checkbox"], input[type="radio"]').forEach(el => {
        el.checked = el.hasAttribute('checked');
        el.disabled = el.hasAttribute('disabled');
    });
    vm.runInNewContext(source, {
        document,
        fetch: async () => ({ ok: true, json: async () => ({ success: true }) }),
        window: { addEventListener() {} },
        queueMicrotask,
    });

    const step2 = document.querySelector('[data-dealer-step="2"]');
    const step3 = document.querySelector('[data-dealer-step="3"]');
    const step2Pill = document.querySelector('[data-step-2-pill]');
    const step3Pill = document.querySelector('[data-step-3-pill]');
    const custRadio = document.querySelector('input[value="customer"]');
    const repRadio = document.querySelector('input[value="representative"]');

    assert.equal(step2.inert, false);
    assert.equal(step2Pill.textContent, '✓ Complete');
    assert.equal(step3.inert, false);
    assert.equal(step3Pill.textContent, 'Incomplete');
    assert.doesNotMatch(step3Pill.textContent, /Complete recipient details first/i);

    custRadio.checked = false;
    custRadio.removeAttribute('checked');
    repRadio.checked = true;
    repRadio.setAttribute('checked', '');
    repRadio.dispatchEvent(new Event('change'));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(step2.inert, false);
    assert.equal(step2Pill.textContent, 'Incomplete');
    assert.equal(step3.inert, true);
    assert.equal(step3Pill.textContent, 'Locked · Upload authorization letter first');

    document.querySelector('[data-document-type="authorization_letter"]').dataset.saved = 'true';
    repRadio.dispatchEvent(new Event('change'));
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(step2Pill.textContent, '✓ Complete');
    assert.equal(step3.inert, false);
    assert.equal(step3Pill.textContent, 'Incomplete');
});
