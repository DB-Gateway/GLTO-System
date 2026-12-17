@php
    $step = $card ?? $stepEntries->first();
    $stepForm = $step['form'] ?? null;
    $stepUploaded = $stepForm?->isTransmitted() ?? false;
    $destination = $step['destination'] ?? 'Dealer';
    $cardKey = $step['cardKey'] ?? strtolower($destination);
    $stepHeading = $step['destinationLabel'] ?? $destination;
    $stepPrintableEntry = $stepForm
        ? ($printableTransmittals ?? collect())->first(fn ($entry) => $entry['form']->is($stepForm))
        : null;
    $stepHideUploadedCard = ($embedded ?? false) && !auth()->user()->can('administer-processing-records') && $stepUploaded && filled($stepForm?->path) && empty($step['canUploadBankReceipt']);
@endphp
<section @class(['transmittal-step-container', 'rfp-registration-file', 'has-document' => $stepUploaded])
         data-transmittal-document-step="{{ $cardKey }}"
         data-transmittal-destination="{{ $destination }}"
         aria-label="{{ $stepHeading === 'CNC' ? 'Transmittal to C&C' : 'Transmittal to '.$stepHeading }}"
         @if($stepHideUploadedCard) hidden style="display:none;" @endif>
    @if($stepPrintableEntry)
    <div style="display:flex;align-items:center;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
        <button type="button"
                class="btn btn-primary btn-sm"
                data-transmittal-document-open="{{ $stepPrintableEntry['modalId'] }}"
                aria-haspopup="dialog"
                aria-controls="{{ $stepPrintableEntry['modalId'] }}"
                aria-expanded="{{ !empty($stepPrintableEntry['isPrintOpen']) ? 'true' : 'false' }}">
            {{ $stepPrintableEntry['buttonLabel'] }}
        </button>
    </div>
    @endif
    <div class="transmittal-step-entries">
        @include('customer-transmittals._document-upload-form', ['step' => $step, 'nestedCard' => false, 'showDestination' => false])
    </div>
</section>
