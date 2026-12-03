import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/system-dialogs.js', import.meta.url), 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

// A small DOM harness exercises events and native-dialog lifecycle without a browser dependency.
class Target {
    listeners = new Map();
    addEventListener(type, callback, options = {}) {
        const listeners = this.listeners.get(type) || [];
        listeners.push({ callback, capture: options === true || Boolean(options.capture), once: Boolean(options.once) });
        this.listeners.set(type, listeners);
    }
    removeEventListener(type, callback) {
        this.listeners.set(type, (this.listeners.get(type) || []).filter(entry => entry.callback !== callback));
    }
    dispatchEvent(event) {
        Object.defineProperty(event, 'target', { configurable: true, value: this });
        const path = [];
        for (let ancestor = this.parentNode; ancestor; ancestor = ancestor.parentNode) path.push(ancestor);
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
    constructor(document, tagName = 'div') {
        super();
        Object.assign(this, {
            ownerDocument: document, tagName: tagName.toUpperCase(), nodeName: tagName.toUpperCase(),
            children: [], dataset: {}, attributes: {}, style: {}, hidden: false, disabled: false,
            value: '', textContent: '', className: '', tabIndex: 0, open: false,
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
    get isConnected() { return this.ownerDocument.body.contains(this); }
    setAttribute(name, value) {
        this.attributes[name] = String(value);
        if (name === 'class') this.className = String(value);
        else if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = String(value);
        else if (['id', 'type', 'name'].includes(name)) this[name] = String(value);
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
    focus() { this.ownerDocument.activeElement = this; }
    select() { this.selected = true; }
    reportValidity() { return !(this.required && this.value === ''); }
    getClientRects() { return this.hidden ? [] : [{}]; }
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
                if (!this.hasAttribute(match[1])) return false;
                if (match[2] !== undefined && this.getAttribute(match[1]) !== match[2]) return false;
            }
            return true;
        });
    }
    closest(selector) { return this.matches(selector) ? this : this.parentNode?.closest?.(selector) || null; }
    querySelectorAll(selector) {
        return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]);
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    set innerHTML(markup) {
        this.children = [];
        this.markup = markup;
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
    get innerHTML() { return this.markup || ''; }
    click() { this.dispatchEvent(new Event('click', { bubbles: true, cancelable: true })); }
    showModal() { this.open = true; this.showModalCount = (this.showModalCount || 0) + 1; }
    close() { this.open = false; this.dispatchEvent(new Event('close')); }
}

class Form extends Element {
    constructor(document) {
        super(document, 'form');
        this.submissions = [];
        this.submitEvents = [];
    }
    requestSubmit(submitter) {
        const event = new Event('submit', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'submitter', { value: submitter || null });
        this.submitEvents.push(event);
        this.dispatchEvent(event);
        if (!event.defaultPrevented) this.submissions.push(submitter || null);
        return event;
    }
}

function setup() {
    const document = new Target();
    document.readyState = 'complete';
    document.createElement = tag => tag === 'form' ? new Form(document) : new Element(document, tag);
    document.documentElement = document.createElement('html');
    document.documentElement.parentNode = document;
    document.body = document.documentElement.appendChild(document.createElement('body'));
    document.body.style.overflow = 'auto';
    document.querySelector = selector => document.documentElement.querySelector(selector);
    document.querySelectorAll = selector => document.documentElement.querySelectorAll(selector);
    document.getElementById = id => document.querySelector(`#${id}`);
    document.contains = element => document.documentElement.contains(element);
    const trigger = document.body.appendChild(document.createElement('button'));
    trigger.focus();
    const window = { document, HTMLElement: Element, HTMLFormElement: Form, setTimeout, clearTimeout, requestAnimationFrame: callback => callback() };
    vm.runInNewContext(source, {
        window, document, HTMLElement: Element, HTMLFormElement: Form,
        HTMLDialogElement: Element, HTMLButtonElement: Element, HTMLInputElement: Element,
        Event, Promise, WeakMap, WeakSet, setTimeout, clearTimeout,
        requestAnimationFrame: callback => callback(), queueMicrotask,
    });
    const control = name => document.querySelector(`[data-system-dialog-${name}]`);
    const dialog = () => document.querySelector('dialog');
    const key = (key, target = document.activeElement, shiftKey = false) => {
        const event = new Event('keydown', { bubbles: true, cancelable: true });
        Object.assign(event, { key, shiftKey });
        target.dispatchEvent(event);
        return event;
    };
    const form = (message = 'Delete this record?') => {
        const form = document.body.appendChild(document.createElement('form'));
        form.setAttribute('data-confirm', message);
        const submitter = form.appendChild(document.createElement('button'));
        submitter.type = 'submit';
        submitter.name = 'action';
        submitter.value = 'delete';
        submitter.form = form;
        return { form, submitter };
    };
    return { document, window, trigger, control, dialog, key, form, api: window.GLSDialog };
}

test('dialog safely renders untrusted messages and restores focus after dismissal', async () => {
    const state = setup();
    const message = '<img src=x onerror=alert(1)>\nKeep this as text.';
    const result = state.api.alert(message, { title: '<b>Notice</b>', confirmText: 'Understood' });
    assert.equal(state.dialog().open, true);
    assert.equal(state.dialog().showModalCount, 1);
    assert.equal(state.api.active, true);
    assert.equal(state.control('message').textContent, message);
    assert.equal(state.control('message').children.length, 0);
    assert.equal(state.control('title').textContent, '<b>Notice</b>');
    assert.equal(state.control('confirm').textContent, 'Understood');
    assert.equal(state.document.body.style.overflow, 'hidden');
    state.control('confirm').click();
    assert.equal(await result, undefined);
    assert.equal(state.dialog().open, false);
    assert.equal(state.api.active, false);
    assert.equal(state.document.activeElement, state.trigger);
    assert.equal(state.document.body.style.overflow, 'auto');
});

test('queued confirmations display one at a time and resolve cancellation independently', async () => {
    const state = setup();
    const first = state.api.confirm('First action?');
    const second = state.api.confirm('Second action?');
    assert.equal(state.control('message').textContent, 'First action?');
    state.control('cancel').click();
    assert.equal(await first, false);
    await settle();
    assert.equal(state.control('message').textContent, 'Second action?');
    assert.equal(state.dialog().open, true);
    state.control('confirm').click();
    assert.equal(await second, true);
    assert.equal(state.document.activeElement, state.trigger);
});

test('header-only confirmation hides its empty body and restores the next dialog message', async () => {
    const state = setup();
    const confirmation = state.api.confirm('', {
        title: 'Physical Plate Available?', confirmText: 'Confirm', cancelText: 'Keep previous value',
    });
    const notice = state.api.alert('The physical plate answer was saved.');
    assert.equal(state.control('title').textContent, 'Physical Plate Available?');
    assert.equal(state.control('message').hidden, true);
    assert.equal(state.control('body').hidden, true);
    assert.equal(state.dialog().getAttribute('aria-describedby'), null);
    assert.equal(state.control('confirm').textContent, 'Confirm');
    assert.equal(state.control('cancel').hidden, false);
    assert.equal(state.control('cancel').textContent, 'Keep previous value');

    state.control('confirm').click();
    assert.equal(await confirmation, true);
    assert.equal(state.control('message').hidden, false);
    assert.equal(state.control('body').hidden, false);
    assert.equal(state.control('message').textContent, 'The physical plate answer was saved.');
    assert.equal(state.dialog().getAttribute('aria-describedby'), 'gls-system-dialog-message');
    state.control('confirm').click();
    await notice;
});

test('blank-message prompts keep the input field visible and usable', async () => {
    const state = setup();
    const response = state.api.prompt('  ', { title: 'Enter a note', inputLabel: 'Note' });
    assert.equal(state.control('message').hidden, true);
    assert.equal(state.control('body').hidden, false);
    assert.equal(state.control('field').hidden, false);
    assert.equal(state.control('label').textContent, 'Note');
    assert.equal(state.document.activeElement, state.control('input'));
    assert.equal(state.dialog().getAttribute('aria-describedby'), null);
    state.control('input').value = 'Plate received';
    state.control('confirm').click();
    assert.equal(await response, 'Plate received');
});

test('Escape and native dialog cancellation safely cancel pending confirmation and prompt', async () => {
    const state = setup();
    const confirmation = state.api.confirm('Remove record?');
    state.key('Escape');
    assert.equal(await confirmation, false);
    const prompt = state.api.prompt('Reason for removal?');
    await settle();
    state.control('input').value = 'Discarded value';
    const cancel = new Event('cancel', { cancelable: true });
    state.dialog().dispatchEvent(cancel);
    assert.equal(await prompt, null);
    assert.equal(cancel.defaultPrevented, true);
    assert.equal(state.dialog().open, false);
});

test('prompt returns the entered text, including an intentionally empty value', async () => {
    const state = setup();
    const first = state.api.prompt('Enter a note');
    state.control('input').value = '  Keep exact whitespace  ';
    state.key('Enter', state.control('input'));
    assert.equal(await first, '  Keep exact whitespace  ');
    const second = state.api.prompt('Optional note');
    await settle();
    state.control('input').value = '';
    state.control('confirm').click();
    assert.equal(await second, '');
});

test('a required prompt stays open until valid and external closure settles as cancellation', async () => {
    const state = setup();
    const response = state.api.prompt('Required reason', { required: true });
    state.control('confirm').click();
    await settle();
    assert.equal(state.api.active, true);
    assert.equal(state.dialog().open, true);
    state.dialog().close();
    assert.equal(await response, null);
    assert.equal(state.api.active, false);
    assert.equal(state.document.activeElement, state.trigger);
});

test('keyboard focus wraps inside the dialog while underlying modal handlers stay idle', async () => {
    const state = setup();
    let underlyingKeys = 0;
    state.document.addEventListener('keydown', () => { underlyingKeys++; });
    const response = state.api.confirm('Continue?');
    assert.equal(state.document.activeElement, state.control('cancel'));
    state.control('confirm').focus();
    assert.equal(state.key('Tab').defaultPrevented, true);
    assert.equal(state.document.activeElement, state.control('close'));
    assert.equal(state.key('Tab', state.control('close'), true).defaultPrevented, true);
    assert.equal(state.document.activeElement, state.control('confirm'));
    state.key('Escape');
    assert.equal(await response, false);
    assert.equal(underlyingKeys, 0);
});

test('declining a confirmed form prevents submission and another attempt can succeed', async () => {
    const state = setup();
    const { form, submitter } = state.form();
    form.setAttribute('data-confirm-title', 'Delete vehicle');
    form.setAttribute('data-confirm-accept', 'Delete');
    form.setAttribute('data-confirm-cancel', 'Keep vehicle');
    assert.equal(form.requestSubmit(submitter).defaultPrevented, true);
    assert.equal(state.control('title').textContent, 'Delete vehicle');
    assert.equal(state.control('confirm').textContent, 'Delete');
    assert.equal(state.control('cancel').textContent, 'Keep vehicle');
    state.control('cancel').click();
    await settle();
    assert.equal(form.submissions.length, 0);
    assert.equal(form.submitEvents.length, 1);
    form.requestSubmit(submitter);
    state.control('confirm').click();
    await settle();
    assert.equal(form.submissions.length, 1);
    assert.equal(form.submissions[0], submitter);
    assert.equal(form.submitEvents.length, 3);
    assert.equal(state.api.active, false);
});

test('repeated submits while confirmation is pending produce one dialog and one accepted submission', async () => {
    const state = setup();
    const { form, submitter } = state.form();
    form.requestSubmit(submitter);
    form.requestSubmit(submitter);
    state.control('confirm').click();
    await settle();
    assert.equal(form.submissions.length, 1);
    assert.equal(form.submissions[0], submitter);
    assert.equal(state.dialog().showModalCount, 1);
    assert.equal(state.dialog().open, false);
    assert.equal(state.api.active, false);
});

test('confirmation preserves normal submit validation listeners on the accepted retry', async () => {
    const state = setup();
    const { form, submitter } = state.form();
    let validationRuns = 0;
    form.addEventListener('submit', event => { validationRuns++; event.preventDefault(); });
    form.requestSubmit(submitter);
    state.control('confirm').click();
    await settle();
    assert.equal(validationRuns, 1);
    assert.equal(form.submissions.length, 0);
    assert.equal(state.api.active, false);
});

test('password-protected actions require a masked password and allow cancellation', async () => {
    const state = setup();
    const { form, submitter } = state.form();
    form.setAttribute('data-confirm-password', '');
    form.requestSubmit(submitter);
    state.control('confirm').click();
    await settle();
    assert.equal(state.control('input').type, 'password');
    state.control('cancel').click();
    await settle();
    assert.equal(form.submissions.length, 0);
    form.requestSubmit(submitter);
    state.control('confirm').click();
    await settle();
    state.control('input').value = 'secret';
    state.control('confirm').click();
    await settle();
    assert.equal(form.submissions.length, 1);
    assert.equal(form.children.find(input => input.name === 'password').value, 'secret');
    assert.equal(state.control('input').value, '');
});
