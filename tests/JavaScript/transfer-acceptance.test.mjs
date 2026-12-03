import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/transfers/index.blade.php', import.meta.url), 'utf8');
const script = blade.match(/\/\/ 5\. Incoming transfer acceptance requires an assignee before confirmation\.\r?\n([\s\S]*?)<\/script>/)[1];

function fixture({ validity = [true, true], confirm = async () => true } = {}) {
    const calls = { validity: 0, reports: 0, confirms: 0, submissions: 0 };
    const button = { disabled: false, textContent: 'Accept Transfer' };
    const notes = { value: '  Receiving documents checked.  ' }, hiddenNotes = { value: '' };
    let submitListener;
    const form = {
        dataset: { transferId: '17', toArea: 'SOUTH LUZON' },
        isConnected: true,
        addEventListener(name, listener) { if (name === 'submit') submitListener = listener; },
        checkValidity() { return validity[Math.min(calls.validity++, validity.length - 1)]; },
        reportValidity() { calls.reports++; },
        querySelector(selector) { return selector.startsWith('input') ? hiddenNotes : button; },
        requestSubmit(submitter) {
            assert.equal(submitter, button);
            calls.submissions++;
            // Native requestSubmit dispatches another validated submit event.
            void submitListener.call(this, { preventDefault() { throw new Error('The approved submit must be allowed.'); } });
        },
    };
    const document = {
        querySelectorAll() { return [form]; },
        getElementById(id) { return id === 'response_notes_incoming_17' ? notes : null; },
    };
    const window = { GLSDialog: { async confirm(...args) { calls.confirms++; return confirm(...args); } } };
    vm.runInNewContext(script, { window, document });
    return { form, button, calls, hiddenNotes, submit: () => submitListener.call(form, { preventDefault() {} }) };
}

test('missing staff selection reports validity before opening acceptance confirmation', async () => {
    const f = fixture({ validity: [false] });
    await f.submit();
    assert.equal(f.calls.reports, 1);
    assert.equal(f.calls.confirms, 0);
    assert.equal(f.calls.submissions, 0);
    assert.equal(f.button.disabled, false);
});

test('removing the staff selection during confirmation prevents acceptance', async () => {
    const f = fixture({ validity: [true, false] });
    await f.submit();
    assert.equal(f.calls.confirms, 1);
    assert.equal(f.calls.reports, 1);
    assert.equal(f.calls.submissions, 0);
    assert.equal(f.button.disabled, false);
    assert.equal(f.form.dataset.submitting, undefined);
});

test('successful confirmation submits once through native validation with the latest remarks', async () => {
    const f = fixture();
    await f.submit();
    assert.equal(f.calls.confirms, 1);
    assert.equal(f.calls.validity, 2);
    assert.equal(f.calls.submissions, 1);
    assert.equal(f.hiddenNotes.value, 'Receiving documents checked.');
    assert.equal(f.button.disabled, true);
    assert.equal(f.button.textContent, 'Accepting transfer...');
});

test('cancelled confirmation leaves the form available for a later acceptance', async () => {
    let confirmed = false;
    const f = fixture({ confirm: async () => confirmed });
    await f.submit();
    assert.equal(f.calls.submissions, 0);
    assert.equal(f.button.disabled, false);
    assert.equal(f.form.dataset.submitting, undefined);
    confirmed = true;
    await f.submit();
    assert.equal(f.calls.confirms, 2);
    assert.equal(f.calls.submissions, 1);
});

test('repeated clicks while confirmation is open do not submit twice', async () => {
    let resolve;
    const pending = new Promise(done => { resolve = done; });
    const f = fixture({ confirm: () => pending });
    const first = f.submit();
    await f.submit();
    assert.equal(f.calls.confirms, 1);
    resolve(true);
    await first;
    assert.equal(f.calls.submissions, 1);
});
