@php
    $cncWorkflow = app(\App\Services\CustomerTransmittalWorkflow::class);
    $cncReceiptForm = $record->cncSignedTransmittal()
        ?? ($linkedTransmittals ?? collect())->first(fn ($form) => $form->isCncDestination())
        ?? $record->originalCrTransmittal
        ?? $record->customerTransmittal;
    if ($cncReceiptForm && !$cncReceiptForm->isCncDestination()) {
        $cncReceiptForm = null;
    }
    $cncHasReceipt = $cncReceiptForm?->hasBankReceipt() ?? false;
    $cncIsSignedByLto = $cncReceiptForm?->isTransmitted() ?? false;
    $cncCompleted = $record->hasBankTransmittalCompleted() || $cncHasReceipt;
    $cncCanUpload = $cncReceiptForm && $cncWorkflow->canUploadBankReceipt(auth()->user(), $cncReceiptForm);
    $cncCanUndo = $cncReceiptForm && $cncWorkflow->canUndoBankReceipt(auth()->user(), $cncReceiptForm);
    $cncPrintableTransmittals = collect($transmittalSection['printableTransmittals'] ?? [])
        ->filter(fn ($entry) => ($entry['form'] ?? null)?->isTransmitted() && filled($entry['form']->path))
        ->values()
        ->all();
    $cncPreviewUrl = ($cncReceiptForm && $cncHasReceipt) ? route('customer-transmittals.bank-receipt.preview', $cncReceiptForm) : null;
    $cncDownloadUrl = ($cncReceiptForm && $cncHasReceipt) ? route('customer-transmittals.bank-receipt.preview', [$cncReceiptForm, 'download' => 1]) : null;
    $cncFilename = ($cncReceiptForm && $cncHasReceipt) ? ($cncReceiptForm->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf') : null;
    $cncMime = ($cncReceiptForm && $cncHasReceipt) ? ($cncReceiptForm->bank_receipt_mime_type ?: 'application/pdf') : null;
    $cncAudit = ($cncReceiptForm && $cncHasReceipt)
        ? 'Uploaded by '.($cncReceiptForm->bankReceiptUploadedBy?->name ?: 'CNC team')
            .($cncReceiptForm->bank_receipt_uploaded_at ? ' on '.$cncReceiptForm->bank_receipt_uploaded_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '')
        : null;
    $cncUndoFormId = ($cncReceiptForm && $cncHasReceipt && $cncCanUndo) ? 'cnc-bank-receipt-undo-form-'.$cncReceiptForm->id : null;
@endphp
@pushOnce('styles', 'dealer-receipt-documents-styles')
    <link rel="stylesheet" href="{{ asset('css/dealer-receipt-documents.css') }}?v={{ filemtime(public_path('css/dealer-receipt-documents.css')) }}">
@endPushOnce
<section class="table-card dealer-receipt-documents no-print" id="cnc-bank-transmittal-documents" aria-labelledby="cnc-bank-transmittal-title">
    <div class="dealer-receipt-documents-heading" data-dealer-receipt-heading>
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <h3 class="vehicle-section-title" id="cnc-bank-transmittal-title" style="margin:0;">Transmittal to Bank/Company</h3>
            @if(!empty($cncPrintableTransmittals) || ($cncReceiptForm && $cncHasReceipt))
                <div class="dealer-receipt-print-btn-wrap" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    @foreach($cncPrintableTransmittals as $printableEntry)
                        <button type="button"
                                class="btn btn-primary btn-sm"
                                data-transmittal-document-open="{{ $printableEntry['modalId'] }}"
                                aria-haspopup="dialog"
                                aria-controls="{{ $printableEntry['modalId'] }}"
                                aria-expanded="{{ !empty($printableEntry['isPrintOpen']) ? 'true' : 'false' }}">
                            {{ $printableEntry['buttonLabel'] }}
                        </button>
                    @endforeach
                    @if($cncReceiptForm && $cncHasReceipt)
                        <a href="{{ $cncPreviewUrl }}"
                           class="btn btn-primary btn-sm rfp-doc-preview-trigger"
                           data-preview-url="{{ $cncPreviewUrl }}"
                           data-download-url="{{ $cncDownloadUrl }}"
                           data-doc-title="Transmittal to Bank/Company"
                           data-filename="{{ $cncFilename }}"
                           data-mime="{{ $cncMime }}"
                           data-doc-vehicle="CS #{{ $record->cs_no }}"
                           data-audit="{{ $cncAudit }}"
                           @if($cncUndoFormId) data-undo-form="{{ $cncUndoFormId }}" @endif
                           data-loading-skip
                           aria-haspopup="dialog"
                           aria-controls="rfp-document-viewer-modal">
                            Transmittal to Bank/Company
                        </a>
                    @endif
                </div>
            @endif
        </div>
        @if($cncCompleted)
            <div class="dealer-saved-badge-wrap">
                <span class="badge badge-completed">TRANSMITTAL COMPLETE · COMPLETED</span>
            </div>
        @endif
    </div>
    @if($cncUndoFormId)
        <form id="{{ $cncUndoFormId }}" method="POST" action="{{ route('customer-transmittals.bank-receipt.undo', $cncReceiptForm) }}"
              data-confirm="Undo this Transmittal to Bank/Company upload? The receipt will be removed and Transmittal completion will be reverted."
              data-confirm-title="Undo Transmittal to Bank/Company?"
              data-confirm-accept="Undo upload"
              data-confirm-tone="warning"
              hidden style="display:none;">
            @csrf
            <input type="hidden" name="return_record_id" value="{{ $record->id }}">
            @if(!empty($navFrom))
                <input type="hidden" name="from" value="{{ $navFrom }}">
            @endif
        </form>
    @endif

    @if(($embedRegistrationInDealerCard ?? false) && !empty($rfpSections[0]))
        <div style="margin-bottom: 16px;">
            @include('rfp._registration-documents', [
                ...$rfpSections[0],
                'embedded' => true,
                'hideRegistrationIdentityToggles' => true,
                'forceMinimizedIdentity' => true,
                'hideCncInlinePanels' => true,
            ])
        </div>
    @else
        @php
            $cncFallbackRfp = $record->paymentRequests()
                ->where('request_type', \App\Services\LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->with(['items' => fn ($q) => $q->where('lto_record_id', $record->id)->with(['registrationDocuments.uploadedBy', 'registrationVerifiedBy'])])
                ->latest('payment_requests.id')
                ->first();
            $cncFallbackItem = $cncFallbackRfp?->items->first();
            $cncImportedDocs = $record->relationLoaded('importedRegistrationDocuments')
                ? $record->importedRegistrationDocuments
                : $record->importedRegistrationDocuments()->with('uploadedBy')->get();
            $cncRfpDocs = $cncFallbackItem?->registrationDocuments ?? collect();
            $cncUseImported = $record->wasImportedClosed() && $cncImportedDocs->isNotEmpty();
            $cncDocTypes = [
                'official_receipt' => 'Official receipt (OR)',
                'certificate_of_registration' => 'Certificate of registration (CR)',
            ];
            $cncHasOriginalCr = (bool) $record->has_original_cr;
            $cncDisplayCsNo = filled($record->cs_no) ? mb_strtoupper((string) $record->cs_no, 'UTF-8') : 'not provided';
        @endphp
        <div style="margin-bottom: 16px;">
            <section class="rfp-section rfp-registration" aria-labelledby="cnc-registration-documents-heading">
                <div class="rfp-section-body rfp-registration-heading">
                    <div>
                        <h2 class="rfp-section-title" id="cnc-registration-documents-heading">Vehicle registration documents</h2>
                    </div>
                </div>
                <div class="rfp-registration-vehicles">
                    <article class="rfp-registration-vehicle is-minimized" aria-labelledby="cnc-vehicle-registration-heading-{{ $record->id }}">
                        <div class="rfp-registration-vehicle-heading">
                            <div>
                                <h3 id="cnc-vehicle-registration-heading-{{ $record->id }}">Vehicle 1 <span>&middot; CS {{ $cncDisplayCsNo }}</span></h3>
                            </div>
                        </div>
                        <div class="rfp-registration-files">
                            @foreach($cncDocTypes as $docType => $docLabel)
                                @php
                                    $doc = $cncUseImported
                                        ? ($cncImportedDocs->firstWhere('document_type', $docType) ?? $cncRfpDocs->firstWhere('document_type', $docType))
                                        : ($cncRfpDocs->firstWhere('document_type', $docType) ?? $cncImportedDocs->firstWhere('document_type', $docType));
                                    $isImportedDoc = $doc instanceof \App\Models\ImportedRegistrationDocument;
                                    $canPreview = $doc !== null && ($isImportedDoc || ($cncFallbackRfp && $cncFallbackItem));
                                    $previewUrl = $canPreview
                                        ? ($isImportedDoc
                                            ? route('lto.imported-registration.preview', [$record, $doc])
                                            : route('rfp.registration.preview', [$cncFallbackRfp, $cncFallbackItem, $doc]))
                                        : null;
                                    $downloadUrl = $canPreview
                                        ? ($isImportedDoc
                                            ? route('lto.imported-registration.download', [$record, $doc])
                                            : route('rfp.registration.download', [$cncFallbackRfp, $cncFallbackItem, $doc]))
                                        : null;
                                @endphp
                                <div class="rfp-registration-file {{ $doc ? 'has-document' : '' }}">
                                    <div class="rfp-registration-file-heading">
                                        <strong>{{ $docLabel }}</strong>
                                        <span>{{ $doc ? 'Uploaded' : 'Required' }}</span>
                                    </div>
                                    @if($doc && $canPreview)
                                        @php
                                            $docUploadedAt = $doc->updated_at ?? $doc->created_at;
                                        @endphp
                                        <div class="rfp-registration-file-row" data-registration-saved-file>
                                            <a class="rfp-registration-download lto-doc-preview-trigger" data-loading-skip
                                               href="{{ $previewUrl }}"
                                               data-preview-url="{{ $previewUrl }}"
                                               data-download-url="{{ $downloadUrl }}"
                                               data-doc-title="{{ $docLabel }}"
                                               data-doc-vehicle="Vehicle 1 &bull; CS {{ $cncDisplayCsNo }}"
                                               data-filename="{{ $doc->original_name }}"
                                               data-mime="{{ $doc->mime_type }}"
                                               data-audit="Uploaded by {{ $doc->uploadedBy?->name ?: 'LTO team' }}{{ $docUploadedAt ? ' on '.$docUploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '' }}"
                                               aria-haspopup="dialog"
                                               aria-controls="lto-document-viewer-modal"
                                               title="Click to view {{ $doc->original_name }} in modal">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <x-attachment-icon :filename="$doc->original_name" :mime="$doc->mime_type" />
                                                <span class="rfp-doc-filename-text">{{ $doc->original_name }}</span>
                                            </a>
                                            <a href="{{ $downloadUrl }}" data-loading-skip
                                               class="rfp-direct-download-icon"
                                               title="Download {{ $doc->original_name }} directly"
                                               aria-label="Download {{ $doc->original_name }} directly">
                                                <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                            </a>
                                        </div>
                                        @if($docUploadedAt)
                                            <p class="rfp-hint">{{ $docUploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                        @endif
                                    @else
                                        <p class="rfp-hint">No document uploaded for this vehicle.</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                        <div class="rfp-registration-confirmations">
                            <div class="rfp-physical-plate-container" data-original-cr-panel data-loading-exempt>
                                <div class="rfp-physical-plate-question-row" role="group" aria-labelledby="cnc-original-cr-label-{{ $record->id }}">
                                    <div class="rfp-physical-plate-info">
                                        <span class="rfp-field-label" id="cnc-original-cr-label-{{ $record->id }}">Original CR Available?</span>
                                    </div>
                                    <div class="physical-plate-actions">
                                        <button type="button" class="btn btn-primary btn-sm {{ $cncHasOriginalCr ? 'is-confirmed-yes' : '' }}" disabled>{{ $cncHasOriginalCr ? 'Yes' : 'Pending' }}</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </article>
                </div>
            </section>
        </div>
    @endif

    <div class="dealer-step-card dealer-step-3-card {{ !$cncIsSignedByLto && !$cncCompleted ? 'is-locked is-undone-locked' : '' }}" @if($cncReceiptForm && $cncHasReceipt) hidden style="display:none;" @endif>
        <div class="dealer-step-header">
            <div class="dealer-step-badge-title">
                <div>
                    <h4 class="dealer-step-title">Transmittal to Bank/Company</h4>
                </div>
            </div>
            <div class="dealer-step-status-indicator">
                @if($cncCompleted)
                    <span class="dealer-status-pill is-complete">✓ Complete</span>
                @elseif(!$cncIsSignedByLto)
                    <span class="dealer-status-pill is-pending">Locked · Awaiting Transmittal</span>
                @else
                    <span class="dealer-status-pill is-pending">Incomplete</span>
                @endif
            </div>
        </div>

        <div class="dealer-receipt-document-grid">
            <div class="dealer-receipt-document {{ ($cncReceiptForm && $cncHasReceipt) ? 'rfp-registration-file has-document' : '' }}">
                @if($cncReceiptForm && $cncHasReceipt)
                    <div class="rfp-registration-file-heading">
                        <strong>Transmittal to Bank/Company</strong>
                        <span>Uploaded</span>
                    </div>
                    @php
                        $cncPreviewUrl = route('customer-transmittals.bank-receipt.preview', $cncReceiptForm);
                        $cncDownloadUrl = route('customer-transmittals.bank-receipt.preview', [$cncReceiptForm, 'download' => 1]);
                        $cncFilename = $cncReceiptForm->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf';
                        $cncMime = $cncReceiptForm->bank_receipt_mime_type ?: 'application/pdf';
                        $cncAudit = 'Uploaded by '.($cncReceiptForm->bankReceiptUploadedBy?->name ?: 'CNC team')
                            .($cncReceiptForm->bank_receipt_uploaded_at ? ' on '.$cncReceiptForm->bank_receipt_uploaded_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '');
                    @endphp
                    <div class="rfp-registration-file-row">
                        <a href="{{ $cncPreviewUrl }}"
                           class="rfp-registration-download rfp-doc-preview-trigger"
                           data-preview-url="{{ $cncPreviewUrl }}"
                           data-download-url="{{ $cncDownloadUrl }}"
                           data-doc-title="Transmittal to Bank/Company"
                           data-filename="{{ $cncFilename }}"
                           data-mime="{{ $cncMime }}"
                           data-doc-vehicle="CS #{{ $record->cs_no }}"
                           data-audit="{{ $cncAudit }}"
                           data-loading-skip
                           aria-haspopup="dialog"
                           aria-controls="rfp-document-viewer-modal"
                           title="Click to view {{ $cncFilename }} in modal">
                            <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <x-attachment-icon :filename="$cncFilename" :mime="$cncMime" />
                            <span class="rfp-doc-filename-text">{{ $cncFilename }}</span>
                        </a>
                        <a href="{{ $cncDownloadUrl }}" data-loading-skip
                           class="rfp-direct-download-icon"
                           title="Download {{ $cncFilename }} directly"
                           aria-label="Download {{ $cncFilename }} directly">
                            <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                        </a>
                        @if($cncCanUndo)
                            <form method="POST" action="{{ route('customer-transmittals.bank-receipt.undo', $cncReceiptForm) }}"
                                  data-confirm="Undo this Transmittal to Bank/Company upload? The receipt will be removed and Transmittal completion will be reverted."
                                  data-confirm-title="Undo Transmittal to Bank/Company?"
                                  data-confirm-accept="Undo upload"
                                  data-confirm-tone="warning"
                                  style="margin:0;flex-shrink:0;">
                                @csrf
                                <input type="hidden" name="return_record_id" value="{{ $record->id }}">
                                @if(!empty($navFrom))
                                    <input type="hidden" name="from" value="{{ $navFrom }}">
                                @endif
                                <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                            </form>
                        @endif
                    </div>
                    @if($cncReceiptForm->bank_receipt_uploaded_at)
                        <p class="rfp-hint">{{ $cncReceiptForm->bank_receipt_uploaded_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                    @endif
                @else
                <div class="dealer-doc-header">
                    <h4>Transmittal to Bank/Company</h4>
                    <span class="dealer-receipt-required-badge">
                        {{ $cncIsSignedByLto ? 'Required' : 'Locked' }}
                    </span>
                </div>

                @if($cncReceiptForm && $cncCanUpload)
                    <p class="dealer-receipt-document-empty">No document uploaded.</p>
                    <form action="{{ route('customer-transmittals.bank-receipt.upload', $cncReceiptForm) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" data-bank-receipt-upload-form>
                        @csrf
                        <input type="hidden" name="bank_receipt_form" value="{{ $cncReceiptForm->id }}">
                        <input type="hidden" name="return_record_id" value="{{ $record->id }}">
                        @if(!empty($navFrom))
                            <input type="hidden" name="from" value="{{ $navFrom }}">
                        @endif
                        <fieldset class="dealer-receipt-upload-fields">
                            <legend class="dealer-receipt-sr-only">Upload Transmittal to Bank/Company</legend>
                            <label for="cnc-bank-receipt-file-{{ $cncReceiptForm->id }}" class="dealer-receipt-drop-zone">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                                <strong>Drag and drop a document</strong>
                                <span>or choose a file to upload</span>
                                <span class="dealer-receipt-drop-meta">PDF, JPG or PNG · Up to 10 MB</span>
                                <input type="file" name="bank_receipt" id="cnc-bank-receipt-file-{{ $cncReceiptForm->id }}" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required onchange="this.form.submit()">
                            </label>
                        </fieldset>
                        @if((int) old('bank_receipt_form', $cncReceiptForm->id) === (int) $cncReceiptForm->id)
                            @error('bank_receipt')
                                <p class="dealer-receipt-drop-error" role="alert">{{ $message }}</p>
                            @enderror
                        @endif
                        <div class="dealer-receipt-upload-actions" style="margin-top:10px;">
                            <button type="submit" class="btn btn-primary btn-sm">Upload document</button>
                        </div>
                    </form>
                @elseif(!$cncIsSignedByLto)
                    <p class="dealer-receipt-document-empty">Awaiting signed LTO transmittal.</p>
                @else
                    <p class="dealer-receipt-document-empty">No document uploaded.</p>
                    @if($record->has_original_cr)
                        @include('components.bank-transmittal-confirmation', ['record' => $record, 'term' => 'Transmittal to Bank/Company'])
                    @endif
                @endif
                @endif
            </div>
        </div>
    </div>
</section>
