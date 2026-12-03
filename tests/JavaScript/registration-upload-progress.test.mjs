import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { File } from 'node:buffer';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/registration-upload-progress.js', import.meta.url), 'utf8');
const plain = value => JSON.parse(JSON.stringify(value));

function load() {
    const requests = [];
    class XMLHttpRequest {
        constructor() { this.upload = {}; this.headers = {}; requests.push(this); }
        open(method, url, async) { Object.assign(this, { method, url, async }); }
        setRequestHeader(name, value) { this.headers[name] = value; }
        send(body) { this.body = body; }
        respond(status, value) {
            this.status = status;
            this.responseText = typeof value === 'string' ? value : JSON.stringify(value);
            this.onload();
        }
    }
    const window = { XMLHttpRequest, FormData, location: { href: 'http://localhost/rfp/14' } };
    vm.runInNewContext(script, { window, Blob, FormData, URL, Uint8Array });
    return { api: window.GLSRegistrationUpload, requests, window };
}

function pair() {
    const data = new FormData();
    data.set('_token', 'csrf-token');
    data.set('official_receipt', new File(['abcdefghijklmnopqrst'], 'CUSTOMER OR.pdf', { type: 'application/pdf' }));
    data.set('certificate_of_registration', new File(['0123456789'], 'CUSTOMER CR.pdf', { type: 'application/pdf' }));
    data.set('has_physical_plate', '0');
    return data;
}

function sentMultipart(api, xhr, data) {
    return api.buildMultipart(data, xhr.headers['Content-Type'].split('boundary=')[1]);
}

test('the multipart request round-trips both binary files and form fields through a standards parser', async () => {
    const { api } = load();
    const data = new FormData();
    const bytes = new Uint8Array([0, 1, 127, 195, 177, 255]);
    data.append('_token', 'known-token');
    data.append('note', 'Café\nline two\rline three\r\nline four');
    data.append('official_receipt', new File([bytes], 'NIÑO OR.pdf', { type: 'application/pdf' }));
    data.append('certificate_of_registration', new File(['CR bytes'], 'NIÑO CR.pdf', { type: 'application/pdf' }));
    data.append('has_physical_plate', '0');
    data.append('mismatch_acknowledged', '1');
    const multipart = api.buildMultipart(data, 'test-boundary');
    const request = new Request('http://localhost/registration', { method: 'POST', headers: { 'Content-Type': multipart.contentType }, body: multipart.body });
    const parsed = await request.formData();
    assert.equal(parsed.get('_token'), 'known-token');
    assert.equal(parsed.get('note'), 'Café\r\nline two\r\nline three\r\nline four');
    assert.equal(parsed.get('has_physical_plate'), '0');
    assert.equal(parsed.get('mismatch_acknowledged'), '1');
    assert.equal(parsed.get('official_receipt').name, 'NIÑO OR.pdf');
    assert.equal(parsed.get('certificate_of_registration').name, 'NIÑO CR.pdf');
    assert.deepEqual(new Uint8Array(await parsed.get('official_receipt').arrayBuffer()), bytes);
    assert.equal(await parsed.get('certificate_of_registration').text(), 'CR bytes');
    for (const file of multipart.files) {
        const original = data.get(file.field);
        assert.deepEqual(new Uint8Array(await multipart.body.slice(file.start, file.end).arrayBuffer()), new Uint8Array(await original.arrayBuffer()));
    }
    assert.equal(multipart.body.type, '');
});

test('file percentages follow their own byte ranges rather than the total request percentage', () => {
    const { api } = load();
    const multipart = api.buildMultipart(pair(), 'ranges');
    const [or, cr] = multipart.files;
    const initial = plain(api.progressFor(multipart, 0));
    assert.deepEqual(initial.files.map(file => [file.percent, file.state]), [[0, 'queued'], [0, 'queued']]);
    const first = plain(api.progressFor(multipart, or.start + 5));
    assert.deepEqual(first.files.map(file => [file.loaded, file.percent, file.state]), [[5, 25, 'uploading'], [0, 0, 'queued']]);
    const second = plain(api.progressFor(multipart, cr.start + 2));
    assert.deepEqual(second.files.map(file => [file.loaded, file.percent, file.state]), [[20, 100, 'uploaded'], [2, 20, 'uploading']]);
    assert.equal(second.uploaded, false);
    const complete = plain(api.progressFor(multipart, multipart.body.size));
    assert.equal(complete.uploaded, true);
    assert.deepEqual(complete.files.map(file => file.percent), [100, 100]);
});

test('zero-byte files keep their names and only complete after their headers arrive', () => {
    const { api } = load();
    const data = new FormData();
    data.set('official_receipt', new File([], 'EMPTY OR.pdf', { type: 'application/pdf' }));
    const multipart = api.buildMultipart(data, 'empty-file');
    const file = multipart.files[0];
    assert.equal(file.filename, 'EMPTY OR.pdf');
    assert.equal(api.progressFor(multipart, file.start - 1).files[0].percent, 0);
    assert.equal(api.progressFor(multipart, file.start).files[0].percent, 100);
    assert.equal(api.progressFor(multipart, file.start).uploaded, false);
});

test('unknown transfer totals produce indeterminate files and never invented percentages', () => {
    const { api } = load();
    const multipart = api.buildMultipart(pair(), 'unknown');
    const unknown = plain(api.progressFor(multipart, multipart.body.size, false, false));
    assert.equal(unknown.uploaded, false);
    assert.equal(unknown.lengthComputable, false);
    assert.deepEqual(unknown.files.map(file => file.percent), [null, null]);
    const ended = plain(api.progressFor(multipart, multipart.body.size, true, false));
    assert.equal(ended.uploaded, true);
    assert.deepEqual(ended.files.map(file => file.percent), [100, 100]);
    assert.equal(api.progressFor(multipart, Infinity).files[0].percent, 0);
});

test('quoted and newline-containing field names cannot inject multipart headers', async () => {
    const { api } = load();
    const data = new FormData();
    data.append('field"\r\nX-Fake: yes', new File(['safe'], 'CUSTOMER"\r\nX-Fake: yes OR.pdf', { type: 'application/pdf' }));
    const multipart = api.buildMultipart(data, 'escaped');
    const body = await multipart.body.text();
    assert.match(body, /name="field%22%0D%0AX-Fake: yes"/);
    assert.match(body, /filename="CUSTOMER%22%0D%0AX-Fake: yes OR\.pdf"/);
    assert.doesNotMatch(body, /\r\nX-Fake:/);
    const parsed = await new Request('http://localhost/', { method: 'POST', headers: { 'Content-Type': multipart.contentType }, body: multipart.body }).formData();
    assert.equal([...parsed.values()][0].size, 4);
    assert.throws(() => api.buildMultipart(data, 'bad\r\nboundary'), /Invalid upload boundary/);
});

test('XHR sends one atomic body with credentials and CSRF headers while reporting each file', async () => {
    const { api, requests } = load();
    const data = pair();
    const updates = [];
    const pending = api.send('/registration', data, { headers: { 'X-CSRF-TOKEN': 'known-csrf', Accept: 'application/json', 'Content-Type': 'wrong', 'Content-Length': '1' }, onProgress: value => updates.push(plain(value)) });
    const xhr = requests[0];
    assert.equal(requests.length, 1);
    assert.equal(xhr.method, 'POST');
    assert.equal(xhr.url, '/registration');
    assert.equal(xhr.withCredentials, true);
    assert.equal(xhr.timeout, 180000);
    assert.equal(xhr.headers['X-CSRF-TOKEN'], 'known-csrf');
    assert.equal(xhr.headers.Accept, 'application/json');
    assert.match(xhr.headers['Content-Type'], /^multipart\/form-data; boundary=/);
    assert.equal(xhr.headers['Content-Length'], undefined);
    const multipart = sentMultipart(api, xhr, data);
    assert.equal(await xhr.body.text(), await multipart.body.text());
    xhr.upload.onprogress({ lengthComputable: true, total: xhr.body.size, loaded: multipart.files[0].start + 10 });
    assert.deepEqual(updates.at(-1).files.map(file => file.percent), [50, 0]);
    xhr.upload.onprogress({ lengthComputable: true, total: xhr.body.size, loaded: multipart.files[0].start + 5 });
    assert.deepEqual(updates.at(-1).files.map(file => file.percent), [50, 0]);
    let resolved = false;
    pending.then(() => { resolved = true; });
    xhr.upload.onload();
    await Promise.resolve();
    assert.equal(resolved, false, 'sending bytes does not mean the server has saved the documents');
    assert.equal(updates.at(-1).uploaded, true);
    assert.deepEqual(updates.at(-1).files.map(file => file.state), ['uploaded', 'uploaded']);
    xhr.respond(200, { success: true });
    const response = await pending;
    assert.equal(response.ok, true);
    assert.equal(response.status, 200);
    assert.deepEqual(plain(await response.json()), { success: true });
});

test('mismatched browser total becomes indeterminate until the upload end event', async () => {
    const { api, requests } = load();
    const updates = [];
    const pending = api.send('/registration', pair(), { onProgress: value => updates.push(plain(value)) });
    const xhr = requests[0];
    xhr.upload.onprogress({ lengthComputable: true, total: xhr.body.size + 2, loaded: xhr.body.size });
    assert.equal(updates.at(-1).lengthComputable, false);
    assert.deepEqual(updates.at(-1).files.map(file => file.percent), [null, null]);
    xhr.upload.onload();
    assert.deepEqual(updates.at(-1).files.map(file => file.percent), [100, 100]);
    xhr.respond(200, { success: true });
    await pending;
});

test('an early server rejection preserves partial progress and returns validation JSON', async () => {
    const { api, requests } = load();
    const updates = [];
    const data = pair();
    const pending = api.send('/registration', data, { onProgress: value => updates.push(plain(value)) });
    const xhr = requests[0];
    const multipart = sentMultipart(api, xhr, data);
    xhr.upload.onprogress({ lengthComputable: true, total: xhr.body.size, loaded: multipart.files[0].start + 10 });
    xhr.respond(422, { errors: { official_receipt: ['Document rejected.'] } });
    const response = await pending;
    assert.equal(response.ok, false);
    assert.equal(response.status, 422);
    assert.deepEqual(plain(await response.json()), { errors: { official_receipt: ['Document rejected.'] } });
    assert.deepEqual(updates.at(-1).files.map(file => file.percent), [50, 0]);
    assert.equal(updates.at(-1).uploaded, false);
});

test('an HTML login response does not claim that the files finished uploading or parse as success', async () => {
    const { api, requests } = load();
    const updates = [];
    const pending = api.send('/registration', pair(), { onProgress: value => updates.push(plain(value)) });
    requests[0].respond(200, '<html>Login</html>');
    const response = await pending;
    assert.equal(updates.at(-1).uploaded, false);
    await assert.rejects(response.json(), /Unexpected token/);
});

for (const [event, message] of [['onerror', /connection was lost/], ['onabort', /interrupted/], ['ontimeout', /took too long/]]) {
    test(`${event} rejects without reporting completion`, async () => {
        const { api, requests } = load();
        const updates = [];
        const pending = api.send('/registration', pair(), { onProgress: value => updates.push(plain(value)), timeout: 90000 });
        const xhr = requests[0];
        assert.equal(xhr.timeout, 90000);
        xhr[event]();
        await assert.rejects(pending, message);
        const count = updates.length;
        xhr.upload.onload();
        xhr.respond(200, { success: true });
        assert.equal(updates.length, count);
        assert.equal(updates.at(-1).uploaded, false);
    });
}

test('unsupported browsers and unexpected destinations do not start an upload', async () => {
    const { api, requests, window } = load();
    assert.equal(api.supported(), true);
    await assert.rejects(api.send('https://other.example/upload', pair()), /destination changed/);
    assert.equal(requests.length, 0);
    window.XMLHttpRequest = undefined;
    assert.equal(api.supported(), false);
    await assert.rejects(api.send('/registration', pair()), /does not support upload progress/);
    assert.equal(requests.length, 0);
});
