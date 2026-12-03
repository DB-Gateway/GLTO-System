(() => {
    const editor = document.querySelector('[data-physical-plate-editor]');
    if (!editor) return;
    const form = editor.closest('form');
    const box = editor.querySelector('[data-physical-plate-checkbox]');
    const status = editor.querySelector('[data-physical-plate-status]');
    const confirmation = editor.querySelector('[data-physical-plate-confirmed]');
    let confirmedValue = editor.dataset.savedValue === '1';
    let pending = false;

    function updateStatus() {
        status.value = box.checked ? 'Yes - Physical plate available' : 'No - No physical plate yet';
    }

    async function confirmChange(desired) {
        if (pending) return false;
        pending = true;
        box.checked = confirmedValue;
        box.disabled = true;
        try {
            let confirmTitle = 'Physical Plate Available?';
            let confirmMessage = desired
                ? 'Are you sure you want to confirm that the Physical Plate is available?'
                : 'Are you sure you want to mark that no Physical Plate is available?';
            let confirmText = desired ? 'Confirm physical plate' : 'Confirm no physical plate';
            let tone = 'primary';

            const approved = await window.GLSDialog.confirm(confirmMessage, {
                title: confirmTitle,
                confirmText: confirmText,
                cancelText: 'Keep previous value',
                tone: tone,
            });
            if (approved) {
                confirmedValue = desired;
                confirmation.value = '1';
            }
            return approved;
        } finally {
            box.checked = confirmedValue;
            box.disabled = false;
            pending = false;
            updateStatus();
        }
    }

    box.addEventListener('change', () => confirmChange(box.checked));
    form.addEventListener('submit', async event => {
        if (pending) {
            event.preventDefault();
            return;
        }
        // A validation redirect may restore a value that still needs confirmation.
        if (box.checked !== confirmedValue) {
            event.preventDefault();
            if (await confirmChange(box.checked)) {
                if (event.submitter) form.requestSubmit(event.submitter);
                else form.requestSubmit();
            }
        }
    });
    updateStatus();
})();
