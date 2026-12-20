@php
    $hasOriginalCr = $originalCrAvailable ?? (bool) $crRecord?->has_original_cr;
    $isRfpOriginalCr = isset($originalCrRequestUrl);
    $originalCrUrl = $originalCrRequestUrl ?? route('lto.original-cr.update', $crRecord);
    $mayConfirmOriginalCr = ($allowCrUpdate ?? true) && filled($originalCrUrl) && auth()->user()->can('manage-vehicle-records') && !$crRecord?->isAwaitingTransfer() && !($crRecord?->isReadOnlyReturnedTransferFor(auth()->user()) ?? false);
    $originalCrLocked = $originalCrRequestLocked ?? false;
    $originalCrConfirmationLocked = !$isRfpOriginalCr && $originalCrLocked && !($originalCrTransmittalFiled ?? false);
    $originalCrUndoLocked = $isRfpOriginalCr ? (bool) ($originalCrTransmittalFiled ?? false) : $originalCrLocked;
    $originalCrLockMessage = 'Choose Undo Request to change Original CR copy confirmation.';
@endphp
<div class="physical-plate-actions" data-saved-original-cr data-original-cr-confirmed="{{ $hasOriginalCr ? 'true' : 'false' }}"
    @if($mayConfirmOriginalCr) data-update-url="{{ $originalCrUrl }}" @endif
    @if($originalCrLocked) data-original-cr-request-locked="true" @endif
    data-original-cr-transmittal-filed="{{ ($originalCrTransmittalFiled ?? false) ? 'true' : 'false' }}">
    @if($mayConfirmOriginalCr || $isRfpOriginalCr)
        <button type="button" class="btn btn-primary btn-sm {{ $hasOriginalCr ? 'is-confirmed-yes' : '' }}" data-confirm-original-cr data-confirmed="{{ $hasOriginalCr ? 'true' : 'false' }}" aria-haspopup="dialog"
            @unless($isRfpOriginalCr) aria-label="Confirm Original CR copy for vehicle {{ $crRecord->cs_no }}" @endunless
            @if($hasOriginalCr) title="Original CR copy confirmation is already saved" @elseif($originalCrConfirmationLocked) title="{{ $originalCrLockMessage }}" @endif
            @disabled(!$mayConfirmOriginalCr || $hasOriginalCr || $originalCrConfirmationLocked)>{{ $hasOriginalCr ? 'Yes' : 'Confirm' }}</button>
    @endif
    @if($mayConfirmOriginalCr)
        <button type="button" class="btn btn-secondary btn-sm" data-undo-original-cr aria-label="Undo Original CR copy{{ $crRecord ? ' for vehicle '.$crRecord->cs_no : '' }}" @if(!$hasOriginalCr || $originalCrUndoLocked) hidden @endif @disabled($originalCrUndoLocked)>Undo</button>
    @endif
    @unless($isRfpOriginalCr)
        <span data-original-cr-value role="status">@if(!$mayConfirmOriginalCr){{ $hasOriginalCr ? 'Yes' : 'Pending' }}@endif</span>
    @endunless
    <span data-original-cr-status role="status" aria-live="polite" hidden></span>
</div>
@once
    @push('scripts')
        <script src="{{ asset('js/original-cr-confirmation.js') }}?v={{ filemtime(public_path('js/original-cr-confirmation.js')) }}" defer></script>
    @endpush
@endonce
