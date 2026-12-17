import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const source = readFileSync(new URL('../../public/js/customer-transmittal-index.js', import.meta.url), 'utf8');
const loadingCss = readFileSync(new URL('../../public/css/site-loading.css', import.meta.url), 'utf8');

test('CNC can select all eligible vehicles and submit the action for the current Bank Transmittal status', async () => {
    for (const completed of [true, false]) {
        const { document, Event } = parseHTML(`<html><body>
            <div data-customer-transmittal-index data-transmittal-mode="units">
                <button type="button" data-bank-transmittal-batch-url="/customer-transmittals/bank-transmittal"
                    data-bank-transmittal-completed="${completed}"><span data-bank-transmittal-selected-count></span></button>
                <p data-transmittal-message hidden></p>
                <table><thead><tr><th><input data-bank-transmittal-select-all type="checkbox"></th></tr></thead><tbody>
                    <tr><td><input data-bank-transmittal-unit-box type="checkbox" value="1"></td></tr>
                    <tr><td><input data-bank-transmittal-unit-box type="checkbox" value="2"></td></tr>
                    <tr><td>3</td></tr>
                </tbody></table>
            </div>
        </body></html>`);
        const action = document.querySelector('[data-bank-transmittal-batch-url]');
        const selectAll = document.querySelector('[data-bank-transmittal-select-all]');
        const boxes = [...document.querySelectorAll('[data-bank-transmittal-unit-box]')];
        const submissions = [];
        let reloads = 0;

        vm.runInNewContext(source, {
            document,
            window: { GLSDialog: { confirm: async () => true }, location: { reload: () => { reloads++; } } },
            fetch: async (_url, options) => {
                submissions.push(JSON.parse(options.body));
                return { ok: true, json: async () => ({ completed }) };
            },
        });

        assert.equal(action.disabled, true);
        boxes[0].checked = true;
        boxes[0].dispatchEvent(new Event('change'));
        assert.equal(selectAll.indeterminate, true);
        assert.equal(action.disabled, false);
        selectAll.checked = true;
        selectAll.dispatchEvent(new Event('change'));
        assert.equal(action.querySelector('span').textContent, ' (2)');

        action.click();
        await new Promise(resolve => setImmediate(resolve));
        assert.deepEqual(submissions, [{ record_ids: ['1', '2'], completed, confirmed: true }]);
        assert.equal(reloads, 1);
    }
});

function setupForTransmittal() {
    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="for_transmittal">
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr data-row-kind="unit" data-record-id="1">
                    <td><input type="checkbox" value="1" data-transmittal-unit-box data-transmittal-type="cash" data-cs-no="CS-1" data-customer="Alice"></td>
                    <td>
                        <a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=1"
                           class="unified-icon-action unified-transmittal-action"
                           data-transmittal-prepare-action
                           data-record-id="1"
                           data-transmittal-type="cash"
                           data-preview-base-url="http://localhost/customer-transmittals/create">
                            <span data-transmittal-action-count></span>
                        </a>
                    </td>
                </tr>
                <tr data-row-kind="unit" data-record-id="2">
                    <td><input type="checkbox" value="2" data-transmittal-unit-box data-transmittal-type="cash" data-cs-no="CS-2" data-customer="Bob"></td>
                    <td>
                        <a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=2"
                           class="unified-icon-action unified-transmittal-action"
                           data-transmittal-prepare-action
                           data-record-id="2"
                           data-transmittal-type="cash"
                           data-preview-base-url="http://localhost/customer-transmittals/create">
                            <span data-transmittal-action-count></span>
                        </a>
                    </td>
                </tr>
                <tr data-row-kind="unit" data-record-id="3">
                    <td><input type="checkbox" value="3" data-transmittal-unit-box data-transmittal-type="financing" data-cs-no="CS-3" data-customer="Cara"></td>
                    <td>
                        <a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=3"
                           class="unified-icon-action unified-transmittal-action"
                           data-transmittal-prepare-action
                           data-record-id="3"
                           data-transmittal-type="financing"
                           data-preview-base-url="http://localhost/customer-transmittals/create">
                            <span data-transmittal-action-count></span>
                        </a>
                    </td>
                </tr>
            </tbody></table>
        </div>
    </body></html>`);

    const find = selector => document.querySelector(selector);
    const all = selector => [...document.querySelectorAll(selector)];
    all('input').forEach(input => { input.checked = false; });

    const alerts = [];
    vm.runInNewContext(source, {
        document, Event, URL,
        window: {
            location: { origin: 'http://localhost' },
            GLSDialog: { alert: (message, options) => alerts.push({ message, options }) },
        },
    });

    const toggle = (input, checked) => {
        input.checked = checked;
        input.dispatchEvent(new Event('change', { bubbles: true }));
    };

    return { document, find, all, toggle, alerts, boxes: all('[data-transmittal-unit-box]'), links: all('[data-transmittal-prepare-action]') };
}

function setupForms() {
    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="forms">
            <button type="button" class="unified-group-toggle-btn" data-toggle-transmittal-grouping aria-pressed="false"></button>
            <table id="unifiedProcessingTable">
                <thead><tr><th>#</th><th>Customer</th><th>CS No.</th></tr></thead>
                <tbody>
                    <tr data-row-kind="unit" data-record-id="11"
                        data-transmittal-id="100" data-transmittal-ref="CT-000100"
                        data-transmittal-header="TRANSMITTAL CR - DEALER" data-transmittal-type="cash"
                        data-transmittal-status="pending" data-transmittal-status-label="Pending Signed Scan"
                        data-transmittal-count="2" data-transmittal-meta="Prepared by Staff"
                        data-transmittal-show-url="/customer-transmittals/100"
                        data-transmittal-upload-url="/customer-transmittals/100#signedTransmittal"
                        data-transmittal-print-url="/customer-transmittals/100/print"
                        data-transmittal-preview-url="">
                        <td><span data-group-badge-cell hidden></span><span data-transmittal-flat-num>1</span></td>
                        <td>Alice</td>
                        <td>CS-11
                            <div data-transmittal-dropdown>
                                <button type="button" class="unified-icon-action unified-row-dropdown" data-transmittal-dropdown-toggle aria-expanded="false">Actions</button>
                                <div data-transmittal-menu hidden>
                                    <button type="button" disabled data-plate-transmittal-locked>Step 2 locked until dealer receipt is saved</button>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <tr data-row-kind="unit" data-record-id="12"
                        data-transmittal-id="100" data-transmittal-ref="CT-000100"
                        data-transmittal-header="TRANSMITTAL CR - DEALER" data-transmittal-type="cash"
                        data-transmittal-status="pending" data-transmittal-status-label="Pending Signed Scan"
                        data-transmittal-count="2" data-transmittal-meta="Prepared by Staff"
                        data-transmittal-show-url="/customer-transmittals/100"
                        data-transmittal-upload-url="/customer-transmittals/100#signedTransmittal"
                        data-transmittal-print-url="/customer-transmittals/100/print"
                        data-transmittal-preview-url="">
                        <td><span data-group-badge-cell hidden></span><span data-transmittal-flat-num>2</span></td>
                        <td>Bob</td>
                        <td>CS-12</td>
                    </tr>
                    <tr data-row-kind="unit" data-record-id="13"
                        data-transmittal-id="101" data-transmittal-ref="CT-000101"
                        data-transmittal-header="TRANSMITTAL CR - CNC" data-transmittal-type="financing"
                        data-transmittal-status="transmitted" data-transmittal-status-label="Transmitted"
                        data-transmittal-count="1" data-transmittal-meta="Prepared by Staff"
                        data-transmittal-show-url="/customer-transmittals/101"
                        data-transmittal-upload-url=""
                        data-transmittal-print-url="/customer-transmittals/101/print"
                        data-transmittal-preview-url="/customer-transmittals/101/preview">
                        <td><span data-group-badge-cell hidden></span><span data-transmittal-flat-num>3</span></td>
                        <td>Cara</td>
                        <td>CS-13</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </body></html>`);

    vm.runInNewContext(source, { document, Event, URL, window: { location: { origin: 'http://localhost' } } });

    return {
        document,
        Event,
        toggleBtn: document.querySelector('[data-toggle-transmittal-grouping]'),
        tbody: document.querySelector('#unifiedProcessingTable tbody'),
    };
}

test('syncs checked group record_ids into unified-icon-action links without separate preview button', () => {
    const { toggle, boxes, links } = setupForTransmittal();

    assert.equal(links[0].getAttribute('data-has-selection'), null);
    assert.equal(new URL(links[0].href).searchParams.getAll('record_ids[]').join(','), '1');

    toggle(boxes[0], true);
    toggle(boxes[1], true);

    assert.equal(links[0].hasAttribute('data-has-selection'), true);
    assert.equal(links[0].querySelector('[data-transmittal-action-count]').textContent, '2');
    assert.deepEqual(new URL(links[0].href).searchParams.getAll('record_ids[]'), ['1', '2']);
    assert.deepEqual(new URL(links[1].href).searchParams.getAll('record_ids[]'), ['1', '2']);
    assert.equal(links[2].classList.contains('is-selection-incompatible'), true);
    assert.deepEqual(new URL(links[2].href).searchParams.getAll('record_ids[]'), ['3']);
});

test('prevents mixing cash and financing checkboxes and opens a caution modal', () => {
    const { toggle, boxes, alerts } = setupForTransmittal();

    toggle(boxes[0], true);
    toggle(boxes[2], true);

    assert.equal(boxes[2].checked, false);
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].options.tone, 'warning');
    assert.match(alerts[0].message, /Cash and Financing vehicles require separate transmittal forms/);
});

test('follow-up plate selection keeps the original Dealer or CNC destination', () => {
    const { find, toggle, boxes, alerts } = setupForTransmittal();
    boxes.forEach(box => { box.dataset.transmittalType = 'physical_plate'; });
    boxes[0].dataset.transmittalDestination = 'cash';
    boxes[1].dataset.transmittalDestination = 'financing';
    boxes[2].dataset.transmittalDestination = 'cash';

    toggle(boxes[0], true);
    toggle(boxes[1], true);
    assert.equal(boxes[1].checked, false);
    assert.match(alerts.at(-1).message, /same original destination/);

    toggle(find('[data-transmittal-select-all]'), true);
    assert.equal(boxes[0].checked, true);
    assert.equal(boxes[1].checked, false);
    assert.equal(boxes[2].checked, true);
});

test('select-all chooses only matching payment type vehicles', () => {
    const { find, toggle, boxes, links } = setupForTransmittal();
    const selectAll = find('[data-transmittal-select-all]');

    toggle(selectAll, true);
    assert.equal(boxes[0].checked, true);
    assert.equal(boxes[1].checked, true);
    assert.equal(boxes[2].checked, false);
    assert.deepEqual(new URL(links[0].href).searchParams.getAll('record_ids[]'), ['1', '2']);
});

test('toggles Transmittal Forms grouped view and collapsible groups cleanly', () => {
    const { toggleBtn, tbody, Event } = setupForms();

    assert.equal(tbody.querySelectorAll('.unified-request-group-row').length, 0);
    assert.equal(toggleBtn.getAttribute('aria-pressed'), 'false');

    toggleBtn.click();

    assert.equal(toggleBtn.getAttribute('aria-pressed'), 'true');
    assert.equal(toggleBtn.classList.contains('is-active'), true);
    const groupRows = [...tbody.querySelectorAll('.unified-request-group-row')];
    assert.equal(groupRows.length, 2);
    assert.match(groupRows[0].textContent, /CT-000100/);
    assert.match(groupRows[1].textContent, /CT-000101/);

    const firstMemberRows = [...tbody.querySelectorAll('tr[data-row-kind="unit"][data-transmittal-id="100"]')];
    assert.equal(firstMemberRows.every(row => row.classList.contains('unified-row-in-group')), true);
    assert.equal(firstMemberRows[0].querySelector('[data-group-badge-cell]').textContent, '#1');
    assert.equal(firstMemberRows[1].querySelector('[data-group-badge-cell]').textContent, '#2');

    // Collapsing a group header hides only its member rows
    groupRows[0].querySelector('.unified-group-header-cell').dispatchEvent(new Event('click', { bubbles: true }));
    assert.equal(firstMemberRows.every(row => row.hidden), true);

    // Toggling off restores ungrouped horizontal rows
    toggleBtn.click();
    assert.equal(toggleBtn.getAttribute('aria-pressed'), 'false');
    assert.equal(tbody.querySelectorAll('.unified-request-group-row').length, 0);
    assert.equal(tbody.querySelectorAll('tr[data-row-kind="unit"]').length, 3);
    assert.equal([...tbody.querySelectorAll('tr[data-row-kind="unit"]')].every(row => !row.hidden), true);
});

test('forms dropdown opens and closes and still works after grouping rows', () => {
    const { document, toggleBtn, Event } = setupForms();
    const dropdown = document.querySelector('[data-transmittal-dropdown-toggle]');
    const menu = document.querySelector('[data-transmittal-menu]');

    dropdown.click();
    assert.equal(dropdown.getAttribute('aria-expanded'), 'true');
    assert.equal(menu.hidden, false);
    assert.equal(menu.querySelector('[data-plate-transmittal-locked]').hasAttribute('disabled'), true);
    dropdown.click();
    assert.equal(menu.hidden, true);

    toggleBtn.click();
    dropdown.click();
    assert.equal(menu.hidden, false);
    const escape = new Event('keydown', { bubbles: true });
    escape.key = 'Escape';
    document.dispatchEvent(escape);
    assert.equal(menu.hidden, true);
    assert.equal(dropdown.getAttribute('aria-expanded'), 'false');
});

test('site-loading keeps .unified-icon-action fixed inside container without moving button', () => {
    assert.match(loadingCss, /\.unified-icon-action\[data-gls-loading="true"\][^}]*width:26px;height:23px;padding:0/);
    assert.match(loadingCss, /\.unified-icon-action\[data-gls-loading="true"\]::before[^}]*position:absolute;inset:0;margin:auto/);
    assert.match(loadingCss, /\.unified-icon-action\[data-gls-loading="true"\]>\*[^}]*opacity:0;visibility:hidden/);
});

test('allows grouping physical_plate vehicles separately from cash and financing vehicles', () => {
    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="for_transmittal">
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr data-row-kind="unit" data-record-id="1">
                    <td><input type="checkbox" value="1" data-transmittal-unit-box data-transmittal-type="physical_plate" data-cs-no="CS-P1" data-customer="Alice"></td>
                    <td><a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=1" data-transmittal-prepare-action data-record-id="1" data-transmittal-type="physical_plate" data-preview-base-url="http://localhost/customer-transmittals/create"><span data-transmittal-action-count></span></a></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="2">
                    <td><input type="checkbox" value="2" data-transmittal-unit-box data-transmittal-type="physical_plate" data-cs-no="CS-P2" data-customer="Bob"></td>
                    <td><a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=2" data-transmittal-prepare-action data-record-id="2" data-transmittal-type="physical_plate" data-preview-base-url="http://localhost/customer-transmittals/create"><span data-transmittal-action-count></span></a></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="3">
                    <td><input type="checkbox" value="3" data-transmittal-unit-box data-transmittal-type="cash" data-cs-no="CS-C1" data-customer="Cara"></td>
                    <td><a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=3" data-transmittal-prepare-action data-record-id="3" data-transmittal-type="cash" data-preview-base-url="http://localhost/customer-transmittals/create"><span data-transmittal-action-count></span></a></td>
                </tr>
            </tbody></table>
        </div>
    </body></html>`);
    [...document.querySelectorAll('input')].forEach(input => { input.checked = false; });
    const alerts = [];
    vm.runInNewContext(source, {
        document, Event, URL,
        window: {
            location: { origin: 'http://localhost' },
            GLSDialog: { alert: (message, options) => alerts.push({ message, options }) },
        },
    });

    const boxes = [...document.querySelectorAll('[data-transmittal-unit-box]')];
    const links = [...document.querySelectorAll('[data-transmittal-prepare-action]')];

    boxes[0].checked = true;
    boxes[0].dispatchEvent(new Event('change', { bubbles: true }));
    boxes[1].checked = true;
    boxes[1].dispatchEvent(new Event('change', { bubbles: true }));

    assert.deepEqual(new URL(links[0].href).searchParams.getAll('record_ids[]'), ['1', '2']);
    assert.match(links[0].title, /Preview Physical Plate Transmittal for 2 selected vehicles/);
    assert.equal(links[2].classList.contains('is-selection-incompatible'), true);

    boxes[2].checked = true;
    boxes[2].dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(boxes[2].checked, false);
    assert.deepEqual(new URL(links[0].href).searchParams.getAll('record_ids[]'), ['1', '2']);
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].options.tone, 'warning');
    assert.match(alerts[0].message, /TRANSMITTAL - Physical Plate/);
});

test('grouped Transmittal Forms renders Partial badge only for partial transmittals', () => {
    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="forms">
            <button type="button" class="unified-group-toggle-btn" data-toggle-transmittal-grouping aria-pressed="false"></button>
            <table id="unifiedProcessingTable">
                <thead><tr><th>#</th><th>Customer</th></tr></thead>
                <tbody>
                    <tr data-row-kind="unit" data-record-id="21"
                        data-transmittal-id="200" data-transmittal-ref="CT-000200"
                        data-transmittal-header="TRANSMITTAL CR - DEALER" data-transmittal-type="cash"
                        data-transmittal-partial="true"
                        data-transmittal-status="transmitted" data-transmittal-status-label="Transmitted"
                        data-transmittal-count="1" data-transmittal-meta="Prepared by Staff"
                        data-transmittal-show-url="/customer-transmittals/200"
                        data-transmittal-upload-url=""
                        data-transmittal-print-url="/customer-transmittals/200/print"
                        data-transmittal-preview-url="/customer-transmittals/200/preview">
                        <td><span data-group-badge-cell hidden></span><span data-transmittal-flat-num>1</span></td>
                        <td>Partial Unit</td>
                    </tr>
                    <tr data-row-kind="unit" data-record-id="21"
                        data-transmittal-id="201" data-transmittal-ref="CT-000201"
                        data-transmittal-header="TRANSMITTAL - Physical Plate" data-transmittal-type="physical_plate"
                        data-transmittal-partial="false"
                        data-transmittal-status="transmitted" data-transmittal-status-label="Transmitted"
                        data-transmittal-count="1" data-transmittal-meta="Prepared by Staff"
                        data-transmittal-show-url="/customer-transmittals/201"
                        data-transmittal-upload-url=""
                        data-transmittal-print-url="/customer-transmittals/201/print"
                        data-transmittal-preview-url="/customer-transmittals/201/preview">
                        <td><span data-group-badge-cell hidden></span><span data-transmittal-flat-num>2</span></td>
                        <td>Plate Unit</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </body></html>`);
    vm.runInNewContext(source, { document, Event, URL, window: { location: { origin: 'http://localhost' } } });

    document.querySelector('[data-toggle-transmittal-grouping]').click();
    const groups = [...document.querySelectorAll('.unified-request-group-row')];
    assert.equal(groups.length, 2);
    assert.equal(groups[0].querySelector('[data-partial-badge]')?.textContent, 'Partial');
    assert.equal(groups[1].querySelector('[data-partial-badge]'), null);
    assert.match(groups[1].textContent, /TRANSMITTAL - Physical Plate/);
});

test('dropdown action provides CNC and Dealer choices when outstanding balance exists and syncs selection batch', () => {
    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="for_transmittal">
            <p data-transmittal-message hidden></p>
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr data-row-kind="unit" data-record-id="9">
                    <td><input type="checkbox" value="9" data-transmittal-unit-box data-transmittal-type="financing" data-cs-no="CS-9" data-has-outstanding="true" data-outstanding-balance="50000"></td>
                    <td>
                        <div class="unified-transmittal-dropdown" data-transmittal-dropdown>
                            <button type="button"
                                    class="unified-icon-action unified-transmittal-action"
                                    data-transmittal-prepare-action
                                    data-transmittal-dropdown-toggle
                                    data-record-id="9"
                                    data-transmittal-type="financing"
                                    data-has-outstanding="true"
                                    data-preview-base-url="http://localhost/customer-transmittals/create"
                                    aria-expanded="false">
                                <span data-transmittal-action-count></span>
                            </button>
                            <div class="unified-transmittal-menu" data-transmittal-menu hidden>
                                <a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=9&type=cash"
                                   data-transmittal-menu-option="dealer"
                                   data-type="cash">Dealer</a>
                                <a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=9&type=financing"
                                   data-transmittal-menu-option="cnc"
                                   data-type="financing">CNC</a>
                            </div>
                        </div>
                    </td>
                </tr>
                <tr data-row-kind="unit" data-record-id="10">
                    <td><input type="checkbox" value="10" data-transmittal-unit-box data-transmittal-type="cash" data-cs-no="CS-10" data-has-outstanding="false" data-outstanding-balance="0"></td>
                    <td>
                        <div class="unified-transmittal-dropdown" data-transmittal-dropdown>
                            <button type="button"
                                    class="unified-icon-action unified-transmittal-action"
                                    data-transmittal-prepare-action
                                    data-transmittal-dropdown-toggle
                                    data-record-id="10"
                                    data-transmittal-type="cash"
                                    data-has-outstanding="false"
                                    data-preview-base-url="http://localhost/customer-transmittals/create"
                                    aria-expanded="false">
                                <span data-transmittal-action-count></span>
                            </button>
                            <div class="unified-transmittal-menu" data-transmittal-menu hidden>
                                <a href="http://localhost/customer-transmittals/create?record_ids%5B0%5D=10&type=cash"
                                   data-transmittal-menu-option="dealer"
                                   data-type="cash">Dealer</a>
                            </div>
                        </div>
                    </td>
                </tr>
            </tbody></table>
        </div>
    </body></html>`);

    vm.runInNewContext(source, { document, Event, URL, window: { location: { origin: 'http://localhost' } } });

    const toggle9 = document.querySelector('[data-record-id="9"] [data-transmittal-dropdown-toggle]');
    const menu9 = document.querySelector('[data-record-id="9"] [data-transmittal-menu]');
    assert.equal(menu9.hidden, true);
    assert.equal(toggle9.getAttribute('aria-expanded'), 'false');

    // Click toggle to open
    toggle9.click();
    assert.equal(menu9.hidden, false);
    assert.equal(toggle9.getAttribute('aria-expanded'), 'true');

    // Check menu options for row 9 (has outstanding)
    const dealer9 = menu9.querySelector('[data-transmittal-menu-option="dealer"]');
    const cnc9 = menu9.querySelector('[data-transmittal-menu-option="cnc"]');
    assert.ok(dealer9);
    assert.ok(cnc9);
    assert.equal(dealer9.href, 'http://localhost/customer-transmittals/create?record_ids%5B%5D=9&type=cash');
    assert.equal(cnc9.href, 'http://localhost/customer-transmittals/create?record_ids%5B%5D=9&type=financing');

    // Row 10 has NO outstanding balance, only Dealer
    const menu10 = document.querySelector('[data-record-id="10"] [data-transmittal-menu]');
    const dealer10 = menu10.querySelector('[data-transmittal-menu-option="dealer"]');
    const cnc10 = menu10.querySelector('[data-transmittal-menu-option="cnc"]');
    assert.ok(dealer10);
    assert.equal(cnc10, null);

    // Click outside closes menu
    document.dispatchEvent(new Event('click'));
    assert.equal(menu9.hidden, true);
    assert.equal(toggle9.getAttribute('aria-expanded'), 'false');
});

test('group controls enforce Dealer-only, CNC-only, and partial dual-choice rules and react to live document toggles', () => {
    const alerts = [];
    const { document, Event, CustomEvent } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units">
            <div data-transmittal-group-controls data-preview-base-url="http://localhost/customer-transmittals/create">
                <select data-transmittal-group-destination>
                    <option value="cash" selected>Dealer</option>
                    <option value="financing">CNC</option>
                </select>
                <a role="link" data-transmittal-group-prepare aria-disabled="true">
                    <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                    <span data-transmittal-selected-count></span>
                </a>
            </div>
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr data-row-kind="unit" data-record-id="1">
                    <td><input type="checkbox" value="1" data-transmittal-unit-box data-transmittal-type="cash" data-has-outstanding="false" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-COMP-ZERO"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="2">
                    <td><input type="checkbox" value="2" data-transmittal-unit-box data-transmittal-type="financing" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-COMP-BAL"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="3">
                    <td><input type="checkbox" value="3" data-transmittal-unit-box data-transmittal-type="cash" data-has-outstanding="false" data-has-original-cr="true" data-has-physical-plate="false" data-cs-no="CS-NO-PLATE"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="4">
                    <td><input type="checkbox" value="4" data-transmittal-unit-box data-transmittal-type="financing" data-has-outstanding="true" data-has-original-cr="false" data-has-physical-plate="true" data-cs-no="CS-NO-ORIGCR"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="5">
                    <td><input type="checkbox" value="5" data-transmittal-unit-box data-transmittal-type="cash" data-has-outstanding="false" data-has-original-cr="false" data-has-physical-plate="false" data-cs-no="CS-NO-BOTH"></td>
                </tr>
            </tbody></table>
            <button type="button" data-document-notice="The original CR is confirmed." data-document-available="true">CR Original</button>
        </div>
    </body></html>`);

    [...document.querySelectorAll('input')].forEach(i => { i.checked = false; });
    vm.runInNewContext(source, {
        document,
        Event,
        URL,
        window: {
            location: { origin: 'http://localhost' },
            addEventListener() {},
            GLSDialog: { alert: (msg, opts) => { alerts.push({ msg, opts }); } },
        },
    });

    const root = document.querySelector('[data-customer-transmittal-index]');
    const boxes = [...document.querySelectorAll('[data-transmittal-unit-box]')];
    const dest = document.querySelector('[data-transmittal-group-destination]');
    const prepare = document.querySelector('[data-transmittal-group-prepare]');

    const toggle = (box, checked) => {
        box.checked = checked;
        box.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const chooseDestination = type => {
        for (const option of dest.querySelectorAll('option')) {
            option.toggleAttribute('selected', option.value === type);
        }
        dest.dispatchEvent(new Event('change', { bubbles: true }));
    };

    // Choosing CNC for a Dealer-only vehicle opens the caution and removes the preview link.
    toggle(boxes[0], true);
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');
    chooseDestination('financing');
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].opts.tone, 'warning');
    assert.match(alerts[0].msg, /Dealer only.*Choose Dealer to proceed/);
    assert.equal(dest.value, 'financing');
    assert.equal(prepare.getAttribute('aria-disabled'), 'true');
    assert.equal(prepare.hasAttribute('href'), false);

    chooseDestination('cash');
    assert.equal(prepare.getAttribute('aria-disabled'), 'false');
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');
    toggle(boxes[0], false);

    // An outstanding-balance Step 1 vehicle goes to Dealer first; choosing CNC warns that CNC is always the final step.
    toggle(boxes[1], true);
    assert.equal(dest.value, 'cash');
    assert.equal(prepare.getAttribute('aria-disabled'), 'false');
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');
    chooseDestination('financing');
    assert.equal(prepare.getAttribute('aria-disabled'), 'true');
    assert.match(alerts.at(-1).msg, /CNC is always the final step/i);
    toggle(boxes[1], false);
    chooseDestination('cash');

    // Confirming Original CR updates dataset; Step 1 still goes to Dealer first while CNC stays final.
    toggle(boxes[3], true);
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');
    root.dispatchEvent(new CustomEvent('gls:original-cr-updated', {
        bubbles: true,
        detail: { recordId: '4', hasOriginalCr: true },
    }));
    assert.equal(boxes[3].dataset.hasOriginalCr, 'true');
    assert.equal(dest.value, 'cash');
    assert.equal(prepare.getAttribute('aria-disabled'), 'false');
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');
    chooseDestination('financing');
    assert.equal(prepare.getAttribute('aria-disabled'), 'true');
    assert.match(alerts.at(-1).msg, /CNC is always the final step/i);

    // Document notice button opens GLSDialog alert
    document.querySelector('[data-document-notice]').click();
    assert.equal(alerts.at(-1).msg, 'The original CR is confirmed.');
    assert.equal(alerts.at(-1).opts.title, 'CR Original');
});

test('group controls support 1-step, 2-step, and 3-step follow-up grouping and enforce balance/step rules', () => {
    const alerts = [];
    const esc = obj => JSON.stringify(obj).replaceAll('"', '&quot;');
    const cncStep2OrigCr = esc({
        original_cr: { type: 'original_cr', step: 2, destination: 'cnc', documents: ['original_cr'], label: 'Original CR' },
    });
    const dealerStep2OrigCr = esc({
        original_cr: { type: 'original_cr', step: 2, destination: 'dealer', documents: ['original_cr'], label: 'Original CR' },
    });
    const dualStep2 = esc({
        physical_plate: { type: 'physical_plate', step: 2, destination: 'dealer', documents: ['physical_plate'], label: 'Physical Plate' },
        original_cr: { type: 'original_cr', step: 2, destination: 'cnc', documents: ['original_cr'], label: 'Original CR' },
    });
    const dealerStep3Plate = esc({
        physical_plate: { type: 'physical_plate', step: 3, destination: 'dealer', documents: ['physical_plate'], label: 'Physical Plate' },
    });

    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units">
            <div data-transmittal-group-controls data-preview-base-url="http://localhost/customer-transmittals/create?configure=1">
                <select data-transmittal-group-destination>
                    <option value="cash" selected>Dealer</option>
                    <option value="financing">CNC</option>
                </select>
                <a role="link" data-transmittal-group-prepare aria-disabled="true">
                    <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                    <span data-transmittal-selected-count></span>
                </a>
            </div>
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr data-row-kind="unit" data-record-id="1">
                    <td><input type="checkbox" value="1" data-transmittal-unit-box data-transmittal-stage="initial" data-transmittal-type="cash" data-has-outstanding="false" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-INIT-0"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="2">
                    <td><input type="checkbox" value="2" data-transmittal-unit-box data-transmittal-stage="initial" data-transmittal-type="financing" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-INIT-BAL"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="3">
                    <td><input type="checkbox" value="3" data-transmittal-unit-box data-transmittal-stage="follow_up" data-transmittal-type="original_cr" data-transmittal-destination="cnc" data-ready-follow-ups="${cncStep2OrigCr}" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-F2-CNC-1"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="4">
                    <td><input type="checkbox" value="4" data-transmittal-unit-box data-transmittal-stage="follow_up" data-transmittal-type="original_cr" data-transmittal-destination="cnc" data-ready-follow-ups="${cncStep2OrigCr}" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-F2-CNC-2"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="5">
                    <td><input type="checkbox" value="5" data-transmittal-unit-box data-transmittal-stage="follow_up" data-transmittal-type="original_cr" data-transmittal-destination="dealer" data-ready-follow-ups="${dealerStep2OrigCr}" data-has-outstanding="false" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-F2-DLR"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="6">
                    <td><input type="checkbox" value="6" data-transmittal-unit-box data-transmittal-stage="follow_up" data-transmittal-type="follow_up_dual" data-transmittal-destination="dual" data-ready-follow-ups="${dualStep2}" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-F2-DUAL"></td>
                </tr>
                <tr data-row-kind="unit" data-record-id="7">
                    <td><input type="checkbox" value="7" data-transmittal-unit-box data-transmittal-stage="follow_up" data-transmittal-type="physical_plate" data-transmittal-destination="dealer" data-ready-follow-ups="${dealerStep3Plate}" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-F3-PLT"></td>
                </tr>
            </tbody></table>
        </div>
    </body></html>`);

    [...document.querySelectorAll('input')].forEach(i => { i.checked = false; });
    vm.runInNewContext(source, {
        document,
        Event,
        URL,
        window: {
            location: { origin: 'http://localhost' },
            addEventListener() {},
            GLSDialog: { alert: (msg, opts) => { alerts.push({ msg, opts }); } },
        },
    });

    const boxes = [...document.querySelectorAll('[data-transmittal-unit-box]')];
    const dest = document.querySelector('[data-transmittal-group-destination]');
    const prepare = document.querySelector('[data-transmittal-group-prepare]');
    const prepareLabel = document.querySelector('[data-transmittal-group-prepare-label]');
    const countLabel = document.querySelector('[data-transmittal-selected-count]');

    const toggle = (box, checked) => {
        box.checked = checked;
        box.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const chooseDestination = value => {
        for (const option of dest.querySelectorAll('option')) {
            option.selected = option.value === value;
            option.toggleAttribute('selected', option.value === value);
        }
        dest.dispatchEvent(new Event('change', { bubbles: true }));
    };

    // 1. Mixing Step 1 no-outstanding and Step 1 with-outstanding is rejected.
    toggle(boxes[0], true);
    toggle(boxes[1], true);
    assert.equal(boxes[1].checked, false);
    assert.match(alerts.at(-1).msg, /no outstanding balance.*outstanding balance/i);

    // 2. Mixing Step 1 initial with Step 2 follow-up is rejected.
    toggle(boxes[2], true);
    assert.equal(boxes[2].checked, false);
    assert.match(alerts.at(-1).msg, /Initial Step 1.*follow-up/i);
    toggle(boxes[0], false);

    // 3. Grouping two matching Step 2 Original CR (CNC) vehicles updates label, locks destination to CNC, and builds grouped URL.
    toggle(boxes[2], true);
    toggle(boxes[3], true);
    assert.equal(dest.disabled, true);
    assert.equal(dest.value, 'financing');
    assert.equal(prepareLabel.textContent, 'Create Original CR');
    assert.equal(countLabel.textContent, '(2)');
    assert.deepEqual(new URL(prepare.href).searchParams.getAll('record_ids[]'), ['3', '4']);
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'original_cr');

    // 4. Mixing Step 2 Original CR (CNC, outstanding) with Step 2 Original CR (Dealer, zero balance) is rejected with CNC/Dealer restriction (not mixedFollowUpWarning).
    toggle(boxes[4], true);
    assert.equal(boxes[4].checked, false);
    assert.match(alerts.at(-1).msg, /Dealer-only vehicles.*CNC-only vehicles/i);
    assert.doesNotMatch(alerts.at(-1).msg, /different follow-up destinations/i);

    // 5. Grouping dual-choice Step 2 vehicle with Step 2 Original CR (CNC) works and targets CNC original_cr.
    toggle(boxes[5], true);
    assert.equal(boxes[5].checked, true);
    assert.equal(countLabel.textContent, '(3)');
    assert.deepEqual(new URL(prepare.href).searchParams.getAll('record_ids[]'), ['3', '4', '6']);
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'original_cr');

    // 6. Dual-choice Step 2 alone unlocks Dealer/CNC priority switch and changes target type accordingly.
    toggle(boxes[2], false);
    toggle(boxes[3], false);
    assert.equal(dest.disabled, false);
    chooseDestination('cash');
    assert.equal(prepareLabel.textContent, 'Create Physical Plate');
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'physical_plate');
    chooseDestination('financing');
    assert.equal(prepareLabel.textContent, 'Create Original CR');
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'original_cr');

    // 7. Mixing Step 2 Dealer Physical Plate with Step 3 Dealer Physical Plate or Dealer Original CR works as one Dealer group.
    chooseDestination('cash');
    toggle(boxes[6], true);
    assert.equal(boxes[6].checked, true);
    toggle(boxes[4], true);
    assert.equal(boxes[4].checked, true);
    assert.equal(countLabel.textContent, '(3)');
    assert.deepEqual(new URL(prepare.href).searchParams.getAll('record_ids[]'), ['5', '6', '7']);
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');
});

test('auto-filter destination adjusts to checked transmittal type and persists checked rows across filters', () => {
    const storageMap = new Map();
    const sessionStorage = {
        getItem: key => (storageMap.has(key) ? storageMap.get(key) : null),
        setItem: (key, val) => { storageMap.set(key, String(val)); },
        removeItem: key => { storageMap.delete(key); },
    };

    const esc = obj => JSON.stringify(obj).replaceAll('"', '&quot;');
    const cncStep2OrigCr = esc({
        original_cr: { type: 'original_cr', step: 2, destination: 'cnc', documents: ['original_cr'], label: 'Original CR' },
    });

    function mountPage({ url, selectedDest = '', rowsHtml }) {
        const alerts = [];
        const location = { origin: 'http://localhost', href: url };
        const { document, Event } = parseHTML(`<html><body>
            <div data-customer-transmittal-index data-transmittal-mode="units" data-user-id="42">
                <div data-transmittal-group-controls data-preview-base-url="http://localhost/customer-transmittals/create?configure=1">
                    <select id="transmittalGroupDestination" data-transmittal-group-destination data-auto-filter="true">
                        <option value="" ${selectedDest === '' ? 'selected' : ''}>All</option>
                        <option value="cash" ${selectedDest === 'cash' ? 'selected' : ''}>Dealer</option>
                        <option value="financing" ${selectedDest === 'financing' ? 'selected' : ''}>CNC</option>
                    </select>
                    <a role="link" data-transmittal-group-prepare aria-disabled="true">
                        <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                        <span data-transmittal-selected-count></span>
                    </a>
                </div>
                <input type="checkbox" data-transmittal-select-all>
                <table id="unifiedProcessingTable"><tbody>${rowsHtml}</tbody></table>
            </div>
        </body></html>`);
        [...document.querySelectorAll('input')].forEach(i => { i.checked = false; });

        vm.runInNewContext(source, {
            document,
            Event,
            URL,
            window: {
                location,
                sessionStorage,
                addEventListener() {},
                GLSDialog: { alert: (msg, opts) => { alerts.push({ msg, opts }); } },
            },
        });

        const toggle = (box, checked) => {
            box.checked = checked;
            box.dispatchEvent(new Event('change', { bubbles: true }));
        };

        return {
            document,
            Event,
            alerts,
            location,
            toggle,
            dest: document.querySelector('[data-transmittal-group-destination]'),
            prepare: document.querySelector('[data-transmittal-group-prepare]'),
            prepareLabel: document.querySelector('[data-transmittal-group-prepare-label]'),
            countLabel: document.querySelector('[data-transmittal-selected-count]'),
            boxes: [...document.querySelectorAll('[data-transmittal-unit-box]')],
        };
    }

    const dealerRow1 = `<tr data-row-kind="unit" data-record-id="101">
        <td><input type="checkbox" value="101" data-transmittal-unit-box data-transmittal-stage="initial" data-transmittal-type="cash" data-has-outstanding="false" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-D1"></td>
    </tr>`;
    const dealerRow2 = `<tr data-row-kind="unit" data-record-id="102">
        <td><input type="checkbox" value="102" data-transmittal-unit-box data-transmittal-stage="initial" data-transmittal-type="cash" data-has-outstanding="false" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-D2"></td>
    </tr>`;
    const dealerRowBal = `<tr data-row-kind="unit" data-record-id="103">
        <td><input type="checkbox" value="103" data-transmittal-unit-box data-transmittal-stage="initial" data-transmittal-type="financing" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-DBAL"></td>
    </tr>`;
    const cncRow = `<tr data-row-kind="unit" data-record-id="201">
        <td><input type="checkbox" value="201" data-transmittal-unit-box data-transmittal-stage="follow_up" data-transmittal-type="original_cr" data-transmittal-destination="cnc" data-ready-follow-ups="${cncStep2OrigCr}" data-has-outstanding="true" data-has-original-cr="true" data-has-physical-plate="true" data-cs-no="CS-CNC1"></td>
    </tr>`;

    // 1. On All, checking a Dealer row adjusts #transmittalGroupDestination to Dealer and navigates to ?type=cash while persisting row 101.
    const page1 = mountPage({
        url: 'http://localhost/customer-transmittals',
        selectedDest: '',
        rowsHtml: dealerRow1 + dealerRow2 + cncRow,
    });
    page1.toggle(page1.boxes[0], true);
    assert.equal(page1.dest.value, 'cash');
    assert.equal(page1.location.href, 'http://localhost/customer-transmittals?type=cash');

    // 2. Reloaded Dealer page restores checked row 101 without resetting and enables Proceed Transmittal.
    const page2 = mountPage({
        url: 'http://localhost/customer-transmittals?type=cash',
        selectedDest: 'cash',
        rowsHtml: dealerRow1 + dealerRow2,
    });
    assert.equal(page2.boxes[0].checked, true);
    assert.equal(page2.boxes[1].checked, false);
    assert.equal(page2.countLabel.textContent, '(1)');
    assert.equal(page2.prepare.getAttribute('aria-disabled'), 'false');
    assert.deepEqual(new URL(page2.prepare.href).searchParams.getAll('record_ids[]'), ['101']);
    assert.equal(new URL(page2.prepare.href).searchParams.get('type'), 'cash');

    // 3. Filtering by search/brand where row 101 is off-page still retains row 101, allows adding compatible row 102, and rejects incompatible balance row 103.
    const page3 = mountPage({
        url: 'http://localhost/customer-transmittals?type=cash&brand=HONDA',
        selectedDest: 'cash',
        rowsHtml: dealerRow2 + dealerRowBal,
    });
    assert.equal(page3.countLabel.textContent, '(1)');
    assert.deepEqual(new URL(page3.prepare.href).searchParams.getAll('record_ids[]'), ['101']);

    page3.toggle(page3.boxes[1], true); // row 103 has outstanding balance -> incompatible with persisted row 101!
    assert.equal(page3.boxes[1].checked, false);
    assert.match(page3.alerts.at(-1).msg, /no outstanding balance.*outstanding balance/i);

    page3.toggle(page3.boxes[0], true); // row 102 matches row 101!
    assert.equal(page3.boxes[0].checked, true);
    assert.equal(page3.countLabel.textContent, '(2)');
    assert.deepEqual(new URL(page3.prepare.href).searchParams.getAll('record_ids[]'), ['101', '102']);

    // 4. Switching destination to CNC does NOT pop up warnings and allows selecting CNC row 201 independently; switching back to Dealer still remembers rows 101 & 102!
    const pageCnc = mountPage({
        url: 'http://localhost/customer-transmittals?type=financing',
        selectedDest: 'financing',
        rowsHtml: cncRow,
    });
    assert.equal(pageCnc.alerts.length, 0);
    assert.equal(pageCnc.countLabel.textContent, '');
    pageCnc.toggle(pageCnc.boxes[0], true);
    assert.equal(pageCnc.prepareLabel.textContent, 'Create Original CR');
    assert.equal(pageCnc.countLabel.textContent, '(1)');
    assert.deepEqual(new URL(pageCnc.prepare.href).searchParams.getAll('record_ids[]'), ['201']);
    assert.equal(new URL(pageCnc.prepare.href).searchParams.get('type'), 'original_cr');

    const pageDealerAgain = mountPage({
        url: 'http://localhost/customer-transmittals?type=cash',
        selectedDest: 'cash',
        rowsHtml: dealerRow1 + dealerRow2,
    });
    assert.equal(pageDealerAgain.boxes[0].checked, true);
    assert.equal(pageDealerAgain.boxes[1].checked, true);
    assert.equal(pageDealerAgain.countLabel.textContent, '(2)');

    // 5. On All with empty storage, checking a CNC row adjusts #transmittalGroupDestination to CNC and navigates to ?type=financing.
    storageMap.clear();
    const pageAllCnc = mountPage({
        url: 'http://localhost/customer-transmittals?brand=HONDA',
        selectedDest: '',
        rowsHtml: dealerRow1 + cncRow,
    });
    pageAllCnc.toggle(pageAllCnc.boxes[1], true);
    assert.equal(pageAllCnc.dest.value, 'financing');
    assert.equal(pageAllCnc.location.href, 'http://localhost/customer-transmittals?brand=HONDA&type=financing');

    // 6. A persisted row that becomes non-selectable on reload is automatically pruned.
    const pagePruned = mountPage({
        url: 'http://localhost/customer-transmittals?type=financing',
        selectedDest: 'financing',
        rowsHtml: `<tr data-row-kind="unit" data-record-id="201"><td><span>1</span></td></tr>`,
    });
    assert.equal(pagePruned.countLabel.textContent, '');
    assert.equal(pagePruned.prepare.getAttribute('aria-disabled'), 'true');
});

test('View Signed Scan uses generic document viewer modal in grouped forms and closes dropdown on click', () => {
    const { document, toggleBtn } = setupForms();
    const menu = document.querySelector('[data-transmittal-menu]');
    const dropdown = document.querySelector('[data-transmittal-dropdown-toggle]');
    const scanLink = document.createElement('a');
    scanLink.href = '/customer-transmittals/101/preview';
    scanLink.className = 'unified-transmittal-menu-item lto-doc-preview-trigger';
    scanLink.textContent = 'View Signed Scan';
    menu.appendChild(scanLink);

    dropdown.click();
    assert.equal(menu.hidden, false);
    scanLink.click();
    assert.equal(menu.hidden, true);
    assert.equal(dropdown.getAttribute('aria-expanded'), 'false');

    toggleBtn.click();
    const groupScanBtn = [...document.querySelectorAll('.unified-request-group-row a')]
        .find(link => link.textContent === 'View Signed Scan');
    assert.ok(groupScanBtn);
    assert.equal(groupScanBtn.classList.contains('lto-doc-preview-trigger'), true);
    assert.equal(groupScanBtn.getAttribute('aria-controls'), 'lto-document-viewer-modal');
    assert.equal(groupScanBtn.getAttribute('aria-haspopup'), 'dialog');
    assert.equal(groupScanBtn.getAttribute('target'), null);
});

test('mixed Dealer follow-ups (Physical Plate + CR Original) group together while Outstanding Balance CNC-only remains restricted to CNC', () => {
    const alerts = [];
    const esc = obj => JSON.stringify(obj).replaceAll('"', '&quot;');
    const dealerPlate = esc({
        physical_plate: { type: 'physical_plate', step: 2, destination: 'dealer', documents: ['physical_plate'], label: 'Physical Plate' },
    });
    const dealerOrigCr = esc({
        original_cr: { type: 'original_cr', step: 2, destination: 'dealer', documents: ['original_cr'], label: 'Original CR' },
    });
    const cncOrigCr = esc({
        original_cr: { type: 'original_cr', step: 2, destination: 'cnc', documents: ['original_cr'], label: 'Original CR' },
    });

    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units">
            <div data-transmittal-group-controls data-preview-base-url="http://localhost/customer-transmittals/create?configure=1">
                <select id="transmittalGroupDestination" data-transmittal-group-destination>
                    <option value="cash" selected>Dealer</option>
                    <option value="financing">CNC</option>
                </select>
                <a role="link" data-transmittal-group-prepare aria-disabled="true">
                    <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                    <span data-transmittal-selected-count></span>
                </a>
            </div>
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr><td><input type="checkbox" data-transmittal-unit-box value="10" data-transmittal-type="physical_plate" data-has-outstanding="false" data-ready-follow-ups="${dealerPlate}" data-cs-no="CS-10"></td></tr>
                <tr><td><input type="checkbox" data-transmittal-unit-box value="11" data-transmittal-type="original_cr" data-has-outstanding="false" data-ready-follow-ups="${dealerOrigCr}" data-cs-no="CS-11"></td></tr>
                <tr><td><input type="checkbox" data-transmittal-unit-box value="12" data-transmittal-type="original_cr" data-has-outstanding="true" data-ready-follow-ups="${cncOrigCr}" data-cs-no="CS-12"></td></tr>
            </tbody></table>
        </div>
    </body></html>`);

    const window = {
        location: { origin: 'http://localhost', href: 'http://localhost/customer-transmittals?transmittal_status=for_transmittal' },
        GLSDialog: { alert: async (msg, opts) => { alerts.push({ msg, opts }); } },
    };
    vm.runInNewContext(source, { document, window, URL, Event });

    const boxes = [...document.querySelectorAll('[data-transmittal-unit-box]')];
    const prepare = document.querySelector('[data-transmittal-group-prepare]');
    const countLabel = document.querySelector('[data-transmittal-selected-count]');

    const toggle = (box, checked) => {
        box.checked = checked;
        box.dispatchEvent(new Event('change', { bubbles: true }));
    };

    // Mixed Dealer Physical Plate + Dealer CR Original works in one group.
    toggle(boxes[0], true);
    toggle(boxes[1], true);
    assert.equal(boxes[0].checked, true);
    assert.equal(boxes[1].checked, true);
    assert.equal(alerts.length, 0);
    assert.equal(countLabel.textContent, '(2)');
    assert.equal(prepare.getAttribute('aria-disabled'), 'false');
    assert.deepEqual(new URL(prepare.href).searchParams.getAll('record_ids[]'), ['10', '11']);
    assert.equal(new URL(prepare.href).searchParams.get('type'), 'cash');

    // Adding an Outstanding Balance CNC-only vehicle is rejected and never shows mixedFollowUpWarning.
    toggle(boxes[2], true);
    assert.equal(boxes[2].checked, false);
    assert.equal(alerts.length, 1);
    assert.doesNotMatch(alerts[0].msg, /different follow-up destinations/i);
    assert.match(alerts[0].msg, /Dealer-only vehicles.*CNC-only vehicles/i);
});

test('follow-up transmittal button omits Step 2 prefix and uses Create label', () => {
    const esc = value => JSON.stringify(value).replace(/"/g, '&quot;');
    const dealerPlate = esc({
        physical_plate: { type: 'physical_plate', step: 2, destination: 'dealer', documents: ['physical_plate'], label: 'Physical Plate' },
    });
    const cncOrigCr = esc({
        original_cr: { type: 'original_cr', step: 2, destination: 'cnc', documents: ['original_cr'], label: 'Original CR' },
    });

    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units">
            <div data-transmittal-group-controls data-preview-base-url="http://localhost/customer-transmittals/create?configure=1">
                <select id="transmittalGroupDestination" data-transmittal-group-destination>
                    <option value="cash" selected>Dealer</option>
                    <option value="financing">CNC</option>
                </select>
                <a role="link" data-transmittal-group-prepare aria-disabled="true">
                    <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                    <span data-transmittal-selected-count></span>
                </a>
            </div>
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr><td><input type="checkbox" data-transmittal-unit-box value="10" data-transmittal-type="physical_plate" data-has-outstanding="false" data-ready-follow-ups="${dealerPlate}" data-cs-no="CS-10"></td></tr>
                <tr><td><input type="checkbox" data-transmittal-unit-box value="12" data-transmittal-type="original_cr" data-has-outstanding="true" data-ready-follow-ups="${cncOrigCr}" data-cs-no="CS-12"></td></tr>
            </tbody></table>
        </div>
    </body></html>`);

    const window = {
        location: { origin: 'http://localhost', href: 'http://localhost/customer-transmittals?transmittal_status=for_transmittal' },
        GLSDialog: { alert: async () => {} },
    };
    vm.runInNewContext(source, { document, window, URL, Event });

    const boxes = [...document.querySelectorAll('[data-transmittal-unit-box]')];
    const prepareLabel = document.querySelector('[data-transmittal-group-prepare-label]');
    const toggle = (box, checked) => {
        box.checked = checked;
        box.dispatchEvent(new Event('change', { bubbles: true }));
    };

    toggle(boxes[0], true);
    assert.equal(prepareLabel.textContent, 'Create Physical Plate');
    toggle(boxes[0], false);

    toggle(boxes[1], true);
    assert.equal(prepareLabel.textContent, 'Create Original CR');
});

test('does not restore persisted selections when transmittalGroupDestination is All', () => {
    const storageMap = new Map();
    const sessionStorage = {
        getItem: key => (storageMap.has(key) ? storageMap.get(key) : null),
        setItem: (key, val) => { storageMap.set(key, String(val)); },
        removeItem: key => { storageMap.delete(key); },
    };

    sessionStorage.setItem('gls:customer-transmittal-selection:42', JSON.stringify({
        buckets: {
            cash: {},
            financing: {},
            transferred: {
                '301': {
                    value: '301',
                    dataset: {
                        transmittalStage: 'initial',
                        transmittalType: 'transferred',
                        transmittalDestination: 'transferred',
                        transferOriginArea: 'NCR',
                        csNo: 'CS-TR1',
                    },
                },
            },
        },
        lastDestination: 'transferred',
    }));

    const { document, Event } = parseHTML(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="units" data-user-id="42">
            <div data-transmittal-group-controls data-preview-base-url="http://localhost/customer-transmittals/create?configure=1">
                <select id="transmittalGroupDestination" data-transmittal-group-destination data-auto-filter="true">
                    <option value="" selected>All</option>
                    <option value="cash">Dealer</option>
                    <option value="financing">CNC</option>
                    <option value="transferred">Other LTO Dept.</option>
                </select>
                <a role="link" data-transmittal-group-prepare aria-disabled="true">
                    <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                    <span data-transmittal-selected-count></span>
                </a>
            </div>
            <input type="checkbox" data-transmittal-select-all>
            <table id="unifiedProcessingTable"><tbody>
                <tr data-row-kind="unit" data-record-id="301">
                    <td><input type="checkbox" value="301" data-transmittal-unit-box data-transmittal-stage="initial" data-transmittal-type="transferred" data-transmittal-destination="transferred" data-transfer-origin-area="NCR" data-cs-no="CS-TR1"></td>
                </tr>
            </tbody></table>
        </div>
    </body></html>`);
    [...document.querySelectorAll('input')].forEach(i => { i.checked = false; });

    vm.runInNewContext(source, {
        document,
        Event,
        URL,
        window: {
            location: { origin: 'http://localhost', href: 'http://localhost/customer-transmittals?transmittal_status=lto_pending' },
            sessionStorage,
            addEventListener() {},
            GLSDialog: { alert: async () => {} },
        },
    });

    const box = document.querySelector('[data-transmittal-unit-box]');
    const prepare = document.querySelector('[data-transmittal-group-prepare]');
    const countLabel = document.querySelector('[data-transmittal-selected-count]');

    assert.equal(box.checked, false);
    assert.equal(countLabel.textContent, '');
    assert.equal(prepare.getAttribute('aria-disabled'), 'true');
});
