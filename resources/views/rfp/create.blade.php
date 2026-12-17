@extends('layouts.app')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
<link rel="stylesheet" href="{{ asset('css/rfp-preview-mode.css') }}?v={{ filemtime(public_path('css/rfp-preview-mode.css')) }}">
@endpush
@section('content')
@php
    $displayText = fn($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
    $isRegistration = old('request_type', $requestType) !== 'LTO Fees - Short Payment';
    $startEditing = $errors->any();
    if ($isRegistration) {
        $processors = array_values(array_filter($processors, fn ($processor) => strcasecmp(trim((string) $processor), 'Others') !== 0));
    }
    $selectedRegion = $region;
    $selectedBrand = $brand;
    $selectedIds = array_map('strval', $selectedRecordIds);
    $requestDraft = $requestDraft ?? [];
    $hasUnitDraft = !empty($requestDraft);
    $inlinePlateRequestComposer = (bool) old('registration_plate_request_composer', $requestDraft['registration_plate_request_composer'] ?? false);
    $selectedBranch = $availableRecords->filter(fn ($unit) => in_array((string) $unit->id, $selectedIds, true))->pluck('branch')->filter()->unique()->implode(', ');
    $selectedBranch = $selectedBranch ?: ($requestDraft['branch'] ?? '');
    $eligibleRecordCount = $availableRecords->filter(fn ($unit) => (bool) $unit->rfp_selectable)->count();
    $processingChannel = $processingChannel ?? old('processing_channel', 'Gateway Liason');
    $thirdPartyPayees = $thirdPartyPayees ?? \App\Services\RfpRates::thirdPartyPayees($selectedRegion, $selectedBrand);
    $defaultLtoPayee = \App\Services\RfpRates::ltoPayeeFor($selectedRegion, $selectedBrand);
    $defaultThirdPartyPayee = \App\Services\RfpRates::thirdPartyPayeeFor($selectedRegion, $selectedBrand);
    $selectedPayee = old('check_pay_to', $requestDraft['check_pay_to'] ?? (request()->filled('check_pay_to') ? request('check_pay_to') : ($isRegistration ? '' : ($processingChannel === 'Rehistro PH' ? $defaultThirdPartyPayee : $defaultLtoPayee))));
    if (is_string($selectedPayee)) $selectedPayee = \App\Services\RfpRates::canonicalPayee($selectedPayee, $selectedRegion) ?? $selectedPayee;
    $matchedProcessor = collect($processors)->first(fn ($proc) => strcasecmp((string) $proc, (string) $selectedPayee) === 0);
    if ($matchedProcessor !== null) {
        $selectedPayee = $matchedProcessor;
    } elseif (!in_array($selectedPayee, $processors, true)) {
        $selectedPayee = $isRegistration ? '' : ($processors[0] ?? $defaultThirdPartyPayee);
    }
    $processingChannel = \App\Services\RfpRates::isThirdPartyPayee($selectedPayee, $selectedRegion, $selectedBrand) ? 'Rehistro PH' : 'Gateway Liason';
    $usesLiaisonConvenienceFee = $inlinePlateRequestComposer && $isRegistration && $selectedPayee !== '' && $processingChannel === 'Gateway Liason';
    $showsConvenienceFee = $processingChannel === 'Rehistro PH' || $usesLiaisonConvenienceFee;
    $defaultConvenienceFee = $usesLiaisonConvenienceFee ? '' : ($requestConvenienceFee ?? '60.00');
    $selectedConvenienceFee = old('convenience_fee', $requestDraft['convenience_fee'] ?? $defaultConvenienceFee);
    $selectedFromDepartment = 'LTO '.(auth()->user()->canAccessArea($selectedRegion) ? $selectedRegion : (auth()->user()->assignedArea() ?? $selectedRegion)).' Department';
    $selectedToDepartment = old('to_department', $requestDraft['to_department'] ?? 'Finance Department');
    $defaultRequestedDate = old('requested_date', $requestDraft['requested_date'] ?? now('Asia/Manila')->format('Y-m-d'));
    $previewRequestedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $defaultRequestedDate, new \DateTimeZone('Asia/Manila'));
    if (!$previewRequestedDate || $previewRequestedDate->format('Y-m-d') !== $defaultRequestedDate) $previewRequestedDate = null;
    $defaultSeriesCode = old('request_series_code', $requestDraft['request_series_code'] ?? $suggestedSeriesCode);
    $defaultPaymentMode = old('payment_mode', 'Check');
    $defaultPurpose = old('purpose', $isRegistration ? 'Payment for vehicle registration fees, including applicable convenience and service charges.' : 'Short payment for vehicle registration fees.');
    $defaultPreparedBy = old('prepared_by', auth()->user()->name);
    $defaultCheckedBy = old('checked_by', '');
    $defaultRequestingApprover = old('requesting_approver', '');
    $defaultFinanceApprover = old('finance_approver', '');

    $initialShortPaymentRows = collect((array) old('short_payments', $requestDraft['short_payments'] ?? []))->filter(fn ($row) => is_array($row));
    $initialValuedShortPaymentIds = !$isRegistration
        ? $initialShortPaymentRows
            ->filter(fn ($spRow) => is_numeric($spRow['amount'] ?? null) && (float) $spRow['amount'] > 0)
            ->pluck('lto_record_id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all()
        : [];
    $initialSelectedUnits = $availableRecords->filter(fn ($unit) => $unit->rfp_selectable && in_array((string) $unit->id, $selectedIds, true));
    $initialSelectedCount = $isRegistration
        ? $initialSelectedUnits->count()
        : ($initialValuedShortPaymentIds !== []
            ? $availableRecords->filter(fn ($unit) => in_array((string) $unit->id, $initialValuedShortPaymentIds, true))->count()
            : $availableRecords->filter(fn ($unit) => in_array((string) $unit->id, $selectedIds, true))->count());
    $initialTotalCents = 0;
    if ($isRegistration) {
        foreach ($initialSelectedUnits as $initialUnit) {
            $initialUnitBreakdown = \App\Services\RfpRates::validatedRegistrationBreakdownFor(
                $initialUnit,
                $requestType,
                $processingChannel,
                null,
                $selectedPayee ?: null,
                [],
                $processingChannel === 'Rehistro PH' ? (float) $selectedConvenienceFee : ($liaisonConvenienceFee ?? null)
            );
            $initialTotalCents += (int) round(((float) ($initialUnitBreakdown['total'] ?? 0)) * 100);
        }
        foreach ($initialShortPaymentRows as $spRow) {
            $spUnitId = (string) ($spRow['lto_record_id'] ?? '');
            if (in_array($spUnitId, $selectedIds, true) && is_numeric($spRow['amount'] ?? null) && (float) $spRow['amount'] > 0) {
                $initialTotalCents += (int) round(((float) $spRow['amount']) * 100);
            }
        }
    } else {
        foreach ($initialShortPaymentRows as $spRow) {
            if (is_numeric($spRow['amount'] ?? null) && (float) $spRow['amount'] > 0) {
                $initialTotalCents += (int) round(((float) $spRow['amount']) * 100);
            }
        }
        if ($processingChannel === 'Rehistro PH' && is_numeric($selectedConvenienceFee) && (float) $selectedConvenienceFee > 0) {
            $initialTotalCents += (int) round(((float) $selectedConvenienceFee) * 100);
        }
    }
    $initialTotalAmount = $initialTotalCents / 100;
    $initialFormattedTotal = number_format($initialTotalAmount, 2);
    $initialAmountWords = $initialTotalCents > 0
        ? \App\Services\RfpRates::amountInWords(number_format($initialTotalAmount, 2, '.', ''))
        : 'ZERO PESOS';
    [$initialAmountLine1, $initialAmountLine2, $initialAmountLine3] = \App\Services\RfpRates::splitAmountInWords($initialAmountWords);
@endphp
<div class="rfp-page rfp-preview-page" id="rfpPreviewPage" data-rfp-mode="{{ $startEditing ? 'edit' : 'preview' }}" data-rfp-inline-edit="true">
    <div class="rfp-page-heading">
        <div><h1>Review request for payment</h1></div>
        <x-back-link :fallback="route('lto.index')" />
    </div>
    @if($selectionWarnings)
        <div class="rfp-notice" role="status">@foreach($selectionWarnings as $warning)<p style="margin:0">{{ $warning }}</p>@endforeach</div>
    @endif
    @if(request('selection_reset') === '1')
        <div class="rfp-notice" role="status">The area or brand changed. Select vehicles for the new area and brand.</div>
    @endif
    @if(isset($sourceRfp) && $sourceRfp)
        <div class="rfp-source-banner" id="sourceRfpBanner">
            <div>
                <strong>Linked Registration Request:</strong>
                <a href="{{ \App\Support\UnifiedShowUrl::forRfp($sourceRfp, user: auth()->user()) }}" target="_blank" rel="noopener">
                    {{ $sourceRfp->rfp_number }} ({{ $sourceRfp->request_series_code }})
                </a>
                &mdash; {{ $sourceRfp->request_type }} &middot;
                Status: <span class="badge rfp-status-{{ strtolower(str_replace(' ', '-', $sourceRfp->displayStatus())) }}" id="sourceRfpStatusBadge">{{ \App\Support\WorkflowStatusLabel::for($sourceRfp->displayStatus()) }}</span>
            </div>
            @if($sourceRfp->hasConfirmedRegistrationDocuments())
            <div style="font-size:12px;color:#166534;font-weight:700;display:flex;align-items:center;gap:10px;">
                <span>✓ OR &amp; CR Confirmed</span>
            </div>
            @endif
        </div>
    @endif
    <div class="rfp-switch-bar">
        <div>
            <strong id="rfpModeLabel">{{ $startEditing ? 'Editing request details' : 'Request preview' }}</strong>
        </div>
        <div class="rfp-actions"><span class="rfp-mode-badge">{{ $isRegistration ? \App\Support\WorkflowStatusLabel::FOR_RFP_REGISTRATION : \App\Support\WorkflowStatusLabel::FOR_RFP_SHORT_PAYMENT }}</span><button type="button" class="btn btn-secondary" id="editRfpDetailsButton" aria-controls="rfpRequestSummary rfpLivePreview" aria-expanded="{{ $startEditing ? 'true' : 'false' }}">{{ $startEditing ? 'Review preview' : 'Edit details' }}</button></div>
    </div>

    <section class="rfp-request-summary no-print" id="rfpRequestSummary" aria-label="Request details summary">
        <dl>
            <div>
                <dt><label for="branchName">Branch</label></dt>
                <dd data-rfp-summary="branchName">{{ $selectedBranch ?: 'Select vehicles' }}</dd>
                <dd class="rfp-summary-control"><input type="text" name="branch" id="branchName" form="rfpForm" class="form-control rfp-muted-field" value="{{ $selectedBranch }}" readonly></dd>
            </div>
            <div>
                <dt><label for="fromRegionSelect">Area</label></dt>
                <dd data-rfp-summary="fromRegionSelect">{{ $selectedRegion }}</dd>
                <dd class="rfp-summary-control">@if(!$isRegistration || $hasUnitDraft)<input type="text" name="from_region" id="fromRegionSelect" form="rfpForm" class="form-control rfp-muted-field" value="{{ $selectedRegion }}" readonly required>@else<select name="from_region" id="fromRegionSelect" form="rfpForm" class="form-control" required>@foreach($regions as $r)<option value="{{ $r }}" @selected($selectedRegion === $r)>{{ $r }}</option>@endforeach</select>@endif</dd>
            </div>
            <div>
                <dt><label for="requestedDate">Request date</label></dt>
                <dd data-rfp-summary="requestedDate">{{ $defaultRequestedDate }}</dd>
                <dd class="rfp-summary-control"><input type="date" name="requested_date" id="requestedDate" form="rfpForm" class="form-control" value="{{ $defaultRequestedDate }}" min="2000-01-01" max="2099-12-31" required></dd>
            </div>
            <div>
                <dt><label for="seriesCode">Request Series Code</label></dt>
                <dd data-rfp-summary="seriesCode">{{ strtoupper((string) $defaultSeriesCode) }}</dd>
                <dd class="rfp-summary-control"><input type="text" name="request_series_code" id="seriesCode" form="rfpForm" class="form-control rfp-muted-field" value="{{ strtoupper((string) $defaultSeriesCode) }}" maxlength="100" readonly required></dd>
            </div>
            <div>
                <dt><label for="toDepartment">To</label></dt>
                <dd data-rfp-summary="toDepartment">{{ $selectedToDepartment }}</dd>
                <dd class="rfp-summary-control"><input type="text" name="to_department" id="toDepartment" form="rfpForm" class="form-control" value="{{ $selectedToDepartment }}" maxlength="150" required></dd>
            </div>
            <div>
                <dt><label for="fromDepartment">From</label></dt>
                <dd data-rfp-summary="fromDepartment">{{ $selectedFromDepartment }}</dd>
                <dd class="rfp-summary-control"><input type="text" name="from_department" id="fromDepartment" form="rfpForm" class="form-control rfp-muted-field" value="{{ $selectedFromDepartment }}" readonly required></dd>
            </div>
            <div>
                <dt><label for="checkPayTo">Payee</label></dt>
                <dd data-rfp-summary="checkPayTo">{{ $selectedPayee }}</dd>
                <dd class="rfp-summary-control">
                    <select name="check_pay_to" id="checkPayTo" form="rfpForm" class="form-control" required>
                        <option value="" @selected($selectedPayee === '')>Choose payee</option>
                        @foreach($processors as $proc)
                            <option value="{{ $proc }}" @selected($selectedPayee === $proc)>{{ $proc }}</option>
                        @endforeach
                    </select>
                </dd>
            </div>
            <div id="liaisonOfficerOtherField" style="{{ $selectedPayee === 'Others' ? 'display:block;' : 'display:none;' }}">
                <dt><label for="liaisonOfficerOtherInput">Specify Liason Officer</label></dt>
                <dd data-rfp-summary="liaisonOfficerOtherInput">{{ old('liaison_officer_other', $requestDraft['liaison_officer_other'] ?? '') ?: '—' }}</dd>
                <dd class="rfp-summary-control"><input type="text" name="liaison_officer_other" id="liaisonOfficerOtherInput" form="rfpForm" class="form-control" value="{{ old('liaison_officer_other', $requestDraft['liaison_officer_other'] ?? '') }}" placeholder="Enter liaison officer name" maxlength="100"></dd>
            </div>
        </dl>
    </section>

    <div class="rfp-create-grid-container">
        <div class="rfp-create-main-column">
            <form method="POST" action="{{ route('rfp.store') }}" id="rfpForm">
                @csrf
                <input type="hidden" name="draft_token" value="{{ old('draft_token', request('draft')) }}">
                <input type="hidden" name="short_payment_draft_token" value="{{ old('short_payment_draft_token', $requestDraft['short_payment_draft_token'] ?? request('sp_draft')) }}">
                <input type="hidden" name="request_series_code_manual" id="seriesCodeManualFlag" value="{{ filter_var(old('request_series_code_manual', $requestDraft['request_series_code_manual'] ?? false), FILTER_VALIDATE_BOOLEAN) ? '1' : '0' }}">
                @foreach((array) old('registration_fees', $requestDraft['registration_fees'] ?? []) as $feeRecordId => $unitFees)
                    @foreach((array) $unitFees as $feeField => $feeValue)
                        @if(is_scalar($feeValue))<input type="hidden" name="registration_fees[{{ $feeRecordId }}][{{ $feeField }}]" value="{{ $feeValue }}">@endif
                    @endforeach
                @endforeach
                <input type="hidden" name="request_type" value="{{ $isRegistration ? 'LTO Registration Fees' : 'LTO Fees - Short Payment' }}">
                @if($isRegistration)<input type="hidden" name="short_payment_decision" id="shortPaymentDecisionInput" value="{{ old('short_payment_decision', '') }}">@endif
                @if($inlinePlateRequestComposer)<input type="hidden" name="registration_plate_request_composer" value="1">@endif
                @if($sourceRfp)
                    <input type="hidden" name="source_rfp_id" value="{{ $sourceRfp->id }}">
                @endif
                <input type="hidden" name="brand" id="brandSelect" value="{{ $selectedBrand }}">
                <input type="hidden" name="payment_mode" id="paymentMode" value="Check">
                <div id="rfpEditPanel" class="rfp-edit-panel" inert>
                @php
                    $rfpSelectionTableKey = $isRegistration ? 'rfp-registration-selection' : 'rfp-short-payment-selection';
                    $rfpSelectionTablePrefs = is_array(auth()->user()->table_preferences[$rfpSelectionTableKey] ?? null)
                        ? auth()->user()->table_preferences[$rfpSelectionTableKey]
                        : [];
                    $savedRfpSelectionTableWidth = is_numeric($rfpSelectionTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $rfpSelectionTablePrefs['table_width'])) : null;
                    $savedRfpSelectionTableHeight = is_numeric($rfpSelectionTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $rfpSelectionTablePrefs['table_height'])) : null;
                @endphp
                <div class="rfp-section {{ $savedRfpSelectionTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" @if($savedRfpSelectionTableWidth !== null) style="--lto-table-width: {{ $savedRfpSelectionTableWidth }}px;" @endif>
                    <div class="rfp-section-body lto-table-heading" style="padding-bottom:14px">
                        <div>
                            <h2 class="rfp-section-title" style="margin-bottom:5px">{{ $isRegistration ? 'Select LTO Processing vehicles' : 'Selected LTO Processed vehicle' }}</h2>
                        </div>
                    </div>
                    @php
                        $initialModelErrors = $isRegistration
                            ? $availableRecords
                                ->filter(fn ($unit) => in_array((string) $unit->id, $selectedIds, true) && ! ($unit->rfp_fee_configured ?? true))
                                ->mapWithKeys(fn ($unit) => [$unit->id => $unit->rfp_fee_error])
                                ->filter()
                            : collect();
                    @endphp
                    <div id="rfpModelErrorsBanner" role="alert" style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:12px 14px;border-radius:8px;margin:0 20px 12px;" @if($initialModelErrors->isEmpty()) hidden @endif>
                        <strong>Configure the vehicle models in Fees before requesting registration.</strong>
                        <ul id="rfpModelErrorsList" style="margin:6px 0 0 18px;">
                            @foreach($initialModelErrors as $errorMsg)<li>{{ $errorMsg }}</li>@endforeach
                        </ul>
                    </div>
                    <div class="table-responsive rfp-unit-scroll {{ $savedRfpSelectionTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedRfpSelectionTableHeight !== null) style="--lto-table-height: {{ $savedRfpSelectionTableHeight }}px;" @endif>
                        <table class="gls-table lto-style-table" data-table-key="{{ $rfpSelectionTableKey }}" data-table-label="Vehicle selection" data-table-fill-width="true" data-table-row-height="auto" data-resizable-columns data-resizable-table>
                            <thead>
                                @if($isRegistration)
                                    <tr>
                                        <th scope="col" data-column-key="selection" data-table-pinned style="width:35px"><input type="checkbox" id="masterCheckbox" aria-label="Select all eligible vehicles" @disabled($eligibleRecordCount === 0)></th>
                                        <th scope="col" data-column-key="branch" data-default-width="160" data-min-width="130">Branch</th>
                                        <th scope="col" data-column-key="customer" data-default-width="220" data-min-width="170">Customer</th>
                                        <th scope="col" data-column-key="cs-no" data-default-width="140" data-min-width="110">CS</th>
                                        <th scope="col" data-column-key="engine-no" data-default-width="150" data-min-width="120">Engine</th>
                                        <th scope="col" data-column-key="chassis-no" data-default-width="180" data-min-width="140">Chassis</th>
                                        <th scope="col" data-column-key="model" data-default-width="210" data-min-width="170">Model</th>
                                        <th scope="col" data-column-key="per-vehicle" data-default-width="140" data-min-width="110" style="text-align:right">Per vehicle</th>
                                        <th scope="col" data-column-key="total" data-default-width="140" data-min-width="110" style="text-align:right">Total</th>
                                    </tr>
                                @else
                                    <tr>
                                        <th scope="col" data-column-key="selection" data-table-pinned style="width:40px"><input type="checkbox" id="masterCheckbox" aria-label="Selected processed vehicle" disabled style="pointer-events:none;cursor:not-allowed;opacity:0.6;"></th>
                                        <th scope="col" data-column-key="cs-customer" data-default-width="220" data-min-width="180">CS number / Customer</th>
                                        <th scope="col" data-column-key="vehicle-model" data-default-width="200" data-min-width="160">Vehicle model</th>
                                        <th scope="col" data-column-key="branch-area" data-default-width="180" data-min-width="140">Branch / Area</th>
                                        <th scope="col" data-column-key="status" data-default-width="160" data-min-width="130">Status</th>
                                        <th scope="col" data-column-key="or-cr-attachments" data-default-width="180" data-min-width="140" style="text-align:center;">OR &amp; CR Attachments</th>
                                        <th scope="col" data-column-key="reference-reg-fee" data-default-width="160" data-min-width="130" style="text-align:right;">Reference Reg. Fee</th>
                                    </tr>
                                @endif
                            </thead>
                            <tbody id="unitsTableBody">
                                @include('rfp._create-unit-rows')
                            </tbody>
                            <tfoot class="rfp-table-fees">
                                <tr id="convenienceFeeField" @if(!$showsConvenienceFee) hidden @endif>
                                    <td colspan="{{ $isRegistration ? 8 : 6 }}"><label for="convenienceFee">{{ $isRegistration ? 'Convenience Fee (₱ per vehicle)' : 'Convenience Fee' }} <span id="convenienceFeeRequired" aria-hidden="true" @if($processingChannel !== 'Rehistro PH') hidden @endif>*</span></label>
                                        @if($inlinePlateRequestComposer)<p id="liaisonConvenienceFeeHint" class="rfp-hint" hidden></p>@endif
                                    </td>
                                    <td>
                                        <input type="text" name="convenience_fee" id="convenienceFee" class="form-control {{ $isRegistration ? '' : 'rfp-muted-field' }}" value="{{ is_scalar($selectedConvenienceFee) ? $selectedConvenienceFee : '' }}" inputmode="decimal" maxlength="11" placeholder="0.00" @required($processingChannel === 'Rehistro PH') @if(!$isRegistration) readonly @else @disabled(!$showsConvenienceFee) @endif @if($usesLiaisonConvenienceFee) aria-describedby="liaisonConvenienceFeeHint" @endif>
                                        @error('convenience_fee')<p class="rfp-hint" role="alert">{{ $message }}</p>@enderror
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div class="rfp-rate-card" id="rateCard" @if(!$areaRate) style="display:none" @endif>
                        <div class="rfp-rate-heading" id="rateCardHeading"><strong>{{ $isRegistration ? $selectedRegion.' · 2026 vehicle fees' : 'Short payment amount' }}</strong><span class="rfp-hint"></span></div>
                        <div class="rfp-rate-chips">
                            @if($isRegistration)
                            <div><small>LTO</small><b id="rateCardLto">-</b></div>
                            <div><small>PNP</small><b id="rateCardPnp">-</b></div>
                            <div><small>MISC</small><b id="rateCardMisc">-</b></div>
                            <div id="rateCardPnpSopCharge" @if($processingChannel === 'Rehistro PH') style="display:none" @endif><small>PNP(SOP)</small><b id="rateCardPnpSop">-</b></div>
                            <div id="rateCardLtoSopCharge" @if($processingChannel === 'Rehistro PH') style="display:none" @endif><small>LTO(SOP)</small><b id="rateCardLtoSop">-</b></div>
                            <div id="rateCardConvenienceCharge"><small>Convenience</small><b id="rateCardConvenience">-</b></div>
                            <div id="rateCardServiceCharge" @if($processingChannel !== 'Rehistro PH') style="display:none" @endif><small>Service</small><b id="rateCardService">-</b></div>
                            <div><small>Fees &amp; Penalties</small><b id="rateCardPenalties">-</b></div>
                            <div><small>Plate Ending</small><b id="rateCardPlateEnding">-</b></div>
                            @endif
                            <div class="total"><small id="rateCardTotalLabel">{{ $isRegistration ? 'Total' : 'Short payment total' }}</small><b id="rateCardTotal">{{ $isRegistration ? 'Select vehicles' : '₱0.00' }}</b></div>
                        </div>
                    </div>
                    <div class="rfp-total-bar" aria-live="polite"><div><span class="rfp-field-label">Amount in words</span><p class="rfp-amount-words" id="rfpAmountWords">{{ $initialAmountWords }}</p></div><div style="text-align:right"><span class="rfp-field-label"><span id="rfpSelectedCount">{{ $initialSelectedCount }}</span> {{ $isRegistration ? 'vehicle(s)' : 'item(s)' }} selected</span><strong id="rfpTotalAmount">₱{{ $initialFormattedTotal }}</strong></div></div>
                </div>
                <div class="rfp-section" id="shortPaymentSection">
                    <div class="rfp-section-body" style="padding-bottom:12px">
                        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
                            <div>
                                <h2 class="rfp-section-title" style="margin-bottom:4px">{{ $inlinePlateRequestComposer ? 'Other Request Types' : ($isRegistration ? 'Additional Fees / Short Payment' : 'Short Payment Items & Particulars') }}</h2>
                                @if($inlinePlateRequestComposer)<p id="plateRequestSelectionStatus" class="rfp-hint" role="status" aria-live="polite" style="margin:4px 0 0"></p>@endif
                            </div>
                            @if($isRegistration)
                            <button type="button" class="btn btn-secondary btn-sm" id="addShortPaymentBtn">
                                + {{ $inlinePlateRequestComposer ? 'Other Request Type' : 'Add additional fee' }}
                            </button>
                            @endif
                        </div>
                    </div>
                    <div style="padding: 0 20px 20px">
                        <div id="shortPaymentItemsList"></div>
                        @unless($isRegistration)
                        <div style="margin-top: 10px;">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="addShortPaymentBottomBtn">
                                + Other Request Type
                            </button>
                        </div>
                        @endunless
                    </div>
                </div>
                </div>
                <div class="rfp-actions rfp-submit-actions" style="justify-content:flex-end"><x-back-link :fallback="route('lto.index')">Cancel</x-back-link><button type="submit" class="btn btn-primary" id="createRfpButton" @disabled(count($selectedIds) === 0 || $initialModelErrors->isNotEmpty())>Generate Request</button></div>
            </form>
        </div>

        <aside class="rfp-create-preview-column" aria-label="Live request for payment preview">
            <div class="rfp-preview-header no-print">
                <div class="rfp-preview-title">
                    <strong>Request for Payment Preview</strong>
                    <span class="rfp-hint" style="margin:0">Printable voucher</span>
                </div>
                <div class="rfp-actions">
                    <button type="button" class="btn btn-secondary rfp-print-btn rfp-orientation-toggle-btn" id="toggleLandscapePreviewButton" data-rfp-orientation-toggle aria-pressed="false" title="Toggle Landscape orientation for preview and printing">
                        <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/></svg>
                        <span data-rfp-orientation-label>Landscape</span>
                    </button>
                    <button type="button" class="btn btn-secondary rfp-print-btn" id="printPreviewButton">
                        <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                        Print form
                    </button>
                </div>
            </div>
            <div class="rfp-document printable-area" id="rfpLivePreview">
                @include('rfp._watermark')
                <div class="rfp-page-1">
                    @include('rfp._watermark')
                <header class="rfp-document-header">
                    <div class="rfp-header-center">
                        <img src="{{ asset(config('registration-documents.header_wordmark', 'images/no-bg-gateway-logo-black.png')) }}" alt="GATEWAY" class="rfp-header-wordmark">
                        <p>REQUEST FOR PAYMENT</p>
                    </div>
                </header>
                <div class="rfp-document-meta" style="display:grid;grid-template-columns:1.2fr 0.8fr;gap:20px;font-size:11px;margin-bottom:12px;">
                    <div class="rfp-meta-left" style="line-height:1.9;">
                        <div style="display:flex;gap:8px;"><strong style="min-width:145px">DATE :</strong><span id="previewDate">{{ strtoupper($previewRequestedDate?->format('F d Y') ?? '') }}</span></div>
                        <div style="display:flex;gap:8px;"><strong style="min-width:145px">REQUEST SERIES CODE:</strong><span id="previewSeriesCode" style="font-weight:bold">{{ strtoupper((string) $defaultSeriesCode) }}</span></div>
                        <div style="display:flex;gap:8px;"><strong style="min-width:145px">BRANCH :</strong><span id="previewBranch">{{ strtoupper($selectedBranch) }}</span></div>
                        <div style="display:flex;gap:8px;"><strong style="min-width:145px">AREA :</strong><span id="previewArea">{{ strtoupper($selectedRegion) }}</span></div>
                        <div style="display:flex;gap:8px;"><strong style="min-width:145px">TO :</strong><span id="previewTo">{{ strtoupper($selectedToDepartment) }}</span></div>
                        <div style="display:flex;gap:8px;margin-top:12px;"><strong style="min-width:145px">FROM :</strong><span id="previewFrom">{{ strtoupper($selectedFromDepartment) }}</span></div>
                        <div style="display:flex;gap:8px;margin-top:10px;"><strong style="min-width:145px">PAYEE :</strong><span id="previewPayee" style="font-weight:bold">{{ strtoupper($selectedPayee ?: 'LAND TRANSPORATION OFFICE') }}</span></div>
                    </div>
                    <div class="rfp-meta-right" style="line-height:1.5;">
                        <div style="font-weight:bold;margin-bottom:4px;">{{ $isRegistration ? 'RE:' : 'Short Payment' }}</div>
                        @if($isRegistration)<div style="font-weight:bold;" id="previewReLine">{{ $processingChannel === 'Rehistro PH' ? 'SERVICE FEE & CONVENIENCE & LTO' : 'PNP & MISC & PNP(SOP) & LTO(SOP) & CONVENIENCE & LTO' }}</div>@endif
                        <div style="font-weight:bold;" id="previewReUnits">{{ $initialSelectedCount }} VEHICLES {{ strtoupper($selectedBrand ?: 'HONDA') }}</div>
                    </div>
                </div>
                <div class="rfp-check-amount-block" style="margin: 14px 0 18px;">
                    <div style="display:flex;align-items:flex-start;gap:12px;">
                        <div style="font-weight:bold;font-size:11px;min-width:65px;padding-top:2px;">AMOUNT :</div>
                        <div style="flex:1;">
                            <div class="rfp-amount-ruled-line" id="previewAmountLine1">{!! $initialAmountLine1 !== '' ? e($initialAmountLine1) : '&nbsp;' !!}</div>
                            <div class="rfp-amount-ruled-line" id="previewAmountLine2">{!! $initialAmountLine2 !== '' ? e($initialAmountLine2) : '&nbsp;' !!}</div>
                            <div class="rfp-amount-ruled-line" id="previewAmountLine3">{!! $initialAmountLine3 !== '' ? e($initialAmountLine3) : '&nbsp;' !!}</div>
                            <div style="display:flex;justify-content:flex-end;margin-top:6px;">
                                <div class="rfp-numeric-box" id="previewTotalAmount">
                                    {{ $initialFormattedTotal }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="rfp-approval-container" style="border:1px solid #444;margin-top:12px;">
                    <div style="display:grid;grid-template-columns:185px 1fr;">
                        <div style="border-right:1px solid #444;display:flex;flex-direction:column;font-size:11px;">
                            <div style="border-bottom:1px solid #444;padding:6px 8px;font-weight:bold;font-size:11px;">PRE-APPROVAL</div>
                            <div style="padding:8px 10px;flex:1;display:flex;flex-direction:column;justify-content:space-between;">
                                <div style="font-size:10.5px;color:#333;">Noted &amp; Approved by:</div>
                                <div>
                                    <div style="margin-top:24px;border-bottom:1px solid #444;min-height:18px;">
                                        <input type="text" name="requesting_approver" id="previewRequestingApprover" form="rfpForm" class="rfp-preview-signature-input" value="{{ $defaultRequestingApprover }}" placeholder="" aria-label="Noted and Approved by Requesting Department">
                                    </div>
                                    <div style="font-size:10px;margin-top:2px;">(Requesting Dept.)</div>
                                    <div style="margin-top:22px;border-bottom:1px solid #444;min-height:18px;">
                                        <input type="text" name="finance_approver" id="previewFinanceApprover" form="rfpForm" class="rfp-preview-signature-input" value="{{ $defaultFinanceApprover }}" placeholder="" aria-label="Finance Department">
                                    </div>
                                    <div style="font-size:10px;margin-top:2px;">Finance Department</div>
                                </div>
                            </div>
                        </div>
                        <div>
                            <table class="rfp-approval-table" id="rfpApprovalTable" style="width:100%;border-collapse:collapse;margin:0;">
                                <thead>
                                    <tr style="border-bottom:1px solid #444;">
                                        <th style="width:28%;border-right:1px solid #444;padding:6px 8px;font-size:11px;text-align:left;">Account No.</th>
                                        <th style="width:48%;border-right:1px solid #444;padding:6px 8px;font-size:11px;text-align:left;">Account Description</th>
                                        <th style="width:24%;padding:6px 8px;font-size:11px;text-align:right;">Amount</th>
                                    </tr>
                                </thead>
                                <tbody id="previewAccountsBody">
                                    <!-- Populated dynamically with text boxes and + Add another row button -->
                                </tbody>
                                <tfoot>
                                    <tr style="border-top:1px solid #444;font-weight:bold;">
                                        <td style="border-right:1px solid #444;padding:5px 8px;">&nbsp;</td>
                                        <td style="border-right:1px solid #444;padding:5px 8px;text-align:right;font-size:11px;">Total</td>
                                        <td style="padding:5px 8px;text-align:right;font-size:11px;" id="previewTableTotal">P {{ $initialFormattedTotal }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="no-print" style="display:flex;justify-content:flex-end;margin-top:6px;">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="addAccountRowBtn" style="font-size:11px;padding:3px 10px;">
                        + Add another row
                    </button>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:20px;font-size:11px;">
                    <div>
                        <div>Prepared by:</div>
                        <div style="margin-top:26px;border-bottom:1px solid #444;min-height:18px;">
                            <input type="text" name="prepared_by" id="previewPreparedBy" form="rfpForm" class="rfp-preview-signature-input" value="{{ $defaultPreparedBy }}" placeholder="" aria-label="Prepared by">
                        </div>
                    </div>
                    <div>
                        <div>Checked by:</div>
                        <div style="margin-top:26px;border-bottom:1px solid #444;min-height:18px;">
                            <input type="text" name="checked_by" id="previewCheckedBy" form="rfpForm" class="rfp-preview-signature-input" value="{{ $defaultCheckedBy }}" placeholder="" aria-label="Checked by">
                        </div>
                    </div>
                </div>
                <div style="margin-top:24px;border-bottom:1px solid #333;"></div>
                <div class="rfp-details-row rfp-page1-footer">
                    <div id="previewRfpNumber">{{ strtoupper((string) $defaultSeriesCode) }}</div>
                    <div class="rfp-document-system-notice"></div>
                </div>
                </div>

                {{-- Page 2: Supporting Vehicle Schedule matching user PDF Page 2 --}}
                <div class="rfp-page-break" id="previewPage2" style="margin-top:35px;display:none;">
                    @include('rfp._watermark')
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;font-weight:bold;font-size:12px;letter-spacing:0.5px;">
                        <div>{{ $isRegistration ? 'NEW PROCESS REQUEST' : 'SHORT PAYMENT REQUEST' }} <span id="previewScheduleDate">{{ $previewRequestedDate?->format('m.d.Y') ?? '' }}</span></div>
                        <div id="previewScheduleBatch">{{ strtoupper($previewRequestedDate?->format('F') ?? '') }} BATCH</div>
                    </div>
                    <table class="rfp-vehicle-schedule-table" id="previewVehicleScheduleTable" data-plate-request-column="false" data-is-rehistro="{{ $processingChannel === 'Rehistro PH' ? 'true' : 'false' }}">
                        @include('rfp._vehicle-schedule-head', ['includeRegistrationFees' => $isRegistration, 'plateRequestColumn' => false, 'isRehistro' => $processingChannel === 'Rehistro PH'])
                        <tbody id="previewScheduleBody">
                        </tbody>
                        <tfoot>
                            <tr style="font-weight:bold;">
                                <td colspan="7" style="border:none;padding:5px 6px;"></td>
                                <td style="padding:5px 6px;text-align:right;{{ $isRegistration ? '' : 'display:none;' }}" id="previewScheduleSubtotalLto">0.00</td>
                                <td style="padding:5px 6px;text-align:right;{{ ($isRegistration && $processingChannel !== 'Rehistro PH') ? '' : 'display:none;' }}" id="previewScheduleSubtotalPnp">0.00</td>
                                <td style="padding:5px 6px;text-align:right;{{ ($isRegistration && $processingChannel !== 'Rehistro PH') ? '' : 'display:none;' }}" id="previewScheduleSubtotalMisc">0.00</td>
                                <td style="padding:5px 6px;text-align:right;{{ ($isRegistration && $processingChannel !== 'Rehistro PH') ? '' : 'display:none;' }}" id="previewScheduleSubtotalPnpSop">0.00</td>
                                <td style="padding:5px 6px;text-align:right;{{ ($isRegistration && $processingChannel !== 'Rehistro PH') ? '' : 'display:none;' }}" id="previewScheduleSubtotalLtoSop">0.00</td>
                                <td style="padding:5px 6px;text-align:right;{{ ($isRegistration && $processingChannel === 'Rehistro PH') ? '' : 'display:none;' }}" id="previewScheduleSubtotalService">0.00</td>
                                <td style="padding:5px 6px;text-align:right;{{ $isRegistration ? '' : 'display:none;' }}" id="previewScheduleSubtotalConvenience">0.00</td>
                                <td style="padding:5px 6px;text-align:right;" id="previewScheduleSubtotalPlateRequest" hidden>0.00</td>
                                <td style="padding:5px 6px;text-align:right;" id="previewScheduleSubtotalBalancePlate" hidden>0.00</td>
                                <td style="padding:5px 6px;text-align:right;" id="previewScheduleSubtotalPenalty" hidden>0.00</td>
                                <td style="padding:5px 6px;text-align:right;" id="previewScheduleSubtotalOther" hidden>0.00</td>
                                <td style="padding:5px 6px;text-align:right;" id="previewScheduleSubtotalTotal">0.00</td>
                            </tr>
                            <tr id="previewScheduleConvenienceRow" hidden>
                                <td colspan="{{ $isRegistration ? ($processingChannel === 'Rehistro PH' ? 10 : 13) : 7 }}" style="padding:5px 6px;text-align:right;border-top:1px solid #666;">Convenience Fee</td>
                                <td id="previewScheduleConvenienceFeeAmount" style="padding:5px 6px;text-align:right;border-top:1px solid #666;">0.00</td>
                            </tr>
                            <tr id="previewScheduleGrandTotalRow" hidden style="font-weight:bold;background:#f1f5f9;">
                                <td colspan="{{ $isRegistration ? ($processingChannel === 'Rehistro PH' ? 10 : 13) : 7 }}" style="padding:6px;text-align:right;border-top:1px solid #666;">REQUEST TOTAL</td>
                                <td id="previewScheduleGrandTotal" style="padding:6px;text-align:right;border-top:1px solid #666;">0.00</td>
                            </tr>
                        </tfoot>
                    </table>
                    <div class="rfp-details-row rfp-page2-footer">
                        <div id="previewRfpNumberPage2">{{ strtoupper((string) $defaultSeriesCode) }}</div>
                        <div class="rfp-document-system-notice"></div>
                    </div>
                </div>
            </div>
        </aside>
    </div>
</div>
@endsection
@push('scripts')
<script>
(() => {
    const form = document.getElementById('rfpForm');
    const master = document.getElementById('masterCheckbox');
    let boxes = [];
    const isRegistration = {{ Js::from($isRegistration) }};
    const currentRequestType = {{ Js::from($isRegistration ? 'LTO Registration Fees' : 'LTO Fees - Short Payment') }};
    const requestTypeLabel = {{ Js::from($isRegistration ? 'RFP Registration' : 'RFP Short Payment') }};
    const inlinePlateRequestComposer = {{ Js::from($inlinePlateRequestComposer) }};
    let currentAreaRate = {{ Js::from($areaRate) }};
    let thirdPartyPayees = {{ Js::from($thirdPartyPayees) }};
    const initialShortPayments = {{ Js::from(old('short_payments', $requestDraft['short_payments'] ?? [])) }};
    const initialAccountRows = {{ Js::from(old('accounts', [])) }};
    let seriesManuallyEdited = {{ Js::from(filter_var(old('request_series_code_manual', $requestDraft['request_series_code_manual'] ?? false), FILTER_VALIDATE_BOOLEAN)) }};
    let shortPaymentCounter = 0;
    const csrfToken = {{ Js::from(csrf_token()) }};

    const cleanText = value => String(value ?? '').replace(/\bLTMS\b/gi, '').replace(/\s+/g, ' ').trim();
    const setPreviewRfpNumber = text => {
        const el1 = document.getElementById('previewRfpNumber');
        if (el1) el1.textContent = text;
        const el2 = document.getElementById('previewRfpNumberPage2');
        if (el2) el2.textContent = text;
    };

    const formatPreviewDate = isoDate => {
        if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return '—';
        const [year, month, day] = isoDate.split('-').map(Number);
        const dateObj = new Date(year, month - 1, day);
        if (Number.isNaN(dateObj.getTime())) return isoDate;
        const monthName = dateObj.toLocaleDateString('en-US', { month: 'long' });
        return `${monthName} ${String(day).padStart(2, '0')} ${year}`;
    };

    const numberWords = number => {
        const value = Math.floor(Number(number));
        if (!Number.isFinite(value) || value <= 0) return 'zero';
        const ones = ['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];
        const tens = ['', '', 'twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
        if (value < 20) return ones[value];
        if (value < 100) return tens[Math.floor(value / 10)] + (value % 10 ? ' ' + ones[value % 10] : '');
        if (value < 1000) return ones[Math.floor(value / 100)] + ' hundred' + (value % 100 ? ' ' + numberWords(value % 100) : '');
        for (const [scale, label] of [[1e12,'trillion'],[1e9,'billion'],[1e6,'million'],[1000,'thousand']]) {
            if (value >= scale) return numberWords(Math.floor(value / scale)) + ' ' + label + (value % scale ? ' ' + numberWords(value % scale) : '');
        }
        return 'zero';
    };

    const formatScheduleDate = isoDate => {
        if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return '';
        const [year, month, day] = isoDate.split('-');
        return `${month}.${day}.${year}`;
    };

    const formatScheduleBatch = isoDate => {
        let monthName = 'OCTOBER';
        let dayNum = '';
        if (isoDate && /^\d{4}-\d{2}-\d{2}$/.test(isoDate)) {
            const [year, month, day] = isoDate.split('-').map(Number);
            const d = new Date(year, month - 1, day);
            monthName = d.toLocaleDateString('en-US', { month: 'long' }).toUpperCase();
            dayNum = String(day);
        }
        return `${monthName} BATCH ${dayNum}`.trim();
    };

    function splitAmountWords(text) {
        const match = text.match(/^(.*?) (AND \d{2}\/100 PESOS)$/);
        const mainWords = match ? match[1] : text;
        const tail = match ? match[2] : '';
        const maxChars = 44;
        if (mainWords.length <= maxChars) {
            return [mainWords, tail, ''];
        }
        const words = mainWords.split(/\s+/).filter(Boolean);
        let line1 = '';
        let index = 0;
        while (index < words.length) {
            const candidate = line1 ? `${line1} ${words[index]}` : words[index];
            if (line1 && candidate.length > maxChars) break;
            line1 = candidate;
            index++;
        }
        return [line1, words.slice(index).join(' '), tail];
    }

    let accountRowCount = 0;
    function createAccountRow(data = {}) {
        const tbody = document.getElementById('previewAccountsBody');
        if (!tbody) return;
        const idx = accountRowCount++;
        const tr = document.createElement('tr');
        tr.className = 'rfp-account-row';
        tr.dataset.rowIndex = idx;

        tr.innerHTML = `
            <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:2px 4px;">
                <input type="text" name="accounts[${idx}][account_no]" class="rfp-account-input account-no-field" form="rfpForm" value="" placeholder="">
            </td>
            <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:2px 4px;">
                <input type="text" name="accounts[${idx}][description]" class="rfp-account-input account-desc-field" form="rfpForm" value="" placeholder="">
            </td>
            <td style="border-bottom:1px solid #444;padding:2px 4px;">
                <div style="display:flex;align-items:center;gap:3px;">
                    <input type="text" name="accounts[${idx}][amount]" class="rfp-account-input text-right account-amount-field" form="rfpForm" value="" placeholder="">
                    <button type="button" class="no-print sp-row-del-btn" title="Remove row" style="display:${idx >= 6 ? 'inline-block' : 'none'};background:none;border:none;color:#94a3b8;cursor:pointer;font-size:14px;padding:0 2px;line-height:1;">&times;</button>
                </div>
            </td>
        `;

        tbody.appendChild(tr);
        tr.querySelector('.account-no-field').value = data.account_no ?? '';
        tr.querySelector('.account-desc-field').value = data.description ?? '';
        tr.querySelector('.account-amount-field').value = data.amount ?? '';

        const amountInput = tr.querySelector('.account-amount-field');
        if (amountInput) {
            if (data.amount !== undefined && data.amount !== null && String(data.amount).trim() !== '') {
                amountInput.dataset.manualOverride = 'true';
            }
            const onAmountChange = () => {
                amountInput.dataset.manualOverride = 'true';
                syncTotalsFromAccountTable();
            };
            amountInput.addEventListener('input', onAmountChange);
            amountInput.addEventListener('change', onAmountChange);
        }

        const delBtn = tr.querySelector('.sp-row-del-btn');
        if (delBtn) {
            delBtn.addEventListener('click', () => {
                tr.remove();
                syncTotalsFromAccountTable();
            });
        }
    }

    function initAccountRows() {
        const tbody = document.getElementById('previewAccountsBody');
        if (!tbody) return;
        tbody.innerHTML = '';
        accountRowCount = 0;
        const savedRows = Array.isArray(initialAccountRows) ? initialAccountRows : Object.values(initialAccountRows || {});
        for (let i = 0; i < Math.max(6, savedRows.length); i++) {
            createAccountRow(savedRows[i] || {});
        }
    }

    function syncPrimaryAccountAmount(amount) {
        const amountInput = document.querySelector('#previewAccountsBody .account-amount-field');
        if (!amountInput || amountInput.dataset.manualOverride === 'true') return;
        amountInput.value = amount;
    }

    function shortPaymentAmountCents(rawAmount) {
        const text = String(rawAmount ?? '').trim();
        const amount = Number(text);
        return /^[0-9]+(?:\.[0-9]{1,2})?$/.test(text) && amount > 0 && amount <= 99999999.99
            ? Math.round(amount * 100) : 0;
    }

    function shortPaymentSubtotalCents() {
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].reduce((sum, card) =>
            sum + shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value), 0);
    }

    function registrationAdditionalFeeCents(unitId = null, shortType = null) {
        if (!isRegistration) return 0;
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].reduce((sum, card) => {
            const selectedId = card.querySelector('.sp-unit-select')?.value;
            const unit = boxes.find(box => String(box.value) === String(selectedId) && box.checked);
            return sum + (unit && (unitId === null || String(unitId) === String(selectedId))
                && (shortType === null || card.querySelector('.sp-item-name-select')?.value === shortType)
                ? shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) : 0);
        }, 0);
    }

    function registrationPlateFor(box) {
        const plateCards = [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            String(card.querySelector('.sp-unit-select')?.value) === String(box.value)
            && ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'].includes(card.querySelector('.sp-item-name-select')?.value)
            && card.querySelector('.sp-plate-number-input')?.value.trim());
        const lastCard = plateCards.at(-1);
        const plate = lastCard?.querySelector('.sp-plate-number-input')?.value.trim() || '';
        return lastCard?.querySelector('.sp-item-name-select')?.value === 'Regular Plate Request' && /^[0-9]$/.test(plate)
            ? `Ending ${plate}` : plate || box.dataset.plate || '';
    }

    function registrationPlateOnlyCards(unitId) {
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            String(card.querySelector('.sp-unit-select')?.value) === String(unitId)
            && ['Regular Plate Request', 'Special Plate Request', 'Plate Ending'].includes(card.querySelector('.sp-item-name-select')?.value)
            && shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) > 0
        );
    }

    function registrationBalancePlateCards(unitId) {
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            String(card.querySelector('.sp-unit-select')?.value) === String(unitId)
            && card.querySelector('.sp-item-name-select')?.value === 'Balance Plate'
            && shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) > 0
        );
    }

    function registrationPenaltyCards(unitId) {
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            String(card.querySelector('.sp-unit-select')?.value) === String(unitId)
            && ['Penalty', 'Penalty Fees', 'Fees & Penalties'].includes(card.querySelector('.sp-item-name-select')?.value)
            && shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) > 0
        );
    }

    function registrationOtherFeeCards(unitId) {
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            String(card.querySelector('.sp-unit-select')?.value) === String(unitId)
            && !['Regular Plate Request', 'Special Plate Request', 'Plate Ending', 'Balance Plate', 'Penalty', 'Penalty Fees', 'Fees & Penalties'].includes(card.querySelector('.sp-item-name-select')?.value)
            && shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) > 0
        );
    }

    function registrationPlateRequestCards(unitId) {
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            String(card.querySelector('.sp-unit-select')?.value) === String(unitId)
            && ['Regular Plate Request', 'Special Plate Request', 'Balance Plate', 'Penalty'].includes(card.querySelector('.sp-item-name-select')?.value)
            && shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) > 0
        );
    }

    function sumCardsCents(cards) {
        return cards.reduce((total, card) =>
            total + shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value), 0);
    }

    function registrationPlateRequestCents(unitId) {
        return sumCardsCents(registrationPlateRequestCards(unitId));
    }

    function registrationPlateRequestLabel(unitId) {
        return registrationPlateRequestCards(unitId).map(card => {
            const type = card.querySelector('.sp-item-name-select')?.value || '';
            if (type === 'Balance Plate' || type === 'Penalty') {
                const desc = card.querySelector('.sp-desc-input')?.value.trim() || '';
                return desc ? `${escapeScheduleText(type)}: ${escapeScheduleText(desc)}` : escapeScheduleText(type);
            }
            const plate = card.querySelector('.sp-plate-number-input')?.value.trim() || '';
            if (type === 'Regular Plate Request' && /^[0-9]$/.test(plate)) {
                return `${escapeScheduleText(type)}: Plate Ending Number is: ${plate}`;
            }
            const ending = type === 'Regular Plate Request' && plate ? ` · Plate Ending Number is: ${plate.replace(/\s/g, '').slice(-1)}` : '';
            return `${escapeScheduleText(type)}: ${escapeScheduleText(plate)}${ending}`;
        }).join('<br>');
    }

    function escapeScheduleText(value) {
        return String(value ?? '').replace(/[&<>"']/g, character => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'})[character]);
    }

    function renderAdditionalFees() {
        // Other request details are displayed in the Vehicle Records table columns rather than on the RFP printed preview.
    }

    function isThirdPartyPayeeValue(payee) {
        const normalized = String(payee ?? '').trim().toUpperCase();
        if (!normalized) return false;
        if (normalized === 'REHISTRO PH' || normalized.includes('REHISTRO')) return true;
        const list = typeof thirdPartyPayees !== 'undefined' && Array.isArray(thirdPartyPayees) ? thirdPartyPayees : [];
        return list.some(item => String(item ?? '').trim().toUpperCase() === normalized);
    }

    function usesLiaisonConvenienceFee() {
        const payee = document.getElementById('checkPayTo')?.value.trim();
        return isRegistration && inlinePlateRequestComposer && !!payee && payee !== 'Others' && !isThirdPartyPayeeValue(payee);
    }

    function usesRequestConvenienceFee() {
        return (isThirdPartyPayeeValue(document.getElementById('checkPayTo')?.value) || usesLiaisonConvenienceFee())
            && !!document.getElementById('convenienceFee');
    }

    function requestConvenienceFeeCents() {
        if (!usesRequestConvenienceFee()) return 0;
        const text = (document.getElementById('convenienceFee')?.value || '').trim();
        return /^[0-9]+(?:\.[0-9]{1,2})?$/.test(text) && Number(text) <= 99999999.99
            ? Math.round(Number(text) * 100) : 0;
    }

    function syncVehicleScheduleColumns(hasPlateRequests, hasBalancePlate, hasPenalty, isRehistro, hasOtherFees = false) {
        const table = document.getElementById('previewVehicleScheduleTable');
        const colKey = `${isRegistration}-${hasPlateRequests}-${hasBalancePlate}-${hasPenalty}-${hasOtherFees}-${isRehistro}`;
        if (table && table.dataset.columnConfig !== colKey) {
            const cols = [
                { label: 'NO.', weight: 3.5, align: 'left', nowrap: false },
                { label: 'BRANCH', weight: isRehistro ? 7.5 : 6.0, align: 'left', nowrap: false },
                { label: 'CUSTOMER', weight: isRehistro ? 11.5 : 9.0, align: 'left', nowrap: false },
                { label: 'CS', weight: isRehistro ? 6.0 : 5.0, align: 'left', nowrap: false },
                { label: 'ENGINE', weight: isRehistro ? 10.0 : 7.5, align: 'left', nowrap: false },
                { label: 'CHASSIS', weight: isRehistro ? 12.5 : 9.5, align: 'left', nowrap: false },
                { label: 'MODEL', weight: isRehistro ? 10.0 : 8.5, align: 'left', nowrap: false },
            ];
            if (isRegistration) {
                cols.push({ label: 'LTO', weight: isRehistro ? 9.0 : 7.0, align: 'right', nowrap: false });
                if (isRehistro) {
                    cols.push({ label: 'SERVICE FEE', weight: 10.0, align: 'right', nowrap: true });
                    cols.push({ label: 'CONVENIENCE', weight: 10.0, align: 'right', nowrap: true });
                } else {
                    cols.push({ label: 'PNP', weight: 5.0, align: 'right', nowrap: false });
                    cols.push({ label: 'MISC', weight: 5.0, align: 'right', nowrap: false });
                    cols.push({ label: 'PNP(SOP)', weight: 7.0, align: 'right', nowrap: true });
                    cols.push({ label: 'LTO(SOP)', weight: 7.0, align: 'right', nowrap: true });
                    cols.push({ label: 'CONVENIENCE', weight: 10.0, align: 'right', nowrap: true });
                }
            }
            if (hasPlateRequests) cols.push({ label: 'PLATE REQUEST', weight: 8.5, align: 'right', nowrap: false });
            if (hasBalancePlate) cols.push({ label: 'BALANCE PLATE', weight: 8.5, align: 'right', nowrap: false });
            if (hasPenalty) cols.push({ label: 'PENALTY', weight: 7.5, align: 'right', nowrap: false });
            if (hasOtherFees) cols.push({ label: 'OTHER FEES', weight: 7.5, align: 'right', nowrap: false });
            cols.push({ label: 'TOTAL', weight: 9.5, align: 'right', nowrap: false });

            const totalWeight = cols.reduce((sum, c) => sum + c.weight, 0);
            const colgroup = document.createElement('colgroup');
            const thead = document.createElement('thead');
            const tr = document.createElement('tr');
            cols.forEach(c => {
                const w = ((c.weight / totalWeight) * 100).toFixed(2);
                const colEl = document.createElement('col');
                colEl.style.width = `${w}%`;
                colgroup.appendChild(colEl);
                const th = document.createElement('th');
                th.scope = 'col';
                th.style.width = `${w}%`;
                if (c.align === 'right') th.style.textAlign = 'right';
                if (c.nowrap) th.style.whiteSpace = 'nowrap';
                th.textContent = c.label;
                tr.appendChild(th);
            });
            thead.appendChild(tr);
            table.querySelector('colgroup')?.remove();
            table.querySelector('thead')?.remove();
            table.prepend(colgroup, thead);
            table.dataset.columnConfig = colKey;
            table.dataset.plateRequestColumn = String(hasPlateRequests);
            table.dataset.balancePlateColumn = String(hasBalancePlate);
            table.dataset.penaltyColumn = String(hasPenalty);
            table.dataset.otherFeeColumn = String(hasOtherFees);
            table.dataset.isRehistro = String(isRehistro);
        }
        const subtotalLto = document.getElementById('previewScheduleSubtotalLto');
        const subtotalPnp = document.getElementById('previewScheduleSubtotalPnp');
        const subtotalMisc = document.getElementById('previewScheduleSubtotalMisc');
        const subtotalPnpSop = document.getElementById('previewScheduleSubtotalPnpSop');
        const subtotalLtoSop = document.getElementById('previewScheduleSubtotalLtoSop');
        const subtotalService = document.getElementById('previewScheduleSubtotalService');
        const subtotalConvenience = document.getElementById('previewScheduleSubtotalConvenience');
        if (subtotalLto) subtotalLto.style.display = isRegistration ? '' : 'none';
        if (subtotalPnp) subtotalPnp.style.display = (isRegistration && !isRehistro) ? '' : 'none';
        if (subtotalMisc) subtotalMisc.style.display = (isRegistration && !isRehistro) ? '' : 'none';
        if (subtotalPnpSop) subtotalPnpSop.style.display = (isRegistration && !isRehistro) ? '' : 'none';
        if (subtotalLtoSop) subtotalLtoSop.style.display = (isRegistration && !isRehistro) ? '' : 'none';
        if (subtotalService) subtotalService.style.display = (isRegistration && isRehistro) ? '' : 'none';
        if (subtotalConvenience) subtotalConvenience.style.display = isRegistration ? '' : 'none';

        const subtotalPlate = document.getElementById('previewScheduleSubtotalPlateRequest');
        if (subtotalPlate) subtotalPlate.hidden = !hasPlateRequests;
        const subtotalBalance = document.getElementById('previewScheduleSubtotalBalancePlate');
        if (subtotalBalance) subtotalBalance.hidden = !hasBalancePlate;
        const subtotalPenalty = document.getElementById('previewScheduleSubtotalPenalty');
        if (subtotalPenalty) subtotalPenalty.hidden = !hasPenalty;
        const subtotalOther = document.getElementById('previewScheduleSubtotalOther');
        if (subtotalOther) subtotalOther.hidden = !hasOtherFees;
        const extraCols = (hasPlateRequests ? 1 : 0) + (hasBalancePlate ? 1 : 0) + (hasPenalty ? 1 : 0) + (hasOtherFees ? 1 : 0);
        const baseColspan = (isRegistration ? (isRehistro ? 10 : 13) : 7) + extraCols;
        for (const id of ['previewScheduleConvenienceRow', 'previewScheduleGrandTotalRow']) {
            const label = document.getElementById(id)?.firstElementChild;
            if (label) label.colSpan = baseColspan;
        }
    }

    function shortPaymentValuedBoxes(checked) {
        if (isRegistration) return checked || [];
        return (checked || []).filter(box => {
            const totalExtra = sumCardsCents(registrationPlateOnlyCards(box.value))
                + sumCardsCents(registrationBalancePlateCards(box.value))
                + sumCardsCents(registrationPenaltyCards(box.value))
                + sumCardsCents(registrationOtherFeeCards(box.value));
            return totalExtra > 0;
        });
    }

    function renderVehicleSchedule(checked) {
        const page2 = document.getElementById('previewPage2');
        const schedBody = document.getElementById('previewScheduleBody');
        if (!page2 || !schedBody) return;

        const visibleBoxes = shortPaymentValuedBoxes(checked);
        if (!visibleBoxes || visibleBoxes.length === 0) {
            page2.style.display = 'none';
            schedBody.innerHTML = '';
            return;
        }

        page2.style.display = 'block';
        schedBody.innerHTML = '';

        const dateVal = document.getElementById('requestedDate')?.value;
        const schedDate = document.getElementById('previewScheduleDate');
        if (schedDate) schedDate.textContent = formatScheduleDate(dateVal);
        const schedBatch = document.getElementById('previewScheduleBatch');
        if (schedBatch) schedBatch.textContent = formatScheduleBatch(dateVal);

        const selectedPayee = document.getElementById('checkPayTo')?.value;
        const isRehistro = isThirdPartyPayeeValue(selectedPayee);
        const hasPlateRequests = visibleBoxes.some(box => registrationPlateOnlyCards(box.value).length > 0);
        const hasBalancePlate = visibleBoxes.some(box => registrationBalancePlateCards(box.value).length > 0);
        const hasPenalty = visibleBoxes.some(box => registrationPenaltyCards(box.value).length > 0);
        const hasOtherFees = visibleBoxes.some(box => registrationOtherFeeCards(box.value).length > 0);
        syncVehicleScheduleColumns(hasPlateRequests, hasBalancePlate, hasPenalty, isRehistro, hasOtherFees);
        const formatMoney = cents => (cents / 100).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
        const feeTotals = {lto: 0, pnp: 0, misc: 0, pnpSop: 0, ltoSop: 0, service: 0, convenience: 0, plateRequest: 0, balancePlate: 0, penalty: 0, other: 0};
        let scheduleRowTotalCents = 0;

        visibleBoxes.forEach((box, idx) => {
            const ltoCents = isRegistration ? Math.round(Number(box.dataset.lto || 0) * 100) : 0;
            const convenienceCents = isRegistration ? Math.round(Number(box.dataset.convenience || 0) * 100) : 0;
            feeTotals.lto += ltoCents;
            feeTotals.convenience += convenienceCents;
            let feeCells = '';
            if (isRegistration) {
                if (isRehistro) {
                    const serviceCents = Math.round(Number(box.dataset.service || 0) * 100);
                    feeTotals.service += serviceCents;
                    feeCells = `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(ltoCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(serviceCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(convenienceCents)}</td>`;
                } else {
                    const pnpCents = Math.round(Number(box.dataset.pnp || 0) * 100);
                    const miscCents = Math.round(Number(box.dataset.misc || 0) * 100);
                    const pnpSopCents = Math.round(Number(box.dataset.pnpSop || 0) * 100);
                    const ltoSopCents = Math.round(Number(box.dataset.ltoSop || 0) * 100);
                    feeTotals.pnp += pnpCents;
                    feeTotals.misc += miscCents;
                    feeTotals.pnpSop += pnpSopCents;
                    feeTotals.ltoSop += ltoSopCents;
                    feeCells = `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(ltoCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(pnpCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(miscCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(pnpSopCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(ltoSopCents)}</td>`
                             + `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(convenienceCents)}</td>`;
                }
            }
            const plateOnlyCents = sumCardsCents(registrationPlateOnlyCards(box.value));
            const balancePlateCents = sumCardsCents(registrationBalancePlateCards(box.value));
            const penaltyCents = sumCardsCents(registrationPenaltyCards(box.value));
            const otherCents = sumCardsCents(registrationOtherFeeCards(box.value));
            const extraCents = plateOnlyCents + balancePlateCents + penaltyCents + otherCents;
            feeTotals.plateRequest += plateOnlyCents;
            feeTotals.balancePlate += balancePlateCents;
            feeTotals.penalty += penaltyCents;
            feeTotals.other += otherCents;
            const baseCents = isRegistration ? Math.round(Number(box.dataset.amount || 0) * 100) : 0;
            const rowTotalCents = baseCents + extraCents;
            scheduleRowTotalCents += rowTotalCents;
            const extraCells = (hasPlateRequests ? `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(plateOnlyCents)}</td>` : '')
                + (hasBalancePlate ? `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(balancePlateCents)}</td>` : '')
                + (hasPenalty ? `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(penaltyCents)}</td>` : '')
                + (hasOtherFees ? `<td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(otherCents)}</td>` : '');
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td style="padding:3px 5px;border:1px solid #666;text-align:center;">${idx + 1}</td>
                <td style="padding:3px 5px;border:1px solid #666;">${escapeScheduleText(box.dataset.branch || '')}</td>
                <td style="padding:3px 5px;border:1px solid #666;"><strong>${escapeScheduleText(box.dataset.customer || '')}</strong></td>
                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-weight:bold;">${escapeScheduleText(box.dataset.cs || '')}</td>
                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">${escapeScheduleText(box.dataset.engine || '')}</td>
                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">${escapeScheduleText(box.dataset.chassis || '')}</td>
                <td style="padding:3px 5px;border:1px solid #666;">${escapeScheduleText(box.dataset.model || '')}</td>
                ${feeCells}
                ${extraCells}
                <td style="padding:3px 5px;border:1px solid #666;text-align:right;">${formatMoney(rowTotalCents)}</td>
            `;
            schedBody.appendChild(tr);
        });

        for (const [field, suffix] of Object.entries({lto: 'Lto', pnp: 'Pnp', misc: 'Misc', pnpSop: 'PnpSop', ltoSop: 'LtoSop', service: 'Service', convenience: 'Convenience', plateRequest: 'PlateRequest', balancePlate: 'BalancePlate', penalty: 'Penalty', other: 'Other'})) {
            const subtotal = document.getElementById('previewScheduleSubtotal' + suffix);
            if (subtotal) subtotal.textContent = formatMoney(feeTotals[field]);
        }
        const subTot = document.getElementById('previewScheduleSubtotalTotal');
        if (subTot) subTot.textContent = formatMoney(scheduleRowTotalCents);

        const reqConvCents = !isRegistration ? requestConvenienceFeeCents() : 0;
        const convRow = document.getElementById('previewScheduleConvenienceRow');
        const convAmt = document.getElementById('previewScheduleConvenienceFeeAmount');
        const grandRow = document.getElementById('previewScheduleGrandTotalRow');
        const grandTotal = document.getElementById('previewScheduleGrandTotal');
        if (convAmt) convAmt.textContent = formatMoney(reqConvCents);
        if (grandTotal) grandTotal.textContent = formatMoney(scheduleRowTotalCents + reqConvCents);
        if (convRow) convRow.hidden = isRegistration || reqConvCents <= 0;
        if (grandRow) grandRow.hidden = isRegistration || reqConvCents <= 0;
    }

    function syncPreviewFields() {
        const selectedBranches = [...new Set(boxes.filter(box => box.checked).map(box => cleanText(box.dataset.branch)).filter(Boolean))];
        const branchInput = document.getElementById('branchName');
        if (branchInput) branchInput.value = selectedBranches.join(', ');
        for (const [inputId, previewId] of [['branchName', 'previewBranch'], ['fromRegionSelect', 'previewArea'], ['toDepartment', 'previewTo']]) {
            const output = document.getElementById(previewId);
            if (output) output.textContent = (document.getElementById(inputId)?.value || '').toUpperCase();
        }
        document.querySelectorAll('[data-rfp-summary]').forEach(output => {
            const input = document.getElementById(output.dataset.rfpSummary);
            let value = input?.value || '';
            if (input?.id === 'checkPayTo' && value === 'Others') value = document.getElementById('liaisonOfficerOtherInput')?.value || 'Others';
            output.textContent = value || '\u2014';
        });
        const dateVal = document.getElementById('requestedDate')?.value;
        const previewDate = document.getElementById('previewDate');
        if (previewDate) {
            previewDate.textContent = formatPreviewDate(dateVal).toUpperCase();
        }

        const seriesVal = (document.getElementById('seriesCode')?.value || '').trim();
        const previewSeries = document.getElementById('previewSeriesCode');
        if (previewSeries) {
            previewSeries.textContent = seriesVal ? seriesVal.toUpperCase() : 'ASSIGNED AUTOMATICALLY ON SAVE';
        }
        setPreviewRfpNumber(seriesVal ? seriesVal.toUpperCase() : '');

        const fromVal = document.getElementById('fromDepartment')?.value;
        const previewFrom = document.getElementById('previewFrom');
        if (previewFrom) {
            previewFrom.textContent = fromVal ? fromVal.toUpperCase() : '';
        }

        const selectedPayee = document.getElementById('checkPayTo')?.value;
        const isRehistro = isThirdPartyPayeeValue(selectedPayee);
        const payeeVal = selectedPayee === 'Others' ? document.getElementById('liaisonOfficerOtherInput')?.value.trim() : selectedPayee;
        const previewPayee = document.getElementById('previewPayee');
        if (previewPayee) {
            previewPayee.textContent = payeeVal ? payeeVal.toUpperCase() : 'LAND TRANSPORATION OFFICE';
        }

        const reLine = document.getElementById('previewReLine');
        if (reLine) {
            reLine.textContent = isRehistro ? 'SERVICE FEE & CONVENIENCE & LTO' : 'PNP & MISC & PNP(SOP) & LTO(SOP) & CONVENIENCE & LTO';
        }

        const brandVal = cleanText(document.getElementById('brandSelect')?.value) || 'HONDA';
        const checkedBoxes = boxes.filter(b => b.checked);
        const visibleUnitCount = isRegistration ? checkedBoxes.length : shortPaymentValuedBoxes(checkedBoxes).length;
        const reUnits = document.getElementById('previewReUnits');
        if (reUnits) {
            reUnits.textContent = `${visibleUnitCount} VEHICLES ${brandVal.toUpperCase()}`;
        }

        const schedDate = document.getElementById('previewScheduleDate');
        if (schedDate) schedDate.textContent = formatScheduleDate(dateVal);
        const schedBatch = document.getElementById('previewScheduleBatch');
        if (schedBatch) schedBatch.textContent = formatScheduleBatch(dateVal);
    }

    function getSelectableUnits() {
        return boxes.map(box => ({
            id: box.value,
            branch: box.dataset.branch || '',
            cs: box.dataset.cs || '',
            engine: box.dataset.engine || '',
            chassis: box.dataset.chassis || '',
            model: box.dataset.model || '',
            customer: box.dataset.customer || '',
            plate: box.dataset.plate || '',
            plateEnding: box.dataset.plateEnding !== undefined ? box.dataset.plateEnding : '',
            amount: Number(box.dataset.amount) || 0,
            lto: Number(box.dataset.lto) || 0,
            checked: box.checked,
            disabled: box.disabled
        }));
    }

    function requestSlotForType(type) {
        if (type === 'Regular Plate Request' || type === 'Special Plate Request') return 'plate';
        if (type === 'Balance Plate') return 'balance_plate';
        if (type === 'Penalty') return 'penalty';
        return null;
    }

    function usedSlotsForCardUnit(unitId, excludeCard = null) {
        const slots = new Set();
        if (!unitId) return slots;
        document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => {
            if (card === excludeCard) return;
            if (String(card.querySelector('.sp-unit-select')?.value || '') !== String(unitId)) return;
            const slot = requestSlotForType(card.querySelector('.sp-item-name-select')?.value || '');
            if (slot) slots.add(slot);
        });
        return slots;
    }

    function countCardsForUnit(unitId, excludeCard = null) {
        if (!unitId) return 0;
        return [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')].filter(card =>
            card !== excludeCard && String(card.querySelector('.sp-unit-select')?.value || '') === String(unitId)
        ).length;
    }

    function hasCardSlotConflicts() {
        const seen = new Map();
        for (const card of document.querySelectorAll('#shortPaymentItemsList .sp-item-card')) {
            const unitId = String(card.querySelector('.sp-unit-select')?.value || '');
            const slot = requestSlotForType(card.querySelector('.sp-item-name-select')?.value || '');
            if (!unitId || !slot) continue;
            if (!seen.has(unitId)) seen.set(unitId, new Set());
            if (seen.get(unitId).has(slot)) return true;
            seen.get(unitId).add(slot);
        }
        return false;
    }

    function buildUnitOptionsHtml(selectedId = null, currentCard = null) {
        const units = getSelectableUnits().filter(unit => !inlinePlateRequestComposer
            || (unit.checked && (countCardsForUnit(unit.id, currentCard) < 3 || String(unit.id) === String(selectedId))));
        if (units.length === 0) {
            return '<option value="">No vehicles available</option>';
        }
        let html = '<option value="">-- Select vehicle --</option>';
        units.forEach(u => {
            const isSel = String(u.id) === String(selectedId) ? 'selected' : '';
            const endingLabel = u.plateEnding !== '' ? ` (Ending: ${u.plateEnding})` : '';
            const plateLabel = u.plate ? ` [${u.plate}]` : '';
            html += `<option value="${u.id}" data-cs="${u.cs}" data-model="${u.model}" data-plate-ending="${u.plateEnding}" data-amount="${u.amount}" data-lto="${u.lto}" ${isSel}>${u.cs} · ${u.model}${plateLabel}${endingLabel}</option>`;
        });
        return html;
    }

    function refreshAllCardUnits() {
        document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => {
            const unitSelect = card.querySelector('.sp-unit-select');
            if (unitSelect) {
                const currentVal = unitSelect.value;
                unitSelect.innerHTML = buildUnitOptionsHtml(currentVal, card);
                if (currentVal) unitSelect.value = currentVal;
            }
            const typeSelect = card.querySelector('.sp-item-name-select');
            if (typeSelect && unitSelect) {
                const usedSlots = usedSlotsForCardUnit(unitSelect.value, card);
                const selectedType = typeSelect.value;
                [...(typeSelect.options || [])].forEach(opt => {
                    const optSlot = requestSlotForType(opt.value);
                    opt.disabled = !!optSlot && opt.value !== selectedType && usedSlots.has(optSlot);
                });
            }
        });
        refreshPlateRequestControls();
    }

    function refreshPlateRequestControls() {
        if (!inlinePlateRequestComposer) return;
        const button = document.getElementById('addShortPaymentBtn');
        const selectedCount = boxes.filter(box => box.checked).length;
        const cards = [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')];
        const complete = plateRequestSelectionComplete();
        cards.forEach(card => {
            const removeButton = card.querySelector('.sp-remove-btn');
            if (removeButton) removeButton.disabled = false;
        });
        const status = document.getElementById('plateRequestSelectionStatus');
        if (status) status.textContent = !selectedCount
            ? 'Select vehicles before adding requests.'
            : (complete ? 'Per vehicle: up to one plate request (Plate Ending or Special Plate), plus one Balance Plate and one Penalty.'
                : 'Each vehicle can only have one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.');
        const submitButton = document.getElementById('createRfpButton');
        if (submitButton) submitButton.disabled = selectedCount === 0 || !complete;
        if (!button) return;
        const countLabel = selectedCount === 1 ? '1 vehicle is selected' : `${selectedCount} vehicles are selected`;
        const message = `${countLabel}; each vehicle may have up to one plate request (Plate Ending or Special Plate), plus one Balance Plate and one Penalty.`;
        button.title = message;
        button.setAttribute('aria-label', `Add other request type. ${message}`);
    }

    function plateRequestSelectionComplete() {
        const selectedUnitIds = boxes.filter(box => box.checked).map(box => String(box.value));
        const cards = [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')];
        const slotOf = type => (type === 'Regular Plate Request' || type === 'Special Plate Request')
            ? 'plate' : (type === 'Balance Plate' ? 'balance_plate' : (type === 'Penalty' ? 'penalty' : null));
        const seenSlots = new Map();
        const perUnitCounts = new Map();
        for (const card of cards) {
            const unitId = String(card.querySelector('.sp-unit-select')?.value || '');
            if (inlinePlateRequestComposer && !selectedUnitIds.includes(unitId)) return false;
            const nextCount = (perUnitCounts.get(unitId) || 0) + 1;
            if (inlinePlateRequestComposer && nextCount > 3) return false;
            perUnitCounts.set(unitId, nextCount);
            const slot = slotOf(card.querySelector('.sp-item-name-select')?.value || '');
            if (unitId && slot) {
                if (!seenSlots.has(unitId)) seenSlots.set(unitId, new Set());
                if (seenSlots.get(unitId).has(slot)) return false;
                seenSlots.get(unitId).add(slot);
            }
        }
        return !inlinePlateRequestComposer || selectedUnitIds.length > 0;
    }

    function refreshShortPaymentRemoveButtons() {
        if (isRegistration) return;
        const cards = [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')];
        cards.forEach(card => {
            const removeButton = card.querySelector('.sp-remove-btn');
            if (removeButton) {
                removeButton.disabled = false;
                removeButton.title = cards.length <= 1
                    ? 'At least one short payment request is required.'
                    : 'Remove short payment item';
            }
        });
    }

    function createShortPaymentRow(initial = {}, showLimitAlert = true) {
        const list = document.getElementById('shortPaymentItemsList');
        if (!list) return;
        list.querySelector('.sp-empty-notice')?.remove();

        const cardIdx = shortPaymentCounter++;
        const card = document.createElement('div');
        card.className = 'sp-item-card';
        card.dataset.cardIndex = cardIdx;
        const checkedBoxes = boxes.filter(b => b.checked);
        const existingCards = [...list.querySelectorAll('.sp-item-card')];
        const requestedInitialUnitId = String(initial.lto_record_id || '');
        const nextZeroCardUnit = checkedBoxes.find(box => countCardsForUnit(box.value) === 0);
        const nextOpenSlotUnit = nextZeroCardUnit || checkedBoxes.find(box => countCardsForUnit(box.value) < 3 && usedSlotsForCardUnit(box.value).size < 3);
        const defaultUnitId = inlinePlateRequestComposer
            ? (requestedInitialUnitId && checkedBoxes.some(box => String(box.value) === requestedInitialUnitId) && countCardsForUnit(requestedInitialUnitId) < 3
                ? requestedInitialUnitId : (nextOpenSlotUnit?.value || ''))
            : (initial.lto_record_id || (checkedBoxes.length === 1 ? checkedBoxes[0].value : (nextOpenSlotUnit?.value || (boxes.length === 1 ? boxes[0].value : ''))));

        if ((inlinePlateRequestComposer || !isRegistration) && checkedBoxes.length > 0 && (existingCards.length >= checkedBoxes.length * 3 || !nextOpenSlotUnit)) {
            if (showLimitAlert) void window.GLSDialog.alert('Request limit reached. Each vehicle can have only one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.', {title: 'Request limit reached', tone: 'warning'});
            return;
        }

        if (!isRegistration) {
            card.innerHTML = `
                <div class="sp-field">
                    <label for="spUnit${cardIdx}">Vehicle</label>
                    <select id="spUnit${cardIdx}" name="short_payments[${cardIdx}][lto_record_id]" class="form-control sp-unit-select" required ${checkedBoxes.length === 1 || boxes.length === 1 ? 'style="pointer-events:none;background:#f8fafc;" tabindex="-1"' : ''}>
                        ${buildUnitOptionsHtml(defaultUnitId, card)}
                    </select>
                </div>
                <div class="sp-field">
                    <label for="spType${cardIdx}">Other Request Type <span style="color:#ef4444">*</span></label>
                    <select id="spType${cardIdx}" name="short_payments[${cardIdx}][item_name]" class="form-control sp-item-name-select" required>
                        <option value="">Select request type...</option>
                        <option value="Regular Plate Request">Plate Ending</option>
                        <option value="Special Plate Request">Special Plate</option>
                        <option value="Balance Plate">Balance Plate</option>
                        <option value="Penalty">Penalty</option>
                    </select>
                </div>
                <div class="sp-field sp-specific-short-text-group" hidden>
                    <label for="spDescription${cardIdx}">Details</label>
                    <input id="spDescription${cardIdx}" type="text" name="short_payments[${cardIdx}][item_description]" class="form-control sp-desc-input" maxlength="255" placeholder="Enter details" disabled>
                </div>
                <div class="sp-field sp-config-col">
                    <div class="sp-plate-number-group" hidden>
                        <label for="spPlate${cardIdx}"><span class="sp-plate-input-label">Details</span></label>
                        <input id="spPlate${cardIdx}" type="text" name="short_payments[${cardIdx}][plate_number]" class="form-control sp-plate-number-input" maxlength="255" placeholder="Enter details" disabled>
                        <small class="rfp-hint sp-plate-ending-number" aria-live="polite" hidden></small>
                    </div>
                </div>
                <div class="sp-field">
                    <label for="spAmount${cardIdx}">Amount (&#8369;) <span style="color:#ef4444">*</span></label>
                    <input id="spAmount${cardIdx}" type="text" inputmode="decimal" name="short_payments[${cardIdx}][amount]" class="form-control sp-amount-input" placeholder="0.00" pattern="[0-9]+([.][0-9]{1,2})?" required>
                </div>
                <div class="sp-field" style="display:flex;align-items:flex-end">
                    <button type="button" class="sp-remove-btn" title="Remove request item">&times;</button>
                </div>
            `;
        } else {
            card.innerHTML = `
                <div class="sp-field">
                    <label for="spUnit${cardIdx}">Vehicle</label>
                    <select id="spUnit${cardIdx}" name="short_payments[${cardIdx}][lto_record_id]" class="form-control sp-unit-select" required>
                        ${buildUnitOptionsHtml(defaultUnitId, card)}
                    </select>
                </div>
                <div class="sp-field">
                    <label for="spType${cardIdx}">${inlinePlateRequestComposer ? 'Other Request Type' : 'Short Type'} <span style="color:#ef4444">*</span></label>
                    <select id="spType${cardIdx}" name="short_payments[${cardIdx}][item_name]" class="form-control sp-item-name-select" required>
                        ${inlinePlateRequestComposer
                            ? '<option value="">Choose request type</option><option value="Regular Plate Request">Plate Ending</option><option value="Special Plate Request">Special Plate</option><option value="Balance Plate">Balance Plate</option><option value="Penalty">Penalty</option>'
                            : '<option value="">Select short type...</option><option value="Fees &amp; Penalties">Fees &amp; Penalties</option><option value="Plate Ending">Plate Ending</option><option value="Balance Plate">Balance Plate</option><option value="Penalty">Penalty</option>'}
                    </select>
                </div>
                <div class="sp-field sp-specific-short-text-group" hidden>
                    <label for="spDescription${cardIdx}">${inlinePlateRequestComposer ? 'Details' : 'Particulars <span style="color:#ef4444">*</span>'}</label>
                    <input id="spDescription${cardIdx}" type="text" name="short_payments[${cardIdx}][item_description]" class="form-control sp-desc-input" maxlength="255" placeholder="Enter details" disabled>
                </div>
                <div class="sp-field sp-config-col">
                    <div class="sp-plate-number-group" hidden>
                        <label for="spPlate${cardIdx}"><span class="sp-plate-input-label">${inlinePlateRequestComposer ? 'Details' : 'Plate Number'}</span> ${inlinePlateRequestComposer ? '' : '<span style="color:#ef4444">*</span>'}</label>
                        <input id="spPlate${cardIdx}" type="text" name="short_payments[${cardIdx}][plate_number]" class="form-control sp-plate-number-input" maxlength="30" placeholder="Actual vehicle plate number" disabled>
                        <small class="rfp-hint sp-plate-ending-number" aria-live="polite" hidden></small>
                    </div>
                </div>
                <div class="sp-field">
                    <label for="spAmount${cardIdx}">Amount (&#8369;) <span style="color:#ef4444">*</span></label>
                    <input id="spAmount${cardIdx}" type="text" inputmode="decimal" name="short_payments[${cardIdx}][amount]" class="form-control sp-amount-input" placeholder="0.00" pattern="[0-9]+([.][0-9]{1,2})?" required>
                </div>
                <div class="sp-field" style="display:flex;align-items:flex-end">
                    <button type="button" class="sp-remove-btn" title="Remove short payment item">&times;</button>
                </div>
            `;
        }
        list.appendChild(card);
        refreshShortPaymentRemoveButtons();

        const itemSelect = card.querySelector('.sp-item-name-select');
        const descGroup = card.querySelector('.sp-specific-short-text-group');
        const descInput = card.querySelector('.sp-desc-input');
        const plateGroup = card.querySelector('.sp-plate-number-group');
        const plateInput = card.querySelector('.sp-plate-number-input');
        const plateEndingNumber = card.querySelector('.sp-plate-ending-number');
        const unitSelect = card.querySelector('.sp-unit-select');
        const amountInput = card.querySelector('.sp-amount-input');
        const shortType = initial.item_name || initial.short_type || '';
        const normalizedType = shortType === 'Additional Registration Percentage' ? 'Fees & Penalties' : shortType;
        if (normalizedType && ![...itemSelect.options].some(opt => opt.value === normalizedType)) {
            const legacyOpt = document.createElement('option');
            legacyOpt.value = normalizedType;
            legacyOpt.textContent = normalizedType;
            itemSelect.appendChild(legacyOpt);
        }
        itemSelect.value = normalizedType;
        if (plateInput) plateInput.value = initial.plate_number || '';
        amountInput.value = initial.amount ?? '';
        descInput.value = initial.item_description || '';

        const syncPlateField = () => {
            const selectedType = itemSelect.value;
            const regularPlate = selectedType === 'Regular Plate Request';
            const specialPlate = selectedType === 'Special Plate Request';
            const legacyPlate = selectedType === 'Plate Ending';
            const needsPlate = legacyPlate || regularPlate || specialPlate;
            const freeTextOther = selectedType === 'Balance Plate' || selectedType === 'Penalty';
            const legacyFreeText = ['MVUC Fees', 'Penalty Fees', 'Fees & Penalties'].includes(selectedType);
            const needsSpecificText = freeTextOther || legacyFreeText;

            if (plateGroup) plateGroup.hidden = !needsPlate;
            if (plateInput) {
                plateInput.disabled = !needsPlate;
                plateInput.required = legacyPlate && !inlinePlateRequestComposer;
                if (regularPlate || specialPlate) {
                    const plateLabel = card.querySelector('.sp-plate-input-label');
                    if (plateLabel) plateLabel.textContent = 'Details';
                    plateInput.maxLength = regularPlate ? 1 : 255;
                    plateInput.inputMode = regularPlate ? 'numeric' : 'text';
                    if (regularPlate) plateInput.setAttribute('pattern', '[0-9]');
                    else plateInput.removeAttribute('pattern');
                    plateInput.placeholder = regularPlate ? '0–9' : 'Enter special plate details';
                    const plateValue = plateInput.value.trim();
                    const validPlate = !regularPlate || /^[0-9]$/.test(plateValue);
                    plateInput.setCustomValidity(plateValue && !validPlate
                        ? 'Enter one plate-ending digit from 0 to 9.' : '');
                    if (plateEndingNumber) {
                        plateEndingNumber.textContent = '';
                        plateEndingNumber.hidden = true;
                    }
                } else {
                    plateInput.setCustomValidity('');
                }
            }
            if (descGroup) descGroup.hidden = !needsSpecificText;
            if (descInput) {
                descInput.disabled = !needsSpecificText;
                descInput.required = legacyFreeText;
                descInput.placeholder = selectedType === 'Penalty'
                    ? 'Enter penalty details'
                    : (selectedType === 'Balance Plate' ? 'Enter balance plate details' : 'Describe the specific fee or penalty');
            }
        };
        const selectCardUnit = () => {
            const targetBox = boxes.find(b => String(b.value) === String(unitSelect.value));
            if (targetBox && !targetBox.disabled) targetBox.checked = true;
        };
        syncPlateField();
        selectCardUnit();
        itemSelect.addEventListener('change', () => {
            if (plateInput) plateInput.value = '';
            if (descInput) descInput.value = '';
            syncPlateField();
            refreshAllCardUnits();
            recalc();
        });
        unitSelect.addEventListener('change', () => {
            selectCardUnit();
            const usedSlots = usedSlotsForCardUnit(unitSelect.value, card);
            const selectedSlot = requestSlotForType(itemSelect.value);
            if (selectedSlot && usedSlots.has(selectedSlot)) {
                itemSelect.value = '';
                if (plateInput) plateInput.value = '';
                if (descInput) descInput.value = '';
                syncPlateField();
            }
            refreshAllCardUnits();
            recalc();
        });
        if (plateInput) plateInput.addEventListener('input', () => { syncPlateField(); recalc(); });
        [descInput, amountInput].forEach(input => input?.addEventListener('input', recalc));
        card.querySelector('.sp-remove-btn').addEventListener('click', () => {
            if (!isRegistration && list.querySelectorAll('.sp-item-card').length <= 1) {
                void window.GLSDialog.alert('At least one short payment request is required.', {title: 'Short payment required', tone: 'warning'});
                return;
            }
            card.remove();
            if (!list.querySelector('.sp-item-card')) {
                list.innerHTML = inlinePlateRequestComposer
                    ? '<div class="sp-empty-notice">No plate requests entered. Use the Add plate request button to add one.</div>'
                    : (isRegistration
                        ? '<div class="sp-empty-notice">No additional fees entered. Use the Add button to enter Fees &amp; Penalties or Plate Ending.</div>'
                        : '<div class="sp-empty-notice">No short payment items entered. Use the Add button to enter MVUC Fees or Penalty Fees.</div>');
            }
            refreshShortPaymentRemoveButtons();
            refreshAllCardUnits();
            recalc();
        });
        refreshAllCardUnits();
        recalc();
    }

    function applyProcessingChannelFees() {
        const selectedPayeeValue = document.getElementById('checkPayTo')?.value;
        const applies = isThirdPartyPayeeValue(selectedPayeeValue);
        const providerKey = String(selectedPayeeValue || '').trim().replace(/\s+/g, ' ').toUpperCase();
        const convenienceInput = document.getElementById('convenienceFee');
        if (applies && convenienceInput && !convenienceInput.value.trim()) {
            convenienceInput.value = currentAreaRate?.convenience_fee !== undefined
                ? Number(currentAreaRate.convenience_fee).toFixed(2)
                : '60.00';
        }

        const chip = document.getElementById('rateCardConvenienceCharge');
        if (chip) chip.style.display = '';
        const serviceChip = document.getElementById('rateCardServiceCharge');
        if (serviceChip) serviceChip.style.display = applies ? '' : 'none';
        const pnpSopChip = document.getElementById('rateCardPnpSopCharge');
        if (pnpSopChip) pnpSopChip.style.display = applies ? 'none' : '';
        const ltoSopChip = document.getElementById('rateCardLtoSopCharge');
        if (ltoSopChip) ltoSopChip.style.display = applies ? 'none' : '';

        const thirdPartyConvenienceCents = isRegistration && applies ? requestConvenienceFeeCents() : 0;
        const liaisonConvenienceCents = usesLiaisonConvenienceFee() && convenienceInput?.value.trim()
            ? requestConvenienceFeeCents() : null;
        document.querySelectorAll('.unit-checkbox').forEach(box => {
            if (isRegistration && box.dataset.feeConfigured === '0') {
                ['lto', 'pnp', 'misc', 'pnpSop', 'ltoSop', 'service', 'convenience', 'amount'].forEach(key => {
                    box.dataset[key] = '0.00';
                });
                box.closest('tr')?.querySelectorAll('[data-unit-fee-amount], [data-unit-fee-total]').forEach(cell => {
                    cell.textContent = '₱0.00';
                });
                return;
            }
            let providerPreset = null;
            if (applies && providerKey && box.dataset.providerPresets) {
                try {
                    providerPreset = JSON.parse(box.dataset.providerPresets)[providerKey] || null;
                } catch (_) {}
            }
            const rawLto = applies
                ? (providerPreset?.lto_fee !== undefined ? providerPreset.lto_fee : (box.dataset.thirdPartyLto !== undefined ? box.dataset.thirdPartyLto : (box.dataset.baseLto || box.dataset.lto || 0)))
                : (box.dataset.liaisonLto !== undefined ? box.dataset.liaisonLto : (box.dataset.baseLto || box.dataset.lto || 0));
            const ltoCents = Math.round(Number(rawLto) * 100);
            box.dataset.lto = (ltoCents / 100).toFixed(2);
            let pnpCents = 0;
            let miscCents = 0;
            let pnpSopCents = 0;
            let ltoSopCents = 0;
            let unitServiceCents = 0;
            let unitConvenienceCents = 0;
            if (applies) {
                pnpCents = 0;
                miscCents = 0;
                pnpSopCents = 0;
                ltoSopCents = 0;
                const rawService = providerPreset?.service_fee !== undefined
                    ? providerPreset.service_fee
                    : (box.dataset.thirdPartyService !== undefined ? box.dataset.thirdPartyService : (currentAreaRate?.service_fee ?? 0));
                unitServiceCents = isRegistration ? Math.round(Math.max(0, Number(rawService) || 0) * 100) : 0;
                unitConvenienceCents = thirdPartyConvenienceCents;
                box.dataset.pnp = '0.00';
                box.dataset.misc = '0.00';
                box.dataset.pnpSop = '0.00';
                box.dataset.ltoSop = '0.00';
                box.dataset.service = (unitServiceCents / 100).toFixed(2);
                box.dataset.convenience = (unitConvenienceCents / 100).toFixed(2);
            } else {
                pnpCents = Math.round(Number(box.dataset.basePnp !== undefined ? box.dataset.basePnp : (currentAreaRate?.pnp_fee || 0)) * 100);
                miscCents = Math.round(Number(box.dataset.baseMisc !== undefined ? box.dataset.baseMisc : (currentAreaRate?.misc_fee || 0)) * 100);
                pnpSopCents = Math.round(Number(box.dataset.basePnpSop !== undefined ? box.dataset.basePnpSop : (currentAreaRate?.pnp_sop || 0)) * 100);
                ltoSopCents = Math.round(Number(box.dataset.baseLtoSop !== undefined ? box.dataset.baseLtoSop : (currentAreaRate?.lto_sop || 0)) * 100);
                const rawLiaisonConv = box.dataset.liaisonConvenience !== undefined
                    ? box.dataset.liaisonConvenience
                    : (box.dataset.baseConvenience !== undefined ? box.dataset.baseConvenience : (currentAreaRate?.lto_convenience_fee || 0));
                unitConvenienceCents = liaisonConvenienceCents ?? Math.round(Math.max(0, Number(rawLiaisonConv) || 0) * 100);
                unitServiceCents = 0;
                box.dataset.pnp = (pnpCents / 100).toFixed(2);
                box.dataset.misc = (miscCents / 100).toFixed(2);
                box.dataset.pnpSop = (pnpSopCents / 100).toFixed(2);
                box.dataset.ltoSop = (ltoSopCents / 100).toFixed(2);
                box.dataset.service = '0.00';
                box.dataset.convenience = (unitConvenienceCents / 100).toFixed(2);
            }
            const amountCents = ltoCents + pnpCents + miscCents + pnpSopCents + ltoSopCents + unitConvenienceCents + unitServiceCents;
            box.dataset.amount = (amountCents / 100).toFixed(2);

            const convenienceText = (unitConvenienceCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            const serviceText = (unitServiceCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            if (box.dataset.description) {
                box.dataset.description = box.dataset.description
                    .replace(/(\(LTO )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + (ltoCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}))
                    .replace(/(; PNP )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + (pnpCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}))
                    .replace(/(; MISC )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + (miscCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}))
                    .replace(/(; PNP\(SOP\) )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + (pnpSopCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}))
                    .replace(/(; LTO\(SOP\) )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + (ltoSopCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}))
                    .replace(/(; Convenience )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + convenienceText)
                    .replace(/(; Service )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + serviceText);
            }
            box.closest('tr')?.querySelectorAll('[data-unit-fee-amount]').forEach(cell => {
                cell.textContent = '₱' + (amountCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            });
            box.closest('tr')?.querySelectorAll('[data-unit-plate]').forEach(cell => {
                const plate = registrationPlateFor(box);
                cell.textContent = plate ? 'Plate / Ending: ' + plate : '';
            });
            box.closest('tr')?.querySelectorAll('[data-unit-fee-total]').forEach(cell => {
                cell.textContent = '₱' + ((amountCents + registrationAdditionalFeeCents(box.value)) / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            });
        });
    }

    function updateRateCardSummary(checked) {
        const applies = isThirdPartyPayeeValue(document.getElementById('checkPayTo')?.value);
        const fields = {lto: 'Lto', pnp: 'Pnp', misc: 'Misc', pnpSop: 'PnpSop', ltoSop: 'LtoSop', convenience: 'Convenience', service: 'Service'};
        const formatMoney = cents => '₱' + (cents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        const totalEl = document.getElementById('rateCardTotal');
        const labelEl = document.getElementById('rateCardTotalLabel');
        const perUnitEl = document.getElementById('rateCardPerUnit');
        if (!isRegistration) {
            if (labelEl) labelEl.textContent = 'Short payment total';
            if (totalEl) totalEl.textContent = formatMoney(shortPaymentSubtotalCents() + requestConvenienceFeeCents());
            return;
        }
        for (const [field, suffix] of Object.entries(fields)) {
            const el = document.getElementById('rateCard' + suffix);
            let cents = 0;
            if (field === 'service') {
                cents = applies ? (checked || []).reduce((sum, box) => sum + Math.round(Number(box.dataset.service || 0) * 100), 0) : 0;
            } else {
                cents = (checked || []).reduce((sum, box) => sum + Math.round(Number(box.dataset[field] || 0) * 100), 0);
            }
            if (el) el.textContent = checked?.length ? formatMoney(cents) : '-';
        }
        const amountCents = (checked || []).reduce((sum, box) => sum + Math.round(Number(box.dataset.amount || 0) * 100), 0) + registrationAdditionalFeeCents();
        for (const [type, id] of [['Fees & Penalties', 'rateCardPenalties'], ['Plate Ending', 'rateCardPlateEnding']]) {
            const element = document.getElementById(id);
            if (element) element.textContent = formatMoney(registrationAdditionalFeeCents(null, type));
        }
        if (labelEl) labelEl.textContent = isRegistration || usesRequestConvenienceFee() ? 'Request total' : (checked?.length > 1 ? 'Total selected' : 'Total / vehicle');
        if (totalEl) totalEl.textContent = checked?.length ? formatMoney(amountCents) : 'Select vehicles';
        if (perUnitEl) perUnitEl.textContent = checked?.length ? 'Full fee breakdown for the selected vehicle(s).' : 'Select vehicles to see their full fee breakdown.';
    }

    function updateShortPaymentAddButton() {
        const button = document.getElementById('addShortPaymentBottomBtn');
        if (!button) return;
        button.textContent = '+ Other Request Type';
    }

    function parseAccountAmountCents(rawValue) {
        const cleaned = String(rawValue ?? '').replace(/[₱P,\s]/gi, '').trim();
        if (!cleaned || !/^-?(?:\d+\.?\d*|\.\d+)$/.test(cleaned)) return 0;
        const amount = Number(cleaned);
        if (!Number.isFinite(amount) || Math.abs(amount) > 99999999.99) return 0;
        return Math.round(amount * 100);
    }

    function getAccountAmountInputs() {
        return [...document.querySelectorAll('#previewAccountsBody .account-amount-field')];
    }

    function hasManualAccountAmount() {
        return getAccountAmountInputs().some(input => input.dataset?.manualOverride === 'true');
    }

    function accountTableTotalCents() {
        return getAccountAmountInputs().reduce((sum, input) => sum + parseAccountAmountCents(input.value), 0);
    }

    function applyAmountDisplay(totalCents) {
        const safeCents = Number.isFinite(totalCents) && totalCents > 0 ? Math.round(totalCents) : 0;
        const formattedNumeric = (safeCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        const formattedTotal = '₱' + formattedNumeric;
        const centavos = safeCents % 100;
        const fraction = centavos > 0 ? ` AND ${String(centavos).padStart(2, '0')}/100` : '';
        const wordsText = `${numberWords(Math.floor(safeCents / 100)).toUpperCase()}${fraction} PESOS`;

        const rfpTotalEl = document.getElementById('rfpTotalAmount');
        if (rfpTotalEl) rfpTotalEl.textContent = formattedTotal;
        const rfpWordsEl = document.getElementById('rfpAmountWords');
        if (rfpWordsEl) rfpWordsEl.textContent = wordsText;

        const [line1, line2, line3] = splitAmountWords(wordsText);
        const l1 = document.getElementById('previewAmountLine1');
        const l2 = document.getElementById('previewAmountLine2');
        const l3 = document.getElementById('previewAmountLine3');
        if (l1) l1.textContent = line1 || '\u00a0';
        if (l2) l2.textContent = line2 || '\u00a0';
        if (l3) l3.textContent = line3 || '\u00a0';

        const pTot = document.getElementById('previewTotalAmount');
        if (pTot) pTot.textContent = formattedNumeric;
        const pTableTot = document.getElementById('previewTableTotal');
        if (pTableTot) pTableTot.textContent = 'P ' + formattedNumeric;
        return formattedNumeric;
    }

    function syncTotalsFromAccountTable() {
        applyAmountDisplay(accountTableTotalCents());
    }

    function updateAmountPreview(totalCents) {
        const safeCents = Number.isFinite(totalCents) && totalCents > 0 ? Math.round(totalCents) : 0;
        const formattedNumeric = (safeCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        syncPrimaryAccountAmount(formattedNumeric);
        if (hasManualAccountAmount()) {
            syncTotalsFromAccountTable();
            return;
        }
        applyAmountDisplay(safeCents);
    }

    function recalc() {
        applyProcessingChannelFees();
        updateShortPaymentAddButton();
        const checked = boxes.filter(box => box.checked);
        syncPreviewFields();
        updateRateCardSummary(checked);
        renderAdditionalFees();
        const visibleChecked = isRegistration ? checked : shortPaymentValuedBoxes(checked);
        const selectedCountEl = document.getElementById('rfpSelectedCount');
        if (selectedCountEl) selectedCountEl.textContent = visibleChecked.length;

        const brandVal = cleanText(document.getElementById('brandSelect')?.value) || 'HONDA';
        const reUnits = document.getElementById('previewReUnits');
        if (reUnits) {
            reUnits.textContent = `${visibleChecked.length} VEHICLES ${brandVal.toUpperCase()}`;
        }

        if (!isRegistration) {
            const subtotalCents = shortPaymentSubtotalCents();
            const totalCents = subtotalCents + requestConvenienceFeeCents();
            updateAmountPreview(totalCents);
            renderVehicleSchedule(checked);

            master.checked = boxes.length > 0 && checked.length === boxes.length;
            master.indeterminate = checked.length > 0 && checked.length < boxes.length;
            boxes.forEach(box => box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked));
            const createBtn = document.getElementById('createRfpButton');
            if (createBtn) createBtn.disabled = subtotalCents === 0 || checked.length === 0;
            return;
        }

        const totalCents = checked.reduce((total, box) => total + Math.round(Number(box.dataset.amount || 0) * 100), 0) + registrationAdditionalFeeCents();
        updateAmountPreview(totalCents);
        renderVehicleSchedule(checked);

        master.checked = boxes.length > 0 && checked.length === boxes.length;
        master.indeterminate = checked.length > 0 && checked.length < boxes.length;
        boxes.forEach(box => box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked));
        const unconfiguredChecked = isRegistration
            ? checked.filter(box => box.dataset.feeConfigured === '0')
            : [];
        const modelBanner = document.getElementById('rfpModelErrorsBanner');
        const modelList = document.getElementById('rfpModelErrorsList');
        if (modelBanner && modelList) {
            if (typeof modelList.replaceChildren === 'function') {
                modelList.replaceChildren(...unconfiguredChecked.map(box => {
                    const li = document.createElement('li');
                    li.textContent = box.dataset.feeError || `${box.dataset.cs || box.value}: Model is not configured in Fees.`;
                    return li;
                }));
            } else {
                modelList.innerHTML = '';
                unconfiguredChecked.forEach(box => {
                    const li = document.createElement('li');
                    li.textContent = box.dataset.feeError || `${box.dataset.cs || box.value}: Model is not configured in Fees.`;
                    modelList.appendChild(li);
                });
            }
            modelBanner.hidden = unconfiguredChecked.length === 0;
        }
        const createBtn = document.getElementById('createRfpButton');
        if (createBtn) {
            createBtn.disabled = checked.length === 0
                || unconfiguredChecked.length > 0
                || (inlinePlateRequestComposer && !plateRequestSelectionComplete());
        }
    }

    function refreshCheckboxes() {
        boxes = [...document.querySelectorAll('.unit-checkbox')].filter(box => !box.disabled);
        boxes.forEach(box => box.addEventListener('change', () => {
            if (isRegistration && !box.checked) {
                document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => {
                    if (String(card.querySelector('.sp-unit-select')?.value) === String(box.value)) card.remove();
                });
            }
            if (inlinePlateRequestComposer) refreshAllCardUnits();
            recalc();
        }));
    }

    master.addEventListener('change', () => {
        boxes.forEach(box => box.checked = master.checked);
        if (isRegistration && !master.checked) document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => card.remove());
        if (inlinePlateRequestComposer) refreshAllCardUnits();
        recalc();
    });

    [
        'requestedDate', 'seriesCode', 'toDepartment', 'fromDepartment', 'checkPayTo', 'brandSelect'
    ].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', syncPreviewFields);
            el.addEventListener('change', syncPreviewFields);
        }
    });



    let unitsRequest;
    async function loadUnits() {
        if (unitsRequest) unitsRequest.abort();
        unitsRequest = new AbortController();

        const region = document.getElementById('fromRegionSelect').value;
        const brand = document.getElementById('brandSelect').value;
        const date = document.getElementById('requestedDate').value;

        const tbody = document.getElementById('unitsTableBody');
        tbody.style.opacity = '0.5';

        const url = new URL({{ Js::from(route('rfp.create')) }});
        url.searchParams.set('type', currentRequestType);
        url.searchParams.set('region', region);
        url.searchParams.set('processing_channel', isThirdPartyPayeeValue(document.getElementById('checkPayTo').value) ? 'Rehistro PH' : 'Gateway Liason');
        url.searchParams.set('check_pay_to', document.getElementById('checkPayTo').value);
        if (usesRequestConvenienceFee()) {
            url.searchParams.set('convenience_fee', document.getElementById('convenienceFee').value);
        } else {
            url.searchParams.delete('convenience_fee');
        }
        url.searchParams.delete('service_fee');
        if (brand) url.searchParams.set('brand', brand);
        if (date) url.searchParams.set('requested_date', date);
        const draftToken = form.elements.namedItem('draft_token')?.value;
        if (draftToken) url.searchParams.set('draft', draftToken);
        const sourceRfpId = form.elements.namedItem('source_rfp_id')?.value;
        if (sourceRfpId) url.searchParams.set('source_rfp_id', sourceRfpId);

        window.history.replaceState(null, '', url.toString());

        try {
            const response = await fetch(url.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                signal: unitsRequest.signal
            });

            if (response.ok) {
                const data = await response.json();

                tbody.innerHTML = data.units_html;
                tbody.style.opacity = '1';

                const unitHint = document.getElementById('unitSectionHint');
                if (unitHint) {
                    unitHint.textContent = `${data.eligible_record_count} available vehicle(s) for ${data.region}${data.brand ? ' · ' + data.brand : ''}. Registered vehicles and vehicles already requested remain visible but cannot be selected. Amounts use the selected request type.`;
                }

                master.disabled = data.eligible_record_count === 0;

                if (data.area_rate) {
                    currentAreaRate = data.area_rate;
                    const rateCard = document.getElementById('rateCard');
                    if (rateCard) {
                        rateCard.style.display = '';
                        document.getElementById('rateCardHeading').innerHTML = `<strong>${data.region} · 2026 vehicle fees</strong><span class="rfp-hint">Average sales (Jan–Jun): ${Number(data.area_rate.average_sales).toLocaleString('en-US')}</span>`;
                        const remarksEl = document.getElementById('rateCardRemarks');
                        if (remarksEl) {
                            remarksEl.textContent = data.area_rate.remarks || '';
                            remarksEl.style.display = data.area_rate.remarks ? '' : 'none';
                        }
                        updateRateCardSummary([]);
                    }
                    if (isThirdPartyPayeeValue(document.getElementById('checkPayTo').value)) {
                        const convInput = document.getElementById('convenienceFee');
                        if (convInput) {
                            convInput.value = data.area_rate.convenience_fee !== undefined
                                ? Number(data.area_rate.convenience_fee).toFixed(2)
                                : '60.00';
                        }
                    }
                }

                if (Array.isArray(data.third_party_payees)) {
                    thirdPartyPayees = data.third_party_payees;
                }
                const payeeSelect = document.getElementById('checkPayTo');
                if (payeeSelect && data.processors) {
                    const previousPayee = payeeSelect.value;
                    payeeSelect.innerHTML = '';
                    const placeholder = document.createElement('option');
                    placeholder.value = '';
                    placeholder.textContent = 'Choose payee';
                    payeeSelect.appendChild(placeholder);
                    data.processors.forEach(proc => {
                        if (isRegistration && proc.trim().toLowerCase() === 'others') return;
                        const opt = document.createElement('option');
                        opt.value = proc;
                        opt.textContent = proc;
                        if (proc === previousPayee) {
                            opt.selected = true;
                        }
                        payeeSelect.appendChild(opt);
                    });
                }

                if (data.area_rate) {
                    const liaisonInput = document.getElementById('liaisonOfficer');
                    if (liaisonInput) liaisonInput.value = data.area_rate.liaison || '';
                    const channelInput = document.getElementById('paymentChannel');
                    if (channelInput) channelInput.value = data.area_rate.payment_channel || '';
                }


                if (data.suggested_series_code && !seriesManuallyEdited) {
                    document.getElementById('seriesCode').value = String(data.suggested_series_code).toUpperCase();
                }

                refreshCheckboxes();
                updateProcessingChannelUI();
                syncPreviewFields();
                document.dispatchEvent(new Event('rfp:units-updated'));
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                tbody.style.opacity = '1';
            }
        }
    }
    ['fromRegionSelect', 'brandSelect'].forEach(id => document.getElementById(id).addEventListener('change', loadUnits));

    let seriesRequest;
    async function updateSeries() {
        if (seriesManuallyEdited) return;
        if (seriesRequest) seriesRequest.abort();
        seriesRequest = new AbortController();
        const output = document.getElementById('seriesCode');
        const brand = document.getElementById('brandSelect').value;
        const date = document.getElementById('requestedDate').value;
        if (!brand || !date) return;
        const url = new URL({{ Js::from(route('rfp.series')) }});
        url.searchParams.set('brand', brand);
        url.searchParams.set('from_region', document.getElementById('fromRegionSelect').value);
        url.searchParams.set('requested_date', date);
        try {
            const response = await fetch(url, {headers:{Accept:'application/json'}, signal:seriesRequest.signal});
            if (response.ok) {
                const data = await response.json();
                if (seriesManuallyEdited) return;
                if (data.request_series_code) output.value = String(data.request_series_code).toUpperCase();
                syncPreviewFields();
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                syncPreviewFields();
            }
        }
    }
    document.getElementById('requestedDate').addEventListener('change', updateSeries);

    const snapLastShortPaymentCard = () => {
        const lastCard = document.querySelector('#shortPaymentItemsList .sp-item-card:last-child');
        if (lastCard) window.GLSViewSnap?.snap?.(lastCard, { block: 'nearest' });
    };
    const addBtn = document.getElementById('addShortPaymentBtn');
    if (addBtn) addBtn.addEventListener('click', () => { createShortPaymentRow(); snapLastShortPaymentCard(); });
    const addBottomBtn = document.getElementById('addShortPaymentBottomBtn');
    if (addBottomBtn) addBottomBtn.addEventListener('click', () => { createShortPaymentRow(); snapLastShortPaymentCard(); });

    form.addEventListener('submit', async event => {
        {
            const spCards = [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')];
            if (!isRegistration && spCards.length === 0) {
                event.preventDefault();
                document.dispatchEvent(new Event('rfp:edit-required'));
                await window.GLSDialog.alert('Please add at least one short payment item.', {title: 'Check payment request', tone: 'warning'});
                return;
            }

            if (inlinePlateRequestComposer || hasCardSlotConflicts()) {
                const selectedUnitIds = boxes.filter(box => box.checked).map(box => String(box.value));
                const complete = plateRequestSelectionComplete();
                if (!complete || hasCardSlotConflicts()) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert('Each vehicle can only have one plate request (Plate Ending or Special Plate), one Balance Plate, and one Penalty.', {title: 'Check payment request', tone: 'warning'});
                    const invalidCard = spCards.find(card => {
                        const unitId = String(card.querySelector('.sp-unit-select')?.value || '');
                        const slot = requestSlotForType(card.querySelector('.sp-item-name-select')?.value || '');
                        return !selectedUnitIds.includes(unitId) || (slot && usedSlotsForCardUnit(unitId, card).has(slot));
                    });
                    (invalidCard?.querySelector('.sp-item-name-select') || invalidCard?.querySelector('.sp-unit-select') || addBtn)?.focus({ preventScroll: true });
                    window.GLSViewSnap?.snap?.(invalidCard || addBtn, { block: 'center' });
                    return;
                }
            }

            if (!isRegistration) {
                const valuedUnitIds = new Set(spCards
                    .filter(card => shortPaymentAmountCents(card.querySelector('.sp-amount-input')?.value) > 0)
                    .map(card => String(card.querySelector('.sp-unit-select')?.value || ''))
                    .filter(Boolean));
                if (valuedUnitIds.size > 0) {
                    boxes.forEach(box => {
                        box.checked = valuedUnitIds.has(String(box.value));
                    });
                }
            } else {
                spCards.forEach(card => {
                    const unitId = card.querySelector('.sp-unit-select')?.value;
                    if (unitId) {
                        const targetBox = boxes.find(b => String(b.value) === String(unitId));
                        if (targetBox && !targetBox.checked && !inlinePlateRequestComposer) {
                            targetBox.checked = true;
                        }
                    }
                });
            }

            for (let i = 0; i < spCards.length; i++) {
                const card = spCards[i];
                const unitSelect = card.querySelector('.sp-unit-select');
                if (!boxes.some(box => box.checked && String(box.value) === String(unitSelect.value))) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert(`Please choose a selected vehicle for Short Payment #${i + 1}.`, {title: 'Check payment request', tone: 'warning'});
                    window.GLSViewSnap?.snap?.(card, { block: 'center' });
                    unitSelect.focus({ preventScroll: true });
                    return;
                }
                const itemSelect = card.querySelector('.sp-item-name-select');
                const amountInput = card.querySelector('.sp-amount-input');
                if (!itemSelect.value) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert(`Please select a Short Type for Short Payment #${i + 1}.`, {title: 'Check payment request', tone: 'warning'});
                    window.GLSViewSnap?.snap?.(card, { block: 'center' });
                    itemSelect.focus({ preventScroll: true });
                    return;
                }
                const plateInput = card.querySelector('.sp-plate-number-input');
                if (plateInput && itemSelect.value === 'Plate Ending' && !plateInput.value.trim()) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert(`Please enter the actual Plate Number for Request #${i + 1}.`, {title: 'Check payment request', tone: 'warning'});
                    window.GLSViewSnap?.snap?.(card, { block: 'center' });
                    plateInput.focus({ preventScroll: true });
                    return;
                }
                if (plateInput && itemSelect.value === 'Regular Plate Request' && plateInput.value.trim() && !/^[0-9]$/.test(plateInput.value.trim())) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert(`Enter one plate-ending digit from 0 to 9 for Request #${i + 1}.`, {title: 'Check payment request', tone: 'warning'});
                    window.GLSViewSnap?.snap?.(card, { block: 'center' });
                    plateInput.focus({ preventScroll: true });
                    return;
                }
                const descInput = card.querySelector('.sp-desc-input');
                if (['MVUC Fees', 'Penalty Fees', 'Fees & Penalties'].includes(itemSelect.value) && descInput && !descInput.value.trim()) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert(`Please enter the particulars for Request #${i + 1}.`, {title: 'Check payment request', tone: 'warning'});
                    window.GLSViewSnap?.snap?.(card, { block: 'center' });
                    descInput.focus({ preventScroll: true });
                    return;
                }
                if (!/^[0-9]+(?:\.[0-9]{1,2})?$/.test(amountInput.value.trim()) || !(Number(amountInput.value) > 0) || Number(amountInput.value) > 99999999.99) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    await window.GLSDialog.alert(`Please enter a valid amount for Short Payment #${i + 1}.`, {title: 'Check payment request', tone: 'warning'});
                    window.GLSViewSnap?.snap?.(card, { block: 'center' });
                    amountInput.focus({ preventScroll: true });
                    return;
                }
            }
        }

        if (!boxes.some(box => box.checked)) {
            event.preventDefault();
            document.dispatchEvent(new Event('rfp:edit-required'));
            await window.GLSDialog.alert('Please select at least one vehicle for this payment request.', {title: 'Check payment request', tone: 'warning'});
            const unitsEl = document.getElementById('unitsTableBody');
            if (window.GLSViewSnap?.snap && unitsEl) window.GLSViewSnap.snap(unitsEl.closest('.rfp-edit-card') || unitsEl, { block: 'start' });
            else unitsEl?.scrollIntoView({behavior:'smooth'});
            return;
        }
        window.GLSViewSnap?.remember?.(['#registration-documents', '.rfp-document'], { matchAnyPath: true, block: 'start' });
    });

    const printBtn = document.getElementById('printPreviewButton');
    if (printBtn) {
        printBtn.addEventListener('click', () => {
            window.print();
        });
    }

    const orientationBtn = document.getElementById('toggleLandscapePreviewButton');
    if (orientationBtn) {
        const previewPage = document.getElementById('rfpPreviewPage');
        const previewDoc = document.getElementById('rfpLivePreview');
        const orientationLabel = orientationBtn.querySelector('[data-rfp-orientation-label]');
        let isLandscape = false;
        const syncOrientation = () => {
            orientationBtn.setAttribute('aria-pressed', String(isLandscape));
            orientationBtn.classList.toggle('is-landscape-active', isLandscape);
            if (orientationLabel) orientationLabel.textContent = isLandscape ? 'Portrait' : 'Landscape';
            if (previewPage) previewPage.dataset.rfpOrientation = isLandscape ? 'landscape' : 'portrait';
            previewDoc?.classList.toggle('is-landscape', isLandscape);
            let styleEl = document.getElementById('rfpOrientationPrintStyle');
            if (isLandscape) {
                if (!styleEl) {
                    styleEl = document.createElement('style');
                    styleEl.id = 'rfpOrientationPrintStyle';
                    document.head.appendChild(styleEl);
                }
                styleEl.textContent = '@media print { @page rfp-landscape { size: A4 landscape; margin: 10mm 12mm; } .rfp-document.is-landscape .rfp-page-break { page: rfp-landscape; } }';
            } else {
                styleEl?.remove();
            }
        };
        orientationBtn.addEventListener('click', () => {
            isLandscape = !isLandscape;
            syncOrientation();
        });
    }

    refreshCheckboxes();

    const addAccountBtn = document.getElementById('addAccountRowBtn');
    if (addAccountBtn) {
        addAccountBtn.addEventListener('click', () => {
            createAccountRow();
            const lastRow = document.querySelector('#previewAccountsBody tr:last-child');
            if (lastRow) {
                lastRow.querySelector('.account-no-field')?.focus({ preventScroll: true });
            }
        });
    }

    initAccountRows();

    const liaisonOfficerOtherField = document.getElementById('liaisonOfficerOtherField');
    const liaisonOfficerOtherInput = document.getElementById('liaisonOfficerOtherInput');
    const payeeSelect = document.getElementById('checkPayTo');
    let lastPayeeWasThirdParty = isThirdPartyPayeeValue(payeeSelect.value);

    function updatePayeeUI() {
        const isOther = payeeSelect.value === 'Others';
        if (liaisonOfficerOtherField) {
            liaisonOfficerOtherField.style.display = isOther ? 'block' : 'none';
        }
        if (liaisonOfficerOtherInput) liaisonOfficerOtherInput.required = isOther;
        const feeInput = document.getElementById('convenienceFee');
        const required = isThirdPartyPayeeValue(payeeSelect.value);
        const liaison = usesLiaisonConvenienceFee();
        const applies = required || liaison;
        document.getElementById('convenienceFeeField').hidden = !applies;
        document.getElementById('convenienceFeeRequired').hidden = !required;
        const liaisonFeeHint = document.getElementById('liaisonConvenienceFeeHint');
        if (liaisonFeeHint) {
            liaisonFeeHint.hidden = !liaison;
            if (liaison) feeInput.setAttribute('aria-describedby', liaisonFeeHint.id);
            else feeInput.removeAttribute('aria-describedby');
        }
        feeInput.disabled = !applies;
        feeInput.required = required;
        validateConvenienceFee();
    }

    function validateConvenienceFee() {
        const input = document.getElementById('convenienceFee');
        const text = input.value.trim();
        const valid = !usesRequestConvenienceFee() || (text === '' && !input.required)
            || (/^[0-9]+(?:\.[0-9]{1,2})?$/.test(text) && Number(text) <= 99999999.99);
        input.setCustomValidity(valid ? '' : 'Enter an amount from 0 to 99999999.99 with up to two decimal places.');
    }

    document.getElementById('convenienceFee').addEventListener('input', () => {
        validateConvenienceFee();
        recalc();
    });

    function updateProcessingChannelUI() {
        updatePayeeUI();
        applyProcessingChannelFees();
        refreshAllCardUnits();
        recalc();
    }

    payeeSelect.addEventListener('change', () => {
        const thirdParty = isThirdPartyPayeeValue(payeeSelect.value);
        if (inlinePlateRequestComposer && isRegistration && lastPayeeWasThirdParty !== thirdParty) {
            document.getElementById('convenienceFee').value = '';
        }
        lastPayeeWasThirdParty = thirdParty;
        updateProcessingChannelUI();
        syncPreviewFields();
        if (payeeSelect.value === 'Others' && liaisonOfficerOtherField) {
            window.GLSViewSnap?.snap?.(liaisonOfficerOtherField, { block: 'nearest' });
        } else if (usesRequestConvenienceFee()) {
            const feeField = document.getElementById('convenienceFeeField');
            if (feeField && !feeField.hidden) window.GLSViewSnap?.snap?.(feeField, { block: 'nearest' });
        }
    });
    if (liaisonOfficerOtherInput) liaisonOfficerOtherInput.addEventListener('input', () => {
        syncPreviewFields();
        recalc();
    });
    updateProcessingChannelUI();

    {
        const savedShortPayments = Array.isArray(initialShortPayments) ? initialShortPayments : Object.values(initialShortPayments || {});
        if (savedShortPayments.length > 0) {
            savedShortPayments.forEach(sp => createShortPaymentRow(sp, false));
        }
    }

    recalc();
    syncPreviewFields();
    if (!document.getElementById('seriesCode').value) updateSeries();
})();
</script>
<script src="{{ asset('js/rfp-preview-mode.js') }}?v={{ filemtime(public_path('js/rfp-preview-mode.js')) }}"></script>
@endpush
