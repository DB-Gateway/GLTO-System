@php
    $hasOriginalCr = (bool) $record->has_original_cr;
    $isCompleted = $record->hasBankTransmittalCompleted();
    $iconOnly = $iconOnly ?? false;
    $canConfirmReceipt = $record->canConfirmCncTransmittalReceipt();
    $canConfirm = auth()->user()->can('confirm-bank-transmittal')
        && $hasOriginalCr
        && ($isCompleted || $canConfirmReceipt);
    $isLockedAwaitingSignedTransmittal = auth()->user()->can('confirm-bank-transmittal')
        && $hasOriginalCr
        && !$isCompleted
        && !$canConfirmReceipt;
    $compact = $compact ?? false;
    $reloadOnSave = $reloadOnSave ?? (!$compact && !$iconOnly);
    $term = $term ?? 'Bank/Company Transmittal';
    $cncSignedForm = $record->cncSignedTransmittal();
    $batchUrl = route('customer-transmittals.bank-transmittal.batch');
@endphp
@if($canConfirm)
    @if($iconOnly)
        <span class="bank-transmittal-actions bank-transmittal-actions--icon"
              data-bank-transmittal-control
              data-transmittal-term="{{ $term }}"
              data-icon-only="true"
              data-record-id="{{ $record->id }}"
              data-vehicle-cs="{{ $record->cs_no }}"
              data-vehicle-customer="{{ $record->customer_name ?? '' }}"
              data-transmittal-ref="{{ $cncSignedForm?->reference() ?? '' }}"
              data-update-url="{{ route('lto.bank-transmittal.update', $record) }}"
              data-batch-url="{{ $batchUrl }}"
              data-completed="{{ $isCompleted ? 'true' : 'false' }}"
              @if($reloadOnSave) data-reload-on-save="true" @endif>
            <button type="button" class="unified-icon-action bank-transmittal-icon-btn bank-transmittal-icon-btn--confirm {{ $isCompleted ? 'is-confirmed-yes' : '' }}"
                data-confirm-bank-transmittal
                data-confirmed="{{ $isCompleted ? 'true' : 'false' }}"
                role="switch"
                aria-checked="{{ $isCompleted ? 'true' : 'false' }}"
                aria-haspopup="dialog"
                title="{{ $isCompleted ? 'Undo' : 'Confirm' }} {{ $term }} for vehicle {{ $record->cs_no }}"
                aria-label="{{ $term }} for vehicle {{ $record->cs_no }}">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 12 3 3 5-6"/><circle cx="12" cy="12" r="9"/></svg>
            </button>
            <span data-bank-transmittal-status role="status" aria-live="polite" class="unified-sr-only" hidden></span>
        </span>
    @else
        <div class="physical-plate-actions bank-transmittal-actions {{ $compact ? 'bank-transmittal-actions--compact' : '' }}"
             data-bank-transmittal-control
             data-transmittal-term="{{ $term }}"
             data-record-id="{{ $record->id }}"
             data-vehicle-cs="{{ $record->cs_no }}"
             data-vehicle-customer="{{ $record->customer_name ?? '' }}"
             data-transmittal-ref="{{ $cncSignedForm?->reference() ?? '' }}"
             data-update-url="{{ route('lto.bank-transmittal.update', $record) }}"
             data-batch-url="{{ $batchUrl }}"
             data-completed="{{ $isCompleted ? 'true' : 'false' }}"
             @if($reloadOnSave) data-reload-on-save="true" @endif
             style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;{{ $compact ? 'margin-top:4px;' : '' }}">
            <button type="button" class="btn btn-primary btn-sm {{ $isCompleted ? 'is-confirmed-yes' : '' }}"
                data-confirm-bank-transmittal
                data-confirmed="{{ $isCompleted ? 'true' : 'false' }}"
                aria-label="{{ $isCompleted ? $term.' confirmed' : 'Confirm completed '.$term }} for vehicle {{ $record->cs_no }}"
                @if($isCompleted)
                    disabled
                    title="{{ $term }} is already confirmed"
                @else
                    aria-haspopup="dialog"
                    title="Confirm {{ $term }} for vehicle {{ $record->cs_no }}"
                @endif>
                {{ $isCompleted ? 'Yes' : 'Confirm' }}
            </button>
            <button type="button" class="btn btn-secondary btn-sm"
                data-undo-bank-transmittal
                aria-haspopup="dialog"
                aria-label="Undo completed {{ $term }} for vehicle {{ $record->cs_no }}"
                @if(!$isCompleted) hidden @endif>
                Undo
            </button>
            <span data-bank-transmittal-status role="status" aria-live="polite" style="font-size:11px;color:#64748b;" hidden></span>
        </div>
    @endif
    @pushOnce('styles', 'customer-transmittal-css')
        <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
    @endPushOnce
    @pushOnce('scripts', 'bank-transmittal-confirmation-js')
        <script src="{{ asset('js/bank-transmittal-confirmation.js') }}?v={{ filemtime(public_path('js/bank-transmittal-confirmation.js')) }}" defer></script>
    @endPushOnce
@elseif($isLockedAwaitingSignedTransmittal && !$iconOnly)
    <div class="bank-transmittal-locked {{ $compact ? 'bank-transmittal-actions--compact' : '' }}"
         data-bank-transmittal-locked="true"
         style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;{{ $compact ? 'margin-top:4px;' : '' }}">
        <span class="badge"
              title="{{ $term }} confirmation is locked until LTO uploads the signed transmittal file."
              style="display:inline-flex;align-items:center;gap:5px;background:#f8fafc;color:#64748b;border:1px dashed #cbd5e1;padding:5px 10px;font-size:11.5px;font-weight:600;cursor:not-allowed;">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>
            Locked · Awaiting Signed Transmittal
        </span>
    </div>
@endif
