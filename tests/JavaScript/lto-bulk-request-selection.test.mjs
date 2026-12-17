import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/unified-processing.js', import.meta.url), 'utf8');
const selectionScript = source.slice(0, source.indexOf('    const rfpBoxes =')) + '\n})();';

class Control extends EventTarget {
    constructor(properties = {}) {
        super();
        Object.assign(this, { dataset: {}, checked: false, disabled: false, value: '', ...properties });
        this.row = { classList: { toggle() {} } };
        this.cell = Object.assign(new EventTarget(), {
            classList: { toggle: (name, locked) => { this.cell.locked = locked; } },
        });
    }
    closest(selector) { return selector === 'tr' ? this.row : this.cell; }
}

function setup({ selected = [] } = {}) {
    const master = new Control();
    const message = new Control({ hidden: true });
    const alerts = [];
    const unit = (overrides = {}) => new Control({ dataset: {
        brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', composeType: 'short_payment', ...overrides,
    } });
    const boxes = [
        unit(), unit({ brand: ' honda ', branch: ' HONDA   MAKATI ', area: 'ncr' }),
        unit({ branch: 'HONDA ALABANG' }), unit({ brand: 'MG', branch: 'MG OTIS' }),
        unit({ area: 'CEBU' }), unit({ composeType: 'registration' }),
        new Control({ disabled: true }),
    ];
    selected.forEach(index => { boxes[index].checked = true; });
    const selectors = { '[data-select-all-units]': master, '[data-unit-message]': message };
    vm.runInNewContext(selectionScript, {
        Event,
        document: {
            querySelectorAll: selector => selector === '[data-unit-select]' ? boxes : [],
            querySelector: selector => selectors[selector] || null,
        },
        window: { GLSDialog: { alert: async message => { alerts.push(message); } } },
    });
    const change = (control, checked) => { control.checked = checked; control.dispatchEvent(new Event('change')); };
    return { boxes, master, message, alerts, change };
}

test('registration and short payment checkboxes are available without a global request type selector', () => {
    const state = setup();
    assert.equal(state.boxes[0].disabled, false);
    assert.equal(state.boxes[5].disabled, false);
    assert.equal(state.boxes[6].disabled, true);
    state.change(state.boxes[5], true);
    assert.equal(state.boxes[5].checked, true);
    state.change(state.boxes[5], false);
    state.change(state.boxes[0], true);
    assert.equal(state.boxes[0].checked, true);
});

test('bulk selection permits matching brand and area across branches and rejects a different type, brand or area', () => {
    const state = setup();
    state.change(state.boxes[0], true);
    state.change(state.boxes[1], true);
    state.change(state.boxes[2], true);
    assert.equal(state.boxes[2].checked, true);
    assert.equal(state.message.hidden, true);
    for (const box of state.boxes.slice(3, 6)) {
        state.change(box, true);
        assert.equal(box.checked, false);
        assert.match(state.message.textContent, box.dataset.brand === 'MG'
            ? /only choose one brand at a time/
            : /same brand and area.*same request type/);
        assert.equal(state.message.hidden, false);
    }
    assert.deepEqual(state.boxes.slice(0, 3).map(box => box.checked), [true, true, true]);
    state.change(state.boxes[0], false);
    assert.equal(state.message.hidden, true);
    assert.equal(state.master.indeterminate, true);
});

test('the first selected brand disables other brands and warns when their checkbox cell is clicked', () => {
    const state = setup();
    state.change(state.boxes[0], true);
    assert.equal(state.boxes[1].disabled, false);
    assert.equal(state.boxes[3].disabled, true);
    assert.equal(state.boxes[3].cell.locked, true);
    assert.match(state.boxes[3].cell.title, /only choose one brand at a time/);
    const click = new Event('click', { cancelable: true });
    state.boxes[3].cell.dispatchEvent(click);
    assert.equal(click.defaultPrevented, true);
    assert.equal(state.boxes[3].checked, false);
    assert.equal(state.boxes[0].checked, true);
    assert.equal(state.alerts.length, 1);
    assert.equal(state.message.hidden, false);
    assert.match(state.alerts[0], /only choose one brand at a time/);
});

test('clearing the last selection unlocks other brands and allows a new brand to lock the table', () => {
    const state = setup();
    state.change(state.boxes[0], true);
    state.change(state.boxes[1], true);
    state.change(state.boxes[0], false);
    assert.equal(state.boxes[3].disabled, true);
    state.change(state.boxes[1], false);
    assert.equal(state.boxes[3].disabled, false);
    assert.equal(state.boxes[3].cell.locked, false);
    assert.equal(state.boxes[3].cell.title, '');
    assert.equal(state.boxes[6].disabled, true);
    state.change(state.boxes[3], true);
    assert.equal(state.boxes[3].checked, true);
    assert.equal(state.boxes[3].disabled, false);
    assert.ok(state.boxes.slice(0, 3).every(box => box.disabled));
});

test('restored selections immediately lock the table to their brand', () => {
    const state = setup({ selected: [3] });
    assert.equal(state.boxes[3].checked, true);
    assert.equal(state.boxes[3].disabled, false);
    assert.ok(state.boxes.slice(0, 3).every(box => box.disabled));
    state.change(state.master, false);
    assert.ok(state.boxes.slice(0, 6).every(box => !box.disabled));
    assert.equal(state.boxes[6].disabled, true);
});

test('header select all chooses one compatible brand and area across multiple branches and clears all selected units', () => {
    const state = setup();
    state.change(state.master, true);
    assert.deepEqual(state.boxes.map(box => box.checked), [true, true, true, false, false, false, false]);
    assert.equal(state.master.checked, true);
    state.change(state.master, false);
    assert.equal(state.boxes.some(box => box.checked), false);
    assert.equal(state.master.indeterminate, false);
    assert.equal(state.message.hidden, true);
    state.change(state.boxes[5], true);
    state.change(state.master, true);
    assert.deepEqual(state.boxes.map(box => box.checked), [false, false, false, false, false, true, false]);
});

test('RFP button follows the active filter or checked rows while the header checkbox handles bulk selection', () => {
    const master = new Control();
    const labelSpan = { textContent: '' };
    const countSpan = { textContent: '' };
    const proceedButton = new Control({
        querySelector: selector => ({
            '[data-vehicle-rfp-proceed-label]': labelSpan,
            '[data-vehicle-rfp-selected-count]': countSpan,
        }[selector] || null),
    });
    const typeSelect = new Control({ value: 'registration', options: [
        { value: '', textContent: 'All' },
        { value: 'registration', textContent: 'RFP Registration' },
        { value: 'short_payment', textContent: 'RFP Short Payment' },
    ] });
    const unit = (overrides = {}) => new Control({ dataset: {
        brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', composeType: 'short_payment', ...overrides,
    } });
    const boxes = [
        unit({ composeType: 'short_payment' }),
        unit({ composeType: 'short_payment' }),
        unit({ composeType: 'registration' }),
        unit({ composeType: 'registration' }),
    ];
    const document = {
        querySelectorAll: selector => selector === '[data-unit-select]' ? boxes : [],
        querySelector: selector => ({
            '[data-select-all-units]': master,
            '[data-vehicle-rfp-type]': typeSelect,
            '[data-vehicle-rfp-proceed]': proceedButton,
        }[selector] || null),
    };

    vm.runInNewContext(selectionScript, { Event, document });
    const change = (control, checked) => { control.checked = checked; control.dispatchEvent(new Event('change')); };

    assert.equal(proceedButton.disabled, true);
    assert.equal(labelSpan.textContent, 'Create RFP Registration');
    assert.equal(countSpan.textContent, '');

    change(master, true);
    assert.deepEqual(boxes.map(b => b.checked), [false, false, true, true]);
    assert.equal(proceedButton.disabled, false);
    assert.equal(labelSpan.textContent, 'Create RFP Registration');
    assert.equal(countSpan.textContent, ' (2)');

    change(master, false);
    assert.deepEqual(boxes.map(b => b.checked), [false, false, false, false]);
    assert.equal(proceedButton.disabled, true);
    assert.equal(countSpan.textContent, '');

    typeSelect.value = 'short_payment';
    typeSelect.dispatchEvent(new Event('change'));
    assert.equal(labelSpan.textContent, 'Create RFP Short Payment');

    typeSelect.value = '';
    typeSelect.dispatchEvent(new Event('change'));
    assert.equal(labelSpan.textContent, 'Proceed with RFP');
    change(boxes[0], true);
    assert.equal(labelSpan.textContent, 'Create RFP Short Payment');
    assert.equal(countSpan.textContent, ' (1)');
    assert.equal(proceedButton.disabled, false);
    change(boxes[0], false);
    change(boxes[2], true);
    assert.equal(labelSpan.textContent, 'Create RFP Registration');
});

test('vehicle RFP dropdown auto-filters URL with rfp_type while preserving search and brand filters', () => {
    const master = new Control();
    const message = new Control({ hidden: true });
    const typeSelect = new Control({ value: '', dataset: { autoFilter: 'true' } });
    const win = {
        location: { href: 'http://localhost/lto?search=CS01&brand=HONDA&unit_status=for_request&page=3' },
        GLSDialog: { alert: async () => {} },
    };

    vm.runInNewContext(selectionScript, {
        Event,
        CustomEvent,
        URL,
        document: {
            querySelectorAll: () => [],
            querySelector: selector => ({
                '[data-select-all-units]': master,
                '[data-unit-message]': message,
                '[data-vehicle-rfp-type]': typeSelect,
            }[selector] || null),
        },
        window: win,
    });

    typeSelect.value = 'short_payment';
    typeSelect.dispatchEvent(new Event('change'));
    const nextUrl = new URL(win.location.href);
    assert.equal(nextUrl.searchParams.get('rfp_type'), 'short_payment');
    assert.equal(nextUrl.searchParams.get('search'), 'CS01');
    assert.equal(nextUrl.searchParams.get('brand'), 'HONDA');
    assert.equal(nextUrl.searchParams.get('unit_status'), null);
    assert.equal(nextUrl.searchParams.get('page'), null);
});

test('checking the first eligible vehicle filters by its request type and restores the selection on the filtered page', () => {
    class UserChange extends Event {
        get isTrusted() { return true; }
    }

    function mountPage(href, type = '', currentPage = '1') {
        const label = { textContent: '' };
        const count = { textContent: '' };
        const proceed = new Control({
            querySelector: selector => ({
                '[data-vehicle-rfp-proceed-label]': label,
                '[data-vehicle-rfp-selected-count]': count,
            }[selector]),
        });
        const select = new Control({
            value: type,
            dataset: { autoFilter: 'true', currentPage },
            options: [
                { value: 'registration', textContent: 'RFP Registration' },
                { value: 'short_payment', textContent: 'RFP Short Payment' },
            ],
        });
        const boxes = ['registration', 'short_payment'].map((composeType, index) => new Control({
            value: String(index + 1),
            dataset: { composeType, brand: 'HONDA' },
        }));
        const location = { href };
        vm.runInNewContext(selectionScript, {
            Event,
            URL,
            document: {
                querySelectorAll: () => boxes,
                querySelector: selector => ({
                    '[data-vehicle-rfp-type]': select,
                    '[data-vehicle-rfp-proceed]': proceed,
                }[selector] || null),
            },
            window: {
                location,
                history: { replaceState: (state, title, url) => { location.href = String(url); } },
            },
        });
        return { boxes, select, location, proceed, label, count };
    }

    const allUrl = 'http://localhost/lto?brand=HONDA&page=3';
    for (const [index, type, label] of [[0, 'registration', 'RFP Registration'], [1, 'short_payment', 'RFP Short Payment']]) {
        const all = mountPage(allUrl);
        const box = all.boxes[index];
        box.checked = true;
        box.dispatchEvent(new Event('change'));
        assert.equal(all.location.href, allUrl);

        box.dispatchEvent(new UserChange('change'));
        assert.equal(all.select.value, type);
        assert.equal(all.location.href, `http://localhost/lto?brand=HONDA&rfp_type=${type}&rfp_selected_record=${box.value}`);

        const filtered = mountPage(all.location.href, type, '2');
        assert.equal(filtered.boxes[index].checked, true);
        assert.equal(filtered.boxes[1 - index].checked, false);
        assert.equal(filtered.proceed.disabled, false);
        assert.equal(filtered.label.textContent, `Create ${label}`);
        assert.equal(filtered.count.textContent, ' (1)');
        assert.equal(filtered.location.href, `http://localhost/lto?brand=HONDA&rfp_type=${type}&page=2`);

        filtered.boxes[index].checked = false;
        filtered.boxes[index].dispatchEvent(new UserChange('change'));
        assert.equal(filtered.proceed.disabled, true);
        assert.equal(filtered.select.value, type);
        assert.equal(filtered.location.href, `http://localhost/lto?brand=HONDA&rfp_type=${type}&page=2`);
    }
});

test('select all combines multiple branches of the same brand and area without a modal, but prompts when multiple areas exist', () => {
    const createEl = (tag = 'div') => {
        const el = Object.assign(new EventTarget(), {
            tagName: tag.toUpperCase(),
            style: {},
            dataset: {},
            children: [],
            classList: {
                _set: new Set(),
                add(c) { this._set.add(c); },
                remove(c) { this._set.delete(c); },
                contains(c) { return this._set.has(c); },
                toggle(c, on) { on ? this._set.add(c) : this._set.delete(c); },
            },
            attributes: {},
            setAttribute(k, v) { this.attributes[k] = String(v); },
            appendChild(child) { this.children.push(child); return child; },
            append(...nodes) { this.children.push(...nodes); },
            querySelector() { return null; },
            focus() {},
            set innerHTML(val) { if (val === '') this.children = []; },
        });
        return el;
    };

    function mountWithModal(boxes) {
        const master = new Control();
        const message = new Control({ hidden: true });
        const typeSelect = new Control({ value: 'registration', options: [{ value: 'registration', textContent: 'RFP Registration' }] });
        const titleEl = createEl('h3');
        const descEl = createEl('p');
        const listEl = createEl('div');
        const modal = Object.assign(createEl('div'), {
            id: 'selectRequestGroupModal',
            querySelector: sel => ({
                '[data-select-group-title]': titleEl,
                '[data-select-group-description]': descEl,
                '[data-select-group-list]': listEl,
            }[sel] || null),
        });
        const doc = {
            activeElement: null,
            createElement: tag => createEl(tag),
            getElementById: id => id === 'selectRequestGroupModal' ? modal : null,
            querySelectorAll: sel => sel === '[data-unit-select]' ? boxes : [],
            querySelector: sel => ({
                '[data-select-all-units]': master,
                '[data-unit-message]': message,
                '[data-vehicle-rfp-type]': typeSelect,
            }[sel] || null),
            dispatchEvent() {},
        };
        const fullDialogPart = source.slice(0, source.indexOf('    document.querySelectorAll(\'[data-open-dialog]\')')) + '\n})();';
        vm.runInNewContext(fullDialogPart, {
            Event,
            CustomEvent,
            document: doc,
            window: { GLSDialog: { alert: async () => {} } },
        });
        return { master, message, modal, titleEl, descEl, listEl };
    }

    // Same brand, same area, multiple branches -> selects all directly, no modal!
    const sameAreaBoxes = [
        new Control({ value: '1', dataset: { brand: 'MITSUBISHI', branch: 'Mitsubishi CamSur', area: 'CAMARINES SUR', composeType: 'registration' } }),
        new Control({ value: '2', dataset: { brand: 'MITSUBISHI', branch: 'Mitsubishi Legazpi', area: 'CAMARINES SUR', composeType: 'registration' } }),
    ];
    const sameArea = mountWithModal(sameAreaBoxes);
    sameArea.master.checked = true;
    sameArea.master.dispatchEvent(new Event('change'));
    assert.equal(sameArea.modal.classList.contains('open'), false);
    assert.deepEqual(sameAreaBoxes.map(b => b.checked), [true, true]);

    // Same brand, MULTIPLE areas -> Area Restrictions modal opens, choosing NCR selects all NCR branches!
    const multiAreaBoxes = [
        new Control({ value: '1', dataset: { brand: 'MITSUBISHI', branch: 'Mitsubishi Makati', area: 'NCR', composeType: 'registration' } }),
        new Control({ value: '2', dataset: { brand: 'MITSUBISHI', branch: 'Mitsubishi Greenhills', area: 'NCR', composeType: 'registration' } }),
        new Control({ value: '3', dataset: { brand: 'MITSUBISHI', branch: 'Mitsubishi Cebu', area: 'CEBU', composeType: 'registration' } }),
    ];
    const multiArea = mountWithModal(multiAreaBoxes);
    multiArea.master.checked = true;
    multiArea.master.dispatchEvent(new Event('change'));
    assert.equal(multiArea.modal.classList.contains('open'), true);
    assert.equal(multiArea.titleEl.textContent, 'Multiple areas available');
    assert.equal(multiArea.listEl.children.length, 2);
    // Click NCR (sorted: CEBU is index 0, NCR is index 1)
    multiArea.listEl.children[1].dispatchEvent(new Event('click'));
    assert.equal(multiArea.modal.classList.contains('open'), false);
    assert.deepEqual(multiAreaBoxes.map(b => b.checked), [true, true, false]);
});

test('LTO filter bar syncs Branch from Brand, allows picking Branch directly to adjust Brand, and respects Region', () => {
    const filterScriptStart = source.indexOf("    document.querySelectorAll('form[data-processing-filters][data-filter-branch-catalog]')");
    const filterScript = `(() => {\n    const normalizeGroup = value => (value || '').trim().replace(/\\s+/g, ' ').toUpperCase();\n${source.slice(filterScriptStart)}`;

    const makeOption = () => ({ value: '', textContent: '', selected: false });
    const makeSelect = (initialValue = '') => {
        const el = Object.assign(new EventTarget(), {
            options: [],
            value: initialValue,
            replaceChildren(...nodes) { this.options = [...nodes]; },
            append(...nodes) { this.options.push(...nodes); },
        });
        return el;
    };

    const brandSelect = makeSelect('MITSUBISHI');
    const branchSelect = makeSelect('');
    const areaSelect = makeSelect('');
    const form = {
        dataset: {
            filterBrands: JSON.stringify(['GEELY', 'HONDA', 'MITSUBISHI']),
            filterBranchCatalog: JSON.stringify([
                { branch: 'Geely Naga', brands: ['GEELY'], regions: ['CAMARINES SUR'] },
                { branch: 'Honda Makati', brands: ['HONDA'], regions: ['NCR'] },
                { branch: 'Mitsubishi CamSur', brands: ['MITSUBISHI'], regions: ['CAMARINES SUR'] },
                { branch: 'Mitsubishi Legazpi', brands: ['MITSUBISHI'], regions: ['CAMARINES SUR'] },
                { branch: 'Mitsubishi Makati', brands: ['MITSUBISHI'], regions: ['NCR'] },
            ]),
            filterBrandRegions: JSON.stringify({
                GEELY: ['CAMARINES SUR'],
                HONDA: ['NCR'],
                MITSUBISHI: ['CAMARINES SUR', 'NCR'],
            }),
        },
        querySelector: sel => ({
            'select[name="brand"]': brandSelect,
            'select[name="branch"]': branchSelect,
            'select[name="area"]': areaSelect,
        }[sel] || null),
    };

    vm.runInNewContext(filterScript, {
        Event,
        document: {
            createElement: () => makeOption(),
            querySelectorAll: sel => sel.includes('data-filter-branch-catalog') ? [form] : [],
        },
        window: {},
    });

    // Initial load with brand=MITSUBISHI narrows branches to MITSUBISHI only.
    assert.deepEqual(branchSelect.options.map(o => o.value), ['', 'Mitsubishi CamSur', 'Mitsubishi Legazpi', 'Mitsubishi Makati']);

    // Clearing Brand to All brands unlocks all branches again.
    brandSelect.value = '';
    brandSelect.dispatchEvent(new Event('change'));
    assert.deepEqual(branchSelect.options.map(o => o.value), ['', 'Geely Naga', 'Honda Makati', 'Mitsubishi CamSur', 'Mitsubishi Legazpi', 'Mitsubishi Makati']);

    // Picking a Branch directly while Brand is empty adjusts Brand automatically.
    branchSelect.value = 'Honda Makati';
    branchSelect.dispatchEvent(new Event('change'));
    assert.equal(brandSelect.value, 'HONDA');
    assert.equal(branchSelect.value, 'Honda Makati');
    assert.deepEqual(branchSelect.options.map(o => o.value), ['', 'Honda Makati']);

    // Switching Brand to GEELY clears incompatible branch and shows GEELY branches.
    brandSelect.value = 'GEELY';
    brandSelect.dispatchEvent(new Event('change'));
    assert.equal(branchSelect.value, '');
    assert.deepEqual(branchSelect.options.map(o => o.value), ['', 'Geely Naga']);

    // Selecting Region NCR narrows Brands and Branches to NCR.
    areaSelect.value = 'NCR';
    areaSelect.dispatchEvent(new Event('change'));
    assert.equal(brandSelect.value, '');
    assert.deepEqual(brandSelect.options.map(o => o.value), ['', 'HONDA', 'MITSUBISHI']);
    assert.deepEqual(branchSelect.options.map(o => o.value), ['', 'Honda Makati', 'Mitsubishi Makati']);
});
