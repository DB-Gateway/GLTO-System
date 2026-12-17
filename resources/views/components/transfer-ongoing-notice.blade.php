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
            <p>RFP submission paused while transfer is pending.</p>
        </div>
        @if($canViewOngoingTransfer)
            <a href="{{ \App\Support\UnifiedShowUrl::forTransfer($ongoingTransfer, $target instanceof \App\Models\LtoRecord ? $target : null, auth()->user(), hash: $ongoingTransfer->isRejected() ? '#transfer-reason' : '#section-transfer') }}" class="btn btn-secondary">View transfer</a>
        @endif
    </div>
@endif
