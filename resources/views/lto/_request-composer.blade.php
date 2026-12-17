@php
    $composerRecord = $requestComposer['record'];
    $composerRecords = $requestComposer['records'] ?? collect([$composerRecord]);
    $composerValues = $requestComposer['values'] ?? $requestComposer['defaults'] ?? [];
    $composerType = $requestComposer['type'];
    $composerIsRegistration = $composerType === \App\Services\LtoRequestWorkflow::REGISTRATION;
    $composerBranch = $requestComposer['branch'] ?? $composerRecord->branch;
    $composerArea = $requestComposer['region'] ?? \App\Services\RfpRates::canonicalArea((string) $composerRecord->region);
    $composerBrand = $requestComposer['brand'] ?? $composerRecord->brand;
    $composerAreaRate = \App\Services\RfpRates::forArea($composerArea);
    $defaultConvenienceFee = number_format((float) ($composerAreaRate['convenience_fee'] ?? 60.00), 2, '.', '');
    $defaultServiceFee = number_format((float) ($composerAreaRate['service_fee'] ?? 1399.00), 2, '.', '');
    $composerPayee = trim((string) old('check_pay_to', $composerValues['check_pay_to'] ?? ''));
    $composerThirdPartyPayees = \App\Services\RfpRates::thirdPartyPayees($composerArea, $composerBrand);
    $composerSeries = old('request_series_code', $composerValues['request_series_code'] ?? $requestComposer['suggested_series_code']);
    $composerOtherPayee = old('liaison_officer_other', $composerValues['liaison_officer_other'] ?? '');
    $composerFromArea = auth()->user()->canAccessArea($composerArea) ? $composerArea : (auth()->user()->assignedArea() ?? $composerArea);
    $composerFrom = 'LTO '.$composerFromArea.' Department';
    $composerPayeesByDepartment = collect($requestComposer['regions'])
        ->mapWithKeys(fn ($departmentArea) => [
            'LTO '.$departmentArea.' Department' => \App\Services\RfpRates::composerPayeesForArea($departmentArea, $composerBrand),
        ])
        ->all();
    if ($composerIsRegistration) {
        $composerPayeesByDepartment = array_map(
            fn ($payees) => array_values(array_filter($payees, fn ($payee) => strcasecmp(trim((string) $payee), 'Others') !== 0)),
            $composerPayeesByDepartment
        );
    }
    $composerProcessors = collect($composerPayeesByDepartment[$composerFrom] ?? []);
    if (! $composerProcessors->contains(fn ($processor) => strcasecmp(trim((string) $processor), $composerPayee) === 0)) {
        $composerPayee = '';
    }
    $composerIsThirdParty = \App\Services\RfpRates::isThirdPartyPayee($composerPayee, $composerArea, $composerBrand);
    $composerHasLiaisonFee = $composerIsRegistration && $composerPayee !== '' && ! $composerIsThirdParty;
    $composerHasConvenienceFee = $composerIsThirdParty || $composerHasLiaisonFee;
    $composerRegistrationBreakdowns = $composerIsRegistration
        ? $composerRecords->keyBy('id')->map(fn ($unit) => \App\Services\RfpRates::validatedRegistrationBreakdownFor($unit, $composerType, 'Gateway Liason'))
        : collect();
    $composerLiaisonPresets = $composerRegistrationBreakdowns->where('configured', true)->pluck('convenience_fee')
        ->map(fn ($amount) => number_format($amount, 2, '.', ''))->unique();
    $composerLiaisonPreset = $composerHasLiaisonFee && $composerLiaisonPresets->count() === 1 ? $composerLiaisonPresets->first() : '';
    $composerFollowsLiaisonPreset = ! array_key_exists('convenience_fee', session()->getOldInput());
    $composerThirdPartySchedule = $composerIsRegistration && $composerIsThirdParty
        ? \App\Services\ThirdPartyFeeSchedule::forVehicle($composerRecord, $composerPayee)
        : [];
    $composerConvenienceFee = old('convenience_fee', $composerIsRegistration && ! $composerIsThirdParty
        ? $composerLiaisonPreset
        : number_format((float) ($composerThirdPartySchedule['convenience_fee'] ?? $defaultConvenienceFee), 2, '.', ''));
    $composerShortPaymentDraft = $requestComposer['short_payment_draft'] ?? null;
    $composerSeriesManual = filter_var(old('request_series_code_manual', $composerValues['request_series_code_manual'] ?? false), FILTER_VALIDATE_BOOLEAN);
    $composerMode = $composerIsRegistration ? 'registration' : 'short_payment';
    $composerIds = $composerRecords->pluck('id')->all();
    $composerShortPayments = collect(old('short_payments', $composerValues['short_payments'] ?? []))->filter(fn ($item) => is_array($item));
    if (!$composerIsRegistration && $composerShortPayments->isEmpty()) {
        foreach ($composerRecords as $composerUnit) {
            $composerShortPayments->push(['lto_record_id' => (string) $composerUnit->id]);
        }
        if ($composerShortPayments->isEmpty()) {
            $composerShortPayments->push([]);
        }
    }
@endphp
<form method="POST" action="{{ route('rfp.draft.preview') }}" class="table-card unified-table-card unified-table-card--vehicles unified-request-composer" data-request-composer data-series-url="{{ route('rfp.series') }}" @if(!$composerIsRegistration) data-short-payment-draft-url="{{ route('rfp.short-payment-draft.store') }}" data-short-payment-draft-token="{{ $composerShortPaymentDraft?->token ?? '' }}" data-short-payment-draft-update-url="{{ $composerShortPaymentDraft ? route('rfp.short-payment-draft.update', $composerShortPaymentDraft->token) : '' }}" @endif data-brand="{{ $composerBrand }}" data-area="{{ $composerArea }}" data-compose-type="{{ $composerMode }}" data-default-convenience-fee="{{ $defaultConvenienceFee }}" data-default-service-fee="{{ $defaultServiceFee }}" data-third-party-payees="{{ json_encode($composerThirdPartyPayees) }}" data-payees-by-department="{{ json_encode($composerPayeesByDepartment) }}" data-user-id="{{ auth()->id() }}" data-composer-resume="{{ request('composer_resume', '') }}">
    @csrf
    <input type="hidden" name="request_type" value="{{ $composerType }}">
    <input type="hidden" name="request_series_code_manual" value="{{ $composerSeriesManual ? '1' : '0' }}" data-series-manual-flag>
    @if(!$composerIsRegistration)<input type="hidden" name="short_payment_draft_token" value="{{ old('short_payment_draft_token', $composerShortPaymentDraft?->token ?? '') }}" data-short-payment-draft-input>@endif
    <input type="hidden" name="brand" value="{{ $composerBrand }}">
    <input type="hidden" name="branch" value="{{ $composerBranch }}">
    <input type="hidden" name="from_region" value="{{ $composerArea }}">
    <input type="hidden" name="payment_mode" value="Check">
    @if($composerIsRegistration)<input type="hidden" name="registration_plate_request_composer" value="1">@endif
    @foreach($composerRecords as $composerUnit)<input type="hidden" name="record_ids[]" value="{{ $composerUnit->id }}">@endforeach
    @if($requestComposer['source_rfp'] ?? null)<input type="hidden" name="source_rfp_id" value="{{ $requestComposer['source_rfp']->id }}">@endif
    <div class="unified-table-heading unified-composer-review-heading">
        <div>
            <h2>{{ $composerIsRegistration ? 'RFP Registration' : 'RFP Short Payment' }}</h2>
        </div>
        <div class="unified-table-tools unified-composer-review-tools"></div>
    </div>
    @if($errors->any())
        <div class="unified-composer-errors" role="alert">
            <strong>Please check the request details.</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    @if(!empty($requestComposer['model_errors']))
        <div class="unified-composer-errors" role="alert" data-composer-model-errors>
            <strong>Configure the vehicle models in Fees before requesting registration.</strong>
            <ul>@foreach(($requestComposer['model_error_by_record'] ?? $requestComposer['model_errors']) as $errorRecordId => $modelError)<li @if(!empty($requestComposer['model_error_by_record'])) data-record-id="{{ $errorRecordId }}" @endif>{{ $modelError }}</li>@endforeach</ul>
        </div>
    @endif
    <div hidden aria-hidden="true">
        @foreach($composerRecords as $composerUnit)
            @php
                $composerRegistrationBreakdown = $composerRegistrationBreakdowns->get($composerUnit->id, []);
                $composerThirdPartyBreakdown = $composerIsRegistration ? \App\Services\RfpRates::validatedRegistrationBreakdownFor($composerUnit, $composerType, 'Rehistro PH') : [];
                $composerUnitFeeConfigured = ! $composerIsRegistration || ($composerRegistrationBreakdown['configured'] ?? true);
                $composerUnitModelError = $composerIsRegistration && ! $composerUnitFeeConfigured
                    ? ($requestComposer['model_error_by_record'][$composerUnit->id] ?? app(\App\Services\RegistrationFeeValidation::class)->messageForRecord($composerUnit) ?? '')
                    : '';
            @endphp
            <span data-composer-unit-row data-record-id="{{ $composerUnit->id }}" data-branch="{{ $composerUnit->branch }}" data-cs-no="{{ $composerUnit->cs_no }}" data-model="{{ $composerUnit->model }}" data-customer="{{ $composerUnit->customer }}" @if($composerIsRegistration) data-model-unconfigured="{{ $composerUnitFeeConfigured ? '0' : '1' }}" data-model-error="{{ $composerUnitModelError }}" data-lto-amount="{{ ($composerThirdPartyBreakdown['lto_fee'] ?? 0) + ($composerThirdPartyBreakdown['pnp_fee'] ?? 0) }}" data-service-amount="{{ $composerThirdPartyBreakdown['service_fee'] ?? 0 }}" data-registration-amount="{{ $composerRegistrationBreakdown['total'] ?? 0 }}" data-liaison-convenience-fee="{{ $composerRegistrationBreakdown['convenience_fee'] ?? 0 }}" @endif></span>
        @endforeach
    </div>
    <div class="table-responsive">
        <table class="gls-table unified-request-table lto-style-table" id="composerRequestTable" data-table-key="lto-composer-request" data-table-fill-width="true" data-table-row-height="auto" data-table-label="Request details" data-resizable-columns>
            <thead><tr>
                <th scope="col" data-column-key="branch" data-default-width="160" data-min-width="130"><label for="composerBranch">Branch / Brand</label></th>
                <th scope="col" data-column-key="area" data-default-width="110" data-min-width="90"><label for="composerArea">Area</label></th>
                <th scope="col" data-column-key="requested-date" data-default-width="160" data-min-width="140"><label for="composerRequestedDate">Request date <span aria-hidden="true">*</span></label></th>
                <th scope="col" data-column-key="series-code" data-default-width="210" data-min-width="180"><label for="composerSeriesCode">Request Series Code <span aria-hidden="true">*</span></label></th>
                <th scope="col" data-column-key="to-department" data-default-width="180" data-min-width="140"><label for="composerToDepartment">To <span aria-hidden="true">*</span></label></th>
                <th scope="col" data-column-key="from-department" data-default-width="190" data-min-width="150"><label for="composerFromDepartment">From <span aria-hidden="true">*</span></label></th>
                <th scope="col" data-column-key="payee" data-default-width="260" data-min-width="200"><label for="composerPayee">Payee <span aria-hidden="true">*</span></label></th>
            </tr></thead>
            <tbody><tr data-table-row-key="request" data-row-kind="request-entry">
                <td class="unified-composer-branch-cell" data-lto-column-key="branch"><input type="text" id="composerBranch" class="form-control unified-composer-fixed" value="{{ $composerBranch }}" readonly></td>
                <td data-lto-column-key="area"><input type="text" id="composerArea" class="form-control unified-composer-fixed" value="{{ $composerArea }}" readonly></td>
                <td data-lto-column-key="requested-date"><input type="date" name="requested_date" id="composerRequestedDate" class="form-control" value="{{ old('requested_date', $composerValues['requested_date'] ?? '') }}" min="2000-01-01" max="2099-12-31" required data-composer-shared-field></td>
                <td class="unified-composer-series-cell" data-lto-column-key="series-code">
                    <input type="text" name="request_series_code" id="composerSeriesCode" class="form-control unified-composer-series" value="{{ strtoupper((string) $composerSeries) }}" maxlength="120" required pattern=".+ [A-Za-z]+ (0[1-9]|1[0-2]) [0-9]{3,} [0-9]{2}" title="Use the brand, area, month, sequence and year format, for example {{ strtoupper($requestComposer['suggested_series_code']) }}" data-suggested-series="{{ strtoupper($requestComposer['suggested_series_code']) }}" data-composer-shared-field>
                    <button type="button" class="unified-composer-suggestion" data-use-suggested-series hidden>Use suggested code</button>
                </td>
                <td data-lto-column-key="to-department"><input type="text" name="to_department" id="composerToDepartment" class="form-control" value="{{ old('to_department', $composerValues['to_department'] ?? 'Finance Department') }}" maxlength="120" required data-composer-shared-field></td>
                <td class="unified-composer-department-cell" data-lto-column-key="from-department"><input type="text" name="from_department" id="composerFromDepartment" class="form-control unified-composer-fixed" value="{{ $composerFrom }}" readonly required data-composer-shared-field></td>
                <td class="unified-composer-payee-cell" data-lto-column-key="payee">
                    <select name="check_pay_to" id="composerPayee" class="form-control" required data-composer-shared-field><option value="" @selected($composerPayee === '')>Choose payee</option>@foreach($composerProcessors as $processor)<option value="{{ $processor }}" @selected(strcasecmp((string) $composerPayee, (string) $processor) === 0)>{{ $processor }}</option>@endforeach</select>
                    <div class="unified-composer-other-payee" data-other-payee @if($composerPayee !== 'Others') hidden @endif>
                        <label for="composerOtherPayee">Specify Liason Officer <span aria-hidden="true">*</span></label>
                        <input type="text" name="liaison_officer_other" id="composerOtherPayee" class="form-control" value="{{ $composerOtherPayee }}" maxlength="100" @required($composerPayee === 'Others') @disabled($composerPayee !== 'Others') data-composer-shared-field>
                    </div>
                    <div class="unified-composer-convenience-fee" data-composer-convenience-fee @if(!$composerHasConvenienceFee) hidden @endif>
                        <label for="composerConvenienceFee">{{ $composerIsRegistration ? 'Convenience Fee (₱ per vehicle, set for all)' : 'Convenience Fee' }} <span data-composer-convenience-required aria-hidden="true" @if(!$composerIsThirdParty) hidden @endif>*</span></label>
                        <input type="text" name="convenience_fee" id="composerConvenienceFee" class="form-control" value="{{ is_scalar($composerConvenienceFee) ? $composerConvenienceFee : '' }}" inputmode="decimal" maxlength="11" placeholder="0.00" @required($composerIsThirdParty) @disabled(!$composerHasConvenienceFee) @if($composerHasLiaisonFee) aria-describedby="composerConvenienceFeeHint" @endif data-follows-liaison-preset="{{ $composerFollowsLiaisonPreset ? 'true' : 'false' }}" data-composer-shared-field>
                        <small id="composerConvenienceFeeHint" class="unified-composer-hint" @if(!$composerHasLiaisonFee) hidden @endif>Leave blank to use each vehicle’s preset.</small>
                    </div>
                    @if($composerIsRegistration)
                    @include('lto._third-party-fee-fields')
                    @endif
                </td>
            </tr></tbody>
        </table>
    </div>
    @unless($composerIsRegistration)
    <div class="rfp-section unified-composer-short-payments-section" id="shortPaymentSection" style="border-top:1px solid var(--line);padding:16px 20px;">
        <div class="rfp-section-body" style="padding:0 0 12px 0;">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
                <div>
                    <h2 class="rfp-section-title" style="margin:0 0 4px 0;font-size:14px;font-weight:700;color:#1e293b;">Short Payment Items &amp; Particulars</h2>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" id="addShortPaymentBtn">
                    + Other Request Type
                </button>
            </div>
        </div>
        <div id="shortPaymentItemsList">
            @foreach($composerShortPayments->values() as $cardIdx => $cardValues)
                @php
                    $cardValues = is_array($cardValues) ? $cardValues : [];
                    $selectedUnitId = (string) ($cardValues['lto_record_id'] ?? ($composerRecords->count() === 1 ? $composerRecords->first()->id : ''));
                    $selectedShortType = (string) ($cardValues['item_name'] ?? '');
                    $plateNumber = (string) ($cardValues['plate_number'] ?? '');
                    $particular = (string) ($cardValues['item_description'] ?? '');
                    $amount = (string) ($cardValues['amount'] ?? '');
                    $isRegularPlate = $selectedShortType === 'Regular Plate Request';
                    $isSpecialPlate = $selectedShortType === 'Special Plate Request';
                    $isPlateType = $isRegularPlate || $isSpecialPlate;
                    $isFreeTextType = in_array($selectedShortType, ['Balance Plate', 'Penalty', 'MVUC Fees', 'Penalty Fees', 'Fees & Penalties'], true);
                @endphp
                <div class="sp-item-card" data-card-index="{{ $cardIdx }}" data-composer-short-payment data-record-id="{{ $selectedUnitId }}">
                    <div class="sp-field">
                        <label for="spUnit_{{ $cardIdx }}">Vehicle</label>
                        <select id="spUnit_{{ $cardIdx }}" name="short_payments[{{ $cardIdx }}][lto_record_id]" class="form-control sp-unit-select" required data-composer-fee-unit data-composer-shared-field @if($composerRecords->count() === 1) style="pointer-events:none;background:#f8fafc;" tabindex="-1" @endif>
                            @if($composerRecords->count() > 1)
                                <option value="">Select vehicle...</option>
                            @endif
                            @foreach($composerRecords as $unit)
                                <option value="{{ $unit->id }}" @selected($selectedUnitId === (string) $unit->id)>{{ $unit->cs_no }} · {{ $unit->customer ?: $unit->model }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="sp-field">
                        <label for="spType_{{ $cardIdx }}">Other Request Type <span style="color:#ef4444">*</span></label>
                        <select id="spType_{{ $cardIdx }}" name="short_payments[{{ $cardIdx }}][item_name]" class="form-control sp-item-name-select" required data-composer-short-type data-composer-shared-field>
                            <option value="">Select request type...</option>
                            <option value="Regular Plate Request" @selected($selectedShortType === 'Regular Plate Request')>Plate Ending</option>
                            <option value="Special Plate Request" @selected($selectedShortType === 'Special Plate Request')>Special Plate</option>
                            <option value="Balance Plate" @selected($selectedShortType === 'Balance Plate')>Balance Plate</option>
                            <option value="Penalty" @selected($selectedShortType === 'Penalty')>Penalty</option>
                        </select>
                    </div>
                    <div class="sp-field sp-specific-short-text-group">
                        <label for="{{ $isPlateType ? 'spPlate_'.$cardIdx : 'spDescription_'.$cardIdx }}">Details</label>
                        <div data-composer-plate-field @if(!$isPlateType) hidden @endif>
                            <input id="spPlate_{{ $cardIdx }}" type="text" name="short_payments[{{ $cardIdx }}][plate_number]" class="form-control sp-plate-number-input" maxlength="{{ $isRegularPlate ? 1 : 255 }}" inputmode="{{ $isRegularPlate ? 'numeric' : 'text' }}" @if($isRegularPlate) pattern="[0-9]" @endif placeholder="{{ $isRegularPlate ? '0–9' : 'Enter special plate details' }}" value="{{ $plateNumber }}" aria-label="Details" @disabled(!$isPlateType) data-composer-plate-number data-composer-shared-field>
                        </div>
                        <div data-composer-specific-text-field @if(!$isFreeTextType) hidden @endif>
                            <input id="spDescription_{{ $cardIdx }}" type="text" name="short_payments[{{ $cardIdx }}][item_description]" class="form-control sp-desc-input" maxlength="255" placeholder="{{ $selectedShortType === 'Penalty' ? 'Enter penalty details' : 'Enter balance plate details' }}" value="{{ $particular }}" aria-label="Details" @disabled(!$isFreeTextType) data-composer-short-desc data-composer-specific-text data-composer-shared-field>
                        </div>
                    </div>
                    <div class="sp-field">
                        <label for="spAmount_{{ $cardIdx }}">Amount (₱) <span style="color:#ef4444">*</span></label>
                        <input id="spAmount_{{ $cardIdx }}" type="text" inputmode="decimal" name="short_payments[{{ $cardIdx }}][amount]" class="form-control sp-amount-input" placeholder="0.00" pattern="[0-9]+([.][0-9]{1,2})?" value="{{ $amount }}" required data-composer-short-amount data-composer-shared-field>
                    </div>
                    <div class="sp-field" style="display:flex;align-items:flex-end">
                        <button type="button" class="sp-remove-btn" title="Remove short payment item">&times;</button>
                    </div>
                </div>
            @endforeach
        </div>
        <div style="display:flex;justify-content:flex-end;align-items:center;gap:12px;margin-top:16px;padding-top:12px;border-top:1px solid #e2e8f0;">
            <span style="font-size:12px;font-weight:600;color:#475569;">Request Total:</span>
            <strong data-composer-short-total aria-live="polite" style="font-size:15px;color:#0f172a;">₱0.00</strong>
        </div>
        <script type="application/json" data-composer-initial-short-payments>{{ Js::from($composerShortPayments->values()) }}</script>
    </div>
    @endunless
    @if($composerIsRegistration)
    <section class="unified-composer-additional-fees" data-composer-inline-fees aria-label="Additional plate requests">
        <div class="unified-table-heading">
            <div class="unified-table-tools">
            <span data-composer-fee-limit-info tabindex="0" title="Per vehicle: up to one plate request (Plate Ending or Special Plate), plus one Balance Plate and one Penalty." aria-label="Request limit information: per vehicle, up to one plate request (Plate Ending or Special Plate), plus one Balance Plate and one Penalty."><button type="button" class="btn btn-secondary btn-sm" data-add-composer-fee>+ Other Request Type</button></span>
            </div>
        </div>
        <div class="table-responsive unified-composer-fee-scroll" data-table-compact="true" role="region" aria-label="Plate requests and additional fees" tabindex="0" @if($composerShortPayments->isEmpty()) hidden @endif>
            <table class="gls-table unified-composer-short-table lto-style-table" data-table-key="lto-composer-plate-requests" data-table-fill-width="true" data-table-label="Plate requests" data-table-row-height="auto" data-resizable-columns>
                <thead data-composer-fee-head @if($composerShortPayments->isEmpty()) hidden @endif>
                    <tr>
                        <th scope="col" data-column-key="vehicle-customer" data-default-width="320" data-min-width="260">Vehicle / Customer</th>
                        <th scope="col" data-column-key="plate-request-type" data-default-width="240" data-min-width="200">Other Request Type <span aria-hidden="true">*</span></th>
                        <th scope="col" data-column-key="plate-details" data-default-width="320" data-min-width="280">Details</th>
                        <th scope="col" data-column-key="amount" data-default-width="180" data-min-width="160">Amount <span aria-hidden="true">*</span></th>
                        <th scope="col" data-column-key="actions" data-default-width="140" data-min-width="120">Actions</th>
                    </tr>
                </thead>
                <tbody data-composer-fee-list>
                    @foreach($composerShortPayments->values() as $feeIndex => $feeValues)
                        @include('lto._additional-fee-row')
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="unified-composer-fee-totals">
            <div class="unified-composer-total-cell"><span>Registration Fees</span><strong data-composer-registration-total aria-live="polite">₱0.00</strong></div>
            <div class="unified-composer-total-cell" data-composer-additional-total-cell @if($composerShortPayments->isEmpty()) hidden @endif><span>Other Request Types</span><strong data-composer-additional-total aria-live="polite">₱0.00</strong></div>
            <div class="unified-composer-total-cell"><span>Registration Request Total</span><strong data-composer-short-total aria-live="polite">₱0.00</strong></div>
        </div>
        <template data-composer-fee-template>@include('lto._additional-fee-row', ['feeIndex' => '__INDEX__', 'feeValues' => []])</template>
    </section>
    @endif
    <div class="unified-composer-footer">
        <p id="composerSelectionStatus" data-composer-selection-status aria-live="polite"></p>
        <div>@if($composerIsRegistration)<a href="{{ route('lto.index') }}" class="btn btn-secondary" data-cancel-request-composer>Cancel</a>@endif<button type="submit" class="btn btn-primary" data-preview-request aria-describedby="composerSelectionStatus" disabled>Preview request</button></div>
    </div>
</form>
