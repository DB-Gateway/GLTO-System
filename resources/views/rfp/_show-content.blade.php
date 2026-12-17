@php
    $embedded = $embedded ?? false;
    $displayText = fn($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
    $requestDisplayStatus = app(\App\Services\LtoRequestWorkflow::class)->requestDisplayStatus($rfp, auth()->user());
    $transmittalLabel = auth()->user()->transmittalLabel();
    $canViewRequestFees = auth()->user()->canViewRfpFees();
    $linkedShortPaymentPlates = [];
    foreach ($rfp->shortPaymentRfps->sortBy('id') as $shortPaymentRfp) {
        foreach ($shortPaymentRfp->items->sortBy('id') as $shortPaymentItem) {
            if ($shortPaymentItem->short_type === 'Plate Ending'
                && filled($shortPaymentItem->plate_number)
                && $shortPaymentItem->lto_record_id !== null) {
                $linkedShortPaymentPlates[$shortPaymentItem->lto_record_id] = $shortPaymentItem->plate_number;
            }
        }
    }
    $displayRfpPlate = fn($item) => $item->displayPlate($linkedShortPaymentPlates[$item->lto_record_id] ?? null);
    $shortPaymentRecordIds = $rfp->items
        ->filter(function ($item) use ($rfp, $shortPaymentAvailableRecordIds) {
            if ($item->record === null || !in_array((int) $item->lto_record_id, $shortPaymentAvailableRecordIds, true)) {
                return false;
            }
            if (in_array($rfp->short_payment_decision, ['allowed', 'none'], true)) {
                return true;
            }
            if ($item->record->hasConfirmedRegistrationDocuments()) {
                return true;
            }
            return $item->registrationDocumentsComplete()
                && ($item->registrationDocumentsVerified() || in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true));
        })
        ->pluck('lto_record_id')->unique()->values()->all();
    $hasPendingShortPaymentOnReg = $rfp->request_type === 'LTO Registration Fees'
        && ($rfp->short_payment_decision === 'allowed'
            || $rfp->items->contains(fn ($item) => in_array(strtoupper(trim((string) ($item->record?->status ?? ''))), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)));

    $vehicleItems = $rfp->items
        ->filter(fn($item) => $item->record !== null || !empty($item->unit_snapshot))
        ->values();
    $selectedRecordId = filter_var(request()->query('record_id'), FILTER_VALIDATE_INT);
    $selectedImportedAsRegistered = $selectedRecordId !== false && $rfp->items->contains(
        fn ($item) => (int) $item->lto_record_id === $selectedRecordId && $item->record?->wasImportedClosed()
    );
    $requestBranch = $rfp->rate_snapshot['branch'] ?? $vehicleItems->map(fn ($item) => $item->unit_snapshot['branch'] ?? $item->record?->branch)->filter()->unique()->implode(', ');
    $requestConvenienceFee = (float) ($rfp->convenience_fee ?? 0);
    $hasRequestConvenienceFee = $rfp->request_type === 'LTO Fees - Short Payment'
        ? (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' || $requestConvenienceFee > 0)
        : (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' && $requestConvenienceFee > 0);
    $processingChannel = $rfp->rate_snapshot['processing_channel']
        ?? (\App\Services\RfpRates::isThirdPartyPayee($rfp->check_pay_to, (string) $rfp->from_region, $rfp->brand) || str_contains(strtoupper($rfp->liaison_officer ?? ''), 'REHISTRO') ? 'Rehistro PH' : 'Gateway Liason');
    $isRehistro = $processingChannel === 'Rehistro PH';
    $itemsSubtotal = (float) $rfp->items->sum('amount');
    $isShortPaymentRfp = $rfp->request_type === 'LTO Fees - Short Payment';
    $shortPaymentRows = $isShortPaymentRfp
        ? \App\Support\VehicleOtherRequestDetails::shortPaymentScheduleRows($rfp)
        : collect();
    $additionalFeeItems = $rfp->registrationAdditionalFeeItems();
    $plateOnlyItems = $additionalFeeItems->filter(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request', 'Plate Ending'], true))->values();
    $balancePlateItems = $additionalFeeItems->filter(fn ($item) => $item->short_type === 'Balance Plate')->values();
    $penaltyItems = $additionalFeeItems->filter(fn ($item) => in_array($item->short_type, ['Penalty', 'Penalty Fees', 'Fees & Penalties'], true))->values();
    $otherAdditionalFeeItems = $additionalFeeItems->reject(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request', 'Plate Ending', 'Balance Plate', 'Penalty', 'Penalty Fees', 'Fees & Penalties'], true))->values();

    $rawWords = strtoupper(trim((string) ($rfp->amount_in_words ?: \App\Services\RfpRates::amountInWords((float) $rfp->total_amount))));
    [$amountLine1, $amountLine2, $amountLine3] = \App\Services\RfpRates::splitAmountInWords($rawWords);

    $accountRows = [];
    if (!empty($rfp->rate_snapshot['account_rows']) && is_array($rfp->rate_snapshot['account_rows'])) {
        foreach ($rfp->rate_snapshot['account_rows'] as $row) {
            if (is_array($row)) {
                $accountRows[] = [
                    'account_no' => $displayText($row['account_no'] ?? ''),
                    'description' => $displayText($row['description'] ?? ''),
                    'amount' => $row['amount'] ?? '',
                ];
            }
        }
    } else {
        $firstWithAccNo = $rfp->items->first(fn($item) => trim((string) ($item->account_number ?? '')) !== '');
        $accountRows[] = [
            'account_no' => $displayText($firstWithAccNo?->account_number ?? ''),
            'description' => '',
            'amount' => number_format((float) $rfp->total_amount, 2),
        ];
    }
@endphp
@php
    $companionRfpSections = collect($companionRfpSections ?? []);
    $rfpModalId = $rfpModalId ?? 'rfp-document-modal';
    $rfpModalTitleId = $rfpModalId.'-title';
    $hideHeaderActions = $hideHeaderActions ?? false;
@endphp
<div class="rfp-page">
    @unless($hideHeaderActions)
    <div class="rfp-page-heading">
        @unless($embedded)
        <div>
            <h1>Request for Payment - {{ $rfp->request_series_code ?: $rfp->rfp_number }}</h1>
        </div>
        @endunless
        <div class="rfp-actions" style="margin-left:auto;justify-content:flex-end">
            @unless($embedded)
                <a href="{{ route('lto.index') }}" class="btn btn-secondary" data-rfp-table-back>&larr; Back</a>
            @endunless
            @include('rfp._header-actions', [
                'rfp' => $rfp,
                'shortPaymentAvailableRecordIds' => $shortPaymentAvailableRecordIds ?? [],
                'companionRfpSections' => $companionRfpSections,
                'transmittalPrintableEntries' => $transmittalPrintableEntries ?? [],
            ])
        </div>
    </div>
    @endunless
    <x-transfer-ongoing-notice :target="$rfp" />
    @unless($skipRegistrationDocuments ?? false)
        @include('rfp._registration-documents')
    @endunless
    @if($canViewRequestFees)
    @include('rfp._document-modal', [
        'modalRfp' => $rfp,
        'modalId' => $rfpModalId,
        'modalTitleId' => $rfpModalTitleId,
    ])
    @foreach($companionRfpSections as $companionSection)
        @php
            $companionRfp = $companionSection['rfp'];
            $companionModalId = 'rfp-document-modal-'.$companionRfp->id;
        @endphp
        @include('rfp._document-modal', [
            'modalRfp' => $companionRfp,
            'modalId' => $companionModalId,
            'modalTitleId' => $companionModalId.'-title',
        ])
    @endforeach
    @once
    <script>
    (() => {
        const modal = document.getElementById('rfp-document-modal');
        const modals = typeof document.querySelectorAll === 'function'
            ? [...document.querySelectorAll('[data-rfp-document-modal]')]
            : [];
        if (!modals.length && modal) modals.push(modal);
        if (!modals.length) return;

        const bindRfpModal = currentModal => {
            const openSelector = currentModal.id ? `[data-rfp-document-open="${currentModal.id}"]` : '[data-rfp-document-open]';
            const openButton = document.querySelector(openSelector) || (currentModal === modal ? document.querySelector('[data-rfp-document-open]') : null);
            if (!openButton || currentModal.dataset.rfpModalBound === '1') return;
            currentModal.dataset.rfpModalBound = '1';

            const closeButtons = currentModal.querySelectorAll('[data-rfp-document-close]');
            const orientationToggle = currentModal.querySelector('[data-rfp-orientation-toggle]');
            const orientationLabel = currentModal.querySelector('[data-rfp-orientation-label]');
            const modalCard = currentModal.querySelector('.rfp-document-modal-card');
            const documentPaper = currentModal.querySelector('.rfp-document');
            const exportLink = currentModal.querySelector('[data-rfp-export-link]');
            const printLink = currentModal.querySelector('[data-rfp-print-link]');
            let isLandscape = false;

            const toggleClass = (el, cls, active) => {
                if (!el?.classList) return;
                if (active) el.classList.add(cls);
                else el.classList.remove(cls);
            };
            const syncOrientation = () => {
                if (orientationToggle) {
                    orientationToggle.setAttribute('aria-pressed', String(isLandscape));
                    toggleClass(orientationToggle, 'is-landscape-active', isLandscape);
                }
                if (orientationLabel) orientationLabel.textContent = isLandscape ? 'Portrait' : 'Landscape';
                toggleClass(modalCard, 'is-landscape', isLandscape);
                toggleClass(documentPaper, 'is-landscape', isLandscape);
                [exportLink, printLink].forEach(link => {
                    if (!link || typeof link.getAttribute !== 'function') return;
                    const base = link.dataset?.baseUrl || link.getAttribute('href') || '';
                    if (!base) return;
                    try {
                        const url = new URL(base, window.location.origin);
                        if (isLandscape) url.searchParams.set('orientation', 'landscape');
                        else url.searchParams.delete('orientation');
                        link.setAttribute('href', url.toString());
                    } catch {
                        link.setAttribute('href', isLandscape ? `${base}${base.includes('?') ? '&' : '?'}orientation=landscape` : base);
                    }
                });
                const styleId = `rfpModalOrientationPrintStyle-${currentModal.id || 'default'}`;
                let styleEl = document.getElementById(styleId);
                if (isLandscape) {
                    if (!styleEl && typeof document.createElement === 'function' && document.head) {
                        styleEl = document.createElement('style');
                        styleEl.id = styleId;
                        document.head.appendChild(styleEl);
                    }
                    if (styleEl) {
                        styleEl.textContent = '@media print { @page rfp-landscape { size: A4 landscape; margin: 10mm 12mm; } .rfp-document.is-landscape .rfp-page-break { page: rfp-landscape; } }';
                    }
                } else {
                    styleEl?.remove?.();
                }
            };

            orientationToggle?.addEventListener('click', () => {
                isLandscape = !isLandscape;
                syncOrientation();
            });

            const open = () => {
                currentModal.classList.add('open');
                openButton.setAttribute('aria-expanded', 'true');
                currentModal.querySelector('[data-rfp-document-close]')?.focus();
            };
            const close = () => {
                currentModal.classList.remove('open');
                openButton.setAttribute('aria-expanded', 'false');
                openButton.focus();
            };

            openButton.addEventListener('click', open);
            closeButtons.forEach(button => button.addEventListener('click', close));
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape' && currentModal.classList.contains('open')) close();
            });
        };

        modals.forEach(bindRfpModal);
    })();
    </script>
    @endonce
    @endif
    @if($canViewRequestFees && !$embedded)
    @if($rfp->request_type === 'LTO Fees - Short Payment')
        <div class="rfp-section rfp-vehicle-details">
            <div class="rfp-section-body"><h2 class="rfp-section-title" style="margin-bottom:4px">Short Payment Items &amp; Particulars</h2></div>
            <div class="table-responsive">@include('rfp._short-payment-items')</div>
        </div>
    @endif
    @foreach($companionRfpSections as $companionSection)
        @php $companionRfp = $companionSection['rfp']; @endphp
        @if($companionRfp->request_type === 'LTO Fees - Short Payment')
            <div class="rfp-section rfp-vehicle-details">
                <div class="rfp-section-body" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
                    <h2 class="rfp-section-title" style="margin-bottom:0">Short Payment Items &amp; Particulars &middot; {{ $companionRfp->request_series_code ?: $companionRfp->rfp_number }}</h2>
                    <div class="rfp-actions">
                        @if($companionRfp->status === 'Cancelled')
                            <span class="badge rfp-status-cancelled">Short Payment Cancelled</span>
                        @endif
                        @include('transfers._transfer-modal', ['rfp' => $companionRfp])
                        @include('admin._request-controls', ['rfp' => $companionRfp, 'showRemoval' => true])
                    </div>
                </div>
                <div class="table-responsive">@include('rfp._short-payment-items', ['rfp' => $companionRfp])</div>
            </div>
        @endif
    @endforeach
    @if($rfp->rate_snapshot && $vehicleItems->isEmpty())
        @include('rfp._fee-summary', ['rfp' => $rfp])
    @endif
    @include('rfp._admin-undo-archive')
    @if($vehicleItems->isNotEmpty() && !$selectedImportedAsRegistered)
        @include('rfp._included-vehicles')
    @endif
    @endif
    @unless($embedded)
        @include('components.accepted-document-mismatch-modal')
    @endunless
</div>
