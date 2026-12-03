<section class="table-card transfer-reason-card transfer-request-reason-card" id="transfer-request-reason" aria-labelledby="transferRequestReasonTitle">
    <h2 id="transferRequestReasonTitle">Transfer reason / instructions</h2>
    <p class="transfer-reason-text">{{ filled($transfer->transfer_notes) ? $transfer->transfer_notes : 'No transfer reason or instructions were provided.' }}</p>
</section>

@php($rejectedCancellation = collect($transfer->undo_history ?? [])->last(fn ($entry) => ($entry['action'] ?? null) === 'cancel_rejected' && empty($entry['undone_at'])))
@if($transfer->isRejected() || $rejectedCancellation)
    <section class="table-card transfer-reason-card transfer-reason-rejected" id="transfer-reason" aria-labelledby="transferReasonTitle">
        <h2 id="transferReasonTitle">Rejection reason</h2>
        <p class="transfer-reason-text">{{ filled($transfer->response_notes) ? $transfer->response_notes : 'No rejection reason was provided.' }}</p>
        @if($transfer->responded_at)
            <div class="transfer-reason-meta">{{ $transfer->respondedBy?->name ?: 'Area supervisor' }} &middot; {{ $transfer->responded_at->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A') }}</div>
        @endif
        @if($transfer->isRejected())
            @include('transfers._rejection-resolution')
        @endif
    </section>
@elseif(filled($transfer->response_notes))
    <section class="table-card transfer-reason-card" id="transfer-reason" aria-labelledby="transferReasonTitle">
        <h2 id="transferReasonTitle">{{ $transfer->isCancelled() ? 'Cancellation reason' : 'Decision remarks' }}</h2>
        <p class="transfer-reason-text">{{ $transfer->response_notes }}</p>
    </section>
@endif

@if($rejectedCancellation)
    <section class="table-card transfer-reason-card" aria-labelledby="transferCancellationTitle">
        <h2 id="transferCancellationTitle">Transfer cancelled</h2>
        <p class="transfer-reason-text">{{ $rejectedCancellation['reason'] }}</p>
        <div class="transfer-reason-meta">{{ $rejectedCancellation['cancelled_by_name'] }} &middot; {{ \Carbon\Carbon::parse($rejectedCancellation['cancelled_at'])->timezone('Asia/Manila')->format('M d, Y · g:i A') }}</div>
    </section>
@endif

