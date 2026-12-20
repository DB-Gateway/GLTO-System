@php
    $statusClass = match ($transferStatus) {
        \App\Models\AreaTransferRequest::STATUS_ACCEPTED => 'accepted',
        \App\Models\AreaTransferRequest::STATUS_REJECTED => 'rejected',
        \App\Models\AreaTransferRequest::STATUS_CANCELLED => 'cancelled',
        default => 'pending',
    };
@endphp
@if($statusClass === 'rejected')
    <button type="button" class="badge transfer-status-badge transfer-status-rejected" data-static-status-badge data-loading-exempt data-transfer-rejection-reason="{{ $transfer->response_notes }}" aria-label="View transfer rejection reason" title="View rejection reason" style="cursor:pointer;border:0;font:inherit;">Transfer Rejected</button>
    @once
        @push('scripts')
            <script src="{{ asset('js/transfer-rejection-reason.js') }}?v={{ filemtime(public_path('js/transfer-rejection-reason.js')) }}" defer></script>
        @endpush
    @endonce
@else
    <span class="badge transfer-status-badge transfer-status-{{ $statusClass }}">{{ $statusClass === 'accepted' ? 'Transferred' : $transferStatus }}</span>
@endif
