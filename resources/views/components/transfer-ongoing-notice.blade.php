@props(['target'])
@php
    $ongoingTransfer = $target->unresolvedTransferRequest();
    $hasOngoingTransfer = $target->isAwaitingTransfer();
    $canViewOngoingTransfer = $ongoingTransfer && auth()->user()?->can('view-area-transfers');
@endphp
@if($hasOngoingTransfer)
    <div class="transfer-ongoing-notice no-print" role="alert" data-transfer-ongoing-notice>
        <div>
            <strong>This is an ongoing transfer.</strong>
            <p>RFP submission is paused until the transfer is approved or cancelled.{{ $ongoingTransfer?->isRejected() ? ' Review the rejection reason to fix and continue, or cancel the transfer.' : ' The receiving area is reviewing the transfer request.' }}</p>
        </div>
        @if($canViewOngoingTransfer)
            <a href="{{ route('transfers.show', $ongoingTransfer) }}{{ $ongoingTransfer->isRejected() ? '#transfer-reason' : '' }}" class="btn btn-secondary">View transfer</a>
        @endif
    </div>
@endif
