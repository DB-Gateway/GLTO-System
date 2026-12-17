@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/rfp-preview-mode.css') }}?v={{ filemtime(public_path('css/rfp-preview-mode.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
@endpush

@section('content')
@php
    $transmittalLabel = auth()->user()->transmittalLabel();
    $vehicleCount = count($previewVehicles);
    $isTransferredType = $type === \App\Models\CustomerTransmittal::TYPE_TRANSFERRED;
    $transferOriginArea = $isTransferredType ? ($transferToArea ?? 'Origin LTO area') : null;
    $isPhysicalPlateType = $type === \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE;
    $isOriginalCrType = $type === \App\Models\CustomerTransmittal::TYPE_ORIGINAL_CR;
    $isOrCrType = $type === \App\Models\CustomerTransmittal::TYPE_OR_CR;
    $isMixedFollowUp = $isMixedFollowUp ?? false;
    $isFollowUp = $isPhysicalPlateType || $isOriginalCrType || $isOrCrType || $isMixedFollowUp;
    $previewVehiclesById = collect($previewVehicles)->keyBy(fn ($v) => (int) ($v['id'] ?? 0));
    $documentScoped = $documentScoped ?? false;
    $stepNumber = $stepNumber ?? ($isFollowUp ? 2 : 1);
    $stageDestination = match ($stepDestination ?? null) {
        'cnc' => 'CNC',
        'dealer' => 'Dealer',
        default => ($isOriginalCrType || $type === 'financing' ? 'CNC' : 'Dealer'),
    };
    $paymentLabel = match ($type) {
        'financing' => 'CNC',
        \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE => ($records->first()?->customerTransmittal?->type === 'financing' ? 'CNC' : 'Dealer').' · Physical Plate',
        default => 'Dealer',
    };
    if ($documentScoped) {
        $paymentLabel = $stageDestination;
    }
    if ($isTransferredType) {
        $paymentLabel = $transferOriginArea;
    }
    $startEditing = $errors->any();
    $includesOriginalCr = $includeOriginalCr ?? false;
    $includesPhysicalPlate = $includePhysicalPlate ?? false;
    $canIncludeOriginalCr = $canIncludeOriginalCr ?? false;
    $canIncludePhysicalPlate = $canIncludePhysicalPlate ?? false;
    $canIncludeOriginalCrForDealer = $canIncludeOriginalCrForDealer ?? ($canIncludeAllDocuments ?? false);
    $canIncludeAllDocuments = $canIncludeAllDocuments ?? false;
    $canPrioritizeCnc = $canPrioritizeCnc ?? false;
    $hasOutstandingBalance = $hasOutstandingBalance ?? !($allZeroBalance ?? true);
    $allZeroBalance = $allZeroBalance ?? !$hasOutstandingBalance;
    $allWithBalance = $allWithBalance ?? ($hasOutstandingBalance && !$allZeroBalance);
    $isMixedBalance = $hasOutstandingBalance && !$allWithBalance;
    $currentStepDestination = ($stepDestination ?? 'dealer') === 'cnc' && $canPrioritizeCnc ? 'cnc' : 'dealer';
    $isOneStep = $currentStepDestination === 'dealer' && $includesOriginalCr && $includesPhysicalPlate;
    $stepSummary = match (true) {
        $currentStepDestination === 'cnc' => 'CNC transmittal: sends Original CR to CNC independently without waiting for Dealer transmittals.',
        $isMixedBalance && $includesOriginalCr && $includesPhysicalPlate => 'Dealer transmittal sends OR + CR Copy + Physical Plate for all selected vehicles, and Original CR only for Cash vehicles with no outstanding balance. Financing Original CR is transmitted separately to CNC.',
        $isMixedBalance && $includesOriginalCr => 'Dealer transmittal sends OR + CR Copy for all selected vehicles, and Original CR only for Cash vehicles with no outstanding balance. Financing Original CR is transmitted separately to CNC.',
        $isOneStep => 'Dealer transmittal: sends OR + CR Copy + Original CR + Physical Plate to Dealer.',
        $includesPhysicalPlate && !$includesOriginalCr => $isMixedBalance
            ? 'Dealer transmittal sends OR + CR Copy + Physical Plate for all selected vehicles. Cash Original CR goes to Dealer; Financing Original CR is transmitted separately to CNC.'
            : ($hasOutstandingBalance
                ? 'Dealer transmittal sends OR + CR Copy + Physical Plate to Dealer. Original CR is transmitted separately to CNC.'
                : 'Dealer transmittal sends OR + CR Copy + Physical Plate to Dealer. Original CR can be transmitted to Dealer once available.'),
        $includesOriginalCr && !$includesPhysicalPlate => 'Dealer transmittal sends OR + CR Copy + Original CR to Dealer. Physical Plate can be transmitted to Dealer once available.',
        default => $isMixedBalance
            ? 'Dealer transmittal sends OR + CR Copy for all selected vehicles. Physical Plate and Cash Original CR go to Dealer once available; Financing Original CR is transmitted separately to CNC.'
            : ($hasOutstandingBalance
                ? 'Dealer transmittal sends OR + CR Copy to Dealer. Physical Plate goes to Dealer once available; Original CR is transmitted separately to CNC.'
                : 'Dealer transmittal sends OR + CR Copy to Dealer. Physical Plate and Original CR can be transmitted to Dealer once available.'),
    };
    $canChooseDealer = $canChooseDealer ?? true;
    $canChooseCnc = $canChooseCnc ?? false;
    $hasMissingOriginalCr = collect($records)->contains(fn ($r) => ! (bool) ($r->has_original_cr ?? false));
    $destinationHintText = match (true) {
        $canChooseDealer && $canChooseCnc => 'Partially registered vehicles with confirmed CR Original may be transmitted to either Dealer or CNC.',
        !$canChooseDealer && $canChooseCnc => 'Complete documents with an outstanding balance detected. Transmittal is restricted to CNC since the CR Original Copy should be given to the bank.',
        $hasMissingOriginalCr => 'CR Original Copy must be confirmed to proceed with CNC transmittal, since CNC requires the CR Original. Currently restricted to Dealer.',
        default => 'Complete documents with no outstanding balance detected. Transmittal is restricted to Dealer.',
    };
    $destinationFieldId = match (true) {
        $isTransferredType => 'transferOriginArea',
        $documentScoped && !$isFollowUp => 'create-step-destination',
        !$isFollowUp => 'transmittalDestinationSelect',
        default => 'transmittalDestinationDisplay',
    };
@endphp
<div class="rfp-page rfp-preview-page" id="rfpPreviewPage" data-rfp-mode="{{ $startEditing ? 'edit' : 'preview' }}" data-rfp-inline-edit="true">
    <div class="rfp-page-heading">
        <div>
            
        </div>
        <div class="rfp-actions">
            <x-back-link :fallback="route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal'])" />
        </div>
    </div>

    <div class="rfp-switch-bar no-print">
        <div>
            <strong id="rfpModeLabel" data-preview-label="{{ $transmittalLabel }} preview" data-edit-label="Editing transmittal details">{{ $startEditing ? 'Editing transmittal details' : $transmittalLabel.' preview' }}</strong>
        </div>
        <div class="rfp-actions">
            <span class="rfp-mode-badge">{{ $header }}</span>
            <button type="button" class="btn btn-secondary" id="editRfpDetailsButton" aria-controls="rfpRequestSummary rfpLivePreview" aria-expanded="{{ $startEditing ? 'true' : 'false' }}">{{ $startEditing ? 'Review preview' : 'Edit details' }}</button>
        </div>
    </div>

    <section class="rfp-request-summary transmittal-request-summary no-print"
             id="rfpRequestSummary"
             aria-label="{{ $transmittalLabel }} summary"
             @if($documentScoped && !$isFollowUp && !$isTransferredType)
                 data-transmittal-step-one-documents
                 data-allows-original-cr="{{ $canIncludeOriginalCr ? 'true' : 'false' }}"
                 data-allows-original-cr-for-dealer="{{ $canIncludeOriginalCrForDealer ? 'true' : 'false' }}"
                 data-allows-physical-plate="{{ $canIncludePhysicalPlate ? 'true' : 'false' }}"
                 data-allows-all-documents="{{ $canIncludeAllDocuments ? 'true' : 'false' }}"
                 data-allows-cnc-priority="{{ $canPrioritizeCnc ? 'true' : 'false' }}"
                 data-has-outstanding="{{ $hasOutstandingBalance ? 'true' : 'false' }}"
                 data-all-with-balance="{{ $allWithBalance ? 'true' : 'false' }}"
             @endif>
        <dl>
            <div>
                <dt><label for="{{ $destinationFieldId }}">{{ $documentScoped || $isFollowUp || $isTransferredType ? 'Destination' : 'Payment Type' }}</label></dt>
                <dd data-rfp-summary data-transmittal-summary-type>{{ $paymentLabel }}</dd>
                <dd class="rfp-summary-control">
                    @if($isTransferredType)
                        <input type="text" id="transferOriginArea" form="rfpForm" class="form-control rfp-muted-field" value="{{ $transferOriginArea }}" readonly>
                    @elseif($documentScoped && !$isFollowUp)
                        <select id="create-step-destination" name="step_destination" form="rfpForm" class="form-control" data-transmittal-step-destination>
                            <option value="dealer" @selected($currentStepDestination === 'dealer')>Dealer</option>
                            @if($canPrioritizeCnc)
                                <option value="cnc" @selected($currentStepDestination === 'cnc')>CNC</option>
                            @endif
                        </select>
                    @elseif(!$isFollowUp)
                        <select id="transmittalDestinationSelect" form="rfpForm" class="form-control" data-transmittal-destination-select>
                            @if($canChooseDealer)
                                <option value="cash" @selected($type === 'cash')>Dealer</option>
                            @endif
                            @if($canChooseCnc)
                                <option value="financing" @selected($type === 'financing')>CNC</option>
                            @endif
                        </select>
                    @else
                        <input type="text" id="transmittalDestinationDisplay" form="rfpForm" class="form-control rfp-muted-field" value="{{ $paymentLabel }}" readonly>
                    @endif
                </dd>
            </div>
            <div>
                <dt><label for="transmittalVehiclesCountDisplay">Vehicles Included</label></dt>
                <dd data-rfp-summary data-transmittal-summary-count>{{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }}</dd>
                <dd class="rfp-summary-control">
                    <input type="text" id="transmittalVehiclesCountDisplay" form="rfpForm" class="form-control rfp-muted-field" value="{{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }}" readonly>
                </dd>
            </div>
            <div>
                <dt><label for="transmittalDateDisplay">Prepared Date</label></dt>
                <dd data-rfp-summary>{{ $transmittalDate }}</dd>
                <dd class="rfp-summary-control">
                    <input type="text" id="transmittalDateDisplay" form="rfpForm" class="form-control rfp-muted-field" value="{{ $transmittalDate }}" readonly>
                </dd>
            </div>
            <div>
                <dt><label for="preparedByInput">Prepared By</label></dt>
                <dd data-rfp-summary data-transmittal-summary-prepared>{{ $preparedByName ?: 'Unassigned' }}</dd>
                <dd class="rfp-summary-control">
                    <input type="text" name="prepared_by_name" id="preparedByInput" form="rfpForm" class="form-control" value="{{ $preparedByName }}" maxlength="255" required placeholder="Printed name of LTO Staff">
                    @error('prepared_by_name')
                        <p class="rfp-hint" style="color:#b91c1c">{{ $message }}</p>
                    @enderror
                </dd>
            </div>
            <div>
                <dt><label for="receivedByInput">Received By</label></dt>
                <dd data-rfp-summary data-transmittal-summary-received>{{ $receivedBy ?: 'For signature upon release' }}</dd>
                <dd class="rfp-summary-control">
                    <input type="text" name="received_by" id="receivedByInput" form="rfpForm" class="form-control" value="{{ $receivedBy }}" maxlength="255" placeholder="{{ $isTransferredType ? 'Origin LTO recipient name' : 'Customer / Dealer recipient name' }}">
                    @error('received_by')
                        <p class="rfp-hint" style="color:#b91c1c">{{ $message }}</p>
                    @enderror
                </dd>
            </div>
        </dl>
        @if($documentScoped && !$isFollowUp && !$isTransferredType)
            <p class="rfp-hint rfp-summary-control transmittal-summary-routing" data-transmittal-document-routing aria-live="polite">{{ $stepSummary }}</p>
        @elseif(!$isTransferredType && !$isFollowUp)
            <p class="rfp-hint rfp-summary-control transmittal-summary-routing" id="transmittalDestinationHint">{{ $destinationHintText }}</p>
        @endif
    </section>

    @php
        $recordsPartial = collect($records)->filter(fn ($r) => ! (bool) ($r->has_physical_plate ?? false));
    @endphp
    @if(!$isTransferredType && !$documentScoped && $recordsPartial->isNotEmpty() && !$isFollowUp)
        <div class="transmittal-outstanding-warning no-print" role="alert">
            <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <div>
                <strong>Two-Step Transmittal (OR/CR Only)</strong>
            </div>
        </div>
    @endif

    <div class="rfp-create-grid-container">
        <div class="rfp-create-main-column">
            <form method="POST" action="{{ route('customer-transmittals.store') }}" id="rfpForm" data-user-id="{{ auth()->id() }}" @if($documentScoped && !$isTransferredType) data-transmittal-document-flow @endif>
                @csrf
                <input type="hidden" name="type" value="{{ $type }}">
                @if($documentScoped && !$isFollowUp && !$isTransferredType)
                    <input type="hidden" name="include_original_cr" value="{{ $includesOriginalCr ? '1' : '0' }}">
                    <input type="hidden" name="include_physical_plate" value="{{ $includesPhysicalPlate ? '1' : '0' }}">
                @endif

                <div id="rfpEditPanel" class="rfp-edit-panel" inert>
                    @foreach($records as $rec)
                        <input type="checkbox" name="record_ids[]" value="{{ $rec->id }}" data-transmittal-create-unit data-has-plate="{{ $rec->has_physical_plate ? 'true' : 'false' }}" data-has-original-cr="{{ $rec->has_original_cr ? 'true' : 'false' }}" data-has-outstanding="{{ (float) ($rec->outstanding_balance ?? 0) > 0 ? 'true' : 'false' }}" checked aria-label="Include vehicle {{ $rec->cs_no }}">
                    @endforeach
                </div>

                <div class="transmittal-create-empty-warning" data-transmittal-empty-warning hidden role="alert">
                    Select at least one vehicle in Edit details to generate this transmittal.
                </div>

                <div class="rfp-actions rfp-submit-actions no-print" style="justify-content:flex-end;margin-top:16px">
                    <a href="{{ route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']) }}" class="btn btn-secondary">Cancel</a>
                    <button type="submit" class="btn btn-primary" id="submitTransmittalButton" @disabled($vehicleCount === 0)>Generate Transmittal</button>
                </div>
            </form>
        </div>

        <div class="rfp-create-preview-column" id="rfpLivePreview">
            @include('customer-transmittals._paper', [
                'isPreview' => true,
                'vehicles' => $previewVehicles,
                'type' => $type,
                'header' => $header,
                'stepNumber' => $stepNumber,
                'stepDestination' => $stepDestination ?? null,
                'transferOriginArea' => $transferOriginArea,
                'canChooseDealer' => $canChooseDealer ?? false,
                'canChooseCnc' => $canChooseCnc ?? false,
                'reference' => 'Preview · Pending Generation',
                'date' => $transmittalDate,
                'preparedBy' => $preparedByName,
                'receivedBy' => $receivedBy,
            ])
        </div>
    </div>
</div>

@push('scripts')
    <script src="{{ asset('js/rfp-preview-mode.js') }}?v={{ filemtime(public_path('js/rfp-preview-mode.js')) }}" defer></script>
    <script src="{{ asset('js/customer-transmittal-create.js') }}?v={{ filemtime(public_path('js/customer-transmittal-create.js')) }}" defer></script>
@endpush
@endsection
