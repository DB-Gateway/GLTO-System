<dialog id="accepted-document-mismatch-modal" class="accepted-document-mismatch-modal"
        aria-labelledby="accepted-document-mismatch-title" aria-describedby="accepted-document-mismatch-description">
    <div class="accepted-document-mismatch-header">
        <div>
            <h2 id="accepted-document-mismatch-title" data-accepted-mismatch-title>Accepted mismatch</h2>
            <p id="accepted-document-mismatch-description">The saved system value was kept. Compare it with the value read from the uploaded document.</p>
        </div>
        <button type="button" class="accepted-document-mismatch-close" data-accepted-mismatch-close aria-label="Close mismatch details">&times;</button>
    </div>
    <div class="accepted-document-mismatch-body" data-accepted-mismatch-values></div>
    <p class="accepted-document-mismatch-error" data-accepted-mismatch-error role="alert" hidden style="margin:0 0 12px;color:#b91c1c;font-size:13px;"></p>
    <div class="accepted-document-mismatch-footer">
        <button type="button" class="btn btn-secondary" data-accepted-mismatch-ignore hidden>Ignore mismatch</button>
        <button type="button" class="btn btn-primary" data-accepted-mismatch-close>Close</button>
    </div>
</dialog>
@push('scripts')
    <script src="{{ asset('js/accepted-document-mismatch.js') }}?v={{ filemtime(public_path('js/accepted-document-mismatch.js')) }}" defer></script>
@endpush
