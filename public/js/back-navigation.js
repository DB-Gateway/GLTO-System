(() => {
    const stateKey = 'glsBackNavigation';
    const storageKey = 'gls-back-navigation:last-page';
    const completionKey = 'gls-back-navigation:completion';
    const root = new URL(document.currentScript.dataset.appRoot, window.location.href);
    const rootPath = root.pathname.replace(/\/$/, '');
    const method = document.currentScript.dataset.requestMethod;
    const tableUrl = document.currentScript.dataset.tableUrl;
    const transferTableUrl = document.currentScript.dataset.transferTableUrl;
    const transmittalTableUrl = document.currentScript.dataset.transmittalTableUrl;
    const completedTable = document.currentScript.dataset.completedTable;

    function internalUrl(value) {
        if (!value || typeof value !== 'string') return null;
        if (!value.startsWith('/') && !/^https?:\/\//i.test(value)) return null;
        try {
            const url = new URL(value, window.location.href);
            if (url.origin !== root.origin || url.username || url.password) return null;
            if (rootPath && url.pathname !== rootPath && !url.pathname.startsWith(`${rootPath}/`)) return null;
            return url.href;
        } catch (_) {
            return null;
        }
    }

    function pageUrl(value) {
        const href = internalUrl(value);
        return href ? href.split('#')[0] : null;
    }

    function cleanTableUrl(value) {
        const href = internalUrl(value);
        if (!href) return null;
        const url = new URL(href);
        const tables = [tableUrl, transferTableUrl, transmittalTableUrl].map(pageUrl).filter(Boolean);
        if (!tables.some(table => new URL(table).pathname === url.pathname)) return null;
        for (const name of [...url.searchParams.keys()]) {
            if (/^(?:compose_record|compose_type|composer_resume|open_import|draft|draft_token|source_rfp|source_rfp_id|selection_reset|registration_plate_request_composer)$/.test(name)
                || /^record_ids(?:\[.*\])?$/.test(name)) url.searchParams.delete(name);
        }
        url.hash = '';
        return url.href;
    }

    function readCompletion() {
        try {
            const value = JSON.parse(window.sessionStorage.getItem(completionKey));
            if (Number.isSafeInteger(value?.revision) && value.revision > 0 && cleanTableUrl(value.tableUrl)) return value;
        } catch (_) {
            // A completed page can still use its direct table link without storage.
        }
        return null;
    }

    const currentUrl = window.location.href;
    const referrer = internalUrl(document.referrer);
    let lastPage;
    try {
        lastPage = JSON.parse(window.sessionStorage.getItem(storageKey));
    } catch (_) {
        // Referrers and ordinary fallback links still work without storage.
    }

    const saved = window.history.state?.[stateKey];
    const latestCompletion = readCompletion();
    const cameFromLastPage = referrer && lastPage && pageUrl(referrer) === pageUrl(lastPage.url);
    let navigation;
    if (saved && pageUrl(saved.url) === pageUrl(currentUrl)) {
        navigation = { ...saved, backUrl: internalUrl(saved.backUrl) };
    } else {
        const sameTab = cameFromLastPage && window.history.length === lastPage.historyLength + 1;
        const repeatsPage = pageUrl(referrer) === pageUrl(currentUrl);
        // Validation redirects should keep the original source. Never return to
        // a POST response, which could ask the browser to resubmit a form.
        const skipSource = cameFromLastPage && (repeatsPage || lastPage.method !== 'GET');
        let backUrl = sameTab ? internalUrl(lastPage.url) : referrer;
        let backSteps = sameTab ? 1 : null;
        if (skipSource) {
            backUrl = internalUrl(lastPage.backUrl);
            backSteps = sameTab && lastPage.backSteps ? lastPage.backSteps + 1 : null;
        } else if (repeatsPage) {
            backUrl = null;
            backSteps = null;
        }
        navigation = {
            backUrl,
            backSteps,
            forceTable: Boolean(skipSource && lastPage.forceTable),
            tableUrl: cameFromLastPage ? cleanTableUrl(lastPage.tableUrl) : null,
        };
    }
    navigation.tableUrl = cleanTableUrl(currentUrl) || cleanTableUrl(navigation.tableUrl) || cleanTableUrl(referrer);
    navigation.completionRevision = Number.isSafeInteger(saved?.completionRevision)
        ? saved.completionRevision : (saved ? 0 : latestCompletion?.revision || 0);

    const links = Array.from(document.querySelectorAll('a[data-back-link]'), link => ({
        link,
        fallback: internalUrl(link.getAttribute('href')),
        returnUrl: internalUrl(link.dataset.backReturn),
    }));

    function destination({ fallback, returnUrl }) {
        if (navigation.forceTable) return cleanTableUrl(navigation.backUrl) || cleanTableUrl(tableUrl) || fallback;
        if (returnUrl && navigation.backUrl) {
            const source = new URL(navigation.backUrl);
            const selection = new URL(returnUrl);
            if (source.pathname === selection.pathname) {
                // Keep table filters while restoring an unfinished RFP selection.
                for (const name of new Set(selection.searchParams.keys())) {
                    source.searchParams.delete(name);
                    selection.searchParams.getAll(name).forEach(value => source.searchParams.append(name, value));
                }
                return source.href;
            }
        }
        return returnUrl || navigation.backUrl || fallback;
    }

    function updateLinks() {
        links.forEach(control => {
            const target = destination(control);
            if (target) control.link.href = target;
        });
    }

    function rememberPage() {
        navigation = {
            ...navigation,
            url: window.location.href,
            method,
            historyLength: window.history.length,
        };
        try {
            window.history.replaceState({ ...window.history.state, [stateKey]: navigation }, '');
        } catch (_) {
            // The links can still navigate directly when history is unavailable.
        }
        try {
            window.sessionStorage.setItem(storageKey, JSON.stringify(navigation));
        } catch (_) {
            // Browser storage can be disabled independently of history.
        }
    }

    function completeAction(fallback, restoredCompletion = null) {
        const target = (restoredCompletion && cleanTableUrl(restoredCompletion.tableUrl))
            || cleanTableUrl(navigation.tableUrl) || cleanTableUrl(fallback) || cleanTableUrl(tableUrl);
        if (!target) return;
        const revision = restoredCompletion?.revision
            || Math.max(navigation.completionRevision, readCompletion()?.revision || 0) + 1;
        navigation = { ...navigation, backUrl: target, backSteps: null, tableUrl: target, forceTable: true, completionRevision: revision };
        if (!restoredCompletion) {
            try {
                window.sessionStorage.setItem(completionKey, JSON.stringify({ revision, tableUrl: target }));
            } catch (_) {
                // The current page still bypasses the completed form.
            }
        }
        rememberPage();
        updateLinks();
    }

    function restoreCompletedNavigation() {
        const completion = readCompletion();
        if (completion && completion.revision > navigation.completionRevision) {
            completeAction(completion.tableUrl, completion);
        }
    }

    if (cleanTableUrl(completedTable)) completeAction(completedTable);
    else {
        restoreCompletedNavigation();
        rememberPage();
        updateLinks();
    }
    // Also preserve context when another feature updates the URL or clears
    // history.state before reloading (for example, registration uploads).
    window.addEventListener('pagehide', rememberPage);
    window.addEventListener('pageshow', () => { restoreCompletedNavigation(); rememberPage(); updateLinks(); });

    links.forEach(control => {
        const { link } = control;
        link.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            if (link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
            const target = destination(control);
            // A fresh GET clears cached composers and confirmation dialogs.
            // Returning through history can restore their submitted form state.
            if (navigation.forceTable || target !== navigation.backUrl) return;

            let steps = navigation.backSteps;
            // The Navigation API can locate the source even after in-page
            // anchors add history entries. Older browsers use the saved offset.
            const entries = window.navigation?.entries();
            const currentIndex = window.navigation?.currentEntry?.index;
            if (entries && currentIndex >= 0) {
                // Prefer the saved entry when redirects repeat the same URL.
                // Otherwise locate the source past any same-page anchors.
                if (!Number.isInteger(steps) || entries[currentIndex - steps]?.url !== target) {
                    steps = null;
                    for (let index = currentIndex - 1; index >= 0; index -= 1) {
                        if (entries[index].url === target) {
                            steps = currentIndex - index;
                            break;
                        }
                    }
                }
            }
            if (!Number.isInteger(steps) || steps <= 0 || window.history.length <= steps) return;

            event.preventDefault();
            if (window.GLSLoading && !window.GLSLoading.navigation()) return;
            window.history.go(-steps);
        });
    });

    // AJAX confirmations can stay on the same page or reload it. The server
    // marks actual successful mutations, so previews and failed saves keep Back.
    const originalFetch = window.fetch;
    if (typeof originalFetch === 'function') {
        window.fetch = function(input, options = {}) {
            const url = internalUrl(typeof input === 'string' || input instanceof URL ? String(input) : input?.url);
            const requestMethod = String(options.method || input?.method || 'GET').toUpperCase();
            const result = originalFetch.call(this, input, options);
            if (!url || ['GET', 'HEAD', 'OPTIONS'].includes(requestMethod)) return result;
            return Promise.resolve(result).then(response => {
                const target = response.headers?.get?.('X-GLS-Back-To-Table');
                if (response.ok && cleanTableUrl(target)) completeAction(target);
                return response;
            });
        };
    }
})();
