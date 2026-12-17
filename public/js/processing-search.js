(() => {
    const root = document.querySelector('[data-processing-search]');
    if (!root) return;

    const form = root.closest('form');
    const input = root.querySelector('input[name="search"]');
    const dropdown = root.querySelector('[data-search-dropdown]');
    const results = root.querySelector('[data-search-results]');
    const status = root.querySelector('[data-search-status]');
    let timer;
    let controller;
    let revision = 0;
    let options = [];
    let selected = -1;
    let composing = false;
    let lastRenderedQuery = null;

    const resetSelection = () => {
        selected = -1;
        input.removeAttribute('aria-activedescendant');
        options.forEach(option => option.setAttribute('aria-selected', 'false'));
    };
    const close = () => {
        clearTimeout(timer);
        controller?.abort();
        revision += 1;
        dropdown.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        results.removeAttribute('aria-busy');
        resetSelection();
    };
    const show = () => {
        dropdown.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    };
    const render = data => {
        results.replaceChildren();
        options = [];
        resetSelection();
        for (const [key, label] of [['vehicles', 'Vehicles'], ['requests', 'Requests'], ['files', 'Uploaded files']]) {
            const entries = data[key] || [];
            if (!entries.length) continue;
            const group = document.createElement('div');
            group.className = 'unified-search-group';
            group.setAttribute('role', 'group');
            group.setAttribute('aria-label', label);
            const heading = document.createElement('p');
            heading.className = 'unified-search-group-title';
            heading.setAttribute('role', 'presentation');
            heading.textContent = label;
            group.append(heading);
            entries.forEach(entry => {
                const link = document.createElement('a');
                link.className = 'unified-search-result';
                link.id = `processingSearchOption${options.length}`;
                link.href = entry.url;
                link.setAttribute('role', 'option');
                link.setAttribute('aria-selected', 'false');
                link.tabIndex = -1;
                const title = document.createElement('strong');
                title.textContent = entry.title;
                const detail = document.createElement('small');
                detail.textContent = entry.detail;
                link.append(title, detail);
                group.append(link);
                options.push(link);
            });
            results.append(group);
        }
        status.textContent = options.length
            ? ''
            : 'No matching vehicles, requests or uploaded files. Try another search or adjust the filters.';
    };
    const schedule = () => {
        close();
        if (composing || !input.value.trim()) return;
        results.replaceChildren();
        options = [];
        status.textContent = 'Searching…';
        results.setAttribute('aria-busy', 'true');
        show();
        const currentRevision = revision;
        timer = setTimeout(async () => {
            controller = new AbortController();
            const url = new URL(root.dataset.searchUrl, window.location.href);
            url.search = new URLSearchParams(new FormData(form)).toString();
            try {
                const response = await fetch(url, {
                    signal: controller.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    cache: 'no-store',
                });
                if (!response.ok || response.redirected) throw new Error('Search unavailable');
                const data = await response.json();
                if (currentRevision !== revision) return;
                lastRenderedQuery = url.search;
                render(data);
            } catch (error) {
                if (currentRevision !== revision || error.name === 'AbortError') return;
                lastRenderedQuery = null;
                status.textContent = 'Search is unavailable. Type again to retry or use Filter to search the table.';
            } finally {
                if (currentRevision === revision) results.removeAttribute('aria-busy');
            }
        }, 130);
    };

    const reopenOrSchedule = () => {
        if (composing || !input.value.trim()) {
            close();
            return;
        }
        const currentQuery = '?' + new URLSearchParams(new FormData(form)).toString();
        if (lastRenderedQuery === currentQuery && options.length > 0) {
            show();
            return;
        }
        schedule();
    };

    input.addEventListener('input', schedule);
    input.addEventListener('focus', reopenOrSchedule);
    input.addEventListener('compositionstart', () => { composing = true; close(); });
    input.addEventListener('compositionend', () => { composing = false; schedule(); });
    input.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            close();
        } else if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && !dropdown.hidden && options.length) {
            event.preventDefault();
            const direction = event.key === 'ArrowDown' ? 1 : -1;
            selected = selected < 0 ? (direction > 0 ? 0 : options.length - 1)
                : (selected + direction + options.length) % options.length;
            options.forEach((option, index) => option.setAttribute('aria-selected', String(index === selected)));
            input.setAttribute('aria-activedescendant', options[selected].id);
            options[selected].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter' && !dropdown.hidden && selected >= 0) {
            event.preventDefault();
            options[selected].click();
        }
    });
    form.addEventListener('change', event => {
        if (event.target !== input && !dropdown.hidden) schedule();
    });
    form.addEventListener('submit', close);
    document.addEventListener('pointerdown', event => {
        if (!root.contains(event.target)) close();
    });
    root.addEventListener('focusout', event => {
        if (!root.contains(event.relatedTarget)) close();
    });
})();
