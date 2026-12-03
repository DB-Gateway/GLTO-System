@php
    $step = $card ?? $stepEntries->first();
    $stepUploaded = ($step['form'] ?? null)?->isTransmitted() ?? false;
    $destination = $step['destination'] ?? 'Dealer';
    $cardKey = $step['cardKey'] ?? strtolower($destination);
    $stepHeading = $destination;
@endphp
<section @class(['transmittal-step-container', 'rfp-registration-file', 'has-document' => $stepUploaded])
         data-transmittal-document-step="{{ $cardKey }}"
         data-transmittal-destination="{{ $destination }}"
         aria-label="{{ $stepHeading }} · {{ $step['title'] }}">
    <span class="transmittal-step-label">{{ $stepHeading }}</span>
    <div class="transmittal-step-entries">
        @include('customer-transmittals._document-upload-form', ['step' => $step, 'nestedCard' => false, 'showDestination' => false])
    </div>
</section>
