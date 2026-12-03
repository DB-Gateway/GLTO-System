(() => {
    const allUnitBoxes = [...document.querySelectorAll('[data-unit-select]')];
    const unitBoxes = allUnitBoxes.filter(box => !box.disabled);
    const unitMaster = document.querySelector('[data-select-all-units]');
    const unitMessage = document.querySelector('[data-unit-message]');
    const vehicleRfpTypeSelect = document.querySelector('[data-vehicle-rfp-type]');
    const autoFilterRfpType = vehicleRfpTypeSelect?.dataset.autoFilter === 'true';
    const selectedRfpRecordParam = 'rfp_selected_record';
    const vehicleRfpProceed = document.querySelector('[data-vehicle-rfp-proceed]');
    const vehicleRfpProceedLabel = vehicleRfpProceed?.querySelector('[data-vehicle-rfp-proceed-label]');
    const vehicleRfpSelectedCount = vehicleRfpProceed?.querySelector('[data-vehicle-rfp-selected-count]');
    const normalizeGroup = value => (value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    const groupFor = box => JSON.stringify([box.dataset.brand, box.dataset.branch, box.dataset.area, box.dataset.composeType].map(normalizeGroup));
    const rfpTypeFor = box => (box?.dataset.composeType || '').trim().toLowerCase();
    const brandWarning = 'You can only choose one brand at a time. Clear the current selection before choosing another brand.';

    function selectedRfpType() {
        return (vehicleRfpTypeSelect?.value || '').trim().toLowerCase();
    }

    function boxesForSelectedRfpType() {
        const selectedType = selectedRfpType();
        if (!selectedType) return unitBoxes;
        return unitBoxes.filter(box => rfpTypeFor(box) === selectedType);
    }

    function navigateWithRfpType(type, selectedRecord = '') {
        if (!autoFilterRfpType || typeof window === 'undefined' || !window.location?.href) return false;
        const url = new URL(window.location.href);
        if (type) {
            url.searchParams.set('rfp_type', type);
            ['scope', 'unit_status', 'status', 'transmittal_status', 'request_type', 'dashboard_card'].forEach(param => url.searchParams.delete(param));
        } else {
            url.searchParams.delete('rfp_type');
        }
        ['page', 'units_page', 'compose_record', 'compose_type', 'record_ids', 'record_ids[]', 'composer_resume', selectedRfpRecordParam]
            .forEach(param => url.searchParams.delete(param));
        if (selectedRecord) url.searchParams.set(selectedRfpRecordParam, selectedRecord);
        if (url.href === window.location.href) return false;
        window.location.href = url.href;
        return true;
    }

    function restoreFilteredSelection() {
        if (!autoFilterRfpType || typeof window === 'undefined' || !window.location?.href) return;
        const url = new URL(window.location.href);
        const recordId = url.searchParams.get(selectedRfpRecordParam);
        if (!recordId) return;
        const box = boxesForSelectedRfpType().find(box => box.value === recordId);
        if (box && selectedRfpType() && !unitBoxes.some(selected => selected.checked)) box.checked = true;

        // Keep the page the server located, then consume the selection from the address.
        url.searchParams.delete(selectedRfpRecordParam);
        const currentPage = Number(vehicleRfpTypeSelect.dataset.currentPage);
        if (currentPage > 1) url.searchParams.set('page', currentPage);
        window.history?.replaceState(window.history.state, '', url);
    }

    function notifyUnitSelectionChanged(control, checked) {
        if (typeof CustomEvent === 'function' && typeof document?.dispatchEvent === 'function') {
            document.dispatchEvent(new CustomEvent('gls:unit-selection-changed', {
                detail: { control, checked },
            }));
        }
    }

    function showUnitMessage(message = '') {
        if (!unitMessage) return;
        unitMessage.textContent = message;
        unitMessage.hidden = !message;
    }

    function warnBrandSelection() {
        showUnitMessage(brandWarning);
        window.GLSDialog.alert(brandWarning, { title: 'Choose one brand', tone: 'warning' });
    }

    function refreshUnits() {
        const checked = unitBoxes.filter(box => box.checked);
        const selectedBrand = checked.length ? normalizeGroup(checked[0].dataset.brand) : null;
        const pool = boxesForSelectedRfpType();
        if (unitMaster) {
            const sameGroup = checked.length ? unitBoxes.filter(box => groupFor(box) === groupFor(checked[0])) : pool;
            unitMaster.disabled = pool.length === 0;
            unitMaster.checked = sameGroup.length > 0 && checked.length === sameGroup.length;
            unitMaster.indeterminate = checked.length > 0 && checked.length < sameGroup.length;
        }
        if (vehicleRfpProceed) {
            const activeType = selectedRfpType() || rfpTypeFor(checked[0]);
            vehicleRfpProceed.disabled = checked.length === 0 || checked.some(box => !pool.includes(box));
            if (vehicleRfpProceedLabel) {
                const option = activeType && [...vehicleRfpTypeSelect.options].find(option => option.value === activeType);
                vehicleRfpProceedLabel.textContent = option ? `Prepare ${option.textContent.trim()}` : 'Proceed with RFP';
            }
            if (vehicleRfpSelectedCount) {
                vehicleRfpSelectedCount.textContent = checked.length > 0 ? ` (${checked.length})` : '';
            }
        }
        unitBoxes.forEach(box => {
            const locked = selectedBrand !== null && normalizeGroup(box.dataset.brand) !== selectedBrand;
            box.disabled = locked;
            const cell = box.closest('[data-unit-selection-cell]');
            cell?.classList.toggle('unified-unit-brand-locked', locked);
            if (cell) cell.title = locked ? brandWarning : '';
            box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked);
        });
    }

    unitBoxes.forEach(box => box.closest('[data-unit-selection-cell]')?.addEventListener('click', event => {
        if (!box.disabled) return;
        event.preventDefault();
        warnBrandSelection();
    }));

    allUnitBoxes.forEach(box => box.addEventListener('change', event => {
        const first = unitBoxes.find(other => other !== box && other.checked);
        if (box.checked && first && groupFor(box) !== groupFor(first)) {
            box.checked = false;
            if (normalizeGroup(box.dataset.brand) !== normalizeGroup(first.dataset.brand)) warnBrandSelection();
            else if (normalizeGroup(box.dataset.composeType) !== normalizeGroup(first.dataset.composeType)
                && !box.dispatchEvent(new Event('gls:request-type-switch', { cancelable: true }))) showUnitMessage();
            else showUnitMessage('Choose vehicles from the same brand, branch and area with the same request type for one RFP.');
        } else {
            showUnitMessage();
            if (event.isTrusted && box.checked && !box.disabled && !first && !selectedRfpType()) {
                const type = rfpTypeFor(box);
                if (type && navigateWithRfpType(type, box.value)) vehicleRfpTypeSelect.value = type;
            }
        }
        refreshUnits();
    }));
    unitMaster?.addEventListener('change', () => {
        if (!unitMaster.checked) {
            unitBoxes.forEach(box => { box.checked = false; });
            showUnitMessage();
        } else {
            const pool = boxesForSelectedRfpType();
            const first = pool.find(box => box.checked) || pool[0];
            const group = first ? groupFor(first) : '';
            unitBoxes.forEach(box => { box.checked = pool.includes(box) && groupFor(box) === group; });
            showUnitMessage(pool.some(box => groupFor(box) !== group)
                ? 'Selected one request type, brand, branch and area. Other groups need a separate request.' : '');
        }
        refreshUnits();
    });
    vehicleRfpTypeSelect?.addEventListener('change', () => {
        const nextType = selectedRfpType();
        if (navigateWithRfpType(nextType)) return;
        if (nextType) {
            let changed = false;
            unitBoxes.forEach(box => {
                if (box.checked && rfpTypeFor(box) !== nextType) {
                    box.checked = false;
                    changed = true;
                }
            });
            if (changed) {
                notifyUnitSelectionChanged(unitMaster || unitBoxes[0], false);
            }
        }
        showUnitMessage();
        refreshUnits();
    });
    restoreFilteredSelection();
    refreshUnits();

    const rfpBoxes = [...document.querySelectorAll('[data-rfp-select]')].filter(box => !box.disabled);
    const rfpMaster = document.querySelector('[data-select-all-rfps]');
    const rfpCount = document.querySelector('[data-rfp-count]');
    const approveBatch = document.querySelector('[data-batch-approve]');
    const rejectBatch = document.querySelector('[data-batch-reject]');
    const selectedRfps = () => rfpBoxes.filter(box => box.checked);
    function refreshRfps() {
        const checked = selectedRfps();
        if (rfpCount) rfpCount.textContent = String(checked.length);
        if (approveBatch) approveBatch.disabled = checked.length === 0;
        if (rejectBatch) rejectBatch.disabled = checked.length === 0;
        if (rfpMaster) {
            rfpMaster.disabled = rfpBoxes.length === 0;
            rfpMaster.checked = rfpBoxes.length > 0 && checked.length === rfpBoxes.length;
            rfpMaster.indeterminate = checked.length > 0 && checked.length < rfpBoxes.length;
        }
        rfpBoxes.forEach(box => box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked));
    }
    rfpBoxes.forEach(box => box.addEventListener('change', refreshRfps));
    rfpMaster?.addEventListener('change', () => {
        rfpBoxes.forEach(box => { box.checked = rfpMaster.checked; });
        refreshRfps();
    });
    refreshRfps();

    const dialogReturnFocus = new WeakMap();
    function openDialog(id) {
        const dialog = document.getElementById(id);
        if (!dialog) return;
        let returnFocus = document.activeElement;
        document.querySelectorAll('.gls-modal.open').forEach(open => {
            if (open === dialog) return;
            if (open.contains(returnFocus)) returnFocus = dialogReturnFocus.get(open) || returnFocus;
            closeDialog(open, false);
        });
        if (!dialog.classList.contains('open')) dialogReturnFocus.set(dialog, returnFocus);
        dialog.classList.add('open');
        dialog.setAttribute('aria-hidden', 'false');
        (dialog.querySelector('[data-modal-autofocus]') || dialog.querySelector('input:not([type=hidden]), select, textarea, button'))?.focus();
    }
    function closeDialog(dialog, restoreFocus = true) {
        if (!dialog) return;
        dialog.classList.remove('open');
        dialog.setAttribute('aria-hidden', 'true');
        if (restoreFocus) dialogReturnFocus.get(dialog)?.focus();
        dialog.dispatchEvent(new Event('gls:dialog-closed'));
    }
    document.querySelectorAll('[data-open-dialog]').forEach(button => button.addEventListener('click', () => {
        openDialog(button.dataset.openDialog);
    }));
    document.querySelectorAll('[data-close-dialog]').forEach(button => button.addEventListener('click', () => closeDialog(button.closest('.gls-modal'))));
    document.querySelectorAll('[data-document-notice]').forEach(button => button.addEventListener('click', () => {
        void window.GLSDialog.alert(button.dataset.documentNotice.trim(), {
            title: button.textContent.trim(),
            tone: button.dataset.documentAvailable === 'true' ? 'success' : 'info',
        });
    }));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            document.querySelectorAll('.gls-modal.open').forEach(dialog => {
                if (!dialog.classList.contains('document-viewer')) closeDialog(dialog);
            });
        } else if (event.key === 'Tab') {
            const dialog = document.querySelector('.gls-modal.open');
            if (!dialog) return;
            const controls = [...dialog.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])')]
                .filter(control => control.getClientRects().length > 0);
            const first = controls[0];
            const last = controls[controls.length - 1];
            if (!first) {
                event.preventDefault();
            } else if (event.shiftKey && (document.activeElement === first || !controls.includes(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !controls.includes(document.activeElement))) {
                event.preventDefault();
                first.focus();
            }
        }
    });
    document.querySelectorAll('[data-import-file-picker]').forEach(picker => {
        const zone = picker.querySelector('[data-import-dropzone]');
        const input = picker.querySelector('input[type="file"]');
        const status = picker.querySelector('[data-import-file-status]');
        const error = picker.querySelector('[data-import-file-error]');
        if (!zone || !input) return;
        const uploadIcon = zone.querySelector('[data-import-upload-icon]');
        const excelIcon = zone.querySelector('[data-import-excel-icon]');
        const title = zone.querySelector('.unified-import-dropzone-title');
        const hint = zone.querySelector('.unified-import-dropzone-hint');
        const meta = zone.querySelector('.unified-import-dropzone-meta');
        const undo = picker.querySelector('[data-import-file-undo]');
        const defaultTitle = title?.textContent || '';
        let dragDepth = 0;

        function showError(message = '') {
            if (!error) return;
            error.textContent = message;
            error.hidden = !message;
        }
        function updateStatus() {
            const file = input.files?.[0];
            if (status) status.textContent = file ? `Selected: ${file.name}` : 'No file selected.';
            if (title) title.textContent = file?.name || defaultTitle;
            if (hint) hint.hidden = Boolean(file);
            if (meta) meta.hidden = Boolean(file);
            input.disabled = Boolean(file);
            zone.classList.toggle('has-file', Boolean(file));
            if (uploadIcon) uploadIcon.hidden = Boolean(file);
            if (excelIcon) excelIcon.hidden = !file;
            if (undo) undo.hidden = !file;
        }
        function validFiles(files) {
            if (files.length !== 1) {
                showError('Please select one Excel file at a time.');
                return false;
            }
            if (!/\.xlsx$/i.test(files[0].name)) {
                showError('Please select an Excel file (.xlsx).');
                return false;
            }
            showError();
            return true;
        }
        function resetDrag() {
            dragDepth = 0;
            zone.classList.remove('is-dragging');
        }
        input.addEventListener('change', () => {
            if (input.files.length && !validFiles(input.files)) input.value = '';
            else showError();
            updateStatus();
        });
        undo?.addEventListener('click', () => {
            input.value = '';
            showError();
            updateStatus();
        });
        input.closest('form')?.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            // A selected file locks the picker, but it must be enabled while the form is serialized.
            input.disabled = false;
        });
        zone.addEventListener('dragenter', event => {
            event.preventDefault();
            dragDepth++;
            if (!input.disabled) zone.classList.add('is-dragging');
        });
        zone.addEventListener('dragover', event => {
            event.preventDefault();
            if (event.dataTransfer) event.dataTransfer.dropEffect = input.disabled ? 'none' : 'copy';
        });
        zone.addEventListener('dragleave', event => {
            event.preventDefault();
            dragDepth = Math.max(0, dragDepth - 1);
            if (!dragDepth) resetDrag();
        });
        zone.addEventListener('drop', event => {
            event.preventDefault();
            resetDrag();
            const files = event.dataTransfer?.files;
            if (input.disabled || !files?.length || !validFiles(files)) return;
            input.files = files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        picker.closest('.gls-modal')?.addEventListener('gls:dialog-closed', resetDrag);
        updateStatus();
    });
    document.querySelectorAll('[data-import-presets]').forEach(presets => {
        const brand = presets.querySelector('[data-import-preset-brand]');
        const area = presets.querySelector('[data-import-preset-area]');
        const entries = [...presets.querySelectorAll('[data-import-preset-entry]')];
        const groups = [...presets.querySelectorAll('[data-import-preset-group]')];
        const count = presets.querySelector('[data-import-preset-count]');
        const empty = presets.querySelector('[data-import-preset-empty]');
        function filterPresets() {
            let matches = 0;
            entries.forEach(entry => {
                entry.hidden = Boolean((brand?.value && entry.dataset.brand !== brand.value) || (area?.value && entry.dataset.area !== area.value));
                if (!entry.hidden) matches++;
            });
            groups.forEach(group => {
                group.hidden = ![...group.querySelectorAll('[data-import-preset-entry]')].some(entry => !entry.hidden);
                if (brand?.value || area?.value) group.open = !group.hidden;
            });
            if (count) count.textContent = `${matches} approved ${matches === 1 ? 'branch' : 'branches'}`;
            if (empty) empty.hidden = matches > 0;
        }
        brand?.addEventListener('change', filterPresets);
        area?.addEventListener('change', filterPresets);
        filterPresets();
    });
    const automaticDialog = document.querySelector('[data-auto-open-dialog]');
    if (automaticDialog) openDialog(automaticDialog.id);
    else if (new URLSearchParams(window.location.search).get('open_import') === '1') openDialog('importModal');

    document.querySelector('[data-export-table]')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        const table = document.getElementById('unifiedProcessingTable');
        if (!table) return;

        const stage = document.createElement('div');
        stage.setAttribute('aria-hidden', 'true');
        stage.style.cssText = 'position:fixed;left:-10000px;top:0;pointer-events:none;opacity:0;';
        const tableCopy = table.cloneNode(true);
        tableCopy.querySelectorAll('input, button, form, .unified-row-actions, .unified-unit-edit, [data-export-content-ignore]').forEach(control => control.remove());
        stage.append(tableCopy);
        document.body.append(stage);

        const excludedColumns = new Set(
            [...tableCopy.querySelectorAll('thead th')]
                .map((cell, index) => cell.hasAttribute('data-export-ignore') || cell.dataset.sortField === 'yana_status' ? index : null)
                .filter(index => index !== null)
        );
        const visibleText = cell => (cell.getAttribute('data-export-value') ?? cell.innerText)
            .replace(/\u00a0/g, ' ')
            .replace(/\r/g, '')
            .split('\n')
            .map(line => line.replace(/[\t ]+/g, ' ').trim())
            .filter(Boolean)
            .join('\n');
        const orLabel = tableCopy.dataset.exportOrLabel;
        const crLabel = tableCopy.dataset.exportCrLabel;
        const crCopyLabel = tableCopy.dataset.exportCrCopyLabel;
        const crOriginalLabel = tableCopy.dataset.exportCrOriginalLabel;
        const physicalPlateLabel = tableCopy.dataset.exportPhysicalPlateLabel;
        const currentStatusLabel = tableCopy.dataset.exportCurrentStatusLabel;

        const extraHeaders = [];
        if (orLabel) extraHeaders.push(orLabel);
        if (crLabel) extraHeaders.push(crLabel);
        if (crCopyLabel) extraHeaders.push(crCopyLabel);
        if (crOriginalLabel) extraHeaders.push(crOriginalLabel);
        if (physicalPlateLabel) extraHeaders.push(physicalPlateLabel);
        if (currentStatusLabel) extraHeaders.push(currentStatusLabel);

        const rows = [
            [...tableCopy.querySelectorAll('thead th')]
                .filter((_, index) => !excludedColumns.has(index))
                .map(visibleText)
                .concat(extraHeaders),
            ...[...tableCopy.querySelectorAll('tbody tr[data-row-kind]')].map(row => {
                const values = [...row.children]
                    .filter((_, index) => !excludedColumns.has(index))
                    .map(visibleText);
                if (orLabel) values.push(row.dataset.exportOr || 'No');
                if (crLabel) values.push(row.dataset.exportCr || 'No');
                if (crCopyLabel) values.push(row.dataset.exportCrCopy || row.dataset.exportCr || 'No');
                if (crOriginalLabel) values.push(row.dataset.exportCrOriginal || 'No');
                if (physicalPlateLabel) values.push(row.dataset.exportPhysicalPlate || 'No');
                if (currentStatusLabel) values.push(row.dataset.exportCurrentStatus || '');
                return values;
            })
        ];
        stage.remove();

        button.disabled = true;
        try {
            const response = await fetch(button.dataset.exportUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''
                },
                body: JSON.stringify({ rows })
            });
            if (!response.ok) throw new Error('Table export failed.');

            const file = await response.blob();
            const url = URL.createObjectURL(file);
            const download = document.createElement('a');
            download.href = url;
            const disposition = response.headers.get('Content-Disposition') || '';
            const encodedName = disposition.match(/(?:^|;)\s*filename\*\s*=\s*UTF-8'[^']*'([^;]+)/i);
            const plainName = disposition.match(/(?:^|;)\s*filename\s*=\s*(?:"((?:\\.|[^"\\])*)"|([^;]+))/i);
            let filename;
            if (encodedName) {
                try { filename = decodeURIComponent(encodedName[1].trim()); } catch (_) { /* Use the ASCII filename when encoding is invalid. */ }
            }
            filename ||= plainName?.[1]?.replace(/\\(.)/g, '$1') || plainName?.[2]?.trim() || button.dataset.exportFilename || 'GLS_LTO_Table_Export.xlsx';
            download.download = filename.split(/[\\/]/).pop().replace(/[\u0000-\u001f<>:"|?*]/g, '_');
            document.body.append(download);
            download.click();
            download.remove();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        } catch (error) {
            await window.GLSDialog.alert('The table export could not be created. Please refresh the page and try again.', { title: 'Export failed', tone: 'danger' });
        } finally {
            button.disabled = false;
        }
    });

    document.querySelectorAll('[data-approve-request], [data-reject-request]').forEach(button => button.addEventListener('click', () => {
        const approve = button.hasAttribute('data-approve-request');
        const dialog = document.getElementById(approve ? 'singleApproveModal' : 'singleRejectModal');
        if (!dialog) return;
        dialog.querySelector('form').action = button.dataset.url;
        dialog.querySelector('[data-modal-series]').textContent = `${approve ? 'Approve' : 'Reject'} ${button.dataset.series}?`;
        openDialog(dialog.id);
    }));
    function openBatch(id) {
        const selected = selectedRfps();
        if (!selected.length) return;
        const dialog = document.getElementById(id);
        if (!dialog) return;
        dialog.querySelector('[data-modal-series]').textContent = selected.map(box => box.dataset.series).join(', ');
        const container = dialog.querySelector('[data-selected-ids]');
        container.replaceChildren(...selected.map(box => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'rfp_ids[]';
            input.value = box.value;
            return input;
        }));
        openDialog(id);
    }
    approveBatch?.addEventListener('click', () => openBatch('batchApproveModal'));
    rejectBatch?.addEventListener('click', () => openBatch('batchRejectModal'));

    // --- RFP and Area Transfer Grouping in LTO Table ---
    const rfpGroupingToggle = document.querySelector('[data-toggle-rfp-grouping]');
    const processingTable = document.getElementById('unifiedProcessingTable');

    if (rfpGroupingToggle && processingTable) {
        const tableBody = processingTable.querySelector('tbody');
        let isGrouped = false;
        let originalRowsOrder = null;
        const detailRowsFor = row => [...tableBody.querySelectorAll(':scope > tr[data-row-composer], :scope > tr[data-transmittal-composer], :scope > tr[data-request-composer-fees]')]
            .filter(detail => detail.dataset.anchorId === row.dataset.recordId)
            .sort((first, second) => Number(first.hasAttribute('data-request-composer-fees')) - Number(second.hasAttribute('data-request-composer-fees')));

        const THEMES = [
            { name: 'blue', accent: '#0284c7', lightBg: '#f0f9ff', text: '#0369a1' },
            { name: 'amber', accent: '#d97706', lightBg: '#fffbeb', text: '#b45309' },
            { name: 'emerald', accent: '#059669', lightBg: '#ecfdf5', text: '#047857' },
            { name: 'purple', accent: '#7c3aed', lightBg: '#f5f3ff', text: '#6d28d9' },
            { name: 'rose', accent: '#e11d48', lightBg: '#fff1f2', text: '#be123c' },
            { name: 'cyan', accent: '#0891b2', lightBg: '#ecfeff', text: '#0e7490' }
        ];

        const buildGroupedRequestHref = (row, groupId) => {
            if (!row || row.dataset.canViewRequestSection !== 'true') return null;
            const baseHref = row.dataset.originalRowHref || row.dataset.rowHref || '';
            if (!baseHref || baseHref === '#') return null;
            try {
                const parsed = new URL(baseHref, window.location.origin);
                parsed.searchParams.set('section', 'request');
                if (groupId) {
                    let linked = [];
                    try { linked = JSON.parse(row.dataset.linkedRequests || '[]'); } catch (_) {}
                    if (linked.length > 1) {
                        parsed.searchParams.set('rfp_id', String(groupId));
                    } else {
                        parsed.searchParams.delete('rfp_id');
                    }
                }
                parsed.hash = '#section-request';
                return parsed.pathname + parsed.search + parsed.hash;
            } catch (_) {
                return null;
            }
        };

        const cleanupGroupStyles = () => {
            tableBody.querySelectorAll('.unified-request-group-row, [data-composer-other-group]').forEach(el => el.remove());
            tableBody.querySelectorAll(':scope > tr[data-row-kind="unit"]').forEach(row => {
                row.classList.remove('unified-row-in-group', 'unified-row--unlinked', 'unified-group-hover', 'unified-composer-other-row');
                row.style.removeProperty('--group-accent');
                row.style.removeProperty('--group-bg');
                row.removeAttribute('data-group-id');
                if (row.dataset.originalRowHref !== undefined) {
                    row.dataset.rowHref = row.dataset.originalRowHref;
                    delete row.dataset.originalRowHref;
                }
                const badgeCell = row.querySelector('[data-group-badge-cell]');
                if (badgeCell) {
                    badgeCell.hidden = true;
                    badgeCell.replaceChildren();
                }
                const groupSlot = row.querySelector('[data-group-slot]');
                if (groupSlot) {
                    groupSlot.replaceChildren();
                }
            });
        };

        const emitGroupingChanged = grouped => {
            if (typeof CustomEvent === 'function') {
                processingTable.dispatchEvent(new CustomEvent('gls:rfp-grouping-changed', { detail: { grouped } }));
            }
        };

        rfpGroupingToggle.addEventListener('click', () => {
            if (!tableBody) return;
            const unitRows = [...tableBody.querySelectorAll(':scope > tr[data-row-kind="unit"]')];
            if (!unitRows.length) return;

            if (isGrouped) {
                // Revert to individual showing (default)
                cleanupGroupStyles();

                if (originalRowsOrder && originalRowsOrder.length) {
                    originalRowsOrder.forEach(row => {
                        if (row.matches('[data-row-composer], [data-transmittal-composer], [data-request-composer-fees]') && !row.isConnected) return;
                        row.hidden = false;
                        tableBody.appendChild(row);
                    });
                } else {
                    unitRows.sort((a, b) => Number(a.dataset.originalIndex || 0) - Number(b.dataset.originalIndex || 0));
                    unitRows.forEach(row => {
                        row.hidden = false;
                        tableBody.appendChild(row);
                    });
                }

                unitRows.forEach(row => {
                    let anchor = row;
                    detailRowsFor(row).forEach(detail => { anchor.after(detail); anchor = detail; detail.hidden = false; });
                });
                isGrouped = false;
                rfpGroupingToggle.setAttribute('aria-pressed', 'false');
                rfpGroupingToggle.classList.remove('is-active');
                rfpGroupingToggle.title = 'Group showing vehicles by linked RFP request or transfer series';
                rfpGroupingToggle.setAttribute('aria-label', 'Group showing vehicles by linked RFP request or transfer series');
                emitGroupingChanged(false);
                return;
            }

            // Save original row order
            originalRowsOrder = [...tableBody.children].filter(row => !row.matches('[data-composer-other-group]'));
            unitRows.forEach((row, idx) => {
                if (!row.dataset.originalIndex) {
                    row.dataset.originalIndex = String(idx);
                }
            });

            // Detect active page filter context
            const urlParams = new URLSearchParams(window.location.search);
            const filterUnitStatus = (urlParams.get('unit_status') || '').toLowerCase();
            const filterReqType = (urlParams.get('request_type') || '');
            const preferShortPayment = filterUnitStatus === 'short_payment' || filterReqType.includes('Short');
            const preferRegistration = ['on_going', 'for_request', 'completed', 'registered'].includes(filterUnitStatus) || filterReqType.includes('Registration');

            // Count frequency of linked request IDs across all visible rows
            const requestFrequency = new Map();
            const rowRequestsMap = new Map();

            unitRows.forEach(row => {
                let requests = [];
                try {
                    requests = JSON.parse(row.dataset.linkedRequests || '[]');
                } catch (_) {}
                rowRequestsMap.set(row, requests);
                requests.forEach(req => {
                    const reqId = String(req.id);
                    requestFrequency.set(reqId, (requestFrequency.get(reqId) || 0) + 1);
                });
            });

            const groupsMap = new Map();
            const unlinkedRows = [];

            unitRows.forEach(row => {
                const transferCode = (row.dataset.transferGroupCode || '').trim();
                if (transferCode) {
                    const groupKey = `transfer:${transferCode.toUpperCase()}`;
                    if (!groupsMap.has(groupKey)) {
                        groupsMap.set(groupKey, {
                            id: groupKey,
                            code: transferCode,
                            status: row.dataset.transferGroupStatus || 'Awaiting Approval',
                            statusSlug: row.dataset.transferGroupStatusCategory || '',
                            typeShort: 'Area Transfer',
                            isTransfer: true,
                            fromArea: row.dataset.transferGroupFromArea || '',
                            toArea: row.dataset.transferGroupToArea || '',
                            rows: []
                        });
                    }
                    groupsMap.get(groupKey).rows.push(row);
                    return;
                }

                const requests = rowRequestsMap.get(row) || [];
                if (!requests.length) {
                    unlinkedRows.push(row);
                    return;
                }

                let chosenReq = null;
                if (preferShortPayment) {
                    chosenReq = requests.find(r => r.is_short_payment);
                } else if (preferRegistration) {
                    chosenReq = requests.find(r => !r.is_short_payment);
                }

                if (!chosenReq) {
                    // Check if this row shares any request with other visible vehicles on this page
                    const sharedWithOthers = requests.filter(r => (requestFrequency.get(String(r.id)) || 0) > 1);
                    if (sharedWithOthers.length > 0) {
                        // Choose highest request ID (most recently submitted)
                        sharedWithOthers.sort((a, b) => Number(b.id) - Number(a.id));
                        chosenReq = sharedWithOthers[0];
                    } else {
                        // Otherwise, look for a multi-unit submission (items_count > 1)
                        const multiUnitReq = requests.find(r => Number(r.items_count || 0) > 1);
                        chosenReq = multiUnitReq || requests[0];
                    }
                }

                if (chosenReq && chosenReq.id) {
                    const groupKey = String(chosenReq.id);
                    if (!groupsMap.has(groupKey)) {
                        groupsMap.set(groupKey, {
                            id: chosenReq.id,
                            code: chosenReq.code || chosenReq.series || chosenReq.rfp_number,
                            status: chosenReq.status,
                            statusSlug: chosenReq.status_slug || '',
                            type: chosenReq.type,
                            typeShort: chosenReq.type_short || (chosenReq.is_short_payment ? 'For RFP Short Payment' : 'For RFP Registration'),
                            isShortPayment: Boolean(chosenReq.is_short_payment),
                            amount: chosenReq.amount,
                            url: chosenReq.url,
                            isTransfer: false,
                            rows: []
                        });
                    }
                    groupsMap.get(groupKey).rows.push(row);
                } else {
                    unlinkedRows.push(row);
                }
            });

            if (groupsMap.size === 0) {
                if (window.GLSDialog?.alert) {
                    window.GLSDialog.alert('None of the showing vehicles are linked to an RFP request or a grouped transfer.', { title: 'No linked requests or transfers', tone: 'info' });
                }
                return;
            }

            const colSpan = processingTable.querySelector('thead tr')?.children.length || 20;
            cleanupGroupStyles();

            // Sort groups so multi-vehicle requests appear first, then newest request ID
            const sortedGroups = [...groupsMap.values()].sort((a, b) => {
                if (b.rows.length !== a.rows.length) return b.rows.length - a.rows.length;
                if (a.isTransfer && b.isTransfer) return a.code.localeCompare(b.code);
                if (a.isTransfer !== b.isTransfer) return a.isTransfer ? -1 : 1;
                return Number(b.id) - Number(a.id);
            });

            sortedGroups.forEach((group, groupIdx) => {
                const theme = THEMES[groupIdx % THEMES.length];
                const groupRow = document.createElement('tr');
                groupRow.className = 'unified-request-group-row';
                groupRow.dataset.requestGroup = String(group.id);
                groupRow.dataset.exportContentIgnore = 'true';
                const groupHeaderHref = !group.isTransfer
                    ? (buildGroupedRequestHref(group.rows[0], group.id) || group.url)
                    : null;

                let badgeClass = 'badge';
                if (group.statusSlug) {
                    badgeClass += ` rfp-status-${group.statusSlug}`;
                }

                groupRow.innerHTML = `
                    <td colspan="${colSpan}">
                        <div class="unified-group-header-cell" style="background: ${theme.lightBg}; border-left: 6px solid ${theme.accent};">
                            <div class="unified-group-header-left">
                                <button type="button" class="unified-group-collapse-btn" aria-expanded="true" title="Collapse / expand group">
                                    <svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>
                                </button>
                                <span class="unified-group-badge-pill" style="background: ${theme.accent}; color: #ffffff;">GROUP ${groupIdx + 1}</span>
                                <span class="unified-group-type-tag ${group.isTransfer ? '' : (group.isShortPayment ? 'type-short' : 'type-reg')}" ${group.isTransfer ? 'style="background: #e0e7ff; color: #4338ca; border-color: #c7d2fe;"' : ''}>
                                    ${group.typeShort}
                                </span>
                                <span class="unified-group-label">${group.isTransfer ? 'Transfer Series:' : 'RFP Series:'}</span>
                                ${group.isTransfer
                                    ? `<span class="unified-group-series-link" style="text-decoration:none; cursor:default;">${group.code}</span>`
                                    : `<a href="${groupHeaderHref}" class="unified-group-series-link" title="Open Request for Payment section">${group.code}</a>`}
                                <span class="${badgeClass}">${group.status}</span>
                                ${group.isTransfer
                                    ? `<span class="unified-group-amount-badge">${group.fromArea} &rarr; ${group.toArea}</span>`
                                    : (group.amount ? `<span class="unified-group-amount-badge">₱${group.amount}</span>` : '')}
                            </div>
                            <div class="unified-group-header-right">
                                <span class="unified-group-count-pill" style="border-color: ${theme.accent}; color: ${theme.text};">
                                    <strong>${group.rows.length}</strong> ${group.rows.length === 1 ? 'vehicle' : 'vehicles'} ${group.isTransfer ? 'in this transfer' : 'linked in this request'}
                                </span>
                            </div>
                        </div>
                    </td>
                `;

                const collapseBtn = groupRow.querySelector('.unified-group-collapse-btn');
                const toggleGroupCollapse = () => {
                    const isExpanded = collapseBtn.getAttribute('aria-expanded') === 'true';
                    collapseBtn.setAttribute('aria-expanded', isExpanded ? 'false' : 'true');
                    collapseBtn.classList.toggle('is-collapsed', isExpanded);
                    group.rows.forEach(r => {
                        r.hidden = isExpanded;
                        detailRowsFor(r).forEach(detail => { detail.hidden = isExpanded; });
                    });
                };

                collapseBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    toggleGroupCollapse();
                });
                groupRow.addEventListener('click', (e) => {
                    if (e.target.closest('a') || e.target.closest('button')) return;
                    toggleGroupCollapse();
                });

                // Synchronized hover for all rows in this group
                const setGroupHover = (hover) => {
                    group.rows.forEach(r => r.classList.toggle('unified-group-hover', hover));
                };
                groupRow.addEventListener('mouseenter', () => setGroupHover(true));
                groupRow.addEventListener('mouseleave', () => setGroupHover(false));

                tableBody.appendChild(groupRow);

                group.rows.forEach(row => {
                    row.classList.add('unified-row-in-group');
                    row.classList.remove('unified-row--unlinked');
                    row.style.setProperty('--group-accent', theme.accent);
                    row.style.setProperty('--group-bg', theme.lightBg);
                    row.dataset.groupId = String(group.id);
                    if (!group.isTransfer) {
                        const groupedHref = buildGroupedRequestHref(row, group.id);
                        if (groupedHref) {
                            if (row.dataset.originalRowHref === undefined) {
                                row.dataset.originalRowHref = row.dataset.rowHref || '';
                            }
                            row.dataset.rowHref = groupedHref;
                        }
                    }
                    row.hidden = false;

                    // Selection cell flag
                    const badgeCell = row.querySelector('[data-group-badge-cell]');
                    if (badgeCell) {
                        badgeCell.hidden = false;
                        badgeCell.innerHTML = `<span class="group-num-flag" style="background: ${theme.accent}">G${groupIdx + 1}</span>`;
                    }

                    // Customer cell group pill
                    const groupSlot = row.querySelector('[data-group-slot]');
                    if (groupSlot) {
                        groupSlot.innerHTML = `
                            <div class="unified-row-group-pill" style="background: ${theme.lightBg}; border-color: ${theme.accent}; color: ${theme.text};">
                                <span class="pill-dot" style="background: ${theme.accent};"></span>
                                <span class="pill-badge" style="background: ${theme.accent}; color: #ffffff;">Group ${groupIdx + 1}</span>
                                <span class="pill-type">${group.isTransfer ? 'Transfer' : group.typeShort}</span>
                                <span class="pill-code">${group.code}</span>
                            </div>
                        `;
                    }

                    row.addEventListener('mouseenter', () => setGroupHover(true));
                    row.addEventListener('mouseleave', () => setGroupHover(false));

                    tableBody.appendChild(row);

                    detailRowsFor(row).forEach(detail => tableBody.appendChild(detail));
                });
            });

            // Unlinked vehicles
            if (unlinkedRows.length > 0) {
                const unlinkedGroupRow = document.createElement('tr');
                unlinkedGroupRow.className = 'unified-request-group-row unified-request-group-row--unlinked';
                unlinkedGroupRow.dataset.requestGroup = 'unlinked';
                unlinkedGroupRow.dataset.exportContentIgnore = 'true';

                unlinkedGroupRow.innerHTML = `
                    <td colspan="${colSpan}">
                        <div class="unified-group-header-cell" style="background: #f8fafc; border-left: 6px solid #94a3b8;">
                            <div class="unified-group-header-left">
                                <button type="button" class="unified-group-collapse-btn" aria-expanded="true" title="Collapse / expand group">
                                    <svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>
                                </button>
                                <span class="unified-group-badge-pill" style="background: #64748b; color: #ffffff;">INDIVIDUAL</span>
                                <span class="unified-group-label" style="color: #64748b;">Vehicles Not Linked to a Shared RFP Request or Transfer</span>
                            </div>
                            <div class="unified-group-header-right">
                                <span class="unified-group-count-pill" style="border-color: #cbd5e1; color: #64748b;">
                                    <strong>${unlinkedRows.length}</strong> ${unlinkedRows.length === 1 ? 'vehicle' : 'vehicles'}
                                </span>
                            </div>
                        </div>
                    </td>
                `;

                const collapseBtn = unlinkedGroupRow.querySelector('.unified-group-collapse-btn');
                const toggleUnlinkedCollapse = () => {
                    const isExpanded = collapseBtn.getAttribute('aria-expanded') === 'true';
                    collapseBtn.setAttribute('aria-expanded', isExpanded ? 'false' : 'true');
                    collapseBtn.classList.toggle('is-collapsed', isExpanded);
                    unlinkedRows.forEach(r => {
                        r.hidden = isExpanded;
                        detailRowsFor(r).forEach(detail => { detail.hidden = isExpanded; });
                    });
                };

                collapseBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    toggleUnlinkedCollapse();
                });
                unlinkedGroupRow.addEventListener('click', (e) => {
                    if (e.target.closest('a') || e.target.closest('button')) return;
                    toggleUnlinkedCollapse();
                });

                tableBody.appendChild(unlinkedGroupRow);

                unlinkedRows.forEach(row => {
                    row.classList.add('unified-row-in-group', 'unified-row--unlinked');
                    row.style.setProperty('--group-accent', '#94a3b8');
                    row.style.setProperty('--group-bg', '#f8fafc');
                    row.hidden = false;
                    tableBody.appendChild(row);

                    detailRowsFor(row).forEach(detail => tableBody.appendChild(detail));
                });
            }

            isGrouped = true;
            rfpGroupingToggle.setAttribute('aria-pressed', 'true');
            rfpGroupingToggle.classList.add('is-active');
            rfpGroupingToggle.title = 'Switch back to individual view (default)';
            rfpGroupingToggle.setAttribute('aria-label', 'Switch back to individual view (default)');
            emitGroupingChanged(true);
        });
    }
})();
