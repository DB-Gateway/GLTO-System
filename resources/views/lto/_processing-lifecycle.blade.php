@php
    $isGroupView = $isGroupView ?? false;
    $groupVehicleTimelines = $groupVehicleTimelines ?? [];
    $hasMultipleProcessViews = $isGroupView && count($groupVehicleTimelines) > 1;
    $processPanels = $hasMultipleProcessViews
        ? $groupVehicleTimelines
        : [[
            'key' => 'single',
            'label' => 'Vehicle Process',
            'item_id' => null,
            'record_id' => $record->id,
            'steps' => $timelineSteps,
            'completed' => $completedStepsCount,
            'total' => $totalStepsCount,
        ]];
    $initialPanel = $processPanels[0];
    $initialCompleted = $initialPanel['completed'];
    $initialTotal = $initialPanel['total'];
    $isLifecycleComplete = $initialTotal > 0 && $initialCompleted === $initialTotal;
@endphp

<aside class="vehicle-timeline-column no-print" data-processing-lifecycle aria-labelledby="processing-lifecycle-title" tabindex="0">
    <div class="rfp-timeline-guide-card">
        <div class="rfp-timeline-guide-header">
            <div data-process-in-progress-wrap @if($isLifecycleComplete) hidden @endif style="display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap;">
                <span class="badge" style="background:#dbeafe; color:#1e40af; font-size:9.5px; padding:1px 5px;">In Progress</span>
            </div>
            <h3 id="processing-lifecycle-title" style="margin:8px 0 2px 0; font-size:15px; font-weight:800; color:#0f172a;">Process</h3>
            @if($hasMultipleProcessViews)
                <div style="margin: 8px 0;">
                    <label for="process-vehicle-selector" class="sr-only">Select vehicle</label>
                    <select id="process-vehicle-selector" class="form-control form-control-sm" data-process-vehicle-select aria-label="Select vehicle process" style="width:100%; font-size:12px; font-weight:600;">
                        @foreach($processPanels as $panel)
                            <option value="{{ $panel['key'] }}" data-completed="{{ $panel['completed'] }}" data-total="{{ $panel['total'] }}">{{ $panel['label'] }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="rfp-hint" data-process-steps-summary style="margin:0; font-size:11.5px;">
                {{ $initialCompleted }} of {{ $initialTotal }} steps completed
            </div>
            <div style="margin-top:8px; background:#e2e8f0; height:5px; border-radius:3px; overflow:hidden;">
                <div data-process-progress-bar style="background:{{ $isLifecycleComplete ? '#10b981' : '#0284c7' }}; height:100%; width:{{ $initialTotal > 0 ? round(($initialCompleted / $initialTotal) * 100) : 0 }}%;"></div>
            </div>
        </div>

        @foreach($processPanels as $panelIndex => $panel)
        <div class="step-timeline rfp-guide-timeline" data-process-panel="{{ $panel['key'] }}" @if($panelIndex > 0) hidden @endif>
            @foreach($panel['steps'] as $step)
                @php
                    $statusClass = $step['status'];
                    $stepForm = isset($step['transmittal_form_id']) ? $linkedTransmittals->firstWhere('id', $step['transmittal_form_id']) : null;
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

                        @if(($step['title'] ?? '') === 'Vehicle Uploaded' && !empty($step['date_time']))
                            <div style="font-size:10px;font-weight:500;color:#16a34a;margin:3px 0 0 2px;">{{ $step['date_time'] }}</div>
                        @endif
                        @include('components.registration-requirements', ['step' => $step])
                        @include('components.transfer-timeline-details', ['step' => $step])
                        @include('components.dealer-receipt-confirmation', ['step' => $step, 'receiptContext' => 'vehicle'])

                        @if($stepForm)
                            <a href="#section-transmittal" class="rfp-hint" data-no-snap>{{ $stepForm->reference() }}</a>
                        @endif

                        @include('rfp._timeline-short-payments', ['shortPayments' => $step['short_payments'] ?? []])

                    </div>
                </div>
            @endforeach
        </div>
        @endforeach
    </div>
</aside>

@if($hasMultipleProcessViews)
@push('scripts')
<script>
(() => {
    const lifecycle = document.querySelector('[data-processing-lifecycle]');
    const select = lifecycle?.querySelector('[data-process-vehicle-select]');
    if (!lifecycle || !select) return;

    const panels = [...lifecycle.querySelectorAll('[data-process-panel]')];
    const summaryEl = lifecycle.querySelector('[data-process-steps-summary]');
    const progressBar = lifecycle.querySelector('[data-process-progress-bar]');
    const inProgressWrap = lifecycle.querySelector('[data-process-in-progress-wrap]');
    const getVehicleArticles = () => [...document.querySelectorAll('article.rfp-registration-vehicle[data-item-id]')];

    let activeKey = select.value;
    let scrollLockUntil = 0;
    let scrollRaf = 0;

    const markArticle = (itemId) => {
        getVehicleArticles().forEach(article => {
            article.classList.toggle('is-process-marked', itemId !== null && String(article.dataset.itemId) === String(itemId));
        });
    };

    const activatePanel = (key, { syncMark = true } = {}) => {
        const option = [...select.options].find(opt => opt.value === key);
        if (!option) return;
        activeKey = key;
        select.value = key;
        panels.forEach(panel => {
            panel.hidden = panel.dataset.processPanel !== key;
        });
        const completed = Number(option.dataset.completed || 0);
        const total = Number(option.dataset.total || 0);
        const isComplete = total > 0 && completed === total;
        if (summaryEl) {
            summaryEl.textContent = `${completed} of ${total} steps completed`;
        }
        if (progressBar) {
            progressBar.style.width = `${total > 0 ? Math.round((completed / total) * 100) : 0}%`;
            progressBar.style.background = isComplete ? '#10b981' : '#0284c7';
        }
        if (inProgressWrap) {
            inProgressWrap.hidden = isComplete;
        }
        if (syncMark) {
            const match = key.match(/^vehicle-(\d+)$/);
            markArticle(match ? match[1] : null);
        }
    };

    const detectMiddleVehicle = () => {
        if (Date.now() < scrollLockUntil) return;
        const articles = getVehicleArticles();
        if (!articles.length) return;

        const viewportHeight = window.innerHeight || document.documentElement.clientHeight;
        const viewportMid = viewportHeight / 2;
        let bestArticle = null;
        let bestDistance = Infinity;

        for (const article of articles) {
            const rect = article.getBoundingClientRect();
            if (rect.height <= 0) continue;
            // Skip articles completely outside the viewport
            if (rect.bottom < 0 || rect.top > viewportHeight) continue;

            if (rect.top <= viewportMid && rect.bottom >= viewportMid) {
                bestArticle = article;
                bestDistance = 0;
                break;
            }
            const articleMid = rect.top + rect.height / 2;
            const distance = Math.abs(articleMid - viewportMid);
            if (distance < bestDistance) {
                bestDistance = distance;
                bestArticle = article;
            }
        }

        if (!bestArticle) return;
        const itemId = bestArticle.dataset.itemId;
        const nextKey = `vehicle-${itemId}`;
        if (nextKey !== activeKey || !bestArticle.classList.contains('is-process-marked')) {
            activatePanel(nextKey, { syncMark: true });
        }
    };

    select.addEventListener('change', () => {
        const key = select.value;
        activatePanel(key, { syncMark: true });
        const match = key.match(/^vehicle-(\d+)$/);
        if (match) {
            const targetArticle = document.getElementById(`vehicle-registration-${match[1]}`);
            if (targetArticle) {
                scrollLockUntil = Date.now() + 650;
                targetArticle.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }
    });

    const onScroll = () => {
        if (scrollRaf) return;
        scrollRaf = requestAnimationFrame(() => {
            scrollRaf = 0;
            detectMiddleVehicle();
        });
    };

    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('resize', onScroll, { passive: true });

    requestAnimationFrame(() => detectMiddleVehicle());
})();
</script>
@endpush
@endif
