@if($record->wasImportedClosed())
    @php($importedDocuments = $record->importedRegistrationDocuments)
    @php($importedRegistrationHasModalErrors = $errors->any() && (string) old('return_to_edit') === '1')
    @if($importedRegistrationHasModalErrors)
        @section('registrationUploadErrorsHandled', '1')
        <script type="application/json" id="imported-registration-initial-errors">@json($errors->getMessages())</script>
    @endif
    @include('rfp._registration-validation-modal')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/imported-registration.css') }}?v={{ filemtime(public_path('css/imported-registration.css')) }}">
    @endpush
    @push('scripts')
        <script src="{{ asset('js/imported-registration.js') }}?v={{ filemtime(public_path('js/imported-registration.js')) }}" defer></script>
    @endpush
    <section id="imported-registration-documents" class="table-card imported-registration" aria-labelledby="importedRegistrationReplacementTitle">
        <div id="imported-edit-pending-uploads-bar" class="rfp-pending-bar gls-save-all-floating no-print" data-imported-edit-pending-bar role="region" aria-label="Selected registration documents">
            <div class="gls-save-all-floating-header">
                <div class="gls-save-all-floating-summary">
                    <span class="gls-save-all-floating-badge" aria-hidden="true">✓</span>
                    <strong class="gls-save-all-floating-title" data-imported-edit-pending-title>Documents selected for upload (<span data-imported-edit-pending-count>0</span>)</strong>
                </div>
                <button type="button" class="gls-save-all-floating-minimize" data-floating-save-all-minimize aria-expanded="true" aria-label="Minimize Save all panel" title="Minimize Save all panel">−</button>
            </div>
            <div class="gls-save-all-floating-actions">
                <button type="button" class="btn btn-primary btn-sm" style="font-weight:700;" data-imported-edit-save-all-btn disabled>
                    Save all (<span data-imported-edit-pending-count>0</span>)
                </button>
                <button type="button" class="btn btn-secondary btn-sm" style="background:#fff; color:#dc2626; border-color:#fca5a5;" data-imported-edit-clear-all-btn>
                    Clear all staged
                </button>
            </div>
        </div>
        <h3 id="importedRegistrationReplacementTitle" class="vehicle-section-title" style="margin: 0 0 6px;">Upload or replace imported registration documents</h3>
        <p class="imported-registration-hint" id="imported-registration-verification-help" hidden></p>
        <form method="POST" action="{{ route('lto.imported-registration.upload', $record) }}" enctype="multipart/form-data" data-imported-registration-form data-vehicle-label="Vehicle: {{ $record->cs_no }}">
            @csrf
            <input type="hidden" name="return_to_edit" value="1">
            <div class="imported-registration-grid">
                @foreach(\App\Models\ImportedRegistrationDocument::TYPES as $documentType => $documentLabel)
                    @php($document = $importedDocuments->firstWhere('document_type', $documentType))
                    <div class="imported-registration-drop-zone {{ $document ? 'has-document' : '' }}" data-imported-document-zone data-document-type="{{ $documentType }}" data-saved="{{ $document ? 'true' : 'false' }}">
                        <strong class="imported-registration-label">{{ $documentLabel }}</strong>
                        <div class="imported-registration-file-row">
                            <span class="imported-registration-filename">Current: <span data-current-filename>{{ $document?->original_name ?: 'No document uploaded' }}</span></span>
                            <button type="submit" form="undo-imported-document-{{ $documentType }}" class="btn btn-secondary btn-sm" data-undo-imported-document data-undo-url="{{ $document ? route('lto.imported-registration.undo', [$record, $document]) : '' }}" aria-label="Undo upload of {{ $documentLabel }}" @if(!$document) hidden @endif>Undo</button>
                        </div>
                        <label for="imported-registration-{{ $documentType }}" class="imported-registration-input-label">Choose {{ strtolower($documentLabel) }}</label>
                        <p id="imported-registration-help-{{ $documentType }}" class="imported-registration-hint" data-document-hint>{{ $document ? '' : 'PDF, JPG or PNG · max 10 MB' }}</p>
                        <input type="file" class="form-control" id="imported-registration-{{ $documentType }}" name="{{ $documentType }}" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" aria-describedby="imported-registration-help-{{ $documentType }} imported-registration-verification-help" @disabled($document) @if($errors->has($documentType)) aria-invalid="true" @endif>
                        
                        <div class="imported-registration-file-row imported-registration-selection" data-selected-document hidden>
                            <span class="imported-registration-filename">Ready to upload: <span data-selected-filename></span></span>
                            <button type="button" class="btn btn-secondary btn-sm" data-undo-selected-document aria-label="Undo selected {{ $documentLabel }}">Undo</button>
                        </div>
                    </div>
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary" data-registration-validation-details hidden>Review upload errors</button>
            <p class="imported-registration-hint" data-upload-status role="status" aria-live="polite" hidden></p>
            <button type="submit" class="btn btn-primary" data-save-imported-documents @if($record->importedRegistrationDocumentsComplete()) hidden @endif>Save registration documents</button>
        </form>
        @foreach(\App\Models\ImportedRegistrationDocument::TYPES as $documentType => $documentLabel)
            @php($document = $importedDocuments->firstWhere('document_type', $documentType))
            <form id="undo-imported-document-{{ $documentType }}" method="POST" action="{{ $document ? route('lto.imported-registration.undo', [$record, $document]) : '' }}" hidden>
                @csrf
                <input type="hidden" name="return_to_edit" value="1">
            </form>
        @endforeach
    </section>
@endif
