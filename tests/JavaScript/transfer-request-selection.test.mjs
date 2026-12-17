import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const blade = readFileSync(new URL('../../resources/views/transfers/index.blade.php', import.meta.url), 'utf8');
const script = blade.match(/\/\/ Area transfer selection and request modal\.\s*([\s\S]*?)<\/script>/)[1];

function mountPage(href, currentPage = 1) {
    const allStatuses = !new URL(href).searchParams.get('status');
    const { document, Event } = parseHTML(`<html><body>
        <button data-transfer-prepare data-current-page="${currentPage}" disabled aria-expanded="false">
            Prepare Transfer<span data-transfer-selected-count></span>
        </button>
        <input type="checkbox" data-select-all-units>
        <p data-transfer-selection-message hidden></p>
        <table><tbody>
            <tr data-cs-no="CS-01" data-model="City" data-customer="First Customer"><td>
                <input type="checkbox" value="1" data-unit-select data-transfer-selectable="true"
                    data-brand="Honda" data-area="NCR" data-series="HON NCR 01" ${allStatuses ? 'data-auto-filter-available' : ''}>
            </td></tr>
            <tr data-cs-no="CS-02" data-model="City" data-customer="Second Customer"><td>
                <input type="checkbox" value="2" data-unit-select data-transfer-selectable="true"
                    data-brand="Honda" data-area="NCR">
            </td></tr>
            <tr data-cs-no="CS-03"><td>
                <input type="checkbox" value="3" data-unit-select data-transfer-selectable="true"
                    data-brand="MG" data-area="NCR">
            </td></tr>
        </tbody></table>
        <div id="ltoTransferModal" hidden aria-hidden="true">
            <form id="ltoTransferForm">
                <div id="ltoTransferTargetIds"></div>
                <p id="ltoTransferSummaryTitle"></p>
                <span id="ltoTransferOriginArea"></span>
                <div id="ltoTransferSeriesItem"><span id="ltoTransferCurrentSeries"></span></div>
                <select id="ltoTransferToArea"><option value="">Choose</option><option value="NCR">NCR</option><option value="CEBU">Cebu</option></select>
                <textarea id="ltoTransferNotes"></textarea>
                <button id="ltoTransferSubmitBtn">Submit</button>
                <button type="button" data-close-dialog>Cancel</button>
            </form>
        </div>
    </body></html>`);
    const boxes = [...document.querySelectorAll('[data-unit-select]')];
    boxes.forEach(box => { box.checked = false; });
    const location = { href };
    vm.runInNewContext(script, {
        document,
        URL,
        window: { location, history: { replaceState(state, title, url) { location.href = String(url); } } },
    });

    function check(box) {
        box.checked = true;
        const event = new Event('change');
        Object.defineProperty(event, 'isTrusted', { value: true });
        box.dispatchEvent(event);
    }

    return {
        document, Event, boxes, location, check,
        prepare: document.querySelector('[data-transfer-prepare]'),
        count: document.querySelector('[data-transfer-selected-count]'),
        modal: document.getElementById('ltoTransferModal'),
        title: document.getElementById('ltoTransferSummaryTitle'),
        destination: document.getElementById('ltoTransferToArea'),
        requestedIds: () => [...document.querySelectorAll('#ltoTransferTargetIds input[name="record_ids[]"]')].map(input => input.value),
    };
}

test('the first eligible checkbox filters to available transfers and keeps the vehicle checked', () => {
    const all = mountPage('https://glps.test/transfers?search=City&transfer_area=NCR&sort_by=id&page=3');
    assert.equal(all.prepare.disabled, true);
    all.check(all.boxes[0]);
    const next = new URL(all.location.href);
    assert.equal(next.searchParams.get('search'), 'City');
    assert.equal(next.searchParams.get('transfer_area'), 'NCR');
    assert.equal(next.searchParams.get('sort_by'), 'id');
    assert.equal(next.searchParams.get('status'), 'available');
    assert.equal(next.searchParams.get('transfer_selected_record'), '1');
    assert.equal(next.searchParams.has('page'), false);
    assert.equal(all.modal.hidden, true);

    const filtered = mountPage(next.href, 2);
    assert.equal(filtered.boxes[0].checked, true);
    assert.equal(filtered.boxes[1].checked, false);
    assert.equal(filtered.prepare.disabled, false);
    assert.equal(filtered.count.textContent, ' (1)');
    const displayed = new URL(filtered.location.href);
    assert.equal(displayed.searchParams.get('page'), '2');
    assert.equal(displayed.searchParams.has('transfer_selected_record'), false);

    filtered.prepare.click();
    assert.deepEqual(filtered.requestedIds(), ['1']);
    assert.match(filtered.title.textContent, /CS-01.*Honda City.*First Customer/);
    assert.equal(filtered.document.getElementById('ltoTransferCurrentSeries').textContent, 'HON NCR 01');
    assert.equal(filtered.destination.querySelector('option[value="NCR"]').disabled, true);
});

test('the toolbar opens a single transfer request for the checked group', () => {
    const page = mountPage('https://glps.test/transfers?status=available&transfer_selected_record=1');
    const selectAll = page.document.querySelector('[data-select-all-units]');
    selectAll.checked = true;
    selectAll.dispatchEvent(new page.Event('change'));
    page.check(page.boxes[2]);
    assert.equal(page.boxes[2].checked, false);
    assert.match(page.document.querySelector('[data-transfer-selection-message]').textContent, /same brand and area/);
    assert.equal(page.count.textContent, ' (2)');
    assert.equal(page.location.href, 'https://glps.test/transfers?status=available');
    assert.equal(page.modal.hidden, true);

    page.prepare.click();
    assert.equal(page.modal.hidden, false);
    assert.equal(page.prepare.getAttribute('aria-expanded'), 'true');
    assert.deepEqual(page.requestedIds(), ['1', '2']);
    assert.match(page.title.textContent, /2 Vehicles Selected \(CS-01, CS-02\)/);
    page.modal.querySelector('[data-close-dialog]').click();
    assert.equal(page.modal.hidden, true);
    assert.equal(page.prepare.getAttribute('aria-expanded'), 'false');
    assert.equal(page.boxes[0].checked && page.boxes[1].checked, true);
});

function mountUnifiedTransfersPage(href, {
    includeCreateModal = true,
    includeTransferRows = true,
    includeReturnRows = true,
    defaultActionMode = '',
    defaultActionLabel = 'Proceed with Transfer',
    activeTransferType = '',
    activeStatus = 'all',
    canCreateTransfer = true,
    canAcceptReturn = true,
    hasAnyReturn = true,
} = {}) {
    const allStatuses = activeTransferType === '' && activeStatus === 'all';
    const { document, Event } = parseHTML(`<html><body>
        <button id="vehicleTransferPrepareBtn" data-transfer-prepare data-current-page="1"
            data-default-action-mode="${defaultActionMode}"
            data-default-action-label="${defaultActionLabel}"
            data-can-create-transfer="${canCreateTransfer}"
            data-can-accept-return="${canAcceptReturn}"
            data-has-any-return="${hasAnyReturn}"
            data-active-transfer-type="${activeTransferType}"
            data-active-status="${activeStatus}"
            disabled aria-expanded="false" aria-controls="ltoTransferModal">
            <span data-transfer-action-label>${defaultActionLabel}</span><span data-transfer-selected-count></span>
        </button>
        <input type="checkbox" data-select-all-units>
        <p data-transfer-selection-message hidden></p>
        <table><tbody>
            ${includeTransferRows ? `
            <tr data-cs-no="CS-01" data-model="City" data-customer="First Customer"><td>
                <input type="checkbox" value="1" data-unit-select data-transfer-selectable="true"
                    data-brand="Honda" data-area="NCR" data-series="HON NCR 01" ${allStatuses ? 'data-auto-filter-available' : ''}>
            </td></tr>
            <tr data-cs-no="CS-02" data-model="BR-V" data-customer="Second Customer"><td>
                <input type="checkbox" value="2" data-unit-select data-transfer-selectable="true"
                    data-brand="MG" data-area="NCR">
            </td></tr>` : ''}
            ${includeReturnRows ? `
            <tr data-cs-no="RET-01"><td>
                <input type="checkbox" name="return_transfer_ids[]" value="501" data-return-accept-box
                    data-transfer-id="501" data-cs-no="RET-01" data-brand="HONDA" data-model="CITY"
                    data-customer="Returned Customer" data-from-area="SOUTH LUZON" data-to-area="NCR"
                    data-series-code="HON NCR 12 001 26" data-has-outstanding="false" data-has-original-cr="true">
            </td></tr>
            <tr data-cs-no="RET-02"><td>
                <input type="checkbox" name="return_transfer_ids[]" value="502" data-return-accept-box
                    data-transfer-id="502" data-cs-no="RET-02" data-brand="HONDA" data-model="CIVIC"
                    data-customer="Returned Two" data-from-area="SOUTH LUZON" data-to-area="NCR"
                    data-series-code="HON NCR 12 002 26" data-has-outstanding="true" data-has-original-cr="true">
            </td></tr>` : ''}
        </tbody></table>
        ${includeCreateModal ? `
        <div id="ltoTransferModal" hidden aria-hidden="true">
            <form id="ltoTransferForm">
                <div id="ltoTransferTargetIds"></div>
                <p id="ltoTransferSummaryTitle"></p>
                <span id="ltoTransferOriginArea"></span>
                <div id="ltoTransferSeriesItem"><span id="ltoTransferCurrentSeries"></span></div>
                <select id="ltoTransferToArea"><option value="">Choose</option><option value="NCR">NCR</option><option value="CEBU">Cebu</option></select>
                <textarea id="ltoTransferNotes"></textarea>
                <button id="ltoTransferSubmitBtn">Submit</button>
                <button type="button" data-close-dialog>Cancel</button>
            </form>
        </div>` : ''}
        <div id="selectTransferActionModal" hidden aria-hidden="true">
            <div data-select-transfer-action-list></div>
            <button type="button" data-close-transfer-action-dialog>Cancel</button>
        </div>
        <div id="selectTransferGroupModal" hidden aria-hidden="true">
            <div data-select-transfer-group-list></div>
            <button type="button" data-close-transfer-group-dialog>Cancel</button>
        </div>
        <form id="transferAcceptReturnForm" method="POST" action="/transfers/accept-return" hidden>
            <div data-accept-return-ids></div>
        </form>
    </body></html>`);

    [...document.querySelectorAll('input[type="checkbox"]')].forEach(box => { box.checked = false; });
    const location = { href };
    const submittedReturnBatches = [];
    const acceptReturnForm = document.getElementById('transferAcceptReturnForm');
    acceptReturnForm.submit = () => {
        submittedReturnBatches.push(
            [...acceptReturnForm.querySelectorAll('input[name="transfer_ids[]"]')].map(input => input.value)
        );
    };
    vm.runInNewContext(script, {
        document,
        URL,
        window: {
            location,
            history: { replaceState(state, title, url) { location.href = String(url); } },
        },
    });

    function toggle(box, checked = true) {
        box.checked = checked;
        const event = new Event('change');
        Object.defineProperty(event, 'isTrusted', { value: true });
        box.dispatchEvent(event);
    }

    return {
        document, Event, location, toggle, submittedReturnBatches,
        prepare: document.querySelector('[data-transfer-prepare]'),
        label: document.querySelector('[data-transfer-action-label]'),
        count: document.querySelector('[data-transfer-selected-count]'),
        selectAll: document.querySelector('[data-select-all-units]'),
        message: document.querySelector('[data-transfer-selection-message]'),
        actionModal: document.getElementById('selectTransferActionModal'),
        groupModal: document.getElementById('selectTransferGroupModal'),
        transferBoxes: [...document.querySelectorAll('[data-unit-select][data-transfer-selectable="true"]')],
        returnBoxes: [...document.querySelectorAll('[data-return-accept-box]')],
    };
}

test('unified button switches to Transmit when selecting returned rows and blocks mixing types', () => {
    const page = mountUnifiedTransfersPage('https://glps.test/transfers');
    assert.equal(page.label.textContent, 'Proceed with Transfer');
    assert.equal(page.prepare.disabled, true);

    // Selecting a returned transfer switches the single button to Transmit.
    page.toggle(page.returnBoxes[0], true);
    assert.equal(page.label.textContent, 'Transmit');
    assert.equal(page.count.textContent, ' (1)');
    assert.equal(page.prepare.disabled, false);
    assert.equal(page.prepare.getAttribute('aria-controls'), 'transferAcceptReturnForm');

    // Trying to mix with a Create Transfer checkbox is blocked with a clear message.
    page.toggle(page.transferBoxes[0], true);
    assert.equal(page.transferBoxes[0].checked, false);
    assert.match(page.message.textContent, /not both/);

    // Clicking the unified button directly submits Transmit without opening a modal.
    page.prepare.click();
    assert.equal(page.submittedReturnBatches.length, 1);
    assert.deepEqual(Array.from(page.submittedReturnBatches[0]), ['501']);
});

test('select all on mixed All Types view prompts which transfer type to select all for and filters cleanly', () => {
    const page = mountUnifiedTransfersPage('https://glps.test/transfers');
    page.toggle(page.selectAll, true);

    assert.equal(page.actionModal.hidden, false);
    assert.equal(page.selectAll.checked, false);
    const options = [...page.actionModal.querySelectorAll('[data-select-transfer-action-option]')];
    assert.deepEqual(options.map(btn => btn.dataset.selectTransferActionOption), ['create_transfer', 'accept_return']);

    // Choosing Transmit navigates to Transfer In · Awaiting Approval with transfer_select_all=accept_return.
    options[1].click();
    assert.equal(page.actionModal.hidden, true);
    const next = new URL(page.location.href);
    assert.equal(next.searchParams.get('transfer_type'), 'in');
    assert.equal(next.searchParams.get('status'), 'awaiting-approval');
    assert.equal(next.searchParams.get('transfer_select_all'), 'accept_return');

    // Reloading on Transfer In · Awaiting Approval auto-selects all returned transfers (even for Supervisor without ltoTransferModal).
    const returnPage = mountUnifiedTransfersPage(next.href, {
        includeCreateModal: false,
        includeTransferRows: false,
        includeReturnRows: true,
        defaultActionMode: 'accept_return',
        defaultActionLabel: 'Transmit',
        activeTransferType: 'in',
        activeStatus: 'awaiting-approval',
        canCreateTransfer: false,
        canAcceptReturn: true,
    });
    assert.equal(returnPage.returnBoxes.every(box => box.checked), true);
    assert.equal(returnPage.selectAll.checked, true);
    assert.equal(returnPage.label.textContent, 'Transmit');
    assert.equal(returnPage.count.textContent, ' (2)');
    assert.equal(returnPage.prepare.disabled, false);
    assert.equal(new URL(returnPage.location.href).searchParams.has('transfer_select_all'), false);

    returnPage.prepare.click();
    assert.equal(returnPage.submittedReturnBatches.length, 1);
    assert.deepEqual(Array.from(returnPage.submittedReturnBatches[0]), ['501', '502']);
});

test('select all on multiple Create Transfer brand groups prompts which group to select', () => {
    const page = mountUnifiedTransfersPage('https://glps.test/transfers?status=available', {
        includeReturnRows: false,
        defaultActionMode: 'create_transfer',
        defaultActionLabel: 'Create Transfer',
        activeStatus: 'available',
        hasAnyReturn: false,
    });

    page.toggle(page.selectAll, true);
    assert.equal(page.groupModal.hidden, false);
    const groupButtons = [...page.groupModal.querySelectorAll('[data-select-transfer-group-option]')];
    assert.equal(groupButtons.length, 2);

    groupButtons[1].click();
    assert.equal(page.groupModal.hidden, true);
    assert.equal(page.transferBoxes[0].checked, false);
    assert.equal(page.transferBoxes[1].checked, true);
    assert.equal(page.label.textContent, 'Create Transfer');
    assert.equal(page.count.textContent, ' (1)');
});

test('selecting incoming awaiting-approval rows enables Accept and opens section-transfer review modal', () => {
    const html = `<!doctype html><html><body>
        <button type="button" id="vehicleTransferPrepareBtn" data-transfer-prepare
            data-current-page="1"
            data-default-action-mode="accept_transfer"
            data-default-action-label="Accept"
            data-can-create-transfer="false"
            data-can-accept-return="false"
            data-has-any-return="false"
            data-can-accept-incoming="true"
            data-has-any-incoming="true"
            data-active-transfer-type="in"
            data-active-status="awaiting-approval"
            disabled>
            <span data-transfer-action-label>Accept</span><span data-transfer-selected-count></span>
        </button>
        <p data-transfer-selection-message hidden></p>
        <input type="checkbox" data-select-all-units>
        <table><tbody>
            <tr data-cs-no="CS-901" data-model="CITY" data-customer="ALICE">
                <td><input type="checkbox" name="incoming_transfer_ids[]" value="701"
                    data-incoming-accept-box data-transfer-id="701" data-cs-no="CS-901" data-customer="ALICE"
                    data-from-area="NCR" data-to-area="SOUTH LUZON"
                    data-modal-url="https://glps.test/lto/9?section=transfer&transfer_id=701&from=transfers&modal=1"
                    data-full-url="https://glps.test/lto/9?section=transfer&transfer_id=701&from=transfers#section-transfer"></td>
            </tr>
            <tr data-cs-no="CS-902" data-model="BR-V" data-customer="BOB">
                <td><input type="checkbox" name="incoming_transfer_ids[]" value="702"
                    data-incoming-accept-box data-transfer-id="702" data-cs-no="CS-902" data-customer="BOB"
                    data-from-area="NCR" data-to-area="SOUTH LUZON"
                    data-modal-url="https://glps.test/lto/10?section=transfer&transfer_id=702&from=transfers&modal=1"
                    data-full-url="https://glps.test/lto/10?section=transfer&transfer_id=702&from=transfers#section-transfer"></td>
            </tr>
        </tbody></table>
        <div id="transfer-incoming-accept-modal" data-transfer-accept-modal aria-hidden="true">
            <p data-transfer-accept-subtitle></p>
            <button type="button" data-transfer-accept-close>Close</button>
            <div data-transfer-accept-switcher hidden>
                <button type="button" data-transfer-accept-prev>Prev</button>
                <div data-transfer-accept-tabs></div>
                <span data-transfer-accept-counter></span>
                <button type="button" data-transfer-accept-next>Next</button>
            </div>
            <div data-transfer-accept-loading hidden>Loading…</div>
            <iframe data-transfer-accept-frame></iframe>
            <p data-transfer-accept-status></p>
            <a href="#" data-transfer-accept-full-link hidden>Open full page</a>
        </div>
    </body></html>`;
    const { document, Event } = parseHTML(html);
    [...document.querySelectorAll('input[type="checkbox"]')].forEach(box => { box.checked = false; });
    let reloaded = false;
    const messageListeners = [];
    const location = { href: 'https://glps.test/transfers?transfer_type=in&status=awaiting-approval', origin: 'https://glps.test', reload() { reloaded = true; } };
    vm.runInNewContext(script, {
        document,
        URL,
        window: {
            location,
            history: { replaceState(state, title, url) { location.href = String(url); } },
            addEventListener(type, cb) { if (type === 'message') messageListeners.push(cb); },
        },
    });

    const prepare = document.querySelector('[data-transfer-prepare]');
    const label = document.querySelector('[data-transfer-action-label]');
    const count = document.querySelector('[data-transfer-selected-count]');
    const incomingBoxes = [...document.querySelectorAll('[data-incoming-accept-box]')];
    const incomingModal = document.getElementById('transfer-incoming-accept-modal');
    const frame = incomingModal.querySelector('[data-transfer-accept-frame]');
    const tabs = incomingModal.querySelector('[data-transfer-accept-tabs]');
    const closeBtn = incomingModal.querySelector('[data-transfer-accept-close]');

    assert.equal(label.textContent, 'Accept');
    assert.equal(prepare.disabled, true);

    // Select both incoming rows -> enables Accept (2).
    incomingBoxes.forEach(box => {
        box.checked = true;
        box.dispatchEvent(new Event('change'));
    });
    assert.equal(prepare.disabled, false);
    assert.equal(label.textContent, 'Accept');
    assert.equal(count.textContent, ' (2)');
    assert.equal(prepare.getAttribute('aria-controls'), 'transfer-incoming-accept-modal');

    // Click Accept -> opens modal and loads first transfer's section-transfer modal URL.
    prepare.click();
    assert.equal(incomingModal.classList.contains('open'), true);
    assert.equal(frame.getAttribute('src'), 'https://glps.test/lto/9?section=transfer&transfer_id=701&from=transfers&modal=1');
    assert.equal(tabs.children.length, 2);

    // Accepting the first transfer via postMessage disables its box and auto-advances to the second transfer.
    messageListeners.forEach(cb => cb({
        origin: 'https://glps.test',
        data: { type: 'gls:transfer-updated', transferId: 701, decision: { transfer_id: 701, status: 'Accepted' } },
    }));
    assert.equal(incomingBoxes[0].disabled, true);
    assert.equal(frame.getAttribute('src'), 'https://glps.test/lto/10?section=transfer&transfer_id=702&from=transfers&modal=1');

    // Closing the modal after a decision reloads the table.
    closeBtn.click();
    assert.equal(incomingModal.classList.contains('open'), false);
    assert.equal(reloaded, true);
});

test('Whole Batch dropdown auto-selects batch siblings, opens modal in batch mode, and disables all accepted batch rows', () => {
    const html = `<!doctype html><html><body>
        <button type="button" id="vehicleTransferPrepareBtn" data-transfer-prepare
            data-current-page="1"
            data-default-action-mode="accept_transfer"
            data-default-action-label="Accept"
            data-can-create-transfer="false"
            data-can-accept-return="false"
            data-has-any-return="false"
            data-can-accept-incoming="true"
            data-has-any-incoming="true"
            data-active-transfer-type="in"
            data-active-status="awaiting-approval"
            disabled>
            <span data-transfer-action-label>Accept</span><span data-transfer-selected-count></span>
        </button>
        <select id="transferAcceptScopeSelect" data-transfer-accept-scope>
            <option value="individual">Individual</option>
            <option value="batch">Whole Batch</option>
        </select>
        <p data-transfer-selection-message hidden></p>
        <input type="checkbox" data-select-all-units>
        <table><tbody>
            <tr data-cs-no="CS-901" data-model="CITY" data-customer="ALICE">
                <td><input type="checkbox" name="incoming_transfer_ids[]" value="701"
                    data-incoming-accept-box data-transfer-id="701" data-cs-no="CS-901" data-customer="ALICE"
                    data-from-area="NCR" data-to-area="CEBU" data-series-code="HON CEB 12 001 26"
                    data-modal-url="https://glps.test/lto/9?section=transfer&transfer_id=701&from=transfers&modal=1"
                    data-full-url="https://glps.test/lto/9?section=transfer&transfer_id=701&from=transfers#section-transfer"></td>
            </tr>
            <tr data-cs-no="CS-902" data-model="BR-V" data-customer="BOB">
                <td><input type="checkbox" name="incoming_transfer_ids[]" value="702"
                    data-incoming-accept-box data-transfer-id="702" data-cs-no="CS-902" data-customer="BOB"
                    data-from-area="NCR" data-to-area="CEBU" data-series-code="HON CEB 12 001 26"
                    data-modal-url="https://glps.test/lto/10?section=transfer&transfer_id=702&from=transfers&modal=1"
                    data-full-url="https://glps.test/lto/10?section=transfer&transfer_id=702&from=transfers#section-transfer"></td>
            </tr>
        </tbody></table>
        <div id="transfer-incoming-accept-modal" data-transfer-accept-modal aria-hidden="true">
            <p data-transfer-accept-subtitle></p>
            <button type="button" data-transfer-accept-close>Close</button>
            <div data-transfer-accept-switcher hidden>
                <button type="button" data-transfer-accept-prev>Prev</button>
                <div data-transfer-accept-tabs></div>
                <span data-transfer-accept-counter></span>
                <button type="button" data-transfer-accept-next>Next</button>
            </div>
            <div data-transfer-accept-loading hidden>Loading…</div>
            <iframe data-transfer-accept-frame></iframe>
            <p data-transfer-accept-status></p>
            <a href="#" data-transfer-accept-full-link hidden>Open full page</a>
        </div>
    </body></html>`;
    const { document, Event } = parseHTML(html);
    [...document.querySelectorAll('input[type="checkbox"]')].forEach(box => { box.checked = false; });
    const messageListeners = [];
    const location = { href: 'https://glps.test/transfers?transfer_type=in&status=awaiting-approval', origin: 'https://glps.test', reload() {} };
    vm.runInNewContext(script, {
        document,
        URL,
        window: {
            location,
            history: { replaceState(state, title, url) { location.href = String(url); } },
            addEventListener(type, cb) { if (type === 'message') messageListeners.push(cb); },
        },
    });

    const prepare = document.querySelector('[data-transfer-prepare]');
    const scopeSelect = document.querySelector('[data-transfer-accept-scope]');
    const count = document.querySelector('[data-transfer-selected-count]');
    const incomingBoxes = [...document.querySelectorAll('[data-incoming-accept-box]')];
    const incomingModal = document.getElementById('transfer-incoming-accept-modal');
    const frame = incomingModal.querySelector('[data-transfer-accept-frame]');
    const subtitle = incomingModal.querySelector('[data-transfer-accept-subtitle]');

    // Switch dropdown to Whole Batch, then check only the first row -> sibling in same series auto-checks.
    scopeSelect.options[0].selected = false;
    scopeSelect.options[1].selected = true;
    scopeSelect.dispatchEvent(new Event('change'));
    incomingBoxes[0].checked = true;
    incomingBoxes[0].dispatchEvent(new Event('change'));

    assert.equal(incomingBoxes[1].checked, true);
    assert.equal(count.textContent, ' (2)');

    // Clicking Accept opens modal with accept_mode=batch & selected_transfer_ids=701,702.
    prepare.click();
    assert.equal(incomingModal.classList.contains('open'), true);
    const frameUrl = new URL(frame.getAttribute('src'));
    assert.equal(frameUrl.searchParams.get('accept_mode'), 'batch');
    assert.equal(frameUrl.searchParams.get('selected_transfer_ids'), '701,702');
    assert.match(subtitle.textContent, /Whole Batch \(2 vehicles\)/);

    // Receiving gls:transfer-updated with transferIds disables both batch rows.
    messageListeners.forEach(cb => cb({
        origin: 'https://glps.test',
        data: {
            type: 'gls:transfer-updated',
            transferId: 701,
            transferIds: [701, 702],
            decision: { transfer_id: 701, transfer_ids: [701, 702], status: 'Accepted', mode: 'batch' },
        },
    }));
    assert.equal(incomingBoxes[0].disabled, true);
    assert.equal(incomingBoxes[1].disabled, true);
});
