(() => {
    const modal = document.querySelector('[data-transfer-resolution-modal]');
    if (!modal) return;
    let opener;
    const open = trigger => {
        opener = trigger;
        if (!modal.open) modal.showModal();
        modal.querySelector('textarea')?.focus();
    };
    document.querySelectorAll('[data-transfer-resolution-open]').forEach(button => {
        button.addEventListener('click', () => open(button));
    });
    modal.querySelectorAll('[data-transfer-resolution-close]').forEach(button => {
        button.addEventListener('click', () => modal.close());
    });
    modal.addEventListener('close', () => opener?.focus());
    if (modal.hasAttribute('data-reopen')) open(document.querySelector('[data-transfer-resolution-open]'));
})();
