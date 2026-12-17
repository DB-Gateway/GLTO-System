@php
    $combinedStages = collect($receivingColumns)->pluck('stage')->values()->all();
    $combinedEditableStages = array_values(array_filter($combinedStages, fn ($st) => !$receivingStages->saved($record, $st)));
    $combinedPrimaryStage = $combinedEditableStages[0] ?? $combinedStages[0];
    $combinedAllSaved = count($combinedEditableStages) === 0;
    $combinedBaseEligible = (bool) ($canViewDealerReceiptDocuments && auth()->user()->can('upload-dealer-receipt-documents') && $isVehicleReceiptEligible && $receivingTimelineReady);
    $combinedLocked = $isCustomerReceivingOperator && !$combinedBaseEligible;
    $combinedReceivedBy = ($receivingStages->state($record, $combinedPrimaryStage)['dealer_received_by'] ?? 'customer');
    $combinedAuthDocs = collect($combinedStages)->mapWithKeys(function ($st) use ($receivingStages, $record) {
        $doc = $receivingStages->documents($record, $st)->firstWhere(
            'document_type',
            $receivingStages->documentType(\App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER, $st)
        );

        return [$st => $doc];
    });
    $combinedEditableStagesNeedAuth = collect($combinedEditableStages)->contains(fn ($st) => $combinedAuthDocs->get($st) === null);
    $combinedAllHaveAuth = $combinedAllSaved
        ? collect($combinedStages)->every(fn ($st) => $combinedAuthDocs->get($st) !== null)
        : !$combinedEditableStagesNeedAuth;
    $combinedPrimaryAuthDoc = $combinedAuthDocs->get($combinedPrimaryStage) ?? $combinedAuthDocs->filter()->first();
    $combinedStep2Complete = $combinedReceivedBy === 'customer' || ($combinedReceivedBy === 'representative' && $combinedAllHaveAuth);
    $combinedAuthHidden = $combinedReceivedBy === 'customer';
    $combinedStageSubtitle = collect($receivingColumns)->pluck('title')->filter()->implode(' & ') ?: 'OR/CR & Physical Plate';
@endphp

<div class="dealer-step-card dealer-step-2-card dealer-combined-recipient-card {{ $combinedLocked ? 'is-locked is-undone-locked' : '' }}"
     data-dealer-combined-recipient-card
     data-dealer-step="2"
     data-sync-stages='@json($combinedStages)'
     data-primary-stage="{{ $combinedPrimaryStage }}"
     data-received-by="{{ $combinedReceivedBy }}"
     data-all-saved="{{ $combinedAllSaved ? 'true' : 'false' }}"
     data-eligible="{{ $combinedBaseEligible ? 'true' : 'false' }}"
     @if(!$defaultCombineRecipient) hidden style="display: none;" @endif>
    <div class="dealer-step-header">
        <div class="dealer-step-badge-title">
            <div>
                <h4 class="dealer-step-title">Documents to be received by: </h4>
            </div>
        </div>
        <div class="dealer-step-header-actions" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <label class="dealer-combine-recipient-toggle" for="dealer-combine-recipient-switch-combined">
                <input type="checkbox" id="dealer-combine-recipient-switch-combined" data-combine-recipient-switch @checked($defaultCombineRecipient)>
                <span class="dealer-combine-switch-track" aria-hidden="true"><span class="dealer-combine-switch-thumb"></span></span>
                <span class="dealer-combine-switch-label">Both</span>
            </label>
            
        </div>
    </div>

    <div class="dealer-recipient-selection-block">
        <div class="dealer-recipient-choices" role="radiogroup" aria-label="Documents to be received by for both transmittals">
            <label class="dealer-recipient-choice-btn {{ ($combinedReceivedBy === 'customer') ? 'is-selected' : '' }}" data-combined-recipient-label="customer">
                <input type="radio" name="dealer_received_by_toggle_combined" data-combined-recipient-radio value="customer" @checked($combinedReceivedBy === 'customer') @disabled($combinedAllSaved || !$combinedBaseEligible || !$isCustomerReceivingOperator)>
                <span class="dealer-choice-details">
                    <span class="dealer-choice-title">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        Customer
                    </span>
                </span>
            </label>

            <label class="dealer-recipient-choice-btn {{ ($combinedReceivedBy === 'representative') ? 'is-selected' : '' }}" data-combined-recipient-label="representative">
                <input type="radio" name="dealer_received_by_toggle_combined" data-combined-recipient-radio value="representative" @checked($combinedReceivedBy === 'representative') @disabled($combinedAllSaved || !$combinedBaseEligible || !$isCustomerReceivingOperator)>
                <span class="dealer-choice-details">
                    <span class="dealer-choice-title">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        Representative
                    </span>
                </span>
            </label>
        </div>
    </div>

    <div class="dealer-receipt-document-grid">
        <div class="dealer-receipt-document {{ $combinedAllHaveAuth && $combinedPrimaryAuthDoc ? 'rfp-registration-file has-document' : '' }} {{ $combinedAuthHidden ? 'is-hidden-by-recipient' : '' }}"
             data-dealer-receipt-document
             data-combined-auth-card
             data-document-type="{{ \App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER }}"
             data-saved="{{ $combinedAllHaveAuth ? 'true' : 'false' }}"
             data-receiving-locked="{{ $combinedAllSaved ? 'true' : 'false' }}"
             @if($combinedAuthHidden) style="display: none;" @endif>
            @if($combinedAllHaveAuth && $combinedPrimaryAuthDoc)
                <div class="rfp-registration-file-heading">
                    <strong>Authorization letter (OR/CR &amp; Physical Plate)</strong>
                    <span data-auth-badge>Uploaded</span>
                </div>
                <div class="rfp-registration-file-row">
                    @if($canPreviewCustomerReceipt)
                        <a href="{{ route('lto.receipt-documents.preview', [$record, $combinedPrimaryAuthDoc]) }}" class="rfp-registration-download dealer-receipt-doc-preview-trigger"
                           data-preview-url="{{ route('lto.receipt-documents.preview', [$record, $combinedPrimaryAuthDoc]) }}"
                           data-download-url="{{ route('lto.receipt-documents.download', [$record, $combinedPrimaryAuthDoc]) }}"
                           data-doc-title="Authorization letter (OR/CR & Physical Plate)" data-filename="{{ $combinedPrimaryAuthDoc->original_name }}"
                           data-mime="{{ $combinedPrimaryAuthDoc->mime_type }}"
                           data-doc-vehicle="CS #{{ $record->cs_no }}"
                           data-audit="Uploaded {{ $combinedPrimaryAuthDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT"
                           data-loading-skip aria-haspopup="dialog" aria-controls="dealer-receipt-document-viewer-modal"
                           title="Click to view {{ $combinedPrimaryAuthDoc->original_name }} in modal">
                            <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <x-attachment-icon :filename="$combinedPrimaryAuthDoc->original_name" :mime="$combinedPrimaryAuthDoc->mime_type" />
                            <span class="rfp-doc-filename-text">{{ $combinedPrimaryAuthDoc->original_name }}</span>
                        </a>
                    @else
                        <a href="{{ route('lto.receipt-documents.download', [$record, $combinedPrimaryAuthDoc]) }}" class="rfp-registration-download" data-loading-skip>
                            <x-attachment-icon :filename="$combinedPrimaryAuthDoc->original_name" :mime="$combinedPrimaryAuthDoc->mime_type" />
                            <span class="rfp-doc-filename-text">{{ $combinedPrimaryAuthDoc->original_name }}</span>
                        </a>
                    @endif
                    <a href="{{ route('lto.receipt-documents.download', [$record, $combinedPrimaryAuthDoc]) }}" data-loading-skip
                       class="rfp-direct-download-icon"
                       title="Download {{ $combinedPrimaryAuthDoc->original_name }} directly"
                       aria-label="Download {{ $combinedPrimaryAuthDoc->original_name }} directly">
                        <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                    </a>
                    @if($combinedBaseEligible && !$combinedAllSaved)
                        <button type="submit" form="undo-dealer-receipt-document-combined-{{ $combinedPrimaryAuthDoc->id }}" class="btn btn-secondary btn-sm" style="flex-shrink:0;" aria-label="Undo upload of Authorization letter">Undo</button>
                    @endif
                </div>
                <p class="rfp-hint">{{ $combinedPrimaryAuthDoc->updated_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
            @else
                <div class="dealer-doc-header">
                    <h4>Authorization letter</h4>
                    <span class="dealer-receipt-required-badge" data-auth-badge>Required for Representative</span>
                </div>
                <p class="dealer-receipt-document-empty">{{ $combinedPrimaryAuthDoc ? 'Uploaded for one transmittal only — upload here to apply to remaining transmittal.' : 'No document uploaded.' }}</p>
            @endif

            @if($combinedBaseEligible && !$combinedAllHaveAuth && !$combinedAllSaved)
                <form method="POST" action="{{ route('lto.receipt-documents.upload', $record) }}" enctype="multipart/form-data" data-dealer-receipt-upload>
                    @csrf
                    <input type="hidden" name="transmittal_stage" value="{{ $combinedPrimaryStage }}">
                    @foreach($combinedStages as $syncStage)
                        <input type="hidden" name="sync_stages[]" value="{{ $syncStage }}">
                    @endforeach
                    @if(!empty($navFrom))
                        <input type="hidden" name="from" value="{{ $navFrom }}">
                    @endif
                    @if(request()->boolean('modal'))
                        <input type="hidden" name="modal" value="1">
                    @endif
                    <input type="hidden" name="document_type" value="{{ \App\Models\DealerReceiptDocument::AUTHORIZATION_LETTER }}">
                    <input type="hidden" name="dealer_received_by" value="{{ $combinedReceivedBy }}" data-combined-form-received-by>
                    <fieldset class="dealer-receipt-upload-fields" @disabled($combinedAllSaved || !$combinedBaseEligible)>
                        <legend class="dealer-receipt-sr-only">Upload Authorization letter for both transmittals</legend>
                        <label for="dealer-receipt-authorization_letter-combined" class="dealer-receipt-drop-zone" data-dealer-receipt-drop-zone>
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m-4 4 4-4 4 4M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
                            <strong data-dealer-receipt-file-name>Drag and drop a document</strong>
                            <span data-dealer-receipt-file-hint>or choose a file (applies to both transmittals)</span>
                            <span class="dealer-receipt-drop-meta" id="dealer-receipt-help-authorization_letter-combined">PDF, JPG or PNG · Up to 10 MB</span>
                            <input type="file" name="document" id="dealer-receipt-authorization_letter-combined" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" aria-label="Choose authorization letter for both transmittals" aria-describedby="dealer-receipt-help-authorization_letter-combined" required @disabled($combinedAllSaved || !$combinedBaseEligible)>
                        </label>
                    </fieldset>
                    <div class="dealer-receipt-upload-actions">
                        <button type="submit" class="btn btn-primary btn-sm" data-dealer-receipt-upload-button @disabled($combinedAllSaved || !$combinedBaseEligible)>Upload document</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-dealer-receipt-clear aria-label="Undo selected authorization letter" hidden>Undo</button>
                    </div>
                    <p class="dealer-receipt-drop-error" data-dealer-receipt-error role="alert" hidden></p>
                </form>
            @endif
            @if($combinedBaseEligible && $combinedAllHaveAuth && $combinedPrimaryAuthDoc && !$combinedAllSaved)
                <form id="undo-dealer-receipt-document-combined-{{ $combinedPrimaryAuthDoc->id }}" method="POST" action="{{ route('lto.receipt-documents.undo', [$record, $combinedPrimaryAuthDoc]) }}" data-snap-on-submit="[data-dealer-combined-recipient-card]" hidden>
                    @csrf
                    <input type="hidden" name="transmittal_stage" value="{{ $combinedPrimaryStage }}">
                    @foreach($combinedStages as $syncStage)
                        <input type="hidden" name="sync_stages[]" value="{{ $syncStage }}">
                    @endforeach
                    @if(!empty($navFrom))
                        <input type="hidden" name="from" value="{{ $navFrom }}">
                    @endif
                    @if(request()->boolean('modal'))
                        <input type="hidden" name="modal" value="1">
                    @endif
                </form>
            @endif
        </div>
    </div>
</div>
