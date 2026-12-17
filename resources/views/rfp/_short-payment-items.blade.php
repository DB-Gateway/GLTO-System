@php
    $shortConvenienceFee = (float) ($rfp->convenience_fee ?? 0);
    $hasShortConvenienceFee = !($additionalFeesOnly ?? false) && (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' || $shortConvenienceFee > 0);
    $withoutPlateNumber = !($additionalFeesOnly ?? false)
        && $rfp->request_type === 'LTO Fees - Short Payment'
        && !$rfp->items->contains(fn ($item) => filled($item->plate_number));
    $shortTotalColspan = $withoutPlateNumber ? 5 : 6;
@endphp
<table class="rfp-vehicle-schedule-table vehicle-table" style="width:100%;border-collapse:collapse;">
    @include('rfp._short-payment-head', ['withoutPlateNumber' => $withoutPlateNumber])
    <tbody>
        @foreach(($shortItems ?? $rfp->items)->filter(fn ($item) => (float) ($item->amount ?? 0) > 0)->values() as $index => $item)
            @php
                $shortUnit = !empty($item->unit_snapshot) ? (object) $item->unit_snapshot : $item->record;
                $shortType = $item->short_type ?: 'Short payment';
                $shortSpecificText = in_array($shortType, ['MVUC Fees', 'Penalty Fees', 'Balance Plate', 'Penalty'], true)
                    ? (trim((string) $item->item_description) !== '' && trim((string) $item->item_description) !== $shortType ? $item->item_description : '—')
                    : ($shortType === 'Fees & Penalties' && trim((string) $item->item_description) !== $shortType
                        ? $item->item_description
                        : '—');
            @endphp
            <tr>
                <td style="padding:4px 5px;border:1px solid #666;">{{ ($shortItemsOffset ?? 0) + $index + 1 }}</td>
                <td style="padding:4px 5px;border:1px solid #666;">{{ $shortUnit->cs_no ?? '—' }}</td>
                <td style="padding:4px 5px;border:1px solid #666;">{{ $shortUnit->customer ?? '—' }}</td>
                <td style="padding:4px 5px;border:1px solid #666;">{{ $shortType }}</td>
                @unless($withoutPlateNumber)
                    <td style="padding:4px 5px;border:1px solid #666;">{{ $item->plate_number ?: '—' }}</td>
                @endunless
                <td style="padding:4px 5px;border:1px solid #666;">{{ $shortSpecificText ?: '—' }}</td>
                <td style="padding:4px 5px;border:1px solid #666;text-align:right;white-space:nowrap;">{{ number_format((float) $item->amount, 2) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        @if($hasShortConvenienceFee)
            <tr>
                <td colspan="{{ $shortTotalColspan }}" style="padding:5px;text-align:right;">Subtotal</td>
                <td style="padding:5px;text-align:right;white-space:nowrap;">{{ number_format((float) $rfp->items->sum('amount'), 2) }}</td>
            </tr>
            <tr>
                <td colspan="{{ $shortTotalColspan }}" style="padding:5px;text-align:right;">Convenience Fee</td>
                <td style="padding:5px;text-align:right;white-space:nowrap;">{{ number_format($shortConvenienceFee, 2) }}</td>
            </tr>
        @endif
        <tr style="font-weight:bold;">
            <td colspan="{{ $shortTotalColspan }}" style="padding:5px;text-align:right;">{{ ($additionalFeesOnly ?? false) ? 'Additional Fees Total (included in registration)' : 'Request Total' }}</td>
            <td style="padding:5px;text-align:right;white-space:nowrap;">{{ number_format((float) (($additionalFeesOnly ?? false) ? $additionalFeesTotal : $rfp->total_amount), 2) }}</td>
        </tr>
    </tfoot>
</table>
