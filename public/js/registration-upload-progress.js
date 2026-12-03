(() => {
    'use strict';

    let boundarySequence = 0;

    function supported() {
        return typeof window.XMLHttpRequest === 'function' && typeof Blob === 'function'
            && typeof window.FormData === 'function' && typeof window.FormData.prototype?.entries === 'function';
    }

    function boundaryName() {
        const bytes = new Uint8Array(16);
        if (typeof window.crypto?.getRandomValues === 'function') {
            window.crypto.getRandomValues(bytes);
            return '----gls-upload-' + Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
        }
        boundarySequence++;
        return '----gls-upload-' + Date.now().toString(36) + '-' + boundarySequence.toString(36)
            + '-' + Math.random().toString(36).slice(2);
    }

    function quote(value) {
        return String(value).replace(/\r/g, '%0D').replace(/\n/g, '%0A').replace(/"/g, '%22');
    }

    function buildMultipart(payload, boundary = boundaryName()) {
        if (!payload || typeof payload.entries !== 'function') throw new Error('The selected files could not be prepared for upload.');
        if (!/^[a-zA-Z0-9_-]{1,70}$/.test(boundary)) throw new Error('Invalid upload boundary.');
        const parts = [];
        const files = [];
        let offset = 0;
        function append(value) {
            const part = value instanceof Blob ? value : new Blob([value]);
            parts.push(part);
            offset += part.size;
        }
        for (const [field, value] of payload.entries()) {
            if (value instanceof Blob) {
                const filename = typeof value.name === 'string' ? value.name : 'blob';
                const mime = value.type && /^[\x20-\x7e]+$/.test(value.type) ? value.type : 'application/octet-stream';
                append('--' + boundary + '\r\nContent-Disposition: form-data; name="' + quote(field)
                    + '"; filename="' + quote(filename) + '"\r\nContent-Type: ' + mime + '\r\n\r\n');
                const start = offset;
                append(value);
                files.push({ field: String(field), filename, size: value.size, start, end: offset });
                append('\r\n');
            } else {
                append('--' + boundary + '\r\nContent-Disposition: form-data; name="' + quote(field) + '"\r\n\r\n');
                append(String(value).replace(/\r\n|\r|\n/g, '\r\n'));
                append('\r\n');
            }
        }
        append('--' + boundary + '--\r\n');
        // Keep Blob.type empty: browsers lowercase it, which can alter a boundary.
        return { body: new Blob(parts), contentType: 'multipart/form-data; boundary=' + boundary, boundary, files };
    }

    function progressFor(multipart, loaded, uploaded = false, lengthComputable = true) {
        const bodySize = multipart.body.size;
        const numericLoaded = Number(loaded);
        const transferred = uploaded ? bodySize : Math.max(0, Math.min(bodySize, Number.isFinite(numericLoaded) ? numericLoaded : 0));
        const complete = uploaded || (lengthComputable && transferred >= bodySize);
        return {
            uploaded: complete,
            lengthComputable: Boolean(lengthComputable || complete),
            files: multipart.files.map(file => {
                if (!lengthComputable && !complete) {
                    return { field: file.field, filename: file.filename, size: file.size, loaded: 0, total: file.size, percent: null, state: 'uploading' };
                }
                const bytes = Math.max(0, Math.min(file.size, transferred - file.start));
                const finished = complete || transferred >= file.end;
                return {
                    field: file.field, filename: file.filename, size: file.size, loaded: bytes, total: file.size,
                    percent: finished ? 100 : (file.size ? Math.floor(bytes / file.size * 100) : 0),
                    state: finished ? 'uploaded' : (bytes > 0 ? 'uploading' : 'queued'),
                };
            }),
        };
    }

    function requireSameOrigin(url) {
        if (typeof URL !== 'function' || !window.location?.href) return;
        const destination = new URL(url, window.location.href);
        const current = new URL(window.location.href);
        if (destination.origin !== current.origin || !/^https?:$/.test(destination.protocol)) {
            throw new Error('The upload destination changed. Refresh the page and try again.');
        }
    }

    function send(url, payload, { headers = {}, onProgress, timeout = 180000, signal } = {}) {
        return new Promise((resolve, reject) => {
            let settled = false;
            let uploadComplete = false;
            let transferred = 0;
            const releaseKeepAlive = typeof window.GLSBackgroundLoading?.keepAlive === 'function'
                ? window.GLSBackgroundLoading.keepAlive()
                : null;
            const release = () => {
                if (releaseKeepAlive) releaseKeepAlive();
            };
            const fail = message => {
                if (settled) return;
                settled = true;
                release();
                reject(new Error(message));
            };
            try {
                if (!supported()) throw new Error('Your browser does not support upload progress.');
                requireSameOrigin(url);
                const multipart = buildMultipart(payload);
                const xhr = new window.XMLHttpRequest();
                if (signal) {
                    if (signal.aborted) {
                        fail('The upload was stopped.');
                        return;
                    }
                    signal.addEventListener('abort', () => {
                        try { xhr.abort(); } catch (ignore) {}
                        fail('The upload was stopped.');
                    });
                }
                const emit = (complete = false, computable = true) => {
                    if (!settled && typeof onProgress === 'function') onProgress(progressFor(multipart, transferred, complete, computable));
                };
                const finishUpload = () => {
                    if (uploadComplete) return;
                    uploadComplete = true;
                    transferred = multipart.body.size;
                    emit(true);
                };
                xhr.upload.onprogress = event => {
                    if (settled || uploadComplete) return;
                    const computable = Boolean(event.lengthComputable && event.total === multipart.body.size);
                    if (computable && Number.isFinite(event.loaded)) transferred = Math.max(transferred, event.loaded);
                    emit(false, computable);
                };
                xhr.upload.onload = finishUpload;
                xhr.onload = () => {
                    if (settled) return;
                    settled = true;
                    release();
                    const responseText = xhr.responseText;
                    resolve({ ok: xhr.status >= 200 && xhr.status < 300, status: xhr.status,
                        async json() { return JSON.parse(responseText); } });
                };
                xhr.onerror = () => fail('The connection was lost while uploading. Please retry the upload.');
                xhr.onabort = () => fail('The upload was interrupted. Please retry the upload.');
                xhr.ontimeout = () => fail('The upload took too long. Check your connection and retry.');
                xhr.open('POST', url, true);
                xhr.withCredentials = true;
                xhr.timeout = Number.isFinite(timeout) && timeout >= 0 ? timeout : 180000;
                const entries = typeof headers.entries === 'function' ? headers.entries() : Object.entries(headers);
                for (const [name, value] of entries) {
                    if (!/^(?:content-type|content-length)$/i.test(name)) xhr.setRequestHeader(name, String(value));
                }
                xhr.setRequestHeader('Content-Type', multipart.contentType);
                emit();
                xhr.send(multipart.body);
            } catch (error) {
                fail(error?.message || 'The upload could not be started. Refresh the page and try again.');
            }
        });
    }

    window.GLSRegistrationUpload = { supported, buildMultipart, progressFor, send };
})();
