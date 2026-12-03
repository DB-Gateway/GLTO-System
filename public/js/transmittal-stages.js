(() => {
    'use strict';

    const stages = document.querySelector('[data-transmittal-stages]');
    if (!stages) return;

    stages.addEventListener('click', event => {
        const trigger = event.target.closest('[data-transmittal-step-message]');
        if (!trigger || !stages.contains(trigger)) return;

        const message = trigger.dataset.transmittalStepMessage || 'This step is not available yet.';
        globalThis.window?.GLSViewSnap?.snap?.(trigger, { block: 'nearest' });
        if (window.GLSDialog?.alert) {
            void window.GLSDialog.alert(message, {
                title: 'Step access restricted',
                tone: 'warning',
                confirmText: 'OK',
            });
            return;
        }

        window.alert(message);
    });
})();
