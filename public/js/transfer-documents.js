(() => {
    const drafts = typeof window !== 'undefined' ? window.GLSUploadDrafts : null;

    document.querySelectorAll('[data-transfer-documents]').forEach(container => {
        const input = container.querySelector('input[type="file"]');
        const count = container.querySelector('[data-document-count]');
        const list = container.querySelector('[data-document-list]');
        const error = container.querySelector('[data-document-error]');
        const maxFiles = Number(input.dataset.maxFiles);
        const maxSize = Number(input.dataset.maxSize);
        const existingCount = Number(input.dataset.existingCount || 0);
        const removalInputs = Array.from(input.form?.elements || []).filter(element => element.name === 'remove_documents[]');
        const extensions = input.accept.split(',').map(extension => extension.trim().toLowerCase());
        const draftKey = drafts?.formKey ? drafts.formKey(input.form, input, 'transfer-docs', input.id || '') : '';
        let userInteracted = false;

        const syncDraft = files => {
            if (!draftKey) return;
            if (files.length > 0) {
                void drafts.saveMany(draftKey, files);
            } else {
                void drafts.remove(draftKey);
            }
        };

        const render = () => {
            const files = Array.from(input.files || []);
            const retainedCount = Math.max(0, existingCount - removalInputs.filter(element => element.checked).length);
            let message = '';
            if (files.length + retainedCount > maxFiles) {
                message = `Select up to ${maxFiles} documents. Remove ${files.length + retainedCount - maxFiles} to continue.`;
            } else if (files.some(file => file.size > maxSize)) {
                message = 'Each document must be 10 MB or smaller. Remove or replace oversized files.';
            } else if (files.some(file => !extensions.some(extension => file.name.toLowerCase().endsWith(extension)))) {
                message = 'Choose PDF, JPG, PNG, Word, or Excel files.';
            }

            input.setCustomValidity(message);
            input.setAttribute('aria-invalid', message ? 'true' : 'false');
            error.textContent = message;
            error.hidden = !message;
            count.textContent = existingCount > 0
                ? `${retainedCount} existing + ${files.length} new of ${maxFiles} documents`
                : `${files.length} of ${maxFiles} documents selected`;
            list.replaceChildren();

            files.forEach((file, index) => {
                const row = document.createElement('li');
                row.style.cssText = 'display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 6px 0; font-size: 12px;';
                const name = document.createElement('span');
                name.style.overflowWrap = 'anywhere';
                name.textContent = `${file.name} (${(file.size / 1024).toFixed(1)} KB)`;
                row.append(name);

                if (typeof DataTransfer === 'function') {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'btn btn-secondary';
                    remove.style.cssText = 'font-size: 11px; padding: 3px 8px; flex-shrink: 0;';
                    remove.textContent = 'Remove';
                    remove.setAttribute('aria-label', `Remove ${file.name}`);
                    remove.addEventListener('click', () => {
                        userInteracted = true;
                        const selection = new DataTransfer();
                        files.forEach((selected, selectedIndex) => {
                            if (selectedIndex !== index) selection.items.add(selected);
                        });
                        input.files = selection.files;
                        syncDraft(Array.from(input.files || []));
                        render();
                        input.focus();
                    });
                    row.append(remove);
                }
                list.append(row);
            });
        };

        input.addEventListener('change', () => {
            userInteracted = true;
            syncDraft(Array.from(input.files || []));
            render();
        });
        removalInputs.forEach(checkbox => checkbox.addEventListener('change', render));
        input.form?.addEventListener('reset', () => {
            userInteracted = true;
            input.value = '';
            if (draftKey) void drafts.remove(draftKey);
            render();
        });
        input.form?.addEventListener('submit', event => {
            if (!event?.defaultPrevented && draftKey) {
                drafts.markSubmitted(draftKey);
            }
        });
        render();

        if (draftKey && !(input.files?.length)) {
            void drafts.load(draftKey).then(draft => {
                if (!draft?.files?.length || userInteracted || input.files?.length) return;
                if (drafts.assignFiles(input, draft.files)) {
                    render();
                }
            });
        }
    });
})();
