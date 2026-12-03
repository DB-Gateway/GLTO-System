/* Notification delivery only. Authenticated pages and responses are never cached. */
self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));

const scopedUrl = value => {
    const scope = new URL(self.registration.scope);
    const fallback = new URL('dashboard', scope);
    try {
        const target = new URL(value || fallback, scope);
        return target.origin === scope.origin && target.pathname.startsWith(scope.pathname) ? target.href : fallback.href;
    } catch { return fallback.href; }
};

self.addEventListener('push', event => {
    event.waitUntil((async () => {
        let id;
        try { id = event.data?.json()?.id; }
        catch { return; }
        if (typeof id !== 'string' || !/^[0-9a-f-]{36}$/i.test(id)) return;

        const path = 'notifications/' + encodeURIComponent(id);
        let notice;
        try {
            const response = await fetch(scopedUrl(path + '/preview'), {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error', headers: { Accept: 'application/json' },
            });
            if (!response.ok) return;
            notice = await response.json();
        } catch {
            await self.registration.showNotification('Gateway New Vehicle Registration System', {
                body: 'Open Gateway New Vehicle Registration System to check for updates.',
                icon: scopedUrl('images/gateway-logo.png'),
                tag: 'glps-notification',
                data: { url: scopedUrl() },
            });
            return;
        }
        await self.registration.showNotification(notice.title, {
            body: notice.body,
            icon: scopedUrl('images/gateway-logo.png'),
            tag: 'glps-' + id,
            data: { url: scopedUrl(path + '/open') },
        });
        const windows = await self.clients.matchAll({ type: 'window' });
        windows.forEach(client => client.postMessage({ type: 'glps:notification-received' }));
    })());
});

self.addEventListener('notificationclick', event => {
    event.notification.close();
    event.waitUntil((async () => {
        const url = scopedUrl(event.notification.data?.url);
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const existing = windows.find(client => client.url === url);
        return existing ? existing.focus() : self.clients.openWindow(url);
    })());
});
