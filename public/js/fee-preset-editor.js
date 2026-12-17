(() => {
    const config = window.glsFeePresets;
    if (!config) return;

    const cards = [...document.querySelectorAll('.area-fee-card[data-fee-area]')];
    const editors = new Map();
    const ltoNumericFields = ['pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'lto_convenience_fee'];
    const tpNumericFields = ['service_fee', 'convenience_fee'];
    const allInputs = ['lto_payee', ...ltoNumericFields, 'third_party_payee', ...tpNumericFields];

    const money = value => '₱' + Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

    const queryAll = (root, selector) => (typeof root?.querySelectorAll === 'function'
        ? [...root.querySelectorAll(selector)]
        : []);

    function setSelectOrInputValue(el, val) {
        if (!el) return;
        val = val == null ? '' : String(val).trim();
        if (el.tagName === 'SELECT') {
            let found = false;
            for (let i = 0; i < el.options.length; i++) {
                if (el.options[i].value === val || (val !== '' && el.options[i].value.toUpperCase() === val.toUpperCase())) {
                    el.selectedIndex = i;
                    found = true;
                    break;
                }
            }
            if (!found && val !== '') {
                const opt = new Option(val, val, true, true);
                el.add(opt);
            } else if (!found && val === '') {
                el.selectedIndex = 0;
            }
        } else {
            el.value = val;
        }
    }

    const resolve = (area, brand = '') => {
        if (brand) {
            const scoped = (config.overrides || []).find(
                rate => rate.area === area && rate.brand === brand && (!rate.branch || rate.branch === '')
            );
            if (scoped) return scoped;
        }
        return (config.areas && config.areas[area]) || {};
    };

    const resolvePayee = (channel, area, brand = '') => {
        const scoped = brand
            ? (config.overrides || []).find(
                rate => rate.area === area && rate.brand === brand && (!rate.branch || rate.branch === '')
            )
            : null;
        if (channel === 'third_party') {
            return scoped?.third_party_payee || config.payees?.[area]?.third_party || config.selectedThirdPartyPayee || config.availableThirdPartyPayees?.[0] || 'REHISTRO PH';
        }
        return scoped?.lto_payee || config.payees?.[area]?.lto || config.areas?.[area]?.payee || '';
    };

    function updateTable(activeChannel, activeTpPayee) {
        const filter = document.querySelector('#feePayee')?.value || '';
        if (filter.includes('|')) {
            const separator = filter.indexOf('|');
            activeChannel = filter.slice(0, separator) === '3rdParty' ? 'third_party' : 'lto';
            activeTpPayee = activeChannel === 'third_party' ? filter.slice(separator + 1) : '';
        }
        window.glsFeeActiveChannel = activeChannel;
        const channelInput = document.querySelector('[data-filter-preset-channel]');
        if (channelInput) channelInput.value = activeChannel;
        const isTp = activeChannel === 'third_party';
        const tpPayeeName = activeTpPayee || window.glsFeeActiveThirdParty || document.querySelector?.('#feeChannelTpSelect')?.value || config.selectedThirdPartyPayee || config.availableThirdPartyPayees?.[0] || (config.payees && Object.values(config.payees)[0]?.third_party) || '';

        const badge = document.querySelector('[data-preset-table-channel-badge]');
        if (badge) {
            badge.textContent = isTp ? (tpPayeeName ? `3rd-Party (${tpPayeeName})` : '3rd-Party') : 'LTO (Liasons / Payee)';
            if (badge.classList) {
                badge.classList.toggle('is-third-party', isTp);
            }
        }

        queryAll(document, '[data-col-channel]').forEach(col => {
            col.hidden = col.dataset.colChannel !== activeChannel;
        });

        queryAll(document, '.gls-pagination-footer a[href]').forEach(link => {
            try {
                const url = new URL(link.href, window.location.href);
                url.searchParams.set('rate_channel', activeChannel);
                if (isTp && tpPayeeName) {
                    url.searchParams.set('rate_third_party', tpPayeeName);
                } else {
                    url.searchParams.delete('rate_third_party');
                }
                link.href = url.href;
            } catch (_) {
                // Ignore non-parseable hrefs
            }
        });

        const exportBtn = document.querySelector?.('[data-fee-export-btn]');
        if (exportBtn && exportBtn.href) {
            try {
                const url = new URL(exportBtn.href, window.location.href);
                url.searchParams.set('rate_channel', activeChannel);
                if (isTp && tpPayeeName) {
                    url.searchParams.set('rate_third_party', tpPayeeName);
                } else {
                    url.searchParams.delete('rate_third_party');
                }
                exportBtn.href = url.href;
            } catch (_) {}
        }

        queryAll(document, '[data-preset-row]').forEach(row => {
            const rowArea = row.dataset.feeArea;
            const rowBrand = row.dataset.feeBrand;
            const rate = resolve(rowArea, rowBrand);

            const ltoPayee = row.dataset.hasLtoPayeeOverride === 'true'
                ? (row.dataset.rowLtoPayee || '')
                : resolvePayee('lto', rowArea, rowBrand);
            const ltoFee = Number(row.dataset.ltoFee ?? row.dataset.modelBaseFee ?? 0);
            const pnp = row.dataset.hasRowOverride === 'true' ? Number(row.dataset.rowPnp || 0) : Number(rate.pnp_fee || 0);
            const misc = row.dataset.hasRowOverride === 'true' ? Number(row.dataset.rowMisc || 0) : Number(rate.misc_fee || 0);
            const pnpSop = row.dataset.hasSopOverride === 'true' ? Number(row.dataset.rowPnpSop || 0) : Number(rate.pnp_sop || 0);
            const ltoSop = row.dataset.hasSopOverride === 'true' ? Number(row.dataset.rowLtoSop || 0) : Number(rate.lto_sop || 0);
            const ltoConv = row.dataset.hasLtoConvOverride === 'true'
                ? Number(row.dataset.rowLtoConv || 0)
                : Number(rate.lto_convenience_fee || 0);

            let schedules = {};
            try { schedules = JSON.parse(row.dataset.tpSchedules || '{}'); } catch (_) {}
            const selectedProvider = tpPayeeName || row.dataset.rowTpPayee || resolvePayee('third_party', rowArea, rowBrand);
            const schedule = schedules[selectedProvider.trim().replace(/\s+/g, ' ').toUpperCase()];
            if (row.dataset.tpSchedules) row.hidden = isTp && !schedule;
            const tpPayee = schedule?.payee || selectedProvider;
            const tpLto = schedule ? Number(schedule.lto_fee) : Number(row.dataset.rowTpLto ?? ltoFee);
            const tpService = schedule ? Number(schedule.service_fee) : Number(row.dataset.rowTpService ?? rate.service_fee ?? 0);
            const tpConv = schedule ? Number(schedule.convenience_fee) : Number(row.dataset.rowTpConv ?? rate.convenience_fee ?? 60);

            row.dataset.liveLtoPayee = ltoPayee;
            row.dataset.livePnp = pnp.toFixed(2);
            row.dataset.liveMisc = misc.toFixed(2);
            row.dataset.livePnpSop = pnpSop.toFixed(2);
            row.dataset.liveLtoSop = ltoSop.toFixed(2);
            row.dataset.liveLtoConv = ltoConv.toFixed(2);
            row.dataset.liveTpPayee = tpPayee;
            row.dataset.liveTpLto = tpLto.toFixed(2);
            row.dataset.liveTpService = tpService.toFixed(2);
            row.dataset.liveTpConv = tpConv.toFixed(2);

            const payeeCell = row.querySelector('[data-preset-payee]');
            const ltoCell = row.querySelector('[data-preset-lto]');
            const pnpCell = row.querySelector('[data-preset-pnp]');
            const miscCell = row.querySelector('[data-preset-misc]');
            const pnpSopCell = row.querySelector('[data-preset-pnp-sop]');
            const ltoSopCell = row.querySelector('[data-preset-lto-sop]');
            const ltoConvCell = row.querySelector('[data-preset-lto-conv]');
            const tpServiceCell = row.querySelector('[data-preset-tp-service]');
            const tpConvCell = row.querySelector('[data-preset-tp-conv]');
            const totalCell = row.querySelector('[data-preset-total]');

            const setCellText = (cell, text) => {
                if (!cell) return;
                const inner = cell.querySelector?.(':scope > .unified-cell-content');
                (inner || cell).textContent = text;
            };

            setCellText(payeeCell, isTp ? tpPayee : ltoPayee);
            setCellText(ltoCell, money(isTp ? tpLto : ltoFee));
            setCellText(pnpCell, money(pnp));
            setCellText(miscCell, money(misc));
            setCellText(pnpSopCell, money(pnpSop));
            setCellText(ltoSopCell, money(ltoSop));
            setCellText(ltoConvCell, money(ltoConv));
            setCellText(tpServiceCell, money(tpService));
            setCellText(tpConvCell, money(tpConv));

            const parts = isTp
                ? [tpLto, tpService, tpConv]
                : [ltoFee, pnp, misc, pnpSop, ltoSop, ltoConv];
            const cents = parts.reduce((sum, amount) => sum + Math.round(Number(amount || 0) * 100), 0);
            setCellText(totalCell, money(cents / 100));
        });

        globalThis.window?.LTOTables?.refresh?.();
    }

    cards.forEach(card => {
        const area = card.dataset.feeArea;
        const channelSelect = card.querySelector('[data-preset-channel]');
        const channelTabs = queryAll(card, '[data-channel-tab]');
        const areaSelector = card.querySelector('[data-preset-area]');
        const scope = card.querySelector('[data-preset-scope]');
        const brand = card.querySelector('[data-preset-brand]');
        const save = card.querySelector('[data-save-preset]');
        const filter = card.querySelector('[data-preset-model-filter]');
        const originalFilter = filter ? { href: filter.href, text: filter.textContent } : null;

        const inputMap = Object.fromEntries(
            allInputs.map(name => [name, card.querySelector(`[name="${name}"]`)])
        );

        const activeChannelValue = () => (channelSelect?.value === 'third_party' ? 'third_party' : 'lto');

        const total = () => {
            const activeChannel = activeChannelValue();
            const totalEl = card.querySelector('.area-fee-sum');
            if (!totalEl) return;

            if (activeChannel === 'third_party') {
                const tpService = inputMap.service_fee;
                const tpConv = inputMap.convenience_fee;
                if (!tpService || !tpConv || tpService.value === '' || tpConv.value === '') {
                    totalEl.textContent = '—';
                    return;
                }
                const cents = [tpService.value, tpConv.value].reduce(
                    (sum, v) => sum + Math.round(Math.max(0, Number(v) || 0) * 100),
                    0
                );
                totalEl.textContent = money(cents / 100);
                return;
            }

            const pnp = inputMap.pnp_fee;
            const misc = inputMap.misc_fee;
            if (!pnp || !misc || pnp.value === '' || misc.value === '') {
                totalEl.textContent = '—';
                return;
            }
            const cents = ltoNumericFields.reduce(
                (sum, field) => sum + Math.round(Math.max(0, Number(inputMap[field]?.value) || 0) * 100),
                0
            );
            totalEl.textContent = money(cents / 100);
        };

        function syncChannelFieldGroups(activeChannel) {
            ['lto', 'third_party'].forEach(ch => {
                const group = card.querySelector(`[data-channel-fields="${ch}"]`);
                const isActive = ch === activeChannel;
                if (group) {
                    group.hidden = !isActive;
                    queryAll(group, 'input').forEach(inp => {
                        inp.disabled = !isActive;
                    });
                } else {
                    const names = ch === 'lto'
                        ? ['lto_payee', ...ltoNumericFields]
                        : ['third_party_payee', ...tpNumericFields];
                    names.forEach(n => {
                        if (inputMap[n]) inputMap[n].disabled = !isActive;
                    });
                }
            });
        }

        function refresh(loadValues = true) {
            if (areaSelector) areaSelector.value = area;
            if (scope && scope.value !== 'area' && scope.value !== 'area_brand') {
                scope.value = 'area';
            }

            const activeChannel = activeChannelValue();
            const isTp = activeChannel === 'third_party';
            const needsBrand = scope ? scope.value === 'area_brand' : false;
            const activeBrand = needsBrand && brand ? brand.value : '';

            card.dataset.activeChannel = activeChannel;
            channelTabs.forEach(tab => {
                const selected = tab.dataset.channelTab === activeChannel;
                tab.setAttribute?.('aria-selected', selected ? 'true' : 'false');
                if (tab.classList) tab.classList.toggle('is-active', selected);
            });

            syncChannelFieldGroups(activeChannel);

            const brandField = card.querySelector('[data-preset-brand-field]');
            if (brandField) brandField.hidden = !needsBrand;
            if (brand) {
                brand.disabled = !needsBrand;
                brand.required = needsBrand;
            }

            const rate = resolve(area, activeBrand);
            if (loadValues) {
                if (inputMap.lto_payee) {
                    setSelectOrInputValue(inputMap.lto_payee, needsBrand && !activeBrand ? '' : resolvePayee('lto', area, activeBrand));
                }
                ltoNumericFields.forEach(field => {
                    const inp = inputMap[field];
                    if (!inp) return;
                    inp.value = needsBrand && !activeBrand
                        ? ''
                        : Number(rate && rate[field] != null ? rate[field] : 0).toFixed(2);
                });

                if (inputMap.third_party_payee) {
                    setSelectOrInputValue(inputMap.third_party_payee, needsBrand && !activeBrand ? '' : resolvePayee('third_party', area, activeBrand));
                }
                tpNumericFields.forEach(field => {
                    const inp = inputMap[field];
                    if (!inp) return;
                    const fallback = field === 'convenience_fee' ? 60 : 0;
                    inp.value = needsBrand && !activeBrand
                        ? ''
                        : Number(rate && rate[field] != null ? rate[field] : fallback).toFixed(2);
                });
            }

            const tag = card.querySelector('[data-preset-channel-tag]');
            if (tag) {
                tag.textContent = isTp ? '3rd-Party · REHISTRO PH' : 'LTO · Liasons / Payee';
            }

            const heading = card.querySelector('[data-preset-heading]');
            if (heading) {
                heading.textContent = activeBrand ? `${area} · ${activeBrand}` : area;
            }

            const totalLabel = card.querySelector('[data-preset-total-label]');
            if (totalLabel) {
                totalLabel.textContent = isTp ? '3rd-Party preset total' : 'LTO preset total';
            }

            const note = card.querySelector('[data-preset-channel-note]');
            if (note) {
                note.textContent = isTp
                    ? ''
                    : '';
            }

            const target = card.querySelector('[data-preset-target]');
            if (target) {
                // LTO rates are channel-wide (in-house), never tied to a specific liason / payee.
                const channelName = isTp ? '3rd-Party (REHISTRO PH)' : 'LTO (In-House)';
                const scopeNote = isTp ? '' : ` These apply to all Liasons / Payees in ${area}.`;
                if (!needsBrand) {
                    target.textContent = save
                        ? `Editing ${channelName} rates for all brands in ${area}.${scopeNote} Saving replaces brand overrides in ${area}.`
                        : `Viewing ${channelName} rates for all brands in ${area}.${scopeNote}`;
                } else if (!activeBrand) {
                    target.textContent = save
                        ? `Choose a brand to edit ${channelName} rates for ${area}.`
                        : `Choose a brand to view ${channelName} rates for ${area}.`;
                } else {
                    target.textContent = save
                        ? `Editing ${channelName} rates specifically for ${activeBrand} in ${area}.${scopeNote}`
                        : `Viewing ${channelName} rates for ${activeBrand} in ${area}.${scopeNote}`;
                }
            }

            if (save) {
                save.disabled = needsBrand && !activeBrand;
                if (isTp) {
                    save.textContent = needsBrand ? 'Save 3rd-Party area + brand rates' : 'Save 3rd-Party area rates';
                } else {
                    save.textContent = needsBrand ? 'Save LTO area + brand rates' : 'Save LTO area rates';
                }
            }

            if (filter && originalFilter) {
                const url = new URL(originalFilter.href, window.location.href);
                url.searchParams.set('rate_channel', activeChannel);
                url.searchParams.set('rate_area', area);
                url.searchParams.set('rate_scope', scope ? scope.value : 'area');
                if (activeBrand) {
                    url.searchParams.set('brand', activeBrand);
                    url.searchParams.set('rate_brand', activeBrand);
                    url.searchParams.set('region', area);
                } else {
                    url.searchParams.delete('rate_brand');
                }
                url.searchParams.delete('rate_branch');
                url.searchParams.delete('page');
                filter.href = url.href;
                filter.textContent = needsBrand && activeBrand ? 'View model rates' : originalFilter.text;
            }

            total();

            if (!card.hidden) {
                updateTable(activeChannel);
                for (const [key, value] of Object.entries({
                    channel: activeChannel,
                    area,
                    scope: scope ? scope.value : 'area',
                    brand: activeBrand,
                })) {
                    const filterField = document.querySelector(`[data-filter-preset-${key}]`);
                    if (filterField) filterField.value = value;
                }
            }
        }

        channelTabs.forEach(tab => {
            tab.addEventListener('click', () => {
                if (!channelSelect) return;
                channelSelect.value = tab.dataset.channelTab;
                refresh();
                globalThis.window?.GLSViewSnap?.snap?.(card, { block: 'nearest' });
            });
        });

        card.querySelector?.('form')?.addEventListener?.('submit', event => {
            if (!event.defaultPrevented && area) {
                globalThis.window?.GLSViewSnap?.remember?.(`.area-fee-card[data-fee-area="${area}"]`, { block: 'start' });
            }
        });

        [channelSelect, scope, brand].forEach(select => {
            select?.addEventListener('change', () => refresh());
        });

        [...ltoNumericFields, ...tpNumericFields].forEach(field => {
            inputMap[field]?.addEventListener('input', total);
        });

        editors.set(card, { channelSelect, scope, brand, refresh });
        areaSelector?.addEventListener('change', () => switchArea(card, areaSelector.value));
        refresh(card.dataset.preserveValues !== 'true');
    });

    function switchArea(previous, area) {
        const selected = cards.find(card => card.dataset.feeArea === area);
        if (!selected) return;
        if (previous && previous !== selected) {
            const source = editors.get(previous);
            const target = editors.get(selected);
            if (target.channelSelect && source.channelSelect) {
                target.channelSelect.value = source.channelSelect.value;
            }
            if (target.scope && source.scope) {
                target.scope.value = source.scope.value;
            }
            if (target.brand && source.brand) {
                target.brand.value = source.brand.value;
            }
        }
        cards.forEach(card => { card.hidden = card !== selected; });
        editors.get(selected).refresh();
        globalThis.window?.GLSViewSnap?.snap?.(selected, { block: 'nearest' });
    }

    if (cards.length === 0) {
        const standaloneTabs = queryAll(document, '[data-channel-tab]');
        const tpSelect = document.querySelector?.('#feeChannelTpSelect');

        function stageChannel(ch, tpName) {
            for (const selector of ['[data-preset-channel]', '[data-filter-preset-channel]']) {
                const input = document.querySelector(selector);
                if (input) input.value = ch;
            }
            for (const selector of ['[data-preset-tp]', '[data-filter-preset-tp]']) {
                const input = document.querySelector(selector);
                if (input && tpName) input.value = tpName;
            }
        }

        function activateChannel(ch, tpName) {
            const selectedPayee = document.querySelector('#feePayee')?.value || '';
            if (selectedPayee.includes('|')) {
                const separator = selectedPayee.indexOf('|');
                ch = selectedPayee.slice(0, separator) === '3rdParty' ? 'third_party' : 'lto';
                tpName = ch === 'third_party' ? selectedPayee.slice(separator + 1) : '';
            }

            window.glsFeeActiveChannel = ch;
            if (tpName) {
                window.glsFeeActiveThirdParty = tpName;
            }
            standaloneTabs.forEach(t => {
                const isAct = t.dataset.channelTab === ch;
                t.setAttribute('aria-selected', isAct ? 'true' : 'false');
                if (t.classList) t.classList.toggle('is-active', isAct);
            });
            stageChannel(ch, tpName);
            updateTable(ch, tpName);
        }

        standaloneTabs.forEach(tab => {
            tab.addEventListener('click', (e) => {
                if (e.target && e.target.closest && e.target.closest('.fee-channel-tp-select')) {
                    return;
                }
                const ch = tab.dataset.channelTab;
                const tpName = tpSelect ? tpSelect.value : (window.glsFeeActiveThirdParty || config.selectedThirdPartyPayee || '');
                activateChannel(ch, tpName);
                const modelSection = document.getElementById('model-references-section');
                if (modelSection) globalThis.window?.GLSViewSnap?.snap?.(modelSection, { block: 'nearest' });
            });
        });

        if (tpSelect) {
            tpSelect.addEventListener('change', () => {
                const payeeFilter = document.querySelector('#feePayee');
                if (payeeFilter) payeeFilter.value = '3rdParty|' + tpSelect.value;
                stageChannel('third_party', tpSelect.value);
            });
        }

        document.querySelector('#feePayee')?.addEventListener('change', event => {
            const [channel, ...name] = event.target.value.split('|');
            if (channel) stageChannel(channel === '3rdParty' ? 'third_party' : 'lto', name.join('|'));
        });

        const initialChannel = document.querySelector('[data-preset-channel]')?.value || window.glsFeeActiveChannel || config.channel || 'lto';
        const initialTp = tpSelect ? tpSelect.value : (window.glsFeeActiveThirdParty || config.selectedThirdPartyPayee || '');
        activateChannel(initialChannel, initialTp);
    }
})();
