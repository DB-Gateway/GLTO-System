import assert from 'node:assert/strict';
import { File } from 'node:buffer';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/registration-drafts.js', import.meta.url), 'utf8');
const currentName = 'GLS_VehicleRegistrationStorage';
const legacyName = 'GLPS_VehicleRegistrationStorage';

// Small asynchronous IndexedDB fixture, including transaction commit/rollback.
function databaseFixture(initial = {}) {
    const databases = new Map(Object.entries(initial).map(([name, records]) => [name, { records: new Map(records.map(record => [record.storage_key, record])), stores: new Set(['staged_documents']) }]));
    const fixture = {
        failCopies: false,
        records: name => databases.get(name)?.records || new Map(),
        indexedDB: { open(name) {
            const request = {};
            queueMicrotask(() => {
                const fresh = !databases.has(name);
                if (fresh) databases.set(name, { records: new Map(), stores: new Set() });
                const data = databases.get(name);
                const db = {
                    objectStoreNames: { contains: store => data.stores.has(store) },
                    close() { this.closed = true; },
                    createObjectStore(store) { data.stores.add(store); return { createIndex() {} }; },
                    transaction(storeName, mode) {
                        assert.equal(data.stores.has(storeName), true);
                        let pending = 0, aborted = false, completed = false;
                        const records = new Map(data.records);
                        const tx = { objectStore() { return {
                            getAll: () => operation(() => [...records.values()]),
                            get: key => operation(() => records.get(key)),
                            add: record => operation(() => {
                                if (fixture.failCopies && name === currentName) throw new Error('Disk quota exceeded');
                                if (records.has(record.storage_key)) throw new Error('Duplicate key');
                                records.set(record.storage_key, record);
                            }),
                            delete: key => operation(() => records.delete(key)),
                        }; } };
                        function checkComplete() {
                            queueMicrotask(() => {
                                if (pending || aborted || completed) return;
                                completed = true;
                                if (mode === 'readwrite') data.records = records;
                                tx.oncomplete?.();
                            });
                        }
                        function operation(action) {
                            const result = {};
                            pending++;
                            queueMicrotask(() => {
                                if (aborted) return;
                                try {
                                    result.result = action();
                                    result.onsuccess?.({ target: result });
                                } catch (error) {
                                    aborted = true;
                                    result.error = tx.error = error;
                                    result.onerror?.({ target: result });
                                    tx.onerror?.();
                                }
                                pending--;
                                checkComplete();
                            });
                            return result;
                        }
                        checkComplete();
                        return tx;
                    },
                };
                request.result = db;
                if (fresh) request.onupgradeneeded?.({ target: request });
                request.onsuccess?.({ target: request });
            });
            return request;
        } },
    };
    return fixture;
}

function load(fixture) {
    const window = { indexedDB: fixture?.indexedDB };
    vm.runInNewContext(script, { window });
    return window.GLSRegistrationDrafts;
}

function draft(key, text = 'original image bytes') {
    return { storage_key: key, rfp_id: '14', item_id: '52', doc_type: 'official_receipt',
        name: 'OR.jpg', type: 'image/jpeg', has_physical_plate: '1',
        file: new File([text], 'OR.jpg', { type: 'image/jpeg', lastModified: 1234 }) };
}

test('legacy staged File records migrate with their bytes and metadata; newer GLS files win', async () => {
    const old = draft('rfp_14_52_official_receipt');
    const replaced = draft('rfp_14_53_official_receipt', 'old version');
    const newer = draft(replaced.storage_key, 'new version');
    const fixture = databaseFixture({ [legacyName]: [old, replaced], [currentName]: [newer] });
    const db = await load(fixture).openDatabase();
    const restored = fixture.records(currentName).get(old.storage_key);
    assert.equal(restored.file.name, 'OR.jpg');
    assert.equal(restored.file.type, 'image/jpeg');
    assert.equal(restored.file.lastModified, 1234);
    assert.equal(restored.has_physical_plate, '1');
    assert.equal(await restored.file.text(), 'original image bytes');
    assert.equal(await fixture.records(currentName).get(newer.storage_key).file.text(), 'new version');
    assert.equal(fixture.records(legacyName).size, 0);
    db.close();
});

test('clearing a migrated draft cannot restore it from the legacy database on the next page', async () => {
    const old = draft('rfp_14_52_official_receipt');
    const fixture = databaseFixture({ [legacyName]: [old] });
    const db = await load(fixture).openDatabase();
    const tx = db.transaction('staged_documents', 'readwrite');
    tx.objectStore('staged_documents').delete(old.storage_key);
    await new Promise(resolve => { tx.oncomplete = resolve; });
    db.close();
    (await load(fixture).openDatabase()).close();
    assert.equal(fixture.records(currentName).size, 0);
    assert.equal(fixture.records(legacyName).size, 0);
});

test('copy failures retain original files and a later opening retries migration', async () => {
    const old = draft('rfp_14_52_official_receipt');
    const fixture = databaseFixture({ [legacyName]: [old] });
    fixture.failCopies = true;
    const helper = load(fixture);
    await assert.rejects(helper.openDatabase(), /Disk quota exceeded/);
    assert.equal(fixture.records(legacyName).size, 1);
    assert.equal(fixture.records(currentName).size, 0);
    fixture.failCopies = false;
    (await helper.openDatabase()).close();
    assert.equal(fixture.records(legacyName).size, 0);
    assert.equal(await fixture.records(currentName).get(old.storage_key).file.text(), 'original image bytes');
});

test('simultaneous draft operations share migration and receive separate connections', async () => {
    const fixture = databaseFixture({ [legacyName]: [draft('rfp_14_52_official_receipt')] });
    const helper = load(fixture);
    const [first, second] = await Promise.all([helper.openDatabase(), helper.openDatabase()]);
    assert.notEqual(first, second);
    assert.equal(fixture.records(currentName).size, 1);
    assert.equal(fixture.records(legacyName).size, 0);
    first.close(); second.close();
});

test('unavailable browser storage reports a failure without breaking page initialization', async () => {
    await assert.rejects(load().openDatabase(), /IndexedDB not supported/);
});
