@php
    $isPreview = $isPreview ?? false;
    $paperVehicles = $vehicles ?? [];
    $paperType = $type ?? 'cash';
    $isFinancingPaper = $paperType === \App\Models\CustomerTransmittal::TYPE_FINANCING;
    $isOrCrPaper = $paperType === \App\Models\CustomerTransmittal::TYPE_OR_CR;
    $isPhysicalPlatePaper = $paperType === \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE;
    $isOriginalCrPaper = $paperType === \App\Models\CustomerTransmittal::TYPE_ORIGINAL_CR;
    $isTransferReturnPaper = $paperType === \App\Models\CustomerTransmittal::TYPE_TRANSFERRED;
    $isDocumentPaper = $documentScoped ?? (isset($paperVehicles[0]['transmitted_documents']));
    $paperDestination = match ($stepDestination ?? null) {
        'cnc' => 'CNC',
        'dealer' => 'Dealer',
        default => ($isFinancingPaper || $isOriginalCrPaper ? 'CNC' : 'Dealer'),
    };
    $paperTypeLabel = match ($paperType) {
        'financing' => 'Financing',
        \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE => 'Physical Plate',
        default => 'Cash',
    };
    $paperSubtitle = match ($paperType) {
        'financing' => 'Financing transmittal to CNC · Original CR Copy only',
        \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE => 'Follow-up Physical Plate transmittal · Initial OR/CR transmittal completed',
        default => 'Cash transmittal to Dealer · Registration documents and physical plate availability',
    };
    if ($isDocumentPaper) {
        $paperTypeLabel = $paperDestination;
        $paperSubtitle = $paperDestination === 'CNC'
            ? 'CNC Transmittal · Original CR'
            : 'Dealer Document Transmittal';
    }
    if ($isTransferReturnPaper) {
        $paperTypeLabel = $transferOriginArea ?? 'Origin LTO area';
        $paperSubtitle = 'Registration documents returned to the origin LTO area';
    }
    $isPartialPaper = collect($paperVehicles)->contains(function ($v) {
        return is_array($v) && array_key_exists('has_physical_plate', $v) && !filter_var($v['has_physical_plate'], FILTER_VALIDATE_BOOLEAN);
    });
    $paperHeader = $header ?? \App\Models\CustomerTransmittal::headerFor($paperType, $isPartialPaper);
    $paperReference = $reference ?? 'Pending Reference';
    $paperDate = $date ?? now('Asia/Manila')->format('M d, Y');
    $paperPreparedBy = $preparedBy ?? '';
    $paperReceivedBy = $receivedBy ?? '';
    $paperDocumentColumns = [
        'or' => 'OR',
        'cr_copy' => 'CR Copy',
        'original_cr' => 'CR Original',
        'physical_plate' => 'Physical Plate',
    ];
    $paperVisibleDocuments = match (true) {
        $isPhysicalPlatePaper => ['physical_plate'],
        $isFinancingPaper, $isOriginalCrPaper => ['original_cr'],
        $isOrCrPaper => ['or', 'cr_copy'],
        $isTransferReturnPaper => collect($paperVehicles)
            ->flatMap(fn ($vehicle) => $vehicle['preview_documents'] ?? $vehicle['transmitted_documents'] ?? [])
            ->unique()->values()->all(),
        $isDocumentPaper => collect($paperVehicles)
            ->flatMap(fn ($vehicle) => $vehicle['preview_documents'] ?? $vehicle['transmitted_documents'] ?? [])
            ->unique()->values()->all(),
        default => ['or', 'cr_copy', 'original_cr', 'physical_plate'],
    };
    $paperDocumentColumnWidth = count($paperVisibleDocuments) > 0 ? 34 / count($paperVisibleDocuments) : 0;
    $transmittalLabel = auth()->user()->transmittalLabel();
@endphp
<article class="transmittal-paper" data-customer-transmittal data-paper-type="{{ $paperType }}">
    @include('rfp._watermark')
    <div class="transmittal-letterhead">
        <div class="transmittal-brand">
            <div>
                <img src="{{ asset('images/no-bg-gateway-logo-black.png') }}" alt="GATEWAY">
                <p>New Vehicle Registration System · {{ $transmittalLabel }}</p>
            </div>
        </div>
        <div class="transmittal-reference">
            <strong>{{ $paperReference }}</strong><br>
            Date: {{ $paperDate }}<br>
            Vehicles: <span data-transmittal-preview-count>{{ count($paperVehicles) }}</span> · <span data-transmittal-paper-destination>{{ $paperTypeLabel }}</span>
        </div>
    </div>
    <h1>{{ $paperHeader }}</h1>
    <p class="transmittal-subtitle">{{ $paperSubtitle }}</p>
    <div class="transmittal-table-wrap">
        <table class="transmittal-vehicles">
                <colgroup>
                    <col style="width:4%"><col style="width:22%"><col style="width:22%"><col style="width:18%">
                    @foreach($paperDocumentColumns as $document => $label)
                        <col data-transmittal-document-column="{{ $document }}" @if(!in_array($document, $paperVisibleDocuments, true)) hidden @endif style="width:{{ $paperDocumentColumnWidth }}%">
                    @endforeach
                </colgroup>
                <thead><tr><th scope="col">#</th><th scope="col">Customer Name</th><th scope="col">Vehicle / CS No.</th><th scope="col">Plate / MV File No.</th>
                    @foreach($paperDocumentColumns as $document => $label)
                        <th scope="col" data-transmittal-document-column="{{ $document }}" @if(!in_array($document, $paperVisibleDocuments, true)) hidden @endif>{{ $label }}</th>
                    @endforeach
                </tr></thead>
            @foreach($paperVehicles as $vehicle)
                @php
                    $checklistVehicle = $isPreview && isset($vehicle['preview_documents'])
                        ? array_replace($vehicle, ['transmitted_documents' => $vehicle['preview_documents']]) : $vehicle;
                    $items = \App\Models\CustomerTransmittal::formChecklist($checklistVehicle, $paperType);
                    $dealerItems = \App\Models\CustomerTransmittal::formChecklist($vehicle, \App\Models\CustomerTransmittal::TYPE_CASH);
                    $vehicleHasOriginalCr = filter_var($vehicle['original_cr_confirmed'] ?? $vehicle['has_original_cr'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $vehicleHasOutstanding = (float) ($vehicle['outstanding_balance'] ?? 0) > 0;
                @endphp
                <tbody class="transmittal-vehicle-group" data-transmittal-vehicle-id="{{ $vehicle['id'] ?? '' }}">
                    <tr>
                        <td data-transmittal-row-number>{{ $loop->iteration }}</td>
                        <td><strong>{{ $vehicle['customer'] ?? '-' }}</strong></td>
                        <td><strong>{{ $vehicle['brand'] ?? '' }} {{ $vehicle['model'] ?? '-' }}</strong><br>CS: {{ $vehicle['cs_no'] ?? '-' }}</td>
                        <td>{{ $vehicle['plate_assignment'] ?? '-' }}<br>MV: {{ $vehicle['mv_file_no'] ?? '-' }}</td>
                        @foreach(['received_or' => 'or', 'received_cr_photocopy' => 'cr_copy', 'received_cr' => 'original_cr', 'received_plate' => 'physical_plate'] as $item => $document)
                            <td class="availability"
                                data-transmittal-document-column="{{ $document }}"
                                @if(!in_array($document, $paperVisibleDocuments, true)) hidden @endif
                                @if($isPreview)
                                    data-preview-doc="{{ $item }}"
                                    @if($item === 'received_cr')
                                        data-preview-original-cr-confirmed="{{ $vehicleHasOriginalCr ? 'true' : 'false' }}"
                                        data-preview-has-outstanding="{{ $vehicleHasOutstanding ? 'true' : 'false' }}"
                                    @else
                                        data-preview-dealer-value="{{ $dealerItems[$item] ? 'Yes' : 'No' }}"
                                    @endif
                                @endif
                            >{{ $isTransferReturnPaper && $item === 'received_cr' && !empty($vehicle['original_cr_for_cnc'])
                                ? 'Yes (for CNC)' : ($items[$item] ? 'Yes' : 'No') }}</td>
                        @endforeach
                    </tr>
                </tbody>
            @endforeach
        </table>
    </div>
    <div class="transmittal-signatures">
        <div>
            <p>Prepared By:</p>
            @if($isPreview)
                <div class="transmittal-signature-line">
                    <input type="text" class="rfp-preview-signature-input transmittal-signature-input" data-transmittal-preview-prepared value="{{ $paperPreparedBy }}" maxlength="255" aria-label="Prepared By">
                </div>
            @else
                <div class="transmittal-signature-line" data-transmittal-preview-prepared>{{ $paperPreparedBy }}</div>
            @endif
            <p><small>Signature over printed name · LTO Staff</small></p>
        </div>
        <div>
            <p>Received By:</p>
            @if($isPreview)
                <div class="transmittal-signature-line">
                    <input type="text" class="rfp-preview-signature-input transmittal-signature-input" data-transmittal-preview-received value="{{ $paperReceivedBy }}" maxlength="255" aria-label="Received By">
                </div>
            @else
                <div class="transmittal-signature-line" data-transmittal-preview-received>{{ $paperReceivedBy }}</div>
            @endif
            <p><small>Signature over printed name / Date received</small></p>
        </div>
    </div>
    <footer class="transmittal-footer">
        <div>
            @if($isPreview)
                Preview only · Reference number assigned when you generate · GATEWAY New Vehicle Registration System
                @if($isDocumentPaper && $paperDestination === 'Dealer' && ($stepNumber ?? 1) > 1)
                    · Includes documents already transmitted to Dealer
                @endif
            @elseif($isDocumentPaper)
                {{ $paperReference }} · GATEWAY New Vehicle Registration System · Documents marked Yes are included in this form.
            @elseif($isFinancingPaper)
                {{ $paperReference }} · GATEWAY New Vehicle Registration System · Original CR Copy only for CNC transmittal.
            @else
                {{ $paperReference }} · GATEWAY New Vehicle Registration System · Physical Plate indicates inclusion in this form.
            @endif
        </div>
        <div class="rfp-document-system-notice"></div>
    </footer>
</article>
