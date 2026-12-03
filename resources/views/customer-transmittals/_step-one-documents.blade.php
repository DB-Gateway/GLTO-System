@php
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
    $initialDestination = $currentStepDestination === 'cnc' ? 'CNC' : 'Dealer';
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
@endphp
<fieldset data-transmittal-step-one-documents
          data-allows-original-cr="{{ $canIncludeOriginalCr ? 'true' : 'false' }}"
          data-allows-original-cr-for-dealer="{{ $canIncludeOriginalCrForDealer ? 'true' : 'false' }}"
          data-allows-physical-plate="{{ $canIncludePhysicalPlate ? 'true' : 'false' }}"
          data-allows-all-documents="{{ $canIncludeAllDocuments ? 'true' : 'false' }}"
          data-allows-cnc-priority="{{ $canPrioritizeCnc ? 'true' : 'false' }}"
          data-has-outstanding="{{ $hasOutstandingBalance ? 'true' : 'false' }}"
          data-all-with-balance="{{ $allWithBalance ? 'true' : 'false' }}"
          aria-describedby="{{ $documentFieldPrefix }}-transmittal-document-hint">
    <legend class="rfp-field-label">Documents to Transmit ({{ $initialDestination }})</legend>
    <p class="rfp-hint" id="{{ $documentFieldPrefix }}-transmittal-document-hint">
        @if($allZeroBalance)
            No outstanding balance: all documents (OR, CR Copy, Original CR, and Physical Plate) go to Dealer.
        @elseif($isMixedBalance)
            Mixed Cash and Financing selection: OR, CR Copy, and Physical Plate can be transmitted together to Dealer. Financing Original CR is transmitted independently to CNC.
        @else
            Outstanding balance detected: Dealer receives OR, CR Copy, and Physical Plate. CNC (Original CR) is transmitted independently.
        @endif
    </p>
    <div style="margin-bottom:10px;">
        <label class="rfp-field-label" for="{{ $documentFieldPrefix }}-step-destination">Destination</label>
        <select id="{{ $documentFieldPrefix }}-step-destination" name="step_destination" class="form-control" data-transmittal-step-destination>
            <option value="dealer" @selected($currentStepDestination === 'dealer')>Dealer (OR + CR Copy{{ $canIncludePhysicalPlate ? ' + Physical Plate' : '' }}{{ $canIncludeOriginalCrForDealer ? ' + Original CR' : '' }})</option>
            @if($canPrioritizeCnc)
                <option value="cnc" @selected($currentStepDestination === 'cnc')>CNC (Original CR · Independent)</option>
            @endif
        </select>
    </div>
    <div data-transmittal-dealer-doc-options @if($currentStepDestination === 'cnc') hidden @endif>
        <input type="hidden" name="include_original_cr" value="0">
        <label class="rfp-field-label">
            <input type="checkbox" name="include_original_cr" value="1" data-transmittal-include-original-cr
                   @checked($includesOriginalCr)
                   @disabled(!$canIncludeOriginalCrForDealer)>
            Include Original CR (Dealer · zero balance only)
        </label>
        <input type="hidden" name="include_physical_plate" value="0">
        <label class="rfp-field-label">
            <input type="checkbox" name="include_physical_plate" value="1" data-transmittal-include-physical-plate
                   @checked($includesPhysicalPlate)
                   @disabled(!$canIncludePhysicalPlate)>
            Include Physical Plate
        </label>
    </div>
    <p class="rfp-hint" data-transmittal-document-routing aria-live="polite">{{ $stepSummary }}</p>
</fieldset>
