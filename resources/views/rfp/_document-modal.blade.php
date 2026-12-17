@php
    $modalRfp = $modalRfp ?? $rfp;
    $modalId = $modalId ?? 'rfp-document-modal';
    $modalTitleId = $modalTitleId ?? ($modalId.'-title');
    $displayText = fn($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
    $modalVehicleItems = $modalRfp->items
        ->filter(fn($item) => $item->record !== null || !empty($item->unit_snapshot))
        ->values();
    $modalRequestBranch = $modalRfp->rate_snapshot['branch'] ?? $modalVehicleItems->map(fn ($item) => $item->unit_snapshot['branch'] ?? $item->record?->branch)->filter()->unique()->implode(', ');
    $modalRequestConvenienceFee = (float) ($modalRfp->convenience_fee ?? 0);
    $modalHasRequestConvenienceFee = $modalRfp->request_type === 'LTO Fees - Short Payment'
        ? (($modalRfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' || $modalRequestConvenienceFee > 0)
        : (($modalRfp->rate_snapshot['convenience_fee_mode'] ?? null) === 'request' && $modalRequestConvenienceFee > 0);
    $modalProcessingChannel = $modalRfp->rate_snapshot['processing_channel']
        ?? (\App\Services\RfpRates::isThirdPartyPayee($modalRfp->check_pay_to, (string) $modalRfp->from_region, $modalRfp->brand) || str_contains(strtoupper($modalRfp->liaison_officer ?? ''), 'REHISTRO') ? 'Rehistro PH' : 'Gateway Liason');
    $modalIsRehistro = $modalProcessingChannel === 'Rehistro PH';
    $modalItemsSubtotal = (float) $modalRfp->items->sum('amount');
    $modalIsShortPaymentRfp = $modalRfp->request_type === 'LTO Fees - Short Payment';
    $modalShortPaymentRows = $modalIsShortPaymentRfp
        ? \App\Support\VehicleOtherRequestDetails::shortPaymentScheduleRows($modalRfp)
        : collect();
    $modalAdditionalFeeItems = $modalRfp->registrationAdditionalFeeItems();
    $modalPlateOnlyItems = $modalAdditionalFeeItems->filter(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request', 'Plate Ending'], true))->values();
    $modalBalancePlateItems = $modalAdditionalFeeItems->filter(fn ($item) => $item->short_type === 'Balance Plate')->values();
    $modalPenaltyItems = $modalAdditionalFeeItems->filter(fn ($item) => in_array($item->short_type, ['Penalty', 'Penalty Fees', 'Fees & Penalties'], true))->values();
    $modalOtherAdditionalFeeItems = $modalAdditionalFeeItems->reject(fn ($item) => in_array($item->short_type, ['Regular Plate Request', 'Special Plate Request', 'Plate Ending', 'Balance Plate', 'Penalty', 'Penalty Fees', 'Fees & Penalties'], true))->values();

    $modalRawWords = strtoupper(trim((string) ($modalRfp->amount_in_words ?: \App\Services\RfpRates::amountInWords((float) $modalRfp->total_amount))));
    [$modalAmountLine1, $modalAmountLine2, $modalAmountLine3] = \App\Services\RfpRates::splitAmountInWords($modalRawWords);

    $modalAccountRows = [];
    if (!empty($modalRfp->rate_snapshot['account_rows']) && is_array($modalRfp->rate_snapshot['account_rows'])) {
        foreach ($modalRfp->rate_snapshot['account_rows'] as $row) {
            if (is_array($row)) {
                $modalAccountRows[] = [
                    'account_no' => $displayText($row['account_no'] ?? ''),
                    'description' => $displayText($row['description'] ?? ''),
                    'amount' => $row['amount'] ?? '',
                ];
            }
        }
    } else {
        $firstWithAccNo = $modalRfp->items->first(fn($item) => trim((string) ($item->account_number ?? '')) !== '');
        $modalAccountRows[] = [
            'account_no' => $displayText($firstWithAccNo?->account_number ?? ''),
            'description' => '',
            'amount' => number_format((float) $modalRfp->total_amount, 2),
        ];
    }
@endphp
<div class="gls-modal rfp-document-modal" id="{{ $modalId }}" data-rfp-document-modal role="dialog" aria-modal="true" aria-labelledby="{{ $modalTitleId }}">
    <div class="modal-card rfp-document-modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="{{ $modalTitleId }}">RFP Print Preview &middot; {{ $modalRfp->request_series_code ?: $modalRfp->rfp_number }}</h3>
            <button type="button" class="modal-close" data-rfp-document-close aria-label="Close print preview">&times;</button>
        </div>
        <div class="modal-body rfp-document-modal-body">
            <div class="rfp-document printable-area">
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
                            <div style="display:flex;gap:8px;"><strong style="min-width:145px">DATE :</strong><span>{{ strtoupper(($modalRfp->requested_date ?: $modalRfp->created_at)->format('F d Y')) }}</span></div>
                            <div style="display:flex;gap:8px;"><strong style="min-width:145px">REQUEST SERIES CODE:</strong><span style="font-weight:bold">{{ $displayText($modalRfp->request_series_code) }}</span></div>
                            <div style="display:flex;gap:8px;"><strong style="min-width:145px">BRANCH :</strong><span>{{ strtoupper($displayText($modalRequestBranch)) }}</span></div>
                            <div style="display:flex;gap:8px;"><strong style="min-width:145px">AREA :</strong><span>{{ strtoupper($modalRfp->from_region) }}</span></div>
                            <div style="display:flex;gap:8px;"><strong style="min-width:145px">TO :</strong><span>{{ strtoupper($modalRfp->rate_snapshot['to_department'] ?? 'Finance Department') }}</span></div>
                            <div style="display:flex;gap:8px;margin-top:12px;"><strong style="min-width:145px">FROM :</strong><span>{{ strtoupper($modalRfp->rate_snapshot['from_department'] ?? 'SALES DEPARTMENT') }}</span></div>
                            <div style="display:flex;gap:8px;margin-top:10px;"><strong style="min-width:145px">PAYEE :</strong><span style="font-weight:bold">{{ strtoupper($displayText($modalRfp->check_pay_to ?: 'LAND TRANSPORATION OFFICE')) }}</span></div>
                        </div>
                        <div class="rfp-meta-right" style="line-height:1.5;">
                            <div style="font-weight:bold;margin-bottom:4px;">{{ $modalIsShortPaymentRfp ? 'Short Payment' : 'RE:' }}</div>
                            @if(!$modalIsShortPaymentRfp)<div style="font-weight:bold;">{{ $modalIsRehistro ? 'SERVICE FEE & CONVENIENCE & LTO' : 'PNP & MISC & PNP(SOP) & LTO(SOP) & CONVENIENCE & LTO' }}</div>@endif
                            <div style="font-weight:bold;">{{ $modalIsShortPaymentRfp ? ($modalShortPaymentRows->count() ?: $modalRfp->items->count()) : ($modalVehicleItems->count() ?: $modalRfp->items->count()) }} VEHICLES {{ strtoupper($displayText($modalRfp->brand ?: 'HONDA')) }}</div>
                        </div>
                    </div>
                    <div class="rfp-check-amount-block" style="margin: 14px 0 18px;">
                        <div style="display:flex;align-items:flex-start;gap:12px;">
                            <div style="font-weight:bold;font-size:11px;min-width:65px;padding-top:2px;">AMOUNT :</div>
                            <div style="flex:1;">
                                <div class="rfp-amount-ruled-line">{!! $modalAmountLine1 ? e($modalAmountLine1) : '&nbsp;' !!}</div>
                                <div class="rfp-amount-ruled-line">{!! $modalAmountLine2 ? e($modalAmountLine2) : '&nbsp;' !!}</div>
                                <div class="rfp-amount-ruled-line">{!! $modalAmountLine3 ? e($modalAmountLine3) : '&nbsp;' !!}</div>
                                <div style="display:flex;justify-content:flex-end;margin-top:6px;">
                                    <div class="rfp-numeric-box">
                                        {{ number_format((float) $modalRfp->total_amount, 2) }}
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
                                        <div style="margin-top:24px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                                            {!! $displayText($modalRfp->requesting_approver) ? e($displayText($modalRfp->requesting_approver)) : '&nbsp;' !!}
                                        </div>
                                        <div style="font-size:10px;margin-top:2px;">(Requesting Dept.)</div>
                                        <div style="margin-top:22px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                                            {!! $displayText($modalRfp->finance_approver) ? e($displayText($modalRfp->finance_approver)) : '&nbsp;' !!}
                                        </div>
                                        <div style="font-size:10px;margin-top:2px;">Finance Department</div>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <table class="rfp-approval-table" style="width:100%;border-collapse:collapse;margin:0;">
                                    <thead>
                                        <tr style="border-bottom:1px solid #444;">
                                            <th style="width:28%;border-right:1px solid #444;padding:6px 8px;font-size:11px;text-align:left;">Account No.</th>
                                            <th style="width:48%;border-right:1px solid #444;padding:6px 8px;font-size:11px;text-align:left;">Account Description</th>
                                            <th style="width:24%;padding:6px 8px;font-size:11px;text-align:right;">Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($modalAccountRows as $accRow)
                                            @php
                                                $rawRowAmt = str_replace(',', '', trim((string) ($accRow['amount'] ?? '')));
                                                $formattedRowAmt = $rawRowAmt !== '' && is_numeric($rawRowAmt)
                                                    ? number_format((float) $rawRowAmt, 2)
                                                    : ($accRow['amount'] ?? '');
                                            @endphp
                                            <tr>
                                                <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">{!! ($accRow['account_no'] ?? '') !== '' ? e($accRow['account_no']) : '&nbsp;' !!}</td>
                                                <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">{!! ($accRow['description'] ?? '') !== '' ? e($accRow['description']) : '&nbsp;' !!}</td>
                                                <td style="border-bottom:1px solid #444;padding:4px 8px;font-size:11px;text-align:right;height:24px;">{!! $formattedRowAmt !== '' ? e($formattedRowAmt) : '&nbsp;' !!}</td>
                                            </tr>
                                        @endforeach
                                        @for($blank = count($modalAccountRows); $blank < 6; $blank++)
                                            <tr>
                                                <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">&nbsp;</td>
                                                <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:4px 8px;font-size:11px;height:24px;">&nbsp;</td>
                                                <td style="border-bottom:1px solid #444;padding:4px 8px;font-size:11px;text-align:right;height:24px;">&nbsp;</td>
                                            </tr>
                                        @endfor
                                    </tbody>
                                    <tfoot>
                                        <tr style="border-top:1px solid #444;font-weight:bold;">
                                            <td style="border-right:1px solid #444;padding:5px 8px;">&nbsp;</td>
                                            <td style="border-right:1px solid #444;padding:5px 8px;text-align:right;font-size:11px;">Total</td>
                                            <td style="padding:5px 8px;text-align:right;font-size:11px;">P {{ number_format((float) $modalRfp->total_amount, 2) }}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:20px;font-size:11px;">
                        <div>
                            <div>Prepared by:</div>
                            <div style="margin-top:26px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                                {!! $displayText($modalRfp->prepared_by ?: $modalRfp->requestedBy?->name) ? e($displayText($modalRfp->prepared_by ?: $modalRfp->requestedBy?->name)) : '&nbsp;' !!}
                            </div>
                        </div>
                        <div>
                            <div>Checked by:</div>
                            <div style="margin-top:26px;border-bottom:1px solid #444;min-height:18px;font-weight:bold;">
                                {!! $displayText($modalRfp->checked_by) ? e($displayText($modalRfp->checked_by)) : '&nbsp;' !!}
                            </div>
                        </div>
                    </div>
                    <div style="margin-top:24px;border-bottom:1px solid #333;"></div>
                    <div class="rfp-details-row rfp-page1-footer">
                        <div>
                            {{ $modalRfp->request_series_code ?: $modalRfp->rfp_number }}@if($modalRfp->source_reference) · Imported source reference: {{ $modalRfp->source_reference }}@endif
                            @if($modalRfp->approved_by || $modalRfp->approved_date)<br>Approved by {{ $modalRfp->approvedBy?->name ?: 'LTO Supervisor' }}{{ $modalRfp->approved_date ? ' · '.$modalRfp->approved_date->format('M d, Y') : '' }}@endif
                        </div>
                        <div class="rfp-document-system-notice"></div>
                    </div>
                </div>

                @if($modalIsShortPaymentRfp && $modalShortPaymentRows->isNotEmpty())
                    @php
                        $reqDateObj = $modalRfp->requested_date ?: $modalRfp->created_at;
                        $scheduleDate = $reqDateObj->format('m.d.Y');
                        $scheduleBatch = $modalRfp->batch_no
                            ? strtoupper($displayText($modalRfp->batch_no))
                            : strtoupper($reqDateObj->format('F')).' BATCH '.$reqDateObj->format('j');
                        $spPlateTotal = (float) $modalShortPaymentRows->sum('plate_request');
                        $spBalancePlateTotal = (float) $modalShortPaymentRows->sum('balance_plate');
                        $spPenaltyTotal = (float) $modalShortPaymentRows->sum('penalty');
                        $spOtherTotal = (float) $modalShortPaymentRows->sum('other');
                        $spRowsTotal = (float) $modalShortPaymentRows->sum('total');
                        $hasSpPlateCol = $modalShortPaymentRows->contains(fn ($r) => $r['plate_request'] > 0);
                        $hasSpBalancePlateCol = $modalShortPaymentRows->contains(fn ($r) => $r['balance_plate'] > 0);
                        $hasSpPenaltyCol = $modalShortPaymentRows->contains(fn ($r) => $r['penalty'] > 0);
                        $hasSpOtherCol = $modalShortPaymentRows->contains(fn ($r) => $r['other'] > 0);
                        $spExtraColCount = ($hasSpPlateCol ? 1 : 0) + ($hasSpBalancePlateCol ? 1 : 0) + ($hasSpPenaltyCol ? 1 : 0) + ($hasSpOtherCol ? 1 : 0);
                        $scheduleColumnCount = 8 + $spExtraColCount;
                    @endphp
                    <div class="rfp-page-break" style="margin-top:35px;">
                        @include('rfp._watermark')
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;font-weight:bold;font-size:12px;letter-spacing:0.5px;">
                            <div>SHORT PAYMENT REQUEST <span>{{ $scheduleDate }}</span></div>
                            <div>{{ $scheduleBatch }}</div>
                        </div>
                        <table class="rfp-vehicle-schedule-table">
                            @include('rfp._vehicle-schedule-head', ['includeRegistrationFees' => false, 'plateRequestColumn' => $hasSpPlateCol, 'balancePlateColumn' => $hasSpBalancePlateCol, 'penaltyColumn' => $hasSpPenaltyCol, 'otherFeeColumn' => $hasSpOtherCol, 'isRehistro' => $modalIsRehistro])
                            <tbody>
                                @foreach($modalShortPaymentRows as $idx => $row)
                                    @php $unit = $row['unit']; @endphp
                                    <tr>
                                        <td style="padding:3px 5px;border:1px solid #666;text-align:center;">{{ $idx + 1 }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;">{{ $displayText($unit->branch ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;"><strong>{{ $displayText($unit->customer ?? '') }}</strong></td>
                                        <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-weight:bold;">{{ $displayText($unit->cs_no ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">{{ $displayText($unit->engine_no ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">{{ $displayText($unit->chassis_no ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;">{{ $displayText($unit->model ?? '') }}</td>
                                        @if($hasSpPlateCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($row['plate_request'], 2) }}</td>
                                        @endif
                                        @if($hasSpBalancePlateCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($row['balance_plate'], 2) }}</td>
                                        @endif
                                        @if($hasSpPenaltyCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($row['penalty'], 2) }}</td>
                                        @endif
                                        @if($hasSpOtherCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($row['other'], 2) }}</td>
                                        @endif
                                        <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($row['total'], 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr style="font-weight:bold;">
                                    <td colspan="7" style="border:none;padding:5px 6px;"></td>
                                    @if($hasSpPlateCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($spPlateTotal, 2) }}</td>
                                    @endif
                                    @if($hasSpBalancePlateCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($spBalancePlateTotal, 2) }}</td>
                                    @endif
                                    @if($hasSpPenaltyCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($spPenaltyTotal, 2) }}</td>
                                    @endif
                                    @if($hasSpOtherCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($spOtherTotal, 2) }}</td>
                                    @endif
                                    <td style="padding:5px 6px;text-align:right;">{{ number_format($spRowsTotal, 2) }}</td>
                                </tr>
                                @if($modalHasRequestConvenienceFee)
                                    <tr>
                                        <td colspan="{{ $scheduleColumnCount - 1 }}" style="padding:5px 6px;text-align:right;border-top:1px solid #666;">Subtotal</td>
                                        <td style="padding:5px 6px;text-align:right;border-top:1px solid #666;">{{ number_format($modalItemsSubtotal, 2) }}</td>
                                    </tr>
                                    <tr>
                                        <td colspan="{{ $scheduleColumnCount - 1 }}" style="padding:5px 6px;text-align:right;border-top:1px solid #666;">Convenience Fee</td>
                                        <td style="padding:5px 6px;text-align:right;border-top:1px solid #666;">{{ number_format($modalRequestConvenienceFee, 2) }}</td>
                                    </tr>
                                    <tr style="font-weight:bold;background:#f1f5f9;">
                                        <td colspan="{{ $scheduleColumnCount - 1 }}" style="padding:6px;text-align:right;border-top:1px solid #666;">REQUEST TOTAL</td>
                                        <td style="padding:6px;text-align:right;border-top:1px solid #666;">{{ number_format((float) $modalRfp->total_amount, 2) }}</td>
                                    </tr>
                                @endif
                            </tfoot>
                        </table>
                        <div class="rfp-details-row rfp-page2-footer">
                            <div>{{ $modalRfp->request_series_code ?: $modalRfp->rfp_number }}</div>
                            <div class="rfp-document-system-notice"></div>
                        </div>
                    </div>
                @elseif($modalVehicleItems->isNotEmpty())
                    @php
                        $reqDateObj = $modalRfp->requested_date ?: $modalRfp->created_at;
                        $scheduleDate = $reqDateObj->format('m.d.Y');
                        $scheduleBatch = $modalRfp->batch_no
                            ? strtoupper($displayText($modalRfp->batch_no))
                            : strtoupper($reqDateObj->format('F')).' BATCH '.$reqDateObj->format('j');
                        $scheduleFees = $modalVehicleItems->map(fn ($item) => $item->registrationFeeBreakdown());
                        $scheduleAmounts = $modalVehicleItems->map(fn ($item) => \App\Services\RfpRates::feeTotal($item->registrationCharges()));
                        $vehicleBaseTotal = $scheduleAmounts->sum();
                        $plateOnlyTotal = (float) $modalPlateOnlyItems->sum('amount');
                        $balancePlateTotal = (float) $modalBalancePlateItems->sum('amount');
                        $penaltyTotal = (float) $modalPenaltyItems->sum('amount');
                        $otherTotal = (float) $modalOtherAdditionalFeeItems->sum('amount');
                        $extraFeesTotal = $plateOnlyTotal + $balancePlateTotal + $penaltyTotal + $otherTotal;
                        $hasPlateOnlyCol = $modalPlateOnlyItems->isNotEmpty();
                        $hasBalancePlateCol = $modalBalancePlateItems->isNotEmpty();
                        $hasPenaltyCol = $modalPenaltyItems->isNotEmpty();
                        $hasOtherCol = $modalOtherAdditionalFeeItems->isNotEmpty();
                    @endphp
                    <div class="rfp-page-break" style="margin-top:35px;">
                        @include('rfp._watermark')
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;font-weight:bold;font-size:12px;letter-spacing:0.5px;">
                            <div>NEW PROCESS REQUEST <span>{{ $scheduleDate }}</span></div>
                            <div>{{ $scheduleBatch }}</div>
                        </div>
                        <table class="rfp-vehicle-schedule-table">
                            @include('rfp._vehicle-schedule-head', ['plateRequestColumn' => $hasPlateOnlyCol, 'balancePlateColumn' => $hasBalancePlateCol, 'penaltyColumn' => $hasPenaltyCol, 'otherFeeColumn' => $hasOtherCol, 'isRehistro' => $modalIsRehistro])
                            <tbody>
                                @foreach($modalVehicleItems as $idx => $item)
                                    @php
                                        $unit = !empty($item->unit_snapshot) ? (object) $item->unit_snapshot : $item->record;
                                        $vehiclePlateOnlyTotal = (float) $modalPlateOnlyItems->filter(fn ($feeItem) => (int) $feeItem->lto_record_id === (int) $item->lto_record_id)->sum('amount');
                                        $vehicleBalancePlateTotal = (float) $modalBalancePlateItems->filter(fn ($feeItem) => (int) $feeItem->lto_record_id === (int) $item->lto_record_id)->sum('amount');
                                        $vehiclePenaltyTotal = (float) $modalPenaltyItems->filter(fn ($feeItem) => (int) $feeItem->lto_record_id === (int) $item->lto_record_id)->sum('amount');
                                        $vehicleOtherTotal = (float) $modalOtherAdditionalFeeItems->filter(fn ($feeItem) => (int) $feeItem->lto_record_id === (int) $item->lto_record_id)->sum('amount');
                                        $vehicleExtraTotal = $vehiclePlateOnlyTotal + $vehicleBalancePlateTotal + $vehiclePenaltyTotal + $vehicleOtherTotal;
                                        $amtFmt = number_format($scheduleAmounts[$idx] + $vehicleExtraTotal, 2);
                                    @endphp
                                    <tr>
                                        <td style="padding:3px 5px;border:1px solid #666;text-align:center;">{{ $idx + 1 }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;">{{ $displayText($unit->branch ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;"><strong>{{ $displayText($unit->customer ?? '') }}</strong></td>
                                        <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-weight:bold;">{{ $displayText($unit->cs_no ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">{{ $displayText($unit->engine_no ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">{{ $displayText($unit->chassis_no ?? '') }}</td>
                                        <td style="padding:3px 5px;border:1px solid #666;">{{ $displayText($unit->model ?? '') }}</td>
                                        @if($modalIsRehistro)
                                            @php
                                                $unitCharges = $item->registrationCharges();
                                                $unitLtoFee = (float) ($unitCharges['lto_fee'] ?? 0);
                                                $unitServiceFee = (float) ($unitCharges['service_fee'] ?? $modalRfp->rate_snapshot['service_fee'] ?? 1399);
                                                $unitConvenienceFee = (float) ($unitCharges['convenience_fee'] ?? 0);
                                            @endphp
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($unitLtoFee, 2) }}</td>
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($unitServiceFee, 2) }}</td>
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($unitConvenienceFee, 2) }}</td>
                                        @else
                                            @foreach($scheduleFees[$idx] as $fee)
                                                <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($fee, 2) }}</td>
                                            @endforeach
                                        @endif
                                        @if($hasPlateOnlyCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($vehiclePlateOnlyTotal, 2) }}</td>
                                        @endif
                                        @if($hasBalancePlateCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($vehicleBalancePlateTotal, 2) }}</td>
                                        @endif
                                        @if($hasPenaltyCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($vehiclePenaltyTotal, 2) }}</td>
                                        @endif
                                        @if($hasOtherCol)
                                            <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ number_format($vehicleOtherTotal, 2) }}</td>
                                        @endif
                                        <td style="padding:3px 5px;border:1px solid #666;text-align:right;">{{ $amtFmt }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr style="font-weight:bold;">
                                    <td colspan="7" style="border:none;padding:5px 6px;"></td>
                                    @if($modalIsRehistro)
                                        @php
                                            $totalLto = $modalVehicleItems->sum(fn ($item) => (float) ($item->registrationCharges()['lto_fee'] ?? 0));
                                            $totalService = $modalVehicleItems->sum(fn ($item) => (float) ($item->registrationCharges()['service_fee'] ?? $modalRfp->rate_snapshot['service_fee'] ?? 1399));
                                            $totalConvenience = $modalVehicleItems->sum(fn ($item) => (float) ($item->registrationCharges()['convenience_fee'] ?? 0));
                                        @endphp
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($totalLto, 2) }}</td>
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($totalService, 2) }}</td>
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($totalConvenience, 2) }}</td>
                                    @else
                                        @foreach(['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee'] as $field)
                                            <td style="padding:5px 6px;text-align:right;">{{ number_format($scheduleFees->sum($field), 2) }}</td>
                                        @endforeach
                                    @endif
                                    @if($hasPlateOnlyCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($plateOnlyTotal, 2) }}</td>
                                    @endif
                                    @if($hasBalancePlateCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($balancePlateTotal, 2) }}</td>
                                    @endif
                                    @if($hasPenaltyCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($penaltyTotal, 2) }}</td>
                                    @endif
                                    @if($hasOtherCol)
                                        <td style="padding:5px 6px;text-align:right;">{{ number_format($otherTotal, 2) }}</td>
                                    @endif
                                    <td style="padding:5px 6px;text-align:right;">{{ number_format($vehicleBaseTotal + $extraFeesTotal, 2) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                        <div class="rfp-details-row rfp-page2-footer">
                            <div>
                                {{ $modalRfp->request_series_code ?: $modalRfp->rfp_number }}@if($modalRfp->source_reference) · Imported source reference: {{ $modalRfp->source_reference }}@endif
                                @if($modalRfp->approved_by || $modalRfp->approved_date)<br>Approved by {{ $modalRfp->approvedBy?->name ?: 'LTO Supervisor' }}{{ $modalRfp->approved_date ? ' · '.$modalRfp->approved_date->format('M d, Y') : '' }}@endif
                            </div>
                            <div class="rfp-document-system-notice"></div>
                        </div>
                    </div>
                @endif
            </div>
        </div>
        <div class="modal-footer rfp-actions">
            <button type="button" class="btn btn-secondary rfp-orientation-toggle-btn" data-rfp-orientation-toggle aria-pressed="false" title="Toggle Landscape orientation for preview, printing, and PDF export">
                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/></svg>
                <span data-rfp-orientation-label>Landscape</span>
            </button>
            <a href="{{ route('rfp.export', $modalRfp) }}" data-rfp-export-link data-base-url="{{ route('rfp.export', $modalRfp) }}" class="btn btn-primary" data-loading-skip>Export PDF</a>
            <a href="{{ route('rfp.print', $modalRfp) }}" data-rfp-print-link data-base-url="{{ route('rfp.print', $modalRfp) }}" target="_blank" rel="noopener" class="btn btn-secondary">Print form</a>
            <button type="button" class="btn btn-secondary" data-rfp-document-close>Close</button>
        </div>
    </div>
</div>
