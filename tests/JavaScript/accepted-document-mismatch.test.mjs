import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const source = readFileSync(new URL('../../public/js/accepted-document-mismatch.js', import.meta.url), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

function setup(markup, fetchImpl) {
    const dom = parseHTML(`<!DOCTYPE html><html><head><meta name="csrf-token" content="test-csrf"></head><body>
        ${markup}
        <dialog id="accepted-document-mismatch-modal">
            <h2 data-accepted-mismatch-title>Accepted mismatch</h2>
            <div data-accepted-mismatch-values></div>
            <p data-accepted-mismatch-error role="alert" hidden></p>
            <button type="button" data-accepted-mismatch-ignore hidden>Ignore mismatch</button>
            <button type="button" data-accepted-mismatch-close>Close</button>
        </dialog>
    </body></html>`);
    const { window, document } = dom;
    const dialog = document.getElementById('accepted-document-mismatch-modal');
    dialog.open = false;
    dialog.showModal = () => { dialog.open = true; };
    dialog.close = () => {
        dialog.open = false;
        dialog.dispatchEvent(new window.Event('close'));
    };

    const requests = [];
    const fetch = async (url, options) => {
        requests.push({ url, options });
        return fetchImpl(url, options);
    };

    const context = vm.createContext({
        window,
        document,
        fetch,
        JSON,
        Array,
        String,
        Error,
        Promise,
    });
    vm.runInContext(source, context);

    function click(element) {
        element.dispatchEvent(new window.Event('click', { bubbles: true, cancelable: true }));
    }

    return { document, dialog, requests, click };
}

test('per-request view: clicking ignore mismatch removes all hints for that field and keeps saved system value', async () => {
    const details = JSON.stringify([{
        label: 'Chassis number',
        current: 'MRHRV5899TT020449',
        proposed: 'MRHRV5899TT0204',
        document_type: 'certificate_of_registration',
    }]).replaceAll('"', '&quot;');

    const { document, dialog, requests, click } = setup(`
        <section id="section-vehicle">
            <dd id="vehicle-chassis" data-registration-field="chassis_no">MRHRV5899TT020449<button type="button" class="registration-accepted-hint" data-accepted-mismatch="chassis_no" data-mismatch-details="${details}" data-ignore-url="/lto/15/accepted-mismatch/ignore">Mismatch accepted</button></dd>
        </section>
        <section id="section-request">
            <dd id="request-chassis">MRHRV5899TT020449<button type="button" class="registration-accepted-hint" data-accepted-mismatch="chassis_no" data-mismatch-details="${details}" data-ignore-url="/lto/15/accepted-mismatch/ignore">Mismatch accepted</button></dd>
        </section>
    `, async () => ({
        ok: true,
        async json() {
            return { ignored: true, field: 'chassis_no', saved_value: 'MRHRV5899TT020449' };
        },
    }));

    const trigger = document.querySelector('#vehicle-chassis .registration-accepted-hint');
    click(trigger);
    assert.equal(dialog.open, true);

    const ignoreBtn = dialog.querySelector('[data-accepted-mismatch-ignore]');
    assert.equal(ignoreBtn.hidden, false);
    click(ignoreBtn);
    await settle();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, '/lto/15/accepted-mismatch/ignore');
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.credentials, 'same-origin');
    assert.deepEqual(JSON.parse(requests[0].options.body), { field: 'chassis_no' });

    assert.equal(dialog.open, false);
    assert.equal(document.querySelectorAll('.registration-accepted-hint').length, 0);
    assert.equal(document.getElementById('vehicle-chassis').textContent.trim(), 'MRHRV5899TT020449');
    assert.equal(document.getElementById('request-chassis').textContent.trim(), 'MRHRV5899TT020449');
});

test('group view: clicking ignore mismatch removes only the target vehicle hint and keeps saved system values', async () => {
    const vehicle14Details = JSON.stringify([{
        label: 'Chassis number',
        current: 'OTHER-CHASSIS-14',
        proposed: 'WRONG-14',
        document_type: 'certificate_of_registration',
    }]).replaceAll('"', '&quot;');
    const vehicle15Details = JSON.stringify([{
        label: 'Chassis number',
        current: 'MRHRV5899TT020449',
        proposed: 'MRHRV5899TT0204',
        document_type: 'certificate_of_registration',
    }]).replaceAll('"', '&quot;');

    const { document, dialog, click } = setup(`
        <section id="section-request">
            <dd id="v14-chassis">OTHER-CHASSIS-14<button type="button" class="registration-accepted-hint" data-accepted-mismatch="chassis_no" data-mismatch-details="${vehicle14Details}" data-ignore-url="/lto/14/accepted-mismatch/ignore">Mismatch accepted</button></dd>
            <dd id="v15-chassis">MRHRV5899TT020449<button type="button" class="registration-accepted-hint" data-accepted-mismatch="chassis_no" data-mismatch-details="${vehicle15Details}" data-ignore-url="/lto/15/accepted-mismatch/ignore">Mismatch accepted</button></dd>
        </section>
    `, async () => ({
        ok: true,
        async json() {
            return { ignored: true, field: 'chassis_no', saved_value: 'MRHRV5899TT020449' };
        },
    }));

    click(document.querySelector('#v15-chassis .registration-accepted-hint'));
    click(dialog.querySelector('[data-accepted-mismatch-ignore]'));
    await settle();

    assert.equal(dialog.open, false);
    assert.equal(document.getElementById('v15-chassis').textContent.trim(), 'MRHRV5899TT020449');
    assert.equal(document.querySelector('#v15-chassis .registration-accepted-hint'), null);
    assert.notEqual(document.querySelector('#v14-chassis .registration-accepted-hint'), null);
});

test('server failure keeps both the saved system value and the hint and shows an error message', async () => {
    const details = JSON.stringify([{
        label: 'Chassis number',
        current: 'MRHRV5899TT020449',
        proposed: 'MRHRV5899TT0204',
        document_type: 'certificate_of_registration',
    }]).replaceAll('"', '&quot;');

    const { document, dialog, click } = setup(`
        <dd id="v15-chassis">MRHRV5899TT020449<button type="button" class="registration-accepted-hint" data-accepted-mismatch="chassis_no" data-mismatch-details="${details}" data-ignore-url="/lto/15/accepted-mismatch/ignore">Mismatch accepted</button></dd>
    `, async () => ({
        ok: false,
        async json() {
            return { message: 'Session expired.' };
        },
    }));

    click(document.querySelector('#v15-chassis .registration-accepted-hint'));
    const ignoreBtn = dialog.querySelector('[data-accepted-mismatch-ignore]');
    click(ignoreBtn);
    await settle();

    assert.equal(dialog.open, true);
    assert.equal(ignoreBtn.disabled, false);
    assert.equal(dialog.querySelector('[data-accepted-mismatch-error]').hidden, false);
    assert.equal(dialog.querySelector('[data-accepted-mismatch-error]').textContent, 'Session expired.');
    assert.notEqual(document.querySelector('#v15-chassis .registration-accepted-hint'), null);
    assert.ok(document.getElementById('v15-chassis').textContent.includes('MRHRV5899TT020449'));
});
