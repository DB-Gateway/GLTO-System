@php
    $activeTransfer = $target->activeTransferRequest;
@endphp

@if($activeTransfer || $target->transfer_status === \App\Models\AreaTransferRequest::STATUS_AWAITING_APPROVAL)
    <span class="badge" data-static-status-badge data-loading-exempt style="background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a; font-weight: 700; padding: 5px 10px; font-size: 12px; border-radius: 4px; cursor: default;">
        &#8644; Transfer awaiting approval: {{ $activeTransfer?->from_area ?? $target->transfer_from_area }} &rarr; {{ $activeTransfer?->to_area ?? $target->transfer_to_area }}
        @if($activeTransfer?->request_series_code)
            <span style="font-family: monospace; font-size: 11px; margin-left: 4px; background: rgba(0,0,0,0.06); padding: 1px 4px; border-radius: 3px;">
                ({{ $activeTransfer->request_series_code }})
            </span>
        @endif
    </span>
@endif
