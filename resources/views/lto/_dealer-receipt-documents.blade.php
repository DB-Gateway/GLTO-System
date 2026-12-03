@php
    $dealerReceivingStep = collect($timelineSteps ?? [])->first(fn ($step) => array_key_exists('dealer_receipts', $step));
    $dealerReceiptConfirmation = auth()->user()?->isDealerPortalViewer()
        ? collect($dealerReceivingStep['dealer_receipts'] ?? [])->first(fn ($confirmation) => (int) $confirmation['record']->id === (int) $record->id)
        : null;
    $receivingStages = app(\App\Services\DealerReceivingStage::class);
    $receiptStage = $transmittalStage ?? $receivingStages->resolve($record);
    $receiptStageState = $receivingStages->state($record, $receiptStage);
    $dealerReceiptSaved = $receivingStages->saved($record, $receiptStage);
    $receiptForm = $receivingStages->formForStage($record, $receiptStage);
    $receiptUndoLocked = $receiptForm?->isDocumentScoped() && $record->hasLaterPreparedTransmittal($receiptForm->stepNumber())
        && $record->transmittalReceiptConfirmed($receiptForm);
    $receivedBy = $receiptStageState['dealer_received_by'] ?? 'customer';
    $isFinancingReceipt = strtolower(trim((string) ($record->transmittal_type ?? ''))) === 'financing'
        || strtolower(trim((string) ($record->customerTransmittal?->type ?? ''))) === 'financing';
    $outstandingBalanceAmount = (float) ($record->outstanding_balance ?? 0);
    $crAcknowledgment = $record->dealerCrAcknowledgment();
    $hasRequiredDocs = $receivingStages->hasRequiredDocuments($record, $receiptStage);
    $receivingTimelineReady = ($twoStageTransmittal ?? $record->requiresTwoTransmittals())
        || $record->usesDocumentScopedTransmittal()
        || ($dealerReceivingStep['status'] ?? null) !== 'pending';
    $isPlateReceiptStage = ($transmittalStage ?? '') === 'plate';
    $isOriginalCrReceiptStage = ($transmittalStage ?? '') === 'original_cr';
    $isPlateOnlyReceipt = $record->hasDealerPlateOnlyReceipt();
    $documentScopedStageAvailable = $record->usesDocumentScopedTransmittal()
        ? (bool) ($selectedDealerStep['available'] ?? ($receiptForm?->isTransmitted() ?? false))
        : null;
    $dealerCanReceivePlateStage = $documentScopedStageAvailable !== null
        ? $documentScopedStageAvailable
        : ($record->hasPhysicalPlateTransmitted() && ($isPlateOnlyReceipt || $record->dealerOrCrReceiptComplete()));
    $canConfirmReceipt = (bool) ($dealerReceiptConfirmation['can_confirm'] ?? false)
        && $receivingTimelineReady
        && ($documentScopedStageAvailable !== null ? $documentScopedStageAvailable : (!$isPlateReceiptStage || $dealerCanReceivePlateStage));
    $canReceivePlate = $record->usesDocumentScopedTransmittal()
        ? (bool) ($receivingStages->stageItems($record, $receiptStage)['received_plate'] ?? false)
        : ((bool) ($dealerReceiptConfirmation['can_receive_plate'] ?? $record->canDealerReceivePhysicalPlate())
            && !in_array($transmittalStage ?? '', ['or_cr', 'original_cr'], true));
    $canAccessStep1 = (bool) $canUploadDealerReceiptDocuments
        && $receivingTimelineReady
        && ($documentScopedStageAvailable !== null ? $documentScopedStageAvailable : (!$isPlateReceiptStage || $dealerCanReceivePlateStage));
    $plateFollowUpUnlocked = $record->canConfirmFollowUpPhysicalPlateReceipt() && $canConfirmReceipt && $canAccessStep1
        && !in_array($transmittalStage ?? '', ['or_cr', 'original_cr'], true);
    $dealerStep1Locked = auth()->user()->isDealers() && !$canAccessStep1;
    $dealerReceiptStep2Locked = $dealerStep1Locked || !$canAccessStep1 || !$canConfirmReceipt;
    $stageDocuments = $receivingStages->documents($record, $receiptStage);
    $authLetterDoc = $stageDocuments->firstWhere('document_type', $receivingStages->documentType(\App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER, $receiptStage));
    $signedReceiptDoc = $stageDocuments->firstWhere('document_type', $receivingStages->documentType(\App\Models\DealerReceiptDocument::SIGNED_RECEIPT, $receiptStage));
    $hasAuthLetter = (bool) $authLetterDoc;
    $hasSignedReceipt = (bool) $signedReceiptDoc;
    $step1Complete = ($transmittalStage ?? '') === 'or_cr' ? $record->dealerOrCrReceiptComplete() : $record->dealerReceiptComplete();
    $step2Complete = $receivedBy === 'customer' || ($receivedBy === 'representative' && $hasAuthLetter);
    $step3Complete = $hasSignedReceipt;
    $checklistLocked = $dealerStep1Locked || !$canConfirmReceipt;
    $stageChecklistReadOnly = auth()->user()->isDealers() && $record->usesDocumentScopedTransmittal();
    $dealerReceiptUnavailable = auth()->user()->can('upload-dealer-receipt-documents')
        && ! $canUploadDealerReceiptDocuments
        && $record->dealerReceiptDocuments->isEmpty()
        && ! $dealerReceiptConfirmation;
    $dealerReceiptLocked = auth()->user()->isDealers()
        && ($dealerReceiptUnavailable || $dealerStep1Locked || ($dealerReceiptConfirmation && !$canConfirmReceipt));
@endphp
@if($canViewDealerReceiptDocuments && ($canUploadDealerReceiptDocuments || $record->dealerReceiptDocuments->isNotEmpty() || $dealerReceiptConfirmation || $dealerReceiptUnavailable || auth()->user()->isCentralAdmin()))
    @pushOnce('styles', 'dealer-receipt-documents-styles')
        <link rel="stylesheet" href="{{ asset('css/dealer-receipt-documents.css') }}?v={{ filemtime(public_path('css/dealer-receipt-documents.css')) }}">
    @endPushOnce
    @pushOnce('scripts', 'dealer-receipt-documents-scripts')
        <script src="{{ asset('js/dealer-receipt-documents.js') }}?v={{ filemtime(public_path('js/dealer-receipt-documents.js')) }}" defer></script>
    @endPushOnce
    <section class="table-card dealer-receipt-documents no-print {{ $dealerReceiptUnavailable ? 'is-unavailable' : '' }} {{ auth()->user()->isDealers() ? 'is-dealer-receipt' : '' }} {{ $dealerReceiptLocked ? 'is-receipt-locked' : '' }}" id="dealer-receipt-documents"
        @if($dealerReceiptUnavailable) aria-label="Receipt Documents & Physical Receiving" @else aria-labelledby="dealer-receipt-documents-title" @endif
        @if($dealerReceiptLocked) aria-describedby="dealer-receipt-lock-description" @endif
        data-record-id="{{ $record->id }}"
        data-recipient-update-url="{{ route('lto.receipt-recipient.update', $record) }}"
        data-received-by="{{ $receivedBy }}"
        data-has-required-docs="{{ $hasRequiredDocs ? 'true' : 'false' }}"
        data-saved="{{ $dealerReceiptSaved ? 'true' : 'false' }}"
        data-receipt-complete="{{ $record->dealerReceiptComplete() ? 'true' : 'false' }}"
        data-partial-complete="{{ $record->dealerReceiptPartiallyComplete() ? 'true' : 'false' }}"
        data-transmittal-stage="{{ $transmittalStage ?? 'combined' }}"
        data-requires-cr="{{ $record->dealerReceiptRequiresCr() ? 'true' : 'false' }}"
        data-document-scoped="{{ $record->usesDocumentScopedTransmittal() ? 'true' : 'false' }}"
        data-plate-only="{{ $isPlateOnlyReceipt ? 'true' : 'false' }}"
        data-financing="{{ $isFinancingReceipt ? 'true' : 'false' }}"
        data-outstanding-balance="{{ number_format($outstandingBalanceAmount, 2) }}"
        data-cr-acknowledge-url="{{ route('lto.cr-reminder.acknowledge', $record) }}"
        data-cr-reminder-message="{{ $record->dealerCrReminderMessage() }}"
        data-cr-acknowledgment="{{ $crAcknowledgment ? json_encode($crAcknowledgment) : '' }}"
        data-eligible="{{ $canUploadDealerReceiptDocuments ? 'true' : 'false' }}"
        data-can-confirm="{{ $canConfirmReceipt ? 'true' : 'false' }}"
        data-can-receive-plate="{{ $canReceivePlate ? 'true' : 'false' }}"
        data-plate-follow-up="{{ $plateFollowUpUnlocked ? 'true' : 'false' }}"
        data-step-1-locked="{{ $dealerStep1Locked ? 'true' : 'false' }}"
        @if(session('dealer_receipt_modal_warning')) data-modal-alert="{{ session('dealer_receipt_modal_warning') }}" @endif>

        @if($dealerReceiptUnavailable)
            <div class="dealer-receipt-unavailable-preview" aria-hidden="true">
                <div class="dealer-receipt-documents-heading">
                    <div>
                        <h3 class="vehicle-section-title" id="dealer-receipt-documents-title"></h3>
                    </div>
                </div>
                <div class="dealer-receipt-unavailable-grid">
                    <div class="dealer-receipt-unavailable-panel">
                        <div class="dealer-receipt-unavailable-panel-heading"><span></span><i></i></div>
                        <div class="dealer-receipt-unavailable-lines"><span></span><span></span><span></span></div>
                        <div class="dealer-receipt-unavailable-drop"><span></span><i></i></div>
                    </div>
                    <div class="dealer-receipt-unavailable-panel">
                        <div class="dealer-receipt-unavailable-panel-heading"><span></span><i></i></div>
                        <div class="dealer-receipt-unavailable-lines"><span></span><span></span><span></span></div>
                        <div class="dealer-receipt-unavailable-drop"><span></span><i></i></div>
                    </div>
                </div>
                <div class="dealer-receipt-unavailable-checklist">
                    <span></span><span></span><span></span>
                </div>
            </div>
            @unless($dealerReceiptLocked)
                <div class="dealer-receipt-unavailable-overlay" role="status">
                    <div class="dealer-receipt-unavailable-lock" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/><path d="M12 14v3"/></svg>
                    </div>
                    <h3>Receipt documents are locked</h3>
                    <p>LTO must upload the signed transmittal and complete this vehicle's transmittal before you can print receipts, upload documents or confirm customer receiving.</p>
                </div>
            @endunless
        @else
        @if($dealerReceiptLocked)
            <div class="dealer-receipt-content" inert>
        @endif
        <div class="dealer-receipt-documents-heading" data-dealer-receipt-heading>
            <div>
                @php
                    $stageHeading = match ($transmittalStage ?? '') {
                        'or_cr' => $receiptForm?->includesDocument('physical_plate')
                            ? 'OR/CR & Physical Plate Receiving'
                            : ($receiptForm?->includesDocumentFor('original_cr', $record) ? 'OR/CR & Original CR Receiving' : 'OR/CR Receiving'),
                        'plate' => $receiptForm?->includesDocument('or')
                            ? 'OR/CR & Physical Plate Receiving'
                            : ($receiptForm?->includesDocumentFor('original_cr', $record) ? 'Original CR & Physical Plate Receiving' : 'Physical Plate Receiving'),
                        'original_cr' => 'Original CR Receiving',
                        default => 'Receipt Documents & Physical Receiving',
                    };
                @endphp
                <h3 class="vehicle-section-title" id="dealer-receipt-documents-title">{{ $stageHeading }}</h3>
                <button type="button" class="dealer-cr-acknowledged-badge" data-cr-acknowledged-badge
                    aria-label="View who acknowledged the Certificate of Registration reminder" aria-haspopup="dialog"
                    @if(!$crAcknowledgment) hidden @endif>Acknowledged</button>
            </div>
            @if($dealerReceiptSaved)
                <div class="dealer-saved-badge-wrap">
                    <span class="badge {{ $record->dealerReceiptComplete() ? 'badge-completed' : 'badge-warning' }}">
                        {{ $receiptStage === 'or_cr' ? ($receiptForm?->includesDocument('physical_plate') ? 'OR/CR & Physical Plate Receiving Saved' : 'OR/CR Receiving Saved') : ($record->dealerReceiptComplete() ? ($record->dealer_received_cr_at ? 'All Received · COMPLETED' : 'Receiving Complete · COMPLETED') : 'Receiving Saved (Incomplete)') }}
                    </span>
                </div>
            @endif
        </div>

        @if($errors->dealerReceiptDocuments->any())
            <div class="dealer-receipt-document-errors" role="alert">
                @foreach($errors->dealerReceiptDocuments->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif
        @if($errors->dealerReceiptRecipient->any())
            <div class="dealer-receipt-document-errors" role="alert">
                @foreach($errors->dealerReceiptRecipient->all() as $message)
                    <p>{{ $message }}</p>
                @endforeach
            </div>
        @endif

        {{-- STEP 1: Physical Checklist (OR, CR & Physical Plate) --}}
        @if($dealerReceiptConfirmation)
            <div @class(['dealer-step-card dealer-step-1-card', 'is-locked is-undone-locked' => $checklistLocked, 'is-unlocked' => !$checklistLocked && !$stageChecklistReadOnly, 'is-readonly' => $stageChecklistReadOnly]) data-dealer-step="1">
                <div class="dealer-step-header">
                    <div class="dealer-step-badge-title">
                        <span class="dealer-step-num">Step 1</span>
                        <div>
                            <h4 class="dealer-step-title">OR / CR / Physical Plate Checklist</h4>
                        </div>
                    </div>
                    <div class="dealer-step-status-indicator" data-step-1-indicator>
                        @if($checklistLocked)
                            <span class="dealer-status-pill is-pending" data-step-1-pill>
                                Locked · Awaiting Transmittal
                            </span>
                        @elseif($stageChecklistReadOnly)
                            <span class="dealer-status-pill {{ $dealerReceiptSaved ? 'is-complete' : 'is-pending' }}" data-step-1-pill>
                                {{ $dealerReceiptSaved ? 'Receipt saved' : 'Items on signed transmittal' }}
                            </span>
                        @else
                            <span class="dealer-status-pill {{ $step1Complete ? 'is-complete' : 'is-pending' }}" data-step-1-pill>
                                {{ $step1Complete ? '✓ Step 1 Complete' : 'Step 1 Incomplete' }}
                            </span>
                        @endif
                    </div>
                </div>

                @if($dealerStep1Locked)
                    <div class="dealer-lock-message" style="margin-bottom: 16px;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <div>
                            <strong>Step 1 Locked (Awaiting Transmittal or Registration Incomplete)</strong>
                            <p>LTO must upload the signed transmittal and complete this vehicle's transmittal before you can print receipts, upload documents or confirm customer receiving.</p>
                        </div>
                    </div>
                @endif

                @include('components.dealer-receipt-checklist', [
                    'confirmation' => $dealerReceiptConfirmation,
                    'dealerReceiptLocked' => $dealerReceiptLocked,
                    'dealerStep1Locked' => $dealerStep1Locked,
                ])
            </div>
        @endif

        {{-- STEP 2: Documents to be received by: --}}
        <div class="dealer-step-card dealer-step-2-card {{ $dealerStep1Locked ? 'is-locked is-undone-locked' : '' }}" data-dealer-step="2">
            <div class="dealer-step-header">
                <div class="dealer-step-badge-title">
                    <span class="dealer-step-num">Step 2</span>
                    <div>
                        <h4 class="dealer-step-title">Documents to be received by:</h4>
                    </div>
                </div>
                <div class="dealer-step-status-indicator" data-step-2-indicator>
                    @if($dealerStep1Locked)
                        <span class="dealer-status-pill is-pending" data-step-2-pill>
                            Locked · Awaiting Transmittal
                        </span>
                    @else
                        <span class="dealer-status-pill {{ $step2Complete ? 'is-complete' : 'is-pending' }}" data-step-2-pill>
                            {{ $step2Complete ? '✓ Step 2 Complete' : 'Step 2 Incomplete' }}
                        </span>
                    @endif
                </div>
            </div>

            {{-- Recipient Choice: Customer vs Representative --}}
            <div class="dealer-recipient-selection-block">
                <label class="dealer-recipient-selection-label">
                    <span>Documents to be received by:</span>
                </label>
                <div class="dealer-recipient-choices" role="radiogroup" aria-label="Documents to be received by">
                    <label class="dealer-recipient-choice-btn {{ ($receivedBy === 'customer') ? 'is-selected' : '' }}" data-recipient-label="customer">
                        <input type="radio" name="dealer_received_by_toggle" value="customer" @checked(($receivedBy === 'customer')) @disabled($dealerReceiptSaved || !$canAccessStep1 || !auth()->user()->isDealers())>
                        <span class="dealer-choice-details">
                            <span class="dealer-choice-title">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                                Customer
                            </span>
                        </span>
                    </label>

                    <label class="dealer-recipient-choice-btn {{ ($receivedBy === 'representative') ? 'is-selected' : '' }}" data-recipient-label="representative">
                        <input type="radio" name="dealer_received_by_toggle" value="representative" @checked(($receivedBy === 'representative')) @disabled($dealerReceiptSaved || !$canAccessStep1 || !auth()->user()->isDealers())>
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
                $isAuthLetterHidden = ($receivedBy === 'customer');
            @endphp
            <div class="dealer-receipt-document-grid">
                <div class="dealer-receipt-document {{ $isAuthLetterHidden ? 'is-hidden-by-recipient' : '' }}"
                     data-dealer-receipt-document
                     data-document-type="{{ \App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER }}"
                     data-saved="{{ $authLetterDoc ? 'true' : 'false' }}"
                     data-receiving-locked="{{ $dealerReceiptSaved ? 'true' : 'false' }}"
                     @if($isAuthLetterHidden) style="display: none;" @endif>
                    <div class="dealer-doc-header">
                        <h4>Authorization letter</h4>
                        <span class="dealer-receipt-required-badge {{ $authLetterDoc ? 'is-uploaded' : '' }}" data-auth-badge>{{ $authLetterDoc ? 'Uploaded' : 'Required for Representative' }}</span>
                    </div>
                    @if($authLetterDoc)
                        <p class="dealer-receipt-document-saved">
                            @if(auth()->user()->isDealerPortalViewer())
                                <a href="{{ route('lto.receipt-documents.preview', [$record, $authLetterDoc]) }}" class="dealer-receipt-doc-preview-trigger"
                                   data-preview-url="{{ route('lto.receipt-documents.preview', [$record, $authLetterDoc]) }}"
                                   data-download-url="{{ route('lto.receipt-documents.download', [$record, $authLetterDoc]) }}"
                                   data-doc-title="Authorization letter" data-filename="{{ $authLetterDoc->original_name }}"
                                   data-doc-vehicle="CS #{{ $record->cs_no }}"
                                   data-audit="Uploaded {{ $authLetterDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y g:i A') }}"
                                   data-loading-skip aria-haspopup="dialog" aria-controls="dealer-receipt-document-viewer-modal">{{ $authLetterDoc->original_name }}</a>
                            @else
                                <a href="{{ route('lto.receipt-documents.download', [$record, $authLetterDoc]) }}" data-loading-skip>{{ $authLetterDoc->original_name }}</a>
                            @endif
                            <span>Uploaded {{ $authLetterDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y g:i A') }}</span>
                        </p>
                    @else
                        <p class="dealer-receipt-document-empty">No document uploaded.</p>
                    @endif

                    @if(!$canAccessStep1)
                        @if($authLetterDoc)
                            <p class="dealer-receipt-document-locked">{{ auth()->user()->isCentralAdmin() ? 'Uploaded by the dealer; Central Admin access is view-only.' : '' }}</p>
                        @else
                            <p class="dealer-receipt-document-empty">{{ auth()->user()->isCentralAdmin() ? 'The dealer has not uploaded this document.' : 'Uploads are locked until LTO uploads the signed transmittal and registration is complete.' }}</p>
                        @endif
                    @elseif($canUploadDealerReceiptDocuments)
                        <form method="POST" action="{{ route('lto.receipt-documents.upload', $record) }}" enctype="multipart/form-data" data-dealer-receipt-upload>
                            @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $receiptStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                            <input type="hidden" name="document_type" value="{{ \App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER }}">
                            <input type="hidden" name="dealer_received_by" value="{{ $receivedBy }}" data-form-received-by>
                            <fieldset class="dealer-receipt-upload-fields" @disabled($dealerReceiptSaved || !$canAccessStep1)>
                                <legend class="dealer-receipt-sr-only">Upload Authorization letter</legend>
                                <label for="dealer-receipt-authorization_letter" class="dealer-receipt-drop-zone {{ $authLetterDoc ? 'has-document' : '' }}" data-dealer-receipt-drop-zone>
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                                    <strong data-dealer-receipt-file-name>{{ $authLetterDoc ? 'Document uploaded' : 'Drag and drop a document' }}</strong>
                                    <span data-dealer-receipt-file-hint>{{ $authLetterDoc ? 'Upload locked' : 'or choose a file' }}</span>
                                    <span class="dealer-receipt-drop-meta" id="dealer-receipt-help-authorization_letter">PDF, JPG or PNG · Up to 10 MB</span>
                                    <input type="file" name="document" id="dealer-receipt-authorization_letter" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Choose authorization letter" aria-describedby="dealer-receipt-help-authorization_letter" required @disabled($dealerReceiptSaved || !$canAccessStep1)>
                                </label>
                            </fieldset>
                            <div class="dealer-receipt-upload-actions">
                                <button type="submit" class="btn {{ $authLetterDoc ? 'btn-secondary' : 'btn-primary' }} btn-sm" data-dealer-receipt-upload-button @disabled($dealerReceiptSaved || !$canAccessStep1 || $authLetterDoc)>{{ $authLetterDoc ? 'Uploaded' : 'Upload document' }}</button>
                                @if($authLetterDoc)
                                    <button type="submit" form="undo-dealer-receipt-document-{{ $authLetterDoc->id }}" class="btn btn-secondary btn-sm" aria-label="Undo upload of Authorization letter" @disabled($dealerReceiptSaved || !$canAccessStep1)>Undo</button>
                                @else
                                    <button type="button" class="btn btn-secondary btn-sm" data-dealer-receipt-clear aria-label="Undo selected authorization letter" hidden>Undo</button>
                                @endif
                            </div>
                            <p class="dealer-receipt-drop-error" data-dealer-receipt-error role="alert" hidden></p>
                        </form>
                        @if($authLetterDoc)
                            <form id="undo-dealer-receipt-document-{{ $authLetterDoc->id }}" method="POST" action="{{ route('lto.receipt-documents.undo', [$record, $authLetterDoc]) }}" data-snap-on-submit='[data-dealer-step="2"]' hidden>
                                @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $receiptStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                            </form>
                        @endif
                    @elseif(auth()->user()->can('upload-dealer-receipt-documents'))
                        <p class="dealer-receipt-document-empty">Uploads are available after LTO uploads the signed transmittal for this vehicle.</p>
                    @endif
                </div>
            </div>
        </div>

        {{-- STEP 3: Signed printed receipt --}}
        <div class="dealer-step-card dealer-step-3-card {{ $dealerStep1Locked ? 'is-locked is-undone-locked' : '' }}" data-dealer-step="3">
            <div class="dealer-step-header">
                <div class="dealer-step-badge-title">
                    <span class="dealer-step-num">Step 3</span>
                    <div>
                        <h4 class="dealer-step-title">Signed printed receipt</h4>
                    </div>
                </div>
                <div class="dealer-step-status-indicator" data-step-3-indicator>
                    @if($dealerStep1Locked)
                        <span class="dealer-status-pill is-pending" data-step-3-pill>
                            Locked · Awaiting Transmittal
                        </span>
                    @else
                        <span class="dealer-status-pill {{ $step3Complete ? 'is-complete' : 'is-pending' }}" data-step-3-pill>
                            {{ $step3Complete ? '✓ Step 3 Complete' : 'Step 3 Incomplete' }}
                        </span>
                    @endif
                </div>
            </div>

            @if($stageChecklistReadOnly && $dealerReceiptConfirmation)
                <label class="dealer-receipt-remarks" for="dealer-receipt-remarks-{{ $record->id }}">
                    <span>Remarks</span>
                    <textarea class="form-control" id="dealer-receipt-remarks-{{ $record->id }}" name="receipt_remarks"
                        form="dealer-receiving-form-{{ $record->id }}" rows="1"
                        @disabled($checklistLocked || $dealerReceiptSaved)>{{ !$checklistLocked && !$dealerReceiptSaved ? old('receipt_remarks', $receiptStageState['remarks'] ?? '') : ($receiptStageState['remarks'] ?? '') }}</textarea>
                </label>
            @endif

            {{-- Print Receipt Button inside Step 3 --}}
            <div class="dealer-receipt-print-section">
                <div class="dealer-receipt-print-info">
                    <strong>Registration Receipt</strong>
                </div>
                <div class="dealer-receipt-print-btn-wrap">
                    @if(auth()->user()?->isDealerPortalViewer() && app(\App\Services\VehicleReceipt::class)->eligible($record))
                        @include('lto._receipt-button', ['receiptRecord' => $record, 'receiptIconOnly' => false, 'receiptDraftForm' => auth()->user()->isDealers() && $dealerReceiptConfirmation ? 'dealer-receiving-form-'.$record->id : null])
                    @else
                        <button type="button" class="btn btn-primary" disabled title="Receipt printing is available after the signed LTO transmittal is uploaded and registration is complete.">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6zM18 12h.01"/></svg>
                            <span>Print receipt</span>
                        </button>
                    @endif
                </div>
            </div>

            {{-- Upload card for Signed printed receipt --}}
            <div class="dealer-receipt-document-grid">
                <div class="dealer-receipt-document"
                     data-dealer-receipt-document
                     data-document-type="{{ \App\Models\DealerReceiptDocument::SIGNED_RECEIPT }}"
                     data-saved="{{ $signedReceiptDoc ? 'true' : 'false' }}"
                     data-receiving-locked="{{ $dealerReceiptSaved ? 'true' : 'false' }}">
                    <div class="dealer-doc-header">
                        <h4>Signed printed receipt</h4>
                        <span class="dealer-receipt-required-badge {{ $signedReceiptDoc ? 'is-uploaded' : '' }}">{{ $signedReceiptDoc ? 'Uploaded' : 'Required' }}</span>
                    </div>
                    @if($signedReceiptDoc)
                        <p class="dealer-receipt-document-saved">
                            @if(auth()->user()->isDealerPortalViewer())
                                <a href="{{ route('lto.receipt-documents.preview', [$record, $signedReceiptDoc]) }}" class="dealer-receipt-doc-preview-trigger"
                                   data-preview-url="{{ route('lto.receipt-documents.preview', [$record, $signedReceiptDoc]) }}"
                                   data-download-url="{{ route('lto.receipt-documents.download', [$record, $signedReceiptDoc]) }}"
                                   data-doc-title="Signed printed receipt" data-filename="{{ $signedReceiptDoc->original_name }}"
                                   data-doc-vehicle="CS #{{ $record->cs_no }}"
                                   data-audit="Uploaded {{ $signedReceiptDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y g:i A') }}"
                                   data-loading-skip aria-haspopup="dialog" aria-controls="dealer-receipt-document-viewer-modal">{{ $signedReceiptDoc->original_name }}</a>
                            @else
                                <a href="{{ route('lto.receipt-documents.download', [$record, $signedReceiptDoc]) }}" data-loading-skip>{{ $signedReceiptDoc->original_name }}</a>
                            @endif
                            <span>Uploaded {{ $signedReceiptDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y g:i A') }}</span>
                        </p>
                    @else
                        <p class="dealer-receipt-document-empty">No document uploaded.</p>
                    @endif

                    @if(!$canAccessStep1)
                        @if($signedReceiptDoc)
                            <p class="dealer-receipt-document-locked">{{ auth()->user()->isCentralAdmin() ? 'Uploaded by the dealer; Central Admin access is view-only.' : '' }}</p>
                        @else
                            <p class="dealer-receipt-document-empty">{{ auth()->user()->isCentralAdmin() ? 'The dealer has not uploaded this document.' : 'Uploads are locked until LTO uploads the signed transmittal and registration is complete.' }}</p>
                        @endif
                    @elseif($canUploadDealerReceiptDocuments)
                        <form method="POST" action="{{ route('lto.receipt-documents.upload', $record) }}" enctype="multipart/form-data" data-dealer-receipt-upload data-dealer-receipt-auto-upload>
                            @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $receiptStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                            <input type="hidden" name="document_type" value="{{ \App\Models\DealerReceiptDocument::SIGNED_RECEIPT }}">
                            <input type="hidden" name="dealer_received_by" value="{{ $receivedBy }}" data-form-received-by>
                            <fieldset class="dealer-receipt-upload-fields" @disabled($dealerReceiptSaved || !$canAccessStep1)>
                                <legend class="dealer-receipt-sr-only">Upload Signed printed receipt</legend>
                                <label for="dealer-receipt-signed_receipt" class="dealer-receipt-drop-zone {{ $signedReceiptDoc ? 'has-document' : '' }}" data-dealer-receipt-drop-zone>
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                                    <strong data-dealer-receipt-file-name>{{ $signedReceiptDoc ? 'Document uploaded' : 'Drag and drop a document' }}</strong>
                                    <span data-dealer-receipt-file-hint>{{ $signedReceiptDoc ? 'Upload locked' : 'or choose a file to upload' }}</span>
                                    <span class="dealer-receipt-drop-meta" id="dealer-receipt-help-signed_receipt">PDF, JPG or PNG · Up to 10 MB</span>
                                    <input type="file" name="document" id="dealer-receipt-signed_receipt" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Choose signed printed receipt" aria-describedby="dealer-receipt-help-signed_receipt" required @disabled($dealerReceiptSaved || !$canAccessStep1 || $signedReceiptDoc)>
                                </label>
                            </fieldset>
                            @if($signedReceiptDoc)
                                <div class="dealer-receipt-upload-actions">
                                    <button type="submit" form="undo-dealer-receipt-document-{{ $signedReceiptDoc->id }}" class="btn btn-secondary btn-sm" aria-label="Undo upload of Signed printed receipt" @disabled($dealerReceiptSaved || !$canAccessStep1)>Undo</button>
                                </div>
                            @else
                                <noscript><button type="submit" class="btn btn-primary btn-sm" @disabled($dealerReceiptSaved || !$canAccessStep1)>Upload document</button></noscript>
                            @endif
                            <p class="dealer-receipt-drop-error" data-dealer-receipt-error role="alert" hidden></p>
                        </form>
                        @if($signedReceiptDoc)
                            <form id="undo-dealer-receipt-document-{{ $signedReceiptDoc->id }}" method="POST" action="{{ route('lto.receipt-documents.undo', [$record, $signedReceiptDoc]) }}" data-snap-on-submit='[data-dealer-step="3"]' hidden>
                                @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $receiptStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                            </form>
                        @endif
                    @elseif(auth()->user()->can('upload-dealer-receipt-documents'))
                        <p class="dealer-receipt-document-empty">Uploads are available after LTO uploads the signed transmittal for this vehicle.</p>
                    @endif
                </div>
            </div>
        </div>

        {{-- Actions: Undo & Save Received Items --}}
        @if(auth()->user()->isDealers())
        <div class="dealer-receipt-documents-actions" data-dealer-receipt-actions>
            @if($dealerReceiptSaved && !$receiptUndoLocked)
                <form method="POST" action="{{ route('lto.receipt-confirmation.undo', $record) }}" class="dealer-receipt-undo" data-dealer-receipt-undo data-snap-on-submit="#dealer-receipt-documents" data-confirm-password data-confirm="Undo saved receiving confirmation for CS #{{ $record->cs_no }}? This will unlock the checklist and documents for editing." data-confirm-title="Undo saved received items?" data-confirm-accept="Undo receiving" data-confirm-tone="warning">
                    @csrf
                            <input type="hidden" name="transmittal_stage" value="{{ $receiptStage }}">
                            @if(!empty($navFrom))
                                <input type="hidden" name="from" value="{{ $navFrom }}">
                            @endif
                            @if(request()->boolean('modal'))
                                <input type="hidden" name="modal" value="1">
                            @endif
                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                </form>
            @endif
            <button type="submit" form="dealer-receiving-form-{{ $record->id }}" class="btn btn-primary btn-sm {{ $dealerStep1Locked ? 'is-step-1-locked' : '' }} {{ $dealerReceiptSaved && !$plateFollowUpUnlocked ? 'is-receipt-saved' : '' }}" data-dealer-receipt-save-button @disabled(($dealerReceiptSaved && !$plateFollowUpUnlocked) || $dealerStep1Locked || !$canConfirmReceipt)>
                @if($dealerStep1Locked)
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>
                @endif
                {{ $plateFollowUpUnlocked ? 'Save Physical Plate Receipt' : 'Save Received Items' }}
            </button>
        </div>
        @endif
        @if($dealerReceiptLocked)
            </div>
        @endif
        @endif
        @if($dealerReceiptLocked)
            <div class="dealer-receipt-lock-overlay" role="status">
                <div class="dealer-receipt-lock-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/><path d="M12 14v3"/></svg>
                </div>
                <p id="dealer-receipt-lock-description">{{ $record->usesDocumentScopedTransmittal() ? ($selectedDealerStep['blocker'] ?? 'This transmittal step is locked. LTO must upload the signed transmittal file first.') : ($isPlateReceiptStage ? 'Physical Plate receiving is locked. Complete OR/CR receiving and upload the signed Physical Plate transmittal first.' : 'Physical checklist is locked. Complete the LTO registration before confirming receipt.') }}</p>
            </div>
        @endif
    </section>
    <dialog id="dealer-registration-notice-modal" class="gls-system-dialog dealer-registration-notice-modal" data-tone="warning" aria-labelledby="dealer-notice-title" aria-describedby="dealer-notice-message" style="display: none;">
        <div class="gls-system-dialog-content">
            <header class="gls-system-dialog-header">
                <span class="gls-system-dialog-icon" aria-hidden="true">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M12 8v4m0 4h.01"></path></svg>
                </span>
                <div class="gls-system-dialog-heading">
                    <p class="gls-system-dialog-brand">Gateway New Vehicle Registration System</p>
                    <h2 id="dealer-notice-title">Awaiting Transmittal</h2>
                </div>
                <button type="button" class="gls-system-dialog-close" data-dealer-notice-close aria-label="Close dialog">&times;</button>
            </header>
            <div class="gls-system-dialog-body">
                <p id="dealer-notice-message" data-dealer-notice-message>Complete registration and upload the signed LTO transmittal before confirming customer receiving.</p>
            </div>
            <footer class="gls-system-dialog-actions">
                <button type="button" class="gls-system-dialog-button gls-system-dialog-primary" data-dealer-notice-close>OK</button>
            </footer>
        </div>
    </dialog>
    @if(auth()->user()->isDealerPortalViewer())
        <x-document-viewer context="dealer-receipt" />
    @endif
@endif
