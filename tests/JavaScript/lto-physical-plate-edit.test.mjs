import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/lto-physical-plate-edit.js', import.meta.url), 'utf8');

function setup({ saved = false, selected = saved, approve = true, wait = null } = {}) {
    const callbacks = {};
    const box = { checked: selected, disabled: false, addEventListener(type, listener) { callbacks[type] = listener; } };
    const status = { value: '' };
    const confirmation = { value: '0' };
    const submissions = [];
    const form = { addEventListener(type, listener) { callbacks[type] = listener; }, requestSubmit(button) { submissions.push(button); } };
    const editor = {
        dataset: { savedValue: saved ? '1' : '0', vehicleCs: 'CS-590' },
        closest() { return form; },
        querySelector(selector) {
            return { '[data-physical-plate-checkbox]': box, '[data-physical-plate-status]': status, '[data-physical-plate-confirmed]': confirmation }[selector];
        },
    };
    const prompts = [];
    vm.runInNewContext(source, {
        document: { querySelector() { return editor; } },
        window: { GLSDialog: { async confirm(message, options) { prompts.push({ message, options }); return wait ? wait : approve; } } },
    });
    return { box, status, confirmation, prompts, submissions,
        change(value) { box.checked = value; return callbacks.change(); },
        async submit() { const event = { submitter: {}, prevented: false, preventDefault() { this.prevented = true; } }; await callbacks.submit(event); return event; },
    };
}

test('checking and unchecking require direction-specific confirmation and update the text box', async () => {
    const state = setup();
    await state.change(true);
    assert.equal(state.prompts[0].message, 'Physical Plate Available?');
    assert.equal(state.box.checked, true);
    assert.equal(state.confirmation.value, '1');
    assert.equal(state.status.value, 'Yes - Physical plate available');
    await state.change(false);
    assert.equal(state.prompts[1].message, 'Physical Plate Available?');
    assert.equal(state.box.checked, false);
    assert.equal(state.status.value, 'No - No physical plate yet');
    assert.equal(state.submissions.length, 0, 'Confirmation does not auto-save the vehicle.');
});

test('cancelling either change keeps the previous value and does not confirm a save', async () => {
    for (const saved of [false, true]) {
        const state = setup({ saved, approve: false });
        await state.change(!saved);
        assert.equal(state.box.checked, saved);
        assert.equal(state.box.disabled, false);
        assert.equal(state.confirmation.value, '0');
    }
});

test('a pending confirmation blocks form submission and leaves the checkbox unchanged', async () => {
    let resolve;
    const state = setup({ wait: new Promise(done => { resolve = done; }) });
    const changing = state.change(true);
    assert.equal(state.box.checked, false);
    assert.equal(state.box.disabled, true);
    assert.equal((await state.submit()).prevented, true);
    assert.equal(state.submissions.length, 0);
    resolve(true);
    await changing;
    assert.equal(state.box.checked, true);
    assert.equal(state.box.disabled, false);
    assert.equal((await state.submit()).prevented, false);
});

test('a value restored after validation still requires confirmation before saving', async () => {
    for (const approve of [false, true]) {
        const state = setup({ saved: false, selected: true, approve });
        const event = await state.submit();
        assert.equal(event.prevented, true);
        assert.equal(state.prompts.length, 1);
        assert.equal(state.submissions.length, approve ? 1 : 0);
        assert.equal(state.box.checked, approve);
    }
});

test('an unchanged selection can be saved without an extra prompt', async () => {
    const state = setup({ saved: true });
    assert.equal((await state.submit()).prevented, false);
    assert.equal(state.prompts.length, 0);
});
