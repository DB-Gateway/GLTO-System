import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/transfers/index.blade.php', import.meta.url), 'utf8');
const script = blade.match(/<script>\s*([\s\S]*?)\/\/ Attach the latest remarks/)[1];
const dropdownScript = blade.match(/\/\/ 3b\. Transfer History Table Quick Actions[^\r\n]*\r?\n([\s\S]*?)\/\/ 4\. Transfer Tab/)[1];

function element(properties = {}, active = false) {
    const classes = new Set(active ? ['is-active'] : []);
    return Object.assign({
        dataset: {}, listeners: {}, attributes: {}, value: '', hidden: false,
        classList: {
            add(name) { classes.add(name); },
            remove(name) { classes.delete(name); },
            contains(name) { return classes.has(name); },
            toggle(name, enabled) { enabled ? classes.add(name) : classes.delete(name); },
        },
        addEventListener(type, listener) { this.listeners[type] = listener; },
        setAttribute(name, value) { this.attributes[name] = value; },
        querySelector() { return null; },
        querySelectorAll() { return this.controls || []; },
    }, properties);
}

function setup(initialStatus = '', rows = [], search = '') {
    const tab = initialStatus === 'incoming' ? 'incoming' : 'history';
    const elements = {
        transfersExportLink: element({ href: `https://glps.test/transfers/export?tab=${tab}` }),
        historySearchInput: element({ value: search }),
        historyStatusFilter: element({ value: initialStatus }),
        historyFromAreaFilter: element(),
        historyToAreaFilter: element(),
        historyResultCount: element(),
    };
    const toggles = rows.map(row => {
        const id = row.dataset.transferId;
        elements['transfer-history-row-' + id] = row;
        elements['transfer-context-row-' + id] = element({ style: {}, hidden: true });
        elements['transfer-timeline-view-' + id] = element({ hidden: true });
        const button = element({ dataset: { transferTimelineToggle: id }, attributes: { 'aria-expanded': 'false' } });
        row.controls = [button];
        return button;
    });
    const document = {
        getElementById(id) { return elements[id] || null; },
        querySelector() { return null; },
        querySelectorAll(selector) {
            if (selector === '.transfer-history-row') return rows;
            return selector === '[data-transfer-timeline-toggle]' ? toggles : [];
        },
    };
    const window = { location: { href: 'https://glps.test/transfers' }, history: { replaceState() {} } };
    vm.runInNewContext(script, { document, window, URL });
    vm.runInNewContext(dropdownScript, { document, window, URL });
    return { elements, toggles, url: () => new URL(elements.transfersExportLink.href) };
}

test('export keeps the applied filters while dropdown and search edits wait for Filter', () => {
    const { elements, url } = setup('rejected', [], '  CITY & CUSTOMER  ');
    assert.equal(url().searchParams.get('tab'), 'history');
    assert.equal(url().pathname, '/transfers/export');
    assert.equal(url().searchParams.get('search'), 'CITY & CUSTOMER');
    assert.equal(url().searchParams.get('status'), 'rejected');

    elements.historyStatusFilter.value = 'incoming';
    elements.historyStatusFilter.listeners.change?.();
    elements.historySearchInput.value = 'PENDING SEARCH';
    elements.historySearchInput.listeners.input?.();
    assert.equal(url().searchParams.get('tab'), 'history');
    assert.equal(url().searchParams.get('search'), 'CITY & CUSTOMER');
    assert.equal(url().searchParams.get('status'), 'rejected');
});

test('an initial incoming filter exports incoming requests and keeps special search characters', () => {
    const { url } = setup('incoming', [], 'CS #001 / A+B?');
    assert.equal(url().searchParams.get('tab'), 'incoming');
    assert.equal(url().searchParams.get('search'), 'CS #001 / A+B?');
    assert.equal(url().searchParams.has('status'), false);
});

test('pending filter changes preserve the displayed rows and open timeline', () => {
    const rejected = element({ style: {}, dataset: { transferId: '1', statusCategory: 'rejected', searchIndex: 'city rejected endorsement' } });
    const incoming = element({ style: {}, dataset: { transferId: '2', statusCategory: 'awaiting-approval', isIncoming: '1', searchIndex: 'incoming civic' } });
    const { elements, toggles } = setup('', [rejected, incoming]);
    const context = elements['transfer-context-row-1'];
    const timeline = elements['transfer-timeline-view-1'];
    assert.equal(context.hidden, true);
    assert.equal(timeline.hidden, true);
    toggles[0].listeners.click();
    assert.equal(context.hidden, false);
    assert.equal(timeline.hidden, false);
    assert.equal(toggles[0].attributes['aria-expanded'], 'true');
    elements.historyStatusFilter.value = 'incoming';
    elements.historyStatusFilter.listeners.change?.();
    assert.equal(rejected.style.display, undefined);
    assert.equal(context.hidden, false);
    assert.equal(timeline.hidden, false);
    assert.equal(toggles[0].attributes['aria-expanded'], 'true');
    elements.historyStatusFilter.value = 'rejected';
    elements.historyStatusFilter.listeners.change?.();
    assert.equal(context.hidden, false);
    toggles[0].listeners.click();
    assert.equal(context.hidden, true);
    assert.equal(timeline.hidden, true);
    assert.equal(toggles[0].attributes['aria-expanded'], 'false');
});
