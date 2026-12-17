import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8');

function setupTestEnv({
    legacyLocalStorageData = null,
    legacySessionStorageData = null,
    serverBootstrap = null,
    canClearMeta = false,
    fetchImpl = undefined,
    confirmImpl = undefined,
} = {}) {
    const sessionStorageStore = new Map();
    if (legacySessionStorageData !== null) {
        sessionStorageStore.set('gls_reg_cancelled_history', JSON.stringify(legacySessionStorageData));
    }
    const mockSessionStorage = {
        getItem(key) { return sessionStorageStore.get(key) || null; },
        setItem(key, value) { sessionStorageStore.set(key, String(value)); },
        removeItem(key) { sessionStorageStore.delete(key); },
        clear() { sessionStorageStore.clear(); },
    };

    const localStorageStore = new Map();
    if (legacyLocalStorageData !== null) {
        localStorageStore.set('gls_reg_cancelled_history', JSON.stringify(legacyLocalStorageData));
    }
    const mockLocalStorage = {
        getItem(key) { return localStorageStore.get(key) || null; },
        setItem(key, value) { localStorageStore.set(key, String(value)); },
        removeItem(key) { localStorageStore.delete(key); },
        clear() { localStorageStore.clear(); },
    };

    const document = { activeElement: null };
    const elementsById = new Map();
    const elementsBySelector = [];

    function element(tag = 'div') {
        const attributes = new Map();
        const listeners = new Map();
        let text = '';
        const item = {
            tagName: tag.toUpperCase(), children: [], dataset: {}, hidden: true, disabled: false, style: {}, value: '', isConnected: true,
            get textContent() { return this.children.length ? this.children.map(child => child.textContent).join('') : text; },
            set textContent(value) { text = String(value); this.children = []; },
            get innerHTML() { return this.children.length ? this.children.map(child => child.innerHTML || child.textContent).join('') : text; },
            set innerHTML(html) {
                text = String(html).replace(/<[^>]*>/g, '').replace(/&amp;/g, '&');
                this.children = [];
            },
            appendChild(child) { this.children.push(child); return child; },
            replaceChildren(...children) { text = ''; this.children = children; },
            setAttribute(name, value) { attributes.set(name, String(value)); },
            getAttribute(name) { return attributes.get(name); },
            addEventListener(name, listener) {
                if (!listeners.has(name)) listeners.set(name, []);
                listeners.get(name).push(listener);
            },
            dispatch(name, properties = {}) {
                const event = { target: item, prevented: false, preventDefault() { this.prevented = true; }, ...properties };
                (listeners.get(name) || []).forEach(listener => listener(event));
                item[`on${name}`]?.(event);
                return event;
            },
            focus() { document.activeElement = this; },
            querySelectorAll(selector) {
                const parts = selector.split(',').map(s => s.trim());
                const matches = child => {
                    return parts.some(sel => {
                        if (sel === '[data-registration-validation-close]' && child.isClose) return true;
                        if (sel === '[data-registration-validation-cancel]' && child.isCancel) return true;
                        if (sel === '[data-registration-modal-history]' && child.isModalHistory) return true;
                        if (sel === '[data-registration-history-close]' && child.isHistoryClose) return true;
                        if (sel === '[data-registration-history-clear]' && child.isHistoryClear) return true;
                        if (sel.startsWith('.') && (child.className || '').split(/\s+/).includes(sel.slice(1))) return true;
                        const attribute = sel.match(/^\[([^=]+)="([^"]+)"\]$/);
                        if (attribute) return child.getAttribute(attribute[1]) === attribute[2];
                        const bareAttr = sel.match(/^\[([^=]+)\]$/);
                        if (bareAttr) return attributes.has(bareAttr[1]) || bareAttr[1] in child.dataset;
                        return false;
                    });
                };
                const descendants = node => node.children.flatMap(child => [child, ...descendants(child)]);
                return descendants(this).filter(matches);
            },
            querySelector(selector) { return this.querySelectorAll(selector)[0] || null; },
        };
        elementsBySelector.push(item);
        return item;
    }
    document.createElement = element;

    const dialog = element('dialog');
    dialog.open = false;
    dialog.showModal = () => { dialog.open = true; };
    dialog.close = () => { dialog.open = false; dialog.dispatch('close'); };
    dialog.getBoundingClientRect = () => ({ left: 100, right: 700, top: 100, bottom: 600 });

    const names = [
        'vehicle-picker', 'vehicle', 'vehicle-label', 'tabs', 'document', 'document-title', 'filename',
        'document-errors', 'empty', 'general', 'general-errors', 'heading', 'description', 'mismatch-fields',
        'default-actions', 'mismatch-actions', 'mismatch-confirm', 'mismatch-cancel'
    ];
    const nodes = Object.fromEntries(names.map(name => [name, element(name === 'vehicle' ? 'select' : 'div')]));
    nodes['mismatch-actions'].hidden = true;
    nodes['mismatch-fields'].hidden = true;
    nodes['mismatch-cancel'].isCancel = true;

    const close = element('button');
    close.isClose = true;
    const historyClose = element('button');
    historyClose.isHistoryClose = true;
    const historyClear = element('button');
    historyClear.isHistoryClear = true;
    historyClear.textContent = 'Clear cancelled history';

    dialog.appendChild(close);
    dialog.appendChild(historyClear);
    dialog.appendChild(historyClose);
    Object.values(nodes).forEach(node => dialog.appendChild(node));

    const query = dialog.querySelector.bind(dialog);
    dialog.querySelector = selector => {
        const name = selector.match(/^\[data-validation-([^\]]+)\]$/)?.[1];
        if (name && nodes[name]) return nodes[name];
        if (selector === '[data-registration-history-close]') return historyClose;
        if (selector === '[data-registration-history-clear]') return historyClear;
        if (selector === '[data-registration-validation-close]') return close;
        return query(selector);
    };

    elementsById.set('rfp-registration-validation-modal', dialog);

    if (serverBootstrap !== null) {
        const bootstrapEl = element('script');
        bootstrapEl.textContent = JSON.stringify(serverBootstrap);
        elementsById.set('rfp-cancelled-upload-history-data', bootstrapEl);
    }

    const globalHistoryBtn = element('button');
    globalHistoryBtn.id = 'rfp-global-cancelled-history-btn';
    elementsById.set('rfp-global-cancelled-history-btn', globalHistoryBtn);

    const vehicleHistoryBtn = element('button');
    vehicleHistoryBtn.setAttribute('data-registration-cancelled-history', '');
    vehicleHistoryBtn.dataset.itemId = '79';

    const vehicleClearBtn = element('button');
    vehicleClearBtn.setAttribute('data-registration-cancelled-history-clear', '');
    vehicleClearBtn.dataset.itemId = '79';

    document.getElementById = id => elementsById.get(id) || null;
    document.querySelector = selector => {
        if (selector === 'meta[name="csrf-token"]') {
            const meta = element('meta');
            meta.setAttribute('content', 'csrf-test-token');
            return meta;
        }
        if (selector === 'meta[name="gls-can-clear-cancelled-history"][content="1"]') {
            return canClearMeta ? element('meta') : null;
        }
        return null;
    };
    document.querySelectorAll = selector => {
        if (selector === '[data-registration-cancelled-history]') {
            return [vehicleHistoryBtn, globalHistoryBtn];
        }
        if (selector === '[data-registration-cancelled-history-clear]') {
            return [vehicleClearBtn];
        }
        return [];
    };

    const window = {
        sessionStorage: mockSessionStorage,
        localStorage: mockLocalStorage,
        dispatchEvent() {},
    };
    if (confirmImpl) {
        window.GLSDialog = { confirm: confirmImpl };
    }

    const sandbox = { window, document, CustomEvent: globalThis.CustomEvent };
    if (fetchImpl) {
        sandbox.fetch = fetchImpl;
        window.fetch = fetchImpl;
    }

    vm.runInNewContext(script, sandbox);

    return {
        api: window.GLSRegistrationValidation,
        window,
        document,
        dialog,
        nodes,
        globalHistoryBtn,
        vehicleHistoryBtn,
        vehicleClearBtn,
        historyClose,
        historyClear,
        localStorageStore,
        sessionStorageStore,
    };
}

test('recording cancelled uploads preserves date, time, mismatches and vehicle without limit', () => {
    const { api, localStorageStore, sessionStorageStore } = setupTestEnv();

    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 1001',
        docType: 'official_receipt',
        filename: 'customer_or.pdf',
        mismatches: [
            { field: 'customer', label: 'Customer', current: 'System Corp', proposed: 'Uploaded Inc' },
            { field: 'chassis_no', label: 'Chassis number', current: 'CHAS001', proposed: 'CHAS999' },
        ],
        errors: [],
        timestamp: new Date('2026-11-10T10:30:00Z'),
    });

    assert.equal(api.hasCancelledHistory('79'), true);
    assert.equal(localStorageStore.has('gls_reg_cancelled_history'), false, 'Must never write cancelled history to localStorage');
    assert.equal(sessionStorageStore.has('gls_reg_cancelled_history'), false, 'Must never write cancelled history to sessionStorage');

    const history = api.getCancelledHistory('79');
    assert.equal(history.length, 1);
    assert.equal(history[0].filename, 'customer_or.pdf');
    assert.equal(history[0].docType, 'official_receipt');
    assert.equal(history[0].mismatches.length, 2);
    assert.equal(history[0].mismatches[0].current, 'System Corp');
    assert.equal(history[0].mismatches[0].proposed, 'Uploaded Inc');

    // Add a second cancellation for CR without limit
    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 1001',
        docType: 'certificate_of_registration',
        filename: 'customer_cr.pdf',
        mismatches: [
            { field: 'engine_no', label: 'Engine number', current: 'ENG111', proposed: 'ENG222' },
        ],
        errors: [],
        timestamp: new Date('2026-11-10T10:35:00Z'),
    });

    const updatedHistory = api.getCancelledHistory('79');
    assert.equal(updatedHistory.length, 2);
    assert.equal(updatedHistory[0].docType, 'certificate_of_registration');
    assert.equal(updatedHistory[1].docType, 'official_receipt');
});

test('buttons unhide immediately upon document cancellation', () => {
    const { api, globalHistoryBtn, vehicleHistoryBtn, vehicleClearBtn } = setupTestEnv();

    assert.equal(globalHistoryBtn.hidden, true);
    assert.equal(vehicleHistoryBtn.hidden, true);
    assert.equal(vehicleClearBtn.hidden, true);

    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1',
        docType: 'official_receipt',
        filename: 'or.pdf',
        mismatches: [{ field: 'color', label: 'Color', current: 'Red', proposed: 'Blue' }],
        errors: [],
    });

    assert.equal(globalHistoryBtn.hidden, false);
    assert.equal(globalHistoryBtn.style.display, 'inline-flex');
    assert.equal(vehicleHistoryBtn.hidden, false);
    assert.equal(vehicleHistoryBtn.style.display, 'inline-flex');
    assert.equal(vehicleClearBtn.hidden, false);
});

test('stale browser localStorage and sessionStorage entries are purged on load and do not survive a database reset', async () => {
    const staleEntry = {
        '79': [{
            id: 'old-browser-record',
            itemId: '79',
            vehicleLabel: 'Old Reset Vehicle',
            docType: 'official_receipt',
            filename: 'ghost_from_before_reset.pdf',
            mismatches: [{ field: 'customer', label: 'Customer', current: 'Old', proposed: 'Ghost' }],
            errors: [],
            timestamp: '2026-10-01T00:00:00Z',
        }],
    };

    const { api, localStorageStore, sessionStorageStore, globalHistoryBtn, vehicleHistoryBtn } = setupTestEnv({
        legacyLocalStorageData: staleEntry,
        legacySessionStorageData: staleEntry,
        serverBootstrap: {
            subjectType: 'payment_request_item',
            rfpId: '1',
            itemIds: ['79'],
            canClear: false,
            records: [],
        },
    });

    assert.equal(localStorageStore.has('gls_reg_cancelled_history'), false, 'Legacy localStorage entry must be purged');
    assert.equal(sessionStorageStore.has('gls_reg_cancelled_history'), false, 'Legacy sessionStorage entry must be purged');
    assert.equal(api.hasCancelledHistory('79'), false);
    assert.equal(api.hasCancelledHistory(), false);
    assert.equal(globalHistoryBtn.hidden, true);
    assert.equal(vehicleHistoryBtn.hidden, true);
});

test('IT Admin can clear cancelled upload history from database while non-admins keep clear button hidden', async () => {
    const calls = [];
    const fetchImpl = async (url, options = {}) => {
        calls.push({ url, method: options.method || 'GET', body: options.body ? JSON.parse(options.body) : null });
        return {
            ok: true,
            async json() {
                return { success: true, deleted: 1, cleared_item_ids: ['79'] };
            },
        };
    };

    const dbRecords = [{
        id: '501',
        subjectType: 'payment_request_item',
        rfpId: '12',
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 1001',
        docType: 'official_receipt',
        filename: 'wrong_or.pdf',
        mismatches: [{ field: 'customer', label: 'Customer', current: 'Valid Buyer', proposed: 'Wrong Buyer' }],
        errors: [],
        timestamp: '2026-12-09T04:00:00Z',
    }];

    // Non-admin viewer cannot see the clear button inside the modal
    const staffEnv = setupTestEnv({
        serverBootstrap: {
            subjectType: 'payment_request_item',
            rfpId: '12',
            itemIds: ['79'],
            canClear: false,
            records: dbRecords,
        },
        fetchImpl,
    });
    assert.equal(staffEnv.api.showCancelledHistory('79'), true);
    assert.equal(staffEnv.historyClear.hidden, true, 'Non-admin must not see Clear cancelled history button');

    // IT Admin viewer sees Clear cancelled history button and clicking it deletes from DB and closes modal
    const adminEnv = setupTestEnv({
        serverBootstrap: {
            subjectType: 'payment_request_item',
            rfpId: '12',
            itemIds: ['79'],
            canClear: true,
            clearUrl: '/registration/cancelled-history',
            records: dbRecords,
        },
        canClearMeta: true,
        fetchImpl,
        confirmImpl: async () => true,
    });

    assert.equal(adminEnv.vehicleHistoryBtn.hidden, false);
    assert.equal(adminEnv.api.showCancelledHistory('79'), true);
    assert.equal(adminEnv.dialog.open, true);
    assert.equal(adminEnv.historyClear.hidden, false, 'IT Admin must see Clear cancelled history button');

    await adminEnv.api.promptAndClearCancelledHistory('79');

    const deleteCall = calls.find(c => c.method === 'DELETE');
    assert.ok(deleteCall, 'Expected DELETE request to clear cancelled upload history');
    assert.equal(deleteCall.body.item_id, '79');
    assert.equal(deleteCall.body.subject_type, 'payment_request_item');

    assert.equal(adminEnv.api.hasCancelledHistory('79'), false);
    assert.equal(adminEnv.vehicleHistoryBtn.hidden, true);
    assert.equal(adminEnv.globalHistoryBtn.hidden, true);
    assert.equal(adminEnv.dialog.open, false);
});

test('showCancelledHistory renders full comparison with System value vs Document value', () => {
    const env = setupTestEnv();
    const { api, nodes, dialog } = env;

    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 5555',
        docType: 'official_receipt',
        filename: 'sample_or.pdf',
        mismatches: [
            { field: 'customer', label: 'Customer', current: 'CORRECT NAME', proposed: 'WRONG NAME' },
            { field: 'plate_assignment', label: 'Plate number', current: 'ABC 123', proposed: 'XYZ 789' },
        ],
        errors: [],
        timestamp: new Date('2026-11-10T08:15:30Z'),
    });

    const success = api.showCancelledHistory('79');
    assert.equal(success, true);
    assert.equal(dialog.open, true);

    // Check heading and description
    assert.equal(nodes.heading.textContent, 'Cancelled upload history');
    assert.equal(nodes['vehicle-label'].textContent, 'Vehicle 1 · CS 5555');

    // Check mismatch fields rendered
    const mismatchFields = nodes['mismatch-fields'];
    assert.equal(mismatchFields.hidden, false);
    const text = mismatchFields.textContent;
    assert.ok(text.includes('System value'));
    assert.ok(text.includes('CORRECT NAME'));
    assert.ok(text.includes('OR value'));
    assert.ok(text.includes('WRONG NAME'));
    assert.ok(text.includes('ABC 123'));
    assert.ok(text.includes('XYZ 789'));
    assert.ok(text.includes('Uploaded & occurred:'));
});

test('history modal has strictly two switches (OR and CR) and does not add more tabs when new issues occur', () => {
    const env = setupTestEnv();
    const { api, nodes, dialog } = env;

    // Record multiple cancellation events over time for OR and CR
    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 5555',
        docType: 'official_receipt',
        filename: 'or_v1.pdf',
        mismatches: [{ field: 'customer', label: 'Customer', current: 'A', proposed: 'B' }],
        errors: [],
        timestamp: new Date('2026-11-10T08:00:00Z'),
    });

    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 5555',
        docType: 'official_receipt',
        filename: 'or_v2.pdf',
        mismatches: [{ field: 'customer', label: 'Customer', current: 'A', proposed: 'C' }],
        errors: [],
        timestamp: new Date('2026-11-10T08:30:00Z'),
    });

    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1 · CS 5555',
        docType: 'certificate_of_registration',
        filename: 'cr_v1.pdf',
        mismatches: [{ field: 'engine_no', label: 'Engine number', current: 'ENG1', proposed: 'ENG2' }],
        errors: [],
        timestamp: new Date('2026-11-10T09:00:00Z'),
    });

    const success = api.showCancelledHistory('79');
    assert.equal(success, true);
    assert.equal(dialog.open, true);

    // Strictly two switches: OR and CR
    const tabs = nodes.tabs.children;
    assert.equal(tabs.length, 2, 'History must contain exactly two switches (OR and CR)');
    assert.equal(tabs[0].dataset.documentType, 'official_receipt');
    assert.equal(tabs[1].dataset.documentType, 'certificate_of_registration');

    // Both OR issues are rendered sequentially in mismatch-fields under the OR switch
    const orFields = nodes['mismatch-fields'].querySelectorAll('.rfp-mismatch-field');
    assert.equal(orFields.length, 2);
    orFields.forEach(field => {
        assert.ok(field.textContent.includes('Uploaded & occurred:'));
    });

    // Switch to CR
    tabs[1].dispatch('click');
    assert.equal(tabs.length, 2, 'Tabs must still be exactly two switches after toggling');
    const crFields = nodes['mismatch-fields'].querySelectorAll('.rfp-mismatch-field');
    assert.equal(crFields.length, 1);
    assert.ok(crFields[0].textContent.includes('Engine number'));
    assert.ok(crFields[0].textContent.includes('Uploaded & occurred:'));
});
