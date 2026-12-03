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
    $isPhysicalPlateType = $type === \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE;
    $isOriginalCrType = $type === \App\Models\CustomerTransmittal::TYPE_ORIGINAL_CR;
    $isOrCrType = $type === \App\Models\CustomerTransmittal::TYPE_OR_CR;
    $isFollowUp = $isPhysicalPlateType || $isOriginalCrType || $isOrCrType;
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
@endphp
<div class="rfp-page rfp-preview-page" id="rfpPreviewPage" data-rfp-mode="preview">
    <div class="rfp-page-heading">
        <div>
            
        </div>
        <div class="rfp-actions">
            <x-back-link :fallback="route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal'])" />
        </div>
    </div>

    <div class="rfp-switch-bar no-print">
        <div>
            <strong id="rfpModeLabel" data-preview-label="{{ $transmittalLabel }} preview" data-edit-label="Editing transmittal details">{{ $transmittalLabel }} preview</strong>
            @if($documentScoped && !$isFollowUp)
                <p>Choose which available documents to include and verify the vehicles and recipient.</p>
            @else
                <p>Verify vehicle availability, prepared by, and recipient before creating the formal transmittal.</p>
            @endif
        </div>
        <div class="rfp-actions">
            <span class="rfp-mode-badge">{{ $header }}</span>
            <button type="button" class="btn btn-secondary" id="editRfpDetailsButton" aria-controls="rfpEditPanel" aria-expanded="false">Edit details</button>
        </div>
    </div>

    <section class="rfp-request-summary no-print" aria-label="{{ $transmittalLabel }} summary">
        <dl>
            <div><dt>Transmittal Type</dt><dd data-transmittal-summary-header>{{ $header }}</dd></div>
            <div><dt>{{ $documentScoped || $isFollowUp ? 'Destination' : 'Payment Type' }}</dt><dd data-transmittal-summary-type>{{ $paymentLabel }}</dd></div>
            <div><dt>Vehicles Included</dt><dd data-transmittal-summary-count>{{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }}</dd></div>
            <div><dt>Prepared Date</dt><dd>{{ $transmittalDate }}</dd></div>
            <div><dt>Prepared By</dt><dd data-transmittal-summary-prepared>{{ $preparedByName ?: 'Unassigned' }}</dd></div>
            <div><dt>Received By</dt><dd data-transmittal-summary-received>{{ $receivedBy ?: 'For signature upon release' }}</dd></div>
        </dl>
    </section>

    @php
        $recordsPartial = collect($records)->filter(fn ($r) => ! (bool) ($r->has_physical_plate ?? false));
    @endphp
    @if(!$documentScoped && $recordsPartial->isNotEmpty() && !$isFollowUp)
        <div class="transmittal-outstanding-warning no-print" role="alert">
            <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <div>
                <strong>Two-Step Transmittal (OR/CR Only)</strong>
            </div>
        </div>
    @endif

    <div class="rfp-create-grid-container">
        <div class="rfp-create-main-column">
            <form method="POST" action="{{ route('customer-transmittals.store') }}" id="rfpForm" data-user-id="{{ auth()->id() }}" @if($documentScoped) data-transmittal-document-flow @endif>
                @csrf
                <input type="hidden" name="type" value="{{ $type }}">

                <div id="rfpEditPanel" class="rfp-edit-panel" inert>
                    <div class="rfp-section">
                        <div class="rfp-section-body">
                            <h2 class="rfp-section-title">Transmittal details</h2>
                            <div class="rfp-fields">
                                @if($documentScoped && !$isFollowUp)
                                    <div class="span-2">
                                        @include('customer-transmittals._step-one-documents', ['documentFieldPrefix' => 'create'])
                                    </div>
                                @elseif(!$isFollowUp)
                                    @php
                                        $canChooseDealer = $canChooseDealer ?? true;
                                        $canChooseCnc = $canChooseCnc ?? false;
                                        $hasMissingOriginalCr = collect($records)->contains(fn ($r) => ! (bool) ($r->has_original_cr ?? false));
                                        $destinationHintText = match (true) {
                                            $canChooseDealer && $canChooseCnc => 'Partially registered vehicles with confirmed CR Original may be transmitted to either Dealer or CNC.',
                                            !$canChooseDealer && $canChooseCnc => 'Complete documents with an outstanding balance detected. Transmittal is restricted to CNC since the CR Original Copy should be given to the bank.',
                                            $hasMissingOriginalCr => 'CR Original Copy must be confirmed to proceed with CNC transmittal, since CNC requires the CR Original. Currently restricted to Dealer.',
                                            default => 'Complete documents with no outstanding balance detected. Transmittal is restricted to Dealer.',
                                        };
                                    @endphp
                                    <div>
                                        <label for="transmittalDestinationSelect">Transmittal Destination</label>
                                        <select id="transmittalDestinationSelect" class="form-control" data-transmittal-destination-select>
                                            @if($canChooseDealer)
                                                <option value="cash" @selected($type === 'cash')>Dealer</option>
                                            @endif
                                            @if($canChooseCnc)
                                                <option value="financing" @selected($type === 'financing')>CNC</option>
                                            @endif
                                        </select>
                                        <p class="rfp-hint" id="transmittalDestinationHint">{{ $destinationHintText }}</p>
                                    </div>
                                @endif
                                <div>
                                    <label for="transmittalHeaderDisplay">Transmittal Type</label>
                                    <input type="text" id="transmittalHeaderDisplay" class="form-control rfp-muted-field" value="{{ $header }}" readonly>
                                    @if($documentScoped && $isFollowUp)
                                        <p class="rfp-hint">
                                            @if($isOriginalCrType)
                                                Original CR Copy is sent to {{ $stageDestination }}.
                                            @elseif($isOrCrType)
                                                OR and CR Copy are sent to Dealer.
                                            @elseif(($includeOriginalCr ?? false) && ($includePhysicalPlate ?? false))
                                                Original CR and Physical Plate are sent to the Dealer together.
                                            @elseif($isPhysicalPlateType && in_array('or', $previewVehicles[0]['transmitted_documents'] ?? [], true))
                                                OR, CR Copy, and Physical Plate are sent to the Dealer together.
                                            @else
                                                Physical Plate is sent to the Dealer.
                                            @endif
                                        </p>
                                    @elseif(!$documentScoped)
                                        <p class="rfp-hint">{{ $isPhysicalPlateType ? 'Uses the same CNC or Dealer destination selected on the initial OR/CR transmittal.' : 'Determined by destination (Dealer or CNC) and vehicle registration status.' }}</p>
                                    @endif
                                </div>
                                <div>
                                    <label for="preparedByInput">Prepared By</label>
                                    <input type="text" name="prepared_by_name" id="preparedByInput" class="form-control" value="{{ $preparedByName }}" maxlength="255" required placeholder="Printed name of LTO Staff">
                                    @error('prepared_by_name')
                                        <p class="rfp-hint" style="color:#b91c1c">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label for="receivedByInput">Received By <span style="font-weight:500;color:#64748b">(optional)</span></label>
                                    <input type="text" name="received_by" id="receivedByInput" class="form-control" value="{{ $receivedBy }}" maxlength="255" placeholder="Customer / Dealer recipient name">
                                    @error('received_by')
                                        <p class="rfp-hint" style="color:#b91c1c">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="rfp-section">
                        <div class="rfp-section-body" style="padding-bottom:14px">
                            <h2 class="rfp-section-title" style="margin-bottom:4px">Included Pending Transmittal vehicles</h2>
                            <p class="rfp-hint" style="margin-top:0">Uncheck any vehicle you wish to exclude before submitting this transmittal.</p>
                        </div>
                        <div class="table-responsive">
                            <table class="gls-table">
                                <thead>
                                    <tr>
                                        <th scope="col" style="width:44px">Include</th>
                                        <th scope="col">CS No.</th>
                                        <th scope="col">Customer Name</th>
                                        <th scope="col">Vehicle</th>
                                        <th scope="col">Branch / Area</th>
                                        <th scope="col">Plate / MV File</th>
                                        <th scope="col">Requirements</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($records as $rec)
                                        <tr>
                                            <td>
                                                <input type="checkbox" name="record_ids[]" value="{{ $rec->id }}" data-transmittal-create-unit data-has-plate="{{ $rec->has_physical_plate ? 'true' : 'false' }}" data-has-original-cr="{{ $rec->has_original_cr ? 'true' : 'false' }}" data-has-outstanding="{{ (float) ($rec->outstanding_balance ?? 0) > 0 ? 'true' : 'false' }}" checked aria-label="Include vehicle {{ $rec->cs_no }}">
                                            </td>
                                            <td><strong>{{ $rec->cs_no ?: '-' }}</strong></td>
                                            <td>{{ $rec->customer ?: '-' }}</td>
                                            <td>{{ trim(($rec->brand ?? '').' '.($rec->model ?? '')) ?: '-' }}</td>
                                            <td>{{ $rec->branch ?: '-' }}<br><small style="color:#64748b">{{ \App\Services\RfpRates::canonicalArea((string) $rec->region) ?: $rec->region }}</small></td>
                                            <td>{{ $rec->plate_assignment ?: '-' }}<br><small style="color:#64748b">MV: {{ $rec->mv_file_no ?: '-' }}</small></td>
                                            <td>
                                                @if($isFollowUp)
                                                    @php
                                                        $followUpBadgeLabel = match (true) {
                                                            $isOriginalCrType => 'Original CR Copy',
                                                            $isOrCrType => 'OR · CR Copy',
                                                            $documentScoped && in_array('or', $previewVehicles[0]['transmitted_documents'] ?? [], true) => 'OR · CR Copy · Physical Plate',
                                                            $documentScoped && ($includeOriginalCr ?? false) => 'Original CR · Physical Plate',
                                                            default => 'Physical Plate',
                                                        };
                                                    @endphp
                                                    <span class="badge status-badge">{{ $followUpBadgeLabel }}</span>
                                                    @if($rec->customerTransmittal)
                                                        <br><small style="color:#64748b">Initial: {{ $rec->customerTransmittal->reference() }}</small>
                                                    @endif
                                                @else
                                                    @php
                                                        $availableReqLabels = array_values(array_filter([
                                                            $rec->hasOfficialReceipt() ? 'OR' : null,
                                                            $rec->hasCertificateOfRegistration() ? 'CR Copy' : null,
                                                            $rec->has_original_cr ? 'CR Original' : null,
                                                            $rec->has_physical_plate ? 'Plate' : null,
                                                        ]));
                                                    @endphp
                                                    @if($documentScoped)
                                                        <span class="badge status-badge" title="Documents available for this vehicle">{{ implode(' · ', $availableReqLabels) ?: 'None' }}</span>
                                                    @else
                                                        <span class="badge status-badge" data-req-cnc @if($type !== 'financing') hidden @endif>{{ $rec->has_original_cr ? 'CR Original' : 'No CR Original' }}</span>
                                                        <span class="badge status-badge" data-req-dealer @if($type === 'financing') hidden @endif>{{ implode(' · ', $availableReqLabels) ?: 'None' }}</span>
                                                    @endif
                                                    @if((float) $rec->outstanding_balance > 0)
                                                        <br><small style="color:{{ !$rec->has_physical_plate ? '#d97706' : '#64748b' }}">Bal: ₱{{ number_format((float) $rec->outstanding_balance, 2) }}</small>
                                                    @endif
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="transmittal-create-empty-warning" data-transmittal-empty-warning hidden role="alert">
                    Select at least one vehicle in Edit details to submit this transmittal.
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
                'canChooseDealer' => $canChooseDealer ?? false,
                'canChooseCnc' => $canChooseCnc ?? false,
                'reference' => 'Preview · Pending Submit',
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
