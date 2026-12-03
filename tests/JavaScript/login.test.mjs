import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/login.js', import.meta.url), 'utf8');

function fixture(fetcher = async () => ({ ok: true, json: async () => ({ token: 'fresh-token' }) })) {
    const token = { value: 'stale-token' }, meta = { content: 'stale-token' };
    const button = { textContent: 'Log in', disabled: false }, feedback = { hidden: true };
    const calls = [], listeners = {}, navigations = [], timers = new Map();
    const form = {
        dataset: { csrfUrl: '/GLPS/public/login/csrf-token' },
        login: 'someone@example.test', password: 'secret', remember: true, submissions: 0,
        querySelector: selector => selector.includes('_token') ? token : button,
        addEventListener: (name, callback) => { listeners[name] = callback; },
    };
    const window = {
        location: { origin: 'https://example.test', assign: url => navigations.push(url) },
        addEventListener: (name, callback) => { listeners[name] = callback; },
    };
    vm.runInNewContext(script, {
        document: {
            querySelector: selector => selector.includes('meta') ? meta : form,
            getElementById: () => feedback,
        },
        window, URL, AbortController,
        HTMLFormElement: { prototype: { submit() { this.submissions += 1; } } },
        setTimeout: callback => { timers.set(1, callback); return 1; },
        clearTimeout: id => timers.delete(id),
        fetch: (url, options) => { calls.push({ url, options }); return fetcher(url, options); },
    });
    return { form, token, meta, button, feedback, calls, navigations, timers,
        submit: () => listeners.submit({ preventDefault() {} }), pageshow: () => listeners.pageshow() };
}

test('login refreshes the token in the same session before submitting existing credentials', async () => {
    const f = fixture();
    await f.submit();

    assert.equal(f.calls[0].url, '/GLPS/public/login/csrf-token');
    assert.equal(f.calls[0].options.credentials, 'same-origin');
    assert.equal(f.calls[0].options.cache, 'no-store');
    assert.equal(f.calls[0].options.headers.Accept, 'application/json');
    assert.equal(f.token.value, 'fresh-token');
    assert.equal(f.meta.content, 'fresh-token');
    assert.equal(f.form.submissions, 1);
    assert.equal(f.form.login, 'someone@example.test');
    assert.equal(f.form.password, 'secret');
    assert.equal(f.form.remember, true);
    assert.equal(f.timers.size, 0);
});

test('repeated clicks cause one token request and one login submission', async () => {
    let resolve;
    const f = fixture(() => new Promise(done => { resolve = done; }));
    const pending = f.submit();
    await f.submit();
    assert.equal(f.calls.length, 1);
    assert.equal(f.form.submissions, 0);
    assert.equal(f.button.disabled, true);
    resolve({ ok: true, json: async () => ({ token: 'fresh-token' }) });
    await pending;
    assert.equal(f.form.submissions, 1);
});

for (const [name, fetcher] of [
    ['network failure', async () => { throw new TypeError('offline'); }],
    ['server failure', async () => ({ ok: false })],
    ['missing token', async () => ({ ok: true, json: async () => ({}) })],
    ['invalid response', async () => ({ ok: true, json: async () => { throw new SyntaxError('HTML'); } })],
]) {
    test(`${name} keeps the form editable and allows another attempt`, async () => {
        const f = fixture(fetcher);
        await f.submit();
        assert.equal(f.form.submissions, 0);
        assert.equal(f.token.value, 'stale-token');
        assert.equal(f.feedback.hidden, false);
        assert.match(f.feedback.textContent, /try logging in again/);
        assert.equal(f.button.disabled, false);
        assert.equal(f.button.textContent, 'Log in');
        assert.equal(f.form.password, 'secret');
        await f.submit();
        assert.equal(f.calls.length, 2);
        assert.equal(f.timers.size, 0);
    });
}

test('an unresponsive token request times out and enables retry', async () => {
    const f = fixture((_, { signal }) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(new Error('aborted')));
    }));
    const pending = f.submit();
    f.timers.get(1)();
    await pending;
    assert.equal(f.form.submissions, 0);
    assert.equal(f.feedback.hidden, false);
    assert.equal(f.button.disabled, false);
});

test('a login completed in another tab navigates to the authenticated page', async () => {
    const f = fixture(async () => ({ redirected: true, url: 'https://example.test/dashboard' }));
    await f.submit();
    assert.deepEqual(f.navigations, ['https://example.test/dashboard']);
    assert.equal(f.form.submissions, 0);
});

test('returning through browser history restores the login button', async () => {
    const f = fixture();
    await f.submit();
    assert.equal(f.button.disabled, true);
    f.pageshow();
    assert.equal(f.button.disabled, false);
    assert.equal(f.button.textContent, 'Log in');
});
