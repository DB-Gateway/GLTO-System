@php
    $plateAvailable = (bool) $plateRecord->has_physical_plate;
    $mayConfirmPlate = ($allowPlateUpdate ?? true) && auth()->user()->can('manage-vehicle-records') && !$plateRecord->isAwaitingTransfer() && !$plateRecord->isReadOnlyReturnedTransferFor(auth()->user());
@endphp
<div class="physical-plate-actions" data-saved-physical-plate
    @if($mayConfirmPlate) data-update-url="{{ route('lto.physical-plate.update', $plateRecord) }}" @endif>
    @if($mayConfirmPlate)
        <button type="button" class="btn btn-primary btn-sm {{ $plateAvailable ? 'is-confirmed-yes' : '' }}" data-confirm-physical-plate data-confirmed="{{ $plateAvailable ? 'true' : 'false' }}" aria-haspopup="dialog" aria-label="Confirm physical plate availability for vehicle {{ $plateRecord->cs_no }}" @if($plateAvailable) title="Physical plate availability is already saved" @endif @disabled($plateAvailable)>{{ $plateAvailable ? 'Yes' : 'Confirm' }}</button>
        <button type="button" class="btn btn-secondary btn-sm" data-undo-physical-plate aria-label="Undo physical plate availability for vehicle {{ $plateRecord->cs_no }}" @if(!$plateAvailable) hidden @endif>Undo</button>
    @endif
    <span data-physical-plate-value>@if(!$mayConfirmPlate){{ $plateAvailable ? 'Yes' : 'Pending' }}@endif</span>
    <span data-physical-plate-status role="status" aria-live="polite" hidden></span>
</div>
@once
    @push('scripts')
        <script src="{{ asset('js/physical-plate-confirmation.js') }}?v={{ filemtime(public_path('js/physical-plate-confirmation.js')) }}" defer></script>
    @endpush
@endonce
