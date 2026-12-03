import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const source = readFileSync(new URL('../../public/js/lto-manual-entry.js', import.meta.url), 'utf8');
const types = ['official_receipt', 'certificate_of_registration'];
const validFile = name => ({ name, type: 'application/pdf', size: 1024 });
const matched = { token: 'new-token', matched: true, values: { customer: '<script>Example</script>', entry_reviewed: '1' }, documents: Object.fromEntries(types.map(type => [type, { filename: `<script>${type}.pdf</script>`, preview_url: `/preview?type=${type}` }])) };

function setup({ token = '', response = null, sourceValues = {}, fetcher = null, retainedDocuments = {} } = {}) {
    const { document, window } = parseHTML(`<html><body><div data-manual-entry data-extract-url="/extract"><form data-entry-form>
        <input name="_token" value="csrf"><input data-document-token name="document_token" value="${token}">
        <input data-entry-reviewed name="entry_reviewed" value="0">
        ${types.map(type => `<div data-document-slot="${type}"><div data-dropzone><input data-source-file type="file"></div><div data-file-selection><a data-open-source href="#"><svg data-source-icon></svg><span data-source-name></span></a><button type="button" data-remove-document>Remove</button></div><p data-file-error hidden></p></div>`).join('')}
        <button type="button" data-read-document>Read documents</button><p data-extraction-message></p>
        <section data-details-panel><div data-details-content><fieldset data-details-fields>
        <input name="customer" data-entry-field data-label="Customer Name" value="JUAN DELA CRUZ">
        <input name="engine_no" data-entry-field data-label="Engine No." value="OLD-ENGINE">
        <input name="site" data-entry-field data-label="Site" value="MANUALLY CORRECTED SITE">
        <button type="button" data-preview-entry>Preview</button></fieldset></div><div data-details-lock></div></section>
        <dialog data-entry-dialog><dl data-entry-summary></dl><input type="checkbox" data-review-confirm><button type="button" data-close-preview>Back</button><button type="button" data-save-entry disabled>Save</button></dialog>
        </form></div></body></html>`);
    const get = selector => document.querySelector(selector);
    get('[data-manual-entry]').dataset.sourceValues = JSON.stringify(sourceValues);
    for (const [type, doc] of Object.entries(retainedDocuments)) get(`[data-document-slot="${type}"]`).dataset.retainedDocument = JSON.stringify(doc);
    const form = get('form');
    form.elements = { _token: get('[name="_token"]'), transmittal_type: { value: 'Financing' }, namedItem(name) { return get(`[name="${name}"]`); } };
    form.reportValidity = () => true;
    let submissions = 0;
    form.requestSubmit = () => { const event = new window.Event('submit', { cancelable: true }); form.dispatchEvent(event); if (!event.defaultPrevented) submissions++; };
    const dialog = get('dialog');
    dialog.showModal = () => { dialog.open = true; };
    dialog.close = () => { dialog.open = false; };
    const payloads = [];
    vm.runInNewContext(source, { document, window, URL: { createObjectURL: file => `blob:local/${file.name}` }, FormData: class { constructor() { payloads.push(this); this.entries = []; } append(...args) { this.entries.push(args); } }, fetch: fetcher || (async () => response || { ok: true, json: async () => matched }) });
    return { get, form, dialog, window, payloads, submissions: () => submissions,
        click(selector) { get(selector).click(); },
        change(element) { element.dispatchEvent(new window.Event('change', { bubbles: true })); },
        select(type, files = [validFile(`${type}.pdf`)], drop = false) {
            const slot = get(`[data-document-slot="${type}"]`);
            if (drop) { const event = new window.Event('drop', { cancelable: true }); event.dataTransfer = { files }; slot.querySelector('[data-dropzone]').dispatchEvent(event); }
            else { const input = slot.querySelector('input'); input.files = files; input.dispatchEvent(new window.Event('change', { bubbles: true })); }
        },
        both() { types.forEach(type => this.select(type)); },
    };
}
const settle = () => new Promise(resolve => setTimeout(resolve, 0));

test('clicking a selected filename opens the shared LTO viewer with the local file', () => {
    const s = setup();
    let opened;
    s.window.openLtoDocumentViewer = options => { opened = options; };
    s.select(types[0], [{ name: 'OR.png', type: 'image/png', size: 1024 }]);
    s.click('[data-open-source]');
    assert.equal(opened.previewUrl, 'blob:local/OR.png');
    assert.equal(opened.isBlob, true);
    assert.equal(opened.filename, 'OR.png');
    assert.equal(opened.mime, 'image/png');
    assert.equal(opened.title, 'Official Receipt (OR)');
    s.click('[data-remove-document]');
    opened = null;
    s.click('[data-open-source]');
    assert.equal(opened, null);
});

test('clicking a retained filename opens its stored document in the same viewer', () => {
    const s = setup({ token: 'retained', retainedDocuments: { certificate_of_registration: { filename: 'CR.pdf', preview_url: '/saved-cr' } } });
    let opened;
    s.window.openLtoDocumentViewer = options => { opened = options; };
    s.click('[data-document-slot="certificate_of_registration"] [data-open-source]');
    assert.equal(opened.previewUrl, '/saved-cr');
    assert.equal(opened.isBlob, false);
    assert.equal(opened.filename, 'CR.pdf');
});

test('image upload shows the RFP image icon and hides the dropzone until Undo', () => {
    const s = setup();
    const slot = s.get('[data-document-slot="official_receipt"]');
    s.select(types[0], [{ name: 'OR.png', type: 'image/png', size: 1024 }]);
    assert.equal(slot.querySelector('[data-dropzone]').hidden, true);
    assert.equal(slot.querySelector('[data-file-selection]').hidden, false);
    assert.equal(slot.querySelector('[data-source-icon]').dataset.attachmentType, 'image');
    assert.equal(slot.querySelector('[data-source-icon]').querySelector('rect').getAttribute('width'), '18');
    s.select(types[0], [validFile('Replacement.pdf')], true);
    assert.equal(slot.querySelector('[data-source-name]').textContent, 'OR.png');
    s.click('[data-remove-document]');
    assert.equal(slot.querySelector('[data-dropzone]').hidden, false);
    assert.equal(slot.querySelector('[data-source-file]').disabled, false);
    assert.equal(slot.querySelector('[data-file-selection]').hidden, true);
});

test('retained uploads remain hidden until individually undone and the other file is reused', async () => {
    const retainedDocuments = Object.fromEntries(types.map(type => [type, { filename: `${type}.png`, preview_url: `/preview/${type}` }]));
    const requests = [];
    const s = setup({ token: 'retained', retainedDocuments, fetcher: async (url, options) => {
        requests.push(url);
        return options.method === 'POST' ? { ok: true, json: async () => matched } : { ok: true, blob: async () => ({ retained: true }) };
    } });
    assert.equal(s.get('[data-dropzone]').hidden, true);
    assert.equal(s.get('[data-source-icon]').dataset.attachmentType, 'image');
    s.click('[data-remove-document]');
    assert.equal(s.get('[data-dropzone]').hidden, false);
    assert.equal(s.get('[data-document-slot="certificate_of_registration"] [data-dropzone]').hidden, true);
    assert.equal(s.get('[data-details-lock]').hidden, false);
    s.select(types[0]); s.click('[data-read-document]'); await settle();
    assert.deepEqual(requests, ['/preview/certificate_of_registration', '/extract']);
    assert.equal(s.get('[data-details-lock]').hidden, true);
    assert.equal(s.get('[data-dropzone]').hidden, true);
});

test('details start inert and disabled; one document cannot enable reading', () => {
    const s = setup();
    assert.equal(s.get('[data-details-content]').inert, true);
    assert.equal(s.get('[data-details-fields]').disabled, true);
    assert.equal(s.get('[data-details-lock]').hidden, false);
    s.select(types[0]);
    assert.equal(s.get('[data-read-document]').disabled, true);
    assert.equal(s.get('[data-preview-entry]').disabled, true);
});

test('picker and drag/drop send both files; matching unlocks details and safely fills values', async () => {
    const s = setup();
    s.select(types[0]);
    s.select(types[1], [validFile('CR.pdf')], true);
    assert.equal(s.get('[data-read-document]').disabled, false);
    s.click('[data-read-document]');
    assert.equal(s.get('[data-source-file]').disabled, true);
    assert.equal(s.get('[data-details-fields]').disabled, true);
    await settle();
    assert.equal(s.get('[data-details-content]').inert, false);
    assert.equal(s.get('[data-details-lock]').hidden, true);
    assert.equal(s.get('[data-document-token]').value, 'new-token');
    assert.equal(s.get('[name="customer"]').value, '<script>Example</script>');
    assert.equal(s.get('[data-entry-reviewed]').value, '0');
    assert.equal(s.get('[data-source-name]').querySelector('script'), null);
    assert.match(s.get('[data-open-source]').href, /preview/);
    assert.deepEqual(s.payloads[0].entries.map(([key]) => key), [...types, '_token']);
});

test('retained pair unlocks details but requires explicit preview and review to save', () => {
    const s = setup({ token: 'retained' });
    assert.equal(s.get('[data-details-fields]').disabled, false);
    s.click('[data-preview-entry]');
    assert.equal(s.dialog.open, true);
    assert.match(s.get('[data-entry-summary]').textContent, /JUAN DELA CRUZ/);
    assert.equal(s.get('[data-save-entry]').disabled, true);
    s.get('[data-review-confirm]').checked = true;
    s.change(s.get('[data-review-confirm]'));
    s.click('[data-save-entry]');
    assert.equal(s.submissions(), 1);
    assert.equal(s.dialog.open, false);
});

test('replacing or removing a source immediately relocks details and invalidates review', () => {
    const s = setup({ token: 'retained' });
    s.get('[data-entry-reviewed]').value = '1';
    s.select(types[0]);
    assert.equal(s.get('[data-document-token]').value, '');
    assert.equal(s.get('[data-details-content]').inert, true);
    assert.equal(s.get('[data-entry-reviewed]').value, '0');
    s.both();
    s.click('[data-remove-document]');
    assert.equal(s.get('[data-read-document]').disabled, true);
    assert.equal(s.get('[data-file-selection]').hidden, true);
});

test('mismatch keeps details locked and preserves values for another attempt', async () => {
    const s = setup({ token: 'retained', response: { ok: false, json: async () => ({ errors: { certificate_of_registration: ['OR and CR do not match: Engine number differs.'] } }) } });
    s.both(); s.click('[data-read-document]'); await settle();
    assert.equal(s.get('[data-document-token]').value, '');
    assert.equal(s.get('[data-details-lock]').hidden, false);
    assert.match(s.get('[data-extraction-message]').textContent, /Engine number differs/);
    assert.equal(s.get('[name="engine_no"]').value, 'OLD-ENGINE');
    assert.equal(s.get('[data-remove-document]').disabled, false);
});

test('validation displays every differing field and both read values as separate safe text lines', async () => {
    const errors = [
        'Engine number differs. OR: "ENGINE123". CR: "ENGINE999".',
        'Address differs. OR: "<script>511 SAMPLE ST</script>". CR: "512 SAMPLE ST".',
    ];
    const s = setup({ response: { ok: false, json: async () => ({ errors: { certificate_of_registration: errors } }) } });
    s.both(); s.click('[data-read-document]'); await settle();
    const issue = s.get('[data-document-slot="certificate_of_registration"] [data-file-error]');
    assert.equal(issue.textContent, errors.join('\n'));
    assert.equal(issue.querySelector('script'), null);
    assert.equal(s.get('[data-extraction-message]').textContent, errors.join('\n'));
    assert.equal(s.get('[data-details-lock]').hidden, false);
});

test('unsupported, oversized, empty, and multiple dropped files cannot be read', () => {
    for (const files of [[validFile('file.exe')], [{ ...validFile('OR.pdf'), size: 11 * 1024 * 1024 }], [{ ...validFile('OR.pdf'), size: 0 }], [validFile('OR.pdf'), validFile('CR.pdf')]]) {
        const s = setup({ token: 'retained' });
        s.select(types[0], files, true);
        assert.equal(s.get('[data-read-document]').disabled, true);
        assert.equal(s.get('[data-details-lock]').hidden, false);
        assert.equal(s.get('[data-file-error]').hidden, false);
    }
});

test('replacement clears absent extracted values while keeping manual corrections', async () => {
    const s = setup({ token: 'retained', sourceValues: { customer: 'JUAN DELA CRUZ', engine_no: 'OLD-ENGINE', site: 'ORIGINAL SITE' } });
    s.both(); s.click('[data-read-document]'); await settle();
    assert.equal(s.get('[name="engine_no"]').value, '');
    assert.equal(s.get('[name="site"]').value, 'MANUALLY CORRECTED SITE');
});

test('editing a value resets review and prevents an unreviewed submit', () => {
    const s = setup({ token: 'retained' });
    s.get('[data-entry-reviewed]').value = '1';
    s.get('[name="customer"]').dispatchEvent(new s.window.Event('input', { bubbles: true }));
    assert.equal(s.get('[data-entry-reviewed]').value, '0');
    assert.equal(s.form.dispatchEvent(new s.window.Event('submit', { cancelable: true })), false);
});

test('network failures and non-JSON errors release controls and retain the lock', async () => {
    for (const fetcher of [async () => { throw new Error('Offline'); }, async () => ({ json: async () => { throw new Error('HTML response'); } })]) {
        const s = setup({ fetcher });
        s.both(); s.click('[data-read-document]'); await settle();
        assert.equal(s.get('[data-remove-document]').disabled, false);
        assert.equal(s.get('[data-details-lock]').hidden, false);
        assert.equal(s.get('[data-extraction-message]').dataset.state, 'error');
    }
});
