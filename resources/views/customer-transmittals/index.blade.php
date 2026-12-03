@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/unified-processing.css') }}?v={{ filemtime(public_path('css/unified-processing.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
@endpush

@section('content')
@php
    $currentUser = auth()->user();
    $isCnc = $currentUser->isCNC();
    $isDealerViewer = $currentUser->isDealerPortalViewer();
    $isDealerUser = $currentUser->isDealers();
    $isLtoIndexViewer = $currentUser->isLtoUser() || $currentUser->isITAdmin();
    $transmittalLabel = $currentUser->transmittalLabel();
    $transmittalLabelPlural = $transmittalLabel.'s';
    $canPrepare = !$showForms && $canManage && $transmittalStatus !== 'transmitted';
    $canUpdateBankTransmittals = !$showForms && $isCnc && $transmittalStatus !== 'lto_pending' && $currentUser->can('confirm-bank-transmittal');
    $undoBankTransmittals = $transmittalStatus === 'transmitted';
    $canConfirmDealerReceipts = !$showForms && $isDealerUser && $currentUser->can('upload-dealer-receipt-documents');
    $dealerReceiptEligibleIds = $dealerReceiptEligibleIds ?? collect();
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
            <div class="unified-filter-primary unified-lto-filter-grid transmittal-lto-filter-grid {{ count($areas) === 0 ? 'transmittal-lto-filter-grid--no-area' : '' }} {{ $isDealerUser ? 'transmittal-lto-filter-grid--dealer' : '' }}">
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

                    @if(count($areas) > 0)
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
        <div class="table-card unified-table-card unified-table-card--vehicles {{ $savedTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" data-customer-transmittal-index data-transmittal-mode="units" data-user-id="{{ $currentUser->id }}" @if($savedTableWidth !== null) style="--lto-table-width: {{ $savedTableWidth }}px;" @endif>
            <div class="unified-table-heading">
                @if($canPrepare || $isLtoIndexViewer)
                    <div class="transmittal-group-controls" data-transmittal-group-controls data-preview-base-url="{{ route('customer-transmittals.create', ['configure' => true]) }}">
                        <label class="transmittal-group-label" for="transmittalGroupDestination">
                            <select id="transmittalGroupDestination" class="form-control form-control-sm" data-transmittal-group-destination data-auto-filter="true" aria-label="Filter and select transmittal group destination">
                                <option value="" @selected($typeFilter === '')>All</option>
                                <option value="cash" @selected($typeFilter === 'cash')>Dealer</option>
                                <option value="financing" @selected($typeFilter === 'financing')>CNC</option>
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
                            data-bank-transmittal-completed="{{ $undoBankTransmittals ? 'false' : 'true' }}">
                            {{ $undoBankTransmittals ? 'Undo Bank Transmittal' : 'Confirm Bank Transmittal' }}<span data-bank-transmittal-selected-count></span>
                        </button>
                    </div>
                @elseif($canConfirmDealerReceipts)
                    <div class="transmittal-group-controls" data-dealer-receipt-controls>
                        <button type="button" class="btn btn-primary btn-sm" data-dealer-receipt-open aria-haspopup="dialog" aria-controls="dealer-receipt-confirm-modal" disabled>
                            <span data-dealer-receipt-open-label>Confirm Received by Customer</span><span data-dealer-receipt-selected-count></span>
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
                                    <input type="checkbox" data-bank-transmittal-select-all aria-label="Select all available Bank Transmittal vehicles on this page" disabled>
                                @elseif($canConfirmDealerReceipts)
                                    <input type="checkbox" data-dealer-receipt-select-all aria-label="Select all available vehicles to confirm received by customer on this page" disabled>
                                @else
                                    #
                                @endif
                            </th>
                            @foreach($vehicleFields as $field => $definition)
                                @include('lto._sortable-header')
                                @if($field === 'cs_no')
                                    <th scope="col" data-vehicle-documents data-export-ignore>Transmitted Documents</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($units as $rec)
                            @php
                                $baseSelectable = $canPrepare && $rec->transmittal_selectable;
                                $isDocumentScopedRecord = $rec->usesDocumentScopedTransmittal();
                                $dealerInitialReady = $baseSelectable && $rec->customer_transmittal_id === null;
                                $cncIndependentReady = $baseSelectable && (float) ($rec->outstanding_balance ?? 0) > 0 && $rec->isReadyForOriginalCrTransmittal();
                                $allReadyFollowUps = $baseSelectable ? $rec->readyDocumentFollowUpPlans() : [];
                                $dealerFollowUps = array_filter($allReadyFollowUps, fn (array $plan) => ($plan['destination'] ?? '') === 'dealer');
                                $cncFollowUps = array_filter($allReadyFollowUps, fn (array $plan) => ($plan['destination'] ?? '') === 'cnc');
                                $plateReady = $baseSelectable && !$isDocumentScopedRecord && $rec->isReadyForPhysicalPlateTransmittal();

                                if ($typeFilter === \App\Models\CustomerTransmittal::TYPE_FINANCING) {
                                    $readyFollowUps = $cncFollowUps;
                                    $selectable = $cncIndependentReady || $readyFollowUps !== [];
                                    $isDealerInitialCheckbox = false;
                                } elseif ($typeFilter === \App\Models\CustomerTransmittal::TYPE_CASH) {
                                    $readyFollowUps = $dealerInitialReady ? [] : $dealerFollowUps;
                                    $selectable = $dealerInitialReady || $readyFollowUps !== [] || $plateReady;
                                    $isDealerInitialCheckbox = $dealerInitialReady;
                                } else {
                                    $readyFollowUps = $dealerInitialReady ? [] : $allReadyFollowUps;
                                    $selectable = $baseSelectable;
                                    $isDealerInitialCheckbox = $dealerInitialReady;
                                }

                                $isDocumentFollowUp = !$isDealerInitialCheckbox && $readyFollowUps !== [];
                                $primaryFollowUpType = $isDocumentFollowUp ? array_key_first($readyFollowUps) : null;
                                $primaryFollowUpPlan = $primaryFollowUpType ? $readyFollowUps[$primaryFollowUpType] : null;
                                $checkboxStage = ($isDocumentFollowUp || ($plateReady && !$isDealerInitialCheckbox)) ? 'follow_up' : 'initial';
                                $checkboxType = match (true) {
                                    $isDocumentFollowUp && count($readyFollowUps) > 1 => 'follow_up_dual',
                                    $isDocumentFollowUp => $primaryFollowUpType,
                                    $plateReady && !$isDealerInitialCheckbox => \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE,
                                    default => strtolower(trim((string) $rec->transmittal_type)) ?: \App\Models\CustomerTransmittal::TYPE_CASH,
                                };
                                $checkboxDestination = match (true) {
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
                                $linkedTransmittals = collect([
                                    $rec->customerTransmittal,
                                    $rec->orCrTransmittal,
                                    $rec->originalCrTransmittal,
                                    $rec->physicalPlateTransmittal,
                                ])->filter(fn ($form) => $form && $linkedFormIds->has($form->id))->unique('id')->values();
                                $rowVehicleSection = ($isCnc || $isDealerViewer) ? 'vehicle' : 'transmittal';
                                $rowDisplayCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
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
                            <tr id="transmittal-unit-{{ $rec->id }}" data-row-kind="unit" data-record-id="{{ $rec->id }}" data-row-href="{{ $rowViewUrl }}" tabindex="0" aria-label="View vehicle {{ $rowDisplayCsNo }}">
                                <td data-export-ignore data-unit-selection-cell>
                                    <span class="unified-row-resizer" data-row-resizer data-export-content-ignore hidden tabindex="0" role="separator" aria-orientation="horizontal" aria-label="Resize row for vehicle {{ $rec->cs_no }}" aria-controls="transmittal-unit-{{ $rec->id }}" aria-valuemin="30" aria-valuemax="400" aria-valuenow="{{ $tablePreferences['row_heights'][(string) $rec->id] ?? $tablePreferences['row_height'] ?? 100 }}"></span>
                                    @if($selectable)
                                        <input type="checkbox" value="{{ $rec->id }}"
                                            data-transmittal-unit-box
                                            data-transmittal-stage="{{ $checkboxStage }}"
                                            data-transmittal-type="{{ $checkboxType }}"
                                            data-transmittal-destination="{{ $checkboxDestination }}"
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
                                        <input type="checkbox" value="{{ $rec->id }}" data-bank-transmittal-unit-box
                                            aria-label="Select vehicle {{ $rec->cs_no }} for Bank Transmittal">
                                    @elseif($dealerReceiptEligible)
                                        <input type="checkbox" value="{{ $rec->id }}"
                                            data-dealer-receipt-unit-box
                                            @disabled($dealerReceiptCompleted)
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
                                    <th scope="col" data-vehicle-documents data-export-ignore>Transmitted Documents</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($transmittals as $transmittal)
                            @php
                                $isTransmitted = $transmittal->isTransmitted();
                                $formDisplayStatus = $transmittal->displayStatus($currentUser);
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
                                    $formRowSection = ($isCnc || $isDealerViewer) ? 'vehicle' : 'transmittal';
                                    $formRowCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
                                    $formRowViewUrl = route('lto.show', array_filter([
                                        'record' => $rec,
                                        'section' => $formRowSection,
                                        'transmittal_id' => $transmittal->id,
                                        'from' => 'transmittals',
                                    ])).'#section-'.$formRowSection;
                                @endphp
                                <tr data-row-kind="unit"
                                    data-record-id="{{ $rec->id }}"
                                    data-row-href="{{ $formRowViewUrl }}"
                                    tabindex="0"
                                    aria-label="View vehicle {{ $formRowCsNo }}"
                                    data-transmittal-id="{{ $transmittal->id }}"
                                    data-transmittal-ref="{{ $transmittal->reference() }}"
                                    data-transmittal-header="{{ $transmittal->header() }}"
                                    data-transmittal-type="{{ $transmittal->type }}"
                                    data-transmittal-partial="{{ (!$isCnc && $isPartialForm) ? 'true' : 'false' }}"
                                    data-transmittal-status="{{ $formDisplayStatus === 'Transmitted' ? 'transmitted' : 'pending' }}"
                                    data-transmittal-status-label="{{ $formDisplayStatus === 'Transmitted' ? $statusOptions['transmitted'] : $formDisplayStatus }}"
                                    data-transmittal-count="{{ $linkedCount }}"
                                    data-transmittal-meta="{{ implode(' · ', $metaParts) }}"
                                    data-transmittal-show-url="{{ route('customer-transmittals.show', $transmittal) }}"
                                    data-transmittal-upload-url="{{ $canManage && !$isTransmitted && $transmittal->uploadBlocker() === null ? route('customer-transmittals.show', $transmittal).'#signedTransmittal' : '' }}"
                                    data-transmittal-print-url="{{ $canManage ? route('customer-transmittals.print', $transmittal) : '' }}"
                                    data-transmittal-preview-url="{{ $isTransmitted ? route('customer-transmittals.preview', $transmittal) : '' }}"
                                    data-transmittal-download-url="{{ $isTransmitted ? route('customer-transmittals.preview', [$transmittal, 'download' => 1]) : '' }}"
                                    data-transmittal-filename="{{ $isTransmitted ? ($transmittal->original_name ?: 'signed-transmittal.pdf') : '' }}"
                                    data-transmittal-audit="{{ $isTransmitted ? 'Uploaded by '.($transmittal->uploadedBy?->name ?: 'LTO team') : '' }}">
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
                                        'canManage' => $canManage,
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

<x-document-viewer context="lto" />

@push('scripts')
    <script src="{{ asset('js/lto-cell-scroll.js') }}?v={{ filemtime(public_path('js/lto-cell-scroll.js')) }}" defer></script>
    <script src="{{ asset('js/lto-physical-plate.js') }}?v={{ filemtime(public_path('js/lto-physical-plate.js')) }}" defer></script>
    <script src="{{ asset('js/lto-original-cr.js') }}?v={{ filemtime(public_path('js/lto-original-cr.js')) }}" defer></script>
    <script src="{{ asset('js/customer-transmittal-index.js') }}?v={{ filemtime(public_path('js/customer-transmittal-index.js')) }}" defer></script>
@endpush
@endsection
