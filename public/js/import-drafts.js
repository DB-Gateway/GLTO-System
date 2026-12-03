(function () {
    const control = document.querySelector('[data-import-draft-control]');
    if (!control) return;
    const trigger = control.querySelector('summary');
    const close = () => { control.open = false; trigger.focus(); };
    control.querySelector('[data-close-import-drafts]').addEventListener('click', close);
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && control.open) {
            event.preventDefault();
            close();
        }
    });
    document.addEventListener('click', event => {
        if (control.open && !control.contains(event.target)) control.open = false;
    });

    const existing = control.querySelector('[data-existing-import-draft]');
    const continueLink = existing?.querySelector('[data-continue-import]');
    if (continueLink) {
        control.open = true;
        continueLink.focus();
        window.GLSDialog.confirm('A saved import draft with this filename already exists. Would you like to continue it? Your saved progress has been kept.', {
            title: 'Continue existing draft?',
            confirmText: 'Continue existing draft',
            cancelText: 'Not now',
            tone: 'info',
        }).then(confirmed => {
            if (confirmed) {
                if (window.GLSLoading && !window.GLSLoading.navigation()) return;
                window.location.assign(continueLink.href);
            }
            else {
                control.open = true;
                continueLink.focus();
            }
        });
    }
})();
