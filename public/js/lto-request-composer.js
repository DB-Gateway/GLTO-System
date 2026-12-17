(() => {
    // Plate requests live in a sibling vehicle-table row and still belong to this form.
    function composerScope(form) {
        const sections = [form, form.composerFeesRow].filter(Boolean);
        return {
            querySelector: selector => sections.map(section => section.querySelector(selector)).find(Boolean) || null,
            querySelectorAll: selector => sections.flatMap(section => [...section.querySelectorAll(selector)]),
        };
    }

    function initializeComposer(form, onRemoveUnit = () => {}, beforeRemoveUnit = () => true) {
        const scope = composerScope(form);
        const isRegistration = form.dataset.composeType === 'registration';
        const date = scope.querySelector('#composerRequestedDate');
        const series = scope.querySelector('#composerSeriesCode');
        const hint = scope.querySelector('#composerSeriesHint');
        const resetSeries = scope.querySelector('[data-use-suggested-series]');
        const payee = scope.querySelector('#composerPayee');
        const fromDepartment = scope.querySelector('#composerFromDepartment');
        const otherPayee = scope.querySelector('[data-other-payee]');
        const otherPayeeInput = scope.querySelector('#composerOtherPayee');
        const convenienceFee = scope.querySelector('[data-composer-convenience-fee]');
        const convenienceFeeInput = scope.querySelector('#composerConvenienceFee');
        const convenienceFeeHint = scope.querySelector('#composerConvenienceFeeHint');
        const convenienceFeeRequired = scope.querySelector('[data-composer-convenience-required]');
        let registrationConvenienceIsPreset = false;
        convenienceFeeInput?.addEventListener('input', () => {
            registrationConvenienceIsPreset = false;
            convenienceFeeInput.dataset.followsLiaisonPreset = 'false';
        });
        let rows = [...scope.querySelectorAll('[data-composer-unit-row]')];
        const sharedFields = () => [...scope.querySelectorAll('[data-composer-shared-field]')];
        let shortPaymentRows = [...scope.querySelectorAll('[data-composer-short-payment]')];
        const feeList = scope.querySelector('[data-composer-fee-list]');
        const feeScroll = scope.querySelector('.unified-composer-fee-scroll');
        const shortPaymentList = scope.querySelector('#shortPaymentItemsList');
        const addShortPaymentBtn = scope.querySelector('#addShortPaymentBtn');
        const addShortPaymentBottomBtn = scope.querySelector('#addShortPaymentBottomBtn');
        const feeTemplate = scope.querySelector('[data-composer-fee-template]');
        const addFeeButton = scope.querySelector('[data-add-composer-fee]');
        const feeLimitInfo = scope.querySelector('[data-composer-fee-limit-info]');
        const feeTableHead = scope.querySelector('[data-composer-fee-head]');
        const additionalFeeTotalCell = scope.querySelector('[data-composer-additional-total-cell]');
        const wiredFeeRows = new WeakSet();
        let nextFeeIndex = Math.max(-1, ...sharedFields().map(field => Number(field.name?.match(/^short_payments\[(\d+)\]/)?.[1] ?? -1))) + 1;
        let nextShortPaymentIndex = shortPaymentRows.length;
        const shortPaymentTotal = scope.querySelector('[data-composer-short-total]');
        const registrationFeeTotal = scope.querySelector('[data-composer-registration-total]');
        const additionalFeeTotal = scope.querySelector('[data-composer-additional-total]');
        const preview = scope.querySelector('[data-preview-request]');
        const status = scope.querySelector('[data-composer-selection-status]');
        const emptyRow = scope.querySelector('[data-composer-empty-row]');
        const storageKey = token => `gls:rfp-composer:${form.dataset.userId}:${token}`;
        if (form.dataset.composerResume) {
            try {
                const key = storageKey(form.dataset.composerResume);
                const legacyKey = `glps:rfp-composer:${form.dataset.userId}:${form.dataset.composerResume}`;
                const saved = JSON.parse(window.sessionStorage.getItem(key) ?? window.sessionStorage.getItem(legacyKey) ?? 'null');
                if (saved && saved.brand === form.dataset.brand && saved.area === form.dataset.area
                    && saved.type === form.dataset.composeType && Date.now() - saved.createdAt < 30 * 60 * 1000) {
                    if (feeList && Array.isArray(saved.fees) && saved.fees.length <= 1000) {
                        feeList.replaceChildren();
                        shortPaymentRows = [];
                        nextFeeIndex = 0;
                        saved.fees.forEach(values => addFeeRow(false, values));
                    }
                    if (shortPaymentList && Array.isArray(saved.shortPayments) && saved.shortPayments.length <= 1000) {
                        shortPaymentList.replaceChildren();
                        shortPaymentRows = [];
                        nextShortPaymentIndex = 0;
                        saved.shortPayments.forEach(values => createShortPaymentRow(values));
                    }
                    sharedFields().forEach(field => {
                        if (typeof saved.values?.[field.name] === 'string') field.value = saved.values[field.name];
                    });
                    if (convenienceFeeInput && typeof saved.values?.convenience_fee === 'string') {
                        convenienceFeeInput.dataset.followsLiaisonPreset = String(saved.followsLiaisonPreset === 'true');
                    }
                }
                window.sessionStorage.removeItem(key);
                window.sessionStorage.removeItem(legacyKey);
            } catch (error) { /* The server still restores the selection when browser storage is unavailable. */ }
        }
        const requestSlotForType = type => {
            if (type === 'Regular Plate Request' || type === 'Special Plate Request') return 'plate';
            if (type === 'Balance Plate') return 'balance_plate';
            if (type === 'Penalty') return 'penalty';
            return null;
        };
        const slotErrorFor = slot => {
            if (slot === 'plate') return 'Each vehicle can only have either a Plate Ending or Special Plate request (not both).';
            if (slot === 'balance_plate') return 'Balance Plate can only be added once per vehicle.';
            if (slot === 'penalty') return 'Penalty can only be added once per vehicle.';
            return '';
        };
        const rowUnitId = row => String(row.querySelector('[data-composer-fee-unit]')?.value || row.querySelector('.sp-unit-select')?.value || '');
        const rowTypeValue = row => String(row.querySelector('[data-composer-plate-request-type]')?.value || row.querySelector('.sp-item-name-select')?.value || row.querySelector('[data-composer-short-type]')?.value || '');
        const isShortPaymentCardEmpty = row => {
            const typeVal = (row.querySelector('.sp-item-name-select')?.value || row.querySelector('[data-composer-short-type]')?.value || '').trim();
            const amountVal = (row.querySelector('[data-composer-short-amount]')?.value || row.querySelector('.sp-amount-input')?.value || '').trim();
            const plateVal = (row.querySelector('[data-composer-plate-number]')?.value || '').trim();
            const descVal = (row.querySelector('.sp-desc-input')?.value || row.querySelector('[data-composer-specific-text]')?.value || '').trim();
            return !typeVal && !amountVal && !plateVal && !descVal;
        };
        const usedSlotsForUnit = (unitId, excludeRow = null) => {
            const slots = new Set();
            if (!unitId) return slots;
            shortPaymentRows.forEach(other => {
                if (other === excludeRow) return;
                if (rowUnitId(other) !== String(unitId)) return;
                const slot = requestSlotForType(rowTypeValue(other));
                if (slot) slots.add(slot);
            });
            return slots;
        };
        const countRowsForUnit = (unitId, excludeRow = null) => {
            if (!unitId) return 0;
            return shortPaymentRows.filter(other => other !== excludeRow && rowUnitId(other) === String(unitId)).length;
        };
        const nextAvailableUnitId = () => {
            const zeroRow = rows.find(selected => countRowsForUnit(selected.dataset.recordId) === 0);
            if (zeroRow) return zeroRow.dataset.recordId;
            const openSlot = rows.find(selected => usedSlotsForUnit(selected.dataset.recordId).size < 3 && countRowsForUnit(selected.dataset.recordId) < 3);
            return openSlot?.dataset.recordId || '';
        };
        const hasRequestSlotConflicts = () => {
            const seen = new Map();
            for (const row of shortPaymentRows) {
                const unitId = rowUnitId(row);
                const slot = requestSlotForType(rowTypeValue(row));
                if (!unitId || !slot) continue;
                if (!seen.has(unitId)) seen.set(unitId, new Set());
                if (seen.get(unitId).has(slot)) return true;
                seen.get(unitId).add(slot);
            }
            return false;
        };
        if (feeList) {
            const perUnitCount = new Map();
            shortPaymentRows.forEach(row => {
                const unit = row.querySelector('[data-composer-fee-unit]');
                if (!unit) return;
                const isSelectedUnit = rows.some(selected => selected.dataset.recordId === unit.value);
                const currentCount = perUnitCount.get(unit.value) || 0;
                if (unit.value && isSelectedUnit && currentCount < 3) {
                    perUnitCount.set(unit.value, currentCount + 1);
                    return;
                }
                const nextUnit = rows.find(selected => (perUnitCount.get(selected.dataset.recordId) || 0) < 3);
                unit.value = nextUnit?.dataset.recordId || '';
                if (nextUnit) perUnitCount.set(nextUnit.dataset.recordId, (perUnitCount.get(nextUnit.dataset.recordId) || 0) + 1);
            });
        }
        let suggestedSeries = series.dataset.suggestedSeries || '';
        let manuallyEdited = series.value.trim().toUpperCase() !== suggestedSeries;
        let seriesRequest;
        let seriesPending = false;

        function editUrl(link) {
            const url = new URL(link.href, window.location.href);
            url.search = '';
            url.searchParams.set('compose_type', form.dataset.composeType);
            rows.forEach(row => url.searchParams.append('record_ids[]', row.dataset.recordId));
            return url;
        }

        function refreshSelection() {
            refreshRegistrationPresets(false);
            refreshShortPayments(refreshConvenienceFee());
            const assignedUnitIds = shortPaymentRows
                .map(row => rowUnitId(row));
            const hasSlotConflicts = hasRequestSlotConflicts();
            const plateRequestsComplete = !feeList || (assignedUnitIds.every(id => rows.some(unit => unit.dataset.recordId === id))
                && !hasSlotConflicts
                && rows.every(unit => countRowsForUnit(unit.dataset.recordId) <= 3));
            const hasShortPayments = form.dataset.composeType !== 'short_payment'
                || (shortPaymentList ? shortPaymentRows.some(row => !isShortPaymentCardEmpty(row)) : shortPaymentRows.length > 0);
            const hasUnconfiguredModels = form.dataset.composeType === 'registration'
                && rows.some(row => row.dataset.modelUnconfigured === '1');
            const modelErrorsBanner = scope.querySelector('[data-composer-model-errors]');
            if (modelErrorsBanner) {
                modelErrorsBanner.querySelectorAll?.('[data-record-id]')?.forEach(item => {
                    item.hidden = !rows.some(unit => unit.dataset.recordId === item.dataset.recordId);
                });
                modelErrorsBanner.hidden = !hasUnconfiguredModels;
            }
            const ready = rows.length > 0 && hasShortPayments && plateRequestsComplete && !hasSlotConflicts && !hasUnconfiguredModels && !seriesPending && form.checkValidity();
            if (preview) preview.disabled = !ready;
            const plateRequestStatus = 'Each vehicle can only have one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.';
            if (status) status.textContent = seriesPending
                ? 'Updating the series suggestion.'
                : (!rows.length ? 'No vehicles selected. Cancel to choose available vehicles.'
                    : (hasUnconfiguredModels ? 'Configure the unaccepted vehicle models in Fees before previewing.'
                        : ((feeList && !plateRequestsComplete) || hasSlotConflicts ? plateRequestStatus
                            : (!hasShortPayments ? 'Add at least one short payment item to continue.' : ''))));
            if (emptyRow) emptyRow.hidden = rows.length > 0;
            rows.forEach(row => {
                const link = row.querySelector('[data-edit-composer-unit]');
                if (link) link.href = editUrl(link).href;
            });
            return ready;
        }

        function removeUnit(recordId, moveFocus = false) {
            const row = rows.find(unit => unit.dataset.recordId === recordId);
            if (!row || !beforeRemoveUnit(recordId)) return;
            rows = rows.filter(other => other !== row);
            row.remove();
            scope.querySelectorAll('input[name="record_ids[]"]').forEach(input => {
                if (input.value === row.dataset.recordId) input.remove();
            });
            if (feeList) {
                shortPaymentRows = shortPaymentRows.filter(item => {
                    if (item.dataset.recordId !== row.dataset.recordId) return true;
                    item.remove();
                    return false;
                });
            } else {
                shortPaymentRows = shortPaymentRows.filter(item => {
                    const assignedId = item.querySelector('.sp-unit-select')?.value || item.dataset.recordId;
                    if (String(assignedId) === String(row.dataset.recordId)) {
                        item.remove();
                        return false;
                    }
                    return true;
                });
                        if (shortPaymentList) {
                    if (shortPaymentRows.length === 0 && rows.length > 0) {
                        createShortPaymentRow();
                    } else {
                        refreshUnitSelects();
                    }
                }
            }
            const branch = [...new Set(rows.map(unit => unit.dataset.branch))].join(', ');
            scope.querySelector('[name="branch"]').value = branch;
            scope.querySelector('#composerBranch').value = branch;
            onRemoveUnit(row.dataset.recordId);
            refreshSelection();
            if (moveFocus) (rows[0]?.querySelector('[data-remove-composer-unit]') || scope.querySelector('[data-cancel-request-composer]'))?.focus({ preventScroll: true });
        }
        rows.forEach(row => {
            row.querySelector('[data-remove-composer-unit]')?.addEventListener('click', () => removeUnit(row.dataset.recordId, true));
            const edit = row.querySelector('[data-edit-composer-unit]');
            edit?.addEventListener('click', () => {
                const url = editUrl(edit);
                const token = window.crypto?.randomUUID?.() || `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
                try {
                    const fees = feeList ? shortPaymentRows.map(item => Object.fromEntries(
                        [...item.querySelectorAll('[data-composer-shared-field]')].map(field => [feeFieldName(field), field.value])
                    )) : undefined;
                    const shortPayments = shortPaymentList ? shortPaymentRows.map(card => ({
                        lto_record_id: card.querySelector('.sp-unit-select')?.value,
                        item_name: card.querySelector('.sp-item-name-select')?.value,
                        plate_number: card.querySelector('.sp-plate-number-input')?.value,
                        item_description: card.querySelector('.sp-desc-input')?.value,
                        amount: card.querySelector('.sp-amount-input')?.value,
                    })) : undefined;
                    const values = Object.fromEntries(sharedFields()
                        .filter(field => (!feeList && !shortPaymentList) || !field.name.startsWith('short_payments['))
                        .map(field => [field.name, field.value]));
                    window.sessionStorage.setItem(storageKey(token), JSON.stringify({
                        brand: form.dataset.brand, area: form.dataset.area, type: form.dataset.composeType,
                        createdAt: Date.now(),
                        followsLiaisonPreset: convenienceFeeInput?.dataset.followsLiaisonPreset,
                        fees, shortPayments, values,
                    }));
                    url.searchParams.set('composer_resume', token);
                } catch (error) { /* Selection is also carried in the edit URL. */ }
                edit.href = url.href;
            });
        });
        sharedFields().forEach(field => {
            if (field === payee) return;
            field.addEventListener('input', refreshSelection);
            field.addEventListener('change', refreshSelection);
        });

        function feeFieldName(field) {
            return field.name.match(/\[([^\]]+)\]$/)[1];
        }

        function wireFeeRow(row) {
            if (wiredFeeRows.has(row)) return;
            wiredFeeRows.add(row);
            if (form.composerFeesRow) {
                row.querySelectorAll('input, select, textarea, button').forEach(control => control.setAttribute('form', form.id));
            }
            row.querySelector('[data-composer-plate-request-type]')?.addEventListener('change', () => {
                const plateInput = row.querySelector('[data-composer-plate-number]');
                if (plateInput) plateInput.value = '';
                const textInput = row.querySelector('[data-composer-specific-text]');
                if (textInput) textInput.value = '';
                refreshSelection();
            });
            const unit = row.querySelector('[data-composer-fee-unit]');
            unit?.addEventListener('change', () => {
                if (!unit.value) return;
                const usedSlots = usedSlotsForUnit(unit.value, row);
                if (countRowsForUnit(unit.value, row) >= 3 || usedSlots.size >= 3) {
                    unit.value = '';
                    window.GLSDialog.alert('This vehicle already has all allowed request types (Plate/Special Plate, Balance Plate, and Penalty).', { title: 'Request limit reached', tone: 'warning' });
                    return;
                }
                const typeSelect = row.querySelector('[data-composer-plate-request-type]');
                const selectedSlot = requestSlotForType(typeSelect?.value || '');
                if (selectedSlot && usedSlots.has(selectedSlot)) {
                    typeSelect.value = '';
                    const plateInput = row.querySelector('[data-composer-plate-number]');
                    if (plateInput) plateInput.value = '';
                    const textInput = row.querySelector('[data-composer-specific-text]');
                    if (textInput) textInput.value = '';
                }
            });
            row.querySelector('[data-remove-composer-fee]')?.addEventListener('click', () => {
                row.remove();
                shortPaymentRows = shortPaymentRows.filter(item => item !== row);
                refreshSelection();
            });
        }
        function addFeeRow(refresh = true, values = {}) {
            if (!feeTemplate || !feeList || shortPaymentRows.length >= rows.length * 3 || shortPaymentRows.length >= 1000) return;
            const holder = document.createElement('template');
            holder.innerHTML = feeTemplate.innerHTML.replaceAll('__INDEX__', nextFeeIndex++);
            const row = holder.content.firstElementChild;
            const unit = row.querySelector('[data-composer-fee-unit]');
            row.querySelectorAll('[data-composer-shared-field]').forEach(field => {
                const key = feeFieldName(field);
                if (typeof values[key] === 'string') field.value = values[key];
            });
            if (!rows.some(selected => selected.dataset.recordId === unit.value) || countRowsForUnit(unit.value) >= 3) {
                unit.value = nextAvailableUnitId();
            }
            feeList.appendChild(row);
            shortPaymentRows.push(row);
            wireFeeRow(row);
            row.querySelectorAll('[data-composer-shared-field]').forEach(field => {
                field.addEventListener('input', refreshSelection);
                field.addEventListener('change', refreshSelection);
            });
            if (refresh) {
                refreshSelection();
                unit.focus({ preventScroll: true });
            }
        }
        shortPaymentRows.forEach(wireFeeRow);
        addFeeButton?.addEventListener('click', () => {
            if (shortPaymentRows.length >= rows.length * 3 || !nextAvailableUnitId()) {
                window.GLSDialog.alert('Request limit reached. Each vehicle can have only one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.', { title: 'Request limit reached', tone: 'warning' });
                return;
            }
            addFeeRow();
        });

        function buildShortPaymentUnitOptions(selectedId) {
            if (rows.length === 0) return '<option value="">No vehicles selected</option>';
            let html = '';
            if (rows.length > 1) html += '<option value="">Select vehicle...</option>';
            rows.forEach(unit => {
                const isSel = String(unit.dataset.recordId) === String(selectedId) || (rows.length === 1);
                const cs = unit.dataset.csNo || '';
                const desc = unit.dataset.customer || unit.dataset.model || `Vehicle #${unit.dataset.recordId}`;
                const label = cs ? `${cs} · ${desc}` : desc;
                html += `<option value="${unit.dataset.recordId}" ${isSel ? 'selected' : ''}>${label}</option>`;
            });
            return html;
        }

        function refreshUnitSelects() {
            shortPaymentRows.forEach(card => {
                const unitSelect = card.querySelector('.sp-unit-select');
                if (!unitSelect) return;
                const currentVal = unitSelect.value || card.dataset.recordId;
                unitSelect.innerHTML = buildShortPaymentUnitOptions(currentVal);
                if (currentVal && rows.some(u => String(u.dataset.recordId) === String(currentVal))) {
                    unitSelect.value = currentVal;
                } else if (rows.length === 1) {
                    unitSelect.value = rows[0].dataset.recordId;
                }
                card.dataset.recordId = unitSelect.value;
                if (rows.length === 1) {
                    unitSelect.style.pointerEvents = 'none';
                    unitSelect.style.background = '#f8fafc';
                    unitSelect.tabIndex = -1;
                } else {
                    unitSelect.style.pointerEvents = '';
                    unitSelect.style.background = '';
                    unitSelect.tabIndex = 0;
                }
            });
        }

        function wireShortPaymentCard(card) {
            if (card.dataset.shortPaymentWired) return;
            card.dataset.shortPaymentWired = 'true';
            card.querySelector('.sp-remove-btn')?.addEventListener('click', () => {
                card.remove();
                shortPaymentRows = shortPaymentRows.filter(item => item !== card);
                if (shortPaymentList && shortPaymentRows.length === 0) {
                    shortPaymentList.innerHTML = '<div class="sp-empty-notice">No items entered. Use the + Other Request Type button to add one.</div>';
                }
                refreshSelection();
                scheduleShortPaymentDraftSave();
            });
            const unitSelect = card.querySelector('.sp-unit-select');
            unitSelect?.addEventListener('change', () => {
                card.dataset.recordId = unitSelect.value;
                const typeSelect = card.querySelector('.sp-item-name-select');
                const usedSlots = usedSlotsForUnit(unitSelect.value, card);
                const selectedSlot = requestSlotForType(typeSelect?.value || '');
                if (selectedSlot && usedSlots.has(selectedSlot)) {
                    typeSelect.value = '';
                    const plateInput = card.querySelector('.sp-plate-number-input');
                    if (plateInput) plateInput.value = '';
                    const descInput = card.querySelector('.sp-desc-input');
                    if (descInput) descInput.value = '';
                }
                refreshSelection();
            });
            card.querySelector('.sp-item-name-select')?.addEventListener('change', () => {
                const plateInput = card.querySelector('.sp-plate-number-input');
                if (plateInput) plateInput.value = '';
                const descInput = card.querySelector('.sp-desc-input');
                if (descInput) descInput.value = '';
                refreshSelection();
            });
            card.querySelector('.sp-plate-number-input')?.addEventListener('input', refreshSelection);
            card.querySelector('.sp-desc-input')?.addEventListener('input', refreshSelection);
            card.querySelector('.sp-amount-input')?.addEventListener('input', refreshSelection);
        }

        function createShortPaymentRow(initial = {}, shouldSnap = false) {
            if (!shortPaymentList) return;
            shortPaymentList.querySelector('.sp-empty-notice')?.remove();
            const cardIdx = nextShortPaymentIndex++;
            const card = document.createElement('div');
            card.className = 'sp-item-card';
            card.dataset.cardIndex = cardIdx;
            card.setAttribute('data-composer-short-payment', '');

            const defaultUnitId = initial.lto_record_id || (rows.length === 1 ? rows[0].dataset.recordId : '');
            card.dataset.recordId = defaultUnitId;
            const unitOptions = buildShortPaymentUnitOptions(defaultUnitId);
            const unitStyle = rows.length === 1 ? 'style="pointer-events:none;background:#f8fafc;" tabindex="-1"' : '';

            card.innerHTML = `
                <div class="sp-field">
                    <label for="spUnit_${cardIdx}">Vehicle</label>
                    <select id="spUnit_${cardIdx}" name="short_payments[${cardIdx}][lto_record_id]" class="form-control sp-unit-select" required data-composer-fee-unit data-composer-shared-field ${unitStyle}>
                        ${unitOptions}
                    </select>
                </div>
                <div class="sp-field">
                    <label for="spType_${cardIdx}">Other Request Type <span style="color:#ef4444">*</span></label>
                    <select id="spType_${cardIdx}" name="short_payments[${cardIdx}][item_name]" class="form-control sp-item-name-select" required data-composer-short-type data-composer-shared-field>
                        <option value="">Select request type...</option>
                        <option value="Regular Plate Request">Plate Ending</option>
                        <option value="Special Plate Request">Special Plate</option>
                        <option value="Balance Plate">Balance Plate</option>
                        <option value="Penalty">Penalty</option>
                    </select>
                </div>
                <div class="sp-field sp-specific-short-text-group">
                    <label for="spDescription_${cardIdx}">Details</label>
                    <div data-composer-plate-field hidden>
                        <input id="spPlate_${cardIdx}" type="text" name="short_payments[${cardIdx}][plate_number]" class="form-control sp-plate-number-input" maxlength="255" placeholder="Enter details" aria-label="Details" disabled data-composer-plate-number data-composer-shared-field>
                    </div>
                    <div data-composer-specific-text-field hidden>
                        <input id="spDescription_${cardIdx}" type="text" name="short_payments[${cardIdx}][item_description]" class="form-control sp-desc-input" maxlength="255" placeholder="Enter details" aria-label="Details" disabled data-composer-short-desc data-composer-specific-text data-composer-shared-field>
                    </div>
                </div>
                <div class="sp-field">
                    <label for="spAmount_${cardIdx}">Amount (₱) <span style="color:#ef4444">*</span></label>
                    <input id="spAmount_${cardIdx}" type="text" inputmode="decimal" name="short_payments[${cardIdx}][amount]" class="form-control sp-amount-input" placeholder="0.00" pattern="[0-9]+([.][0-9]{1,2})?" required data-composer-short-amount data-composer-shared-field>
                </div>
                <div class="sp-field" style="display:flex;align-items:flex-end">
                    <button type="button" class="sp-remove-btn" title="Remove request item">&times;</button>
                </div>
            `;

            if (initial.item_name) {
                const typeSelect = card.querySelector('.sp-item-name-select');
                if (typeSelect) typeSelect.value = initial.item_name;
            }
            if (initial.plate_number) {
                const plateInput = card.querySelector('.sp-plate-number-input');
                if (plateInput) plateInput.value = initial.plate_number;
            }
            if (initial.item_description) {
                const descInput = card.querySelector('.sp-desc-input');
                if (descInput) descInput.value = initial.item_description;
            }
            if (initial.amount !== undefined && initial.amount !== null && initial.amount !== '') {
                const amountInput = card.querySelector('.sp-amount-input');
                if (amountInput) amountInput.value = initial.amount;
            }

            shortPaymentList.appendChild(card);
            shortPaymentRows.push(card);
            wireShortPaymentCard(card);
            refreshSelection();
            card.querySelector('.sp-item-name-select')?.focus({ preventScroll: true });
        }

        let lastPayeeWasThirdParty = isThirdPartyPayeeValue(payee.value);

        if (shortPaymentList) {
            shortPaymentRows.forEach(wireShortPaymentCard);
            refreshUnitSelects();
            const existingUnitIds = new Set(shortPaymentRows
                .map(card => card.querySelector('.sp-unit-select')?.value || card.dataset.recordId)
                .filter(Boolean));
            rows.forEach(unit => {
                if (!existingUnitIds.has(unit.dataset.recordId)) {
                    createShortPaymentRow({ lto_record_id: unit.dataset.recordId });
                }
            });
            if (shortPaymentRows.length === 0) {
                createShortPaymentRow();
            }
            addShortPaymentBtn?.addEventListener('click', () => {
                if (shortPaymentRows.length >= rows.length * 3 || !nextAvailableUnitId()) {
                    window.GLSDialog?.alert?.('Request limit reached. Each vehicle can have only one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.', { title: 'Request limit reached', tone: 'warning' });
                    return;
                }
                createShortPaymentRow({ lto_record_id: nextAvailableUnitId() }, true);
            });
            addShortPaymentBottomBtn?.addEventListener('click', () => {
                if (shortPaymentRows.length >= rows.length * 3 || !nextAvailableUnitId()) {
                    window.GLSDialog?.alert?.('Request limit reached. Each vehicle can have only one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.', { title: 'Request limit reached', tone: 'warning' });
                    return;
                }
                createShortPaymentRow({ lto_record_id: nextAvailableUnitId() }, true);
            });
        }

        function isThirdPartyPayeeValue(val) {
            const normalized = String(val || '').trim().toUpperCase();
            if (!normalized) return false;
            if (normalized === 'REHISTRO PH') return true;
            try {
                const list = JSON.parse(form.dataset.thirdPartyPayees || '[]');
                if (Array.isArray(list)) {
                    return list.some(name => String(name || '').trim().toUpperCase() === normalized);
                }
            } catch (e) {}
            return false;
        }


        function refreshRegistrationPresets(replaceValues = false) {
            const thirdParty = isThirdPartyPayeeValue(payee.value);
            const feeFields = scope.querySelector('[data-composer-third-party-fees]');
            if (feeFields) feeFields.hidden = !thirdParty;
            const key = payee.value.trim().replace(/\s+/g, ' ').toUpperCase();
            let firstSchedule = null;
            scope.querySelectorAll('[data-registration-fee-row]').forEach(feeRow => {
                const selected = rows.some(row => row.dataset.recordId === feeRow.dataset.registrationFeeRow);
                feeRow.hidden = !selected || !thirdParty;
                let preset = {};
                try {
                    preset = thirdParty ? JSON.parse(feeRow.dataset.providerPresets || '{}')[key] || {}
                        : JSON.parse(feeRow.dataset.inHousePreset || '{}');
                } catch (_) {}
                feeRow.dataset.ltoAmount = Number(preset.lto_fee || 0).toFixed(2);
                feeRow.dataset.serviceAmount = Number(preset.service_fee || 0).toFixed(2);
                if (selected && !firstSchedule) firstSchedule = preset;
                feeRow.querySelectorAll('[data-registration-fee-input]').forEach(input => {
                    input.disabled = true;
                    const fieldWrapper = input.closest('[data-registration-fee-field]');
                    if (fieldWrapper) fieldWrapper.hidden = true;
                });
            });
            if (thirdParty && firstSchedule && (replaceValues || registrationConvenienceIsPreset)) {
                if (convenienceFeeInput) convenienceFeeInput.value = Number(firstSchedule.convenience_fee ?? 60).toFixed(2);
                registrationConvenienceIsPreset = true;
            }
        }
        scope.querySelectorAll('[data-registration-fee-input]').forEach(input => {
            input.addEventListener('input', () => refreshSelection());
        });

        function refreshConvenienceFee() {
            const thirdParty = isThirdPartyPayeeValue(payee.value);
            const liaison = isRegistration && !!payee.value.trim() && payee.value !== 'Others' && !thirdParty;
            const switchedToThirdParty = !lastPayeeWasThirdParty && thirdParty;
            lastPayeeWasThirdParty = thirdParty;
            const defaultConvenience = form.dataset.defaultConvenienceFee || '60.00';

            if (!convenienceFeeInput || !convenienceFee) return null;
            const applies = thirdParty || liaison;
            convenienceFee.hidden = !applies;
            convenienceFeeInput.disabled = !applies;
            convenienceFeeInput.required = thirdParty;
            if (convenienceFeeRequired) convenienceFeeRequired.hidden = !thirdParty;
            if (convenienceFeeHint) {
                convenienceFeeHint.hidden = !liaison;
                if (liaison) convenienceFeeInput.setAttribute('aria-describedby', convenienceFeeHint.id);
                else convenienceFeeInput.removeAttribute('aria-describedby');
            }
            if (switchedToThirdParty && !convenienceFeeInput.value.trim()) {
                convenienceFeeInput.value = defaultConvenience;
            }
            if (liaison && convenienceFeeInput.dataset.followsLiaisonPreset === 'true') {
                const presets = new Set(rows
                    .filter(row => row.dataset.modelUnconfigured !== '1' && row.dataset.liaisonConvenienceFee !== undefined)
                    .map(row => Number(row.dataset.liaisonConvenienceFee).toFixed(2)));
                convenienceFeeInput.value = presets.size === 1 ? presets.values().next().value : '';
            }
            const value = convenienceFeeInput.value.trim();
            const validAmount = /^\d+(?:\.\d{1,2})?$/.test(value)
                && Number(value) >= 0 && Number(value) <= 99999999.99;
            convenienceFeeInput.setCustomValidity(applies && (thirdParty || value !== '') && !validAmount
                ? 'Enter a convenience fee from 0.00 to 99999999.99 with up to two decimal places.' : '');
            return applies && validAmount ? Math.round(Number(value) * 100) : null;
        }

        function refreshShortPayments(convenienceFeeCents) {
            const hasAdditionalFees = shortPaymentRows.length > 0;
            shortPaymentRows.forEach(row => {
                const removeButton = row.querySelector('[data-remove-composer-fee]');
                if (removeButton) removeButton.disabled = false;
            });
            if (addFeeButton) addFeeButton.hidden = false;
            if (feeLimitInfo) {
                const selectedCount = rows.length;
                const countLabel = selectedCount === 1 ? '1 vehicle is selected' : `${selectedCount} vehicles are selected`;
                const message = `${countLabel}; each vehicle may have up to one plate request (Plate Ending or Special Plate), plus one Balance Plate and one Penalty.`;
                feeLimitInfo.title = message;
                feeLimitInfo.setAttribute('aria-label', `Request limit information: ${message}`);
            }
            if (feeTableHead) feeTableHead.hidden = !hasAdditionalFees;
            if (feeScroll) feeScroll.hidden = !hasAdditionalFees;
            if (additionalFeeTotalCell) additionalFeeTotalCell.hidden = !hasAdditionalFees;
            const applies = isThirdPartyPayeeValue(payee.value);
            const registrationFeeCents = feeList
                ? rows.reduce((sum, row) => {
                    if (row.dataset.modelUnconfigured === '1') return sum;
                    const feeRow = scope.querySelector('[data-registration-fee-row="' + row.dataset.recordId + '"]');
                    if (feeRow && applies) return sum + Math.round(Number(feeRow.dataset.ltoAmount || 0) * 100);
                    const ltoAmount = row.dataset.ltoAmount ? Number(row.dataset.ltoAmount) : Number(row.dataset.registrationAmount || 0);
                    if (applies) return sum + Math.round(ltoAmount * 100);
                    const baseCents = Math.round(Number(row.dataset.registrationAmount || 0) * 100);
                    const presetCents = Math.round(Number(row.dataset.liaisonConvenienceFee || 0) * 100);
                    return sum + baseCents - (convenienceFeeCents === null ? 0 : presetCents);
                }, 0)
                : 0;
            let additionalFeeCents = 0;
            const configuredRegistrationCount = feeList
                ? rows.filter(row => row.dataset.modelUnconfigured !== '1').length
                : rows.length;
            const defaultServiceCents = Math.round(Math.max(0, Number(form.dataset.defaultServiceFee || 0)) * 100);
            const serviceFeeCents = feeList && applies
                ? rows.reduce((sum, row) => {
                    if (row.dataset.modelUnconfigured === '1') return sum;
                    const feeRow = scope.querySelector('[data-registration-fee-row="' + row.dataset.recordId + '"]');
                    if (feeRow && feeRow.dataset.serviceAmount !== undefined) {
                        return sum + Math.round(Math.max(0, Number(feeRow.dataset.serviceAmount) || 0) * 100);
                    }
                    if (row.dataset.serviceAmount !== undefined) {
                        return sum + Math.round(Math.max(0, Number(row.dataset.serviceAmount) || 0) * 100);
                    }
                    return sum + defaultServiceCents;
                }, 0)
                : 0;
            const totalConvenienceCents = (convenienceFeeCents ?? 0) * (feeList ? configuredRegistrationCount : 1);
            let totalCents = totalConvenienceCents + registrationFeeCents + serviceFeeCents;
            const hasPopulatedShortPayment = shortPaymentList ? shortPaymentRows.some(row => !isShortPaymentCardEmpty(row)) : false;
            shortPaymentRows.forEach(row => {
                const unit = row.querySelector('[data-composer-fee-unit]');
                const currentUnitId = unit?.value || row.dataset.recordId || '';
                const usedSlots = usedSlotsForUnit(currentUnitId, row);
                if (unit) {
                    row.dataset.recordId = unit.value;
                    [...(unit.options || [])].forEach(option => {
                        const isSelected = !!option.value && rows.some(selected => selected.dataset.recordId === option.value);
                        const optionFull = !!option.value && option.value !== unit.value && countRowsForUnit(option.value, row) >= 3;
                        option.disabled = (!!option.value && !isSelected) || optionFull;
                    });
                    const unitNotSelected = unit.value && !rows.some(selected => selected.dataset.recordId === unit.value);
                    const unitOverLimit = feeList && unit.value && countRowsForUnit(unit.value, row) >= 3;
                    unit.setCustomValidity(unitNotSelected ? 'Choose a selected vehicle for this fee.'
                        : (unitOverLimit ? 'This vehicle already has all allowed request types.' : ''));
                }
                const type = row.querySelector('[data-composer-short-type]');
                const specificText = row.querySelector('[data-composer-specific-text]');
                const specificTextField = row.querySelector('[data-composer-specific-text-field]');
                const plate = row.querySelector('[data-composer-plate-number]');
                const plateField = row.querySelector('[data-composer-plate-field]');
                const noPlate = row.querySelector('[data-composer-no-plate]');
                const plateRequestType = row.querySelector('[data-composer-plate-request-type]');
                const amount = row.querySelector('[data-composer-short-amount]') || row.querySelector('.sp-amount-input');
                if (shortPaymentList && hasPopulatedShortPayment && isShortPaymentCardEmpty(row)) {
                    const typeSelect = row.querySelector('.sp-item-name-select') || type;
                    const descInput = row.querySelector('.sp-desc-input');
                    if (unit) { unit.required = false; unit.setCustomValidity(''); }
                    if (typeSelect) { typeSelect.required = false; typeSelect.setCustomValidity(''); }
                    if (plateField) plateField.hidden = true;
                    if (plate) { plate.disabled = true; plate.required = false; plate.setCustomValidity(''); }
                    if (specificTextField) specificTextField.hidden = true;
                    if (descInput) { descInput.disabled = true; descInput.required = false; descInput.setCustomValidity(''); }
                    if (amount) { amount.required = false; amount.setCustomValidity(''); }
                    row.dataset.shortPaymentEmpty = 'true';
                    return;
                }
                if (shortPaymentList) {
                    const typeSelect = row.querySelector('.sp-item-name-select') || type;
                    if (unit) unit.required = true;
                    if (typeSelect) typeSelect.required = true;
                    if (amount) amount.required = true;
                    delete row.dataset.shortPaymentEmpty;
                }
                if (plateRequestType) {
                    const selectedType = plateRequestType.value;
                    [...(plateRequestType.options || [])].forEach(opt => {
                        const optSlot = requestSlotForType(opt.value);
                        opt.disabled = !!optSlot && opt.value !== selectedType && usedSlots.has(optSlot);
                    });
                    const selectedSlot = requestSlotForType(selectedType);
                    plateRequestType.setCustomValidity(selectedSlot && usedSlots.has(selectedSlot) ? slotErrorFor(selectedSlot) : '');
                    const regularPlate = selectedType === 'Regular Plate Request';
                    const specialPlate = selectedType === 'Special Plate Request';
                    const freeTextType = selectedType === 'Balance Plate' || selectedType === 'Penalty';
                    const requiresPlate = regularPlate || specialPlate;
                    if (plateField) plateField.hidden = !requiresPlate;
                    if (plate) {
                        plate.required = false;
                        plate.disabled = !requiresPlate;
                        plate.maxLength = regularPlate ? 1 : 255;
                        plate.inputMode = regularPlate ? 'numeric' : 'text';
                        plate.setAttribute('aria-label', 'Details');
                        if (regularPlate) plate.setAttribute('pattern', '[0-9]');
                        else plate.removeAttribute('pattern');
                        plate.placeholder = regularPlate ? '0–9' : 'Enter special plate details';
                        const plateValue = plate.value.trim();
                        const validPlate = !regularPlate || /^[0-9]$/.test(plateValue);
                        plate.setCustomValidity(requiresPlate && plateValue && !validPlate
                            ? 'Enter one plate-ending digit from 0 to 9.' : '');
                    }
                    if (specificTextField) specificTextField.hidden = !freeTextType;
                    if (specificText) {
                        specificText.required = false;
                        specificText.disabled = !freeTextType;
                        specificText.maxLength = 255;
                        specificText.inputMode = 'text';
                        specificText.setAttribute('aria-label', 'Details');
                        specificText.placeholder = selectedType === 'Penalty' ? 'Enter penalty details' : 'Enter balance plate details';
                        specificText.setCustomValidity('');
                    }
                } else if (shortPaymentList) {
                    const typeSelect = row.querySelector('.sp-item-name-select') || row.querySelector('[data-composer-short-type]');
                    const selectedType = typeSelect?.value || '';
                    if (typeSelect) {
                        [...(typeSelect.options || [])].forEach(opt => {
                            const optSlot = requestSlotForType(opt.value);
                            opt.disabled = !!optSlot && opt.value !== selectedType && usedSlots.has(optSlot);
                        });
                        const selectedSlot = requestSlotForType(selectedType);
                        typeSelect.setCustomValidity(!selectedType
                            ? 'Select a request type.'
                            : (selectedSlot && usedSlots.has(selectedSlot) ? slotErrorFor(selectedSlot) : ''));
                    }
                    const regularPlate = selectedType === 'Regular Plate Request';
                    const specialPlate = selectedType === 'Special Plate Request';
                    const requiresPlate = regularPlate || specialPlate;
                    const freeTextType = ['Balance Plate', 'Penalty', 'MVUC Fees', 'Penalty Fees', 'Fees & Penalties'].includes(selectedType);
                    if (plateField) plateField.hidden = !requiresPlate;
                    if (plate) {
                        plate.required = false;
                        plate.disabled = !requiresPlate;
                        plate.maxLength = regularPlate ? 1 : 255;
                        plate.inputMode = regularPlate ? 'numeric' : 'text';
                        plate.setAttribute('aria-label', 'Details');
                        if (regularPlate) plate.setAttribute('pattern', '[0-9]');
                        else plate.removeAttribute('pattern');
                        plate.placeholder = regularPlate ? '0–9' : 'Enter special plate details';
                        const plateValue = plate.value.trim();
                        const validPlate = !regularPlate || /^[0-9]$/.test(plateValue);
                        plate.setCustomValidity(requiresPlate && plateValue && !validPlate
                            ? 'Enter one plate-ending digit from 0 to 9.' : '');
                    }
                    const descInput = row.querySelector('.sp-desc-input');
                    if (specificTextField) specificTextField.hidden = !freeTextType;
                    if (descInput) {
                        descInput.disabled = !freeTextType;
                        descInput.required = false;
                        descInput.placeholder = selectedType === 'Penalty' ? 'Enter penalty details' : 'Enter balance plate details';
                        descInput.setCustomValidity('');
                    }
                } else {
                    const requiresPlate = type?.value === 'Plate Ending';
                    const requiresSpecificText = type?.value === 'Fees & Penalties';
                    if (specificTextField) specificTextField.hidden = !requiresSpecificText;
                    if (specificText) {
                        specificText.disabled = !requiresSpecificText;
                        specificText.required = requiresSpecificText;
                        specificText.setCustomValidity(requiresSpecificText && !specificText.value.trim()
                            ? 'Enter the specific text for this fee or penalty.' : '');
                    }
                    if (plateField) plateField.hidden = !requiresPlate;
                    if (noPlate) noPlate.hidden = requiresPlate;
                    if (plate) {
                        plate.disabled = !requiresPlate;
                        plate.required = requiresPlate;
                        plate.setCustomValidity(requiresPlate && !plate.value.trim() ? 'Enter the vehicle’s actual plate number.' : '');
                    }
                }
                const value = amount.value.trim();
                const validAmount = /^\d+(?:\.\d{1,2})?$/.test(value)
                    && Number(value) > 0 && Number(value) <= 99999999.99;
                amount.setCustomValidity(value && !validAmount ? 'Enter an amount from 0.01 to 99999999.99 with up to two decimal places.' : '');
                if (validAmount) {
                    const amountCents = Math.round(Number(value) * 100);
                    totalCents += amountCents;
                    if (feeList) additionalFeeCents += amountCents;
                }
            });
            if (shortPaymentTotal) shortPaymentTotal.textContent = `₱${(totalCents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            if (registrationFeeTotal) registrationFeeTotal.textContent = `₱${((registrationFeeCents + serviceFeeCents + totalConvenienceCents) / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            if (additionalFeeTotal) additionalFeeTotal.textContent = `₱${(additionalFeeCents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        }
        form.addEventListener('submit', event => {
            if (refreshSelection()) {
                globalThis.window?.GLSViewSnap?.remember?.('#rfpLivePreview', { matchAnyPath: true, block: 'start' });
                return;
            }
            event.preventDefault();
            if (rows.length) form.reportValidity();
            else scope.querySelector('[data-cancel-request-composer]')?.focus({ preventScroll: true });
        });

        const seriesManualFlag = form.querySelector('[data-series-manual-flag]');
        function refreshSeriesButton() {
            resetSeries.hidden = !manuallyEdited || !suggestedSeries;
            if (seriesManualFlag) seriesManualFlag.value = manuallyEdited ? '1' : '0';
        }
        function applySuggestedSeries() {
            series.value = suggestedSeries;
            manuallyEdited = false;
            if (hint) hint.textContent = '';
            refreshSeriesButton();
            refreshSelection();
        }
        series.addEventListener('input', () => {
            manuallyEdited = series.value.trim().toUpperCase() !== suggestedSeries;
            refreshSeriesButton();
        });
        refreshSeriesButton();

        let spDraftSaveTimer = null;
        function scheduleShortPaymentDraftSave() {
            if (isRegistration) return;
            const updateUrl = form.dataset.shortPaymentDraftUpdateUrl;
            const tokenInput = form.querySelector('[data-short-payment-draft-input]');
            if (!updateUrl || !tokenInput?.value) return;
            clearTimeout(spDraftSaveTimer);
            spDraftSaveTimer = window.setTimeout(() => {
                const csrf = form.querySelector('input[name="_token"]')?.value
                    || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const formData = new FormData(form);
                formData.set('_method', 'PATCH');
                fetch(updateUrl, {
                    method: 'POST',
                    body: formData,
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    keepalive: true,
                }).catch(() => {});
            }, 450);
        }
        if (!isRegistration) {
            form.addEventListener('input', scheduleShortPaymentDraftSave);
            form.addEventListener('change', scheduleShortPaymentDraftSave);
        }
        series.addEventListener('blur', () => {
            series.value = series.value.trim().toUpperCase();
            refreshSelection();
        });
        resetSeries.addEventListener('click', applySuggestedSeries);
        date.addEventListener('change', async () => {
            seriesRequest?.abort();
            seriesRequest = null;
            seriesPending = false;
            if (!date.value || !date.validity.valid) {
                refreshSelection();
                return;
            }
            const request = new AbortController();
            seriesRequest = request;
            seriesPending = true;
            refreshSelection();
            const url = new URL(form.dataset.seriesUrl, window.location.href);
            url.searchParams.set('brand', form.dataset.brand);
            url.searchParams.set('from_region', form.dataset.area);
            url.searchParams.set('requested_date', date.value);
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: request.signal });
                if (!response.ok) throw new Error('Series lookup failed.');
                const data = await response.json();
                if (request.signal.aborted) return;
                if (!data.request_series_code) throw new Error('No series suggestion.');
                suggestedSeries = String(data.request_series_code).toUpperCase();
                if (manuallyEdited) {
                    if (hint) hint.textContent = `Your code is kept as entered. Suggested: ${suggestedSeries}.`;
                    refreshSeriesButton();
                } else {
                    applySuggestedSeries();
                }
            } catch (error) {
                if (error.name !== 'AbortError' && hint) hint.textContent = 'Series suggestion is unavailable. Check the code before previewing.';
            } finally {
                if (seriesRequest === request) {
                    seriesPending = false;
                    refreshSelection();
                }
            }
        });
        if (!date.value) {
            const deviceDate = new Date();
            date.value = `${deviceDate.getFullYear()}-${String(deviceDate.getMonth() + 1).padStart(2, '0')}-${String(deviceDate.getDate()).padStart(2, '0')}`;
            date.dispatchEvent(new Event('change', { bubbles: true }));
        }
        function refreshPayee(event) {
            const userChanged = event?.type === 'change';
            if (isRegistration && convenienceFeeInput
                && lastPayeeWasThirdParty !== isThirdPartyPayeeValue(payee.value)) {
                convenienceFeeInput.value = '';
                convenienceFeeInput.dataset.followsLiaisonPreset = 'true';
                registrationConvenienceIsPreset = false;
            }
            refreshRegistrationPresets(userChanged);
            const isOther = payee.value === 'Others';
            otherPayee.hidden = !isOther;
            otherPayeeInput.required = isOther;
            otherPayeeInput.disabled = !isOther;
            refreshSelection();
        }
        function refreshPayeeOptions() {
            const payeesByDepartment = JSON.parse(form.dataset.payeesByDepartment || '{}');
            const options = payeesByDepartment[fromDepartment.value] || [];
            const selectedPayee = payee.value;
            payee.replaceChildren(new Option('Choose payee', ''));
            options.forEach(name => payee.add(new Option(name, name)));
            payee.value = options.includes(selectedPayee) ? selectedPayee : '';
        }
        fromDepartment?.addEventListener('change', () => {
            refreshPayeeOptions();
            refreshPayee();
        });
        payee.addEventListener('change', refreshPayee);
        if (fromDepartment) refreshPayeeOptions();
        refreshPayee();
        refreshSeriesButton();
        refreshSelection();

        const dispose = () => seriesRequest?.abort();
        dispose.removeUnit = removeUnit;
        return dispose;
    }

    const card = document.querySelector('.unified-table-card--vehicles');
    const table = card?.querySelector('#unifiedProcessingTable');
    const status = document.querySelector('[data-request-composer-status]');
    if (!card || !table || !status) {
        document.querySelectorAll('[data-request-composer]').forEach(form => initializeComposer(form));
        return;
    }
    const scroller = table.closest('.table-responsive');
    const tableBody = [...(table.children || [])].find(child => child.matches?.('tbody')) || table.querySelector('tbody');
    const mainThead = [...(table.children || [])].find(child => child.matches?.('thead')) || null;
    const vehicleRfpProceed = card.querySelector('[data-vehicle-rfp-proceed]');
    const boxes = [...table.querySelectorAll('[data-unit-select]')];
    const master = document.querySelector('[data-select-all-units]');
    const rfpGroupingToggle = document.querySelector('[data-toggle-rfp-grouping]');
    const cancellationModal = document.querySelector('#emptyRequestModal');
    const cancellationTrigger = document.querySelector('[data-open-empty-request-modal]');
    const keepRequest = cancellationModal?.querySelector('[data-keep-empty-request]');
    const signature = ids => [...ids].sort().join(',');
    const groupFor = box => JSON.stringify(['brand', 'area', 'composeType']
        .map(key => (box.dataset[key] || '').trim().replace(/\s+/g, ' ').toUpperCase()));
    const typeFor = box => (box.dataset.composeType || '').trim().toLowerCase();
    const isRfpGroupingActive = () => rfpGroupingToggle?.getAttribute?.('aria-pressed') === 'true';
    let composerRequest;
    let active;
    let syncingSelection = false;
    let pendingCancellation;
    let pendingSwitch = false;
    let savedUnitOrder = null;
    let otherGroupRow = null;
    let otherGroupCollapsed = false;
    let stickyHeaderHost = null;
    let stickyHeaderShell = null;
    let stickyHeaderClip = null;
    let stickyHeaderTrack = null;
    let stickyHeaderRow = null;
    let stickyColumnsSignature = '';
    let stickySyncFrame = null;
    let stickyCleanup = null;

    function getUnitRowsInBody() {
        if (!tableBody) return [];
        return [...tableBody.children].filter(row => row.matches?.('[data-row-kind="unit"]'));
    }

    function captureOriginalRowOrder() {
        if (savedUnitOrder !== null || !tableBody || isRfpGroupingActive()) return;
        savedUnitOrder = getUnitRowsInBody();
    }

    function removeOtherGroupRow() {
        if (otherGroupRow) {
            otherGroupRow.remove();
            otherGroupRow = null;
        }
    }

    function applyOtherRowsVisibility(rows) {
        rows.forEach(row => {
            row.classList.add('unified-composer-other-row');
            row.hidden = otherGroupCollapsed;
        });
    }

    function updateOtherGroupHeaderUi(otherRows) {
        if (!otherGroupRow) return;
        const toggleBtn = otherGroupRow.querySelector('[data-composer-other-toggle]');
        if (toggleBtn) {
            toggleBtn.setAttribute('aria-expanded', otherGroupCollapsed ? 'false' : 'true');
            toggleBtn.classList.toggle('is-collapsed', otherGroupCollapsed);
        }
        const countEl = otherGroupRow.querySelector('[data-composer-other-count]');
        if (countEl) {
            const strong = countEl.querySelector('strong');
            const suffix = countEl.querySelector('[data-composer-other-count-label]');
            if (strong) strong.textContent = String(otherRows.length);
            if (suffix) suffix.textContent = otherRows.length === 1 ? ' vehicle' : ' vehicles';
        }
        applyOtherRowsVisibility(otherRows);
    }

    function getOtherRows() {
        if (!active || !savedUnitOrder) return [];
        const selectedSet = new Set(active.ids.map(String));
        return savedUnitOrder.filter(row => !selectedSet.has(String(row.dataset.recordId)));
    }

    function createOtherGroupRow(colSpan, count) {
        const tr = document.createElement('tr');
        tr.className = 'unified-composer-other-group-row';
        tr.setAttribute('data-composer-other-group', '');
        tr.setAttribute('data-export-content-ignore', 'true');

        const td = document.createElement('td');
        td.colSpan = colSpan;

        const sticky = document.createElement('div');
        sticky.className = 'unified-composer-other-group-sticky';

        const headerCell = document.createElement('div');
        headerCell.className = 'unified-group-header-cell unified-composer-other-group-cell';

        const left = document.createElement('div');
        left.className = 'unified-group-header-left';

        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'unified-group-collapse-btn';
        toggleBtn.setAttribute('data-composer-other-toggle', '');
        toggleBtn.setAttribute('aria-expanded', otherGroupCollapsed ? 'false' : 'true');
        toggleBtn.title = 'Collapse / expand other available vehicles';
        toggleBtn.setAttribute('aria-label', 'Collapse or expand other available vehicles');
        if (otherGroupCollapsed) toggleBtn.classList.add('is-collapsed');
        toggleBtn.innerHTML = '<svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

        const badge = document.createElement('span');
        badge.className = 'unified-group-badge-pill unified-composer-other-badge';
        badge.textContent = 'OTHER AVAILABLE';

        const label = document.createElement('span');
        label.className = 'unified-group-label';
        label.textContent = 'Other requests available';

        left.append(toggleBtn, badge, label);

        const right = document.createElement('div');
        right.className = 'unified-group-header-right';

        const countPill = document.createElement('span');
        countPill.className = 'unified-group-count-pill unified-composer-other-count';
        countPill.setAttribute('data-composer-other-count', '');
        const countStrong = document.createElement('strong');
        countStrong.textContent = String(count);
        const countLabel = document.createElement('span');
        countLabel.setAttribute('data-composer-other-count-label', '');
        countLabel.textContent = count === 1 ? ' vehicle' : ' vehicles';
        countPill.append(countStrong, countLabel);
        right.append(countPill);

        headerCell.append(left, right);
        sticky.append(headerCell);
        td.append(sticky);
        tr.append(td);

        const toggleCollapse = () => {
            otherGroupCollapsed = !otherGroupCollapsed;
            updateOtherGroupHeaderUi(getOtherRows());
            scheduleStickyHeaderSync();
        };

        toggleBtn.addEventListener('click', event => {
            event.stopPropagation();
            toggleCollapse();
        });
        tr.addEventListener('click', event => {
            if (event.target?.closest?.('a, button')) return;
            toggleCollapse();
        });

        return tr;
    }

    function layoutComposerRows() {
        if (!active || !tableBody || isRfpGroupingActive()) return;
        captureOriginalRowOrder();
        if (!savedUnitOrder?.length) return;

        const selectedSet = new Set(active.ids.map(String));
        const selectedRows = [];
        const otherRows = [];
        savedUnitOrder.forEach(row => {
            if (selectedSet.has(String(row.dataset.recordId))) selectedRows.push(row);
            else otherRows.push(row);
        });

        selectedRows.forEach(row => {
            row.classList.remove('unified-composer-other-row');
            row.hidden = false;
            tableBody.append(row);
        });

        const anchorRow = selectedRows[selectedRows.length - 1] || null;
        if (anchorRow) {
            active.row.dataset.anchorId = anchorRow.dataset.recordId || '';
            if (active.feesRow) active.feesRow.dataset.anchorId = anchorRow.dataset.recordId || '';
        }

        tableBody.append(active.row);
        if (active.feesRow) tableBody.append(active.feesRow);

        if (otherRows.length > 0) {
            const composerCell = (active.row.cells || active.row.children)?.[0];
            const colSpan = composerCell?.colSpan || (anchorRow?.cells || anchorRow?.children)?.length || (otherRows[0]?.cells || otherRows[0]?.children)?.length || 2;
            if (!otherGroupRow) {
                otherGroupRow = createOtherGroupRow(colSpan, otherRows.length);
            } else if ((otherGroupRow.cells || otherGroupRow.children)?.[0]) {
                (otherGroupRow.cells || otherGroupRow.children)[0].colSpan = colSpan;
            }
            tableBody.append(otherGroupRow);
            otherRows.forEach(row => tableBody.append(row));
            updateOtherGroupHeaderUi(otherRows);
        } else {
            removeOtherGroupRow();
        }
    }

    function restoreOriginalRowOrder() {
        removeOtherGroupRow();
        otherGroupCollapsed = false;
        if (savedUnitOrder && tableBody && !isRfpGroupingActive()) {
            savedUnitOrder.forEach(row => {
                row.classList.remove('unified-composer-other-row');
                row.hidden = false;
                tableBody.append(row);
            });
        }
        savedUnitOrder = null;
    }

    function ensureStickyHeader() {
        if (stickyHeaderHost || !scroller) return stickyHeaderHost;
        const host = document.createElement('div');
        host.className = 'unified-composer-sticky-header';
        host.setAttribute('data-composer-sticky-header', '');
        host.setAttribute('data-export-content-ignore', 'true');
        host.hidden = true;

        const shell = document.createElement('div');
        shell.className = 'unified-composer-sticky-shell';
        shell.setAttribute('data-composer-sticky-shell', '');

        const clip = document.createElement('div');
        clip.className = 'unified-composer-sticky-clip';
        clip.setAttribute('data-composer-sticky-clip', '');

        const track = document.createElement('div');
        track.className = 'unified-composer-sticky-track';
        track.setAttribute('data-composer-sticky-track', '');

        const row = document.createElement('div');
        row.className = 'unified-composer-sticky-row';
        row.setAttribute('data-composer-sticky-row', '');
        row.setAttribute('role', 'presentation');

        track.append(row);
        clip.append(track);
        shell.append(clip);
        host.append(shell);

        if (typeof scroller.insertBefore === 'function' && table.parentNode === scroller) {
            scroller.insertBefore(host, table);
        } else if (typeof scroller.prepend === 'function') {
            scroller.prepend(host);
        } else {
            scroller.append(host);
        }

        host.addEventListener('wheel', event => {
            if (!event.deltaX || !active) return;
            const composerTable = getActiveComposerTable();
            const composerScroller = composerTable?.closest?.('.table-responsive');
            if (composerScroller) composerScroller.scrollLeft += event.deltaX;
        }, { passive: true });

        stickyHeaderHost = host;
        stickyHeaderShell = shell;
        stickyHeaderClip = clip;
        stickyHeaderTrack = track;
        stickyHeaderRow = row;
        return host;
    }

    function getActiveComposerTable() {
        if (!active?.row) return null;
        return active.row.querySelector('#composerRequestTable') || active.row.querySelector('.unified-request-table');
    }

    function syncStickyHeaderHorizontalScroll() {
        if (!stickyHeaderTrack || !active) return;
        const composerTable = getActiveComposerTable();
        const composerScroller = composerTable?.closest?.('.table-responsive');
        const offsetX = composerScroller ? Number(composerScroller.scrollLeft || 0) : 0;
        stickyHeaderTrack.style.transform = `translateX(${-offsetX}px)`;
    }

    function syncStickyHeaderColumns() {
        const composerTable = getActiveComposerTable();
        const composerThead = composerTable?.querySelector('thead');
        const sourceRow = composerThead?.querySelector('tr');
        if (!composerTable || !sourceRow) return false;

        ensureStickyHeader();
        if (!stickyHeaderHost || !stickyHeaderRow) return false;

        const sourceHeaders = [...(sourceRow.children || [])].filter(cell => cell.matches?.('th'));
        if (!sourceHeaders.length) return false;

        const scrollerRect = typeof scroller.getBoundingClientRect === 'function' ? scroller.getBoundingClientRect() : null;
        const composerScroller = composerTable.closest?.('.table-responsive');
        const clipRect = typeof composerScroller?.getBoundingClientRect === 'function'
            ? composerScroller.getBoundingClientRect()
            : (typeof composerTable.getBoundingClientRect === 'function' ? composerTable.getBoundingClientRect() : null);
        const tableRect = typeof composerTable.getBoundingClientRect === 'function' ? composerTable.getBoundingClientRect() : null;
        const leftInset = scrollerRect && clipRect ? Math.max(0, Math.round(clipRect.left - scrollerRect.left)) : 0;
        const clipWidth = clipRect ? Math.max(0, Math.round(clipRect.width)) : 0;

        if (stickyHeaderClip && scrollerRect && clipRect) {
            stickyHeaderClip.style.marginLeft = `${leftInset}px`;
            stickyHeaderClip.style.width = `${clipWidth}px`;
        }

        const isResizable = Boolean(composerTable.classList?.contains?.('is-resizable'));
        const headerDescriptors = sourceHeaders.map(sourceTh => {
            const rectWidth = typeof sourceTh.getBoundingClientRect === 'function' ? sourceTh.getBoundingClientRect().width : 0;
            const sourceLabel = sourceTh.querySelector('label');
            const targetId = sourceLabel?.getAttribute?.('for') || sourceLabel?.htmlFor || '';
            const labelText = (sourceLabel?.textContent || sourceTh.textContent || '').replace(/\s+/g, ' ').trim();
            const hasRequired = Boolean(sourceLabel?.querySelector?.('span') || labelText.endsWith('*'));
            const cleanText = hasRequired ? labelText.replace(/\s*\*$/, '') : labelText;
            return {
                key: sourceTh.dataset?.columnKey || '',
                width: Math.round(rectWidth * 100) / 100,
                targetId,
                cleanText,
                hasRequired,
            };
        });
        const finalWidth = Math.round((tableRect?.width || headerDescriptors.reduce((sum, item) => sum + item.width, 0)) * 100) / 100;
        const nextSignature = JSON.stringify({ isResizable, finalWidth, headers: headerDescriptors });

        if (nextSignature !== stickyColumnsSignature) {
            stickyColumnsSignature = nextSignature;
            stickyHeaderRow.classList?.toggle?.('is-resizable', isResizable);

            const cellNodes = headerDescriptors.map(item => {
                const mirrorCell = document.createElement('div');
                mirrorCell.className = 'unified-composer-sticky-cell';
                if (item.key) mirrorCell.setAttribute('data-column-key', item.key);
                if (item.width > 0) {
                    mirrorCell.style.width = `${item.width}px`;
                    mirrorCell.style.flexBasis = `${item.width}px`;
                }

                const labelWrap = document.createElement('div');
                labelWrap.className = 'lto-table-header-label';

                const focusBtn = document.createElement('button');
                focusBtn.type = 'button';
                focusBtn.className = 'unified-composer-sticky-label';
                if (item.targetId) focusBtn.setAttribute('data-focus-target', item.targetId);
                focusBtn.textContent = item.cleanText;
                if (item.hasRequired) {
                    const req = document.createElement('span');
                    req.setAttribute('aria-hidden', 'true');
                    req.textContent = ' *';
                    focusBtn.append(req);
                }
                focusBtn.addEventListener('click', () => {
                    if (!item.targetId || !active?.row) return;
                    const target = active.row.querySelector(`#${item.targetId}`);
                    if (!target) return;
                    target.focus?.({ preventScroll: true });
                    if (typeof target.getBoundingClientRect === 'function' && typeof scroller.getBoundingClientRect === 'function') {
                        const targetRect = target.getBoundingClientRect();
                        const sRect = scroller.getBoundingClientRect();
                        const headerH = typeof stickyHeaderShell?.getBoundingClientRect === 'function'
                            ? stickyHeaderShell.getBoundingClientRect().height : 44;
                        if (targetRect.top < sRect.top + headerH + 8) {
                            scroller.scrollTop += targetRect.top - (sRect.top + headerH + 12);
                        }
                    }
                });

                labelWrap.append(focusBtn);
                mirrorCell.append(labelWrap);
                return mirrorCell;
            });

            if (typeof stickyHeaderRow.replaceChildren === 'function') {
                stickyHeaderRow.replaceChildren(...cellNodes);
            } else {
                [...stickyHeaderRow.children].forEach(node => node.remove());
                stickyHeaderRow.append(...cellNodes);
            }

            if (finalWidth > 0) stickyHeaderRow.style.width = `${finalWidth}px`;
        }

        syncStickyHeaderHorizontalScroll();
        return true;
    }

    function resetStickyHeader(clearObservers = false) {
        if (clearObservers) {
            stickyCleanup?.();
            stickyCleanup = null;
            stickyColumnsSignature = '';
        }
        if (stickySyncFrame !== null && typeof window.cancelAnimationFrame === 'function') {
            window.cancelAnimationFrame(stickySyncFrame);
            stickySyncFrame = null;
        }
        table.classList?.remove?.('has-composer-scroll-header', 'is-main-thead-parked');
        if (typeof table.style?.removeProperty === 'function') {
            table.style.removeProperty('--main-thead-offset');
        } else if (table.style) {
            delete table.style['--main-thead-offset'];
        }
        const composerTable = getActiveComposerTable();
        composerTable?.classList?.remove?.('is-header-docked');
        if (stickyHeaderHost) {
            stickyHeaderHost.hidden = true;
            if (stickyHeaderHost.dataset) delete stickyHeaderHost.dataset.active;
        }
        if (stickyHeaderShell) {
            if (typeof stickyHeaderShell.style?.removeProperty === 'function') {
                stickyHeaderShell.style.removeProperty('--composer-sticky-offset');
            } else if (stickyHeaderShell.style) {
                delete stickyHeaderShell.style['--composer-sticky-offset'];
            }
        }
    }

    function updateStickyHeaderPosition() {
        stickySyncFrame = null;
        if (!active || !active.row || active.row.hidden || !scroller || !mainThead) {
            resetStickyHeader(false);
            return;
        }
        const composerTable = getActiveComposerTable();
        const composerThead = composerTable?.querySelector('thead');
        if (!composerTable || !composerThead
            || typeof scroller.getBoundingClientRect !== 'function'
            || typeof mainThead.getBoundingClientRect !== 'function'
            || typeof active.row.getBoundingClientRect !== 'function'
            || typeof composerThead.getBoundingClientRect !== 'function') {
            resetStickyHeader(false);
            return;
        }

        const scrollerRect = scroller.getBoundingClientRect();
        const mainHeadHeight = mainThead.getBoundingClientRect().height || 0;
        const composerRowRect = active.row.getBoundingClientRect();
        const composerRowTop = composerRowRect.top;
        const composerRowBottom = composerRowRect.bottom;
        const composerHeadRect = composerThead.getBoundingClientRect();
        const composerHeadHeight = composerHeadRect.height || mainHeadHeight || 42;
        const tailRow = (active.feesRow && !active.feesRow.hidden && typeof active.feesRow.getBoundingClientRect === 'function')
            ? active.feesRow : active.row;
        const composerBottom = tailRow.getBoundingClientRect().bottom;

        // Smoothly slide the vehicle table's thead up as the composer section reaches the top,
        // and slide it back to top: 0 when scrolling above the composer or down into other vehicles.
        const inComposerZone = composerRowTop < scrollerRect.top + mainHeadHeight && composerBottom > scrollerRect.top + 1;
        if (inComposerZone && mainHeadHeight > 0) {
            table.classList.add('has-composer-scroll-header');
            if (composerRowTop > scrollerRect.top) {
                const offset = composerRowTop - (scrollerRect.top + mainHeadHeight);
                table.style.setProperty('--main-thead-offset', `${offset}px`);
                table.classList.remove('is-main-thead-parked');
            } else {
                table.style.setProperty('--main-thead-offset', `${-mainHeadHeight}px`);
                table.classList.add('is-main-thead-parked');
            }
        } else {
            table.classList.remove('has-composer-scroll-header', 'is-main-thead-parked');
            if (typeof table.style?.removeProperty === 'function') {
                table.style.removeProperty('--main-thead-offset');
            } else {
                delete table.style['--main-thead-offset'];
            }
        }

        // Dock the 7-column RFP Registration / Short Payment header at the top once it reaches scroller's top.
        const composerPanel = composerTable.closest('[data-request-composer]');
        const shouldDock = !composerPanel?.scrollTop && composerHeadRect.top <= scrollerRect.top + 1 && composerRowBottom > scrollerRect.top + 1;
        if (shouldDock && syncStickyHeaderColumns()) {
            const stickyOffset = Math.min(0, composerRowBottom - (scrollerRect.top + composerHeadHeight));
            stickyHeaderHost.hidden = false;
            stickyHeaderHost.dataset.active = 'true';
            stickyHeaderShell.style.setProperty('--composer-sticky-offset', `${stickyOffset}px`);
            composerTable.classList.add('is-header-docked');
        } else {
            composerTable.classList.remove('is-header-docked');
            if (stickyHeaderHost) {
                stickyHeaderHost.hidden = true;
                delete stickyHeaderHost.dataset.active;
            }
            if (stickyHeaderShell) {
                if (typeof stickyHeaderShell.style?.removeProperty === 'function') {
                    stickyHeaderShell.style.removeProperty('--composer-sticky-offset');
                } else {
                    delete stickyHeaderShell.style['--composer-sticky-offset'];
                }
            }
        }
    }

    function scheduleStickyHeaderSync() {
        if (typeof window.requestAnimationFrame !== 'function') {
            updateStickyHeaderPosition();
            return;
        }
        if (stickySyncFrame !== null) return;
        let ran = false;
        const frameId = window.requestAnimationFrame(() => {
            ran = true;
            stickySyncFrame = null;
            updateStickyHeaderPosition();
        });
        if (!ran) stickySyncFrame = frameId;
    }

    function bindStickyHeaderObservers() {
        stickyCleanup?.();
        stickyCleanup = null;
        const composerTable = getActiveComposerTable();
        if (!composerTable || !scroller) return;

        const composerScroller = composerTable.closest?.('.table-responsive');
        const composerPanel = composerTable.closest('[data-request-composer]');
        const onScrollerScroll = () => scheduleStickyHeaderSync();
        const onComposerScroll = () => syncStickyHeaderHorizontalScroll();
        const onResize = () => scheduleStickyHeaderSync();

        scroller.addEventListener?.('scroll', onScrollerScroll, { passive: true });
        composerPanel?.addEventListener('scroll', onScrollerScroll, { passive: true });
        composerScroller?.addEventListener?.('scroll', onComposerScroll, { passive: true });
        window.addEventListener?.('resize', onResize, { passive: true });

        let resizeObserver = null;
        if (typeof window.ResizeObserver === 'function') {
            resizeObserver = new window.ResizeObserver(() => scheduleStickyHeaderSync());
            resizeObserver.observe(scroller);
            resizeObserver.observe(composerTable);
            if (composerScroller) resizeObserver.observe(composerScroller);
            if (active?.row) resizeObserver.observe(active.row);
            if (active?.feesRow) resizeObserver.observe(active.feesRow);
        }

        let mutationObserver = null;
        if (typeof window.MutationObserver === 'function') {
            mutationObserver = new window.MutationObserver(() => scheduleStickyHeaderSync());
            const composerThead = composerTable.querySelector('thead');
            if (composerThead) mutationObserver.observe(composerThead, { childList: true, subtree: true, attributes: true });
            const composerColgroup = composerTable.querySelector('colgroup');
            if (composerColgroup) mutationObserver.observe(composerColgroup, { childList: true, subtree: true, attributes: true });
        }

        stickyCleanup = () => {
            scroller.removeEventListener?.('scroll', onScrollerScroll);
            composerPanel?.removeEventListener('scroll', onScrollerScroll);
            composerScroller?.removeEventListener?.('scroll', onComposerScroll);
            window.removeEventListener?.('resize', onResize);
            resizeObserver?.disconnect();
            mutationObserver?.disconnect();
        };

        updateStickyHeaderPosition();
    }

    async function confirmTypeSwitch(unitBox) {
        const previousSelection = boxes.filter(box => box.checked);
        const activeType = active?.row?.querySelector('[data-request-composer]')?.dataset?.composeType;
        const hasTypeMismatch = (activeType && activeType !== typeFor(unitBox))
            || previousSelection.some(box => typeFor(box) !== typeFor(unitBox));
        if (!hasTypeMismatch) return true;
        const count = previousSelection.length || active?.ids?.length || 1;
        const nextType = typeFor(unitBox) === 'short_payment'
            ? 'For RFP Short Payment' : 'For RFP Registration';
        const detailsWarning = active ? ' Any entered details in the current request will be cleared.' : '';
        pendingSwitch = true;
        try {
            return await window.GLSDialog.confirm(
                `Selected vehicles must have the same status and request type. Disregard the ${count} selected vehicle${count === 1 ? '' : 's'} and switch to ${nextType}?${detailsWarning}`,
                { title: 'Switch RFP request type?', confirmText: 'Disregard & switch', cancelText: 'Cancel' }
            );
        } finally {
            pendingSwitch = false;
        }
    }

    boxes.forEach(box => box.addEventListener('gls:request-type-switch', async event => {
        event.preventDefault();
        if (pendingCancellation || pendingSwitch) return;
        if (!await confirmTypeSwitch(box)) return;
        if (active || composerRequest) closeComposer();
        boxes.forEach(other => { other.checked = other === box; });
        refreshCheckboxes();
        box.focus({ preventScroll: true });
    }));

    function captureComposerState(form) {
        const scope = composerScope(form);
        const values = new Map();
        scope.querySelectorAll('input[name], select[name], textarea[name]').forEach(field => {
            if (['_token', 'record_ids[]', 'source_rfp_id'].includes(field.name)) return;
            values.set(field.name, field.value);
        });
        return {
            values,
            followsLiaisonPreset: scope.querySelector('#composerConvenienceFee')?.dataset.followsLiaisonPreset,
            additionalFees: scope.querySelector('[data-composer-fee-list]')?.innerHTML ?? null,
            shortPaymentsHtml: scope.querySelector('#shortPaymentItemsList')?.innerHTML ?? null,
        };
    }

    function restoreComposerState(form, state) {
        if (!state) return;
        const scope = composerScope(form);
        const feeList = scope.querySelector('[data-composer-fee-list]');
        if (feeList && state.additionalFees !== null) feeList.innerHTML = state.additionalFees;
        const shortPaymentList = scope.querySelector('#shortPaymentItemsList');
        if (shortPaymentList && state.shortPaymentsHtml !== null) shortPaymentList.innerHTML = state.shortPaymentsHtml;
        scope.querySelectorAll('input[name], select[name], textarea[name]').forEach(field => {
            if (state.values.has(field.name)) field.value = state.values.get(field.name);
        });
        const convenienceFeeInput = scope.querySelector('#composerConvenienceFee');
        if (convenienceFeeInput && state.followsLiaisonPreset !== undefined) {
            convenienceFeeInput.dataset.followsLiaisonPreset = state.followsLiaisonPreset;
        }
    }

    function refreshCheckboxes() {
        syncingSelection = true;
        try {
            boxes.find(box => !box.disabled)?.dispatchEvent(new Event('change', { bubbles: true }));
        } finally {
            syncingSelection = false;
        }
    }

    function confirmCancellation(ids, returnFocus) {
        if (pendingCancellation) return;
        if (!cancellationModal || !cancellationTrigger) {
            boxes.forEach(box => { if (ids.includes(box.value)) box.checked = true; });
            refreshCheckboxes();
            return;
        }
        pendingCancellation = { composer: active, ids, returnFocus };
        const type = active.row.querySelector('[data-request-composer]').dataset.composeType === 'short_payment'
            ? 'RFP Short Payment' : 'RFP Registration';
        cancellationModal.querySelector('[data-empty-request-message]').textContent =
            `No vehicles will remain selected. The ${type} will be cancelled. Continue?`;
        cancellationTrigger.click();
    }

    cancellationModal?.addEventListener('gls:dialog-closed', () => {
        if (!pendingCancellation) return;
        const pending = pendingCancellation;
        pendingCancellation = null;
        if (active !== pending.composer) return;
        boxes.forEach(box => { if (pending.ids.includes(box.value)) box.checked = true; });
        refreshCheckboxes();
        pending.returnFocus?.focus({ preventScroll: true });
    });
    cancellationModal?.querySelector('[data-confirm-empty-request]')?.addEventListener('click', () => {
        const pending = pendingCancellation;
        pendingCancellation = null;
        keepRequest.click();
        if (!pending || active !== pending.composer) return;
        boxes.forEach(box => { if (pending.ids.includes(box.value)) box.checked = false; });
        refreshCheckboxes();
        closeComposer();
    });

    function reconcileUncheckedUnits(control) {
        if (syncingSelection || pendingCancellation || pendingSwitch) return;
        if (control.checked && active) {
            if (control !== master && groupFor(control) !== active.group) {
                control.checked = false;
                status.textContent = 'Choose vehicles with the same brand, area and request type for this RFP.';
                status.setAttribute('data-error', '');
                status.hidden = false;
                refreshCheckboxes();
                return;
            }
            const selectedIds = boxes.filter(box => box.checked && !box.disabled && groupFor(box) === active.group).map(box => box.value);
            if (signature(active.ids) !== signature(selectedIds)) {
                openComposer({ preservedState: captureComposerState(active.row.querySelector('[data-request-composer]')) });
            }
            return;
        }
        composerRequest?.abort();
        card.removeAttribute('aria-busy');
        status.hidden = true;
        if (!active) return;
        const removed = active.ids.filter(id => boxes.find(box => box.value === id)?.checked === false);
        if (!removed.length) return;
        if (removed.length === active.ids.length) {
            confirmCancellation(removed, control);
            return;
        }
        removed.forEach(id => active.dispose.removeUnit(id));
    }
    boxes.forEach(box => box.addEventListener('change', () => reconcileUncheckedUnits(box)));
    master?.addEventListener('change', () => reconcileUncheckedUnits(master));
    document.addEventListener('gls:unit-selection-changed', event => {
        const control = event.detail?.control;
        if (control) reconcileUncheckedUnits(control);
    });

    function sizeComposer() {
        card.style.setProperty('--vehicle-table-viewport', `${scroller.clientWidth}px`);
        card.style.setProperty('--vehicle-table-viewport-height', scroller.clientHeight > 0 ? `${scroller.clientHeight}px` : '');
        scheduleStickyHeaderSync();
    }
    sizeComposer();
    if (window.ResizeObserver) new window.ResizeObserver(() => window.requestAnimationFrame(sizeComposer)).observe(scroller);
    else window.addEventListener('resize', sizeComposer);

    function syncSelection(form) {
        const ids = [...form.querySelectorAll('input[name="record_ids[]"]')].map(input => input.value);
        boxes.forEach(box => { box.checked = ids.includes(box.value); });
        refreshCheckboxes();
        return ids;
    }

    function snapComposer() {
        if (!active?.row || active.row.hidden) return;
        scheduleStickyHeaderSync();
    }

    function showComposer() {
        active.row.hidden = false;
        if (active.feesRow) active.feesRow.hidden = false;
        vehicleRfpProceed?.setAttribute('aria-expanded', 'true');
        vehicleRfpProceed?.setAttribute('aria-controls', active.feesRow ? 'unitRequestComposer unitRequestComposerFees' : 'unitRequestComposer');
    }

    function closeComposer(event) {
        event?.preventDefault();
        composerRequest?.abort();
        card.removeAttribute('aria-busy');
        status.hidden = true;
        if (!active) return;
        const anchorBox = boxes.find(box => box.value === active.row.dataset.anchorId);
        resetStickyHeader(true);
        active.dispose?.();
        active.row.remove();
        active.feesRow?.remove();
        vehicleRfpProceed?.setAttribute('aria-expanded', 'false');
        vehicleRfpProceed?.setAttribute('aria-controls', 'unitRequestComposer');
        active = null;
        restoreOriginalRowOrder();
        window.LTOTables?.refresh();
        const returnFocus = vehicleRfpProceed && !vehicleRfpProceed.disabled ? vehicleRfpProceed : anchorBox;
        returnFocus?.focus({ preventScroll: true });
    }

    function attachInlineFees(row, form) {
        const section = form.querySelector('[data-composer-inline-fees]');
        if (!section) return null;
        form.id = 'unitRequestComposerForm';
        const feesRow = document.createElement('tr');
        feesRow.id = 'unitRequestComposerFees';
        feesRow.className = 'unified-row-composer-fees';
        feesRow.setAttribute('data-request-composer-fees', '');
        feesRow.setAttribute('data-export-content-ignore', '');
        feesRow.dataset.anchorId = row.dataset.anchorId;
        const cell = document.createElement('td');
        cell.colSpan = (row.cells || row.children)[0].colSpan;
        const content = document.createElement('div');
        content.className = 'unified-row-composer-content';
        const footer = form.querySelector('.unified-composer-footer');
        content.append(section);
        if (footer) content.append(footer);
        content.querySelectorAll('input, select, textarea, button').forEach(control => control.setAttribute('form', form.id));
        cell.append(content);
        feesRow.append(cell);
        row.after(feesRow);
        form.composerFeesRow = feesRow;
        row.classList.add('unified-row-composer--with-fees');
        return feesRow;
    }

    function attachComposer(row) {
        const form = row.querySelector('[data-request-composer]');
        const unitBox = boxes.find(box => box.value === row.dataset.anchorId);
        const feesRow = attachInlineFees(row, form);
        active = { row, feesRow, ids: syncSelection(form), group: unitBox ? groupFor(unitBox) : '' };
        layoutComposerRows();
        active.dispose = initializeComposer(form, removedId => {
            active.ids = active.ids.filter(id => id !== removedId);
            const box = boxes.find(box => box.value === removedId);
            if (box) {
                box.checked = false;
                refreshCheckboxes();
            }
            layoutComposerRows();
            scheduleStickyHeaderSync();
        }, removedId => {
            if (active.ids.length > 1) return true;
            confirmCancellation([removedId], boxes.find(box => box.value === removedId) || vehicleRfpProceed);
            return false;
        });
        composerScope(form).querySelector('[data-cancel-request-composer]')?.addEventListener('click', closeComposer);
        showComposer();
        window.LTOTables?.refresh(row);
        if (feesRow) window.LTOTables?.refresh(feesRow);
        bindStickyHeaderObservers();
    }

    card.addEventListener('gls:request-composer-close', closeComposer);
    table.addEventListener('gls:rfp-grouping-changed', event => {
        if (event.detail?.grouped) {
            removeOtherGroupRow();
            if (savedUnitOrder) {
                savedUnitOrder.forEach(row => row.classList.remove('unified-composer-other-row'));
            }
            savedUnitOrder = null;
            scheduleStickyHeaderSync();
        } else if (active) {
            layoutComposerRows();
            scheduleStickyHeaderSync();
        }
    });

    const initialRow = table.querySelector('[data-row-composer]');
    if (initialRow) {
        attachComposer(initialRow);
        snapComposer();
    }

    async function openComposer({ preservedState = null } = {}) {
        if (pendingCancellation || pendingSwitch) return;
        const selected = boxes.filter(box => box.checked && !box.disabled);
        const unitBox = selected[0];
        if (!unitBox) return;
        if (selected.some(box => groupFor(box) !== groupFor(unitBox))) {
            status.textContent = 'Choose vehicles from the same brand and area with the same request type for one RFP.';
            status.setAttribute('data-error', '');
            status.hidden = false;
            return;
        }
        const ids = selected.map(box => box.value);
        const anchorRow = selected.at(-1).closest('[data-row-kind="unit"]');
        if (active && signature(active.ids) === signature(ids)) {
            composerRequest?.abort();
            card.removeAttribute('aria-busy');
            status.hidden = true;
            showComposer();
            snapComposer();
            return;
        }
        const composeType = typeFor(unitBox);
        const url = new URL(window.location.href);
        ['compose_record', 'record_ids[]', 'record_ids', 'composer_resume', 'sp_draft'].forEach(param => url.searchParams.delete(param));
        url.searchParams.set('compose_type', composeType);
        ids.forEach(id => url.searchParams.append('record_ids[]', id));
        composerRequest?.abort();
        const request = new AbortController();
        composerRequest = request;
        status.textContent = 'Loading payment request details...';
        status.removeAttribute('data-error');
        status.hidden = false;
        card.setAttribute('aria-busy', 'true');
        try {
            if (composeType === 'short_payment') {
                const draftEndpoint = vehicleRfpProceed?.dataset.shortPaymentDraftUrl;
                if (draftEndpoint) {
                    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    const draftBody = new URLSearchParams();
                    ids.forEach(id => draftBody.append('record_ids[]', id));
                    const draftRes = await fetch(draftEndpoint, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                            'X-CSRF-TOKEN': csrf,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: draftBody.toString(),
                        credentials: 'same-origin',
                        signal: request.signal,
                    });
                    if (draftRes.ok) {
                        const draftJson = await draftRes.json().catch(() => null);
                        if (draftJson?.token) {
                            url.searchParams.set('sp_draft', draftJson.token);
                        }
                    }
                }
            }
            const response = await fetch(url, {
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: request.signal
            });
            if (!response.ok) throw new Error('The request could not be loaded.');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const source = page.querySelector('[data-request-composer]')
                || page.querySelector('[data-pending-request-composer]')?.content.querySelector('[data-request-composer]');
            if (!source) throw new Error('Request details are unavailable.');
            if (request.signal.aborted) return;

            resetStickyHeader(true);
            active?.dispose?.();
            active?.row.remove();
            active?.feesRow?.remove();
            const row = document.createElement('tr');
            row.id = 'unitRequestComposer';
            row.className = 'unified-row-composer';
            row.dataset.anchorId = anchorRow.dataset.recordId;
            row.setAttribute('data-row-composer', '');
            row.setAttribute('data-export-content-ignore', '');
            const cell = document.createElement('td');
            cell.colSpan = (anchorRow.cells || anchorRow.children).length;
            const content = document.createElement('div');
            content.className = 'unified-row-composer-content';
            const form = document.importNode(source, true);
            restoreComposerState(form, preservedState);
            content.append(form);
            cell.append(content);
            row.append(cell);
            anchorRow.after(row);
            sizeComposer();
            attachComposer(row);
            if (!preservedState) form.querySelector('#composerRequestedDate')?.focus({ preventScroll: true });
            status.hidden = true;
            snapComposer();
        } catch (error) {
            if (request.signal.aborted) return;
            status.textContent = 'Unable to open this payment request. The vehicle may no longer be available, or your session may have expired. Please try again or refresh the page.';
            status.setAttribute('data-error', '');
        } finally {
            if (composerRequest === request) {
                card.removeAttribute('aria-busy');
                composerRequest = null;
            }
        }
    }

    vehicleRfpProceed?.addEventListener('click', () => {
        if (!vehicleRfpProceed.disabled) openComposer();
    });
})();
