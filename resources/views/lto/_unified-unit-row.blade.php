@php
    $isCncUser = auth()->user()->isCNC();
    $relatedRequests = $rec->relationLoaded('paymentRequests') ? $rec->paymentRequests->unique('id')->sortByDesc('id') : collect();
    $visibleRelatedRequests = $isCncUser
        ? $relatedRequests->filter(fn ($linked) => $linked->request_type === \App\Services\LtoRequestWorkflow::REGISTRATION)
        : $relatedRequests;
    $rowBadgeStatus = app(\App\Services\LtoRequestWorkflow::class)->vehicleDisplayStatus($rec, auth()->user());
    $rowTransferUrl = app(\App\Services\LtoRequestWorkflow::class)->transferStatusUrl($rec, auth()->user());
    $groupTransfer = $rec->activeTransferRequest ?? ($rec->latestTransferRequest?->isRejected() ? $rec->latestTransferRequest : null);
    $canRestartRegistrationForRejectedTransfer = $groupTransfer?->canStartRegistrationBy(auth()->user()) ?? false;
    $groupTransferStatusCategory = match($groupTransfer?->status) {
        \App\Models\AreaTransferRequest::STATUS_REJECTED => 'rejected',
        \App\Models\AreaTransferRequest::STATUS_CANCELLED => 'cancelled',
        default => 'awaiting-approval',
    };
    $hasUnresolvedTransfer = (bool) ($rec->rfp_transfer_pending ?? false) || $rec->isAwaitingTransfer() || strtoupper(trim((string) $rowBadgeStatus)) === 'FOR TRANSFER';
    $isForTransferRow = $hasUnresolvedTransfer && !$canRestartRegistrationForRejectedTransfer;
    $registrationSelectable = !$isForTransferRow && (bool) ($rec->rfp_selectable ?? false);
    $shortPaymentSelectable = !$hasUnresolvedTransfer && (bool) ($rec->rfp_short_payment_selectable ?? false);
    $requestSelectable = $registrationSelectable || $shortPaymentSelectable;
    $unitSelectable = $requestSelectable;
    $rowComposeType = $registrationSelectable ? 'registration' : 'short_payment';
    $showLtoTransmittals = $vehicleTable
        && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor() || auth()->user()->isLTOAdmin());
    $showDealerReceivingProgress = $vehicleTable
        && auth()->user()->isDealerPortalViewer()
        && $rec->customerTransmittal?->isTransmitted()
        && (\App\Services\LtoRequestWorkflow::isPendingTransmittalStatus($rowBadgeStatus)
            || in_array(strtoupper(trim((string) $rowBadgeStatus)), ['TRANSMITTED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'DONE'], true));

    $activeUnitStatus = strtolower((string) request('unit_status', ''));
    $activeRequestType = (string) request('request_type', '');

    $linkedStatusById = [];
    $linkedRequestsPayload = $relatedRequests->map(function ($linked) use (&$linkedStatusById, $rec) {
        $status = app(\App\Services\LtoRequestWorkflow::class)->requestDisplayStatus($linked, auth()->user());
        $rawStatusLabel = \App\Support\WorkflowStatusLabel::for($status);
        $statusLabel = $linkedStatusById[$linked->id] = strtoupper(trim((string) $rawStatusLabel)) === 'COMPLETED'
            ? 'Completed Transmittal'
            : $rawStatusLabel;
        $isShort = $linked->request_type === 'LTO Fees - Short Payment';
        $itemCount = $linked->items_count ?? $linked->items->count();
        return [
            'id' => $linked->id,
            'code' => $linked->request_series_code ?: $linked->rfp_number,
            'series' => $linked->request_series_code ?: $linked->rfp_number,
            'rfp_number' => $linked->rfp_number,
            'status' => $statusLabel,
            'status_slug' => strtolower(str_replace(' ', '-', (string) $status)),
            'type' => $linked->request_type,
            'type_short' => $isShort ? \App\Support\WorkflowStatusLabel::FOR_RFP_SHORT_PAYMENT : \App\Support\WorkflowStatusLabel::FOR_RFP_REGISTRATION,
            'is_short_payment' => $isShort,
            'items_count' => $itemCount,
            'amount' => auth()->user()->canViewRfpFees() && $linked->total_amount ? number_format((float) $linked->total_amount, 2) : null,
            'url' => \App\Support\UnifiedShowUrl::forRfp($linked, $rec, auth()->user()),
        ];
    })->values();

    $chosenRequest = null;
    if ($activeUnitStatus === 'short_payment' || $activeRequestType === \App\Services\LtoRequestWorkflow::SHORT_PAYMENT) {
        $chosenRequest = $linkedRequestsPayload->firstWhere('is_short_payment', true);
    } elseif (in_array($activeUnitStatus, ['completed_registration', 'for_request', 'completed', 'registered'], true) || $activeRequestType === \App\Services\LtoRequestWorkflow::REGISTRATION) {
        $chosenRequest = $linkedRequestsPayload->firstWhere('is_short_payment', false);
    }
    if (!$chosenRequest) {
        $chosenRequest = $linkedRequestsPayload->firstWhere('items_count', '>', 1) ?? $linkedRequestsPayload->first();
    }

    $viewSection = 'vehicle';
    $viewParams = ['record' => $rec, 'section' => 'vehicle'];
    if (!$isCncUser && !auth()->user()->isDealerPortalViewer()) {
        if ($transmittalStatus !== '') {
            $viewSection = 'transmittal';
            $viewParams['section'] = 'transmittal';
        } elseif (($scope === 'requests' || in_array($activeUnitStatus, ['for_approval', 'on_going', 'short_payment', 'registered', 'completed_registration'], true)) && $chosenRequest) {
            $viewSection = 'request';
            $viewParams['section'] = 'request';
            $viewParams['rfp_id'] = $chosenRequest['id'];
        }
    }
    $activeSpDraft = $rec->relationLoaded('activeShortPaymentDrafts') ? $rec->activeShortPaymentDrafts->sortByDesc('id')->first() : null;
    $vehicleViewUrl = route('lto.show', $viewParams).'#section-'.$viewSection;
    if ($activeUnitStatus === 'short_payment' && $activeSpDraft && auth()->user()->can('create-payment-requests')) {
        $draftIds = $activeSpDraft->relationLoaded('records')
            ? $activeSpDraft->records->pluck('id')->all()
            : [$rec->id];
        $vehicleViewUrl = route('lto.index', [
            'rfp_type' => 'short_payment',
            'compose_type' => 'short_payment',
            'record_ids' => $draftIds ?: [$rec->id],
            'sp_draft' => $activeSpDraft->token,
        ]);
    }
    $displayCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
    $exportDocumentStatuses = \App\Support\VehicleFields::exportDocumentStatuses($rec, auth()->user());
@endphp
<tr id="lto-vehicle-row-{{ $rec->id }}" data-row-kind="unit" data-record-id="{{ $rec->id }}"
    data-row-href="{{ $vehicleViewUrl }}"
    data-vehicle-display-status="{{ $rowBadgeStatus }}"
    data-can-view-request-section="{{ (!$isCncUser && !auth()->user()->isDealerPortalViewer()) ? 'true' : 'false' }}"
    tabindex="0"
    aria-label="View vehicle {{ $displayCsNo }}"
    data-primary-request-id="{{ $chosenRequest['id'] ?? '' }}"
    data-primary-request-code="{{ $chosenRequest['code'] ?? ($rec->request_series_code ?? '') }}"
    data-primary-request-type="{{ $chosenRequest['type_short'] ?? '' }}"
    data-linked-requests="{{ json_encode($linkedRequestsPayload) }}"
    data-transfer-group-code="{{ $groupTransfer?->request_series_code ?? '' }}"
    data-transfer-group-status="{{ $groupTransfer?->status ?? '' }}"
    data-transfer-group-status-category="{{ $groupTransfer ? $groupTransferStatusCategory : '' }}"
    data-transfer-group-from-area="{{ $groupTransfer?->from_area ?? '' }}"
    data-transfer-group-to-area="{{ $groupTransfer?->to_area ?? '' }}"
    data-export-or="{{ $exportDocumentStatuses['or'] }}"
    data-export-cr="{{ $exportDocumentStatuses['cr'] }}"
    data-export-cr-copy="{{ $exportDocumentStatuses['cr_copy'] }}"
    data-export-cr-original="{{ $exportDocumentStatuses['cr_original'] }}"
    data-export-physical-plate="{{ $exportDocumentStatuses['physical_plate'] }}"
    data-export-current-status="{{ auth()->user()->isDealerPortalViewer() && ($rowBadgeStatus === 'COMPLETED' || ($rowBadgeStatus === 'Transmitted' && $rec->dealerReceiptComplete())) ? 'Completed' : \App\Support\VehicleFields::exportRegistrationStatus($rec) }}" @class(['request-record-unavailable' => !$requestSelectable])>
    <td data-export-ignore data-unit-selection-cell>
        <span class="unified-row-resizer" data-row-resizer data-export-content-ignore hidden tabindex="0" role="separator" aria-orientation="horizontal" aria-label="Resize row for vehicle {{ $displayCsNo }}" aria-controls="lto-vehicle-row-{{ $rec->id }}" aria-valuemin="30" aria-valuemax="400" aria-valuenow="{{ $tablePreferences['row_heights'][(string) $rec->id] ?? $tablePreferences['row_height'] ?? 100 }}" title="Drag up or down to resize this row. Double-click or press Home to reset. Use Up/Down arrow keys (Shift for larger steps)."></span>
        <span class="unified-group-badge-cell" data-group-badge-cell data-export-content-ignore hidden></span>
        @if(auth()->user()->can('create-payment-requests'))
            <input type="checkbox" name="record_ids[]" value="{{ $rec->id }}" data-unit-select data-compose-type="{{ $rowComposeType }}"
                data-brand="{{ strtoupper(trim((string) $rec->brand)) }}"
                data-branch="{{ \App\Support\VehicleBranches::find($rec->branch)['branch'] ?? $rec->branch }}"
                data-area="{{ \App\Services\RfpRates::canonicalArea((string) $rec->region) }}"
                @if($vehicleTable)
                    data-registration-selectable="{{ $registrationSelectable ? 'true' : 'false' }}"
                    data-short-payment-selectable="{{ $shortPaymentSelectable ? 'true' : 'false' }}"
                    data-registration-reason="{{ $rec->rfp_unavailable_reason ?? ($rowBadgeStatus.' - unavailable for a registration request.') }}"
                    data-short-payment-reason="{{ $rec->rfp_short_payment_reason ?? 'Available for vehicles with a registration request (or closed import) and no active short-payment request.' }}"
                @endif
                aria-label="Select vehicle {{ $displayCsNo }}" @disabled(!$unitSelectable) @checked(in_array($rec->id, $composerIds ?? [], true))
                @if(!$unitSelectable) title="{{ $rowBadgeStatus }} - unavailable for a payment request" @endif>
        @endif
    </td>
    @php
        $otherRequestBuckets = \App\Support\VehicleOtherRequestDetails::forRecord($rec);
        $canViewUnitRequestFees = auth()->user()->canViewRfpFees();
    @endphp
    @foreach($vehicleFields as $field => $definition)
        @php
            $isOtherRequestField = \App\Support\VehicleOtherRequestDetails::isOtherRequestColumn($field);
            $value = $isOtherRequestField ? null : $rec->{$field};
            if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d');
        @endphp
        <td data-vehicle-field="{{ $field }}" @if($field === 'yana_status') data-export-ignore @endif>
            <div class="unified-cell-content">
                @if($isOtherRequestField)
                    @php
                        $bucketEntries = $otherRequestBuckets[$field]['entries'] ?? [];
                    @endphp
                    @if(empty($bucketEntries))
                        -
                    @else
                        @foreach($bucketEntries as $entry)
                            <div class="unified-other-request-entry" style="{{ !$loop->first ? 'margin-top:4px;padding-top:4px;border-top:1px solid #e2e8f0;' : '' }}">
                                @if($canViewUnitRequestFees)
                                    <div style="font-weight:700;font-variant-numeric:tabular-nums;">₱{{ number_format((float) $entry['amount'], 2) }}</div>
                                @endif
                                @if(filled($entry['detail']))
                                    <div class="unified-cell-note" style="color:#334155;">{{ $entry['detail'] }}</div>
                                @elseif(!$canViewUnitRequestFees)
                                    <div class="unified-cell-note">-</div>
                                @endif
                            </div>
                        @endforeach
                    @endif
                @elseif($field === 'customer')
                    <div class="unified-customer-line">
                        <span class="unified-customer-name">{{ filled($value) ? $value : '-' }}</span>
                    </div>
                    <div class="unified-row-group-slot" data-group-slot data-export-content-ignore></div>
                @elseif($field === 'cs_no')
                    <span class="unified-cs-no">{{ $displayCsNo }}</span>
                    @if($vehicleTable)
                        <div data-export-content-ignore>
                            @unless($isCncUser)
                                @if($rec->transfer_status === \App\Models\AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                    <div class="unified-cell-note">Transfer awaiting approval: {{ $rec->transfer_from_area }} &rarr; {{ $rec->transfer_to_area }}</div>
                                @elseif($rec->transfer_status === 'Transferred')
                                    <div class="unified-cell-note">Transferred from {{ $rec->transfer_from_area }}</div>
                                @elseif($rec->transfer_status === 'Rejected')
                                    <div class="unified-cell-note">Transfer Rejected</div>
                                @endif
                            @endunless
                        </div>
                    @endif
                @elseif($field === 'branch')
                    @php
                        $branchEntry = \App\Support\VehicleBranches::find($rec->branch);
                        $branchBrand = \App\Support\VehicleBrands::normalize($rec->brand);
                        $branchLabel = $branchEntry['label'] ?? $value;
                    @endphp
                    <strong>{{ filled($branchLabel) ? $branchLabel : '-' }}</strong>
                    <div class="unified-cell-note">{{ \App\Support\VehicleBranches::brandLabel($branchBrand) ?: '-' }}</div>
                @else
                    {{ filled($value) ? $value : '-' }}
                @endif
            </div>
        </td>
        @if($field === 'cs_no')
            @include('lto._unified-unit-documents')
        @endif
    @endforeach
</tr>
