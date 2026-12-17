@php
    $displayText = $displayText ?? fn($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
    $selectedIds = array_map('strval', $selectedRecordIds ?? []);
    $processingChannel = $processingChannel ?? (old('processing_channel', request('processing_channel')) === 'Rehistro PH' ? 'Rehistro PH' : 'Gateway Liason');
    $shortPaymentDraft = !$isRegistration && (bool) ($hasUnitDraft ?? false);
    $draftValuedShortPaymentIds = !$isRegistration
        ? collect((array) old('short_payments', $requestDraft['short_payments'] ?? []))
            ->filter(fn ($row) => is_array($row) && is_numeric($row['amount'] ?? null) && (float) $row['amount'] > 0)
            ->pluck('lto_record_id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all()
        : [];
    $rowIds = $shortPaymentDraft
        ? ($draftValuedShortPaymentIds !== [] ? $draftValuedShortPaymentIds : array_map('strval', (array) ($requestDraft['record_ids'] ?? $selectedIds)))
        : ($draftValuedShortPaymentIds !== [] ? $draftValuedShortPaymentIds : $selectedIds);
    $rowsToDisplay = (!$isRegistration && (!empty($rowIds) || $shortPaymentDraft))
        ? $availableRecords->filter(fn($u) => in_array((string)$u->id, $rowIds, true))
        : $availableRecords;
@endphp
@forelse($rowsToDisplay as $unit)
    @php
        $baseBreakdown = \App\Services\RfpRates::validatedRegistrationBreakdownFor($unit, $requestType, null, 0.0);
        $liaisonBreakdown = \App\Services\RfpRates::validatedRegistrationBreakdownFor($unit, $requestType, 'Gateway Liason', 0.0);
        $thirdPartyBreakdown = \App\Services\RfpRates::validatedRegistrationBreakdownFor(
            $unit,
            $requestType,
            'Rehistro PH',
            null,
            ($selectedPayee ?? null) ?: null,
            [],
            $isRegistration ? (float) ($requestConvenienceFee ?? 60.00) : null
        );
        $unitProviderPresets = [];
        if ($isRegistration) {
            foreach (($thirdPartyPayees ?? \App\Services\RfpRates::thirdPartyPayees($unit->region, $unit->brand)) as $tpProvider) {
                $unitProviderPresets[\App\Services\ThirdPartyFeeSchedule::key($tpProvider)] = \App\Services\ThirdPartyFeeSchedule::forVehicle($unit, $tpProvider);
            }
        }
        $unitFeeConfigured = ! $isRegistration || ($baseBreakdown['configured'] ?? true);
        $unitFeeError = $isRegistration && ! $unitFeeConfigured
            ? ($unit->rfp_fee_error ?? app(\App\Services\RegistrationFeeValidation::class)->messageForRecord($unit))
            : null;
        $unitBreakdown = $processingChannel === 'Rehistro PH' ? $thirdPartyBreakdown : $liaisonBreakdown;
        if ($processingChannel === 'Gateway Liason' && isset($liaisonConvenienceFee) && $unitFeeConfigured) {
            $unitBreakdown['convenience_fee'] = $liaisonConvenienceFee;
            $unitBreakdown['total'] = \App\Services\RfpRates::feeTotal($unitBreakdown);
        }
        $unitLto = $unitBreakdown['lto_fee'];
        $unitPnp = $unitBreakdown['pnp_fee'];
        $unitMisc = $unitBreakdown['misc_fee'];
        $unitPnpSop = $unitBreakdown['pnp_sop'];
        $unitLtoSop = $unitBreakdown['lto_sop'];
        $unitConvenience = $unitBreakdown['convenience_fee'];
        $unitService = $unitBreakdown['service_fee'];
        $unitAmount = $unitBreakdown['total'];
        $unitDescription = ($isRegistration ? 'Registration' : 'Short payment')
            .': '.$displayText($unit->model).' / CS '.$displayText($unit->cs_no)
            .' (LTO '.number_format($unitLto, 2)
            .'; PNP '.number_format($unitPnp, 2)
            .'; MISC '.number_format($unitMisc, 2)
            .'; PNP(SOP) '.number_format($unitPnpSop, 2)
            .'; LTO(SOP) '.number_format($unitLtoSop, 2)
            .'; Convenience '.number_format($unitConvenience, 2)
            .'; Service '.number_format($unitService, 2).')';
    @endphp
    <tr class="{{ $unit->rfp_selectable ? '' : 'rfp-unavailable-row' }}" data-table-row-key="{{ $unit->id }}">
        <td>
            @if(!$isRegistration)
                <input type="checkbox" name="record_ids[]" value="{{ $unit->id }}" class="unit-checkbox" data-id="{{ $unit->id }}" data-branch="{{ $displayText($unit->branch) }}" data-customer="{{ $displayText($unit->customer) }}" data-cs="{{ $displayText($unit->cs_no) }}" data-engine="{{ $displayText($unit->engine_no) }}" data-chassis="{{ $displayText($unit->chassis_no) }}" data-model="{{ $displayText($unit->model) }}" data-plate="{{ $displayText($unit->plate_assignment ?: $unit->plate_ending_request) }}" data-plate-ending="{{ \App\Models\LtoRecord::extractPlateEndingDigit($unit->plate_assignment ?: $unit->plate_ending_request) ?? '' }}" data-lto="{{ $unitLto }}" data-pnp="{{ $unitPnp }}" data-misc="{{ $unitMisc }}" data-pnp-sop="{{ $unitPnpSop }}" data-lto-sop="{{ $unitLtoSop }}" data-liaison-lto="{{ $liaisonBreakdown['lto_fee'] }}" data-third-party-lto="{{ $thirdPartyBreakdown['lto_fee'] }}" data-liaison-convenience="{{ $liaisonBreakdown['convenience_fee'] }}" data-third-party-convenience="{{ $thirdPartyBreakdown['convenience_fee'] }}" data-base-lto="{{ $liaisonBreakdown['lto_fee'] }}" data-base-pnp="{{ $liaisonBreakdown['pnp_fee'] }}" data-base-misc="{{ $liaisonBreakdown['misc_fee'] }}" data-base-pnp-sop="{{ $liaisonBreakdown['pnp_sop'] }}" data-base-lto-sop="{{ $liaisonBreakdown['lto_sop'] }}" data-base-convenience="{{ $liaisonBreakdown['convenience_fee'] }}" data-base-amount="{{ $baseBreakdown['total'] }}" data-convenience="{{ $unitConvenience }}" data-service="{{ $unitService }}" data-amount="{{ $unitAmount }}" data-description="{{ $unitDescription }}" aria-label="Selected vehicle {{ $unit->cs_no }}" checked onclick="return false;" onkeydown="return false;" style="pointer-events:none;cursor:not-allowed;" tabindex="-1" readonly aria-readonly="true">
            @else
                <input type="checkbox" name="record_ids[]" value="{{ $unit->id }}" class="unit-checkbox" data-id="{{ $unit->id }}" data-branch="{{ $displayText($unit->branch) }}" data-customer="{{ $displayText($unit->customer) }}" data-cs="{{ $displayText($unit->cs_no) }}" data-engine="{{ $displayText($unit->engine_no) }}" data-chassis="{{ $displayText($unit->chassis_no) }}" data-model="{{ $displayText($unit->model) }}" data-fee-configured="{{ $unitFeeConfigured ? '1' : '0' }}" data-fee-error="{{ $unitFeeError ?? '' }}" data-plate="{{ $displayText($unit->plate_assignment ?: $unit->plate_ending_request) }}" data-plate-ending="{{ \App\Models\LtoRecord::extractPlateEndingDigit($unit->plate_assignment ?: $unit->plate_ending_request) ?? '' }}" data-lto="{{ $unitLto }}" data-pnp="{{ $unitPnp }}" data-misc="{{ $unitMisc }}" data-pnp-sop="{{ $unitPnpSop }}" data-lto-sop="{{ $unitLtoSop }}" data-liaison-lto="{{ $liaisonBreakdown['lto_fee'] }}" data-third-party-lto="{{ $thirdPartyBreakdown['lto_fee'] }}" data-third-party-service="{{ $thirdPartyBreakdown['service_fee'] }}" data-provider-presets="{{ json_encode($unitProviderPresets) }}" data-liaison-convenience="{{ $liaisonBreakdown['convenience_fee'] }}" data-third-party-convenience="{{ $thirdPartyBreakdown['convenience_fee'] }}" data-base-lto="{{ $liaisonBreakdown['lto_fee'] }}" data-base-pnp="{{ $liaisonBreakdown['pnp_fee'] }}" data-base-misc="{{ $liaisonBreakdown['misc_fee'] }}" data-base-pnp-sop="{{ $liaisonBreakdown['pnp_sop'] }}" data-base-lto-sop="{{ $liaisonBreakdown['lto_sop'] }}" data-base-convenience="{{ $liaisonBreakdown['convenience_fee'] }}" data-base-amount="{{ $baseBreakdown['total'] }}" data-convenience="{{ $unitConvenience }}" data-service="{{ $unitService }}" data-amount="{{ $unitAmount }}" data-description="{{ $unitDescription }}" aria-label="Select vehicle {{ $unit->cs_no }}" @disabled(!$unit->rfp_selectable) @checked($unit->rfp_selectable && in_array((string)$unit->id, $selectedIds, true)) @if(!$unit->rfp_selectable) title="{{ $unit->rfp_unavailable_reason ?? (in_array($unit->rfp_status, ['Closed', 'Completed', 'Registered'], true) ? 'Registered vehicles cannot be requested.' : 'This vehicle is not available for this request type.') }}" @endif>
            @endif
        </td>
        @if($isRegistration)
            <td>{{ $displayText($unit->branch) }}</td>
            <td><strong>{{ $displayText($unit->customer) }}</strong></td>
            <td><strong style="font-family:monospace">{{ $displayText($unit->cs_no) }}</strong></td>
            <td><span style="font-family:monospace;font-size:11px">{{ $displayText($unit->engine_no) ?: '—' }}</span></td>
            <td><span style="font-family:monospace;font-size:11px">{{ $displayText($unit->chassis_no) ?: '—' }}</span></td>
            <td>{{ $displayText($unit->model) }}<small class="rfp-hint" data-unit-plate>{{ ($unit->plate_assignment ?: $unit->plate_ending_request) ? 'Plate / Ending: '.$displayText($unit->plate_assignment ?: $unit->plate_ending_request) : '' }}</small>@if(!$unitFeeConfigured && $unitFeeError)<div class="rfp-hint" role="alert" data-unit-fee-error style="color:#b91c1c;font-weight:600;">{{ $unitFeeError }}</div>@endif</td>
            <td style="text-align:right" data-unit-fee-amount>₱{{ number_format($unitAmount, 2) }}</td>
            <td style="text-align:right"><strong style="color:var(--red)" data-unit-fee-amount data-unit-fee-total>₱{{ number_format($unitAmount, 2) }}</strong></td>
        @else
            <td><strong style="font-family:monospace">{{ $unit->cs_no }}</strong><div class="rfp-hint">{{ $unit->customer }}</div></td>
            <td>{{ $unit->model }}@if($unit->color)<div class="rfp-hint">{{ $unit->color }}</div>@endif</td>
            <td>{{ $unit->branch }}<div class="rfp-hint">{{ $unit->region }}</div></td>
            <td>
                <span>{{ \App\Support\WorkflowStatusLabel::for((string) $unit->rfp_status) }}</span>
                @if(!$unit->rfp_selectable && !empty($unit->rfp_unavailable_reason))
                    <div class="rfp-hint">{{ $unit->rfp_unavailable_reason }}</div>
                @elseif(!$unit->rfp_selectable && $unit->rfp_status === 'FOR REQUEST')
                    <div class="rfp-hint">Already has an active RFP</div>
                @endif
            </td>
            @php
                $hasConfirmedDocs = !empty($unit->has_confirmed_docs) || (method_exists($unit, 'hasConfirmedRegistrationDocuments') && $unit->hasConfirmedRegistrationDocuments());
            @endphp
            <td style="text-align:center;">
                @if($hasConfirmedDocs)
                    <span class="badge" style="background:#dcfce7;color:#166534;border:1px solid #bbf7d0;font-weight:600;padding:3px 8px;border-radius:9999px;font-size:11px;">✓ Confirmed</span>
                @else
                    <span class="badge" style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;font-weight:600;padding:3px 8px;border-radius:9999px;font-size:11px;">Pending (Optional)</span>
                @endif
            </td>
            <td style="text-align:right;" data-unit-fee-amount>₱{{ number_format($unitAmount, 2) }}</td>
        @endif
    </tr>
@empty
    <tr><td colspan="{{ $isRegistration ? 9 : 7 }}" class="rfp-empty"><div class="lto-table-empty-state">No LTO processing vehicles for this area{{ !empty($brand) ? ' and brand' : '' }}. Change the area or brand to find vehicles.</div></td></tr>
@endforelse
