import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/unified-processing.js', import.meta.url), 'utf8');

class Element {
    constructor(document, tagName, attributes = {}, text = '') {
        this.document = document;
        this.tagName = tagName;
        this.attributes = { ...attributes };
        this.text = text;
        this.children = [];
        this.style = {};
        this.listeners = new Map();
        this.disabled = false;
    }

    get dataset() {
        return Object.fromEntries(Object.entries(this.attributes)
            .filter(([name]) => name.startsWith('data-'))
            .map(([name, value]) => [name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase()), value]));
    }

    get innerText() { return [this.text, ...this.children.map(child => child.innerText)].filter(Boolean).join('\n'); }
    getAttribute(name) { return this.attributes[name] ?? null; }
    hasAttribute(name) { return Object.hasOwn(this.attributes, name); }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    addEventListener(type, callback) {
        if (!this.listeners.has(type)) this.listeners.set(type, []);
        this.listeners.get(type).push(callback);
    }

    async click() {
        if (this.tagName === 'a') this.document.downloads.push({ href: this.href, name: this.download });
        for (const callback of this.listeners.get('click') || []) await callback({ currentTarget: this, target: this });
    }

    append(...children) {
        children.forEach(child => { child.parent = this; this.children.push(child); });
    }

    remove() {
        if (this.parent) this.parent.children = this.parent.children.filter(child => child !== this);
        this.parent = null;
    }

    cloneNode(deep) {
        const clone = new Element(this.document, this.tagName, this.attributes, this.text);
        if (deep) clone.append(...this.children.map(child => child.cloneNode(true)));
        return clone;
    }

    matches(selector) {
        const tagName = selector.match(/^[a-z]+/i)?.[0];
        if (tagName && this.tagName !== tagName) return false;
        for (const [, className] of selector.matchAll(/\.([\w-]+)/g)) {
            if (!(this.attributes.class || '').split(/\s+/).includes(className)) return false;
        }
        for (const [, name, , expected] of selector.matchAll(/\[([^\]=]+)(?:=(["']?)(.*?)\2)?\]/g)) {
            if (!this.hasAttribute(name) || (expected !== undefined && this.getAttribute(name) !== expected)) return false;
        }
        return true;
    }

    querySelectorAll(selector) {
        const selectors = selector.split(',').map(part => part.trim().split(/\s+/));
        const matches = element => selectors.some(parts => {
            let current = element;
            if (!current.matches(parts.at(-1))) return false;
            for (let index = parts.length - 2; index >= 0; index--) {
                current = current.parent;
                while (current && !current.matches(parts[index])) current = current.parent;
                if (!current) return false;
            }
            return true;
        });
        return this.children.flatMap(child => [
            ...(matches(child) ? [child] : []),
            ...child.querySelectorAll(selector),
        ]);
    }

    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
}

const headers = [
    'CUSTOMER NAME', 'CS NO', 'MODEL', 'COLOR', 'BRANCH / BRAND', 'AREA',
    'RELEASE DATE', 'ENGINE NO', 'CHASSIS NO', 'MV FILE / FILE NO', 'PLATE NUMBER', 'ADDRESS', 'Status Uploaded',
];
const workflowLabels = [
    'RFP Registration', 'RFP Short Registration', 'On Going Registration', 'Registration Completed', 'Registration Transfer',
];

const serverFilename = 'GLS_LTO_Table_Export_2026-10-29_03-04-05_Jose_Nunez.xlsx';
const fallbackFilename = 'GLS_LTO_Table_Export_2026-10-29_02-00-00_Jose_Nunez.xlsx';

function setup({ withCurrentStatus = true, withDocumentColumns = true, disposition = `attachment; filename="${serverFilename}"`, records = workflowLabels.map((current, index) => ({
    current,
    uploaded: index % 2 ? 'Closed' : 'For Request',
    or: index % 2 ? 'Yes' : 'No',
    cr: index % 3 === 0 ? 'Yes' : 'No',
    physicalPlate: index % 2 === 0 ? 'Yes' : 'No',
})) } = {}) {
    const document = { downloads: [], addEventListener() {} };
    const element = (tagName, attributes = {}, text = '') => new Element(document, tagName, attributes, text);
    const root = element('html');
    document.body = element('body');
    root.append(document.body);
    document.createElement = tagName => element(tagName);
    document.querySelectorAll = selector => root.querySelectorAll(selector);
    document.querySelector = selector => root.querySelector(selector);
    document.getElementById = id => root.querySelectorAll('[id]').find(node => node.getAttribute('id') === id) || null;
    const table = element('table', {
        id: 'unifiedProcessingTable',
        ...(withDocumentColumns ? {
            'data-export-or-label': 'OR',
            'data-export-cr-label': 'CR',
            'data-export-physical-plate-label': 'PHYSICAL PLATE',
        } : {}),
        ...(withCurrentStatus ? { 'data-export-current-status-label': 'CURRENT STATUS' } : {}),
    });
    const heading = element('tr');
    const selectionHeading = element('th', { 'data-export-ignore': '' });
    selectionHeading.append(element('input', {}, 'Select all'));
    heading.append(selectionHeading);
    headers.forEach((label, index) => {
        const cell = element('th', index === 12 ? { 'data-sort-field': 'yana_status', 'data-export-ignore': '' } : {}, label);
        cell.append(element('span', { 'data-export-content-ignore': '' }, 'Sort ascending'));
        heading.append(cell);
    });
    const thead = element('thead');
    thead.append(heading);
    const tbody = element('tbody');
    records.forEach((record, index) => {
        const row = element('tr', {
            'data-row-kind': 'unit',
            'data-export-or': record.or ?? 'No',
            'data-export-cr': record.cr ?? 'No',
            'data-export-physical-plate': record.physicalPlate ?? 'No',
            'data-export-current-status': record.current,
        });
        const selection = element('td');
        selection.append(element('input', {}, 'Selection checkbox'));
        row.append(selection);
        headers.forEach((_, column) => {
            const value = column === 0 ? ' \tAlice\u00a0Smith \r\n  Contact: 0999 \n\n'
                : column === 1 ? `00${127 + index}`
                : column === 12 ? record.uploaded : `Value ${column}`;
            const cell = element('td', column === 12 ? { 'data-vehicle-field': 'yana_status', 'data-export-ignore': '' } : {});
            const content = element('div', {}, value);
            if (column === 0) {
                content.append(element('button', {}, 'Edit vehicle'));
                content.append(element('form', {}, 'Hidden request fields'));
                content.append(element('span', { class: 'unified-row-actions' }, 'Row menu'));
                content.append(element('span', { class: 'unified-unit-edit' }, 'Inline edit'));
                content.append(element('span', { 'data-export-content-ignore': '' }, 'View OR/CR'));
            }
            cell.append(content);
            row.append(cell);
        });
        tbody.append(row);
        const composer = element('tr', { 'data-request-composer-row': '' });
        composer.append(element('td', {}, 'Request composer content'));
        tbody.append(composer);
    });
    table.append(thead, tbody);
    const button = element('button', { 'data-export-table': '', 'data-export-url': '/lto/export-table', 'data-export-filename': fallbackFilename });
    const token = element('meta', { name: 'csrf-token' });
    token.content = 'test-csrf-token';
    document.body.append(table, button, token);
    const requests = [];
    const alerts = [];
    const revokedUrls = [];
    vm.runInNewContext(script, {
        document,
        window: {
            location: { search: '' },
            GLSDialog: { alert: async message => { alerts.push(message); } },
            setTimeout: callback => callback(),
        },
        URLSearchParams,
        WeakMap,
        Event,
        URL: { createObjectURL: () => 'blob:table-export', revokeObjectURL: url => revokedUrls.push(url) },
        fetch: async (url, options) => {
            requests.push({ url, ...options, payload: JSON.parse(options.body) });
            return {
                ok: true,
                headers: { get: name => name.toLowerCase() === 'content-disposition' ? disposition : null },
                blob: async () => ({ type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
            };
        },
    });
    return { document, table, button, requests, alerts, revokedUrls };
}

test('table export removes status uploaded and exports OR, CR, physical plate confirmation, and current status', async () => {
    const state = setup();
    await state.button.click();
    assert.equal(state.requests.length, 1);
    const { rows } = state.requests[0].payload;
    assert.equal(rows.length, 6);
    assert.equal(rows[0].length, 16);
    assert.deepEqual(rows[0].slice(-4), ['OR', 'CR', 'PHYSICAL PLATE', 'CURRENT STATUS']);
    assert.deepEqual(rows.slice(1).map(row => row[12]), ['No', 'Yes', 'No', 'Yes', 'No']);
    assert.deepEqual(rows.slice(1).map(row => row[13]), ['Yes', 'No', 'No', 'Yes', 'No']);
    assert.deepEqual(rows.slice(1).map(row => row[14]), ['Yes', 'No', 'Yes', 'No', 'Yes']);
    assert.deepEqual(rows.slice(1).map(row => row[15]), workflowLabels);
    assert.ok(rows.every(row => row.length === 16));
    assert.ok(!rows[0].includes('STATUS UPLOADED'));
});

test('export removes selection and inline controls, excludes composers, and preserves text formatting', async () => {
    const state = setup({ records: [{ current: 'RFP Registration', uploaded: 'For Request' }] });
    const originalControls = state.table.querySelectorAll('input, button, form, [data-export-content-ignore]').length;
    await state.button.click();
    const { rows } = state.requests[0].payload;
    assert.equal(rows.length, 2);
    assert.equal(rows[1][0], 'Alice Smith\nContact: 0999');
    assert.equal(rows[1][1], '00127');
    assert.doesNotMatch(JSON.stringify(rows), /Select all|Selection checkbox|Sort ascending|Edit vehicle|Hidden request fields|Row menu|Inline edit|View OR\/CR|Request composer/);
    assert.equal(state.table.querySelectorAll('input, button, form, [data-export-content-ignore]').length, originalControls);
    assert.equal(state.document.body.children.length, 3);
});

test('export follows the visible column order after columns are moved', async () => {
    const state = setup({ records: [{ current: 'Registration Completed', uploaded: 'Closed', or: 'Yes', cr: 'Yes', physicalPlate: 'Yes' }] });
    const heading = state.table.querySelector('thead tr');
    const row = state.table.querySelector('tr[data-row-kind="unit"]');
    // Move Plate Number first.
    const header = heading.children[11];
    const cell = row.children[11];
    heading.children.splice(11, 1);
    row.children.splice(11, 1);
    heading.children.splice(1, 0, header);
    row.children.splice(1, 0, cell);
    await state.button.click();
    const { rows } = state.requests[0].payload;
    assert.deepEqual(rows[0].slice(0, 2), ['PLATE NUMBER', 'CUSTOMER NAME']);
    assert.deepEqual(rows[1].slice(0, 2), ['Value 10', 'Alice Smith\nContact: 0999']);
    assert.deepEqual(rows[0].slice(-4), ['OR', 'CR', 'PHYSICAL PLATE', 'CURRENT STATUS']);
    assert.deepEqual(rows[1].slice(-4), ['Yes', 'Yes', 'Yes', 'Registration Completed']);
    assert.equal(rows[0].length, 16);
    assert.equal(rows[1].length, 16);
    assert.ok(!rows[0].includes('STATUS UPLOADED'));
});

test('an empty table exports headers without status uploaded and with OR, CR, physical plate, and current status', async () => {
    const state = setup({ records: [] });
    await state.button.click();
    const { rows } = state.requests[0].payload;
    assert.equal(rows.length, 1);
    assert.equal(rows[0].length, 16);
    assert.deepEqual(rows[0].slice(-4), ['OR', 'CR', 'PHYSICAL PLATE', 'CURRENT STATUS']);
    assert.ok(!rows[0].includes('STATUS UPLOADED'));
});

test('tables without extra metadata retain their base visible column count', async () => {
    const state = setup({ withCurrentStatus: false, withDocumentColumns: false, records: [{ current: 'RFP Registration', uploaded: 'Closed' }] });
    await state.button.click();
    const { rows } = state.requests[0].payload;
    assert.ok(rows.every(row => row.length === 12));
    assert.ok(!rows[0].includes('STATUS UPLOADED'));
});

test('export posts the spreadsheet rows with CSRF and downloads the returned workbook', async () => {
    const state = setup({ records: [] });
    await state.button.click();
    assert.equal(state.requests[0].url, '/lto/export-table');
    assert.equal(state.requests[0].method, 'POST');
    assert.equal(state.requests[0].headers['Content-Type'], 'application/json');
    assert.equal(state.requests[0].headers['X-CSRF-TOKEN'], 'test-csrf-token');
    assert.deepEqual(state.document.downloads, [{ href: 'blob:table-export', name: serverFilename }]);
    assert.deepEqual(state.revokedUrls, ['blob:table-export']);
    assert.equal(state.button.disabled, false);
    assert.deepEqual(state.alerts, []);
});

test('the server filename takes priority over stale page metadata and accepts an unquoted attachment name', async () => {
    const state = setup({ disposition: `attachment; filename=${serverFilename}` });
    await state.button.click();
    assert.equal(state.document.downloads[0].name, serverFilename);
});

test('UTF-8 attachment names take priority over the ASCII fallback', async () => {
    const name = 'GLS_LTO_Table_Export_2026-10-29_03-04-05_José_Núñez.xlsx';
    const state = setup({ disposition: `attachment; filename="${serverFilename}"; filename*=UTF-8''${encodeURIComponent(name)}` });
    await state.button.click();
    assert.equal(state.document.downloads[0].name, name);
});

test('invalid encoded attachment names use the ASCII fallback', async () => {
    const state = setup({ disposition: `attachment; filename="${serverFilename}"; filename*=UTF-8''bad%ZZ.xlsx` });
    await state.button.click();
    assert.equal(state.document.downloads[0].name, serverFilename);
});

test('missing attachment headers retain the server-rendered name with the user and timestamp', async () => {
    const state = setup({ disposition: null });
    await state.button.click();
    assert.equal(state.document.downloads[0].name, fallbackFilename);
});
