@php
    $rfp = $rfp->withoutCarriedRegistrationFees();
    $summaryIsRegistration = $rfp->request_type === 'LTO Registration Fees';
    $summaryConvenienceFee = (float) ($rfp->convenience_fee ?? 0);
    $summaryHasRequestConvenience = $summaryIsRegistration
        ? (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' && $summaryConvenienceFee > 0)
        : (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' || $summaryConvenienceFee > 0);
    $summaryProcessingChannel = $rfp->rate_snapshot['processing_channel']
        ?? (\App\Services\RfpRates::isThirdPartyPayee($rfp->check_pay_to, (string) $rfp->from_region, $rfp->brand)
            || str_contains(strtoupper($rfp->liaison_officer ?? ''), 'REHISTRO')
            ? 'Rehistro PH'
            : 'Gateway Liason');
    $summaryIsRehistro = $summaryProcessingChannel === 'Rehistro PH';
    $summaryFeeAmounts = $summaryIsRegistration ? $rfp->registrationFeeTotals() : [];
    if ($summaryIsRegistration) {
        if ($summaryIsRehistro) {
            $summaryFeeLabels = ['lto_fee' => 'LTO', 'service_fee' => 'Service Fee', 'convenience_fee' => 'Convenience Fee'];
        } else {
            $summaryFeeLabels = ['lto_fee' => 'LTO', 'pnp_fee' => 'PNP', 'misc_fee' => 'MISC', 'pnp_sop' => 'PNP(SOP)', 'lto_sop' => 'LTO(SOP)', 'convenience_fee' => 'Convenience Fee'];
            if ((float) ($summaryFeeAmounts['service_fee'] ?? 0) > 0) {
                $summaryFeeLabels['service_fee'] = 'Service Fee';
            }
        }
        if ($summaryHasRequestConvenience && (float) ($summaryFeeAmounts['convenience_fee'] ?? 0) === 0.0) {
            unset($summaryFeeLabels['convenience_fee']);
        }
    } else {
        $summaryFeeLabels = [];
    }
    $summaryAdditionalFees = $summaryIsRegistration ? $rfp->registrationAdditionalFeeItems() : collect();
@endphp
<section class="rfp-section rfp-vehicle-details" data-rfp-fee-summary>
    <div class="rfp-section-body">
        <h2 class="rfp-section-title" style="margin-bottom:4px">{{ $feeSummaryTitle ?? 'Vehicle fees saved with this request' }}</h2>
        <p class="rfp-hint">{{ $rfp->request_series_code ?: $rfp->rfp_number }} &middot; Amounts cover the entire request.</p>
    </div>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Saved vehicle fees">
        <table class="gls-table lto-style-table rfp-fee-summary-table">
            <thead>
                <tr>
                    @if($summaryIsRegistration)
                        @foreach($summaryFeeLabels as $label)
                            <th scope="col">{{ $label }}</th>
                        @endforeach
                        <th scope="col">Base Registration Fees</th>
                        @foreach($summaryAdditionalFees->groupBy('short_type') as $feeType => $feeItems)
                            <th scope="col">{{ $feeType }}</th>
                        @endforeach
                    @endif
                    @if($summaryHasRequestConvenience || !$summaryIsRegistration)
                        <th scope="col">Subtotal</th>
                    @endif
                    @if($summaryHasRequestConvenience)
                        <th scope="col">Convenience Fee / request</th>
                    @endif
                    <th scope="col" class="rfp-fee-summary-total-heading">Request Total</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    @if($summaryIsRegistration)
                        @foreach($summaryFeeLabels as $field => $label)
                            <td data-saved-fee="{{ $field }}"><b>₱{{ number_format((float) ($summaryFeeAmounts[$field] ?? 0), 2) }}</b></td>
                        @endforeach
                        <td data-saved-fee="total"><b>₱{{ number_format(\App\Services\RfpRates::feeTotal($summaryFeeAmounts), 2) }}</b></td>
                        @foreach($summaryAdditionalFees->groupBy('short_type') as $feeType => $feeItems)
                            <td data-saved-additional-fee="{{ $feeType }}"><b>₱{{ number_format((float) $feeItems->sum('amount'), 2) }}</b></td>
                        @endforeach
                    @endif
                    @if($summaryHasRequestConvenience || !$summaryIsRegistration)
                        <td>₱{{ number_format((float) $rfp->items->sum('amount'), 2) }}</td>
                    @endif
                    @if($summaryHasRequestConvenience)
                        <td data-saved-request-convenience-fee>₱{{ number_format($summaryConvenienceFee, 2) }}</td>
                    @endif
                    <td data-saved-request-total><b>₱{{ number_format((float) $rfp->total_amount, 2) }}</b></td>
                </tr>
            </tbody>
        </table>
    </div>
</section>
