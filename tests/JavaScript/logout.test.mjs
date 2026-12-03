import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/logout.js', import.meta.url), 'utf8');

function fixture(fetcher = async () => ({ ok: true, json: async () => ({ token: 'fresh-token' }) })) {
    const calls = [], alerts = [], listeners = {}, timers = new Map();
    const meta = { content: 'stale-token' };
    const forms = Array.from({ length: 2 }, () => {
        const token = { value: 'stale-token' }, button = { disabled: false }, handlers = {};
        return {
            token, button, handlers, submissions: 0,
            dataset: { csrfUrl: '/GLPS/public/logout/csrf-token' },
            querySelector: selector => selector.includes('_token') ? token : button,
            addEventListener: (name, callback) => { handlers[name] = callback; },
        };
    });
    vm.runInNewContext(script, {
        document: { querySelectorAll: () => forms, querySelector: () => meta },
        window: {
            addEventListener: (name, callback) => { listeners[name] = callback; },
            alert: message => alerts.push(message),
        },
        AbortController,
        HTMLFormElement: { prototype: { submit() { this.submissions += 1; } } },
        setTimeout: callback => { timers.set(1, callback); return 1; },
        clearTimeout: id => timers.delete(id),
        fetch: (url, options) => { calls.push({ url, options }); return fetcher(url, options); },
    });
    return { forms, meta, calls, alerts, timers,
        submit: (index = 0, submitter = forms[index].button) => forms[index].handlers.submit({ preventDefault() {}, submitter }),
        pageshow: () => listeners.pageshow() };
}

test('logout obtains the current session token before posting the form', async () => {
    const f = fixture();
    await f.submit();

    assert.equal(f.calls[0].url, '/GLPS/public/logout/csrf-token');
    assert.equal(f.calls[0].options.credentials, 'same-origin');
    assert.equal(f.calls[0].options.cache, 'no-store');
    assert.equal(f.calls[0].options.headers.Accept, 'application/json');
    assert.equal(f.forms[0].token.value, 'fresh-token');
    assert.equal(f.meta.content, 'fresh-token');
    assert.equal(f.forms[0].submissions, 1);
    assert.equal(f.forms[0].button.disabled, true);
    assert.equal(f.alerts.length, 0);
    assert.equal(f.timers.size, 0);
});

test('repeated clicks across logout forms send one request', async () => {
    let resolve;
    const f = fixture(() => new Promise(done => { resolve = done; }));
    const pending = f.submit();
    await f.submit();
    await f.submit(1);
    assert.equal(f.calls.length, 1);
    assert.equal(f.forms[0].submissions, 0);
    resolve({ ok: true, json: async () => ({ token: 'fresh-token' }) });
    await pending;
    assert.equal(f.forms[0].submissions, 1);
    assert.equal(f.forms[1].submissions, 0);
});

test('password-change logout supports a button associated with an external hidden form', async () => {
    const f = fixture(), externalButton = { disabled: false };
    await f.submit(0, externalButton);
    assert.equal(externalButton.disabled, true);
    assert.equal(f.forms[0].submissions, 1);
    f.pageshow();
    assert.equal(externalButton.disabled, false);
});

test('legacy menu links submit without a button submitter', async () => {
    const f = fixture();
    f.forms[0].querySelector = selector => selector.includes('_token') ? f.forms[0].token : null;
    await f.submit(0, null);
    assert.equal(f.forms[0].submissions, 1);
});

for (const [name, fetcher] of [
    ['network failure', async () => { throw new TypeError('offline'); }],
    ['server failure', async () => ({ ok: false })],
    ['missing token', async () => ({ ok: true, json: async () => ({}) })],
    ['invalid response', async () => ({ ok: true, json: async () => { throw new SyntaxError('HTML'); } })],
]) {
    test(`${name} avoids a stale POST and allows logout to be retried`, async () => {
        const f = fixture(fetcher);
        await f.submit();
        assert.equal(f.forms[0].submissions, 0);
        assert.equal(f.forms[0].token.value, 'stale-token');
        assert.equal(f.forms[0].button.disabled, false);
        assert.match(f.alerts[0], /Unable to log out/);
        await f.submit();
        assert.equal(f.calls.length, 2);
        assert.equal(f.timers.size, 0);
    });
}

test('an unresponsive refresh request times out and enables retry', async () => {
    const f = fixture((_, { signal }) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(new Error('aborted')));
    }));
    const pending = f.submit();
    f.timers.get(1)();
    await pending;
    assert.equal(f.forms[0].submissions, 0);
    assert.equal(f.forms[0].button.disabled, false);
    assert.equal(f.alerts.length, 1);
});

test('restoring the page from browser history re-enables logout', async () => {
    const f = fixture();
    await f.submit();
    f.pageshow();
    assert.equal(f.forms[0].button.disabled, false);
    await f.submit();
    assert.equal(f.calls.length, 2);
    assert.equal(f.forms[0].submissions, 2);
});
