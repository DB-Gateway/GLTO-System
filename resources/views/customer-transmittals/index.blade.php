@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/unified-processing.css') }}?v={{ filemtime(public_path('css/unified-processing.css')) }}">
@endpush
@pushOnce('styles', 'customer-transmittal-css')
    <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
@endPushOnce

@section('content')
@php
    $currentUser = auth()->user();
    $isCnc = $currentUser->isCNC();
    $isDealerViewer = $currentUser->isDealerPortalViewer();
    $isDealerUser = $currentUser->isDealers();
    $isLtoIndexViewer = $currentUser->isLtoUser() || $currentUser->isITAdmin();
    $transferredType = \App\Models\CustomerTransmittal::TYPE_TRANSFERRED;
    $transmittalWorkflow = app(\App\Services\CustomerTransmittalWorkflow::class);
    $transmittalLabel = $currentUser->transmittalLabel();
    $transmittalLabelPlural = $transmittalLabel.'s';
    $canPrepare = !$showForms && $canManage && $transmittalStatus !== 'transmitted';
    $canUpdateBankTransmittals = !$showForms && $isCnc && $transmittalStatus !== 'lto_pending' && $currentUser->can('confirm-bank-transmittal');
    $undoBankTransmittals = $transmittalStatus === 'transmitted';
    $canConfirmDealerReceipts = !$showForms && $isDealerUser && $currentUser->can('upload-dealer-receipt-documents');
    $dealerReceiptEligibleIds = $dealerReceiptEligibleIds ?? collect();
    $dealerReceiptAwaitingIds = $dealerReceiptAwaitingIds ?? $dealerReceiptEligibleIds;
    // Keep this page renderable for every transmittal entry point, including
    // destination areas after a transfer was rejected or cancelled.
    $rejectedTransferRetries = $rejectedTransferRetries ?? collect();
    $statusLabels = ['' => 'All Transmittal']
        + (($isCnc || $isDealerViewer) ? \App\Services\LtoRequestWorkflow::LTO_TRANSMITTAL_STATUS_LABELS : [])
        + \App\Services\LtoRequestWorkflow::TRANSMITTAL_STATUS_LABELS;
    $statusLabel = $statusLabels[$transmittalStatus] ?? 'All Transmittal';
    $rows = $showForms ? $transmittals : $units;
    $branchFilter = $branchFilter ?? '';
    $bankFilter = $bankFilter ?? '';
    $branches = $branches ?? [];
    $banks = $banks ?? [];
    $hasActiveFilters = $search !== ''
        || (!$showForms && $transmittalStatus !== '')
        || $typeFilter !== ''
        || $brandFilter !== ''
        || $branchFilter !== ''
        || $bankFilter !== ''
        || $areaFilter !== '';
    $columnCount = count($vehicleFields) + 2;
    $savedTableWidth = is_numeric($tablePreferences['table_width'] ?? null) ? max(360, min(3000, (int) $tablePreferences['table_width'])) : null;
    $savedTableHeight = is_numeric($tablePreferences['table_height'] ?? null) ? max(180, min(2000, (int) $tablePreferences['table_height'])) : null;
@endphp
<div class="unified-page">
    <div class="unified-heading">
        <div>
        </div>
    </div>

    @if($rejectedTransferRetries->isNotEmpty())
        <section class="table-card" aria-labelledby="rejectedTransferRetryTitle" style="margin-bottom:16px;">
            <div style="padding:16px 18px 10px;">
                <h2 id="rejectedTransferRetryTitle" class="rfp-section-title" style="margin:0 0 4px;">Rejected transfers ready for another area</h2>
                <p class="rfp-hint" style="margin:0;">Choose a new destination for an eligible vehicle whose previous transfer was rejected.</p>
            </div>
            <div class="table-responsive">
                <table class="gls-table lto-style-table">
                    <thead>
                        <tr>
                            <th scope="col">CS number</th>
                            <th scope="col">Previous transfer</th>
                            <th scope="col">Rejection reason</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rejectedTransferRetries as $rejectedTransfer)
                            @php $rejectedVehicle = $rejectedTransfer->vehicle; @endphp
                            <tr>
                                <td><span class="unified-cs-no">{{ filled($rejectedVehicle?->cs_no) ? mb_strtoupper((string) $rejectedVehicle->cs_no, 'UTF-8') : '-' }}</span></td>
                                <td>{{ $rejectedTransfer->from_area }} &rarr; {{ $rejectedTransfer->to_area }}</td>
                                <td>{{ filled($rejectedTransfer->response_notes) ? $rejectedTransfer->response_notes : 'No rejection reason was provided.' }}</td>
                                <td>
                                    @if($rejectedVehicle)
                                        <a class="btn btn-primary btn-sm" href="{{ route('transfers.index', ['status' => 'available', 'transfer_selected_record' => $rejectedVehicle->id]) }}">Transfer to Another Area</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <div class="toolbar-card unified-toolbar unified-toolbar--lto">
        <form method="GET" action="{{ route('customer-transmittals.index') }}" data-transmittal-filter-form>
            @if($showForms)
                <input type="hidden" name="view" value="forms">
            @endif
            @if(request()->filled('per_page'))
                <input type="hidden" name="per_page" value="{{ request('per_page') }}">
            @endif
            @if($isLtoIndexViewer && $typeFilter !== '')
                <input type="hidden" name="type" value="{{ $typeFilter }}">
            @endif
            @if(!$showForms && $transmittalStatus !== '')
                <input type="hidden" name="transmittal_status" value="{{ $preparingTransmittals ? 'for_transmittal' : $transmittalStatus }}">
            @endif
            @foreach(['sort_by', 'sort_order'] as $persistentFilter)
                @if(request()->filled($persistentFilter))
                    <input type="hidden" name="{{ $persistentFilter }}" value="{{ request($persistentFilter) }}">
                @endif
            @endforeach
            <div class="unified-filter-primary unified-lto-filter-grid transmittal-lto-filter-grid {{ count($areas) <= 1 ? 'transmittal-lto-filter-grid--no-area' : '' }} {{ $isDealerUser ? 'transmittal-lto-filter-grid--dealer' : '' }}">
                <div class="unified-search-label">
                    <label for="transmittalSearch">Search</label>
                    <div class="unified-search-control">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                        <input type="search" id="transmittalSearch" name="search" class="form-control" value="{{ $search }}" placeholder="{{ $isCnc && !$showForms ? 'CS no., customer, RFP series…' : 'CS no., customer, transmittal reference…' }}">
                    </div>
                </div>

                @unless($isDealerUser)
                    @if(!$isCnc && !$isLtoIndexViewer)
                    <label for="transmittalHeaderFilter">
                        Transmittal Type
                        <select id="transmittalHeaderFilter" name="type" class="form-control">
                            <option value="">All Transmittal Type</option>
                            <option value="cash" @selected($typeFilter === 'cash')>Dealer</option>
                            @if(!empty($hasPhysicalPlateOption))
                                <option value="physical_plate" @selected($typeFilter === 'physical_plate')>Physical Plate</option>
                            @endif
                        </select>
                    </label>
                    @endif

                    <label for="transmittalBrandFilter">
                        Brand
                        <select id="transmittalBrandFilter" name="brand" class="form-control">
                            <option value="">All Brands</option>
                            @foreach($brands as $brandOption)
                                <option value="{{ $brandOption }}" @selected($brandFilter === $brandOption)>{{ $brandOption }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label for="transmittalBranchFilter">
                        Branch
                        <select id="transmittalBranchFilter" name="branch" class="form-control">
                            <option value="">All Branches</option>
                            @foreach($branches as $branchOption)
                                <option value="{{ $branchOption }}" @selected(strcasecmp($branchFilter, $branchOption) === 0)>{{ $branchOption }}</option>
                            @endforeach
                        </select>
                    </label>

                    @if($isCnc)
                        <label for="transmittalBankFilter">
                            Bank
                            <select id="transmittalBankFilter" name="bank" class="form-control">
                                <option value="">All Banks</option>
                                @foreach($banks as $bankOption)
                                    <option value="{{ $bankOption }}" @selected(strcasecmp($bankFilter, $bankOption) === 0)>{{ $bankOption }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif

                    @if(count($areas) > 1)
                        <label for="transmittalAreaFilter">
                            Area
                            <select id="transmittalAreaFilter" name="area" class="form-control">
                                <option value="">All Areas</option>
                                @foreach($areas as $areaOption)
                                    <option value="{{ $areaOption }}" @selected($areaFilter === $areaOption)>{{ $areaOption }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                @endunless

                <div class="unified-filter-buttons">
                    <button type="submit" class="btn btn-primary">{{ $isDealerUser ? 'Search' : 'Filter' }}</button>
                    <a href="{{ route('customer-transmittals.index', $showForms ? ['view' => 'forms'] : []) }}" class="unified-reset" title="{{ $isDealerUser ? 'Reset search' : 'Reset search and filters' }}">Reset</a>
                </div>
            </div>
        </form>
    </div>

    @if($hasActiveFilters)
        <div class="filter-pill-bar unified-filter-summary">
            <span>
                Showing {{ number_format($rows->total()) }} {{ $showForms ? 'transmittal forms' : 'vehicles' }}
                @unless($showForms) · Transmittal Status: <strong>{{ $statusLabel }}</strong> @endunless
                @if($search !== '') · Search: <strong>{{ $search }}</strong> @endif
                @if($typeFilter !== '') · Destination: <strong>{{ match ($typeFilter) { 'cash' => 'Dealer', 'financing' => 'CNC', default => \App\Models\CustomerTransmittal::TYPES[$typeFilter] ?? ucfirst($typeFilter) } }}</strong> @endif
                @if($brandFilter !== '') · Brand: <strong>{{ $brandFilter }}</strong> @endif
                @if($branchFilter !== '') · Branch: <strong>{{ $branchFilter }}</strong> @endif
                @if($bankFilter !== '') · Bank: <strong>{{ $bankFilter }}</strong> @endif
                @if($areaFilter !== '') · Area: <strong>{{ $areaFilter }}</strong> @endif
            </span>
            <a href="{{ route('customer-transmittals.index', $showForms ? ['view' => 'forms'] : []) }}" class="clear-btn">&times; Clear filters</a>
        </div>
    @endif

    @if(!$showForms)
        <div class="table-card unified-table-card unified-table-card--vehicles {{ $savedTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" data-customer-transmittal-index data-transmittal-mode="units" data-transmittal-status="{{ $transmittalStatus }}" data-user-id="{{ $currentUser->id }}" @if($savedTableWidth !== null) style="--lto-table-width: {{ $savedTableWidth }}px;" @endif>
            <div class="unified-table-heading">
                @if($canConfirmDealerReceipts)
                    <div class="transmittal-group-controls" data-dealer-receipt-controls>
                        <button type="button" class="btn btn-primary btn-sm" data-dealer-receipt-open aria-haspopup="dialog" aria-controls="dealer-receipt-confirm-modal" disabled>
                            <span data-dealer-receipt-open-label>Confirm Received by Customer</span><span data-dealer-receipt-selected-count></span>
                        </button>
                    </div>
                @elseif($canPrepare || $isLtoIndexViewer)
                    <div class="transmittal-group-controls" data-transmittal-group-controls data-preview-base-url="{{ route('customer-transmittals.create', ['configure' => true]) }}">
                        <label class="transmittal-group-label" for="transmittalGroupDestination">
                            <select id="transmittalGroupDestination" class="form-control form-control-sm" data-transmittal-group-destination data-auto-filter="true" aria-label="Filter and select transmittal group destination">
                                <option value="" @selected($typeFilter === '')>All</option>
                                <option value="cash" @selected($typeFilter === 'cash')>Dealer</option>
                                <option value="financing" @selected($typeFilter === 'financing')>CNC</option>
                                <option value="{{ $transferredType }}" @selected($typeFilter === $transferredType)>Other LTO Dept.</option>
                            </select>
                        </label>
                        @if($canPrepare)
                            <a role="link" class="btn btn-primary btn-sm is-disabled" data-transmittal-group-prepare aria-disabled="true">
                                <span data-transmittal-group-prepare-label>Proceed Transmittal</span>
                                <span data-transmittal-selected-count></span>
                            </a>
                        @endif
                    </div>
                @elseif($canUpdateBankTransmittals)
                    <div class="transmittal-group-controls" data-bank-transmittal-controls>
                        <button type="button" class="btn {{ $undoBankTransmittals ? 'btn-secondary' : 'btn-primary' }} btn-sm" disabled
                            data-bank-transmittal-batch-url="{{ route('customer-transmittals.bank-transmittal.batch') }}"
                            data-bank-transmittal-completed="{{ $undoBankTransmittals ? 'false' : 'true' }}"
                            @unless($undoBankTransmittals) aria-haspopup="dialog" aria-controls="bank-transmittal-receipt-modal" @endunless>
                            {{ $undoBankTransmittals ? 'Undo Transmittal' : 'Confirm Transmittal' }}<span data-bank-transmittal-selected-count></span>
                        </button>
                    </div>
                @endif
                <div class="unified-table-tools">
                    <button type="button" class="btn btn-secondary btn-sm" data-reset-table hidden>Reset table</button>
                    <span class="unified-table-save-status" data-table-preferences-status role="status" aria-live="polite" hidden></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-retry-table-preferences hidden>Retry save</button>
                    <span class="unified-result-count">{{ number_format($units->total()) }} {{ $units->total() === 1 ? 'vehicle' : 'vehicles' }}</span>
                </div>
            </div>
            @if($canUpdateBankTransmittals)
                <p class="request-selection-hint unified-row-selection-message" data-transmittal-message role="status" aria-live="polite" hidden></p>
            @endif

            <div class="table-responsive {{ $savedTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedTableHeight !== null) style="--lto-table-height: {{ $savedTableHeight }}px;" @endif>
                <table class="gls-table unified-table" id="unifiedProcessingTable" data-table-reference="true"
                    data-resizable-columns data-resizable-table data-default-column-order="{{ json_encode(array_keys(\App\Support\VehicleFields::tableDefinitions())) }}"
                    data-preferences-url="{{ route('profile.lto-table-preferences.update') }}" data-table-preferences="{{ json_encode($tablePreferences) }}">
                    <thead>
                        <tr>
                            <th scope="col" data-export-ignore>
                                @if($canPrepare)
                                    <input type="checkbox" data-transmittal-select-all aria-label="Select all available vehicles of the same transmittal type on this page">
                                @elseif($canUpdateBankTransmittals)
                                    <input type="checkbox" data-bank-transmittal-select-all aria-label="Select all available Transmittal vehicles on this page" disabled>
                                @elseif($canConfirmDealerReceipts)
                                    <input type="checkbox" data-dealer-receipt-select-all aria-label="Select all available vehicles to confirm received by customer on this page" disabled>
                                @else
                                    #
                                @endif
                            </th>
                            @foreach($vehicleFields as $field => $definition)
                                @include('lto._sortable-header')
                                @if($field === 'cs_no')
                                    <th scope="col" data-vehicle-documents data-export-ignore>Transmittal Status</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($units as $rec)
                            @php
                                $hasActiveDestTransfer = $rec->hasActiveDestinationTransfer();
                                $isDestinationReturnContext = $hasActiveDestTransfer
                                    || $rec->isDestinationReturnedTransferViewer($currentUser)
                                    || ($typeFilter === $transferredType
                                        && $rec->hasReturnedTransfer()
                                        && $currentUser->canAccessArea((string) $rec->latestAcceptedTransferRequest?->to_area));
                                $readyToReturn = $canPrepare && $rec->transmittal_selectable && $currentUser->isLTOSupervisor()
                                    && $isDestinationReturnContext
                                    && ($hasActiveDestTransfer ? $rec->customer_transmittal_id === null : true)
                                    && $currentUser->canAccessArea((string) $rec->latestAcceptedTransferRequest?->to_area);
                                $transferOriginArea = $readyToReturn
                                    ? (string) \App\Services\RfpRates::canonicalArea((string) $rec->latestAcceptedTransferRequest->from_area)
                                    : '';
                                $isTransferredReturnCheckbox = $readyToReturn && in_array($typeFilter, ['', $transferredType], true);
                                $baseSelectable = $canPrepare && $rec->transmittal_selectable && $typeFilter !== $transferredType;
                                $isDocumentScopedRecord = $rec->usesDocumentScopedTransmittal();
                                $dealerInitialReady = $baseSelectable && $rec->customer_transmittal_id === null && !$isDestinationReturnContext;
                                $canPrepareCnc = !$isDestinationReturnContext;
                                $cncIndependentReady = $baseSelectable && $canPrepareCnc
                                    && (float) ($rec->outstanding_balance ?? 0) > 0 && $rec->isReadyForOriginalCrTransmittal();
                                $allReadyFollowUps = $baseSelectable ? $rec->readyDocumentFollowUpPlans() : [];
                                if (!$canPrepareCnc) {
                                    $allReadyFollowUps = array_filter($allReadyFollowUps, fn (array $plan) => ($plan['destination'] ?? '') !== 'cnc');
                                }
                                $dealerFollowUps = array_filter($allReadyFollowUps, fn (array $plan) => ($plan['destination'] ?? '') === 'dealer');
                                $cncFollowUps = array_filter($allReadyFollowUps, fn (array $plan) => ($plan['destination'] ?? '') === 'cnc');
                                $plateReady = $baseSelectable && !$isDocumentScopedRecord && $rec->isReadyForPhysicalPlateTransmittal();

                                if ($typeFilter === $transferredType) {
                                    $readyFollowUps = [];
                                    $selectable = $isTransferredReturnCheckbox;
                                    $isDealerInitialCheckbox = false;
                                } elseif ($typeFilter === \App\Models\CustomerTransmittal::TYPE_FINANCING) {
                                    $readyFollowUps = $cncFollowUps;
                                    $selectable = $cncIndependentReady || $readyFollowUps !== [];
                                    $isDealerInitialCheckbox = false;
                                } elseif ($typeFilter === \App\Models\CustomerTransmittal::TYPE_CASH) {
                                    $readyFollowUps = $dealerInitialReady ? [] : $dealerFollowUps;
                                    $selectable = $dealerInitialReady || $readyFollowUps !== [] || $plateReady;
                                    $isDealerInitialCheckbox = $dealerInitialReady;
                                } else {
                                    $readyFollowUps = ($dealerInitialReady || $isTransferredReturnCheckbox) ? [] : $allReadyFollowUps;
                                    $selectable = $baseSelectable || $isTransferredReturnCheckbox;
                                    $isDealerInitialCheckbox = $dealerInitialReady;
                                }

                                $isDocumentFollowUp = !$isDealerInitialCheckbox && !$isTransferredReturnCheckbox && $readyFollowUps !== [];
                                $primaryFollowUpType = $isDocumentFollowUp ? array_key_first($readyFollowUps) : null;
                                $primaryFollowUpPlan = $primaryFollowUpType ? $readyFollowUps[$primaryFollowUpType] : null;
                                $checkboxStage = ($isDocumentFollowUp || ($plateReady && !$isDealerInitialCheckbox && !$isTransferredReturnCheckbox)) ? 'follow_up' : 'initial';
                                $checkboxType = match (true) {
                                    $isTransferredReturnCheckbox => $transferredType,
                                    $isDocumentFollowUp && count($readyFollowUps) > 1 => 'follow_up_dual',
                                    $isDocumentFollowUp => $primaryFollowUpType,
                                    $plateReady && !$isDealerInitialCheckbox => \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE,
                                    default => strtolower(trim((string) $rec->transmittal_type)) ?: \App\Models\CustomerTransmittal::TYPE_CASH,
                                };
                                $checkboxDestination = match (true) {
                                    $isTransferredReturnCheckbox => $transferredType,
                                    $isDocumentFollowUp && count($readyFollowUps) === 1 => $primaryFollowUpPlan['destination'],
                                    $isDocumentFollowUp => 'dual',
                                    default => $rec->customerTransmittal?->type,
                                };
                                $readyFollowUpsJson = $isDocumentFollowUp
                                    ? json_encode(collect($readyFollowUps)->map(fn (array $plan, string $type) => [
                                        'type' => $type,
                                        'step' => $plan['step'],
                                        'destination' => $plan['destination'],
                                        'independent' => !empty($plan['independent']),
                                        'documents' => array_values($plan['documents']),
                                        'label' => implode(' + ', array_intersect_key(\App\Models\CustomerTransmittal::DOCUMENT_LABELS, array_flip($plan['documents']))),
                                    ])->all())
                                    : '';
                                $transmittal = $linkedFormIds->has($rec->physical_plate_transmittal_id) ? $rec->physicalPlateTransmittal : null;
                                $transmittal ??= $linkedFormIds->has($rec->original_cr_transmittal_id) ? $rec->originalCrTransmittal : null;
                                $transmittal ??= $linkedFormIds->has($rec->or_cr_transmittal_id) ? $rec->orCrTransmittal : null;
                                if (!$transmittal && $linkedFormIds->has($rec->customer_transmittal_id)) {
                                    $transmittal = $rec->customerTransmittal;
                                }
                                if (!$transmittal && $isDestinationReturnContext && $linkedFormIds->has($rec->transferred_transmittal_id)) {
                                    $transmittal = $rec->transferredTransmittal;
                                }
                                $linkedTransmittals = collect([
                                    $rec->customerTransmittal,
                                    $rec->orCrTransmittal,
                                    $rec->originalCrTransmittal,
                                    $rec->physicalPlateTransmittal,
                                ])->merge($isDestinationReturnContext ? $rec->activeTransferReturnForms() : collect())
                                    ->filter(fn ($form) => $form && $linkedFormIds->has($form->id))->unique('id')->values();
                                $rowVehicleSection = ($isCnc || $isDealerViewer) ? 'vehicle' : 'transmittal';
                                $rowDisplayCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
                                $rowBadgeStatus = app(\App\Services\LtoRequestWorkflow::class)->vehicleDisplayStatus($rec, $currentUser);
                                $rowViewUrl = route('lto.show', array_filter([
                                    'record' => $rec,
                                    'section' => $rowVehicleSection,
                                    'transmittal_id' => $transmittal?->id,
                                    'from' => 'transmittals',
                                ])).'#section-'.$rowVehicleSection;
                                $dealerReceiptEligible = $canConfirmDealerReceipts
                                    && $dealerReceiptEligibleIds->has($rec->id)
                                    && (!$rec->hasDealerPlateOnlyReceipt() || $rec->hasPhysicalPlateTransmitted());
                                $dealerReceiptCompleted = $dealerReceiptCompletedIds->has($rec->id);
                                $dealerReceiptAwaiting = $dealerReceiptAwaitingIds->has($rec->id);
                                $dealerReceiptModalUrl = $dealerReceiptEligible
                                    ? route('lto.show', array_filter([
                                        'record' => $rec,
                                        'section' => 'vehicle',
                                        'transmittal_id' => $transmittal?->id,
                                        'from' => 'transmittals',
                                        'modal' => 1,
                                    ]))
                                    : '';
                            @endphp
                            <tr id="transmittal-unit-{{ $rec->id }}" data-row-kind="unit" data-record-id="{{ $rec->id }}" data-row-href="{{ $rowViewUrl }}"
                                data-vehicle-display-status="{{ $rowBadgeStatus }}" tabindex="0" aria-label="View vehicle {{ $rowDisplayCsNo }}">
                                <td data-export-ignore data-unit-selection-cell>
                                    <span class="unified-row-resizer" data-row-resizer data-export-content-ignore hidden tabindex="0" role="separator" aria-orientation="horizontal" aria-label="Resize row for vehicle {{ $rec->cs_no }}" aria-controls="transmittal-unit-{{ $rec->id }}" aria-valuemin="30" aria-valuemax="400" aria-valuenow="{{ $tablePreferences['row_heights'][(string) $rec->id] ?? $tablePreferences['row_height'] ?? 100 }}"></span>
                                    @if($selectable)
                                        <input type="checkbox" value="{{ $rec->id }}"
                                            data-transmittal-unit-box
                                            data-transmittal-stage="{{ $checkboxStage }}"
                                            data-transmittal-type="{{ $checkboxType }}"
                                            data-transmittal-destination="{{ $checkboxDestination }}"
                                            @if($isTransferredReturnCheckbox) data-transfer-origin-area="{{ $transferOriginArea }}" @endif
                                            data-allows-dealer-initial="{{ $isDealerInitialCheckbox ? 'true' : 'false' }}"
                                            data-allows-cnc-independent="{{ $cncIndependentReady ? 'true' : 'false' }}"
                                            @if($readyFollowUpsJson !== '') data-ready-follow-ups="{{ $readyFollowUpsJson }}" @endif
                                            data-cs-no="{{ $rec->cs_no }}"
                                            data-customer="{{ $rec->customer }}"
                                            data-outstanding-balance="{{ (float) $rec->outstanding_balance }}"
                                            data-has-outstanding="{{ (float) $rec->outstanding_balance > 0 ? 'true' : 'false' }}"
                                            data-has-original-cr="{{ $rec->has_original_cr ? 'true' : 'false' }}"
                                            data-has-physical-plate="{{ $rec->has_physical_plate ? 'true' : 'false' }}"
                                            aria-label="Select vehicle {{ $rec->cs_no }} for {{ strtolower($transmittalLabel) }}">
                                    @elseif($canUpdateBankTransmittals && ($undoBankTransmittals
                                        ? $rec->hasBankTransmittalCompleted()
                                        : !$rec->hasBankTransmittalCompleted() && $rec->canConfirmCncTransmittalReceipt()))
                                        @php $cncBatchForm = $rec->cncSignedTransmittal() ?? $transmittal; @endphp
                                        <input type="checkbox" value="{{ $rec->id }}" data-bank-transmittal-unit-box
                                            data-cs-no="{{ $rowDisplayCsNo }}"
                                            data-customer="{{ $rec->customer }}"
                                            data-bank="{{ $rec->financing_company ?: '' }}"
                                            data-transmittal-id="{{ $cncBatchForm?->id ?: '' }}"
                                            data-transmittal-ref="{{ $cncBatchForm?->reference() ?: '' }}"
                                            data-bank-receipt-preview-url="{{ $cncBatchForm ? route('customer-transmittals.bank-receipt.preview', $cncBatchForm) : '' }}"
                                            data-bank-receipt-download-url="{{ $cncBatchForm ? route('customer-transmittals.bank-receipt.preview', [$cncBatchForm, 'download' => 1]) : '' }}"
                                            aria-label="Select vehicle {{ $rec->cs_no }} for Transmittal">
                                    @elseif($dealerReceiptEligible)
                                        <input type="checkbox" value="{{ $rec->id }}"
                                            data-dealer-receipt-unit-box
                                            @disabled($dealerReceiptCompleted || !$dealerReceiptAwaiting)
                                            data-cs-no="{{ $rowDisplayCsNo }}"
                                            data-customer="{{ $rec->customer }}"
                                            data-modal-url="{{ $dealerReceiptModalUrl }}"
                                            data-full-url="{{ $rowViewUrl }}"
                                            aria-label="Select vehicle {{ $rowDisplayCsNo }} to confirm received by customer">
                                    @else
                                        <span class="transmittal-flat-row-num">{{ $units->firstItem() + $loop->index }}</span>
                                    @endif
                                </td>
                                @include('customer-transmittals._unit-cells', [
                                    'rec' => $rec,
                                    'mode' => 'units',
                                    'transmittalStatus' => $transmittalStatus,
                                    'typeFilter' => $typeFilter,
                                    'transmittal' => $transmittal,
                                    'linkedTransmittals' => $linkedTransmittals,
                                    'canManage' => $canPrepare,
                                    'plateReady' => $plateReady,
                                    'readyFollowUps' => $readyFollowUps,
                                ])
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $columnCount }}" class="rfp-empty">
                                    <div class="lto-table-empty-state">
                                        @include('components.processing-icon', ['icon' => 'layers'])
                                        <strong>No {{ $statusLabel }} vehicles found</strong>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @include('lto._table-pagination', [
                'rows' => $units,
                'actionRoute' => route('customer-transmittals.index'),
                'pageSizeId' => 'transmittalUnitPageSize',
            ])
        </div>
    @else
        @php $flatRowIndex = 0; @endphp
        <div class="table-card unified-table-card unified-table-card--vehicles {{ $savedTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" data-customer-transmittal-index data-transmittal-mode="forms" @if($savedTableWidth !== null) style="--lto-table-width: {{ $savedTableWidth }}px;" @endif>
            <div class="unified-table-heading">
                @if($isLtoIndexViewer)
                    <div class="transmittal-group-controls" data-transmittal-group-controls>
                        <label class="transmittal-group-label" for="transmittalGroupDestination">
                            <select id="transmittalGroupDestination" class="form-control form-control-sm" data-transmittal-group-destination data-auto-filter="true" aria-label="Filter transmittal forms by destination">
                                <option value="" @selected($typeFilter === '')>All</option>
                                <option value="cash" @selected($typeFilter === 'cash')>Dealer</option>
                                <option value="financing" @selected($typeFilter === 'financing')>CNC</option>
                                <option value="{{ $transferredType }}" @selected($typeFilter === $transferredType)>Other LTO Dept.</option>
                            </select>
                        </label>
                    </div>
                @endif
                <div class="unified-table-tools">
                    <button type="button" class="btn btn-secondary btn-sm" data-reset-table hidden>Reset table</button>
                    <span class="unified-table-save-status" data-table-preferences-status role="status" aria-live="polite" hidden></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-retry-table-preferences hidden>Retry save</button>
                    <span class="unified-result-count">{{ number_format($transmittals->total()) }} {{ $transmittals->total() === 1 ? 'form' : 'forms' }}</span>
                    <a href="{{ route('customer-transmittals.index') }}" class="btn btn-secondary btn-sm">Transmittal Status</a>
                    <button type="button" class="unified-group-toggle-btn" data-toggle-transmittal-grouping aria-pressed="false" title="Group showing vehicles by {{ strtolower($transmittalLabel) }} form" aria-label="Group showing vehicles by {{ strtolower($transmittalLabel) }} form">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="M12 2 2 7l10 5 10-5-10-5Z"/>
                            <path d="m2 17 10 5 10-5"/>
                            <path d="m2 12 10 5 10-5"/>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="table-responsive {{ $savedTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedTableHeight !== null) style="--lto-table-height: {{ $savedTableHeight }}px;" @endif>
                <table class="gls-table unified-table" id="unifiedProcessingTable" data-table-reference="true"
                    data-resizable-columns data-resizable-table data-default-column-order="{{ json_encode(array_keys(\App\Support\VehicleFields::tableDefinitions())) }}"
                    data-preferences-url="{{ route('profile.lto-table-preferences.update') }}" data-table-preferences="{{ json_encode($tablePreferences) }}">
                    <thead>
                        <tr>
                            <th scope="col" data-export-ignore>#</th>
                            @foreach($vehicleFields as $field => $definition)
                                @include('lto._sortable-header')
                                @if($field === 'cs_no')
                                    <th scope="col" data-vehicle-documents data-export-ignore>Transmittal Status</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($transmittals as $transmittal)
                            @php
                                $isTransmitted = $transmittal->isTransmitted();
                                $canManageForm = $canManage && $transmittalWorkflow->canMutateForm($currentUser, $transmittal);
                                $formDisplayStatus = $transmittal->displayStatus($currentUser);
                                $formStatusLabel = match (true) {
                                    $formDisplayStatus === 'Transmitted' => $transmittal->isTransferred()
                                        ? 'Returned to '.($transmittal->document_plan['to_area'] ?? 'Origin').' LTO'
                                            : ($statusLabels['transmitted'] ?? 'Completed Transmittal'),
                                    default => $formDisplayStatus,
                                };
                                $isPartialForm = $transmittal->isPartial();
                                $linkedRecords = $transmittal->linkedRecords();
                                $linkedCount = $transmittal->isPhysicalPlate()
                                    ? ($transmittal->plate_records_count ?? $linkedRecords->count())
                                    : ($transmittal->records_count ?? $linkedRecords->count());
                                $metaParts = array_filter([
                                    'Prepared by '.($transmittal->prepared_by_name ?: 'LTO Staff'),
                                    $transmittal->created_at?->timezone('Asia/Manila')->format('M d, Y'),
                                    $transmittal->received_by ? 'Received by '.$transmittal->received_by : null,
                                ]);
                            @endphp
                            @foreach($linkedRecords as $rec)
                                @php
                                    $flatRowIndex++;
                                    $formRowSection = ($isCnc || $isDealerViewer) ? 'vehicle' : ($transmittal->isTransferred() ? 'transfer' : 'transmittal');
                                    $formRowCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
                                    $formRowViewUrl = route('lto.show', array_filter([
                                        'record' => $rec,
                                        'section' => $formRowSection,
                                        'transmittal_id' => $transmittal->id,
                                        'from' => 'transmittals',
                                    ])).'#section-'.$formRowSection;
                                    $canAccessFormBankReceipt = $isCnc && $transmittalWorkflow->canAccessBankTransmittal($currentUser, $transmittal);
                                    $canUploadFormBankReceipt = $canAccessFormBankReceipt && $transmittalWorkflow->canUploadBankReceipt($currentUser, $transmittal);
                                    $hasFormBankReceipt = $canAccessFormBankReceipt && $transmittal->hasBankReceipt();
                                @endphp
                                <tr data-row-kind="unit"
                                    data-record-id="{{ $rec->id }}"
                                    data-row-href="{{ $formRowViewUrl }}"
                                    tabindex="0"
                                    aria-label="View vehicle {{ $formRowCsNo }}"
                                    data-cs-no="{{ $formRowCsNo }}"
                                    data-customer="{{ $rec->customer }}"
                                    data-bank="{{ $rec->financing_company ?: '' }}"
                                    data-transmittal-id="{{ $transmittal->id }}"
                                    data-transmittal-ref="{{ $transmittal->reference() }}"
                                    data-transmittal-header="{{ $transmittal->header() }}"
                                    data-transmittal-type="{{ $transmittal->type }}"
                                    data-transmittal-partial="{{ (!$isCnc && $isPartialForm) ? 'true' : 'false' }}"
                                    data-transmittal-status="{{ $formDisplayStatus === 'Transmitted' ? 'transmitted' : 'pending' }}"
                                    data-transmittal-status-label="{{ $formStatusLabel }}"
                                    data-transmittal-count="{{ $linkedCount }}"
                                    data-transmittal-meta="{{ implode(' · ', $metaParts) }}"
                                    data-transmittal-show-url="{{ \App\Support\UnifiedShowUrl::forTransmittal($transmittal, user: auth()->user(), params: ['from' => 'transmittals']) }}"
                                    data-transmittal-upload-url="{{ $canManageForm && !$isTransmitted && $transmittal->uploadBlocker() === null ? \App\Support\UnifiedShowUrl::forTransmittal($transmittal, user: auth()->user(), params: ['from' => 'transmittals'], hash: '#signedTransmittal') : '' }}"
                                    data-transmittal-print-url="{{ $canManageForm ? route('customer-transmittals.print', $transmittal) : '' }}"
                                    data-transmittal-preview-url="{{ $isTransmitted ? route('customer-transmittals.preview', $transmittal) : '' }}"
                                    data-transmittal-download-url="{{ $isTransmitted ? route('customer-transmittals.preview', [$transmittal, 'download' => 1]) : '' }}"
                                    data-transmittal-filename="{{ $isTransmitted ? ($transmittal->original_name ?: 'signed-transmittal.pdf') : '' }}"
                                    data-transmittal-audit="{{ $isTransmitted ? 'Uploaded by '.($transmittal->uploadedBy?->name ?: 'LTO team') : '' }}"
                                    data-bank-receipt-batch-url="{{ $canUploadFormBankReceipt ? route('customer-transmittals.bank-transmittal.batch') : '' }}"
                                    data-bank-receipt-can-upload="{{ $canUploadFormBankReceipt ? 'true' : 'false' }}"
                                    data-bank-receipt-preview-url="{{ $hasFormBankReceipt ? route('customer-transmittals.bank-receipt.preview', $transmittal) : '' }}"
                                    data-bank-receipt-download-url="{{ $hasFormBankReceipt ? route('customer-transmittals.bank-receipt.preview', [$transmittal, 'download' => 1]) : '' }}"
                                    data-bank-receipt-filename="{{ $hasFormBankReceipt ? ($transmittal->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf') : '' }}"
                                    data-bank-receipt-audit="{{ $hasFormBankReceipt ? 'Uploaded by '.($transmittal->bankReceiptUploadedBy?->name ?: 'CNC team') : '' }}">
                                    <td data-export-ignore data-unit-selection-cell>
                                        <span class="unified-row-resizer" data-row-resizer data-export-content-ignore hidden tabindex="0" role="separator" aria-orientation="horizontal" aria-label="Resize row for vehicle {{ $rec->cs_no }}" aria-controls="transmittal-form-unit-{{ $rec->id }}" aria-valuemin="30" aria-valuemax="400" aria-valuenow="{{ $tablePreferences['row_heights'][(string) $rec->id] ?? $tablePreferences['row_height'] ?? 100 }}"></span>
                                        <span class="unified-group-badge-cell" data-group-badge-cell hidden></span>
                                        <span class="transmittal-flat-row-num" data-transmittal-flat-num>{{ $flatRowIndex }}</span>
                                    </td>
                                    @include('customer-transmittals._unit-cells', [
                                        'rec' => $rec,
                                        'mode' => 'forms',
                                        'typeFilter' => $typeFilter,
                                        'transmittal' => $transmittal,
                                        'canManage' => $canManageForm,
                                    ])
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="{{ $columnCount }}" class="rfp-empty">
                                    <div class="lto-table-empty-state">
                                        @include('components.processing-icon', ['icon' => 'send'])
                                        <strong>No {{ $transmittalLabelPlural }} found</strong>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @include('lto._table-pagination', [
                'rows' => $transmittals,
                'actionRoute' => route('customer-transmittals.index'),
                'pageSizeId' => 'transmittalFormsPageSize',
            ])
        </div>
    @endif
</div>

@if(($canUpdateBankTransmittals && !$undoBankTransmittals) || ($showForms && $isCnc && $currentUser->can('confirm-bank-transmittal')))
    <div class="gls-modal bank-transmittal-receipt-modal no-print" id="bank-transmittal-receipt-modal" data-bank-receipt-modal role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="bank-transmittal-receipt-modal-title" aria-describedby="bank-transmittal-receipt-footer-status">
        <div class="modal-card bank-transmittal-receipt-modal-card">
            <div class="modal-header bank-transmittal-receipt-modal-header">
                <div class="bank-transmittal-receipt-modal-heading">
                    <h3 class="modal-title" id="bank-transmittal-receipt-modal-title">Confirm Transmittal</h3>
                    <p class="bank-transmittal-receipt-modal-subtitle" data-bank-receipt-modal-subtitle>Select a vehicle to upload its scanned Transmittal Receipt.</p>
                </div>
                <button type="button" class="modal-close" data-bank-receipt-modal-close aria-label="Close Transmittal Receipt upload modal">&times;</button>
            </div>
            <div class="dealer-receipt-confirm-switcher bank-receipt-confirm-switcher" data-bank-receipt-switcher hidden>
                <button type="button" class="btn btn-secondary btn-sm" data-bank-receipt-prev aria-label="Previous selected vehicle">&larr; Prev</button>
                <div class="dealer-receipt-confirm-tabs bank-receipt-confirm-tabs" data-bank-receipt-tabs role="tablist" aria-label="Selected vehicles"></div>
                <span class="dealer-receipt-confirm-counter bank-receipt-confirm-counter" data-bank-receipt-counter></span>
                <button type="button" class="btn btn-secondary btn-sm" data-bank-receipt-next aria-label="Next selected vehicle">Next &rarr;</button>
            </div>
            <div class="modal-body bank-transmittal-receipt-modal-body">
                <div class="bank-receipt-upload-card" data-bank-receipt-drop-zone>
                    <div class="bank-receipt-upload-card-header">
                        <div class="bank-receipt-upload-card-heading">
                            <h4>Transmittal Receipt</h4>
                            <p class="bank-receipt-upload-card-meta" data-bank-receipt-modal-meta></p>
                        </div>
                        <span class="bank-receipt-required-badge" data-bank-receipt-modal-badge>Required</span>
                    </div>

                    <div class="bank-receipt-saved-info" data-bank-receipt-saved-info hidden></div>

                    <form action="{{ route('customer-transmittals.bank-transmittal.batch') }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" data-bank-receipt-modal-form novalidate>
                        @csrf
                        @method('PATCH')
                        <label for="bankTransmittalBatchReceiptFile" class="bank-receipt-drop-zone" data-bank-receipt-drop-label>
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                            <strong data-bank-receipt-file-name>Drag and drop a document</strong>
                            <span data-bank-receipt-file-hint>or choose a file to upload</span>
                            <span class="bank-receipt-drop-meta">PDF, JPG or PNG · Up to 10 MB</span>
                            <input type="file" name="bank_receipt" id="bankTransmittalBatchReceiptFile" class="bank-receipt-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required data-bank-receipt-modal-input>
                        </label>
                        <p class="rfp-registration-drop-hint" data-bank-receipt-modal-status role="status" aria-live="polite"></p>
                        <p class="rfp-registration-drop-error" data-bank-receipt-modal-error role="alert" hidden></p>
                        <div class="rfp-actions bank-receipt-modal-actions">
                            <button type="button" class="btn btn-secondary btn-sm" data-bank-receipt-modal-undo hidden disabled>Undo</button>
                            <button type="submit" class="btn btn-primary btn-sm" data-bank-receipt-modal-submit>Upload Transmittal Receipt</button>
                        </div>
                    </form>
                </div>
            </div>
            <div class="modal-footer dealer-receipt-confirm-footer bank-transmittal-receipt-modal-footer">
                <p id="bank-transmittal-receipt-footer-status" data-bank-receipt-footer-status role="status" aria-live="polite">Upload the scanned Transmittal Receipt for this vehicle.</p>
                <div class="dealer-receipt-confirm-actions">
                    <button type="button" class="btn btn-secondary btn-sm" data-bank-receipt-modal-close>Close</button>
                </div>
            </div>
        </div>
        <div id="bank-receipt-pending-uploads-bar" class="gls-save-all-floating no-print" data-bank-receipt-pending-bar role="region" aria-label="Selected transmittal receipts">
            <div class="gls-save-all-floating-header">
                <div class="gls-save-all-floating-summary">
                    <span class="gls-save-all-floating-badge" aria-hidden="true">✓</span>
                    <strong class="gls-save-all-floating-title" data-bank-receipt-pending-title>Receipts selected for upload (<span data-bank-receipt-pending-count>0</span>)</strong>
                </div>
                <button type="button" class="gls-save-all-floating-minimize" data-floating-save-all-minimize aria-expanded="true" aria-label="Minimize Save all panel" title="Minimize Save all panel">−</button>
            </div>
            <div class="gls-save-all-floating-actions">
                <button type="button" class="btn btn-primary btn-sm" style="font-weight:700;" data-bank-receipt-save-all-btn disabled>
                    Save all (<span data-bank-receipt-pending-count>0</span>)
                </button>
                <button type="button" class="btn btn-secondary btn-sm" style="background:#fff; color:#dc2626; border-color:#fca5a5;" data-bank-receipt-clear-all-btn>
                    Clear all staged
                </button>
            </div>
        </div>
    </div>
@endif

@if($canConfirmDealerReceipts)
    <div class="gls-modal dealer-receipt-confirm-modal no-print" id="dealer-receipt-confirm-modal" data-dealer-receipt-modal role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="dealer-receipt-confirm-title" aria-describedby="dealer-receipt-confirm-status">
        <div class="modal-card dealer-receipt-confirm-card">
            <div class="modal-header dealer-receipt-confirm-header">
                <div class="dealer-receipt-confirm-heading">
                    <h3 class="modal-title" id="dealer-receipt-confirm-title">Confirm Received by Customer</h3>
                    <p class="dealer-receipt-confirm-subtitle" data-dealer-receipt-subtitle>Select a vehicle to review and confirm customer receipt.</p>
                </div>
                <button type="button" class="modal-close" data-dealer-receipt-close aria-label="Close customer receiving modal">&times;</button>
            </div>
            <div class="dealer-receipt-confirm-switcher" data-dealer-receipt-switcher hidden>
                <button type="button" class="btn btn-secondary btn-sm" data-dealer-receipt-prev aria-label="Previous selected vehicle">&larr; Prev</button>
                <div class="dealer-receipt-confirm-tabs" data-dealer-receipt-tabs role="tablist" aria-label="Selected vehicles"></div>
                <span class="dealer-receipt-confirm-counter" data-dealer-receipt-counter></span>
                <button type="button" class="btn btn-secondary btn-sm" data-dealer-receipt-next aria-label="Next selected vehicle">Next &rarr;</button>
            </div>
            <div class="modal-body dealer-receipt-confirm-body">
                <div class="dealer-receipt-confirm-loading" data-dealer-receipt-loading hidden>
                    <span>Loading vehicle receiving section…</span>
                </div>
                <iframe data-dealer-receipt-frame name="dealer-receipt-confirm-frame" title="Confirm Received by Customer"></iframe>
            </div>
            <div class="modal-footer dealer-receipt-confirm-footer">
                <p id="dealer-receipt-confirm-status" data-dealer-receipt-status role="status" aria-live="polite"></p>
                <div class="dealer-receipt-confirm-actions">
                    <a href="#" class="btn btn-secondary btn-sm" data-dealer-receipt-full-link hidden>Open full page</a>
                    <button type="button" class="btn btn-secondary btn-sm" data-dealer-receipt-close>Close</button>
                </div>
            </div>
        </div>
    </div>
@endif

<div class="gls-modal no-print" id="selectTransmittalDestinationModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="selectTransmittalDestinationModalTitle" aria-describedby="selectTransmittalDestinationModalDescription">
    <div class="modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="selectTransmittalDestinationModalTitle">Select Transmittal type</h3>
            <button type="button" class="modal-close" data-select-transmittal-destination-close aria-label="Close transmittal type selection">&times;</button>
        </div>
        <div class="modal-body">
            <p id="selectTransmittalDestinationModalDescription" style="margin:0 0 12px;color:#475569;font-size:13.5px;line-height:1.45;">
                Choose which transmittal type you want to select all available vehicles for.
            </p>
            <div data-select-transmittal-destination-list style="display:flex;flex-direction:column;gap:8px;max-height:320px;overflow-y:auto;"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-select-transmittal-destination-close>Cancel</button>
        </div>
    </div>
</div>

<x-document-viewer context="lto" />

@push('scripts')
    <script src="{{ asset('js/lto-cell-scroll.js') }}?v={{ filemtime(public_path('js/lto-cell-scroll.js')) }}" defer></script>
    <script src="{{ asset('js/customer-transmittal-index.js') }}?v={{ filemtime(public_path('js/customer-transmittal-index.js')) }}" defer></script>
    <script src="{{ asset('js/lto-physical-plate.js') }}?v={{ filemtime(public_path('js/lto-physical-plate.js')) }}" defer></script>
    <script src="{{ asset('js/lto-original-cr.js') }}?v={{ filemtime(public_path('js/lto-original-cr.js')) }}" defer></script>
@endpush
@endsection
