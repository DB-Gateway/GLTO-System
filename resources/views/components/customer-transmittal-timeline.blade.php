@if(!empty($step['customer_transmittal']))
    @php
        $transmittalProgress = $step['customer_transmittal'];
        $transmittalLabel = auth()->user()->transmittalLabel();
    @endphp
    <div class="customer-transmittal-timeline" data-customer-transmittal-timeline data-transmittal-stage="{{ $step['status'] }}" style="margin-top:8px;font-size:11px;line-height:1.6;overflow-wrap:anywhere;">
        <p style="margin:0 0 6px;">{{ $step['details'] }}</p>
        <dl class="rfp-requirements-checklist" aria-label="{{ $transmittalLabel }} progress">
            <div><dt>Completed Transmittal</dt><dd>{{ $transmittalProgress['transmitted'] }} / {{ $transmittalProgress['total'] }}</dd></div>
            @if($transmittalProgress['awaiting_preparation'] > 0)
                <div><dt>Awaiting preparation</dt><dd>{{ $transmittalProgress['awaiting_preparation'] }}</dd></div>
            @endif
            @if($transmittalProgress['awaiting_scan'] > 0)
                <div><dt>Awaiting signed scan</dt><dd>{{ $transmittalProgress['awaiting_scan'] }}</dd></div>
            @endif
        </dl>
        @if(!empty($transmittalProgress['prepare_url']))
            <a href="{{ $transmittalProgress['prepare_url'] }}" data-transmittal-prepare-link style="display:inline-block;margin-top:6px;font-weight:700;">Prepare {{ $transmittalLabel }}</a>
        @endif
        @foreach($transmittalProgress['forms'] as $transmittalForm)
            @php
                $unifiedTransmittalHref = null;
                $isUnifiedTransmittalAnchor = false;
                if (request()->routeIs('lto.show') && isset($record) && !empty($hasTransmittalSection) && !empty($transmittalForm['id'])) {
                    $activeTransmittalId = (int) ($transmittalSection['transmittal']->id ?? 0);
                    if ($activeTransmittalId > 0 && $activeTransmittalId === (int) $transmittalForm['id']) {
                        $unifiedTransmittalHref = '#section-transmittal';
                        $isUnifiedTransmittalAnchor = true;
                    } elseif (isset($linkedTransmittals) && $linkedTransmittals->contains('id', (int) $transmittalForm['id'])) {
                        $unifiedTransmittalHref = route('lto.show', [
                            'record' => $record,
                            'section' => 'transmittal',
                            'transmittal_id' => $transmittalForm['id'],
                            ...($navFromParams ?? []),
                        ]).'#section-transmittal';
                    }
                }
            @endphp
            <div data-timeline-transmittal-form style="margin-top:8px;padding-top:6px;border-top:1px solid #e2e8f0;">
                @if($unifiedTransmittalHref)
                    <a href="{{ $unifiedTransmittalHref }}" @if($isUnifiedTransmittalAnchor) data-no-snap @endif style="font-weight:700;color:#0369a1;text-decoration:underline;">{{ $transmittalForm['reference'] }}</a>
                @else
                    <strong>{{ $transmittalForm['reference'] }}</strong>
                @endif
                · {{ $transmittalForm['display_status'] === 'Transmitted' ? 'Completed Transmittal' : $transmittalForm['display_status'] }}
                <div>{{ $transmittalForm['header'] }}</div>
                <div style="display:flex;flex-wrap:wrap;gap:4px 12px;margin-top:3px;">
                    
                </div>
            </div>
        @endforeach
    </div>
@endif
