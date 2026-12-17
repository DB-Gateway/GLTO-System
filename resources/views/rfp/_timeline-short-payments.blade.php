@if(!empty($shortPayments) && count($shortPayments) > 0)
    <div class="timeline-short-payments-wrap" style="margin-top: 10px; border-top: 1px dashed #e2e8f0; padding-top: 10px;">
        @foreach($shortPayments as $spGroup)
            @php
                $spCompleted = !empty($spGroup['is_paid']) && !in_array($spGroup['status'] ?? '', ['Cancelled', 'Rejected', 'For Short Payment', 'Pending'], true);
            @endphp
            <div style="margin-bottom: 6px; padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 6px; background: #f8fafc; font-size: 11.5px; font-weight: 700; color: #1e293b; display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                <span>Short Payment</span>
                @if($spCompleted)
                    <span class="badge" style="background:#dcfce7; color:#166534; font-size:9.5px; padding:1px 5px;">Completed</span>
                @else
                    <span class="badge" style="background:#f1f5f9; color:#64748b; font-size:9.5px; padding:1px 5px;">Pending</span>
                @endif
            </div>
        @endforeach
    </div>
@endif
