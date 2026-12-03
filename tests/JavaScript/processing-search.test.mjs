import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/processing-search.js', import.meta.url), 'utf8');

class Element {
    constructor() {
        this.children = [];
        this.attributes = new Map();
        this.listeners = new Map();
        this.hidden = false;
        this.textContent = '';
    }
    addEventListener(type, callback) { this.listeners.set(type, callback); }
    fire(type, values = {}) {
        const event = { target: this, preventDefault() { this.prevented = true; }, ...values };
        this.listeners.get(type)?.(event);
        return event;
    }
    setAttribute(name, value) { this.attributes.set(name, value); }
    removeAttribute(name) { this.attributes.delete(name); }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    contains(target) { return target === this || this.children.some(child => child.contains(target)); }
    scrollIntoView() {}
    click() { this.clicked = true; }
}

function setup(fetcher = async () => ({ ok: true, json: async () => ({ vehicles: [], requests: [], files: [] }) })) {
    const root = new Element();
    const input = new Element();
    const dropdown = new Element();
    const results = new Element();
    const status = new Element();
    const form = new Element();
    const document = new Element();
    root.append(input, dropdown);
    dropdown.append(status, results);
    root.dataset = { searchUrl: 'http://localhost/lto/search' };
    root.closest = () => form;
    root.querySelector = selector => ({
        'input[name="search"]': input,
        '[data-search-dropdown]': dropdown,
        '[data-search-results]': results,
        '[data-search-status]': status,
    })[selector];
    document.querySelector = () => root;
    document.createElement = () => new Element();
    form.values = { brand: 'HONDA', branch: 'HONDA MAKATI', area: 'NCR', release_month: '2026-10' };
    const timers = new Map();
    const requests = [];
    let nextTimer = 0;
    vm.runInNewContext(source, {
        document, window: { location: { href: 'http://localhost/lto?page=2' } },
        URL, URLSearchParams, AbortController,
        FormData: class { constructor() { return new Map(Object.entries({ ...form.values, search: input.value })); } },
        setTimeout(callback) { timers.set(++nextTimer, callback); return nextTimer; },
        clearTimeout(id) { timers.delete(id); },
        fetch(url, options) { requests.push({ url, options }); return fetcher(url, options); },
    });
    return {
        root, input, dropdown, results, status, form, document, timers, requests,
        type(value) { input.value = value; input.fire('input'); },
        async runTimer() {
            const callbacks = [...timers.values()];
            timers.clear();
            await Promise.all(callbacks.map(callback => callback()));
        },
        options() { return results.children.flatMap(group => group.children.slice(1)); },
    };
}

const suggestion = title => ({ title, detail: '<script>literal filename</script>', url: '/lto/1' });
const response = data => ({ ok: true, json: async () => data });

test('typing searches automatically, debounces changes, includes filters and renders all result groups as text', async () => {
    const state = setup(async () => response({
        vehicles: [suggestion('Customer')], requests: [suggestion('RFP-1')], files: [suggestion('receipt.pdf')],
    }));
    state.type('Cus');
    state.type('Customer');
    assert.equal(state.requests.length, 0);
    assert.equal(state.timers.size, 1);
    assert.equal(state.dropdown.hidden, false);
    await state.runTimer();
    assert.equal(state.requests.length, 1);
    const { url } = state.requests[0];
    assert.equal(url.searchParams.get('search'), 'Customer');
    assert.equal(url.searchParams.get('branch'), 'HONDA MAKATI');
    assert.equal(url.searchParams.get('release_month'), '2026-10');
    assert.equal(url.searchParams.has('page'), false);
    assert.deepEqual(state.options().map(option => option.children[0].textContent), ['Customer', 'RFP-1', 'receipt.pdf']);
    assert.equal(state.options()[2].children[1].textContent, '<script>literal filename</script>');
});

test('a slower previous response cannot replace the current results', async () => {
    const pending = [];
    const state = setup(() => new Promise(resolve => pending.push(resolve)));
    state.type('old');
    const first = state.runTimer();
    state.type('new');
    assert.equal(state.requests[0].options.signal.aborted, true);
    const second = state.runTimer();
    pending[1](response({ vehicles: [suggestion('new')] }));
    await second;
    pending[0](response({ vehicles: [suggestion('old')] }));
    await first;
    assert.equal(state.options()[0].children[0].textContent, 'new');
});

test('keyboard navigation wraps and Enter opens the selected result without submitting the form', async () => {
    const state = setup(async () => response({ files: [suggestion('first.pdf'), suggestion('last.pdf')] }));
    state.type('pdf');
    await state.runTimer();
    state.input.fire('keydown', { key: 'ArrowUp' });
    assert.equal(state.options()[1].attributes.get('aria-selected'), 'true');
    state.input.fire('keydown', { key: 'ArrowDown' });
    assert.equal(state.options()[0].attributes.get('aria-selected'), 'true');
    assert.equal(state.input.fire('keydown', { key: 'Enter' }).prevented, true);
    assert.equal(state.options()[0].clicked, true);
    state.input.fire('keydown', { key: 'Escape' });
    assert.equal(state.dropdown.hidden, true);
    assert.equal(state.input.attributes.get('aria-expanded'), 'false');
});

test('clearing, clicking outside and leaving the search close the dropdown and cancel pending searches', async () => {
    const state = setup();
    state.type('customer');
    state.type('');
    assert.equal(state.dropdown.hidden, true);
    assert.equal(state.timers.size, 0);
    state.type('customer');
    state.document.fire('pointerdown', { target: new Element() });
    assert.equal(state.dropdown.hidden, true);
    state.type('customer');
    state.root.fire('focusout', { relatedTarget: new Element() });
    assert.equal(state.dropdown.hidden, true);
    assert.equal(state.timers.size, 0);
});

test('empty results and failures provide useful messages and typing retries', async () => {
    let fail = false;
    const state = setup(async () => {
        if (fail) throw new Error('offline');
        return response({});
    });
    state.type('missing');
    await state.runTimer();
    assert.match(state.status.textContent, /No matching/);
    fail = true;
    state.type('retry');
    await state.runTimer();
    assert.match(state.status.textContent, /use Filter/);
    fail = false;
    state.type('retry again');
    await state.runTimer();
    assert.match(state.status.textContent, /No matching/);
});

test('IME composition waits for a completed character before searching', async () => {
    const state = setup();
    state.input.fire('compositionstart');
    state.type('c');
    assert.equal(state.timers.size, 0);
    state.input.value = '车';
    state.input.fire('compositionend');
    await state.runTimer();
    assert.equal(state.requests[0].url.searchParams.get('search'), '车');
});
