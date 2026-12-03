@php
    $feeValues = $feeValues ?? [];
    $plateRequestType = is_scalar($feeValues['item_name'] ?? null) ? (string) $feeValues['item_name'] : '';
    if (! in_array($plateRequestType, ['Regular Plate Request', 'Special Plate Request'], true)) $plateRequestType = '';
    $plateNumber = is_scalar($feeValues['plate_number'] ?? null) ? (string) $feeValues['plate_number'] : '';
    $feeAmount = is_scalar($feeValues['amount'] ?? null) ? (string) $feeValues['amount'] : '';
@endphp
<tr data-composer-short-payment data-table-row-key="plate-request:{{ $feeIndex }}" data-record-id="{{ $feeValues['lto_record_id'] ?? '' }}">
    <td data-lto-column-key="vehicle-customer"><select name="short_payments[{{ $feeIndex }}][lto_record_id]" class="form-control" required aria-label="Vehicle for plate request" data-composer-fee-unit data-composer-shared-field>
        <option value="">Choose vehicle</option>
        @foreach($composerRecords as $feeUnit)
            <option value="{{ $feeUnit->id }}" @selected((string) ($feeValues['lto_record_id'] ?? '') === (string) $feeUnit->id)>{{ $feeUnit->cs_no }} · {{ $feeUnit->customer }}</option>
        @endforeach
    </select></td>
    <td data-lto-column-key="plate-request-type">
        <select name="short_payments[{{ $feeIndex }}][item_name]" class="form-control" required aria-label="Plate request type" data-composer-plate-request-type data-composer-short-type data-composer-shared-field>
            <option value="">Choose plate request type</option>
            <option value="Regular Plate Request" @selected($plateRequestType === 'Regular Plate Request')>Plate Ending</option>
            <option value="Special Plate Request" @selected($plateRequestType === 'Special Plate Request')>Special Plate</option>
        </select>
    </td>
    <td data-lto-column-key="plate-details"><div data-composer-plate-field @if(!$plateRequestType) hidden @endif>
        <input type="text" name="short_payments[{{ $feeIndex }}][plate_number]" class="form-control" value="{{ $plateNumber }}" maxlength="{{ $plateRequestType === 'Regular Plate Request' ? 1 : 255 }}" inputmode="{{ $plateRequestType === 'Regular Plate Request' ? 'numeric' : 'text' }}" @if($plateRequestType === 'Regular Plate Request') pattern="[0-9]" @endif placeholder="{{ $plateRequestType === 'Regular Plate Request' ? '0–9' : 'Enter special plate details' }}" aria-label="Plate details" @disabled(!$plateRequestType) data-composer-plate-number data-composer-shared-field>
    </div></td>
    <td data-lto-column-key="amount"><input type="text" name="short_payments[{{ $feeIndex }}][amount]" class="form-control" value="{{ $feeAmount }}" inputmode="decimal" maxlength="11" placeholder="0.00" required aria-label="Plate request amount" data-composer-short-amount data-composer-shared-field></td>
    <td data-lto-column-key="actions"><button type="button" class="btn btn-primary btn-sm" data-remove-composer-fee aria-label="Remove plate request">Remove</button></td>
</tr>
