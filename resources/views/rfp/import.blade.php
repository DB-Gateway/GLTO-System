@extends('layouts.app')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
@endpush
@section('content')
@php
    $draft = $draft ?? [];
    $hasDraft = count($draft) > 0 || old('items') !== null;
    $value = fn($key, $default = '') => old($key, $draft[$key] ?? $default);
    $defaultImportArea = $regions[0] ?? 'NCR';
    $selectedArea = $value('from_region', $defaultImportArea);
    $effectiveArea = in_array($selectedArea, $regions, true) ? $selectedArea : $defaultImportArea;
    $selectedBrand = $value('brand');
    $payeeOptions = \App\Services\RfpRates::payees($effectiveArea);
    $thirdPartyPayees = \App\Services\RfpRates::thirdPartyPayees($effectiveArea, $selectedBrand ?: null);
    $selectedPayee = $value('check_pay_to');
    $isRehistroPayee = \App\Services\RfpRates::isThirdPartyPayee($selectedPayee, $effectiveArea, $selectedBrand ?: null);
    $rows = old('items', $draft['items'] ?? []);
    $rows = count($rows) > 0 ? $rows : [['account_number' => '', 'item_description' => '', 'amount' => '']];
@endphp
<div class="rfp-page">
    <div class="rfp-page-heading" style="justify-content: flex-end;"><x-back-link :fallback="route('lto.index')" /></div>
    <div class="rfp-section rfp-section-body">
        <form method="POST" action="{{ route('rfp.import.preview') }}" enctype="multipart/form-data" class="rfp-upload">
            @csrf
            <div><h3>1. Choose a PDF</h3><p>Gateway exports and text based check request forms · PDF only · Maximum 10 MB</p><label for="pdfFile" class="rfp-field-label">Payment request file</label><input type="file" name="pdf_file" id="pdfFile" accept="application/pdf,.pdf" required></div>
            <button class="btn btn-secondary" type="submit">Read PDF</button>
        </form>
    </div>
    @if($hasDraft)
    @if(!empty($draft['import_warning']))<div class="rfp-notice" role="status">{{ $draft['import_warning'] }}</div>@endif
    <form method="POST" action="{{ route('rfp.import.store') }}" id="rfpImportForm">
        @csrf
        <input type="hidden" name="items_json" id="importItemsJson" value="">
        <input type="hidden" name="item_count" id="importItemCount" value="{{ count($rows) }}">
        <div class="rfp-switch-bar"><div><strong>2. Review the request</strong></div><label class="rfp-switch-label" for="importRegistrationSwitch">RFP Registration <span class="rfp-switch"><input type="checkbox" role="switch" id="importRegistrationSwitch" @checked($value('request_type', 'LTO Registration Fees') !== 'LTO Fees - Short Payment')><span class="rfp-switch-track"></span></span></label></div>
        <input type="hidden" name="request_type" id="importRequestType" value="{{ $value('request_type') === 'LTO Fees - Short Payment' ? 'LTO Fees - Short Payment' : 'LTO Registration Fees' }}">
        <div class="rfp-section rfp-section-body">
            <h2 class="rfp-section-title">Form details</h2>
            <div class="rfp-fields">
                <div><label for="importArea">Area <span aria-hidden="true">*</span></label><select name="from_region" id="importArea" class="form-control" required>@if(!in_array($selectedArea, $regions, true))<option value="" selected>Choose area</option>@endif @foreach($regions as $area)<option value="{{ $area }}" @selected($selectedArea === $area)>{{ $area }}</option>@endforeach</select></div>
                <div><label for="importBrand">Brand <span aria-hidden="true">*</span></label><input type="text" name="brand" id="importBrand" list="importBrands" maxlength="80" value="{{ $selectedBrand }}" class="form-control" required placeholder="Choose or enter brand"><datalist id="importBrands">@foreach($brands as $b)<option value="{{ $b }}">@endforeach</datalist></div>
                <div><label for="importDate">Request date <span aria-hidden="true">*</span></label><input type="date" name="requested_date" id="importDate" class="form-control" value="{{ $value('requested_date', now('Asia/Manila')->format('Y-m-d')) }}" min="2000-01-01" max="2099-12-31" required></div>
                <div class="span-2"><label for="importSeriesCode">New automatic series code</label><input type="text" id="importSeriesCode" value="Assigned automatically on save" class="form-control rfp-muted-field" readonly></div>
                <div><label for="importSourceReference">Original PDF series / reference</label><input type="text" name="source_reference" id="importSourceReference" class="form-control" maxlength="255" value="{{ $value('source_reference') }}"></div>
                <div><label for="importTo">To</label><input type="text" id="importTo" class="form-control rfp-muted-field" value="Finance Department" readonly></div>
                <div class="span-2"><label for="importFrom">From</label><input type="text" id="importFrom" class="form-control rfp-muted-field" value="LTO {{ $selectedArea }} Department" readonly></div>
                <div class="span-2"><label for="importPayee">Payee <span aria-hidden="true">*</span></label><select name="check_pay_to" id="importPayee" class="form-control" required><option value="">Choose an LTO area</option>@foreach($payeeOptions as $payee)<option value="{{ $payee }}" @selected($selectedPayee === $payee)>{{ $payee }}</option>@endforeach</select>@if($selectedPayee && !in_array($selectedPayee, $payeeOptions, true))<p class="rfp-hint">PDF payee: {{ $selectedPayee }}. Select one of the ten configured LTO areas.</p>@endif</div>
                <div id="importConvenienceFeeField" @if(!$isRehistroPayee) hidden @endif><label for="importConvenienceFee">Convenience Fee <span aria-hidden="true">*</span></label><input type="text" name="convenience_fee" id="importConvenienceFee" class="form-control" inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,2})?" maxlength="20" value="{{ $value('convenience_fee', '0.00') }}" @disabled(!$isRehistroPayee) @required($isRehistroPayee)></div>
                <div><label for="importMode">Payment mode <span aria-hidden="true">*</span></label><select name="payment_mode" id="importMode" class="form-control" required><option value="Check" @selected($value('payment_mode', 'Check') === 'Check')>Check request</option><option value="Petty Cash" @selected($value('payment_mode') === 'Petty Cash')>Petty cash request</option></select></div>
                <div><label for="importLiason">Liason officer</label><input type="text" name="liaison_officer" id="importLiason" class="form-control" maxlength="255" value="{{ $value('liaison_officer') }}"></div>
                <div class="span-2"><label for="importChannel">Payment channel</label><input type="text" name="payment_channel" id="importChannel" class="form-control" maxlength="255" value="{{ $value('payment_channel') }}"></div>
                <div><label for="importBatch">Batch description</label><input type="text" name="batch_no" id="importBatch" class="form-control" maxlength="100" value="{{ $value('batch_no') }}"></div>
                <div class="span-all"><label for="importPurpose">RE / Purpose</label><textarea name="purpose" id="importPurpose" class="form-control" rows="2" maxlength="2000">{{ $value('purpose') }}</textarea></div>
                <div><label for="importPrepared">Prepared by</label><input type="text" name="prepared_by" id="importPrepared" class="form-control" maxlength="255" value="{{ $value('prepared_by', auth()->user()->name) }}"></div>
                <div><label for="importChecked">Checked by</label><input type="text" name="checked_by" id="importChecked" class="form-control" maxlength="255" value="{{ $value('checked_by') }}"></div><div></div>
                <div><label for="importRequestingApprover">Noted &amp; approved by · Requesting department</label><input type="text" name="requesting_approver" id="importRequestingApprover" class="form-control" maxlength="255" value="{{ $value('requesting_approver') }}"></div>
                <div><label for="importFinanceApprover">Finance department</label><input type="text" name="finance_approver" id="importFinanceApprover" class="form-control" maxlength="255" value="{{ $value('finance_approver') }}"></div>
            </div>
        </div>
        @php
            $rfpImportTablePrefs = is_array(auth()->user()->table_preferences['rfp-import-accounts'] ?? null)
                ? auth()->user()->table_preferences['rfp-import-accounts']
                : [];
            $savedRfpImportTableWidth = is_numeric($rfpImportTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $rfpImportTablePrefs['table_width'])) : null;
            $savedRfpImportTableHeight = is_numeric($rfpImportTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $rfpImportTablePrefs['table_height'])) : null;
        @endphp
        <div class="rfp-section {{ $savedRfpImportTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" @if($savedRfpImportTableWidth !== null) style="--lto-table-width: {{ $savedRfpImportTableWidth }}px;" @endif>
            <div class="rfp-section-body" style="padding-bottom:14px"><div class="rfp-page-heading" style="margin:0"><div><h2 class="rfp-section-title" style="margin-bottom:5px">Account lines &amp; particulars</h2></div><button type="button" id="addImportRow" class="btn btn-secondary btn-sm">+ Add line</button></div></div>
            <div class="table-responsive {{ $savedRfpImportTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedRfpImportTableHeight !== null) style="--lto-table-height: {{ $savedRfpImportTableHeight }}px;" @endif><table class="gls-table rfp-accounts lto-style-table" data-table-key="rfp-import-accounts" data-table-label="Imported RFP lines" data-table-fill-width="true" data-resizable-columns data-resizable-table><thead><tr><th style="width:20%">Account number</th><th>Description / Particulars <span aria-hidden="true">*</span></th><th style="width:20%">Amount (₱) <span aria-hidden="true">*</span></th><th style="width:75px">Actions</th></tr></thead><tbody id="importRows">
                @foreach($rows as $index => $row)<tr><td><input type="text" name="items[{{ $index }}][account_number]" class="form-control" maxlength="80" value="{{ $row['account_number'] ?? '' }}" aria-label="Account number for line {{ $loop->iteration }}"></td><td><input type="text" name="items[{{ $index }}][item_description]" class="form-control description" maxlength="255" value="{{ $row['item_description'] ?? '' }}" aria-label="Description for line {{ $loop->iteration }}" required>
                    @if(!empty($row['unit_snapshot']))
                        <div class="rfp-import-unit-info rfp-hint">
                            @foreach(['brand','branch','customer','cs_no','engine_no','chassis_no','model','plate_assignment','plate_ending_request','plate_request_type','plate_request_value','mv_file_no','address'] as $snapshotKey)
                                @if(isset($row['unit_snapshot'][$snapshotKey]))<input type="hidden" name="items[{{ $index }}][unit_snapshot][{{ $snapshotKey }}]" value="{{ $row['unit_snapshot'][$snapshotKey] }}">@endif
                            @endforeach
                            <strong>Attached vehicle:</strong> {{ $row['unit_snapshot']['cs_no'] ?? '—' }} · {{ $row['unit_snapshot']['model'] ?? '—' }}<br>
                            {{ $row['unit_snapshot']['customer'] ?? '' }}{{ !empty($row['unit_snapshot']['branch']) ? ' · '.$row['unit_snapshot']['branch'] : '' }}<br>
                            Chassis: {{ $row['unit_snapshot']['chassis_no'] ?? '—' }} · Engine: {{ $row['unit_snapshot']['engine_no'] ?? '—' }}
                            @if(in_array($row['unit_snapshot']['plate_request_type'] ?? null, ['special', 'ending'], true) && filled($row['unit_snapshot']['plate_request_value'] ?? null))
                                <br>{{ $row['unit_snapshot']['plate_request_type'] === 'special' ? 'Special plate request' : 'Plate ending request' }}: {{ $row['unit_snapshot']['plate_request_value'] }}
                            @endif
                        </div>
                    @endif
                </td><td><input type="number" name="items[{{ $index }}][amount]" class="form-control import-line-amount" min="0.01" max="99999999.99" step="0.01" value="{{ $row['amount'] ?? '' }}" aria-label="Amount for line {{ $loop->iteration }}" required></td><td><button type="button" class="rfp-remove" aria-label="Remove line {{ $loop->iteration }}">Remove</button></td></tr>@endforeach
            </tbody></table></div>
            <div class="rfp-total-bar" aria-live="polite"><div><span class="rfp-field-label">Amount in words</span><p class="rfp-amount-words" id="importAmountWords"></p></div><div style="text-align:right"><span class="rfp-field-label">Total imported amount</span><strong id="importTotal">₱0.00</strong></div></div>
        </div>
        <div class="rfp-actions" style="justify-content:flex-end"><x-back-link :fallback="route('lto.index')">Cancel</x-back-link><button type="submit" class="btn btn-primary">Save imported RFP</button></div>
    </form>
    @endif
</div>
@endsection
@push('scripts')
@if($hasDraft)
<script>
(() => {
    const rows = document.getElementById('importRows'), areaRates = {{ Js::from($areaRates) }}, area = document.getElementById('importArea'), payee = document.getElementById('importPayee');
    const payeesByArea = {{ Js::from($payeesByArea ?? []) }};
    const thirdPartyPayeesByArea = {{ Js::from($thirdPartyPayeesByArea ?? []) }};
    let thirdPartyPayees = {{ Js::from($thirdPartyPayees ?? ['REHISTRO PH']) }};
    const isThirdPartyPayeeValue = value => {
        const normalized = String(value ?? '').trim().toUpperCase();
        return normalized === 'REHISTRO PH' || normalized.includes('REHISTRO') || (Array.isArray(thirdPartyPayees) && thirdPartyPayees.some(item => String(item ?? '').trim().toUpperCase() === normalized));
    };
    const convenienceFee = document.getElementById('importConvenienceFee'), convenienceFeeField = document.getElementById('importConvenienceFeeField');
    const amountWords = number => {
        const ones = ['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'], tens = ['', '', 'twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
        if (number < 20) return ones[number];
        if (number < 100) return tens[Math.floor(number / 10)] + (number % 10 ? ' ' + ones[number % 10] : '');
        if (number < 1000) return ones[Math.floor(number / 100)] + ' hundred' + (number % 100 ? ' ' + amountWords(number % 100) : '');
        for (const [value, label] of [[1e12,'trillion'],[1e9,'billion'],[1e6,'million'],[1000,'thousand']]) { if (number >= value) return amountWords(Math.floor(number / value)) + ' ' + label + (number % value ? ' ' + amountWords(number % value) : ''); }
    };
    function recalc() {
        const subtotalCents = [...rows.querySelectorAll('.import-line-amount')].reduce((total, field) => total + Math.round(Math.max(0, Number(field.value) || 0) * 100), 0);
        const convenienceCents = convenienceFee.disabled ? 0 : Math.round(Math.max(0, Number(convenienceFee.value) || 0) * 100);
        const cents = subtotalCents + convenienceCents;
        document.getElementById('importTotal').textContent = '₱' + (cents / 100).toLocaleString('en-PH', {minimumFractionDigits:2,maximumFractionDigits:2});
        const centavos = cents % 100;
        const fraction = centavos ? ` AND ${String(centavos).padStart(2, '0')}/100` : '';
        document.getElementById('importAmountWords').textContent = `${amountWords(Math.floor(cents / 100)).toUpperCase()}${fraction} PESOS`;
        document.getElementById('addImportRow').disabled = rows.children.length >= 1000;
        document.getElementById('importItemCount').value = rows.children.length;
        [...rows.children].forEach((row, index) => { row.querySelectorAll('input').forEach(input => { input.name = input.name.replace(/items\[\d+\]/, 'items[' + index + ']'); input.setAttribute('aria-label', (input.name.includes('account_number') ? 'Account number' : input.name.includes('item_description') ? 'Description' : 'Amount') + ' for line ' + (index + 1)); }); row.querySelector('.rfp-remove').disabled = rows.children.length === 1; row.querySelector('.rfp-remove').setAttribute('aria-label', 'Remove line ' + (index + 1)); });
    }
    rows.addEventListener('input', recalc);
    function syncConvenienceFee() {
        const isRehistro = isThirdPartyPayeeValue(payee.value);
        convenienceFeeField.hidden = !isRehistro;
        convenienceFee.disabled = !isRehistro;
        convenienceFee.required = isRehistro;
        recalc();
    }
    payee.addEventListener('change', syncConvenienceFee);
    convenienceFee.addEventListener('input', recalc);
    rows.addEventListener('click', event => { const button = event.target.closest('.rfp-remove'); if (button && rows.children.length > 1) { button.closest('tr').remove(); recalc(); } });
    document.getElementById('addImportRow').addEventListener('click', () => { if (rows.children.length >= 1000) return; const newRow = rows.firstElementChild.cloneNode(true); newRow.querySelectorAll('.rfp-import-unit-info').forEach(element => element.remove()); newRow.querySelectorAll('input').forEach(input => input.value = ''); rows.appendChild(newRow); recalc(); newRow.querySelector('input').focus(); });
    document.getElementById('importRegistrationSwitch').addEventListener('change', event => { document.getElementById('importRequestType').value = event.target.checked ? 'LTO Registration Fees' : 'LTO Fees - Short Payment'; });
    let seriesRequest;
    async function updateSeries() {
        if (seriesRequest) seriesRequest.abort(); seriesRequest = new AbortController();
        const output = document.getElementById('importSeriesCode'), brand = document.getElementById('importBrand').value.trim(), date = document.getElementById('importDate').value;
        output.value = 'Assigned automatically on save';
        if (!brand || !area.value || !date) return;
        const url = new URL({{ Js::from(route('rfp.series')) }}); url.searchParams.set('brand', brand); url.searchParams.set('from_region', area.value); url.searchParams.set('requested_date', date);
        try { const response = await fetch(url, {headers:{Accept:'application/json'}, signal:seriesRequest.signal}); if (response.ok) { const data = await response.json(); output.value = data.request_series_code || 'Assigned automatically on save'; } } catch (error) { if (error.name !== 'AbortError') output.value = 'Assigned automatically on save'; }
    }
    area.addEventListener('change', () => {
        const areaPayees = Array.isArray(payeesByArea[area.value]) ? payeesByArea[area.value] : [];
        if (areaPayees.length > 0) {
            const currentPayee = payee.value;
            payee.replaceChildren(new Option('Choose an LTO area', ''), ...areaPayees.map(name => new Option(name, name)));
            if (areaPayees.includes(currentPayee)) payee.value = currentPayee;
        }
        if (Array.isArray(thirdPartyPayeesByArea[area.value])) {
            thirdPartyPayees = thirdPartyPayeesByArea[area.value];
        }
        const rate = areaRates[area.value];
        if (rate) { payee.value = rate.payee; document.getElementById('importLiason').value = rate.liaison; document.getElementById('importChannel').value = rate.payment_channel; }
        else payee.value = '';
        document.getElementById('importFrom').value = area.value ? 'LTO ' + area.value + ' Department' : '';
        syncConvenienceFee();
        updateSeries();
    });
    ['importBrand','importDate'].forEach(id => document.getElementById(id).addEventListener('change', updateSeries));
    document.getElementById('rfpImportForm').addEventListener('submit', () => {
        const items = [...rows.children].map(row => {
            const item = {};
            row.querySelectorAll('input[name]').forEach(input => {
                const snapshotKey = input.name.match(/\[unit_snapshot\]\[([^\]]+)\]$/);
                const field = input.name.match(/\[(account_number|item_description|amount)\]$/);
                if (snapshotKey) { item.unit_snapshot ||= {}; item.unit_snapshot[snapshotKey[1]] = input.value; }
                else if (field) item[field[1]] = input.value;
            });
            return item;
        });
        document.getElementById('importItemsJson').value = JSON.stringify(items);
        document.getElementById('importItemCount').value = items.length;
        rows.querySelectorAll('input[name]').forEach(input => input.disabled = true);
    });
    syncConvenienceFee(); updateSeries();
})();
</script>
@endif
@endpush
