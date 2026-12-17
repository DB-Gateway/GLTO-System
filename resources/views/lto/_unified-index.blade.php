@php
    $vehicleTable = true;
    $requestComposer = $requestComposer ?? null;
    $composerIds = $requestComposer ? $requestComposer['records']->modelKeys() : [];
    $composerAnchorId = $rows->first(fn ($entry) => in_array($entry['record']->id, $composerIds, true))['record']->id ?? null;
    $unitsOnly = $scope === 'unrequested';
    $requestSelectionOwners = [];
    $tablePreferences = auth()->user()->lto_table_preferences ?? ['column_widths' => [], 'row_height' => null, 'row_heights' => []];
    $savedTableWidth = is_numeric($tablePreferences['table_width'] ?? null) ? max(360, min(3000, (int) $tablePreferences['table_width'])) : null;
    $savedTableHeight = is_numeric($tablePreferences['table_height'] ?? null) ? max(180, min(2000, (int) $tablePreferences['table_height'])) : null;
    $vehicleFields = \App\Support\VehicleFields::orderedTableDefinitions($tablePreferences['column_order'] ?? []);
    $canPrepareTransmittal = auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor();
    $unitStatusKey = strtolower(str_replace(' ', '_', trim($completionStatus)));
    $rfpType = $rfpType ?? (string) request()->query('rfp_type', '');
    $rfpTypeLabels = ['registration' => 'RFP Registration', 'short_payment' => 'RFP Short Payment'];
    $rfpTypeLabel = $rfpTypeLabels[$rfpType] ?? null;
    $statusLabels = \App\Support\VehicleStatusFilters::completionOptions(auth()->user());
    $transmittalFilterLabel = (\App\Services\LtoRequestWorkflow::TRANSMITTAL_STATUS_LABELS + \App\Services\LtoRequestWorkflow::LTO_TRANSMITTAL_STATUS_LABELS)[$transmittalStatus] ?? null;

    $dashboardCard = request()->query('dashboard_card');
    $dashboardCardLabel = null;
    $isUnitsOverview = $scope === 'units' && request()->query('scope') === 'units' && $transmittalStatus === '';
    if ($isUnitsOverview && is_string($dashboardCard)) {
        $cardUnitStatus = $dashboardCard === 'original_cr_statuses' ? 'original_cr_available' : '';
        if ($unitStatusKey === $cardUnitStatus) {
            $dashboardCardLabel = \App\Support\VehicleStatusFilters::dashboardOverviewLabels(auth()->user())[$dashboardCard] ?? null;
        }
    }
    $vehicleFilterLabel = $dashboardCardLabel;
    if ($vehicleFilterLabel === null && ($unitStatusKey !== '' || $isUnitsOverview)) {
        $vehicleFilterLabel = $statusLabels[$unitStatusKey] ?? null;
    }
@endphp

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/unified-processing.css') }}?v={{ filemtime(public_path('css/unified-processing.css')) }}">
@endpush
@pushOnce('styles', 'customer-transmittal-css')
    <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
@endPushOnce

<div class="unified-page">
    <div class="unified-heading">
        <div>
            @if(!empty($importDrafts))
                @include('lto._import-draft')
            @endif
        </div>
        <div class="unified-actions">
            <a href="{{ route('lto.export', request()->except(['page', 'units_page'])) }}" class="btn btn-secondary" data-loading-skip title="Export vehicle information for importing">
                @include('components.processing-icon', ['icon' => 'download'])
                Export
            </a>
            @can('manage-vehicle-records')
                <button type="button" class="btn btn-secondary" data-open-dialog="importModal">Import</button>
            @endcan
            @can('manage-vehicle-records')
                <a href="{{ route('lto.create') }}" class="btn btn-primary">New Entry</a>
            @endcan
        </div>
    </div>

    <div class="toolbar-card unified-toolbar unified-toolbar--lto">
        <form method="GET" action="{{ route('lto.index') }}" data-processing-filters
            data-filter-brands="{{ json_encode(($allBrands ?? $brands)->values()) }}"
            data-filter-branch-catalog="{{ json_encode($branchFilterCatalog ?? []) }}"
            data-filter-brand-regions="{{ json_encode($brandFilterRegions ?? []) }}">
            @if($scope === 'requests' || request()->query('scope') === 'units')<input type="hidden" name="scope" value="{{ $scope }}">@endif
            @if($dashboardCardLabel !== null)<input type="hidden" name="dashboard_card" value="{{ $dashboardCard }}">@endif
            @if($completionStatus !== '')<input type="hidden" name="unit_status" value="{{ $completionStatus }}">@endif
            @if($transmittalStatus !== '')<input type="hidden" name="transmittal_status" value="{{ $transmittalStatus }}">@endif
            @if($rfpType !== '')<input type="hidden" name="rfp_type" value="{{ $rfpType }}">@endif
            @foreach(['sort_by', 'sort_order', 'per_page'] as $persistentFilter)
                @if(request()->filled($persistentFilter))<input type="hidden" name="{{ $persistentFilter }}" value="{{ request($persistentFilter) }}">@endif
            @endforeach
            <div class="unified-filter-primary unified-lto-filter-grid unified-lto-filter-grid--vehicles @if(auth()->user()->isDealers()) unified-lto-filter-grid--dealer @endif @if(auth()->user()->isCNC() || ((auth()->user()->isLTOSupervisor() || auth()->user()->isITAdmin() || auth()->user()->isLTOAdmin()) && isset($processors) && $processors->isNotEmpty())) unified-lto-filter-grid--with-processor @endif">
                <div class="unified-search-label" data-processing-search data-search-url="{{ route('lto.search') }}">
                    <label for="processingSearch">{{ auth()->user()->isCNC() ? 'Search vehicles' : 'Search vehicles, requests and files' }}</label>
                    <div class="unified-search-control">
                        @include('components.processing-icon', ['icon' => 'search'])
                        <input type="search" id="processingSearch" class="form-control" name="search" value="{{ $search }}" maxlength="255" placeholder="{{ auth()->user()->isCNC() ? 'CS no., customer or model…' : 'CS no., customer, RFP or file name…' }}" autocomplete="off" role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false" aria-controls="processingSearchResults">
                        <div class="unified-search-dropdown" data-search-dropdown hidden>
                            <p class="unified-search-status" data-search-status role="status" aria-live="polite"></p>
                            <div id="processingSearchResults" class="unified-search-results" data-search-results role="listbox" aria-label="Matching vehicles, requests and uploaded files"></div>
                            <button type="submit" class="unified-search-view-all">View matching vehicles in the table &rarr;</button>
                        </div>
                    </div>
                </div>
                @unless(auth()->user()->isDealers())
                <label>Brand
                    <select class="form-control" name="brand">
                        <option value="">All brands</option>
                        @foreach($brands as $brandOption)<option value="{{ $brandOption }}" @selected(strcasecmp((string) ($selectedBrand ?? request('brand', '')), (string) $brandOption) === 0)>{{ $brandOption }}</option>@endforeach
                    </select>
                </label>
                <label>Branch
                    <select class="form-control" name="branch">
                        <option value="">All branches</option>
                        @foreach($branches as $branchOption)<option value="{{ $branchOption }}" @selected(strcasecmp((string) $branch, (string) $branchOption) === 0)>{{ $branchOption }}</option>@endforeach
                    </select>
                </label>
                @if(count($regions) > 1)
                <label>Region
                    <select class="form-control" name="area">
                        <option value="">All regions</option>
                        @foreach($regions as $areaOption)<option value="{{ $areaOption }}" @selected(strcasecmp((string) $area, (string) $areaOption) === 0)>{{ $areaOption }}</option>@endforeach
                    </select>
                </label>
                @endif
                @endunless
                @if(auth()->user()->isCNC())
                    <label for="bankFilter">Bank
                        <select id="bankFilter" class="form-control" name="bank">
                            <option value="">All banks</option>
                            @foreach($banks ?? [] as $bankOption)
                                <option value="{{ $bankOption }}" @selected(strcasecmp((string) ($bank ?? ''), (string) $bankOption) === 0)>{{ $bankOption }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if((auth()->user()->isLTOSupervisor() || auth()->user()->isITAdmin() || auth()->user()->isLTOAdmin()) && isset($processors) && $processors->isNotEmpty())
                    <label for="processorFilter">Processor
                        <select id="processorFilter" class="form-control" name="processor">
                            <option value="">All Processors</option>
                            @foreach($processors as $processorOption)
                                <option value="{{ $processorOption->id }}" @selected((string) $processor === (string) $processorOption->id)>
                                    {{ $processorOption->name }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <label for="releaseMonth">Release Month
                    <input type="month" id="releaseMonth" class="form-control" name="release_month" value="{{ $releaseMonth }}">
                </label>
                <div class="unified-filter-buttons">
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <a href="{{ route('lto.index') }}" class="unified-reset" title="Reset search and filters">Reset</a>
                </div>
            </div>
        </form>
    </div>

    @if(request()->hasAny(['scope', 'unit_search', 'request_search', 'search', 'brand', 'branch', 'unit_branch', 'area', 'from_region', 'bank', 'processor', 'unit_status', 'status', 'transmittal_status', 'rfp_type', 'release_month']))
        <div class="filter-pill-bar unified-filter-summary">
            <span>{{ number_format($totalFilteredRows ?? $rows->total()) }} matching rows
                @if($vehicleFilterLabel) · <strong>{{ $vehicleFilterLabel }}</strong> @endif
                @if($transmittalFilterLabel) · <strong>{{ $transmittalFilterLabel }}</strong> @endif
                @if($rfpTypeLabel) · <strong>{{ $rfpTypeLabel }}</strong> @endif
                @if($search) · Search: <strong>{{ $search }}</strong> @endif
                @if(request('brand')) · Brand: <strong>{{ request('brand') }}</strong> @endif
                @if($branch) · Branch: <strong>{{ $branch }}</strong> @endif
                @if($area) · Region: <strong>{{ $area }}</strong> @endif
                @if(!empty($bank)) · Bank: <strong>{{ $bank }}</strong> @endif
                @if($selectedProcessorUser) · Processor: <strong>{{ $selectedProcessorUser->name }}</strong> @elseif(strtolower((string) $processor) === 'unassigned') · Processor: <strong>Unassigned</strong> @endif
                @if($releaseMonth) · Release month: <strong>{{ \Carbon\CarbonImmutable::createFromFormat('!Y-m', $releaseMonth)->format('F Y') }}</strong> @endif
            </span>
            <a href="{{ route('lto.index') }}" class="clear-btn">&times; Clear all filters</a>
        </div>
    @endif
    <div class="unified-composer-status" data-request-composer-status role="status" aria-live="polite" hidden></div>
    <div class="table-card unified-table-card unified-table-card--vehicles {{ $unitsOnly ? 'unified-table-card--units' : '' }} {{ $savedTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" @if($savedTableWidth !== null) style="--lto-table-width: {{ $savedTableWidth }}px;" @endif>
        <div class="unified-table-heading">
            @if(auth()->user()->can('create-payment-requests'))
                <div class="transmittal-group-controls" data-vehicle-rfp-controls>
                    <label class="transmittal-group-label" for="vehicleRfpGroupType">
                        <select id="vehicleRfpGroupType" class="form-control form-control-sm" data-vehicle-rfp-type data-auto-filter="true" data-current-page="{{ $rows->currentPage() }}" aria-label="Filter and select RFP request type">
                            <option value="" @selected($rfpType === '')>All</option>
                            @foreach($rfpTypeLabels as $value => $label)
                                <option value="{{ $value }}" @selected($rfpType === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="button" class="btn btn-primary btn-sm" id="vehicleRfpSelectAllBtn" data-vehicle-rfp-proceed data-short-payment-draft-url="{{ route('rfp.short-payment-draft.store') }}" aria-expanded="{{ $composerAnchorId ? 'true' : 'false' }}" aria-controls="unitRequestComposer" disabled>
                        <span data-vehicle-rfp-proceed-label>{{ $rfpTypeLabel ? 'Create '.$rfpTypeLabel : 'Proceed with RFP' }}</span>
                        <span data-vehicle-rfp-selected-count></span>
                    </button>
                </div>
            @endif
            <div class="unified-table-tools">
                <button type="button" class="btn btn-secondary btn-sm" data-reset-table hidden>Reset table</button>
                <span class="unified-table-save-status" data-table-preferences-status role="status" aria-live="polite" hidden></span>
                <button type="button" class="btn btn-secondary btn-sm" data-retry-table-preferences hidden>Retry save</button>
                <span class="unified-result-count">{{ number_format($rows->total()) }} vehicles</span>
                <button type="button" class="unified-group-toggle-btn" data-toggle-rfp-grouping aria-pressed="false" title="Group showing vehicles by linked RFP request or transfer series" aria-label="Group showing vehicles by linked RFP request or transfer series">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <path d="M12 2 2 7l10 5 10-5-10-5Z"/>
                        <path d="m2 17 10 5 10-5"/>
                        <path d="m2 12 10 5 10-5"/>
                    </svg>
                </button>
            </div>
        </div>
        <div class="unified-selection-bars"></div>
        @if(auth()->user()->can('create-payment-requests'))
            <p class="request-selection-hint unified-row-selection-message" data-unit-message role="status" aria-live="polite" hidden></p>
        @endif

        <div class="table-responsive {{ $savedTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedTableHeight !== null) style="--lto-table-height: {{ $savedTableHeight }}px;" @endif>
            <table class="gls-table unified-table" id="unifiedProcessingTable" data-table-reference="true"
                data-resizable-columns data-resizable-table data-default-column-order="{{ json_encode(array_keys(\App\Support\VehicleFields::tableDefinitions())) }}" data-preferences-url="{{ route('profile.lto-table-preferences.update') }}" data-table-preferences="{{ json_encode($tablePreferences) }}">
                <thead><tr>
                    <th scope="col" data-export-ignore>
                        @if(auth()->user()->can('create-payment-requests'))
                            <input type="checkbox" data-select-all-units aria-label="Select all available vehicles on this page for the same request type, brand and area">
                        @else
                            Select
                        @endif
                    </th>
                    @foreach($vehicleFields as $field => $definition)
                        @include('lto._sortable-header')
                        @if($field === 'cs_no')
                            <th scope="col" data-vehicle-documents data-export-ignore>Documents</th>
                        @endif
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse($rows as $entry)
                        @include('lto._unified-unit-row', ['rec' => $entry['record']])
                        @if($requestComposer && $entry['record']->id === $composerAnchorId)
                            <tr id="unitRequestComposer" class="unified-row-composer" data-row-composer data-anchor-id="{{ $composerAnchorId }}" data-export-content-ignore>
                                <td colspan="{{ count($vehicleFields) + 2 }}">
                                    <div class="unified-row-composer-content">@include('lto._request-composer')</div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="{{ count($vehicleFields) + 2 }}" class="rfp-empty">
                            <div class="lto-table-empty-state">
                                @include('components.processing-icon', ['icon' => $unitsOnly ? 'layers' : 'search'])
                                <strong>{{ $unitsOnly ? 'No unrequested vehicles found' : 'No matching results' }}</strong>
                                <span>Try another search or adjust the filters above.</span>
                            </div>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('lto._table-pagination')
    </div>
    @if($requestComposer && !$composerAnchorId)
        <template data-pending-request-composer>@include('lto._request-composer')</template>
    @endif
</div>

@include('lto._unified-dialogs')
<x-document-viewer context="lto" />

@push('scripts')

    <script src="{{ asset('js/lto-cell-scroll.js') }}?v={{ filemtime(public_path('js/lto-cell-scroll.js')) }}" defer></script>
    <script src="{{ asset('js/processing-search.js') }}?v={{ filemtime(public_path('js/processing-search.js')) }}" defer></script>
    <script src="{{ asset('js/unified-processing.js') }}?v={{ filemtime(public_path('js/unified-processing.js')) }}" defer></script>
    <script src="{{ asset('js/lto-physical-plate.js') }}?v={{ filemtime(public_path('js/lto-physical-plate.js')) }}" defer></script>
    <script src="{{ asset('js/lto-original-cr.js') }}?v={{ filemtime(public_path('js/lto-original-cr.js')) }}" defer></script>
    <script src="{{ asset('js/lto-request-composer.js') }}?v={{ filemtime(public_path('js/lto-request-composer.js')) }}" defer></script>
@endpush
