import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/js/back-navigation.js', import.meta.url), 'utf8');
const origin = 'https://example.test';
const storageKey = 'gls-back-navigation:last-page';

function page({ path = '/lto/1', referrer = '', length = 1, storage = new Map(), state = null,
    links = [{}], method = 'GET', root = '/', entries, currentIndex, blockedStorage = false, blockedHistory = false,
    completedTable = '', fetcher } = {}) {
    const listeners = new Map();
    const window = {
        location: { href: origin + path },
        history: {
            length, state, moves: [],
            replaceState(value) {
                if (blockedHistory) throw new Error('History blocked');
                this.state = value;
            },
            go(offset) { this.moves.push(offset); },
        },
        sessionStorage: {
            getItem(key) {
                if (blockedStorage) throw new Error('Storage blocked');
                return storage.get(key) ?? null;
            },
            setItem(key, value) {
                if (blockedStorage) throw new Error('Storage blocked');
                storage.set(key, value);
            },
        },
        addEventListener(type, listener) { listeners.set(type, listener); },
        fetch: fetcher,
    };
    if (entries) window.navigation = { entries: () => entries.map(url => ({ url })), currentEntry: { index: currentIndex } };
    const controls = links.map(({ fallback = '/lto', returnTo, target = '', download = false }) => {
        const handlers = new Map();
        return {
            href: fallback, dataset: { backReturn: returnTo }, target,
            getAttribute() { return fallback; },
            hasAttribute(name) { return name === 'download' && download; },
            addEventListener(type, handler) { handlers.set(type, handler); },
            click(values = {}) {
                const event = { button: 0, preventDefault() { this.defaultPrevented = true; }, ...values };
                handlers.get('click')?.(event);
                return event;
            },
        };
    });
    const document = {
        currentScript: { dataset: {
            appRoot: origin + root, requestMethod: method,
            tableUrl: origin + root.replace(/\/$/, '') + '/lto',
            transferTableUrl: origin + root.replace(/\/$/, '') + '/transfers',
            completedTable: completedTable.startsWith('/') ? origin + completedTable : completedTable,
        } },
        referrer: referrer.startsWith('/') ? origin + referrer : referrer,
        querySelectorAll: () => controls,
    };
    vm.runInNewContext(source, { window, document, URL });
    return { window, controls, storage, fire: type => listeners.get(type)?.() };
}

test('Back and Cancel preserve the source table filters, page and anchor', () => {
    const path = '/lto?search=Customer+One&brand=HONDA&page=3#unit-42';
    const table = page({ path, length: 2, links: [] });
    table.fire('pagehide');
    const details = page({ referrer: path.split('#')[0], length: 3, storage: table.storage, links: [{}, {}] });
    for (const link of details.controls) {
        assert.equal(link.href, origin + path);
        assert.equal(link.click().defaultPrevented, true);
    }
    assert.deepEqual(details.window.history.moves, [-1, -1]);
});

test('a nested edit returns to vehicle details, whose Back still returns to the dashboard', () => {
    const dashboard = page({ path: '/dashboard', length: 2, links: [] });
    const details = page({ referrer: '/dashboard', length: 3, storage: dashboard.storage });
    details.fire('pagehide');
    const edit = page({ path: '/lto/1/edit', referrer: '/lto/1', length: 4, storage: details.storage });
    assert.equal(edit.controls[0].href, origin + '/lto/1');
    edit.controls[0].click();
    assert.deepEqual(edit.window.history.moves, [-1]);
    const restored = page({ path: '/lto/1', referrer: '/lto/1/edit', length: 4,
        state: details.window.history.state, storage: edit.storage });
    assert.equal(restored.controls[0].href, origin + '/dashboard');
    restored.controls[0].click();
    assert.deepEqual(restored.window.history.moves, [-1]);
});

test('reloads keep the original source even when another feature replaces history state and the URL', () => {
    const table = page({ path: '/lto?page=4', length: 2, links: [] });
    const details = page({ referrer: '/lto?page=4', length: 3, storage: table.storage });
    details.window.history.state = null;
    details.window.location.href += '#vehicle-registration-9';
    details.fire('pagehide');
    const reloaded = page({ path: '/lto/1#vehicle-registration-9', referrer: '/lto/1', length: 3,
        state: details.window.history.state, storage: details.storage });
    assert.equal(reloaded.controls[0].href, origin + '/lto?page=4');
    reloaded.controls[0].click();
    assert.deepEqual(reloaded.window.history.moves, [-1]);
});

test('repeated validation failures skip duplicate form pages when returning to the source', () => {
    let previous = page({ path: '/dashboard', length: 2, links: [] });
    previous = page({ path: '/lto/create', referrer: '/dashboard', length: 3, storage: previous.storage });
    for (let length = 4; length <= 5; length += 1) {
        previous.fire('pagehide');
        previous = page({ path: '/lto/create', referrer: '/lto/create', length, storage: previous.storage });
        assert.equal(previous.controls[0].href, origin + '/dashboard');
    }
    previous.controls[0].click();
    assert.deepEqual(previous.window.history.moves, [-3]);
});

test('Back skips a server-rendered POST preview so it cannot resubmit the uploaded PDF', () => {
    const importer = page({ path: '/rfp/import', length: 2 });
    const preview = page({ path: '/rfp/import/preview', referrer: '/rfp/import', method: 'POST',
        length: 3, storage: importer.storage });
    const validation = page({ path: '/rfp/import', referrer: '/rfp/import/preview',
        length: 4, storage: preview.storage });
    assert.equal(validation.controls[0].href, origin + '/rfp/import');
    validation.controls[0].click();
    assert.deepEqual(validation.window.history.moves, [-2]);
});

test('a page opened in a new tab links to its source without going back in unrelated history', () => {
    const table = page({ path: '/lto?page=2', length: 3 });
    const details = page({ referrer: '/lto?page=2', length: 1, storage: table.storage });
    assert.equal(details.controls[0].href, origin + '/lto?page=2');
    assert.equal(details.controls[0].click().defaultPrevented, undefined);
    assert.deepEqual(details.window.history.moves, []);
});

test('repeated import validation returns to the original GET form rather than another validation copy', () => {
    const importer = page({ path: '/rfp/import', length: 2 });
    const preview = page({ path: '/rfp/import/preview', referrer: '/rfp/import', method: 'POST',
        length: 3, storage: importer.storage });
    const validation = page({ path: '/rfp/import', referrer: '/rfp/import/preview', length: 4, storage: preview.storage });
    const retry = page({ path: '/rfp/import', referrer: '/rfp/import', length: 5, storage: validation.storage,
        entries: [origin + '/rfp/import', origin + '/rfp/import/preview', origin + '/rfp/import', origin + '/rfp/import'], currentIndex: 3 });
    retry.controls[0].click();
    assert.deepEqual(retry.window.history.moves, [-3]);
});

test('direct opens use each link fallback even when other tabs have saved navigation', () => {
    const other = page({ path: '/dashboard', length: 4 });
    const direct = page({ length: 1, storage: other.storage, links: [{}, { fallback: '/lto/1' }] });
    assert.deepEqual(direct.controls.map(link => link.href), [origin + '/lto', origin + '/lto/1']);
    direct.controls[0].click();
    assert.deepEqual(direct.window.history.moves, []);
});

for (const referrer of ['https://outside.test/page', 'javascript:alert(1)', 'https://user:password@example.test/lto', 'not a URL']) {
    test(`an untrusted referrer cannot become the return destination: ${referrer}`, () => {
        const current = page({ referrer });
        assert.equal(current.controls[0].href, origin + '/lto');
    });
}

test('navigation stays inside the app when Laravel is hosted in a subdirectory', () => {
    const current = page({ root: '/glps', path: '/glps/lto/1', referrer: '/another-app', links: [{ fallback: '/glps/lto' }] });
    assert.equal(current.controls[0].href, origin + '/glps/lto');
    const nested = page({ root: '/glps', path: '/glps/lto/1', referrer: '/glps/lto?page=2', links: [{ fallback: '/glps/lto' }] });
    assert.equal(nested.controls[0].href, origin + '/glps/lto?page=2');
});

test('RFP edit returns retain selected vehicles and resume token together with the source filters', () => {
    const current = page({ path: '/lto/1/edit', referrer: '/lto?brand=HONDA&page=4&record_ids%5B%5D=99',
        links: [{ returnTo: '/lto?compose_type=registration&record_ids%5B%5D=1&record_ids%5B%5D=2&composer_resume=resume' }] });
    const target = new URL(current.controls[0].href);
    assert.equal(target.searchParams.get('page'), '4');
    assert.equal(target.searchParams.get('brand'), 'HONDA');
    assert.equal(target.searchParams.get('compose_type'), 'registration');
    assert.equal(target.searchParams.get('composer_resume'), 'resume');
    assert.deepEqual(target.searchParams.getAll('record_ids[]'), ['1', '2']);
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
});

test('an explicit composer return still works when the edit page is opened directly', () => {
    const current = page({ links: [{ returnTo: '/lto?compose_type=registration&record_ids%5B%5D=1' }] });
    assert.equal(current.controls[0].href, origin + '/lto?compose_type=registration&record_ids%5B%5D=1');
});

test('unavailable storage and history leave a working source link', () => {
    const current = page({ referrer: '/dashboard', blockedStorage: true, blockedHistory: true });
    assert.equal(current.controls[0].href, origin + '/dashboard');
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
});

test('malformed stored data is ignored and existing history state is preserved', () => {
    const current = page({ referrer: '/dashboard', storage: new Map([[storageKey, '{invalid']]), state: { feature: 'keep' } });
    assert.equal(current.controls[0].href, origin + '/dashboard');
    assert.equal(current.window.history.state.feature, 'keep');
});

test('modified clicks, downloads and links targeting other tabs use normal link behavior', () => {
    const table = page({ path: '/lto', length: 2 });
    const current = page({ referrer: '/lto', length: 3, storage: table.storage,
        links: [{}, { target: '_blank' }, { download: true }] });
    for (const value of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }]) {
        assert.equal(current.controls[0].click(value).defaultPrevented, undefined);
    }
    for (const control of current.controls.slice(1)) assert.equal(control.click().defaultPrevented, undefined);
    assert.deepEqual(current.window.history.moves, []);
});

test('available browser navigation entries find the source past same-page anchors', () => {
    const current = page({ path: '/lto/1#documents', referrer: '/dashboard', length: 4,
        entries: [origin + '/dashboard', origin + '/lto/1', origin + '/lto/1#documents'], currentIndex: 2 });
    assert.equal(current.controls[0].click().defaultPrevented, true);
    assert.deepEqual(current.window.history.moves, [-2]);
});

test('browser navigation entries prevent a history move when the source belongs to another tab', () => {
    const current = page({ referrer: '/dashboard', length: 2, entries: [origin + '/lto/1'], currentIndex: 0 });
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
    assert.deepEqual(current.window.history.moves, []);
});

test('submitted registration and short payment requests return to a fresh filtered table without reopening the composer', () => {
    for (const type of ['registration', 'short_payment']) {
        const table = page({ path: `/lto?brand=HONDA&page=3&compose_type=${type}&compose_record=42&record_ids%5B%5D=42&open_import=1`, length: 2 });
        const preview = page({ path: '/rfp/create?draft=finished-draft', referrer: table.window.location.href,
            length: 3, storage: table.storage });
        const saved = page({ path: '/rfp/56', referrer: preview.window.location.href, length: 4, storage: preview.storage,
            completedTable: '/lto', entries: [table.window.location.href, preview.window.location.href, origin + '/rfp/56'], currentIndex: 2 });
        assert.equal(saved.controls[0].href, origin + '/lto?brand=HONDA&page=3');
        assert.equal(saved.controls[0].click().defaultPrevented, undefined);
        assert.deepEqual(saved.window.history.moves, []);
        assert.equal(saved.window.history.state.glsBackNavigation.forceTable, true);
    }
});

test('successful transfer confirmations return to the actual source table using fresh navigation', () => {
    for (const tablePath of ['/lto?search=Vehicle&page=2', '/transfers?tab=incoming&selected_incoming=42']) {
        const table = page({ path: tablePath, length: 2 });
        const vehicle = page({ path: '/lto/42', referrer: tablePath, length: 3, storage: table.storage });
        const confirmed = page({ path: '/lto/42', referrer: '/lto/42', length: 4, storage: vehicle.storage,
            completedTable: '/transfers' });
        assert.equal(confirmed.controls[0].href, origin + tablePath);
        assert.equal(confirmed.controls[0].click().defaultPrevented, undefined);
        assert.deepEqual(confirmed.window.history.moves, []);
    }
});

test('a completed action overrides stale history state and explicit composer resume links', () => {
    const current = page({ path: '/lto/42/edit', completedTable: '/lto', state: {
        feature: 'keep', glsBackNavigation: { url: origin + '/lto/42/edit', backUrl: origin + '/rfp/create?draft=old', backSteps: 1 },
    }, links: [{ returnTo: '/lto?compose_type=registration&composer_resume=old&record_ids%5B%5D=42' }] });
    assert.equal(current.controls[0].href, origin + '/lto');
    assert.equal(current.window.history.state.feature, 'keep');
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
});

test('completed Back survives reloads and another feature replacing history state', () => {
    const current = page({ path: '/rfp/56', referrer: '/rfp/create', completedTable: '/lto', length: 3 });
    current.window.history.state = null;
    current.window.location.href += '#vehicle-registration-42';
    current.fire('pagehide');
    const reloaded = page({ path: '/rfp/56#vehicle-registration-42', referrer: '/rfp/56', length: 3,
        storage: current.storage, state: current.window.history.state });
    assert.equal(reloaded.controls[0].href, origin + '/lto');
    assert.equal(reloaded.controls[0].click().defaultPrevented, undefined);
    assert.deepEqual(reloaded.window.history.moves, []);
});

test('completion removes every action parameter while keeping normal table filters', () => {
    const table = page({ path: '/lto?search=Customer&per_page=50&scope=units&sort=cs_no&direction=asc&compose_type=registration&compose_record=1&composer_resume=x&record_ids=1&record_ids%5B%5D=2&record_ids%5B0%5D=3&open_import=1&draft=x&draft_token=x&source_rfp=4&source_rfp_id=4&selection_reset=1&registration_plate_request_composer=1#registration-composer' });
    const current = page({ path: '/rfp/56', referrer: table.window.location.href, storage: table.storage, completedTable: '/lto' });
    assert.equal(current.controls[0].href, origin + '/lto?search=Customer&per_page=50&scope=units&sort=cs_no&direction=asc');
});

test('a direct successful result uses its table fallback without requiring browser storage', () => {
    const current = page({ path: '/rfp/56', referrer: '/rfp/create', completedTable: '/lto', blockedStorage: true, blockedHistory: true });
    assert.equal(current.controls[0].href, origin + '/lto');
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
});

test('AJAX confirmation updates Back immediately and preserves the existing fetch response and body reader', async () => {
    const table = page({ path: '/lto?page=4', length: 2 });
    let calls = 0, reads = 0;
    const response = { ok: true, headers: { get: () => '/lto' }, json: async () => { reads += 1; return { success: true }; } };
    const current = page({ path: '/rfp/56', referrer: '/rfp/create?draft=x', storage: table.storage,
        fetcher: async (...args) => { calls += 1; assert.equal(args[0], '/rfp/56/paid'); return response; } });
    assert.equal(current.controls[0].href, origin + '/rfp/create?draft=x');
    const result = await current.window.fetch('/rfp/56/paid', { method: 'POST' });
    assert.equal(result, response);
    assert.equal(calls, 1);
    assert.equal(reads, 0);
    assert.equal(current.controls[0].href, origin + '/lto');
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
    assert.deepEqual(current.window.history.moves, []);
    assert.deepEqual(await result.json(), { success: true });
    assert.equal(reads, 1);
});

test('failed writes, previews and reads do not discard an unfinished form return destination', async () => {
    for (const [method, ok, header] of [['POST', false, '/lto'], ['POST', true, null], ['GET', true, '/lto']]) {
        const current = page({ path: '/rfp/56', referrer: '/rfp/create?draft=unfinished',
            fetcher: async () => ({ ok, headers: { get: () => header } }) });
        await current.window.fetch('/rfp/draft/preview', { method });
        assert.equal(current.controls[0].href, origin + '/rfp/create?draft=unfinished');
        assert.equal(current.window.history.state.glsBackNavigation.forceTable, false);
    }
});

test('completion cannot redirect outside the app or to another form', async () => {
    for (const target of ['https://outside.test/lto', '/rfp/create', '/another-app/lto']) {
        const current = page({ path: '/rfp/56', referrer: '/dashboard', completedTable: target,
            fetcher: async () => ({ ok: true, headers: { get: () => target } }) });
        await current.window.fetch('/rfp/56/paid', { method: 'POST' });
        assert.equal(current.controls[0].href, origin + '/dashboard');
    }
});

test('completion also works when Laravel runs in a subdirectory', () => {
    const current = page({ root: '/glps', path: '/glps/rfp/56', referrer: '/glps/rfp/create', completedTable: '/glps/lto' });
    assert.equal(current.controls[0].href, origin + '/glps/lto');
    assert.equal(current.controls[0].click().defaultPrevented, undefined);
});

test('new navigation after completion retains ordinary source Back for unrelated viewing', () => {
    const saved = page({ path: '/rfp/56', referrer: '/rfp/create', length: 3, completedTable: '/lto' });
    const vehicle = page({ path: '/lto/42', referrer: '/rfp/56', length: 4, storage: saved.storage });
    assert.equal(vehicle.controls[0].href, origin + '/rfp/56');
    assert.equal(vehicle.controls[0].click().defaultPrevented, true);
    assert.deepEqual(vehicle.window.history.moves, [-1]);
});

test('returning to a cached pre-submit page cannot restore the already submitted composer', () => {
    const table = page({ path: '/lto?page=4', length: 2 });
    const edit = page({ path: '/lto/42/edit', referrer: table.window.location.href, length: 3, storage: table.storage,
        links: [{ returnTo: '/lto?compose_type=registration&record_ids%5B%5D=42&composer_resume=old' }] });
    const preview = page({ path: '/rfp/create?draft=finished', referrer: '/lto/42/edit', length: 4, storage: edit.storage });
    const saved = page({ path: '/rfp/56', referrer: preview.window.location.href, length: 5,
        storage: preview.storage, completedTable: '/lto' });
    assert.equal(saved.controls[0].href, origin + '/lto?page=4');
    edit.fire('pageshow');
    assert.equal(edit.controls[0].href, origin + '/lto?page=4');
    assert.equal(edit.controls[0].click().defaultPrevented, undefined);
    assert.deepEqual(edit.window.history.moves, []);
});

test('uncached older history entries also bypass completed forms when loaded again', () => {
    const preview = page({ path: '/rfp/create?draft=old', referrer: '/dashboard', length: 2 });
    const savedState = preview.window.history.state;
    page({ path: '/rfp/56', referrer: preview.window.location.href, length: 3,
        storage: preview.storage, completedTable: '/lto' });
    const restored = page({ path: '/rfp/create?draft=old', state: savedState, length: 3, storage: preview.storage });
    assert.equal(restored.controls[0].href, origin + '/lto');
    assert.equal(restored.controls[0].click().defaultPrevented, undefined);
});

test('a stale or malformed completion record cannot replace normal navigation', () => {
    for (const value of ['invalid', JSON.stringify({ revision: 1, tableUrl: 'https://outside.test/lto' })]) {
        const current = page({ referrer: '/dashboard', storage: new Map([['gls-back-navigation:completion', value]]) });
        current.fire('pageshow');
        assert.equal(current.controls[0].href, origin + '/dashboard');
    }
});
