@php
    $colStage = $column['stage'];
    $colSuffix = $isParallelMultiStage ? '-'.$colStage : '';
    $colTitle = $column['title'];
    $colStepInfo = $column['step'];
    $colState = $receivingStages->state($record, $colStage);
    $colSaved = $receivingStages->saved($record, $colStage);
    $colForm = $receivingStages->formForStage($record, $colStage);
    $colUndoLocked = false;
    $colReceivedBy = $colState['dealer_received_by'] ?? 'customer';
    $colHasRequiredDocs = $receivingStages->hasRequiredDocuments($record, $colStage);
    $colIsPlateStage = $colStage === 'plate';
    $colDocScopedAvailable = $record->usesDocumentScopedTransmittal()
        ? (bool) ($colStepInfo['available'] ?? ($colForm?->isTransmitted() ?? false))
        : null;
    $colLegacyPlateAvailable = $record->hasPhysicalPlateTransmitted();
    $colStageAvailable = $colDocScopedAvailable !== null ? $colDocScopedAvailable : (!$colIsPlateStage || $colLegacyPlateAvailable);
    $colBaseEligible = (bool) ($canViewDealerReceiptDocuments && auth()->user()->can('upload-dealer-receipt-documents') && $isVehicleReceiptEligible);
    $colCanAccessStep1 = $colBaseEligible && $receivingTimelineReady && $colStageAvailable;
    $colCanConfirmReceipt = (bool) ($dealerReceiptConfirmation['can_confirm'] ?? false) && $receivingTimelineReady && $colStageAvailable;
    $colCanReceivePlate = $record->usesDocumentScopedTransmittal()
        ? (bool) ($receivingStages->stageItems($record, $colStage)['received_plate'] ?? false)
        : ((bool) ($dealerReceiptConfirmation['can_receive_plate'] ?? $record->canDealerReceivePhysicalPlate()) && !in_array($colStage, ['or_cr', 'original_cr'], true));
    $colPlateFollowUpUnlocked = !$isParallelMultiStage
        && $record->canConfirmFollowUpPhysicalPlateReceipt()
        && $colCanConfirmReceipt
        && $colCanAccessStep1
        && !in_array($colStage, ['or_cr', 'original_cr'], true);
    $colStep1Locked = $isCustomerReceivingOperator && !$colCanAccessStep1;
    $colChecklistLocked = $colStep1Locked || !$colCanConfirmReceipt;
    $colStageDocs = $receivingStages->documents($record, $colStage);
    $colAuthDoc = $colStageDocs->firstWhere('document_type', $receivingStages->documentType(\App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER, $colStage));
    $colSignedDoc = $colStageDocs->firstWhere('document_type', $receivingStages->documentType(\App\Models\DealerReceiptDocument::SIGNED_RECEIPT, $colStage));
    $colHasAuth = (bool) $colAuthDoc;
    $colHasSigned = (bool) $colSignedDoc;
    $colStep1Complete = $colStage === 'or_cr' ? $record->dealerOrCrReceiptComplete() : $record->dealerReceiptComplete();
    $colStep2Complete = $colReceivedBy === 'customer' || ($colReceivedBy === 'representative' && $colHasAuth);
    $colStep3Complete = $colHasSigned;
    $colReceivingFormId = 'dealer-receiving-form-'.$record->id.$colSuffix;
    $colRadioName = 'dealer_received_by_toggle'.$colSuffix;
    $colAuthInputId = 'dealer-receipt-authorization_letter'.$colSuffix;
    $colAuthHelpId = 'dealer-receipt-help-authorization_letter'.$colSuffix;
    $colSignedInputId = 'dealer-receipt-signed_receipt'.$colSuffix;
    $colSignedHelpId = 'dealer-receipt-help-signed_receipt'.$colSuffix;
    $colRemarksId = 'dealer-receipt-remarks-'.$record->id.$colSuffix;
@endphp

<div class="dealer-receiving-stage-column"
     data-dealer-receiving-column
     data-transmittal-stage="{{ $colStage }}"
     data-received-by="{{ $colReceivedBy }}"
     data-has-required-docs="{{ $colHasRequiredDocs ? 'true' : 'false' }}"
     data-saved="{{ $colSaved ? 'true' : 'false' }}"
     data-eligible="{{ $colCanAccessStep1 ? 'true' : 'false' }}"
     data-can-confirm="{{ $colCanConfirmReceipt ? 'true' : 'false' }}"
     data-can-receive-plate="{{ $colCanReceivePlate ? 'true' : 'false' }}"
     data-plate-follow-up="{{ $colPlateFollowUpUnlocked ? 'true' : 'false' }}"
     data-step-1-locked="{{ $colStep1Locked ? 'true' : 'false' }}"
     @if($colSaved) hidden style="display:none;" @endif>

    {{-- STEP 1: Physical Checklist --}}
    @if($dealerReceiptConfirmation)
        <div @class(['dealer-step-card dealer-step-1-card', 'is-locked is-undone-locked' => $colChecklistLocked, 'is-unlocked' => !$colChecklistLocked && !$stageChecklistReadOnly, 'is-readonly' => $stageChecklistReadOnly]) data-dealer-step="1" @if($stageChecklistReadOnly) hidden style="display:none;" @endif>
            <div class="dealer-step-header">
                <div class="dealer-step-badge-title">
                    @if($isParallelMultiStage && filled($colTitle))
                        <h4 class="dealer-step-title">{{ $colTitle }}</h4>
                    @endif
                </div>
                
            </div>

            @if($colStep1Locked)
                <div class="dealer-lock-message" style="margin-bottom: 16px;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    <div>
                        <strong>Step 1 Locked (Awaiting Transmittal or Registration Incomplete)</strong>
                        <p>Awaiting signed LTO transmittal.</p>
                    </div>
                </div>
            @endif

            @include('components.dealer-receipt-checklist', [
                'confirmation' => [
                    ...$dealerReceiptConfirmation,
                    'can_confirm' => $colCanConfirmReceipt,
                    'can_receive_plate' => $colCanReceivePlate,
                ],
                'dealerReceiptLocked' => $dealerReceiptLocked,
                'dealerStep1Locked' => $colStep1Locked,
                'dealerReceiptSaved' => $colSaved,
                'hasRequiredDocs' => $colHasRequiredDocs,
                'receiptStage' => $colStage,
                'transmittalStage' => $colStage,
                'receiptStageState' => $colState,
                'receiptForm' => $colForm,
                'selectedDealerStep' => $colStepInfo,
                'receivedBy' => $colReceivedBy,
                'plateFollowUpUnlocked' => $colPlateFollowUpUnlocked,
                'receivingFormId' => $colReceivingFormId,
                'checkboxIdSuffix' => $colSuffix,
            ])
        </div>
    @endif

    {{-- STEP 2: Documents to be received by: --}}
    <div class="dealer-step-card dealer-step-2-card {{ $colStep1Locked ? 'is-locked is-undone-locked' : '' }}" data-dealer-step="2" @if($isParallelMultiStage && ($defaultCombineRecipient ?? false)) hidden style="display: none;" @endif>
        <div class="dealer-step-header">
            <div class="dealer-step-badge-title">
                <div>
                    <h4 class="dealer-step-title">Documents to be received by:{{ $isParallelMultiStage && filled($colTitle) ? ' ('.$colTitle.')' : '' }}</h4>
                </div>
            </div>
            <div class="dealer-step-header-actions" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                @if($isParallelMultiStage && ($visibleReceivingColumnsCount ?? 0) > 1)
                    <label class="dealer-combine-recipient-toggle" for="dealer-combine-recipient-switch-split-{{ $colStage }}">
                        <input type="checkbox" id="dealer-combine-recipient-switch-split-{{ $colStage }}" data-combine-recipient-switch @checked($defaultCombineRecipient ?? false)>
                        <span class="dealer-combine-switch-track" aria-hidden="true"><span class="dealer-combine-switch-thumb"></span></span>
                        <span class="dealer-combine-switch-label">Both</span>
                    </label>
                @endif
                
            </div>
        </div>

        {{-- Recipient Choice: Customer vs Representative --}}
        <div class="dealer-recipient-selection-block">
            <label class="dealer-recipient-selection-label">
                <span>Documents to be received by:</span>
            </label>
            <div class="dealer-recipient-choices" role="radiogroup" aria-label="Documents to be received by{{ $isParallelMultiStage && filled($colTitle) ? ' for '.$colTitle : '' }}">
                <label class="dealer-recipient-choice-btn {{ ($colReceivedBy === 'customer') ? 'is-selected' : '' }}" data-recipient-label="customer">
                    <input type="radio" name="{{ $colRadioName }}" data-recipient-radio value="customer" @checked(($colReceivedBy === 'customer')) @disabled($colSaved || !$colCanAccessStep1 || !$isCustomerReceivingOperator)>
                    <span class="dealer-choice-details">
                        <span class="dealer-choice-title">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                            Customer
                        </span>
                    </span>
                </label>

                <label class="dealer-recipient-choice-btn {{ ($colReceivedBy === 'representative') ? 'is-selected' : '' }}" data-recipient-label="representative">
                    <input type="radio" name="{{ $colRadioName }}" data-recipient-radio value="representative" @checked(($colReceivedBy === 'representative')) @disabled($colSaved || !$colCanAccessStep1 || !$isCustomerReceivingOperator)>
                    <span class="dealer-choice-details">
                        <span class="dealer-choice-title">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                            Representative
                        </span>
                    </span>
                </label>
            </div>
        </div>

        {{-- Authorization Letter Upload Card (Only needed if Representative) --}}
        @php
            $colAuthHidden = ($colReceivedBy === 'customer');
        @endphp
        <div class="dealer-receipt-document-grid">
            <div class="dealer-receipt-document {{ $colAuthDoc ? 'rfp-registration-file has-document' : '' }} {{ $colAuthHidden ? 'is-hidden-by-recipient' : '' }}"
                 data-dealer-receipt-document
                 data-document-type="{{ \App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER }}"
                 data-saved="{{ $colAuthDoc ? 'true' : 'false' }}"
                 data-receiving-locked="{{ $colSaved ? 'true' : 'false' }}"
                 @if($colAuthHidden) style="display: none;" @endif>
                @if($colAuthDoc)
                    <div class="rfp-registration-file-heading">
                        <strong>Authorization letter</strong>
                        <span data-auth-badge>Uploaded</span>
                    </div>
                    <div class="rfp-registration-file-row">
                        @if($canPreviewCustomerReceipt)
                            <a href="{{ route('lto.receipt-documents.preview', [$record, $colAuthDoc]) }}" class="rfp-registration-download dealer-receipt-doc-preview-trigger"
                               data-preview-url="{{ route('lto.receipt-documents.preview', [$record, $colAuthDoc]) }}"
                               data-download-url="{{ route('lto.receipt-documents.download', [$record, $colAuthDoc]) }}"
                               data-doc-title="Authorization letter{{ $isParallelMultiStage && filled($colTitle) ? ' ('.$colTitle.')' : '' }}" data-filename="{{ $colAuthDoc->original_name }}"
                               data-mime="{{ $colAuthDoc->mime_type }}"
                               data-doc-vehicle="CS #{{ $record->cs_no }}"
                               data-audit="Uploaded {{ $colAuthDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT"
                               data-loading-skip aria-haspopup="dialog" aria-controls="dealer-receipt-document-viewer-modal"
                               title="Click to view {{ $colAuthDoc->original_name }} in modal">
                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                <x-attachment-icon :filename="$colAuthDoc->original_name" :mime="$colAuthDoc->mime_type" />
                                <span class="rfp-doc-filename-text">{{ $colAuthDoc->original_name }}</span>
                            </a>
                        @else
                            <a href="{{ route('lto.receipt-documents.download', [$record, $colAuthDoc]) }}" class="rfp-registration-download" data-loading-skip>
                                <x-attachment-icon :filename="$colAuthDoc->original_name" :mime="$colAuthDoc->mime_type" />
                                <span class="rfp-doc-filename-text">{{ $colAuthDoc->original_name }}</span>
                            </a>
                        @endif
                        <a href="{{ route('lto.receipt-documents.download', [$record, $colAuthDoc]) }}" data-loading-skip
                           class="rfp-direct-download-icon"
                           title="Download {{ $colAuthDoc->original_name }} directly"
                           aria-label="Download {{ $colAuthDoc->original_name }} directly">
                            <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                        </a>
                        @if($colCanAccessStep1)
                            <button type="submit" form="undo-dealer-receipt-document-{{ $colAuthDoc->id }}" class="btn btn-secondary btn-sm" style="flex-shrink:0;" aria-label="Undo upload of Authorization letter" @disabled($colSaved || !$colCanAccessStep1)>Undo</button>
                        @elseif(auth()->user()->can('administer-processing-records'))
                            <form method="POST" action="{{ route('lto.admin.undo-dealer-receipt-document', [$record, $colAuthDoc]) }}" style="margin:0;flex-shrink:0;"
                                data-confirm="Undo uploaded Authorization letter ({{ $colAuthDoc->original_name }}) for CS #{{ $record->cs_no }}?"
                                data-confirm-title="Undo Uploaded Authorization Letter?"
                                data-confirm-accept="Undo upload"
                                data-confirm-tone="warning"
                                data-confirm-password>
                                @csrf
                                <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                            </form>
                        @endif
                    </div>
                    <p class="rfp-hint">{{ $colAuthDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                @else
                    <div class="dealer-doc-header">
                        <h4>Authorization letter</h4>
                        <span class="dealer-receipt-required-badge" data-auth-badge>Required for Representative</span>
                    </div>
                    <p class="dealer-receipt-document-empty">No document uploaded.</p>
                @endif

                @if(!$colCanAccessStep1)
                    @if($colAuthDoc)
                        @unless(auth()->user()->can('administer-processing-records'))
                            <p class="dealer-receipt-document-locked">{{ auth()->user()->isCentralAdmin() ? 'Uploaded by the dealer; Central Admin access is view-only.' : '' }}</p>
                        @endunless
                    @else
                        <p class="dealer-receipt-document-empty">{{ (auth()->user()->isCentralAdmin() || auth()->user()->can('administer-processing-records')) ? 'Not uploaded.' : 'Awaiting signed LTO transmittal.' }}</p>
                    @endif
                @else
                    @unless($colAuthDoc)
                    <form method="POST" action="{{ route('lto.receipt-documents.upload', $record) }}" enctype="multipart/form-data" data-dealer-receipt-upload>
                        @csrf
                        <input type="hidden" name="transmittal_stage" value="{{ $colStage }}">
                        @if(!empty($navFrom))
                            <input type="hidden" name="from" value="{{ $navFrom }}">
                        @endif
                        @if(request()->boolean('modal'))
                            <input type="hidden" name="modal" value="1">
                        @endif
                        <input type="hidden" name="document_type" value="{{ \App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER }}">
                        <input type="hidden" name="dealer_received_by" value="{{ $colReceivedBy }}" data-form-received-by>
                        <fieldset class="dealer-receipt-upload-fields" @disabled($colSaved || !$colCanAccessStep1)>
                            <legend class="dealer-receipt-sr-only">Upload Authorization letter</legend>
                            <label for="{{ $colAuthInputId }}" class="dealer-receipt-drop-zone" data-dealer-receipt-drop-zone>
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                                <strong data-dealer-receipt-file-name>Drag and drop a document</strong>
                                <span data-dealer-receipt-file-hint>or choose a file</span>
                                <span class="dealer-receipt-drop-meta" id="{{ $colAuthHelpId }}">PDF, JPG or PNG · Up to 10 MB</span>
                                <input type="file" name="document" id="{{ $colAuthInputId }}" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Choose authorization letter" aria-describedby="{{ $colAuthHelpId }}" required @disabled($colSaved || !$colCanAccessStep1)>
                            </label>
                        </fieldset>
                        <div class="dealer-receipt-upload-actions">
                            <button type="submit" class="btn btn-primary btn-sm" data-dealer-receipt-upload-button @disabled($colSaved || !$colCanAccessStep1)>Upload document</button>
                            <button type="button" class="btn btn-secondary btn-sm" data-dealer-receipt-clear aria-label="Undo selected authorization letter" hidden>Undo</button>
                        </div>
                        <p class="dealer-receipt-drop-error" data-dealer-receipt-error role="alert" hidden></p>
                    </form>
                    @endunless
                    @if($colAuthDoc)
                        <form id="undo-dealer-receipt-document-{{ $colAuthDoc->id }}" method="POST" action="{{ route('lto.receipt-documents.undo', [$record, $colAuthDoc]) }}" data-snap-on-submit='[data-transmittal-stage="{{ $colStage }}"] [data-dealer-step="2"]' hidden>
                            @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $colStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                        </form>
                    @endif
                @endif
            </div>
        </div>
    </div>

    {{-- STEP 3: Transmittal to Customer --}}
    <div class="dealer-step-card dealer-step-3-card {{ $colStep1Locked ? 'is-locked is-undone-locked' : '' }}" data-dealer-step="3">
        <div class="dealer-step-header">
            <div class="dealer-step-badge-title">
                <div>
                    <h4 class="dealer-step-title">Transmittal{{ $isParallelMultiStage && filled($colTitle) ? ' · '.$colTitle : '' }}</h4>
                </div>
            </div>
            <div class="dealer-step-header-actions" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                @if($isParallelMultiStage && !$colHasSigned)
                    @if($canPreviewCustomerReceipt && $isVehicleReceiptEligible && $colStageAvailable)
                        @include('lto._receipt-button', [
                            'receiptRecord' => $record,
                            'receiptIconOnly' => false,
                            'receiptButtonClass' => 'btn btn-primary btn-sm',
                            'receiptStageOverride' => $colStage,
                            'receiptDraftForm' => $isCustomerReceivingOperator && $dealerReceiptConfirmation ? $colReceivingFormId : null,
                        ])
                    @else
                        <button type="button" class="btn btn-primary btn-sm" disabled title="Receipt printing is available after the signed LTO transmittal is uploaded and registration is complete.">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6zM18 12h.01"/></svg>
                            <span>Print receipt</span>
                        </button>
                    @endif
                @endif
                
            </div>
        </div>

        @if($stageChecklistReadOnly && $dealerReceiptConfirmation)
            <label class="dealer-receipt-remarks" for="{{ $colRemarksId }}">
                <span>Remarks</span>
                <textarea class="form-control" id="{{ $colRemarksId }}" name="receipt_remarks"
                    form="{{ $colReceivingFormId }}" rows="1"
                    @disabled($colChecklistLocked || $colSaved)>{{ !$colChecklistLocked && !$colSaved ? old('receipt_remarks', $colState['remarks'] ?? '') : ($colState['remarks'] ?? '') }}</textarea>
            </label>
        @endif

        {{-- Upload card for Transmittal to Customer --}}
        <div class="dealer-receipt-document-grid">
            <div class="dealer-receipt-document {{ $colSignedDoc ? 'rfp-registration-file has-document' : '' }}"
                 data-dealer-receipt-document
                 data-document-type="{{ \App\Models\DealerReceiptDocument::SIGNED_RECEIPT }}"
                 data-saved="{{ $colSignedDoc ? 'true' : 'false' }}"
                 data-receiving-locked="{{ $colSaved ? 'true' : 'false' }}">
                @if($colSignedDoc)
                    <div class="rfp-registration-file-heading">
                        <strong>Transmittal to Customer</strong>
                        <span>Uploaded</span>
                    </div>
                    <div class="rfp-registration-file-row">
                        @if($canPreviewCustomerReceipt)
                            <a href="{{ route('lto.receipt-documents.preview', [$record, $colSignedDoc]) }}" class="rfp-registration-download dealer-receipt-doc-preview-trigger"
                               data-preview-url="{{ route('lto.receipt-documents.preview', [$record, $colSignedDoc]) }}"
                               data-download-url="{{ route('lto.receipt-documents.download', [$record, $colSignedDoc]) }}"
                               data-doc-title="Transmittal to Customer{{ $isParallelMultiStage && filled($colTitle) ? ' ('.$colTitle.')' : '' }}" data-filename="{{ $colSignedDoc->original_name }}"
                               data-mime="{{ $colSignedDoc->mime_type }}"
                               data-doc-vehicle="CS #{{ $record->cs_no }}"
                               data-audit="Uploaded {{ $colSignedDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT"
                               data-loading-skip aria-haspopup="dialog" aria-controls="dealer-receipt-document-viewer-modal"
                               title="Click to view {{ $colSignedDoc->original_name }} in modal">
                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                <x-attachment-icon :filename="$colSignedDoc->original_name" :mime="$colSignedDoc->mime_type" />
                                <span class="rfp-doc-filename-text">{{ $colSignedDoc->original_name }}</span>
                            </a>
                        @else
                            <a href="{{ route('lto.receipt-documents.download', [$record, $colSignedDoc]) }}" class="rfp-registration-download" data-loading-skip>
                                <x-attachment-icon :filename="$colSignedDoc->original_name" :mime="$colSignedDoc->mime_type" />
                                <span class="rfp-doc-filename-text">{{ $colSignedDoc->original_name }}</span>
                            </a>
                        @endif
                        <a href="{{ route('lto.receipt-documents.download', [$record, $colSignedDoc]) }}" data-loading-skip
                           class="rfp-direct-download-icon"
                           title="Download {{ $colSignedDoc->original_name }} directly"
                           aria-label="Download {{ $colSignedDoc->original_name }} directly">
                            <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                        </a>
                        @if($colCanAccessStep1)
                            <button type="submit" form="undo-dealer-receipt-document-{{ $colSignedDoc->id }}" class="btn btn-secondary btn-sm" style="flex-shrink:0;" aria-label="Undo upload of Transmittal to Customer" @disabled($colSaved || !$colCanAccessStep1)>Undo</button>
                        @elseif(auth()->user()->can('administer-processing-records'))
                            <form method="POST" action="{{ route('lto.admin.undo-dealer-receipt-document', [$record, $colSignedDoc]) }}" style="margin:0;flex-shrink:0;"
                                data-confirm="Undo uploaded Transmittal to Customer ({{ $colSignedDoc->original_name }}) for CS #{{ $record->cs_no }}?"
                                data-confirm-title="Undo Uploaded Transmittal to Customer?"
                                data-confirm-accept="Undo upload"
                                data-confirm-tone="warning"
                                data-confirm-password>
                                @csrf
                                <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                            </form>
                        @endif
                    </div>
                    <p class="rfp-hint">{{ $colSignedDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                @else
                    <div class="dealer-doc-header">
                        <span class="dealer-receipt-required-badge">Required</span>
                    </div>
                    <p class="dealer-receipt-document-empty">No document uploaded.</p>
                @endif

                @if(!$colCanAccessStep1)
                    @if($colSignedDoc)
                        @unless(auth()->user()->can('administer-processing-records'))
                            <p class="dealer-receipt-document-locked">{{ auth()->user()->isCentralAdmin() ? 'Uploaded by the dealer; Central Admin access is view-only.' : '' }}</p>
                        @endunless
                    @else
                        <p class="dealer-receipt-document-empty">{{ (auth()->user()->isCentralAdmin() || auth()->user()->can('administer-processing-records')) ? 'Not uploaded.' : 'Awaiting signed LTO transmittal.' }}</p>
                    @endif
                @else
                    @unless($colSignedDoc)
                    <form method="POST" action="{{ route('lto.receipt-documents.upload', $record) }}" enctype="multipart/form-data" data-dealer-receipt-upload data-dealer-receipt-auto-upload>
                        @csrf
                        <input type="hidden" name="transmittal_stage" value="{{ $colStage }}">
                        @if(!empty($navFrom))
                            <input type="hidden" name="from" value="{{ $navFrom }}">
                        @endif
                        @if(request()->boolean('modal'))
                            <input type="hidden" name="modal" value="1">
                        @endif
                        <input type="hidden" name="document_type" value="{{ \App\Models\DealerReceiptDocument::SIGNED_RECEIPT }}">
                        <input type="hidden" name="dealer_received_by" value="{{ $colReceivedBy }}" data-form-received-by>
                        <fieldset class="dealer-receipt-upload-fields" @disabled($colSaved || !$colCanAccessStep1)>
                            <legend class="dealer-receipt-sr-only">Upload Transmittal to Customer</legend>
                            <label for="{{ $colSignedInputId }}" class="dealer-receipt-drop-zone" data-dealer-receipt-drop-zone>
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                                <strong data-dealer-receipt-file-name>Drag and drop a document</strong>
                                <span data-dealer-receipt-file-hint>or choose a file to upload</span>
                                <span class="dealer-receipt-drop-meta" id="{{ $colSignedHelpId }}">PDF, JPG or PNG · Up to 10 MB</span>
                                <input type="file" name="document" id="{{ $colSignedInputId }}" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Choose Transmittal to Customer" aria-describedby="{{ $colSignedHelpId }}" required @disabled($colSaved || !$colCanAccessStep1)>
                            </label>
                        </fieldset>
                        <noscript><button type="submit" class="btn btn-primary btn-sm" @disabled($colSaved || !$colCanAccessStep1)>Upload document</button></noscript>
                        <p class="dealer-receipt-drop-error" data-dealer-receipt-error role="alert" hidden></p>
                    </form>
                    @endunless
                    @if($colSignedDoc)
                        <form id="undo-dealer-receipt-document-{{ $colSignedDoc->id }}" method="POST" action="{{ route('lto.receipt-documents.undo', [$record, $colSignedDoc]) }}" data-snap-on-submit='[data-transmittal-stage="{{ $colStage }}"] [data-dealer-step="3"]' hidden>
                            @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $colStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                        </form>
                    @endif
                @endif
            </div>
        </div>
    </div>

    {{-- Actions: Undo & Save Received Items --}}
    @if($isCustomerReceivingOperator)
        <div class="dealer-receipt-documents-actions" data-dealer-receipt-actions>
            @if($colSaved && !$colUndoLocked)
                <form id="dealer-receipt-undo-form-{{ $record->id }}-{{ $colStage }}" method="POST" action="{{ route('lto.receipt-confirmation.undo', $record) }}" class="dealer-receipt-undo" data-dealer-receipt-undo data-snap-on-submit="#dealer-receipt-documents" data-confirm-password data-confirm="Undo saved receiving confirmation{{ $isParallelMultiStage && filled($colTitle) ? ' ('.$colTitle.')' : '' }} for CS #{{ $record->cs_no }}? This will unlock the checklist and documents for editing." data-confirm-title="Undo saved received items?" data-confirm-accept="Undo receiving" data-confirm-tone="warning">
                    @csrf
                    <input type="hidden" name="transmittal_stage" value="{{ $colStage }}">
                    @if(!empty($navFrom))
                        <input type="hidden" name="from" value="{{ $navFrom }}">
                    @endif
                    @if(request()->boolean('modal'))
                        <input type="hidden" name="modal" value="1">
                    @endif
                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                </form>
            @endif
            <button type="submit" form="{{ $colReceivingFormId }}" class="btn btn-primary btn-sm {{ $colStep1Locked ? 'is-step-1-locked' : '' }} {{ $colSaved && !$colPlateFollowUpUnlocked ? 'is-receipt-saved' : '' }}" data-dealer-receipt-save-button @disabled(($colSaved && !$colPlateFollowUpUnlocked) || $colStep1Locked || !$colCanConfirmReceipt)>
                @if($colStep1Locked)
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>
                @endif
                {{ $colPlateFollowUpUnlocked ? 'Save Physical Plate Receipt' : 'Save Received Items' }}
            </button>
        </div>
    @endif
</div>
