<div data-transfer-documents style="margin-bottom: 20px;">
    <label for="{{ $documentInputId }}" style="display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 6px;">
        SUPPORTING DOCUMENTS (OPTIONAL)
    </label>
    <input id="{{ $documentInputId }}" type="file" name="documents[]" multiple class="form-control"
           accept="{{ '.'.implode(',.', \App\Models\AreaTransferDocument::EXTENSIONS) }}"
           data-max-files="{{ \App\Models\AreaTransferDocument::MAX_FILES }}"
           data-existing-count="{{ $documentExistingCount ?? 0 }}"
           data-max-size="{{ \App\Models\AreaTransferDocument::MAX_SIZE_KB * 1024 }}"
           aria-describedby="{{ $documentInputId }}_help {{ $documentInputId }}_error" style="width: 100%;">
    <div id="{{ $documentInputId }}_help" style="font-size: 12px; color: #64748b; margin-top: 6px;">
        Select up to 10 documents. PDF, JPG, PNG, Word, or Excel; maximum 10 MB per file.
    </div>
    <div data-document-count role="status" style="font-size: 12px; color: #475569; margin-top: 6px;">0 of 10 documents selected</div>
    <ul data-document-list style="list-style: none; margin: 6px 0 0; padding: 0;"></ul>
    <div id="{{ $documentInputId }}_error" data-document-error role="alert" hidden style="font-size: 12px; color: #b91c1c; margin-top: 6px;"></div>
    @if($errors->has('documents') || $errors->has('documents.*'))
        <div style="font-size: 12px; color: #b91c1c; margin-top: 6px;">Please select your documents again before resubmitting.</div>
    @endif
</div>

@once
    @push('scripts')
        <script src="{{ asset('js/transfer-documents.js') }}?v={{ filemtime(public_path('js/transfer-documents.js')) }}" defer></script>
    @endpush
@endonce
