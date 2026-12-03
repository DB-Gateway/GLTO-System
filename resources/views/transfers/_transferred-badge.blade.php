@if($target->transfer_status === 'Transferred' && !$target->activeTransferRequest)
    <span class="badge" style="background-color: #dbeafe; color: #1e40af; border: 1px solid #bfdbfe; font-weight: 700; padding: 5px 10px; font-size: 12px; border-radius: 4px;">
        &#10003; Transferred from {{ $target->transfer_from_area }}
        @if($target->request_series_code)
            <span style="font-family: monospace; font-size: 11px; margin-left: 4px;">
                ({{ $target->request_series_code }})
            </span>
        @endif
    </span>
@endif
