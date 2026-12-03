@php
    $timelineUrl = route('rfp.timeline');
@endphp
<div class="timeline-tab-layout" data-timeline-table>
    <div class="toolbar-card rfp-filter-toolbar timeline-filter-toolbar">
        <form method="GET" action="{{ $timelineUrl }}" id="timelineFilterForm">
            @if(!request()->routeIs('rfp.timeline'))<input type="hidden" name="tab" value="timeline">@endif
            <div class="rfp-filter-toolbar-row">
                <div class="rfp-filter-toolbar-field rfp-filter-toolbar-search">
                    <label for="timelineSearchInput">Search requests</label>
                    <input type="search" id="timelineSearchInput" name="timeline_search" class="form-control" value="{{ request('timeline_search') }}" maxlength="255" placeholder="Search batch, RFP, vehicle, CS number or payee..." aria-label="Search timeline requests" aria-controls="timelineRequestsTable">
                </div>
                <div class="rfp-filter-toolbar-field timeline-area-field">
                    @unless($isAreaLocked)
                        <label for="timelineAreaFilter">Area</label>
                        <select id="timelineAreaFilter" name="timeline_area" class="form-control">
                            <option value="ALL" @selected(empty(request('timeline_area')) || strtoupper(request('timeline_area')) === 'ALL')>All areas</option>
                            @foreach(array_keys(\App\Services\RfpRates::all()) as $areaName)
                                <option value="{{ $areaName }}" @selected(request('timeline_area') === $areaName)>{{ $areaName }}</option>
                            @endforeach
                        </select>
                    @else
                        <span class="timeline-field-label">Area</span>
                        <div class="timeline-locked-area">🔒 Area: {{ $userTimelineArea }}</div>
                    @endunless
                </div>
                <div class="rfp-filter-toolbar-field timeline-status-field">
                    <label for="timelineStatusFilter">Status</label>
                    <select id="timelineStatusFilter" name="timeline_status" class="form-control">
                        <option value="" @selected(!request('timeline_status'))>Processing &amp; Processed Requests</option>
                        <option value="all" @selected(request('timeline_status') === 'all')>All requests</option>
                        <option value="on_going" @selected(request('timeline_status') === 'on_going')>On Going</option>
                        <option value="processing" @selected(request('timeline_status') === 'processing')>In processing</option>
                        <option value="processed" @selected(request('timeline_status') === 'processed')>Processed</option>
                    </select>
                </div>
                <div class="rfp-filter-toolbar-actions">
                    <button class="btn btn-primary" type="submit">Apply filters</button>
                    <a href="{{ $timelineUrl }}" class="btn btn-secondary">Reset</a>
                </div>
            </div>
        </form>
    </div>

    @php
        $timelineTablePrefs = is_array(auth()->user()->table_preferences['rfp-processing-timeline'] ?? null)
            ? auth()->user()->table_preferences['rfp-processing-timeline']
            : [];
        $savedTimelineTableWidth = is_numeric($timelineTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $timelineTablePrefs['table_width'])) : null;
        $savedTimelineTableHeight = is_numeric($timelineTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $timelineTablePrefs['table_height'])) : null;
    @endphp
    <section class="timeline-table-card {{ $savedTimelineTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" aria-labelledby="timelineTableTitle" @if($savedTimelineTableWidth !== null) style="--lto-table-width: {{ $savedTimelineTableWidth }}px;" @endif>
        <div class="timeline-table-heading lto-table-heading">
            <div>
                <h2>Processing timeline</h2>
                <p class="timeline-table-help">Expand a batch to view its complete processing history.</p>
            </div>
            <span class="timeline-result-count" id="timelineResultCount" role="status" aria-live="polite">{{ $timelineRequests->count() }} {{ \Illuminate\Support\Str::plural('batch', $timelineRequests->count()) }}</span>
        </div>
        <div class="timeline-table-scroll {{ $savedTimelineTableHeight !== null ? 'is-table-height-resized' : '' }}" role="region" aria-label="Request batch processing timeline" tabindex="0" @if($savedTimelineTableHeight !== null) style="--lto-table-height: {{ $savedTimelineTableHeight }}px;" @endif>
            <table class="gls-table timeline-requests-table lto-style-table" id="timelineRequestsTable" data-table-key="rfp-processing-timeline" data-table-label="Processing timeline" data-table-fill-width="true" data-table-row-height="auto" data-resizable-columns data-resizable-table>
                <caption class="timeline-sr-only">Request batches and their expandable step-by-step processing timelines</caption>
                <thead>
                    <tr>
                        <th scope="col" data-column-key="request-batch" data-default-width="220" data-min-width="180">Request batch</th>
                        <th scope="col" data-column-key="area-brand" data-default-width="200" data-min-width="170">Area / Brand</th>
                        <th scope="col" class="timeline-number-cell" data-column-key="vehicles" data-default-width="120" data-min-width="100">Vehicles</th>
                        <th scope="col" data-column-key="requested" data-default-width="150" data-min-width="130">Requested</th>
                        <th scope="col" class="timeline-amount-cell" data-column-key="total-amount" data-default-width="180" data-min-width="150">Total amount</th>
                        <th scope="col" data-column-key="status" data-default-width="180" data-min-width="150">Status</th>
                        <th scope="col" data-column-key="progress" data-default-width="220" data-min-width="180">Progress</th>
                        <th scope="col" data-column-key="processing-steps" data-default-width="130" data-min-width="100" data-table-pinned><span class="timeline-sr-only">Processing steps</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($timelineRequests as $timelineItem)
                        @php
                            $isImportedRegistration = $timelineItem instanceof \App\Models\LtoRecord;
                            $timelineKey = $isImportedRegistration ? '-'.$timelineItem->id : (string) $timelineItem->id;
                            $steps = collect($timelineItem->timeline_steps);
                            $completedStepsCount = $steps->where('status', 'completed')->count();
                            $totalStepsCount = $steps->count();
                            $progress = $totalStepsCount > 0 ? round(($completedStepsCount / $totalStepsCount) * 100) : 0;
                            $activeStep = $steps->firstWhere('status', 'failed') ?? $steps->firstWhere('status', 'current') ?? $steps->last();
                            $isSelected = request()->filled('selected_rfp') && (string) $selectedRfpId === $timelineKey;

                            if ($isImportedRegistration) {
                                $timelineDisplayStatus = app(\App\Services\LtoRequestWorkflow::class)->vehicleDisplayStatus($timelineItem, auth()->user());
                                $isProcessed = auth()->user()->isDealerPortalViewer() ? in_array(strtoupper($timelineDisplayStatus), ['COMPLETED', 'TRANSMITTED'], true) : in_array(strtoupper($timelineDisplayStatus), ['CLOSED', 'COMPLETED', 'REGISTERED', 'DONE', 'TRANSMITTED'], true);
                                $timelineLabel = 'Imported registration · '.$timelineItem->cs_no;
                                $timelineSubtitle = $timelineItem->customer;
                                $timelineArea = $timelineItem->region;
                                $timelineBrand = $timelineItem->brand;
                                $timelineVehicles = 1;
                                $timelineDate = $timelineItem->imported_closed_at ?? $timelineItem->created_at;
                                $timelineAmount = null;
                                $timelineTransferStatus = $timelineItem->transfer_status;
                                $timelineRequestType = 'Imported Registration';
                                $timelinePayee = '—';
                                $timelineShowUrl = route('lto.show', $timelineItem);
                                $searchIndex = collect([
                                    'Imported registration', $timelineItem->cs_no, $timelineItem->customer,
                                    $timelineItem->model, $timelineItem->brand, $timelineItem->region,
                                    $timelineItem->branch, $timelineItem->engine_no, $timelineItem->chassis_no,
                                ])->filter()->implode(' ');
                            } else {
                                $timelineDisplayStatus = app(\App\Services\LtoRequestWorkflow::class)->requestDisplayStatus($timelineItem, auth()->user());
                                $isProcessed = auth()->user()->isDealerPortalViewer() ? in_array(strtoupper($timelineDisplayStatus), ['COMPLETED', 'TRANSMITTED'], true) : in_array(strtoupper($timelineDisplayStatus), ['CLOSED', 'COMPLETED', 'REGISTERED', 'TRANSMITTED'], true);
                                $timelineLabel = $timelineItem->request_series_code ?: $timelineItem->rfp_number;
                                $timelineSubtitle = $timelineItem->rfp_number;
                                $timelineArea = $timelineItem->from_region;
                                $timelineBrand = $timelineItem->brand;
                                $timelineVehicles = $timelineItem->items_count;
                                $timelineDate = $timelineItem->requested_date ?? $timelineItem->created_at;
                                $timelineAmount = $timelineItem->total_amount;
                                $timelineTransferStatus = $timelineItem->transfer_status;
                                $timelineRequestType = $timelineItem->request_type;
                                $timelinePayee = $timelineItem->check_pay_to;
                                $timelineShowUrl = route('rfp.show', $timelineItem);
                                $searchIndex = collect([
                                    $timelineItem->request_series_code, $timelineItem->rfp_number, $timelineItem->brand, $timelineItem->from_region,
                                    $timelineItem->check_pay_to, $timelineItem->purpose,
                                    ...$timelineItem->items->pluck('item_description')->all(),
                                    ...$timelineItem->items->pluck('unit_snapshot.cs_no')->all(),
                                    ...$timelineItem->items->pluck('unit_snapshot.customer')->all(),
                                    ...$timelineItem->items->pluck('unit_snapshot.model')->all(),
                                    ...$timelineItem->items->pluck('record.cs_no')->all(),
                                    ...$timelineItem->items->pluck('record.customer')->all(),
                                    ...$timelineItem->items->pluck('record.model')->all(),
                                ])->filter()->implode(' ');
                            }
                            $isProcessed = $totalStepsCount > 0 && $completedStepsCount === $totalStepsCount;
                        @endphp
                        <tr class="timeline-batch-row" data-table-row-key="{{ $timelineKey }}" data-rfp-id="{{ $timelineKey }}" data-search-index="{{ mb_strtolower($searchIndex) }}">
                            <th scope="row" class="timeline-batch-identity">
                                <a href="{{ $timelineShowUrl }}">{{ $timelineLabel }}</a>
                                @if($timelineSubtitle)<span class="timeline-cell-secondary timeline-rfp-number">{{ $timelineSubtitle }}</span>@endif
                                @if(!$isImportedRegistration && (auth()->user()->isLTOSupervisor() || auth()->user()->isITAdmin()))
                                    <span class="timeline-cell-secondary timeline-responsible-lowkey" style="display:flex;align-items:center;gap:3px;font-size:11px;color:#64748b;margin-top:2px;" title="Staff responsible for this request">
                                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="opacity:0.75" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                        Responsible: {{ $timelineItem->requestedBy?->staffLabel() ?: 'Unassigned' }}
                                    </span>
                                @endif
                            </th>
                            <td>
                                <strong>{{ $timelineArea }}</strong>
                                <span class="timeline-cell-secondary">{{ $timelineBrand }}</span>
                            </td>
                            <td class="timeline-number-cell">{{ $timelineVehicles }}</td>
                            <td class="timeline-date-cell">{{ $timelineDate?->format('M d, Y') ?: '—' }}</td>
                            <td class="timeline-amount-cell">@if($timelineAmount !== null)&#8369;{{ number_format((float) $timelineAmount, 2) }}@else—@endif</td>
                            <td>
                                @include('components.status-card-badge', ['status' => $timelineDisplayStatus])
                                @if($timelineTransferStatus)
                                    <span class="timeline-cell-secondary">Transfer: {{ $timelineTransferStatus }}</span>
                                @endif
                            </td>
                            <td class="timeline-progress-cell">
                                <div class="timeline-progress-label"><span>{{ $completedStepsCount }}/{{ $totalStepsCount }} steps</span><strong>{{ $progress }}%</strong></div>
                                <div class="timeline-batch-progress {{ $isProcessed ? 'is-complete' : '' }}" role="progressbar" aria-label="Completed steps for {{ $timelineLabel }}" aria-valuenow="{{ $completedStepsCount }}" aria-valuemin="0" aria-valuemax="{{ $totalStepsCount }}">
                                    <span style="width: {{ $progress }}%"></span>
                                </div>
                                <span class="timeline-cell-secondary timeline-current-step">{{ $activeStep['title'] ?? 'Awaiting processing' }}</span>
                            </td>
                            <td class="timeline-toggle-cell">
                                <button type="button" class="timeline-batch-toggle" id="timeline-toggle-{{ $timelineKey }}" aria-expanded="{{ $isSelected ? 'true' : 'false' }}" aria-controls="timeline-view-{{ $timelineKey }}" aria-label="{{ $isSelected ? 'Hide' : 'Show' }} processing steps for {{ $timelineLabel }}" data-batch-label="{{ $timelineLabel }}" hidden>
                                    <span data-toggle-label>{{ $isSelected ? 'Hide steps' : 'View steps' }}</span>
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
                                </button>
                            </td>
                        </tr>
                        <tr class="timeline-batch-details-row" id="timeline-view-{{ $timelineKey }}">
                            <td colspan="8">
                                <div class="timeline-batch-details" role="region" aria-label="Processing steps for {{ $timelineLabel }}">
                                    <div class="timeline-summary-header">
                                        <div>
                                            <h3>{{ $timelineRequestType }} <span aria-hidden="true">&middot;</span> {{ $isImportedRegistration ? 'Vehicle' : 'Payee' }}: <strong>{{ $isImportedRegistration ? $timelineItem->cs_no : $timelinePayee }}</strong></h3>
                                        </div>
                                        <div class="rfp-actions timeline-history-actions">
                                            @if($isImportedRegistration)
                                                <a href="{{ $timelineShowUrl }}" class="btn btn-secondary">Open Record &rarr;</a>
                                            @else
                                                <a href="{{ $timelineShowUrl }}" class="btn btn-secondary">Open Request &rarr;</a>
                                                @if(auth()->user()->canViewRfpFees())
                                                    <a href="{{ route('rfp.export', $timelineItem) }}" class="btn btn-secondary" data-loading-skip>Export PDF</a>
                                                @endif
                                                @include('admin._request-controls', ['rfp' => $timelineItem, 'showRemoval' => false])
                                            @endif
                                        </div>
                                    </div>
                                    <div class="timeline-steps-scroll" role="region" aria-label="Horizontal processing timeline for {{ $timelineLabel }}" tabindex="0">
                                        @include('rfp._timeline-steps', ['rfp' => $timelineItem])
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr class="timeline-empty-row">
                            <td colspan="8">
                                <div class="timeline-empty-state lto-table-empty-state">
                                    <strong>No matching request batches</strong>
                                    <p>@if($isAreaLocked && $userTimelineArea)No requests match the selected filters for {{ $userTimelineArea }}.@else No requests match the selected filters.@endif Try another search or reset the filters.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
