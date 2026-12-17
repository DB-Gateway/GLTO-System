import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const indexScript = fs.readFileSync(new URL('../../public/js/customer-transmittal-index.js', import.meta.url), 'utf8');
const receiptScript = fs.readFileSync(new URL('../../public/js/dealer-receipt-documents.js', import.meta.url), 'utf8');

function createMockElement(tag, attrs = {}) {
    const classes = new Set((attrs.class || '').split(/\s+/).filter(Boolean));
    const listeners = new Map();
    const dataset = {};
    const attributes = new Map();
    const children = [];
    const el = {
        tagName: tag.toUpperCase(),
        id: attrs.id || '',
        name: attrs.name || '',
        type: attrs.type || '',
        value: attrs.value ?? '',
        checked: Boolean(attrs.checked),
        disabled: Boolean(attrs.disabled),
        hidden: Boolean(attrs.hidden),
        textContent: attrs.textContent || '',
        title: attrs.title || '',
        style: {
            removeProperty(prop) { delete this[prop]; },
        },
        dataset,
        children,
        parentElement: null,
        classList: {
            add: (...names) => names.forEach(n => classes.add(n)),
            remove: (...names) => names.forEach(n => classes.delete(n)),
            toggle: (name, force) => {
                if (force === undefined) {
                    if (classes.has(name)) { classes.delete(name); return false; }
                    classes.add(name); return true;
                }
                if (force) classes.add(name); else classes.delete(name);
                return Boolean(force);
            },
            contains: name => classes.has(name),
        },
        setAttribute(k, v) {
            attributes.set(k, String(v));
            if (k === 'id') el.id = String(v);
            if (k === 'name') el.name = String(v);
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                dataset[camel] = String(v);
            }
        },
        getAttribute(k) { return attributes.has(k) ? attributes.get(k) : null; },
        hasAttribute(k) { return attributes.has(k); },
        appendChild(child) {
            child.parentElement = el;
            children.push(child);
            return child;
        },
        replaceChildren(...nodes) {
            children.length = 0;
            nodes.forEach(n => el.appendChild(n));
        },
        addEventListener(type, fn, capture = false) {
            const key = `${type}:${Boolean(capture)}`;
            if (!listeners.has(key)) listeners.set(key, []);
            listeners.get(key).push(fn);
        },
        dispatchEvent(event) {
            event.target = event.target || el;
            const list = listeners.get(`${event.type}:false`) || [];
            for (const fn of list) fn(event);
            return !event.defaultPrevented;
        },
        closest(selector) {
            let cur = el;
            while (cur) {
                if (matchesSelector(cur, selector)) return cur;
                cur = cur.parentElement;
            }
            return null;
        },
        querySelector(selector) {
            return queryAll(el, selector)[0] || null;
        },
        querySelectorAll(selector) {
            return queryAll(el, selector);
        },
    };
    Object.entries(attrs).forEach(([k, v]) => {
        if (['class', 'textContent', 'checked', 'disabled', 'hidden', 'value', 'type', 'title'].includes(k)) return;
        el.setAttribute(k, v);
    });
    return el;
}

function matchesSelector(el, selector) {
    return selector.split(',').map(s => s.trim()).some(part => {
        if (part.startsWith('#')) return el.id === part.slice(1);
        const tagMatch = part.match(/^([a-zA-Z]+)/);
        if (tagMatch && el.tagName !== tagMatch[1].toUpperCase()) return false;
        const attrMatches = [...part.matchAll(/\[([^\]=]+)(?:="([^"]*)")?\]/g)];
        for (const [, attr, val] of attrMatches) {
            const actual = attr === 'name' ? el.name : attr === 'type' ? el.type : el.getAttribute(attr);
            if (val === undefined) {
                if (!el.hasAttribute(attr) && actual === null) return false;
            } else if (actual !== val) {
                return false;
            }
        }
        const classMatches = [...part.matchAll(/\.([a-zA-Z0-9_-]+)/g)];
        for (const [, cls] of classMatches) {
            if (!el.classList.contains(cls)) return false;
        }
        return true;
    });
}

function queryAll(root, selector) {
    const out = [];
    const walk = node => {
        for (const child of node.children) {
            if (matchesSelector(child, selector)) out.push(child);
            walk(child);
        }
    };
    walk(root);
    return out;
}

test('modal stays on current request when allStagesSaved is false and advances once allStagesSaved is true', () => {
    const page = createMockElement('div', { 'data-customer-transmittal-index': '' });
    const controls = createMockElement('div', { 'data-dealer-receipt-controls': '' });
    const selectAll = createMockElement('input', { type: 'checkbox', 'data-dealer-receipt-select-all': '' });
    const openBtn = createMockElement('button', { 'data-dealer-receipt-open': '' });
    const countEl = createMockElement('span', { 'data-dealer-receipt-selected-count': '' });
    openBtn.appendChild(countEl);
    controls.appendChild(openBtn);
    const box1 = createMockElement('input', {
        type: 'checkbox',
        value: '301',
        'data-dealer-receipt-unit-box': '',
        'data-cs-no': 'CS301',
        'data-customer': 'Alice',
        'data-modal-url': 'http://localhost/lto/301?modal=1',
    });
    const box2 = createMockElement('input', {
        type: 'checkbox',
        value: '302',
        'data-dealer-receipt-unit-box': '',
        'data-cs-no': 'CS302',
        'data-customer': 'Bob',
        'data-modal-url': 'http://localhost/lto/302?modal=1',
    });
    page.appendChild(controls);
    page.appendChild(selectAll);
    page.appendChild(box1);
    page.appendChild(box2);

    const modal = createMockElement('div', { id: 'dealer-receipt-confirm-modal' });
    const frame = createMockElement('iframe', { 'data-dealer-receipt-frame': '' });
    const subtitle = createMockElement('p', { 'data-dealer-receipt-subtitle': '' });
    const switcher = createMockElement('div', { 'data-dealer-receipt-switcher': '', hidden: true });
    const tabsContainer = createMockElement('div', { 'data-dealer-receipt-tabs': '' });
    const counter = createMockElement('span', { 'data-dealer-receipt-counter': '' });
    const statusEl = createMockElement('p', { 'data-dealer-receipt-status': '' });
    modal.appendChild(frame);
    modal.appendChild(subtitle);
    modal.appendChild(switcher);
    modal.appendChild(tabsContainer);
    modal.appendChild(counter);
    modal.appendChild(statusEl);

    const messageListeners = [];
    const doc = {
        body: { style: {} },
        activeElement: null,
        createElement: tag => createMockElement(tag),
        getElementById: id => (id === 'dealer-receipt-confirm-modal' ? modal : null),
        querySelector: sel => (sel === '[data-customer-transmittal-index]' ? page : null),
        querySelectorAll: () => [],
        addEventListener: () => {},
    };
    const win = {
        location: { origin: 'http://localhost', reload: () => {} },
        addEventListener: (type, fn) => { if (type === 'message') messageListeners.push(fn); },
    };

    vm.runInNewContext(indexScript, { document: doc, window: win, Event: class Event { constructor(t) { this.type = t; } } });

    box1.checked = true;
    box2.checked = true;
    box1.dispatchEvent({ type: 'change' });
    openBtn.dispatchEvent({ type: 'click' });

    assert.equal(counter.textContent, '1 / 2');
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/301?modal=1');

    // Saving only 1 of 2 stages sends allStagesSaved: false -> must stay on CS301
    messageListeners.forEach(fn => fn({
        origin: 'http://localhost',
        data: { type: 'gls:dealer-receipt-updated', recordId: 301, receiptComplete: false, receiptSaved: true, allStagesSaved: false },
    }));
    assert.equal(counter.textContent, '1 / 2');
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/301?modal=1');
    assert.equal(tabsContainer.children[0].classList.contains('is-updated'), false);

    // Saving both stages sends allStagesSaved: true -> marks CS301 updated and advances to CS302
    messageListeners.forEach(fn => fn({
        origin: 'http://localhost',
        data: { type: 'gls:dealer-receipt-updated', recordId: 301, receiptComplete: true, receiptSaved: true, allStagesSaved: true },
    }));
    assert.equal(counter.textContent, '2 / 2');
    assert.equal(frame.getAttribute('src'), 'http://localhost/lto/302?modal=1');
    assert.equal(tabsContainer.children[0].classList.contains('is-updated'), true);
    assert.equal(tabsContainer.children[0].textContent, '✓ CS301');
});

test('Save All populates hidden inputs for both unsaved stages and blocks when a stage is incomplete', () => {
    const root = createMockElement('section', {
        id: 'dealer-receipt-documents',
        'data-record-id': '55',
        'data-document-scoped': 'true',
        'data-eligible': 'true',
        'data-can-confirm': 'true',
        'data-step-1-locked': 'false',
    });

    const buildColumn = (stage, checkedField, hasReceipt, hasAuth = false) => {
        const col = createMockElement('div', {
            'data-dealer-receiving-column': '',
            'data-transmittal-stage': stage,
            'data-received-by': 'customer',
            'data-saved': 'false',
            'data-eligible': 'true',
            'data-can-confirm': 'true',
            'data-can-receive-plate': stage === 'plate' ? 'true' : 'false',
            'data-step-1-locked': 'false',
        });
        const step1 = createMockElement('div', { class: 'is-readonly', 'data-dealer-step': '1' });
        const form = createMockElement('form', { 'data-dealer-receipt-form': '' });
        for (const field of ['received_or', 'received_cr', 'received_cr_photocopy', 'received_plate']) {
            const isChecked = field === checkedField;
            form.appendChild(createMockElement('input', { type: 'hidden', name: field, value: isChecked ? '1' : '0' }));
            form.appendChild(createMockElement('input', {
                type: 'checkbox',
                name: field,
                checked: isChecked,
                disabled: true,
                'data-checklist-input': '',
                ...(isChecked ? { 'data-stage-item': 'true' } : {}),
            }));
        }
        step1.appendChild(form);
        col.appendChild(step1);

        const step2 = createMockElement('div', { 'data-dealer-step': '2' });
        const authCard = createMockElement('div', {
            'data-dealer-receipt-document': '',
            'data-document-type': 'authorization_letter',
            'data-saved': hasAuth ? 'true' : 'false',
        });
        step2.appendChild(authCard);
        col.appendChild(step2);

        const step3 = createMockElement('div', { 'data-dealer-step': '3' });
        const remarks = createMockElement('textarea', { name: 'receipt_remarks', value: `${stage} note` });
        const receiptCard = createMockElement('div', {
            'data-dealer-receipt-document': '',
            'data-document-type': 'signed_receipt',
            'data-saved': hasReceipt ? 'true' : 'false',
        });
        step3.appendChild(remarks);
        step3.appendChild(receiptCard);
        col.appendChild(step3);
        return col;
    };

    root.appendChild(buildColumn('or_cr', 'received_or', true));
    root.appendChild(buildColumn('plate', 'received_plate', true));

    const saveAllForm = createMockElement('form', { 'data-dealer-receipt-save-all-form': '' });
    const stageInputs = createMockElement('div', { 'data-save-all-stage-inputs': '' });
    const saveAllBtn = createMockElement('button', { type: 'submit', 'data-dealer-receipt-save-all-button': '' });
    saveAllForm.appendChild(stageInputs);
    saveAllForm.appendChild(saveAllBtn);
    root.appendChild(saveAllForm);

    const captureSubmitListeners = [];
    const alerts = [];
    const doc = {
        createElement: tag => createMockElement(tag),
        getElementById: id => (id === 'dealer-receipt-documents' ? root : null),
        querySelector: () => null,
    };
    const win = {
        GLSDialog: { alert: (msg, opts) => alerts.push({ msg, opts }) },
        addEventListener: (type, fn, capture) => {
            if (type === 'submit' && capture) captureSubmitListeners.push(fn);
        },
    };

    vm.runInNewContext(receiptScript, { document: doc, window: win, globalThis: { window: win } });

    const submitEvent = {
        type: 'submit',
        target: saveAllForm,
        defaultPrevented: false,
        preventDefault() { this.defaultPrevented = true; },
        stopImmediatePropagation() {},
    };
    captureSubmitListeners.forEach(fn => fn(submitEvent));

    assert.equal(submitEvent.defaultPrevented, false);
    assert.equal(alerts.length, 0);

    const posted = Object.fromEntries(stageInputs.children.map(input => [input.name, input.value]));
    assert.equal(posted['stages[or_cr][transmittal_stage]'], 'or_cr');
    assert.equal(posted['stages[or_cr][received_or]'], '1');
    assert.equal(posted['stages[or_cr][received_plate]'], '0');
    assert.equal(posted['stages[or_cr][receipt_remarks]'], 'or_cr note');
    assert.equal(posted['stages[plate][transmittal_stage]'], 'plate');
    assert.equal(posted['stages[plate][received_plate]'], '1');
    assert.equal(posted['stages[plate][received_or]'], '0');
    assert.equal(posted['stages[plate][receipt_remarks]'], 'plate note');
});
