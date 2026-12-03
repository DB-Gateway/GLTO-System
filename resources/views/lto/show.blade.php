@extends('layouts.app')

@php
    $isModalEmbed = request()->boolean('modal');
    $activeSection = $isModalEmbed ? 'vehicle' : ($activeSection ?? 'vehicle');
    $requestedSection = $isModalEmbed ? 'vehicle' : ($requestedSection ?? 'vehicle');
    $linkedRfps = $linkedRfps ?? collect();
    $rfpSection = $rfpSection ?? null;
    $linkedTransfers = $linkedTransfers ?? collect();
    $transferSection = $transferSection ?? null;
    $linkedTransmittals = $linkedTransmittals ?? collect();
    $transmittalSection = $transmittalSection ?? null;

    $hasRequestSection = !$isModalEmbed && $rfpSection !== null;
    $hasTransferSection = !$isModalEmbed && ($transferSection !== null || ($requestedSection === 'transfer' && auth()->user()->can('view-area-transfers')));
    $hasTransmittalSection = !$isModalEmbed && ($transmittalSection !== null || ($requestedSection === 'transmittal' && auth()->user()->can('view-customer-transmittals')));
@endphp

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/vehicle-form.css') }}?v={{ filemtime(public_path('css/vehicle-form.css')) }}">
    @if($hasRequestSection || $hasTransmittalSection)
        <link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
    @endif
    @if($hasTransferSection)
        <link rel="stylesheet" href="{{ asset('css/transfers.css') }}?v={{ filemtime(public_path('css/transfers.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/transfer-show.css') }}?v={{ filemtime(public_path('css/transfer-show.css')) }}">
    @endif
    @if($hasTransmittalSection)
        <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
    @endif
@endpush

@if($transmittalSection !== null)
    @push('scripts')
        <script src="{{ asset('js/customer-transmittal-upload.js') }}?v={{ filemtime(public_path('js/customer-transmittal-upload.js')) }}" defer></script>
    @endpush
@endif

@section('content')
@php
    $timelineSteps = $timelineSteps ?? app(\App\Services\RequestTimelineService::class)->getVehicleTimelineSteps($record, auth()->user());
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
    $dealerTransmittalSteps = (auth()->user()->isDealers() || auth()->user()->isCNC())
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
@endphp
<div class="unified-show-page vehicle-show-grid-container" data-unified-show-page data-active-section="{{ $activeSection }}">
    <div class="vehicle-main-column">
        {{-- SECTION 1: VEHICLE DETAILS --}}
        <section id="section-vehicle" class="unified-show-section {{ $activeSection === 'vehicle' ? 'unified-show-section--focused' : '' }}" data-show-section="vehicle" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
            <div style="margin-bottom: 20px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px;">
                <div>
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        @php
                            $isCncVehicleViewer = auth()->user()->isCNC();
                            $cncVehicleSignedForm = $isCncVehicleViewer ? $record->cncSignedTransmittal() : null;
                            if ($cncVehicleSignedForm && !$linkedTransmittals->contains('id', $cncVehicleSignedForm->id)) {
                                $cncVehicleSignedForm = null;
                            }
                        @endphp
                        <span class="badge" style="background: #f1f5f9; color: #475569; font-size: 11px; font-weight: 600; padding: 3px 8px;">{{ $record->region ?: $record->branch }}</span>
                        @if(auth()->user()->isLTOSupervisor() || auth()->user()->isITAdmin() || auth()->user()->isLTOAdmin())
                            @php
                                $responsible = $record->responsibleStaff();
                            @endphp
                            <span class="rfp-responsible-lowkey" title="Staff responsible for this vehicle" style="display:inline-flex;align-items:center;gap:4px;font-size:12px;color:#64748b;font-weight:500;">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="opacity:0.75;" aria-hidden="true"><path d="M19 21v-2a4 4 0 00-4-4H9a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                Responsible: <strong style="color:#475569;font-weight:600;">{{ $responsible?->staffLabel() ?: 'Unassigned' }}</strong>
                            </span>
                        @endif
                    </div>
                </div>

                @unless($isModalEmbed)
                <div class="vehicle-show-actions rfp-actions">
                    <x-back-link :fallback="$backFallbackUrl" />
                    @if($cncVehicleSignedForm)
                        <a href="{{ route('customer-transmittals.preview', $cncVehicleSignedForm) }}"
                           class="btn btn-primary lto-doc-preview-trigger"
                           data-preview-url="{{ route('customer-transmittals.preview', $cncVehicleSignedForm) }}"
                           data-download-url="{{ route('customer-transmittals.preview', [$cncVehicleSignedForm, 'download' => 1]) }}"
                           data-doc-title="Signed Transmittal Form ({{ $cncVehicleSignedForm->reference() }})"
                           data-doc-vehicle="CS {{ $displayCsNo }}"
                           data-filename="{{ $cncVehicleSignedForm->original_name ?: 'signed-transmittal.pdf' }}"
                           data-audit="Uploaded by {{ $cncVehicleSignedForm->uploadedBy?->name ?: 'LTO team' }}"
                           data-loading-skip
                           aria-haspopup="dialog">View Signed Transmittal Form</a>
                    @endif
                    @php
                        $canPrepareThisTransmittal = ($transmittalSelectable ?? (!$record->customer_transmittal_id && (\App\Services\LtoRequestWorkflow::isPendingTransmittalStatus($vehicleDisplayStatus) || in_array($vehicleDisplayStatus, ['Registered', 'REGISTERED', 'Partially Registered'], true))))
                            && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor());
                        $hasPendingStep1Scan = $record->customerTransmittal && ! $record->customerTransmittal->isTransmitted()
                            && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor());
                        $hasPendingOrCrScan = $record->orCrTransmittal && ! $record->orCrTransmittal->isTransmitted()
                            && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor());
                        $hasPendingStep2Scan = $record->physicalPlateTransmittal && ! $record->physicalPlateTransmittal->isTransmitted()
                            && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor());
                        $hasPendingOriginalCrScan = $record->originalCrTransmittal && ! $record->originalCrTransmittal->isTransmitted()
                            && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor());
                    @endphp
                    @if($hasPendingStep1Scan)
                        <a href="{{ route('customer-transmittals.show', $record->customerTransmittal) }}#signedTransmittal" class="btn btn-primary">Upload Signed Transmittal ({{ $record->customerTransmittal->reference() }})</a>
                    @elseif($hasPendingOrCrScan)
                        <a href="{{ route('customer-transmittals.show', $record->orCrTransmittal) }}#signedTransmittal" class="btn btn-primary">Upload OR/CR Scan ({{ $record->orCrTransmittal->reference() }})</a>
                    @elseif($hasPendingStep2Scan)
                        <a href="{{ route('customer-transmittals.show', $record->physicalPlateTransmittal) }}#signedTransmittal" class="btn btn-primary">Upload Physical Plate Scan ({{ $record->physicalPlateTransmittal->reference() }})</a>
                    @elseif($hasPendingOriginalCrScan)
                        <a href="{{ route('customer-transmittals.show', $record->originalCrTransmittal) }}#signedTransmittal" class="btn btn-primary">Upload Original CR Scan ({{ $record->originalCrTransmittal->reference() }})</a>
                    @elseif($canPrepareThisTransmittal && $record->usesDocumentScopedTransmittal())
                        <a href="#section-transmittal" class="btn btn-primary">Open Transmittal</a>
                    @elseif($canPrepareThisTransmittal)
                        <a id="customer-transmittal" href="{{ route('customer-transmittals.create', ['record_ids' => [$record->id]]) }}" class="btn btn-primary">{{ $record->isReadyForPhysicalPlateTransmittal() ? 'Prepare Physical Plate Transmittal' : 'Prepare '.$transmittalLabel }}</a>
                    @endif
                    @if($primaryRfp)
                        @include('admin._request-controls', ['rfp' => $primaryRfp, 'showRemoval' => false])
                    @endif
                    @can('manage-vehicle-records')
                        @unless($record->isAwaitingTransfer())
                            <a href="{{ route('lto.edit', ['record' => $record, ...$navFromParams]) }}" class="btn {{ $isClosedBadge ? 'btn-primary' : 'btn-secondary' }}">Edit Vehicle</a>
                        @endunless
                    @endcan
                    @can('delete-vehicle-records')
                        @unless($record->isAwaitingTransfer())
                            <form method="POST" action="{{ route('lto.destroy', $record) }}" data-confirm-password data-confirm="Are you sure you want to delete this vehicle record?" data-confirm-title="Delete vehicle record?" data-confirm-accept="Delete record" data-confirm-tone="danger" style="margin: 0;">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-secondary" style="color: #dc2626;">Delete Vehicle</button>
                            </form>
                        @endunless
                    @endcan
                    @include('transfers._transfer-modal', ['record' => $record, 'showTransferredBadge' => false, 'showPendingBadge' => false])
                    @if($canSubmitRegistrationRfp && !$record->isAwaitingTransfer())
                        <a href="{{ route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']) }}" class="btn {{ $isClosedBadge ? 'btn-secondary' : 'btn-primary' }}">Submit Registration RFP</a>
                    @endif
                </div>
                @endunless
            </div>

            @unless($isCncVehicleViewer)
                <x-transfer-ongoing-notice :target="$record" />
            @endunless

            @if(auth()->user()->isDealers() || (auth()->user()->isCNC() && $dealerTransmittalSteps->isNotEmpty()))
                @include('lto._transmittal-stages')
            @endif
            @include('lto._manual-source-document')
            @include('lto._dealer-receipt-documents')
            @unless($record->wasImportedClosed())
            <div class="table-card" style="padding: 24px;">
                <div class="vehicle-form-layout vehicle-form-single-col" style="margin-bottom: 0;">
                    <div class="vehicle-details-container">
                        <h3 class="vehicle-section-title" style="margin-bottom: 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
                            <span>Vehicle Information</span>
                            @unless($isCncVehicleViewer)
                                @include('transfers._pending-badge', ['target' => $record])
                                @include('transfers._transferred-badge', ['target' => $record])
                            @endunless
                        </h3>
                        <dl class="vehicle-details-grid">
                            <div class="vehicle-detail-card">
                                <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">BRAND</dt>
                                <dd style="margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow-wrap: anywhere;">{{ filled($record->brand) ? $record->brand : '-' }}</dd>
                            </div>
                            @foreach(\App\Support\VehicleFields::definitions() as $field => $definition)
                                @php
                                    $value = $record->{$field};
                                    if ($value instanceof \DateTimeInterface) {
                                        $value = $value->format('Y-m-d');
                                    } elseif ($field === 'cs_no' && filled($value)) {
                                        $value = mb_strtoupper((string) $value, 'UTF-8');
                                    }
                                @endphp
                                <div class="vehicle-detail-card">
                                    <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">{{ $definition['label'] }}</dt>
                                    <dd data-registration-field="{{ $field }}" style="margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow-wrap: anywhere; @if(in_array($field, ['cs_no', 'engine_no', 'chassis_no'], true)) font-family: monospace; @endif">{{ filled($value) ? $value : '-' }}<x-accepted-document-mismatch :field="$field" :accepted-fields="$acceptedMismatchFields ?? []" :mismatch-details="$acceptedMismatchDetails[$field] ?? []" /></dd>
                                </div>
                                @if(!$isCncVehicleViewer && $field === 'plate_assignment' && $record->shouldShowPhysicalPlate())
                                    <div class="vehicle-detail-card">
                                        <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">Physical Plate</dt>
                                        <dd style="margin: 0; display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 600; color: #0f172a;">
                                            @include('components.physical-plate-confirmation', ['plateRecord' => $record])
                                        </dd>
                                    </div>
                                    <div class="vehicle-detail-card">
                                        <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">Original CR Copy</dt>
                                        <dd style="margin: 0; display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 600; color: #0f172a;">
                                            @include('components.original-cr-confirmation', ['crRecord' => $record])
                                        </dd>
                                    </div>
                                @endif
                            @endforeach
                            @foreach($vehiclePlateRequests as $plateRequest)
                                @php
                                    $requestedPlate = trim((string) ($plateRequest['plate_number'] ?? ''));
                                @endphp
                                <div class="vehicle-detail-card">
                                    <dt style="font-size: 11px; color: #64748b; font-weight: 700; text-transform: uppercase; margin-bottom: 4px;">{{ $plateRequest['item_name'] }}</dt>
                                    <dd style="margin: 0; font-size: 14px; font-weight: 600; color: #0f172a; overflow-wrap: anywhere;">
                                        {{ $requestedPlate ?: '-' }}
                                        @if(($plateRequest['item_name'] ?? '') === 'Regular Plate Request' && $requestedPlate !== '')
                                            <div style="font-size:11px;color:#64748b;font-weight:500;">Plate Ending Number is: {{ substr(preg_replace('/\s+/', '', $requestedPlate), -1) }}</div>
                                        @endif
                                        @if($canViewRequestFees)
                                            <div style="font-size:11px;color:#64748b;font-weight:500;">Amount: ₱{{ number_format((float) ($plateRequest['amount'] ?? 0), 2) }}</div>
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                </div>
            </div>
            @endunless
            @include('lto._imported-registration')
        </section>

        {{-- SECTION 2: PAYMENT REQUEST / REGISTRATION DOCUMENTS (rfp/show.blade.php) --}}
        @if($hasRequestSection)
            <section id="section-request" class="unified-show-section {{ $activeSection === 'request' ? 'unified-show-section--focused' : '' }}" data-show-section="request" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
                @if($linkedRfps->count() > 1)
                    <div class="unified-show-section-switcher no-print">
                        @foreach($linkedRfps as $rfpOption)
                            <a href="{{ route('lto.show', ['record' => $record, 'section' => 'request', 'rfp_id' => $rfpOption->id, ...$navFromParams]) }}#section-request"
                               class="btn btn-sm {{ (int) $rfpOption->id === (int) $rfpSection['rfp']->id ? 'btn-primary' : 'btn-secondary' }}">
                                {{ $rfpOption->request_series_code ?: $rfpOption->rfp_number }}
                            </a>
                        @endforeach
                    </div>
                @endif
                @include('rfp._show-content', [...$rfpSection, 'embedded' => true])
            </section>
        @endif

        {{-- SECTION 3: AREA TRANSFER (transfers/show.blade.php) --}}
        @if($hasTransferSection)
            <section id="section-transfer" class="unified-show-section {{ $activeSection === 'transfer' ? 'unified-show-section--focused' : '' }}" data-show-section="transfer" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
                @if($linkedTransfers->count() > 1)
                    <div class="unified-show-section-switcher no-print">
                        @foreach($linkedTransfers as $transferOption)
                            <a href="{{ route('lto.show', ['record' => $record, 'section' => 'transfer', 'transfer_id' => $transferOption->id, ...$navFromParams]) }}#section-transfer"
                               class="btn btn-sm {{ $transferSection && (int) $transferOption->id === (int) $transferSection['transfer']->id ? 'btn-primary' : 'btn-secondary' }}">
                                {{ $transferOption->from_area }} &rarr; {{ $transferOption->to_area }} ({{ $transferOption->status }})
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

        {{-- SECTION 4: TRANSMITTALS (customer-transmittals/show.blade.php) --}}
        @if($hasTransmittalSection)
            <section id="section-transmittal" class="unified-show-section {{ $activeSection === 'transmittal' ? 'unified-show-section--focused' : '' }}" data-show-section="transmittal" tabindex="-1" @if($hasMultipleSections) data-no-snap @endif>
                @if($linkedTransmittals->count() > 1)
                    <div class="unified-show-section-switcher no-print">
                        @foreach($linkedTransmittals as $transmittalOption)
                            <a href="{{ route('lto.show', ['record' => $record, 'section' => 'transmittal', 'transmittal_id' => $transmittalOption->id, ...$navFromParams]) }}#section-transmittal"
                               class="btn btn-sm {{ $transmittalSection && (int) $transmittalOption->id === (int) $transmittalSection['transmittal']->id ? 'btn-primary' : 'btn-secondary' }}">
                                {{ $transmittalOption->reference() }}
                            </a>
                        @endforeach
                    </div>
                @endif
                @if($transmittalSection)
                    @include('customer-transmittals._show-content', [...$transmittalSection, 'embedded' => true, 'returnRecordId' => $record->id, 'returnFrom' => $navFrom])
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

    @unless($isModalEmbed)
        @include('lto._processing-lifecycle')
    @endunless
</div>
@if($isModalEmbed && session('success'))
    @push('scripts')
        <script>
            if (window.parent && window.parent !== window) {
                window.parent.postMessage({
                    type: 'gls:dealer-receipt-updated',
                    recordId: @json($record->id),
                    receiptComplete: @json($dealerReceiptCompleted),
                }, window.location.origin);
            }
        </script>
    @endpush
@endif
@include('lto._receipt-modal')
@include('components.accepted-document-mismatch-modal')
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
            if (page.dataset.activeSection !== section.dataset.showSection) setActive(section, true, true);
        });
    }, { passive: true });
})();
</script>
@endpush
@endif
@endsection
