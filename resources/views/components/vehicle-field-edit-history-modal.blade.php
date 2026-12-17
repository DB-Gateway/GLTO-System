<dialog id="vehicle-field-edit-history-modal" class="accepted-document-mismatch-modal vehicle-edit-history-modal" aria-labelledby="vehicle-edit-history-title">
    <div class="accepted-document-mismatch-header">
        <div>
            <h2 id="vehicle-edit-history-title" data-edit-history-title>Edit history</h2>
            <p class="accepted-document-mismatch-description">Previous and updated values recorded for this field, newest first.</p>
        </div>
        <button type="button" class="accepted-document-mismatch-close" data-edit-history-close aria-label="Close edit history">&times;</button>
    </div>
    <div class="accepted-document-mismatch-body" data-edit-history-values></div>
    <div class="accepted-document-mismatch-footer">
        <button type="button" class="btn btn-primary" data-edit-history-close>Close</button>
    </div>
</dialog>

@push('scripts')
    <script src="{{ asset('js/vehicle-field-edit-history.js') }}?v={{ filemtime(public_path('js/vehicle-field-edit-history.js')) }}" defer></script>
@endpush
