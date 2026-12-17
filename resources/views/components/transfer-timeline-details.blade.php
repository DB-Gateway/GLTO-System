@if(!empty($step['transfer_context']))
    @php
        $transferContext = $step['transfer_context'];
    @endphp
    <div class="transfer-timeline-context {{ ($step['transfer_rejected'] ?? false) ? 'transfer-timeline-context-rejected' : '' }}" style="margin-top:10px;padding:12px;border:1px solid {{ ($step['transfer_rejected'] ?? false) ? '#fecaca' : '#e2e8f0' }};border-radius:8px;background:{{ ($step['transfer_rejected'] ?? false) ? '#fff7f7' : '#f8fafc' }};font-size:12px;line-height:1.6;overflow-wrap:anywhere;">
        <strong>{{ $transferContext['outcome'] }}</strong>
        @if(!empty($transferContext['requested_at']))<div>Requested: {{ $transferContext['requested_at'] }}</div>@endif
        @if(!empty($transferContext['reviewed_at']))<div>Reviewed: {{ $transferContext['reviewed_at'] }}</div>@endif
        @if(($transferContext['outcome'] ?? '') === 'Cancelled' && filled($transferContext['remarks'] ?? null))
            <div style="margin-top:8px;"><strong>Cancellation remarks</strong><p style="margin:3px 0 0;white-space:pre-wrap;">{{ $transferContext['remarks'] }}</p></div>
        @endif
        @if(filled($transferContext['reason'] ?? null))
            <div style="margin-top:8px;"><strong>{{ ($step['transfer_rejected'] ?? false) ? 'Rejection reason' : 'Decision remarks' }}</strong><p style="margin:3px 0 0;white-space:pre-wrap;">{{ $transferContext['reason'] }}</p></div>
        @endif
        @if(!empty($transferContext['documents']))
            <div style="margin-top:8px;"><strong>Attachments ({{ count($transferContext['documents']) }})</strong></div>
        @endif
    </div>
@endif
@foreach($step['transfer_history'] ?? [] as $transferHistoryStep)
    <div class="transfer-history-milestone" style="margin-top:10px;">
        <strong style="font-size:12px;">Transfer step {{ $transferHistoryStep['step_number'] ?? $loop->iteration }}: {{ $transferHistoryStep['title'] }}</strong>
        @include('components.transfer-timeline-details', ['step' => $transferHistoryStep])
    </div>
@endforeach
