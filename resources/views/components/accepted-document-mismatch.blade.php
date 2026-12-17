@props(['field', 'acceptedFields' => [], 'mismatchDetails' => [], 'ignoreUrl' => null])
@if(in_array($field, $acceptedFields, true) && !empty($mismatchDetails))
    <button type="button" class="registration-accepted-hint" data-accepted-mismatch="{{ $field }}"
            data-mismatch-details="{{ json_encode($mismatchDetails, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) }}"
            @if($ignoreUrl) data-ignore-url="{{ $ignoreUrl }}" @endif
            aria-haspopup="dialog" aria-controls="accepted-document-mismatch-modal"
            aria-label="Show accepted mismatch details for {{ \App\Services\RegistrationDocumentVerification::FIELDS[$field] ?? $field }}"
            title="Show the difference between the saved value and uploaded document.">Mismatch accepted</button>
@endif
