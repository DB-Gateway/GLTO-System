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
