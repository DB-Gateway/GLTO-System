(() => {
    const element = document.getElementById('browserPushConfig');
    if (!element) return;

    const config = JSON.parse(element.textContent);
    const toggle = document.querySelector('[data-push-toggle]');
    const status = document.querySelector('[data-push-status]');
    const test = document.querySelector('[data-push-test]');
    const prompt = document.getElementById('browserPushPrompt');
    const promptStatus = prompt.querySelector('[data-push-prompt-status]');
    const enable = prompt.querySelector('[data-push-enable]');
    const dismiss = prompt.querySelector('[data-push-dismiss]');
    const storageKey = `glps-push:${config.workerUrl}:${config.userId}`;
    const sessionSyncKey = `glps-push-session:${config.workerUrl}:${config.userId}:${config.publicKey || ''}`;
    let registrationPromise;
    let enabled = false;
    let busy = false;

    const sessionState = () => {
        try { return sessionStorage.getItem(sessionSyncKey); }
        catch { return null; }
    };
    const saveSessionState = value => {
        try {
            if (value === null) sessionStorage.removeItem(sessionSyncKey);
            else sessionStorage.setItem(sessionSyncKey, value);
        } catch { /* Ignore storage restrictions. */ }
    };

    const preference = () => {
        try { return JSON.parse(localStorage.getItem(storageKey) || '{}'); }
        catch { return {}; }
    };
    const save = value => {
        try { localStorage.setItem(storageKey, JSON.stringify(value)); }
        catch { /* The subscription still works if storage is restricted. */ }
    };
    const message = (text, showInPrompt = false) => {
        status.textContent = text;
        promptStatus.textContent = showInPrompt ? text : '';
    };
    const display = value => {
        enabled = toggle.checked = value;
        test.hidden = !value;
        if (value) prompt.hidden = true;
        message(value ? 'On for this account on this device.' : 'Off on this device.');
    };
    const request = async (url, method, body, { silent = false } = {}) => {
        const response = await fetch(url, {
            method, credentials: 'same-origin', cache: 'no-store',
            glsLoading: silent ? false : undefined,
            headers: {
                Accept: 'application/json', 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'X-GLPS-Account': config.userId,
            },
            body: JSON.stringify(body),
        });
        if (response.redirected || [401, 403, 409, 419].includes(response.status)) {
            prompt.hidden = true;
            throw new Error('Reload the page and sign in again.');
        }
        if (!response.ok) throw new Error('Could not save notification settings. Please try again.');
    };
    const registration = () => {
        registrationPromise ??= navigator.serviceWorker.register(config.workerUrl, { updateViaCache: 'none' }).then(async result => {
            if (result.active?.state === 'activated') return result;
            await new Promise((resolve, reject) => {
                const worker = result.active || result.installing || result.waiting;
                if (!worker) {
                    reject(new Error('Reload the page and try again.'));
                    return;
                }
                const finish = error => {
                    clearTimeout(timeout);
                    worker.removeEventListener('statechange', check);
                    if (error) reject(error);
                    else resolve();
                };
                const check = () => {
                    if (worker.state === 'activated') finish();
                    else if (worker.state === 'redundant') finish(new Error('Desktop notification setup failed.'));
                };
                const timeout = setTimeout(() => finish(new Error('Desktop notification setup timed out.')), 15000);
                worker.addEventListener('statechange', check);
                check();
            });
            return result;
        }).catch(error => { registrationPromise = null; throw error; });
        return registrationPromise;
    };
    const applicationKey = () => {
        const value = String(config.publicKey || '').trim().replace(/-/g, '+').replace(/_/g, '/');
        try {
            const key = Uint8Array.from(atob(value.padEnd(Math.ceil(value.length / 4) * 4, '=')), char => char.charCodeAt(0));
            if (key.length === 65 && key[0] === 4) return key;
        } catch { /* Report invalid keys as a server configuration problem. */ }
        throw new Error('Desktop notification setup is incomplete. Contact your administrator.');
    };
    const subscribe = async (worker, key) => {
        const create = () => worker.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
        try { return await create(); }
        catch (error) {
            if (error.name !== 'AbortError' && !/push service (error|not available)/i.test(error.message)) throw error;
            if (navigator.onLine === false) throw new Error('Reconnect to the internet and try again.');
            message('Connecting to the browser notification service…', true);
            await new Promise(resolve => setTimeout(resolve, 800));
            try { return await create(); }
            catch {
                throw new Error(await navigator.brave?.isBrave?.()
                    ? 'In Brave, turn on “Use Google services for push messaging” in browser privacy settings and try again.'
                    : 'The browser could not reach its notification service. Check your connection and try again.');
            }
        }
    };
    const sync = async ({ silent = false } = {}) => {
        const worker = await registration();
        const key = applicationKey();
        let subscription = await worker.pushManager.getSubscription();
        const previousKey = subscription?.options.applicationServerKey;
        if (previousKey && String(new Uint8Array(previousKey)) !== String(key)) {
            await request(config.unsubscribeUrl, 'DELETE', { endpoint: subscription.endpoint }, { silent });
            await subscription.unsubscribe();
            subscription = null;
        }
        subscription ??= await subscribe(worker, key);
        await request(config.subscribeUrl, 'POST', subscription.toJSON(), { silent });
        save({ enabled: true });
        saveSessionState('synced');
        display(true);
        return worker;
    };
    const notify = worker => worker.showNotification('Gateway New Vehicle Registration System', {
        body: 'Desktop notifications are active on this device.',
        icon: config.iconUrl,
        tag: 'glps-notification-test',
        data: { url: location.href },
    });

    const setEnabled = async value => {
        if (busy) return;
        busy = toggle.disabled = enable.disabled = true;
        try {
            if (value) {
                const permission = await Notification.requestPermission();
                if (permission === 'denied') {
                    throw new Error('Allow notifications in your browser’s site settings, then reload.');
                }
                if (permission !== 'granted') {
                    throw new Error('You can enable notifications when you are ready.');
                }
                const worker = await sync();
                await notify(worker).catch(() => message('On. Check your device notification settings if the test alert did not appear.'));
            } else {
                const worker = await registration();
                const subscription = await worker.pushManager.getSubscription();
                await request(config.unsubscribeUrl, 'DELETE', subscription ? { endpoint: subscription.endpoint } : {});
                save({ enabled: false, dismissedUntil: Date.now() + 365 * 86400000 });
                saveSessionState(null);
                display(false);
                if (subscription) await subscription.unsubscribe().catch(() => {});
            }
        } catch (error) {
            toggle.checked = enabled;
            message(error.message, true);
        } finally {
            busy = toggle.disabled = enable.disabled = false;
        }
    };
    toggle.addEventListener('change', () => void setEnabled(toggle.checked));
    enable.addEventListener('click', () => void setEnabled(true));
    dismiss.addEventListener('click', () => {
        save({ ...preference(), dismissedUntil: Date.now() + 7 * 86400000 });
        prompt.hidden = true;
    });
    test.addEventListener('click', async () => {
        try {
            await notify(await registration());
            message('Test sent. If it did not appear, check your device notification settings.');
        } catch (error) { message(error.message); }
    });
    navigator.serviceWorker?.addEventListener('message', event => {
        if (event.data?.type === 'glps:notification-received') {
            window.dispatchEvent(new CustomEvent('gateway:push-received'));
        }
    });
    window.addEventListener('online', () => {
        if (enabled && preference().enabled && !busy) void sync({ silent: true }).catch(error => message(error.message));
    });
    window.addEventListener('storage', event => {
        if (event.key === storageKey && !preference().enabled) {
            saveSessionState(null);
            display(false);
        }
    });

    const initialize = async () => {
        const ios = /iPad|iPhone|iPod/.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        if (!window.isSecureContext) return message('Desktop notifications need HTTPS or localhost.');
        if (ios && !window.matchMedia('(display-mode: standalone)').matches && !navigator.standalone) {
            return message('Add Gateway New Vehicle Registration System to your Home Screen from Safari, then open it there to enable notifications.');
        }
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            return message('Desktop notifications are unavailable in this browser.');
        }
        if (!config.configured) return message('Desktop notifications are awaiting server setup.');
        if (Notification.permission === 'denied') {
            if (sessionState() !== 'denied') {
                await request(config.unsubscribeUrl, 'DELETE', {}, { silent: true }).catch(() => {});
                saveSessionState('denied');
            }
            return message('Allow notifications in your browser’s site settings, then reload.');
        }
        const settings = preference();
        if (Notification.permission === 'granted' && settings.enabled) {
            display(true);
            toggle.disabled = false;
            if (sessionState() === 'synced') return;
            try {
                await sync({ silent: true });
            } catch (error) {
                display(false);
                throw error;
            }
            return;
        }
        display(false);
        try {
            if (!(settings.dismissedUntil > Date.now())) prompt.hidden = false;
        } finally {
            toggle.disabled = false;
        }
    };
    void initialize().catch(error => message(error.message, true));
})();
