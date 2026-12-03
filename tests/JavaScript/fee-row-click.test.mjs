import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const blade = readFileSync(new URL('../../resources/views/fees/index.blade.php', import.meta.url), 'utf8');
const fnMatch = blade.match(/(function formatMoney[\s\S]*?document\.addEventListener\('DOMContentLoaded'[\s\S]*?\r?\n\}\);)\r?\n\r?\n\(\(\) => \{/);
assert.ok(fnMatch, 'Expected openEditFeeModalFromRow and DOMContentLoaded handler in resources/views/fees/index.blade.php');
const script = fnMatch[1].replace(/\{\{\s*Js::from\(url\('fees'\)\)\s*\}\}/g, "'/fees'");

function setup() {
    let selectedText = '';
    const dom = parseHTML(`<!DOCTYPE html><html><body>
        <input type="hidden" name="channel" value="lto" data-preset-channel>
        <table class="gls-table lto-style-table" data-table-key="model-fee-references">
            <tbody>
                <tr
                    id="fee-row-42"
                    data-preset-row
                    data-fee-id="42"
                    data-fee-brand="HONDA"
                    data-fee-model="CITY"
                    data-fee-area="NCR"
                    data-fee-bu="H411"
                    data-derived-bu="H411"
                    data-lto-fee="4000.00"
                    data-row-pnp="200.00"
                    data-row-misc="150.00"
                    data-row-pnp-sop="100.00"
                    data-row-lto-sop="50.00"
                    data-row-lto-conv="60.00"
                    onclick="openEditFeeModalFromRow(this)"
                    tabindex="0"
                    role="button"
                >
                    <td>HONDA</td>
                    <td id="fee-model-cell">CITY</td>
                </tr>
            </tbody>
        </table>
        <div class="gls-modal" id="editFeeModal">
            <span id="editFeeChannelLabel"></span>
            <span id="editModelTitle"></span>
            <form id="editFeeForm" action="">
                <input type="hidden" id="editFeeChannel" value="lto">
                <label data-fee-base-channel="lto"><input id="editHiddenLtoFee"></label>
                <label data-fee-base-channel="lto"><input id="editHiddenPnpFee"></label>
                <label data-fee-base-channel="third_party" hidden><input id="editHiddenTpLtoFee" disabled></label>
                <strong id="editMetaBrand"></strong>
                <strong id="editMetaModel"></strong>
                <strong id="editMetaArea"></strong>
                <input id="editMetaBuInput">
                <div id="editMetaPayeeWrap" style="display:none"><select id="editTpPayee"></select></div>
                <strong id="editMetaLtoFee"></strong>
                <table id="editFeeTableLto"><tbody><tr>
                    <td><input id="editLtoConvenienceFee"></td>
                    <td><input id="editMiscFee"></td>
                    <td><input id="editPnpSop"></td>
                    <td><input id="editLtoSop"></td>
                    <td><strong id="editLtoTotalDisplay"></strong></td>
                </tr></tbody></table>
                <table id="editFeeTableThirdParty" hidden><tbody><tr>
                    <td><input id="editTpConvenienceFee"></td>
                    <td><input id="editTpServiceFee"></td>
                    <td><strong id="editTpTotalDisplay"></strong></td>
                </tr></tbody></table>
            </form>
        </div>
    </body></html>`);

    const { window, document, Event } = dom;
    window.glsFeeActiveChannel = 'lto';
    window.glsFeeActiveThirdParty = '';
    window.glsFeePresets = { availableThirdPartyPayees: [], availableThirdPartyPayeesByArea: {} };
    window.getSelection = () => ({
        isCollapsed: selectedText === '',
        toString: () => selectedText,
    });

    const context = vm.createContext({ window, document, Number, String, Array, Set, JSON });
    vm.runInContext(script, context);
    document.dispatchEvent(new Event('DOMContentLoaded'));

    return {
        window,
        document,
        Event,
        openEditFeeModalFromRow: context.openEditFeeModalFromRow,
        closeFeeModal: context.closeFeeModal,
        setSelection: text => { selectedText = text; },
    };
}

test('calling openEditFeeModalFromRow with the tr opens and populates the edit fee modal', () => {
    const { document, openEditFeeModalFromRow, closeFeeModal } = setup();
    const row = document.getElementById('fee-row-42');
    const modal = document.getElementById('editFeeModal');

    assert.equal(modal.classList.contains('open'), false);
    openEditFeeModalFromRow(row);

    assert.equal(modal.classList.contains('open'), true);
    assert.equal(document.getElementById('editModelTitle').textContent, 'CITY');
    assert.equal(document.getElementById('editMetaBrand').textContent, 'HONDA');
    assert.equal(document.getElementById('editMetaArea').textContent, 'NCR');
    assert.equal(document.getElementById('editFeeForm').action, '/fees/42');
    assert.equal(document.getElementById('editHiddenLtoFee').value, '4000.00');
    assert.equal(document.getElementById('editHiddenPnpFee').value, '200.00');

    closeFeeModal();
    assert.equal(modal.classList.contains('open'), false);
});

test('Enter and Space keys on a focused fee row open the edit fee modal', () => {
    const { document, Event, closeFeeModal } = setup();
    const row = document.getElementById('fee-row-42');
    const modal = document.getElementById('editFeeModal');

    for (const key of ['Enter', ' ']) {
        const event = new Event('keydown', { bubbles: true, cancelable: true });
        event.key = key;
        row.dispatchEvent(event);
        assert.equal(modal.classList.contains('open'), true, `Expected ${key} to open modal`);
        closeFeeModal();
    }
});

test('openEditFeeModalFromRow ignores clicks while resizing or when text is selected', () => {
    const { document, openEditFeeModalFromRow, setSelection } = setup();
    const row = document.getElementById('fee-row-42');
    const modal = document.getElementById('editFeeModal');

    document.documentElement.classList.add('is-resizing-rows');
    openEditFeeModalFromRow(row);
    assert.equal(modal.classList.contains('open'), false);
    document.documentElement.classList.remove('is-resizing-rows');

    setSelection('HONDA CITY');
    openEditFeeModalFromRow(row);
    assert.equal(modal.classList.contains('open'), false);
    setSelection('');

    openEditFeeModalFromRow(row);
    assert.equal(modal.classList.contains('open'), true);
});
