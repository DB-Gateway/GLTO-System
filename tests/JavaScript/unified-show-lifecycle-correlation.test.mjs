import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';

const ltoShowBlade = readFileSync(new URL('../../resources/views/lto/show.blade.php', import.meta.url), 'utf8');
const scriptMatch = ltoShowBlade.match(/@if\(\$hasMultipleSections\)\s*@push\('scripts'\)\s*<script>([\s\S]*?)<\/script>\s*@endpush\s*@endif/);
assert.ok(scriptMatch, 'Expected unified show scroll/lifecycle correlation script in resources/views/lto/show.blade.php');
const unifiedScrollScript = scriptMatch[1];

const viewSnapScript = readFileSync(new URL('../../public/js/view-snap.js', import.meta.url), 'utf8');

function setupUnifiedPage({ activeSection = 'vehicle', hash = '#section-vehicle', transferred = false } = {}) {
    const requestSection = '<section id="section-request" class="unified-show-section" data-show-section="request" tabindex="-1">Request</section>';
    const transferSection = '<section id="section-transfer" class="unified-show-section" data-show-section="transfer" tabindex="-1">Transfer</section>';
    const html = `<!DOCTYPE html><html><body>
        <div class="unified-show-page vehicle-show-grid-container" data-unified-show-page data-active-section="${activeSection}" ${transferred ? 'data-transferred-lifecycle' : ''}>
            <div class="vehicle-main-column">
                <section id="section-vehicle" class="unified-show-section" data-show-section="vehicle" tabindex="-1">Vehicle</section>
                ${transferred ? transferSection + requestSection : requestSection + transferSection}
                <section id="section-transmittal" class="unified-show-section" data-show-section="transmittal" tabindex="-1">Transmittal</section>
            </div>
            <aside class="vehicle-timeline-column" data-processing-lifecycle>
                <div class="rfp-timeline-guide-card">
                    <div class="rfp-timeline-guide-header">
                        <h3>Processing Lifecycle</h3>
                    </div>
                    <div class="step-timeline">
                        <div class="timeline-step-item step-completed" data-lifecycle-section="vehicle">
                            <div class="step-card">Vehicle Encoded</div>
                        </div>
                        <div class="timeline-step-item step-completed" data-lifecycle-section="transfer">
                            <div class="step-card">Area Transfer</div>
                        </div>
                        <div class="timeline-step-item step-current" data-lifecycle-section="request">
                            <div class="step-card">Payment Request</div>
                        </div>
                        <div class="timeline-step-item step-pending" data-lifecycle-section="transmittal">
                            <div class="step-card">Transmittals <a href="#section-transmittal" data-test-jump>Open Transmittal</a></div>
                        </div>
                    </div>
                </div>
            </aside>
        </div>
    </body></html>`;

    const { window, document } = parseHTML(html);
    let currentHref = `http://localhost/lto/8?section=${activeSection}${hash}`;
    Object.defineProperty(window, 'location', {
        configurable: true,
        value: {
            get href() { return currentHref; },
            get hash() { return new URL(currentHref).hash; },
            get search() { return new URL(currentHref).search; },
            get pathname() { return new URL(currentHref).pathname; },
        },
    });
    const replacedUrls = [];
    window.history = {
        state: null,
        replaceState(_state, _title, url) {
            currentHref = String(url);
            replacedUrls.push(currentHref);
        },
    };
    window.matchMedia = () => ({ matches: false });
    window.scrollY = 0;

    const root = document.documentElement;
    Object.defineProperty(document, 'scrollingElement', { configurable: true, value: root });
    root.scrollTop = 0;
    Object.defineProperty(root, 'scrollHeight', { configurable: true, value: 3200 });
    Object.defineProperty(root, 'clientHeight', { configurable: true, value: 900 });

    const sectionTops = {
        vehicle: 0,
        request: transferred ? 1600 : 800,
        transfer: transferred ? 800 : 1600,
        transmittal: 2400,
    };
    const scrollIntoViewCalls = [];
    for (const [key, top] of Object.entries(sectionTops)) {
        const el = document.getElementById(`section-${key}`);
        el.getBoundingClientRect = () => ({ top: top - window.scrollY, bottom: top + 700 - window.scrollY, height: 700, width: 800 });
        el.scrollIntoView = opts => {
            scrollIntoViewCalls.push({ section: key, behavior: opts?.behavior });
            window.scrollY = top;
            root.scrollTop = top;
        };
        el.focus = () => {};
    }

    const lifecycle = document.querySelector('[data-processing-lifecycle]');
    Object.defineProperty(lifecycle, 'scrollHeight', { configurable: true, value: 900 });
    Object.defineProperty(lifecycle, 'clientHeight', { configurable: true, value: 300 });
    lifecycle.scrollTop = 0;
    lifecycle.getBoundingClientRect = () => ({ top: 20, bottom: 320, height: 300, width: 340 });
    const header = lifecycle.querySelector('.rfp-timeline-guide-header');
    header.getBoundingClientRect = () => ({ top: 20, bottom: 90, height: 70, width: 340 });

    const stepOffsets = { vehicle: 100, transfer: 260, request: 460, transmittal: 680 };
    for (const [key, offset] of Object.entries(stepOffsets)) {
        const step = lifecycle.querySelector(`[data-lifecycle-section="${key}"]`);
        step.getBoundingClientRect = () => ({
            top: 20 + offset - lifecycle.scrollTop,
            bottom: 20 + offset + 120 - lifecycle.scrollTop,
            height: 120,
            width: 300,
        });
    }

    const sidebarScrollCalls = [];
    lifecycle.scrollTo = opts => {
        sidebarScrollCalls.push(opts);
        lifecycle.scrollTop = opts.top;
    };

    const rafQueue = [];
    window.requestAnimationFrame = fn => {
        rafQueue.push(fn);
        return rafQueue.length;
    };
    const timers = [];
    const fakeSetTimeout = (fn, ms) => {
        const handle = { fn, ms, cleared: false };
        timers.push(handle);
        return handle;
    };
    const fakeClearTimeout = handle => {
        if (handle) handle.cleared = true;
    };

    window.getComputedStyle = () => ({ scrollPaddingTop: '0px', position: 'static' });

    const context = {
        window,
        document,
        URL,
        URLSearchParams,
        Event: window.Event,
        MouseEvent: window.MouseEvent,
        requestAnimationFrame: window.requestAnimationFrame,
        getComputedStyle: window.getComputedStyle,
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        console,
    };
    vm.runInNewContext(unifiedScrollScript, context);

    return {
        window,
        document,
        lifecycle,
        replacedUrls,
        scrollIntoViewCalls,
        sidebarScrollCalls,
        flushRaf() {
            while (rafQueue.length) {
                rafQueue.shift()();
            }
        },
        flushTimers() {
            for (const t of [...timers]) {
                if (!t.cleared) {
                    t.cleared = true;
                    t.fn();
                }
            }
        },
        scrollPageTo(y) {
            window.scrollY = y;
            root.scrollTop = y;
            window.dispatchEvent(new window.Event('scroll'));
            while (rafQueue.length) {
                rafQueue.shift()();
            }
        },
    };
}

test('scrolling across unified show sections correlates the sticky Processing Lifecycle and keeps its active step visible', () => {
    const env = setupUnifiedPage({ activeSection: 'vehicle', hash: '#section-vehicle' });
    env.flushRaf();

    const page = env.document.querySelector('[data-unified-show-page]');
    assert.equal(page.dataset.activeSection, 'vehicle');

    // Scroll into Payment Request section
    env.scrollPageTo(820);
    assert.equal(page.dataset.activeSection, 'request');
    assert.ok(env.sidebarScrollCalls.length >= 1, 'sticky lifecycle scrolled internally to keep request step in view');
    assert.ok(env.replacedUrls.at(-1).includes('section=request#section-request'));

    // Scroll into Transmittals section
    env.scrollPageTo(2420);
    assert.equal(page.dataset.activeSection, 'transmittal');
    assert.ok(env.replacedUrls.at(-1).includes('section=transmittal#section-transmittal'));
});

test('scrolling a transferred vehicle follows the processing section order without moving the guide', () => {
    const env = setupUnifiedPage({ transferred: true });
    env.flushRaf();
    const page = env.document.querySelector('[data-unified-show-page]');
    const initialSidebarScrolls = env.sidebarScrollCalls.length;
    env.lifecycle.scrollTop = 260;

    for (const [position, section] of [[820, 'transfer'], [1620, 'request'], [2420, 'transmittal']]) {
        env.scrollPageTo(position);
        assert.equal(page.dataset.activeSection, section);
        assert.equal(env.lifecycle.scrollTop, 260);
    }
    assert.equal(env.sidebarScrollCalls.length, initialSidebarScrolls);
});

test('clicking an on-page section anchor jumps smoothly without intermediate section flicker', () => {
    const env = setupUnifiedPage({ activeSection: 'vehicle', hash: '#section-vehicle' });
    env.flushRaf();

    const page = env.document.querySelector('[data-unified-show-page]');
    const transmittalLink = env.document.querySelector('[data-test-jump]');

    const clickEvent = new env.window.Event('click', { bubbles: true, cancelable: true });
    Object.defineProperty(clickEvent, 'button', { value: 0 });
    transmittalLink.dispatchEvent(clickEvent);

    assert.equal(clickEvent.defaultPrevented, true);
    assert.equal(env.scrollIntoViewCalls.at(-1).section, 'transmittal');
    assert.equal(env.scrollIntoViewCalls.at(-1).behavior, 'smooth');
    assert.equal(page.dataset.activeSection, 'transmittal');

    // Simulated mid-flight scroll event over #section-request must not flicker active section away from transmittal
    env.scrollPageTo(850);
    assert.equal(page.dataset.activeSection, 'transmittal');

    // Once programmatic smooth scroll settles, normal user scroll resumes
    env.flushTimers();
    env.scrollPageTo(1620);
    assert.equal(page.dataset.activeSection, 'transfer');
});

test('GLSViewSnap respects root scroll-padding-top for docked mobile Processing Lifecycle', () => {
    const { window, document } = parseHTML(`<!DOCTYPE html><html><body>
        <div id="snapTarget" style="height: 200px">Target</div>
    </body></html>`);
    Object.defineProperty(document, 'scrollingElement', { configurable: true, value: document.documentElement });
    window.matchMedia = () => ({ matches: false });
    window.innerHeight = 700;
    window.scrollY = 500;
    window.getComputedStyle = el => {
        if (el === document.documentElement) {
            return { scrollPaddingTop: '220px' };
        }
        return { display: 'block', visibility: 'visible', position: 'static', overflowY: 'visible', overflowX: 'visible' };
    };
    const target = document.getElementById('snapTarget');
    target.getBoundingClientRect = () => ({ top: 100, bottom: 300, height: 200, width: 400 });

    const scrolls = [];
    window.scrollTo = opts => scrolls.push(opts);
    window.requestAnimationFrame = fn => fn();

    vm.runInNewContext(viewSnapScript, {
        window,
        document,
        NodeList: window.NodeList,
        Event: window.Event,
        CustomEvent: window.CustomEvent,
        URL,
        URLSearchParams,
        setTimeout: () => 1,
        clearTimeout: () => {},
        console,
        Date,
    });

    window.GLSViewSnap.snap(target, { immediate: true });
    assert.equal(scrolls.length, 1);
    assert.equal(scrolls[0].top, 364, 'scrolls up so target clears 220px docked lifecycle + 16px breathing room');
});
