import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../public/js/gateway-shell.js', import.meta.url), 'utf8');
const currentKey = 'gateway-gls-sidebar-collapsed';
const legacyKey = 'gateway-glps-sidebar-collapsed';

function setup(storage) {
    function element() {
        const classes = new Set();
        return {
            listeners: {}, attributes: {},
            classList: {
                add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name),
                toggle(name, active) { if (active) classes.add(name); else classes.delete(name); },
            },
            addEventListener(type, handler) { this.listeners[type] = handler; },
            setAttribute(name, value) { this.attributes[name] = value; },
        };
    }
    const nodes = Object.fromEntries(['gatewayShell', 'gatewaySidebar', 'sidebarCollapseButton', 'mobileMenuButton', 'mobileMenuOverlay'].map(id => [id, element()]));
    vm.runInNewContext(script, {
        document: { getElementById: id => nodes[id], body: element(), addEventListener() {} },
        window: { matchMedia: () => ({ matches: false, addEventListener() {} }) },
        localStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) },
    });
    return nodes;
}

test('a pre-rename sidebar preference migrates and subsequent changes persist under GLS', () => {
    const storage = new Map([[legacyKey, 'true']]);
    const nodes = setup(storage);
    assert.equal(nodes.gatewayShell.classList.contains('is-collapsed'), true);
    assert.equal(storage.get(currentKey), 'true');
    assert.equal(storage.has(legacyKey), false);
    nodes.sidebarCollapseButton.listeners.click();
    assert.equal(storage.get(currentKey), 'false');
    assert.equal(setup(storage).gatewayShell.classList.contains('is-collapsed'), false);
});

test('an explicit current preference wins over the legacy value', () => {
    const storage = new Map([[legacyKey, 'true'], [currentKey, 'false']]);
    assert.equal(setup(storage).gatewayShell.classList.contains('is-collapsed'), false);
    assert.equal(storage.has(legacyKey), false);
});
