@php
    $isLifecycleComplete = $totalStepsCount > 0 && $completedStepsCount === $totalStepsCount;
@endphp

<aside class="vehicle-timeline-column no-print" data-processing-lifecycle aria-labelledby="processing-lifecycle-title" tabindex="0">
    <div class="rfp-timeline-guide-card">
        <div class="rfp-timeline-guide-header">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap;">
                <span class="badge" style="background:#1e293b; color:#fff; font-size:10px; font-weight:800; padding:2px 7px; letter-spacing:0.5px;">VEHICLE LIFECYCLE</span>
                @if($isLifecycleComplete)
                    <span class="badge" style="background:#dcfce7; color:#166534; font-size:9.5px; padding:1px 5px;">Processed</span>
                @else
                    <span class="badge" style="background:#dbeafe; color:#1e40af; font-size:9.5px; padding:1px 5px;">In Progress</span>
                @endif
            </div>
            <h3 id="processing-lifecycle-title" style="margin:8px 0 2px 0; font-size:15px; font-weight:800; color:#0f172a;">Processing Lifecycle</h3>
            <div class="rfp-hint" style="margin:0; font-size:11.5px;">
                {{ $completedStepsCount }} of {{ $totalStepsCount }} steps completed
            </div>
            <div style="margin-top:8px; background:#e2e8f0; height:5px; border-radius:3px; overflow:hidden;">
                <div style="background:{{ $isLifecycleComplete ? '#10b981' : '#0284c7' }}; height:100%; width:{{ $totalStepsCount > 0 ? round(($completedStepsCount / $totalStepsCount) * 100) : 0 }}%;"></div>
            </div>
        </div>

        <div class="step-timeline rfp-guide-timeline">
            @foreach($timelineSteps as $step)
                @php
                    $statusClass = $step['status'];
                    $stepSection = $step['section'] ?? match (true) {
                        !empty($step['is_transfer']) => 'transfer',
                        !empty($step['customer_transmittal']) || !empty($step['dealer_receipts']) => 'transmittal',
                        !empty($step['requirements']) || str_contains((string) ($step['title'] ?? ''), 'RFP') || in_array($step['title'] ?? '', ['Registered', 'Partially Registered'], true) => $record->wasImportedClosed() ? 'vehicle' : 'request',
                        default => 'vehicle',
                    };
                @endphp
                <div class="timeline-step-item step-{{ $statusClass }}" data-lifecycle-section="{{ $stepSection }}">
                    <div class="step-node {{ $statusClass }}" aria-hidden="true">
                        @if($statusClass === 'completed')
                            <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        @elseif($statusClass === 'current')
                            ●
                        @elseif($statusClass === 'failed')
                            ✕
                        @else
                            {{ $step['step_number'] }}
                        @endif
                    </div>

                    <div class="step-card {{ $statusClass === 'current' ? 'is-current' : '' }}" style="padding:10px 12px;">
                        <div class="step-header" style="margin-bottom:4px;">
                            <span class="step-title" style="font-size:12px;">Step {{ $step['step_number'] }}: {{ $step['title'] }}</span>
                            @if($statusClass === 'completed')
                                <span class="badge" style="background:#dcfce7; color:#166534; font-size:9.5px; padding:1px 5px;">Completed</span>
                            @elseif($statusClass === 'current')
                                <span class="badge" style="background:#dbeafe; color:#1e40af; font-size:9.5px; padding:1px 5px;">In Progress</span>
                            @elseif($statusClass === 'failed')
                                <span class="badge" style="background:#fee2e2; color:#991b1b; font-size:9.5px; padding:1px 5px;">Issue</span>
                            @else
                                <span class="badge" style="background:#f1f5f9; color:#64748b; font-size:9.5px; padding:1px 5px;">Upcoming</span>
                            @endif
                        </div>

                        @include('components.registration-requirements', ['step' => $step])
                        @include('components.transfer-timeline-details', ['step' => $step])
                        @include('components.dealer-receipt-confirmation', ['step' => $step, 'receiptContext' => 'vehicle'])

                        @if(!empty($step['correction']))
                            <div style="margin-top:6px; padding:6px 8px; border-radius:6px; background:#fff7ed; border:1px solid #fed7aa; font-size:11px; color:#9a3412;">
                                <strong>Correction requested</strong>@if(!empty($step['correction']['requested_at'])) · {{ $step['correction']['requested_at'] }}@endif
                                @if(!empty($step['correction']['notes']))
                                    <div style="margin-top:2px;">{{ $step['correction']['notes'] }}</div>
                                @endif
                            </div>
                        @endif

                        @if(!$record->wasImportedClosed() && !empty($step['sub_items']))
                            <div class="step-subitems-wrap" style="margin-top: 10px; border-top: 1px dashed #e2e8f0; padding-top: 8px;">
                                <div style="font-size: 11px; font-weight: 700; color: #475569; margin-bottom: 6px;">
                                    Uploaded Verification Documents ({{ count($step['sub_items']) }})
                                </div>
                                <div style="display: grid; gap: 6px;">
                                    @foreach($step['sub_items'] as $doc)
                                        <div class="step-doc-item" style="display:flex; justify-content:space-between; align-items:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:6px 8px; font-size:11px;">
                                            <div>
                                                <strong>{{ $doc['type'] }}</strong>
                                                <div style="font-family:monospace; font-size:10.5px; color:#475569; margin-top:2px;">
                                                    {{ $doc['name'] }} ({{ $doc['size'] }})
                                                </div>
                                            </div>
                                            <div style="text-align: right;">
                                                <div class="step-datetime completed" style="font-size: 10px; padding: 2px 5px;">
                                                    <span>{{ $doc['date_time'] }}</span>
                                                </div>
                                                <div style="font-size: 9.5px; color: #64748b; margin-top: 1px;">by {{ $doc['uploader'] }}</div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @include('rfp._timeline-short-payments', ['shortPayments' => $step['short_payments'] ?? []])

                        @if(!empty($step['date_time']))
                            <div class="step-datetime {{ $statusClass }}" style="font-size:10px; padding:2px 6px; margin:2px 0 4px;" title="Step recorded timestamp">
                                <svg width="11" height="11" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <span>{{ $step['date_time'] }}</span>
                            </div>
                        @endif

                    </div>
                </div>
            @endforeach
        </div>
    </div>
</aside>
