@extends('layouts.app')

@php
    $record = $record ?? null;
    $hasRecord = $record !== null;
    $isRecordVisible = $isRecordVisible ?? $hasRecord;
    $linkedRfps = $linkedRfps ?? collect();
    $rfpSection = $rfpSection ?? null;
    $rfpSections = $rfpSections ?? ($rfpSection !== null ? [$rfpSection] : []);
    $viewOnlyReturnedRfps = collect($viewOnlyReturnedRfps ?? []);
    $linkedTransfers = $linkedTransfers ?? collect();
    $transferSection = $transferSection ?? null;
    $linkedTransmittals = $linkedTransmittals ?? collect();
    $transmittalSection = $transmittalSection ?? null;

    $canViewTransferSection = auth()->user()->can('view-area-transfers');
    $isModalEmbed = request()->boolean('modal');
    $isTransferModalEmbed = $isModalEmbed && $canViewTransferSection && (request()->query('section') === 'transfer' || (!$hasRecord && $transferSection !== null));
    $isVehicleModalEmbed = $isModalEmbed && $hasRecord && !$isTransferModalEmbed;
    $activeSection = $isTransferModalEmbed
        ? 'transfer'
        : ($isVehicleModalEmbed ? 'vehicle' : ($activeSection ?? ($hasRecord ? 'vehicle' : 'request')));
    $requestedSection = $isTransferModalEmbed
        ? 'transfer'
        : ($isVehicleModalEmbed ? 'vehicle' : ($requestedSection ?? $activeSection));
    $hasRequestSection = !$isModalEmbed && count($rfpSections) > 0;
    $hasTransferSection = ($isTransferModalEmbed || !$isModalEmbed) && $canViewTransferSection && ($transferSection !== null || ($hasRecord && $requestedSection === 'transfer'));
    $hasTransmittalSection = !$isModalEmbed && ($transmittalSection !== null || ($hasRecord && $requestedSection === 'transmittal' && auth()->user()->can('view-customer-transmittals')));
@endphp

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/vehicle-form.css') }}?v={{ filemtime(public_path('css/vehicle-form.css')) }}">
    @if($hasRequestSection || $hasTransmittalSection || $viewOnlyReturnedRfps->isNotEmpty())
        <link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
    @endif
    @if($hasTransferSection)
        <link rel="stylesheet" href="{{ asset('css/transfers.css') }}?v={{ filemtime(public_path('css/transfers.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/transfer-show.css') }}?v={{ filemtime(public_path('css/transfer-show.css')) }}">
    @endif
@endpush

@if($hasTransmittalSection)
    @pushOnce('styles', 'customer-transmittal-css')
        <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
    @endPushOnce
@endif

@if($transmittalSection !== null)
    @pushOnce('scripts', 'customer-transmittal-upload-js')
        <script src="{{ asset('js/customer-transmittal-upload.js') }}?v={{ filemtime(public_path('js/customer-transmittal-upload.js')) }}" defer></script>
    @endPushOnce
@endif

@section('content')
@if(!$hasRecord)
    <div class="unified-show-page" data-unified-show-page data-active-section="{{ $activeSection }}" data-vehicle-display-status="{{ $vehicleDisplayStatus ?? '' }}">
        @if($hasRequestSection)
            <section id="section-request" class="unified-show-section unified-show-section--focused" data-show-section="request" tabindex="-1">
                @include('rfp._show-content', [...$rfpSection, 'embedded' => false])
            </section>
        @elseif($hasTransferSection && $transferSection)
            <section id="section-transfer" class="unified-show-section unified-show-section--focused" data-show-section="transfer" tabindex="-1">
                @include('transfers._show-content', [...$transferSection, 'embedded' => $isTransferModalEmbed])
            </section>
        @elseif($hasTransmittalSection && $transmittalSection)
            <section id="section-transmittal" class="unified-show-section unified-show-section--focused" data-show-section="transmittal" tabindex="-1">
                @include('customer-transmittals._show-content', [...$transmittalSection, 'embedded' => false])
            </section>
        @endif
    </div>
    @if($hasRequestSection || $hasTransmittalSection)
        <x-document-viewer context="rfp" />
    @endif
    @if($hasTransferSection)
        <x-document-viewer context="transfer" />
    @endif
    @if($isTransferModalEmbed && session('success'))
        @push('scripts')
            <script>
                if (window.parent && window.parent !== window) {
                    window.parent.postMessage({
                        type: 'gls:transfer-updated',
                        transferId: @json($transferSection['transfer']?->id ?? (int) request()->query('transfer_id')),
                        transferIds: @json(session('transfer_decision_completed.transfer_ids') ?? array_values(array_filter([$transferSection['transfer']?->id ?? (int) request()->query('transfer_id')]))),
                        recordId: null,
                        decision: @json(session('transfer_decision_completed')),
                    }, window.location.origin);
                }
            </script>
        @endpush
    @endif
@else
@php
    $timelineSteps = $timelineSteps ?? app(\App\Services\RequestTimelineService::class)->getVehicleTimelineSteps($record, auth()->user());
    $transferredLifecycle = collect($timelineSteps)->contains('transferred_registration', true);
    $completedStepsCount = $completedStepsCount ?? collect($timelineSteps)->filter(fn($s) => $s['status'] === 'completed')->count();
    $totalStepsCount = $totalStepsCount ?? count($timelineSteps);
    $vehicleDisplayStatus = $vehicleDisplayStatus ?? app(\App\Services\LtoRequestWorkflow::class)->vehicleDisplayStatus($record, auth()->user());
    $vehicleTransferUrl = app(\App\Services\LtoRequestWorkflow::class)->transferStatusUrl($record, auth()->user());
    $isProcessedRequest = auth()->user()->isDealerPortalViewer() ? in_array(strtoupper($vehicleDisplayStatus), ['COMPLETED', 'TRANSMITTED'], true) : in_array(strtoupper($vehicleDisplayStatus), ['CLOSED', 'COMPLETED', 'REGISTERED', 'TRANSMITTED'], true);
    $canViewRequestFees = auth()->user()->canViewRfpFees();
    $primaryRfp = ($primaryRfpResolved ?? false)
        ? ($primaryRfp ?? null)
        : ($primaryRfp ?? ($linkedRfps->sortByDesc('id')->firstWhere('request_type', 'LTO Registration Fees')
            ?? $linkedRfps->sortByDesc('id')->first()));
    $isClosedBadge = $isProcessedRequest;
    $primaryRfpItem = $primaryRfp?->items->first(fn ($item) => (int) $item->lto_record_id === (int) $record->id);
    $vehiclePlateRequests = collect($primaryRfpItem ? ($primaryRfpItem->unit_snapshot['additional_fees'] ?? []) : [])
        ->filter(fn ($fee) => in_array($fee['item_name'] ?? '', ['Regular Plate Request', 'Special Plate Request'], true));
    $transmittalLabel = auth()->user()->transmittalLabel();
    $twoStageTransmittal = $record->requiresTwoTransmittals();
    $transmittalStage = $record->hasDealerPlateOnlyReceipt() ? 'plate' : ($twoStageTransmittal
        ? (in_array(request('transmittal_stage'), ['or_cr', 'plate', 'original_cr'], true)
            ? request('transmittal_stage') : (($record->canConfirmFollowUpPhysicalPlateReceipt() || $record->dealerReceiptComplete()) ? 'plate' : 'or_cr'))
        : 'combined');
    $isDealerReceivingViewer = auth()->user()->isDealers();
    $dealerTransmittalSteps = ($isDealerReceivingViewer || auth()->user()->isCNC() || auth()->user()->can('administer-processing-records'))
        ? app(\App\Services\DealerReceivingStage::class)->plannedSteps($record)
        : collect();
    $selectedDealerStep = null;
    if ($dealerTransmittalSteps->isNotEmpty()) {
        if (auth()->user()->isCNC()) {
            $selectedDealerStep = $dealerTransmittalSteps->first(fn ($step) => $step['destination'] === 'CNC');
        } else {
            $dealerSteps = $dealerTransmittalSteps->filter(fn ($step) => $step['stage'] !== null);
            $selectedDealerStep = $dealerSteps->firstWhere('stage', request('transmittal_stage'))
                ?? $dealerSteps->first(fn ($step) => $step['available'] && !$step['confirmed'])
                ?? $dealerSteps->last(fn ($step) => $step['available'])
                ?? $dealerSteps->first();
            if ($selectedDealerStep) {
                $transmittalStage = $selectedDealerStep['stage'];
                $canUploadDealerReceiptDocuments = $canUploadDealerReceiptDocuments && $selectedDealerStep['available'];
            }
        }
    }
    $displayCsNo = filled($record->cs_no) ? mb_strtoupper((string) $record->cs_no, 'UTF-8') : '-';
    $navFrom = \App\Support\NavigationContext::resolveActiveTab(request(), auth()->user());
    $navFromParams = $navFrom !== null ? ['from' => $navFrom] : [];
    $backFallbackUrl = \App\Support\NavigationContext::fallbackIndexRoute(request(), auth()->user());
    $hasMultipleSections = $hasRequestSection || $hasTransferSection || $hasTransmittalSection;
    $isCncVehicleViewer = auth()->user()->isCNC();
    $isDealerOrCncViewer = auth()->user()->isDealerPortalViewer() || $isCncVehicleViewer;
    $embedRegistrationInDealerCard = $isDealerOrCncViewer
        && $hasRequestSection
        && !empty($rfpSections[0]['rfp'])
        && $rfpSections[0]['rfp']->request_type === 'LTO Registration Fees';
@endphp
<div class="unified-show-page vehicle-show-grid-container {{ ($isModalEmbed || $isDealerOrCncViewer) ? 'vehicle-show-grid-container--no-lifecycle' : '' }}" data-unified-show-page data-active-section="{{ $activeSection }}" data-vehicle-display-status="{{ $vehicleDisplayStatus }}" @if($transferredLifecycle) data-transferred-lifecycle @endif>
    <div class="vehicle-main-column">
        {{-- SECTION 1: VEHICLE DETAILS --}}
        @unless($isTransferModalEmbed)
        <section id="section-vehicle" class="unified-show-section {{ $activeSection === 'vehicle' ? 'unified-show-section--focused' : '' }} {{ request()->query('from') === 'transmittals' && request()->filled('transmittal_id') ? 'unified-show-section--transmittal-origin' : '' }}" data-show-section="vehicle" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
            @unless($isModalEmbed)
            <div class="vehicle-show-header-bar">
                <div class="vehicle-show-actions rfp-actions">
                    <x-back-link :fallback="$backFallbackUrl" />
                    @if($isRecordVisible)
                        @can('edit-vehicle-records')
                            @unless($record->isAwaitingTransfer() || ($isDestinationReturnedViewOnly ?? $record->isDestinationReturnedTransferViewer(auth()->user())))
                                <a href="{{ route('lto.edit', ['record' => $record, ...$navFromParams]) }}" class="btn {{ $isClosedBadge ? 'btn-primary' : 'btn-secondary' }}">Edit Vehicle</a>
                            @endunless
                        @endcan
                    @endif
                    
                    @if($hasTransferSection && $transferSection && ($transferSection['canAssign'] ?? false))
                        <details class="transfer-show-assignment" data-snap-on-toggle=".transfer-show-assignment-panel" @if($errors->hasAny(['assigned_to', 'assignment_version'])) open data-snap-initial @endif>
                            <summary class="btn btn-secondary">{{ $transferSection['transfer']->assigned_to ? 'Reassign' : 'Assign' }}</summary>
                            <div class="transfer-show-assignment-panel">
                                @include('transfers._show-assignment', [...$transferSection])
                            </div>
                        </details>
                    @endif
                    @php
                        $uploadedLtoTransmittals = !$isDealerOrCncViewer
                            ? collect($transmittalSection['printableTransmittals'] ?? [])
                                ->filter(fn ($entry) => ($entry['form'] ?? null)?->isTransmitted() && filled($entry['form']->path))
                                ->values()
                                ->all()
                            : [];
                    @endphp
                    @if($hasRequestSection && !empty($rfpSections[0]))
                        @include('rfp._header-actions', [
                            ...$rfpSections[0],
                            'companionRfpSections' => array_slice($rfpSections, 1),
                            'transmittalPrintableEntries' => $uploadedLtoTransmittals,
                        ])
                    @endif
                    @if($canViewRequestFees && $viewOnlyReturnedRfps->isNotEmpty())
                        @php
                            $viewOnlyRegCount = $viewOnlyReturnedRfps->filter(fn ($entry) => $entry->request_type !== 'LTO Fees - Short Payment')->count();
                            $viewOnlySpCount = $viewOnlyReturnedRfps->filter(fn ($entry) => $entry->request_type === 'LTO Fees - Short Payment')->count();
                        @endphp
                        @foreach($viewOnlyReturnedRfps as $viewOnlyRfp)
                            @php
                                $isSp = $viewOnlyRfp->request_type === 'LTO Fees - Short Payment';
                                $base = $isSp ? 'View RFP Short Payment' : 'View RFP Registration';
                                $sameCount = $isSp ? $viewOnlySpCount : $viewOnlyRegCount;
                                $series = $viewOnlyRfp->request_series_code ?: $viewOnlyRfp->rfp_number;
                                $label = $sameCount > 1 && filled($series) ? "{$base} ({$series})" : $base;
                                $viewOnlyModalId = 'rfp-document-modal-'.$viewOnlyRfp->id;
                            @endphp
                            <button type="button"
                                    class="btn btn-primary"
                                    data-rfp-document-open="{{ $viewOnlyModalId }}"
                                    aria-haspopup="dialog"
                                    aria-controls="{{ $viewOnlyModalId }}"
                                    aria-expanded="false">{{ $label }}</button>
                        @endforeach
                    @endif
                    @if(!($hasRequestSection && !empty($rfpSections[0])) && !$isDealerOrCncViewer && $hasTransmittalSection && !empty($uploadedLtoTransmittals))
                        @foreach($uploadedLtoTransmittals as $printableEntry)
                            <button type="button"
                                    class="btn btn-primary"
                                    data-transmittal-document-open="{{ $printableEntry['modalId'] }}"
                                    aria-haspopup="dialog"
                                    aria-controls="{{ $printableEntry['modalId'] }}"
                                    aria-expanded="{{ !empty($printableEntry['isPrintOpen']) ? 'true' : 'false' }}">
                                {{ $printableEntry['buttonLabel'] }}
                            </button>
                        @endforeach
                    @endif
                </div>
            </div>
            @endunless

            @if($canViewTransferSection)
                <x-transfer-ongoing-notice :target="$record" />
            @endif

            @if($isDealerOrCncViewer && !($isGroupView ?? false))
                @include('lto._vehicle-info-card')
            @endif
            @include('lto._manual-source-document')
            @if($isCncVehicleViewer)
                @include('lto._cnc-bank-transmittal-card')
            @else
                @include('admin._vehicle-uploaded-undo-controls', ['record' => $record])
                @include('lto._dealer-receipt-documents')
            @endif
            @unless($isDealerOrCncViewer || ($isGroupView ?? false))
                @include('lto._vehicle-info-card')
            @endunless
            @include('lto._imported-registration')
        </section>
        @endunless

        @section('unified-vehicle-registration')
        @if($hasRequestSection)
            @php
                $registrationRfpSections = collect($rfpSections)
                    ->filter(fn (array $section) => ($section['rfp']?->request_type ?? null) === 'LTO Registration Fees')
                    ->values();
                $shortPaymentRfpSections = collect($rfpSections)
                    ->reject(fn (array $section) => ($section['rfp']?->request_type ?? null) === 'LTO Registration Fees')
                    ->values();
                $renderMultiRegistrationSections = $registrationRfpSections->count() > 1;
            @endphp
            <section id="section-request" class="unified-show-section {{ $activeSection === 'request' ? 'unified-show-section--focused' : '' }}" data-show-section="request" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
                @if($renderMultiRegistrationSections)
                    @foreach($registrationRfpSections as $regSectionIndex => $regSection)
                        @include('rfp._show-content', [
                            ...$regSection,
                            'embedded' => true,
                            'hideHeaderActions' => true,
                            'skipRegistrationDocuments' => $embedRegistrationInDealerCard,
                            'registrationSectionIndex' => $regSectionIndex,
                            'showRegistrationSeriesHeading' => true,
                            'rfpModalId' => $regSectionIndex === 0 ? 'rfp-document-modal' : 'rfp-document-modal-'.$regSection['rfp']->id,
                            'companionRfpSections' => $regSectionIndex === 0 ? $shortPaymentRfpSections->all() : [],
                            'transmittalPrintableEntries' => $transmittalSection['printableTransmittals'] ?? [],
                        ])
                    @endforeach
                @else
                    @include('rfp._show-content', [
                        ...$rfpSections[0],
                        'embedded' => true,
                        'hideHeaderActions' => true,
                        'skipRegistrationDocuments' => $embedRegistrationInDealerCard,
                        'companionRfpSections' => array_slice($rfpSections, 1),
                        'transmittalPrintableEntries' => $transmittalSection['printableTransmittals'] ?? [],
                    ])
                @endif
            </section>
        @endif
        @endsection

        @section('unified-vehicle-transfer')
        @if($hasTransferSection)
            <section id="section-transfer" class="unified-show-section {{ $activeSection === 'transfer' ? 'unified-show-section--focused' : '' }}" data-show-section="transfer" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
                @if($linkedTransfers->count() > 1)
                    <div class="unified-show-section-switcher no-print">
                        @foreach($linkedTransfers as $transferOption)
                            @php
                                $transferOptionDecisionAt = ($transferOption->isRejected() || $transferOption->isCancelled())
                                    ? ($transferOption->responded_at ?? $transferOption->updated_at)?->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A')
                                    : null;
                            @endphp
                            <a href="{{ route('lto.show', ['record' => $record, 'section' => 'transfer', 'transfer_id' => $transferOption->id, ...$navFromParams, ...($isTransferModalEmbed ? ['modal' => 1] : [])]) }}#section-transfer"
                               class="btn btn-sm {{ $transferSection && (int) $transferOption->id === (int) $transferSection['transfer']->id ? 'btn-primary' : 'btn-secondary' }}">
                                {{ $transferOption->from_area }} &rarr; {{ $transferOption->to_area }} ({{ $transferOption->status }}@if($transferOptionDecisionAt) &middot; {{ $transferOptionDecisionAt }}@endif)
                            </a>
                        @endforeach
                    </div>
                @endif
                @if($transferSection)
                    @include('transfers._show-content', [...$transferSection, 'embedded' => true])
                @else
                    <div class="table-card" style="padding: 20px;">
                        <h3 class="vehicle-section-title" style="margin-top:0;">Area Transfer</h3>
                        <p style="margin:0;color:#475569;font-size:13px;">No area transfer request has been submitted yet for vehicle <strong>{{ $displayCsNo }}</strong>. You can initiate a transfer from the <a href="{{ route('transfers.index', ['search' => $displayCsNo]) }}" style="color:#0284c7;font-weight:600;">Area Transfers</a> tab.</p>
                    </div>
                @endif
            </section>
        @endif
        @endsection

        @if($transferredLifecycle)
            @yield('unified-vehicle-transfer')
            @yield('unified-vehicle-registration')
        @else
            @yield('unified-vehicle-registration')
            @yield('unified-vehicle-transfer')
        @endif

        {{-- SECTION 4: TRANSMITTALS (customer-transmittals/show.blade.php) --}}
        @if($hasTransmittalSection)
            <section id="section-transmittal" class="unified-show-section {{ $activeSection === 'transmittal' ? 'unified-show-section--focused' : '' }}" data-show-section="transmittal" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
                @if($transmittalSection)
                    @include('customer-transmittals._show-content', [
                        ...$transmittalSection,
                        'embedded' => true,
                        'hidePrintableButtons' => !auth()->user()->can('administer-processing-records'),
                        'hideSignedSection' => $isDealerOrCncViewer,
                        'returnRecordId' => $record->id,
                        'returnFrom' => $navFrom,
                    ])
                @else
                    <div class="table-card" style="padding: 20px;">
                        <h3 class="vehicle-section-title" style="margin-top:0;">Transmittals</h3>
                        <p style="margin:0 0 10px;color:#475569;font-size:13px;">No transmittal form has been created yet for vehicle <strong>{{ $displayCsNo }}</strong>.</p>
                        @if(auth()->user()->isCNC() && $record->has_original_cr)
                            @include('components.bank-transmittal-confirmation', ['record' => $record, 'reloadOnSave' => true])
                        @endif
                    </div>
                @endif
            </section>
        @endif
    </div>

    @unless($isModalEmbed || $isDealerOrCncViewer)
        @include('lto._processing-lifecycle')
    @endunless
</div>
@if($isTransferModalEmbed && session('success'))
    @push('scripts')
        <script>
            if (window.parent && window.parent !== window) {
                window.parent.postMessage({
                    type: 'gls:transfer-updated',
                    transferId: @json($transferSection['transfer']?->id ?? (int) request()->query('transfer_id')),
                    transferIds: @json(session('transfer_decision_completed.transfer_ids') ?? array_values(array_filter([$transferSection['transfer']?->id ?? (int) request()->query('transfer_id')]))),
                    recordId: @json($record->id),
                    decision: @json(session('transfer_decision_completed')),
                }, window.location.origin);
            }
        </script>
    @endpush
@elseif($isVehicleModalEmbed && session('success'))
    @push('scripts')
        <script>
            if (window.parent && window.parent !== window) {
                window.parent.postMessage({
                    type: 'gls:dealer-receipt-updated',
                    recordId: @json($record->id),
                    receiptComplete: @json($dealerReceiptCompleted),
                    receiptSaved: @json((bool) session('dealer_receipt_saved', false) && (bool) ($dealerReceiptAllStagesSaved ?? false)),
                    allStagesSaved: @json((bool) ($dealerReceiptAllStagesSaved ?? false)),
                }, window.location.origin);
            }
        </script>
    @endpush
@endif
@include('lto._receipt-modal')
@include('components.accepted-document-mismatch-modal')
@include('components.vehicle-field-edit-history-modal')
@if($canViewRequestFees && $viewOnlyReturnedRfps->isNotEmpty())
    @foreach($viewOnlyReturnedRfps as $viewOnlyRfp)
        @php $viewOnlyModalId = 'rfp-document-modal-'.$viewOnlyRfp->id; @endphp
        @include('rfp._document-modal', [
            'modalRfp' => $viewOnlyRfp,
            'modalId' => $viewOnlyModalId,
            'modalTitleId' => $viewOnlyModalId.'-title',
        ])
    @endforeach
    @include('rfp._document-modal-script')
@endif
<x-document-viewer context="lto" />
@if($hasRequestSection || $hasTransmittalSection)
    <x-document-viewer context="rfp" />
@endif
@if($hasTransferSection)
    <x-document-viewer context="transfer" />
@endif

@if($hasMultipleSections)
@push('scripts')
<script>
(() => {
    const page = document.querySelector('[data-unified-show-page]');
    if (!page) return;

    const sections = [...page.querySelectorAll('[data-show-section]')];
    if (sections.length < 2) return;

    const lifecycle = page.querySelector('[data-processing-lifecycle]');
    const followPageScroll = !page.hasAttribute('data-transferred-lifecycle');
    const prefersReducedMotion = () => {
        try {
            return Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        } catch {
            return false;
        }
    };

    const root = document.scrollingElement;
    const sectionMargin = 20;
    let lastScrollY = window.scrollY;
    let scrollFrame = 0;
    let programmaticSection = null;
    let programmaticTimer = 0;

    function syncLifecycle(sectionId, scrollSidebar = true) {
        if (!lifecycle) return;
        if (!scrollSidebar || lifecycle.scrollHeight <= lifecycle.clientHeight + 2) return;

        const targetStep = lifecycle.querySelector(`.timeline-step-item[data-lifecycle-section="${sectionId}"]`);
        if (!targetStep || typeof lifecycle.getBoundingClientRect !== 'function' || typeof targetStep.getBoundingClientRect !== 'function') return;

        const containerRect = lifecycle.getBoundingClientRect();
        const stepRect = targetStep.getBoundingClientRect();
        if (containerRect.height <= 0) return;

        const header = lifecycle.querySelector('.rfp-timeline-guide-header');
        const headerBottom = header ? Math.max(containerRect.top, header.getBoundingClientRect().bottom) : containerRect.top;
        const visibleTop = Math.min(containerRect.bottom - 24, headerBottom + 8);
        const visibleBottom = containerRect.bottom - 12;

        if (stepRect.top < visibleTop || stepRect.bottom > visibleBottom) {
            const desiredOffset = Math.max(0, lifecycle.scrollTop + (stepRect.top - visibleTop));
            const maxScroll = Math.max(0, lifecycle.scrollHeight - lifecycle.clientHeight);
            const nextTop = Math.min(maxScroll, desiredOffset);
            if (Math.abs(nextTop - lifecycle.scrollTop) > 2) {
                try {
                    lifecycle.scrollTo({ top: nextTop, behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
                } catch {
                    lifecycle.scrollTop = nextTop;
                }
            }
        }
    }

    function setActive(section, updateLocation = true, scrollSidebar = true) {
        const sectionId = section.dataset.showSection;
        const changed = page.dataset.activeSection !== sectionId;
        if (changed) {
            page.dataset.activeSection = sectionId;
            sections.forEach(item => {
                item.classList.toggle('unified-show-section--focused', item === section);
            });
        }
        syncLifecycle(sectionId, scrollSidebar);

        if (updateLocation) {
            const url = new URL(window.location.href);
            url.searchParams.set('section', sectionId);
            url.hash = section.id;
            if (url.href !== window.location.href) {
                window.history.replaceState(window.history.state, '', url);
            }
        }
    }

    function jumpToSection(section, smooth = false) {
        const useSmooth = smooth && !prefersReducedMotion();
        clearTimeout(programmaticTimer);
        if (useSmooth) {
            programmaticSection = section.dataset.showSection;
            programmaticTimer = setTimeout(() => {
                programmaticSection = null;
            }, 550);
        } else {
            programmaticSection = null;
        }
        section.scrollIntoView({ behavior: useSmooth ? 'smooth' : 'instant' });
        lastScrollY = window.scrollY;
        setActive(section, true, true);
    }

    function visibleSection() {
        if (root.scrollTop > 0 && root.scrollHeight - root.clientHeight - root.scrollTop < 2) {
            return sections[sections.length - 1];
        }

        const stickyOffset = parseFloat(getComputedStyle(root).scrollPaddingTop) || 0;
        const readingLine = stickyOffset + sectionMargin + 2;
        return sections.findLast(section => section.getBoundingClientRect().top <= readingLine) ?? sections[0];
    }

    page.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        const link = event.target.closest('a[href^="#section-"]');
        const linkHash = link ? (link.hash || link.getAttribute('href')) : '';
        const section = link && sections.find(item => `#${item.id}` === linkHash);
        if (!section) return;

        event.preventDefault();
        jumpToSection(section, true);
        section.focus({ preventScroll: true });
    });

    window.addEventListener('hashchange', () => {
        const section = sections.find(item => `#${item.id}` === window.location.hash);
        if (section) jumpToSection(section, false);
    });

    requestAnimationFrame(() => {
        const hashTarget = document.getElementById(window.location.hash.slice(1));
        const initialSection = sections.find(section => section.contains(hashTarget))
            ?? sections.find(section => section.dataset.showSection === page.dataset.activeSection)
            ?? sections[0];

        if (hashTarget && hashTarget !== initialSection) {
            setActive(initialSection, false, true);
        } else if (hashTarget || initialSection !== sections[0]) {
            jumpToSection(initialSection, false);
        } else {
            setActive(initialSection, true, false);
        }
    });

    window.addEventListener('scroll', () => {
        if (scrollFrame) return;
        scrollFrame = requestAnimationFrame(() => {
            scrollFrame = 0;
            if (lastScrollY === window.scrollY) return;
            lastScrollY = window.scrollY;

            const section = visibleSection();
            if (programmaticSection) {
                if (section.dataset.showSection === programmaticSection) {
                    programmaticSection = null;
                    clearTimeout(programmaticTimer);
                } else {
                    return;
                }
            }
            if (page.dataset.activeSection !== section.dataset.showSection) setActive(section, true, followPageScroll);
        });
    }, { passive: true });
})();
</script>
@endpush
@endif
@endif
@endsection
