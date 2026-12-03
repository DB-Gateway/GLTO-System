(function () {
    'use strict';

    // Browser dialogs block JavaScript. System dialogs return promises so callers
    // can explicitly wait before submitting, navigating, or moving focus.
    const queue = [];
    const pendingForms = new WeakSet();
    const approvedForms = new WeakSet();
    let active = null;
    let dialog;
    let controls;
    let previousOverflow;

    function createDialog() {
        if (dialog) return;
        dialog = document.createElement('dialog');
        dialog.className = 'gls-system-dialog';
        dialog.setAttribute('aria-labelledby', 'gls-system-dialog-title');
        dialog.setAttribute('aria-describedby', 'gls-system-dialog-message');
        dialog.innerHTML = `
            <div class="gls-system-dialog-content">
                <header class="gls-system-dialog-header">
                    <span class="gls-system-dialog-icon" data-system-dialog-icon aria-hidden="true">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 8v4m0 4h.01"></path></svg>
                    </span>
                    <div class="gls-system-dialog-heading">
                        <p class="gls-system-dialog-brand">Gateway New Vehicle Registration System</p>
                        <h2 id="gls-system-dialog-title" data-system-dialog-title></h2>
                    </div>
                    <button type="button" class="gls-system-dialog-close" data-system-dialog-close aria-label="Close dialog">&times;</button>
                </header>
                <div class="gls-system-dialog-body" data-system-dialog-body>
                    <p id="gls-system-dialog-message" data-system-dialog-message></p>
                    <div class="gls-system-dialog-field" data-system-dialog-field hidden>
                        <label for="gls-system-dialog-input" data-system-dialog-label></label>
                        <input id="gls-system-dialog-input" data-system-dialog-input type="text" autocomplete="off">
                    </div>
                </div>
                <footer class="gls-system-dialog-actions">
                    <button type="button" class="gls-system-dialog-button gls-system-dialog-secondary" data-system-dialog-cancel>Cancel</button>
                    <button type="button" class="gls-system-dialog-button gls-system-dialog-primary" data-system-dialog-confirm>OK</button>
                </footer>
            </div>`;
        controls = Object.fromEntries(['title', 'message', 'body', 'icon', 'close', 'cancel', 'confirm', 'input', 'field', 'label']
            .map(name => [name, dialog.querySelector(`[data-system-dialog-${name}]`)]));
        controls.confirm.addEventListener('click', accept);
        controls.cancel.addEventListener('click', dismiss);
        controls.close.addEventListener('click', dismiss);
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            dismiss();
        });
        // Also settle the promise if another script closes the dialog.
        dialog.addEventListener('close', () => {
            if (active && !dialog.open) finish(cancelValue());
        });
        document.body.appendChild(dialog);
    }

    function cancelValue() {
        return active?.type === 'confirm' ? false : active?.type === 'prompt' ? null : undefined;
    }

    function dismiss() {
        if (active) finish(cancelValue());
    }

    function accept() {
        if (!active) return;
        if (active.type === 'prompt' && !controls.input.reportValidity()) return;
        finish(active.type === 'confirm' ? true : active.type === 'prompt' ? controls.input.value : undefined);
    }

    function finish(value) {
        const request = active;
        if (!request) return;
        controls.input.value = '';
        active = null;
        dialog.close();
        document.body.style.overflow = previousOverflow;
        if (request.opener?.isConnected) request.opener.focus({ preventScroll: true });
        request.resolve(value);
        showNext();
    }

    function showNext() {
        if (active || !queue.length) return;
        createDialog();
        active = queue.shift();
        const { type, message, options } = active;
        active.opener = document.activeElement;
        const tone = ['info', 'warning', 'danger', 'success'].includes(options.tone) ? options.tone : type === 'confirm' ? 'warning' : 'info';
        dialog.dataset.tone = tone;
        dialog.setAttribute('role', type === 'prompt' ? 'dialog' : 'alertdialog');
        controls.title.textContent = options.title || (type === 'confirm' ? 'Please confirm' : type === 'prompt' ? 'Enter details' : 'Notice');
        controls.message.textContent = String(message ?? '');
        const hasMessage = controls.message.textContent.trim() !== '';
        controls.message.hidden = !hasMessage;
        controls.body.hidden = !hasMessage && type !== 'prompt';
        if (hasMessage) dialog.setAttribute('aria-describedby', 'gls-system-dialog-message');
        else dialog.removeAttribute('aria-describedby');
        controls.confirm.textContent = options.confirmText || (type === 'confirm' ? 'Confirm' : 'OK');
        controls.cancel.textContent = options.cancelText || 'Cancel';
        controls.cancel.hidden = type === 'alert';
        controls.field.hidden = type !== 'prompt';
        controls.label.textContent = options.inputLabel || 'Your response';
        controls.input.type = options.inputType === 'password' ? 'password' : 'text';
        controls.input.autocomplete = options.inputType === 'password' ? 'current-password' : 'off';
        controls.input.value = String(options.defaultValue ?? '');
        controls.input.placeholder = options.placeholder || '';
        controls.input.required = Boolean(options.required);
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        dialog.showModal();
        // Cancellation is the safe default for confirmations, particularly deletes.
        const focusTarget = type === 'prompt' ? controls.input : type === 'confirm' ? controls.cancel : controls.confirm;
        focusTarget.focus({ preventScroll: true });
        if (type === 'prompt') controls.input.select();
    }

    function request(type, message, options = {}) {
        return new Promise(resolve => {
            queue.push({ type, message, options: options || {}, resolve });
            showNext();
        });
    }

    window.GLSDialog = Object.freeze({
        alert: (message, options) => request('alert', message, options),
        confirm: (message, options) => request('confirm', message, options),
        prompt: (message, options) => request('prompt', message, options),
        get active() { return active !== null; },
    });

    document.addEventListener('keydown', event => {
        if (!active) return;
        // Keep underlying page modals from handling this dialog's keystrokes.
        event.stopImmediatePropagation();
        if (event.key === 'Escape') {
            event.preventDefault();
            dismiss();
        } else if (event.key === 'Enter' && event.target === controls.input) {
            event.preventDefault();
            accept();
        } else if (event.key === 'Tab') {
            const focusable = [controls.close, ...(active.type === 'prompt' ? [controls.input] : []),
                ...(active.type === 'alert' ? [] : [controls.cancel]), controls.confirm];
            const index = focusable.indexOf(document.activeElement);
            if (event.shiftKey && index <= 0) {
                event.preventDefault();
                focusable[focusable.length - 1].focus();
            } else if (!event.shiftKey && (index < 0 || index === focusable.length - 1)) {
                event.preventDefault();
                focusable[0].focus();
            }
        }
    }, true);

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (approvedForms.has(form)) {
            approvedForms.delete(form);
            return;
        }
        if (event.defaultPrevented || !form.hasAttribute('data-confirm')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (pendingForms.has(form)) return;
        pendingForms.add(form);
        const submitter = event.submitter;
        try {
            const confirmed = await window.GLSDialog.confirm(form.dataset.confirm, {
                title: form.dataset.confirmTitle,
                confirmText: form.dataset.confirmAccept,
                cancelText: form.dataset.confirmCancel,
                tone: form.dataset.confirmTone,
            });
            if (!confirmed || !form.isConnected) return;
            if (form.hasAttribute('data-confirm-password')) {
                const password = await window.GLSDialog.prompt('Enter your password to confirm this action.', {
                    title: 'Confirm your password', inputLabel: 'Password', inputType: 'password',
                    required: true, confirmText: 'Continue', tone: form.dataset.confirmTone,
                });
                if (password === null || !form.isConnected) return;
                let input = form.querySelector('input[name="password"]');
                if (!input) {
                    input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'password';
                    form.appendChild(input);
                }
                input.value = password;
            }
            approvedForms.add(form);
            try {
                // requestSubmit preserves validation, other submit handlers, and
                // the clicked button's name/value and form action overrides.
                if (submitter?.isConnected && submitter.form === form) form.requestSubmit(submitter);
                else form.requestSubmit();
            } finally {
                approvedForms.delete(form);
            }
        } finally {
            pendingForms.delete(form);
        }
    }, true);
})();
