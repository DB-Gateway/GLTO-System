import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');

function scene(ids = []) {
    const document = new EventTarget();
    const element = () => {
        const node = new EventTarget();
        const classes = new Set();
        Object.assign(node, {
            dataset: {}, attributes: {}, open: false,
            classList: { add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name) },
            setAttribute(name, value) { this.attributes[name] = String(value); },
            focus() { document.activeElement = this; },
            showModal() { this.open = true; },
            close() { this.open = false; this.dispatchEvent(new Event('close')); },
            getBoundingClientRect: () => ({ left: 100, right: 700, top: 100, bottom: 600 }),
        });
        return node;
    };
    const modal = element(), opener = element(), close = element(), cancel = element();
    const nodes = new Map(ids.map((id, i) => [id, [modal, opener, close, cancel][i]]));
    document.getElementById = id => nodes.get(id) || null;
    document.querySelector = () => opener;
    modal.querySelector = () => close;
    modal.querySelectorAll = () => [close, cancel];
    const click = node => node.dispatchEvent(Object.assign(new Event('click'), { clientX: 5, clientY: 5 }));
    const escape = () => document.dispatchEvent(Object.assign(new Event('keydown'), { key: 'Escape' }));
    return { document, modal, opener, close, cancel, click, escape };
}

function inlineModal(path, id) {
    const source = read(path);
    const position = source.indexOf(`const modal = document.getElementById('${id}')`);
    assert.ok(position >= 0);
    const start = Math.max(source.lastIndexOf('(function () {', position), source.lastIndexOf('(() => {', position));
    return source.slice(start, source.indexOf('})();', position) + 5);
}

for (const [name, path, ids] of [
    ['dashboard vehicle chooser', 'resources/views/dashboard.blade.php', ['addVehiclesModal', 'addVehiclesButton', 'closeAddVehiclesModal', 'cancelAddVehiclesModal']],
    ['payment request preview', 'resources/views/rfp/_show-content.blade.php', ['rfp-document-modal']],
    ['customer transmittal preview', 'resources/views/customer-transmittals/_show-content.blade.php', ['transmittal-document-modal']],
]) {
    test(`${name} ignores outside clicks and retains Close and Escape controls`, () => {
        const state = scene(ids);
        vm.runInNewContext(inlineModal(path, ids[0]), { document: state.document });
        state.click(state.opener);
        assert.equal(state.modal.classList.contains('open'), true);
        state.click(state.modal);
        assert.equal(state.modal.classList.contains('open'), true);
        state.click(state.close);
        assert.equal(state.modal.classList.contains('open'), false);
        assert.equal(state.document.activeElement, state.opener);
        state.click(state.opener);
        state.escape();
        assert.equal(state.modal.classList.contains('open'), false);
    });
}

test('profile deletion dialog ignores outside clicks and retains its Close control', () => {
    const state = scene(['confirm-user-deletion', 'profile-delete-account']);
    const source = read('resources/views/profile/edit.blade.php');
    const script = [...source.matchAll(/<script>([\s\S]*?)<\/script>/g)].find(match => match[1].includes('confirm-user-deletion'))[1];
    vm.runInNewContext(script, { document: state.document });
    state.document.dispatchEvent(new Event('DOMContentLoaded'));
    state.click(state.opener);
    assert.equal(state.modal.open, true);
    state.click(state.modal);
    assert.equal(state.modal.open, true);
    state.click(state.close);
    assert.equal(state.modal.open, false);
});

test('fee editor ignores outside clicks and keeps its Escape dismissal', () => {
    const state = scene(['editFeeModal']);
    const source = read('resources/views/fees/index.blade.php');
    const marker = source.indexOf("['editHiddenLtoFee',");
    const start = source.lastIndexOf("document.addEventListener('DOMContentLoaded'", marker);
    const end = source.indexOf('\n});', marker) + 5;
    vm.runInNewContext(source.slice(start, end), { document: state.document, closeFeeModal: () => state.modal.classList.remove('open') });
    state.document.dispatchEvent(new Event('DOMContentLoaded'));
    state.modal.classList.add('open');
    state.click(state.modal);
    assert.equal(state.modal.classList.contains('open'), true);
    state.escape();
    assert.equal(state.modal.classList.contains('open'), false);
});

test('accepted document mismatch details remain open after clicking the backdrop', () => {
    const state = scene(['accepted-document-mismatch-modal']);
    vm.runInNewContext(read('public/js/accepted-document-mismatch.js'), { document: state.document });
    state.modal.showModal();
    state.click(state.modal);
    assert.equal(state.modal.open, true);
});

for (const [name, path, firstId, secondId, openAttr, modalAttr, closeAttr] of [
    ['payment request multiple buttons', 'resources/views/rfp/_show-content.blade.php', 'rfp-document-modal', 'rfp-document-modal-42', 'data-rfp-document-open', 'data-rfp-document-modal', 'data-rfp-document-close'],
    ['customer transmittal multiple buttons', 'resources/views/customer-transmittals/_show-content.blade.php', 'transmittal-document-modal', 'transmittal-document-modal-99', 'data-transmittal-document-open', 'data-transmittal-document-modal', 'data-transmittal-document-close'],
]) {
    test(`${name} each open and close their own independent modal`, () => {
        const doc = new EventTarget();
        const makeEl = (id = '') => {
            const node = new EventTarget();
            const classes = new Set();
            Object.assign(node, {
                id,
                dataset: {},
                attributes: {},
                classList: { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) },
                setAttribute(k, v) { this.attributes[k] = String(v); },
                getAttribute(k) { return this.attributes[k] ?? null; },
                focus() { doc.activeElement = this; },
            });
            return node;
        };

        const modal1 = makeEl(firstId), btn1 = makeEl(), close1 = makeEl();
        const modal2 = makeEl(secondId), btn2 = makeEl(), close2 = makeEl();
        modal1.querySelector = sel => (sel.includes(closeAttr) ? close1 : null);
        modal1.querySelectorAll = sel => (sel.includes(closeAttr) ? [close1] : []);
        modal2.querySelector = sel => (sel.includes(closeAttr) ? close2 : null);
        modal2.querySelectorAll = sel => (sel.includes(closeAttr) ? [close2] : []);

        doc.getElementById = id => (id === firstId ? modal1 : id === secondId ? modal2 : null);
        doc.querySelectorAll = sel => {
            if (sel === `[${modalAttr}]`) return [modal1, modal2];
            if (sel === `[${openAttr}="${firstId}"]`) return [btn1];
            if (sel === `[${openAttr}="${secondId}"]`) return [btn2];
            return [];
        };
        doc.querySelector = sel => (doc.querySelectorAll(sel)[0] || null);

        vm.runInNewContext(inlineModal(path, firstId), { document: doc });

        btn1.dispatchEvent(new Event('click'));
        assert.equal(modal1.classList.contains('open'), true);
        assert.equal(modal2.classList.contains('open'), false);
        assert.equal(btn1.attributes['aria-expanded'], 'true');

        close1.dispatchEvent(new Event('click'));
        assert.equal(modal1.classList.contains('open'), false);
        assert.equal(doc.activeElement, btn1);

        btn2.dispatchEvent(new Event('click'));
        assert.equal(modal1.classList.contains('open'), false);
        assert.equal(modal2.classList.contains('open'), true);
        assert.equal(btn2.attributes['aria-expanded'], 'true');

        doc.dispatchEvent(Object.assign(new Event('keydown'), { key: 'Escape' }));
        assert.equal(modal2.classList.contains('open'), false);
        assert.equal(doc.activeElement, btn2);
    });
}
