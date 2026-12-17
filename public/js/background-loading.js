(() => {
    'use strict';
    if (window.GLSBackgroundLoading) return;

    const INLINE_WORKER_SOURCE = [
        "'use strict';",
        'const timers = new Map();',
        "self.addEventListener('message', event => {",
        "  const d = event.data; if (!d || typeof d !== 'object') return;",
        "  if (d.type === 'setInterval') {",
        '    const h = setInterval(() => self.postMessage({ type: "tick", id: d.id, now: Date.now() }), Math.max(10, Number(d.delay) || 0));',
        '    timers.set(d.id, { k: "i", h });',
        "  } else if (d.type === 'setTimeout') {",
        '    const h = setTimeout(() => { timers.delete(d.id); self.postMessage({ type: "tick", id: d.id, now: Date.now() }); }, Math.max(0, Number(d.delay) || 0));',
        '    timers.set(d.id, { k: "t", h });',
        "  } else if (d.type === 'clear') {",
        '    const e = timers.get(d.id); if (!e) return;',
        '    if (e.k === "i") clearInterval(e.h); else clearTimeout(e.h);',
        '    timers.delete(d.id);',
        '  }',
        '});',
    ].join('\n');

    const currentScript = typeof document !== 'undefined' ? document.currentScript : null;
    const configuredWorkerUrl = currentScript?.dataset?.workerUrl || resolveSiblingWorkerUrl(currentScript?.src);

    const nativeSetTimeout = typeof window.setTimeout === 'function'
        ? window.setTimeout.bind(window)
        : (typeof setTimeout === 'function' ? setTimeout : null);
    const nativeClearTimeout = typeof window.clearTimeout === 'function'
        ? window.clearTimeout.bind(window)
        : (typeof clearTimeout === 'function' ? clearTimeout : null);
    const nativeSetInterval = typeof window.setInterval === 'function'
        ? window.setInterval.bind(window)
        : (typeof setInterval === 'function' ? setInterval : null);
    const nativeClearInterval = typeof window.clearInterval === 'function'
        ? window.clearInterval.bind(window)
        : (typeof clearInterval === 'function' ? clearInterval : null);

    let nextTimerId = 1;
    const activeTimers = new Map();

    // Worker transport state: 'idle' -> 'external' -> 'blob' -> 'native'
    let worker = null;
    let workerMode = 'idle';
    let blobWorkerUrl = null;
    let externalWorkerFailed = false;
    let blobWorkerFailed = false;

    // Web Lock keep-alive state to discourage browser tab freezing while loading UI is active.
    const tabInstanceId = createTabInstanceId();
    const keepAliveTokens = new Set();
    let lockPending = false;
    let releaseLockResolver = null;

    function resolveSiblingWorkerUrl(scriptSrc) {
        if (!scriptSrc) return null;
        try {
            return new URL('background-timer-worker.js', scriptSrc).href;
        } catch (_) {
            return null;
        }
    }

    function createTabInstanceId() {
        try {
            if (typeof window.crypto?.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
            if (typeof window.crypto?.getRandomValues === 'function') {
                const bytes = new Uint8Array(8);
                window.crypto.getRandomValues(bytes);
                return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
            }
        } catch (_) {}
        return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
    }

    function now() {
        return Date.now();
    }

    function ensureWebLock() {
        if (lockPending || releaseLockResolver) return;
        if (typeof navigator === 'undefined' || typeof navigator.locks?.request !== 'function') return;
        lockPending = true;
        try {
            navigator.locks.request('gls-loading-keepalive-' + tabInstanceId, () => {
                lockPending = false;
                if (keepAliveTokens.size === 0) return Promise.resolve();
                return new Promise(resolve => {
                    releaseLockResolver = resolve;
                });
            }).catch(() => {
                lockPending = false;
                releaseLockResolver = null;
            });
        } catch (_) {
            lockPending = false;
            releaseLockResolver = null;
        }
    }

    function releaseWebLock() {
        if (typeof releaseLockResolver === 'function') {
            const resolve = releaseLockResolver;
            releaseLockResolver = null;
            try { resolve(); } catch (_) {}
        }
        lockPending = false;
    }

    function keepAlive() {
        const token = Symbol('gls-keep-alive');
        let released = false;
        keepAliveTokens.add(token);
        ensureWebLock();
        return () => {
            if (released) return;
            released = true;
            if (keepAliveTokens.delete(token) && keepAliveTokens.size === 0) {
                releaseWebLock();
            }
        };
    }

    function revokeBlobWorkerUrl() {
        if (blobWorkerUrl && typeof URL?.revokeObjectURL === 'function') {
            try { URL.revokeObjectURL(blobWorkerUrl); } catch (_) {}
        }
        blobWorkerUrl = null;
    }

    function terminateWorker() {
        if (worker) {
            try { worker.terminate(); } catch (_) {}
            worker = null;
        }
        if (workerMode === 'blob') revokeBlobWorkerUrl();
        workerMode = 'idle';
    }

    function scheduleOnNative(entry) {
        if (entry.cleared) return;
        const elapsed = Math.max(0, now() - entry.startedAt);
        if (entry.kind === 'interval') {
            if (!nativeSetInterval) return;
            entry.transport = 'native';
            entry.nativeHandle = nativeSetInterval(() => runTimerCallback(entry.id), entry.delay);
        } else {
            if (!nativeSetTimeout) return;
            const remaining = Math.max(0, entry.delay - elapsed);
            entry.transport = 'native';
            entry.nativeHandle = nativeSetTimeout(() => runTimerCallback(entry.id), remaining);
        }
    }

    function scheduleOnWorker(entry, targetWorker) {
        if (entry.cleared) return;
        const elapsed = Math.max(0, now() - entry.startedAt);
        const delay = entry.kind === 'timeout' ? Math.max(0, entry.delay - elapsed) : entry.delay;
        entry.transport = 'worker';
        entry.nativeHandle = null;
        targetWorker.postMessage({
            type: entry.kind === 'interval' ? 'setInterval' : 'setTimeout',
            id: entry.id,
            delay,
        });
    }

    function migrateActiveTimers() {
        const target = ensureWorker();
        for (const entry of activeTimers.values()) {
            if (entry.cleared || entry.transport === 'native') continue;
            if (target) {
                try {
                    scheduleOnWorker(entry, target);
                    continue;
                } catch (_) {
                    // Fall through to native timer below.
                }
            }
            scheduleOnNative(entry);
        }
    }

    function attachWorkerListeners(instance, mode) {
        instance.addEventListener('message', event => {
            const data = event.data;
            if (!data || data.type !== 'tick') return;
            runTimerCallback(data.id);
        });
        instance.addEventListener('error', event => {
            if (event && typeof event.preventDefault === 'function') event.preventDefault();
            if (worker !== instance) return;
            if (mode === 'external') externalWorkerFailed = true;
            else if (mode === 'blob') blobWorkerFailed = true;
            terminateWorker();
            migrateActiveTimers();
        });
    }

    function ensureWorker() {
        if (worker) return worker;
        if (typeof window.Worker !== 'function') {
            workerMode = 'native';
            return null;
        }

        if (!externalWorkerFailed && configuredWorkerUrl) {
            try {
                const external = new window.Worker(configuredWorkerUrl);
                worker = external;
                workerMode = 'external';
                attachWorkerListeners(external, 'external');
                return worker;
            } catch (_) {
                externalWorkerFailed = true;
            }
        }

        if (!blobWorkerFailed && typeof Blob === 'function' && typeof URL?.createObjectURL === 'function') {
            try {
                blobWorkerUrl = URL.createObjectURL(new Blob([INLINE_WORKER_SOURCE], { type: 'application/javascript' }));
                const inline = new window.Worker(blobWorkerUrl);
                worker = inline;
                workerMode = 'blob';
                attachWorkerListeners(inline, 'blob');
                return worker;
            } catch (_) {
                revokeBlobWorkerUrl();
                blobWorkerFailed = true;
            }
        }

        workerMode = 'native';
        return null;
    }

    function runTimerCallback(id) {
        const entry = activeTimers.get(id);
        if (!entry || entry.cleared) return;
        if (entry.kind === 'timeout') {
            activeTimers.delete(id);
            entry.cleared = true;
        }
        try {
            entry.callback();
        } catch (error) {
            if (typeof console !== 'undefined' && typeof console.error === 'function') {
                console.error(error);
            }
        }
    }

    function scheduleTimer(kind, callback, delay = 0) {
        if (typeof callback !== 'function') return 0;
        const id = nextTimerId++;
        const normalizedDelay = Math.max(0, Number(delay) || 0);
        const entry = {
            id,
            kind,
            callback,
            delay: kind === 'interval' ? Math.max(10, normalizedDelay) : normalizedDelay,
            startedAt: now(),
            transport: null,
            nativeHandle: null,
            cleared: false,
        };
        activeTimers.set(id, entry);

        // Avoid spawning a Web Worker thread for immediate 0ms macrotasks on visible tabs.
        if (kind === 'timeout' && normalizedDelay === 0 && !worker && !document.hidden) {
            scheduleOnNative(entry);
            return id;
        }

        const targetWorker = ensureWorker();
        if (targetWorker) {
            try {
                scheduleOnWorker(entry, targetWorker);
                return id;
            } catch (_) {
                if (workerMode === 'external') externalWorkerFailed = true;
                else if (workerMode === 'blob') blobWorkerFailed = true;
                terminateWorker();
                const fallbackWorker = ensureWorker();
                if (fallbackWorker) {
                    try {
                        scheduleOnWorker(entry, fallbackWorker);
                        return id;
                    } catch (_) {
                        blobWorkerFailed = true;
                        terminateWorker();
                    }
                }
            }
        }

        scheduleOnNative(entry);
        return id;
    }

    function clearTimer(id) {
        if (!id) return;
        const entry = activeTimers.get(id);
        if (!entry) return;
        entry.cleared = true;
        activeTimers.delete(id);

        if (entry.transport === 'worker' && worker) {
            try { worker.postMessage({ type: 'clear', id }); } catch (_) {}
        } else if (entry.transport === 'native' && entry.nativeHandle !== null) {
            if (entry.kind === 'interval' && nativeClearInterval) nativeClearInterval(entry.nativeHandle);
            else if (entry.kind === 'timeout' && nativeClearTimeout) nativeClearTimeout(entry.nativeHandle);
        }
    }

    function bgSetInterval(callback, delay = 50) {
        return scheduleTimer('interval', callback, delay);
    }

    function bgClearInterval(id) {
        clearTimer(id);
    }

    function bgSetTimeout(callback, delay = 0) {
        return scheduleTimer('timeout', callback, delay);
    }

    function bgClearTimeout(id) {
        clearTimer(id);
    }

    function wait(delay = 0) {
        return new Promise(resolve => {
            bgSetTimeout(resolve, delay);
        });
    }

    /**
     * Advance a progress value along a piecewise rate curve over real elapsed
     * tick equivalents so progress matches wall-clock speed in foreground and
     * background tabs alike.
     *
     * @param {number} currentValue
     * @param {number} elapsedSteps  elapsedMs / baseIntervalMs
     * @param {Array<[number, number, number]>} stages  [threshold, baseRate, randomSpan]
     * @param {number} cap  upper cap (e.g. 98.8)
     */
    function advanceCurve(currentValue, elapsedSteps, stages, cap = 98.8) {
        let value = Number.isFinite(currentValue) ? currentValue : 0;
        let remaining = Math.min(Math.max(0, Number(elapsedSteps) || 0), 3000);
        if (remaining <= 0 || value >= cap) return Math.min(value, cap);

        while (remaining > 0 && value < cap) {
            const fraction = Math.min(1, remaining);
            let step = 0;
            for (let i = 0; i < stages.length; i++) {
                const [threshold, baseRate, randomSpan] = stages[i];
                if (value < threshold) {
                    step = baseRate + Math.random() * randomSpan;
                    break;
                }
            }
            if (step <= 0) break;
            const next = value + step * fraction;
            if (next >= cap) {
                value = cap;
                break;
            }
            value = next;
            remaining -= fraction;
        }
        return value;
    }

    /**
     * Run a background-resilient interval that:
     *  1. Executes on the unthrottled Web Worker timer (not throttled in background tabs)
     *  2. Passes real wall-clock elapsedMs since the previous invocation
     *  3. Immediately syncs when the user returns to the tab (visibilitychange / focus)
     *  4. Holds a Web Lock keep-alive while running so Chromium won't freeze the tab
     */
    function createInterval(callback, delayMs = 45, options = {}) {
        const baseDelay = Math.max(10, Number(delayMs) || 45);
        const syncOnVisible = options.syncOnVisible !== false;
        const holdLock = options.keepAlive !== false;
        let stopped = false;
        let lastTickAt = now();
        const releaseLock = holdLock ? keepAlive() : null;

        function dispatch(fromVisibility) {
            if (stopped) return;
            const current = now();
            const rawElapsed = Math.max(0, current - lastTickAt);
            // If a synchronous/mocked clock did not advance during a scheduled tick,
            // treat the tick as one base interval so deterministic tests still progress.
            const elapsedMs = (!fromVisibility && rawElapsed === 0) ? baseDelay : rawElapsed;
            if (fromVisibility && elapsedMs <= 0) return;
            lastTickAt = current;
            callback({
                elapsedMs,
                elapsedSteps: elapsedMs / baseDelay,
                now: current,
                fromVisibility,
            });
        }

        const timerId = bgSetInterval(() => dispatch(false), baseDelay);

        const onVisibility = () => {
            if (typeof document !== 'undefined' && document.hidden) return;
            dispatch(true);
        };
        const onFocus = () => dispatch(true);

        if (syncOnVisible) {
            if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
                document.addEventListener('visibilitychange', onVisibility);
            }
            if (typeof window.addEventListener === 'function') {
                window.addEventListener('focus', onFocus);
            }
        }

        return function stop() {
            if (stopped) return;
            stopped = true;
            bgClearInterval(timerId);
            if (syncOnVisible) {
                if (typeof document !== 'undefined' && typeof document.removeEventListener === 'function') {
                    document.removeEventListener('visibilitychange', onVisibility);
                }
                if (typeof window.removeEventListener === 'function') {
                    window.removeEventListener('focus', onFocus);
                }
            }
            if (releaseLock) releaseLock();
        };
    }

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('pagehide', () => {
            for (const id of [...activeTimers.keys()]) {
                clearTimer(id);
            }
            keepAliveTokens.clear();
            releaseWebLock();
            terminateWorker();
        });
    }

    window.GLSBackgroundLoading = Object.freeze({
        setInterval: bgSetInterval,
        clearInterval: bgClearInterval,
        setTimeout: bgSetTimeout,
        clearTimeout: bgClearTimeout,
        wait,
        keepAlive,
        advanceCurve,
        createInterval,
        get workerMode() { return workerMode; },
    });
})();
