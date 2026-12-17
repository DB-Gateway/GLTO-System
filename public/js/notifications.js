(() => {
    const bell = document.getElementById('notificationBell');
    if (!bell) return;

    const summary = bell.querySelector('summary');
    const list = bell.querySelector('[data-notification-list]');
    const badge = bell.querySelector('[data-notification-count]');
    const filter = bell.querySelector('[data-notification-region]');
    const feedback = bell.querySelector('[data-notification-feedback]');
    const more = bell.querySelector('[data-notification-more]');
    const readAll = bell.querySelector('[data-notification-read-all]');
    const displayed = new Set();
    const cacheKey = 'glps:notifications-badge:' + (bell.dataset.userId || '');
    const NAV_FRESH_MS = 45000;
    let nextPage;
    let loadedHistory = false;
    let loading;
    let timer;
    let initialTimer;
    let stopped = false;
    let pendingRenderPayload = null;

    const readCachedBadge = () => {
        try {
            const raw = localStorage.getItem(cacheKey) || sessionStorage.getItem(cacheKey);
            if (!raw) return null;
            const parsed = JSON.parse(raw);
            if (!parsed || String(parsed.userId) !== String(bell.dataset.userId)) return null;
            return parsed;
        } catch (_) {
            return null;
        }
    };

    const writeCachedBadge = (unreadCount) => {
        const serialized = JSON.stringify({
            userId: bell.dataset.userId,
            unreadCount: Number(unreadCount) || 0,
            fetchedAt: Date.now(),
        });
        try { localStorage.setItem(cacheKey, serialized); } catch (_) {}
        try { sessionStorage.setItem(cacheKey, serialized); } catch (_) {}
    };

    const applyBadge = (unreadCount) => {
        const count = Number(unreadCount) || 0;
        badge.textContent = count > 99 ? '99+' : count;
        badge.hidden = count === 0;
        summary.setAttribute('aria-label', 'Notifications, ' + count + ' unread');
    };

    const icons = {
        transfer: 'M3 7h17m-4-4 4 4-4 4M21 17H4m4-4-4 4 4 4',
        upcoming: 'M12 8v4l3 2m6-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
        ageing: 'M10.3 4.7a2 2 0 0 1 3.4 0l7.1 12A2 2 0 0 1 19 20H5a2 2 0 0 1-1.8-3.3ZM12 9v4m0 3h.01',
        completed: 'M5 12l4 4L19 6',
        document: 'M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9Zm0 0v6h6M8 13h8m-8 4h6',
    };

    const iconFor = kind => {
        const name = kind.startsWith('transfer_') ? 'transfer'
            : (kind === 'stage_completed' || kind === 'request_completed' ? 'completed'
                : (kind === 'ageing' || kind === 'upcoming' ? kind : 'document'));
        const ns = 'http://www.w3.org/2000/svg';
        const icon = document.createElementNS(ns, 'svg');
        const path = document.createElementNS(ns, 'path');
        icon.setAttribute('class', 'notification-icon icon-' + name);
        icon.setAttribute('viewBox', '0 0 24 24');
        icon.setAttribute('aria-hidden', 'true');
        path.setAttribute('d', icons[name]);
        icon.append(path);
        return icon;
    };

    const request = async (url, method = 'GET', signal) => {
        const response = await fetch(url, {
            method, signal, credentials: 'same-origin', cache: 'no-store',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'X-GLPS-Account': bell.dataset.userId,
            },
        });
        if (response.redirected || [401, 403, 409, 419].includes(response.status)) {
            stopped = true;
            clearInterval(timer);
            list.replaceChildren();
            filter.disabled = true;
            filter.replaceChildren(new Option('Reload to refresh', ''));
            badge.hidden = more.hidden = true;
            readAll.disabled = true;
            summary.setAttribute('aria-label', 'Notifications');
            throw new Error('Your session changed. Reload this page to view notifications.');
        }
        if (!response.ok) throw new Error('Could not update notifications. Please try again.');
        return response.json();
    };

    const renderNotificationPayload = (data, page, region) => {
        if (page === 1) {
            list.replaceChildren();
            displayed.clear();
            filter.disabled = data.region_locked;
            const regions = data.regions.map(area => new Option(area, area));
            if (data.region_locked) {
                filter.replaceChildren(...(regions.length ? regions : [new Option('No assigned region', '')]));
            } else {
                filter.replaceChildren(new Option('All areas', ''), ...regions);
            }
            if (region && (data.region_locked || !data.regions.includes(region))) {
                void refresh();
                return;
            }
            if (!data.region_locked) filter.value = region;
        }

        const fragment = document.createDocumentFragment();
        for (const item of data.notifications) {
            if (displayed.has(item.id)) continue;
            displayed.add(item.id);
            const row = document.createElement('article');
            row.className = 'notification-item';
            row.classList.toggle('is-unread', !item.read);
            row.classList.toggle('is-ageing', item.kind === 'ageing');

            const link = document.createElement('a');
            link.className = 'notification-link';
            link.href = item.url;
            const title = document.createElement('strong');
            title.textContent = item.title;
            const message = document.createElement('span');
            message.textContent = item.message;
            const details = document.createElement('small');
            details.textContent = [item.region, item.read ? null : 'Unread', item.time].filter(Boolean).join(' · ');
            const copy = document.createElement('span');
            copy.className = 'notification-copy';
            copy.append(title, message, details);
            link.append(iconFor(item.kind), copy);
            row.append(link);
            if (!item.read) {
                const mark = document.createElement('button');
                mark.type = 'button';
                mark.dataset.markRead = '';
                mark.textContent = 'Mark read';
                mark.setAttribute('aria-label', 'Mark as read: ' + item.title);
                mark.addEventListener('click', () => void markRead(item.read_url, mark));
                row.append(mark);
            }
            fragment.append(row);
        }
        if (fragment.childNodes.length) {
            list.append(fragment);
        }
        if (!displayed.size) {
            const empty = document.createElement('p');
            empty.className = 'notification-empty';
            empty.textContent = data.region_locked && !data.regions.length
                ? 'Your account has no assigned region.'
                : (filter.value ? 'No notifications for this area.' : 'You’re all caught up.');
            list.replaceChildren(empty);
        }

        readAll.textContent = filter.value ? 'Mark area read' : 'Mark all read';
        readAll.disabled = (data.filtered_unread_count ?? data.unread_count) === 0;
        nextPage = data.next_page;
        loadedHistory = page > 1;
        more.hidden = !nextPage;
        feedback.textContent = '';
    };

    const refresh = async (page = 1) => {
        if (stopped) return;
        loading?.abort();
        const controller = new AbortController();
        loading = controller;
        const region = filter.disabled ? '' : filter.value;
        const url = new URL(bell.dataset.feedUrl, location.href);
        if (region) url.searchParams.set('region', region);
        if (page > 1) url.searchParams.set('page', page);
        more.disabled = true;
        try {
            const data = await request(url, 'GET', controller.signal);
            if (controller.signal.aborted || stopped) return;
            if (String(data.user_id) !== bell.dataset.userId) throw new Error('Your session changed. Reload this page to view notifications.');
            applyBadge(data.unread_count);
            writeCachedBadge(data.unread_count);
            if (bell.open || page > 1) {
                pendingRenderPayload = null;
                renderNotificationPayload(data, page, region);
            } else {
                // Defer hidden DOM creation until the user actually opens the bell panel.
                pendingRenderPayload = { data, page, region };
                feedback.textContent = '';
            }
        } catch (error) {
            if (!controller.signal.aborted) feedback.textContent = error.message;
        } finally {
            if (loading === controller) {
                loading = null;
                more.disabled = false;
            }
        }
    };

    const markRead = async (url, button) => {
        button.disabled = true;
        try {
            await request(url, 'PATCH');
            await refresh();
        } catch (error) {
            feedback.textContent = error.message;
            button.disabled = stopped;
        }
    };

    readAll.addEventListener('click', () => {
        const url = new URL(bell.dataset.readAllUrl, location.href);
        if (!filter.disabled && filter.value) url.searchParams.set('region', filter.value);
        void markRead(url, readAll);
    });
    more.addEventListener('click', () => { if (nextPage) void refresh(nextPage); });
    filter.addEventListener('change', () => void refresh());
    bell.addEventListener('toggle', () => {
        if (!bell.open) return;
        if (pendingRenderPayload) {
            const payload = pendingRenderPayload;
            pendingRenderPayload = null;
            renderNotificationPayload(payload.data, payload.page, payload.region);
        }
        void refresh();
    });
    document.addEventListener('click', event => { if (!bell.contains(event.target)) bell.open = false; });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && bell.open) {
            bell.open = false;
            summary.focus();
        }
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void refresh(); });
    window.addEventListener('online', () => void refresh());
    window.addEventListener('pageshow', event => { if (event.persisted) void refresh(); });
    window.addEventListener('gateway:push-received', () => void refresh());
    window.addEventListener('pagehide', () => {
        clearTimeout(initialTimer);
        loading?.abort();
    });
    window.addEventListener('storage', event => {
        if (event.key !== cacheKey || !event.newValue) return;
        const shared = readCachedBadge();
        if (shared) applyBadge(shared.unreadCount);
    });
    timer = setInterval(() => {
        if (document.hidden || (bell.open && loadedHistory)) return;
        const shared = readCachedBadge();
        if (!bell.open && shared && Date.now() - Number(shared.fetchedAt || 0) < 28000) {
            applyBadge(shared.unreadCount);
            return;
        }
        void refresh();
    }, 30000);

    const cached = readCachedBadge();
    if (cached) applyBadge(cached.unreadCount);
    const cacheAge = cached ? Date.now() - Number(cached.fetchedAt || 0) : Infinity;
    const initialDelay = cacheAge >= 0 && cacheAge < NAV_FRESH_MS ? Math.max(400, NAV_FRESH_MS - cacheAge) : 150;
    initialTimer = setTimeout(() => {
        if (!document.hidden && !stopped) void refresh();
    }, initialDelay);
})();
