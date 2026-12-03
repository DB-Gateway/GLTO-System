@if(!empty($shortPayments) && count($shortPayments) > 0)
    <div class="timeline-short-payments-wrap" style="margin-top: 10px; border-top: 1px dashed #e2e8f0; padding-top: 10px;">
        @foreach($shortPayments as $spGroup)
            <details class="timeline-sp-details-dropdown" style="margin-bottom: 8px; border: 1px solid #e2e8f0; border-radius: 6px; background: #f8fafc; overflow: hidden;">
                <summary class="timeline-sp-toggle" style="padding: 8px 12px; cursor: pointer; font-size: 11.5px; font-weight: 700; color: #1e293b; display: flex; align-items: center; justify-content: space-between; user-select: none; background: #f1f5f9; gap: 8px;">
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <svg class="timeline-sp-chevron" width="13" height="13" viewBox="0 0 20 20" fill="currentColor" style="color: #64748b; flex-shrink: 0; transition: transform 0.15s ease;">
                            <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" />
                        </svg>
                        <span>Short Payment: {{ $spGroup['series'] ?? 'Request' }} ({{ $spGroup['amount'] }})</span>
                    </div>
                    <span class="badge rfp-status-{{ strtolower(str_replace(' ', '-', $spGroup['status'])) }}" style="font-size: 9.5px; padding: 2px 6px;">
                        {{ $spGroup['status'] === 'Paid' ? 'Accomplished' : \App\Support\WorkflowStatusLabel::for($spGroup['status']) }}
                    </span>
                </summary>

                <div class="timeline-sp-dropdown-body" style="padding: 10px 12px; background: #ffffff;">
                    <div class="step-timeline rfp-substep-timeline" style="margin: 0; padding: 0;">
                        @foreach($spGroup['steps'] as $subStep)
                            @php
                                $subStatusClass = $subStep['status'];
                            @endphp
                            <div class="timeline-step-item step-{{ $subStatusClass }}" style="padding-bottom: 10px;">
                                <div class="step-node {{ $subStatusClass }}" style="width: 22px; height: 22px; font-size: 9.5px;" aria-hidden="true">
                                    @if($subStatusClass === 'completed')
                                        <svg width="11" height="11" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                    @elseif($subStatusClass === 'current')
                                        ●
                                    @elseif($subStatusClass === 'failed')
                                        ✕
                                    @else
                                        ·
                                    @endif
                                </div>

                                <div class="step-card {{ $subStatusClass === 'current' ? 'is-current' : '' }}" style="padding: 8px 10px;">
                                    <div class="step-header" style="margin-bottom: 3px;">
                                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                            <span class="step-title" style="font-size: 11.5px; font-weight: 700;">Step {{ $subStep['step_number'] }}: {{ $subStep['title'] }}</span>
                                            @if($subStatusClass === 'completed')
                                                <span class="badge" style="background:#dcfce7; color:#166534; font-size:9px; padding:1px 5px;">Completed</span>
                                            @elseif($subStatusClass === 'current')
                                                <span class="badge" style="background:#dbeafe; color:#1e40af; font-size:9px; padding:1px 5px;">In Progress</span>
                                            @elseif($subStatusClass === 'failed')
                                                <span class="badge" style="background:#fee2e2; color:#991b1b; font-size:9px; padding:1px 5px;">Issue</span>
                                            @else
                                                <span class="badge" style="background:#f1f5f9; color:#64748b; font-size:9px; padding:1px 5px;">Upcoming</span>
                                            @endif
                                        </div>

                                        @if(!empty($subStep['date_time']))
                                            <div class="step-datetime {{ $subStatusClass }}" style="font-size: 9.5px; padding: 1px 5px;">
                                                <svg width="10" height="10" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                <span>{{ $subStep['date_time'] }}</span>
                                            </div>
                                        @endif
                                    </div>

                                    <div class="step-actor" style="font-size: 10.5px; margin-bottom: 2px;">
                                        <strong>{{ $subStep['actor'] }}</strong>
                                        @if(!empty($subStep['role_label']))
                                            <span style="color:#64748b;"> · {{ $subStep['role_label'] }}</span>
                                        @endif
                                    </div>

                                    @if(!empty($subStep['meta']) && count($subStep['meta']) > 0)
                                        <div style="margin-top: 4px; padding-top: 4px; border-top: 1px dashed #e2e8f0; display: grid; grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); gap: 4px; font-size: 9.5px;">
                                            @foreach($subStep['meta'] as $metaLabel => $metaVal)
                                                <div>
                                                    <span style="color:#64748b; font-weight:600;">{{ $metaLabel }}:</span>
                                                    <span style="color:#0f172a; font-weight:700;">{{ $metaVal }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </details>
        @endforeach
    </div>
@endif
