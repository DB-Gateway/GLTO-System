@if(!empty($step['customer_transmittal']['items']))
    <dl class="rfp-requirements-checklist" aria-label="{{ auth()->user()->transmittalLabel() }} progress" style="display:flex;flex-direction:column;gap:6px;">
        @foreach($step['customer_transmittal']['items'] as $transmittalItem)
            @php
                $isYes = !empty($transmittalItem['completed']);
            @endphp
            <div style="display:block;padding:0;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:6px 10px;border:1px solid #e2e8f0;border-radius:6px;background:#f8fafc;font-weight:700;">
                    <dt style="color:#1e293b;font-weight:700;">{{ $transmittalItem['label'] }}</dt>
                    <dd style="margin:0;font-weight:700;color:{{ $isYes ? '#16a34a' : '#dc2626' }};">{{ $isYes ? 'Yes' : 'No' }}</dd>
                </div>
                @if($isYes && !empty($transmittalItem['completed_at']))
                    <div style="font-size:10px;font-weight:500;color:#16a34a;margin:3px 0 0 2px;">{{ $transmittalItem['completed_at'] }}</div>
                @endif
            </div>
        @endforeach
    </dl>
@endif
