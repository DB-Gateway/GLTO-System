import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/vehicle-brand-picker.js', import.meta.url), 'utf8');

class Option {
    value = '';
    textContent = '';
    selected = false;
    dataset = {};
}

class Select extends EventTarget {
    options = [];
    dataset = {};
    disabled = false;
    required = false;
    hidden = false;

    get value() {
        return this.options.find(option => option.selected)?.value || '';
    }

    get selectedIndex() {
        return this.options.findIndex(option => option.selected);
    }

    set value(value) {
        this.options.forEach(option => { option.selected = option.value === value; });
    }

    append(option) {
        if (option.selected) this.options.forEach(existing => { existing.selected = false; });
        if (this.options.length === 0) option.selected = true;
        this.options.push(option);
    }

    replaceChildren(...options) {
        this.options = [];
        options.forEach(option => this.append(option));
    }

    querySelector() {
        return this.options.find(option => option.dataset.legacyBrand) || null;
    }
}

function select(values, current = '') {
    const element = new Select();
    ['', ...values].forEach(value => {
        const option = new Option();
        option.value = value;
        option.textContent = value;
        element.append(option);
    });
    element.value = current;
    return element;
}

const catalog = [
    { brand: 'HONDA', branch: 'HONDA MAKATI', region: 'NCR' },
    { brand: 'HONDA', branch: 'HONDA CEBU CITY', region: 'CEBU' },
    { brand: 'VINFAST', branch: 'VINFAST OTIS', region: 'NCR' },
    { brand: 'VINFAST', branch: 'VINFAST V RAMA', region: 'CEBU' },
    { brand: 'ICAR', branch: 'ICAR CEBU', label: 'iCAR CEBU', region: 'CEBU' },
];

function setup(initial = {}) {
    const brand = select(['HONDA', 'VINFAST', 'ICAR'], initial.brand);
    const branch = select(catalog.map(entry => entry.branch), initial.branch);
    if (initial.legacy) {
        const option = new Option();
        option.value = initial.branch;
        option.textContent = `${initial.branch} (legacy)`;
        option.dataset = { legacyBrand: initial.brand, legacyRegion: initial.area };
        option.selected = true;
        branch.append(option);
    }
    const area = select(['NCR', 'CEBU', 'PALAWAN'], initial.area);
    const model = select(['CITY', 'SPECIAL'], initial.model);
    const color = select(['White', 'Black'], initial.color);
    const manualModel = Object.assign(new EventTarget(), { id: 'manual-model', value: initial.manualModel ? initial.model || '' : '', disabled: !initial.manualModel });
    const manualColor = Object.assign(new EventTarget(), { id: 'manual-color', value: initial.manualColor ? initial.color || '' : '', disabled: !initial.manualColor, required: false });
    const modelLabel = {};
    const colorLabel = {};
    const form = new EventTarget();
    brand.form = form;
    const elements = {
        '[data-brand-select]': brand,
        '[data-branch-select]': branch,
        '[data-region-select]': area,
        '[data-model-select]': model,
        '[data-model-manual]': manualModel,
        '[data-model-label]': modelLabel,
        '[data-color-select]': color,
        '[data-color-manual]': manualColor,
        '[data-color-label]': colorLabel,
    };
    const picker = {
        dataset: {
            brandModels: JSON.stringify(initial.modelsByBrand || { HONDA: [{ name: 'CITY', colors: [{ name: 'White' }, { name: 'Black' }] }], VINFAST: [{ name: 'VINFAST Standard Model', colors: [] }], ICAR: [] }),
            branchCatalog: JSON.stringify(catalog),
        },
        querySelector: selector => elements[selector],
    };
    const window = new EventTarget();
    vm.runInNewContext(script, {
        document: { querySelectorAll: () => [picker], createElement: () => new Option() },
        window,
        Event,
        setTimeout: callback => callback(),
    });
    return { brand, branch, area, model, color, manualModel, manualColor, modelLabel, colorLabel, form, window };
}

function choose(element, value) {
    element.value = value;
    element.dispatchEvent(new Event('change'));
}

function values(element) {
    return element.options.map(option => option.value).filter(Boolean);
}

test('brand and area together filter branches; clearing brand permits branch-first selection', () => {
    const { brand, branch, area } = setup();
    assert.equal(values(branch).length, 5);
    choose(brand, 'HONDA');
    assert.deepEqual(values(branch), ['HONDA MAKATI', 'HONDA CEBU CITY']);
    choose(area, 'NCR');
    assert.deepEqual(values(brand), ['HONDA', 'VINFAST']);
    assert.deepEqual(values(branch), ['HONDA MAKATI']);
    choose(brand, '');
    assert.deepEqual(values(branch), ['HONDA MAKATI', 'VINFAST OTIS']);
});

test('choosing a branch infers its brand and area and dispatches linked changes once', () => {
    const { brand, branch, area, manualModel, model } = setup();
    let brandChanges = 0;
    let areaChanges = 0;
    brand.addEventListener('change', () => brandChanges++);
    area.addEventListener('change', () => areaChanges++);
    choose(branch, 'ICAR CEBU');
    assert.equal(brand.value, 'ICAR');
    assert.equal(area.value, 'CEBU');
    assert.equal(branch.value, 'ICAR CEBU');
    assert.equal(branch.options.find(option => option.value === 'ICAR CEBU').textContent, 'iCAR CEBU');
    assert.equal(brandChanges, 1);
    assert.equal(areaChanges, 1);
    assert.equal(manualModel.disabled, false);
    assert.equal(manualModel.required, true);
    assert.equal(model.disabled, true);
});

test('changing area removes incompatible brand, branch, model, and color', () => {
    const { brand, branch, area, model, color } = setup({ brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', model: 'CITY', color: 'White' });
    assert.equal(model.value, 'CITY');
    assert.equal(color.value, 'White');
    choose(area, 'PALAWAN');
    assert.equal(brand.value, '');
    assert.equal(branch.value, '');
    assert.equal(model.value, '');
    assert.equal(color.value, '');
});

test('changing area preserves model/color when the same brand has branches there', () => {
    const { brand, branch, area, model, color } = setup({ brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', model: 'CITY', color: 'White' });
    choose(area, 'CEBU');
    assert.equal(brand.value, 'HONDA');
    assert.equal(branch.value, '');
    assert.equal(model.value, 'CITY');
    assert.equal(color.value, 'White');
    assert.deepEqual(values(branch), ['HONDA CEBU CITY']);
});

test('a brand without catalog models permits real model text and clears it after changing brands', () => {
    const { brand, model, manualModel } = setup();
    choose(brand, 'VINFAST');
    assert.equal(manualModel.disabled, false);
    assert.equal(manualModel.required, true);
    assert.equal(model.hidden, true);
    assert.equal(model.disabled, true);
    manualModel.value = 'VF 8';
    choose(brand, 'HONDA');
    assert.equal(manualModel.disabled, true);
    assert.equal(manualModel.value, '');
    assert.equal(model.disabled, false);
    assert.equal(model.required, true);
    assert.deepEqual(values(model), ['CITY']);
});

test('initial selections survive initialization and browser pageshow', () => {
    const { brand, branch, area, model, color, window } = setup({ brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', model: 'CITY', color: 'White' });
    window.dispatchEvent(new Event('pageshow'));
    assert.equal(brand.value, 'HONDA');
    assert.equal(branch.value, 'HONDA MAKATI');
    assert.equal(area.value, 'NCR');
    assert.equal(model.value, 'CITY');
    assert.equal(color.value, 'White');
});

test('an existing mismatched location stays intact until the user chooses a branch', () => {
    const { brand, branch, area, model, window } = setup({ brand: 'HONDA', branch: 'HONDA MAKATI', area: 'PALAWAN', model: 'CITY' });
    window.dispatchEvent(new Event('pageshow'));
    assert.equal(brand.value, 'HONDA');
    assert.equal(branch.value, 'HONDA MAKATI');
    assert.equal(area.value, 'PALAWAN');
    assert.equal(model.value, 'CITY');
    assert.match(branch.options.find(option => option.selected).textContent, /previous selection/);
    choose(branch, 'HONDA MAKATI');
    assert.equal(area.value, 'NCR');
    assert.equal(branch.options.find(option => option.selected).textContent, 'HONDA MAKATI');
});

test('form reset restores the original branch, model, and color after changing to another brand', () => {
    const { brand, branch, area, model, color, form } = setup({ brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', model: 'CITY', color: 'White' });
    choose(brand, 'VINFAST');
    choose(branch, 'VINFAST OTIS');
    assert.equal(color.value, '');
    form.dispatchEvent(new Event('reset'));
    assert.equal(brand.value, 'HONDA');
    assert.equal(branch.value, 'HONDA MAKATI');
    assert.equal(area.value, 'NCR');
    assert.equal(model.value, 'CITY');
    assert.equal(color.value, 'White');
});

test('a legacy branch is preserved only while selected and cannot be chosen anew', () => {
    const { brand, branch, area } = setup({ brand: 'HONDA', branch: 'HONDA OLD BRANCH', area: 'NCR', legacy: true });
    assert.equal(branch.value, 'HONDA OLD BRANCH');
    assert.match(branch.options.find(option => option.selected).textContent, /legacy/);
    choose(branch, 'HONDA MAKATI');
    assert.equal(brand.value, 'HONDA');
    assert.equal(area.value, 'NCR');
    assert.equal(branch.value, 'HONDA MAKATI');
    assert.ok(!values(branch).includes('HONDA OLD BRANCH'));
});

test('manual color remains optional and survives model typing, pageshow, and reset; changing brand clears it', () => {
    const { brand, color, manualColor, manualModel, colorLabel, form, window } = setup({
        brand: 'VINFAST', branch: 'VINFAST OTIS', area: 'NCR',
        model: 'VF 8', color: 'Ocean Blue', manualModel: true, manualColor: true,
    });
    assert.equal(manualColor.disabled, false);
    assert.equal(manualColor.hidden, false);
    assert.equal(manualColor.required, false);
    assert.equal(manualColor.value, 'Ocean Blue');
    assert.equal(color.disabled, true);
    assert.equal(color.hidden, true);
    assert.equal(colorLabel.htmlFor, 'manual-color');
    manualColor.value = 'Pearl White';
    manualModel.value = 'VF 8 Plus';
    manualModel.dispatchEvent(new Event('input'));
    assert.equal(manualColor.value, 'Pearl White');
    window.dispatchEvent(new Event('pageshow'));
    assert.equal(manualColor.value, 'Pearl White');
    assert.equal(manualModel.value, 'VF 8 Plus');
    choose(brand, 'HONDA');
    assert.equal(manualColor.disabled, true);
    assert.equal(manualColor.hidden, true);
    assert.equal(manualColor.value, '');
    form.dispatchEvent(new Event('reset'));
    assert.equal(brand.value, 'VINFAST');
    assert.equal(manualModel.value, 'VF 8');
    assert.equal(manualColor.disabled, false);
    assert.equal(manualColor.value, 'Ocean Blue');
    assert.equal(color.disabled, true);
});

test('a selected catalog model without colors allows manual color while normal catalog models keep dropdowns', () => {
    const { model, color, manualColor } = setup({
        brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', model: 'SPECIAL',
        color: 'Sea Foam', manualColor: true,
        modelsByBrand: { HONDA: [{ name: 'SPECIAL', colors: [] }, { name: 'CITY', colors: [{ name: 'White' }, { name: 'Black' }] }] },
    });
    assert.equal(model.disabled, false);
    assert.equal(manualColor.disabled, false);
    assert.equal(manualColor.value, 'Sea Foam');
    assert.equal(color.disabled, true);
    choose(model, 'CITY');
    assert.equal(manualColor.disabled, true);
    assert.equal(manualColor.value, '');
    assert.equal(color.disabled, false);
    assert.deepEqual(values(color), ['White', 'Black']);
    choose(color, 'White');
    assert.equal(color.value, 'White');
});
