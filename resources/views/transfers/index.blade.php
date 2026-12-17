@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ file_exists(public_path('css/rfp.css')) ? filemtime(public_path('css/rfp.css')) : time() }}">
<link rel="stylesheet" href="{{ asset('css/rfp-timeline.css') }}?v={{ file_exists(public_path('css/rfp-timeline.css')) ? filemtime(public_path('css/rfp-timeline.css')) : time() }}">
<link rel="stylesheet" href="{{ asset('css/unified-processing.css') }}?v={{ file_exists(public_path('css/unified-processing.css')) ? filemtime(public_path('css/unified-processing.css')) : time() }}">
<link rel="stylesheet" href="{{ asset('css/transfers.css') }}?v={{ file_exists(public_path('css/transfers.css')) ? filemtime(public_path('css/transfers.css')) : time() }}">
@endpush

@section('content')
@php
    $user = auth()->user();
    $userAreas = $user->accessibleAreas();
    $workflowService = app(\App\Services\LtoRequestWorkflow::class);
    $userAliases = $userAreas !== [] ? $workflowService->areasAliases($userAreas) : [];
    $isGlobalTransferUser = ($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess();
    $singleUserArea = !$isGlobalTransferUser && !$user->isCNC() && count($userAreas) === 1 ? $userAreas[0] : '';
    $activeTransferType = $transferType ?? strtolower(trim((string) request('transfer_type', '')));
    $activeTransferArea = $transferArea ?? trim((string) request('transfer_area', ''));
    $activeStatusFilter = $activeStatusFilter ?? match (strtolower(trim((string) request('status', '')))) {
        'available' => $activeTransferType === '' ? 'available' : 'all',
        'accepted', 'transferred' => 'accepted',
        'rejected' => 'rejected',
        'canceled', 'cancelled' => $activeTransferType === 'in' ? 'all' : 'canceled',
        'awaiting-approval', 'incoming' => 'awaiting-approval',
        default => 'all',
    };
    $isRegionalTransferUser = $singleUserArea !== '';
    $activeTab = $activeTransferType === 'in' && $activeStatusFilter === 'awaiting-approval' ? 'incoming' : 'history';
    $canRequestTransfers = $user->can('request-area-transfers');
    $canAcceptReturnCapability = $user->can('finish-lto-requests');
    $canAcceptReturnTransfers = $canAcceptReturnCapability && !empty($returnAcceptableTransferIds ?? []);
    $hasAnyReturnAcceptable = $canAcceptReturnCapability && ($canAcceptReturnTransfers || !empty($hasAnyReturnAcceptableTransfers ?? false));
    $canAcceptIncomingCapability = $user->can('transfer-area-requests');
    $canAcceptIncomingTransfers = $canAcceptIncomingCapability && !empty($incomingAcceptableTransferIds ?? []);
    $hasAnyIncomingAcceptable = $canAcceptIncomingCapability && ($canAcceptIncomingTransfers || !empty($hasAnyIncomingAcceptableTransfers ?? false));
    $showTransferActionButton = $canRequestTransfers || $canAcceptReturnTransfers || $canAcceptIncomingTransfers || $hasAnyIncomingAcceptable || ($canAcceptReturnCapability && $activeTransferType === 'in');
    $hasTransferCheckboxColumn = $canRequestTransfers || $canAcceptReturnTransfers || $canAcceptIncomingTransfers;
    $hasTransferableRowsOnPage = $canRequestTransfers && !empty($transferableVehicleIds ?? []);
    $hasIncomingDestinationTransferOnPage = $canAcceptIncomingTransfers || $transferEntries->getCollection()
        ->pluck('transfer')
        ->contains(fn ($transfer) => $transfer instanceof \App\Models\AreaTransferRequest
            && ! $transfer->isAwaitingReturnAcceptance()
            && ($isGlobalTransferUser || in_array(strtoupper((string) $transfer->to_area), $userAliases, true)));
    $defaultTransferActionMode = match (true) {
        $activeTransferType === 'in' && $canAcceptReturnTransfers => 'accept_return',
        $activeTransferType === 'in' && $hasIncomingDestinationTransferOnPage => 'accept_transfer',
        $activeTransferType === 'in' && $hasAnyReturnAcceptable => 'accept_return',
        $activeTransferType === 'in' && $canAcceptReturnCapability => 'accept_transfer',
        !$canRequestTransfers && $hasAnyReturnAcceptable => 'accept_return',
        !$canRequestTransfers && $canAcceptReturnCapability => 'accept_transfer',
        $activeStatusFilter === 'available' || $activeTransferType === 'out' => 'create_transfer',
        $canRequestTransfers && !$hasAnyReturnAcceptable && !$hasAnyIncomingAcceptable => 'create_transfer',
        $hasTransferableRowsOnPage && !$canAcceptReturnTransfers && !$hasAnyReturnAcceptable && !$canAcceptIncomingTransfers && !$hasAnyIncomingAcceptable => 'create_transfer',
        default => '',
    };
    $defaultTransferActionLabel = match ($defaultTransferActionMode) {
        'accept_return' => 'Transmit',
        'accept_transfer' => 'Accept',
        'create_transfer' => 'Create Transfer',
        default => 'Proceed with Transfer',
    };
    $defaultTransferActionControls = match ($defaultTransferActionMode) {
        'accept_return' => 'transferAcceptReturnForm',
        'accept_transfer' => 'transfer-incoming-accept-modal',
        default => 'ltoTransferModal',
    };
    $showAcceptScopeDropdown = $canAcceptIncomingCapability && $hasAnyIncomingAcceptable;
    $tablePreferences = $user->lto_table_preferences ?? ['column_widths' => [], 'row_height' => null, 'row_heights' => []];
    $transferTablePreferences = is_array($user->table_preferences['area-transfers'] ?? null) ? $user->table_preferences['area-transfers'] : [];
    $savedTransferTableWidth = is_numeric($transferTablePreferences['table_width'] ?? null) ? max(360, min(3000, (int) $transferTablePreferences['table_width'])) : null;
    $savedTransferTableHeight = is_numeric($transferTablePreferences['table_height'] ?? null) ? max(180, min(2000, (int) $transferTablePreferences['table_height'])) : null;
    $vehicleFields = \App\Support\VehicleFields::orderedTableDefinitions($tablePreferences['column_order'] ?? []);
    $transferColSpan = count($vehicleFields) + ($hasTransferCheckboxColumn ? 2 : 1);
    $transferColumnLayout = [
        'transfer' => ['width' => 280, 'minimum' => 240],
        'customer' => ['width' => 300, 'minimum' => 260],
        'cs_no' => ['width' => 260, 'minimum' => 240],
        'model' => ['width' => 220, 'minimum' => 180],
        'color' => ['width' => 150, 'minimum' => 140],
        'branch' => ['width' => 280, 'minimum' => 240],
        'plate_assignment' => ['width' => 240, 'minimum' => 220],
        'region' => ['width' => 190, 'minimum' => 180],
        'release_date' => ['width' => 180, 'minimum' => 160],
        'engine_no' => ['width' => 240, 'minimum' => 220],
        'chassis_no' => ['width' => 260, 'minimum' => 240],
        'mv_file_no' => ['width' => 240, 'minimum' => 220],
        'address' => ['width' => 360, 'minimum' => 320],
        'yana_status' => ['width' => 240, 'minimum' => 220],
    ];
@endphp

<div class="transfers-page">

    {{-- Page Header --}}
    <div class="transfers-page-header">
        <div></div>
        <div class="transfers-page-actions">
            <a href="{{ route('transfers.export', ['tab' => $activeTab]) }}" class="btn btn-secondary" id="transfersExportLink" data-loading-skip>Export</a>
        </div>
    </div>

    {{-- UNIFIED TRANSFERS TABLE (LTO-style filters + Transfer history & available vehicles + row quick actions) --}}
    <div id="historySection">
      <div class="unified-page transfer-history-page">
        <div class="toolbar-card unified-toolbar unified-toolbar--lto">
            <form id="historyFilterForm" method="GET" action="{{ route('transfers.index') }}">
                @foreach(['sort_by', 'sort_order', 'per_page'] as $persistentFilter)
                    @if(request()->filled($persistentFilter))<input type="hidden" name="{{ $persistentFilter }}" value="{{ request($persistentFilter) }}">@endif
                @endforeach
                <div class="unified-filter-primary unified-lto-filter-grid transfer-history-filter-grid">
                    <div class="unified-search-label">
                        <label for="historySearchInput">Search transfers</label>
                        <div class="unified-search-control">
                            @include('components.processing-icon', ['icon' => 'search'])
                            <input type="search" id="historySearchInput" class="form-control" name="search" value="{{ request('search') }}" maxlength="255" placeholder="CS no., customer, model, series, route…" autocomplete="off" aria-label="Search transfer history">
                        </div>
                    </div>
                    <label for="historyTransferTypeFilter">Transfer Type
                        <select id="historyTransferTypeFilter" class="form-control" name="transfer_type" data-user-area="{{ $isRegionalTransferUser ? $singleUserArea : '' }}">
                            <option value="" @selected($activeTransferType === '')>All Types</option>
                            <option value="in" @selected($activeTransferType === 'in')>Transfer In</option>
                            <option value="out" @selected($activeTransferType === 'out')>Transfer Out</option>
                        </select>
                    </label>
                    <label for="historyTransferAreaFilter">Transfer Area
                        <select id="historyTransferAreaFilter" class="form-control" name="transfer_area">
                            <option value="">All Areas</option>
                            @foreach($regions as $areaOption)
                                <option value="{{ $areaOption }}" @selected(strtoupper((string) $activeTransferArea) === strtoupper((string) $areaOption))>{{ $areaOption }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="historyStatusFilter">Transfer Status
                        <select id="historyStatusFilter" class="form-control" name="status">
                            <option value="" @selected($activeStatusFilter === 'all')>All Statuses</option>
                            @if($activeTransferType === '')
                                <option value="available" @selected($activeStatusFilter === 'available')>Available for Transfer</option>
                            @endif
                            @if($activeStatusFilter === 'awaiting-approval')
                                <option value="awaiting-approval" selected>Awaiting Approval</option>
                            @endif
                            <option value="accepted" @selected($activeStatusFilter === 'accepted')>Accepted</option>
                            <option value="rejected" @selected($activeStatusFilter === 'rejected')>Rejected</option>
                            @if($activeTransferType !== 'in')
                                <option value="canceled" @selected($activeStatusFilter === 'canceled')>Canceled</option>
                            @endif
                        </select>
                    </label>
                    <div class="unified-filter-buttons">
                        <button type="submit" class="btn btn-primary">Filter</button>
                        <a href="{{ route('transfers.index') }}" id="historyResetFiltersBtn" class="unified-reset" title="Reset search and filters">Reset</a>
                    </div>
                </div>
            </form>
        </div>

        <div class="table-card unified-table-card unified-table-card--vehicles {{ $savedTransferTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" id="transferHistoryTableCard" @if($savedTransferTableWidth !== null) style="--lto-table-width: {{ $savedTransferTableWidth }}px;" @endif>
            <div class="unified-table-heading">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    @if($showTransferActionButton)
                        @if($showAcceptScopeDropdown)
                            <select id="transferAcceptScopeSelect"
                                class="form-control transfer-accept-scope-select"
                                data-transfer-accept-scope
                                aria-label="Incoming transfer accept mode"
                                @if($defaultTransferActionMode !== 'accept_transfer') hidden @endif>
                                <option value="individual">Individual</option>
                                <option value="batch" @if(!($hasAnyIncomingBatchTransfers ?? false)) disabled @endif>Whole Batch</option>
                            </select>
                        @endif
                        <button type="button" class="btn btn-primary btn-sm" id="vehicleTransferPrepareBtn" data-transfer-prepare
                            data-current-page="{{ $transferEntries->currentPage() }}"
                            data-default-action-mode="{{ $defaultTransferActionMode }}"
                            data-default-action-label="{{ $defaultTransferActionLabel }}"
                            data-can-create-transfer="{{ $canRequestTransfers ? 'true' : 'false' }}"
                            data-can-accept-return="{{ $canAcceptReturnCapability ? 'true' : 'false' }}"
                            data-has-any-return="{{ $hasAnyReturnAcceptable ? 'true' : 'false' }}"
                            data-can-accept-incoming="{{ $canAcceptIncomingCapability ? 'true' : 'false' }}"
                            data-has-any-incoming="{{ $hasAnyIncomingAcceptable ? 'true' : 'false' }}"
                            data-has-any-incoming-batch="{{ ($hasAnyIncomingBatchTransfers ?? false) ? 'true' : 'false' }}"
                            data-active-transfer-type="{{ $activeTransferType }}"
                            data-active-status="{{ $activeStatusFilter }}"
                            aria-haspopup="dialog" aria-controls="{{ $defaultTransferActionControls }}" aria-expanded="false" disabled>
                            <span data-transfer-action-label>{{ $defaultTransferActionLabel }}</span><span data-transfer-selected-count></span>
                        </button>
                    @endif
                </div>
                <div class="unified-table-tools">
                    <span class="unified-result-count"><span id="historyResultCount">{{ number_format($transferEntries->total()) }}</span> records</span>
                    <button type="button" class="unified-group-toggle-btn" data-toggle-transfer-grouping aria-pressed="false" title="Group showing transfers by request series code" aria-label="Group showing transfers by request series code">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="M12 2 2 7l10 5 10-5-10-5Z"/>
                            <path d="m2 17 10 5 10-5"/>
                            <path d="m2 12 10 5 10-5"/>
                        </svg>
                    </button>
                </div>
            </div>

            @if($showTransferActionButton)
                <p class="request-selection-hint unified-row-selection-message" data-transfer-selection-message role="status" aria-live="polite" hidden></p>
            @endif

            <div class="table-responsive {{ $savedTransferTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedTransferTableHeight !== null) style="--lto-table-height: {{ $savedTransferTableHeight }}px;" @endif>
                <table class="gls-table unified-table lto-style-table" id="unifiedProcessingTable" data-table-key="area-transfers" data-table-label="Area transfers" data-resizable-columns data-resizable-table>
                    <thead>
                        <tr>
                            @if($hasTransferCheckboxColumn)
                                <th scope="col" data-export-ignore>
                                    <input type="checkbox" data-select-all-units aria-label="Select all available vehicles on this page for area transfer">
                                </th>
                            @endif
                            <th scope="col" data-sort-field="transfer" data-table-pinned data-export-ignore
                                data-default-width="{{ $transferColumnLayout['transfer']['width'] }}" data-min-width="{{ $transferColumnLayout['transfer']['minimum'] }}">Transfer</th>
                            @foreach($vehicleFields as $field => $definition)
                                @php
                                    $headerLabel = $field === 'yana_status' ? 'Status Uploaded' : $definition['label'];
                                    $exportLabel = $field === 'region'
                                        ? (\App\Support\VehicleFields::exportDefinitions()[$field]['label'] ?? null) : null;
                                    $activeSort = request('sort_by') === $field;
                                    $currentDirection = request('sort_order') ?: (request()->filled('sort_by') ? 'asc' : 'desc');
                                    $nextDirection = $activeSort && $currentDirection === 'asc' ? 'desc' : 'asc';
                                    $sortUrl = url()->current().'?'.http_build_query(array_merge(request()->except(['page', 'history_page', 'units_page']), [
                                        'sort_by' => $field,
                                        'sort_order' => $nextDirection,
                                    ]));
                                @endphp
                                <th scope="col" data-sort-field="{{ $field }}"
                                    data-default-width="{{ $transferColumnLayout[$field]['width'] ?? 220 }}" data-min-width="{{ $transferColumnLayout[$field]['minimum'] ?? 180 }}"
                                    @if($field === 'yana_status') data-export-ignore @elseif($exportLabel) data-export-value="{{ $exportLabel }}" @endif aria-sort="{{ $activeSort ? ($currentDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}">
                                    <a href="{{ $sortUrl }}" class="unified-sort-link" aria-label="Sort {{ $headerLabel }} {{ $nextDirection === 'asc' ? 'ascending' : 'descending' }}">
                                        <span>{{ $headerLabel }}</span>
                                        <span class="unified-sort-indicator" aria-hidden="true" data-export-content-ignore>{{ $activeSort ? ($currentDirection === 'asc' ? '↑' : '↓') : '↕' }}</span>
                                    </a>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody id="historyTableBody">
                        @forelse($transferEntries as $entry)
                            @php
                                $transfer = $entry['transfer'];
                                $v = $entry['vehicle'];
                                $rec = $v;
                                $rfp = $transfer?->paymentRequest;
                                $isTransferRow = $transfer !== null;
                                $isAwaitingReturn = $isTransferRow && $transfer->isAwaitingReturnAcceptance();
                                $isReturnAccepted = $isTransferRow && $transfer->isReturnAccepted();
                                $canAcceptReturnRow = $isTransferRow && in_array((int) $transfer->id, $returnAcceptableTransferIds ?? [], true);
                                $canAcceptIncomingRow = $isTransferRow && in_array((int) $transfer->id, $incomingAcceptableTransferIds ?? [], true);
                                $isIncomingRequest = $isTransferRow && (
                                    ($transfer->isAwaitingApproval() && ($isGlobalTransferUser || in_array(strtoupper((string) $transfer->to_area), $userAliases, true)))
                                    || ($isAwaitingReturn && ($isGlobalTransferUser || in_array(strtoupper((string) $transfer->from_area), $userAliases, true)))
                                );
                                $statusCategory = $isTransferRow ? match(true) {
                                    $isAwaitingReturn => 'awaiting-approval',
                                    $transfer->status === 'Accepted' => 'transferred',
                                    $transfer->status === 'Rejected' => 'rejected',
                                    $transfer->status === 'Cancelled' => 'cancelled',
                                    default => 'awaiting-approval',
                                } : 'available';
                                $searchIndex = $isTransferRow
                                    ? $transfer->searchIndex('history').' '.$transfer->searchIndex('incoming')
                                    : strtolower(trim(implode(' ', array_filter([$rec?->cs_no, $rec?->brand, $rec?->model, $rec?->customer, $rec?->region, $rec?->branch, $rec?->engine_no, $rec?->chassis_no, 'available']))));
                                $displayLocation = $v ? ($v->region ?: ($v->branch ?: 'Unassigned')) : ($transfer?->to_area ?: 'Unassigned');
                                $canonicalVehicleArea = $rec ? \App\Services\RfpRates::canonicalArea((string) ($rec->region ?: $rec->branch)) : '';
                                $isTransferableRow = $canRequestTransfers && $rec !== null && in_array((int) $rec->id, $transferableVehicleIds ?? [], true);
                                $displayCsNo = $rec && filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : ($rfp?->rfp_number ?: ($transfer ? 'REQ #'.$transfer->id : '-'));
                                $preservedSeriesCode = $rec?->request_series_code ?: ($transfer?->request_series_code ?? '');
                                $rowViewUrl = $rec
                                    ? route('lto.show', array_filter([
                                        'record' => $rec,
                                        'section' => $isTransferRow ? 'transfer' : 'vehicle',
                                        'transfer_id' => $transfer?->id,
                                        'from' => 'transfers',
                                    ])).($isTransferRow ? '#section-transfer' : '#section-vehicle')
                                    : ($transfer ? \App\Support\UnifiedShowUrl::forTransfer($transfer, $record ?? null, auth()->user(), ['from' => 'transfers']) : '#');
                                $rowViewLabel = 'View '.($isTransferRow ? 'transfer for '.$displayCsNo : ($rec ? 'vehicle '.$displayCsNo : 'transfer #'.$transfer?->id));
                                $transferModalUrl = $canAcceptIncomingRow
                                    ? ($rec
                                        ? route('lto.show', array_filter([
                                            'record' => $rec,
                                            'section' => 'transfer',
                                            'transfer_id' => $transfer->id,
                                            'from' => 'transfers',
                                            'modal' => 1,
                                        ]))
                                        : route('transfers.show', ['transfer' => $transfer, 'from' => 'transfers', 'modal' => 1]))
                                    : '';
                                $rowId = $isTransferRow ? 'transfer-history-row-'.$transfer->id : 'transfer-available-row-'.$rec->id;
                                $rowKey = $isTransferRow ? (string) $transfer->id : 'vehicle-'.$rec->id;
                            @endphp
                            <tr
                                id="{{ $rowId }}"
                                class="transfer-history-row {{ $isTransferRow ? '' : 'transfer-available-row' }}"
                                data-row-kind="unit"
                                @if($rowViewUrl !== '#') data-row-href="{{ $rowViewUrl }}" tabindex="0" aria-label="{{ $rowViewLabel }}" @endif
                                @if($isTransferRow) data-transfer-id="{{ $transfer->id }}" @endif
                                data-table-row-key="{{ $rowKey }}"
                                data-status-category="{{ $statusCategory }}"
                                data-is-incoming="{{ $isIncomingRequest ? '1' : '0' }}"
                                data-from-area="{{ $isTransferRow ? strtoupper((string) $transfer->from_area) : strtoupper($canonicalVehicleArea) }}"
                                data-to-area="{{ $isTransferRow ? strtoupper((string) $transfer->to_area) : '' }}"
                                data-series-code="{{ $transfer?->request_series_code ?? '' }}"
                                data-route="{{ $isTransferRow ? $transfer->from_area.' -> '.$transfer->to_area : $canonicalVehicleArea }}"
                                data-transfer-status="{{ $transfer?->status ?? 'Available' }}"
                                data-search-index="{{ $searchIndex }}"
                                @if($v)
                                    data-record-id="{{ $v->id }}"
                                    data-record-url="{{ $rowViewUrl }}"
                                    data-cs-no="{{ $displayCsNo }}"
                                    data-model="{{ $v->model }}"
                                    data-customer="{{ $v->customer ?: 'Walk-in / Unassigned' }}"
                                    data-area="{{ $displayLocation }}"
                                @endif
                            >
                                @if($hasTransferCheckboxColumn)
                                    <td data-unit-selection-cell data-export-ignore>
                                        <span class="unified-group-badge-cell" data-group-badge-cell data-export-content-ignore hidden></span>
                                        @if($canAcceptReturnRow)
                                            <input type="checkbox" name="return_transfer_ids[]" value="{{ $transfer->id }}"
                                                data-return-accept-box
                                                data-transfer-id="{{ $transfer->id }}"
                                                data-cs-no="{{ $displayCsNo }}"
                                                data-brand="{{ strtoupper(trim((string) ($rec?->brand ?? ''))) }}"
                                                data-model="{{ $rec?->model ?? '' }}"
                                                data-customer="{{ $rec?->customer ?: 'Walk-in / Unassigned' }}"
                                                data-from-area="{{ $transfer->from_area }}"
                                                data-to-area="{{ $transfer->to_area }}"
                                                data-series-code="{{ $preservedSeriesCode }}"
                                                data-has-outstanding="{{ (float) ($rec?->outstanding_balance ?? 0) > 0 ? 'true' : 'false' }}"
                                                data-has-original-cr="{{ $rec?->has_original_cr ? 'true' : 'false' }}"
                                                aria-label="Select returned vehicle {{ $displayCsNo }} for Transmit">
                                        @elseif($canAcceptIncomingRow)
                                            <input type="checkbox" name="incoming_transfer_ids[]" value="{{ $transfer->id }}"
                                                data-incoming-accept-box
                                                data-transfer-id="{{ $transfer->id }}"
                                                data-cs-no="{{ $displayCsNo }}"
                                                data-customer="{{ $rec?->customer ?: 'Walk-in / Unassigned' }}"
                                                data-from-area="{{ $transfer->from_area }}"
                                                data-to-area="{{ $transfer->to_area }}"
                                                data-series-code="{{ $transfer->request_series_code ?? '' }}"
                                                data-modal-url="{{ $transferModalUrl }}"
                                                data-full-url="{{ $rowViewUrl }}"
                                                aria-label="Select incoming transfer {{ $displayCsNo }} for Accept">
                                        @else
                                            <input type="checkbox" name="record_ids[]" value="{{ $rec?->id }}"
                                                data-unit-select
                                                data-transfer-selectable="{{ $isTransferableRow ? 'true' : 'false' }}"
                                                data-brand="{{ strtoupper(trim((string) ($rec?->brand ?? ''))) }}"
                                                data-area="{{ $canonicalVehicleArea }}"
                                                @if($isTransferableRow)
                                                    data-series="{{ $rec->request_series_code }}"
                                                    @if(in_array((int) $rec->id, $autoFilterTransferVehicleIds, true)) data-auto-filter-available @endif
                                                @endif
                                                aria-label="Select vehicle {{ $displayCsNo }} for transfer"
                                                @disabled(!$isTransferableRow)
                                                @if(!$isTransferableRow) title="{{ ($isTransferRow && $transfer->isAccepted()) || in_array($rec?->transfer_status, ['Transferred', 'Returned'], true) ? 'Once accepted, a transferred vehicle cannot be transferred to another area' : 'Only unprocessed vehicles in your area can be transferred' }}" @endif>
                                        @endif
                                    </td>
                                @endif

                                <td @unless($hasTransferCheckboxColumn) data-unit-selection-cell @endunless data-export-ignore>
                                    @unless($hasTransferCheckboxColumn)
                                        <span class="unified-group-badge-cell" data-group-badge-cell data-export-content-ignore hidden></span>
                                    @endunless
                                    <div class="unified-cell-content transfer-route-cell">
                                        @if($isTransferRow)
                                            <div class="transfer-route-badge">
                                                @if($isAwaitingReturn)
                                                    <span>{{ $transfer->to_area }}</span>
                                                    <span class="transfer-route-arrow">&rarr;</span>
                                                    <span>{{ $transfer->from_area }}</span>
                                                @else
                                                    <span>{{ $transfer->from_area }}</span>
                                                    <span class="transfer-route-arrow">&rarr;</span>
                                                    <span>{{ $transfer->to_area }}</span>
                                                @endif
                                            </div>
                                            @if($isAwaitingReturn)
                                                <span class="badge transfer-status-badge rfp-status-awaiting-approval" data-static-status-badge data-loading-exempt style="cursor:default">Returned · Awaiting Acceptance</span>
                                            @elseif($isReturnAccepted)
                                                <span class="badge transfer-status-badge rfp-status-transferred" data-static-status-badge data-loading-exempt style="cursor:default">Returned to {{ $transfer->from_area }}</span>
                                                @if(filled($preservedSeriesCode))
                                                    <span class="transfer-route-assignee" style="color:#475569;font-family:monospace;">{{ $preservedSeriesCode }}</span>
                                                @endif
                                            @elseif($transfer->isRejected())
                                                <span class="badge transfer-status-badge transfer-status-rejected" data-static-status-badge data-loading-exempt style="cursor:default">Transfer Rejected</span>
                                            @else
                                                @include('transfers._status', ['transferStatus' => $transfer->status])
                                            @endif
                                            @if($transfer->isAccepted() && !$isAwaitingReturn && !$isReturnAccepted)
                                                <span class="transfer-route-assignee" style="color: {{ $transfer->assignedTo ? '#047857' : '#b45309' }};">
                                                    {{ $transfer->assignedTo ? 'Staff: '.$transfer->assignedTo->name : 'Unassigned' }}
                                                </span>
                                            @endif
                                        @else
                                            <div class="transfer-route-badge">
                                                <span>{{ $canonicalVehicleArea ?: $displayLocation }}</span>
                                            </div>
                                            <span class="badge transfer-status-badge transfer-status-available" data-static-status-badge data-loading-exempt style="cursor:default">Available for Transfer</span>
                                        @endif
                                    </div>
                                </td>

                                @foreach($vehicleFields as $field => $definition)
                                    @php
                                        $value = $rec?->{$field};
                                        if ($value instanceof \DateTimeInterface) {
                                             $value = $value->format('Y-m-d');
                                        }
                                    @endphp
                                    <td data-vehicle-field="{{ $field }}" @if($field === 'yana_status') data-export-ignore @endif>
                                        <div class="unified-cell-content">
                                            @if($field === 'customer')
                                                <div class="unified-customer-line">
                                                    <span class="unified-customer-name">{{ filled($value) ? $value : '-' }}</span>
                                                </div>
                                                <div class="unified-row-group-slot" data-group-slot data-export-content-ignore></div>
                                            @elseif($field === 'cs_no')
                                                <span class="unified-cs-no">{{ $displayCsNo }}</span>
                                                @if($rec && $rec->wasImportedClosed())
                                                    <div class="unified-cell-note"><a href="{{ route('lto.show', [$rec, 'from' => 'transfers']) }}#imported-registration-documents" title="Imported with Registered status and registration documents">View OR/CR</a></div>
                                                @endif
                                                @if($rec)
                                                    <div data-export-content-ignore>
                                                        @if($rec->transfer_status === \App\Models\AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                                            <div class="unified-cell-note">Transfer awaiting approval: {{ $rec->transfer_from_area }} &rarr; {{ $rec->transfer_to_area }}</div>
                                                        @elseif($rec->transfer_status === 'Transferred')
                                                            <div class="unified-cell-note">Transferred from {{ $rec->transfer_from_area }}</div>
                                                        @elseif($rec->transfer_status === 'Rejected')
                                                            <div class="unified-cell-note">Transfer Rejected</div>
                                                        @endif
                                                    </div>
                                                @endif
                                            @elseif($field === 'branch')
                                                @php
                                                    $branchEntry = $rec ? \App\Support\VehicleBranches::find($rec->branch) : null;
                                                    $branchBrand = $rec ? \App\Support\VehicleBrands::normalize($rec->brand) : '';
                                                    $branchLabel = $branchEntry['label'] ?? $value;
                                                @endphp
                                                <strong>{{ filled($branchLabel) ? $branchLabel : '-' }}</strong>
                                                <div class="unified-cell-note">{{ $rec ? (\App\Support\VehicleBranches::brandLabel($branchBrand) ?: '-') : '-' }}</div>
                                            @else
                                                {{ filled($value) ? $value : '-' }}
                                            @endif
                                        </div>
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $transferColSpan }}" class="empty-row" style="text-align: center; padding: 36px 16px; color: #64748b;">
                                    <div class="lto-table-empty-state">
                                        No transfer or available vehicle records match the selected filters.
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @php
                $pageSizeOptions = array_unique([12, 20, 25, 50, 100, $transferEntries->perPage()]);
                sort($pageSizeOptions);
            @endphp
            <div class="gls-pagination-footer unified-table-footer">
                <form method="GET" action="{{ route('transfers.index') }}" class="unified-page-size-form">
                    @foreach(request()->except(['page', 'history_page', 'units_page', 'per_page', 'tab']) as $name => $value)
                        @foreach((array) $value as $item)
                            @if(is_scalar($item))
                                <input type="hidden" name="{{ $name }}{{ is_array($value) ? '[]' : '' }}" value="{{ $item }}">
                            @endif
                        @endforeach
                    @endforeach
                    <input type="hidden" name="tab" value="history">
                    <input type="hidden" name="history_page" value="1">
                    <label for="historyPageSize">
                        Show
                        <select id="historyPageSize" name="per_page" class="form-control" data-table-page-size aria-label="Transfers per page">
                            @foreach($pageSizeOptions as $pageSize)
                                <option value="{{ $pageSize }}" @selected($transferEntries->perPage() === $pageSize)>{{ $pageSize }}</option>
                            @endforeach
                        </select>
                        rows
                    </label>
                    <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
                </form>
                {{ $transferEntries->withQueryString()->onEachSide(1)->links('pagination.gls', ['resultLabel' => 'rows', 'alwaysShowNavigation' => true]) }}
            </div>
        </div>
      </div>
    </div>

    {{-- Transfer request modal --}}
    @if($canRequestTransfers)
        <div class="gls-modal transfer-modal-backdrop" id="ltoTransferModal" role="dialog" aria-modal="true" aria-labelledby="ltoTransferModalTitle" aria-hidden="true" hidden style="display:none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15, 23, 42, 0.6); z-index: 9999; justify-content: center; align-items: center; padding: 16px;">
            <div class="modal-card" style="background: #ffffff; border-radius: 8px; width: 100%; max-width: 520px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); overflow: hidden; display: flex; flex-direction: column; max-height: 90vh;">
                <div class="modal-header" style="padding: 16px 20px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                    <h3 class="modal-title" id="ltoTransferModalTitle" style="margin: 0; font-size: 16px; font-weight: 700; color: #0f172a;">Transfer Processing to Another Area</h3>
                    <button type="button" class="modal-close" data-close-dialog aria-label="Close transfer dialog" style="background: none; border: none; font-size: 20px; line-height: 1; color: #64748b; cursor: pointer;">&times;</button>
                </div>
                <form id="ltoTransferForm" method="POST" action="{{ route('transfers.store') }}" enctype="multipart/form-data" style="padding: 20px; overflow-y: auto;">
                    @csrf
                    <input type="hidden" name="target_type" value="vehicle">
                    <div id="ltoTransferTargetIds"></div>

                    <div class="modal-body" style="padding: 0;">
                        <div id="ltoTransferSummaryBox" style="background: #f1f5f9; padding: 12px 14px; border-radius: 6px; font-size: 13px; margin-bottom: 16px;">
                            <div style="color: #64748b; font-size: 11px; text-transform: uppercase; font-weight: 700;">Target</div>
                            <div id="ltoTransferSummaryTitle" style="font-weight: 700; color: #0f172a; margin-top: 2px;"></div>
                            <div style="display: flex; gap: 14px; margin-top: 6px; font-size: 12px; color: #475569; flex-wrap: wrap;">
                                <div>Current Area: <strong id="ltoTransferOriginArea"></strong></div>
                                <div id="ltoTransferSeriesItem">Current Series: <strong id="ltoTransferCurrentSeries" style="font-family: monospace;"></strong></div>
                            </div>
                        </div>

                        <div style="margin-bottom: 16px;">
                            <label for="ltoTransferToArea" style="display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 6px;">
                                DESTINATION AREA <span style="color: #dc2626;">*</span>
                            </label>
                            <select id="ltoTransferToArea" name="to_area" class="form-control" required style="width: 100%;">
                                <option value="">Select destination area</option>
                                @foreach($regions as $destAreaOption)
                                    <option value="{{ $destAreaOption }}">{{ $destAreaOption }}</option>
                                @endforeach
                            </select>
                        </div>

                        @include('transfers._document-upload', ['documentInputId' => 'lto_modal_transfer_documents'])

                        <div style="margin-bottom: 16px;">
                            <label for="ltoTransferNotes" style="display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 6px;">
                                TRANSFER NOTES / REASON (OPTIONAL)
                            </label>
                            <textarea id="ltoTransferNotes" name="transfer_notes" class="form-control transfer-reason-input" rows="4" maxlength="1000" style="width: 100%; min-height: 100px; font-size: 14px; line-height: 1.5; resize: vertical;" placeholder="Specify reason or instructions for the receiving area supervisor..."></textarea>
                        </div>
                    </div>

                    <div class="modal-footer" style="padding: 16px 0 0 0; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px;">
                        <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
                        <button type="submit" id="ltoTransferSubmitBtn" class="btn btn-primary" style="font-weight: 600;">
                            Generate Transfer Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
    @if($showTransferActionButton)
        <div class="gls-modal transfer-modal-backdrop" id="selectTransferActionModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="selectTransferActionModalTitle" aria-describedby="selectTransferActionModalDescription" hidden style="display:none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15, 23, 42, 0.6); z-index: 9999; justify-content: center; align-items: center; padding: 16px;">
            <div class="modal-card" style="background: #ffffff; border-radius: 8px; width: 100%; max-width: 480px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); overflow: hidden; display: flex; flex-direction: column; max-height: 90vh;">
                <div class="modal-header" style="padding: 16px 20px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                    <h3 class="modal-title" id="selectTransferActionModalTitle" style="margin: 0; font-size: 16px; font-weight: 700; color: #0f172a;">Select transfer type</h3>
                    <button type="button" class="modal-close" data-close-transfer-action-dialog aria-label="Close transfer type selection" style="background: none; border: none; font-size: 20px; line-height: 1; color: #64748b; cursor: pointer;">&times;</button>
                </div>
                <div class="modal-body" style="padding: 20px; overflow-y: auto;">
                    <p id="selectTransferActionModalDescription" style="margin:0 0 12px;color:#475569;font-size:13.5px;line-height:1.45;">
                        Choose which transfer type you want to select all available vehicles for.
                    </p>
                    <div data-select-transfer-action-list style="display:flex;flex-direction:column;gap:8px;max-height:320px;overflow-y:auto;"></div>
                </div>
                <div class="modal-footer" style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="btn btn-secondary" data-close-transfer-action-dialog>Cancel</button>
                </div>
            </div>
        </div>

        <div class="gls-modal transfer-modal-backdrop" id="selectTransferGroupModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="selectTransferGroupModalTitle" aria-describedby="selectTransferGroupModalDescription" hidden style="display:none; position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15, 23, 42, 0.6); z-index: 9999; justify-content: center; align-items: center; padding: 16px;">
            <div class="modal-card" style="background: #ffffff; border-radius: 8px; width: 100%; max-width: 480px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); overflow: hidden; display: flex; flex-direction: column; max-height: 90vh;">
                <div class="modal-header" style="padding: 16px 20px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                    <h3 class="modal-title" id="selectTransferGroupModalTitle" style="margin: 0; font-size: 16px; font-weight: 700; color: #0f172a;">Multiple vehicle groups available</h3>
                    <button type="button" class="modal-close" data-close-transfer-group-dialog aria-label="Close group selection" style="background: none; border: none; font-size: 20px; line-height: 1; color: #64748b; cursor: pointer;">&times;</button>
                </div>
                <div class="modal-body" style="padding: 20px; overflow-y: auto;">
                    <p id="selectTransferGroupModalDescription" style="margin:0 0 12px;color:#475569;font-size:13.5px;line-height:1.45;">
                        There are multiple brand and area groups shown on this page. Select one group below to select all of its available vehicles.
                    </p>
                    <div data-select-transfer-group-list style="display:flex;flex-direction:column;gap:8px;max-height:320px;overflow-y:auto;"></div>
                </div>
                <div class="modal-footer" style="padding: 14px 20px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="btn btn-secondary" data-close-transfer-group-dialog>Cancel</button>
                </div>
            </div>
        </div>
    @endif
    @if($canAcceptReturnCapability)
        <form id="transferAcceptReturnForm" method="POST" action="{{ route('transfers.accept-return') }}" hidden>
            @csrf
            <div data-accept-return-ids></div>
        </form>
    @endif
    @if($canAcceptIncomingCapability)
        <div class="gls-modal transfer-accept-modal no-print" id="transfer-incoming-accept-modal" data-transfer-accept-modal role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="transfer-incoming-accept-title" aria-describedby="transfer-incoming-accept-status">
            <div class="modal-card transfer-accept-card">
                <div class="modal-header transfer-accept-header">
                    <div class="transfer-accept-heading">
                        <h3 class="modal-title" id="transfer-incoming-accept-title">Review Incoming Transfer</h3>
                        <p class="transfer-accept-subtitle" data-transfer-accept-subtitle>Select an incoming transfer to review and accept or reject.</p>
                    </div>
                    <button type="button" class="modal-close" data-transfer-accept-close aria-label="Close transfer review modal">&times;</button>
                </div>
                <div class="transfer-accept-switcher" data-transfer-accept-switcher hidden>
                    <button type="button" class="btn btn-secondary btn-sm" data-transfer-accept-prev aria-label="Previous selected transfer">&larr; Prev</button>
                    <div class="transfer-accept-tabs" data-transfer-accept-tabs role="tablist" aria-label="Selected incoming transfers"></div>
                    <span class="transfer-accept-counter" data-transfer-accept-counter></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-transfer-accept-next aria-label="Next selected transfer">Next &rarr;</button>
                </div>
                <div class="modal-body transfer-accept-body">
                    <div class="transfer-accept-loading" data-transfer-accept-loading hidden>
                        <span>Loading transfer section…</span>
                    </div>
                    <iframe data-transfer-accept-frame name="transfer-incoming-accept-frame" title="Review Incoming Transfer"></iframe>
                </div>
                <div class="modal-footer transfer-accept-footer">
                    <p id="transfer-incoming-accept-status" data-transfer-accept-status role="status" aria-live="polite"></p>
                    <div class="transfer-accept-actions">
                        <a href="#" class="btn btn-secondary btn-sm" data-transfer-accept-full-link hidden>Open full page</a>
                        <button type="button" class="btn btn-secondary btn-sm" data-transfer-accept-close>Close</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
<x-document-viewer context="transfer" />
@endsection

@push('scripts')
<script>
(() => {
    // Correlate Transfer Type, Transfer Area, and Transfer Status filters, and keep Export synced.
    const historySearch = document.getElementById('historySearchInput');
    const transferTypeSelect = document.getElementById('historyTransferTypeFilter');
    const transferAreaSelect = document.getElementById('historyTransferAreaFilter');
    const historyStatusSelect = document.getElementById('historyStatusFilter');
    const userArea = (transferTypeSelect?.dataset.userArea || '').trim().toUpperCase();

    function ensureStatusOption(value, label, insertAfterValue = null) {
        if (!historyStatusSelect) return;
        let opt = historyStatusSelect.querySelector(`option[value="${value}"]`);
        if (opt) return;
        opt = document.createElement('option');
        opt.value = value;
        opt.textContent = label;
        const anchor = insertAfterValue !== null ? historyStatusSelect.querySelector(`option[value="${insertAfterValue}"]`) : null;
        if (anchor && anchor.nextSibling) {
            historyStatusSelect.insertBefore(opt, anchor.nextSibling);
        } else if (anchor) {
            historyStatusSelect.appendChild(opt);
        } else {
            historyStatusSelect.appendChild(opt);
        }
    }

    function removeStatusOption(value) {
        if (!historyStatusSelect) return;
        const opt = historyStatusSelect.querySelector(`option[value="${value}"]`);
        if (!opt) return;
        if (historyStatusSelect.value === value) {
            historyStatusSelect.value = '';
        }
        opt.remove();
    }

    function syncCorrelatedFilters() {
        const typeVal = transferTypeSelect?.value || '';

        if (transferTypeSelect && transferAreaSelect && userArea) {
            const restrictOwnArea = typeVal === 'in' || typeVal === 'out';
            Array.from(transferAreaSelect.options).forEach(opt => {
                if (!opt.value) return;
                const isOwnArea = opt.value.trim().toUpperCase() === userArea;
                opt.disabled = restrictOwnArea && isOwnArea;
                if (opt.disabled && transferAreaSelect.value === opt.value) {
                    transferAreaSelect.value = '';
                }
            });
        }

        if (historyStatusSelect) {
            if (typeVal === 'in') {
                removeStatusOption('canceled');
                removeStatusOption('available');
            } else if (typeVal === 'out') {
                removeStatusOption('available');
                ensureStatusOption('canceled', 'Canceled');
            } else {
                ensureStatusOption('available', 'Available for Transfer', '');
                ensureStatusOption('canceled', 'Canceled');
            }
        }

        updateExportLink();
    }

    function updateExportLink() {
        const link = document.getElementById('transfersExportLink');
        if (!link) return;
        const transferType = transferTypeSelect?.value || '';
        const transferArea = transferAreaSelect?.value || '';
        const status = historyStatusSelect?.value || '';
        const search = historySearch?.value.trim() || '';
        const url = new URL(link.href);
        url.searchParams.set('tab', 'history');
        ['search', 'status', 'transfer_type', 'transfer_area'].forEach(param => url.searchParams.delete(param));
        if (search) url.searchParams.set('search', search);
        if (transferType) url.searchParams.set('transfer_type', transferType);
        if (transferArea) url.searchParams.set('transfer_area', transferArea);
        if (status && status !== 'all') url.searchParams.set('status', status);
        link.href = url.toString();
    }

    transferTypeSelect?.addEventListener('change', syncCorrelatedFilters);
    transferAreaSelect?.addEventListener('change', updateExportLink);
    historyStatusSelect?.addEventListener('change', updateExportLink);
    historySearch?.addEventListener('input', updateExportLink);
    syncCorrelatedFilters();
})();

// Group transfers by request series code
(() => {
    const transferGroupingToggle = document.querySelector('[data-toggle-transfer-grouping]');
    const processingTable = document.getElementById('unifiedProcessingTable');

    if (!transferGroupingToggle || !processingTable) return;

    const tableBody = processingTable.querySelector('tbody#historyTableBody') || processingTable.querySelector('tbody');
    let isGrouped = false;
    let originalRowsOrder = null;

    const THEMES = [
        { name: 'blue', accent: '#0284c7', lightBg: '#f0f9ff', text: '#0369a1' },
        { name: 'amber', accent: '#d97706', lightBg: '#fffbeb', text: '#b45309' },
        { name: 'emerald', accent: '#059669', lightBg: '#ecfdf5', text: '#047857' },
        { name: 'purple', accent: '#7c3aed', lightBg: '#f5f3ff', text: '#6d28d9' },
        { name: 'rose', accent: '#e11d48', lightBg: '#fff1f2', text: '#be123c' },
        { name: 'cyan', accent: '#0891b2', lightBg: '#ecfeff', text: '#0e7490' }
    ];

    const cleanupGroupStyles = () => {
        tableBody.querySelectorAll('.unified-request-group-row').forEach(el => el.remove());
        tableBody.querySelectorAll(':scope > tr.transfer-history-row').forEach(row => {
            row.classList.remove('unified-row-in-group', 'unified-row--unlinked', 'unified-group-hover');
            row.style.removeProperty('--group-accent');
            row.style.removeProperty('--group-bg');
            row.removeAttribute('data-group-id');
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

    function performGrouping() {
        if (!tableBody) return;
        const transferRows = [...tableBody.querySelectorAll(':scope > tr.transfer-history-row')];
        if (!transferRows.length) return;

        if (isGrouped) {
            cleanupGroupStyles();
            if (originalRowsOrder && originalRowsOrder.length) {
                originalRowsOrder.forEach(row => {
                    tableBody.appendChild(row);
                });
            }
            isGrouped = false;
            transferGroupingToggle.setAttribute('aria-pressed', 'false');
            transferGroupingToggle.classList.remove('is-active');
            transferGroupingToggle.title = 'Group showing transfers by request series code';
            transferGroupingToggle.setAttribute('aria-label', 'Group showing transfers by request series code');
            return;
        }

        originalRowsOrder = [...tableBody.children];
        transferRows.forEach((row, idx) => {
            if (!row.dataset.originalIndex) {
                row.dataset.originalIndex = String(idx);
            }
        });

        const groupsMap = new Map();
        const unlinkedRows = [];

        transferRows.forEach(row => {
            const code = (row.dataset.seriesCode || '').trim();
            if (!code) {
                unlinkedRows.push(row);
                return;
            }

            const groupKey = code.toUpperCase();
            if (!groupsMap.has(groupKey)) {
                groupsMap.set(groupKey, {
                    id: groupKey,
                    seriesCode: code,
                    fromArea: row.dataset.fromArea || '',
                    toArea: row.dataset.toArea || '',
                    status: row.dataset.transferStatus || 'Awaiting Approval',
                    statusCategory: row.dataset.statusCategory || '',
                    rows: []
                });
            }
            groupsMap.get(groupKey).rows.push(row);
        });

        if (groupsMap.size === 0) {
            if (window.GLSDialog?.alert) {
                window.GLSDialog.alert('None of the showing transfers have a series code to group.', { title: 'No grouped transfers', tone: 'info' });
            }
            return;
        }

        const colSpan = processingTable.querySelector('thead tr')?.children.length || 15;
        cleanupGroupStyles();

        const sortedGroups = [...groupsMap.values()].sort((a, b) => b.rows.length - a.rows.length || a.seriesCode.localeCompare(b.seriesCode));

        sortedGroups.forEach((group, groupIdx) => {
            const theme = THEMES[groupIdx % THEMES.length];
            const groupRow = document.createElement('tr');
            groupRow.className = 'unified-request-group-row';
            groupRow.dataset.transferGroup = String(group.id);
            groupRow.dataset.exportContentIgnore = 'true';

            let badgeClass = 'badge';
            if (group.statusCategory) {
                badgeClass += ` rfp-status-${group.statusCategory}`;
            }

            groupRow.innerHTML = `
                <td colspan="${colSpan}">
                    <div class="unified-group-header-cell" style="background: ${theme.lightBg}; border-left: 6px solid ${theme.accent};">
                        <div class="unified-group-header-left">
                            <button type="button" class="unified-group-collapse-btn" aria-expanded="true" title="Collapse / expand group">
                                <svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                            <span class="unified-group-badge-pill" style="background: ${theme.accent}; color: #ffffff;">GROUP ${groupIdx + 1}</span>
                            <span class="unified-group-type-tag" style="background: #e0e7ff; color: #4338ca; border-color: #c7d2fe;">
                                Area Transfer
                            </span>
                            <span class="unified-group-label">Series:</span>
                            <span class="unified-group-series-link" style="text-decoration:none; cursor:default;">${group.seriesCode}</span>
                            <span class="${badgeClass}">${group.status}</span>
                            <span class="unified-group-amount-badge">${group.fromArea} &rarr; ${group.toArea}</span>
                        </div>
                        <div class="unified-group-header-right">
                            <span class="unified-group-count-pill" style="border-color: ${theme.accent}; color: ${theme.text};">
                                <strong>${group.rows.length}</strong> ${group.rows.length === 1 ? 'vehicle' : 'vehicles'} in this transfer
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
                row.hidden = false;

                const badgeCell = row.querySelector('[data-group-badge-cell]');
                if (badgeCell) {
                    badgeCell.hidden = false;
                    badgeCell.innerHTML = `<span class="group-num-flag" style="background: ${theme.accent}">G${groupIdx + 1}</span>`;
                }

                const groupSlot = row.querySelector('[data-group-slot]');
                if (groupSlot) {
                    groupSlot.innerHTML = `
                        <div class="unified-row-group-pill" style="background: ${theme.lightBg}; border-color: ${theme.accent}; color: ${theme.text};">
                            <span class="pill-dot" style="background: ${theme.accent};"></span>
                            <span class="pill-badge" style="background: ${theme.accent}; color: #ffffff;">Group ${groupIdx + 1}</span>
                            <span class="pill-type">Transfer</span>
                            <span class="pill-code">${group.seriesCode}</span>
                        </div>
                    `;
                }

                row.addEventListener('mouseenter', () => setGroupHover(true));
                row.addEventListener('mouseleave', () => setGroupHover(false));

                tableBody.appendChild(row);
            });
        });

        if (unlinkedRows.length > 0) {
            const unlinkedGroupRow = document.createElement('tr');
            unlinkedGroupRow.className = 'unified-request-group-row unified-request-group-row--unlinked';
            unlinkedGroupRow.dataset.transferGroup = 'unlinked';
            unlinkedGroupRow.dataset.exportContentIgnore = 'true';

            unlinkedGroupRow.innerHTML = `
                <td colspan="${colSpan}">
                    <div class="unified-group-header-cell" style="background: #f8fafc; border-left: 6px solid #94a3b8;">
                        <div class="unified-group-header-left">
                            <button type="button" class="unified-group-collapse-btn" aria-expanded="true" title="Collapse / expand group">
                                <svg class="unified-group-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                            <span class="unified-group-badge-pill" style="background: #64748b; color: #ffffff;">INDIVIDUAL</span>
                            <span class="unified-group-label" style="color: #64748b;">Individual / Available Vehicles</span>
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
                row.hidden = false;
                tableBody.appendChild(row);
            });
        }

        isGrouped = true;
        transferGroupingToggle.setAttribute('aria-pressed', 'true');
        transferGroupingToggle.classList.add('is-active');
        transferGroupingToggle.title = 'Switch to individual transfer view';
        transferGroupingToggle.setAttribute('aria-label', 'Switch to individual transfer view');
    }

    transferGroupingToggle.addEventListener('click', performGrouping);
})();

// Area transfer selection and request modal.
(() => {
    const modal = document.getElementById('ltoTransferModal');
    const prepareButton = document.querySelector('[data-transfer-prepare]');
    if (!prepareButton) return;
    const form = document.getElementById('ltoTransferForm');
    const targetIdsContainer = document.getElementById('ltoTransferTargetIds');
    const summaryTitle = document.getElementById('ltoTransferSummaryTitle');
    const originAreaEl = document.getElementById('ltoTransferOriginArea');
    const currentSeriesEl = document.getElementById('ltoTransferCurrentSeries');
    const seriesItem = document.getElementById('ltoTransferSeriesItem');
    const toAreaSelect = document.getElementById('ltoTransferToArea');
    const submitBtn = document.getElementById('ltoTransferSubmitBtn');
    const notesTextarea = document.getElementById('ltoTransferNotes');
    const selectAllBox = document.querySelector('[data-select-all-units]');
    const selectionMsg = document.querySelector('[data-transfer-selection-message]');
    const actionLabelEl = prepareButton.querySelector('[data-transfer-action-label]');
    const selectionCount = prepareButton.querySelector('[data-transfer-selected-count]');
    const actionModal = document.getElementById('selectTransferActionModal');
    const actionList = actionModal?.querySelector('[data-select-transfer-action-list]');
    const groupModal = document.getElementById('selectTransferGroupModal');
    const groupList = groupModal?.querySelector('[data-select-transfer-group-list]');
    const acceptReturnForm = document.getElementById('transferAcceptReturnForm');
    const acceptReturnIdsContainer = acceptReturnForm?.querySelector('[data-accept-return-ids]');
    const incomingModal = document.getElementById('transfer-incoming-accept-modal');
    const incomingFrame = incomingModal?.querySelector('[data-transfer-accept-frame]');
    const incomingSubtitle = incomingModal?.querySelector('[data-transfer-accept-subtitle]');
    const incomingSwitcher = incomingModal?.querySelector('[data-transfer-accept-switcher]');
    const incomingTabsContainer = incomingModal?.querySelector('[data-transfer-accept-tabs]');
    const incomingCounter = incomingModal?.querySelector('[data-transfer-accept-counter]');
    const incomingPrevBtn = incomingModal?.querySelector('[data-transfer-accept-prev]');
    const incomingNextBtn = incomingModal?.querySelector('[data-transfer-accept-next]');
    const incomingLoading = incomingModal?.querySelector('[data-transfer-accept-loading]');
    const incomingStatusEl = incomingModal?.querySelector('[data-transfer-accept-status]');
    const incomingFullLink = incomingModal?.querySelector('[data-transfer-accept-full-link]');
    const incomingCloseBtns = incomingModal ? [...incomingModal.querySelectorAll('[data-transfer-accept-close]')] : [];
    const acceptScopeSelect = document.querySelector('[data-transfer-accept-scope]');

    const normalize = value => (value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    const boxes = [...document.querySelectorAll('[data-unit-select][data-transfer-selectable="true"]')];
    const acceptBoxes = [...document.querySelectorAll('[data-return-accept-box]')].filter(b => !b.disabled);
    const incomingAcceptBoxes = [...document.querySelectorAll('[data-incoming-accept-box]')].filter(b => !b.disabled);
    const groupKey = box => `${normalize(box.dataset.area)}|${normalize(box.dataset.brand)}`;
    const selectedRecordParam = 'transfer_selected_record';
    const selectAllActionParam = 'transfer_select_all';
    const defaultActionMode = (prepareButton.dataset.defaultActionMode || '').trim();
    const defaultActionLabel = (prepareButton.dataset.defaultActionLabel || actionLabelEl?.textContent || 'Create Transfer').trim();
    const canCreateTransfer = prepareButton.dataset.canCreateTransfer === 'true' || boxes.length > 0;
    const canAcceptReturn = prepareButton.dataset.canAcceptReturn === 'true' || acceptBoxes.length > 0;
    const hasAnyReturn = prepareButton.dataset.hasAnyReturn === 'true' || acceptBoxes.length > 0;
    const canAcceptIncoming = prepareButton.dataset.canAcceptIncoming === 'true' || incomingAcceptBoxes.length > 0;
    const hasAnyIncoming = prepareButton.dataset.hasAnyIncoming === 'true' || incomingAcceptBoxes.length > 0;
    const activeTransferType = (prepareButton.dataset.activeTransferType || '').trim().toLowerCase();
    const activeStatus = (prepareButton.dataset.activeStatus || '').trim().toLowerCase();
    const mixedActionWarning = 'Select only one transfer action type at a time (Create Transfer, Accept, or Transmit), not both.';

    let incomingItems = [];
    let incomingIndex = 0;
    const incomingDecidedIds = new Set();
    let incomingHasChanges = false;
    let incomingLastFocused = null;
    let incomingModalOpen = false;

    function renderIncomingTabs() {
        if (!incomingSwitcher || !incomingTabsContainer) return;
        const multiple = incomingItems.length > 1;
        incomingSwitcher.hidden = !multiple;
        if (!multiple) {
            incomingTabsContainer.replaceChildren();
            if (incomingCounter) incomingCounter.textContent = '';
            return;
        }
        const tabButtons = incomingItems.map((item, idx) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'transfer-accept-tab';
            btn.setAttribute('role', 'tab');
            btn.setAttribute('aria-selected', String(idx === incomingIndex));
            if (idx === incomingIndex) btn.classList.add('is-active');
            const itemIds = Array.isArray(item.batchIds) && item.batchIds.length ? item.batchIds : [item.id];
            const decided = itemIds.every(id => incomingDecidedIds.has(String(id)));
            if (decided) btn.classList.add('is-updated');
            const baseLabel = item.tabLabel || item.csNo;
            btn.textContent = decided ? `✓ ${baseLabel}` : baseLabel;
            btn.title = item.tabTitle || (item.customer ? `${item.csNo} — ${item.customer}` : item.csNo);
            btn.addEventListener('click', () => {
                if (idx !== incomingIndex) showIncomingItem(idx);
            });
            return btn;
        });
        incomingTabsContainer.replaceChildren(...tabButtons);
        if (incomingCounter) incomingCounter.textContent = `${incomingIndex + 1} / ${incomingItems.length}`;
        if (incomingPrevBtn) incomingPrevBtn.disabled = incomingIndex <= 0;
        if (incomingNextBtn) incomingNextBtn.disabled = incomingIndex >= incomingItems.length - 1;
    }

    function showIncomingItem(index) {
        if (!incomingModal || !incomingFrame || index < 0 || index >= incomingItems.length) return;
        incomingIndex = index;
        const item = incomingItems[index];
        if (incomingSubtitle) {
            const routeText = item.fromArea && item.toArea ? `${item.fromArea} → ${item.toArea}` : '';
            incomingSubtitle.textContent = item.subtitle
                || [`CS #${item.csNo}`, routeText, item.customer].filter(Boolean).join(' · ');
        }
        if (incomingFullLink) {
            if (item.fullUrl) {
                incomingFullLink.setAttribute('href', item.fullUrl);
                incomingFullLink.hidden = false;
            } else {
                incomingFullLink.hidden = true;
            }
        }
        if (incomingLoading) incomingLoading.hidden = false;
        if (incomingStatusEl) {
            incomingStatusEl.textContent = `Loading CS #${item.csNo}…`;
        }
        incomingFrame.setAttribute('src', item.modalUrl);
        renderIncomingTabs();
    }

    function openIncomingModal(items) {
        if (!incomingModal || !incomingFrame || items.length === 0) return;
        incomingItems = items;
        incomingIndex = 0;
        incomingDecidedIds.clear();
        incomingHasChanges = false;
        incomingLastFocused = document.activeElement;
        incomingModalOpen = true;
        incomingModal.classList.add('open');
        incomingModal.setAttribute('aria-hidden', 'false');
        prepareButton.setAttribute('aria-expanded', 'true');
        if (document.body?.style) {
            document.body.style.overflow = 'hidden';
        }
        showIncomingItem(0);
        if (typeof incomingCloseBtns[0]?.focus === 'function') {
            incomingCloseBtns[0].focus();
        }
    }

    function closeIncomingModal() {
        if (!incomingModal || !incomingModalOpen) return;
        incomingModalOpen = false;
        incomingModal.classList.remove('open');
        incomingModal.setAttribute('aria-hidden', 'true');
        prepareButton.setAttribute('aria-expanded', 'false');
        if (document.body?.style) {
            document.body.style.overflow = '';
        }
        if (incomingFrame) {
            incomingFrame.setAttribute('src', 'about:blank');
        }
        if (incomingLoading) incomingLoading.hidden = true;
        if (incomingHasChanges && typeof window !== 'undefined' && typeof window.location?.reload === 'function') {
            window.location.reload();
            return;
        }
        if (typeof incomingLastFocused?.focus === 'function') {
            incomingLastFocused.focus();
        }
    }

    incomingPrevBtn?.addEventListener('click', () => {
        if (incomingIndex > 0) showIncomingItem(incomingIndex - 1);
    });
    incomingNextBtn?.addEventListener('click', () => {
        if (incomingIndex < incomingItems.length - 1) showIncomingItem(incomingIndex + 1);
    });
    incomingCloseBtns.forEach(btn => btn.addEventListener('click', closeIncomingModal));
    incomingModal?.addEventListener('click', event => {
        if (event.target === incomingModal) closeIncomingModal();
    });
    incomingFrame?.addEventListener('load', () => {
        if (!incomingModalOpen) return;
        if (incomingLoading) incomingLoading.hidden = true;
        if (incomingStatusEl) {
            incomingStatusEl.textContent = incomingHasChanges
                ? 'Transfer updated. Closing this modal will refresh the table.'
                : 'Review transfer details and accept or reject this incoming transfer.';
        }
    });
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('message', event => {
            if (!incomingModalOpen) return;
            if (window.location?.origin && event.origin && event.origin !== window.location.origin) {
                return;
            }
            const payload = event.data;
            if (!payload || payload.type !== 'gls:transfer-updated') return;
            incomingHasChanges = true;
            const rawIds = Array.isArray(payload.transferIds) && payload.transferIds.length
                ? payload.transferIds
                : (Array.isArray(payload.decision?.transfer_ids) && payload.decision.transfer_ids.length
                    ? payload.decision.transfer_ids
                    : (payload.transferId !== undefined && payload.transferId !== null ? [payload.transferId] : []));
            const updatedIds = rawIds.map(id => String(id));
            let decidedCurrent = false;
            if (updatedIds.length > 0) {
                updatedIds.forEach(transferId => {
                    incomingDecidedIds.add(transferId);
                    const box = incomingAcceptBoxes.find(b => String(b.dataset.transferId || b.value) === transferId);
                    if (box && payload.decision) {
                        box.disabled = true;
                        box.checked = false;
                    }
                });
                if (payload.decision) {
                    updateSelection();
                }
                const currentItem = incomingItems[incomingIndex];
                const currentIds = currentItem
                    ? (Array.isArray(currentItem.batchIds) && currentItem.batchIds.length ? currentItem.batchIds : [currentItem.id])
                    : [];
                decidedCurrent = Boolean(payload.decision) && currentIds.length > 0 && currentIds.every(id => incomingDecidedIds.has(String(id)));
            }
            renderIncomingTabs();
            if (decidedCurrent && incomingItems.length > 1) {
                const isItemDecided = item => {
                    const ids = Array.isArray(item.batchIds) && item.batchIds.length ? item.batchIds : [item.id];
                    return ids.every(id => incomingDecidedIds.has(String(id)));
                };
                let nextIndex = incomingItems.findIndex((item, idx) => idx > incomingIndex && !isItemDecided(item));
                if (nextIndex === -1) {
                    nextIndex = incomingItems.findIndex((item, idx) => idx !== incomingIndex && !isItemDecided(item));
                }
                if (nextIndex !== -1) {
                    showIncomingItem(nextIndex);
                    return;
                }
            }
            if (incomingStatusEl) {
                incomingStatusEl.textContent = 'Transfer updated. Closing this modal will refresh the table.';
            }
        });
    }

    function showSelectionMessage(msg = '') {
        if (!selectionMsg) return;
        selectionMsg.textContent = msg;
        selectionMsg.hidden = !msg;
    }

    function openPickerDialog(dialog) {
        if (!dialog) return;
        dialog.style.display = 'flex';
        dialog.hidden = false;
        dialog.classList?.add('open');
        dialog.setAttribute('aria-hidden', 'false');
    }

    function closePickerDialog(dialog, returnFocus = true) {
        if (!dialog) return;
        dialog.style.display = 'none';
        dialog.hidden = true;
        dialog.classList?.remove('open');
        dialog.setAttribute('aria-hidden', 'true');
        if (returnFocus) selectAllBox?.focus?.({ preventScroll: true });
    }

    function activeCheckedMode() {
        if (acceptBoxes.some(b => !b.disabled && b.checked)) return 'accept_return';
        if (incomingAcceptBoxes.some(b => !b.disabled && b.checked)) return 'accept_transfer';
        if (boxes.some(b => !b.disabled && b.checked)) return 'create_transfer';
        return '';
    }

    function syncAcceptScopeBatchAvailability() {
        if (!acceptScopeSelect) return;
        const batchOption = [...acceptScopeSelect.options].find(option => option.value === 'batch');
        if (!batchOption) return;

        const enabledIncoming = incomingAcceptBoxes.filter(box => !box.disabled);
        const checkedIncoming = enabledIncoming.filter(box => box.checked);
        const batchKey = box => {
            const seriesCode = normalize(box.dataset.seriesCode || '');
            const toArea = normalize(box.dataset.toArea || '');
            return seriesCode && toArea ? `${seriesCode}|${toArea}` : '';
        };
        const pageGroupCounts = {};
        enabledIncoming.forEach(box => {
            const key = batchKey(box);
            if (key) pageGroupCounts[key] = (pageGroupCounts[key] || 0) + 1;
        });
        const pageHasBatch = Object.values(pageGroupCounts).some(count => count > 1);

        let batchAvailable = pageHasBatch;
        if (checkedIncoming.length > 0) {
            const checkedKeys = [...new Set(checkedIncoming.map(batchKey).filter(Boolean))];
            batchAvailable = checkedKeys.length === 1
                && checkedKeys.every(key => (pageGroupCounts[key] || 0) > 1);
        }

        batchOption.disabled = !batchAvailable;
        if (!batchAvailable && acceptScopeSelect.value === 'batch') {
            acceptScopeSelect.value = 'individual';
        }
    }

    function updateSelection() {
        const enabledIncoming = incomingAcceptBoxes.filter(b => !b.disabled);
        const checkedTransfer = boxes.filter(b => b.checked);
        const checkedAccept = acceptBoxes.filter(b => b.checked);
        const checkedIncoming = enabledIncoming.filter(b => b.checked);
        const mode = checkedAccept.length > 0
            ? 'accept_return'
            : (checkedIncoming.length > 0 ? 'accept_transfer' : (checkedTransfer.length > 0 ? 'create_transfer' : ''));
        const count = mode === 'accept_return'
            ? new Set(checkedAccept.map(box => box.value)).size
            : (mode === 'accept_transfer'
                ? new Set(checkedIncoming.map(box => box.value)).size
                : new Set(checkedTransfer.map(box => box.value)).size);

        if (selectAllBox) {
            const totalSelectable = boxes.length + acceptBoxes.length + enabledIncoming.length;
            selectAllBox.disabled = totalSelectable === 0;
            if (mode === 'accept_return') {
                selectAllBox.checked = acceptBoxes.length > 0 && checkedAccept.length === acceptBoxes.length;
                selectAllBox.indeterminate = checkedAccept.length > 0 && !selectAllBox.checked;
            } else if (mode === 'accept_transfer') {
                selectAllBox.checked = enabledIncoming.length > 0 && checkedIncoming.length === enabledIncoming.length;
                selectAllBox.indeterminate = checkedIncoming.length > 0 && !selectAllBox.checked;
            } else if (mode === 'create_transfer') {
                const firstChecked = checkedTransfer[0];
                const eligibleInGroup = firstChecked ? boxes.filter(b => groupKey(b) === groupKey(firstChecked)) : boxes;
                selectAllBox.checked = eligibleInGroup.length > 0 && checkedTransfer.length === eligibleInGroup.length;
                selectAllBox.indeterminate = checkedTransfer.length > 0 && !selectAllBox.checked;
            } else {
                selectAllBox.checked = false;
                selectAllBox.indeterminate = false;
            }
        }

        boxes.forEach(box => {
            box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked);
        });
        acceptBoxes.forEach(box => {
            box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked);
        });
        incomingAcceptBoxes.forEach(box => {
            box.closest('tr')?.classList.toggle('rfp-selected-row', !box.disabled && box.checked);
        });

        const resolvedMode = mode || defaultActionMode;
        if (actionLabelEl) {
            actionLabelEl.textContent = resolvedMode === 'accept_return'
                ? 'Transmit'
                : (resolvedMode === 'accept_transfer'
                    ? 'Accept'
                    : (resolvedMode === 'create_transfer' ? 'Create Transfer' : defaultActionLabel));
        }
        prepareButton.dataset.activeActionMode = resolvedMode;
        if (resolvedMode === 'accept_return') {
            prepareButton.removeAttribute('aria-haspopup');
            prepareButton.setAttribute('aria-controls', 'transferAcceptReturnForm');
        } else if (resolvedMode === 'accept_transfer') {
            prepareButton.setAttribute('aria-haspopup', 'dialog');
            prepareButton.setAttribute('aria-controls', 'transfer-incoming-accept-modal');
        } else {
            prepareButton.setAttribute('aria-haspopup', 'dialog');
            prepareButton.setAttribute('aria-controls', 'ltoTransferModal');
        }
        if (acceptScopeSelect) {
            acceptScopeSelect.hidden = resolvedMode !== 'accept_transfer';
        }
        prepareButton.disabled = count === 0;
        if (selectionCount) selectionCount.textContent = count ? ` (${count})` : '';
        syncAcceptScopeBatchAvailability();
    }

    function filterAvailable(box, selectAll = false) {
        const url = new URL(window.location.href);
        ['page', 'history_page', 'units_page', 'selected_history', 'selected_incoming', 'transfer_type', selectedRecordParam, selectAllActionParam]
            .forEach(param => url.searchParams.delete(param));
        url.searchParams.set('status', 'available');
        if (box) url.searchParams.set(selectedRecordParam, box.value);
        if (selectAll) url.searchParams.set(selectAllActionParam, 'create_transfer');
        if (url.href === window.location.href) return false;
        window.location.href = url.href;
        return true;
    }

    function filterReturnAccept(selectAll = true) {
        const url = new URL(window.location.href);
        ['page', 'history_page', 'units_page', 'selected_history', 'selected_incoming', selectedRecordParam, selectAllActionParam]
            .forEach(param => url.searchParams.delete(param));
        url.searchParams.set('transfer_type', 'in');
        url.searchParams.set('status', 'awaiting-approval');
        if (selectAll) url.searchParams.set(selectAllActionParam, 'accept_return');
        if (url.href === window.location.href) return false;
        window.location.href = url.href;
        return true;
    }

    function filterIncomingAccept(selectAll = true) {
        const url = new URL(window.location.href);
        ['page', 'history_page', 'units_page', 'selected_history', 'selected_incoming', selectedRecordParam, selectAllActionParam]
            .forEach(param => url.searchParams.delete(param));
        url.searchParams.set('transfer_type', 'in');
        url.searchParams.set('status', 'awaiting-approval');
        if (selectAll) url.searchParams.set(selectAllActionParam, 'accept_transfer');
        if (url.href === window.location.href) return false;
        window.location.href = url.href;
        return true;
    }

    function selectTransferGroup(key, label = '') {
        acceptBoxes.forEach(b => { b.checked = false; });
        incomingAcceptBoxes.forEach(b => { b.checked = false; });
        boxes.forEach(b => { b.checked = groupKey(b) === key; });
        const hasOtherGroups = boxes.some(b => groupKey(b) !== key);
        showSelectionMessage(hasOtherGroups
            ? (label
                ? `Selected all available vehicles for ${label}. Other groups need a separate transfer.`
                : 'Selected available vehicles from one brand and area. Other groups need a separate transfer.')
            : '');
        updateSelection();
    }

    function openTransferGroupModal() {
        if (!groupModal || !groupList) return false;
        const groups = new Map();
        boxes.forEach(box => {
            const key = groupKey(box);
            if (!groups.has(key)) {
                groups.set(key, {
                    key,
                    brand: (box.dataset.brand || '').trim() || 'Unknown Brand',
                    area: (box.dataset.area || '').trim() || 'Unknown Area',
                    count: 0,
                });
            }
            groups.get(key).count += 1;
        });
        if (groups.size <= 1) return false;

        groupList.innerHTML = '';
        [...groups.values()]
            .sort((a, b) => a.brand.localeCompare(b.brand) || a.area.localeCompare(b.area))
            .forEach(item => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-secondary';
                button.dataset.selectTransferGroupOption = item.key;
                button.style.display = 'flex';
                button.style.justifyContent = 'space-between';
                button.style.alignItems = 'center';
                button.style.width = '100%';
                button.style.textAlign = 'left';
                button.style.padding = '10px 12px';

                const left = document.createElement('span');
                const title = document.createElement('strong');
                title.textContent = item.brand;
                const meta = document.createElement('span');
                meta.textContent = ` · ${item.area}`;
                meta.style.color = '#64748b';
                meta.style.fontWeight = '400';
                left.append(title, meta);

                const count = document.createElement('span');
                count.textContent = `${item.count} ${item.count === 1 ? 'vehicle' : 'vehicles'}`;
                count.style.color = '#475569';
                count.style.fontSize = '12.5px';
                count.style.whiteSpace = 'nowrap';
                count.style.marginLeft = '12px';

                button.append(left, count);
                button.addEventListener('click', () => {
                    closePickerDialog(groupModal, false);
                    selectTransferGroup(item.key, `${item.brand} (${item.area})`);
                });
                groupList.appendChild(button);
            });

        openPickerDialog(groupModal);
        return true;
    }

    function selectAllCreateTransfers() {
        if (!boxes.length) {
            showSelectionMessage('No available vehicles to transfer on this page.');
            updateSelection();
            return;
        }
        const alreadyChecked = boxes.find(b => b.checked);
        if (!alreadyChecked) {
            const distinctGroups = new Set(boxes.map(groupKey));
            if (distinctGroups.size > 1 && openTransferGroupModal()) {
                if (selectAllBox) selectAllBox.checked = false;
                updateSelection();
                return;
            }
        }
        const first = alreadyChecked || boxes[0];
        selectTransferGroup(first ? groupKey(first) : '');
    }

    function selectAllReturnAccepts() {
        boxes.forEach(b => { b.checked = false; });
        incomingAcceptBoxes.forEach(b => { b.checked = false; });
        acceptBoxes.forEach(b => { b.checked = true; });
        showSelectionMessage(acceptBoxes.length === 0 ? 'No returned transfers awaiting acceptance on this page.' : '');
        updateSelection();
    }

    function selectAllIncomingAccepts() {
        boxes.forEach(b => { b.checked = false; });
        acceptBoxes.forEach(b => { b.checked = false; });
        const enabledIncoming = incomingAcceptBoxes.filter(b => !b.disabled);
        enabledIncoming.forEach(b => { b.checked = true; });
        showSelectionMessage(enabledIncoming.length === 0 ? 'No incoming transfers awaiting approval on this page.' : '');
        updateSelection();
    }

    function shouldPromptSelectAllAction() {
        if (!actionModal || !actionList) return false;
        const enabledIncoming = incomingAcceptBoxes.filter(b => !b.disabled);
        const pageModes = [boxes.length > 0, acceptBoxes.length > 0, enabledIncoming.length > 0].filter(Boolean).length;
        if (pageModes > 1) return true;
        if (activeTransferType === '' && activeStatus === 'all') {
            const globalModes = [
                canCreateTransfer,
                canAcceptReturn && hasAnyReturn,
                canAcceptIncoming && hasAnyIncoming,
            ].filter(Boolean).length;
            return globalModes > 1;
        }
        return false;
    }

    function openTransferActionSelectionModal() {
        if (!actionModal || !actionList) return false;
        const enabledIncoming = incomingAcceptBoxes.filter(b => !b.disabled);
        const options = [];
        if (canCreateTransfer) {
            options.push({
                value: 'create_transfer',
                label: 'Create Transfer',
                count: boxes.length,
            });
        }
        if (canAcceptIncoming && (enabledIncoming.length > 0 || hasAnyIncoming)) {
            options.push({
                value: 'accept_transfer',
                label: 'Accept',
                count: enabledIncoming.length,
            });
        }
        if (canAcceptReturn && (acceptBoxes.length > 0 || hasAnyReturn)) {
            options.push({
                value: 'accept_return',
                label: 'Transmit',
                count: acceptBoxes.length,
            });
        }
        if (options.length < 2) return false;

        actionList.innerHTML = '';
        options.forEach(item => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-secondary';
            button.dataset.selectTransferActionOption = item.value;
            button.style.display = 'flex';
            button.style.justifyContent = 'space-between';
            button.style.alignItems = 'center';
            button.style.width = '100%';
            button.style.textAlign = 'left';
            button.style.padding = '10px 12px';

            const title = document.createElement('strong');
            title.textContent = item.label;

            const count = document.createElement('span');
            count.textContent = `${item.count} ${item.count === 1 ? 'vehicle' : 'vehicles'} on this page`;
            count.style.color = '#475569';
            count.style.fontSize = '12.5px';
            count.style.whiteSpace = 'nowrap';
            count.style.marginLeft = '12px';

            button.append(title, count);
            button.addEventListener('click', () => {
                closePickerDialog(actionModal, false);
                const isAllUnfiltered = activeTransferType === '' && activeStatus === 'all';
                if (item.value === 'create_transfer') {
                    if (isAllUnfiltered && (boxes.some(b => b.hasAttribute('data-auto-filter-available')) || boxes.length === 0)) {
                        if (filterAvailable(null, true)) return;
                    }
                    selectAllCreateTransfers();
                } else if (item.value === 'accept_transfer') {
                    if (isAllUnfiltered && filterIncomingAccept(true)) return;
                    selectAllIncomingAccepts();
                } else {
                    if (isAllUnfiltered && filterReturnAccept(true)) return;
                    selectAllReturnAccepts();
                }
            });
            actionList.appendChild(button);
        });

        openPickerDialog(actionModal);
        return true;
    }

    function restoreSelection() {
        const url = new URL(window.location.href);
        const recordId = url.searchParams.get(selectedRecordParam);
        const selectAllAction = (url.searchParams.get(selectAllActionParam) || '').trim().toLowerCase();
        if (!recordId && !selectAllAction) return;

        url.searchParams.delete(selectedRecordParam);
        url.searchParams.delete(selectAllActionParam);
        const currentPage = Number(prepareButton.dataset.currentPage);
        if (currentPage > 1) url.searchParams.set('page', currentPage);
        window.history.replaceState(window.history.state, '', url);

        if (recordId) {
            const box = boxes.find(box => box.value === recordId);
            if (box && url.searchParams.get('status') === 'available') {
                boxes.forEach(other => { other.checked = other === box; });
            }
        } else if (selectAllAction === 'create_transfer') {
            selectAllCreateTransfers();
        } else if (selectAllAction === 'accept_transfer') {
            selectAllIncomingAccepts();
        } else if (selectAllAction === 'accept_return') {
            selectAllReturnAccepts();
        }
    }

    boxes.forEach(box => {
        box.addEventListener('change', event => {
            if (box.checked && (acceptBoxes.some(other => other.checked) || incomingAcceptBoxes.some(other => !other.disabled && other.checked))) {
                box.checked = false;
                showSelectionMessage(mixedActionWarning);
                updateSelection();
                return;
            }
            const firstOther = boxes.find(other => other !== box && other.checked);
            if (box.checked && firstOther && groupKey(box) !== groupKey(firstOther)) {
                box.checked = false;
                showSelectionMessage('Select vehicles from the same brand and area to transfer them together.');
            } else {
                showSelectionMessage('');
            }
            updateSelection();
            if (event.isTrusted && box.checked && !firstOther && box.hasAttribute('data-auto-filter-available')) {
                filterAvailable(box);
            }
        });
    });

    acceptBoxes.forEach(box => {
        box.addEventListener('change', () => {
            if (box.checked && (boxes.some(other => other.checked) || incomingAcceptBoxes.some(other => !other.disabled && other.checked))) {
                box.checked = false;
                showSelectionMessage(mixedActionWarning);
            } else {
                showSelectionMessage('');
            }
            updateSelection();
        });
    });

    function syncBatchSiblingsForBox(box, checked) {
        const seriesCode = normalize(box.dataset.seriesCode || '');
        const toArea = normalize(box.dataset.toArea || '');
        if (!seriesCode) return;
        incomingAcceptBoxes.forEach(other => {
            if (other === box || other.disabled) return;
            if (normalize(other.dataset.seriesCode || '') === seriesCode && normalize(other.dataset.toArea || '') === toArea) {
                other.checked = checked;
            }
        });
    }

    acceptScopeSelect?.addEventListener('change', () => {
        if (acceptScopeSelect.value === 'batch') {
            incomingAcceptBoxes.filter(b => !b.disabled && b.checked).forEach(box => {
                syncBatchSiblingsForBox(box, true);
            });
            updateSelection();
        }
    });

    incomingAcceptBoxes.forEach(box => {
        box.addEventListener('change', () => {
            if (box.checked && (boxes.some(other => other.checked) || acceptBoxes.some(other => other.checked))) {
                box.checked = false;
                showSelectionMessage(mixedActionWarning);
            } else {
                showSelectionMessage('');
                if (acceptScopeSelect && !acceptScopeSelect.hidden && acceptScopeSelect.value === 'batch') {
                    syncBatchSiblingsForBox(box, box.checked);
                }
            }
            updateSelection();
        });
    });

    selectAllBox?.addEventListener('change', () => {
        if (!selectAllBox.checked) {
            boxes.forEach(b => { b.checked = false; });
            acceptBoxes.forEach(b => { b.checked = false; });
            incomingAcceptBoxes.forEach(b => { b.checked = false; });
            showSelectionMessage('');
            updateSelection();
            return;
        }
        const currentMode = activeCheckedMode();
        if (currentMode === 'create_transfer') {
            selectAllCreateTransfers();
            return;
        }
        if (currentMode === 'accept_transfer') {
            selectAllIncomingAccepts();
            return;
        }
        if (currentMode === 'accept_return') {
            selectAllReturnAccepts();
            return;
        }
        if (shouldPromptSelectAllAction() && openTransferActionSelectionModal()) {
            selectAllBox.checked = false;
            updateSelection();
            return;
        }
        const enabledIncoming = incomingAcceptBoxes.filter(b => !b.disabled);
        if (acceptBoxes.length > 0 && boxes.length === 0 && enabledIncoming.length === 0) {
            selectAllReturnAccepts();
            return;
        }
        if (enabledIncoming.length > 0 && boxes.length === 0 && acceptBoxes.length === 0) {
            selectAllIncomingAccepts();
            return;
        }
        selectAllCreateTransfers();
    });

    prepareButton.addEventListener('click', () => {
        const checkedAccept = acceptBoxes.filter(box => box.checked);
        if (checkedAccept.length > 0) {
            if (!acceptReturnForm || !acceptReturnIdsContainer) return;
            acceptReturnIdsContainer.replaceChildren();
            checkedAccept.forEach(box => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'transfer_ids[]';
                input.value = String(box.dataset.transferId || box.value);
                acceptReturnIdsContainer.appendChild(input);
            });
            prepareButton.disabled = true;
            if (actionLabelEl) actionLabelEl.textContent = 'Transmitting...';
            acceptReturnForm.submit();
            return;
        }

        const checkedIncoming = incomingAcceptBoxes
            .filter(box => !box.disabled && box.checked && box.dataset.modalUrl)
            .map(box => ({
                id: String(box.dataset.transferId || box.value),
                csNo: (box.dataset.csNo || String(box.value)).trim(),
                customer: (box.dataset.customer || '').trim(),
                fromArea: (box.dataset.fromArea || '').trim(),
                toArea: (box.dataset.toArea || '').trim(),
                seriesCode: (box.dataset.seriesCode || '').trim(),
                modalUrl: box.dataset.modalUrl,
                fullUrl: box.dataset.fullUrl || '',
            }));
        if (checkedIncoming.length > 0) {
            const isBatchScope = Boolean(acceptScopeSelect && !acceptScopeSelect.hidden && acceptScopeSelect.value === 'batch');
            if (isBatchScope) {
                const groupsByArea = new Map();
                checkedIncoming.forEach(item => {
                    const areaKey = normalize(item.toArea) || '__DEFAULT__';
                    if (!groupsByArea.has(areaKey)) groupsByArea.set(areaKey, []);
                    groupsByArea.get(areaKey).push(item);
                });
                const batchModalItems = [...groupsByArea.values()].map(group => {
                    const primary = group[0];
                    const ids = group.map(item => item.id);
                    const modalUrl = new URL(primary.modalUrl, window.location.href);
                    modalUrl.searchParams.set('accept_mode', 'batch');
                    if (ids.length > 1) {
                        modalUrl.searchParams.set('selected_transfer_ids', ids.join(','));
                    }
                    const fullUrlObj = primary.fullUrl ? new URL(primary.fullUrl, window.location.href) : null;
                    if (fullUrlObj) {
                        fullUrlObj.searchParams.set('accept_mode', 'batch');
                        if (ids.length > 1) {
                            fullUrlObj.searchParams.set('selected_transfer_ids', ids.join(','));
                        }
                    }
                    const csSummary = group.map(item => item.csNo).join(', ');
                    const routeText = primary.fromArea && primary.toArea ? `${primary.fromArea} → ${primary.toArea}` : '';
                    return {
                        ...primary,
                        batchIds: ids,
                        modalUrl: modalUrl.toString(),
                        fullUrl: fullUrlObj ? fullUrlObj.toString() : primary.fullUrl,
                        tabLabel: ids.length > 1 ? `${primary.toArea || primary.csNo} (${ids.length})` : primary.csNo,
                        tabTitle: ids.length > 1 ? `Whole Batch (${ids.length} vehicles): ${csSummary}` : primary.csNo,
                        subtitle: ids.length > 1
                            ? [`Whole Batch (${ids.length} vehicles)`, routeText, csSummary].filter(Boolean).join(' · ')
                            : [`Whole Batch`, `CS #${primary.csNo}`, routeText, primary.customer].filter(Boolean).join(' · '),
                    };
                });
                openIncomingModal(batchModalItems);
                return;
            }
            openIncomingModal(checkedIncoming);
            return;
        }

        if (!modal) return;
        const targets = [...new Map(boxes.filter(box => box.checked).map(box => [box.value, box])).values()];
        const primary = targets[0];
        if (!primary) return;
        const { brand, area, series } = primary.dataset;
        const { csNo, model, customer } = primary.closest('tr').dataset;

        targetIdsContainer.replaceChildren();
        targets.forEach(box => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'record_ids[]';
            input.value = box.value;
            targetIdsContainer.appendChild(input);
        });
        const primaryId = document.createElement('input');
        primaryId.type = 'hidden';
        primaryId.name = 'target_id';
        primaryId.value = primary.value;
        targetIdsContainer.appendChild(primaryId);

        if (targets.length === 1) {
            summaryTitle.textContent = `Vehicle CS No. ${csNo} (${brand} ${model}) - Customer: ${customer}`;
        } else {
            const csList = targets.map(box => box.closest('tr').dataset.csNo).join(', ');
            summaryTitle.textContent = `${targets.length} Vehicles Selected (${csList})`;
        }
        seriesItem.hidden = targets.length !== 1 || !series;
        currentSeriesEl.textContent = series || '';
        originAreaEl.textContent = area || '—';
        const originArea = normalize(area);
        [...toAreaSelect.options].forEach(option => {
            option.disabled = Boolean(option.value && normalize(option.value) === originArea);
        });
        toAreaSelect.value = '';
        notesTextarea.value = '';
        submitBtn.disabled = false;
        submitBtn.textContent = 'Generate Transfer Request';

        modal.style.display = 'flex';
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        prepareButton.setAttribute('aria-expanded', 'true');
        toAreaSelect.focus();
    });

    form?.addEventListener('submit', () => {
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Generating Transfer...';
        }
    });

    function closeModal() {
        if (!modal) return;
        modal.style.display = 'none';
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        prepareButton.setAttribute('aria-expanded', 'false');
        prepareButton.focus({ preventScroll: true });
    }

    modal?.querySelectorAll('[data-close-dialog]').forEach(button => button.addEventListener('click', closeModal));
    actionModal?.querySelectorAll('[data-close-transfer-action-dialog]').forEach(button => button.addEventListener('click', () => closePickerDialog(actionModal)));
    actionModal?.addEventListener('click', event => {
        if (event.target === actionModal) closePickerDialog(actionModal);
    });
    groupModal?.querySelectorAll('[data-close-transfer-group-dialog]').forEach(button => button.addEventListener('click', () => closePickerDialog(groupModal)));
    groupModal?.addEventListener('click', event => {
        if (event.target === groupModal) closePickerDialog(groupModal);
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        if (incomingModalOpen) {
            event.preventDefault();
            closeIncomingModal();
        } else if (actionModal && !actionModal.hidden) closePickerDialog(actionModal);
        else if (groupModal && !groupModal.hidden) closePickerDialog(groupModal);
        else if (modal && !modal.hidden) closeModal();
    });

    restoreSelection();
    updateSelection();
})();
</script>
<script>
(() => {
    const tableCard = document.getElementById('transferHistoryTableCard');
    const scroller = tableCard?.querySelector('.table-responsive');
    if (!tableCard || !scroller) return;
    const syncViewport = () => {
        if (scroller.clientWidth > 0) {
            tableCard.style.setProperty('--vehicle-table-viewport', `${scroller.clientWidth}px`);
        }
    };
    syncViewport();
    if (window.ResizeObserver) new window.ResizeObserver(syncViewport).observe(scroller);
    window.addEventListener('resize', syncViewport);
})();
</script>
@endpush
