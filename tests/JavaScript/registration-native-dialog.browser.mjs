import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const browser = [process.env.GLPS_TEST_BROWSER,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome',
].filter(Boolean).find(existsSync);

test('native browser preserves live registration review across close events and clean sibling results', { skip: !browser, timeout: 40000 }, () => {
    const view = readFileSync(new URL('../../resources/views/rfp/_registration-validation-modal.blade.php', import.meta.url), 'utf8');
    const modal = view.match(/<dialog[\s\S]*?<\/dialog>/)[0];
    const production = readFileSync(new URL('../../public/js/registration-validation.js', import.meta.url), 'utf8').replace(/<\/script/gi, '<\\/script');
    const directory = mkdtempSync(path.join(os.tmpdir(), 'glps-registration-browser-'));
    const fixture = path.join(directory, 'registration.html');
    writeFileSync(fixture, `<!doctype html><html><head><meta charset="utf-8"></head><body>
${modal}<script type="application/json" id="browser-result">null</script>
<script>window.fetch=async()=>({ok:true,json:async()=>({records:[]})});</script>
<script>${production}</script>
<script>
(async () => {
    const result = { errors: [] };
    const api = window.GLSRegistrationValidation;
    const dialog = document.getElementById('rfp-registration-validation-modal');
    const delay = () => new Promise(resolve => setTimeout(resolve, 100));
    const context = { itemId: '88', vehicleLabel: 'Vehicle: CS-88', filenames: { official_receipt: 'OR.pdf', certificate_of_registration: 'CR.pdf' } };
    const tab = type => dialog.querySelector('[data-document-type="' + type + '"]');
    const describeTab = type => {
        const node = tab(type);
        return node ? { text: node.textContent, state: node.dataset.documentState, disabled: node.disabled, label: node.getAttribute('aria-label') } : null;
    };
    let openings = 0;
    const showModal = dialog.showModal.bind(dialog);
    dialog.showModal = () => { openings++; showModal(); };
    try {
        const first = api.requestMismatchConfirmation([
            { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
        ], context);
        dialog.querySelector('[data-validation-mismatch-confirm]').click();
        let lateOutcome = null;
        const late = api.requestMismatchConfirmation([
            { field: 'engine_no', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' },
        ], context).then(value => { lateOutcome = value; return value; });
        await first;
        await delay();
        result.nativeClose = { open: dialog.open, openings, lateOutcomeBeforeChoice: lateOutcome, cr: describeTab('certificate_of_registration'), activeReview: api.isMismatchModalOpen() };
        if (dialog.open) dialog.querySelector('[data-validation-mismatch-cancel]').click();
        await Promise.race([late, delay()]);
        await delay();

        result.hasDocumentStateApi = typeof api.reportDocumentState === 'function';
        if (result.hasDocumentStateApi) {
            const orToken = api.beginMismatchCheck('official_receipt', context);
            const crToken = api.beginMismatchCheck('certificate_of_registration', context);
            const decision = api.requestMismatchConfirmation([
                { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
            ], context);
            api.endMismatchCheck(orToken);
            result.beforeCleanResult = { open: dialog.open, cr: describeTab('certificate_of_registration') };
            api.reportDocumentState('certificate_of_registration', 'checked', { ...context, filename: 'CR.pdf' });
            api.endMismatchCheck(crToken);
            await delay();
            result.checked = { open: dialog.open, cr: describeTab('certificate_of_registration'), loading: !dialog.querySelector('[data-validation-checking]').hidden };
            api.reportDocumentState('certificate_of_registration', 'saved', { ...context, filename: 'CR.pdf' });
            await delay();
            result.saved = { open: dialog.open, cr: describeTab('certificate_of_registration') };
            tab('certificate_of_registration').click();
            result.savedSelection = { title: dialog.querySelector('[data-validation-document-title]').textContent, status: dialog.querySelector('[data-validation-empty]').textContent };
            dialog.querySelector('[data-registration-validation-close]').click();
            await decision;
            await delay();

            api.reportDocumentState('certificate_of_registration', 'checked', { ...context, filename: 'OLD-CR.pdf' });
            api.open({ ...context, documents: [{ type: 'certificate_of_registration', filename: 'NEW-CR.pdf' }], errors: { certificate_of_registration: ['New CR validation issue.'] } });
            const replacementReview = api.requestMismatchConfirmation([
                { field: 'color', current: 'WHITE', proposed: 'BLUE', document_type: 'official_receipt' },
            ], { ...context, filenames: { ...context.filenames, certificate_of_registration: 'NEW-CR.pdf' } });
            tab('certificate_of_registration').click();
            result.replacement = { cr: describeTab('certificate_of_registration'), filename: dialog.querySelector('[data-validation-filename]').textContent, errors: dialog.querySelector('[data-validation-document-errors]').textContent };
            dialog.querySelector('[data-registration-validation-close]').click();
            await replacementReview;
            await delay();
            api.reportDocumentState('certificate_of_registration', 'saved', { ...context, filename: 'OLD-CR.pdf' });
            const changedFileReview = api.requestMismatchConfirmation([
                { field: 'engine_no', current: 'OLD', proposed: 'NEW', document_type: 'certificate_of_registration' },
            ], { ...context, filenames: { ...context.filenames, certificate_of_registration: 'NEW-CR.pdf' } });
            result.changedFile = { cr: describeTab('certificate_of_registration'), filename: dialog.querySelector('[data-validation-filename]').textContent, cancelDisabled: dialog.querySelector('[data-validation-mismatch-cancel]').disabled };
            dialog.querySelector('[data-registration-validation-close]').click();
            await changedFileReview;
        }
    } catch (error) { result.errors.push(error.stack || String(error)); }
    document.getElementById('browser-result').textContent = JSON.stringify(result);
})();
</script></body></html>`);

    const run = spawnSync(browser, ['--headless=new', '--no-sandbox', '--disable-gpu', '--disable-extensions',
        '--no-first-run', '--no-default-browser-check', '--disable-background-networking',
        '--user-data-dir=' + path.join(directory, 'profile'), '--dump-dom', '--virtual-time-budget=2500', pathToFileURL(fixture).href],
    { encoding: 'utf8', timeout: 30000, maxBuffer: 8 * 1024 * 1024, windowsHide: true });
    assert.ifError(run.error);
    assert.equal(run.status, 0, run.stderr);
    const encoded = run.stdout.match(/<script type="application\/json" id="browser-result">([^<]*)<\/script>/)?.[1];
    assert.ok(encoded && encoded !== 'null', 'Browser fixture did not finish. ' + run.stderr);
    const result = JSON.parse(encoded);
    assert.deepEqual(result.errors, [], JSON.stringify(result));
    assert.equal(result.nativeClose.open, true, JSON.stringify(result.nativeClose));
    assert.equal(result.nativeClose.openings, 2, JSON.stringify(result.nativeClose));
    assert.equal(result.nativeClose.lateOutcomeBeforeChoice, null, JSON.stringify(result.nativeClose));
    assert.equal(result.nativeClose.activeReview, true);
    assert.equal(result.hasDocumentStateApi, true);
    assert.equal(result.beforeCleanResult.cr.disabled, true);
    assert.equal(result.checked.open, true);
    assert.equal(result.checked.cr.state, 'checked', JSON.stringify(result.checked));
    assert.equal(result.checked.cr.disabled, false);
    assert.equal(result.checked.loading, false);
    assert.equal(result.saved.cr.state, 'saved', JSON.stringify(result.saved));
    assert.equal(result.savedSelection.title, 'Certificate of Registration (CR)');
    assert.match(result.savedSelection.status, /saved|uploaded/i);
    assert.match(result.replacement.cr.text, /1$/, JSON.stringify(result.replacement));
    assert.equal(result.replacement.filename, 'NEW-CR.pdf', JSON.stringify(result.replacement));
    assert.match(result.replacement.errors, /New CR validation issue/, JSON.stringify(result.replacement));
    assert.equal(result.changedFile.cr.state, 'review', JSON.stringify(result.changedFile));
    assert.equal(result.changedFile.filename, 'NEW-CR.pdf', JSON.stringify(result.changedFile));
    assert.equal(result.changedFile.cancelDisabled, false, JSON.stringify(result.changedFile));
});
