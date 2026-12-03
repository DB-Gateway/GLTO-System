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

test('bulk selection permits matching units and rejects a different type, brand, branch or area', () => {
    const state = setup();
    state.change(state.boxes[0], true);
    state.change(state.boxes[1], true);
    for (const box of state.boxes.slice(2, 6)) {
        state.change(box, true);
        assert.equal(box.checked, false);
        assert.match(state.message.textContent, box.dataset.brand === 'MG'
            ? /only choose one brand at a time/
            : /same brand, branch and area.*same request type/);
        assert.equal(state.message.hidden, false);
    }
    assert.deepEqual(state.boxes.slice(0, 2).map(box => box.checked), [true, true]);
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

test('header select all chooses one compatible group and clears all selected units', () => {
    const state = setup();
    state.change(state.master, true);
    assert.deepEqual(state.boxes.map(box => box.checked), [true, true, false, false, false, false, false]);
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
    assert.equal(labelSpan.textContent, 'Prepare RFP Registration');
    assert.equal(countSpan.textContent, '');

    change(master, true);
    assert.deepEqual(boxes.map(b => b.checked), [false, false, true, true]);
    assert.equal(proceedButton.disabled, false);
    assert.equal(labelSpan.textContent, 'Prepare RFP Registration');
    assert.equal(countSpan.textContent, ' (2)');

    change(master, false);
    assert.deepEqual(boxes.map(b => b.checked), [false, false, false, false]);
    assert.equal(proceedButton.disabled, true);
    assert.equal(countSpan.textContent, '');

    typeSelect.value = 'short_payment';
    typeSelect.dispatchEvent(new Event('change'));
    assert.equal(labelSpan.textContent, 'Prepare RFP Short Payment');

    typeSelect.value = '';
    typeSelect.dispatchEvent(new Event('change'));
    assert.equal(labelSpan.textContent, 'Proceed with RFP');
    change(boxes[0], true);
    assert.equal(labelSpan.textContent, 'Prepare RFP Short Payment');
    assert.equal(countSpan.textContent, ' (1)');
    assert.equal(proceedButton.disabled, false);
    change(boxes[0], false);
    change(boxes[2], true);
    assert.equal(labelSpan.textContent, 'Prepare RFP Registration');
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
        assert.equal(filtered.label.textContent, `Prepare ${label}`);
        assert.equal(filtered.count.textContent, ' (1)');
        assert.equal(filtered.location.href, `http://localhost/lto?brand=HONDA&rfp_type=${type}&page=2`);

        filtered.boxes[index].checked = false;
        filtered.boxes[index].dispatchEvent(new UserChange('change'));
        assert.equal(filtered.proceed.disabled, true);
        assert.equal(filtered.select.value, type);
        assert.equal(filtered.location.href, `http://localhost/lto?brand=HONDA&rfp_type=${type}&page=2`);
    }
});
