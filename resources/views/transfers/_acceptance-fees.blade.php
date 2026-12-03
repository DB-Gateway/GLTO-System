@php
    $acceptanceFeeVehicle = $transfer->vehicle ?? $transfer->paymentRequest?->records->first();
    $feeSummary = \App\Services\RfpRates::transferAreaFeeSummary((string) $transfer->to_area, $acceptanceFeeVehicle);
    $acceptanceFeeArea = $feeSummary['area'];
    $inHouse = $feeSummary['in_house'];
    $thirdPartySchedules = $feeSummary['third_party'];
@endphp
<div class="transfer-acceptance-fees" data-acceptance-fee-area="{{ $acceptanceFeeArea }}">
    <div class="transfer-acceptance-fees-header">
        <div class="transfer-acceptance-fees-title">
            <strong>Fee Schedule Preview ({{ $acceptanceFeeArea }} Area Schedule)</strong>
            @if($feeSummary['brand'] || $feeSummary['model'])
                <span class="transfer-acceptance-fees-vehicle">
                    {{ trim(($feeSummary['brand'] ?? '').' '.($feeSummary['model'] ?? '')) }}
                </span>
            @endif
        </div>
        <div class="transfer-acceptance-fees-summary">
            <div class="transfer-fee-summary-pill transfer-fee-summary-pill--in-house" data-channel-summary="in_house">
                <span class="transfer-fee-summary-label">In-House (LTO) Total</span>
                <strong class="transfer-fee-summary-amount" data-summary-total="in_house">&#8369;{{ number_format((float) $inHouse['total'], 2) }}</strong>
                @if(filled($inHouse['payee']))
                    <span class="transfer-fee-summary-sub">{{ $inHouse['payee'] }}</span>
                @endif
            </div>
            @foreach($thirdPartySchedules as $tpSchedule)
                <div class="transfer-fee-summary-pill transfer-fee-summary-pill--third-party" data-channel-summary="third_party" data-provider="{{ $tpSchedule['payee'] }}">
                    <span class="transfer-fee-summary-label">3rd-Party Total</span>
                    <strong class="transfer-fee-summary-amount" data-summary-total="third_party">&#8369;{{ number_format((float) $tpSchedule['total'], 2) }}</strong>
                    <span class="transfer-fee-summary-sub">{{ $tpSchedule['payee'] }}</span>
                </div>
            @endforeach
        </div>
    </div>

    <div class="transfer-acceptance-fees-scroll">
        <table class="transfer-acceptance-fees-table transfer-acceptance-fees-table--in-house" data-fee-channel="in_house">
            <caption>
                <span class="transfer-fee-channel-badge transfer-fee-channel-badge--in-house">In-House (LTO)</span>
                @if(filled($inHouse['payee']))
                    <span class="transfer-fee-channel-meta">Liaison / Payee: <strong>{{ $inHouse['payee'] }}</strong></span>
                @endif
            </caption>
            <thead>
                <tr>
                    <th scope="col">LTO Fee</th>
                    <th scope="col">PNP Fee</th>
                    <th scope="col">Misc Fee</th>
                    <th scope="col">PNP (SOP)</th>
                    <th scope="col">LTO (SOP)</th>
                    <th scope="col">Convenience</th>
                    <th scope="col" class="transfer-acceptance-total">Total Fee</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    @foreach(['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee'] as $field)
                        <td data-fee-field="{{ $field }}">&#8369;{{ number_format((float) ($inHouse[$field] ?? 0), 2) }}</td>
                    @endforeach
                    <td class="transfer-acceptance-total" data-fee-field="total">&#8369;{{ number_format((float) ($inHouse['total'] ?? 0), 2) }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="transfer-acceptance-fees-scroll transfer-acceptance-fees-scroll--separated">
        <table class="transfer-acceptance-fees-table transfer-acceptance-fees-table--third-party" data-fee-channel="third_party">
            <caption>
                <span class="transfer-fee-channel-badge transfer-fee-channel-badge--third-party">3rd-Party</span>
                <span class="transfer-fee-channel-meta">{{ $acceptanceFeeArea }} 3rd-Party Schedule</span>
            </caption>
            <thead>
                <tr>
                    <th scope="col" class="transfer-fee-col-left">Payee / Provider</th>
                    <th scope="col">LTO Fee</th>
                    <th scope="col">Service Fee</th>
                    <th scope="col">Convenience</th>
                    <th scope="col" class="transfer-acceptance-total transfer-acceptance-total--third-party">Total Fee</th>
                </tr>
            </thead>
            <tbody>
                @foreach($thirdPartySchedules as $tpSchedule)
                    <tr data-tp-provider="{{ $tpSchedule['payee'] }}">
                        <td class="transfer-fee-col-left" data-tp-field="payee"><strong>{{ $tpSchedule['payee'] }}</strong></td>
                        <td data-tp-field="lto_fee">&#8369;{{ number_format((float) ($tpSchedule['lto_fee'] ?? 0), 2) }}</td>
                        <td data-tp-field="service_fee">&#8369;{{ number_format((float) ($tpSchedule['service_fee'] ?? 0), 2) }}</td>
                        <td data-tp-field="convenience_fee">&#8369;{{ number_format((float) ($tpSchedule['convenience_fee'] ?? 0), 2) }}</td>
                        <td class="transfer-acceptance-total transfer-acceptance-total--third-party" data-tp-field="total">&#8369;{{ number_format((float) ($tpSchedule['total'] ?? 0), 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
