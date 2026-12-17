import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/site-loading.js', import.meta.url), 'utf8');
const origin = 'https://example.test';

// Exercise browser event ordering and request lifetimes without introducing a DOM dependency.
class Target {
    listeners = new Map();
    addEventListener(type, callback, options = {}) {
        const entries = this.listeners.get(type) || [];
        entries.push({ callback, capture: options === true || Boolean(options.capture), once: Boolean(options.once) });
        this.listeners.set(type, entries);
    }
    removeEventListener(type, callback) {
        this.listeners.set(type, (this.listeners.get(type) || []).filter(entry => entry.callback !== callback));
    }
    dispatchEvent(event) {
        Object.defineProperty(event, 'target', { configurable: true, value: this });
        const path = [];
        for (let parent = this.parentNode; parent; parent = parent.parentNode) path.push(parent);
        let stopped = false;
        let immediate = false;
        event.stopPropagation = () => { stopped = true; };
        event.stopImmediatePropagation = () => { stopped = true; immediate = true; };
        const run = (target, capture) => {
            Object.defineProperty(event, 'currentTarget', { configurable: true, value: target });
            for (const entry of [...(target.listeners.get(event.type) || [])]) {
                if (entry.capture !== capture) continue;
                if (entry.once) target.removeEventListener(event.type, entry.callback);
                entry.callback.call(target, event);
                if (immediate) break;
            }
        };
        for (const ancestor of [...path].reverse()) {
            run(ancestor, true);
            if (stopped) return !event.defaultPrevented;
        }
        run(this, true);
        if (!immediate) run(this, false);
        if (event.bubbles && !stopped) for (const ancestor of path) {
            run(ancestor, false);
            if (stopped) break;
        }
        return !event.defaultPrevented;
    }
}

class Element extends Target {
    constructor(document, tagName) {
        super();
        Object.assign(this, {
            ownerDocument: document, tagName: tagName.toUpperCase(), nodeName: tagName.toUpperCase(),
            nodeType: 1, children: [], dataset: {}, attributes: {}, style: {}, className: '',
            hidden: false, disabled: false, inert: false, value: '', textContent: '', open: false, tabIndex: 0,
        });
        this.classList = {
            contains: name => this.className.split(/\s+/).includes(name),
            add: (...names) => { this.className = [...new Set([...this.className.split(/\s+/).filter(Boolean), ...names])].join(' '); },
            remove: (...names) => { this.className = this.className.split(/\s+/).filter(name => !names.includes(name)).join(' '); },
            toggle: (name, force) => {
                const enabled = force ?? !this.classList.contains(name);
                this.classList[enabled ? 'add' : 'remove'](name);
                return enabled;
            },
        };
    }
    get parentElement() { return this.parentNode instanceof Element ? this.parentNode : null; }
    get isConnected() { return this.ownerDocument.documentElement.contains(this); }
    get href() { return new URL(this.getAttribute('href') || '', this.ownerDocument.baseURI).href; }
    set href(value) { this.setAttribute('href', value); }
    get id() { return this.attributes.id || ''; }
    set id(value) { this.attributes.id = String(value); }
    setAttribute(name, value) {
        this.attributes[name] = String(value);
        if (name === 'class') this.className = String(value);
        else if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = String(value);
        else if (['type', 'name', 'target', 'method', 'action', 'formTarget', 'formMethod'].includes(name)) this[name] = String(value);
        else if (name === 'hidden') this.hidden = true;
        else if (name === 'disabled') this.disabled = true;
    }
    getAttribute(name) { return this.attributes[name] ?? null; }
    hasAttribute(name) { return Object.hasOwn(this.attributes, name); }
    removeAttribute(name) {
        delete this.attributes[name];
        if (name === 'hidden') this.hidden = false;
        if (name === 'disabled') this.disabled = false;
    }
    appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
    append(...children) { children.forEach(child => this.appendChild(child)); }
    contains(element) { return this === element || this.children.some(child => child.contains(element)); }
    remove() { this.parentNode.children = this.parentNode.children.filter(child => child !== this); this.parentNode = null; }
    focus() { this.ownerDocument.activeElement = this; }
    getClientRects() { return this.hidden ? [] : [{}]; }
    getBoundingClientRect() { return this.bounds || { top: 72, left: 280, right: 1280, bottom: 1600 }; }
    matches(selector) {
        return selector.split(',').some(part => {
            const item = part.trim();
            if (item.includes(':not([disabled])') && this.disabled) return false;
            if (item.includes(':not([hidden])') && this.hidden) return false;
            const simple = item.replace(/:not\([^)]*\)/g, '');
            const tag = simple.match(/^[a-z]+/i)?.[0];
            if (tag && tag.toUpperCase() !== this.tagName) return false;
            const className = simple.match(/\.([\w-]+)/)?.[1];
            if (className && !this.classList.contains(className)) return false;
            const id = simple.match(/#([\w-]+)/)?.[1];
            if (id && this.id !== id) return false;
            for (const match of simple.matchAll(/\[([\w-]+)(?:=["']?([^\]"']*)["']?)?\]/g)) {
                if (match[1] === 'open') { if (!this.open) return false; continue; }
                if (!this.hasAttribute(match[1])) return false;
                if (match[2] !== undefined && this.getAttribute(match[1]) !== match[2]) return false;
            }
            return true;
        });
    }
    closest(selector) { return this.matches(selector) ? this : this.parentElement?.closest(selector) || null; }
    querySelectorAll(selector) {
        return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    set innerHTML(markup) {
        this.children = [];
        const stack = [this];
        for (const token of markup.matchAll(/<\/?([a-z][\w-]*)\b([^>]*)>/gi)) {
            const [raw, tag, attrs] = token;
            if (raw.startsWith('</')) { if (stack.length > 1) stack.pop(); continue; }
            const child = this.ownerDocument.createElement(tag);
            for (const attr of attrs.matchAll(/([\w-]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g)) {
                child.setAttribute(attr[1], attr[2] ?? attr[3] ?? attr[4] ?? '');
            }
            stack.at(-1).appendChild(child);
            if (!['input', 'br', 'hr', 'img'].includes(tag.toLowerCase()) && !raw.endsWith('/>')) stack.push(child);
        }
    }
    showModal() { this.open = true; this.showModalCount = (this.showModalCount || 0) + 1; }
    close() { this.open = false; this.dispatchEvent(new Event('close')); }
}

const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
};

function setup() {
    let now = 1000;
    let nextTimer = 0;
    const timers = new Map();
    const schedule = (callback, delay = 0) => { const id = ++nextTimer; timers.set(id, { at: now + delay, callback }); return id; };
    const cancel = id => timers.delete(id);
    const document = new Target();
    class Form extends Element {
        constructor() { super(document, 'form'); this.method = 'post'; this.target = ''; this.submissions = []; }
        submit() { this.submissions.push({ programmatic: true }); }
        requestSubmit(submitter) {
            const event = new Event('submit', { bubbles: true, cancelable: true });
            Object.defineProperty(event, 'submitter', { value: submitter || null });
            this.dispatchEvent(event);
            if (!event.defaultPrevented) this.submissions.push({ submitter, name: submitter?.name, value: submitter?.value });
            return event;
        }
        checkValidity() { return true; }
        reportValidity() { return true; }
    }
    class Anchor extends Element { constructor() { super(document, 'a'); this.target = ''; } }
    class Button extends Element { constructor() { super(document, 'button'); this.type = 'button'; } }
    class Input extends Element { constructor() { super(document, 'input'); this.type = 'text'; } }
    class Dialog extends Element { constructor() { super(document, 'dialog'); } }
    const constructors = { form: Form, a: Anchor, button: Button, input: Input, dialog: Dialog };
    document.createElement = tag => constructors[tag] ? new constructors[tag]() : new Element(document, tag);
    document.documentElement = document.createElement('html');
    document.documentElement.parentNode = document;
    document.documentElement.style.overflow = 'auto';
    document.body = document.documentElement.appendChild(document.createElement('body'));
    document.body.style.overflow = 'auto';
    const sidebar = document.body.appendChild(document.createElement('aside'));
    sidebar.id = 'gatewaySidebar';
    const region = document.body.appendChild(document.createElement('main'));
    region.setAttribute('data-loading-region', '');
    document.readyState = 'complete';
    document.baseURI = `${origin}/lto/42`;
    document.querySelectorAll = selector => document.documentElement.querySelectorAll(selector);
    document.querySelector = selector => document.querySelectorAll(selector)[0] || null;
    document.getElementById = id => document.querySelector(`#${id}`);
    document.contains = element => document.documentElement.contains(element);
    const requests = [];
    const window = new Target();
    Object.assign(window, {
        document, location: new URL(document.baseURI), innerWidth: 1280, innerHeight: 800, setTimeout: schedule, clearTimeout: cancel,
        requestAnimationFrame: callback => schedule(callback), HTMLElement: Element, HTMLFormElement: Form,
        HTMLDialogElement: Dialog, HTMLAnchorElement: Anchor, HTMLButtonElement: Button, HTMLInputElement: Input,
        queueMicrotask,
        fetch: (input, init) => { const pending = deferred(); requests.push({ input, init, ...pending }); return pending.promise; },
    });
    document.parentNode = window;
    class Clock extends Date { static now() { return now; } }
    const context = {
        window, document, location: window.location, HTMLElement: Element, Element, HTMLFormElement: Form,
        HTMLDialogElement: Dialog, HTMLAnchorElement: Anchor, HTMLButtonElement: Button, HTMLInputElement: Input,
        Node: { ELEMENT_NODE: 1 }, Event, URL, Request, Response, Headers, Promise, WeakMap, WeakSet,
        setTimeout: schedule, clearTimeout: cancel, requestAnimationFrame: callback => schedule(callback),
        queueMicrotask, Date: Clock, performance: { now: () => now }, console,
    };
    vm.runInNewContext(source, context);
    const microtasks = async () => { for (let count = 0; count < 8; count++) await Promise.resolve(); };
    const advance = async (milliseconds = 0) => {
        const end = now + milliseconds;
        await microtasks();
        for (;;) {
            const entry = [...timers.entries()].filter(([, timer]) => timer.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
            if (!entry) break;
            now = entry[1].at;
            timers.delete(entry[0]);
            entry[1].callback();
            await microtasks();
        }
        now = end;
        await microtasks();
    };
    const create = (tag, attributes = {}, parent = region) => {
        const element = parent.appendChild(document.createElement(tag));
        Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
        return element;
    };
    const click = (element, values = {}) => {
        const event = new Event('click', { bubbles: true, cancelable: true });
        Object.assign(event, { button: 0, detail: 1, ...values });
        element.dispatchEvent(event);
        return event;
    };
    const form = (attributes = {}, parent = region) => {
        const form = create('form', { method: 'post', action: `${origin}/lto/42`, ...attributes }, parent);
        const submitter = create('button', { type: 'submit', name: 'intent' }, form);
        submitter.value = 'save';
        submitter.form = form;
        return { form, submitter };
    };
    const response = (body = Promise.resolve({ success: true }), values = {}) => ({
        ok: true, status: 200, headers: new Headers(),
        json: () => body, text: () => body, blob: () => body, arrayBuffer: () => body, formData: () => body,
        ...values,
    });
    return { window, document, region, sidebar, create, click, form, requests, response, advance, api: window.GLSLoading };
}

test('rapid repeat actions run once, independent controls remain usable, and actions recover', async () => {
    const state = setup();
    const first = state.create('button');
    const second = state.create('button');
    let actions = 0;
    [first, second].forEach(button => button.addEventListener('click', () => actions++));
    assert.equal(state.click(first).defaultPrevented, false);
    assert.equal(state.click(first).defaultPrevented, true);
    assert.equal(state.click(second).defaultPrevented, false);
    assert.equal(actions, 2);
    await state.advance(501);
    assert.equal(state.click(first).defaultPrevented, false);
    assert.equal(actions, 3);
});

test('sidebar links, menu toggles and logout never acquire loading or repeat-click guards', async () => {
    const state = setup();
    const link = state.create('a', { href: '/dashboard' }, state.sidebar);
    const toggle = state.create('button', { id: 'mobileMenuButton' }, state.document.body);
    for (const control of [link, toggle]) {
        assert.equal(state.click(control).defaultPrevented, false);
        assert.equal(state.click(control).defaultPrevented, false);
        assert.equal(control.hasAttribute('data-gls-loading'), false);
    }
    assert.equal(state.api.busy, false);
    assert.equal(state.api.leaving, true);
    state.api.reset();
    assert.equal(state.api.leaving, false);
    const { form, submitter } = state.form({}, state.sidebar);
    form.requestSubmit(submitter);
    assert.equal(state.api.busy, false);
    const action = state.create('button');
    const release = state.api.begin('Saving...', action);
    assert.equal(state.click(link).defaultPrevented, false);
    assert.equal(state.click(toggle).defaultPrevented, false);
    assert.equal(form.requestSubmit(submitter).defaultPrevented, false);
    assert.equal(submitter.hasAttribute('data-gls-loading'), false);
    assert.equal(state.click(action).defaultPrevented, true);
    release();
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('pending saves show loading on the clicked tab button and clean up without altering sidebar focus', async () => {
    const state = setup();
    const action = state.create('button');
    const sidebarLink = state.create('a', { href: '/rfp/timeline' }, state.sidebar);
    state.click(action);
    const pending = state.window.fetch('/save', { method: 'POST' });
    assert.equal(action.getAttribute('data-gls-loading'), 'true');
    assert.equal(sidebarLink.hasAttribute('data-gls-loading'), false);
    sidebarLink.focus();
    state.requests[0].resolve(state.response());
    await (await pending).json();
    await state.advance();
    assert.equal(action.hasAttribute('data-gls-loading'), false);
    assert.equal(state.document.activeElement, sidebarLink);
    assert.equal(state.document.querySelector('dialog'), null);
});

test('typing, file choice, checkboxes, selections, and modified clicks do not acquire action locks', () => {
    const state = setup();
    const controls = ['text', 'file', 'checkbox'].map(type => state.create('input', { type }));
    controls.push(state.create('select'), state.create('textarea'));
    for (const control of controls) {
        assert.equal(state.click(control).defaultPrevented, false);
        assert.equal(state.click(control).defaultPrevented, false);
    }
    const link = state.create('a', { href: '/lto' });
    assert.equal(state.click(link, { ctrlKey: true }).defaultPrevented, false);
    assert.equal(state.click(link, { ctrlKey: true }).defaultPrevented, false);
    assert.equal(state.api.busy, false);
});

test('full page navigation blocks duplicate actions until back or forward restores the page', async () => {
    const state = setup();
    const link = state.create('a', { href: '/lto?page=2' });
    const button = state.create('button');
    let actions = 0;
    button.addEventListener('click', () => actions++);
    state.click(link);
    await state.advance();
    assert.equal(state.api.busy, true);
    assert.equal(state.click(button).defaultPrevented, true);
    assert.equal(actions, 0);
    state.window.dispatchEvent(new Event('pageshow'));
    assert.equal(state.api.busy, false);
    assert.equal(state.click(button).defaultPrevented, false);
    assert.equal(actions, 1);
});

test('downloads, new tabs, hash changes and custom click actions do not start navigation loading', async () => {
    const state = setup();
    const links = [
        state.create('a', { href: '#registration' }),
        state.create('a', { href: '/lto', target: '_blank' }),
        state.create('a', { href: '/download', download: '' }),
        state.create('a', { href: 'https://other.test/lto' }),
        state.create('a', { href: '/export' }, state.create('div', { 'data-loading-skip': '' })),
    ];
    const custom = state.create('a', { href: '/lto/create' });
    custom.addEventListener('click', event => event.preventDefault());
    links.push(custom);
    for (const link of links) state.click(link);
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('download and preview opt-outs still suppress accidental repeat clicks', () => {
    const state = setup();
    const container = state.create('div', { 'data-loading-skip': '' });
    const download = state.create('a', { href: '/download/document' }, container);
    let downloads = 0;
    download.addEventListener('click', () => downloads++);
    state.click(download);
    assert.equal(state.click(download).defaultPrevented, true);
    assert.equal(downloads, 1);
    assert.equal(state.api.busy, false);
});

test('native form loading preserves the clicked submit button and blocks a second submission', async () => {
    const state = setup();
    const { form, submitter } = state.form();
    form.requestSubmit(submitter);
    await state.advance();
    assert.equal(state.api.busy, true);
    assert.equal(submitter.disabled, false);
    assert.equal(form.submissions.length, 1);
    assert.equal(form.submissions[0].name, 'intent');
    assert.equal(form.submissions[0].value, 'save');
    assert.equal(form.requestSubmit(submitter).defaultPrevented, true);
    assert.equal(form.submissions.length, 1);
});

test('canceled validation or confirmation can resume with requestSubmit without getting stuck', async () => {
    const state = setup();
    const { form, submitter } = state.form();
    let approved = false;
    form.addEventListener('submit', event => { if (!approved) event.preventDefault(); });
    assert.equal(form.requestSubmit(submitter).defaultPrevented, true);
    await state.advance();
    assert.equal(state.api.busy, false);
    approved = true;
    form.requestSubmit(submitter);
    await state.advance();
    assert.equal(state.api.busy, true);
    assert.equal(form.submissions.length, 1);
});

test('programmatic submit is guarded and form targets keep new windows and dialog forms usable', async () => {
    const state = setup();
    for (const attributes of [{ target: '_blank' }, { method: 'dialog' }]) {
        const { form, submitter } = state.form(attributes);
        form.requestSubmit(submitter);
        await state.advance();
        assert.equal(state.api.busy, false);
    }
    const { form } = state.form();
    form.submit();
    form.submit();
    assert.equal(form.submissions.length, 1);
    assert.equal(state.api.busy, true);
    state.api.reset();
    form.submit();
    assert.equal(form.submissions.length, 2);
});

test('action forms inside an existing native dialog cannot submit twice', async () => {
    const state = setup();
    const modal = state.create('dialog', { id: 'delete-profile-modal' });
    const { form, submitter } = state.form({}, modal);
    modal.showModal();
    form.requestSubmit(submitter);
    await state.advance();
    assert.equal(state.api.busy, true);
    assert.equal(submitter.getAttribute('data-gls-loading'), 'true');
    assert.equal(state.document.getElementById('gls-loading-dialog'), null);
    assert.equal(form.requestSubmit(submitter).defaultPrevented, true);
    assert.equal(form.submissions.length, 1);
    assert.equal(submitter.disabled, false);
});

test('submit button formtarget and formmethod overrides do not lock this page', async () => {
    const state = setup();
    for (const [name, value] of [['formtarget', '_blank'], ['formmethod', 'dialog']]) {
        const { form, submitter } = state.form();
        submitter.setAttribute(name, value);
        form.requestSubmit(submitter);
        await state.advance();
        assert.equal(state.api.busy, false);
    }
});

test('loading stays on the upload action without creating a dialog or blocking sidebar controls', async () => {
    const state = setup();
    const action = state.create('button');
    const sidebarControl = state.create('button', {}, state.sidebar);
    let decisions = 0;
    sidebarControl.addEventListener('click', () => decisions++);
    const release = state.api.begin('Uploading documents...', action);
    await state.advance(200);
    assert.equal(state.api.busy, true);
    assert.equal(state.document.getElementById('gls-loading-dialog'), null);
    assert.equal(action.getAttribute('data-gls-loading'), 'true');
    assert.equal(state.click(sidebarControl).defaultPrevented, false);
    assert.equal(decisions, 1);
    assert.equal(state.click(state.create('button')).defaultPrevented, true);
    release();
    await state.advance();
    assert.equal(action.hasAttribute('data-gls-loading'), false);
    assert.equal(state.api.busy, false);
});

test('system and registration validation dialogs can handle errors during a pending operation', () => {
    const state = setup();
    const release = state.api.begin('Saving documents...');
    for (const className of ['gls-system-dialog', 'rfp-validation-modal']) {
        const modal = state.create('dialog', { class: className });
        const button = state.create('button', {}, modal);
        let handled = false;
        button.addEventListener('click', () => { handled = true; });
        modal.showModal();
        assert.equal(state.click(button).defaultPrevented, false);
        assert.equal(handled, true);
        modal.close();
    }
    assert.equal(state.api.busy, true);
    release();
});

test('button loading preserves focus, scrolling, content access semantics and the original button value', () => {
    const state = setup();
    const opener = state.create('button');
    opener.focus();
    opener.value = 'save';
    const release = state.api.begin('Saving...', opener);
    assert.equal(opener.getAttribute('data-gls-loading'), 'true');
    assert.equal(opener.getAttribute('aria-busy'), 'true');
    assert.equal(opener.disabled, false);
    assert.equal(opener.value, 'save');
    assert.equal(state.document.getElementById('gls-loading-dialog'), null);
    assert.equal(state.document.documentElement.style.overflow, 'auto');
    assert.equal(state.document.activeElement, opener);
    assert.equal(state.api.busy, true);
    release();
    assert.equal(opener.hasAttribute('data-gls-loading'), false);
    assert.equal(opener.hasAttribute('aria-busy'), false);
    assert.equal(state.document.documentElement.style.overflow, 'auto');
    assert.equal(state.document.activeElement, opener);
});

test('manual operation locks are counted independently and release callbacks are idempotent', async () => {
    const state = setup();
    const first = state.api.begin('Saving first vehicle...');
    const second = state.api.begin('Saving second vehicle...');
    first();
    first();
    await state.advance();
    assert.equal(state.api.busy, true);
    second();
    await state.advance();
    assert.equal(state.api.busy, false);
    assert.equal(state.document.getElementById('gls-loading-dialog'), null);
});

test('mutating requests remain locked while their response body is consumed', async () => {
    const state = setup();
    const body = deferred();
    const pending = state.window.fetch('/registration/upload', { method: 'POST' });
    assert.equal(state.api.busy, true);
    state.requests[0].resolve(state.response(body.promise));
    const response = await pending;
    const parsed = response.json();
    await state.advance();
    assert.equal(state.api.busy, true);
    body.resolve({ success: true });
    assert.deepEqual(await parsed, { success: true });
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('file exports and other response readers stay protected until the body completes', async () => {
    for (const reader of ['blob', 'text', 'arrayBuffer', 'formData']) {
        const state = setup();
        const body = deferred();
        const pending = state.window.fetch(new Request(`${origin}/export/table`, { method: 'POST' }));
        assert.equal(state.api.busy, true);
        state.requests[0].resolve(state.response(body.promise));
        const response = await pending;
        const data = response[reader]();
        await state.advance();
        assert.equal(state.api.busy, true, reader);
        body.resolve('exported body');
        assert.equal(await data, 'exported body');
        await state.advance();
        assert.equal(state.api.busy, false, reader);
    }
});

test('a completed export can trigger its programmatic download before the request lock releases', async () => {
    const state = setup();
    const pending = state.window.fetch('/export/table', { method: 'POST' });
    state.requests[0].resolve(state.response(Promise.resolve('export contents')));
    await (await pending).blob();
    assert.equal(state.api.busy, true);
    const download = state.create('a', { href: 'blob:https://example.test/export', download: 'vehicles.xlsx' });
    const otherAction = state.create('button');
    let downloads = 0;
    let otherActions = 0;
    download.addEventListener('click', () => downloads++);
    otherAction.addEventListener('click', () => otherActions++);
    const event = state.click(download);
    assert.equal(event.isTrusted, false);
    assert.equal(event.defaultPrevented, false);
    assert.equal(downloads, 1);
    assert.equal(state.click(otherAction).defaultPrevented, true);
    assert.equal(otherActions, 0);
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('search, background preferences, explicit opt-outs and cross-origin fetch stay interactive', () => {
    const state = setup();
    const requests = [
        ['/search?q=Honda'],
        ['/search', { method: 'HEAD' }],
        ['/search', { method: 'OPTIONS' }],
        ['/table/preferences', { method: 'PATCH', keepalive: true }],
        ['/background/save', { method: 'POST', glsLoading: false }],
        ['https://external.test/save', { method: 'POST' }],
    ];
    requests.forEach(args => state.window.fetch(...args));
    assert.equal(state.requests.length, requests.length);
    assert.equal(state.api.busy, false);
});

test('one rejected request cannot unlock another in-flight mutation', async () => {
    const state = setup();
    const first = state.window.fetch('/registration/one', { method: 'POST' });
    const second = state.window.fetch('/registration/two', { method: 'PATCH' });
    state.requests[0].reject(new Error('Connection interrupted'));
    await assert.rejects(first, /Connection interrupted/);
    await state.advance();
    assert.equal(state.api.busy, true);
    state.requests[1].resolve(state.response());
    await (await second).json();
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('body parsing errors and responses with unread bodies release their locks', async () => {
    const state = setup();
    const body = deferred();
    const pending = state.window.fetch('/registration/upload', { method: 'POST' });
    state.requests[0].resolve(state.response(body.promise, { ok: false, status: 422 }));
    const response = await pending;
    const parsed = response.json();
    body.reject(new Error('Invalid JSON response'));
    await assert.rejects(parsed, /Invalid JSON response/);
    await state.advance();
    assert.equal(state.api.busy, false);
    const unread = state.window.fetch('/registration/undo', { method: 'DELETE' });
    state.requests[1].resolve(state.response());
    await unread;
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('history navigation API locks once and resets when a saved page is restored', () => {
    const state = setup();
    assert.equal(state.api.navigation('Returning to the vehicle list...'), true);
    assert.equal(state.api.navigation(), false);
    state.window.dispatchEvent(new Event('pageshow'));
    assert.equal(state.api.busy, false);
    assert.equal(state.api.navigation(), true);
});

test('a canceled beforeunload warning releases navigation while preserving an ongoing mutation', async () => {
    const state = setup();
    state.window.addEventListener('beforeunload', event => event.preventDefault());
    state.api.navigation('Leaving this page...');
    const canceled = new Event('beforeunload', { cancelable: true });
    state.window.dispatchEvent(canceled);
    assert.equal(canceled.defaultPrevented, true);
    await state.advance();
    assert.equal(state.api.busy, false);
    assert.equal(state.document.getElementById('gls-loading-dialog'), null);

    const pending = state.window.fetch('/registration/upload', { method: 'POST' });
    assert.equal(state.api.navigation('Leaving this page...'), true);
    state.window.dispatchEvent(new Event('beforeunload', { cancelable: true }));
    await state.advance();
    assert.equal(state.api.busy, true);
    state.requests[0].resolve(state.response());
    await (await pending).json();
    await state.advance();
    assert.equal(state.api.busy, false);
});

test('checkboxes and row resizers inside clickable rows do not acquire repeat-click locks and row loading targets the row itself', () => {
    const state = setup();
    const row = state.create('tr', { 'data-row-href': '/lto/7?section=vehicle' });
    const cell = state.create('td', { 'data-unit-selection-cell': '' }, row);
    const checkbox = state.create('input', { type: 'checkbox' }, cell);
    const resizer = state.create('span', { 'data-row-resizer': '' }, cell);
    const actionsCell = state.create('td', {}, row);
    const editLink = state.create('a', { href: '/lto/7/edit' }, actionsCell);
    const textCell = state.create('td', {}, row);

    // Rapid checkbox and resizer clicks inside a clickable row are never blocked
    assert.equal(state.click(checkbox).defaultPrevented, false);
    assert.equal(state.click(checkbox).defaultPrevented, false);
    assert.equal(state.click(resizer).defaultPrevented, false);
    assert.equal(state.click(resizer).defaultPrevented, false);
    assert.equal(state.click(cell).defaultPrevented, false);
    assert.equal(state.click(cell).defaultPrevented, false);

    // Clicking the row marks the TR itself as loading, not an unrelated nested edit link
    assert.equal(state.click(textCell).defaultPrevented, false);
    assert.equal(state.api.navigation('Loading...', row), true);
    assert.equal(row.getAttribute('data-gls-loading'), 'true');
    assert.equal(editLink.hasAttribute('data-gls-loading'), false);
});

test('PDF, export, and download links and forms never lock the page in a loading loop', async () => {
    const state = setup();
    const downloadLinks = [
        state.create('a', { href: '/lto/11/receipt/pdf?download=1' }),
        state.create('a', { href: '/rfp/5/export' }),
        state.create('a', { href: '/lto/11/imported-registration-undo/3/download' }),
        state.create('a', { href: '/customer-transmittals/4/signed-scan?download=1' }),
    ];
    for (const link of downloadLinks) {
        state.click(link);
        await state.advance();
        assert.equal(state.api.busy, false, link.getAttribute('href'));
        assert.equal(link.hasAttribute('data-gls-loading'), false, link.getAttribute('href'));
    }

    // Programmatic POST download form (like dealer draft receipt PDF) must not lock the page
    const trigger = state.create('a', { href: '/lto/11/receipt/pdf?download=1', 'data-loading-skip': '' });
    state.click(trigger);
    const pdfForm = state.create('form', { method: 'post', action: `${origin}/lto/11/receipt/pdf?download=1`, target: '_self' });
    pdfForm.submit();
    await state.advance();
    assert.equal(pdfForm.submissions.length, 1);
    assert.equal(state.api.busy, false);
    assert.equal(trigger.hasAttribute('data-gls-loading'), false);

    // Explicit data-loading-skip form submission must also never lock the page
    const skipForm = state.create('form', { method: 'post', action: `${origin}/admin/database-backup`, target: '_self', 'data-loading-skip': '' });
    skipForm.submit();
    await state.advance();
    assert.equal(skipForm.submissions.length, 1);
    assert.equal(state.api.busy, false);
});

test('document viewer Close and X buttons remain clickable even while a background request is in flight', async () => {
    const state = setup();
    const release = state.api.begin('Checking document...');
    assert.equal(state.api.busy, true);

    const modal = state.create('div', { class: 'gls-modal no-print document-viewer open' });
    const closeX = state.create('button', { type: 'button', class: 'modal-close', 'data-viewer-close': '' }, modal);
    const closeBtn = state.create('button', { type: 'button', class: 'btn btn-secondary btn-sm', 'data-viewer-close': '' }, modal);
    const exemptClose = state.create('button', { type: 'button', class: 'btn btn-secondary btn-sm', 'data-viewer-close': '', 'data-loading-exempt': '' }, modal);

    assert.equal(state.click(closeX).defaultPrevented, false);
    assert.equal(state.click(closeBtn).defaultPrevented, false);
    assert.equal(state.click(exemptClose).defaultPrevented, false);

    release();
    assert.equal(state.api.busy, false);
});
