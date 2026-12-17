<div class="step-timeline timeline-horizontal">
    @foreach($rfp->timeline_steps as $step)
        @php
            $statusClass = $step['status']; // completed, current, pending, failed
        @endphp
        <div class="timeline-step-item step-{{ $statusClass }}">
            <div class="step-node {{ $statusClass }}" aria-hidden="true">
                @if($statusClass === 'completed')
                    <svg width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                @elseif($statusClass === 'current')
                    ●
                @elseif($statusClass === 'failed')
                    ✕
                @else
                    {{ $step['step_number'] }}
                @endif
            </div>

            <div class="step-card {{ $statusClass === 'current' ? 'is-current' : '' }}">
                <div class="step-header">
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <span class="step-title">Step {{ $step['step_number'] }}: {{ $step['title'] }}</span>
                        @if($statusClass === 'completed')
                            <span class="badge" style="background:#dcfce7; color:#166534; font-size:10px; padding:2px 6px;">Completed</span>
                        @elseif($statusClass === 'current')
                            <span class="badge" style="background:#dbeafe; color:#1e40af; font-size:10px; padding:2px 6px;">In Progress</span>
                        @elseif($statusClass === 'failed')
                            <span class="badge" style="background:#fee2e2; color:#991b1b; font-size:10px; padding:2px 6px;">Issue / Returned</span>
                        @else
                            <span class="badge" style="background:#f1f5f9; color:#64748b; font-size:10px; padding:2px 6px;">Upcoming</span>
                        @endif
                    </div>

                    {{-- Step Date and Time --}}
                    @if(!empty($step['date_time']))
                        <div class="step-datetime {{ $statusClass }}" title="Step recorded timestamp">
                            <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <span>{{ $step['date_time'] }}</span>
                        </div>
                    @else
                        <div class="step-datetime pending">
                            <span>Awaiting step execution</span>
                        </div>
                    @endif
                </div>

                <div class="step-actor">
                    <strong>{{ $step['actor'] }}</strong>
                    @if(!empty($step['role_label']))
                        <span style="color:#64748b;"> · {{ $step['role_label'] }}</span>
                    @endif
                </div>

                @include('components.registration-requirements', ['step' => $step])
                @include('components.transfer-timeline-details', ['step' => $step])
                @include('components.dealer-receipt-confirmation', ['step' => $step, 'receiptContext' => 'timeline'])

                {{-- Short Payment Sub-steps Dropdown --}}
                @include('rfp._timeline-short-payments', ['shortPayments' => $step['short_payments'] ?? []])
            </div>
        </div>
    @endforeach
</div>
