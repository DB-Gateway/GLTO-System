(() => {
    'use strict';

    const databaseName = 'GLS_VehicleRegistrationStorage';
    const legacyDatabaseName = 'GLPS_VehicleRegistrationStorage';
    const migrationFlagKey = 'gls:reg-drafts-migrated-v1';
    const storeName = 'staged_documents';
    let migration = null;

    function isLegacyMigrated() {
        try {
            return window.localStorage?.getItem(migrationFlagKey) === '1';
        } catch (_) {
            return false;
        }
    }

    function markLegacyMigrated() {
        try {
            window.localStorage?.setItem(migrationFlagKey, '1');
        } catch (_) {
            // Ignore storage restrictions.
        }
    }

    function open(name) {
        return new Promise((resolve, reject) => {
            if (!window.indexedDB) return reject(new Error('IndexedDB not supported by this browser.'));
            const request = window.indexedDB.open(name, 1);
            let blocked = false;
            request.onupgradeneeded = event => {
                const db = event.target.result;
                if (!db.objectStoreNames.contains(storeName)) {
                    const store = db.createObjectStore(storeName, { keyPath: 'storage_key' });
                    store.createIndex('rfp_id', 'rfp_id', { unique: false });
                }
            };
            request.onsuccess = event => {
                const db = event.target.result;
                if (blocked) return db.close();
                db.onversionchange = () => db.close();
                resolve(db);
            };
            request.onerror = () => reject(request.error || new Error('Could not open registration drafts.'));
            request.onblocked = () => {
                blocked = true;
                reject(new Error('Registration drafts are open in another browser tab.'));
            };
        });
    }

    function complete(transaction) {
        return new Promise((resolve, reject) => {
            transaction.oncomplete = resolve;
            transaction.onerror = transaction.onabort = () => reject(transaction.error || new Error('Could not update registration drafts.'));
        });
    }

    async function migrateLegacyDrafts() {
        if (isLegacyMigrated()) return;
        let current = null;
        let legacy = null;
        try {
            current = await open(databaseName);
            legacy = await open(legacyDatabaseName);
            const read = legacy.transaction(storeName, 'readonly').objectStore(storeName).getAll();
            const records = await new Promise((resolve, reject) => {
                read.onsuccess = () => resolve(read.result || []);
                read.onerror = () => reject(read.error || new Error('Could not read legacy registration drafts.'));
            });
            if (!records.length) {
                markLegacyMigrated();
                return;
            }

            const copy = current.transaction(storeName, 'readwrite');
            const destination = copy.objectStore(storeName);
            records.forEach(record => {
                const existing = destination.get(record.storage_key);
                existing.onsuccess = () => {
                    // A file staged after the rename takes precedence over its legacy copy.
                    if (existing.result === undefined) destination.add(record);
                };
            });
            await complete(copy);

            // Finish legacy cleanup before allowing callers to undo or clear drafts.
            // If copying fails, the original File/Blob records remain untouched.
            const cleanup = legacy.transaction(storeName, 'readwrite');
            const source = cleanup.objectStore(storeName);
            records.forEach(record => source.delete(record.storage_key));
            await complete(cleanup);
            markLegacyMigrated();
        } finally {
            if (current) current.close();
            if (legacy) legacy.close();
        }
    }

    function openDatabase() {
        if (!migration) {
            migration = migrateLegacyDrafts().catch(error => {
                migration = null;
                throw error;
            });
        }
        return migration.then(() => open(databaseName));
    }

    window.GLSRegistrationDrafts = Object.freeze({ openDatabase });
})();
