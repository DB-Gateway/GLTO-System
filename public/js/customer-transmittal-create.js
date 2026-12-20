(() => {
    const form = document.getElementById('rfpForm');
    const preview = document.getElementById('rfpLivePreview');
    const documentFields = document.querySelector('[data-transmittal-step-one-documents]');
    const stepDestinationSelect = documentFields?.querySelector('[data-transmittal-step-destination]');
    const dealerDocOptions = documentFields?.querySelector('[data-transmittal-dealer-doc-options]');
    const originalCrOption = documentFields?.querySelector('[data-transmittal-include-original-cr]');
    const physicalPlateOption = documentFields?.querySelector('[data-transmittal-include-physical-plate]');
    const routing = documentFields?.querySelector('[data-transmittal-document-routing]');

    function syncPaperDocumentColumns(documents) {
        if (!preview) return;
        const visibleDocuments = new Set(documents);
        preview.querySelectorAll('[data-transmittal-document-column]').forEach(column => {
            column.hidden = !visibleDocuments.has(column.dataset.transmittalDocumentColumn);
        });
    }

    function syncDocumentOptions(selectedVehicles) {
        if (!documentFields || !originalCrOption || !physicalPlateOption) return;

        const hasVehicles = selectedVehicles && selectedVehicles.length > 0;
        const allowsOriginalCr = hasVehicles
            ? selectedVehicles.every(box => box.dataset.hasOriginalCr === 'true')
            : documentFields.dataset.allowsOriginalCr === 'true';
        const allowsPhysicalPlate = hasVehicles
            ? selectedVehicles.every(box => box.dataset.hasPlate === 'true')
            : documentFields.dataset.allowsPhysicalPlate === 'true';
        const allZeroBalance = hasVehicles
            ? selectedVehicles.every(box => box.dataset.hasOutstanding !== 'true')
            : documentFields.dataset.hasOutstanding !== 'true';
        const allWithBalance = hasVehicles
            ? selectedVehicles.every(box => box.dataset.hasOutstanding === 'true')
            : documentFields.dataset.allWithBalance === 'true';
        const hasOutstanding = hasVehicles
            ? selectedVehicles.some(box => box.dataset.hasOutstanding === 'true')
            : documentFields.dataset.hasOutstanding === 'true';
        const isMixedBalance = hasOutstanding && !allWithBalance;
        const allowsOriginalCrForDealer = hasVehicles
            ? selectedVehicles.some(box => box.dataset.hasOutstanding !== 'true' && box.dataset.hasOriginalCr === 'true')
            : documentFields.dataset.allowsOriginalCrForDealer === 'true';
        const allowsCncPriority = allowsOriginalCr && allWithBalance;

        if (stepDestinationSelect) {
            const cncOption = stepDestinationSelect.querySelector('option[value="cnc"]');
            if (cncOption) {
                cncOption.disabled = !allowsCncPriority;
                cncOption.hidden = !allowsCncPriority;
            }
            if (!allowsCncPriority && stepDestinationSelect.value === 'cnc') {
                try { stepDestinationSelect.value = 'dealer'; } catch {}
                stepDestinationSelect.querySelectorAll('option').forEach(option => {
                    const match = option.value === 'dealer';
                    option.selected = match;
                    option.toggleAttribute('selected', match);
                });
            }
        }

        const isCnc = allowsCncPriority && stepDestinationSelect?.value === 'cnc';

        if (dealerDocOptions) {
            dealerDocOptions.hidden = isCnc;
        }

        if (!allowsOriginalCrForDealer || isCnc) originalCrOption.checked = false;
        if (!allowsPhysicalPlate || isCnc) physicalPlateOption.checked = false;
        originalCrOption.disabled = isCnc || !allowsOriginalCrForDealer;
        physicalPlateOption.disabled = isCnc || !allowsPhysicalPlate;

        const includesOriginalCr = isCnc ? true : originalCrOption.checked;
        const includesPhysicalPlate = isCnc ? false : physicalPlateOption.checked;
        const destination = isCnc ? 'CNC' : 'Dealer';

        syncPaperDocumentColumns(isCnc
            ? ['original_cr']
            : ['or', 'cr_copy', ...(includesOriginalCr ? ['original_cr'] : []), ...(includesPhysicalPlate ? ['physical_plate'] : [])]);

        if (routing) {
            if (isCnc) {
                routing.textContent = 'CNC transmittal: sends Original CR to CNC independently without waiting for Dealer transmittals.';
            } else if (isMixedBalance && includesOriginalCr && includesPhysicalPlate) {
                routing.textContent = 'Dealer transmittal sends OR + CR Copy + Physical Plate for all selected vehicles, and Original CR only for Cash vehicles with no outstanding balance. Financing Original CR is transmitted separately to CNC.';
            } else if (isMixedBalance && includesOriginalCr) {
                routing.textContent = 'Dealer transmittal sends OR + CR Copy for all selected vehicles, and Original CR only for Cash vehicles with no outstanding balance. Financing Original CR is transmitted separately to CNC.';
            } else if (includesOriginalCr && includesPhysicalPlate) {
                routing.textContent = 'Dealer transmittal: sends OR + CR Copy + Original CR + Physical Plate to Dealer.';
            } else if (includesPhysicalPlate) {
                routing.textContent = isMixedBalance
                    ? 'Dealer transmittal sends OR + CR Copy + Physical Plate for all selected vehicles. Cash Original CR goes to Dealer; Financing Original CR is transmitted separately to CNC.'
                    : (hasOutstanding
                        ? 'Dealer transmittal sends OR + CR Copy + Physical Plate to Dealer. Original CR is transmitted separately to CNC.'
                        : 'Dealer transmittal sends OR + CR Copy + Physical Plate to Dealer. Original CR can be transmitted to Dealer once available.');
            } else if (includesOriginalCr) {
                routing.textContent = 'Dealer transmittal sends OR + CR Copy + Original CR to Dealer. Physical Plate can be transmitted to Dealer once available.';
            } else {
                routing.textContent = isMixedBalance
                    ? 'Dealer transmittal sends OR + CR Copy for all selected vehicles. Physical Plate and Cash Original CR go to Dealer once available; Financing Original CR is transmitted separately to CNC.'
                    : (hasOutstanding
                        ? 'Dealer transmittal sends OR + CR Copy to Dealer. Physical Plate goes to Dealer once available; Original CR is transmitted separately to CNC.'
                        : 'Dealer transmittal sends OR + CR Copy to Dealer. Physical Plate and Original CR can be transmitted to Dealer once available.');
            }
        }

        return { includesOriginalCr, includesPhysicalPlate, isCnc, destination };
    }

    if (!form || !preview) {
        documentFields?.addEventListener('change', () => syncDocumentOptions());
        syncDocumentOptions();
        return;
    }

    const preparedInput = document.getElementById('preparedByInput');
    const receivedInput = document.getElementById('receivedByInput');
    const unitCheckboxes = [...form.querySelectorAll('[data-transmittal-create-unit]')];
    const submitButton = document.getElementById('submitTransmittalButton');
    const emptyWarning = form.querySelector('[data-transmittal-empty-warning]');

    const summaryCount = document.querySelector('[data-transmittal-summary-count]');
    const summaryPrepared = document.querySelector('[data-transmittal-summary-prepared]');
    const summaryReceived = document.querySelector('[data-transmittal-summary-received]');
    const paperCount = preview.querySelector('[data-transmittal-preview-count]');
    const paperPrepared = preview.querySelector('[data-transmittal-preview-prepared]');
    const paperReceived = preview.querySelector('[data-transmittal-preview-received]');

    const destinationSelect = document.getElementById('transmittalDestinationSelect');
    const destinationHint = document.getElementById('transmittalDestinationHint');
    const headerDisplayInput = document.getElementById('transmittalHeaderDisplay');
    const hiddenTypeInput = form.querySelector('input[name="type"]');
    const modeBadge = document.querySelector('.rfp-mode-badge');
    const summaryHeader = document.querySelector('[data-transmittal-summary-header]');
    const summaryType = document.querySelector('[data-transmittal-summary-type]');
    const paperHeader = preview.querySelector('.transmittal-paper h1');
    const paperSubtitle = preview.querySelector('.transmittal-paper .transmittal-subtitle');
    const paperOriginalCrCells = preview.querySelectorAll('[data-preview-original-cr-confirmed]');
    const paperDestination = preview.querySelector('[data-transmittal-paper-destination]');

    function syncDocumentStagePreview(checkedBoxes) {
        const stage = syncDocumentOptions(checkedBoxes);
        if (!stage) return;

        const header = stage.isCnc ? 'Transmittal to C&C' : 'Transmittal to Dealer';
        const type = stage.isCnc ? 'original_cr' : 'cash';
        if (hiddenTypeInput) hiddenTypeInput.value = type;
        if (headerDisplayInput) headerDisplayInput.value = header;
        if (modeBadge) modeBadge.textContent = header;
        if (summaryHeader) summaryHeader.textContent = header;
        if (summaryType) summaryType.textContent = stage.destination;
        if (paperHeader) paperHeader.textContent = header;
        if (paperDestination) paperDestination.textContent = stage.destination;
        const paperArticle = preview.querySelector('[data-customer-transmittal]');
        if (paperArticle) paperArticle.dataset.paperType = type;
        syncPaperDocumentColumns(stage.isCnc
            ? ['original_cr']
            : ['or', 'cr_copy', ...(stage.includesOriginalCr ? ['original_cr'] : []), ...(stage.includesPhysicalPlate ? ['physical_plate'] : [])]);
        preview.querySelectorAll('[data-preview-doc="received_or"], [data-preview-doc="received_cr_photocopy"]').forEach(cell => {
            cell.textContent = stage.isCnc ? 'No' : 'Yes';
        });
        preview.querySelectorAll('[data-preview-doc="received_cr"]').forEach(cell => {
            if (stage.isCnc) {
                cell.textContent = 'Yes';
                return;
            }
            const isZeroBalance = cell.dataset.previewHasOutstanding !== 'true';
            const hasOriginalCr = cell.dataset.previewOriginalCrConfirmed === 'true';
            cell.textContent = (stage.includesOriginalCr && isZeroBalance && hasOriginalCr) ? 'Yes' : 'No';
        });
        preview.querySelectorAll('[data-preview-doc="received_plate"]').forEach(cell => {
            cell.textContent = stage.includesPhysicalPlate ? 'Yes' : 'No';
        });
    }

    function sync() {
        const prepared = (preparedInput?.value || '').trim();
        const received = (receivedInput?.value || '').trim();

        if (summaryPrepared) summaryPrepared.textContent = prepared || 'Unassigned';
        if (paperPrepared) {
            if (paperPrepared.tagName === 'INPUT') {
                if (paperPrepared.value !== (preparedInput?.value || '')) paperPrepared.value = preparedInput?.value || '';
            } else {
                paperPrepared.textContent = prepared;
            }
        }
        if (summaryReceived) summaryReceived.textContent = received || 'For signature upon release';
        if (paperReceived) {
            if (paperReceived.tagName === 'INPUT') {
                if (paperReceived.value !== (receivedInput?.value || '')) paperReceived.value = receivedInput?.value || '';
            } else {
                paperReceived.textContent = received;
            }
        }

        const checkedBoxes = unitCheckboxes.filter(box => box.checked);
        const checkedIds = new Set(checkedBoxes.map(box => String(box.value)));
        let visibleIndex = 0;

        preview.querySelectorAll('tbody.transmittal-vehicle-group[data-transmittal-vehicle-id]').forEach(group => {
            const visible = checkedIds.has(String(group.dataset.transmittalVehicleId));
            group.hidden = !visible;
            if (visible) {
                visibleIndex += 1;
                const numCell = group.querySelector('[data-transmittal-row-number]');
                if (numCell) numCell.textContent = String(visibleIndex);
            }
        });

        const count = checkedIds.size;
        const countText = `${count} ${count === 1 ? 'vehicle' : 'vehicles'}`;
        if (summaryCount) summaryCount.textContent = countText;
        const countInput = document.getElementById('transmittalVehiclesCountDisplay');
        if (countInput) countInput.value = countText;
        if (paperCount) paperCount.textContent = String(count);
        if (submitButton) submitButton.disabled = count === 0;
        if (emptyWarning) emptyWarning.hidden = count > 0;

        if (form.hasAttribute('data-transmittal-document-flow')) {
            syncDocumentStagePreview(checkedBoxes);
            return;
        }

        // Dynamic header & destination sync
        if (hiddenTypeInput && hiddenTypeInput.value !== 'physical_plate') {
            const missingOriginalCr = box => box.dataset.hasOriginalCr === 'false';
            const allowsDealer = () => true;
            const allowsCnc = box => !missingOriginalCr(box) && box.dataset.hasOutstanding === 'true';

            const canChooseDealer = checkedBoxes.length === 0 || checkedBoxes.every(allowsDealer);
            const canChooseCnc = checkedBoxes.length === 0 || checkedBoxes.every(allowsCnc);
            const isPartial = checkedBoxes.some(box => box.dataset.hasPlate !== 'true');

            if (destinationSelect) {
                const previousSelected = destinationSelect.querySelector('option[selected]')?.value || destinationSelect.value || hiddenTypeInput.value;
                let dealerOption = destinationSelect.querySelector('option[value="cash"]');
                let cncOption = destinationSelect.querySelector('option[value="financing"]');

                if (canChooseDealer) {
                    if (!dealerOption) {
                        dealerOption = document.createElement('option');
                        dealerOption.setAttribute('value', 'cash');
                        dealerOption.textContent = 'Dealer';
                        destinationSelect.insertBefore(dealerOption, destinationSelect.firstChild);
                    }
                    dealerOption.disabled = false;
                    dealerOption.hidden = false;
                } else if (dealerOption) {
                    dealerOption.disabled = true;
                    dealerOption.hidden = true;
                }

                if (canChooseCnc) {
                    if (!cncOption) {
                        cncOption = document.createElement('option');
                        cncOption.setAttribute('value', 'financing');
                        cncOption.textContent = 'CNC';
                        destinationSelect.appendChild(cncOption);
                    }
                    cncOption.disabled = false;
                    cncOption.hidden = false;
                } else if (cncOption) {
                    cncOption.disabled = true;
                    cncOption.hidden = true;
                }

                const setSelectValue = value => {
                    const options = [...destinationSelect.querySelectorAll('option')];
                    options.forEach(option => {
                        if (option.value !== value) {
                            option.selected = false;
                            option.removeAttribute('selected');
                        }
                    });
                    options.forEach(option => {
                        if (option.value === value) {
                            option.selected = true;
                            option.setAttribute('selected', '');
                        }
                    });
                    try { destinationSelect.value = value; } catch {}
                };

                if (canChooseDealer && canChooseCnc && (previousSelected === 'cash' || previousSelected === 'financing')) {
                    setSelectValue(previousSelected);
                }

                if (!canChooseCnc && canChooseDealer) {
                    if (destinationSelect.value !== 'cash') {
                        setSelectValue('cash');
                    }
                    if (destinationHint) {
                        destinationHint.textContent = checkedBoxes.some(missingOriginalCr)
                            ? 'CR Original Copy must be confirmed to proceed with CNC transmittal, since CNC requires the CR Original. Currently restricted to Dealer.'
                            : 'Complete documents with no outstanding balance detected. Transmittal is restricted to Dealer.';
                    }
                } else if (!canChooseDealer && canChooseCnc) {
                    if (destinationSelect.value !== 'financing') {
                        setSelectValue('financing');
                    }
                    if (destinationHint) {
                        destinationHint.textContent = 'Complete documents with an outstanding balance detected. Transmittal is restricted to CNC since the CR Original Copy should be given to the bank.';
                    }
                } else if (destinationHint) {
                    destinationHint.textContent = 'Partially registered vehicles with confirmed CR Original may be transmitted to either Dealer or CNC.';
                }

                const isCnc = destinationSelect.value === 'financing';
                const currentType = isCnc ? 'financing' : 'cash';
                hiddenTypeInput.value = currentType;
                syncPaperDocumentColumns(isCnc
                    ? ['original_cr']
                    : ['or', 'cr_copy', 'original_cr', 'physical_plate']);
                paperOriginalCrCells.forEach(cell => {
                    const hasOrigCr = cell.dataset.previewOriginalCrConfirmed === 'true';
                    const hasOutstanding = cell.dataset.previewHasOutstanding === 'true';
                    cell.textContent = isCnc
                        ? (hasOrigCr ? 'Yes' : 'No')
                        : (hasOutstanding ? 'No' : (hasOrigCr ? 'Yes' : 'No'));
                });
                preview.querySelectorAll('[data-preview-doc]').forEach(cell => {
                    const doc = cell.dataset.previewDoc;
                    if (doc === 'received_cr') {
                        const hasOrigCr = cell.dataset.previewOriginalCrConfirmed === 'true';
                        const hasOutstanding = cell.dataset.previewHasOutstanding === 'true';
                        cell.textContent = isCnc
                            ? (hasOrigCr ? 'Yes' : 'No')
                            : (hasOutstanding ? 'No' : (hasOrigCr ? 'Yes' : 'No'));
                    } else {
                        cell.textContent = isCnc ? 'No' : (cell.dataset.previewDealerValue || 'No');
                    }
                });
                const paperArticle = preview.querySelector('[data-customer-transmittal]');
                if (paperArticle) {
                    paperArticle.dataset.paperType = currentType;
                }
                form.querySelectorAll('[data-req-cnc]').forEach(el => {
                    el.hidden = !isCnc;
                });
                form.querySelectorAll('[data-req-dealer]').forEach(el => {
                    el.hidden = isCnc;
                });

                const newHeader = isCnc ? 'Transmittal to C&C' : 'Transmittal to Dealer';

                if (headerDisplayInput) headerDisplayInput.value = newHeader;
                if (modeBadge) modeBadge.textContent = newHeader;
                if (summaryHeader) summaryHeader.textContent = newHeader;
                if (summaryType) summaryType.textContent = isCnc ? 'CNC' : 'Dealer';
                if (paperHeader) paperHeader.textContent = newHeader;
                if (paperSubtitle) {
                    paperSubtitle.textContent = isCnc
                        ? 'Financing transmittal to CNC · Original CR Copy only'
                        : 'Cash transmittal to Dealer · Registration documents and physical plate availability';
                }

                try {
                    const currentUrl = new URL(window.location.href);
                    currentUrl.searchParams.set('type', currentType);
                    window.history.replaceState({}, '', currentUrl.toString());
                } catch (e) {
                    // Ignore if in test env
                }
            }
        }
    }

    destinationSelect?.addEventListener('change', sync);
    documentFields?.addEventListener('change', sync);

    preparedInput?.addEventListener('input', sync);
    receivedInput?.addEventListener('input', sync);
    if (paperPrepared?.tagName === 'INPUT') {
        paperPrepared.addEventListener('input', () => {
            if (preparedInput) preparedInput.value = paperPrepared.value;
            sync();
        });
    }
    if (paperReceived?.tagName === 'INPUT') {
        paperReceived.addEventListener('input', () => {
            if (receivedInput) receivedInput.value = paperReceived.value;
            sync();
        });
    }
    unitCheckboxes.forEach(box => box.addEventListener('change', sync));

    form.addEventListener('submit', event => {
        if (!event.defaultPrevented) {
            globalThis.window?.GLSViewSnap?.remember?.('#signedTransmittal', { matchAnyPath: true, block: 'start' });
        }
        try {
            const userId = form.dataset.userId || '';
            if (userId) {
                window?.sessionStorage?.removeItem(`gls:customer-transmittal-selection:${userId}`);
            }
            window?.sessionStorage?.removeItem('gls:customer-transmittal-selection');
        } catch {
            // Ignore storage errors on submit.
        }
    });

    sync();
})();
