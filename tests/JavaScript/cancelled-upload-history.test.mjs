import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8');

function setupTestEnv() {
    const sessionStorageStore = new Map();
    const mockSessionStorage = {
        getItem(key) { return sessionStorageStore.get(key) || null; },
        setItem(key, value) { sessionStorageStore.set(key, String(value)); },
        removeItem(key) { sessionStorageStore.delete(key); },
        clear() { sessionStorageStore.clear(); },
    };

    const localStorageStore = new Map();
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
            tagName: tag.toUpperCase(), children: [], dataset: {}, hidden: true, style: {}, value: '', isConnected: true,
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

    dialog.appendChild(close);
    dialog.appendChild(historyClose);
    Object.values(nodes).forEach(node => dialog.appendChild(node));

    const query = dialog.querySelector.bind(dialog);
    dialog.querySelector = selector => {
        const name = selector.match(/^\[data-validation-([^\]]+)\]$/)?.[1];
        if (name && nodes[name]) return nodes[name];
        if (selector === '[data-registration-history-close]') return historyClose;
        if (selector === '[data-registration-validation-close]') return close;
        return query(selector);
    };

    elementsById.set('rfp-registration-validation-modal', dialog);

    const globalHistoryBtn = element('button');
    globalHistoryBtn.id = 'rfp-global-cancelled-history-btn';
    elementsById.set('rfp-global-cancelled-history-btn', globalHistoryBtn);

    const vehicleHistoryBtn = element('button');
    vehicleHistoryBtn.setAttribute('data-registration-cancelled-history', '');
    vehicleHistoryBtn.dataset.itemId = '79';

    document.getElementById = id => elementsById.get(id) || null;
    document.querySelectorAll = selector => {
        if (selector === '[data-registration-cancelled-history]') {
            return [vehicleHistoryBtn, globalHistoryBtn];
        }
        return [];
    };

    const window = {
        sessionStorage: mockSessionStorage,
        localStorage: mockLocalStorage,
        dispatchEvent() {},
    };

    vm.runInNewContext(script, { window, document });

    return {
        api: window.GLSRegistrationValidation,
        window,
        document,
        dialog,
        nodes,
        globalHistoryBtn,
        vehicleHistoryBtn,
        historyClose,
    };
}

test('recording cancelled uploads preserves date, time, mismatches and vehicle without limit', () => {
    const { api } = setupTestEnv();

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
    const { api, globalHistoryBtn, vehicleHistoryBtn } = setupTestEnv();

    assert.equal(globalHistoryBtn.hidden, true);
    assert.equal(vehicleHistoryBtn.hidden, true);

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
});

test('saving an accepted OR clears only OR history when clearCancelledHistory is called, but history persists across sessions and logouts via localStorage', () => {
    const { api, window } = setupTestEnv();

    // User had cancelled OR and cancelled CR
    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1',
        docType: 'official_receipt',
        filename: 'bad_or.pdf',
        mismatches: [{ field: 'customer', label: 'Customer', current: 'A', proposed: 'B' }],
        errors: [],
    });
    api.recordCancelledUpload({
        itemId: '79',
        vehicleLabel: 'Vehicle 1',
        docType: 'certificate_of_registration',
        filename: 'bad_cr.pdf',
        mismatches: [{ field: 'engine_no', label: 'Engine', current: '1', proposed: '2' }],
        errors: [],
    });

    assert.equal(api.getCancelledHistory('79').length, 2);

    // Sibling CR history MUST still exist!
    api.clearCancelledHistory('79', 'official_receipt');
    const remaining = api.getCancelledHistory('79');
    assert.equal(remaining.length, 1);
    assert.equal(remaining[0].docType, 'certificate_of_registration');
    assert.equal(remaining[0].filename, 'bad_cr.pdf');
    assert.equal(api.hasCancelledHistory('79'), true);

    // Even if sessionStorage is cleared (simulating logout), localStorage retains the history
    window.sessionStorage.clear();
    assert.equal(api.hasCancelledHistory('79'), true);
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
