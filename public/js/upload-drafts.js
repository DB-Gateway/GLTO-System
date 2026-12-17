(() => {
    'use strict';

    const DB_NAME = 'GLS_UploadDrafts';
    const DB_VERSION = 1;
    const STORE_NAME = 'draft_files';
    const SUBMITTED_SESSION_KEY = 'gls_upload_drafts_submitted_v1';
    const MAX_AGE_MS = 24 * 60 * 60 * 1000;

    const currentScript = typeof document !== 'undefined' ? document.currentScript : null;
    const userScope = currentScript?.dataset?.uploadDraftsUser
        || (typeof document !== 'undefined' ? document.querySelector?.('script[data-upload-drafts-user]')?.dataset?.uploadDraftsUser : '')
        || '';

    const pendingClearKeys = new Set();

    function readSubmittedSessionKeys() {
        try {
            const raw = window.sessionStorage?.getItem(SUBMITTED_SESSION_KEY);
            if (!raw) return [];
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed.filter(item => typeof item === 'string' && item.length > 0) : [];
        } catch {
            return [];
        }
    }

    function writeSubmittedSessionKeys(keys) {
        try {
            if (!window.sessionStorage) return;
            if (!keys.length) {
                window.sessionStorage.removeItem(SUBMITTED_SESSION_KEY);
            } else {
                window.sessionStorage.setItem(SUBMITTED_SESSION_KEY, JSON.stringify([...new Set(keys)]));
            }
        } catch {
            // Browser storage may be restricted.
        }
    }

    readSubmittedSessionKeys().forEach(key => pendingClearKeys.add(key));

    function normalizeKey(key) {
        const raw = String(key || '').trim();
        if (!raw) return '';
        return userScope ? `u:${userScope}:${raw}` : raw;
    }

    function extractPathname(action) {
        if (!action) {
            return typeof window !== 'undefined' ? (window.location?.pathname || '') : '';
        }
        try {
            const base = typeof window !== 'undefined' && window.location?.origin && window.location.origin !== 'null'
                ? window.location.origin
                : 'http://localhost';
            return new URL(String(action), base).pathname || String(action);
        } catch {
            return String(action).split('?')[0].split('#')[0];
        }
    }

    function formKey(form, input, namespace = 'upload', extra = '') {
        const action = form?.getAttribute?.('action') || form?.action || '';
        const pathname = extractPathname(action);
        const field = input?.name || input?.id || 'file';
        return [namespace, pathname, field, extra].filter(Boolean).join('|');
    }

    function openDatabase() {
        return new Promise((resolve, reject) => {
            if (typeof window === 'undefined' || !window.indexedDB) {
                return reject(new Error('IndexedDB not supported by this browser.'));
            }
            const request = window.indexedDB.open(DB_NAME, DB_VERSION);
            let blocked = false;
            request.onupgradeneeded = event => {
                const db = event.target.result;
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    db.createObjectStore(STORE_NAME, { keyPath: 'storage_key' });
                }
            };
            request.onsuccess = event => {
                const db = event.target.result;
                if (blocked) {
                    try { db.close(); } catch { /* ignore */ }
                    return;
                }
                db.onversionchange = () => {
                    try { db.close(); } catch { /* ignore */ }
                };
                resolve(db);
            };
            request.onerror = () => reject(request.error || new Error('Could not open upload drafts.'));
            request.onblocked = () => {
                blocked = true;
                reject(new Error('Upload drafts are open in another browser tab.'));
            };
        });
    }

    function waitTransaction(tx) {
        return new Promise((resolve, reject) => {
            tx.oncomplete = resolve;
            tx.onerror = tx.onabort = () => reject(tx.error || new Error('Upload draft transaction failed.'));
        });
    }

    function reviveFile(entry) {
        if (!entry) return null;
        const candidate = entry.file ?? entry;
        if (!candidate) return null;
        if (typeof File === 'function' && candidate instanceof File) {
            return candidate;
        }
        if (typeof candidate.name === 'string' && typeof candidate.size === 'number') {
            if (typeof File === 'function' && typeof Blob === 'function' && candidate instanceof Blob) {
                try {
                    return new File([candidate], entry.name || candidate.name || 'file', {
                        type: entry.type || candidate.type || '',
                        lastModified: entry.lastModified || Date.now(),
                    });
                } catch {
                    return candidate;
                }
            }
            return candidate;
        }
        if (typeof File === 'function' && typeof Blob === 'function' && candidate instanceof Blob) {
            try {
                return new File([candidate], entry.name || 'file', {
                    type: entry.type || candidate.type || '',
                    lastModified: entry.lastModified || Date.now(),
                });
            } catch {
                return candidate;
            }
        }
        return null;
    }

    async function deleteKeyFromDb(scopedKey) {
        if (!scopedKey) return false;
        let db = null;
        try {
            db = await openDatabase();
            const tx = db.transaction(STORE_NAME, 'readwrite');
            tx.objectStore(STORE_NAME).delete(scopedKey);
            await waitTransaction(tx);
            return true;
        } catch {
            return false;
        } finally {
            try { db?.close(); } catch { /* ignore */ }
        }
    }

    async function saveMany(key, files) {
        const scopedKey = normalizeKey(key);
        if (!scopedKey) return false;
        const list = Array.from(files || []).filter(Boolean);
        if (!list.length) {
            return remove(key);
        }

        pendingClearKeys.delete(scopedKey);
        const remainingSession = readSubmittedSessionKeys().filter(item => item !== scopedKey);
        writeSubmittedSessionKeys(remainingSession);

        let db = null;
        try {
            db = await openDatabase();
            const tx = db.transaction(STORE_NAME, 'readwrite');
            tx.objectStore(STORE_NAME).put({
                storage_key: scopedKey,
                user_scope: userScope,
                updated_at: Date.now(),
                files: list.map(file => ({
                    file,
                    name: file.name || 'file',
                    type: file.type || '',
                    size: file.size || 0,
                    lastModified: file.lastModified || Date.now(),
                })),
            });
            await waitTransaction(tx);
            return true;
        } catch {
            return false;
        } finally {
            try { db?.close(); } catch { /* ignore */ }
        }
    }

    function save(key, file) {
        return saveMany(key, file ? [file] : []);
    }

    async function remove(key) {
        const scopedKey = normalizeKey(key);
        if (!scopedKey) return false;
        pendingClearKeys.delete(scopedKey);
        const deleted = await deleteKeyFromDb(scopedKey);
        const remaining = readSubmittedSessionKeys().filter(item => item !== scopedKey);
        writeSubmittedSessionKeys(remaining);
        return deleted;
    }

    function markSubmitted(key) {
        const scopedKey = normalizeKey(key);
        if (!scopedKey) return;
        pendingClearKeys.add(scopedKey);
        const existing = readSubmittedSessionKeys();
        if (!existing.includes(scopedKey)) {
            existing.push(scopedKey);
            writeSubmittedSessionKeys(existing);
        }
        void deleteKeyFromDb(scopedKey).then(deleted => {
            if (!deleted) return;
            const remaining = readSubmittedSessionKeys().filter(item => item !== scopedKey);
            writeSubmittedSessionKeys(remaining);
        });
    }

    async function load(key) {
        const scopedKey = normalizeKey(key);
        if (!scopedKey) return null;

        if (pendingClearKeys.has(scopedKey)) {
            await deleteKeyFromDb(scopedKey);
            const remaining = readSubmittedSessionKeys().filter(item => item !== scopedKey);
            writeSubmittedSessionKeys(remaining);
            return null;
        }

        let db = null;
        try {
            db = await openDatabase();
            const tx = db.transaction(STORE_NAME, 'readonly');
            const request = tx.objectStore(STORE_NAME).get(scopedKey);
            const record = await new Promise((resolve, reject) => {
                request.onsuccess = () => resolve(request.result || null);
                request.onerror = () => reject(request.error || new Error('Could not read upload draft.'));
            });
            if (!record) return null;
            if (typeof record.updated_at === 'number' && Date.now() - record.updated_at > MAX_AGE_MS) {
                void deleteKeyFromDb(scopedKey);
                return null;
            }
            const revived = Array.isArray(record.files)
                ? record.files.map(reviveFile).filter(Boolean)
                : [];
            if (!revived.length) return null;
            return {
                file: revived[0],
                files: revived,
                updatedAt: record.updated_at || Date.now(),
            };
        } catch {
            return null;
        } finally {
            try { db?.close(); } catch { /* ignore */ }
        }
    }

    async function flushSubmitted() {
        const keys = [...new Set([...pendingClearKeys, ...readSubmittedSessionKeys()])];
        if (!keys.length) return;
        const failed = [];
        for (const scopedKey of keys) {
            const deleted = await deleteKeyFromDb(scopedKey);
            if (!deleted) {
                failed.push(scopedKey);
            }
        }
        writeSubmittedSessionKeys(failed);
    }

    async function clearAll() {
        let db = null;
        try {
            db = await openDatabase();
            const tx = db.transaction(STORE_NAME, 'readwrite');
            const store = tx.objectStore(STORE_NAME);
            if (!userScope) {
                store.clear();
            } else {
                const request = store.getAll();
                await new Promise((resolve, reject) => {
                    request.onsuccess = () => {
                        const records = request.result || [];
                        records.forEach(record => {
                            if (record?.user_scope === userScope || String(record?.storage_key || '').startsWith(`u:${userScope}:`)) {
                                store.delete(record.storage_key);
                            }
                        });
                        resolve();
                    };
                    request.onerror = () => reject(request.error);
                });
            }
            await waitTransaction(tx);
            pendingClearKeys.clear();
            writeSubmittedSessionKeys([]);
            return true;
        } catch {
            return false;
        } finally {
            try { db?.close(); } catch { /* ignore */ }
        }
    }

    function assignFiles(input, files) {
        const list = Array.from(files || []).filter(Boolean);
        if (!input || !list.length) return false;
        if (typeof DataTransfer !== 'function') return false;
        try {
            const transfer = new DataTransfer();
            list.forEach(file => transfer.items.add(file));
            input.files = transfer.files;
            return input.files?.length === list.length;
        } catch {
            return false;
        }
    }

    void flushSubmitted();

    window.GLSUploadDrafts = Object.freeze({
        openDatabase,
        normalizeKey,
        formKey,
        save,
        saveMany,
        load,
        remove,
        markSubmitted,
        flushSubmitted,
        clearAll,
        assignFiles,
    });
})();
