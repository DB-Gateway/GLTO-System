<div class="transfer-supporting-documents">
    <h3>Supporting Documents ({{ $transfer->documents->count() }})</h3>
    @if($transfer->documents->isNotEmpty())
        <div class="transfer-document-grid">
            @foreach($transfer->documents as $document)
                @php
                    $previewSupported = in_array(strtolower($document->mime_type), ['application/pdf', 'image/jpeg', 'image/png'], true);
                    $imageDocument = in_array(strtolower($document->mime_type), ['image/jpeg', 'image/png'], true);
                    $downloadUrl = route('transfers.documents.download', [$transfer, $document]);
                @endphp
                <article class="transfer-document-card">
                    <div class="transfer-document-info">
                        <a href="{{ route('transfers.documents.preview', [$transfer, $document]) }}" class="transfer-document-name attachment-filename transfer-doc-preview-trigger"
                           data-preview-url="{{ route('transfers.documents.preview', [$transfer, $document]) }}"
                           data-download-url="{{ $downloadUrl }}" data-preview-supported="{{ $previewSupported ? 'true' : 'false' }}"
                           data-doc-title="Supporting document" data-filename="{{ $document->original_name }}"
                           data-doc-vehicle="{{ $transfer->vehicle?->cs_no ?: 'Transfer #'.$transfer->id }}"
                           aria-label="View {{ $document->original_name }}" data-loading-skip>
                            @if($imageDocument)
                                <img src="{{ route('transfers.documents.preview', [$transfer, $document]) }}" class="attachment-image-thumbnail" width="56" height="42" alt="" loading="lazy" decoding="async">
                            @endif
                            <span class="attachment-file-label"><x-attachment-icon :filename="$document->original_name" :mime="$document->mime_type" /><span>{{ $document->original_name }}</span></span>
                        </a>
                        <span>{{ number_format($document->size / 1024, 1) }} KB</span>
                        @can('administer-processing-records')
                            <form method="POST" action="{{ route('transfers.admin.undo-document', [$transfer, $document]) }}" style="margin:4px 0 0;"
                                data-confirm="Remove uploaded transfer document ({{ $document->original_name }})? The file will be archived and can be restored from Activity Logs."
                                data-confirm-title="Undo Uploaded Transfer Document?"
                                data-confirm-accept="Undo upload"
                                data-confirm-tone="warning"
                                data-confirm-password>
                                @csrf
                                <button type="submit" class="btn btn-secondary btn-sm">Undo Upload</button>
                            </form>
                        @endcan
                    </div>
                </article>
            @endforeach
        </div>
    @else
        <p class="transfer-documents-empty">No supporting documents attached.</p>
    @endif
</div>

