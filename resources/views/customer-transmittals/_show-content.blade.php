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
    $transmittedVehicleCount = $isCncTransmittalViewer
        ? $linkedRecords->filter(fn ($record) => $record->hasBankTransmittalCompleted())->count()
        : ($isTransmitted ? $linkedRecords->filter(fn ($record) => $record->hasCompletedTransmittal(auth()->user()))->count() : 0);
    $isPrintMode = $printMode ?? false;

    $initialTransmittal = $isPhysicalPlate ? $linkedRecords->first()?->customerTransmittal : null;
    $step2Exists = $linkedRecords->contains(fn ($record) => $record->physical_plate_transmittal_id !== null);
    $step2AwaitingStep1Confirmation = $linkedRecords->filter(fn ($record) => $record->requiresTwoTransmittals())
        ->isNotEmpty() && $linkedRecords->filter(fn ($record) => $record->requiresTwoTransmittals())->every(fn ($record) => !$record->step1TransmittalConfirmed());
    $step2Locked = !$isTransmitted || $step2AwaitingStep1Confirmation;

    $uploadCards = collect($documentSteps ?? [])->values();
    $signedDocumentStepCount = $uploadCards->filter(fn ($card) => ($card['form'] ?? null)?->isTransmitted())->count();
@endphp
<div class="rfp-page">
    <div class="rfp-page-heading no-print">
        <div>
            <h1>{{ ($isCncTransmittalViewer || auth()->user()->isDealerPortalViewer()) ? $transmittalLabel : $transmittal->classificationLabel() }} - {{ $transmittal->reference() }}</h1>
            <p>
                {{ $transmittal->header() }}
                · {{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }}
                · Prepared {{ $transmittal->created_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                @if($transmittal->prepared_by_name)
                    by <strong>{{ $transmittal->prepared_by_name }}</strong>
                @endif
            </p>
        </div>
        <div class="rfp-actions" style="margin-left:auto;justify-content:flex-end">
            @unless($embedded)
                <x-back-link :fallback="route('customer-transmittals.index')" />
            @endunless
            @if(!empty($primaryFormUrl))
                <a href="{{ $primaryFormUrl }}" class="btn btn-secondary">View Initial Form</a>
            @endif
            @if($canPrint)
                <button type="button"
                        class="btn btn-primary"
                        data-transmittal-document-open
                        aria-haspopup="dialog"
                        aria-controls="transmittal-document-modal"
                        aria-expanded="{{ $isPrintMode ? 'true' : 'false' }}">
                    View Transmittal Form
                </button>
            @endif
        </div>
    </div>

    <div @class(['rfp-registration-grid-container', 'no-print', 'rfp-registration-grid-container--embedded' => $embedded])>
        <div class="rfp-registration-main-column">
            <section class="rfp-section rfp-registration" id="signedTransmittal" aria-labelledby="signed-transmittal-heading">
                <div class="rfp-section-body rfp-registration-heading">
                    <div>
                        <h2 class="rfp-section-title" id="signed-transmittal-heading">{{ $transmittalLabel }} Signed Form</h2>
                    </div>
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                        <span class="rfp-registration-summary">{{ $transmittedVehicleCount }} / {{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }} complete</span>
                    </div>
                </div>
                <div class="rfp-registration-progress">
                    <progress value="{{ $transmittedVehicleCount }}" max="{{ max(1, $vehicleCount) }}" aria-label="{{ $documentScoped ? 'Vehicles with completed transmittal requirements' : 'Vehicles with OR/CR and Physical Plate transmittals completed' }}">{{ $transmittedVehicleCount }} / {{ $vehicleCount }}</progress>
                    <span>
                        @if($documentScoped)
                            {{ $signedDocumentStepCount }} of {{ $uploadCards->count() }} signed {{ $uploadCards->count() === 1 ? 'transmittal' : 'transmittals' }} uploaded
                        @else
                            {{ $isTransmitted ? '1 / 1' : '0 / 1' }} signed form uploaded
                        @endif
                    </span>
                </div>

                <div class="rfp-registration-vehicles">
                    <div class="rfp-registration-vehicle">
                        <div class="rfp-registration-vehicle-heading">
                            <div>
                                <h3>
                                    <span>{{ $transmittal->reference() }}</span>
                                    &middot;
                                    {{ $transmittal->header() }}
                                </h3>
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
                                <div class="transmittal-step-container rfp-registration-file has-document" style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;">
                                    <span class="transmittal-step-label">STEP 1 · OR / CR</span>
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
                                            <a href="{{ route('customer-transmittals.show', $initialTransmittal) }}" class="btn btn-secondary btn-sm">View Step 1 Form</a>
                                        </div>
                                        <p class="rfp-hint">
                                            Step 1 transmittal {{ $initialTransmittal->reference() }} was uploaded
                                            @if($initialTransmittal->transmitted_at)
                                                on {{ $initialTransmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                                            @endif
                                            by {{ $initialTransmittal->uploadedBy?->name ?: 'LTO team' }}.
                                        </p>
                                    @else
                                        <p class="rfp-hint">Initial OR/CR transmittal confirmed.</p>
                                    @endif
                                </div>

                                <div class="transmittal-step-container rfp-registration-file {{ $isTransmitted ? 'has-document' : '' }}" style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;">
                                    <span class="transmittal-step-label" style="background:#92400e;">STEP 2 · PHYSICAL PLATE</span>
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
                                        <p class="rfp-hint">
                                            Uploaded by {{ $transmittal->uploadedBy?->name ?: 'LTO team' }}
                                            @if($transmittal->transmitted_at)
                                                on {{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                                            @endif
                                            @if($formDisplayStatus === 'Transmitted')
                                                · Physical Plate transmittal and receiving are complete.
                                            @elseif($transmittal->destinationType() === \App\Models\CustomerTransmittal::TYPE_FINANCING)
                                                · Signed Physical Plate transmittal uploaded. Status stays <strong>Pending Transmittal (CNC)</strong> until CNC confirms Bank Transmittal.
                                            @else
                                                · Signed Physical Plate transmittal uploaded. Status stays <strong>Pending Transmittal (Dealer)</strong> until Dealer confirms Physical Plate receiving.
                                            @endif
                                        </p>
                                    @elseif($canUpload)
                                        <p class="rfp-hint">Click <strong>View Transmittal Form</strong> above to review or print {{ $transmittal->reference() }}, collect signatures, then upload the signed scan below.</p>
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
                                                <p class="rfp-registration-drop-hint">Drag and drop a signed scan anywhere in this upload card, or choose a file below. Accepted formats: PDF, JPG, or PNG · Maximum 10 MB.</p>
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
                                        <p class="rfp-hint">{{ $linkedRecords->contains(fn ($record) => !$record->step1TransmittalConfirmed()) ? ($transmittal->isCncDestination() ? 'Step 2 is locked. CNC must confirm Bank Transmittal for the first transmittal of every vehicle.' : 'Step 2 is locked. The dealer must click Save Received Items for the first transmittal of every vehicle.') : 'Awaiting LTO Staff to upload the signed Physical Plate transmittal scan.' }}</p>
                                    @endif
                                </div>
                            </div>
                        @elseif($isPartialForm)
                            <div class="rfp-registration-files rfp-registration-files--two-step">
                                <div class="transmittal-step-container rfp-registration-file {{ $isTransmitted ? 'has-document' : '' }}" style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;">
                                    <span class="transmittal-step-label">STEP 1 · OR / CR</span>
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
                                        <p class="rfp-hint">
                                            Uploaded by {{ $transmittal->uploadedBy?->name ?: 'LTO team' }}
                                            @if($transmittal->transmitted_at)
                                                on {{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                                            @endif
                                        </p>
                                    @elseif($canUpload)
                                        <p class="rfp-hint">Click <strong>View Transmittal Form</strong> above to review or print {{ $transmittal->reference() }}, collect signatures, then upload the signed scan below.</p>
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
                                                <p class="rfp-registration-drop-hint">Drag and drop a signed scan anywhere in this upload card, or choose a file below. Accepted formats: PDF, JPG, or PNG · Maximum 10 MB.</p>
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
                            <div class="rfp-registration-files rfp-registration-files--single">
                                <div class="rfp-registration-file {{ $isTransmitted ? 'has-document' : '' }}">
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
                                        <p class="rfp-hint">
                                            Uploaded by {{ $transmittal->uploadedBy?->name ?: 'LTO team' }}
                                            @if($transmittal->transmitted_at)
                                                on {{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                                            @endif
                                            @if($formDisplayStatus === 'Transmitted')
                                                · All {{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle has' : 'vehicles have' }} a <strong>Completed Transmittal</strong>.
                                            @elseif($isCncTransmittalViewer || $transmittal->isFinancing())
                                                · Signed CNC transmittal scan uploaded for {{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }}. Status stays <strong>Pending Transmittal (CNC)</strong> until CNC confirms Bank Transmittal.
                                            @elseif($isPhysicalPlate)
                                                · Signed Physical Plate transmittal uploaded. Status stays <strong>Pending Transmittal (Dealer)</strong> until Dealer confirms Physical Plate receiving.
                                            @else
                                                · Signed transmittal uploaded for {{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }}. Status stays <strong>Pending Transmittal (Dealer)</strong> until Dealer completes customer receiving.
                                            @endif
                                        </p>
                                    @elseif($canUpload)
                                        <p class="rfp-hint">Click <strong>View Transmittal Form</strong> above to review or print {{ $transmittal->reference() }}, collect signatures, then upload the signed scan below.</p>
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
                                                <p class="rfp-registration-drop-hint">Drag and drop a signed scan anywhere in this upload card, or choose a file below. Accepted formats: PDF, JPG, or PNG · Maximum 10 MB.</p>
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
                                @if(!empty($step['date_time']))
                                    <div class="step-datetime {{ $statusClass }}" style="font-size:10px; padding:2px 6px; margin:2px 0 4px;" title="Step recorded timestamp">
                                        <svg width="11" height="11" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        <span>{{ $step['date_time'] }}</span>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </aside>
        @endunless
    </div>

    @if(!$embedded || $vehicleCount > 1 || $isCncTransmittalViewer)
    @php
        $transmittalVehiclesPrefs = is_array(auth()->user()->table_preferences['customer-transmittal-vehicles'] ?? null)
            ? auth()->user()->table_preferences['customer-transmittal-vehicles']
            : [];
        $savedTransmittalVehiclesWidth = is_numeric($transmittalVehiclesPrefs['table_width'] ?? null) ? max(360, min(3000, (int) $transmittalVehiclesPrefs['table_width'])) : null;
        $savedTransmittalVehiclesHeight = is_numeric($transmittalVehiclesPrefs['table_height'] ?? null) ? max(180, min(2000, (int) $transmittalVehiclesPrefs['table_height'])) : null;
    @endphp
    <section class="rfp-section rfp-vehicle-details no-print {{ $savedTransmittalVehiclesWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" data-transmittal-included-vehicles @if($savedTransmittalVehiclesWidth !== null) style="--lto-table-width: {{ $savedTransmittalVehiclesWidth }}px;" @endif>
        <div class="rfp-section-body lto-table-heading">
            <div>
                <h2 class="rfp-section-title" style="margin-bottom:4px">Vehicles in Group of Transmittal</h2>
                <p class="rfp-hint">{{ $vehicleCount }} {{ $vehicleCount === 1 ? 'vehicle' : 'vehicles' }} included in {{ $transmittal->reference() }} ({{ $transmittal->header() }}).</p>
            </div>
        </div>
        <div class="table-responsive {{ $savedTransmittalVehiclesHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedTransmittalVehiclesHeight !== null) style="--lto-table-height: {{ $savedTransmittalVehiclesHeight }}px;" @endif>
            <table class="gls-table lto-style-table" data-table-key="customer-transmittal-vehicles" data-table-label="Vehicles in Group of Transmittal" data-table-fill-width="true" data-resizable-columns data-resizable-table>
                <thead>
                    <tr>
                        <th scope="col">#</th>
                        <th scope="col">CS number</th>
                        <th scope="col">Customer</th>
                        <th scope="col">Vehicle / Branch</th>
                        <th scope="col">Chassis / Engine</th>
                        <th scope="col">Plate / MV File</th>
                        <th scope="col">Requirements</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($vehicles as $vehicle)
                        @php
                            $matchedRecord = $linkedRecords->firstWhere('id', (int) ($vehicle['id'] ?? 0));
                            $originalCrConfirmed = filter_var($vehicle['has_original_cr'] ?? false, FILTER_VALIDATE_BOOLEAN);
                            $plateIncluded = filter_var($vehicle['has_physical_plate'] ?? false, FILTER_VALIDATE_BOOLEAN);
                            $plateAvailable = $matchedRecord ? (bool) $matchedRecord->has_physical_plate : $plateIncluded;
                            $vehicleCsDisplay = filled($vehicle['cs_no'] ?? null) ? mb_strtoupper((string) $vehicle['cs_no'], 'UTF-8') : '—';
                            $vehicleRowUrl = $matchedRecord
                                ? route('lto.show', [$matchedRecord, 'section' => $vehicleSection, 'transmittal_id' => $transmittal->id, 'from' => 'transmittals']).'#section-'.$vehicleSection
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
                                @if($documentScoped)
                                    @php
                                        $includedDocuments = array_intersect_key(
                                            \App\Models\CustomerTransmittal::DOCUMENT_LABELS,
                                            array_flip($vehicle['transmitted_documents'] ?? [])
                                        );
                                    @endphp
                                    {{ implode(' · ', $includedDocuments) }}
                                @elseif($transmittal->isFinancing())
                                    <div>CR Original Copy: {{ $originalCrConfirmed ? 'Confirmed for CNC bank transmittal only' : 'No' }}</div>
                                @else
                                    @if($isCncTransmittalViewer || !$isPhysicalPlate)
                                        OR: {{ !empty($vehicle['official_receipt']) ? 'Yes' : 'No' }}
                                        · CR: {{ !empty($vehicle['certificate_of_registration']) ? 'Yes' : 'No' }}
                                    @endif
                                    <div>CR Original Copy: {{ $originalCrConfirmed ? 'Confirmed for CNC bank transmittal only' : 'No' }}</div>
                                    <div>Physical Plate Available: {{ $plateAvailable ? 'Yes' : 'No' }}</div>
                                @endif
                                @if($isCncTransmittalViewer && $matchedRecord && ($matchedRecord->has_original_cr || $matchedRecord->hasOriginalCrTransmittedToCnc()))
                                    @include('components.bank-transmittal-confirmation', ['record' => $matchedRecord, 'compact' => true, 'reloadOnSave' => true])
                                @elseif(($isPhysicalPlate || $transmittal->isOriginalCr() || $transmittal->isOrCr()) && !empty($vehicle['initial_transmittal_ref']))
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

    @if($canPrint)
        <div class="gls-modal rfp-document-modal {{ $isPrintMode ? 'open' : '' }}" id="transmittal-document-modal" role="dialog" aria-modal="true" aria-labelledby="transmittal-document-modal-title">
            <div class="modal-card rfp-document-modal-card">
                <div class="modal-header">
                    <h3 class="modal-title" id="transmittal-document-modal-title">Transmittal Print Preview &middot; {{ $transmittal->reference() }}</h3>
                    <button type="button" class="modal-close" data-transmittal-document-close aria-label="Close transmittal form preview">&times;</button>
                </div>
                <div class="modal-body rfp-document-modal-body printable-area">
                    @include('customer-transmittals._paper', [
                        'isPreview' => false,
                        'vehicles' => $vehicles,
                        'type' => $transmittal->type,
                        'header' => $transmittal->header(),
                        'stepNumber' => $transmittal->stepNumber(),
                        'stepDestination' => $transmittal->isCncDestination() ? 'cnc' : 'dealer',
                        'reference' => $transmittal->reference(),
                        'date' => $transmittal->created_at->timezone('Asia/Manila')->format('M d, Y'),
                        'preparedBy' => $transmittal->prepared_by_name,
                        'receivedBy' => $transmittal->received_by,
                    ])
                </div>
                <div class="modal-footer rfp-actions">
                    <a href="{{ route('customer-transmittals.export', $transmittal) }}" class="btn btn-primary" data-loading-skip>Export PDF</a>
                    <a href="{{ route('customer-transmittals.print', $transmittal) }}" target="_blank" rel="noopener" class="btn btn-secondary">Print Form</a>
                    <button type="button" class="btn btn-secondary" data-transmittal-document-close>Close</button>
                </div>
            </div>
        </div>
        <script>
        (() => {
            const modal = document.getElementById('transmittal-document-modal');
            const openButton = document.querySelector('[data-transmittal-document-open]');
            if (!modal || !openButton) return;

            const closeButtons = modal.querySelectorAll('[data-transmittal-document-close]');
            const open = () => {
                modal.classList.add('open');
                openButton.setAttribute('aria-expanded', 'true');
                modal.querySelector('[data-transmittal-document-close]')?.focus();
            };
            const close = () => {
                modal.classList.remove('open');
                openButton.setAttribute('aria-expanded', 'false');
                openButton.focus();
            };

            openButton.addEventListener('click', open);
            closeButtons.forEach(button => button.addEventListener('click', close));
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape' && modal.classList.contains('open')) close();
            });
        })();
        </script>
    @endif

    @if($isPrintMode)
        @push('scripts')<script src="{{ asset('js/customer-transmittal-print.js') }}" defer></script>@endpush
    @endif
</div>
