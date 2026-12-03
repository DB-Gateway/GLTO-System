(() => {
    const same = (left, right) => String(left || '').toUpperCase() === String(right || '').toUpperCase();

    document.querySelectorAll('[data-brand-picker]').forEach(picker => {
        const brandSelect = picker.querySelector('[data-brand-select]');
        const branchSelect = picker.querySelector('[data-branch-select]');
        const regionSelect = picker.querySelector('[data-region-select]');
        const modelSelect = picker.querySelector('[data-model-select]');
        const manualModel = picker.querySelector('[data-model-manual]');
        const modelLabel = picker.querySelector('[data-model-label]');
        const colorSelect = picker.querySelector('[data-color-select]');
        const manualColor = picker.querySelector('[data-color-manual]');
        const colorLabel = picker.querySelector('[data-color-label]');
        const modelsByBrand = JSON.parse(picker.dataset.brandModels || '{}');
        const branchCatalog = JSON.parse(picker.dataset.branchCatalog || '[]');
        const brandOptions = Array.from(brandSelect.options).filter(option => option.value).map(option => ({
            value: option.value,
            label: option.textContent,
        }));
        const legacyOption = branchSelect?.querySelector('[data-legacy-branch]');
        const initialBranchEntry = branchCatalog.find(entry => same(entry.branch, branchSelect?.value));
        const preserveInitialLocation = branchSelect?.value && (!initialBranchEntry
            || !same(initialBranchEntry.brand, brandSelect.value) || !same(initialBranchEntry.region, regionSelect?.value));
        const legacyBranch = legacyOption ? {
            branch: legacyOption.value,
            label: legacyOption.textContent,
            brand: legacyOption.dataset.legacyBrand,
            region: legacyOption.dataset.legacyRegion,
        } : preserveInitialLocation ? {
            branch: branchSelect.value,
            label: `${branchSelect.options[branchSelect.selectedIndex]?.textContent || branchSelect.value} (previous selection)`,
            brand: brandSelect.value,
            region: regionSelect?.value || '',
        } : null;
        const initial = {
            brand: brandSelect.value,
            branch: branchSelect?.value || '',
            region: regionSelect?.value || '',
            model: manualModel && !manualModel.disabled ? manualModel.value : modelSelect?.value || '',
            color: currentColor(),
        };
        let synchronizing = false;

        function replaceOptions(select, entries, placeholderText, selectedValue) {
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = placeholderText;
            select.replaceChildren(placeholder);

            entries.forEach(entry => {
                const option = document.createElement('option');
                option.value = entry.value;
                option.textContent = entry.label;
                if (selectedValue && same(entry.value, selectedValue)) {
                    option.selected = true;
                }
                select.append(option);
            });

            if (!entries.some(entry => same(entry.value, selectedValue))) {
                select.value = '';
            }
        }

        function modelsFor(brand) {
            return (modelsByBrand[brand] || []).filter(item => !same(item.name, `${brand} Standard Model`));
        }

        function findModelEntry(brand, model) {
            return modelsFor(brand).find(item => same(item.name, model)) || null;
        }

        function currentModel() {
            return manualModel && !manualModel.disabled ? manualModel.value : modelSelect?.value || '';
        }

        function currentColor() {
            return manualColor && !manualColor.disabled ? manualColor.value : colorSelect?.value || '';
        }

        function populateColors(preserveCurrent = false, restoredColor = null) {
            if (!colorSelect) return;
            const model = currentModel();
            const previousColor = restoredColor ?? (preserveCurrent ? currentColor() : '');
            const colors = findModelEntry(brandSelect.value, model)?.colors || [];
            const useManualColor = Boolean(manualColor && brandSelect.value && colors.length === 0
                && ((manualModel && !manualModel.disabled) || model));
            replaceOptions(colorSelect, colors.map(item => ({ value: item.name, label: item.name })),
                model ? 'Select a color' : 'Select a model first', previousColor);
            colorSelect.hidden = useManualColor;
            colorSelect.disabled = useManualColor;
            if (manualColor) {
                manualColor.hidden = !useManualColor;
                manualColor.disabled = !useManualColor;
                manualColor.value = useManualColor ? previousColor : '';
            }
            if (colorLabel) {
                colorLabel.htmlFor = useManualColor ? manualColor.id : colorSelect.id;
            }
        }

        function populateModels(preserveCurrent = false, restoredModel = null) {
            if (!modelSelect) return;
            const brand = brandSelect.value;
            const previousModel = restoredModel ?? (preserveCurrent ? currentModel() : '');
            const models = modelsFor(brand);
            const useManualModel = Boolean(manualModel && brand && models.length === 0);

            replaceOptions(modelSelect, models.map(item => ({ value: item.name, label: item.name })),
                brand ? 'Select a model' : 'Select a brand first', previousModel);
            modelSelect.hidden = useManualModel;
            modelSelect.disabled = useManualModel;
            modelSelect.required = !useManualModel;
            if (manualModel) {
                manualModel.hidden = !useManualModel;
                manualModel.disabled = !useManualModel;
                manualModel.required = useManualModel;
                manualModel.value = useManualModel ? previousModel : '';
            }
            if (modelLabel) {
                modelLabel.htmlFor = useManualModel ? manualModel.id : modelSelect.id;
            }
            populateColors(preserveCurrent && same(currentModel(), previousModel));
        }

        function refreshLocations() {
            if (!branchSelect || !regionSelect) return;
            const area = regionSelect.value;
            const currentBrand = brandSelect.value;
            const currentBranch = branchSelect.value;
            const areaBrands = new Set(branchCatalog.filter(entry => !area || same(entry.region, area)).map(entry => entry.brand));
            const legacyMatches = legacyBranch && (!area || same(legacyBranch.region, area));
            const keepLegacyBranch = legacyMatches && same(legacyBranch.brand, currentBrand) && same(currentBranch, legacyBranch.branch);
            const availableBrands = brandOptions.filter(option => [...areaBrands].some(brand => same(brand, option.value))
                || (keepLegacyBranch && same(legacyBranch.brand, option.value)));
            replaceOptions(brandSelect, availableBrands, 'Select a brand', currentBrand);

            const matchingBranches = branchCatalog.filter(entry => (!area || same(entry.region, area))
                && (!brandSelect.value || same(entry.brand, brandSelect.value))
                && !(keepLegacyBranch && same(entry.branch, legacyBranch.branch)));
            const options = matchingBranches.map(entry => ({ value: entry.branch, label: entry.label || entry.branch }));
            if (keepLegacyBranch) {
                options.push({ value: legacyBranch.branch, label: legacyBranch.label });
            }
            replaceOptions(branchSelect, options, 'Select a branch', currentBranch);
        }

        function dispatchLinkedChanges(previousBrand, previousRegion) {
            synchronizing = true;
            try {
                if (!same(previousBrand, brandSelect.value)) brandSelect.dispatchEvent(new Event('change', { bubbles: true }));
                if (regionSelect && !same(previousRegion, regionSelect.value)) regionSelect.dispatchEvent(new Event('change', { bubbles: true }));
            } finally {
                synchronizing = false;
            }
        }

        function useBranch(preserveModels = false) {
            const entry = branchCatalog.find(item => same(item.branch, branchSelect?.value));
            const previousBrand = brandSelect.value;
            const previousRegion = regionSelect?.value;
            if (entry && regionSelect) {
                // Rebuild from all brand options before setting a branch from another area.
                replaceOptions(brandSelect, brandOptions, 'Select a brand', entry.brand);
                regionSelect.value = entry.region;
            }
            refreshLocations();
            populateModels(preserveModels && same(previousBrand, brandSelect.value));
            dispatchLinkedChanges(previousBrand, previousRegion);
        }

        brandSelect.addEventListener('change', () => {
            if (synchronizing) return;
            refreshLocations();
            populateModels(false);
        });
        branchSelect?.addEventListener('change', () => {
            if (!synchronizing) useBranch(true);
        });
        regionSelect?.addEventListener('change', () => {
            if (synchronizing) return;
            const previousBrand = brandSelect.value;
            refreshLocations();
            populateModels(same(previousBrand, brandSelect.value));
            dispatchLinkedChanges(previousBrand, regionSelect.value);
        });
        modelSelect?.addEventListener('change', () => populateColors(false));
        manualModel?.addEventListener('input', () => populateColors(true));

        brandSelect.form?.addEventListener('reset', () => setTimeout(() => {
            replaceOptions(brandSelect, brandOptions, 'Select a brand', initial.brand);
            if (regionSelect) regionSelect.value = initial.region;
            if (branchSelect) {
                const options = branchCatalog.map(entry => ({ value: entry.branch, label: entry.label || entry.branch }));
                if (legacyBranch) options.push({ value: legacyBranch.branch, label: legacyBranch.label });
                replaceOptions(branchSelect, options, 'Select a branch', initial.branch);
            }
            refreshLocations();
            populateModels(false, initial.model);
            populateColors(true, initial.color);
        }, 0));
        window.addEventListener('pageshow', () => {
            const previousBrand = brandSelect.value;
            refreshLocations();
            populateModels(same(previousBrand, brandSelect.value));
        });
        refreshLocations();
        populateModels(true);
    });
})();
