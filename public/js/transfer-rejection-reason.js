document.addEventListener('click', event => {
    const badge = event.target.closest('[data-transfer-rejection-reason]');
    if (!badge) return;

    event.preventDefault();
    event.stopPropagation();

    const reason = badge.dataset.transferRejectionReason?.trim() || 'No rejection reason was provided.';
    if (window.GLSDialog?.alert) {
        void window.GLSDialog.alert(reason, { title: 'Transfer Rejection Reason', tone: 'danger' });
    }
}, true);
