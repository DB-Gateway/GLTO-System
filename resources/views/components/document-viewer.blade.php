@props(['context'])
@php($modalId = $context.'-document-viewer-modal')

@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/document-viewer.css') }}?v={{ filemtime(public_path('css/document-viewer.css')) }}">
    @endpush
    @push('scripts')
        <script src="{{ asset('js/document-viewer.js') }}?v={{ filemtime(public_path('js/document-viewer.js')) }}" defer></script>
    @endpush
@endonce

@once('document-viewer-modal-'.$context)
<div class="gls-modal no-print document-viewer" id="{{ $modalId }}" data-document-viewer="{{ $context }}" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="{{ $context }}-doc-viewer-title">
    <div class="modal-card document-viewer-card">
        <div class="modal-header document-viewer-header">
            <div class="document-viewer-heading">
                <h3 class="modal-title" id="{{ $context }}-doc-viewer-title" data-viewer-title>Document preview</h3>
                <p data-viewer-subtitle></p>
            </div>
            <div class="document-viewer-actions">
                <a href="#" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm" data-viewer-new-tab>New tab</a>
                <a href="#" class="btn btn-secondary btn-sm" data-viewer-download download>Download</a>
                <button type="button" class="modal-close" data-viewer-close data-loading-exempt data-allow-repeat aria-label="Close document preview">&times;</button>
            </div>
        </div>
        <div class="modal-body document-viewer-body" data-viewer-body aria-busy="false">
            <div class="document-viewer-loading" data-viewer-loading role="status" hidden>
                <span class="document-viewer-spinner" aria-hidden="true"></span>
                <span>Loading document preview...</span>
            </div>
            <iframe id="{{ $context }}-doc-viewer-iframe" class="document-viewer-frame" data-viewer-frame title="Document preview" hidden></iframe>
            <div class="document-viewer-images" data-viewer-images hidden>
                <img id="{{ $context }}-doc-viewer-image" data-viewer-image alt="Attached document" title="Click to toggle full size zoom">
            </div>
            <div class="document-viewer-unsupported" data-viewer-unsupported role="status" hidden>
                <h4>Download this file to view it</h4>
                <p>Word and Excel attachments open in their desktop applications. Use Download above to view this file.</p>
            </div>
            <div class="document-viewer-error" data-viewer-error role="alert" hidden>
                <h4>Preview unavailable</h4>
                <p data-viewer-error-message></p>
                <button type="button" class="btn btn-secondary btn-sm" data-viewer-retry>Try again</button>
            </div>
        </div>
        <div class="modal-footer document-viewer-footer">
            <span data-viewer-audit></span>
            <div style="display:flex;align-items:center;gap:8px;">
                <button type="submit" class="btn btn-secondary btn-sm" data-viewer-undo hidden>Undo</button>
                <button type="button" class="btn btn-secondary btn-sm" data-viewer-close data-loading-exempt data-allow-repeat>Close</button>
            </div>
        </div>
    </div>
</div>
@endonce
