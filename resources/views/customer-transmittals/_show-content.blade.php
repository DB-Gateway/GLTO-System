@php
    $embedded = $embedded ?? false;
    $returnRecordId = $returnRecordId ?? null;
    $isCncTransmittalViewer = auth()->user()->isCNC();
    $vehicleSection = $isCncTransmittalViewer || auth()->user()->isDealerPortalViewer() ? 'vehicle' : 'transmittal';
    $transmittalLabel = auth()->user()->transmittalLabel();
    $isTransmitted = $transmittal->isTransmitted();
    $formDisplayStatus = $transmittal->displayStatus(auth()->user());
    $isPhysicalPlate = $transmittal->isPhysicalPlate();
    $documentScoped = $transmittal->isDocumentScoped();
    $isPartialForm = !$isCncTransmittalViewer && $transmittal->isPartial();
    $linkedRecords = $transmittal->linkedRecords();
    $vehicles = $transmittal->formVehicles();
    $vehicleCount = max($linkedRecords->count(), count($vehicles));
    $transmittedVehicleCount = match (true) {
        $isCncTransmittalViewer => $linkedRecords->filter(fn ($record) => $record->hasBankTransmittalCompleted())->count(),
        !$isTransmitted => 0,
        $transmittal->isTransferred() => $linkedRecords->count(),
        default => $linkedRecords->filter(fn ($record) => $record->hasCompletedTransmittal(auth()->user()))->count(),
    };
    $isPrintMode = $printMode ?? false;

    $initialTransmittal = $isPhysicalPlate ? $linkedRecords->first()?->customerTransmittal : null;
    $step2Exists = $linkedRecords->contains(fn ($record) => $record->physical_plate_transmittal_id !== null);
    $step2AwaitingStep1Confirmation = $linkedRecords->filter(fn ($record) => $record->requiresTwoTransmittals())
        ->isNotEmpty() && $linkedRecords->filter(fn ($record) => $record->requiresTwoTransmittals())->every(fn ($record) => !$record->step1TransmittalConfirmed());
    $step2Locked = !$isTransmitted || $step2AwaitingStep1Confirmation;

    $uploadCards = collect($documentSteps ?? [])->values();
    $signedDocumentStepCount = $uploadCards->filter(fn ($card) => ($card['form'] ?? null)?->isTransmitted())->count();
    $allTransmittals = collect($allTransmittals ?? [$transmittal])->unique('id')->values();
    $extraTransmittalCards = collect($extraTransmittalCards ?? [])->values();
    $hidePrintableButtons = $hidePrintableButtons ?? false;
    $defaultTransmittalButtonLabel = $transmittal->isTransferred()
        ? (filled($transmittal->document_plan['to_area'] ?? null) ? 'Transmittal to '.$transmittal->document_plan['to_area'].' LTO' : 'Transmittal to Origin LTO')
        : $transmittal->header();
    $printableTransmittals = collect($printableTransmittals ?? ($canPrint ? [[
        'form' => $transmittal,
        'modalId' => 'transmittal-document-modal',
        'modalTitleId' => 'transmittal-document-modal-title',
        'buttonLabel' => $defaultTransmittalButtonLabel,
        'isPrintOpen' => $isPrintMode,
    ]] : []))->values();
    $currentPrintableButtonLabel = $printableTransmittals->first(fn ($entry) => $entry['form']->is($transmittal))['buttonLabel'] ?? $defaultTransmittalButtonLabel;
    $showTransmittalHeadingActions = !$embedded
        || !empty($primaryFormUrl)
        || (!$hidePrintableButtons && $printableTransmittals->isNotEmpty())
        || auth()->user()->can('administer-processing-records');
    $totalVisibleCardsCount = $documentScoped
        ? $uploadCards->count() + $extraTransmittalCards->count()
        : $allTransmittals->count();
    $signedVisibleCardsCount = $documentScoped
        ? $signedDocumentStepCount + $extraTransmittalCards->filter(fn ($card) => ($card['form'] ?? null)?->isTransmitted())->count()
        : $allTransmittals->filter(fn ($form) => $form->isTransmitted())->count();
    $simplifiedTransmittalHeading = $allTransmittals
        ->map(fn ($form) => $form->isTransferred() ? 'Transmittal to '.$form->destinationLabel() : $form->header())
        ->unique()
        ->implode(' · ');
    if ($simplifiedTransmittalHeading === '') {
        $simplifiedTransmittalHeading = $transmittal->isTransferred() ? 'Transmittal to '.$transmittal->destinationLabel() : $transmittal->header();
    }
    $currentPrintableEntry = $printableTransmittals->first(fn ($entry) => $entry['form']->is($transmittal));
    $extraCardsAllUploaded = $extraTransmittalCards->every(fn ($card) => (($card['form'] ?? null)?->isTransmitted() && filled($card['form']->path)) && empty($card['canUploadBankReceipt']));
    $isItAdminTransmittalViewer = auth()->user()->can('administer-processing-records');
    $allEmbeddedTransmittalsUploaded = false;
    if ($embedded && !$isItAdminTransmittalViewer) {
        if ($documentScoped) {
            $allEmbeddedCards = $uploadCards->concat($extraTransmittalCards);
            $allEmbeddedTransmittalsUploaded = $allEmbeddedCards->isNotEmpty()
                && $allEmbeddedCards->every(fn ($card) => (($card['form'] ?? null)?->isTransmitted() && filled($card['form']->path)) && empty($card['canUploadBankReceipt']));
        } elseif ($isPhysicalPlate) {
            $allEmbeddedTransmittalsUploaded = $isTransmitted && filled($transmittal->path) && empty($canUploadBankReceipt) && $extraCardsAllUploaded;
        } elseif ($isPartialForm) {
            $plateStepForm = $linkedRecords->first()?->physicalPlateTransmittal;
            $plateStepUploaded = $plateStepForm && $plateStepForm->isTransmitted() && filled($plateStepForm->path);
            $allEmbeddedTransmittalsUploaded = $isTransmitted && filled($transmittal->path) && $plateStepUploaded && $extraCardsAllUploaded;
        } else {
            $allEmbeddedTransmittalsUploaded = $isTransmitted && filled($transmittal->path) && empty($canUploadBankReceipt) && $extraCardsAllUploaded;
        }
    }
    $hideEmbeddedCurrentCard = $embedded && !$isItAdminTransmittalViewer && $isTransmitted && filled($transmittal->path) && empty($canUploadBankReceipt);
@endphp
<div class="rfp-page" data-transmittal-display-status="{{ $formDisplayStatus }}">
    @if($showTransmittalHeadingActions)
    <div class="rfp-page-heading no-print">
        <div class="rfp-actions" style="margin-left:auto;justify-content:flex-end">
            @unless($embedded)
                <x-back-link :fallback="route('customer-transmittals.index')" />
            @endunless
            @if(!empty($primaryFormUrl))
                <a href="{{ $primaryFormUrl }}" class="btn btn-secondary">View Initial Form</a>
            @endif
            @unless($hidePrintableButtons)
                @foreach($printableTransmittals as $printableEntry)
                    <button type="button"
                            class="btn btn-primary"
                            data-transmittal-document-open="{{ $printableEntry['modalId'] }}"
                            aria-haspopup="dialog"
                            aria-controls="{{ $printableEntry['modalId'] }}"
                            aria-expanded="{{ !empty($printableEntry['isPrintOpen']) ? 'true' : 'false' }}">
                        {{ $printableEntry['buttonLabel'] }}
                    </button>
                @endforeach
            @endunless
            @can('administer-processing-records')
                @php
                    $adminTransmittalForms = $allTransmittals
                        ->concat($uploadCards->pluck('form')->filter())
                        ->concat($extraTransmittalCards->pluck('form')->filter())
                        ->unique('id')
                        ->values();
                    $hasMultipleAdminForms = $adminTransmittalForms->count() > 1;
                    $trPrereqService = app(\App\Services\AdminUndoPrerequisiteService::class);
                @endphp
                @foreach($adminTransmittalForms as $adminForm)
                    @php
                        $adminFormSuffix = $hasMultipleAdminForms ? ' ('.$adminForm->reference().')' : '';
                        $trPlan = $trPrereqService->forTransmittal($adminForm);
                        $trStepBadge = $trPlan['step_label'] ?? null;
                        $trScanBlocker = $trPlan['undo_scan']['blockers'][0] ?? null;
                        $trDeleteBlocker = $trPlan['delete']['blockers'][0] ?? null;
                    @endphp
                    @if(filled($adminForm->path))
                        <form method="POST" action="{{ route('customer-transmittals.admin.undo-scan', $adminForm) }}" data-confirm="Undo the signed scan upload on {{ $adminForm->reference() }}? Returned to Pending.{{ $trScanBlocker ? ' Prerequisite(s) will be cleared automatically first: '.$trScanBlocker['message'] : '' }}" data-confirm-title="Undo signed scan?" data-confirm-accept="Undo scan" data-confirm-tone="warning" data-confirm-password style="margin:0;">
                            @csrf
                            <button type="submit" class="btn btn-secondary" @if($trScanBlocker) title="Will auto-resolve prerequisite: {{ $trScanBlocker['message'] }}" @endif style="display:inline-flex;align-items:center;gap:6px;">
                                <span>Undo Signed Scan{{ $adminFormSuffix }}</span>
                                @if($trStepBadge)
                                    <span style="display:inline-flex;align-items:center;padding:1px 6px;border-radius:9999px;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;background:{{ $trScanBlocker ? '#fef3c7' : '#eff6ff' }};color:{{ $trScanBlocker ? '#92400e' : '#1d4ed8' }};border:1px solid {{ $trScanBlocker ? '#fcd34d' : '#bfdbfe' }};">{{ $trStepBadge }}</span>
                                @endif
                            </button>
                        </form>
                        @if($trScanBlocker)
                            <span style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;">
                                <span>Prerequisite: {{ $trScanBlocker['message'] }}</span>
                                @if(!empty($trScanBlocker['url']))
                                    <a href="{{ $trScanBlocker['url'] }}" style="color:#b45309;text-decoration:underline;font-weight:700;">Open {{ $trScanBlocker['link_label'] ?: 'prerequisite' }} &rarr;</a>
                                @endif
                            </span>
                        @endif
                    @endif
                    @if(filled($adminForm->bank_receipt_path))
                        <form method="POST" action="{{ route('customer-transmittals.admin.undo-bank-receipt', $adminForm) }}" data-confirm="Undo the bank transmittal receipt on {{ $adminForm->reference() }}?" data-confirm-title="Undo bank receipt?" data-confirm-accept="Undo receipt" data-confirm-tone="warning" data-confirm-password style="margin:0;">
                            @csrf
                            <button type="submit" class="btn btn-secondary" style="display:inline-flex;align-items:center;gap:6px;">
                                <span>Undo Bank Receipt{{ $adminFormSuffix }}</span>
                                @if($trStepBadge)
                                    <span style="display:inline-flex;align-items:center;padding:1px 6px;border-radius:9999px;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;">{{ $trStepBadge }}</span>
                                @endif
                            </button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('customer-transmittals.admin.destroy', $adminForm) }}" data-confirm="Delete transmittal {{ $adminForm->reference() }} and unlink its vehicle(s)? This can be undone from Activity Logs.{{ $trDeleteBlocker ? ' Prerequisite(s) will be cleared automatically first: '.$trDeleteBlocker['message'] : '' }}" data-confirm-title="Delete transmittal?" data-confirm-accept="Delete transmittal" data-confirm-tone="danger" data-confirm-password style="margin:0;">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-secondary" @if($trDeleteBlocker) title="Will auto-resolve prerequisite: {{ $trDeleteBlocker['message'] }}" @endif style="color:#dc2626;border-color:#fca5a5;">Delete Transmittal{{ $adminFormSuffix }}</button>
                    </form>
                    @if(!$trScanBlocker && $trDeleteBlocker)
                        <span style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;">
                            <span>Prerequisite: {{ $trDeleteBlocker['message'] }}</span>
                            @if(!empty($trDeleteBlocker['url']))
                                <a href="{{ $trDeleteBlocker['url'] }}" style="color:#b45309;text-decoration:underline;font-weight:700;">Open {{ $trDeleteBlocker['link_label'] ?: 'prerequisite' }} &rarr;</a>
                            @endif
                        </span>
                    @endif
                @endforeach
            @endcan
        </div>
    </div>
    @endif

    @unless($hideSignedSection ?? false)
    <div @class(['rfp-registration-grid-container', 'no-print', 'rfp-registration-grid-container--embedded' => $embedded]) @if($allEmbeddedTransmittalsUploaded) hidden style="display:none;" @endif>
        <div class="rfp-registration-main-column">
            <section class="rfp-section rfp-registration" id="signedTransmittal">
                <div id="transmittal-pending-uploads-bar" class="rfp-pending-bar gls-save-all-floating no-print" data-transmittal-pending-bar role="region" aria-label="Selected transmittal files">
                    <div class="gls-save-all-floating-header">
                        <div class="gls-save-all-floating-summary">
                            <span class="gls-save-all-floating-badge" aria-hidden="true">✓</span>
                            <strong class="gls-save-all-floating-title" id="transmittal-pending-uploads-title" data-transmittal-pending-title>Documents selected for upload (<span data-transmittal-pending-count>0</span>)</strong>
                        </div>
                        <button type="button" class="gls-save-all-floating-minimize" data-floating-save-all-minimize aria-expanded="true" aria-label="Minimize Save all panel" title="Minimize Save all panel">−</button>
                    </div>
                    <div class="gls-save-all-floating-actions">
                        <button type="button" id="transmittal-banner-save-all-btn" class="btn btn-primary btn-sm" style="font-weight:700;" data-transmittal-save-all-btn disabled>
                            Save all (<span data-transmittal-pending-count>0</span>)
                        </button>
                        <button type="button" id="transmittal-clear-all-drafts-btn" class="btn btn-secondary btn-sm" style="background:#fff; color:#dc2626; border-color:#fca5a5;" data-transmittal-clear-all-btn>
                            Clear all staged
                        </button>
                    </div>
                </div>
                <div class="rfp-registration-vehicles">
                    <div class="rfp-registration-vehicle">
                        <div class="rfp-registration-vehicle-heading">
                            <div>
                                <h3>{{ $simplifiedTransmittalHeading }}</h3>
                                <p>
                                    Prepared by <strong>{{ $transmittal->prepared_by_name ?: 'LTO Staff' }}</strong>
                                    @if($transmittal->received_by)
                                        · Recipient: <strong>{{ $transmittal->received_by }}</strong>
                                    @endif
                                </p>
                            </div>
                        </div>

                        @if($documentScoped)
                            <div @class(['rfp-registration-files', 'rfp-registration-files--single' => $uploadCards->count() <= 1, 'rfp-registration-files--multi' => $uploadCards->count() > 1])>
                                @foreach($uploadCards as $card)
                                    @include('customer-transmittals._document-upload-step', ['card' => $card])
                                @endforeach
                            </div>
                        @elseif($isPhysicalPlate)
                            <div class="rfp-registration-files rfp-registration-files--two-step">
                                <div class="transmittal-step-container rfp-registration-file has-document" style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;" @if($embedded && $initialTransmittal && $initialTransmittal->isTransmitted() && filled($initialTransmittal->path)) hidden style="display:none;" @endif>
                                    <div class="rfp-registration-file-heading">
                                        <strong>Initial Transmittal Form Scan (OR/CR)</strong>
                                        <span>Signed OR/CR Uploaded</span>
                                    </div>
                                    @if($initialTransmittal && $initialTransmittal->isTransmitted())
                                        <div class="rfp-registration-file-row">
                                            <a class="rfp-registration-download rfp-doc-preview-trigger"
                                               href="{{ route('customer-transmittals.preview', $initialTransmittal) }}"
                                               data-preview-url="{{ route('customer-transmittals.preview', $initialTransmittal) }}"
                                               data-download-url="{{ route('customer-transmittals.preview', [$initialTransmittal, 'download' => 1]) }}"
                                               data-doc-title="Signed Transmittal Form Scan (OR/CR — Step 1)"
                                               data-filename="{{ $initialTransmittal->original_name ?: 'signed-transmittal.pdf' }}"
                                               data-doc-vehicle="{{ $initialTransmittal->reference() }}"
                                               data-audit="Uploaded by {{ $initialTransmittal->uploadedBy?->name ?: 'LTO team' }}"
                                               aria-haspopup="dialog"
                                               aria-controls="rfp-document-viewer-modal"
                                               data-loading-skip
                                               title="Open {{ $initialTransmittal->reference() }} signed transmittal scan">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <x-attachment-icon :filename="$initialTransmittal->original_name ?: 'signed-transmittal.pdf'" :mime="$initialTransmittal->mime_type ?: 'application/pdf'" />
                                                <span class="rfp-doc-filename-text">{{ $initialTransmittal->reference() }} ({{ $initialTransmittal->original_name ?: 'signed-transmittal' }})</span>
                                            </a>
                                            @php
                                                $initialPrintableEntry = $printableTransmittals->first(fn ($entry) => $entry['form']->is($initialTransmittal));
                                                $initialButtonLabel = $initialPrintableEntry['buttonLabel'] ?? ($initialTransmittal->isTransferred() ? 'Transmittal to '.$initialTransmittal->destinationLabel() : $initialTransmittal->header());
                                            @endphp
                                            @if($embedded && $initialPrintableEntry)
                                                <button type="button" class="btn btn-secondary btn-sm" data-transmittal-document-open="{{ $initialPrintableEntry['modalId'] }}" aria-haspopup="dialog" aria-controls="{{ $initialPrintableEntry['modalId'] }}">{{ $initialButtonLabel }}</button>
                                            @elseif(!$embedded)
                                                <a href="{{ \App\Support\UnifiedShowUrl::forTransmittal($initialTransmittal, $linkedRecords->first(), auth()->user()) }}" class="btn btn-secondary btn-sm">{{ $initialButtonLabel }}</a>
                                            @endif
                                        </div>
                                        @if($initialTransmittal->transmitted_at)
                                            <p class="rfp-hint">{{ $initialTransmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                        @endif
                                    @else
                                        <p class="rfp-hint">Initial OR/CR transmittal confirmed.</p>
                                    @endif
                                </div>

                                <div class="transmittal-step-container rfp-registration-file {{ $isTransmitted ? 'has-document' : '' }}" style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;" @if($hideEmbeddedCurrentCard) hidden style="display:none;" @endif>
                                    @if($currentPrintableEntry)
                                    <div style="display:flex;align-items:center;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
                                        <button type="button" class="btn btn-primary btn-sm" data-transmittal-document-open="{{ $currentPrintableEntry['modalId'] }}" aria-haspopup="dialog" aria-controls="{{ $currentPrintableEntry['modalId'] }}" aria-expanded="{{ !empty($currentPrintableEntry['isPrintOpen']) ? 'true' : 'false' }}">{{ $currentPrintableEntry['buttonLabel'] }}</button>
                                    </div>
                                    @endif
                                    <div class="rfp-registration-file-heading">
                                        <strong>Signed Physical Plate Transmittal Scan</strong>
                                        <span>{{ $isTransmitted ? 'Uploaded' : 'Required' }}</span>
                                    </div>
                                    @if($isTransmitted)
                                        <div class="rfp-registration-file-row">
                                            <a class="rfp-registration-download rfp-doc-preview-trigger"
                                               href="{{ route('customer-transmittals.preview', $transmittal) }}"
                                               data-preview-url="{{ route('customer-transmittals.preview', $transmittal) }}"
                                               data-download-url="{{ route('customer-transmittals.preview', [$transmittal, 'download' => 1]) }}"
                                               data-doc-title="Signed Physical Plate Transmittal Form Scan"
                                               data-filename="{{ $transmittal->original_name ?: 'signed-transmittal.pdf' }}"
                                               data-doc-vehicle="{{ $transmittal->reference() }}"
                                               data-audit="Uploaded by {{ $transmittal->uploadedBy?->name ?: 'LTO team' }}"
                                               aria-haspopup="dialog"
                                               aria-controls="rfp-document-viewer-modal"
                                               data-loading-skip
                                               title="Open {{ $transmittal->original_name ?: 'signed transmittal scan' }}">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <x-attachment-icon :filename="$transmittal->original_name ?: 'signed-transmittal.pdf'" :mime="$transmittal->mime_type ?: 'application/pdf'" />
                                                <span class="rfp-doc-filename-text">{{ $transmittal->original_name ?: 'signed-transmittal' }}</span>
                                            </a>
                                            @if($canUndo)
                                                <form method="POST" action="{{ route('customer-transmittals.undo', $transmittal) }}"
                                                      data-snap-on-submit="#signedTransmittal"
                                                      data-confirm="Undo this signed Physical Plate transmittal upload? The scan will be removed and all vehicles will return to Physical Plate Pending Transmittal."
                                                      data-confirm-title="Undo Physical Plate transmittal?" data-confirm-accept="Undo upload" data-confirm-tone="warning">
                                                    @csrf
                                                    @if(!empty($returnRecordId))
                                                        <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                                    @endif
                                                    @if(!empty($returnFrom))
                                                        <input type="hidden" name="from" value="{{ $returnFrom }}">
                                                    @endif
                                                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                                                </form>
                                            @endif
                                        </div>
                                        @error('document')
                                            <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                                        @enderror
                                        @if($transmittal->transmitted_at)
                                            <p class="rfp-hint">{{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                        @endif
                                    @elseif($canUpload)
                                        <form action="{{ route('customer-transmittals.upload', $transmittal) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                            @csrf
                                            @if(!empty($returnRecordId))
                                                <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                            @endif
                                            @if(!empty($returnFrom))
                                                <input type="hidden" name="from" value="{{ $returnFrom }}">
                                            @endif
                                            <div>
                                                <label class="rfp-field-label" for="signedTransmittalFile">Signed Physical Plate Transmittal File</label>
                                                <p class="rfp-registration-drop-hint">PDF, JPG or PNG · max 10 MB</p>
                                                <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required>
                                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status role="status" aria-live="polite"></p>
                                                @error('document')
                                                    <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div class="rfp-actions">
                                                <button type="submit" class="btn btn-primary">Upload Signed Transmittal</button>
                                            </div>
                                        </form>
                                    @else
                                        <p class="rfp-hint">{{ $linkedRecords->contains(fn ($record) => !$record->step1TransmittalConfirmed()) ? ($transmittal->isCncDestination() ? 'Step 2 is locked. CNC must confirm Transmittal for the first transmittal of every vehicle.' : 'Step 2 is locked. The dealer must click Save Received Items for the first transmittal of every vehicle.') : 'Awaiting LTO Staff to upload the signed Physical Plate transmittal scan.' }}</p>
                                    @endif
                                </div>
                                @if(!empty($canViewBankReceipt))
                                    @include('customer-transmittals._bank-receipt-card', [
                                        'receiptForm' => $transmittal,
                                        'canUploadReceipt' => $canUploadBankReceipt ?? false,
                                        'canUndoReceipt' => $canUndoBankReceipt ?? false,
                                        'nested' => false,
                                        'isCurrentForm' => true,
                                        'returnRecordId' => $returnRecordId ?? null,
                                        'returnFrom' => $returnFrom ?? null,
                                    ])
                                @endif
                            </div>
                        @elseif($isPartialForm)
                            <div class="rfp-registration-files rfp-registration-files--two-step">
                                <div class="transmittal-step-container rfp-registration-file {{ $isTransmitted ? 'has-document' : '' }}" style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;" @if($hideEmbeddedCurrentCard) hidden style="display:none;" @endif>
                                    @if($currentPrintableEntry)
                                    <div style="display:flex;align-items:center;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
                                        <button type="button" class="btn btn-primary btn-sm" data-transmittal-document-open="{{ $currentPrintableEntry['modalId'] }}" aria-haspopup="dialog" aria-controls="{{ $currentPrintableEntry['modalId'] }}" aria-expanded="{{ !empty($currentPrintableEntry['isPrintOpen']) ? 'true' : 'false' }}">{{ $currentPrintableEntry['buttonLabel'] }}</button>
                                    </div>
                                    @endif
                                    <div class="rfp-registration-file-heading">
                                        <strong>Signed Transmittal Form Scan</strong>
                                        <span>{{ $isTransmitted ? 'Uploaded' : 'Required' }}</span>
                                    </div>
                                    @if($isTransmitted)
                                        <div class="rfp-registration-file-row">
                                            <a class="rfp-registration-download rfp-doc-preview-trigger"
                                               href="{{ route('customer-transmittals.preview', $transmittal) }}"
                                               data-preview-url="{{ route('customer-transmittals.preview', $transmittal) }}"
                                               data-download-url="{{ route('customer-transmittals.preview', [$transmittal, 'download' => 1]) }}"
                                               data-doc-title="Signed Transmittal Form Scan (OR/CR — Step 1)"
                                               data-filename="{{ $transmittal->original_name ?: 'signed-transmittal.pdf' }}"
                                               data-doc-vehicle="{{ $transmittal->reference() }}"
                                               data-audit="Uploaded by {{ $transmittal->uploadedBy?->name ?: 'LTO team' }}"
                                               aria-haspopup="dialog"
                                               aria-controls="rfp-document-viewer-modal"
                                               data-loading-skip
                                               title="Open {{ $transmittal->original_name ?: 'signed transmittal scan' }}">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <x-attachment-icon :filename="$transmittal->original_name ?: 'signed-transmittal.pdf'" :mime="$transmittal->mime_type ?: 'application/pdf'" />
                                                <span class="rfp-doc-filename-text">{{ $transmittal->original_name ?: 'signed-transmittal' }}</span>
                                            </a>
                                            @if($canUndo && !$step2Exists)
                                                <form method="POST" action="{{ route('customer-transmittals.undo', $transmittal) }}"
                                                      data-snap-on-submit="#signedTransmittal"
                                                      data-confirm="Undo this signed OR/CR transmittal upload? The scan will be removed and all vehicles in this form will return to Pending Transmittal."
                                                      data-confirm-title="Undo signed transmittal?" data-confirm-accept="Undo upload" data-confirm-tone="warning">
                                                    @csrf
                                                    @if(!empty($returnRecordId))
                                                        <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                                    @endif
                                                    @if(!empty($returnFrom))
                                                        <input type="hidden" name="from" value="{{ $returnFrom }}">
                                                    @endif
                                                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                                                </form>
                                            @endif
                                        </div>
                                        @error('document')
                                            <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                                        @enderror
                                        @if($transmittal->transmitted_at)
                                            <p class="rfp-hint">{{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                        @endif
                                    @elseif($canUpload)
                                        <form action="{{ route('customer-transmittals.upload', $transmittal) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                            @csrf
                                            @if(!empty($returnRecordId))
                                                <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                            @endif
                                            @if(!empty($returnFrom))
                                                <input type="hidden" name="from" value="{{ $returnFrom }}">
                                            @endif
                                            <div>
                                                <label class="rfp-field-label" for="signedTransmittalFile">Signed Transmittal File</label>
                                                <p class="rfp-registration-drop-hint">PDF, JPG or PNG · max 10 MB</p>
                                                <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required>
                                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status role="status" aria-live="polite"></p>
                                                @error('document')
                                                    <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div class="rfp-actions">
                                                <button type="submit" class="btn btn-primary">Upload Signed OR/CR Transmittal</button>
                                            </div>
                                        </form>
                                    @else
                                        <p class="rfp-hint">Awaiting LTO Staff to upload the signed OR/CR transmittal scan.</p>
                                    @endif
                                </div>

                                @include('customer-transmittals._plate-step')
                            </div>
                        @else
                            <div @class(['rfp-registration-files', 'rfp-registration-files--two-step' => !empty($canViewBankReceipt), 'rfp-registration-files--single' => empty($canViewBankReceipt)])>
                                <div class="transmittal-step-container rfp-registration-file {{ $isTransmitted ? 'has-document' : '' }}" @if($hideEmbeddedCurrentCard) hidden style="display:none;" @endif>
                                    @if($currentPrintableEntry)
                                    <div style="display:flex;align-items:center;justify-content:flex-end;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
                                        <button type="button" class="btn btn-primary btn-sm" data-transmittal-document-open="{{ $currentPrintableEntry['modalId'] }}" aria-haspopup="dialog" aria-controls="{{ $currentPrintableEntry['modalId'] }}" aria-expanded="{{ !empty($currentPrintableEntry['isPrintOpen']) ? 'true' : 'false' }}">{{ $currentPrintableEntry['buttonLabel'] }}</button>
                                    </div>
                                    @endif
                                    <div class="rfp-registration-file-heading">
                                        <strong>Signed Transmittal Form Scan</strong>
                                        <span>{{ $isTransmitted ? 'Uploaded' : 'Required' }}</span>
                                    </div>

                                    @if($isTransmitted)
                                        <div class="rfp-registration-file-row">
                                            <a class="rfp-registration-download rfp-doc-preview-trigger"
                                               href="{{ route('customer-transmittals.preview', $transmittal) }}"
                                               data-preview-url="{{ route('customer-transmittals.preview', $transmittal) }}"
                                               data-download-url="{{ route('customer-transmittals.preview', [$transmittal, 'download' => 1]) }}"
                                               data-doc-title="Signed Transmittal Form Scan"
                                               data-filename="{{ $transmittal->original_name ?: 'signed-transmittal.pdf' }}"
                                               data-doc-vehicle="{{ $transmittal->reference() }}"
                                               data-audit="Uploaded by {{ $transmittal->uploadedBy?->name ?: 'LTO team' }}"
                                               aria-haspopup="dialog"
                                               aria-controls="rfp-document-viewer-modal"
                                               data-loading-skip
                                               title="Open {{ $transmittal->original_name ?: 'signed transmittal scan' }}">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <x-attachment-icon :filename="$transmittal->original_name ?: 'signed-transmittal.pdf'" :mime="$transmittal->mime_type ?: 'application/pdf'" />
                                                <span class="rfp-doc-filename-text">{{ $transmittal->original_name ?: 'signed-transmittal' }}</span>
                                            </a>
                                            @if($canUndo)
                                                <form method="POST" action="{{ route('customer-transmittals.undo', $transmittal) }}"
                                                      data-snap-on-submit="#signedTransmittal"
                                                      data-confirm="Undo this signed transmittal upload? The scan will be removed and all vehicles in this form will return to Pending Transmittal."
                                                      data-confirm-title="Undo signed transmittal?" data-confirm-accept="Undo upload" data-confirm-tone="warning">
                                                    @csrf
                                                    @if(!empty($returnRecordId))
                                                        <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                                    @endif
                                                    @if(!empty($returnFrom))
                                                        <input type="hidden" name="from" value="{{ $returnFrom }}">
                                                    @endif
                                                    <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                                                </form>
                                            @endif
                                        </div>
                                        @error('document')
                                            <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                                        @enderror
                                        @if($transmittal->transmitted_at)
                                            <p class="rfp-hint">{{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                        @endif
                                    @elseif($canUpload)
                                        <form action="{{ route('customer-transmittals.upload', $transmittal) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" id="signedTransmittalForm">
                                            @csrf
                                            @if(!empty($returnRecordId))
                                                <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                            @endif
                                            @if(!empty($returnFrom))
                                                <input type="hidden" name="from" value="{{ $returnFrom }}">
                                            @endif
                                            <div>
                                                <label class="rfp-field-label" for="signedTransmittalFile">Signed Transmittal File</label>
                                                <p class="rfp-registration-drop-hint">PDF, JPG or PNG · max 10 MB</p>
                                                <input type="file" name="document" id="signedTransmittalFile" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required>
                                                <p class="rfp-registration-drop-hint" data-transmittal-upload-status role="status" aria-live="polite"></p>
                                                @error('document')
                                                    <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div class="rfp-actions">
                                                <button type="submit" class="btn btn-primary">Upload Signed Transmittal</button>
                                            </div>
                                        </form>
                                    @else
                                        <p class="rfp-hint">Awaiting LTO Staff to upload the signed {{ strtolower($transmittalLabel) }} scan.</p>
                                    @endif
                                </div>
                                @if(!empty($canViewBankReceipt))
                                    @include('customer-transmittals._bank-receipt-card', [
                                        'receiptForm' => $transmittal,
                                        'canUploadReceipt' => $canUploadBankReceipt ?? false,
                                        'canUndoReceipt' => $canUndoBankReceipt ?? false,
                                        'nested' => false,
                                        'isCurrentForm' => true,
                                        'returnRecordId' => $returnRecordId ?? null,
                                        'returnFrom' => $returnFrom ?? null,
                                    ])
                                @endif
                            </div>
                        @endif
                        @if($extraTransmittalCards->isNotEmpty())
                            <div @class(['rfp-registration-files', 'rfp-registration-files--single' => $extraTransmittalCards->count() <= 1, 'rfp-registration-files--multi' => $extraTransmittalCards->count() > 1]) style="margin-top:12px;">
                                @foreach($extraTransmittalCards as $extraCard)
                                    @include('customer-transmittals._document-upload-step', ['card' => $extraCard])
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>
            </section>
        </div>

        @unless($embedded)
        @php
            $timelineSteps = $timelineSteps ?? [];
            $completedStepsCount = collect($timelineSteps)->where('status', 'completed')->count();
            $totalStepsCount = count($timelineSteps);
        @endphp
        <aside class="rfp-registration-sidebar">
            <div class="rfp-timeline-guide-card">
                <div class="rfp-timeline-guide-header">
                    <span class="badge" style="background:#1e293b; color:#fff; font-size:10px; font-weight:800; padding:2px 7px; letter-spacing:0.5px;">STEP-BY-STEP GUIDE</span>
                    <h3 style="margin:8px 0 2px 0; font-size:15px; font-weight:800; color:#0f172a;">Processing Lifecycle</h3>
                    <div style="margin:0; font-size:11.5px;">
                        {{ $completedStepsCount }} of {{ $totalStepsCount }} steps completed
                    </div>
                    <div style="margin-top:8px; background:#e2e8f0; height:5px; border-radius:3px; overflow:hidden;">
                        <div style="background:{{ $isTransmitted ? '#10b981' : '#0284c7' }}; height:100%; width:{{ $totalStepsCount > 0 ? round(($completedStepsCount / $totalStepsCount) * 100) : 0 }}%;"></div>
                    </div>
                </div>

                <div class="step-timeline rfp-guide-timeline">
                    @foreach($timelineSteps as $step)
                        @php
                            $statusClass = $step['status'] ?? 'pending';
                        @endphp
                        <div class="timeline-step-item step-{{ $statusClass }}">
                            <div class="step-node {{ $statusClass }}" aria-hidden="true">
                                @if($statusClass === 'completed')
                                    <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                @elseif($statusClass === 'current')
                                    ●
                                @elseif($statusClass === 'failed')
                                    ✕
                                @else
                                    {{ $step['step_number'] }}
                                @endif
                            </div>

                            <div class="step-card {{ $statusClass === 'current' ? 'is-current' : '' }}" style="padding:10px 12px;">
                                <div class="step-header" style="margin-bottom:4px;">
                                    <span class="step-title" style="font-size:12px;">Step {{ $step['step_number'] }}: {{ $step['title'] }}</span>
                                    @if($statusClass === 'completed')
                                        <span class="badge" style="background:#dcfce7; color:#166534; font-size:9.5px; padding:1px 5px;">Completed</span>
                                    @elseif($statusClass === 'current')
                                        <span class="badge" style="background:#dbeafe; color:#1e40af; font-size:9.5px; padding:1px 5px;">In Progress</span>
                                    @elseif($statusClass === 'failed')
                                        <span class="badge" style="background:#fee2e2; color:#991b1b; font-size:9.5px; padding:1px 5px;">Issue</span>
                                    @else
                                        <span class="badge" style="background:#f1f5f9; color:#64748b; font-size:9.5px; padding:1px 5px;">Upcoming</span>
                                    @endif
                                </div>

                                @include('components.registration-requirements', ['step' => $step])
                                @if(!empty($step['details']) && empty($step['customer_transmittal']))
                                    <p style="margin:0 0 4px;font-size:11px;color:#475569;line-height:1.45;">{{ $step['details'] }}</p>
                                @endif
                                @include('components.dealer-receipt-confirmation', ['step' => $step, 'receiptContext' => 'request'])
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </aside>
        @endunless
    </div>
    @endunless

    @php
        $groupTableTransmittals = $embedded ? $allTransmittals : collect([$transmittal]);
        $transmittalVehiclesPrefs = is_array(auth()->user()->table_preferences['customer-transmittal-vehicles'] ?? null)
            ? auth()->user()->table_preferences['customer-transmittal-vehicles']
            : [];
        $savedTransmittalVehiclesWidth = is_numeric($transmittalVehiclesPrefs['table_width'] ?? null) ? max(360, min(3000, (int) $transmittalVehiclesPrefs['table_width'])) : null;
        $savedTransmittalVehiclesHeight = is_numeric($transmittalVehiclesPrefs['table_height'] ?? null) ? max(180, min(2000, (int) $transmittalVehiclesPrefs['table_height'])) : null;
    @endphp
    @foreach($groupTableTransmittals as $groupForm)
    @php
        $groupLinkedRecords = $groupForm->linkedRecords();
        $groupVehicles = $groupForm->formVehicles();
        $groupVehicleCount = max($groupLinkedRecords->count(), count($groupVehicles));
        $groupDocumentScoped = $groupForm->isDocumentScoped();
        $groupIsPhysicalPlate = $groupForm->isPhysicalPlate();
    @endphp
    @if(!$embedded)
    <section class="rfp-section rfp-vehicle-details no-print {{ $savedTransmittalVehiclesWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" data-transmittal-included-vehicles @if($savedTransmittalVehiclesWidth !== null) style="--lto-table-width: {{ $savedTransmittalVehiclesWidth }}px;" @endif>
        <div class="rfp-section-body lto-table-heading">
            <div>
                <h2 class="rfp-section-title" style="margin-bottom:4px">Vehicles in Group of Transmittal</h2>
                <p class="rfp-hint">{{ $groupVehicleCount }} {{ $groupVehicleCount === 1 ? 'vehicle' : 'vehicles' }} included in {{ $groupForm->reference() }} ({{ $groupForm->header() }}).</p>
            </div>
        </div>
        <div class="table-responsive {{ $savedTransmittalVehiclesHeight !== null ? 'is-table-height-resized' : '' }}" data-table-compact="true" @if($savedTransmittalVehiclesHeight !== null) style="--lto-table-height: {{ $savedTransmittalVehiclesHeight }}px;" @endif>
            <table class="gls-table lto-style-table" data-table-key="customer-transmittal-vehicles" data-table-label="Vehicles in Group of Transmittal" data-table-fill-width="true" data-table-auto-width="true" data-table-row-height="auto" data-resizable-columns data-resizable-table>
                <thead>
                    <tr>
                        <th scope="col" data-column-key="row-index" data-min-width="56" data-table-pinned>#</th>
                        <th scope="col" data-column-key="cs-number" data-min-width="120">CS number</th>
                        <th scope="col" data-column-key="customer" data-min-width="150">Customer</th>
                        <th scope="col" data-column-key="vehicle-branch" data-min-width="170">Vehicle / Branch</th>
                        <th scope="col" data-column-key="chassis-engine" data-min-width="170">Chassis / Engine</th>
                        <th scope="col" data-column-key="plate-mv-file" data-min-width="140">Plate / MV File</th>
                        <th scope="col" data-column-key="requirements" data-min-width="180">Requirements</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($groupVehicles as $vehicle)
                        @php
                            $matchedRecord = $groupLinkedRecords->firstWhere('id', (int) ($vehicle['id'] ?? 0));
                            $originalCrConfirmed = filter_var($vehicle['has_original_cr'] ?? false, FILTER_VALIDATE_BOOLEAN);
                            $plateIncluded = filter_var($vehicle['has_physical_plate'] ?? false, FILTER_VALIDATE_BOOLEAN);
                            $plateAvailable = $matchedRecord ? (bool) $matchedRecord->has_physical_plate : $plateIncluded;
                            $vehicleCsDisplay = filled($vehicle['cs_no'] ?? null) ? mb_strtoupper((string) $vehicle['cs_no'], 'UTF-8') : '—';
                            $vehicleRowUrl = $matchedRecord
                                ? route('lto.show', [$matchedRecord, 'section' => $vehicleSection, 'transmittal_id' => $groupForm->id, 'from' => 'transmittals']).'#section-'.$vehicleSection
                                : null;
                        @endphp
                        <tr @if($vehicleRowUrl) data-row-href="{{ $vehicleRowUrl }}" tabindex="0" aria-label="View vehicle {{ $vehicleCsDisplay }}" @endif>
                            <td>{{ $loop->iteration }}</td>
                            <td>
                                <span class="unified-cs-no">{{ $vehicleCsDisplay }}</span>
                            </td>
                            <td>{{ $vehicle['customer'] ?? '—' }}</td>
                            <td>
                                {{ collect([$vehicle['brand'] ?? null, $vehicle['model'] ?? null])->filter()->implode(' ') ?: '—' }}
                                <div class="rfp-hint">
                                    {{ $vehicle['color'] ?? '' }}{{ filled($vehicle['color'] ?? null) && filled($vehicle['branch'] ?? null) ? ' · ' : '' }}{{ $vehicle['branch'] ?? '' }}
                                </div>
                            </td>
                            <td>
                                <span style="font-family:monospace">{{ $vehicle['chassis_no'] ?? '—' }}</span>
                                <div class="rfp-hint">{{ $vehicle['engine_no'] ?? '—' }}</div>
                            </td>
                            <td>
                                {{ $vehicle['plate_assignment'] ?? '—' }}
                                <div class="rfp-hint">MV: {{ $vehicle['mv_file_no'] ?? '—' }}</div>
                            </td>
                            <td>
                                @if($groupDocumentScoped)
                                    @php
                                        $includedDocuments = array_intersect_key(
                                            \App\Models\CustomerTransmittal::DOCUMENT_LABELS,
                                            array_flip($vehicle['transmitted_documents'] ?? [])
                                        );
                                    @endphp
                                    {{ implode(' · ', $includedDocuments) }}
                                    @if(!empty($vehicle['original_cr_for_cnc']))
                                        <div class="rfp-hint">Original CR (for CNC)</div>
                                    @endif
                                @elseif($groupForm->isFinancing())
                                    <div>CR Original Copy: {{ $originalCrConfirmed ? 'Confirmed for CNC transmittal only' : 'No' }}</div>
                                @else
                                    @if($isCncTransmittalViewer || !$groupIsPhysicalPlate)
                                        OR: {{ !empty($vehicle['official_receipt']) ? 'Yes' : 'No' }}
                                        · CR: {{ !empty($vehicle['certificate_of_registration']) ? 'Yes' : 'No' }}
                                    @endif
                                    <div>CR Original Copy: {{ $originalCrConfirmed ? 'Confirmed for CNC transmittal only' : 'No' }}</div>
                                    <div>Physical Plate Available: {{ $plateAvailable ? 'Yes' : 'No' }}</div>
                                @endif
                                @if($isCncTransmittalViewer && $matchedRecord && ($matchedRecord->has_original_cr || $matchedRecord->hasOriginalCrTransmittedToCnc()))
                                    @include('components.bank-transmittal-confirmation', ['record' => $matchedRecord, 'compact' => true, 'reloadOnSave' => true, 'term' => 'Transmittal'])
                                @elseif(($groupIsPhysicalPlate || $groupForm->isOriginalCr() || $groupForm->isOrCr() || $groupForm->isMixedFollowUp()) && !empty($vehicle['initial_transmittal_ref']))
                                    <div class="rfp-hint">Initial: {{ $vehicle['initial_transmittal_ref'] }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
    @endforeach

    @if($printableTransmittals->isNotEmpty())
        @foreach($printableTransmittals as $printableEntry)
            @php
                $pf = $printableEntry['form'];
                $pfModalId = $printableEntry['modalId'];
                $pfModalTitleId = $printableEntry['modalTitleId'];
                $pfVehicles = $pf->formVehicles();
                $pfPrintOpen = !empty($printableEntry['isPrintOpen']);
                $pfHasUploadedFile = $pf->isTransmitted() && filled($pf->path);
                $pfPreviewUrl = $pfHasUploadedFile ? route('customer-transmittals.preview', $pf) : null;
                $pfDownloadUrl = $pfHasUploadedFile ? route('customer-transmittals.preview', [$pf, 'download' => 1]) : null;
                $pfMime = strtolower((string) ($pf->mime_type ?? ''));
                $pfExt = strtolower(pathinfo((string) ($pf->original_name ?: $pf->path), PATHINFO_EXTENSION));
                $pfIsImage = $pfHasUploadedFile && (str_starts_with($pfMime, 'image/') || in_array($pfExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true));
            @endphp
            <div class="gls-modal rfp-document-modal {{ $pfPrintOpen ? 'open' : '' }}" id="{{ $pfModalId }}" data-transmittal-document-modal role="dialog" aria-modal="true" aria-labelledby="{{ $pfModalTitleId }}">
                <div class="modal-card rfp-document-modal-card">
                    <div class="modal-header">
                        <div>
                            <h3 class="modal-title" id="{{ $pfModalTitleId }}">
                                @if($pfHasUploadedFile)
                                    {{ $printableEntry['buttonLabel'] }} &middot; {{ $pf->reference() }}
                                @else
                                    Transmittal Print Preview &middot; {{ $pf->reference() }}
                                @endif
                            </h3>
                            @if($pfHasUploadedFile && $pf->isTransferred())
                                @php
                                    $pfFromArea = $pf->document_plan['from_area'] ?? null;
                                @endphp
                                <p class="rfp-hint" style="margin:2px 0 0 0;">
                                    Signed transmittal uploaded by {{ $pfFromArea ? $pfFromArea.' LTO' : 'Destination LTO' }}
                                    @if($pf->uploadedBy)
                                        ({{ $pf->uploadedBy->name }})
                                    @endif
                                    @if($pf->transmitted_at)
                                        &middot; {{ $pf->transmitted_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                                    @endif
                                </p>
                            @endif
                        </div>
                        <button type="button" class="modal-close" data-transmittal-document-close aria-label="Close transmittal form preview">&times;</button>
                    </div>
                    <div class="modal-body rfp-document-modal-body printable-area">
                        @if($pfHasUploadedFile)
                            @if($pfIsImage)
                                <div style="text-align:center;">
                                    <img src="{{ $pfPreviewUrl }}" alt="{{ $pf->original_name ?: 'Signed transmittal '.$pf->reference() }}" style="max-width:100%;height:auto;border-radius:6px;box-shadow:0 2px 10px rgba(15,23,42,0.12);">
                                </div>
                            @else
                                <iframe src="{{ $pfPreviewUrl }}" title="{{ $pf->original_name ?: 'Signed transmittal '.$pf->reference() }}" style="width:100%;min-height:74vh;border:0;border-radius:6px;background:#ffffff;"></iframe>
                            @endif
                        @else
                            @include('customer-transmittals._paper', [
                                'isPreview' => false,
                                'vehicles' => $pfVehicles,
                                'type' => $pf->type,
                                'header' => $pf->header(),
                                'stepNumber' => $pf->stepNumber(),
                                'stepDestination' => $pf->isCncDestination() ? 'cnc' : 'dealer',
                                'transferOriginArea' => $pf->isTransferred() ? ($pf->document_plan['to_area'] ?? null) : null,
                                'reference' => $pf->reference(),
                                'date' => $pf->created_at->timezone('Asia/Manila')->format('M d, Y'),
                                'preparedBy' => $pf->prepared_by_name,
                                'receivedBy' => $pf->received_by,
                            ])
                        @endif
                    </div>
                    <div class="modal-footer rfp-actions">
                        @if($pfHasUploadedFile)
                            @if(!empty($printableEntry['canUndo']))
                                <form method="POST" action="{{ route('customer-transmittals.undo', $pf) }}"
                                      data-snap-on-submit="#signedTransmittal"
                                      data-confirm="Undo this signed transmittal upload? The scan will be removed and the upload box will reappear."
                                      data-confirm-title="Undo signed transmittal?"
                                      data-confirm-accept="Undo upload"
                                      data-confirm-tone="warning"
                                      style="margin:0;margin-right:auto;">
                                    @csrf
                                    @if(!empty($returnRecordId))
                                        <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                                    @endif
                                    @if(!empty($returnFrom))
                                        <input type="hidden" name="from" value="{{ $returnFrom }}">
                                    @endif
                                    <button type="submit" class="btn btn-secondary">Undo</button>
                                </form>
                            @elseif(auth()->user()->can('administer-processing-records'))
                                @php
                                    $pfAdminPlan = app(\App\Services\AdminUndoPrerequisiteService::class)->forTransmittal($pf);
                                    $pfAdminScanBlocker = $pfAdminPlan['undo_scan']['blockers'][0] ?? null;
                                @endphp
                                <div style="display:inline-flex;align-items:center;gap:8px;margin-right:auto;flex-wrap:wrap;">
                                    <form method="POST" action="{{ route('customer-transmittals.admin.undo-scan', $pf) }}"
                                          data-confirm="Undo the signed transmittal scan on {{ $pf->reference() }}? Returned to Pending.{{ $pfAdminScanBlocker ? ' Prerequisite(s) will be cleared automatically first: '.$pfAdminScanBlocker['message'] : '' }}"
                                          data-confirm-title="Undo signed transmittal?"
                                          data-confirm-accept="Undo scan"
                                          data-confirm-tone="warning"
                                          data-confirm-password
                                          style="margin:0;">
                                        @csrf
                                        <button type="submit" class="btn btn-secondary">Undo</button>
                                    </form>
                                    @if($pfAdminScanBlocker)
                                        <span style="font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;">
                                            Prerequisite: {{ $pfAdminScanBlocker['message'] }}
                                        </span>
                                    @endif
                                </div>
                            @endif
                            <a href="{{ $pfDownloadUrl }}" class="btn btn-primary" data-loading-skip>Download Signed File</a>
                            <a href="{{ $pfPreviewUrl }}" target="_blank" rel="noopener" class="btn btn-secondary">Open in New Tab</a>
                        @else
                            <a href="{{ route('customer-transmittals.export', $pf) }}" class="btn btn-primary" data-loading-skip>Export PDF</a>
                            <a href="{{ route('customer-transmittals.print', $pf) }}" target="_blank" rel="noopener" class="btn btn-secondary">Print Form</a>
                        @endif
                        <button type="button" class="btn btn-secondary" data-transmittal-document-close>Close</button>
                    </div>
                </div>
            </div>
        @endforeach
        @once
        <script>
        (() => {
            const modal = document.getElementById('transmittal-document-modal');
            const modals = typeof document.querySelectorAll === 'function'
                ? [...document.querySelectorAll('[data-transmittal-document-modal]')]
                : [];
            if (!modals.length && modal) modals.push(modal);
            if (!modals.length) return;

            const bindTransmittalModal = currentModal => {
                const openSelector = currentModal.id
                    ? `[data-transmittal-document-open="${currentModal.id}"]`
                    : '[data-transmittal-document-open]';
                let openButtons = typeof document.querySelectorAll === 'function'
                    ? [...document.querySelectorAll(openSelector)]
                    : [];
                if (!openButtons.length && currentModal === modal) {
                    const fallback = document.querySelector('[data-transmittal-document-open]');
                    if (fallback) openButtons = [fallback];
                }
                if (!openButtons.length || currentModal.dataset.transmittalModalBound === '1') return;
                currentModal.dataset.transmittalModalBound = '1';

                const closeButtons = currentModal.querySelectorAll('[data-transmittal-document-close]');
                let activeOpenButton = openButtons[0];
                const open = trigger => {
                    activeOpenButton = trigger || openButtons[0];
                    currentModal.classList.add('open');
                    openButtons.forEach(btn => btn.setAttribute('aria-expanded', 'true'));
                    currentModal.querySelector('[data-transmittal-document-close]')?.focus();
                };
                const close = () => {
                    currentModal.classList.remove('open');
                    openButtons.forEach(btn => btn.setAttribute('aria-expanded', 'false'));
                    activeOpenButton?.focus();
                };

                openButtons.forEach(button => button.addEventListener('click', () => open(button)));
                closeButtons.forEach(button => button.addEventListener('click', close));
                document.addEventListener('keydown', event => {
                    if (event.key === 'Escape' && currentModal.classList.contains('open')) close();
                });
            };

            modals.forEach(bindTransmittalModal);
        })();
        </script>
        @endonce
    @endif

    @if($isPrintMode)
        @push('scripts')<script src="{{ asset('js/customer-transmittal-print.js') }}" defer></script>@endpush
    @endif
</div>
