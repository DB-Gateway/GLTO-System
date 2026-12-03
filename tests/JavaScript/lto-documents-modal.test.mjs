import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const unifiedSource = readFileSync(new URL('../../public/js/unified-processing.js', import.meta.url), 'utf8');

function setupDom(html) {
    const { document, window, Event, CustomEvent } = parseHTML(html);
    const alerts = [];
    window.GLSDialog = {
        async alert(message, options) {
            alerts.push({ message, options: { ...options } });
        },
        async confirm() { return true; },
    };
    window.location = { search: '', href: 'http://localhost/lto' };
    vm.runInNewContext(unifiedSource, {
        document,
        window,
        Event,
        CustomEvent,
        URLSearchParams,
    });
    return { document, window, Event, alerts };
}

test('clicking document notice buttons opens the generic GLSDialog modal with matching tone', () => {
    const { document, alerts } = setupDom(`<!doctype html><html><body>
        <button type="button" data-document-available="false" data-document-notice="No OR has been uploaded for vehicle CS-100.">OR</button>
        <button type="button" data-document-available="true" data-document-notice="The original CR is confirmed for vehicle CS-100.">CR Original</button>
        <button type="button" data-document-available="false" data-document-notice="The physical plate has not been confirmed for vehicle CS-100.">Physical Plate</button>
    </body></html>`);

    const buttons = [...document.querySelectorAll('[data-document-notice]')];
    buttons.forEach(button => button.click());

    assert.equal(alerts.length, 3);
    assert.deepEqual(alerts[0], {
        message: 'No OR has been uploaded for vehicle CS-100.',
        options: { title: 'OR', tone: 'info' },
    });
    assert.deepEqual(alerts[1], {
        message: 'The original CR is confirmed for vehicle CS-100.',
        options: { title: 'CR Original', tone: 'success' },
    });
    assert.deepEqual(alerts[2], {
        message: 'The physical plate has not been confirmed for vehicle CS-100.',
        options: { title: 'Physical Plate', tone: 'info' },
    });
});

test('Escape closes generic gls-modal dialogs without closing the document-viewer modal', () => {
    const { document, Event } = setupDom(`<!doctype html><html><body>
        <div class="gls-modal open" id="genericModal" aria-hidden="false"></div>
        <div class="gls-modal open document-viewer" id="lto-document-viewer-modal" aria-hidden="false"></div>
    </body></html>`);

    const event = new Event('keydown');
    event.key = 'Escape';
    document.dispatchEvent(event);

    assert.equal(document.getElementById('genericModal').classList.contains('open'), false);
    assert.equal(document.getElementById('genericModal').getAttribute('aria-hidden'), 'true');
    assert.equal(document.getElementById('lto-document-viewer-modal').classList.contains('open'), true);
    assert.equal(document.getElementById('lto-document-viewer-modal').getAttribute('aria-hidden'), 'false');
});
