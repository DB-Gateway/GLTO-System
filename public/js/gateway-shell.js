(() => {
    const shell = document.getElementById('gatewayShell');
    const sidebar = document.getElementById('gatewaySidebar');
    const collapseButton = document.getElementById('sidebarCollapseButton');
    const mobileButton = document.getElementById('mobileMenuButton');
    const mobileOverlay = document.getElementById('mobileMenuOverlay');
    const mobileViewport = window.matchMedia('(max-width: 640px)');
    const storageKey = 'gateway-gls-sidebar-collapsed';
    const legacyStorageKey = 'gateway-glps-sidebar-collapsed';

    if (!shell || !sidebar || !collapseButton || !mobileButton || !mobileOverlay) return;

    let collapsed = false;
    try {
        const saved = localStorage.getItem(storageKey);
        const legacy = saved === null ? localStorage.getItem(legacyStorageKey) : null;
        collapsed = (saved ?? legacy) === 'true';
        if (saved === null && legacy !== null) localStorage.setItem(storageKey, legacy);
        localStorage.removeItem(legacyStorageKey);
    } catch (_) {
        // Navigation remains usable when browser storage is unavailable.
    }

    const closeMobileMenu = (restoreFocus = false) => {
        shell.classList.remove('is-mobile-open');
        document.body.classList.remove('gateway-menu-open');
        mobileButton.setAttribute('aria-expanded', 'false');
        mobileButton.setAttribute('aria-label', 'Open navigation');
        sidebar.inert = mobileViewport.matches;
        if (restoreFocus && mobileViewport.matches) mobileButton.focus();
    };

    const syncSidebar = () => {
        closeMobileMenu();
        shell.classList.toggle('is-collapsed', !mobileViewport.matches && collapsed);
        collapseButton.setAttribute('aria-expanded', String(mobileViewport.matches || !collapsed));
    };

    window.closeMobileMenu = closeMobileMenu;
    syncSidebar();
    mobileViewport.addEventListener('change', syncSidebar);

    mobileButton.addEventListener('click', () => {
        if (shell.classList.contains('is-mobile-open')) {
            closeMobileMenu(true);
            return;
        }
        shell.classList.add('is-mobile-open');
        document.body.classList.add('gateway-menu-open');
        sidebar.inert = false;
        mobileButton.setAttribute('aria-expanded', 'true');
        mobileButton.setAttribute('aria-label', 'Close navigation');
        collapseButton.focus();
    });

    mobileOverlay.addEventListener('click', () => closeMobileMenu(true));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && shell.classList.contains('is-mobile-open')) closeMobileMenu(true);
        if (event.key === 'Tab' && mobileViewport.matches && shell.classList.contains('is-mobile-open')) {
            const controls = Array.from(sidebar.querySelectorAll('a[href], button:not([disabled])'))
                .filter((element) => element.getClientRects().length > 0);
            const first = controls[0];
            const last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    collapseButton.addEventListener('click', () => {
        if (mobileViewport.matches) {
            closeMobileMenu(true);
            return;
        }
        collapsed = !collapsed;
        shell.classList.toggle('is-collapsed', collapsed);
        collapseButton.setAttribute('aria-expanded', String(!collapsed));
        try {
            localStorage.setItem(storageKey, String(collapsed));
        } catch (_) {
            // This session can still collapse and expand the sidebar.
        }
    });
})();
