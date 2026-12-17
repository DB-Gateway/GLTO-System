@if($record->wasImportedClosed())
    @php
        $isCncImportedViewer = auth()->user()->isCNC();
        $importedDocuments = $record->importedRegistrationDocuments;
        $importedAt = $record->imported_closed_at;
        $registrationComplete = $isCncImportedViewer ? $record->registrationDocumentsComplete() : $record->registrationRequirementsComplete();
        $mayUploadImportedRegistration = auth()->user()->can('upload-registration-documents')
            && strtolower(trim((string) auth()->user()->status)) === 'active'
            && (auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor());
        $registrationFields = [
            'brand' => ['label' => 'Brand', 'value' => $record->brand],
            'customer' => ['label' => 'Customer', 'value' => $record->customer],
            'vehicle_branch' => ['label' => 'Vehicle / Branch', 'value' => trim(implode(' · ', array_filter([$record->model, $record->color, $record->branch]))), 'mismatch_field' => 'color'],
            'engine_no' => ['label' => 'Engine number', 'value' => $record->engine_no, 'number' => true],
            'chassis_no' => ['label' => 'Chassis number', 'value' => $record->chassis_no, 'number' => true],
            'mv_file_no' => ['label' => 'MV / File number', 'value' => $record->mv_file_no, 'number' => true],
            'plate_assignment' => ['label' => 'Plate number', 'value' => $record->plate_assignment, 'number' => true],
            'address' => ['label' => 'Address', 'value' => $record->address],
        ];
        $registrationHasModalErrors = $mayUploadImportedRegistration
            && $errors->hasAny(['official_receipt', 'certificate_of_registration', 'registration', 'has_physical_plate']);
        $mayViewImportedCancelledHistory = \App\Http\Controllers\CancelledRegistrationUploadController::canView(auth()->user());
        $mayClearImportedCancelledHistory = auth()->user()->can('administer-processing-records');
        $importedCancelledUploadRecords = $mayViewImportedCancelledHistory
            ? \App\Http\Controllers\CancelledRegistrationUploadController::recordsForItems(
                auth()->user(),
                [$record->id],
                \App\Models\CancelledRegistrationUploadRecord::SUBJECT_LTO_RECORD
            )
            : collect();
        $hasImportedCancelledHistory = $importedCancelledUploadRecords->isNotEmpty();
    @endphp
    @if($registrationHasModalErrors)
        @section('registrationUploadErrorsHandled', '1')
    @endif

    @if($mayUploadImportedRegistration)
        <p id="rfp-upload-progress-status" class="rfp-hint" role="status" aria-live="polite" hidden style="padding:0 18px 16px;"></p>
        <dialog id="rfp-upload-progress-modal" class="rfp-upload-progress-modal" aria-labelledby="rfp-upload-progress-title" aria-describedby="rfp-upload-progress-message" aria-modal="true" tabindex="-1">
            <div class="closed-import-upload-card">
                <div class="closed-import-upload-header">
                    <h4>
                        <span class="closed-import-upload-spinner" aria-hidden="true"></span>
                        <span id="rfp-upload-progress-title" data-upload-dock-title-text>Uploading registration documents</span>
                    </h4>
                </div>
                <p id="rfp-upload-progress-message" class="closed-import-upload-desc" role="status" aria-live="polite"></p>
                <ol id="rfp-upload-progress-files" class="rfp-upload-progress-files closed-import-upload-files" aria-label="File upload progress" tabindex="0"></ol>
                <p class="rfp-hint" style="margin:8px 0 0;font-size:11px;color:#64748b;">Files reach 100% after checking and saving are complete. Keep this page open.</p>
            </div>
        </dialog>
    @endif

    @if($errors->has('registration') && !View::hasSection('registrationUploadErrorsHandled'))
        <div role="alert" style="background:#fef2f2;border:1px solid #fee2e2;border-left:4px solid #ef4444;padding:12px 16px;border-radius:6px;margin:12px 0;color:#991b1b;">
            <strong>Verification blocked</strong>
            <p style="margin:4px 0 0 0;font-size:13px;">{{ $errors->first('registration') }}</p>
        </div>
    @endif

    <div class="rfp-registration-grid-container rfp-registration-grid-container--embedded no-print">
        <div class="rfp-registration-main-column">
            <section id="imported-registration-documents" aria-labelledby="registration-documents-heading" class="rfp-section rfp-registration" style="scroll-margin-top: 24px;">
                @if($mayUploadImportedRegistration)
                    <div id="imported-pending-uploads-bar" class="rfp-pending-bar gls-save-all-floating no-print" data-imported-pending-bar role="region" aria-label="Selected registration documents">
                        <div class="gls-save-all-floating-header">
                            <div class="gls-save-all-floating-summary">
                                <span class="gls-save-all-floating-badge" aria-hidden="true">✓</span>
                                <strong class="gls-save-all-floating-title" data-imported-pending-title>Documents selected for upload (<span data-imported-pending-count>0</span>)</strong>
                            </div>
                            <button type="button" class="gls-save-all-floating-minimize" data-floating-save-all-minimize aria-expanded="true" aria-label="Minimize Save all panel" title="Minimize Save all panel">−</button>
                        </div>
                        <div class="gls-save-all-floating-actions">
                            <button type="button" id="imported-banner-save-all-btn" class="btn btn-primary btn-sm" style="font-weight:700;" data-imported-save-all-btn disabled>
                                Save all (<span data-imported-pending-count>0</span>)
                            </button>
                            <button type="button" id="imported-clear-all-drafts-btn" class="btn btn-secondary btn-sm" style="background:#fff; color:#dc2626; border-color:#fca5a5;" data-imported-clear-all-btn>
                                Clear all staged
                            </button>
                        </div>
                    </div>
                @endif
                <div class="rfp-section-body rfp-registration-heading">
                    <div>
                        <h2 class="rfp-section-title" id="registration-documents-heading">Vehicle registration documents</h2>
                    </div>
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                        @if($mayViewImportedCancelledHistory)
                            <button type="button" class="btn btn-secondary" id="rfp-global-cancelled-history-btn" data-registration-cancelled-history data-item-id="{{ $record->id }}" @if(!$hasImportedCancelledHistory) hidden @endif style="display:{{ $hasImportedCancelledHistory ? 'inline-flex' : 'none' }};align-items:center;gap:6px;cursor:pointer;">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                <span>View cancelled upload history</span>
                            </button>
                        @endif
                        @if($mayClearImportedCancelledHistory)
                            <button type="button" class="btn btn-secondary rfp-history-clear-btn" data-registration-cancelled-history-clear data-item-id="{{ $record->id }}" data-clear-label="CS {{ $record->cs_no ?: $record->id }}" @if(!$hasImportedCancelledHistory) hidden @endif style="display:{{ $hasImportedCancelledHistory ? 'inline-flex' : 'none' }};align-items:center;gap:6px;cursor:pointer;">
                                <span>Clear cancelled upload history</span>
                            </button>
                        @endif
                        <button type="button" class="rfp-minimize-all-btn" data-imported-identity-toggle aria-expanded="true" aria-controls="imported-registration-identity" aria-label="Minimize vehicle information" title="Minimize vehicle information">
                            <svg class="rfp-icon-minimize" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 14h6v6m10-10h-6V4m0 6l7-7M4 20l7-7"/>
                            </svg>
                            <svg class="rfp-icon-expand" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none;">
                                <path d="M15 3h6v6m-6-6l7 7M9 21H3v-6m0 6l7-7"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <div class="rfp-registration-vehicles">
                    <article class="rfp-registration-vehicle" id="vehicle-registration-{{ $record->id }}" aria-labelledby="vehicle-registration-heading-{{ $record->id }}" data-item-id="{{ $record->id }}">
                        <div class="rfp-registration-vehicle-heading">
                            <div>
                                <h3 id="vehicle-registration-heading-{{ $record->id }}">Vehicle 1 <span>&middot; CS {{ $record->cs_no ?: 'not provided' }}</span></h3>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <button type="button" class="btn btn-secondary btn-sm" data-registration-cancelled-history data-item-id="{{ $record->id }}" hidden style="display:none;align-items:center;gap:6px;cursor:pointer;padding:4px 8px;font-size:12px;">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                    <span>Cancelled history</span>
                                </button>
                            </div>
                        </div>
                        <dl class="rfp-registration-identity" id="imported-registration-identity">
                            @foreach($registrationFields as $field => $details)
                                <div class="vehicle-detail-card">
                                    <dt>{{ $details['label'] }}</dt>
                                    <dd @if($details['number'] ?? false) class="rfp-registration-number" @endif data-registration-field="{{ $field }}">{{ filled($details['value']) ? $details['value'] : 'Not provided' }}@if(array_key_exists($details['mismatch_field'] ?? $field, \App\Services\RegistrationDocumentVerification::FIELDS))<x-accepted-document-mismatch :field="$details['mismatch_field'] ?? $field" :accepted-fields="$acceptedMismatchFields ?? []" :mismatch-details="$acceptedMismatchDetails[$details['mismatch_field'] ?? $field] ?? []" :ignore-url="auth()->user()?->can('edit-vehicle-records') ? route('lto.accepted-mismatch.ignore', $record) : null" />@endif</dd>
                                </div>
                            @endforeach
                            <div class="vehicle-detail-card">
                                <dt>Plate request / Ending</dt>
                                <dd class="rfp-registration-plate-request">
                                    @forelse($vehiclePlateRequests as $plateRequest)
                                        @php
                                            $requestedPlate = trim((string) ($plateRequest['plate_number'] ?? ''));
                                            $isRegularPlate = ($plateRequest['item_name'] ?? '') === 'Regular Plate Request';
                                        @endphp
                                        <div class="rfp-plate-request-entry">
                                            <small class="rfp-plate-request-type">{{ $plateRequest['item_name'] }}</small>
                                            <small class="rfp-plate-request-meta">
                                                @if($isRegularPlate && $requestedPlate !== '')
                                                    @if(!preg_match('/^[0-9]$/', $requestedPlate)){{ $requestedPlate }} &middot; @endif
                                                    Plate Ending Number is: {{ substr(preg_replace('/\s+/', '', $requestedPlate), -1) }}
                                                @else
                                                    {{ $requestedPlate !== '' ? $requestedPlate : 'Not provided' }}
                                                @endif
                                                @if($canViewRequestFees)
                                                    <small class="rfp-plate-request-amount">&middot; ₱{{ number_format((float) ($plateRequest['amount'] ?? 0), 2) }}</small>
                                                @endif
                                            </small>
                                        </div>
                                    @empty
                                        <span class="rfp-registration-number" data-registration-field="plate_assignment">{{ $record->plate_assignment ?: 'Not provided' }}</span>
                                    @endforelse
                                </dd>
                            </div>
                            @if($canViewRequestFees)
                                <div class="vehicle-detail-card">
                                    <dt>Requested amount</dt>
                                    <dd>{{ $primaryRfpItem ? '₱'.number_format((float) $primaryRfpItem->amount, 2) : 'Not provided' }}</dd>
                                </div>
                            @endif
                        </dl>

                        @if($mayUploadImportedRegistration)
                            <form method="POST" action="{{ route('lto.imported-registration.upload', $record) }}" enctype="multipart/form-data" class="rfp-registration-upload" data-item-id="{{ $record->id }}" data-vehicle-cs="{{ $record->cs_no ?: 'Vehicle 1' }}">
                                @csrf
                                <input type="hidden" name="registration_item_id" value="{{ $record->id }}">
                        @else
                            <div>
                        @endif
                            <div class="rfp-registration-files">
                                @foreach(\App\Models\ImportedRegistrationDocument::TYPES as $documentType => $documentLabel)
                                    @php
                                        $document = $importedDocuments->firstWhere('document_type', $documentType);
                                        $uploadedAt = $document?->updated_at ?? $document?->created_at;
                                        $registrationInputLocked = (bool) $document;
                                    @endphp
                                    <div class="rfp-registration-file {{ $document ? 'has-document' : '' }}" data-registration-drop-zone="{{ $documentType }}" data-document-drop-zone="{{ $documentType }}" data-saved-filename="{{ $document?->original_name }}">
                                        <div class="rfp-registration-file-heading">
                                            <strong>{{ $documentLabel }}</strong>
                                            <span>{{ $document ? 'Uploaded' : 'Required' }}</span>
                                        </div>
                                        @if($document)
                                            <div class="rfp-registration-file-row">
                                                <a class="rfp-registration-download lto-doc-preview-trigger" data-loading-skip
                                                    href="{{ route('lto.imported-registration.preview', [$record, $document]) }}"
                                                    data-preview-url="{{ route('lto.imported-registration.preview', [$record, $document]) }}"
                                                    data-download-url="{{ route('lto.imported-registration.download', [$record, $document]) }}"
                                                    data-doc-title="{{ $documentLabel }}"
                                                    data-filename="{{ $document->original_name }}"
                                                    data-mime="{{ $document->mime_type }}"
                                                    data-audit="Uploaded by {{ $document->uploadedBy?->name ?: 'LTO team' }}{{ $uploadedAt ? ' on '.$uploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '' }}"
                                                    title="Click to view {{ $document->original_name }} in modal">
                                                    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                    <x-attachment-icon :filename="$document->original_name" :mime="$document->mime_type" />
                                                    <span class="rfp-doc-filename-text">{{ $document->original_name }}</span>
                                                </a>
                                                <a href="{{ route('lto.imported-registration.download', [$record, $document]) }}" data-loading-skip class="rfp-direct-download-icon" title="Download {{ $document->original_name }} directly" aria-label="Download {{ $document->original_name }} directly">
                                                    <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                                </a>
                                                @if($mayUploadImportedRegistration)
                                                    <button type="submit" form="undo-imported-document-{{ $documentType }}" class="btn btn-secondary btn-sm" data-undo-registration-document="{{ $documentType }}" aria-label="Undo upload of {{ $documentLabel }}" style="flex-shrink:0;">Undo</button>
                                                @endif
                                            </div>
                                            @if($uploadedAt)
                                                <p class="rfp-hint">{{ $uploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                            @endif
                                        @else
                                            <div class="rfp-registration-saved-file" data-registration-saved-file hidden>
                                                <span class="attachment-file-label">
                                                    <svg class="rfp-registration-saved-file-icon" data-registration-saved-file-icon width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"></svg>
                                                    <strong data-registration-saved-file-name></strong>
                                                </span>
                                            </div>
                                        @endif
                                        @if($mayUploadImportedRegistration)
                                            <div data-registration-file-picker data-loading-exempt @if($registrationInputLocked) hidden @endif>
                                                <label class="rfp-field-label" for="registration-{{ $record->id }}-{{ $documentType }}">{{ $registrationInputLocked ? 'Uploaded' : 'Choose' }} {{ strtolower($documentLabel) }} for vehicle 1</label>
                                                <p class="rfp-registration-drop-hint" id="registration-file-help-{{ $record->id }}-{{ $documentType }}">{{ $registrationInputLocked ? '' : 'PDF, JPG or PNG · max 10 MB' }}</p>
                                                <input type="file" id="registration-{{ $record->id }}-{{ $documentType }}" name="{{ $documentType }}" class="form-control rfp-registration-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" data-rfp-id="{{ $record->id }}" data-item-id="{{ $record->id }}" data-doc-type="{{ $documentType }}" data-vehicle-label="Vehicle 1" data-server-locked="{{ $registrationInputLocked ? 'true' : 'false' }}" aria-describedby="registration-file-help-{{ $record->id }}-{{ $documentType }} registration-verification-help" @disabled($registrationInputLocked)>
                                            </div>
                                            <p class="rfp-hint" data-registration-drop-status role="status" hidden></p>
                                        @endif
                                        @if($mayUploadImportedRegistration || $document)
                                            <p class="rfp-registration-drop-error" data-registration-drop-error role="alert" hidden></p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>

                            @unless($isCncImportedViewer)
                            <div class="rfp-physical-plate-container">
                                <div class="rfp-physical-plate-question-row">
                                    <div class="rfp-physical-plate-info">
                                        <span class="rfp-field-label">Physical Plate Available? (Optional)</span>
                                    </div>
                                    @include('components.physical-plate-confirmation', ['plateRecord' => $record, 'allowPlateUpdate' => true])
                                </div>
                            </div>
                            @endunless

                            <div class="rfp-physical-plate-container" style="margin-top:10px;" data-original-cr-panel>
                                <div class="rfp-physical-plate-question-row">
                                    <div class="rfp-physical-plate-info">
                                        <span class="rfp-field-label">Original CR Copy</span>
                                    </div>
                                    @include('components.original-cr-confirmation', ['crRecord' => $record, 'allowCrUpdate' => true])
                                </div>
                            </div>

                            @if($isCncImportedViewer && $record->has_original_cr)
                                @php
                                    $cncBankReceiptWorkflow = app(\App\Services\CustomerTransmittalWorkflow::class);
                                    $cncBankReceiptForm = $cncVehicleSignedForm ?? $record->cncSignedTransmittal();
                                    $canShowInlineBankReceipt = $cncBankReceiptForm
                                        && auth()->user()->can('confirm-bank-transmittal')
                                        && $cncBankReceiptWorkflow->canAccessBankTransmittal(auth()->user(), $cncBankReceiptForm);
                                @endphp
                                <div class="rfp-physical-plate-container" style="margin-top:10px;" data-bank-transmittal-panel>
                                    @if($canShowInlineBankReceipt)
                                        <div class="rfp-physical-plate-info" style="margin-bottom:4px;">
                                            <span class="rfp-field-label">Bank/Company Transmittal</span>
                                        </div>
                                        @include('customer-transmittals._bank-receipt-card', [
                                            'receiptForm' => $cncBankReceiptForm,
                                            'canUploadReceipt' => $cncBankReceiptWorkflow->canUploadBankReceipt(auth()->user(), $cncBankReceiptForm),
                                            'canUndoReceipt' => $cncBankReceiptWorkflow->canUndoBankReceipt(auth()->user(), $cncBankReceiptForm),
                                            'nested' => true,
                                            'isCurrentForm' => false,
                                            'returnRecordId' => $record->id,
                                            'returnFrom' => $navFrom ?? null,
                                        ])
                                    @else
                                        <div class="rfp-physical-plate-question-row">
                                            <div class="rfp-physical-plate-info">
                                                <span class="rfp-field-label">Bank/Company Transmittal</span>
                                            </div>
                                            @include('components.bank-transmittal-confirmation', ['record' => $record])
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if($cncSignedForm = $cncVehicleSignedForm ?? null)
                                <div class="rfp-physical-plate-container" style="margin-top:10px;" data-cnc-signed-transmittal-panel>
                                    <div class="rfp-physical-plate-question-row" style="flex-wrap:wrap;gap:10px;">
                                        <div class="rfp-physical-plate-info">
                                            <span class="rfp-field-label">Signed Transmittal Form ({{ $cncSignedForm->reference() }})</span>
                                            @if($cncSignedForm->transmitted_at)
                                                <p class="rfp-hint" style="margin:2px 0 0;font-size:11.5px;color:#64748b;">{{ $cncSignedForm->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                            @endif
                                        </div>
                                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                            <a class="rfp-registration-download lto-doc-preview-trigger" data-loading-skip
                                               href="{{ route('customer-transmittals.preview', $cncSignedForm) }}"
                                               data-preview-url="{{ route('customer-transmittals.preview', $cncSignedForm) }}"
                                               data-download-url="{{ route('customer-transmittals.preview', [$cncSignedForm, 'download' => 1]) }}"
                                               data-doc-title="Signed Transmittal Form ({{ $cncSignedForm->reference() }})"
                                               data-doc-vehicle="CS {{ $record->cs_no }}"
                                               data-filename="{{ $cncSignedForm->original_name ?: 'signed-transmittal.pdf' }}"
                                               data-mime="{{ $cncSignedForm->mime_type ?: 'application/pdf' }}"
                                               data-audit="Uploaded by {{ $cncSignedForm->uploadedBy?->name ?: 'LTO team' }}"
                                               aria-haspopup="dialog"
                                               title="View signed transmittal form">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <span class="rfp-doc-filename-text">{{ $cncSignedForm->original_name ?: 'View Signed Form' }}</span>
                                            </a>
                                            <a href="{{ route('customer-transmittals.preview', [$cncSignedForm, 'download' => 1]) }}" data-loading-skip class="rfp-direct-download-icon" title="Download signed transmittal form" aria-label="Download signed transmittal form">
                                                <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                            </a>
                                            <a href="{{ \App\Support\UnifiedShowUrl::forTransmittal($cncSignedForm, $record ?? null, auth()->user()) }}" class="btn btn-secondary btn-sm">Open Transmittal</a>
                                        </div>
                                    </div>
                                </div>
                            @endif

                            @if($mayUploadImportedRegistration)
                                <div class="rfp-registration-check">
                                    <p class="rfp-hint" data-registration-check-status role="status" aria-live="polite" hidden></p>
                                    <div class="gls-document-loading-track" data-registration-check-progress role="progressbar" aria-label="Checking OR and CR documents" hidden>
                                        <span class="gls-document-loading-fill" aria-hidden="true"></span>
                                    </div>
                                </div>
                                <div class="rfp-registration-upload-actions">
                                    <p class="rfp-hint" data-registration-validation-summary role="status" hidden></p>
                                    <button type="button" class="btn btn-secondary" data-registration-cancelled-history data-item-id="{{ $record->id }}" hidden style="display:none;align-items:center;gap:6px;cursor:pointer;">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                                        <span>View cancelled upload history</span>
                                    </button>
                                    <button type="button" class="btn btn-secondary" data-registration-validation-details hidden>Review upload errors</button>
                                    <button type="button" class="btn btn-secondary" data-registration-check-retry hidden>Retry document check</button>
                                    <button type="submit" class="btn btn-primary" data-vehicle-upload-submit aria-live="polite" aria-busy="false" disabled>Upload documents for vehicle 1</button>
                                </div>
                            @endif
                        @if($mayUploadImportedRegistration)
                            </form>
                        @else
                            </div>
                        @endif

                        @if($registrationComplete)
                        @endif

                        @if($mayUploadImportedRegistration)
                            @foreach(\App\Models\ImportedRegistrationDocument::TYPES as $documentType => $documentLabel)
                                @php
                                    $document = $importedDocuments->firstWhere('document_type', $documentType);
                                @endphp
                                @if($document)
                                    <form id="undo-imported-document-{{ $documentType }}" class="rfp-registration-undo-form" method="POST" action="{{ route('lto.imported-registration.undo', [$record, $document]) }}" data-item-id="{{ $record->id }}" data-doc-type="{{ $documentType }}" style="display:none">
                                        @csrf
                                        <input type="hidden" name="registration_item_id" value="{{ $record->id }}">
                                    </form>
                                @endif
                            @endforeach
                        @endif

                        @can('administer-processing-records')
                            @php
                                $importUndoToken = app(\App\Services\AdminImportedTimelineUndo::class)->stateToken($record);
                                $importUndoHistory = \Illuminate\Support\Facades\DB::table('imported_timeline_undo_audits as undo')
                                    ->leftJoin('users as actor', 'actor.id', '=', 'undo.user_id')
                                    ->where('undo.lto_record_id', $record->id)->orderByDesc('undo.id')
                                    ->get(['undo.*', 'actor.name as actor_name']);
                                $canUndoImported = ! $record->paymentRequests()->exists() && ! $record->isAwaitingTransfer();
                                $importUndoActions = array_filter([
                                    'physical_plate' => $record->has_physical_plate ? 'physical plate confirmation' : null,
                                    'official_receipt' => $importedDocuments->firstWhere('document_type', 'official_receipt') ? 'Official Receipt (OR)' : null,
                                    'certificate_of_registration' => $importedDocuments->firstWhere('document_type', 'certificate_of_registration') ? 'Certificate of Registration (CR)' : null,
                                ]);
                            @endphp
                            @if(($canUndoImported && $importUndoActions) || $importUndoHistory->isNotEmpty())
                                <div class="rfp-registration-review no-print">
                                    @if($canUndoImported && $importUndoActions)
                                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                                            @foreach($importUndoActions as $action => $label)
                                                <form method="POST" action="{{ route('lto.imported-timeline.undo', $record) }}" data-confirm-password data-confirm="Undo {{ $label }} for {{ $record->cs_no }}? The previous details and any document will be kept in the audit history." data-confirm-title="Undo registration step?" data-confirm-accept="Undo step" data-confirm-tone="warning">
                                                    @csrf
                                                    <input type="hidden" name="state_token" value="{{ $importUndoToken }}">
                                                    <input type="hidden" name="action" value="{{ $action }}">
                                                    <button type="submit" class="btn btn-secondary btn-sm">Undo {{ $label }}</button>
                                                </form>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if($importUndoHistory->isNotEmpty())
                                        <div style="font-size:12px;">
                                            <strong>Undo history</strong>
                                            @foreach($importUndoHistory as $audit)
                                                @php
                                                    $archived = json_decode($audit->previous_state, true)['document'] ?? null;
                                                @endphp
                                                <div>{{ str_replace('_', ' ', ucfirst($audit->action)) }} · {{ $audit->actor_name ?: 'IT Admin' }} · {{ $audit->created_at }}
                                                    @if($archived)<a href="{{ route('lto.imported-timeline.download', [$record, $audit->id]) }}" data-loading-skip>Download previous document</a>@endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @endif
                        @endcan
                    </article>
                </div>
            </section>
        </div>
    </div>

    @if($mayUploadImportedRegistration || $mayViewImportedCancelledHistory)
        @php
            $importedCancelledHistoryBootstrap = [
                'subjectType' => \App\Models\CancelledRegistrationUploadRecord::SUBJECT_LTO_RECORD,
                'rfpId' => null,
                'itemIds' => [(string) $record->id],
                'canClear' => $mayClearImportedCancelledHistory,
                'clearUrl' => route('registration.cancelled-history.destroy'),
                'records' => $importedCancelledUploadRecords->values()->all(),
            ];
        @endphp
        <script type="application/json" id="rfp-cancelled-upload-history-data">@json($importedCancelledHistoryBootstrap)</script>
        @include('rfp._registration-validation-modal')
        @if($mayUploadImportedRegistration && $registrationHasModalErrors)
            @php($registrationInitialErrors = ['itemId' => (string) $record->id, 'errors' => $errors->getMessages()])
            <script type="application/json" id="rfp-registration-initial-errors">@json($registrationInitialErrors)</script>
        @endif
        @if($mayUploadImportedRegistration)
            @once('registration-upload-progress-js')
                <script src="{{ asset('js/registration-upload-progress.js') }}?v={{ filemtime(public_path('js/registration-upload-progress.js')) }}" defer></script>
            @endonce
        @endif
        <script>
        (function() {
            'use strict';
            function bindImportedCancelledHistoryControls() {
                const scope = document.getElementById('imported-registration-documents') || document;
                scope.querySelectorAll('[data-registration-cancelled-history]').forEach(function(btn) {
                    if (btn.dataset.historyBound === 'true') return;
                    btn.dataset.historyBound = 'true';
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        const itemId = btn.dataset.itemId || scope.querySelector('article.rfp-registration-vehicle')?.dataset.itemId;
                        window.GLSRegistrationValidation?.showCancelledHistory?.(itemId);
                    });
                });
                scope.querySelectorAll('[data-registration-cancelled-history-clear]').forEach(function(btn) {
                    if (btn.dataset.clearHistoryBound === 'true') return;
                    btn.dataset.clearHistoryBound = 'true';
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        const itemId = btn.dataset.itemId || null;
                        const label = btn.dataset.clearLabel || '';
                        window.GLSRegistrationValidation?.promptAndClearCancelledHistory?.(itemId, label);
                    });
                });
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', bindImportedCancelledHistoryControls);
            } else {
                bindImportedCancelledHistoryControls();
            }
        })();
        </script>
    @endif

    <x-document-viewer context="lto" />

    @if($mayUploadImportedRegistration)
    @once('registration-drafts-js')
        <script src="{{ asset('js/registration-drafts.js') }}?v={{ filemtime(public_path('js/registration-drafts.js')) }}" defer></script>
    @endonce
    <script>
    // Undo a saved OR/CR in place (from baseline), then refresh so the container accepts a replacement.
    (function() {
        'use strict';

        function clearDraft(itemId, docType) {
            return new Promise(function(resolve) {
                if (!window.GLSRegistrationDrafts?.openDatabase) return resolve();
                window.GLSRegistrationDrafts.openDatabase().then(function(db) {
                    try {
                        const tx = db.transaction('staged_documents', 'readwrite');
                        tx.objectStore('staged_documents').delete('imported_' + String(@json((string) $record->id)) + '_' + itemId + '_' + docType);
                        tx.oncomplete = function() { try { db.close(); } catch (ignore) {} resolve(); };
                        tx.onerror = function() { try { db.close(); } catch (ignore) {} resolve(); };
                        tx.onabort = function() { try { db.close(); } catch (ignore) {} resolve(); };
                    } catch (ignore) { try { db.close(); } catch (e) {} resolve(); }
                }).catch(resolve);
                (window.GLSBackgroundLoading?.setTimeout || setTimeout)(resolve, 3000);
            });
        }

        function importedUndoScope() {
            return document.getElementById('imported-registration-documents') || document;
        }

        function init() {
            importedUndoScope().querySelectorAll('[data-undo-registration-document]').forEach(function(button) {
                if (button.dataset.undoBound === 'true') return;
                button.dataset.undoBound = 'true';
                button.addEventListener('click', async function(event) {
                    const form = document.getElementById(button.getAttribute('form'));
                    if (!form || typeof window.fetch !== 'function' || typeof window.FormData !== 'function') return;
                    event.preventDefault();
                    if (button.disabled) return;

                    const zone = button.closest('[data-registration-drop-zone]');
                    const error = zone ? zone.querySelector('[data-registration-drop-error]') : null;
                    const label = button.textContent;
                    button.disabled = true;
                    button.textContent = 'Undoing…';
                    if (zone) zone.setAttribute('aria-busy', 'true');
                    if (error) { error.textContent = ''; error.hidden = true; }

                    try {
                        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                            || form.querySelector('input[name="_token"]')?.value || '';
                        const response = await fetch(form.action, {
                            method: 'POST',
                            body: new FormData(form),
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token }
                        });
                        let result = null;
                        try { result = await response.json(); } catch (ignore) {}
                        if (!response.ok || !result || !result.success) {
                            const messages = result && result.errors ? Object.values(result.errors).flat() : [];
                            throw new Error(messages.join(' ') || (result && result.message) || 'The saved document could not be undone. Try again.');
                        }
                        await clearDraft(form.dataset.itemId, form.dataset.docType);
                        if (window.GLSLoading?.leaving) return;
                        try {
                            history.replaceState(null, '', window.location.pathname + window.location.search + '#vehicle-registration-' + form.dataset.itemId);
                        } catch (ignore) {}
                        window.GLSViewSnap?.remember?.('#vehicle-registration-' + form.dataset.itemId, { block: 'start' });
                        window.location.reload();
                    } catch (exception) {
                        button.disabled = false;
                        button.textContent = label;
                        if (zone) zone.setAttribute('aria-busy', 'false');
                        const message = exception.message || 'The saved document could not be undone. Try again.';
                        if (window.GLSDialog?.alert) {
                            await window.GLSDialog.alert(message, {title: 'Document could not be undone', tone: 'danger'});
                        } else {
                            alert(message);
                        }
                    }
                });
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init, { once: true });
        } else {
            init();
        }
    })();
    </script>

    <script>
    (function() {
        'use strict';

        const STORE_NAME = 'staged_documents';
        const currentRecordId = String(@json((string) $record->id));
        function importedRegistrationScope() {
            return document.getElementById('imported-registration-documents') || document;
        }
        const validationFailures = new Map();
        // Keep OR and CR checks independent. The second document can finish
        // while the first document's mismatch decision is still open.
        const documentChecks = new WeakMap();
        const pendingDocumentChecks = new Set();
        const autoSavesInFlight = new Set();
        let reloadAfterAutoSave = null;

        function checksFor(form, create = false) {
            let checks = documentChecks.get(form);
            if (!checks && create) {
                checks = new Map();
                documentChecks.set(form, checks);
            }
            return checks || null;
        }

        function documentInput(form, docType) {
            return Array.from(form?.querySelectorAll('input.rfp-registration-file-input') || [])
                .find(function(input) { return input.dataset.docType === docType; }) || null;
        }

        function getDocumentCheck(form, docType) {
            return checksFor(form)?.get(docType) || null;
        }

        function setDocumentCheck(form, docType, check) {
            const checks = checksFor(form, true);
            const previous = checks.get(docType);
            if (previous && previous !== check) previous.cancelled = true;
            checks.set(docType, check);
        }

        function clearDocumentChecks(form, docType = null) {
            const checks = checksFor(form);
            if (!checks) return;
            if (docType) {
                const check = checks.get(docType);
                if (check) {
                    check.cancelled = true;
                    checks.forEach(function(candidate, type) {
                        if (candidate === check) checks.delete(type);
                    });
                }
            } else {
                checks.forEach(function(check) { check.cancelled = true; });
                checks.clear();
            }
            if (!checks.size) documentChecks.delete(form);
        }

        function currentCheckForInput(form, input) {
            const check = getDocumentCheck(form, input?.dataset.docType);
            return check && !check.cancelled && check.files.get(input.dataset.docType) === getSelectedFile(input)
                ? check
                : null;
        }

        function isCurrentDocumentCheck(form, check) {
            if (!check || check.cancelled) return false;
            return check.docTypes.every(function(type) {
                const input = documentInput(form, type);
                return input && getDocumentCheck(form, type) === check
                    && check.files.get(type) === getSelectedFile(input);
            });
        }

        function currentChecksFor(form) {
            return Array.from(new Set(checksFor(form) ? [...checksFor(form).values()] : []))
                .filter(function(check) { return isCurrentDocumentCheck(form, check); });
        }

        function clearValidationFailure(form, docType = null) {
            if (!form) return;
            const existing = validationFailures.get(form.dataset.itemId);
            if (docType && existing && Array.isArray(existing.documents)) {
                const targetDoc = existing.documents.find(function(doc) { return doc.type === docType; });
                if (targetDoc) {
                    targetDoc.errors = [];
                    delete targetDoc.mismatches;
                }
                const hasOtherErrors = (existing.generalErrors && existing.generalErrors.length > 0)
                    || existing.documents.some(function(doc) { return doc.type !== docType && doc.errors && doc.errors.length > 0; });
                const targetInput = documentInput(form, docType);
                if (targetInput) {
                    targetInput.removeAttribute('aria-invalid');
                    targetInput.closest('[data-registration-drop-zone]')?.classList.remove('has-validation-error');
                }
                if (hasOtherErrors) {
                    return;
                }
            }
            validationFailures.delete(form.dataset.itemId);
            const summary = form.querySelector('[data-registration-validation-summary]');
            const details = form.querySelector('[data-registration-validation-details]');
            if (summary) summary.hidden = true;
            if (details) details.hidden = true;
            form.querySelectorAll('input.rfp-registration-file-input').forEach(function(input) {
                input.removeAttribute('aria-invalid');
                input.closest('[data-registration-drop-zone]')?.classList.remove('has-validation-error');
            });
        }

        function recordValidationFailure(form, result, fallbackMessage) {
            const inputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
            const entry = window.GLSRegistrationValidation.buildEntry({
                itemId: form.dataset.itemId,
                vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                documents: inputs.map(function(input) {
                    const file = getSelectedFile(input);
                    const savedFilename = input.closest('[data-registration-drop-zone]')?.dataset.savedFilename;
                    return { type: input.dataset.docType, filename: file ? file.name : (savedFilename || '') };
                }),
                errors: result && result.errors,
                message: (result && result.message) || fallbackMessage,
                mismatches: result && result.mismatches
            });
            validationFailures.set(form.dataset.itemId, entry);
            inputs.forEach(function(input) {
                const documentErrors = entry.documents.find(function(doc) { return doc.type === input.dataset.docType; });
                if (entry.generalErrors.length || (documentErrors && documentErrors.errors.length)) {
                    input.setAttribute('aria-invalid', 'true');
                    input.closest('[data-registration-drop-zone]')?.classList.add('has-validation-error');
                }
                showZoneStatus(input, '');
                showZoneError(input, '');
            });
            const summary = form.querySelector('[data-registration-validation-summary]');
            const details = form.querySelector('[data-registration-validation-details]');
            if (summary) {
                summary.textContent = 'Documents were not saved. Review the OR and CR upload errors.';
                summary.hidden = false;
            }
            if (details) {
                details.hidden = false;
                details.onclick = function() { window.GLSRegistrationValidation.open(entry); };
            }
            return entry;
        }

        function showDocumentValidationFailure(input, message, file) {
            const entry = recordValidationFailure(input.closest('form'), {
                errors: { [input.dataset.docType]: [message] }
            });
            const doc = entry.documents.find(function(doc) { return doc.type === input.dataset.docType; });
            if (doc && file) doc.filename = file.name;
            window.GLSRegistrationValidation.open(entry);
        }

        function openDatabase() {
            return window.GLSRegistrationDrafts.openDatabase();
        }

        function formatBytes(bytes) {
            if (!bytes || bytes === 0) return '0 B';
            const k = 1024;
            const sizes = ['B', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text || '';
            return div.innerHTML;
        }

        async function saveFileToIndexedDB(itemId, docType, file) {
            let db = null;
            try {
                db = await openDatabase();
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const key = 'imported_' + currentRecordId + '_' + itemId + '_' + docType;
                const record = {
                    storage_key: key,
                    rfp_id: 'imported_' + currentRecordId,
                    item_id: String(itemId),
                    doc_type: docType,
                    name: file.name,
                    type: file.type || 'application/octet-stream',
                    size: file.size,
                    last_modified: file.lastModified || Date.now(),
                    file: file
                };
                store.put(record);
                await new Promise(function(resolve, reject) {
                    tx.oncomplete = resolve;
                    tx.onerror = function() { reject(tx.error); };
                    tx.onabort = function() { reject(tx.error); };
                });
            } catch (err) {
                console.warn('GLS: Failed to save draft file to IndexedDB', err);
            } finally {
                try { if (db) db.close(); } catch (ignore) {}
            }
        }

        async function removeFileFromIndexedDB(itemId, docType) {
            let db = null;
            try {
                db = await openDatabase();
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const key = 'imported_' + currentRecordId + '_' + itemId + '_' + docType;
                store.delete(key);
                await new Promise(function(resolve, reject) {
                    tx.oncomplete = resolve;
                    tx.onerror = function() { reject(tx.error); };
                });
            } catch (err) {
                console.warn('GLS: Failed to remove draft file from IndexedDB', err);
            } finally {
                try { if (db) db.close(); } catch (ignore) {}
            }
        }

        async function removeItemFilesFromIndexedDB(itemId) {
            let db = null;
            try {
                db = await openDatabase();
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                store.delete('imported_' + currentRecordId + '_' + itemId + '_official_receipt');
                store.delete('imported_' + currentRecordId + '_' + itemId + '_certificate_of_registration');
                await new Promise(function(resolve, reject) {
                    tx.oncomplete = resolve;
                    tx.onerror = function() { reject(tx.error); };
                });
            } catch (err) {
                console.warn('GLS: Failed to remove item files from IndexedDB', err);
            } finally {
                try { if (db) db.close(); } catch (ignore) {}
            }
        }

        async function getAllRecordFilesFromIndexedDB() {
            let db = null;
            try {
                db = await openDatabase();
                const tx = db.transaction(STORE_NAME, 'readonly');
                const store = tx.objectStore(STORE_NAME);
                const index = store.index('rfp_id');
                const request = index.getAll(IDBKeyRange.only('imported_' + currentRecordId));
                return await new Promise(function(resolve, reject) {
                    request.onsuccess = function() { resolve(request.result || []); };
                    request.onerror = function() { reject(request.error); };
                });
            } catch (err) {
                console.warn('GLS: Failed to retrieve drafts from IndexedDB', err);
                return [];
            } finally {
                try { if (db) db.close(); } catch (ignore) {}
            }
        }

        const DEFAULT_DROP_HINT = 'Drop one PDF, JPG, JPEG or PNG file here, or choose a file (max 10 MB).';
        const LOCKED_DROP_HINT = '';

        function updateDropZoneLockState(input, isLocked) {
            if (!input) return;
            const zone = input.closest('[data-registration-drop-zone]');
            const picker = zone ? zone.querySelector('[data-registration-file-picker]') : null;
            const hint = document.getElementById('registration-file-help-' + input.dataset.itemId + '-' + input.dataset.docType);
            if (isLocked) {
                input.disabled = true;
                input.dataset.stagedLocked = 'true';
                if (zone) zone.classList.add('has-document');
                if (hint) hint.textContent = LOCKED_DROP_HINT;
                if (picker && input.dataset.serverLocked === 'true') picker.hidden = true;
            } else if (input.dataset.serverLocked !== 'true') {
                input.disabled = false;
                delete input.dataset.stagedLocked;
                if (zone) zone.classList.remove('has-document');
                if (hint) hint.textContent = DEFAULT_DROP_HINT;
                if (picker) picker.hidden = false;
            }
        }

        function updateStagedBadge(input, file, isRestored) {
            let badge = input.parentNode.querySelector('.rfp-staged-file-info');
            if (!file) {
                if (badge) badge.remove();
                updateDropZoneLockState(input, false);
                return;
            }

            updateDropZoneLockState(input, true);

            if (!badge) {
                badge = document.createElement('div');
                badge.className = 'rfp-staged-file-info';
                input.parentNode.appendChild(badge);
            }

            const restoredTag = isRestored
                ? '<span style="font-size:10px; background:#dcfce7; color:#166534; padding:1px 6px; border-radius:4px; font-weight:700; margin-left:4px; flex-shrink:0;">Draft restored</span>'
                : '<span style="font-size:10px; background:#e0f2fe; color:#0369a1; padding:1px 6px; border-radius:4px; font-weight:700; margin-left:4px; flex-shrink:0;">Selected</span>';

            badge.innerHTML =
                '<span style="display:flex; align-items:center; gap:5px; min-width:0; flex:1 1 auto; overflow:hidden;">' +
                    '📄 <a href="#" class="rfp-staged-preview-btn" title="Click to preview selected file in modal" style="min-width:0; flex:0 1 auto; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:#0369a1; text-decoration:underline; font-weight:700; cursor:pointer;">' + escapeHtml(file.name) + '</a>' +
                    '<span style="color:#64748b; font-size:11px; flex-shrink:0;">(' + formatBytes(file.size) + ')</span>' +
                    restoredTag +
                '</span>' +
                '<button type="button" class="btn btn-secondary btn-sm rfp-remove-staged-btn" data-undo-staged-file="' + escapeHtml(input.dataset.docType || '') + '" style="padding:2px 8px; font-size:11px; flex-shrink:0; background:#fff; border:1px solid #cbd5e1; color:#334155;" title="Undo selected file" aria-label="Undo selected file">Undo</button>';

            const stagedPreviewBtn = badge.querySelector('.rfp-staged-preview-btn');
            if (stagedPreviewBtn) {
                stagedPreviewBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    const viewerFn = window.openLtoDocumentViewer || window.openRfpDocumentViewer;
                    if (typeof viewerFn === 'function') {
                        const blobUrl = URL.createObjectURL(file);
                        const vehicleLabel = input.dataset.vehicleLabel || 'Vehicle 1';
                        const docTypeLabel = input.dataset.docType === 'official_receipt' ? 'Official receipt (OR)' : 'Certificate of registration (CR)';
                        viewerFn({
                            previewUrl: blobUrl,
                            downloadUrl: blobUrl,
                            title: docTypeLabel + ' (Selected File)',
                            vehicle: vehicleLabel + ' · Staged for upload',
                            filename: file.name,
                            mime: file.type || ({ pdf: 'application/pdf', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg' })[file.name.split('.').pop().toLowerCase()],
                            audit: 'Locally selected draft (' + formatBytes(file.size) + ') - Click Upload to save',
                            isBlob: true
                        });
                    }
                });
            }

            const removeBtn = badge.querySelector('.rfp-remove-staged-btn');
            if (removeBtn) {
                removeBtn.addEventListener('click', async function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    clearValidationFailure(input.closest('form'));
                    updateDropZoneLockState(input, false);
                    clearSelectedFile(input);
                    showZoneError(input, '');
                    showZoneStatus(input, '');
                    badge.remove();
                    updateButtonsAndStatus();
                    await withTimeout(removeFileFromIndexedDB(input.dataset.itemId, input.dataset.docType), 3000);
                });
            }
        }

        function getSelectedFile(input) {
            if (input && input._droppedFile) {
                return input._droppedFile;
            }
            if (input && input.files && input.files.length > 0) {
                return input.files[0];
            }
            return null;
        }

        function clearSelectedFile(input, preserveChecks = false) {
            if (!input) return;
            if (!preserveChecks) clearDocumentChecks(input.closest('form'), input.dataset.docType);
            input.dataset.clearing = 'true';
            input._droppedFile = null;
            input.value = '';
            try {
                if (window.DataTransfer) input.files = new DataTransfer().files;
            } catch (ignore) {}
            delete input.dataset.clearing;
        }

        function assignFileToInput(input, file, fileList) {
            if (!input || !file) return;
            input._droppedFile = file;
            try {
                if (window.DataTransfer) {
                    const transfer = new DataTransfer();
                    transfer.items.add(file);
                    input.files = transfer.files;
                    return;
                }
            } catch (ignore) {}
            try {
                if (fileList) input.files = fileList;
            } catch (ignore) {}
        }

        function updateButtonsAndStatus() {
            const scope = importedRegistrationScope();
            const form = scope.querySelector('form.rfp-registration-upload');
            if (!form) return;
            const formInputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
            const hasStagedFile = formInputs.some(function(input) {
                return Boolean(getSelectedFile(input));
            });
            const allSaved = formInputs.length > 0 && formInputs.every(function(input) {
                return input.dataset.serverLocked === 'true';
            });
            const checks = currentChecksFor(form);
            const checking = checks.some(function(check) { return check.status === 'checking'; });
            const reviewing = checks.some(function(check) { return check.status === 'review'; });
            const failedCheck = checks.find(function(check) { return check.status === 'failed'; });
            const status = form.querySelector('[data-registration-check-status]');
            if (status) {
                status.hidden = (!hasStagedFile && allSaved);
                status.textContent = checking ? 'Checking documents...'
                    : reviewing ? 'Document differences found. Review the OR/CR issues above.'
                    : registrationCheckPassed(form) ? 'Documents checked. Ready to upload.'
                    : failedCheck ? 'Document check failed. Review the errors, correct the files, or retry the check.'
                    : 'Choose an Official Receipt or Certificate of Registration to check before uploading.';
            }
            const progress = form.querySelector('[data-registration-check-progress]');
            if (progress) progress.hidden = !checking;
            const retry = form.querySelector('[data-registration-check-retry]');
            if (retry) {
                retry.hidden = !hasStagedFile || !failedCheck;
                retry.disabled = uploadIsBlocked() || pendingDocumentChecks.size > 0;
            }
            const submitBtn = form.querySelector('[data-vehicle-upload-submit]');
            if (submitBtn) {
                submitBtn.hidden = (allSaved && !hasStagedFile);
                if (form.dataset.submitting !== 'true' && form.dataset.autoSaving !== 'true') {
                    submitBtn.disabled = uploadIsBlocked() || pendingDocumentChecks.size > 0 || !registrationCheckPassed(form);
                }
            }
            const importedPendingBar = scope.querySelector('[data-imported-pending-bar]') || document.getElementById('imported-pending-uploads-bar');
            if (importedPendingBar) {
                const unlockedInputs = formInputs.filter(function(input) { return input.dataset.serverLocked !== 'true'; });
                const stagedInputs = unlockedInputs.filter(function(input) { return Boolean(getSelectedFile(input)); });
                const stagedCount = stagedInputs.length;
                const showFloating = unlockedInputs.length > 1 && stagedCount > 0;
                const titleEl = importedPendingBar.querySelector('[data-imported-pending-title]');
                if (titleEl) {
                    const word = stagedCount === 1 ? '1 document' : stagedCount + ' documents';
                    titleEl.innerHTML = word + ' selected for upload (<span data-imported-pending-count>' + stagedCount + '</span>)';
                }
                importedPendingBar.querySelectorAll('[data-imported-pending-count]').forEach(function(span) {
                    span.textContent = String(stagedCount);
                });
                const saveAllFloatingBtn = importedPendingBar.querySelector('[data-imported-save-all-btn]');
                if (saveAllFloatingBtn) {
                    saveAllFloatingBtn.disabled = !showFloating || uploadIsBlocked() || pendingDocumentChecks.size > 0 || !registrationCheckPassed(form);
                }
                const clearAllFloatingBtn = importedPendingBar.querySelector('[data-imported-clear-all-btn]');
                if (clearAllFloatingBtn) {
                    clearAllFloatingBtn.disabled = !showFloating || uploadIsBlocked();
                }
                importedPendingBar.style.display = showFloating ? 'flex' : 'none';
                window.GLSFloatingSaveAll?.syncStack?.();
            }
            const checkBlock = form.querySelector('.rfp-registration-check');
            if (checkBlock) {
                checkBlock.hidden = (allSaved && !hasStagedFile);
            }

            // History buttons visibility
            const historyBtns = scope.querySelectorAll('[data-registration-cancelled-history]');
            const hasHistory = window.GLSRegistrationValidation?.hasCancelledHistory?.(form.dataset.itemId)
                || window.GLSRegistrationValidation?.hasCancelledHistory?.();
            historyBtns.forEach(function(btn) {
                const btnItemId = btn.dataset.itemId;
                const show = btnItemId && btnItemId !== 'global'
                    ? window.GLSRegistrationValidation?.hasCancelledHistory?.(btnItemId)
                    : hasHistory;
                btn.hidden = !show;
                btn.style.display = show ? 'inline-flex' : 'none';
            });
        }

        async function restoreFilesFromIndexedDB() {
            const storedEntries = await getAllRecordFilesFromIndexedDB();
            if (!storedEntries || storedEntries.length === 0) {
                updateButtonsAndStatus();
                return;
            }

            for (const entry of storedEntries) {
                const input = document.getElementById('registration-' + entry.item_id + '-' + entry.doc_type);
                if (!input) continue;

                if (input.dataset.serverLocked === 'true') {
                    continue;
                }

                if (getSelectedFile(input)) continue;

                try {
                    let fileObj = entry.file;
                    if (!(fileObj instanceof File) && (fileObj instanceof Blob)) {
                        fileObj = new File([fileObj], entry.name, {
                            type: entry.type || fileObj.type || 'application/pdf',
                            lastModified: entry.last_modified || Date.now()
                        });
                    }

                    assignFileToInput(input, fileObj, null);
                    updateStagedBadge(input, fileObj, true);
                } catch (err) {
                    console.warn('GLS: Failed restoring file to input', err);
                }
            }

            updateButtonsAndStatus();
            const form = importedRegistrationScope().querySelector('form.rfp-registration-upload');
            if (form) {
                await checkRegistrationDocuments(form);
            }
        }

        const MAX_REGISTRATION_FILE_BYTES = 10 * 1024 * 1024;
        const ALLOWED_REGISTRATION_FILE = /\.(pdf|jpe?g|png)$/i;
        let uploadInProgress = false;
        let uploadProgressOverflow;
        const uploadFiles = new Map();
        const uploadAttempts = new WeakMap();

        const uploadProgressModal = document.getElementById('rfp-upload-progress-modal');
        const uploadProgressFiles = document.getElementById('rfp-upload-progress-files');
        if (uploadProgressModal) {
            uploadProgressModal.addEventListener('cancel', function(event) { event.preventDefault(); });
        }

        function setUploadProgressMessage(message) {
            const status = document.getElementById('rfp-upload-progress-status');
            if (status) {
                status.textContent = message;
                status.hidden = false;
            }
            const modalMsg = document.getElementById('rfp-upload-progress-message');
            if (modalMsg) modalMsg.textContent = message;
        }

        function prepareUploadFiles(forms, targetDocType = null) {
            uploadFiles.clear();
            if (uploadProgressFiles) uploadProgressFiles.replaceChildren();
            forms.forEach(function(form) {
                form.querySelectorAll('input.rfp-registration-file-input').forEach(function(input) {
                    if (targetDocType && input.dataset.docType !== targetDocType) return;
                    const file = getSelectedFile(input);
                    if (!file || input.dataset.serverLocked === 'true') return;
                    const key = form.dataset.itemId + ':' + input.name;
                    const row = document.createElement('li');
                    row.className = 'rfp-upload-file';
                    row.dataset.uploadFileKey = key;
                    row.dataset.uploadState = 'queued';
                    const heading = document.createElement('div');
                    heading.className = 'rfp-upload-file-heading';
                    const name = document.createElement('span');
                    name.className = 'rfp-upload-file-name';
                    name.setAttribute('data-upload-file-name', '');
                    name.textContent = file.name;
                    const percent = document.createElement('span');
                    percent.className = 'rfp-upload-file-percent';
                    percent.setAttribute('data-upload-file-percent', '');
                    percent.setAttribute('aria-hidden', 'true');
                    percent.textContent = '0%';
                    heading.appendChild(name);
                    heading.appendChild(percent);
                    const meta = document.createElement('p');
                    meta.className = 'rfp-upload-file-meta';
                    const type = input.dataset.docType === 'official_receipt' ? 'Official receipt (OR)' : 'Certificate of registration (CR)';
                    meta.textContent = (form.dataset.vehicleCs || 'Vehicle 1') + ' · ' + type;
                    const progress = document.createElement('progress');
                    progress.className = 'rfp-upload-file-progress';
                    progress.setAttribute('data-upload-file-progress', '');
                    progress.setAttribute('max', '100');
                    progress.setAttribute('value', '0');
                    progress.max = 100;
                    progress.value = 0;
                    progress.setAttribute('aria-label', 'Upload progress for ' + file.name);
                    const status = document.createElement('p');
                    status.className = 'rfp-upload-file-status';
                    status.setAttribute('data-upload-file-status', '');
                    status.textContent = 'Queued';
                    row.appendChild(heading);
                    row.appendChild(meta);
                    row.appendChild(progress);
                    row.appendChild(status);
                    if (uploadProgressFiles) uploadProgressFiles.appendChild(row);
                    uploadFiles.set(key, { form, field: input.name, filename: file.name, row, progress, percent, status, currentValue: 0, bufferTimer: null });
                });
            });
        }

        const BUFFER_TICK_MS = 120;
        const BUFFER_CURVE = [
            [88, 0.4, 0.3],
            [93, 0.2, 0.2],
            [96, 0.1, 0.1],
            [98, 0.04, 0.05],
            [98.7, 0.02, 0.03],
        ];
        let releaseUploadKeepAlive = null;

        const safeSetInterval = (typeof window !== 'undefined' && typeof window.setInterval === 'function')
            ? window.setInterval.bind(window)
            : (typeof setInterval === 'function' ? setInterval : null);
        const safeClearInterval = (typeof window !== 'undefined' && typeof window.clearInterval === 'function')
            ? window.clearInterval.bind(window)
            : (typeof clearInterval === 'function' ? clearInterval : null);

        function bgLoading() {
            return typeof window !== 'undefined' ? window.GLSBackgroundLoading : null;
        }

        function bgTimeout(callback, delay) {
            const helper = bgLoading();
            if (typeof helper?.setTimeout === 'function') {
                return helper.setTimeout(callback, delay);
            }
            return setTimeout(callback, delay);
        }

        function advanceBufferingValue(currentValue, elapsedSteps) {
            const helper = bgLoading();
            if (typeof helper?.advanceCurve === 'function') {
                return helper.advanceCurve(currentValue, elapsedSteps, BUFFER_CURVE, 98.8);
            }
            let value = currentValue;
            let remaining = Math.min(Math.max(0, Number(elapsedSteps) || 0), 3000);
            while (remaining > 0 && value < 98.7) {
                const fraction = Math.min(1, remaining);
                let step = 0;
                for (let i = 0; i < BUFFER_CURVE.length; i++) {
                    if (value < BUFFER_CURVE[i][0]) {
                        step = BUFFER_CURVE[i][1] + Math.random() * BUFFER_CURVE[i][2];
                        break;
                    }
                }
                if (step <= 0) break;
                value = Math.min(98.8, value + step * fraction);
                remaining -= fraction;
            }
            return value;
        }

        function startBackgroundBufferRunner(callback, delayMs) {
            const helper = bgLoading();
            if (typeof helper?.createInterval === 'function') {
                return helper.createInterval(callback, delayMs);
            }
            if (!safeSetInterval) return null;
            let stopped = false;
            let lastAt = Date.now();
            const dispatch = function(fromVisibility) {
                if (stopped) return;
                const current = Date.now();
                const rawElapsed = Math.max(0, current - lastAt);
                const elapsedMs = (!fromVisibility && rawElapsed === 0) ? delayMs : rawElapsed;
                if (fromVisibility && elapsedMs <= 0) return;
                lastAt = current;
                callback({ elapsedMs, elapsedSteps: elapsedMs / delayMs, now: current, fromVisibility });
            };
            const id = safeSetInterval(function() { dispatch(false); }, delayMs);
            const onVisibility = function() { if (typeof document === 'undefined' || !document.hidden) dispatch(true); };
            const onFocus = function() { dispatch(true); };
            document?.addEventListener?.('visibilitychange', onVisibility);
            window?.addEventListener?.('focus', onFocus);
            return function() {
                if (stopped) return;
                stopped = true;
                if (safeClearInterval) safeClearInterval(id);
                document?.removeEventListener?.('visibilitychange', onVisibility);
                window?.removeEventListener?.('focus', onFocus);
            };
        }

        function setFileProgressDisplay(file, value) {
            file.currentValue = Math.max(0, Math.min(100, value));
            const displayValue = Math.floor(file.currentValue);
            file.progress.value = displayValue;
            file.progress.setAttribute('value', String(displayValue));
            file.percent.textContent = displayValue + '%';
        }

        function clearFileTimer(file) {
            if (typeof file.bufferTimer === 'function') {
                const stop = file.bufferTimer;
                file.bufferTimer = null;
                stop();
            } else if (file.bufferTimer && safeClearInterval) {
                safeClearInterval(file.bufferTimer);
                file.bufferTimer = null;
            }
        }

        function startBufferingProgress(file) {
            if (file.bufferTimer) return;
            file.bufferTimer = startBackgroundBufferRunner(function(tick) {
                if (file.row.dataset.uploadState !== 'processing') {
                    clearFileTimer(file);
                    return;
                }
                const nextValue = advanceBufferingValue(file.currentValue, tick.elapsedSteps);
                if (nextValue > file.currentValue) {
                    setFileProgressDisplay(file, nextValue);
                }
            }, BUFFER_TICK_MS);
        }

        function beginUploadFiles(form, measurable) {
            uploadFiles.forEach(function(file) {
                if (file.form !== form) return;
                clearFileTimer(file);
                file.row.dataset.uploadState = 'uploading';
                file.status.textContent = 'Uploading…';
                if (measurable) {
                    setFileProgressDisplay(file, 0);
                } else {
                    file.currentValue = 0;
                    file.progress.removeAttribute('value');
                    if (file.progress.attributes) delete file.progress.attributes.value;
                    file.percent.textContent = '—';
                }
            });
        }

        function updateUploadFiles(form, update) {
            (update.files || []).forEach(function(item) {
                const file = uploadFiles.get(form.dataset.itemId + ':' + item.field);
                if (!file || item.filename !== file.filename) return;
                const measurable = update.lengthComputable !== false && Number.isFinite(item.percent);
                const transferred = update.uploaded === true || item.state === 'uploaded';
                if (measurable) {
                    const rawPercent = Math.max(0, Math.min(100, item.percent));
                    let value;
                    if (transferred) {
                        value = Math.max(file.currentValue || 0, Math.min(88, Math.max(85, rawPercent * 0.88)));
                    } else {
                        value = Math.min(85, rawPercent);
                    }
                    setFileProgressDisplay(file, value);
                } else {
                    file.progress.removeAttribute('value');
                    if (file.progress.attributes) delete file.progress.attributes.value;
                    file.percent.textContent = '—';
                }
                file.row.dataset.uploadState = transferred ? 'processing' : (item.state === 'queued' ? 'queued' : 'uploading');
                file.status.textContent = transferred ? 'Uploaded · checking and saving…' : (item.state === 'queued' ? 'Queued' : 'Uploading…');
                if (transferred && measurable) {
                    startBufferingProgress(file);
                }
            });
        }

        function finishUploadFiles(form, state) {
            uploadFiles.forEach(function(file) {
                if (file.form !== form) return;
                clearFileTimer(file);
                file.row.dataset.uploadState = state;
                file.status.textContent = state === 'saved' ? 'Saved' : (state === 'cancelled' ? 'Upload cancelled' : 'Upload failed · save not confirmed');
                if (state === 'saved') {
                    setFileProgressDisplay(file, 100);
                }
            });
        }

        function uploadIsBlocked() {
            return uploadInProgress;
        }

        function openUploadProgress(message, forms = [], targetDocType = null) {
            if (uploadIsBlocked() || !uploadProgressModal) return false;
            prepareUploadFiles(forms, targetDocType);
            setUploadProgressMessage(message);
            uploadProgressModal.showModal();
            uploadProgressOverflow = document.documentElement.style.overflow;
            uploadInProgress = true;
            if (!releaseUploadKeepAlive && typeof bgLoading()?.keepAlive === 'function') {
                releaseUploadKeepAlive = bgLoading().keepAlive();
            }
            return true;
        }

        function closeUploadProgress() {
            if (uploadInProgress) return;
            uploadFiles.forEach(function(file) {
                clearFileTimer(file);
            });
            if (releaseUploadKeepAlive) {
                const release = releaseUploadKeepAlive;
                releaseUploadKeepAlive = null;
                release();
            }
            if (uploadProgressModal && uploadProgressModal.open) uploadProgressModal.close();
            window.GLSUploadFeedback?.hideWaitToast?.();
            if (uploadProgressOverflow !== undefined) {
                document.documentElement.style.overflow = uploadProgressOverflow;
                uploadProgressOverflow = undefined;
            }
            const status = document.getElementById('rfp-upload-progress-status');
            if (status) status.hidden = true;
            updateButtonsAndStatus();
        }

        function withTimeout(promise, ms) {
            return Promise.race([
                Promise.resolve(promise).catch(function() {}),
                new Promise(function(resolve) { bgTimeout(resolve, ms); })
            ]);
        }

        function zoneParts(input) {
            const zone = input.closest('[data-registration-drop-zone]');
            return {
                zone: zone,
                error: zone ? zone.querySelector('[data-registration-drop-error]') : null,
                status: zone ? zone.querySelector('[data-registration-drop-status]') : null
            };
        }

        function showZoneError(input, message) {
            if (message) {
                showDocumentValidationFailure(input, message);
                return;
            }
            const parts = zoneParts(input);
            if (!parts.error) return;
            parts.error.textContent = message;
            parts.error.hidden = !message;
        }

        function showZoneStatus(input, message) {
            const parts = zoneParts(input);
            if (!parts.status) return;
            parts.status.textContent = message;
            parts.status.hidden = !message;
        }

        function csrfToken(form) {
            return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                || form.querySelector('input[name="_token"]')?.value
                || '';
        }

        function validRegistrationFile(file) {
            return Boolean(file) && ALLOWED_REGISTRATION_FILE.test(file.name) && file.size <= MAX_REGISTRATION_FILE_BYTES;
        }

        function setVehicleUploadBusy(form, busy) {
            const button = form.querySelector('[data-vehicle-upload-submit]');
            if (!button) return;
            if (busy) {
                if (!button.dataset.uploadLabel) button.dataset.uploadLabel = button.textContent;
                button.disabled = true;
                button.textContent = 'Uploading documents...';
            } else if (button.dataset.uploadLabel) {
                button.textContent = button.dataset.uploadLabel;
            }
            button.setAttribute('aria-busy', busy ? 'true' : 'false');
        }

        function updateRegistrationSavedFileIcon(icon, filename) {
            if (!icon) return;
            const extension = String(filename || '').split('.').pop().toLowerCase();
            const isImage = ['jpg', 'jpeg', 'png'].includes(extension);
            const isPdf = extension === 'pdf';
            const namespace = 'http://www.w3.org/2000/svg';
            const addSvgElement = (tag, attributes) => {
                const element = document.createElementNS(namespace, tag);
                Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));
                icon.appendChild(element);
            };

            icon.replaceChildren();
            icon.dataset.attachmentType = isImage ? 'image' : (isPdf ? 'pdf' : 'attachment');
            icon.style.color = isImage ? '#7c3aed' : (isPdf ? '#dc2626' : '#64748b');
            if (isImage) {
                addSvgElement('rect', { x: '3', y: '3', width: '18', height: '18', rx: '2' });
                addSvgElement('circle', { cx: '8', cy: '8', r: '1.5' });
                addSvgElement('path', { d: 'm21 15-5-5L5 21' });
            } else if (!isPdf) {
                addSvgElement('path', { d: 'm21 11-9 9a6 6 0 0 1-8.5-8.5l10-10a4 4 0 0 1 5.7 5.7l-10 10a2 2 0 0 1-2.8-2.8l9-9' });
            } else {
                addSvgElement('path', { d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 0v6h6' });
                addSvgElement('path', { d: 'M9 18v-6h3a2 2 0 0 1 0 4H9' });
            }
        }

        function setRegistrationFieldValue(element, value) {
            const textNodes = Array.from(element.childNodes).filter(function(node) {
                return node.nodeType === Node.TEXT_NODE;
            });
            if (textNodes.length > 0) {
                textNodes[0].nodeValue = value;
                textNodes.slice(1).forEach(function(node) { node.nodeValue = ''; });
                return;
            }
            element.prepend(document.createTextNode(value));
        }

        function applyUploadedVehicleValues(values) {
            if (!values || typeof values !== 'object') return;
            ['mv_file_no', 'plate_assignment', 'address'].forEach(function(field) {
                const next = typeof values[field] === 'string' ? values[field].trim() : '';
                if (!next) return;
                document.querySelectorAll('[data-registration-field="' + field + '"]').forEach(function(el) {
                    setRegistrationFieldValue(el, next);
                    el.hidden = false;
                });
            });
        }

        function markDocumentsSaved(inputs) {
            Array.from(inputs).forEach(function(input) {
                const file = getSelectedFile(input);
                if (!file) return;
                const zone = input.closest('[data-registration-drop-zone]');
                if (zone) {
                    zone.dataset.savedFilename = file.name;
                    zone.classList.add('has-document');
                    const headingSpan = zone.querySelector('.rfp-registration-file-heading > span');
                    if (headingSpan) headingSpan.textContent = 'Uploaded';
                    const picker = zone.querySelector('[data-registration-file-picker]');
                    if (picker) picker.hidden = true;
                    const savedFile = zone.querySelector('[data-registration-saved-file]');
                    const savedFileName = savedFile?.querySelector('[data-registration-saved-file-name]');
                    const savedFileIcon = savedFile?.querySelector('[data-registration-saved-file-icon]');
                    if (savedFile) savedFile.hidden = false;
                    if (savedFileName) savedFileName.textContent = file.name;
                    updateRegistrationSavedFileIcon(savedFileIcon, file.name);
                }
                input.dataset.serverLocked = 'true';
                clearSelectedFile(input, true);
                updateStagedBadge(input, null, false);
                input.disabled = true;
                showZoneStatus(input, 'Saved: ' + file.name + '. Refresh the page to view the uploaded document.');
            });
            updateButtonsAndStatus();
        }

        function registrationCheckPassed(form) {
            const inputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
            const stagedInputs = inputs.filter(function(input) {
                return input.dataset.serverLocked !== 'true' && Boolean(getSelectedFile(input));
            });
            return stagedInputs.length > 0 && stagedInputs.every(function(input) {
                return currentCheckForInput(form, input)?.status === 'passed';
            });
        }

        function registrationPayload(form, targetDocType = null) {
            const payload = new FormData();
            payload.append('_token', csrfToken(form));
            payload.append('registration_item_id', form.dataset.itemId);
            form.querySelectorAll('input.rfp-registration-file-input').forEach(function(input) {
                if (targetDocType && input.dataset.docType !== targetDocType) return;
                const file = getSelectedFile(input);
                if (file && input.dataset.serverLocked !== 'true') payload.append(input.name, file);
            });
            return payload;
        }

        function payloadDocumentTypes(form, payload) {
            if (typeof payload?.get !== 'function') return [];
            return Array.from(form.querySelectorAll('input.rfp-registration-file-input'))
                .filter(function(input) { return Boolean(payload.get(input.name)); })
                .map(function(input) { return input.dataset.docType; });
        }

        function beginPayloadMismatchChecks(form, payload) {
            const begin = window.GLSRegistrationValidation?.beginMismatchCheck;
            if (typeof begin !== 'function') return [];
            return payloadDocumentTypes(form, payload).map(function(type) {
                return begin(type, {
                    itemId: form.dataset.itemId,
                    vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                    resetDocumentState: payload.get('validation_only') === '1' && payload.get('mismatch_acknowledged') !== '1',
                });
            }).filter(Boolean);
        }

        function endPayloadMismatchChecks(tokens) {
            const end = window.GLSRegistrationValidation?.endMismatchCheck;
            if (typeof end !== 'function') return;
            tokens.forEach(function(token) { end(token); });
        }

        function payloadMismatches(form, payload, mismatches) {
            const source = Array.isArray(mismatches) ? mismatches : [];
            const docTypes = new Set(payloadDocumentTypes(form, payload));
            if (docTypes.size !== 1) return source;
            if (source.every(function(item) { return item.document_type && docTypes.has(item.document_type); })) return source;
            return source.filter(function(item) { return !item.document_type || docTypes.has(item.document_type); })
                .map(function(item) {
                    return !item.document_type && docTypes.size === 1
                        ? { ...item, document_type: [...docTypes][0] }
                        : item;
                });
        }

        function waitForSiblingMismatchChecks(form, selfCheck) {
            return new Promise(function(resolve) {
                function poll() {
                    const siblingIsChecking = Array.from(pendingDocumentChecks).some(function(check) {
                        return check !== selfCheck && !check.cancelled && ['checking', 'review'].includes(check.status)
                            && check.docTypes.some(function(type) { return getDocumentCheck(form, type) === check; });
                    });
                    if (!siblingIsChecking) return resolve();
                    bgTimeout(poll, 80);
                }
                poll();
            });
        }

        function checkRegistrationDocuments(form, retry = false, targetDocType = null) {
            const inputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
            if (!targetDocType) {
                const stagedTypes = inputs
                    .filter(function(input) { return input.dataset.serverLocked !== 'true' && Boolean(getSelectedFile(input)); })
                    .map(function(input) { return input.dataset.docType; });
                if (!stagedTypes.length) {
                    updateButtonsAndStatus();
                    return Promise.resolve();
                }
                return Promise.all(stagedTypes.map(function(type) {
                    return checkRegistrationDocuments(form, retry, type);
                }));
            }

            const input = documentInput(form, targetDocType);
            const file = getSelectedFile(input);
            if (!input || input.dataset.serverLocked === 'true' || !file) {
                updateButtonsAndStatus();
                return Promise.resolve();
            }
            const previous = getDocumentCheck(form, targetDocType);
            if (!retry && previous && !previous.cancelled && previous.files.get(targetDocType) === file) {
                return Promise.resolve();
            }
            const check = {
                files: new Map([[targetDocType, file]]),
                docTypes: [targetDocType],
                status: 'checking',
                mismatchAcknowledged: false,
                cancelled: false,
            };
            setDocumentCheck(form, targetDocType, check);
            pendingDocumentChecks.add(check);
            updateButtonsAndStatus();

            const checkPromise = (async function() {
                if (!isCurrentDocumentCheck(form, check)) return;
                try {
                    clearValidationFailure(form, targetDocType);
                    const payload = registrationPayload(form, targetDocType);
                    payload.append('validation_only', '1');
                    const { response, result, mismatchAcknowledged, acceptedResult } = await sendRegistrationUpload(form, payload, check);
                    if (result?.cancelled !== true && !isCurrentDocumentCheck(form, check)) return;
                    if (!response || !response.ok || !result?.success || result.validated !== true) {
                        const failure = new Error(result?.message || 'The documents could not be checked. Check your connection and retry.');
                        failure.registrationResult = result;
                        throw failure;
                    }
                    check.mismatchAcknowledged = mismatchAcknowledged;
                    check.status = 'passed';
                    showZoneStatus(input, '');
                    if (acceptedResult?.accepted) {
                        // Wait until the sibling has been decided too, so a
                        // second issue appears in this same OR/CR modal.
                        await waitForSiblingMismatchChecks(form, check);
                        await autoSaveVehicle(form, acceptedResult.docType, true, acceptedResult);
                    }
                } catch (exception) {
                    if (exception.registrationResult?.cancelled !== true && !isCurrentDocumentCheck(form, check)) return;
                    check.status = exception.registrationResult?.cancelled ? 'cancelled' : 'failed';
                    if (exception.registrationResult?.cancelled) {
                        showZoneStatus(input, exception.message);
                    } else {
                        window.GLSRegistrationValidation.open(recordValidationFailure(form, exception.registrationResult, exception.message), { queueIfOpen: true });
                    }
                } finally {
                    pendingDocumentChecks.delete(check);
                    updateButtonsAndStatus();
                }
            })();
            return checkPromise;
        }

        async function sendRegistrationUpload(form, payload, check = null) {
            let acknowledged = Boolean(!check && payloadDocumentTypes(form, payload).some(function(type) {
                return getDocumentCheck(form, type)?.mismatchAcknowledged;
            }));
            if (check) acknowledged = Boolean(check.mismatchAcknowledged);
            if (acknowledged) payload.set('mismatch_acknowledged', '1');
            let acceptedResult = null;
            const headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrfToken(form) };
            for (let attempt = 0; attempt < 2; attempt++) {
                let response = null;
                const mismatchChecks = beginPayloadMismatchChecks(form, payload);
                let mismatchChecksFinished = false;
                const finishMismatchChecks = function() {
                    if (mismatchChecksFinished) return;
                    mismatchChecksFinished = true;
                    endPayloadMismatchChecks(mismatchChecks);
                };
                try {
                    if (check) {
                        response = await fetch(form.action, { method: 'POST', body: payload, credentials: 'same-origin', headers });
                    } else {
                        const transport = window.GLSRegistrationUpload;
                        const measurable = typeof transport?.send === 'function' && (typeof transport.supported !== 'function' || transport.supported());
                        beginUploadFiles(form, measurable);
                        const currentAttempt = {};
                        uploadAttempts.set(form, currentAttempt);
                        if (measurable) {
                            response = await transport.send(form.action, payload, { headers, onProgress(update) {
                                if (uploadAttempts.get(form) === currentAttempt) updateUploadFiles(form, update);
                            } });
                        } else {
                            response = await fetch(form.action, { method: 'POST', body: payload, credentials: 'same-origin', headers });
                        }
                        uploadAttempts.delete(form);
                    }
                } catch (error) {
                    uploadAttempts.delete(form);
                    finishMismatchChecks();
                    throw error;
                }

                let result = null;
                try { result = await response.json(); } catch (ignore) { finishMismatchChecks(); }
                if (check && !isCurrentDocumentCheck(form, check)) {
                    finishMismatchChecks();
                    return { response, result, mismatchAcknowledged: false, acceptedResult: null };
                }
                const currentMismatches = payloadMismatches(form, payload, result?.mismatches);
                if (response.ok || acknowledged || result?.mismatch_required !== true || !currentMismatches.length || attempt === 1) {
                    finishMismatchChecks();
                    return { response, result, mismatchAcknowledged: acknowledged, acceptedResult };
                }

                if (check) {
                    // The server has finished comparing this document. Keep
                    // the review pending, but stop the loading animation.
                    check.status = 'review';
                    updateButtonsAndStatus();
                }

                if (!check && uploadProgressModal.open) uploadProgressModal.close();
                let accepted;
                try {
                    const context = {
                        itemId: form.dataset.itemId,
                        vehicleCs: form.dataset.vehicleCs,
                        vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                        filenames: {
                            official_receipt: getSelectedFile(documentInput(form, 'official_receipt'))?.name || '',
                            certificate_of_registration: getSelectedFile(documentInput(form, 'certificate_of_registration'))?.name || ''
                        }
                    };
                    const decision = window.GLSRegistrationValidation?.requestMismatchConfirmation
                        ? window.GLSRegistrationValidation.requestMismatchConfirmation(currentMismatches, context)
                        : Promise.resolve(false);
                    finishMismatchChecks();
                    accepted = await decision;
                } finally {
                    finishMismatchChecks();
                    if (!check && !uploadProgressModal.open) uploadProgressModal.showModal();
                }

                const isAccepted = accepted === true || (accepted && accepted.accepted === true);
                if (!isAccepted || window.GLSLoading?.leaving) {
                    const cancelledDocType = (accepted && typeof accepted === 'object' && accepted.docType) ? accepted.docType : null;
                    return {
                        response,
                        result: {
                            ...result,
                            cancelled: true,
                            cancelledDocType,
                            mismatches: currentMismatches,
                            message: 'Upload cancelled. Cancel the selection or choose a different file.'
                        },
                        mismatchAcknowledged: false,
                        acceptedResult: null
                    };
                }
                if (check && !isCurrentDocumentCheck(form, check)) {
                    return { response, result, mismatchAcknowledged: false, acceptedResult: null };
                }
                acknowledged = true;
                acceptedResult = typeof accepted === 'object'
                    ? accepted
                    : { accepted: true, docType: payloadDocumentTypes(form, payload)[0] };
                payload.set('mismatch_acknowledged', '1');
                if (acceptedResult.docType && typeof payload.delete === 'function') {
                    form.querySelectorAll('input.rfp-registration-file-input').forEach(function(input) {
                        if (input.dataset.docType !== acceptedResult.docType) {
                            payload.delete(input.name);
                        }
                    });
                }
            }
            return { response: null, result: null, mismatchAcknowledged: acknowledged, acceptedResult };
        }

        function queueAcceptedAutoSave(form, docType) {
            if (!docType) {
                form.dataset.autoSaveQueued = 'true';
                return;
            }
            const queued = new Set((form.dataset.autoSaveQueuedDocTypes || '').split(',').filter(Boolean));
            queued.add(docType);
            form.dataset.autoSaveQueuedDocTypes = [...queued].join(',');
            form.dataset.autoSaveQueued = 'true';
        }

        function takeQueuedAcceptedAutoSave(form) {
            const queued = (form.dataset.autoSaveQueuedDocTypes || '').split(',').filter(Boolean);
            delete form.dataset.autoSaveQueuedDocTypes;
            const queuedAll = form.dataset.autoSaveQueued === 'true' && queued.length === 0;
            form.dataset.autoSaveQueued = 'false';
            return { docType: queued.shift() || null, queuedAll, remaining: queued };
        }

        async function autoSaveVehicle(form, acceptedDocType = null, bypassCheck = false, initialAcceptedResult = null) {
            if (form.dataset.autoSaving === 'true') {
                // A second acceptance can happen while its sibling is being
                // saved. Keep that document in the queue instead of losing it.
                queueAcceptedAutoSave(form, acceptedDocType);
                return true;
            }
            if (uploadIsBlocked() || (!bypassCheck && pendingDocumentChecks.size > 0)) return false;
            if (!bypassCheck && !registrationCheckPassed(form)) return false;

            const inputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
            const selected = inputs.filter(function(input) {
                if (acceptedDocType && input.dataset.docType !== acceptedDocType) return false;
                return input.dataset.serverLocked !== 'true' && Boolean(getSelectedFile(input));
            });
            if (!selected.length) return false;

            if (typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
                window.GLSRegistrationValidation.open(recordValidationFailure(form, null,
                    'Your browser cannot save automatically. Use a modern browser to upload.'));
                return false;
            }

            const itemId = form.dataset.itemId;
            clearValidationFailure(form);
            const payload = registrationPayload(form, acceptedDocType);
            if (bypassCheck || payloadDocumentTypes(form, payload).some(function(type) {
                return getDocumentCheck(form, type)?.mismatchAcknowledged;
            })) {
                payload.set('mismatch_acknowledged', '1');
            }

            if (!openUploadProgress('Uploading documents for ' + (form.dataset.vehicleCs || 'this vehicle') + '...', [form], acceptedDocType)) return false;

            form.dataset.autoSaving = 'true';
            autoSavesInFlight.add(form);
            setVehicleUploadBusy(form, true);
            selected.forEach(function(input) {
                const file = getSelectedFile(input);
                input.disabled = true;
                const parts = zoneParts(input);
                if (parts.zone) parts.zone.setAttribute('aria-busy', 'true');
                showZoneError(input, '');
                showZoneStatus(input, 'Saving ' + (file ? file.name : 'document') + '…');
            });

            let saved = false;
            let failureEntry = null;
            let acceptedResult = initialAcceptedResult;
            try {
                const uploadData = await sendRegistrationUpload(form, payload);
                const response = uploadData.response;
                const result = uploadData.result;
                if (uploadData.acceptedResult) acceptedResult = uploadData.acceptedResult;
                if (!response || !response.ok || !result || !result.success) {
                    if (result?.cancelled) {
                        finishUploadFiles(form, 'cancelled');
                        return false;
                    }
                    finishUploadFiles(form, 'failed');
                    const failure = new Error((result && result.message) || 'The documents could not be saved. Check your connection and try again.');
                    failure.registrationResult = result;
                    throw failure;
                }
                finishUploadFiles(form, 'saved');
                const savedInputs = acceptedResult?.accepted && acceptedResult.docType
                    ? selected.filter(function(input) { return input.dataset.docType === acceptedResult.docType; })
                    : selected;
                await withTimeout(Promise.all(savedInputs.map(function(input) {
                    return removeFileFromIndexedDB(itemId, input.dataset.docType);
                })), 3000);
                markDocumentsSaved(savedInputs);
                applyUploadedVehicleValues(result.values);
                saved = true;
            } catch (exception) {
                failureEntry = recordValidationFailure(form, exception.registrationResult, exception.message);
            } finally {
                form.dataset.autoSaving = 'false';
                autoSavesInFlight.delete(form);
                setVehicleUploadBusy(form, false);
                selected.forEach(function(input) {
                    if (!saved || (acceptedResult?.accepted && acceptedResult.docType && input.dataset.docType !== acceptedResult.docType)) {
                        input.disabled = Boolean(getSelectedFile(input)) || input.dataset.serverLocked === 'true';
                    }
                    const parts = zoneParts(input);
                    if (parts.zone) parts.zone.setAttribute('aria-busy', 'false');
                });
                uploadInProgress = false;
                closeUploadProgress();
                updateButtonsAndStatus();
                if (failureEntry) {
                    window.GLSRegistrationValidation.open(failureEntry, { queueIfOpen: true });
                }
                if (saved) reloadAfterAutoSave = itemId;

                let restarted = false;
                if (form.dataset.autoSaveQueued === 'true') {
                    const queued = takeQueuedAcceptedAutoSave(form);
                    if (queued.remaining.length) {
                        form.dataset.autoSaveQueuedDocTypes = queued.remaining.join(',');
                        form.dataset.autoSaveQueued = 'true';
                    }
                    if (saved) restarted = await autoSaveVehicle(form, queued.docType, Boolean(queued.docType));
                }
                const hasPendingFiles = Array.from(form.querySelectorAll('input.rfp-registration-file-input')).some(function(input) {
                    return input.dataset.serverLocked !== 'true' && Boolean(getSelectedFile(input));
                });
                if (!restarted && reloadAfterAutoSave && autoSavesInFlight.size === 0
                    && validationFailures.size === 0 && !hasPendingFiles) {
                    await new Promise(function(resolve) { bgTimeout(resolve, 600); });
                    if (window.GLSLoading?.leaving) return;
                    try {
                        history.replaceState(null, '', window.location.pathname + window.location.search + '#vehicle-registration-' + reloadAfterAutoSave);
                    } catch (ignore) {}
                    window.GLSViewSnap?.remember?.('#vehicle-registration-' + reloadAfterAutoSave, { block: 'start' });
                    window.location.reload();
                }
            }
            return saved;
        }

        function uploadDocuments(form) {
            return autoSaveVehicle(form);
        }

        async function handleFileSelection(input, explicitFiles) {
            if (input.dataset.clearing === 'true') {
                return;
            }
            if (input.dataset.serverLocked === 'true') {
                showZoneError(input, 'This document is already uploaded. Choose Undo first, then drop or choose its replacement.');
                return;
            }

            clearValidationFailure(input.closest('form'), input.dataset.docType);
            clearDocumentChecks(input.closest('form'), input.dataset.docType);
            showZoneError(input, '');

            const itemId = input.dataset.itemId;
            const docType = input.dataset.docType;
            const files = explicitFiles || input.files;

            if (files && files.length > 0) {
                if (files.length !== 1 || !validRegistrationFile(files[0])) {
                    const message = files.length !== 1
                        ? 'Drop one document at a time into the matching OR or CR box.'
                        : 'Choose one PDF, JPG, JPEG or PNG file, no larger than 10 MB.';
                    clearSelectedFile(input);
                    updateStagedBadge(input, null, false);
                    updateButtonsAndStatus();
                    showDocumentValidationFailure(input, message, files[0]);
                    await withTimeout(removeFileFromIndexedDB(itemId, docType), 3000);
                    return;
                }
                const file = files[0];
                input._droppedFile = file;
                updateStagedBadge(input, file, false);
                updateButtonsAndStatus();
                await Promise.all([
                    withTimeout(saveFileToIndexedDB(itemId, docType, file), 3000),
                    checkRegistrationDocuments(input.closest('form'), false, docType)
                ]);
                return;
            }

            clearSelectedFile(input);
            updateStagedBadge(input, null, false);
            updateButtonsAndStatus();
            await withTimeout(removeFileFromIndexedDB(itemId, docType), 3000);
        }

        function setupListeners() {
            const scope = importedRegistrationScope();
            const fileInputs = scope.querySelectorAll('.rfp-registration-file-input');
            fileInputs.forEach(function(input) {
                if (input.dataset.dropBound === 'true') return;
                input.dataset.dropBound = 'true';

                input.addEventListener('change', function() {
                    handleFileSelection(this, this.files);
                });

                const dropZone = input.closest('[data-registration-drop-zone]');
                if (!dropZone) return;

                let dragDepth = 0;

                dropZone.addEventListener('dragenter', function(event) {
                    event.preventDefault();
                    dragDepth++;
                    if (!input.disabled) dropZone.classList.add('is-dragging');
                });
                dropZone.addEventListener('dragover', function(event) {
                    event.preventDefault();
                    if (event.dataTransfer) event.dataTransfer.dropEffect = input.disabled ? 'none' : 'copy';
                    if (!input.disabled) dropZone.classList.add('is-dragging');
                });
                dropZone.addEventListener('dragleave', function(event) {
                    event.preventDefault();
                    if (--dragDepth <= 0) {
                        dragDepth = 0;
                        dropZone.classList.remove('is-dragging');
                    }
                });
                dropZone.addEventListener('drop', function(event) {
                    event.preventDefault();
                    event.stopPropagation();
                    dragDepth = 0;
                    dropZone.classList.remove('is-dragging');

                    if (input.disabled) {
                        const form = input.closest('form.rfp-registration-upload');
                        if (form && form.dataset.autoSaving === 'true') {
                            showZoneError(input, 'Please wait for the current document to finish saving.');
                        } else if (input.dataset.stagedLocked === 'true') {
                            showZoneError(input, 'This document is already selected. Choose Undo first, then drop or choose its replacement.');
                        } else {
                            showZoneError(input, 'This document is already uploaded. Choose Undo first, then drop or choose its replacement.');
                        }
                        return;
                    }

                    const files = event.dataTransfer ? event.dataTransfer.files : null;
                    if (!files || !files.length) return;
                    if (files.length !== 1) {
                        showDocumentValidationFailure(input, 'Drop one document at a time into the matching OR or CR box.', files[0]);
                        return;
                    }

                    const file = files[0];
                    if (!validRegistrationFile(file)) {
                        showDocumentValidationFailure(input, 'Choose one PDF, JPG, JPEG or PNG file, no larger than 10 MB.', file);
                        return;
                    }

                    assignFileToInput(input, file, files);
                    handleFileSelection(input, [file]);
                });
            });

            // Prevent global outside drops from opening in browser
            if (!document.documentElement.dataset.importedGlobalDropBound) {
                document.documentElement.dataset.importedGlobalDropBound = 'true';
                ['dragover', 'drop'].forEach(function(type) {
                    document.addEventListener(type, function(event) { event.preventDefault(); });
                });
            }

            const form = scope.querySelector('form.rfp-registration-upload');
            scope.querySelectorAll('[data-registration-cancelled-history]').forEach(function(btn) {
                if (btn.dataset.historyBound === 'true') return;
                btn.dataset.historyBound = 'true';
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    const itemId = btn.dataset.itemId || form?.dataset.itemId || 'global';
                    if (window.GLSRegistrationValidation?.showCancelledHistory) {
                        window.GLSRegistrationValidation.showCancelledHistory(itemId);
                    }
                });
            });

            window.addEventListener('registration:cancelled-history-updated', function() {
                updateButtonsAndStatus();
            });

            if (form && form.dataset.submitBound !== 'true') {
                form.dataset.submitBound = 'true';
                form.querySelector('[data-registration-check-retry]')?.addEventListener('click', function() {
                    if (!uploadIsBlocked() && pendingDocumentChecks.size === 0) checkRegistrationDocuments(form, true);
                });
                form.addEventListener('submit', function(e) {
                    e.preventDefault();
                    if (uploadIsBlocked() || pendingDocumentChecks.size > 0 || !registrationCheckPassed(form)) return;
                    uploadDocuments(form);
                });
                const handledCancelEvents = new WeakSet();
                const handleCancelFile = async function(e) {
                    if (e && handledCancelEvents.has(e)) return;
                    if (e) handledCancelEvents.add(e);
                    const docType = e?.detail?.docType;
                    if (!docType) return;
                    const eventItemId = e?.detail?.itemId;
                    if (eventItemId && String(eventItemId) !== 'global' && String(eventItemId) !== String(form.dataset.itemId)) return;
                    if (String(eventItemId) === 'global') return;
                    const input = form.querySelector('input.rfp-registration-file-input[data-doc-type="' + docType + '"]');
                    if (!input || input.dataset.serverLocked === 'true') return;
                    clearValidationFailure(form, docType);
                    updateDropZoneLockState(input, false);
                    clearSelectedFile(input);
                    showZoneError(input, '');
                    showZoneStatus(input, '');
                    input.parentNode.querySelector('.rfp-staged-file-info')?.remove();
                    updateButtonsAndStatus();
                    await withTimeout(removeFileFromIndexedDB(input.dataset.itemId, input.dataset.docType), 3000);
                };
                document.addEventListener('registration:cancel-file', handleCancelFile);
                window.addEventListener('registration:cancel-file', handleCancelFile);

                const importedSaveAllBtn = scope.querySelector('[data-imported-save-all-btn]') || document.getElementById('imported-banner-save-all-btn');
                if (importedSaveAllBtn && importedSaveAllBtn.dataset.saveAllBound !== 'true') {
                    importedSaveAllBtn.dataset.saveAllBound = 'true';
                    importedSaveAllBtn.addEventListener('click', function() {
                        if (uploadIsBlocked() || pendingDocumentChecks.size > 0 || !registrationCheckPassed(form)) return;
                        uploadDocuments(form);
                    });
                }

                const importedClearAllBtn = scope.querySelector('[data-imported-clear-all-btn]') || document.getElementById('imported-clear-all-drafts-btn');
                if (importedClearAllBtn && importedClearAllBtn.dataset.clearAllBound !== 'true') {
                    importedClearAllBtn.dataset.clearAllBound = 'true';
                    importedClearAllBtn.addEventListener('click', async function() {
                        if (uploadIsBlocked()) return;
                        if (window.GLSDialog?.confirm) {
                            const confirmed = await window.GLSDialog.confirm(
                                'Are you sure you want to clear all staged attachments?',
                                { title: 'Clear staged attachments', confirmText: 'Clear attachments', tone: 'danger' }
                            );
                            if (!confirmed) return;
                        }
                        const unlocked = Array.from(form.querySelectorAll('input.rfp-registration-file-input')).filter(function(inp) {
                            return inp.dataset.serverLocked !== 'true';
                        });
                        for (const inp of unlocked) {
                            clearValidationFailure(form, inp.dataset.docType);
                            clearDocumentChecks(form, inp.dataset.docType);
                            updateDropZoneLockState(inp, false);
                            clearSelectedFile(inp);
                            showZoneError(inp, '');
                            showZoneStatus(inp, '');
                            inp.parentNode?.querySelector('.rfp-staged-file-info')?.remove();
                            await withTimeout(removeFileFromIndexedDB(inp.dataset.itemId, inp.dataset.docType), 3000);
                        }
                        updateButtonsAndStatus();
                    });
                }
            }

            const identityToggle = scope.querySelector('[data-imported-identity-toggle]');
            const identity = identityToggle ? document.getElementById(identityToggle.getAttribute('aria-controls')) : null;
            if (identityToggle && identity && identityToggle.dataset.toggleBound !== 'true') {
                identityToggle.dataset.toggleBound = 'true';
                identityToggle.addEventListener('click', function() {
                    const expanded = identityToggle.getAttribute('aria-expanded') === 'true';
                    identity.hidden = expanded;
                    identityToggle.setAttribute('aria-expanded', String(!expanded));
                    identityToggle.setAttribute('aria-label', expanded ? 'Expand vehicle information' : 'Minimize vehicle information');
                    identityToggle.title = expanded ? 'Expand vehicle information' : 'Minimize vehicle information';
                    const iconMin = identityToggle.querySelector('.rfp-icon-minimize');
                    const iconExp = identityToggle.querySelector('.rfp-icon-expand');
                    if (iconMin) iconMin.style.display = expanded ? 'none' : '';
                    if (iconExp) iconExp.style.display = expanded ? '' : 'none';
                    if (!expanded) {
                        window.GLSViewSnap?.snap?.(identity.closest('.rfp-registration-vehicle') || identity, { block: 'nearest' });
                    }
                });
            }
        }

        let draftsRestored = false;
        let initialErrorsShown = false;
        function init() {
            setupListeners();
            updateButtonsAndStatus();
            const initialErrors = document.getElementById('rfp-registration-initial-errors');
            if (initialErrors && !initialErrorsShown) {
                initialErrorsShown = true;
                const initial = JSON.parse(initialErrors.textContent);
                const form = importedRegistrationScope().querySelector('form.rfp-registration-upload');
                if (form && String(form.dataset.itemId) === String(initial.itemId)) window.GLSRegistrationValidation.open(recordValidationFailure(form, initial, 'The documents could not be saved.'));
            }
            if (!draftsRestored) {
                draftsRestored = true;
                restoreFilesFromIndexedDB();
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init, { once: true });
        } else {
            init();
        }
    })();
    </script>
    @endif
@endif
