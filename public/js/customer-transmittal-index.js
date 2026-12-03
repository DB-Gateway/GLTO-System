(() => {
    const container = document.querySelector('[data-customer-transmittal-index]');
    if (!container) return;

    const mode = container.dataset.transmittalMode || 'forms';

    initDocumentNotices(container);
    initForTransmittalActions(container);
    initBankTransmittalSelection(container);
    initDealerReceiptSelection(container);
    if (mode === 'forms') {
        initFormsGroupingToggle(container);
    }

    function initDocumentNotices(root) {
        root.querySelectorAll('[data-document-notice]').forEach(button => {
            button.addEventListener('click', () => {
                if (typeof window !== 'undefined' && window.GLSDialog?.alert) {
                    void window.GLSDialog.alert((button.dataset.documentNotice || '').trim(), {
                        title: (button.textContent || '').trim(),
                        tone: button.dataset.documentAvailable === 'true' ? 'success' : 'info',
                    });
                }
            });
        });
    }

    function initBankTransmittalSelection(root) {
        const action = root.querySelector('[data-bank-transmittal-batch-url]');
        if (!action) return;

        const boxes = [...root.querySelectorAll('[data-bank-transmittal-unit-box]')];
        const selectAll = root.querySelector('[data-bank-transmittal-select-all]');
        const count = action.querySelector('[data-bank-transmittal-selected-count]');
        const message = root.querySelector('[data-transmittal-message]');
        const completed = action.dataset.bankTransmittalCompleted === 'true';
        const title = completed ? 'Confirm Bank Transmittal' : 'Undo Bank Transmittal';
        const saveError = 'Unable to update the selected Bank Transmittals. Please try again.';
        let pending = false;

        function render() {
            const selectedCount = boxes.filter(box => box.checked).length;
            action.disabled = pending || selectedCount === 0;
            count.textContent = selectedCount ? ` (${selectedCount})` : '';
            selectAll.disabled = pending || boxes.length === 0;
            selectAll.checked = boxes.length > 0 && selectedCount === boxes.length;
            selectAll.indeterminate = selectedCount > 0 && !selectAll.checked;
            boxes.forEach(box => {
                box.disabled = pending;
                box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked);
            });
        }

        boxes.forEach(box => box.addEventListener('change', render));
        selectAll.addEventListener('change', () => {
            boxes.forEach(box => { box.checked = selectAll.checked; });
            render();
        });

        action.addEventListener('click', async () => {
            const recordIds = boxes.filter(box => box.checked).map(box => box.value);
            if (pending || recordIds.length === 0) return;

            pending = true;
            render();
            message.hidden = true;
            try {
                const summary = `${title} for ${recordIds.length} selected ${recordIds.length === 1 ? 'vehicle' : 'vehicles'}?`;
                const proceed = window.GLSDialog?.confirm
                    ? await window.GLSDialog.confirm(summary, {
                        title,
                        confirmText: completed ? 'Confirm' : 'Undo',
                        cancelText: 'Cancel',
                    })
                    : window.confirm(summary);
                if (!proceed) return;

                const response = await fetch(action.dataset.bankTransmittalBatchUrl, {
                    method: 'PATCH',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ record_ids: recordIds, completed, confirmed: true }),
                });
                const data = await response.json().catch(() => null);
                if (!response.ok || data?.completed !== completed) {
                    throw new Error(Object.values(data?.errors || {}).flat()[0] || data?.message || saveError);
                }

                window.location.reload();
            } catch (error) {
                message.textContent = error.message || saveError;
                message.classList.add('transmittal-index-error');
                message.hidden = false;
            } finally {
                pending = false;
                render();
            }
        });
        render();
    }

    function initDealerReceiptSelection(root) {
        const controls = root.querySelector('[data-dealer-receipt-controls]');
        if (!controls) return;

        const openBtn = controls.querySelector('[data-dealer-receipt-open]');
        const countEl = openBtn?.querySelector('[data-dealer-receipt-selected-count]');
        const selectAll = root.querySelector('[data-dealer-receipt-select-all]');
        const boxes = [...root.querySelectorAll('[data-dealer-receipt-unit-box]')];

        function render() {
            const selectableBoxes = boxes.filter(box => !box.disabled);
            const selectedCount = selectableBoxes.filter(box => box.checked).length;
            if (openBtn) {
                openBtn.disabled = selectedCount === 0;
            }
            if (countEl) {
                countEl.textContent = selectedCount > 0 ? ` (${selectedCount})` : '';
            }
            if (selectAll) {
                selectAll.disabled = selectableBoxes.length === 0;
                selectAll.checked = selectableBoxes.length > 0 && selectedCount === selectableBoxes.length;
                selectAll.indeterminate = selectedCount > 0 && !selectAll.checked;
            }
            boxes.forEach(box => {
                box.closest('tr')?.classList.toggle('rfp-selected-row', !box.disabled && box.checked);
            });
        }

        boxes.forEach(box => box.addEventListener('change', render));
        selectAll?.addEventListener('change', () => {
            boxes.forEach(box => { box.checked = !box.disabled && selectAll.checked; });
            render();
        });

        const modal = document.getElementById('dealer-receipt-confirm-modal');
        const frame = modal?.querySelector('[data-dealer-receipt-frame]');
        const subtitle = modal?.querySelector('[data-dealer-receipt-subtitle]');
        const switcher = modal?.querySelector('[data-dealer-receipt-switcher]');
        const tabsContainer = modal?.querySelector('[data-dealer-receipt-tabs]');
        const counter = modal?.querySelector('[data-dealer-receipt-counter]');
        const prevBtn = modal?.querySelector('[data-dealer-receipt-prev]');
        const nextBtn = modal?.querySelector('[data-dealer-receipt-next]');
        const loading = modal?.querySelector('[data-dealer-receipt-loading]');
        const statusEl = modal?.querySelector('[data-dealer-receipt-status]');
        const fullLink = modal?.querySelector('[data-dealer-receipt-full-link]');
        const closeBtns = modal ? [...modal.querySelectorAll('[data-dealer-receipt-close]')] : [];

        let activeItems = [];
        let activeIndex = 0;
        const updatedIds = new Set();
        let hasChanges = false;
        let lastFocused = null;
        let isOpen = false;

        function renderTabs() {
            if (!switcher || !tabsContainer) return;
            const multiple = activeItems.length > 1;
            switcher.hidden = !multiple;
            if (!multiple) {
                tabsContainer.replaceChildren();
                if (counter) counter.textContent = '';
                return;
            }
            const tabButtons = activeItems.map((item, idx) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'dealer-receipt-confirm-tab';
                btn.setAttribute('role', 'tab');
                btn.setAttribute('aria-selected', String(idx === activeIndex));
                btn.dataset.dealerReceiptTabIndex = String(idx);
                if (idx === activeIndex) btn.classList.add('is-active');
                const saved = updatedIds.has(item.id);
                if (saved) btn.classList.add('is-updated');
                btn.textContent = saved ? `✓ ${item.csNo}` : item.csNo;
                btn.title = item.customer ? `${item.csNo} — ${item.customer}` : item.csNo;
                btn.addEventListener('click', () => {
                    if (idx !== activeIndex) showItem(idx);
                });
                return btn;
            });
            tabsContainer.replaceChildren(...tabButtons);
            if (counter) counter.textContent = `${activeIndex + 1} / ${activeItems.length}`;
            if (prevBtn) prevBtn.disabled = activeIndex <= 0;
            if (nextBtn) nextBtn.disabled = activeIndex >= activeItems.length - 1;
        }

        function showItem(index) {
            if (!modal || !frame || index < 0 || index >= activeItems.length) return;
            activeIndex = index;
            const item = activeItems[index];
            if (subtitle) {
                subtitle.textContent = item.customer
                    ? `CS #${item.csNo} · ${item.customer}`
                    : `CS #${item.csNo}`;
            }
            if (fullLink) {
                if (item.fullUrl) {
                    fullLink.setAttribute('href', item.fullUrl);
                    fullLink.hidden = false;
                } else {
                    fullLink.hidden = true;
                }
            }
            if (loading) loading.hidden = false;
            if (statusEl) {
                statusEl.textContent = `Loading CS #${item.csNo}…`;
            }
            frame.setAttribute('src', item.modalUrl);
            renderTabs();
        }

        function openModal(items) {
            if (!modal || !frame || items.length === 0) return;
            activeItems = items;
            activeIndex = 0;
            updatedIds.clear();
            hasChanges = false;
            lastFocused = document.activeElement;
            isOpen = true;
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            if (document.body?.style) {
                document.body.style.overflow = 'hidden';
            }
            showItem(0);
            if (typeof closeBtns[0]?.focus === 'function') {
                closeBtns[0].focus();
            }
        }

        function closeModal() {
            if (!modal || !isOpen) return;
            isOpen = false;
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
            if (document.body?.style) {
                document.body.style.overflow = '';
            }
            if (frame) {
                frame.setAttribute('src', 'about:blank');
            }
            if (loading) loading.hidden = true;
            if (hasChanges && typeof window !== 'undefined' && typeof window.location?.reload === 'function') {
                window.location.reload();
                return;
            }
            if (typeof lastFocused?.focus === 'function') {
                lastFocused.focus();
            }
        }

        openBtn?.addEventListener('click', () => {
            const selected = boxes
                .filter(box => !box.disabled && box.checked && box.dataset.modalUrl)
                .map(box => ({
                    id: String(box.value),
                    csNo: (box.dataset.csNo || String(box.value)).trim(),
                    customer: (box.dataset.customer || '').trim(),
                    modalUrl: box.dataset.modalUrl,
                    fullUrl: box.dataset.fullUrl || '',
                }));
            if (selected.length === 0) return;
            openModal(selected);
        });

        prevBtn?.addEventListener('click', () => {
            if (activeIndex > 0) showItem(activeIndex - 1);
        });
        nextBtn?.addEventListener('click', () => {
            if (activeIndex < activeItems.length - 1) showItem(activeIndex + 1);
        });
        closeBtns.forEach(btn => btn.addEventListener('click', closeModal));
        modal?.addEventListener('click', event => {
            if (event.target === modal) closeModal();
        });
        frame?.addEventListener('load', () => {
            if (!isOpen) return;
            if (loading) loading.hidden = true;
            if (statusEl) {
                statusEl.textContent = hasChanges
                    ? 'Changes saved. Closing this modal will refresh the table.'
                    : 'Review and confirm received items for this vehicle.';
            }
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && isOpen) {
                event.preventDefault();
                closeModal();
            }
        });
        if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
            window.addEventListener('message', event => {
                if (!isOpen) return;
                if (window.location?.origin && event.origin && event.origin !== window.location.origin) {
                    return;
                }
                const payload = event.data;
                if (!payload || payload.type !== 'gls:dealer-receipt-updated') return;
                hasChanges = true;
                if (payload.recordId !== undefined && payload.recordId !== null) {
                    const recordId = String(payload.recordId);
                    updatedIds.add(recordId);
                    const box = boxes.find(box => box.value === recordId);
                    if (box && typeof payload.receiptComplete === 'boolean') {
                        box.disabled = payload.receiptComplete;
                        if (box.disabled) box.checked = false;
                        render();
                    }
                }
                renderTabs();
                if (statusEl) {
                    statusEl.textContent = 'Changes saved. Closing this modal will refresh the table.';
                }
            });
        }

        render();
    }

    function initForTransmittalActions(root) {
        const boxes = [...root.querySelectorAll('[data-transmittal-unit-box]')];
        const selectAll = root.querySelector('[data-transmittal-select-all]');
        const actionLinks = [...root.querySelectorAll('[data-transmittal-prepare-action]')];
        const groupControls = root.querySelector('[data-transmittal-group-controls]');
        const groupDestination = root.querySelector('[data-transmittal-group-destination]');
        const groupPrepare = root.querySelector('[data-transmittal-group-prepare]');
        const groupPrepareLabel = root.querySelector('[data-transmittal-group-prepare-label]');
        const groupSelectedCount = root.querySelector('[data-transmittal-selected-count]');

        const validTypes = ['cash', 'financing', 'physical_plate', 'original_cr', 'or_cr', 'follow_up_dual'];
        const mixedWarning = 'Cash and Financing vehicles require separate transmittal forms. Select vehicles of one payment type only.';
        const mixedBalanceWarning = 'Vehicles with no outstanding balance and vehicles with an outstanding balance require separate transmittal forms.';
        const mixedStageWarning = 'Initial Step 1 vehicles and follow-up transmittal vehicles require separate transmittal forms.';
        const mixedFollowUpWarning = 'Vehicles with different follow-up destinations (Dealer vs. CNC), steps, or documents require separate transmittal forms.';
        const mixedPlateWarning = 'Physical Plate transmittal vehicles require their own TRANSMITTAL - Physical Plate form. Select Physical Plate vehicles separately from Cash or Financing vehicles.';
        const missingTypeWarning = 'Every selected vehicle must have a Cash, Financing, or Physical Plate transmittal type.';
        const mixedDestinationWarning = 'Follow-up transmittals must keep the original Dealer or CNC destination. Select vehicles with the same original destination.';
        const selectOneWarning = 'Select at least one vehicle to prepare a transmittal.';
        const chooseDestinationWarning = 'Choose Dealer or CNC before proceeding with a transmittal.';
        const dealerOnlyWarning = 'Dealer only: vehicles with no outstanding balance can only be transmitted to Dealer. Choose Dealer to proceed.';
        const cncLastStepWarning = 'CNC is always the final step of the transmittal flow. Transmit OR/CR (and Physical Plate) to Dealer first, then transmit Original CR to CNC as the last step.';
        const cncOnlyWarning = 'CNC only: vehicles with complete OR, CR Photocopy, CR Original Copy, and Physical Plate and an outstanding balance must be transmitted to CNC since the CR Original Copy should be given to the bank. Choose CNC to proceed.';
        const cncRequiresOriginalCrWarning = 'CR Original Copy must be confirmed to proceed with CNC transmittal, since CNC requires the CR Original.';
        const mixedCompleteDestinationWarning = 'Dealer-only vehicles (no outstanding balance) and CNC-only vehicles cannot be combined on the same transmittal form.';
        const mixedMissingOriginalCrWarning = 'Vehicles without a confirmed CR Original Copy cannot be combined with CNC-only vehicles. Please confirm CR Original first to proceed with CNC transmittal, or transmit them separately.';

        const userId = root.dataset.userId || '';
        const selectionStorageKey = userId
            ? `gls:customer-transmittal-selection:${userId}`
            : 'gls:customer-transmittal-selection';
        const isAutoFilterControl = groupDestination?.dataset.autoFilter === 'true';
        const pageDestination = groupDestination ? groupDestination.value : '';
        const canPersistSelection = Boolean(groupControls && groupPrepare && isAutoFilterControl);
        let activeBucketKey = pageDestination === 'cash' || pageDestination === 'financing' ? pageDestination : '';
        let storedSelection = { buckets: { cash: {}, financing: {} }, lastDestination: '' };

        function boxToSnapshot(box) {
            return {
                value: String(box.value),
                dataset: {
                    transmittalStage: box.dataset.transmittalStage || '',
                    transmittalType: box.dataset.transmittalType || '',
                    transmittalDestination: box.dataset.transmittalDestination || '',
                    allowsDealerInitial: box.dataset.allowsDealerInitial || '',
                    allowsCncIndependent: box.dataset.allowsCncIndependent || '',
                    readyFollowUps: box.dataset.readyFollowUps || '',
                    hasOutstanding: box.dataset.hasOutstanding || '',
                    hasOriginalCr: box.dataset.hasOriginalCr || '',
                    hasPhysicalPlate: box.dataset.hasPhysicalPlate || '',
                    csNo: box.dataset.csNo || '',
                    customer: box.dataset.customer || '',
                },
            };
        }

        function readStoredSelection() {
            const empty = { buckets: { cash: {}, financing: {} }, lastDestination: '' };
            if (!canPersistSelection) return empty;
            try {
                const raw = window?.sessionStorage?.getItem(selectionStorageKey);
                if (!raw) return empty;
                const parsed = JSON.parse(raw);
                const buckets = { cash: {}, financing: {} };
                ['cash', 'financing'].forEach(dest => {
                    const entries = parsed?.buckets?.[dest];
                    if (entries && typeof entries === 'object') {
                        Object.entries(entries).forEach(([id, item]) => {
                            if (item && item.value && item.dataset && typeof item.dataset === 'object') {
                                buckets[dest][String(id)] = item;
                            }
                        });
                    }
                });
                const lastDestination = parsed?.lastDestination === 'cash' || parsed?.lastDestination === 'financing'
                    ? parsed.lastDestination
                    : '';
                return { buckets, lastDestination };
            } catch {
                return empty;
            }
        }

        function writeStoredSelection() {
            if (!canPersistSelection) return;
            try {
                const hasCash = Object.keys(storedSelection.buckets.cash).length > 0;
                const hasFinancing = Object.keys(storedSelection.buckets.financing).length > 0;
                if (!hasCash && !hasFinancing) {
                    window?.sessionStorage?.removeItem(selectionStorageKey);
                    return;
                }
                window?.sessionStorage?.setItem(selectionStorageKey, JSON.stringify(storedSelection));
            } catch {
                // Ignore storage quota / privacy mode errors.
            }
        }

        function preferredDestinationForSelection(items) {
            if (!items || items.length === 0) return '';
            if (items.every(isDocumentFollowUp)) {
                const shared = sharedFollowUpPlans(items);
                const hasDealer = shared.some(plan => plan.destination === 'dealer');
                const hasCnc = shared.some(plan => plan.destination === 'cnc');
                if (hasCnc && !hasDealer) return 'financing';
                if (hasDealer && !hasCnc) return 'cash';
                if (hasDealer && hasCnc) {
                    return groupDestination?.value === 'financing' ? 'financing' : 'cash';
                }
                return '';
            }
            if (items.every(isLegacyPlateFollowUp)) {
                return items[0].dataset.transmittalDestination === 'financing' ? 'financing' : 'cash';
            }
            const canDealer = items.every(allowsDealer);
            const canCnc = items.every(allowsCnc);
            if (canDealer && !canCnc) return 'cash';
            if (canCnc && !canDealer) return 'financing';
            if (canDealer && canCnc) {
                return groupDestination?.value === 'financing' ? 'financing' : 'cash';
            }
            return '';
        }

        function resolveActiveBucketKey() {
            if (pageDestination === 'cash' || pageDestination === 'financing') {
                return pageDestination;
            }
            if (activeBucketKey === 'cash' || activeBucketKey === 'financing') {
                return activeBucketKey;
            }
            if (storedSelection.lastDestination && Object.keys(storedSelection.buckets[storedSelection.lastDestination]).length > 0) {
                return storedSelection.lastDestination;
            }
            if (Object.keys(storedSelection.buckets.cash).length > 0) return 'cash';
            if (Object.keys(storedSelection.buckets.financing).length > 0) return 'financing';
            return '';
        }

        function getOffPageSelectedItems() {
            if (!canPersistSelection) return [];
            const key = resolveActiveBucketKey();
            if (!key) return [];
            const visibleIds = new Set(boxes.map(box => String(box.value)));
            return Object.values(storedSelection.buckets[key] || {}).filter(item => !visibleIds.has(String(item.value)));
        }

        function getAllSelectedItems() {
            const visibleChecked = boxes.filter(box => box.checked);
            if (!canPersistSelection) return visibleChecked;
            return [...getOffPageSelectedItems(), ...visibleChecked];
        }

        function persistCurrentSelection(targetDest = '') {
            if (!canPersistSelection) return;
            const visibleChecked = boxes.filter(box => box.checked);
            const visibleIds = new Set(boxes.map(box => String(box.value)));
            const resolvedDest = targetDest
                || preferredDestinationForSelection(getAllSelectedItems())
                || resolveActiveBucketKey();

            if (!resolvedDest) {
                writeStoredSelection();
                return;
            }

            const bucket = { ...(storedSelection.buckets[resolvedDest] || {}) };
            visibleIds.forEach(id => { delete bucket[id]; });
            visibleChecked.forEach(box => {
                bucket[String(box.value)] = boxToSnapshot(box);
            });
            storedSelection.buckets[resolvedDest] = bucket;

            if (Object.keys(bucket).length > 0) {
                activeBucketKey = resolvedDest;
                storedSelection.lastDestination = resolvedDest;
            } else {
                const other = resolvedDest === 'cash' ? 'financing' : 'cash';
                if (Object.keys(storedSelection.buckets[other] || {}).length > 0) {
                    storedSelection.lastDestination = other;
                } else {
                    storedSelection.lastDestination = '';
                }
                if (pageDestination === '') {
                    activeBucketKey = '';
                }
            }
            writeStoredSelection();
        }

        function restorePersistedSelection() {
            if (!canPersistSelection) return;
            storedSelection = readStoredSelection();

            const boxById = new Map(boxes.map(box => [String(box.value), box]));
            const nonSelectableIds = new Set(
                [...root.querySelectorAll('tr[data-row-kind="unit"][data-record-id]')]
                    .map(row => String(row.dataset.recordId || ''))
                    .filter(id => id && !boxById.has(id))
            );

            ['cash', 'financing'].forEach(dest => {
                const bucket = storedSelection.buckets[dest];
                Object.keys(bucket).forEach(id => {
                    if (nonSelectableIds.has(id)) {
                        delete bucket[id];
                        return;
                    }
                    const liveBox = boxById.get(id);
                    if (liveBox) {
                        const liveDest = preferredDestinationForSelection([liveBox]);
                        if (liveDest && liveDest !== dest && !(allowsDealer(liveBox) && allowsCnc(liveBox))) {
                            delete bucket[id];
                            return;
                        }
                        bucket[id] = boxToSnapshot(liveBox);
                    }
                });
            });

            activeBucketKey = resolveActiveBucketKey();
            if (activeBucketKey) {
                const activeBucket = storedSelection.buckets[activeBucketKey] || {};
                boxes.forEach(box => {
                    if (Object.prototype.hasOwnProperty.call(activeBucket, String(box.value))) {
                        box.checked = true;
                    }
                });
            }
            writeStoredSelection();
        }

        function navigateWithDestinationFilter(destValue) {
            if (typeof window === 'undefined' || !window.location?.href) return false;
            const url = new URL(window.location.href);
            if (destValue) {
                url.searchParams.set('type', destValue);
            } else {
                url.searchParams.delete('type');
            }
            url.searchParams.delete('page');
            const nextHref = url.toString();
            if (nextHref === window.location.href) return false;
            window.location.href = nextHref;
            return true;
        }

        function setSelectValue(select, value) {
            if (!select) return;
            const options = [...select.querySelectorAll('option')];
            options.forEach(opt => {
                if (opt.value !== value) {
                    opt.selected = false;
                    opt.removeAttribute('selected');
                }
            });
            options.forEach(opt => {
                if (opt.value === value) {
                    opt.selected = true;
                    opt.setAttribute('selected', '');
                }
            });
            try { select.value = value; } catch {}
        }

        function isInitialType(type) {
            return type === 'cash' || type === 'financing';
        }

        function parseFollowUps(box) {
            const raw = box?.dataset?.readyFollowUps;
            if (!raw) return null;
            try {
                const parsed = JSON.parse(raw);
                const entries = Object.values(parsed || {}).filter(item => item && item.type);
                return entries.length > 0 ? entries : null;
            } catch {
                return null;
            }
        }

        function isDocumentFollowUp(box) {
            return parseFollowUps(box) !== null;
        }

        function isLegacyPlateFollowUp(box) {
            return !isDocumentFollowUp(box) && box?.dataset?.transmittalType === 'physical_plate';
        }

        function isFollowUpBox(box) {
            return isDocumentFollowUp(box) || isLegacyPlateFollowUp(box);
        }

        function hasOutstandingBalance(box) {
            if (box.dataset.hasOutstanding === 'true') return true;
            if (box.dataset.hasOutstanding === 'false') return false;
            return box.dataset.transmittalType === 'financing';
        }

        function planSignature(plan) {
            return `${plan.type}|${plan.step}|${plan.destination}|${(plan.documents || []).join(',')}`;
        }

        function sharedFollowUpPlans(selectedBoxes) {
            if (selectedBoxes.length === 0) return [];
            const lists = selectedBoxes.map(parseFollowUps);
            if (lists.some(list => !list)) return [];
            let shared = lists[0];
            for (let i = 1; i < lists.length; i++) {
                const sigs = new Set(lists[i].map(planSignature));
                shared = shared.filter(plan => sigs.has(planSignature(plan)));
            }
            return shared;
        }

        function missingOriginalCrForCnc(box) {
            return !isFollowUpBox(box) && box.dataset.hasOriginalCr === 'false';
        }

        function allowsDealer(box) {
            if (box.dataset.allowsDealerInitial === 'true') return true;
            if (isDocumentFollowUp(box)) {
                return (parseFollowUps(box) || []).some(plan => plan.destination === 'dealer');
            }
            if (box.dataset.allowsDealerInitial === 'false') return false;
            return true;
        }

        function allowsCnc(box) {
            if (box.dataset.allowsCncIndependent === 'true') return true;
            if (isDocumentFollowUp(box)) {
                return (parseFollowUps(box) || []).some(plan => plan.destination === 'cnc');
            }
            if (isLegacyPlateFollowUp(box)) return true;
            if (missingOriginalCrForCnc(box)) return false;
            return box.dataset.hasOutstanding !== 'false';
        }

        function isCncFilterActive() {
            return groupDestination?.value === 'financing';
        }

        function sameGroup(first, second) {
            if (isCncFilterActive()) {
                return allowsCnc(first) && allowsCnc(second);
            }
            if (isFollowUpBox(first) !== isFollowUpBox(second)) {
                return false;
            }
            if (isDocumentFollowUp(first) || isDocumentFollowUp(second)) {
                return isDocumentFollowUp(first) && isDocumentFollowUp(second)
                    && sharedFollowUpPlans([first, second]).length > 0;
            }
            if (isLegacyPlateFollowUp(first) || isLegacyPlateFollowUp(second)) {
                return isLegacyPlateFollowUp(first) && isLegacyPlateFollowUp(second)
                    && first.dataset.transmittalDestination === second.dataset.transmittalDestination;
            }
            if (groupControls) {
                return isInitialType(first.dataset.transmittalType)
                    && isInitialType(second.dataset.transmittalType)
                    && allowsDealer(first)
                    && allowsDealer(second);
            }

            return first.dataset.transmittalType === second.dataset.transmittalType;
        }

        function showSelectionWarning(message) {
            void window.GLSDialog.alert(message, { title: 'Transmittal Selection', tone: 'warning' });
        }

        function mixedTypeWarning(types) {
            return types.includes('physical_plate') ? mixedPlateWarning : mixedWarning;
        }

        function selectionValidation(checked) {
            if (checked.length === 0) return '';
            if (checked.some(box => !validTypes.includes(box.dataset.transmittalType))) return missingTypeWarning;

            // Independent CNC: any financing vehicles with Original CR ready can be combined regardless of Dealer step.
            if (isCncFilterActive() && checked.every(allowsCnc)) {
                return '';
            }

            const hasDocFollowUp = checked.some(isDocumentFollowUp);
            const hasLegacyPlate = checked.some(isLegacyPlateFollowUp);
            const hasInitial = checked.some(box => !isFollowUpBox(box));

            if (hasLegacyPlate && (hasInitial || hasDocFollowUp)) return mixedPlateWarning;
            if (hasDocFollowUp && hasInitial) {
                if (groupDestination?.value !== 'cash' && checked.every(allowsCnc)) {
                    return '';
                }
                return mixedStageWarning;
            }

            if (hasDocFollowUp) {
                return sharedFollowUpPlans(checked).length === 0 ? mixedFollowUpWarning : '';
            }

            if (hasLegacyPlate) {
                return checked.some(box => !sameGroup(checked[0], box)) ? mixedDestinationWarning : '';
            }

            const types = [...new Set(checked.map(box => box.dataset.transmittalType).filter(Boolean))];
            if (!groupControls && types.length > 1) return mixedTypeWarning(types);
            if (groupControls) {
                const canChooseDealer = checked.every(allowsDealer);
                const canChooseCnc = checked.every(allowsCnc);
                if (!canChooseDealer && !canChooseCnc) {
                    return checked.some(missingOriginalCrForCnc)
                        ? mixedMissingOriginalCrWarning
                        : mixedCompleteDestinationWarning;
                }
            }
            return '';
        }

        function buildPreviewUrl(baseUrl, recordIds, type = null) {
            const url = new URL(baseUrl, window.location.origin);
            url.searchParams.delete('record_ids[]');
            url.searchParams.delete('type');
            recordIds.forEach(id => url.searchParams.append('record_ids[]', String(id)));
            if (type) {
                url.searchParams.set('type', type);
            }
            return url.toString();
        }

        function availableBoxesForSelectAll(checked) {
            const preferred = groupDestination?.value === 'financing' ? 'financing' : 'cash';
            if (groupControls && preferred === 'financing') {
                return boxes.filter(box => validTypes.includes(box.dataset.transmittalType) && allowsCnc(box));
            }
            const activeBox = checked.find(box => validTypes.includes(box.dataset.transmittalType))
                || (groupControls
                    ? boxes.find(box => validTypes.includes(box.dataset.transmittalType) && allowsDealer(box))
                    : null)
                || boxes.find(box => validTypes.includes(box.dataset.transmittalType));
            if (!activeBox) return [];

            if (isDocumentFollowUp(activeBox)) {
                const baseChecked = checked.length > 0 ? checked : [activeBox];
                const shared = sharedFollowUpPlans(baseChecked);
                if (shared.length === 0) return [];
                const preferredDest = preferred === 'financing' ? 'cnc' : 'dealer';
                const targetPlan = shared.find(plan => plan.destination === preferredDest) || shared[0];
                const targetSig = planSignature(targetPlan);
                return boxes.filter(box => isDocumentFollowUp(box)
                    && (parseFollowUps(box) || []).some(plan => planSignature(plan) === targetSig));
            }

            const sameTypeBoxes = boxes.filter(box => sameGroup(activeBox, box));
            if (!groupControls || isLegacyPlateFollowUp(activeBox)) {
                return sameTypeBoxes;
            }
            const checkedAllowsDealer = checked.length === 0 || checked.every(allowsDealer);
            const checkedAllowsCnc = checked.length === 0 || checked.every(allowsCnc);
            if (!checkedAllowsDealer && checkedAllowsCnc) {
                return sameTypeBoxes.filter(allowsCnc);
            }
            if (checkedAllowsDealer && !checkedAllowsCnc) {
                return sameTypeBoxes.filter(allowsDealer);
            }
            const preferredBoxes = sameTypeBoxes.filter(allowsDealer);
            if (preferredBoxes.length > 0) return preferredBoxes;
            return sameTypeBoxes.filter(allowsCnc);
        }

        function destinationValidation(checked, type) {
            if (checked.length === 0) return '';
            if (type === 'financing' && checked.every(allowsCnc)) return '';
            if (checked.some(isFollowUpBox)) return '';
            if (type === 'financing' && !checked.every(allowsCnc)) {
                if (checked.some(box => !hasOutstandingBalance(box))) return dealerOnlyWarning;
                return checked.some(missingOriginalCrForCnc) ? cncRequiresOriginalCrWarning : dealerOnlyWarning;
            }
            if (type === 'cash' && !checked.every(allowsDealer)) return cncOnlyWarning;
            return '';
        }

        function syncGroupControls(checked) {
            if (!groupControls || !groupPrepare) return '';
            const ids = checked.map(box => box.value);
            const hasSelection = ids.length > 0;
            const isAutoFilter = groupDestination?.dataset.autoFilter === 'true';
            const selectedDest = groupDestination ? groupDestination.value : 'cash';
            const isAllFilter = Boolean(groupDestination) && selectedDest === '';
            const resolvedAllDest = isAllFilter && hasSelection ? preferredDestinationForSelection(checked) : '';
            const effectiveDest = isAllFilter ? resolvedAllDest : selectedDest;
            const isDocFollowUpBatch = hasSelection && checked.every(isDocumentFollowUp);
            const isLegacyPlateBatch = hasSelection && checked.every(isLegacyPlateFollowUp);

            if (effectiveDest === 'financing' && hasSelection && !isLegacyPlateBatch && checked.every(allowsCnc)) {
                if (groupDestination) groupDestination.disabled = false;
                groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, 'original_cr');
                groupPrepare.classList.remove('is-disabled');
                groupPrepare.setAttribute('aria-disabled', 'false');
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = `(${ids.length})`;
                }
                return '';
            }

            if (isAllFilter && !resolvedAllDest) {
                groupDestination.disabled = false;
                groupPrepare.removeAttribute('href');
                groupPrepare.classList.add('is-disabled');
                groupPrepare.setAttribute('aria-disabled', 'true');
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = hasSelection ? `(${ids.length})` : '';
                }
                return selectionValidation(checked);
            }

            if (isDocFollowUpBatch) {
                const shared = sharedFollowUpPlans(checked);
                let warning = selectionValidation(checked);
                const dealerPlan = shared.find(plan => plan.destination === 'dealer') || null;
                const cncPlan = shared.find(plan => plan.destination === 'cnc') || null;
                const isDualChoice = Boolean(dealerPlan && cncPlan);

                let activePlan = null;
                if (isAutoFilter) {
                    if (groupDestination) groupDestination.disabled = false;
                    activePlan = effectiveDest === 'financing' ? cncPlan : dealerPlan;
                    if (!warning && activePlan === null && shared.length > 0) {
                        warning = effectiveDest === 'financing'
                            ? dealerOnlyWarning
                            : 'The selected follow-up transmittal is for CNC. Choose CNC to proceed.';
                    }
                } else if (isDualChoice) {
                    if (groupDestination) groupDestination.disabled = false;
                    activePlan = effectiveDest === 'financing' ? cncPlan : dealerPlan;
                } else if (shared.length === 1) {
                    activePlan = shared[0];
                    if (groupDestination) {
                        setSelectValue(groupDestination, activePlan.destination === 'cnc' ? 'financing' : 'cash');
                        groupDestination.disabled = true;
                    }
                } else if (groupDestination) {
                    groupDestination.disabled = false;
                }

                const canProceed = hasSelection && !warning && activePlan !== null;
                if (canProceed) {
                    groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, activePlan.type);
                } else {
                    groupPrepare.removeAttribute('href');
                }
                groupPrepare.classList.toggle('is-disabled', !canProceed);
                groupPrepare.setAttribute('aria-disabled', String(!canProceed));
                if (groupPrepareLabel) {
                    groupPrepareLabel.textContent = activePlan
                        ? `Prepare Step ${activePlan.step}: ${activePlan.label}`
                        : 'Proceed Transmittal';
                }
                if (groupSelectedCount) {
                    groupSelectedCount.textContent = hasSelection ? `(${ids.length})` : '';
                }
                return warning;
            }

            if (groupDestination) {
                groupDestination.disabled = !isAutoFilter && isLegacyPlateBatch;
            }

            const chosenType = isLegacyPlateBatch ? null : (effectiveDest || 'cash');
            const warning = selectionValidation(checked) || destinationValidation(checked, chosenType);
            const canProceed = hasSelection && !warning;
            if (canProceed) {
                groupPrepare.href = buildPreviewUrl(groupControls.dataset.previewBaseUrl, ids, chosenType);
            } else {
                groupPrepare.removeAttribute('href');
            }
            groupPrepare.classList.toggle('is-disabled', !canProceed);
            groupPrepare.setAttribute('aria-disabled', String(!canProceed));

            if (groupPrepareLabel) {
                groupPrepareLabel.textContent = isLegacyPlateBatch
                    ? 'Prepare Physical Plate Transmittal'
                    : 'Proceed Transmittal';
            }
            if (groupSelectedCount) {
                groupSelectedCount.textContent = hasSelection ? `(${ids.length})` : '';
            }
            return warning;
        }

        function sync(selectionWarning = '') {
            const checked = getAllSelectedItems();
            const activeType = checked.find(box => validTypes.includes(box.dataset.transmittalType))?.dataset.transmittalType || '';
            const checkedIds = new Set(checked.map(box => String(box.value)));

            boxes.forEach(box => {
                box.closest('tr')?.classList.toggle('transmittal-selected-row', box.checked);
            });

            const destinationWarning = syncGroupControls(checked);

            actionLinks.forEach(link => {
                const recordId = String(link.dataset.recordId || '');
                const rowType = String(link.dataset.transmittalType || '');
                const baseUrl = link.dataset.previewBaseUrl || link.getAttribute('href') || '';
                const countBadge = link.querySelector('[data-transmittal-action-count]');
                const usesCheckedBatch = checked.length > 0 && checkedIds.has(recordId);
                const targetIds = usesCheckedBatch ? checked.map(box => box.value) : (recordId ? [recordId] : []);
                const rowBox = boxes.find(box => String(box.value) === recordId);

                if (link.tagName === 'A') {
                    link.href = buildPreviewUrl(baseUrl, targetIds);
                }

                const dropdown = link.closest('[data-transmittal-dropdown]');
                if (dropdown) {
                    const targetBoxes = usesCheckedBatch ? checked : (rowBox ? [rowBox] : []);
                    const dealerItem = dropdown.querySelector('[data-transmittal-menu-option="dealer"]');
                    if (dealerItem) {
                        const dealerAllowed = targetBoxes.every(allowsDealer);
                        if (!dealerAllowed) {
                            dealerItem.classList.add('is-disabled');
                            dealerItem.title = 'Dealer unavailable: selected vehicles with complete documents and an outstanding balance must go to CNC';
                        } else {
                            dealerItem.classList.remove('is-disabled');
                            dealerItem.removeAttribute('title');
                            dealerItem.href = buildPreviewUrl(baseUrl, targetIds, 'cash');
                        }
                    }
                    const cncItem = dropdown.querySelector('[data-transmittal-menu-option="cnc"]');
                    if (cncItem) {
                        const cncAllowed = targetBoxes.every(allowsCnc);
                        if (!cncAllowed) {
                            cncItem.classList.add('is-disabled');
                            cncItem.title = targetBoxes.some(missingOriginalCrForCnc)
                                ? cncRequiresOriginalCrWarning
                                : 'CNC unavailable: selected vehicles with complete documents and no outstanding balance must go to Dealer';
                        } else {
                            cncItem.classList.remove('is-disabled');
                            cncItem.removeAttribute('title');
                            cncItem.href = buildPreviewUrl(baseUrl, targetIds, 'financing');
                        }
                    }
                }

                const showCount = usesCheckedBatch && checked.length > 1;
                link.toggleAttribute('data-has-selection', usesCheckedBatch);
                if (countBadge) {
                    countBadge.textContent = showCount ? String(checked.length) : '';
                }

                const incompatible = checked.length > 0 && rowBox && !sameGroup(checked[0], rowBox);
                link.classList.toggle('is-selection-incompatible', incompatible);

                const csNo = link.closest('tr')?.querySelector('[data-transmittal-unit-box]')?.dataset.csNo || recordId;
                const isPlate = (usesCheckedBatch ? activeType : rowType) === 'physical_plate';
                const label = usesCheckedBatch && checked.length > 1
                    ? (isPlate ? `Preview Physical Plate Transmittal for ${checked.length} selected vehicles` : `Preview Transmittal for ${checked.length} selected vehicles`)
                    : (isPlate ? `Preview Physical Plate Transmittal for vehicle ${csNo}` : `Preview Transmittal for vehicle ${csNo}`);
                link.title = label;
                link.setAttribute('aria-label', label);
            });

            if (selectAll) {
                const available = availableBoxesForSelectAll(checked);
                selectAll.disabled = available.length === 0;
                selectAll.checked = available.length > 0 && available.every(box => box.checked);
                selectAll.indeterminate = available.some(box => box.checked) && !selectAll.checked;
            }
            const warning = selectionWarning || destinationWarning;
            if (warning) showSelectionWarning(warning);
        }

        function maybeAutoAdjustDestination(selectedItems, wasEmpty) {
            if (!isAutoFilterControl || !groupDestination || selectedItems.length === 0) return false;
            const targetDest = preferredDestinationForSelection(selectedItems);
            if (!targetDest || groupDestination.value === targetDest) return false;
            if (groupDestination.value === '' && !wasEmpty) return false;
            setSelectValue(groupDestination, targetDest);
            persistCurrentSelection(targetDest);
            return navigateWithDestinationFilter(targetDest);
        }

        boxes.forEach(box => {
            box.addEventListener('change', () => {
                const previousSelectedCount = getAllSelectedItems().length - (box.checked ? 1 : -1);
                if (box.checked) {
                    const allSelected = getAllSelectedItems();
                    const warning = selectionValidation(allSelected);
                    if (warning) {
                        box.checked = false;
                        sync(warning);
                        return;
                    }
                    const targetDest = preferredDestinationForSelection(allSelected);
                    persistCurrentSelection(targetDest);
                    if (maybeAutoAdjustDestination(allSelected, previousSelectedCount <= 0)) {
                        sync();
                        return;
                    }
                } else {
                    persistCurrentSelection();
                }
                sync();
            });
        });

        selectAll?.addEventListener('change', () => {
            const checkedBefore = getAllSelectedItems();
            if (!selectAll.checked) {
                boxes.forEach(box => { box.checked = false; });
                persistCurrentSelection();
                sync();
                return;
            }
            const targets = availableBoxesForSelectAll(checkedBefore);
            targets.forEach(box => { box.checked = true; });
            const allSelected = getAllSelectedItems();
            const targetDest = preferredDestinationForSelection(allSelected);
            persistCurrentSelection(targetDest);
            if (maybeAutoAdjustDestination(allSelected, checkedBefore.length === 0)) {
                sync();
                return;
            }
            const hasOtherType = boxes.some(box => !targets.includes(box));
            sync(hasOtherType ? 'Selected all compatible vehicles for this transmittal stage. Clear selection to choose other vehicles.' : '');
        });

        function closeAllDropdowns() {
            root.querySelectorAll('[data-transmittal-dropdown-toggle]').forEach(toggle => {
                toggle.setAttribute('aria-expanded', 'false');
            });
            root.querySelectorAll('[data-transmittal-menu]').forEach(menu => {
                menu.hidden = true;
            });
        }

        function positionDropdown(toggle, menu) {
            if (typeof toggle.getBoundingClientRect !== 'function') return;
            const rect = toggle.getBoundingClientRect();
            const menuWidth = 260;
            menu.style.position = 'fixed';
            menu.style.top = `${rect.bottom + 4}px`;
            const maxLeft = (typeof window !== 'undefined' && window.innerWidth) ? (window.innerWidth - menuWidth - 10) : rect.left;
            const left = Math.max(10, Math.min(rect.left, maxLeft));
            menu.style.left = `${left}px`;
            menu.style.zIndex = '1000';
        }

        root.querySelectorAll('[data-transmittal-dropdown]').forEach(dropdown => {
            const toggle = dropdown.querySelector('[data-transmittal-dropdown-toggle]');
            const menu = dropdown.querySelector('[data-transmittal-menu]');
            if (!toggle || !menu) return;

            toggle.addEventListener('click', event => {
                event.preventDefault();
                event.stopPropagation();
                const wasOpen = toggle.getAttribute('aria-expanded') === 'true';
                closeAllDropdowns();
                if (!wasOpen) {
                    toggle.setAttribute('aria-expanded', 'true');
                    menu.hidden = false;
                    positionDropdown(toggle, menu);
                }
            });
        });

        document.addEventListener('click', event => {
            if (!event.target.closest || !event.target.closest('[data-transmittal-dropdown]') || event.target.closest('[data-transmittal-menu] .lto-doc-preview-trigger')) {
                closeAllDropdowns();
            }
        });

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                closeAllDropdowns();
            }
        });

        if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
            window.addEventListener('scroll', () => {
                closeAllDropdowns();
            }, { passive: true });
        }

        groupDestination?.addEventListener('change', () => {
            if (groupDestination.dataset.autoFilter === 'true') {
                persistCurrentSelection();
                navigateWithDestinationFilter(groupDestination.value);
                return;
            }
            sync();
        });

        groupPrepare?.addEventListener('click', event => {
            const checked = getAllSelectedItems();
            if (groupDestination && groupDestination.value === '' && !preferredDestinationForSelection(checked)) {
                event.preventDefault();
                showSelectionWarning(chooseDestinationWarning);
                return;
            }
            const warning = syncGroupControls(checked) || (checked.length === 0 ? selectOneWarning : '');
            if (warning) {
                event.preventDefault();
                showSelectionWarning(warning);
            }
        });

        function handleDocumentStatusUpdate(recordId, updater) {
            const box = boxes.find(item => String(item.value) === String(recordId));
            if (!box) return;
            updater(box);
            const checked = getAllSelectedItems();
            const warning = selectionValidation(checked);
            if (warning && box.checked) {
                box.checked = false;
                persistCurrentSelection();
                sync(warning);
                return;
            }
            persistCurrentSelection();
            sync();
        }

        root.addEventListener('gls:original-cr-updated', event => {
            const detail = event.detail || {};
            handleDocumentStatusUpdate(detail.recordId, box => {
                box.dataset.hasOriginalCr = String(Boolean(detail.hasOriginalCr));
            });
        });

        root.addEventListener('gls:physical-plate-updated', event => {
            const detail = event.detail || {};
            handleDocumentStatusUpdate(detail.recordId, box => {
                box.dataset.hasPhysicalPlate = String(Boolean(detail.hasPhysicalPlate));
            });
        });

        actionLinks.forEach(link => {
            if (link.tagName === 'A' && !link.hasAttribute('data-transmittal-dropdown-toggle')) {
                link.addEventListener('click', event => {
                    const checked = getAllSelectedItems();
                    const recordId = String(link.dataset.recordId || '');
                    const checkedIds = new Set(checked.map(box => String(box.value)));
                    const usesCheckedBatch = checked.length > 0 && checkedIds.has(recordId);

                    if (usesCheckedBatch) {
                        const error = selectionValidation(checked);
                        if (error !== '') {
                            event.preventDefault();
                            showSelectionWarning(error);
                            return;
                        }
                        link.href = buildPreviewUrl(link.dataset.previewBaseUrl || link.getAttribute('href'), checked.map(box => box.value));
                        return;
                    }

                    const rowType = String(link.dataset.transmittalType || '');
                    if (!validTypes.includes(rowType)) {
                        event.preventDefault();
                        showSelectionWarning(missingTypeWarning);
                        return;
                    }

                    link.href = buildPreviewUrl(link.dataset.previewBaseUrl || link.getAttribute('href'), recordId ? [recordId] : []);
                });
            }
        });

        restorePersistedSelection();
        sync();
    }

    function initFormsGroupingToggle(root) {
        const toggleBtn = root.querySelector('[data-toggle-transmittal-grouping]');
        const table = root.querySelector('#unifiedProcessingTable');
        const tableBody = table?.querySelector('tbody');
        if (!toggleBtn || !table || !tableBody) return;

        const THEMES = [
            { accent: '#d97706', lightBg: '#fffbeb', text: '#b45309' },
            { accent: '#0284c7', lightBg: '#f0f9ff', text: '#0369a1' },
            { accent: '#7c3aed', lightBg: '#f5f3ff', text: '#6d28d9' },
            { accent: '#0891b2', lightBg: '#ecfeff', text: '#0e7490' },
        ];
        const TRANSMITTED_THEME = { accent: '#15803d', lightBg: '#f0fdf4', text: '#166534' };

        let isGrouped = false;
        let originalRowsOrder = null;

        function cleanupGrouping() {
            tableBody.querySelectorAll('.unified-request-group-row').forEach(el => el.remove());
            tableBody.querySelectorAll(':scope > tr[data-row-kind="unit"]').forEach(row => {
                row.classList.remove('unified-row-in-group', 'unified-group-hover');
                row.style.removeProperty('--group-accent');
                row.style.removeProperty('--group-bg');
                row.hidden = false;
                const badgeCell = row.querySelector('[data-group-badge-cell]');
                if (badgeCell) {
                    badgeCell.hidden = true;
                    badgeCell.replaceChildren();
                }
                const flatNum = row.querySelector('[data-transmittal-flat-num]');
                if (flatNum) {
                    flatNum.hidden = false;
                }
            });
        }

        function createLinkButton(href, text, className, openNewTab = false) {
            const link = document.createElement('a');
            link.href = href;
            link.textContent = text;
            link.className = className;
            if (openNewTab) {
                link.target = '_blank';
                link.rel = 'noopener';
            }
            return link;
        }

        function buildGroupHeaderRow(group, theme, colCount, memberRows) {
            const groupRow = document.createElement('tr');
            groupRow.className = 'unified-request-group-row';
            groupRow.dataset.transmittalGroup = group.id;

            const td = document.createElement('td');
            td.colSpan = colCount;

            const header = document.createElement('div');
            header.className = 'unified-group-header-cell';
            header.style.background = theme.lightBg;

            const left = document.createElement('div');
            left.className = 'unified-group-header-left';

            const collapseBtn = document.createElement('button');
            collapseBtn.type = 'button';
            collapseBtn.className = 'unified-group-collapse-btn';
            collapseBtn.setAttribute('aria-expanded', 'true');
            collapseBtn.setAttribute('aria-label', `Toggle vehicles in ${group.ref}`);
            collapseBtn.innerHTML = '<svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';

            const refLink = createLinkButton(group.showUrl, group.ref, 'unified-group-series-link');

            const typeTag = document.createElement('span');
            typeTag.className = `unified-group-type-tag ${group.type === 'cash' ? 'type-reg' : 'type-short'}`;
            typeTag.textContent = group.header;

            const countPill = document.createElement('span');
            countPill.className = 'unified-group-count-pill';
            countPill.style.color = theme.accent;
            const vehicleTotal = Number(group.count || memberRows.length);
            countPill.textContent = `${vehicleTotal} ${vehicleTotal === 1 ? 'vehicle' : 'vehicles'}`;

            left.append(collapseBtn, refLink, typeTag, countPill);

            if (group.meta) {
                const metaSpan = document.createElement('span');
                metaSpan.style.color = '#475569';
                metaSpan.style.fontSize = '11.5px';
                metaSpan.textContent = group.meta;
                left.appendChild(metaSpan);
            }

            const right = document.createElement('div');
            right.className = 'unified-group-header-right';

            if (group.status !== 'transmitted' && group.uploadUrl) {
                if (group.printUrl) {
                    right.appendChild(createLinkButton(group.printUrl, 'Print Form', 'btn btn-secondary btn-sm', true));
                }
                right.appendChild(createLinkButton(group.uploadUrl, 'Upload Signed Scan', 'btn btn-primary btn-sm'));
            } else {
                right.appendChild(createLinkButton(group.showUrl, 'View Form', 'btn btn-secondary btn-sm'));
                if (group.previewUrl) {
                    const previewLink = createLinkButton(group.previewUrl, 'View Signed Scan', 'btn btn-primary btn-sm lto-doc-preview-trigger');
                    previewLink.dataset.previewUrl = group.previewUrl;
                    if (group.downloadUrl) previewLink.dataset.downloadUrl = group.downloadUrl;
                    previewLink.dataset.docTitle = `Signed Transmittal Form (${group.ref})`;
                    previewLink.dataset.docVehicle = group.header || group.ref;
                    previewLink.dataset.filename = group.filename || 'signed-transmittal.pdf';
                    if (group.audit) previewLink.dataset.audit = group.audit;
                    previewLink.dataset.loadingSkip = '';
                    previewLink.setAttribute('aria-haspopup', 'dialog');
                    previewLink.setAttribute('aria-controls', 'lto-document-viewer-modal');
                    right.appendChild(previewLink);
                }
                if (group.printUrl) {
                    right.appendChild(createLinkButton(group.printUrl, 'Print', 'btn btn-secondary btn-sm', true));
                }
            }

            const toggleCollapse = event => {
                if (event.target.closest('a[href]')) return;
                const expanded = collapseBtn.getAttribute('aria-expanded') === 'true';
                const nextExpanded = !expanded;
                collapseBtn.setAttribute('aria-expanded', String(nextExpanded));
                collapseBtn.classList.toggle('is-collapsed', !nextExpanded);
                memberRows.forEach(row => { row.hidden = !nextExpanded; });
            };

            header.addEventListener('click', toggleCollapse);

            header.append(left, right);
            td.appendChild(header);
            groupRow.appendChild(td);
            return groupRow;
        }

        toggleBtn.addEventListener('click', () => {
            const unitRows = [...tableBody.querySelectorAll(':scope > tr[data-row-kind="unit"]')];
            if (!unitRows.length) return;

            if (isGrouped) {
                cleanupGrouping();
                if (originalRowsOrder && originalRowsOrder.length) {
                    originalRowsOrder.forEach(row => {
                        row.hidden = false;
                        tableBody.appendChild(row);
                    });
                }
                isGrouped = false;
                toggleBtn.setAttribute('aria-pressed', 'false');
                toggleBtn.classList.remove('is-active');
                toggleBtn.title = 'Group showing vehicles by transmittal form';
                toggleBtn.setAttribute('aria-label', 'Group showing vehicles by transmittal form');
                return;
            }

            originalRowsOrder = [...tableBody.children];

            const groups = new Map();
            unitRows.forEach(row => {
                const groupId = row.dataset.transmittalId || '0';
                if (!groups.has(groupId)) {
                    groups.set(groupId, {
                        meta: {
                            id: groupId,
                            ref: row.dataset.transmittalRef || '',
                            header: row.dataset.transmittalHeader || '',
                            type: row.dataset.transmittalType || 'cash',
                            partial: row.dataset.transmittalPartial === 'true',
                            status: row.dataset.transmittalStatus || 'pending',
                            statusLabel: row.dataset.transmittalStatusLabel || 'Pending Transmittal',
                            count: row.dataset.transmittalCount || '',
                            meta: row.dataset.transmittalMeta || '',
                            showUrl: row.dataset.transmittalShowUrl || '#',
                            uploadUrl: row.dataset.transmittalUploadUrl || '',
                            printUrl: row.dataset.transmittalPrintUrl || '',
                            previewUrl: row.dataset.transmittalPreviewUrl || '',
                            downloadUrl: row.dataset.transmittalDownloadUrl || '',
                            filename: row.dataset.transmittalFilename || '',
                            audit: row.dataset.transmittalAudit || '',
                        },
                        rows: [],
                    });
                }
                groups.get(groupId).rows.push(row);
            });

            const colCount = table.querySelectorAll('thead > tr > th').length || 1;
            const fragment = document.createDocumentFragment();
            let pendingThemeIndex = 0;

            groups.forEach(({ meta, rows }) => {
                const theme = meta.status === 'transmitted'
                    ? TRANSMITTED_THEME
                    : THEMES[pendingThemeIndex++ % THEMES.length];

                const groupRow = buildGroupHeaderRow(meta, theme, colCount, rows);
                fragment.appendChild(groupRow);

                rows.forEach((row, idx) => {
                    row.hidden = false;
                    row.classList.add('unified-row-in-group');
                    row.style.setProperty('--group-accent', theme.accent);
                    row.style.setProperty('--group-bg', theme.lightBg);

                    const flatNum = row.querySelector('[data-transmittal-flat-num]');
                    if (flatNum) flatNum.hidden = true;

                    const badgeCell = row.querySelector('[data-group-badge-cell]');
                    if (badgeCell) {
                        const flag = document.createElement('span');
                        flag.className = 'group-num-flag';
                        flag.style.background = theme.accent;
                        flag.textContent = `#${idx + 1}`;
                        badgeCell.replaceChildren(flag);
                        badgeCell.hidden = false;
                    }

                    fragment.appendChild(row);
                });
            });

            tableBody.replaceChildren(fragment);
            isGrouped = true;
            toggleBtn.setAttribute('aria-pressed', 'true');
            toggleBtn.classList.add('is-active');
            toggleBtn.title = 'Show ungrouped flat rows';
            toggleBtn.setAttribute('aria-label', 'Show ungrouped flat rows');
        });
    }
})();
