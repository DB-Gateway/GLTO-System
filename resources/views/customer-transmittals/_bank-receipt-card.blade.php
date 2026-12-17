@php
    $hasReceipt = $receiptForm->hasBankReceipt();
    $isSignedByLto = $receiptForm->isTransmitted();
    $nested = $nested ?? false;
    $isCurrentForm = $isCurrentForm ?? true;
    $canUploadReceipt = $canUploadReceipt ?? false;
    $canUndoReceipt = $canUndoReceipt ?? false;
    $fileInputId = $isCurrentForm ? 'bankTransmittalReceiptFile' : 'bankTransmittalReceiptFile-'.$receiptForm->id;
    $statusBadge = match (true) {
        $hasReceipt => 'Uploaded',
        $isSignedByLto => 'Required',
        default => 'Locked',
    };
@endphp
<div @class(['rfp-registration-file', 'has-document' => $hasReceipt])
     @if($isCurrentForm) id="bankTransmittalReceipt" @endif
     data-bank-transmittal-receipt-card
     @if($nested) style="margin-top:14px;padding-top:14px;border-top:1px solid #e2e8f0;" @endif>
    <div class="rfp-registration-file-heading">
        <strong>Transmittal Receipt</strong>
        <span>{{ $statusBadge }}</span>
    </div>

    @if($hasReceipt)
        <div class="rfp-registration-file-row">
            <a class="rfp-registration-download rfp-doc-preview-trigger"
               href="{{ route('customer-transmittals.bank-receipt.preview', $receiptForm) }}"
               data-preview-url="{{ route('customer-transmittals.bank-receipt.preview', $receiptForm) }}"
               data-download-url="{{ route('customer-transmittals.bank-receipt.preview', [$receiptForm, 'download' => 1]) }}"
               data-doc-title="Transmittal Receipt"
               data-filename="{{ $receiptForm->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf' }}"
               data-doc-vehicle="{{ $receiptForm->reference() }}"
               data-audit="Uploaded by {{ $receiptForm->bankReceiptUploadedBy?->name ?: 'CNC team' }}"
               aria-haspopup="dialog"
               aria-controls="rfp-document-viewer-modal"
               data-loading-skip
               title="Open {{ $receiptForm->bank_receipt_original_name ?: 'Transmittal Receipt' }}">
                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                <x-attachment-icon :filename="$receiptForm->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf'" :mime="$receiptForm->bank_receipt_mime_type ?: 'application/pdf'" />
                <span class="rfp-doc-filename-text">{{ $receiptForm->bank_receipt_original_name ?: 'Transmittal Receipt' }}</span>
            </a>
            @if($canUndoReceipt)
                <form method="POST" action="{{ route('customer-transmittals.bank-receipt.undo', $receiptForm) }}"
                      data-snap-on-submit="{{ $isCurrentForm ? '#bankTransmittalReceipt' : '[data-bank-transmittal-receipt-card]' }}"
                      data-confirm="Undo this Transmittal Receipt upload? The receipt will be removed and Transmittal completion will be reverted."
                      data-confirm-title="Undo Transmittal Receipt?"
                      data-confirm-accept="Undo upload"
                      data-confirm-tone="warning">
                    @csrf
                    @if(!empty($returnRecordId))
                        <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                    @endif
                    @if(!empty($returnFrom))
                        <input type="hidden" name="from" value="{{ $returnFrom }}">
                    @endif
                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                </form>
            @elseif(auth()->user()->can('administer-processing-records'))
                <form method="POST" action="{{ route('customer-transmittals.admin.undo-bank-receipt', $receiptForm) }}"
                      data-confirm="Undo this Transmittal Receipt upload on {{ $receiptForm->reference() }}?"
                      data-confirm-title="Undo Transmittal Receipt?"
                      data-confirm-accept="Undo upload"
                      data-confirm-tone="warning"
                      data-confirm-password
                      style="margin:0;flex-shrink:0;">
                    @csrf
                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                </form>
            @endif
        </div>
        @if((int) old('bank_receipt_form', $receiptForm->id) === (int) $receiptForm->id)
            @error('bank_receipt')
                <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
            @enderror
        @endif
        @if($receiptForm->bank_receipt_uploaded_at)
            <p class="rfp-hint">{{ $receiptForm->bank_receipt_uploaded_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
        @endif
    @elseif(!$isSignedByLto)
        <p class="rfp-hint">Awaiting signed LTO transmittal.</p>
    @elseif($canUploadReceipt)
        <form action="{{ route('customer-transmittals.bank-receipt.upload', $receiptForm) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" data-bank-receipt-upload-form @if($isCurrentForm) id="bankTransmittalReceiptForm" @endif>
            @csrf
            <input type="hidden" name="bank_receipt_form" value="{{ $receiptForm->id }}">
            @if(!empty($returnRecordId))
                <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
            @endif
            @if(!empty($returnFrom))
                <input type="hidden" name="from" value="{{ $returnFrom }}">
            @endif
            <div>
                <p class="rfp-registration-drop-hint">PDF, JPG or PNG · max 10 MB</p>
                <input type="file" name="bank_receipt" id="{{ $fileInputId }}" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required>
                <p class="rfp-registration-drop-hint" data-transmittal-upload-status role="status" aria-live="polite"></p>
                @if((int) old('bank_receipt_form', $receiptForm->id) === (int) $receiptForm->id)
                    @error('bank_receipt')
                        <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                    @enderror
                @endif
            </div>
            <div class="rfp-actions">
                <button type="submit" class="btn btn-primary {{ $nested ? 'btn-sm' : '' }}">Upload Transmittal Receipt</button>
            </div>
        </form>
    @else
        <p class="rfp-hint">Awaiting CNC to upload the Transmittal Receipt.</p>
    @endif
</div>
@pushOnce('scripts', 'customer-transmittal-upload-js')
    <script src="{{ asset('js/customer-transmittal-upload.js') }}?v={{ filemtime(public_path('js/customer-transmittal-upload.js')) }}" defer></script>
@endPushOnce
