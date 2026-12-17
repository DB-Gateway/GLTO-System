@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/registration-validation.css') }}?v={{ filemtime(public_path('css/registration-validation.css')) }}">
    @endpush
    @can('administer-processing-records')
        <meta name="gls-can-clear-cancelled-history" content="1">
    @endcan

    <dialog id="rfp-registration-validation-modal" class="rfp-validation-modal" aria-labelledby="rfp-validation-title" aria-describedby="rfp-validation-description">
        <div class="rfp-validation-header">
            <div>
                <h2 id="rfp-validation-title" data-validation-heading>Registration document validation</h2>
                <p id="rfp-validation-description" data-validation-description>The upload was not accepted. Review the issues, then cancel the selection or choose a different file.</p>
            </div>
            <button type="button" class="rfp-validation-close" data-registration-validation-close aria-label="Close validation details">&times;</button>
        </div>
        <div class="rfp-validation-body">
            <div class="rfp-validation-vehicle-picker" data-validation-vehicle-picker hidden>
                <label for="rfp-validation-vehicle">Vehicle</label>
                <select id="rfp-validation-vehicle" data-validation-vehicle></select>
            </div>
            <p class="rfp-validation-vehicle-label" data-validation-vehicle-label></p>
            <div class="rfp-registration-check" data-validation-checking hidden>
                <p class="rfp-hint" data-validation-check-status role="status" aria-live="polite"></p>
                <div class="gls-document-loading-track" data-validation-check-progress role="progressbar" aria-label="Checking registration documents">
                    <span class="gls-document-loading-fill" aria-hidden="true"></span>
                </div>
            </div>
            <div class="rfp-validation-tabs" role="tablist" aria-label="Document validation errors" data-validation-tabs></div>
            <section id="rfp-validation-document" class="rfp-validation-document" role="tabpanel" tabindex="0" data-validation-document>
                <h3 data-validation-document-title></h3>
                <p class="rfp-validation-filename" data-validation-filename></p>
                <ul class="rfp-validation-errors" data-validation-document-errors></ul>
                <div class="rfp-mismatch-fields" data-validation-mismatch-fields hidden></div>
                <p class="rfp-validation-empty" data-validation-empty hidden>No validation errors were reported for this document.</p>
            </section>
            <section class="rfp-validation-general" aria-labelledby="rfp-validation-general-title" data-validation-general hidden>
                <h3 id="rfp-validation-general-title">Other upload issues</h3>
                <ul class="rfp-validation-errors" data-validation-general-errors></ul>
            </section>
        </div>
        <div class="rfp-validation-inline-alert" data-validation-inline-alert role="alert" aria-live="assertive" hidden></div>
        <div class="rfp-validation-footer" data-validation-default-actions data-validation-mismatch-actions>
            <button type="button" class="btn btn-secondary" data-registration-validation-cancel data-validation-mismatch-cancel>Cancel upload</button>
            <button type="button" class="btn btn-secondary rfp-history-clear-btn" data-registration-history-clear hidden>Clear cancelled history</button>
            <div class="rfp-validation-actions-group" style="margin-left:auto;">
                <button type="button" class="btn btn-secondary" data-registration-history-close hidden>Close</button>
                <button type="button" class="btn btn-primary" data-validation-mismatch-confirm data-validation-continue>Accept and upload</button>
            </div>
        </div>
    </dialog>
    <script src="{{ asset('js/registration-validation.js') }}?v={{ filemtime(public_path('js/registration-validation.js')) }}" defer></script>
@endonce
