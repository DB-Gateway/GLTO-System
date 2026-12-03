'use strict';

const timers = new Map();

self.addEventListener('message', event => {
    const data = event.data;
    if (!data || typeof data !== 'object') return;
    const { type, id, delay } = data;

    if (type === 'setInterval') {
        const intervalMs = Math.max(10, Number(delay) || 0);
        const handle = setInterval(() => {
            self.postMessage({ type: 'tick', id, now: Date.now() });
        }, intervalMs);
        timers.set(id, { kind: 'interval', handle });
        return;
    }

    if (type === 'setTimeout') {
        const timeoutMs = Math.max(0, Number(delay) || 0);
        const handle = setTimeout(() => {
            timers.delete(id);
            self.postMessage({ type: 'tick', id, now: Date.now() });
        }, timeoutMs);
        timers.set(id, { kind: 'timeout', handle });
        return;
    }

    if (type === 'clear') {
        const entry = timers.get(id);
        if (!entry) return;
        if (entry.kind === 'interval') clearInterval(entry.handle);
        else clearTimeout(entry.handle);
        timers.delete(id);
    }
});
