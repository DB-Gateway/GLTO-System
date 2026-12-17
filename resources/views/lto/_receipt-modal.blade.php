@if(auth()->user()?->isDealerPortalViewer())
@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/vehicle-receipt.css') }}?v={{ filemtime(public_path('css/vehicle-receipt.css')) }}">
    @endpush
    <div class="gls-modal vehicle-receipt-modal no-print" id="vehicle-receipt-modal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="vehicle-receipt-title" aria-describedby="vehicle-receipt-status">
        <div class="modal-card vehicle-receipt-card">
            <div class="modal-header">
                <div>
                    <h3 class="modal-title" id="vehicle-receipt-title">Receipt preview</h3>
                    <p class="vehicle-receipt-subtitle" data-receipt-subtitle>Gateway New Vehicle Registration System</p>
                </div>
                <button type="button" class="modal-close" data-receipt-close aria-label="Close receipt preview">&times;</button>
            </div>
            <div class="modal-body vehicle-receipt-body">
                <div class="vehicle-receipt-loading" data-receipt-loading hidden role="status" aria-live="polite">
                    <div class="vehicle-receipt-loading-card">
                        <span class="vehicle-receipt-loading-spinner" aria-hidden="true"></span>
                        <span data-receipt-loading-text>Generating PDF receipt...</span>
                    </div>
                </div>
                <iframe data-receipt-frame name="vehicle-receipt-preview" title="Gateway registration receipt" tabindex="0"></iframe>
            </div>
            <div class="modal-footer vehicle-receipt-footer">
                <p id="vehicle-receipt-status" data-receipt-status role="status" aria-live="polite">Loading receipt...</p>
                <div class="vehicle-receipt-actions">
                    <button type="button" class="btn btn-secondary" data-receipt-close>Close</button>
                    <a class="btn btn-secondary" data-receipt-download data-loading-skip aria-disabled="true">Download PDF</a>
                    <button type="button" class="btn btn-primary" data-receipt-print disabled>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z"/></svg>
                        Print now
                    </button>
                </div>
            </div>
        </div>
    </div>
    @push('scripts')
        <script src="{{ asset('js/vehicle-receipt.js') }}?v={{ filemtime(public_path('js/vehicle-receipt.js')) }}" defer></script>
    @endpush
@endonce
@endif
