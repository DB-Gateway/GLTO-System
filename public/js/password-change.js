const passwordChangeDialog = document.getElementById('requiredPasswordModal');

if (passwordChangeDialog && typeof passwordChangeDialog.showModal === 'function') {
    passwordChangeDialog.close();
    passwordChangeDialog.showModal();
    passwordChangeDialog.addEventListener('cancel', event => event.preventDefault());
}
