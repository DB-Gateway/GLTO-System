@php
    $items = $rfp->items->values();
    $vehicles = $items->filter(fn ($item) => $item->record !== null || !empty($item->unit_snapshot))->values();
    $requestBranch = $rfp->rate_snapshot['branch'] ?? $vehicles->map(fn ($item) => $item->unit_snapshot['branch'] ?? $item->record?->branch)->filter()->unique()->implode(', ');
    $requestConvenienceFee = (float) ($rfp->convenience_fee ?? 0);
    $hasRequestConvenienceFee = $rfp->request_type === 'LTO Fees - Short Payment'
        ? (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' || $requestConvenienceFee > 0)
        : (($rfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' && $requestConvenienceFee > 0);
    $processingChannel = $rfp->rate_snapshot['processing_channel']
        ?? (\App\Services\RfpRates::isThirdPartyPayee($rfp->check_pay_to, (string) $rfp->from_region, $rfp->brand) || str_contains(strtoupper($rfp->liaison_officer ?? ''), 'REHISTRO') ? 'Rehistro PH' : 'Gateway Liason');
    $isRehistro = $processingChannel === 'Rehistro PH';
    $itemSubtotal = (float) $items->sum('amount');

    $rawWords = strtoupper(trim((string) ($amountWords ?: \App\Services\RfpRates::amountInWords((float) $rfp->total_amount))));
    [$amountLine1, $amountLine2, $amountLine3] = \App\Services\RfpRates::splitAmountInWords($rawWords);

    $accountRows = [];
    if (!empty($rfp->rate_snapshot['account_rows']) && is_array($rfp->rate_snapshot['account_rows'])) {
        foreach ($rfp->rate_snapshot['account_rows'] as $row) {
            if (is_array($row)) {
                $accountRows[] = [
                    'account_no' => $clean($row['account_no'] ?? ''),
                    'description' => $clean($row['description'] ?? ''),
                    'amount' => $row['amount'] ?? '',
                ];
            }
        }
    } elseif ($rfp->request_type === 'LTO Fees - Short Payment' || $vehicles->isEmpty()) {
        foreach ($items as $item) {
            $accountRows[] = [
                'account_no' => $clean($item->account_number ?? ''),
                'description' => $clean($item->item_description ?? ''),
                'amount' => $item->amount !== null ? number_format((float) $item->amount, 2) : '',
            ];
        }
    } else {
        $firstWithAccNo = $items->first(fn ($item) => trim((string) ($item->account_number ?? '')) !== '');
        $accountRows[] = [
            'account_no' => $clean($firstWithAccNo?->account_number ?? ''),
            'description' => '',
            'amount' => number_format((float) $rfp->total_amount, 2),
        ];
    }
    $accountRowsCollection = collect($accountRows);
    $firstAccountRows = $accountRowsCollection->take(6);
    $remainingAccountRows = $accountRowsCollection->slice(6)->values();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Gateway Request for Payment</title>
    <style>
        @page { size: A4 portrait; margin: {{ !empty($browserPrint) ? '16mm 14mm' : '15mm 14mm 17mm' }}; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #222; font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9pt; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        {!! file_get_contents(public_path('css/rfp-watermark.css')) !!}
        .watermark { position: fixed; top: -15mm; left: -14mm; width: 210mm; height: 297mm; z-index: -1000; }
        .page-watermark { display: none; }
        .logo-frame { display: none; }
        .title { text-align: center; font-size: 10pt; font-weight: bold; line-height: 1.4; padding: 0; }
        .meta { margin-bottom: 3mm; }
        .meta td { padding: 1.1mm 0; }
        .meta .label { padding-right: 2mm; }
        .label { width: 36mm; white-space: nowrap; font-weight: bold; }
        .value { font-weight: bold; word-wrap: break-word; }
        .re { padding-left: 6mm; font-weight: bold; line-height: 1.5; }
        .small { font-size: 8pt; }
        .amount { width: 100%; margin-top: 6mm; margin-bottom: 6mm; }
        .amount td { padding: 1.2mm 0; }
        .amount .label { width: 20mm; }
        .ruled { border-bottom: .7pt solid #444; min-height: 5.5mm; font-weight: bold; font-size: 8.5pt; padding-left: 2mm; }
        .numeric-box { display: inline-block; min-width: 42mm; text-align: right; font-weight: bold; font-size: 10pt; padding: 1mm 2mm; border-bottom: 2.2pt double #222; }
        .preapproval { table-layout: fixed; border: .8pt solid #444; }
        .approvals { width: 28%; padding: 2.5mm 3mm; border-right: .8pt solid #444; }
        .accounts { width: 72%; padding: 0; }
        .account-table { table-layout: fixed; font-size: 8pt; }
        .account-table td, .account-table th { border-bottom: .7pt solid #444; border-right: .7pt solid #444; padding: 1.6mm; font-weight: normal; }
        .account-table th { text-align: left; font-weight: bold; }
        .account-table td:last-child, .account-table th:last-child { border-right: 0; }
        .account-table tfoot td { border-bottom: 0; }
        .account-table .account { width: 28%; }
        .account-table .description { width: 48%; }
        .account-table .money { width: 24%; text-align: right; white-space: nowrap; }
        .account-table tr { page-break-inside: avoid; }
        .blank-row td { height: 6.8mm; }
        .total-row td { font-weight: bold; }
        .signature { border-bottom: .7pt solid #444; min-height: 7mm; padding-bottom: 1mm; font-size: 8pt; font-weight: bold; }
        .approval-signature { margin-top: 12mm; }
        .signature-caption { font-size: 7.5pt; padding-top: 1mm; }
        .signatories { margin-top: 6mm; table-layout: fixed; }
        .signatories td { width: 50%; padding-right: 8mm; }
        .signatories .signature { margin-top: 6mm; }
        .bottom-line { margin-top: 6mm; border-bottom: .8pt solid #333; }
        .schedule-header { margin-bottom: 4mm; font-weight: bold; font-size: 9.5pt; }
        .vehicle-table { table-layout: fixed; font-size: 6.5pt; }
        .vehicle-table th, .vehicle-table td { border: .6pt solid #666; padding: .8mm 1mm; word-wrap: break-word; }
        .vehicle-table th { text-align: left; font-weight: bold; background: #f4f4f4; font-size: 5.5pt; padding: .8mm .5mm; vertical-align: middle; }
        .vehicle-table td { line-height: 1.35; }
        .vehicle-table td:nth-child(n+8) { white-space: nowrap; }
        .vehicle-table tfoot td { border: .6pt solid #666; font-weight: bold; font-size: 6pt; white-space: nowrap; padding: 1.2mm 1mm; }
        .vehicle-table tfoot tr:first-child td:first-child { border: 0; }
        .vehicle-table .additional-fee-heading td { border: .6pt solid #64748b; padding: 1.4mm 1.7mm; background: #eaf0f6; color: #1e293b; font-size: 6.5pt; font-weight: bold; }
        .vehicle-table .additional-fee-head th { border-color: #64748b; padding: 1.1mm 1mm; background: #f8fafc; color: #334155; font-size: 6pt; }
        .vehicle-table .additional-fee-row td { border-color: #94a3b8; padding: 1mm 1.2mm; color: #1e293b; }
        .vehicle-table tfoot .additional-fee-total td { border-top: .6pt solid #666; padding-top: 1.5mm; font-weight: normal; }
        .vehicle-table tfoot .additional-fee-grand-total td { border-top: .8pt solid #666; padding-top: 1.5mm; background: #f1f5f9; font-weight: bold; }
        .right { text-align: right; }
        .center { text-align: center; }
        .browser-footer { display: none; }
        .no-print { margin: 0 auto 20px; text-align: center; }
        .no-print button { cursor: pointer; padding: 9px 16px; background: #b91c1c; color: white; border: 0; border-radius: 4px; margin: 4px; }
        @media screen {
            body.browser-print { padding: 22px; background: #eee; }
            .browser-print .page { width: 182mm; max-width: 100%; min-height: 265mm; margin: 0 auto 20px; background: white; padding: 12mm 12mm 20mm; position: relative; }
            .browser-print .watermark { display: none; }
            .browser-print .page-watermark {
                display: block !important;
                position: absolute !important;
                top: 0 !important;
                left: 0 !important;
                width: 100% !important;
                height: 100% !important;
                margin: 0 !important;
                pointer-events: none !important;
                z-index: 0 !important;
            }
            .browser-print .page > * { position: relative; z-index: 1; }
            .browser-print .page > .page-watermark { z-index: 0; }
            .browser-print .browser-footer { display: block; position: absolute; bottom: 4mm; left: 12mm; right: 12mm; border-top: .5pt solid #cbd5e1; padding-top: 2mm; text-align: center; font-size: 6.8pt; color: #64748b; font-style: italic; z-index: 2; }
        }
        @media print {
            .no-print { display: none; }
            .browser-print .watermark { top: -16mm; }
            .browser-print .page-watermark { display: none; }
            .browser-print .vehicle-table tr { break-inside: avoid; }
            .browser-print .browser-footer { display: block; margin-top: 5mm; border-top: .5pt solid #cbd5e1; padding-top: 2mm; text-align: center; font-size: 6.8pt; color: #64748b; font-style: italic; break-inside: avoid; }
        }
    </style>
</head>
<body class="{{ !empty($browserPrint) ? 'browser-print' : '' }}">
    @include('rfp._watermark', ['watermarkSource' => $watermark, 'watermarkClass' => 'watermark'])
    @if(!empty($browserPrint))
        <div class="no-print"><button onclick="window.print()">Print request</button><button onclick="window.close()">Close</button></div>
    @endif
    <div class="page">
        @if(!empty($browserPrint))
            @include('rfp._watermark', ['watermarkSource' => $watermark, 'watermarkClass' => 'page-watermark'])
        @endif
        <div class="header" style="text-align: center; margin-bottom: 8mm;">
            @if(!empty($headerWordmark))
                <img src="{{ $headerWordmark }}" style="height: 6.5mm; display: inline-block; margin-bottom: 1.5mm;" alt="GATEWAY"><br>
            @endif
            <div style="font-size: 10pt; font-weight: bold; letter-spacing: 0.5px;">REQUEST FOR PAYMENT</div>
        </div>

        <table><tr><td style="width: 62%;">
            <table class="meta">
                <tr><td class="label">DATE :</td><td class="value">{{ strtoupper(($rfp->requested_date ?: $rfp->created_at)->format('F d Y')) }}</td></tr>
                <tr><td class="label small">REQUEST SERIES CODE:</td><td class="value">{{ $clean($rfp->request_series_code) }}</td></tr>
                <tr><td class="label">BRANCH :</td><td>{{ strtoupper($clean($requestBranch)) }}</td></tr>
                <tr><td class="label">AREA :</td><td>{{ strtoupper($clean($rfp->from_region)) }}</td></tr>
                <tr><td class="label">TO :</td><td>{{ strtoupper($rfp->rate_snapshot['to_department'] ?? 'Finance Department') }}</td></tr>
                <tr><td class="label" style="padding-top: 4mm;">FROM :</td><td style="padding-top: 4mm;">{{ strtoupper($rfp->rate_snapshot['from_department'] ?? 'SALES DEPARTMENT') }}</td></tr>
                <tr><td class="label" style="padding-top: 3.5mm;">PAYEE :</td><td class="value" style="padding-top: 3.5mm;">{{ strtoupper($clean($rfp->check_pay_to ?: 'LAND TRANSPORATION OFFICE')) }}</td></tr>
            </table>
        </td><td class="re">
            <div style="margin-bottom: 1.5mm;">{{ $rfp->request_type === 'LTO Fees - Short Payment' ? 'Short Payment' : 'RE:' }}</div>
            @if($rfp->request_type !== 'LTO Fees - Short Payment')<div>{{ $isRehistro ? 'SERVICE FEE & CONVENIENCE & LTO' : 'PNP & MISC & PNP(SOP) & LTO(SOP) & CONVENIENCE & LTO' }}</div>@endif
            <div>{{ $vehicles->count() ?: $items->count() }} VEHICLES {{ strtoupper($clean($rfp->brand ?: 'HONDA')) }}</div>
        </td></tr></table>

        <table class="amount">
            <tr><td class="label">AMOUNT :</td><td class="ruled">{!! $amountLine1 ? e($amountLine1) : '&nbsp;' !!}</td></tr>
            <tr><td></td><td class="ruled">{!! $amountLine2 ? e($amountLine2) : '&nbsp;' !!}</td></tr>
            <tr><td></td><td class="ruled">{!! $amountLine3 ? e($amountLine3) : '&nbsp;' !!}</td></tr>
            <tr><td></td><td class="right" style="padding-top: 2mm;"><span class="numeric-box">{{ number_format((float) $rfp->total_amount, 2) }}</span></td></tr>
        </table>

        <table class="preapproval"><tr>
            <td class="approvals">
                <div style="font-weight: bold; margin-bottom: 2mm; border-bottom: .7pt solid #444; padding-bottom: 1.5mm;">PRE-APPROVAL</div>
                <div class="small">Noted &amp; Approved by:</div>
                <div class="signature approval-signature">{!! $clean($rfp->requesting_approver) ? e($clean($rfp->requesting_approver)) : '&nbsp;' !!}</div>
                <div class="signature-caption">(Requesting Dept.)</div>
                <div class="signature approval-signature">{!! $clean($rfp->finance_approver) ? e($clean($rfp->finance_approver)) : '&nbsp;' !!}</div>
                <div class="signature-caption">Finance Department</div>
            </td>
            <td class="accounts">
                <table class="account-table">
                    <thead><tr><th class="account">Account No.</th><th class="description">Account Description</th><th class="money">Amount</th></tr></thead>
                    <tbody>
                    @foreach($firstAccountRows as $accRow)
                        @php
                            $rawRowAmt = str_replace(',', '', trim((string) ($accRow['amount'] ?? '')));
                            $formattedRowAmt = $rawRowAmt !== '' && is_numeric($rawRowAmt)
                                ? number_format((float) $rawRowAmt, 2)
                                : ($accRow['amount'] ?? '');
                        @endphp
                        <tr>
                            <td>{!! ($accRow['account_no'] ?? '') !== '' ? e($accRow['account_no']) : '&nbsp;' !!}</td>
                            <td>{!! ($accRow['description'] ?? '') !== '' ? e(\Illuminate\Support\Str::limit($accRow['description'], 100)) : '&nbsp;' !!}</td>
                            <td class="money">{!! $formattedRowAmt !== '' ? e($formattedRowAmt) : '&nbsp;' !!}</td>
                        </tr>
                    @endforeach
                    @for($i = $firstAccountRows->count(); $i < 6; $i++)
                        <tr class="blank-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>
                    @endfor
                    </tbody>
                    <tfoot>
                        <tr class="total-row"><td>&nbsp;</td><td class="right">Total</td><td class="money">P {{ number_format((float) $rfp->total_amount, 2) }}</td></tr>
                    </tfoot>
                </table>
            </td>
        </tr></table>

        <table class="signatories"><tr>
            <td>Prepared by:<div class="signature">{!! $clean($rfp->prepared_by ?: $rfp->requestedBy?->name) ? e($clean($rfp->prepared_by ?: $rfp->requestedBy?->name)) : '&nbsp;' !!}</div></td>
            <td>Checked by:<div class="signature">{!! $clean($rfp->checked_by) ? e($clean($rfp->checked_by)) : '&nbsp;' !!}</div></td>
        </tr></table>
        <div class="bottom-line"></div>
        <div class="browser-footer">{{ $clean($rfp->request_series_code ?: $rfp->rfp_number) }} &middot; {{ $footerNotice ?? 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.' }}</div>
    </div>

    @if($remainingAccountRows->isNotEmpty())
        <div class="page">
            @if(!empty($browserPrint))
                @include('rfp._watermark', ['watermarkSource' => $watermark, 'watermarkClass' => 'page-watermark'])
            @endif
            <table class="header"><tr>
                <td style="width: 25mm;">&nbsp;</td>
                <td class="title">
                    @if(!empty($headerWordmark))
                        <img src="{{ $headerWordmark }}" style="height: 6mm; display: inline-block; margin-bottom: 1.5mm;" alt="GATEWAY"><br>
                    @endif
                    <span>ACCOUNT CONTINUATION</span>
                </td>
                <td style="width: 25mm; text-align: right;"><div class="logo-frame"><img class="logo" src="{{ $logo }}" alt="Gateway"></div></td>
            </tr></table>
            <div style="margin-bottom: 4mm; font-size: 8pt;">Request series code: <strong>{{ $clean($rfp->request_series_code) }}</strong></div>
            <table class="account-table" style="border: .7pt solid #444;"><thead><tr><th class="account">Account No.</th><th class="description">Account Description</th><th class="money">Amount</th></tr></thead><tbody>
                @foreach($remainingAccountRows as $accRow)
                    @php
                        $rawRowAmt = str_replace(',', '', trim((string) ($accRow['amount'] ?? '')));
                        $formattedRowAmt = $rawRowAmt !== '' && is_numeric($rawRowAmt)
                            ? number_format((float) $rawRowAmt, 2)
                            : ($accRow['amount'] ?? '');
                    @endphp
                    <tr><td>{{ $accRow['account_no'] ?? '' }}</td><td>{{ $accRow['description'] ?? '' }}</td><td class="money">{{ $formattedRowAmt }}</td></tr>
                @endforeach
            </tbody></table>
            <div class="browser-footer">{{ $clean($rfp->request_series_code ?: $rfp->rfp_number) }} &middot; {{ $footerNotice ?? 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.' }}</div>
        </div>
    @endif

    @if($rfp->request_type === 'LTO Fees - Short Payment')
        @foreach($items->chunk(10) as $shortChunkIndex => $shortChunk)
        <div class="page">
            @if(!empty($browserPrint))
                @include('rfp._watermark', ['watermarkSource' => $watermark, 'watermarkClass' => 'page-watermark'])
            @endif
            <h2 style="font-size:10pt;margin-bottom:4mm;">Short Payment Items &amp; Particulars{{ $shortChunkIndex > 0 ? ' (continued)' : '' }}</h2>
            <div style="font-size:8pt;margin-bottom:4mm;">Request series code: <strong>{{ $clean($rfp->request_series_code) }}</strong></div>
            @include('rfp._short-payment-items', ['shortItems' => $shortChunk, 'shortItemsOffset' => $shortChunkIndex * 10])
            <div class="browser-footer">{{ $clean($rfp->request_series_code ?: $rfp->rfp_number) }} &middot; {{ $footerNotice ?? 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.' }}</div>
        </div>
        @endforeach
    @endif

    @foreach(($rfp->request_type === 'LTO Fees - Short Payment' ? collect() : $vehicles)->chunk(22) as $chunkIndex => $chunk)
        @php
            $reqDateObj = $rfp->requested_date ?: $rfp->created_at;
            $scheduleDate = $reqDateObj->format('m.d.Y');
            $scheduleBatch = $rfp->batch_no
                ? strtoupper($clean($rfp->batch_no))
                : strtoupper($reqDateObj->format('F')).' BATCH '.$reqDateObj->format('j');
            $scheduleFees = $chunk->map(fn ($item) => $item->registrationFeeBreakdown());
            $scheduleAmounts = $chunk->map(fn ($item) => \App\Services\RfpRates::feeTotal($item->registrationCharges()));
            $chunkBaseTotal = $scheduleAmounts->sum();
            $chunkAdditionalFees = $rfp->registrationAdditionalFeeItems($chunk);
            $chunkPlateRequestFees = $chunkAdditionalFees->filter(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request'], true))->values();
            $chunkOtherAdditionalFees = $chunkAdditionalFees->reject(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request'], true))->values();
            $chunkPlateRequestTotal = (float) $chunkPlateRequestFees->sum('amount');
            $chunkAdditionalTotal = (float) $chunkOtherAdditionalFees->sum('amount');
            $chunkScheduleTotal = $chunkBaseTotal + $chunkPlateRequestTotal + $chunkAdditionalTotal;
            $scheduleColumnCount = $isRehistro
                ? ($chunkPlateRequestFees->isNotEmpty() ? 12 : 11)
                : ($chunkPlateRequestFees->isNotEmpty() ? 15 : 14);
        @endphp
        <div class="page">
            @if(!empty($browserPrint))
                @include('rfp._watermark', ['watermarkSource' => $watermark, 'watermarkClass' => 'page-watermark'])
            @endif
            <table class="schedule-header">
                <tr>
                    <td>NEW PROCESS REQUEST {{ $scheduleDate }}</td>
                    <td class="right">{{ $scheduleBatch }}</td>
                </tr>
            </table>
            <table class="vehicle-table">
                @include('rfp._vehicle-schedule-head', ['plateRequestColumn' => $chunkPlateRequestFees->isNotEmpty(), 'isRehistro' => $isRehistro])
                <tbody>
                @foreach($chunk as $index => $item)
                    @php
                        $unit = !empty($item->unit_snapshot) ? (object) $item->unit_snapshot : $item->record;
                        $vehiclePlateRequests = $chunkPlateRequestFees->filter(fn ($feeItem) => (int) $feeItem->lto_record_id === (int) $item->lto_record_id);
                        $vehiclePlateRequestTotal = (float) $vehiclePlateRequests->sum('amount');
                        $amtFmt = number_format($scheduleAmounts[$index] + $vehiclePlateRequestTotal, 2);
                    @endphp
                    <tr>
                        <td class="center">{{ $index + 1 }}</td>
                        <td>{{ $clean($unit->branch ?? '') }}</td>
                        <td><strong>{{ $clean($unit->customer ?? '') }}</strong></td>
                        <td><strong>{{ $clean($unit->cs_no ?? '') }}</strong></td>
                        <td>{{ $clean($unit->engine_no ?? '') }}</td>
                        <td>{{ $clean($unit->chassis_no ?? '') }}</td>
                        <td>
                            {{ $clean($unit->model ?? '') }}
                            @if($vehiclePlateRequests->isNotEmpty())
                                @foreach($vehiclePlateRequests as $plateFee)
                                    @php $plateValue = trim((string) $plateFee->plate_number); @endphp
                                    <div style="font-size:5.8pt;line-height:1.2;">
                                        {{ $clean($plateFee->short_type) }}: {{ $clean($plateValue ?: '—') }}
                                        @if($plateFee->short_type === 'Regular Plate Request' && $plateValue !== '')
                                            <br>Plate Ending Number is: {{ substr(preg_replace('/\s+/', '', $plateValue), -1) }}
                                        @endif
                                    </div>
                                @endforeach
                            @elseif($item->displayPlate() !== '—')
                                <div style="font-size:6pt;">Plate / Ending: {{ $item->displayPlate() }}</div>
                            @endif
                        </td>
                        @if($isRehistro)
                            @php
                                $unitCharges = $item->registrationCharges();
                                $unitLtoFee = (float) ($unitCharges['lto_fee'] ?? 0);
                                $unitServiceFee = (float) ($unitCharges['service_fee'] ?? $rfp->rate_snapshot['service_fee'] ?? 1399);
                                $unitConvenienceFee = (float) ($unitCharges['convenience_fee'] ?? 0);
                            @endphp
                            <td class="right">{{ number_format($unitLtoFee, 2) }}</td>
                            <td class="right">{{ number_format($unitServiceFee, 2) }}</td>
                            <td class="right">{{ number_format($unitConvenienceFee, 2) }}</td>
                        @else
                            @foreach($scheduleFees[$index] as $fee)
                                <td class="right">{{ number_format($fee, 2) }}</td>
                            @endforeach
                        @endif
                        @if($chunkPlateRequestFees->isNotEmpty())
                            <td class="right">{{ number_format($vehiclePlateRequestTotal, 2) }}</td>
                        @endif
                        <td class="right">{{ $amtFmt }}</td>
                    </tr>
                @endforeach
                @if($chunkOtherAdditionalFees->isNotEmpty())
                    <tr class="additional-fee-heading">
                        <td colspan="{{ $scheduleColumnCount }}">Additional Fees / Short Payment Particulars</td>
                    </tr>
                    <tr class="additional-fee-head">
                        <th colspan="1">No.</th>
                        <th colspan="1">CS Number</th>
                        <th colspan="2">Customer</th>
                        <th colspan="2">Short Type</th>
                        <th colspan="{{ $scheduleColumnCount - 9 }}">Particulars</th>
                        <th colspan="1">Plate Number</th>
                        <th colspan="2" class="right">Amount</th>
                    </tr>
                    @foreach($chunkOtherAdditionalFees as $feeIndex => $feeItem)
                        @php $feeUnit = !empty($feeItem->unit_snapshot) ? (object) $feeItem->unit_snapshot : $feeItem->record; @endphp
                        <tr class="additional-fee-row">
                            <td colspan="1" class="center">{{ $feeIndex + 1 }}</td>
                            <td colspan="1">{{ $clean($feeUnit->cs_no ?? '') }}</td>
                            <td colspan="2">{{ $clean($feeUnit->customer ?? '') }}</td>
                            <td colspan="2">{{ $clean($feeItem->short_type ?: 'Short payment') }}</td>
                            <td colspan="{{ $scheduleColumnCount - 9 }}">{{ $feeItem->short_type === 'Fees & Penalties' && filled($feeItem->item_description) && trim((string) $feeItem->item_description) !== 'Fees & Penalties' ? $clean($feeItem->item_description) : '—' }}</td>
                            <td colspan="1">{{ $clean($feeItem->plate_number ?: '—') }}</td>
                            <td colspan="2" class="right">{{ number_format((float) $feeItem->amount, 2) }}</td>
                        </tr>
                    @endforeach
                @endif
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="7"></td>
                        @if($isRehistro)
                            @php
                                $totalLto = $chunk->sum(fn ($item) => (float) ($item->registrationCharges()['lto_fee'] ?? 0));
                                $totalService = $chunk->sum(fn ($item) => (float) ($item->registrationCharges()['service_fee'] ?? $rfp->rate_snapshot['service_fee'] ?? 1399));
                                $totalConvenience = $chunk->sum(fn ($item) => (float) ($item->registrationCharges()['convenience_fee'] ?? 0));
                            @endphp
                            <td class="right">{{ number_format($totalLto, 2) }}</td>
                            <td class="right">{{ number_format($totalService, 2) }}</td>
                            <td class="right">{{ number_format($totalConvenience, 2) }}</td>
                        @else
                            @foreach(['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee'] as $field)
                                <td class="right">{{ number_format($scheduleFees->sum($field), 2) }}</td>
                            @endforeach
                        @endif
                        @if($chunkPlateRequestFees->isNotEmpty())
                            <td class="right">{{ number_format($chunkPlateRequestTotal, 2) }}</td>
                        @endif
                        <td class="right">{{ number_format($chunkBaseTotal + $chunkPlateRequestTotal, 2) }}</td>
                    </tr>
                    @if($chunkOtherAdditionalFees->isNotEmpty())
                        <tr class="additional-fee-total">
                            <td colspan="{{ $scheduleColumnCount - 1 }}" class="right">Additional Fees / Short Payment Particulars</td>
                            <td class="right">{{ number_format($chunkAdditionalTotal, 2) }}</td>
                        </tr>
                        <tr class="additional-fee-grand-total">
                            <td colspan="{{ $scheduleColumnCount - 1 }}" class="right">TOTAL INCLUDING FEES</td>
                            <td class="right">{{ number_format($chunkBaseTotal + $chunkPlateRequestTotal + $chunkAdditionalTotal, 2) }}</td>
                        </tr>
                    @endif
                </tfoot>
            </table>
            <div class="browser-footer">{{ $clean($rfp->request_series_code ?: $rfp->rfp_number) }} &middot; {{ $footerNotice ?? 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.' }}</div>
        </div>
    @endforeach
</body>
</html>
