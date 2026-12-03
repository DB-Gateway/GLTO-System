import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const bgScript = readFileSync(new URL('../../public/js/background-loading.js', import.meta.url), 'utf8');
const workerScript = readFileSync(new URL('../../public/js/background-timer-worker.js', import.meta.url), 'utf8');
const siteLoadingScript = readFileSync(new URL('../../public/js/site-loading.js', import.meta.url), 'utf8');
const uploadTransportScript = readFileSync(new URL('../../public/js/registration-upload-progress.js', import.meta.url), 'utf8');
const importReviewScript = readFileSync(new URL('../../public/js/lto-import-review.js', import.meta.url), 'utf8');
const importedRegistrationScript = readFileSync(new URL('../../public/js/imported-registration.js', import.meta.url), 'utf8');
const feesViewSource = readFileSync(new URL('../../resources/views/fees/index.blade.php', import.meta.url), 'utf8');
const rfpRegViewSource = readFileSync(new URL('../../resources/views/rfp/_registration-documents.blade.php', import.meta.url), 'utf8');
const ltoImportedViewSource = readFileSync(new URL('../../resources/views/lto/_imported-registration.blade.php', import.meta.url), 'utf8');
const systemDialogsView = readFileSync(new URL('../../resources/views/layouts/system-dialogs.blade.php', import.meta.url), 'utf8');

function createEventTarget() {
    const map = new Map();
    return {
        addEventListener(type, cb) {
            if (!map.has(type)) map.set(type, new Set());
            map.get(type).add(cb);
        },
        removeEventListener(type, cb) {
            map.get(type)?.delete(cb);
        },
        dispatch(type, event = {}) {
            for (const cb of [...(map.get(type) || [])]) cb(event);
            return event;
        },
        listenerCount(type) {
            return map.get(type)?.size || 0;
        },
    };
}

function createFakeEnv({ workerBehavior = 'ok', workerUrl = '/js/background-timer-worker.js' } = {}) {
    let now = 10000;
    let nextNativeId = 1;
    const nativeTimers = new Map();
    const workers = [];
    const blobUrls = [];
    const revokedBlobUrls = [];
    const lockEvents = [];

    class FakeDate extends Date {
        static now() { return now; }
    }

    const fakeSetTimeout = (cb, delay = 0) => {
        const id = nextNativeId++;
        nativeTimers.set(id, { kind: 'timeout', cb, at: now + Math.max(0, Number(delay) || 0), delay: Math.max(0, Number(delay) || 0) });
        return id;
    };
    const fakeClearTimeout = id => nativeTimers.delete(id);
    const fakeSetInterval = (cb, delay = 10) => {
        const id = nextNativeId++;
        const d = Math.max(10, Number(delay) || 10);
        nativeTimers.set(id, { kind: 'interval', cb, at: now + d, delay: d });
        return id;
    };
    const fakeClearInterval = id => nativeTimers.delete(id);

    class FakeWorker {
        constructor(url) {
            if (workerBehavior === 'throw-external' && !String(url).startsWith('blob:')) {
                throw new Error('Blocked external worker');
            }
            if (workerBehavior === 'throw-all') {
                throw new Error('Workers disabled');
            }
            this.url = url;
            this.terminated = false;
            this.listeners = createEventTarget();
            this.workerTimers = new Map();
            this.nextWorkerTimer = 1;
            this.messages = [];
            workers.push(this);
        }
        addEventListener(type, cb) { this.listeners.addEventListener(type, cb); }
        removeEventListener(type, cb) { this.listeners.removeEventListener(type, cb); }
        postMessage(data) {
            if (this.terminated) return;
            this.messages.push(data);
            if (data.type === 'setInterval') {
                const d = Math.max(10, Number(data.delay) || 10);
                this.workerTimers.set(data.id, { kind: 'interval', at: now + d, delay: d });
            } else if (data.type === 'setTimeout') {
                const d = Math.max(0, Number(data.delay) || 0);
                this.workerTimers.set(data.id, { kind: 'timeout', at: now + d, delay: d });
            } else if (data.type === 'clear') {
                this.workerTimers.delete(data.id);
            }
        }
        triggerError() {
            this.listeners.dispatch('error', { preventDefault() {} });
        }
        terminate() {
            this.terminated = true;
            this.workerTimers.clear();
        }
    }

    const docTarget = createEventTarget();
    const winTarget = createEventTarget();
    const document = {
        hidden: false,
        visibilityState: 'visible',
        currentScript: workerUrl ? { dataset: { workerUrl }, src: 'http://localhost/js/background-loading.js' } : null,
        addEventListener: docTarget.addEventListener.bind(docTarget),
        removeEventListener: docTarget.removeEventListener.bind(docTarget),
        dispatch: docTarget.dispatch.bind(docTarget),
        listenerCount: docTarget.listenerCount.bind(docTarget),
    };

    const navigator = {
        locks: {
            request(name, callback) {
                lockEvents.push({ type: 'acquire', name });
                return Promise.resolve().then(() => callback()).then(() => {
                    lockEvents.push({ type: 'release', name });
                });
            },
        },
    };

    const FakeURL = class extends URL {
        static createObjectURL(blob) {
            const url = `blob:http://localhost/${blobUrls.length + 1}`;
            blobUrls.push({ url, blob });
            return url;
        }
        static revokeObjectURL(url) {
            revokedBlobUrls.push(url);
        }
    };

    const window = {
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        setInterval: fakeSetInterval,
        clearInterval: fakeClearInterval,
        Worker: workerBehavior === 'none' ? undefined : FakeWorker,
        addEventListener: winTarget.addEventListener.bind(winTarget),
        removeEventListener: winTarget.removeEventListener.bind(winTarget),
        dispatch: winTarget.dispatch.bind(winTarget),
        listenerCount: winTarget.listenerCount.bind(winTarget),
        location: { href: 'http://localhost/lto/import/review', assign(u) { this.assigned = u; } },
    };

    const context = vm.createContext({
        window,
        document,
        navigator,
        Date: FakeDate,
        URL: FakeURL,
        Blob,
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        setInterval: fakeSetInterval,
        clearInterval: fakeClearInterval,
        console,
        Promise,
        Symbol,
        Map,
        Set,
        Math,
        Number,
        Array,
        Uint8Array,
        Object,
    });

    vm.runInContext(bgScript, context);

    function stepWorkerAndNative(ms) {
        const end = now + ms;
        for (;;) {
            let next = null;
            for (const w of workers) {
                if (w.terminated) continue;
                for (const [id, entry] of w.workerTimers.entries()) {
                    if (entry.at <= end && (!next || entry.at < next.at)) {
                        next = { source: 'worker', worker: w, id, entry, at: entry.at };
                    }
                }
            }
            for (const [id, entry] of nativeTimers.entries()) {
                if (entry.at <= end && (!next || entry.at < next.at)) {
                    next = { source: 'native', id, entry, at: entry.at };
                }
            }
            if (!next) break;
            now = next.at;
            if (next.source === 'worker') {
                if (next.entry.kind === 'timeout') {
                    next.worker.workerTimers.delete(next.id);
                } else {
                    next.entry.at = now + next.entry.delay;
                }
                next.worker.listeners.dispatch('message', { data: { type: 'tick', id: next.id, now } });
            } else {
                if (next.entry.kind === 'timeout') {
                    nativeTimers.delete(next.id);
                } else {
                    next.entry.at = now + next.entry.delay;
                }
                next.entry.cb();
            }
        }
        now = end;
    }

    return {
        api: window.GLSBackgroundLoading,
        window,
        document,
        navigator,
        workers,
        nativeTimers,
        blobUrls,
        revokedBlobUrls,
        lockEvents,
        context,
        getNow: () => now,
        advanceClockOnly(ms) { now += ms; },
        advance: stepWorkerAndNative,
    };
}

test('system-dialogs layout loads background-loading.js with worker URL before site-loading.js', () => {
    const bgIndex = systemDialogsView.indexOf("asset('js/background-loading.js')");
    const workerAttr = systemDialogsView.indexOf("data-worker-url=");
    const siteIndex = systemDialogsView.indexOf("asset('js/site-loading.js')");
    assert.ok(bgIndex > -1, 'background-loading.js should be included in system-dialogs.blade.php');
    assert.ok(workerAttr > bgIndex && workerAttr < siteIndex, 'data-worker-url should be passed to background-loading.js');
    assert.ok(bgIndex < siteIndex, 'background-loading.js should load before site-loading.js');
});

test('background-timer-worker.js runs interval, timeout, and clear messages cleanly', () => {
    const posted = [];
    const handlers = [];
    const scheduled = new Map();
    let seq = 1;
    const workerContext = vm.createContext({
        self: {
            addEventListener(type, cb) { if (type === 'message') handlers.push(cb); },
            postMessage(msg) { posted.push(msg); },
        },
        setInterval(cb, ms) { const id = seq++; scheduled.set(id, { kind: 'interval', cb, ms }); return id; },
        clearInterval(id) { scheduled.delete(id); },
        setTimeout(cb, ms) { const id = seq++; scheduled.set(id, { kind: 'timeout', cb, ms }); return id; },
        clearTimeout(id) { scheduled.delete(id); },
        Date,
        Map,
        Number,
        Math,
    });
    vm.runInContext(workerScript, workerContext);
    assert.equal(handlers.length, 1);

    handlers[0]({ data: { type: 'setInterval', id: 10, delay: 45 } });
    assert.equal(scheduled.size, 1);
    const intervalHandle = [...scheduled.keys()][0];
    scheduled.get(intervalHandle).cb();
    assert.equal(posted.length, 1);
    assert.equal(posted[0].type, 'tick');
    assert.equal(posted[0].id, 10);

    handlers[0]({ data: { type: 'clear', id: 10 } });
    assert.equal(scheduled.size, 0);

    handlers[0]({ data: { type: 'setTimeout', id: 11, delay: 500 } });
    assert.equal(scheduled.size, 1);
    const timeoutHandle = [...scheduled.keys()][0];
    scheduled.get(timeoutHandle).cb();
    assert.equal(posted.length, 2);
    assert.equal(posted[1].id, 11);
});

test('GLSBackgroundLoading uses external worker and runs intervals and timeouts even when tab is hidden', () => {
    const env = createFakeEnv();
    env.document.hidden = true;
    env.document.visibilityState = 'hidden';

    let intervalTicks = 0;
    let timeoutFired = false;
    const intervalId = env.api.setInterval(() => { intervalTicks++; }, 45);
    env.api.setTimeout(() => { timeoutFired = true; }, 200);

    assert.equal(env.api.workerMode, 'external');
    assert.equal(env.workers.length, 1);
    assert.equal(env.workers[0].url, '/js/background-timer-worker.js');
    assert.equal(env.nativeTimers.size, 0);

    env.advance(225);
    assert.equal(intervalTicks, 5);
    assert.equal(timeoutFired, true);

    env.api.clearInterval(intervalId);
    env.advance(225);
    assert.equal(intervalTicks, 5);
});

test('external worker error automatically falls back to Blob worker and migrates active timers', () => {
    const env = createFakeEnv();
    let ticks = 0;
    let done = false;
    const intervalId = env.api.setInterval(() => { ticks++; }, 50);
    env.api.setTimeout(() => { done = true; }, 200);

    env.advanceClockOnly(60);
    env.workers[0].triggerError();

    assert.equal(env.api.workerMode, 'blob');
    assert.equal(env.workers.length, 2);
    assert.match(env.workers[1].url, /^blob:/);

    // Remaining timeout should be 200 - 60 = 140ms.
    env.advance(140);
    assert.equal(done, true);
    assert.ok(ticks >= 2, `expected migrated interval ticks, got ${ticks}`);

    env.api.clearInterval(intervalId);
});

test('falls back to native timers seamlessly when Worker is unavailable', () => {
    const env = createFakeEnv({ workerBehavior: 'none' });
    let ticks = 0;
    const id = env.api.setInterval(() => { ticks++; }, 45);
    assert.equal(env.api.workerMode, 'native');
    env.advance(135);
    assert.equal(ticks, 3);
    env.api.clearInterval(id);
});

test('keepAlive holds one per-tab Web Lock across overlapping tasks and releases when all finish', async () => {
    const env = createFakeEnv();
    const releaseA = env.api.keepAlive();
    const releaseB = env.api.keepAlive();
    await Promise.resolve();
    await Promise.resolve();

    assert.equal(env.lockEvents.filter(e => e.type === 'acquire').length, 1);
    assert.equal(env.lockEvents.filter(e => e.type === 'release').length, 0);

    releaseA();
    releaseA(); // idempotent
    await Promise.resolve();
    assert.equal(env.lockEvents.filter(e => e.type === 'release').length, 0);

    releaseB();
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(env.lockEvents.filter(e => e.type === 'release').length, 1);
});

test('createInterval advances by real elapsed time and catches up immediately on visibilitychange/focus', () => {
    const env = createFakeEnv({ workerBehavior: 'none' });
    const curve = [
        [40, 0.75, 0.35],
        [75, 0.5, 0.3],
        [90, 0.25, 0.2],
        [95, 0.1, 0.1],
        [98, 0.04, 0.05],
        [98.7, 0.02, 0.03],
    ];
    let progress = 1;
    const events = [];

    const stop = env.api.createInterval(({ elapsedMs, elapsedSteps, fromVisibility }) => {
        events.push({ elapsedMs, elapsedSteps, fromVisibility });
        progress = env.api.advanceCurve(progress, elapsedSteps, curve, 98.8);
    }, 45);

    // Simulate OS suspension / extreme throttling where clock jumps 3 seconds while hidden without ticks firing.
    env.document.hidden = true;
    env.advanceClockOnly(3000);
    // Firing visibilitychange while still hidden should NOT run.
    env.document.dispatch('visibilitychange');
    assert.equal(events.length, 0);

    // Returning to the tab triggers immediate wall-clock catch-up!
    env.document.hidden = false;
    env.document.dispatch('visibilitychange');
    assert.equal(events.length, 1);
    assert.equal(events[0].fromVisibility, true);
    assert.equal(events[0].elapsedMs, 3000);
    assert.ok(progress > 45 && progress <= 98.8, `expected catch-up progress > 45%, got ${progress}`);

    // Immediate focus right after visibilitychange with 0ms elapsed does not double-advance.
    env.window.dispatch('focus');
    assert.equal(events.length, 1);

    stop();
    assert.equal(env.document.listenerCount('visibilitychange'), 0);
    assert.equal(env.window.listenerCount('focus'), 0);
});

test('YANA confirm import progress loads to 100% and redirects even while tab remains hidden', async () => {
    const env = createFakeEnv();
    env.document.hidden = true;
    env.document.visibilityState = 'hidden';

    function fakeEl(props = {}) {
        const classes = new Set();
        const listeners = {};
        return Object.assign({
            dataset: {}, attributes: {}, hidden: false, disabled: false, value: 1, textContent: '',
            classList: { add: n => classes.add(n), remove: n => classes.delete(n), contains: n => classes.has(n) },
            addEventListener(t, cb) { (listeners[t] ||= []).push(cb); },
            dispatch(t, ev = {}) { (listeners[t] || []).forEach(cb => cb(ev)); return ev; },
            setAttribute(n, v) { this.attributes[n] = v; },
            removeAttribute(n) { delete this.attributes[n]; },
            showModal() { this.open = true; },
            close() { this.open = false; },
        }, props);
    }

    const form = fakeEl({ action: '/lto/import/confirm', method: 'POST', dataset: {} });
    const button = fakeEl();
    const loading = fakeEl({ open: false });
    const progressItem = fakeEl({ dataset: { uploadState: 'uploading' } });
    const progressBar = fakeEl({ value: 1 });
    const progressPercent = fakeEl({ textContent: '1%' });
    const progressStatus = fakeEl({ textContent: 'Importing…' });
    const progressMessage = fakeEl({ textContent: 'Please wait while your vehicle information is saved.' });
    const progressSpinner = fakeEl({ hidden: false });

    const nodes = {
        confirmYanaImport: form,
        confirmYanaImportButton: button,
        'confirm-import-loading-modal': loading,
        confirmImportProgressItem: progressItem,
        confirmImportProgressBar: progressBar,
        confirmImportProgressPercent: progressPercent,
        confirmImportProgressStatus: progressStatus,
        confirmImportLoadingText: progressMessage,
        confirmImportLoadingSpinner: progressSpinner,
    };

    let resolveFetch;
    const fetchPromise = new Promise(resolve => { resolveFetch = resolve; });
    Object.assign(env.context, {
        FormData: class { constructor() {} },
        fetch: () => fetchPromise,
    });
    env.document.getElementById = id => nodes[id] || null;
    env.document.querySelectorAll = () => [];
    env.document.readyState = 'complete';

    vm.runInContext(importReviewScript, env.context);

    // Submit while the tab is hidden!
    form.dispatch('submit', { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } });
    assert.equal(loading.open, true);

    // Advance 1800ms while waiting for server in background tab: progress should advance well past 1%!
    env.advance(1800);
    assert.ok(progressBar.value >= 25, `expected background progress >= 25% while waiting, got ${progressBar.value}%`);

    // Server responds while tab is STILL hidden.
    resolveFetch({
        ok: true,
        headers: { get: () => 'application/json' },
        json: async () => ({ ok: true, redirect: '/lto' }),
    });
    await new Promise(resolve => setImmediate(resolve));

    // Advance enough time to reach 100% + 650ms redirect delay while STILL hidden.
    env.advance(5000);
    assert.equal(progressBar.value, 100);
    assert.equal(progressPercent.textContent, '100%');
    assert.equal(progressItem.dataset.uploadState, 'saved');
    assert.equal(env.window.location.assigned, '/lto');
});

test('YANA confirm import catches up to 100% and redirects even under extreme timer throttling', async () => {
    const env = createFakeEnv({ workerBehavior: 'none' });
    env.document.hidden = true;

    function fakeEl(props = {}) {
        const classes = new Set();
        const listeners = {};
        return Object.assign({
            dataset: {}, attributes: {}, hidden: false, disabled: false, value: 1, textContent: '',
            classList: { add: n => classes.add(n), remove: n => classes.delete(n), contains: n => classes.has(n) },
            addEventListener(t, cb) { (listeners[t] ||= []).push(cb); },
            dispatch(t, ev = {}) { (listeners[t] || []).forEach(cb => cb(ev)); return ev; },
            setAttribute(n, v) { this.attributes[n] = v; },
            removeAttribute(n) { delete this.attributes[n]; },
            showModal() { this.open = true; },
            close() { this.open = false; },
        }, props);
    }

    const form = fakeEl({ action: '/lto/import/confirm', method: 'POST', dataset: {} });
    const loading = fakeEl({ open: false });
    const progressItem = fakeEl({ dataset: { uploadState: 'uploading' } });
    const progressBar = fakeEl({ value: 1 });
    const progressPercent = fakeEl({ textContent: '1%' });
    const nodes = {
        confirmYanaImport: form,
        'confirm-import-loading-modal': loading,
        confirmImportProgressItem: progressItem,
        confirmImportProgressBar: progressBar,
        confirmImportProgressPercent: progressPercent,
    };

    Object.assign(env.context, {
        FormData: class { constructor() {} },
        fetch: async () => ({
            ok: true,
            headers: { get: () => 'application/json' },
            json: async () => ({ ok: true, redirect: '/lto/done' }),
        }),
    });
    env.document.getElementById = id => nodes[id] || null;
    env.document.querySelectorAll = () => [];
    env.document.readyState = 'complete';

    vm.runInContext(importReviewScript, env.context);
    form.dispatch('submit', { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } });
    await new Promise(resolve => setImmediate(resolve));

    // Simulate browser throttling / OS suspension: 5 seconds pass before a single tick or visibility return!
    env.advanceClockOnly(5000);
    env.document.hidden = false;
    env.document.dispatch('visibilitychange');
    assert.equal(progressBar.value, 100);
    assert.equal(progressItem.dataset.uploadState, 'saved');

    env.advance(700);
    assert.equal(env.window.location.assigned, '/lto/done');
});

test('site-loading.js acquires background keepAlive during busy tasks and releases via background timer', async () => {
    const env = createFakeEnv();
    let keepAliveActive = 0;
    let bgTimeouts = 0;
    const origKeepAlive = env.api.keepAlive;
    const origSetTimeout = env.api.setTimeout;
    env.window.GLSBackgroundLoading = {
        ...env.api,
        keepAlive() {
            keepAliveActive++;
            const release = origKeepAlive();
            return () => { keepAliveActive--; release(); };
        },
        setTimeout(cb, delay) {
            bgTimeouts++;
            return origSetTimeout(cb, delay);
        },
    };
    const origFetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true }) });
    env.window.fetch = origFetch;
    env.window.location = new URL('http://localhost/lto');
    env.context.URL = URL;
    env.context.WeakMap = WeakMap;
    env.context.queueMicrotask = queueMicrotask;
    env.context.performance = { now: () => env.getNow() };
    vm.runInContext(siteLoadingScript, env.context);

    const pending = env.window.fetch('/lto/save', { method: 'POST' });
    assert.equal(env.window.GLSLoading.busy, true);
    assert.equal(keepAliveActive, 1);

    const response = await pending;
    await response.json();
    assert.ok(bgTimeouts >= 1, 'site-loading fetch release should use GLSBackgroundLoading.setTimeout');

    env.advance(10);
    assert.equal(env.window.GLSLoading.busy, false);
    assert.equal(keepAliveActive, 0);
});

test('registration upload transport acquires and releases background keepAlive across XHR lifecycle', async () => {
    const env = createFakeEnv();
    let activeLocks = 0;
    let peakLocks = 0;
    const origKeepAlive = env.api.keepAlive;
    env.window.GLSBackgroundLoading = {
        ...env.api,
        keepAlive() {
            activeLocks++;
            peakLocks = Math.max(peakLocks, activeLocks);
            const rel = origKeepAlive();
            return () => { activeLocks--; rel(); };
        },
    };
    const requests = [];
    class XMLHttpRequest {
        constructor() { this.upload = {}; this.headers = {}; requests.push(this); }
        open() {}
        setRequestHeader(k, v) { this.headers[k] = v; }
        send() {}
        respond(status, value) { this.status = status; this.responseText = JSON.stringify(value); this.onload(); }
    }
    env.window.XMLHttpRequest = XMLHttpRequest;
    env.window.FormData = FormData;
    env.context.FormData = FormData;
    vm.runInContext(uploadTransportScript, env.context);

    const payload = new FormData();
    payload.set('note', 'test');
    const pending = env.window.GLSRegistrationUpload.send('/registration', payload);
    assert.equal(activeLocks, 1);
    assert.equal(peakLocks, 1);

    requests[0].respond(200, { success: true });
    await pending;
    assert.equal(activeLocks, 0);
});

test('all major loading UIs throughout the project wire into GLSBackgroundLoading', () => {
    assert.match(feesViewSource, /window\.GLSBackgroundLoading/, 'fees/index.blade.php should integrate GLSBackgroundLoading');
    assert.match(feesViewSource, /startFeeCheckInterval/, 'fees/index.blade.php should use elapsed-time background interval');
    assert.match(rfpRegViewSource, /window\.GLSBackgroundLoading/, 'rfp/_registration-documents.blade.php should integrate GLSBackgroundLoading');
    assert.match(rfpRegViewSource, /startBackgroundBufferRunner/, 'rfp/_registration-documents.blade.php should use background buffer runner');
    assert.match(ltoImportedViewSource, /window\.GLSBackgroundLoading/, 'lto/_imported-registration.blade.php should integrate GLSBackgroundLoading');
    assert.match(ltoImportedViewSource, /startBackgroundBufferRunner/, 'lto/_imported-registration.blade.php should use background buffer runner');
    assert.match(importedRegistrationScript, /window\.GLSBackgroundLoading/, 'public/js/imported-registration.js should integrate GLSBackgroundLoading');
    assert.match(siteLoadingScript, /window\.GLSBackgroundLoading/, 'public/js/site-loading.js should integrate GLSBackgroundLoading');
});
