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
    $userArea = \App\Services\RfpRates::canonicalArea($user->region ?? '');
    $workflowService = app(\App\Services\LtoRequestWorkflow::class);
    $userAliases = $userArea !== '' ? $workflowService->areaAliases($userArea) : [];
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
    $isRegionalTransferUser = $userArea !== '' && !$user->isITAdmin() && !$user->isLTOAdmin() && !$user->isCNC();
    $activeTab = $activeTransferType === 'in' && $activeStatusFilter === 'awaiting-approval' ? 'incoming' : 'history';
    $canRequestTransfers = $user->can('request-area-transfers');
    $tablePreferences = $user->lto_table_preferences ?? ['column_widths' => [], 'row_height' => null, 'row_heights' => []];
    $transferTablePreferences = is_array($user->table_preferences['area-transfers'] ?? null) ? $user->table_preferences['area-transfers'] : [];
    $savedTransferTableWidth = is_numeric($transferTablePreferences['table_width'] ?? null) ? max(360, min(3000, (int) $transferTablePreferences['table_width'])) : null;
    $savedTransferTableHeight = is_numeric($transferTablePreferences['table_height'] ?? null) ? max(180, min(2000, (int) $transferTablePreferences['table_height'])) : null;
    $vehicleFields = \App\Support\VehicleFields::orderedTableDefinitions($tablePreferences['column_order'] ?? []);
    $transferColSpan = count($vehicleFields) + ($canRequestTransfers ? 2 : 1);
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
                        <select id="historyTransferTypeFilter" class="form-control" name="transfer_type" data-user-area="{{ $isRegionalTransferUser ? $userArea : '' }}">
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
                @if($canRequestTransfers)
                    <button type="button" class="btn btn-primary btn-sm" id="vehicleTransferPrepareBtn" data-transfer-prepare
                        data-current-page="{{ $transferEntries->currentPage() }}" aria-haspopup="dialog" aria-controls="ltoTransferModal" aria-expanded="false" disabled>
                        Prepare Transfer<span data-transfer-selected-count></span>
                    </button>
                @endif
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

            @if($canRequestTransfers)
                <p class="request-selection-hint unified-row-selection-message" data-transfer-selection-message role="status" aria-live="polite" hidden></p>
            @endif

            <div class="table-responsive {{ $savedTransferTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedTransferTableHeight !== null) style="--lto-table-height: {{ $savedTransferTableHeight }}px;" @endif>
                <table class="gls-table unified-table lto-style-table" id="unifiedProcessingTable" data-table-key="area-transfers" data-table-label="Area transfers" data-resizable-columns data-resizable-table>
                    <thead>
                        <tr>
                            @if($canRequestTransfers)
                                <th scope="col" data-export-ignore style="width:42px">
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
                                $isIncomingRequest = $isTransferRow && $transfer->isAwaitingApproval() && ($user->isITAdmin() || in_array(strtoupper((string) $transfer->to_area), $userAliases, true));
                                $statusCategory = $isTransferRow ? match($transfer->status) {
                                    'Accepted' => 'transferred',
                                    'Rejected' => 'rejected',
                                    'Cancelled' => 'cancelled',
                                    default => 'awaiting-approval',
                                } : 'available';
                                $searchIndex = $isTransferRow
                                    ? $transfer->searchIndex('history').' '.$transfer->searchIndex('incoming')
                                    : strtolower(trim(implode(' ', array_filter([$rec?->cs_no, $rec?->brand, $rec?->model, $rec?->customer, $rec?->region, $rec?->branch, $rec?->engine_no, $rec?->chassis_no, 'available']))));
                                $displayLocation = $v ? ($v->region ?: ($v->branch ?: 'Unassigned')) : ($transfer?->to_area ?: 'Unassigned');
                                $canonicalVehicleArea = $rec ? \App\Services\RfpRates::canonicalArea((string) ($rec->region ?: $rec->branch)) : '';
                                $isTransferableRow = $canRequestTransfers && $rec !== null && in_array((int) $rec->id, $transferableVehicleIds ?? [], true);
                                $displayCsNo = $rec && filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : ($rfp?->rfp_number ?: ($transfer ? 'REQ #'.$transfer->id : '-'));
                                $rowViewUrl = $rec
                                    ? route('lto.show', array_filter([
                                        'record' => $rec,
                                        'section' => $isTransferRow ? 'transfer' : 'vehicle',
                                        'transfer_id' => $transfer?->id,
                                        'from' => 'transfers',
                                    ])).($isTransferRow ? '#section-transfer' : '#section-vehicle')
                                    : ($transfer ? route('transfers.show', $transfer) : '#');
                                $rowViewLabel = 'View '.($isTransferRow ? 'transfer for '.$displayCsNo : ($rec ? 'vehicle '.$displayCsNo : 'transfer #'.$transfer?->id));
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
                                @if($canRequestTransfers)
                                    <td data-unit-selection-cell data-export-ignore>
                                        <span class="unified-group-badge-cell" data-group-badge-cell data-export-content-ignore hidden></span>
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
                                            @if(!$isTransferableRow) title="Only unprocessed vehicles in your area can be transferred" @endif>
                                    </td>
                                @endif

                                <td @unless($canRequestTransfers) data-unit-selection-cell @endunless data-export-ignore>
                                    @unless($canRequestTransfers)
                                        <span class="unified-group-badge-cell" data-group-badge-cell data-export-content-ignore hidden></span>
                                    @endunless
                                    <div class="unified-cell-content transfer-route-cell">
                                        @if($isTransferRow)
                                            <div class="transfer-route-badge">
                                                <span>{{ $transfer->from_area }}</span>
                                                <span class="transfer-route-arrow">&rarr;</span>
                                                <span>{{ $transfer->to_area }}</span>
                                            </div>
                                            @if($transfer->isRejected())
                                                <span class="badge transfer-status-badge transfer-status-rejected" data-static-status-badge data-loading-exempt style="cursor:default">Transfer Rejected</span>
                                            @else
                                                @include('transfers._status', ['transferStatus' => $transfer->status])
                                            @endif
                                            @if($transfer->isAccepted())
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
                            Submit Transfer Request
                        </button>
                    </div>
                </form>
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
    if (!modal || !prepareButton) return;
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
    const selectionCount = prepareButton.querySelector('[data-transfer-selected-count]');

    const normalize = value => (value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    const boxes = [...document.querySelectorAll('[data-unit-select][data-transfer-selectable="true"]')];
    const groupKey = box => `${normalize(box.dataset.area)}|${normalize(box.dataset.brand)}`;
    const selectedRecordParam = 'transfer_selected_record';

    function showSelectionMessage(msg = '') {
        if (!selectionMsg) return;
        selectionMsg.textContent = msg;
        selectionMsg.hidden = !msg;
    }

    function updateSelection() {
        const checked = boxes.filter(b => b.checked);
        const count = new Set(checked.map(box => box.value)).size;

        if (selectAllBox) {
            const firstChecked = checked[0];
            const eligibleInGroup = firstChecked ? boxes.filter(b => groupKey(b) === groupKey(firstChecked)) : boxes;
            selectAllBox.disabled = boxes.length === 0;
            selectAllBox.checked = eligibleInGroup.length > 0 && checked.length === eligibleInGroup.length;
            selectAllBox.indeterminate = checked.length > 0 && !selectAllBox.checked;
        }

        boxes.forEach(box => {
            box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked);
        });

        prepareButton.disabled = count === 0;
        selectionCount.textContent = count ? ` (${count})` : '';
    }

    function filterAvailable(box) {
        const url = new URL(window.location.href);
        ['page', 'history_page', 'units_page', 'selected_history', 'selected_incoming'].forEach(param => url.searchParams.delete(param));
        url.searchParams.set('status', 'available');
        url.searchParams.set(selectedRecordParam, box.value);
        window.location.href = url.href;
    }

    function restoreSelection() {
        const url = new URL(window.location.href);
        const recordId = url.searchParams.get(selectedRecordParam);
        if (!recordId) return;
        const box = boxes.find(box => box.value === recordId);
        if (box && url.searchParams.get('status') === 'available') {
            boxes.forEach(other => { other.checked = other === box; });
        }
        url.searchParams.delete(selectedRecordParam);
        const currentPage = Number(prepareButton.dataset.currentPage);
        if (currentPage > 1) url.searchParams.set('page', currentPage);
        window.history.replaceState(window.history.state, '', url);
    }

    boxes.forEach(box => {
        box.addEventListener('change', event => {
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

    selectAllBox?.addEventListener('change', () => {
        if (!selectAllBox.checked) {
            boxes.forEach(b => { b.checked = false; });
            showSelectionMessage('');
        } else {
            const first = boxes.find(b => b.checked) || boxes[0];
            const key = first ? groupKey(first) : '';
            boxes.forEach(b => { b.checked = groupKey(b) === key; });
            showSelectionMessage(boxes.some(b => groupKey(b) !== key)
                ? 'Selected available vehicles from one brand and area. Other groups need a separate transfer.' : '');
        }
        updateSelection();
    });

    prepareButton.addEventListener('click', () => {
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
        submitBtn.textContent = 'Submit Transfer Request';

        modal.style.display = 'flex';
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        prepareButton.setAttribute('aria-expanded', 'true');
        toAreaSelect.focus();
    });

    form?.addEventListener('submit', () => {
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Submitting Transfer...';
        }
    });

    function closeModal() {
        modal.style.display = 'none';
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        prepareButton.setAttribute('aria-expanded', 'false');
        prepareButton.focus({ preventScroll: true });
    }

    modal.querySelectorAll('[data-close-dialog]').forEach(button => button.addEventListener('click', closeModal));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !modal.hidden) closeModal();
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
