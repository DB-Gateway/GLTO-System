import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const modeSource = readFileSync(new URL('../../public/js/rfp-preview-mode.js', import.meta.url), 'utf8');
const createSource = readFileSync(new URL('../../public/js/customer-transmittal-create.js', import.meta.url), 'utf8');

test('Step 1 keeps OR and CR Copy and routes each allowed combination of optional documents and priority', () => {
    const { document, Event } = parseHTML(`<html><body>
        <form id="rfpForm" data-transmittal-document-flow>
            <input type="hidden" name="type" value="cash">
            <fieldset data-transmittal-step-one-documents>
                <select name="step_destination" data-transmittal-step-destination>
                    <option value="dealer" selected>Dealer</option>
                    <option value="cnc">CNC</option>
                </select>
                <div data-transmittal-dealer-doc-options>
                    <input type="checkbox" data-transmittal-include-original-cr>
                    <input type="checkbox" data-transmittal-include-physical-plate>
                </div>
                <p data-transmittal-document-routing></p>
            </fieldset>
            <input type="checkbox" data-transmittal-create-unit value="1" data-has-original-cr="true" data-has-plate="true" data-has-outstanding="false">
            <input type="checkbox" data-transmittal-create-unit value="2" data-has-original-cr="true" data-has-plate="true" data-has-outstanding="true">
        </form>
        <div id="rfpLivePreview">
            <article class="transmittal-paper" data-customer-transmittal>
                <h1></h1>
                <span data-preview-doc="received_or">Yes</span>
                <span data-preview-doc="received_cr_photocopy">Yes</span>
                <span data-preview-doc="received_cr"></span>
                <span data-preview-doc="received_plate"></span>
            </article>
        </div>
    </body></html>`);
    const find = selector => document.querySelector(selector);
    const destSelect = find('[data-transmittal-step-destination]');
    const original = find('[data-transmittal-include-original-cr]');
    const plate = find('[data-transmittal-include-physical-plate]');
    const [paid, outstanding] = document.querySelectorAll('[data-transmittal-create-unit]');
    const change = (input, checked) => {
        input.checked = checked;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const chooseDest = value => {
        destSelect.querySelectorAll('option').forEach(option => {
            option.toggleAttribute('selected', option.value === value);
        });
        destSelect.dispatchEvent(new Event('change', { bubbles: true }));
    };
    paid.checked = true;
    vm.runInNewContext(createSource, { document });

    // Zero balance: always Dealer (CNC option hidden/disabled), 1-step when both Original CR + Plate checked
    assert.equal(destSelect.querySelector('option[value="cnc"]').disabled, true);
    assert.equal(find('h1').textContent, 'Transmittal OR + CR Copy - Dealer');
    change(original, true);
    assert.equal(find('h1').textContent, 'Transmittal OR + CR Copy + Original CR - Dealer');
    assert.equal(find('input[name="type"]').value, 'cash');
    assert.match(find('[data-transmittal-document-routing]').textContent, /2-step transmittal/);
    change(plate, true);
    assert.equal(find('h1').textContent, 'Transmittal OR + CR Copy + Original CR + Physical Plate - Dealer');
    assert.match(find('[data-transmittal-document-routing]').textContent, /1-step transmittal/);
    assert.equal(find('[data-preview-doc="received_cr"]').textContent, 'Yes');
    assert.equal(find('[data-preview-doc="received_or"]').textContent, 'Yes');
    assert.equal(find('[data-preview-doc="received_cr_photocopy"]').textContent, 'Yes');

    // Outstanding balance: Original CR disabled for Dealer and CNC is never allowed in Step 1 (CNC is always final).
    change(outstanding, true);
    change(paid, false);
    assert.equal(original.disabled, true);
    assert.equal(destSelect.querySelector('option[value="cnc"]').disabled, true);
    assert.equal(find('h1').textContent, 'Transmittal OR + CR Copy + Physical Plate - Dealer');
    assert.equal(find('[data-preview-doc="received_cr"]').textContent, 'No');
    assert.equal(find('[data-preview-doc="received_plate"]').textContent, 'Yes');
    assert.match(find('[data-transmittal-document-routing]').textContent, /2-step transmittal.*Step 2 \(final\) sends Original CR to CNC/);

    // Unchecking Physical Plate on outstanding balance yields 3-step: Dealer OR+CR -> Dealer Physical Plate -> CNC Original CR (final)
    change(plate, false);
    assert.equal(find('h1').textContent, 'Transmittal OR + CR Copy - Dealer');
    assert.match(find('[data-transmittal-document-routing]').textContent, /3-step transmittal.*Step 2 sends Physical Plate to Dealer.*Step 3 \(final\) sends Original CR to CNC/);
});

function setup() {
    const { document, Event, MutationObserver } = parseHTML(`<html><body>
        <div id="rfpPreviewPage" data-rfp-mode="preview">
            <strong id="rfpModeLabel" data-preview-label="Customer transmittal preview" data-edit-label="Editing transmittal details">Customer transmittal preview</strong>
            <button type="button" id="editRfpDetailsButton" aria-expanded="false">Edit details</button>
            <dd data-transmittal-summary-count>2 vehicles</dd>
            <dd data-transmittal-summary-prepared>LTO Staff</dd>
            <dd data-transmittal-summary-received>For signature upon release</dd>
            <form id="rfpForm">
                <input type="hidden" name="type" value="cash">
                <div id="rfpEditPanel" inert>
                    <select id="transmittalDestinationSelect">
                        <option value="cash" selected>Dealer</option>
                        <option value="financing">CNC</option>
                    </select>
                    <input type="text" id="preparedByInput" value="LTO Staff">
                    <input type="text" id="receivedByInput" value="">
                    <input type="checkbox" name="record_ids[]" value="10" data-transmittal-create-unit data-has-outstanding="true" checked>
                    <input type="checkbox" name="record_ids[]" value="11" data-transmittal-create-unit data-has-outstanding="true" checked>
                </div>
                <div data-transmittal-empty-warning hidden></div>
                <button type="submit" id="submitTransmittalButton">Submit Transmittal</button>
            </form>
            <div id="rfpLivePreview">
                <span data-transmittal-preview-count>2</span>
                <div data-transmittal-preview-prepared>LTO Staff</div>
                <div data-transmittal-preview-received></div>
                <table>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="10"><tr><td data-transmittal-row-number>1</td><td data-preview-original-cr-confirmed="true">No</td></tr></tbody>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="11"><tr><td data-transmittal-row-number>2</td><td data-preview-original-cr-confirmed="false">No</td></tr></tbody>
                </table>
            </div>
        </div>
    </body></html>`);

    const find = selector => document.querySelector(selector);
    const all = selector => [...document.querySelectorAll(selector)];
    all('input[type="checkbox"]').forEach(box => { box.checked = true; });

    vm.runInNewContext(modeSource, { document, Event, MutationObserver });
    vm.runInNewContext(createSource, { document, Event });

    return { document, Event, find, all };
}

test('starts in preview mode and toggles cleanly with Edit details button', () => {
    const { find } = setup();
    const page = find('#rfpPreviewPage');
    const toggle = find('#editRfpDetailsButton');

    assert.equal(page.dataset.rfpMode, 'preview');
    assert.equal(find('#rfpEditPanel').inert, true);

    toggle.click();
    assert.equal(page.dataset.rfpMode, 'edit');
    assert.equal(find('#rfpEditPanel').inert, false);
    assert.equal(find('#rfpModeLabel').textContent, 'Editing transmittal details');
    assert.equal(toggle.textContent, 'Review preview');

    toggle.click();
    assert.equal(page.dataset.rfpMode, 'preview');
    assert.equal(find('#rfpModeLabel').textContent, 'Customer transmittal preview');
});

test('preview reflects confirmed Original CR copies for both Dealer and CNC', () => {
    const { Event, find, all } = setup();
    const select = find('#transmittalDestinationSelect');
    const [dealer, cnc] = [...select.querySelectorAll('option')];
    const cells = all('[data-preview-original-cr-confirmed]');
    assert.deepEqual(cells.map(cell => cell.textContent), ['Yes', 'No']);

    dealer.removeAttribute('selected');
    cnc.setAttribute('selected', '');
    select.dispatchEvent(new Event('change', { bubbles: true }));
    assert.deepEqual(cells.map(cell => cell.textContent), ['Yes', 'No']);
});

test('editing names and unchecking vehicles updates live preview and disables submit at zero', () => {
    const { Event, find, all } = setup();

    const prepared = find('#preparedByInput');
    prepared.value = 'Ana Reyes';
    prepared.dispatchEvent(new Event('input', { bubbles: true }));

    const received = find('#receivedByInput');
    received.value = 'Mark Cruz';
    received.dispatchEvent(new Event('input', { bubbles: true }));

    assert.equal(find('[data-transmittal-summary-prepared]').textContent, 'Ana Reyes');
    assert.equal(find('[data-transmittal-preview-prepared]').textContent, 'Ana Reyes');
    assert.equal(find('[data-transmittal-summary-received]').textContent, 'Mark Cruz');
    assert.equal(find('[data-transmittal-preview-received]').textContent, 'Mark Cruz');

    const boxes = all('[data-transmittal-create-unit]');
    boxes[0].checked = false;
    boxes[0].dispatchEvent(new Event('change', { bubbles: true }));

    const groups = all('tbody.transmittal-vehicle-group');
    assert.equal(groups[0].hidden, true);
    assert.equal(groups[1].hidden, false);
    assert.equal(groups[1].querySelector('[data-transmittal-row-number]').textContent, '1');
    assert.equal(find('[data-transmittal-summary-count]').textContent, '1 vehicle');
    assert.equal(find('#submitTransmittalButton').disabled, false);

    boxes[1].checked = false;
    boxes[1].dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(find('#submitTransmittalButton').disabled, true);
    assert.equal(find('[data-transmittal-empty-warning]').hidden, false);
});

test('dynamically enforces Dealer-only, CNC-only, and partial dual-choice rules on create preview', () => {
    const { document, Event, MutationObserver } = parseHTML(`<html><body>
        <div id="rfpPreviewPage" data-rfp-mode="edit">
            <strong id="rfpModeLabel" data-preview-label="Preview" data-edit-label="Edit">Edit</strong>
            <button type="button" id="editRfpDetailsButton" aria-expanded="true">Review preview</button>
            <span class="rfp-mode-badge"></span>
            <dd data-transmittal-summary-header></dd>
            <dd data-transmittal-summary-type></dd>
            <form id="rfpForm">
                <input type="hidden" name="type" value="financing">
                <div id="rfpEditPanel">
                    <select id="transmittalDestinationSelect">
                        <option value="cash">Dealer</option>
                        <option value="financing" selected>CNC</option>
                    </select>
                    <p id="transmittalDestinationHint"></p>
                    <input type="text" id="transmittalHeaderDisplay" value="">
                    <input type="checkbox" name="record_ids[]" value="1" data-transmittal-create-unit data-has-plate="true" data-has-original-cr="true" data-has-outstanding="true" checked>
                    <input type="checkbox" name="record_ids[]" value="2" data-transmittal-create-unit data-has-plate="false" data-has-original-cr="true" data-has-outstanding="false" checked>
                </div>
                <button type="submit" id="submitTransmittalButton">Submit</button>
            </form>
            <div id="rfpLivePreview">
                <article class="transmittal-paper"><h1></h1><p class="transmittal-subtitle"></p></article>
                <table>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="1"><tr><td data-transmittal-row-number>1</td></tr></tbody>
                    <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="2"><tr><td data-transmittal-row-number>2</td></tr></tbody>
                </table>
            </div>
        </div>
    </body></html>`);

    [...document.querySelectorAll('input[type="checkbox"]')].forEach(b => { b.checked = true; });
    vm.runInNewContext(modeSource, { document, Event, MutationObserver });
    vm.runInNewContext(createSource, { document, Event });

    const select = document.querySelector('#transmittalDestinationSelect');
    const hint = document.querySelector('#transmittalDestinationHint');
    const boxes = [...document.querySelectorAll('[data-transmittal-create-unit]')];

    // Vehicle #2 has zero balance, so CNC is not available while #2 is checked -> restricted to Dealer
    assert.equal(select.value, 'cash');
    assert.equal(select.querySelector('option[value="financing"]').disabled, true);
    assert.match(hint.textContent, /restricted to Dealer/);

    // Uncheck #2 -> only outstanding-balance vehicle #1 remains -> both Dealer and CNC become available!
    boxes[1].checked = false;
    boxes[1].dispatchEvent(new Event('change', { bubbles: true }));
    const dealerOpt = select.querySelector('option[value="cash"]');
    const cncOpt = select.querySelector('option[value="financing"]');
    assert.ok(dealerOpt);
    assert.equal(dealerOpt.disabled, false);
    assert.equal(dealerOpt.hidden, false);
    assert.equal(cncOpt.disabled, false);
    assert.equal(cncOpt.hidden, false);
    assert.match(hint.textContent, /either Dealer or CNC/);
});

test('keeps all document columns visible and toggles Yes/No values on transmittal-paper between CNC and Dealer with balance', () => {
    const { document, Event, MutationObserver } = parseHTML(`<html><body>
        <div id="rfpPreviewPage" data-rfp-mode="edit">
            <strong id="rfpModeLabel" data-preview-label="Preview" data-edit-label="Edit">Edit</strong>
            <button type="button" id="editRfpDetailsButton" aria-expanded="true">Review preview</button>
            <form id="rfpForm">
                <input type="hidden" name="type" value="financing">
                <div id="rfpEditPanel">
                    <select id="transmittalDestinationSelect">
                        <option value="cash">Dealer</option>
                        <option value="financing" selected>CNC</option>
                    </select>
                    <span data-req-cnc>CR Original</span>
                    <span data-req-dealer hidden>OR · CR Copy · CR Original</span>
                    <input type="checkbox" name="record_ids[]" value="7" data-transmittal-create-unit data-has-plate="false" data-has-original-cr="true" data-has-outstanding="true" checked>
                </div>
                <button type="submit" id="submitTransmittalButton">Submit</button>
            </form>
            <div id="rfpLivePreview">
                <article class="transmittal-paper" data-customer-transmittal data-paper-type="financing">
                    <h1>Transmittal OR/CR - CNC</h1>
                    <p class="transmittal-subtitle"></p>
                    <table class="transmittal-vehicles">
                        <thead><tr>
                            <th>#</th>
                            <th>OR Available</th>
                            <th>CR Original Copy</th>
                            <th>CR Photocopy</th>
                            <th>Physical Plate</th>
                        </tr></thead>
                        <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="7">
                            <tr>
                                <td data-transmittal-row-number>1</td>
                                <td data-preview-doc="received_or" data-preview-dealer-value="Yes">No</td>
                                <td data-preview-doc="received_cr" data-preview-original-cr-confirmed="true" data-preview-has-outstanding="true">Yes</td>
                                <td data-preview-doc="received_cr_photocopy" data-preview-dealer-value="Yes">No</td>
                                <td data-preview-doc="received_plate" data-preview-dealer-value="No">No</td>
                            </tr>
                            <tr class="vehicle-extra"><td colspan="10"></td></tr>
                        </tbody>
                    </table>
                </article>
            </div>
        </div>
    </body></html>`);

    document.querySelector('[data-transmittal-create-unit]').checked = true;
    vm.runInNewContext(modeSource, { document, Event, MutationObserver });
    vm.runInNewContext(createSource, { document, Event });

    const select = document.querySelector('#transmittalDestinationSelect');
    const docCells = () => [...document.querySelectorAll('[data-preview-doc]')].map(td => td.textContent);
    const subtitle = document.querySelector('.transmittal-subtitle');

    // Initial CNC state keeps all 4 columns displayed with OR, CR Photocopy, and Physical Plate = "No"
    assert.deepEqual(docCells(), ['No', 'Yes', 'No', 'No']);
    assert.match(subtitle.textContent, /Original CR Copy only/);
    assert.equal(document.querySelector('[data-req-cnc]').hidden, false);
    assert.equal(document.querySelector('[data-req-dealer]').hidden, true);

    // Switching to Dealer (with outstanding balance) keeps CR Original column displayed as "No"
    select.querySelector('option[value="financing"]').removeAttribute('selected');
    select.querySelector('option[value="cash"]').setAttribute('selected', '');
    select.dispatchEvent(new Event('change', { bubbles: true }));

    assert.deepEqual(docCells(), ['Yes', 'No', 'Yes', 'No']);
    assert.match(subtitle.textContent, /Registration documents and physical plate availability/);
    assert.equal(document.querySelector('[data-req-cnc]').hidden, true);
    assert.equal(document.querySelector('[data-req-dealer]').hidden, false);
});
