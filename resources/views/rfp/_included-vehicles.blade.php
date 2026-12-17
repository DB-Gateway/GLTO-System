@php
    $includedIsRegistration = $rfp->request_type === 'LTO Registration Fees';
    $includedFeeTotals = $includedIsRegistration ? $rfp->registrationFeeTotals() : [];
    if ($includedIsRegistration) {
        if ($isRehistro) {
            $includedFeeLabels = ['lto_fee' => 'LTO', 'service_fee' => 'Service Fee', 'convenience_fee' => 'Convenience Fee'];
        } else {
            $includedFeeLabels = ['lto_fee' => 'LTO', 'pnp_fee' => 'PNP', 'misc_fee' => 'MISC', 'pnp_sop' => 'PNP(SOP)', 'lto_sop' => 'LTO(SOP)', 'convenience_fee' => 'Convenience Fee'];
            if ((float) ($includedFeeTotals['service_fee'] ?? 0) > 0) {
                $includedFeeLabels['service_fee'] = 'Service Fee';
            }
        }
        if ($hasRequestConvenienceFee && (float) ($includedFeeTotals['convenience_fee'] ?? 0) === 0.0) {
            unset($includedFeeLabels['convenience_fee']);
        }
    } else {
        $includedFeeLabels = [];
    }
    $includedAdditionalFees = $includedIsRegistration ? $rfp->registrationAdditionalFeeItems() : collect();
    $includedHasAdditionalFees = $includedAdditionalFees->isNotEmpty();
    $includedColumnCount = 6 + count($includedFeeLabels) + ($includedHasAdditionalFees ? 1 : 0);
    $includedGroups = $vehicleItems->groupBy(function ($item) {
        if ($item->lto_record_id !== null) return 'record:'.$item->lto_record_id;
        $snapshot = $item->unit_snapshot ?? [];
        if (!filled($snapshot['cs_no'] ?? null) && !filled($snapshot['chassis_no'] ?? null)) return 'item:'.$item->id;
        $identity = [];
        foreach (['cs_no', 'brand', 'branch', 'model', ...array_keys(\App\Services\RegistrationDocumentVerification::FIELDS)] as $field) {
            $identity[$field] = trim((string) ($snapshot[$field] ?? ''));
        }
        return 'snapshot:'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    });
    if (!$includedIsRegistration) {
        $includedGroups = $includedGroups->filter(fn ($group) => (float) $group->sum('amount') > 0);
    }
@endphp
@php
    $includedTablePrefs = is_array(auth()->user()->table_preferences['rfp-included-vehicles'] ?? null)
        ? auth()->user()->table_preferences['rfp-included-vehicles']
        : [];
    $savedIncludedTableWidth = is_numeric($includedTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $includedTablePrefs['table_width'])) : null;
    $savedIncludedTableHeight = is_numeric($includedTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $includedTablePrefs['table_height'])) : null;
@endphp
<section class="rfp-section rfp-vehicle-details {{ $savedIncludedTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" data-rfp-included-vehicles @if($savedIncludedTableWidth !== null) style="--lto-table-width: {{ $savedIncludedTableWidth }}px;" @endif>
    <div class="rfp-section-body lto-table-heading">
        <div>
            <h2 class="rfp-section-title" style="margin-bottom:4px">Included vehicles</h2>
        </div>
    </div>
    <div class="table-responsive {{ $savedIncludedTableHeight !== null ? 'is-table-height-resized' : '' }}" data-table-compact="true" @if($savedIncludedTableHeight !== null) style="--lto-table-height: {{ $savedIncludedTableHeight }}px;" @endif>
        <table class="gls-table lto-style-table" data-table-key="rfp-included-vehicles" data-table-label="Included vehicles" data-table-fill-width="true" data-table-row-height="auto" data-resizable-columns data-resizable-table>
            <thead><tr>
                <th scope="col">CS number</th><th scope="col">Customer</th><th scope="col">Vehicle / Branch</th><th scope="col">Chassis / Engine</th><th scope="col">Plate / Ending</th>
                @foreach($includedFeeLabels as $label)<th scope="col" style="text-align:right">{{ $label }}</th>@endforeach
                @if($includedHasAdditionalFees)<th scope="col" style="text-align:right">Additional Fees</th>@endif
                <th scope="col" style="text-align:right">Requested amount</th>
            </tr></thead>
            <tbody>
                @foreach($includedGroups as $vehicleGroup)
                    @php
                        $item = $vehicleGroup->first();
                        $unit = !empty($item->unit_snapshot) ? (object) $item->unit_snapshot : $item->record;
                        $unitBrand = $unit->brand ?? $item->record?->brand ?? $rfp->brand;
                        $unitColor = $unit->color ?? $item->record?->color;
                        $includedAcceptedFields = ! $item->record || (string) $unitColor === (string) $item->record->color
                            ? $vehicleGroup->flatMap(fn ($line) => $acceptedMismatchFieldsByItem[$line->id] ?? [])->unique()->values()->all() : [];
                        $includedColorMismatchDetails = ! $item->record || (string) $unitColor === (string) $item->record->color
                            ? $vehicleGroup->flatMap(fn ($line) => $acceptedMismatchDetailsByItem[$line->id]['color'] ?? [])->values()->all() : [];
                        $includedColorIgnoreUrl = $item->record && auth()->user()?->can('edit-vehicle-records')
                            ? route('lto.accepted-mismatch.ignore', $item->record)
                            : null;
                    @endphp
                    @php($includedCsNo = filled($unit->cs_no ?? null) ? mb_strtoupper((string) $unit->cs_no, 'UTF-8') : '—')
                    <tr data-table-row-key="{{ $item->id }}" @if($item->record) data-row-href="{{ route('lto.show', $item->record) }}" tabindex="0" aria-label="View vehicle {{ $includedCsNo }}" @endif>
                        <td><span class="unified-cs-no">{{ $includedCsNo }}</span></td>
                        <td>{{ $unit->customer ?? '—' }}</td>
                        <td>
                            {{ collect([$unitBrand, $unit->model ?? null])->filter()->implode(' ') ?: '—' }}
                            <div class="rfp-hint">
                                @if(filled($unitColor))
                                    {{ $unitColor }}<x-accepted-document-mismatch field="color" :accepted-fields="$includedAcceptedFields" :mismatch-details="$includedColorMismatchDetails" :ignore-url="$includedColorIgnoreUrl" />
                                @endif
                                @if(filled($unitColor) && filled($unit->branch ?? null)) · @endif
                                {{ $unit->branch ?? '' }}
                            </div>
                        </td>
                        <td><span style="font-family:monospace">{{ $unit->chassis_no ?? '—' }}</span><div class="rfp-hint">{{ $unit->engine_no ?? '—' }}</div></td>
                        <td>{{ $vehicleGroup->map(fn ($line) => $displayRfpPlate($line))->unique()->implode(' · ') }}</td>
                        @foreach($includedFeeLabels as $field => $label)
                            @php($vehicleFeeAmount = $vehicleGroup->sum(fn ($line) => (int) round((float) ($line->registrationCharges()[$field] ?? 0) * 100)) / 100)
                            <td data-saved-vehicle-fee="{{ $field }}" style="text-align:right">₱{{ number_format($vehicleFeeAmount, 2) }}</td>
                        @endforeach
                        @if($includedHasAdditionalFees)
                            <td style="text-align:right">₱{{ number_format($vehicleGroup->sum(fn ($line) => collect($line->unit_snapshot['additional_fees'] ?? [])->sum('amount')), 2) }}</td>
                        @endif
                        <td style="text-align:right">₱{{ number_format($vehicleGroup->sum('amount'), 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                @if($includedIsRegistration)
                    <tr>
                        <th scope="row" colspan="5">Base Registration Fees</th>
                        @foreach($includedFeeLabels as $field => $label)
                            <td data-saved-fee="{{ $field }}" style="text-align:right"><b>₱{{ number_format((float) ($includedFeeTotals[$field] ?? 0), 2) }}</b></td>
                        @endforeach
                        @if($includedHasAdditionalFees)<td style="text-align:right">—</td>@endif
                        <td data-saved-fee="total" style="text-align:right"><b>₱{{ number_format(\App\Services\RfpRates::feeTotal($includedFeeTotals), 2) }}</b></td>
                    </tr>
                    @foreach($includedAdditionalFees->groupBy('short_type') as $feeType => $feeItems)
                        <tr><th scope="row" colspan="{{ $includedColumnCount - 1 }}">{{ $feeType }}</th><td data-saved-additional-fee="{{ $feeType }}" style="text-align:right"><b>₱{{ number_format((float) $feeItems->sum('amount'), 2) }}</b></td></tr>
                    @endforeach
                @endif
                @if($hasRequestConvenienceFee || !$includedIsRegistration)
                    <tr><th scope="row" colspan="{{ $includedColumnCount - 1 }}">Subtotal</th><td style="text-align:right">₱{{ number_format((float) $rfp->items->sum('amount'), 2) }}</td></tr>
                @endif
                @if($hasRequestConvenienceFee)
                    <tr data-saved-request-convenience-fee><th scope="row" colspan="{{ $includedColumnCount - 1 }}">Convenience Fee / request</th><td style="text-align:right">₱{{ number_format($requestConvenienceFee, 2) }}</td></tr>
                @endif
                <tr><th scope="row" colspan="{{ $includedColumnCount - 1 }}">Request Total</th><td data-saved-request-total style="text-align:right;font-weight:700"><b>₱{{ number_format((float) $rfp->total_amount, 2) }}</b></td></tr>
            </tfoot>
        </table>
    </div>
</section>
