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
    let nextPage;
    let loadedHistory = false;
    let loading;
    let timer;
    let stopped = false;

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
                list.append(row);
            }
            if (!displayed.size) {
                const empty = document.createElement('p');
                empty.className = 'notification-empty';
                empty.textContent = data.region_locked && !data.regions.length
                    ? 'Your account has no assigned region.'
                    : (filter.value ? 'No notifications for this area.' : 'You’re all caught up.');
                list.replaceChildren(empty);
            }

            badge.textContent = data.unread_count > 99 ? '99+' : data.unread_count;
            badge.hidden = data.unread_count === 0;
            summary.setAttribute('aria-label', 'Notifications, ' + data.unread_count + ' unread');
            readAll.textContent = filter.value ? 'Mark area read' : 'Mark all read';
            readAll.disabled = (data.filtered_unread_count ?? data.unread_count) === 0;
            nextPage = data.next_page;
            loadedHistory = page > 1;
            more.hidden = !nextPage;
            feedback.textContent = '';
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
    bell.addEventListener('toggle', () => { if (bell.open) void refresh(); });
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
    timer = setInterval(() => { if (!document.hidden && !(bell.open && loadedHistory)) void refresh(); }, 30000);
    void refresh();
})();
