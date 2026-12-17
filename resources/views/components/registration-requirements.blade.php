@if(!empty($step['checklist_items']))
    <dl class="rfp-requirements-checklist" aria-label="{{ $step['title'] ?? 'Step checklist' }}" style="display:flex;flex-direction:column;gap:6px;">
        @foreach($step['checklist_items'] as $checkItem)
            @php
                $isYes = !empty($checkItem['completed']);
            @endphp
            <div style="display:block;padding:0;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:6px 10px;border:1px solid #e2e8f0;border-radius:6px;background:#f8fafc;font-weight:700;">
                    <dt style="color:#1e293b;font-weight:700;">{{ $checkItem['label'] }}</dt>
                    <dd style="margin:0;font-weight:700;color:{{ $isYes ? '#16a34a' : '#dc2626' }};">{{ $isYes ? 'Yes' : 'No' }}</dd>
                </div>
                @if($isYes && !empty($checkItem['completed_at']))
                    <div style="font-size:10px;font-weight:500;color:#16a34a;margin:3px 0 0 2px;">{{ $checkItem['completed_at'] }}</div>
                @endif
            </div>
        @endforeach
    </dl>
@endif
@if(!empty($step['requirements']))
    <dl class="rfp-requirements-checklist" aria-label="Registration requirements" style="display:flex;flex-direction:column;gap:6px;">
        @foreach($step['requirements'] as $label => $value)
            @php
                $valueColor = match ($value) {
                    'Yes' => '#16a34a',
                    'No' => '#dc2626',
                    default => null,
                };
                $requirementDate = $step['requirement_dates'][$label] ?? null;
            @endphp
            <div style="display:block;padding:0;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:6px 10px;border:1px solid #e2e8f0;border-radius:6px;background:#f8fafc;font-weight:700;">
                    <dt style="color:#1e293b;font-weight:700;">{{ $label }}</dt>
                    <dd style="margin:0;font-weight:700;@if($valueColor) color:{{ $valueColor }};@endif">{{ $value }}</dd>
                </div>
                @if($value === 'Yes' && !empty($requirementDate))
                    <div style="font-size:10px;font-weight:500;color:#16a34a;margin:3px 0 0 2px;">{{ $requirementDate }}</div>
                @endif
            </div>
        @endforeach
    </dl>
@endif
@include('components.customer-transmittal-timeline', ['step' => $step])
@if(!empty($step['dealer_transfer']))
    <div class="dealer-transfer-summary">
        <strong>{{ $step['dealer_transfer']['title'] }}</strong>
        <p>{{ $step['dealer_transfer']['details'] }}</p>
    </div>
@endif
