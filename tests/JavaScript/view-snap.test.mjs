import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const viewSnapScript = readFileSync(new URL('../../public/js/view-snap.js', import.meta.url), 'utf8');
const rfpPreviewModeScript = readFileSync(new URL('../../public/js/rfp-preview-mode.js', import.meta.url), 'utf8');
const rfpTimelineScript = readFileSync(new URL('../../public/js/rfp-timeline.js', import.meta.url), 'utf8');
const rfpRegistrationEditScript = readFileSync(new URL('../../public/js/rfp-registration-edit.js', import.meta.url), 'utf8');
const transmittalStagesScript = readFileSync(new URL('../../public/js/transmittal-stages.js', import.meta.url), 'utf8');
const dealerReceiptScript = readFileSync(new URL('../../public/js/dealer-receipt-documents.js', import.meta.url), 'utf8');
const ltoComposerScript = readFileSync(new URL('../../public/js/lto-request-composer.js', import.meta.url), 'utf8');
const unifiedProcessingScript = readFileSync(new URL('../../public/js/unified-processing.js', import.meta.url), 'utf8');
const customerTransmittalIndexScript = readFileSync(new URL('../../public/js/customer-transmittal-index.js', import.meta.url), 'utf8');

function createStorage() {
    const map = new Map();
    return {
        getItem(key) { return map.has(key) ? map.get(key) : null; },
        setItem(key, value) { map.set(key, String(value)); },
        removeItem(key) { map.delete(key); },
        clear() { map.clear(); },
        _map: map,
    };
}

function createEnv(html, { pathname = '/lto', hash = '', storage = createStorage() } = {}) {
    const { window, document } = parseHTML(html);
    Object.defineProperty(window, 'sessionStorage', { configurable: true, value: storage });
    Object.defineProperty(window, 'location', {
        configurable: true,
        value: {
            href: `http://localhost${pathname}${hash}`,
            pathname,
            search: '',
            hash,
            reload() {},
        },
    });
    window.history = {
        replaceState(_state, _title, url) {
            if (typeof url === 'string' && url.startsWith('#')) {
                window.location.hash = url;
            }
        },
    };
    window.matchMedia = () => ({ matches: false });
    const scrollCalls = [];
    window.scrollTo = (arg1, arg2) => {
        scrollCalls.push(typeof arg1 === 'object' ? arg1 : { top: arg2 });
    };
    const scheduled = [];
    const fakeSetTimeout = (fn, ms) => {
        const handle = { fn, ms, cleared: false };
        scheduled.push(handle);
        return handle;
    };
    const fakeClearTimeout = handle => {
        if (handle) handle.cleared = true;
    };
    const rafCallbacks = [];
    window.requestAnimationFrame = fn => {
        rafCallbacks.push(fn);
        return rafCallbacks.length;
    };

    const context = {
        window,
        document,
        NodeList: window.NodeList,
        Event: window.Event,
        CustomEvent: window.CustomEvent,
        URL,
        URLSearchParams,
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        console,
        Date,
    };
    vm.runInNewContext(viewSnapScript, context);
    return {
        window,
        document,
        storage,
        context,
        scrollCalls,
        scheduled,
        flushRaf() {
            while (rafCallbacks.length) {
                const fn = rafCallbacks.shift();
                fn();
            }
        },
        flushTimeouts(predicate = () => true) {
            for (const item of [...scheduled]) {
                if (!item.cleared && predicate(item)) {
                    item.cleared = true;
                    item.fn();
                }
            }
        },
    };
}

test('GLSViewSnap.snap applies sky-blue fade highlight graphic and smoothly fades out after 2200ms', () => {
    const env = createEnv(`<html><body>
        <article id="vehicle-registration-9" class="rfp-registration-vehicle">Vehicle 9</article>
    </body></html>`);
    const article = env.document.getElementById('vehicle-registration-9');
    let scrolled = null;
    article.scrollIntoView = opts => { scrolled = opts; };

    const snapped = env.window.GLSViewSnap.snap(article, { block: 'start' });
    assert.equal(snapped.length, 1);
    assert.equal(article.classList.contains('gls-snap-transition'), true);
    assert.equal(article.classList.contains('gls-snap-transition--out'), false);
    assert.equal(article.classList.contains('gls-snap-highlight'), true);
    assert.equal(article.classList.contains('is-highlighted'), true);

    env.flushRaf();
    assert.equal(scrolled?.behavior, 'smooth');
    assert.equal(scrolled?.block, 'start');

    const clearTimer = env.scheduled.find(item => item.ms === 2200 && !item.cleared);
    assert.ok(clearTimer, 'schedules 2200ms highlight removal timer');
    clearTimer.fn();
    assert.equal(article.classList.contains('gls-snap-highlight'), false);
    assert.equal(article.classList.contains('is-highlighted'), false);
    assert.equal(article.classList.contains('gls-snap-transition'), true, 'keeps transition class active during fade-out');
    assert.equal(article.classList.contains('gls-snap-transition--out'), true, 'applies fade-out easing class');

    const fadeOutTimer = env.scheduled.find(item => item.ms === env.window.GLSViewSnap.FADE_OUT_DURATION && !item.cleared);
    assert.ok(fadeOutTimer, 'schedules fade-out transition cleanup timer');
    fadeOutTimer.fn();
    assert.equal(article.classList.contains('gls-snap-transition'), false);
    assert.equal(article.classList.contains('gls-snap-transition--out'), false);
});

test('GLSViewSnap.snap cancels pending fade-out when re-snapped and skips fade-out under reduced motion', () => {
    const env = createEnv(`<html><body>
        <section id="detail-card" class="vehicle-detail-card">Unit 1</section>
    </body></html>`);
    const card = env.document.getElementById('detail-card');

    env.window.GLSViewSnap.snap(card, { block: 'nearest' });
    assert.equal(card.classList.contains('gls-snap-transition'), true);
    assert.equal(card.classList.contains('gls-snap-highlight'), true);

    // Trigger hold expiry -> enters fade-out state
    const firstClear = env.scheduled.find(item => item.ms === 2200 && !item.cleared);
    firstClear.cleared = true;
    firstClear.fn();
    assert.equal(card.classList.contains('gls-snap-highlight'), false);
    assert.equal(card.classList.contains('gls-snap-transition'), true);
    assert.equal(card.classList.contains('gls-snap-transition--out'), true);

    const pendingFadeOut = env.scheduled.find(item => item.ms === env.window.GLSViewSnap.FADE_OUT_DURATION && !item.cleared);
    assert.ok(pendingFadeOut);

    // Re-snap mid-fade-out: cancels fade-out cleanup and fades back in
    env.window.GLSViewSnap.snap(card, { block: 'nearest' });
    assert.equal(pendingFadeOut.cleared, true, 'old fade-out timer cancelled on re-snap');
    assert.equal(card.classList.contains('gls-snap-transition'), true);
    assert.equal(card.classList.contains('gls-snap-transition--out'), false);
    assert.equal(card.classList.contains('gls-snap-highlight'), true);

    // Reduced motion cleans up transition immediately without fade-out timer
    env.window.matchMedia = () => ({ matches: true });
    const scheduledBefore = env.scheduled.length;
    env.window.GLSViewSnap.clearHighlight(card);
    assert.equal(card.classList.contains('gls-snap-highlight'), false);
    assert.equal(card.classList.contains('gls-snap-transition'), false);
    assert.equal(card.classList.contains('gls-snap-transition--out'), false);
    assert.equal(env.scheduled.length, scheduledBefore, 'no fade-out timer scheduled under reduced motion');
});

test('GLSViewSnap.snap ignores all table elements (tables, rows, cells, and in-table composers/drawers)', () => {
    const env = createEnv(`<html><body>
        <div class="table-responsive" id="scroller">
            <table id="unifiedProcessingTable">
                <thead><tr><th>Unit</th></tr></thead>
                <tbody>
                    <tr id="row-1"><td>Unit 1</td></tr>
                    <tr id="unitRequestComposer" class="unified-row-composer unified-row-composer--with-fees">
                        <td><form class="unified-request-composer" id="composerCard">Registration</form></td>
                    </tr>
                    <tr id="unitRequestComposerFees" class="unified-row-composer-fees">
                        <td><div class="unified-row-composer-content" id="composerFees">Plate requests</div></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <a id="tableAnchor" href="#unitRequestComposer">Jump to composer</a>
    </body></html>`);

    const scroller = env.document.getElementById('scroller');
    const table = env.document.getElementById('unifiedProcessingTable');
    const row = env.document.getElementById('row-1');
    const card = env.document.getElementById('composerCard');
    const fees = env.document.getElementById('composerFees');

    const innerScrolls = [];
    scroller.scrollTo = opts => innerScrolls.push(opts);

    assert.equal(env.window.GLSViewSnap.snap(table).length, 0);
    assert.equal(env.window.GLSViewSnap.snap(row).length, 0);
    assert.equal(env.window.GLSViewSnap.snap([card, fees], { scrollTarget: card, block: 'start' }).length, 0);
    assert.equal(env.window.GLSViewSnap.snapHash('#unitRequestComposer'), false);

    env.document.getElementById('tableAnchor').dispatchEvent(new env.window.Event('click', { bubbles: true, cancelable: true }));
    env.flushRaf();

    assert.equal(innerScrolls.length, 0);
    assert.equal(env.scrollCalls.length, 0);
    assert.equal(env.document.querySelectorAll('.gls-snap-highlight, .gls-snap-transition').length, 0);
});

test('GLSViewSnap.remember and consume persist snap targets across page reloads and respect path', () => {
    const storage = createStorage();
    const env1 = createEnv(`<html><body><div id="targetRow">Row</div></body></html>`, { pathname: '/transfers', storage });
    env1.window.GLSViewSnap.remember('#targetRow', { block: 'start' });

    // Unrelated path should not consume the pending snap
    const otherPage = createEnv(`<html><body><div id="targetRow">Other</div></body></html>`, { pathname: '/fees', storage });
    assert.equal(otherPage.window.GLSViewSnap.consume(), false);
    assert.equal(otherPage.document.getElementById('targetRow').classList.contains('gls-snap-highlight'), false);

    // Matching path consumes and highlights
    const reloaded = createEnv(`<html><body><div id="targetRow">Row</div></body></html>`, { pathname: '/transfers', storage });
    assert.equal(reloaded.window.GLSViewSnap.consume(), true);
    assert.equal(reloaded.document.getElementById('targetRow').classList.contains('gls-snap-highlight'), true);
    assert.equal(reloaded.window.GLSViewSnap.consume(), false, 'consumed once');
});

test('declarative attributes (anchor click, data-snap-on-submit, details toggle) snap and remember targets', () => {
    const storage = createStorage();
    const env = createEnv(`<html><body>
        <a id="navLink" href="#sec-1">Jump</a>
        <section id="sec-1">Section 1</section>
        <form id="saveForm" data-snap-on-submit="#sec-1"><button type="submit">Save</button></form>
        <details id="assignDetails" data-snap-on-toggle=".panel"><summary>Assign</summary><div class="panel">Panel</div></details>
    </body></html>`, { pathname: '/transfers/1', storage });

    const sec = env.document.getElementById('sec-1');
    env.document.getElementById('navLink').dispatchEvent(new env.window.Event('click', { bubbles: true, cancelable: true }));
    assert.equal(sec.classList.contains('gls-snap-highlight'), true);

    env.document.getElementById('saveForm').dispatchEvent(new env.window.Event('submit', { bubbles: true, cancelable: true }));
    assert.ok(storage.getItem('gls:view-snap:pending')?.includes('#sec-1'));

    const details = env.document.getElementById('assignDetails');
    const panel = details.querySelector('.panel');
    details.open = true;
    details.dispatchEvent(new env.window.Event('toggle'));
    assert.equal(panel.classList.contains('gls-snap-highlight'), true);
});

test('rfp-preview-mode snaps to edit panel when opened and to preview when locked', () => {
    const env = createEnv(`<html><body>
        <div id="rfpPreviewPage" data-rfp-mode="preview">
            <button id="editRfpDetailsButton" type="button">Edit details</button>
            <span id="rfpModeLabel"></span>
            <form id="rfpForm">
                <section id="rfpEditPanel"><input name="a" value="1"></section>
            </form>
            <section id="rfpLivePreview"><input name="b" value="2"></section>
        </div>
    </body></html>`, { pathname: '/rfp/create' });
    vm.runInNewContext(rfpPreviewModeScript, { ...env.context, MutationObserver: class { observe() {} } });

    const toggle = env.document.getElementById('editRfpDetailsButton');
    const panel = env.document.getElementById('rfpEditPanel');
    const preview = env.document.getElementById('rfpLivePreview');

    assert.equal(panel.classList.contains('gls-snap-highlight'), false);
    toggle.click();
    assert.equal(env.document.getElementById('rfpPreviewPage').dataset.rfpMode, 'edit');
    assert.equal(panel.classList.contains('gls-snap-highlight'), true);

    toggle.click();
    assert.equal(env.document.getElementById('rfpPreviewPage').dataset.rfpMode, 'preview');
    assert.equal(preview.classList.contains('gls-snap-highlight'), true);
});

test('rfp-timeline expands batch details inside table without snapping or highlighting', () => {
    const env = createEnv(`<html><body>
        <table data-timeline-table>
            <tbody>
                <tr class="timeline-batch-row" data-rfp-id="42">
                    <td><button class="timeline-batch-toggle" aria-expanded="false" data-batch-label="RFP-42"><span data-toggle-label>View steps</span></button></td>
                </tr>
                <tr id="timeline-view-42" hidden>
                    <td><div class="timeline-batch-details">Batch 42 Steps</div></td>
                </tr>
            </tbody>
        </table>
    </body></html>`, { pathname: '/rfp/timeline' });
    vm.runInNewContext(rfpTimelineScript, env.context);

    const toggle = env.document.querySelector('.timeline-batch-toggle');
    const details = env.document.querySelector('.timeline-batch-details');
    assert.equal(details.classList.contains('gls-snap-highlight'), false);
    toggle.click();
    assert.equal(env.document.getElementById('timeline-view-42').hidden, false);
    assert.equal(details.classList.contains('gls-snap-highlight'), false);
    assert.equal(details.classList.contains('gls-snap-transition'), false);
});

test('rfp-registration-edit snaps to vehicle card when locking or unlocking in place', () => {
    const env = createEnv(`<html><body>
        <article id="vehicle-registration-7" class="rfp-registration-vehicle">
            <form class="rfp-registration-upload" data-registration-edit-key="rfp:1:7" data-registration-saved="true" data-registration-editing="false">
                <button data-undo-registration-document="official_receipt">Undo OR</button>
                <button data-vehicle-upload-submit disabled>Save Request</button>
                <button type="button" data-undo-registration-request>Undo Request</button>
                <p data-registration-edit-help></p>
            </form>
        </article>
    </body></html>`, { pathname: '/rfp/1' });
    vm.runInNewContext(rfpRegistrationEditScript, { ...env.context, fetch: async () => ({ ok: true, json: async () => ({ success: true }) }) });

    const article = env.document.getElementById('vehicle-registration-7');
    const form = article.querySelector('form');
    article.querySelector('[data-undo-registration-request]').click();
    assert.equal(article.classList.contains('gls-snap-highlight'), true);
    assert.equal(article.classList.contains('is-highlighted'), true);

    article.classList.remove('gls-snap-highlight', 'is-highlighted');
    env.window.GLSRfpRegistrationEdit.lock(form);
    assert.equal(article.classList.contains('gls-snap-highlight'), true);
    assert.equal(article.classList.contains('is-highlighted'), true);
});

test('transmittal-stages snaps to locked stage button when clicked', () => {
    const alerts = [];
    const env = createEnv(`<html><body>
        <div data-transmittal-stages>
            <button id="lockedStage" type="button" data-transmittal-step-message="Complete Step 1 first.">Step 2</button>
        </div>
    </body></html>`, { pathname: '/lto/5' });
    env.window.GLSDialog = { alert(msg) { alerts.push(msg); } };
    vm.runInNewContext(transmittalStagesScript, env.context);

    const btn = env.document.getElementById('lockedStage');
    btn.click();
    assert.equal(alerts.length, 1);
    assert.equal(btn.classList.contains('gls-snap-highlight'), true);
});

test('dealer-receipt-documents snaps to unlocked Step 2 and skipped Step 3 on save', () => {
    const alerts = [];
    const env = createEnv(`<html><body>
        <section id="dealer-receipt-documents"
            data-record-id="11" data-received-by="customer" data-saved="false"
            data-eligible="true" data-can-confirm="true" data-can-receive-plate="true"
            data-requires-cr="false" data-transmittal-stage="combined" data-step-1-locked="false">
            <div data-dealer-step="1">
                <span data-step-1-pill></span>
                <form data-dealer-receipt-form data-cs-no="CS11">
                    <fieldset data-checklist-fieldset>
                        <label data-checklist-label><input type="checkbox" name="received_or" data-checklist-input><span data-state-badge></span></label>
                        <label data-checklist-label><input type="checkbox" name="received_plate" data-checklist-input><span data-state-badge></span></label>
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
            <div data-dealer-receipt-actions>
                <button type="button" data-dealer-receipt-save-button>Save Received Items</button>
            </div>
        </section>
    </body></html>`, { pathname: '/lto/11' });
    env.window.GLSDialog = { alert(msg) { alerts.push(msg); } };
    vm.runInNewContext(dealerReceiptScript, env.context);

    const step2 = env.document.querySelector('[data-dealer-step="2"]');
    const step3 = env.document.querySelector('[data-dealer-step="3"]');
    assert.equal(step2.classList.contains('is-locked'), true);

    const orBox = env.document.querySelector('input[name="received_or"]');
    const plateBox = env.document.querySelector('input[name="received_plate"]');
    orBox.checked = true;
    orBox.dispatchEvent(new env.window.Event('change', { bubbles: true }));
    plateBox.checked = true;
    plateBox.dispatchEvent(new env.window.Event('change', { bubbles: true }));

    assert.equal(step2.classList.contains('is-locked'), false);
    assert.equal(step2.classList.contains('gls-snap-highlight'), true);

    // Clicking Save before uploading Signed Receipt in Step 3 snaps to Step 3
    env.document.querySelector('[data-dealer-receipt-save-button]').click();
    assert.equal(step3.classList.contains('gls-snap-highlight'), true);
    assert.equal(alerts.length, 1);
});

test('lto-request-composer opens RFP Registration and RFP Short Payment in table without snapping or highlighting', async () => {
    const buildHtml = composeType => `<html><body>
        <div data-request-composer-status hidden></div>
        <div class="unified-table-card--vehicles">
            <button type="button" data-vehicle-rfp-proceed>Prepare RFP</button>
            <div class="table-responsive">
                <table id="unifiedProcessingTable">
                    <tbody>
                        <tr data-row-kind="unit" data-record-id="10">
                            <td data-unit-selection-cell>
                                <input type="checkbox" value="10" data-unit-select data-brand="HONDA" data-branch="MAKATI" data-area="NCR" data-compose-type="${composeType}">
                            </td>
                            <td>Unit 10</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </body></html>`;

    const buildResponseHtml = composeType => `<html><body>
        <form method="POST" action="http://localhost/rfp/draft-preview" class="unified-request-composer"
              data-request-composer data-series-url="http://localhost/rfp/series"
              data-brand="HONDA" data-area="NCR" data-compose-type="${composeType}"
              data-payees-by-department='{}' data-user-id="1">
            <input type="hidden" name="record_ids[]" value="10">
            <input type="hidden" name="branch" value="MAKATI">
            <input id="composerBranch" value="MAKATI">
            <input id="composerRequestedDate" name="requested_date" value="2026-11-27">
            <input id="composerSeriesCode" name="request_series_code" data-suggested-series="HND-001" value="HND-001">
            <span id="composerSeriesHint"></span>
            <button type="button" data-use-suggested-series hidden></button>
            <select id="composerPayee" name="check_pay_to"><option value="Gateway Liason" selected>Gateway Liason</option></select>
            <div data-other-payee hidden><input id="composerOtherPayee" name="liaison_officer_other"></div>
            <table><tbody><tr data-composer-unit-row data-record-id="10" data-branch="MAKATI" data-cs-no="CS10" data-customer="Juan"></tr></tbody></table>
            ${composeType === 'registration'
                ? `<section data-composer-inline-fees><tbody data-composer-fee-list></tbody></section><div class="unified-composer-footer"><button type="submit" data-preview-request>Preview</button><button type="button" data-cancel-request-composer>Cancel</button></div>`
                : `<div id="shortPaymentItemsList"></div><div class="unified-composer-footer"><button type="submit" data-preview-request>Preview</button><button type="button" data-cancel-request-composer>Cancel</button></div>`}
        </form>
    </body></html>`;

    for (const composeType of ['registration', 'short_payment']) {
        const env = createEnv(buildHtml(composeType), { pathname: '/lto' });
        for (const tag of ['input', 'select', 'textarea']) {
            const proto = Object.getPrototypeOf(env.document.createElement(tag));
            if (proto && typeof proto.setCustomValidity !== 'function') {
                proto.setCustomValidity = () => {};
            }
        }
        const formProto = Object.getPrototypeOf(env.document.createElement('form'));
        if (formProto && typeof formProto.checkValidity !== 'function') {
            formProto.checkValidity = () => true;
            formProto.reportValidity = () => true;
        }
        const fetch = async () => ({ ok: true, text: async () => buildResponseHtml(composeType) });
        class DOMParser {
            parseFromString(html) { return parseHTML(html).document; }
        }
        vm.runInNewContext(ltoComposerScript, {
            ...env.context,
            fetch,
            DOMParser,
            AbortController,
            Option: env.window.Option || function Option(text, value) {
                const o = env.document.createElement('option');
                o.textContent = text;
                o.value = value;
                return o;
            },
        });

        env.document.querySelector('[data-unit-select]').checked = true;
        env.document.querySelector('[data-vehicle-rfp-proceed]').click();
        await new Promise(resolve => setImmediate(resolve));

        const composerCard = env.document.querySelector('#unitRequestComposer .unified-request-composer');
        assert.ok(composerCard, `${composeType} composer inserted`);
        assert.equal(composerCard.classList.contains('gls-snap-highlight'), false, `${composeType} composer not highlighted`);
        assert.equal(composerCard.classList.contains('gls-snap-transition'), false, `${composeType} composer has no snap transition`);

        if (composeType === 'registration') {
            const feesContent = env.document.querySelector('#unitRequestComposerFees .unified-row-composer-content');
            assert.ok(feesContent, 'registration inline fees row inserted');
            assert.equal(feesContent.classList.contains('gls-snap-highlight'), false, 'registration fees section not highlighted');
        }
        assert.equal(env.scrollCalls.length, 0);
    }
});

test('table grouping toggles, group row expansion, and table group selection do not trigger view-snap', () => {
    const ltoEnv = createEnv(`<html><body>
        <button type="button" data-toggle-rfp-grouping aria-pressed="false"></button>
        <p data-unit-message hidden></p>
        <table id="unifiedProcessingTable">
            <thead><tr><th><input type="checkbox" data-select-all-units></th><th>Customer</th></tr></thead>
            <tbody>
                <tr data-row-kind="unit" data-record-id="1" data-linked-requests='[{"id":10,"code":"RFP-10","status":"Pending","is_short_payment":false}]'>
                    <td data-unit-selection-cell><input type="checkbox" value="1" data-unit-select data-brand="HONDA" data-branch="MAKATI" data-area="NCR" data-compose-type="registration"></td>
                    <td>Unit 1</td>
                </tr>
                <tr data-row-kind="unit" data-record-id="2" data-linked-requests='[{"id":10,"code":"RFP-10","status":"Pending","is_short_payment":false}]'>
                    <td data-unit-selection-cell><input type="checkbox" value="2" data-unit-select data-brand="TOYOTA" data-branch="CEBU" data-area="VISAYAS" data-compose-type="registration"></td>
                    <td>Unit 2</td>
                </tr>
            </tbody>
        </table>
    </body></html>`, { pathname: '/lto' });
    vm.runInNewContext(unifiedProcessingScript, ltoEnv.context);

    // Selecting all in table restricts to one group without snapping/highlighting the message
    const master = ltoEnv.document.querySelector('[data-select-all-units]');
    master.checked = true;
    master.dispatchEvent(new ltoEnv.window.Event('change', { bubbles: true }));
    assert.equal(ltoEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);

    // Toggling grouping ON, collapsing/expanding group, and toggling grouping OFF do not snap/highlight
    const ltoToggle = ltoEnv.document.querySelector('[data-toggle-rfp-grouping]');
    ltoToggle.click();
    assert.equal(ltoToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(ltoEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);

    const ltoCollapseBtn = ltoEnv.document.querySelector('.unified-group-collapse-btn');
    ltoCollapseBtn.click(); // collapse
    ltoCollapseBtn.click(); // expand
    assert.equal(ltoEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);

    ltoToggle.click(); // ungroup
    assert.equal(ltoToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(ltoEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);

    // Transmittals table grouping toggle & group expand also do not snap/highlight
    const txEnv = createEnv(`<html><body>
        <div data-customer-transmittal-index data-transmittal-mode="forms">
            <button type="button" data-toggle-transmittal-grouping aria-pressed="false"></button>
            <table id="unifiedProcessingTable">
                <thead><tr><th>#</th><th>Customer</th></tr></thead>
                <tbody>
                    <tr data-row-kind="unit" data-record-id="1" data-transmittal-id="55" data-transmittal-ref="CT-55" data-transmittal-type="cash" data-transmittal-status="pending" data-transmittal-status-label="Pending Transmittal">
                        <td><span data-transmittal-flat-num>1</span><span data-group-badge-cell hidden></span></td>
                        <td>Unit 1</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </body></html>`, { pathname: '/customer-transmittals' });
    vm.runInNewContext(customerTransmittalIndexScript, txEnv.context);

    const txToggle = txEnv.document.querySelector('[data-toggle-transmittal-grouping]');
    txToggle.click();
    assert.equal(txToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(txEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);

    const txHeader = txEnv.document.querySelector('.unified-group-header-cell');
    txHeader.dispatchEvent(new txEnv.window.Event('click', { bubbles: true })); // collapse
    txHeader.dispatchEvent(new txEnv.window.Event('click', { bubbles: true })); // expand
    assert.equal(txEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);

    txToggle.click(); // ungroup
    assert.equal(txToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(txEnv.document.querySelectorAll('.gls-snap-highlight').length, 0);
});
