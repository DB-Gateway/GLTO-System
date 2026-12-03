@php
    $statusClass = match ($transferStatus) {
        \App\Models\AreaTransferRequest::STATUS_ACCEPTED => 'accepted',
        \App\Models\AreaTransferRequest::STATUS_REJECTED => 'rejected',
        \App\Models\AreaTransferRequest::STATUS_CANCELLED => 'cancelled',
        default => 'pending',
    };
@endphp
<span class="badge transfer-status-badge transfer-status-{{ $statusClass }}">{{ $statusClass === 'accepted' ? 'Transferred' : $transferStatus }}</span>
