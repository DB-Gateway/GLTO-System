@props(['target'])
@php
    $ongoingTransfer = $target->unresolvedTransferRequest();
    $hasOngoingTransfer = $target->isAwaitingTransfer();
    $canViewOngoingTransfer = $ongoingTransfer && auth()->user()?->can('view-area-transfers');
    $canCancelOngoingTransfer = $ongoingTransfer
        && $ongoingTransfer->isAwaitingApproval()
        && $ongoingTransfer->canBeCancelledBy(auth()->user());
@endphp
@if($hasOngoingTransfer)
    <div class="transfer-ongoing-notice no-print" role="alert" data-transfer-ongoing-notice>
        <div>
            <strong>This is an ongoing transfer.</strong>
            <p>RFP submission paused while transfer is pending.</p>
        </div>
        @if($canViewOngoingTransfer)
            <a href="{{ \App\Support\UnifiedShowUrl::forTransfer($ongoingTransfer, $target instanceof \App\Models\LtoRecord ? $target : null, auth()->user(), hash: $ongoingTransfer->isRejected() ? '#transfer-reason' : '#section-transfer') }}" class="btn btn-secondary">View transfer</a>
        @endif
        @if($canCancelOngoingTransfer)
            <form method="POST" action="{{ route('transfers.cancel', $ongoingTransfer) }}" data-confirm="Cancel this transfer? RFP registration will be available again for the origin area." data-confirm-title="Cancel transfer" data-confirm-accept="Cancel transfer" data-confirm-tone="warning">
                @csrf
                <button type="submit" class="btn btn-secondary">Cancel transfer</button>
            </form>
        @endif
    </div>
@endif
