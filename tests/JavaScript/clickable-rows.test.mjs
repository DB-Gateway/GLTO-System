import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const source = readFileSync(new URL('../../public/js/clickable-rows.js', import.meta.url), 'utf8');

function setup(markup, { loadingAllows = true } = {}) {
    const dom = parseHTML(`<!DOCTYPE html><html><body>${markup}</body></html>`);
    const { window, document } = dom;
    const navigations = [];
    const opened = [];
    const loadingCalls = [];
    let currentSelection = '';

    Object.defineProperty(window, 'location', {
        configurable: true,
        value: {
            get href() { return navigations.at(-1) || 'https://example.test/lto'; },
            set href(value) { navigations.push(String(value)); },
        },
    });
    window.open = (url, target, features) => { opened.push({ url, target, features }); };
    window.getSelection = () => ({
        isCollapsed: currentSelection === '',
        toString: () => currentSelection,
    });
    window.GLSLoading = {
        navigation(message, control) {
            loadingCalls.push({ message, control });
            return loadingAllows;
        },
    };

    const context = vm.createContext({ window, document, Math, String, Boolean });
    vm.runInContext(source, context);

    function click(element, opts = {}) {
        const pointer = new window.Event('pointerdown', { bubbles: true, cancelable: true });
        Object.assign(pointer, { button: opts.button ?? 0, clientX: opts.downX ?? 10, clientY: opts.downY ?? 10 });
        element.dispatchEvent(pointer);

        const event = new window.Event(opts.type || 'click', { bubbles: true, cancelable: true });
        Object.assign(event, {
            button: opts.button ?? 0,
            clientX: opts.upX ?? opts.downX ?? 10,
            clientY: opts.upY ?? opts.downY ?? 10,
            ctrlKey: Boolean(opts.ctrlKey),
            metaKey: Boolean(opts.metaKey),
            shiftKey: Boolean(opts.shiftKey),
            altKey: Boolean(opts.altKey),
        });
        element.dispatchEvent(event);
        return event;
    }

    function keydown(element, key, opts = {}) {
        const event = new window.Event('keydown', { bubbles: true, cancelable: true });
        Object.assign(event, {
            key,
            ctrlKey: Boolean(opts.ctrlKey),
            metaKey: Boolean(opts.metaKey),
            shiftKey: Boolean(opts.shiftKey),
            altKey: Boolean(opts.altKey),
        });
        element.dispatchEvent(event);
        return event;
    }

    return {
        window,
        document,
        navigations,
        opened,
        loadingCalls,
        click,
        keydown,
        setSelection: text => { currentSelection = text; },
    };
}

const TABLE_HTML = `
<table id="unifiedProcessingTable">
    <tbody>
        <tr id="row-1" data-row-href="/lto/42?section=vehicle&from=transmittals#section-vehicle" tabindex="0">
            <td data-unit-selection-cell>
                <span class="unified-row-resizer" data-row-resizer role="separator"></span>
                <input type="checkbox" value="42" />
            </td>
            <td data-vehicle-field="cs_no">
                <div class="unified-cell-content">
                    <span class="unified-cs-no">ABC123</span>
                    <div class="unified-row-actions">
                        <a href="/lto/42/edit" class="unified-icon-action">Edit</a>
                        <button type="button" class="unified-icon-action" disabled>Locked</button>
                    </div>
                </div>
            </td>
            <td data-vehicle-documents>
                <button type="button" class="unified-document-link">OR</button>
            </td>
            <td data-vehicle-field="customer">
                <div class="unified-cell-content"><span class="name">Jane Doe</span></div>
            </td>
        </tr>
        <tr id="row-2" data-row-href="/lto/99?section=vehicle&from=transmittals#section-vehicle" tabindex="0">
            <td data-unit-selection-cell>
                <span class="transmittal-flat-row-num">2</span>
            </td>
            <td><span class="unified-cs-no">XYZ999</span></td>
        </tr>
    </tbody>
</table>`;

test('clicking a plain cell or CS number navigates using data-row-href', () => {
    const state = setup(TABLE_HTML);
    const row = state.document.getElementById('row-1');
    const cs = row.querySelector('.unified-cs-no');

    state.click(cs);
    assert.deepEqual(state.navigations, ['/lto/42?section=vehicle&from=transmittals#section-vehicle']);
    assert.equal(state.loadingCalls.length, 1);
    assert.equal(state.loadingCalls[0].control, row);
});

test('Ctrl+click, Cmd+click and middle-click open the row URL in a new tab', () => {
    const state = setup(TABLE_HTML);
    const name = state.document.querySelector('#row-1 .name');

    state.click(name, { ctrlKey: true });
    state.click(name, { metaKey: true });
    state.click(name, { type: 'auxclick', button: 1 });

    assert.equal(state.navigations.length, 0);
    assert.equal(state.opened.length, 3);
    assert.equal(state.opened[0].url, '/lto/42?section=vehicle&from=transmittals#section-vehicle');
    assert.equal(state.opened[0].target, '_blank');
});

test('pressing Enter on a focused clickable row navigates', () => {
    const state = setup(TABLE_HTML);
    const row = state.document.getElementById('row-1');

    state.keydown(row, 'Enter');
    assert.deepEqual(state.navigations, ['/lto/42?section=vehicle&from=transmittals#section-vehicle']);
});

test('interactive controls, checkbox selection cells, resizers and action containers do not trigger row navigation', () => {
    const state = setup(TABLE_HTML);
    const row = state.document.getElementById('row-1');

    const ignoredTargets = [
        row.querySelector('input[type="checkbox"]'),
        row.querySelector('td[data-unit-selection-cell]'),
        row.querySelector('[data-row-resizer]'),
        row.querySelector('.unified-row-actions'),
        row.querySelector('a[href="/lto/42/edit"]'),
        row.querySelector('button[disabled]'),
        row.querySelector('.unified-document-link'),
    ];

    ignoredTargets.forEach(target => {
        assert.ok(target);
        state.click(target);
    });

    assert.equal(state.navigations.length, 0);
    assert.equal(state.opened.length, 0);
});

test('number-only selection cell without a checkbox still navigates when clicked', () => {
    const state = setup(TABLE_HTML);
    const numCell = state.document.querySelector('#row-2 .transmittal-flat-row-num');

    state.click(numCell);
    assert.deepEqual(state.navigations, ['/lto/99?section=vehicle&from=transmittals#section-vehicle']);
});

test('dragging or selecting text or resizing columns/rows does not trigger row navigation', () => {
    const state = setup(TABLE_HTML);
    const name = state.document.querySelector('#row-1 .name');

    // Drag gesture > 5px
    state.click(name, { downX: 10, downY: 10, upX: 40, upY: 10 });
    assert.equal(state.navigations.length, 0);

    // Active text selection
    state.setSelection('Jane Doe');
    state.click(name);
    assert.equal(state.navigations.length, 0);
    state.setSelection('');

    // Active column/row resize class on root
    state.document.documentElement.classList.add('is-resizing-rows');
    state.click(name);
    assert.equal(state.navigations.length, 0);
    state.document.documentElement.classList.remove('is-resizing-rows');

    // Normal click works afterward
    state.click(name);
    assert.equal(state.navigations.length, 1);
});
