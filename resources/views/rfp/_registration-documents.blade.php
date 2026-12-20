@if($rfp->request_type === 'LTO Registration Fees')
@php
    $registrationUser = auth()->user();
    $selectedImportedAsRegistered = $selectedImportedAsRegistered ?? false;
    $displayText = $displayText ?? fn ($value) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bLTMS\b/i', '', (string) ($value ?? ''))));
    $displayRfpPlate = $displayRfpPlate ?? fn ($item) => $item->displayPlate(null);
    $hideRegistrationIdentityToggles = (bool) ($hideRegistrationIdentityToggles ?? false);
    $forceMinimizedIdentity = (bool) ($forceMinimizedIdentity ?? false);
    $isCncRegistrationViewer = $registrationUser->isCNC();
    $canViewRegistrationFees = $registrationUser->canViewRfpFees();
    $registrationActiveUser = strtolower(trim((string) $registrationUser->status)) === 'active';
    $isDestinationReturnedRfp = $rfp->isDestinationReturnedTransferFor($registrationUser);
    $isStrictReturnedReadOnlyRfp = $rfp->isReadOnlyReturnedTransferFor($registrationUser);
    $isRegistrationUploader = !$isDestinationReturnedRfp && $registrationUser->can('upload-registration-documents');
    $mayUploadRegistration = $isRegistrationUploader && !$selectedImportedAsRegistered && $rfp->canUploadRegistrationDocuments();
    $mayUndoRegistration = $isRegistrationUploader && !$selectedImportedAsRegistered && $registrationActiveUser
        && in_array($rfp->status, ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered'], true);
    $mayUploadRegistration = $mayUploadRegistration || $mayUndoRegistration;
    $canManageRegistrationVehicles = !$isStrictReturnedReadOnlyRfp && $registrationUser->can('manage-vehicle-records');
    $mayUpdateOriginalCr = $canManageRegistrationVehicles && !in_array($rfp->status, ['Cancelled', 'Rejected'], true) && !$rfp->isAwaitingTransfer();
    $mayReviewRegistration = false;
    $mayDownloadRegistration = $registrationActiveUser && ($registrationUser->canProcessLTO() || $registrationUser->isDealerPortalViewer() || $registrationUser->isDealerGM() || $registrationUser->isCNC() || $registrationUser->isLTOAdmin() || $registrationUser->isGM() || (int) $rfp->requested_by === (int) $registrationUser->id);
    $isGroupView = $isGroupView ?? false;
    $groupRecordIds = $groupRecordIds ?? [];
    $embeddedSingleRecordId = ($embedded ?? false) && !$isGroupView && isset($record) && $record !== null ? (int) $record->id : null;
    $registrationItems = $selectedImportedAsRegistered
        ? $rfp->items->filter(fn ($vehicle) => (int) $vehicle->lto_record_id === $selectedRecordId && $vehicle->record?->wasImportedClosed())->values()
        : ($embeddedSingleRecordId !== null
            ? $rfp->items->filter(fn ($vehicle) => (int) $vehicle->lto_record_id === $embeddedSingleRecordId)->values()
            : (($embedded ?? false) && $isGroupView && !empty($groupRecordIds)
                ? $rfp->items->filter(fn ($vehicle) => in_array((int) $vehicle->lto_record_id, $groupRecordIds, true))->values()
                : $rfp->items));
    if (($embeddedSingleRecordId !== null || (($embedded ?? false) && $isGroupView && !empty($groupRecordIds))) && $registrationItems->isEmpty()) {
        $registrationItems = $rfp->items;
    }
    $registrationVehicleTotal = $selectedImportedAsRegistered ? $registrationItems->count() : ($totalVehicleCount ?? $registrationItems->count());
    $registrationCompleteTotal = $isCncRegistrationViewer
        ? $registrationItems->filter(fn ($vehicle) => $selectedImportedAsRegistered
            ? $vehicle->record->registrationDocumentsComplete()
            : $vehicle->registrationDocumentsComplete())->count()
        : ($selectedImportedAsRegistered
            ? $registrationItems->filter(fn ($vehicle) => $vehicle->record->registrationRequirementsComplete())->count()
            : ($registrationCompleteCount ?? $registrationItems->filter(fn($vehicle) => $vehicle->registrationRequirementsComplete())->count()));
    $registrationProgressTotal = $isCncRegistrationViewer
        ? $registrationCompleteTotal
        : ($selectedImportedAsRegistered
            ? $registrationCompleteTotal
            : ($registrationProgressCount ?? $registrationItems->filter(fn ($vehicle) => $vehicle->registrationProgressComplete())->count()));
    $signedPartialTransmittalTotal = $isCncRegistrationViewer ? 0 : max(0, $registrationProgressTotal - $registrationCompleteTotal);
    $registrationVerifiedTotal = in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)
        ? $registrationVehicleTotal
        : ($selectedImportedAsRegistered
            ? $registrationItems->filter(fn ($vehicle) => $vehicle->record->registrationRequirementsComplete())->count()
            : $registrationItems->filter(fn($vehicle) => $vehicle->registrationDocumentsVerified())->count());
    $registrationHasModalErrors = $mayUploadRegistration && $errors->any()
        && $rfp->items->contains(fn ($vehicle) => (string) $vehicle->id === (string) old('registration_item_id'));
    $defaultMinimizedIdentities = $forceMinimizedIdentity || ((bool) ($embedded ?? false) && !$isGroupView);
    $mayViewCancelledHistory = \App\Http\Controllers\CancelledRegistrationUploadController::canView($registrationUser);
    $mayClearCancelledHistory = $registrationUser->can('administer-processing-records');
    $cancelledUploadRecords = $mayViewCancelledHistory
        ? \App\Http\Controllers\CancelledRegistrationUploadController::recordsForItems(
            $registrationUser,
            $registrationItems->pluck('id')->all(),
            \App\Models\CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            (int) $rfp->id
        )
        : collect();
    $cancelledItemsLookup = $cancelledUploadRecords->pluck('itemId')->map(fn ($id) => (string) $id)->flip();
    $hasAnyCancelledHistory = $cancelledUploadRecords->isNotEmpty();
    $registrationSectionIndex = (int) ($registrationSectionIndex ?? 0);
    $showRegistrationSeriesHeading = (bool) ($showRegistrationSeriesHeading ?? false);
    $registrationSectionDomId = $registrationSectionIndex === 0 ? 'registration-documents' : 'registration-documents-'.$rfp->id;
    $registrationHeadingDomId = $registrationSectionIndex === 0 ? 'registration-documents-heading' : 'registration-documents-heading-'.$rfp->id;
    $registrationToggleAllBtnId = $registrationSectionIndex === 0 ? 'rfp-toggle-all-identities-btn' : 'rfp-toggle-all-identities-btn-'.$rfp->id;
@endphp
@if($registrationHasModalErrors)
    @section('registrationUploadErrorsHandled', '1')
@endif
<div @class(['rfp-registration-grid-container', 'no-print', 'rfp-registration-grid-container--embedded' => $embedded])>
    <div class="rfp-registration-main-column">
        <section class="rfp-section rfp-registration" id="{{ $registrationSectionDomId }}" aria-labelledby="{{ $registrationHeadingDomId }}"
                 data-activity-url="{{ route('rfp.activity', $rfp) }}"
                 data-activity-acquire-url="{{ route('rfp.activity.acquire', $rfp) }}"
                 data-activity-release-url="{{ route('rfp.activity.release', $rfp) }}">
    <div class="rfp-section-body rfp-registration-heading">
        <div>
            <h2 class="rfp-section-title" id="{{ $registrationHeadingDomId }}">Vehicle registration documents{{ $showRegistrationSeriesHeading && ($rfp->request_series_code ?: $rfp->rfp_number) ? ' · '.($rfp->request_series_code ?: $rfp->rfp_number) : '' }}</h2>
        </div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            @if($mayClearCancelledHistory)
                <button type="button" class="btn btn-secondary rfp-history-clear-btn" data-registration-cancelled-history-clear data-clear-label="{{ $rfp->request_series_code ?: $rfp->rfp_number }}" @if(!$hasAnyCancelledHistory) hidden @endif style="display:{{ $hasAnyCancelledHistory ? 'inline-flex' : 'none' }};align-items:center;gap:6px;cursor:pointer;">
                    <span>Clear cancelled upload history</span>
                </button>
            @endif
            @unless($hideRegistrationIdentityToggles)
            <button type="button"
                    id="{{ $registrationToggleAllBtnId }}"
                    data-rfp-toggle-all-identities
                    class="rfp-minimize-all-btn"
                    aria-expanded="{{ $defaultMinimizedIdentities ? 'false' : 'true' }}"
                    aria-label="{{ $defaultMinimizedIdentities ? 'Expand all vehicle information' : 'Minimize all vehicle information' }}"
                    title="{{ $defaultMinimizedIdentities ? 'Expand all vehicle information' : 'Minimize all vehicle information' }}">
                <svg class="rfp-icon-minimize" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"@if($defaultMinimizedIdentities) style="display:none;"@endif>
                    <path d="M4 14h6v6m10-10h-6V4m0 6l7-7M4 20l7-7"/>
                </svg>
                <svg class="rfp-icon-expand" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"@unless($defaultMinimizedIdentities) style="display:none;"@endunless>
                    <path d="M15 3h6v6m-6-6l7 7M9 21H3v-6m0 6l7-7"/>
                </svg>
            </button>
            @endunless
        </div>
    </div>
    <p class="rfp-hint" style="margin:0;padding:0 18px 16px;" id="registration-verification-help"></p>
    @if($errors->has('registration') && !View::hasSection('registrationUploadErrorsHandled'))
        <div role="alert" style="background:#fef2f2;border:1px solid #fee2e2;border-left:4px solid #ef4444;padding:12px 16px;border-radius:6px;margin:12px 0;color:#991b1b;">
            <strong>Verification blocked</strong>
            <p style="margin:4px 0 0 0;font-size:13px;">{{ $errors->first('registration') }}</p>
        </div>
    @endif

    @if($mayUploadRegistration && $registrationSectionIndex === 0)
        <div id="rfp-concurrency-alert" class="rfp-concurrency-alert" role="alert" style="display:none;background:#fffbeb;border:1px solid #fde68a;border-left:4px solid #f59e0b;padding:12px 16px;border-radius:6px;margin:12px 0 16px;color:#92400e;font-size:13px;line-height:1.5;">
            <strong>Request in progress:</strong> <span id="rfp-concurrency-message"></span>
        </div>

        <div id="rfp-pending-uploads-bar" class="rfp-pending-bar gls-save-all-floating no-print" role="region" aria-label="Selected registration documents">
            <div class="gls-save-all-floating-header">
                <div class="gls-save-all-floating-summary">
                    <span class="gls-save-all-floating-badge" aria-hidden="true">✓</span>
                    <strong class="gls-save-all-floating-title" id="rfp-pending-uploads-title">Documents selected for upload (<span class="rfp-pending-count">0</span>)</strong>
                </div>
                <button type="button" class="gls-save-all-floating-minimize" data-floating-save-all-minimize aria-expanded="true" aria-label="Minimize Save all panel" title="Minimize Save all panel">−</button>
            </div>
            <div class="gls-save-all-floating-actions">
                <button type="button" id="rfp-banner-upload-all-btn" class="btn btn-primary btn-sm" style="font-weight:700;" disabled>
                    Save all (<span class="rfp-pending-count">0</span>)
                </button>
                <button type="button" id="rfp-clear-all-drafts-btn" class="btn btn-secondary btn-sm" style="background:#fff; color:#dc2626; border-color:#fca5a5;">
                    Clear all staged
                </button>
            </div>
        </div>

        <p id="rfp-upload-progress-status" class="rfp-hint" role="status" aria-live="polite" hidden style="padding:0 18px 16px;"></p>
        <dialog id="rfp-upload-progress-modal" class="rfp-upload-progress-modal" aria-labelledby="rfp-upload-progress-title" aria-describedby="rfp-upload-progress-message" aria-modal="true" tabindex="-1">
            <div class="closed-import-upload-card">
                <div class="closed-import-upload-header">
                    <h4>
                        <span class="closed-import-upload-spinner" aria-hidden="true"></span>
                        <span id="rfp-upload-progress-title" data-upload-dock-title-text>Saving request</span>
                    </h4>
                    <div class="closed-import-upload-header-actions">
                        <button type="button" id="rfp-upload-minimize-btn" class="closed-import-upload-minimize" aria-label="Minimize upload progress" aria-controls="rfp-upload-progress-files" aria-expanded="true" title="Minimize upload progress">−</button>
                        <button type="button" id="rfp-upload-cancel-btn" class="closed-import-upload-cancel" aria-label="Stop upload">Stop Upload</button>
                    </div>
                </div>
                <p id="rfp-upload-progress-message" class="closed-import-upload-desc" role="status" aria-live="polite">Please wait for Save Request to finish before starting another action.</p>
                <ol id="rfp-upload-progress-files" class="rfp-upload-progress-files closed-import-upload-files" aria-label="File upload progress" tabindex="0"></ol>
                <p class="rfp-hint" style="margin:10px 0 0;font-size:11px;color:#64748b;">Wait for Save Request to finish, or stop it before making another change.</p>
            </div>
        </dialog>
    @endif

    <div class="rfp-registration-vehicles" data-rfp-id="{{ $rfp->id }}">
        @forelse($registrationItems as $item)
            @php
                $registrationUnit = $item->record ?: (!empty($item->unit_snapshot) ? (object) $item->unit_snapshot : null);
                $isImportedRegistration = $item->record?->wasImportedClosed() ?? false;
                $registrationDocuments = $isImportedRegistration ? $item->record->importedRegistrationDocuments : $item->registrationDocuments;
                $vehicleComplete = $isImportedRegistration ? $item->record->registrationRequirementsComplete() : $item->registrationRequirementsComplete();
                $vehicleProgressComplete = $isImportedRegistration ? $vehicleComplete : $item->registrationProgressComplete();
                $vehicleVerified = $isImportedRegistration ? $vehicleComplete : $item->registrationDocumentsVerified();
                $vehicleHasDocumentPair = $registrationDocuments->contains('document_type', 'official_receipt') && $registrationDocuments->contains('document_type', 'certificate_of_registration');
                $vehicleNeedsCorrection = $item->registration_correction_requested_at !== null;
                $registrationLocked = $vehicleHasDocumentPair && !$vehicleNeedsCorrection;
                $showRegistrationForm = $mayUploadRegistration && !$isImportedRegistration;
                $hasOriginalCr = $item->hasOriginalCrAvailable();
                $hasFiledTransmittal = $item->record && collect([
                    $item->record->customerTransmittal,
                    $item->record->orCrTransmittal,
                    $item->record->physicalPlateTransmittal,
                    $item->record->originalCrTransmittal,
                ])->contains(fn ($transmittal) => $transmittal?->isTransmitted());
                $showOriginalCr = ($item->record || $item->lto_record_id === null) && ($canManageRegistrationVehicles || $hasOriginalCr || $isDestinationReturnedRfp);
                $isDealerRegistrationViewer = $registrationUser->isDealerPortalViewer();
                $mayUpdatePhysicalPlate = $showRegistrationForm || ($isDestinationReturnedRfp && !$isStrictReturnedReadOnlyRfp && $canManageRegistrationVehicles && !$isImportedRegistration);
                $showPhysicalPlatePanel = $mayUpdatePhysicalPlate || (($isDealerRegistrationViewer || $isDestinationReturnedRfp) && !$isCncRegistrationViewer && ($item->record || $item->lto_record_id === null));
                $outstandingBalance = $registrationUnit->outstanding_balance ?? null;
                $vehicleFormHasErrors = (string) old('registration_item_id') === (string) $item->id;
                $acceptedFields = $acceptedMismatchFieldsByItem[$item->id] ?? [];
                $acceptedDetails = $acceptedMismatchDetailsByItem[$item->id] ?? [];
                $acceptedMismatchIgnoreUrl = !$isDestinationReturnedRfp && $item->record && auth()->user()?->can('edit-vehicle-records')
                    ? route('lto.accepted-mismatch.ignore', $item->record)
                    : null;
                $itemHasCancelledHistory = $cancelledItemsLookup->has((string) $item->id);
            @endphp
            <article class="rfp-registration-vehicle{{ $defaultMinimizedIdentities ? ' is-minimized' : '' }}" id="vehicle-registration-{{ $item->id }}" data-item-id="{{ $item->id }}" aria-labelledby="vehicle-registration-heading-{{ $item->id }}">
                <div class="rfp-registration-vehicle-heading">
                    <div>
                        <h3 id="vehicle-registration-heading-{{ $item->id }}">Vehicle {{ $loop->iteration }} <span>&middot; CS {{ $registrationUnit->cs_no ?? 'not provided' }}</span></h3>
                        @if(!$registrationUnit)
                            <p>{{ $canViewRegistrationFees ? ($displayText($item->item_description) ?: 'Imported vehicle item') : 'Imported vehicle item' }}</p>
                        @endif
                    </div>
                    @unless($hideRegistrationIdentityToggles)
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <button type="button"
                                class="rfp-vehicle-toggle-btn"
                                data-vehicle-id="{{ $item->id }}"
                                aria-expanded="{{ $defaultMinimizedIdentities ? 'false' : 'true' }}"
                                aria-label="Toggle details for Vehicle {{ $loop->iteration }}"
                                title="{{ $defaultMinimizedIdentities ? 'Expand vehicle details' : 'Collapse vehicle details' }}">
                            <svg class="rfp-icon-collapse-single" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"@if($defaultMinimizedIdentities) style="display:none;"@endif>
                                <path d="M18 15l-6-6-6 6"/>
                            </svg>
                            <svg class="rfp-icon-expand-single" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"@unless($defaultMinimizedIdentities) style="display:none;"@endunless>
                                <path d="M6 9l6 6 6-6"/>
                            </svg>
                        </button>
                    </div>
                    @endunless
                </div>
                @php
                    $registrationBrand = $registrationUnit->brand ?? $item->record?->brand ?? $rfp->brand;
                    $registrationColor = $registrationUnit->color ?? $item->record?->color;
                    $vehicleAdditionalFees = collect($item->unit_snapshot['additional_fees'] ?? []);
                    $vehiclePlateRequests = $vehicleAdditionalFees->filter(fn ($fee) => in_array($fee['item_name'] ?? '', ['Regular Plate Request', 'Special Plate Request'], true));
                    $vehicleOtherAdditionalFees = $vehicleAdditionalFees->reject(fn ($fee) => in_array($fee['item_name'] ?? '', ['Regular Plate Request', 'Special Plate Request'], true));
                @endphp
                <dl class="rfp-registration-identity">
                    <div class="vehicle-detail-card"><dt>Brand</dt><dd>{{ $registrationBrand ?: 'Not provided' }}</dd></div>
                    <div class="vehicle-detail-card"><dt>Customer</dt><dd><strong>{{ $registrationUnit->customer ?? 'Not provided' }}</strong><x-accepted-document-mismatch field="customer" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['customer'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></dd></div>
                    <div class="vehicle-detail-card"><dt>Vehicle / Branch</dt><dd><span data-registration-field="model">{{ $registrationUnit->model ?? 'Not provided' }}</span><span data-registration-field="color" @if(empty($registrationColor) && !in_array('color', $acceptedFields, true)) hidden @endif>{{ $registrationColor ?: (in_array('color', $acceptedFields, true) ? 'Not provided' : '') }}<x-accepted-document-mismatch field="color" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['color'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></span> @if(!empty($registrationUnit->branch))<span>{{ $registrationUnit->branch }}</span>@endif</dd></div>
                    <div class="vehicle-detail-card"><dt>Engine number</dt><dd class="rfp-registration-number">{{ $registrationUnit->engine_no ?? 'Not provided' }}<x-accepted-document-mismatch field="engine_no" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['engine_no'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></dd></div>
                    <div class="vehicle-detail-card"><dt>Chassis number</dt><dd class="rfp-registration-number">{{ $registrationUnit->chassis_no ?? 'Not provided' }}<x-accepted-document-mismatch field="chassis_no" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['chassis_no'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></dd></div>
                    <div class="vehicle-detail-card"><dt>MV / File number</dt><dd class="rfp-registration-number" data-registration-field="mv_file_no">{{ $registrationUnit->mv_file_no ?? $item->record?->mv_file_no ?: 'Not provided' }}<x-accepted-document-mismatch field="mv_file_no" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['mv_file_no'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></dd></div>
                    <div class="vehicle-detail-card"><dt>Plate number</dt><dd class="rfp-registration-number" data-registration-field="plate_assignment">{{ $registrationUnit->plate_assignment ?? $item->record?->plate_assignment ?: 'Not provided' }}<x-accepted-document-mismatch field="plate_assignment" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['plate_assignment'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></dd></div>
                    <div class="vehicle-detail-card"><dt>Address</dt><dd data-registration-field="address">{{ $registrationUnit->address ?? $item->record?->address ?: 'Not provided' }}<x-accepted-document-mismatch field="address" :accepted-fields="$acceptedFields" :mismatch-details="$acceptedDetails['address'] ?? []" :ignore-url="$acceptedMismatchIgnoreUrl" /></dd></div>
                    <div class="vehicle-detail-card"><dt>Financing Company</dt><dd>{{ ($registrationUnit->financing_company ?? '') ?: 'Not provided' }}</dd></div>
                    <div class="vehicle-detail-card"><dt>Outstanding Balance</dt><dd>@if(is_numeric($outstandingBalance))&#8369;{{ number_format((float) $outstandingBalance, 2) }}@else Not provided @endif</dd></div>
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
                                        @if($canViewRegistrationFees)
                                            <small class="rfp-plate-request-amount">&middot; ₱{{ number_format((float) ($plateRequest['amount'] ?? 0), 2) }}</small>
                                        @endif
                                    </small>
                                </div>
                            @empty
                                <span class="rfp-registration-number">{{ $displayRfpPlate($item) }}</span>
                            @endforelse
                        </dd>
                    </div>
                    @if($canViewRegistrationFees)
                        @foreach($vehicleOtherAdditionalFees->groupBy('item_name') as $feeType => $vehicleFees)
                            <div class="vehicle-detail-card"><dt>{{ $feeType }}</dt><dd>₱{{ number_format($vehicleFees->sum('amount'), 2) }}</dd></div>
                        @endforeach
                        <div class="vehicle-detail-card"><dt>Requested amount</dt><dd>₱{{ number_format((float) $item->amount, 2) }}</dd></div>
                    @endif
                </dl>

                @if($item->registration_review_notes)
                    <div class="rfp-registration-feedback"><strong>{{ $vehicleNeedsCorrection ? 'Correction requested by the supervisor' : 'Supervisor feedback' }}</strong><p>{{ $item->registration_review_notes }}</p>@if($item->registration_correction_requested_at)<span>{{ $item->registration_correction_requested_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT</span>@endif</div>
                @endif

                @if($showRegistrationForm)
                <form method="POST" action="{{ route('rfp.registration.upload', [$rfp, $item]) }}" enctype="multipart/form-data" class="rfp-registration-upload" data-item-id="{{ $item->id }}" data-vehicle-cs="{{ $registrationUnit->cs_no ?? ('Vehicle '.$loop->iteration) }}"
                      data-registration-saved="{{ $vehicleHasDocumentPair ? 'true' : 'false' }}"
                      data-registration-editing="{{ $vehicleNeedsCorrection ? 'true' : 'false' }}"
                      data-registration-reopened="{{ $vehicleNeedsCorrection ? 'true' : 'false' }}"
                      data-registration-reopen-url="{{ route('rfp.registration.reopen', [$rfp, $item]) }}"
                      data-registration-save-url="{{ route('rfp.registration.save', [$rfp, $item]) }}"
                      data-registration-edit-key="rfp-registration-edit:{{ $registrationUser->id }}:{{ $rfp->id }}:{{ $item->id }}"
                      data-registration-document-ids="{{ $registrationDocuments->pluck('id')->map(fn ($id) => (string) $id)->values()->toJson() }}">
                    @csrf
                    <input type="hidden" name="registration_item_id" value="{{ $item->id }}">
                @endif
                    <div class="rfp-registration-files">
                        @foreach(['official_receipt' => 'Official receipt (OR)', 'certificate_of_registration' => 'Certificate of registration (CR)'] as $documentType => $documentLabel)
                            @php
                                $registrationDocument = $registrationDocuments->firstWhere('document_type', $documentType);
                                $registrationUploadedAt = $registrationDocument?->updated_at ?? $registrationDocument?->created_at;
                                $registrationPreviewUrl = $registrationDocument && $isImportedRegistration
                                    ? route('lto.imported-registration.preview', [$item->record, $registrationDocument])
                                    : ($registrationDocument ? route('rfp.registration.preview', [$rfp, $item, $registrationDocument]) : null);
                                $registrationDownloadUrl = $registrationDocument && $isImportedRegistration
                                    ? route('lto.imported-registration.download', [$item->record, $registrationDocument])
                                    : ($registrationDocument ? route('rfp.registration.download', [$rfp, $item, $registrationDocument]) : null);
                            @endphp
                            <div class="rfp-registration-file {{ $registrationDocument ? 'has-document' : '' }}" data-registration-drop-zone="{{ $documentType }}" data-document-drop-zone="{{ $documentType }}" data-saved-filename="{{ $registrationDocument?->original_name }}">
                                <div class="rfp-registration-file-heading"><strong>{{ $documentLabel }}</strong><span>{{ $registrationDocument ? 'Uploaded' : 'Required' }}</span></div>
                                @if($registrationDocument)
                                    <div class="rfp-registration-file-row" data-registration-saved-file>
                                        @if($mayDownloadRegistration)
                                            <a class="rfp-registration-download rfp-doc-preview-trigger" data-loading-skip
                                               href="{{ $registrationPreviewUrl }}"
                                               data-preview-url="{{ $registrationPreviewUrl }}"
                                               data-download-url="{{ $registrationDownloadUrl }}"
                                               data-doc-title="{{ $documentLabel }}"
                                               data-doc-vehicle="Vehicle {{ $loop->parent->iteration }} &bull; CS {{ $registrationUnit->cs_no ?? 'N/A' }}"
                                               data-filename="{{ $registrationDocument->original_name }}"
                                               data-mime="{{ $registrationDocument->mime_type }}"
                                               data-audit="Uploaded by {{ $registrationDocument->uploadedBy?->name ?: 'LTO team' }}{{ $registrationUploadedAt ? ' on '.$registrationUploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '' }}"
                                               title="Click to view {{ $registrationDocument->original_name }} in modal">
                                                <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                                <x-attachment-icon :filename="$registrationDocument->original_name" :mime="$registrationDocument->mime_type" />
                                                <span class="rfp-doc-filename-text">{{ $registrationDocument->original_name }}</span>
                                            </a>
                                            <a href="{{ $registrationDownloadUrl }}" data-loading-skip
                                               class="rfp-direct-download-icon"
                                               title="Download {{ $registrationDocument->original_name }} directly"
                                               aria-label="Download {{ $registrationDocument->original_name }} directly">
                                                <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                            </a>
                                        @else
                                            <span class="rfp-registration-filename"><x-attachment-icon :filename="$registrationDocument->original_name" :mime="$registrationDocument->mime_type" /><span>{{ $registrationDocument->original_name }}</span></span>
                                        @endif
                                        @if($mayUndoRegistration && !$isImportedRegistration)
                                            <button type="submit" form="undo-registration-document-{{ $registrationDocument->id }}" class="btn btn-secondary btn-sm" data-undo-registration-document="{{ $documentType }}" aria-label="Undo upload of {{ $documentLabel }} for vehicle {{ $loop->parent->iteration }}" style="flex-shrink:0;" @if($vehicleHasDocumentPair) hidden disabled @endif>Undo</button>
                                        @endif
                                    </div>
                                    @if($registrationUploadedAt)
                                        <p class="rfp-hint">{{ $registrationUploadedAt->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                    @endif
                                @else
                                    <div class="rfp-registration-saved-file" data-registration-saved-file hidden>
                                        <span class="attachment-file-label">
                                            <svg class="rfp-registration-saved-file-icon" data-registration-saved-file-icon width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"></svg>
                                            <strong data-registration-saved-file-name></strong>
                                        </span>
                                    </div>
                                @endif
                                @php
                                    // Like the import review: an uploaded document locks its container until Undo is chosen.
                                    $registrationInputLocked = (bool) $registrationDocument;
                                @endphp
                                @if($mayUploadRegistration && !$isImportedRegistration)
                                    <div data-registration-file-picker data-loading-exempt @if($registrationInputLocked) hidden @endif>
                                        <label class="rfp-field-label" for="registration-{{ $item->id }}-{{ $documentType }}">Choose {{ strtolower($documentLabel) }} for vehicle {{ $loop->parent->iteration }}</label>
                                        <p class="rfp-registration-drop-hint" id="registration-file-help-{{ $item->id }}-{{ $documentType }}">PDF, JPG or PNG · max 10 MB</p>
                                        <input type="file" id="registration-{{ $item->id }}-{{ $documentType }}" name="{{ $documentType }}" class="form-control rfp-registration-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" data-rfp-id="{{ $rfp->id }}" data-item-id="{{ $item->id }}" data-doc-type="{{ $documentType }}" data-vehicle-label="Vehicle {{ $loop->parent->iteration }}" data-server-locked="{{ $registrationInputLocked ? 'true' : 'false' }}" aria-describedby="registration-file-help-{{ $item->id }}-{{ $documentType }} registration-verification-help" @disabled($registrationInputLocked) @if($vehicleFormHasErrors && $errors->has($documentType)) aria-invalid="true" @endif>
                                    </div>
                                    <p class="rfp-hint" data-registration-drop-status role="status" hidden></p>
                                @endif
                                @if(!$isImportedRegistration && ($mayUploadRegistration || ($mayUndoRegistration && $registrationDocument)))
                                    <p class="rfp-registration-drop-error" data-registration-drop-error role="alert" hidden></p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @if($showPhysicalPlatePanel || $showOriginalCr)
                <div class="rfp-registration-confirmations">
                @if($showPhysicalPlatePanel)
                    @php
                        $hasPlateAvailable = $item->hasPhysicalPlateAvailable();
                        $plateConfirmationLocked = $hasFiledTransmittal;
                        $plateUndoLocked = $hasFiledTransmittal;
                        $regRecord = $item->record;
                    @endphp
                    <div class="rfp-physical-plate-container" data-physical-plate-container data-loading-exempt>
                        @if($mayUpdatePhysicalPlate)
                        <div class="rfp-physical-plate-question-row" data-physical-plate-question
                             data-registration-documents-complete="{{ $vehicleHasDocumentPair ? 'true' : 'false' }}"
                             data-transmittal-filed="{{ $hasFiledTransmittal ? 'true' : 'false' }}"
                             data-plate-locked="{{ $plateConfirmationLocked ? 'true' : 'false' }}"
                             data-update-url="{{ route('rfp.registration.physical-plate', [$rfp, $item]) }}"
                             data-cs-no="{{ $regRecord?->cs_no ?? '' }}">
                            <div class="rfp-physical-plate-info">
                                <span class="rfp-field-label" id="registration-physical-plate-label-{{ $item->id }}">Physical Plate Available?</span>
                            </div>
                            <input type="hidden" id="registration-physical-plate-{{ $item->id }}" name="has_physical_plate" value="{{ $hasPlateAvailable ? '1' : '0' }}" data-physical-plate-select data-saved-value="{{ $hasPlateAvailable ? '1' : '0' }}">
                            <input type="hidden" name="physical_plate_confirmed" value="{{ $hasPlateAvailable ? '1' : '0' }}" data-physical-plate-confirmed>
                            <div class="physical-plate-actions" role="group" aria-labelledby="registration-physical-plate-label-{{ $item->id }}">
                                <button type="button" class="btn btn-primary btn-sm {{ $hasPlateAvailable ? 'is-confirmed-yes' : '' }}" data-confirm-physical-plate data-confirmed="{{ $hasPlateAvailable ? 'true' : 'false' }}" aria-haspopup="dialog"
                                    title="{{ $hasPlateAvailable ? 'Physical plate availability is already saved' : ($plateConfirmationLocked ? 'Choose Undo Request to change physical plate confirmation' : 'Confirm physical plate availability') }}"
                                    @disabled($plateConfirmationLocked || $hasPlateAvailable)>{{ $hasPlateAvailable ? 'Yes' : 'Confirm' }}</button>
                                <button type="button" class="btn btn-secondary btn-sm" data-undo-physical-plate @if(!$hasPlateAvailable || $plateUndoLocked) hidden @endif @disabled($plateUndoLocked)>Undo</button>
                            </div>
                        </div>
                        @else
                        <div class="rfp-physical-plate-question-row" role="group" aria-labelledby="registration-physical-plate-label-{{ $item->id }}">
                            <div class="rfp-physical-plate-info">
                                <span class="rfp-field-label" id="registration-physical-plate-label-{{ $item->id }}">Physical Plate Available?</span>
                            </div>
                            <div class="physical-plate-actions">
                                <button type="button" class="btn btn-primary btn-sm {{ $hasPlateAvailable ? 'is-confirmed-yes' : '' }}" disabled>{{ $hasPlateAvailable ? 'Yes' : 'Pending' }}</button>
                            </div>
                        </div>
                        @endif
                    </div>
                @endif
                @if($showOriginalCr)
                    <div class="rfp-physical-plate-container" data-original-cr-panel data-loading-exempt>
                        <div class="rfp-physical-plate-question-row" role="group" aria-labelledby="registration-original-cr-label-{{ $item->id }}">
                            <div class="rfp-physical-plate-info">
                                <span class="rfp-field-label" id="registration-original-cr-label-{{ $item->id }}">Original CR Available?</span>
                                @if($mayUpdateOriginalCr && $registrationLocked && !$hasFiledTransmittal && !$isImportedRegistration && !$hasOriginalCr && $item->record?->customer_transmittal_id)
                                    <a class="rfp-hint" href="{{ route('lto.show', $item->record) }}">Open vehicle record to confirm</a>
                                @endif
                            </div>
                            @include('components.original-cr-confirmation', [
                                'crRecord' => $item->record,
                                'originalCrAvailable' => $hasOriginalCr,
                                'originalCrRequestUrl' => $mayUpdateOriginalCr
                                    ? route('rfp.registration.original-cr', [$rfp, $item]) : '',
                                'originalCrRequestLocked' => $registrationLocked || $hasFiledTransmittal,
                                'originalCrTransmittalFiled' => $hasFiledTransmittal,
                            ])
                        </div>
                    </div>
                @endif
                </div>
                @endif
                @if($showRegistrationForm)
                    <div class="rfp-registration-check">
                        <p class="rfp-hint" data-registration-check-status role="status" aria-live="polite" hidden></p>
                        <div class="gls-document-loading-track" data-registration-check-progress role="progressbar" aria-label="Checking registration documents" hidden>
                            <span class="gls-document-loading-fill" aria-hidden="true"></span>
                        </div>
                    </div>
                    <div class="rfp-registration-upload-actions">
                        <p class="rfp-hint" data-registration-validation-summary role="status" hidden></p>
                        <button type="submit" class="btn btn-primary" data-vehicle-upload-submit aria-live="polite" aria-busy="false" disabled>Save Request</button>
                        @if($mayUndoRegistration)
                            <button type="button" class="btn btn-secondary" data-undo-registration-request @if(!$vehicleHasDocumentPair) hidden @endif>Undo Request</button>
                        @endif
                        <button type="button" class="btn btn-secondary" data-registration-validation-details hidden>Review upload errors</button>
                        <button type="button" class="btn btn-secondary" data-registration-check-retry hidden>Retry document check</button>
                        <button type="button" class="btn btn-secondary" data-registration-cancelled-history data-item-id="{{ $item->id }}" @if(!$itemHasCancelledHistory) hidden @endif style="display:{{ $itemHasCancelledHistory ? 'inline-flex' : 'none' }};align-items:center;gap:6px;cursor:pointer;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            <span>View cancelled upload history</span>
                        </button>
                    </div>
                </form>
                @endif
                @if($isCncRegistrationViewer && !($hideCncInlinePanels ?? false) && $item->record && $item->record->has_original_cr)
                    @php
                        $cncBankReceiptWorkflow = app(\App\Services\CustomerTransmittalWorkflow::class);
                        $cncBankReceiptForm = ($cncSignedForms ?? collect())->get($item->id) ?? $item->record->cncSignedTransmittal();
                        $canShowInlineBankReceipt = !empty($embedded)
                            && $cncBankReceiptForm
                            && auth()->user()->can('confirm-bank-transmittal')
                            && $cncBankReceiptWorkflow->canAccessBankTransmittal(auth()->user(), $cncBankReceiptForm);
                    @endphp
                    <div class="rfp-physical-plate-container" style="margin-top: 10px;" data-bank-transmittal-panel>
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
                                'returnRecordId' => $item->record->id,
                                'returnFrom' => $navFrom ?? null,
                            ])
                        @else
                            <div class="rfp-physical-plate-question-row">
                                <div class="rfp-physical-plate-info">
                                    <span class="rfp-field-label">Bank/Company Transmittal</span>
                                </div>
                                @include('components.bank-transmittal-confirmation', ['record' => $item->record])
                            </div>
                        @endif
                    </div>
                @endif
                @if($isCncRegistrationViewer && !($hideCncInlinePanels ?? false) && ($cncSignedForm = $cncSignedForms->get($item->id)))
                    <div class="rfp-physical-plate-container" style="margin-top: 10px;" data-cnc-signed-transmittal-panel>
                        <div class="rfp-physical-plate-question-row" style="flex-wrap:wrap;gap:10px;">
                            <div class="rfp-physical-plate-info">
                                <span class="rfp-field-label">Signed Transmittal Form ({{ $cncSignedForm->reference() }})</span>
                                @if($cncSignedForm->transmitted_at)
                                    <p class="rfp-hint" style="margin:2px 0 0;font-size:11.5px;color:#64748b;">{{ $cncSignedForm->transmitted_at->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
                                @endif
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <a class="rfp-registration-download rfp-doc-preview-trigger" data-loading-skip
                                   href="{{ route('customer-transmittals.preview', $cncSignedForm) }}"
                                   data-preview-url="{{ route('customer-transmittals.preview', $cncSignedForm) }}"
                                   data-download-url="{{ route('customer-transmittals.preview', [$cncSignedForm, 'download' => 1]) }}"
                                   data-doc-title="Signed Transmittal Form ({{ $cncSignedForm->reference() }})"
                                   data-doc-vehicle="Vehicle {{ $loop->iteration }} &bull; CS {{ $registrationUnit->cs_no ?? 'N/A' }}"
                                   data-filename="{{ $cncSignedForm->original_name ?: 'signed-transmittal.pdf' }}"
                                   data-mime="{{ $cncSignedForm->mime_type ?: 'application/pdf' }}"
                                   data-audit="Uploaded by {{ $cncSignedForm->uploadedBy?->name ?: 'LTO team' }}"
                                   aria-haspopup="dialog"
                                   aria-controls="rfp-document-viewer-modal"
                                   title="View signed transmittal form">
                                    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                    <span class="rfp-doc-filename-text">{{ $cncSignedForm->original_name ?: 'View Signed Form' }}</span>
                                </a>
                                <a href="{{ route('customer-transmittals.preview', [$cncSignedForm, 'download' => 1]) }}" data-loading-skip class="rfp-direct-download-icon" title="Download signed transmittal form" aria-label="Download signed transmittal form">
                                    <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                                </a>
                                <a href="{{ \App\Support\UnifiedShowUrl::forTransmittal($cncSignedForm, $item->record ?? null, auth()->user()) }}" class="btn btn-secondary btn-sm">Open Transmittal</a>
                            </div>
                        </div>
                    </div>
                @endif
                @if($mayUndoRegistration && !$isImportedRegistration)
                    @foreach($registrationDocuments as $undoDocument)
                        <form id="undo-registration-document-{{ $undoDocument->id }}" class="rfp-registration-undo-form" method="POST" action="{{ route('rfp.registration.undo', [$rfp, $item, $undoDocument]) }}" data-item-id="{{ $item->id }}" data-doc-type="{{ $undoDocument->document_type }}" style="display:none">
                            @csrf
                            <input type="hidden" name="registration_item_id" value="{{ $item->id }}">
                        </form>
                    @endforeach
                @endif

                @if(!$showRegistrationForm && $mayViewCancelledHistory)
                    <div class="rfp-registration-upload-actions" style="margin-top:10px;">
                        <button type="button" class="btn btn-secondary" data-registration-cancelled-history data-item-id="{{ $item->id }}" @if(!$itemHasCancelledHistory) hidden @endif style="display:{{ $itemHasCancelledHistory ? 'inline-flex' : 'none' }};align-items:center;gap:6px;cursor:pointer;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            <span>View cancelled upload history</span>
                        </button>
                    </div>
                @endif

                @can('administer-processing-records')
                    @unless($isImportedRegistration)
                    @php
                        $adminItemUndoPrereqs = app(\App\Services\AdminUndoPrerequisiteService::class)->forRegistrationItem($rfp, $item);
                        $adminItemStateToken = app(\App\Services\AdminRecordMaintenance::class)->stateToken($rfp);
                        $adminItemBlockerHint = $adminItemUndoPrereqs['document']['blocker_summary']
                            ?? $adminItemUndoPrereqs['plate']['blocker_summary']
                            ?? $adminItemUndoPrereqs['verification']['blocker_summary']
                            ?? null;
                    @endphp
                    <div class="rfp-registration-review" aria-label="Admin undo options for vehicle {{ $loop->iteration }}">
                        <button type="button" class="btn btn-secondary btn-sm rfp-history-clear-btn" data-registration-cancelled-history-clear data-item-id="{{ $item->id }}" data-clear-label="Vehicle {{ $loop->iteration }} · CS {{ $registrationUnit->cs_no ?? 'not provided' }}" @if(!$itemHasCancelledHistory) hidden @endif style="display:{{ $itemHasCancelledHistory ? 'inline-flex' : 'none' }};align-items:center;gap:6px;cursor:pointer;">
                            <span>Clear Cancelled History</span>
                        </button>
                        @foreach($registrationDocuments as $undoDocument)
                            <form method="POST" action="{{ route('rfp.admin-registration.undo', [$rfp, $item, 'document']) }}" data-confirm="Undo this document upload? The uploaded file will be retained in the audit history.{{ !$adminItemUndoPrereqs['document']['allowed'] ? ' Prerequisite(s) will be resolved automatically first: '.$adminItemUndoPrereqs['document']['blocker_summary'] : '' }}" data-confirm-title="Undo document upload?" data-confirm-accept="Undo upload" data-confirm-tone="warning" data-confirm-password>
                                @csrf
                                <input type="hidden" name="document_id" value="{{ $undoDocument->id }}">
                                <input type="hidden" name="state_token" value="{{ $adminItemStateToken }}">
                                <input type="hidden" name="resolve_prerequisites" value="1">
                                <button type="submit" class="btn btn-secondary btn-sm" @if(!$adminItemUndoPrereqs['document']['allowed']) title="Will auto-resolve prerequisite: {{ $adminItemUndoPrereqs['document']['blocker_summary'] }}" @endif>Undo {{ \App\Models\VehicleRegistrationDocument::TYPES[$undoDocument->document_type] ?? 'document' }}</button>
                            </form>
                        @endforeach
                        @if($item->hasPhysicalPlateAvailable())
                            <form method="POST" action="{{ route('rfp.admin-registration.undo', [$rfp, $item, 'plate']) }}" data-confirm="Undo physical plate availability for this vehicle?{{ !$adminItemUndoPrereqs['plate']['allowed'] ? ' Prerequisite(s) will be resolved automatically first: '.$adminItemUndoPrereqs['plate']['blocker_summary'] : '' }}" data-confirm-title="Undo plate availability?" data-confirm-accept="Undo plate" data-confirm-tone="warning" data-confirm-password>
                                @csrf
                                <input type="hidden" name="state_token" value="{{ $adminItemStateToken }}">
                                <input type="hidden" name="resolve_prerequisites" value="1">
                                <button type="submit" class="btn btn-secondary btn-sm" @if(!$adminItemUndoPrereqs['plate']['allowed']) title="Will auto-resolve prerequisite: {{ $adminItemUndoPrereqs['plate']['blocker_summary'] }}" @endif>Undo Physical Plate</button>
                            </form>
                        @endif
                        @if($item->has_original_cr || $item->record?->has_original_cr)
                            <form method="POST" action="{{ route('rfp.admin-registration.undo', [$rfp, $item, 'original_cr']) }}" data-confirm="Undo Original CR confirmation for this vehicle?{{ !$adminItemUndoPrereqs['original_cr']['allowed'] ? ' Prerequisite(s) will be resolved automatically first: '.$adminItemUndoPrereqs['original_cr']['blocker_summary'] : '' }}" data-confirm-title="Undo Original CR?" data-confirm-accept="Undo Original CR" data-confirm-tone="warning" data-confirm-password>
                                @csrf
                                <input type="hidden" name="state_token" value="{{ $adminItemStateToken }}">
                                <input type="hidden" name="resolve_prerequisites" value="1">
                                <button type="submit" class="btn btn-secondary btn-sm" @if(!$adminItemUndoPrereqs['original_cr']['allowed']) title="Will auto-resolve prerequisite: {{ $adminItemUndoPrereqs['original_cr']['blocker_summary'] }}" @endif>Undo Original CR</button>
                            </form>
                        @endif
                        @if($item->registration_verified_at)
                            <form method="POST" action="{{ route('rfp.admin-registration.undo', [$rfp, $item, 'verification']) }}" data-confirm="Undo verification for this vehicle?{{ !$adminItemUndoPrereqs['verification']['allowed'] ? ' Prerequisite(s) will be resolved automatically first: '.$adminItemUndoPrereqs['verification']['blocker_summary'] : '' }}" data-confirm-title="Undo verification?" data-confirm-accept="Undo verification" data-confirm-tone="warning" data-confirm-password>
                                @csrf
                                <input type="hidden" name="state_token" value="{{ $adminItemStateToken }}">
                                <input type="hidden" name="resolve_prerequisites" value="1">
                                <button type="submit" class="btn btn-secondary btn-sm" @if(!$adminItemUndoPrereqs['verification']['allowed']) title="Will auto-resolve prerequisite: {{ $adminItemUndoPrereqs['verification']['blocker_summary'] }}" @endif>Undo Verification</button>
                            </form>
                        @endif
                        @if($adminItemBlockerHint && ($registrationDocuments->isNotEmpty() || $item->hasPhysicalPlateAvailable() || $item->registration_verified_at))
                            <span style="font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;">Prerequisite: {{ $adminItemBlockerHint }}</span>
                        @endif
                    </div>
                    @endunless
                @endcan

                @if($mayReviewRegistration && $vehicleHasDocumentPair)
                    <div class="rfp-registration-review">
                        @if($mayReviewRegistration && $vehicleComplete && !$vehicleVerified)
                            <form method="POST" action="{{ route('rfp.registration.verify', [$rfp, $item]) }}">
                                @csrf
                                <button type="submit" class="btn btn-secondary" @disabled(!$rfp->allRfpsPaid()) @if(!$rfp->allRfpsPaid()) title="Payment request must be paid before verifying documents." @endif>Verify OR and CR for vehicle {{ $loop->iteration }}</button>
                            </form>
                        @endif
                    </div>
                @endif
            </article>
        @empty
            <p class="rfp-empty">This request has no vehicles. Add vehicles before verifying documents and registering the request.</p>
        @endforelse
    </div>
</section>
    </div>

    @unless($embedded)
    @php
        $timelineSteps = $rfp->timeline_steps ?? app(\App\Services\RequestTimelineService::class)->getTimelineSteps($rfp, $registrationUser);
        $completedStepsCount = collect($timelineSteps)->where('status', 'completed')->count();
        $totalStepsCount = count($timelineSteps);
        $isProcessedRequest = $registrationUser->isDealerPortalViewer()
            ? in_array(($requestDisplayStatus ?? app(\App\Services\LtoRequestWorkflow::class)->requestDisplayStatus($rfp, $registrationUser)), ['COMPLETED', 'Transmitted'], true)
            : in_array(($requestDisplayStatus ?? $rfp->displayStatus()), ['CLOSED', 'COMPLETED', 'REGISTERED', 'Transmitted'], true);
    @endphp
    <aside class="rfp-registration-timeline-column no-print" aria-label="Step-by-step processing guide">
        <div class="rfp-timeline-guide-card">
            <div class="rfp-timeline-guide-header">
                <span class="badge" style="background:#1e293b; color:#fff; font-size:10px; font-weight:800; padding:2px 7px; letter-spacing:0.5px;">STEP-BY-STEP GUIDE</span>
                <h3 style="margin:8px 0 2px 0; font-size:15px; font-weight:800; color:#0f172a;">Processing Lifecycle</h3>
                <div style="margin:0; font-size:11.5px;">
                    {{ $completedStepsCount }} of {{ $totalStepsCount }} steps completed
                </div>
                <div style="margin-top:8px; background:#e2e8f0; height:5px; border-radius:3px; overflow:hidden;">
                    <div style="background:{{ $isProcessedRequest ? '#10b981' : '#0284c7' }}; height:100%; width:{{ $totalStepsCount > 0 ? round(($completedStepsCount / $totalStepsCount) * 100) : 0 }}%;"></div>
                </div>
            </div>

            <div class="step-timeline rfp-guide-timeline">
                @foreach($timelineSteps as $step)
                    @php
                        $statusClass = $step['status'];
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
                            @include('components.dealer-receipt-confirmation', ['step' => $step, 'receiptContext' => 'request'])
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </aside>
    @endunless
</div>

@if($registrationSectionIndex === 0 && ($mayUploadRegistration || $mayViewCancelledHistory))
    @php
        $cancelledHistoryBootstrap = [
            'subjectType' => \App\Models\CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM,
            'rfpId' => (string) $rfp->id,
            'itemIds' => $registrationItems->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'canClear' => $mayClearCancelledHistory,
            'clearUrl' => route('registration.cancelled-history.destroy'),
            'records' => $cancelledUploadRecords->values()->all(),
        ];
    @endphp
    <script type="application/json" id="rfp-cancelled-upload-history-data">@json($cancelledHistoryBootstrap)</script>
    @include('rfp._registration-validation-modal')
    @if($mayUploadRegistration && $registrationHasModalErrors)
        @php($registrationInitialErrors = ['itemId' => (string) old('registration_item_id'), 'errors' => $errors->getMessages()])
        <script type="application/json" id="rfp-registration-initial-errors">@json($registrationInitialErrors)</script>
    @endif
    <script>
    (function() {
        'use strict';
        function bindCancelledHistoryControls() {
            const scope = document.getElementById('section-request') || document.getElementById('registration-documents') || document;
            scope.querySelectorAll('[data-registration-cancelled-history]').forEach(function(btn) {
                if (btn.id === 'rfp-global-cancelled-history-btn' || btn.dataset.historyBound === 'true') return;
                btn.dataset.historyBound = 'true';
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    const itemId = btn.dataset.itemId || btn.closest('form.rfp-registration-upload, article.rfp-registration-vehicle')?.dataset.itemId;
                    window.GLSRegistrationValidation?.showCancelledHistory?.(itemId);
                });
            });
            const globalBtn = document.getElementById('rfp-global-cancelled-history-btn');
            if (globalBtn && globalBtn.dataset.historyBound !== 'true') {
                globalBtn.dataset.historyBound = 'true';
                globalBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    window.GLSRegistrationValidation?.showCancelledHistory?.();
                });
            }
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
            document.addEventListener('DOMContentLoaded', bindCancelledHistoryControls);
        } else {
            bindCancelledHistoryControls();
        }
    })();
    </script>
@endif

{{-- Vehicle Document Viewer Modal --}}
<x-document-viewer context="rfp" />

@once('registration-drafts-js')
<script src="{{ asset('js/registration-drafts.js') }}?v={{ filemtime(public_path('js/registration-drafts.js')) }}" defer></script>
@endonce

@if($mayUndoRegistration && $registrationSectionIndex === 0)
<script src="{{ asset('js/rfp-registration-edit.js') }}?v={{ filemtime(public_path('js/rfp-registration-edit.js')) }}" defer></script>
<script>
// Undo a saved OR/CR in place (like the import review), then refresh so the container accepts a replacement.
(function() {
    'use strict';

    let undoInProgress = false;
    let undoButtonStates = [];

    function registrationUndoScope() {
        return document.getElementById('section-request') || document.getElementById('registration-documents') || document;
    }

    function lockUndoButtons(activeButton) {
        undoInProgress = true;
        undoButtonStates = Array.from(registrationUndoScope().querySelectorAll('[data-undo-registration-document]'), function(button) {
            const state = { button, disabled: button.disabled, label: button.textContent };
            button.disabled = true;
            return state;
        });
        activeButton.textContent = 'Undoing…';
    }

    function unlockUndoButtons() {
        undoButtonStates.forEach(function(state) {
            state.button.disabled = state.disabled;
            state.button.textContent = state.label;
        });
        undoButtonStates = [];
        undoInProgress = false;
    }

    function clearDraft(itemId, docType) {
        return new Promise(function(resolve) {
            // Browser draft cleanup must not turn a successful server Undo into an error.
            Promise.resolve().then(function() { return window.GLSRegistrationDrafts.openDatabase(); }).then(function(db) {
                try {
                    const tx = db.transaction('staged_documents', 'readwrite');
                    tx.objectStore('staged_documents').delete('rfp_' + String(@json((string) $rfp->id)) + '_' + itemId + '_' + docType);
                    tx.oncomplete = function() { try { db.close(); } catch (ignore) {} resolve(); };
                    tx.onerror = function() { try { db.close(); } catch (ignore) {} resolve(); };
                    tx.onabort = function() { try { db.close(); } catch (ignore) {} resolve(); };
                } catch (ignore) { db.close(); resolve(); }
            }).catch(resolve);
            (window.GLSBackgroundLoading?.setTimeout || setTimeout)(resolve, 3000);
        });
    }

    function init() {
        registrationUndoScope().querySelectorAll('[data-undo-registration-document]').forEach(function(button) {
            if (button.dataset.undoBound === 'true') return;
            button.dataset.undoBound = 'true';
            const undoForm = document.getElementById(button.getAttribute('form'));
            if (undoForm && undoForm.dataset.undoSubmitBound !== 'true') {
                undoForm.dataset.undoSubmitBound = 'true';
                undoForm.addEventListener('submit', function(event) {
                    if (undoInProgress || button.disabled) {
                        event.preventDefault();
                        return;
                    }
                    // This also locks native form submissions when fetch is unavailable.
                    lockUndoButtons(button);
                });
            }
            button.addEventListener('click', async function(event) {
                if (undoInProgress || button.disabled) {
                    event.preventDefault();
                    return;
                }
                const form = document.getElementById(button.getAttribute('form'));
                // Without fetch support the hidden form submits normally.
                if (!form || typeof window.fetch !== 'function' || typeof window.FormData !== 'function') return;
                event.preventDefault();
                const zone = button.closest('[data-registration-drop-zone]');
                const error = zone ? zone.querySelector('[data-registration-drop-error]') : null;
                lockUndoButtons(button);
                if (zone) zone.setAttribute('aria-busy', 'true');
                if (error) { error.textContent = ''; error.hidden = true; }

                let undone = false;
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
                    undone = true;
                    await clearDraft(form.dataset.itemId, form.dataset.docType);
                    button.textContent = 'Undone';
                    if (window.GLSLoading?.leaving) return;
                    try {
                        history.replaceState(null, '', window.location.pathname + window.location.search + '#vehicle-registration-' + form.dataset.itemId);
                    } catch (ignore) {}
                    window.location.reload();
                } catch (exception) {
                    if (undone) {
                        // The page is stale after a committed Undo; keep every Undo locked.
                        button.textContent = 'Undone';
                        if (error) { error.textContent = 'Document removed. Refresh this page to continue.'; error.hidden = false; }
                        return;
                    }
                    if (zone) zone.setAttribute('aria-busy', 'false');
                    const message = exception.message || 'The saved document could not be undone. Try again.';
                    try {
                        await window.GLSDialog.alert(message, {title: 'Document could not be undone', tone: 'danger'});
                    } finally {
                        unlockUndoButtons();
                    }
                }
            });
        });
    }

    init();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    }
})();
</script>
@endif

@if($mayUploadRegistration && $registrationSectionIndex === 0)
@once('registration-upload-progress-js')
<script src="{{ asset('js/registration-upload-progress.js') }}?v={{ filemtime(public_path('js/registration-upload-progress.js')) }}" defer></script>
@endonce
<script>
(function() {
    'use strict';

    const STORE_NAME = 'staged_documents';
    const currentRfpId = String(@json((string) $rfp->id));
    function registrationScope() {
        return document.getElementById('section-request') || document.getElementById('registration-documents') || document;
    }
    const validationFailures = new Map();
    let currentUploadAbortController = null;
    // Keep OR and CR checks independently. A user may select the second file
    // while the first one is still being checked (or reviewed in the modal).
    const documentChecks = new WeakMap();
    const pendingDocumentChecks = new Set();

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
        return check && !check.cancelled && check.files.get(input.dataset.docType) === getSelectedFile(input) ? check : null;
    }

    function isCurrentDocumentCheck(form, check) {
        if (!check || check.cancelled) return false;
        return check.docTypes.every(function(type) {
            const input = documentInput(form, type);
            return input && getDocumentCheck(form, type) === check && check.files.get(type) === getSelectedFile(input);
        });
    }

    function currentChecksFor(form) {
        return Array.from(new Set((checksFor(form) ? [...checksFor(form).values()] : [])))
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
            const key = 'rfp_' + currentRfpId + '_' + itemId + '_' + docType;
            const record = {
                storage_key: key,
                rfp_id: currentRfpId,
                item_id: String(itemId),
                doc_type: docType,
                name: file.name,
                type: file.type || 'application/octet-stream',
                size: file.size,
                last_modified: file.lastModified || Date.now(),
                has_physical_plate: docType === 'certificate_of_registration'
                    ? document.getElementById('registration-physical-plate-' + itemId)?.value || ''
                    : undefined,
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
            const key = 'rfp_' + currentRfpId + '_' + itemId + '_' + docType;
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
            store.delete('rfp_' + currentRfpId + '_' + itemId + '_official_receipt');
            store.delete('rfp_' + currentRfpId + '_' + itemId + '_certificate_of_registration');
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

    async function clearAllRfpFilesFromIndexedDB() {
        let db = null;
        try {
            db = await openDatabase();
            const tx = db.transaction(STORE_NAME, 'readwrite');
            const store = tx.objectStore(STORE_NAME);
            const index = store.index('rfp_id');
            const request = index.openCursor(IDBKeyRange.only(currentRfpId));
            request.onsuccess = function(e) {
                const cursor = e.target.result;
                if (cursor) {
                    cursor.delete();
                    cursor.continue();
                }
            };
            await new Promise(function(resolve, reject) {
                tx.oncomplete = resolve;
                tx.onerror = function() { reject(tx.error); };
            });
        } catch (err) {
            console.warn('GLS: Failed to clear RFP drafts from IndexedDB', err);
        } finally {
            try { if (db) db.close(); } catch (ignore) {}
        }
    }

    async function getAllRfpFilesFromIndexedDB() {
        let db = null;
        try {
            db = await openDatabase();
            const tx = db.transaction(STORE_NAME, 'readonly');
            const store = tx.objectStore(STORE_NAME);
            const index = store.index('rfp_id');
            const request = index.getAll(IDBKeyRange.only(currentRfpId));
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
        const hint = document.getElementById('registration-file-help-' + input.dataset.itemId + '-' + input.dataset.docType);
        if (isLocked) {
            input.disabled = true;
            input.dataset.stagedLocked = 'true';
            if (hint) hint.textContent = LOCKED_DROP_HINT;
        } else if (input.dataset.serverLocked !== 'true') {
            input.disabled = false;
            delete input.dataset.stagedLocked;
            if (zone) {
                zone.classList.remove('has-document');
                zone.classList.remove('is-staged');
                const headingSpan = zone.querySelector('.rfp-registration-file-heading > span');
                if (headingSpan) headingSpan.textContent = 'Required';
            }
            if (hint) hint.textContent = DEFAULT_DROP_HINT;
        }
    }

    async function undoStagedFile(input) {
        if (!input) return;
        const form = input.closest('form');
        clearValidationFailure(form, input.dataset.docType);
        const zone = input.closest('[data-registration-drop-zone]');
        if (zone) {
            zone.classList.remove('has-document');
            zone.classList.remove('is-staged');
            zone.classList.remove('is-dragging');
            zone.classList.remove('has-validation-error');
            const headingSpan = zone.querySelector('.rfp-registration-file-heading > span');
            if (headingSpan && input.dataset.serverLocked !== 'true') {
                headingSpan.textContent = 'Required';
            }
        }
        updateDropZoneLockState(input, false);
        clearSelectedFile(input);
        const badge = input.parentNode.querySelector('.rfp-staged-file-info');
        if (badge) badge.remove();
        showZoneError(input, '');
        showZoneStatus(input, '');
        updatePendingBannerAndButtons();
        await withTimeout(removeFileFromIndexedDB(input.dataset.itemId, input.dataset.docType), 3000);
    }

    function updateStagedBadge(input, file, isRestored) {
        updatePhysicalPlateQuestion(input, file);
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
                if (typeof window.openRfpDocumentViewer === 'function') {
                    const blobUrl = URL.createObjectURL(file);
                    const vehicleLabel = input.dataset.vehicleLabel || 'Vehicle';
                    const docTypeLabel = input.dataset.docType === 'official_receipt' ? 'Official receipt (OR)' : 'Certificate of registration (CR)';
                    window.openRfpDocumentViewer({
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
                await undoStagedFile(input);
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

    function hasPendingRegistrationFiles() {
        return Array.from(registrationScope().querySelectorAll('.rfp-registration-file-input')).some(function(input) {
            return Boolean(getSelectedFile(input));
        });
    }

    function physicalPlateControl(input) {
        if (!input || input.dataset.docType !== 'certificate_of_registration') return null;
        return input.closest('form')?.querySelector('[data-physical-plate-select]')
            || input.closest('[data-registration-drop-zone]')?.querySelector('[data-physical-plate-select]')
            || document.getElementById('registration-physical-plate-' + input.dataset.itemId);
    }

    function updatePhysicalPlateQuestion(input, file) {
        const select = physicalPlateControl(input);
        if (!select) return;
        const question = select.closest('[data-physical-plate-question]');
        const container = select.closest('[data-physical-plate-container]');
        const form = input.closest('form');
        if (container) container.hidden = false;
        if (question) question.hidden = false;
        select.required = false;
        const requestLocked = registrationRequestLocked(form);
        const transmittalFiled = question?.dataset.transmittalFiled === 'true';
        const confirmationLocked = transmittalFiled;
        const undoLocked = transmittalFiled;
        const formSaving = form?.dataset.autoSaving === 'true'
            || form?.dataset.registrationSaving === 'true'
            || form?.dataset.requestStateSaving === 'true';
        const locked = confirmationLocked;
        select.disabled = locked || form?.dataset.autoSaving === 'true' || form?.dataset.registrationSaving === 'true';
        select.value = select.value || select.dataset.savedValue || '0';
        const confirmed = select.value === '1';
        const confirmation = question?.querySelector('[data-physical-plate-confirmed]');
        if (confirmation) confirmation.value = confirmed ? '1' : '0';
        const confirming = question ? question.dataset.plateConfirming === 'true' : false;
        const confirm = question?.querySelector('[data-confirm-physical-plate]');
        const undo = question?.querySelector('[data-undo-physical-plate]');
        const plateSaving = question?.dataset.plateSaving === 'true';
        if (confirm) {
            confirm.textContent = confirmed ? 'Yes' : 'Confirm';
            confirm.classList.toggle('is-confirmed-yes', confirmed);
            confirm.dataset.confirmed = confirmed ? 'true' : 'false';
            confirm.disabled = confirmationLocked || formSaving || confirmed || confirming || plateSaving;
            if (confirmed) {
                confirm.title = 'Physical plate availability is already saved';
            } else if (confirmationLocked) {
                confirm.title = 'Choose Undo Request to change physical plate confirmation';
            } else {
                confirm.title = 'Confirm physical plate availability';
            }
        }
        if (undo) {
            undo.hidden = !confirmed || undoLocked;
            undo.disabled = formSaving || confirming || plateSaving || undoLocked;
        }
    }

    async function savePhysicalPlateAvailability(form, input, available) {
        const select = physicalPlateControl(input);
        const question = select?.closest('[data-physical-plate-question]');
        if (!question || question.dataset.plateSaving === 'true') return;
        const formSaving = form?.dataset.autoSaving === 'true'
            || form?.dataset.registrationSaving === 'true'
            || form?.dataset.requestStateSaving === 'true';
        if (formSaving) return;

        question.dataset.plateSaving = 'true';
        updatePhysicalPlateQuestion(input, getSelectedFile(input));
        try {
            if (available) {
                if (!await window.GLSDialog.confirm('Are you sure you want to confirm that the Physical Plate is available?', {
                    title: 'Physical Plate Available?',
                    confirmText: 'Confirm',
                    cancelText: 'Keep previous value',
                    tone: 'primary',
                })) return;
            }

            const stillSaving = form?.dataset.autoSaving === 'true'
                || form?.dataset.registrationSaving === 'true'
                || form?.dataset.requestStateSaving === 'true';
            if (stillSaving) return;

            const response = await fetch(question.dataset.updateUrl, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(form),
                },
                body: JSON.stringify({ has_physical_plate: available, physical_plate_confirmed: true }),
            });
            let result = null;
            try { result = await response.json(); } catch (ignore) {}
            if (!response.ok || !result || !result.success || result.has_physical_plate !== available) {
                const messages = result?.errors ? Object.values(result.errors).flat() : [];
                throw new Error(messages.join(' ') || result?.message || 'Physical plate availability could not be saved. Try again.');
            }
            select.value = available ? '1' : '0';
            select.dataset.savedValue = select.value;
            updatePhysicalPlateQuestion(input, getSelectedFile(input));
            const file = getSelectedFile(input);
            if (file) await withTimeout(saveFileToIndexedDB(input.dataset.itemId, input.dataset.docType, file), 3000);
        } catch (exception) {
            if (typeof window.GLSDialog?.alert === 'function') {
                await window.GLSDialog.alert(exception.message || 'Physical plate availability could not be saved. Try again.', {
                    title: 'Physical plate could not be saved',
                    tone: 'danger',
                });
            }
        } finally {
            delete question.dataset.plateSaving;
            updatePhysicalPlateQuestion(input, getSelectedFile(input));
        }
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
        const plate = physicalPlateControl(input);
        if (plate && !preserveChecks) plate.value = plate.dataset.savedValue || '0';
        updatePhysicalPlateQuestion(input, null);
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

    function registrationRequestLocked(form) {
        return form?.dataset.registrationSaved === 'true' && form.dataset.registrationEditing !== 'true';
    }

    function canSaveUnchangedRequest(form) {
        const inputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
        return form.dataset.registrationEditing === 'true' && inputs.length > 0
            && inputs.every(function(input) { return input.dataset.serverLocked === 'true' && !getSelectedFile(input); });
    }

    document.addEventListener('rfp:registration-edit-state', function(event) {
        const form = event.target.closest('form.rfp-registration-upload');
        if (!form) return;
        const input = documentInput(form, 'certificate_of_registration');
        if (input) updatePhysicalPlateQuestion(input, getSelectedFile(input));
        updatePendingBannerAndButtons();
    });

    function updatePendingBannerAndButtons() {
        const scope = registrationScope();
        const inputs = scope.querySelectorAll('.rfp-registration-file-input');
        let totalFilesCount = 0;
        const vehicleIdsWithFiles = new Set();

        inputs.forEach(function(input) {
            if (getSelectedFile(input)) {
                totalFilesCount += 1;
                vehicleIdsWithFiles.add(input.dataset.itemId);
            }
        });

        const pendingBanner = document.getElementById('rfp-pending-uploads-bar');
        const countSpans = scope.querySelectorAll('.rfp-pending-count');

        countSpans.forEach(function(span) {
            span.textContent = totalFilesCount;
        });

        const stagedForms = [];
        scope.querySelectorAll('form.rfp-registration-upload').forEach(function(form) {
            const formInputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
            const hasStagedFile = formInputs.some(function(input) {
                return Boolean(getSelectedFile(input));
            });
            if (hasStagedFile) stagedForms.push(form);
            const checks = currentChecksFor(form);
            const checking = checks.some(function(check) { return check.status === 'checking'; });
            const reviewing = checks.some(function(check) { return check.status === 'review'; });
            const failedCheck = checks.find(function(check) { return ['failed', 'cancelled'].includes(check.status); });
            const hasOr = Boolean(getSelectedFile(documentInput(form, 'official_receipt'))) || documentInput(form, 'official_receipt')?.dataset.serverLocked === 'true';
            const hasCr = Boolean(getSelectedFile(documentInput(form, 'certificate_of_registration'))) || documentInput(form, 'certificate_of_registration')?.dataset.serverLocked === 'true';
            const status = form.querySelector('[data-registration-check-status]');
            if (status) {
                status.hidden = !hasStagedFile && formInputs.every(function(input) { return input.dataset.serverLocked === 'true'; });
                status.textContent = checking ? 'Checking registration documents...'
                    : reviewing ? 'Document differences found. Review the OR/CR issues above.'
                    : failedCheck?.status === 'cancelled' ? 'Upload cancelled. Selection has been undone.'
                    : failedCheck?.status === 'failed' ? 'Document check failed. Review the errors, correct the files, or retry the check.'
                    : (hasStagedFile && (!hasOr || !hasCr)) ? 'Both Official Receipt (OR) and Certificate of Registration (CR) are required to save the request.'
                    : registrationCheckPassed(form) ? 'Registration documents checked. Ready to save request.'
                    : 'Choose an OR or CR to check. Both documents are required to save the request.';
            }
            const progress = form.querySelector('[data-registration-check-progress]');
            if (progress) progress.hidden = !checking;
            const retry = form.querySelector('[data-registration-check-retry]');
            if (retry) {
                retry.hidden = !hasStagedFile || !failedCheck;
                retry.disabled = uploadIsBlocked() || pendingDocumentChecks.size > 0;
            }
            const article = form.closest('article.rfp-registration-vehicle') || form;
            const historyBtns = article.querySelectorAll('[data-registration-cancelled-history]');
            const hasHistory = window.GLSRegistrationValidation?.hasCancelledHistory?.(form.dataset.itemId);
            historyBtns.forEach(function(btn) {
                btn.hidden = !hasHistory;
                btn.style.display = hasHistory ? 'inline-flex' : 'none';
            });
            const submitBtn = form.querySelector('[data-vehicle-upload-submit]');
            if (submitBtn && form.dataset.submitting !== 'true' && form.dataset.autoSaving !== 'true') {
                submitBtn.disabled = form.dataset.requestStateSaving === 'true' || uploadIsBlocked() || pendingDocumentChecks.size > 0 || registrationRequestLocked(form)
                    || (!registrationCheckPassed(form) && !canSaveUnchangedRequest(form));
            }
        });
        scope.querySelectorAll('article.rfp-registration-vehicle').forEach(function(article) {
            const itemId = article.dataset.itemId;
            const historyBtns = article.querySelectorAll('[data-registration-cancelled-history]');
            const hasHistory = window.GLSRegistrationValidation?.hasCancelledHistory?.(itemId);
            historyBtns.forEach(function(btn) {
                btn.hidden = !hasHistory;
                btn.style.display = hasHistory ? 'inline-flex' : 'none';
            });
        });
        const globalHistoryBtn = document.getElementById('rfp-global-cancelled-history-btn');
        if (globalHistoryBtn) {
            const hasAnyHistory = window.GLSRegistrationValidation?.hasCancelledHistory?.();
            globalHistoryBtn.hidden = !hasAnyHistory;
            globalHistoryBtn.style.display = hasAnyHistory ? 'inline-flex' : 'none';
        }
        const batchButton = document.getElementById('rfp-banner-upload-all-btn');
        if (batchButton) {
            batchButton.disabled = uploadIsBlocked() || pendingDocumentChecks.size > 0
                || !stagedForms.length || stagedForms.some(function(form) { return !registrationCheckPassed(form); });
        }

        if (totalFilesCount > 0) {
            if (pendingBanner) {
                pendingBanner.style.display = 'flex';
                const titleElem = document.getElementById('rfp-pending-uploads-title');
                if (titleElem) {
                    const vehicleWord = vehicleIdsWithFiles.size === 1 ? '1 vehicle' : vehicleIdsWithFiles.size + ' vehicles';
                    const fileWord = totalFilesCount === 1 ? '1 document' : totalFilesCount + ' documents';
                    titleElem.innerHTML = '<strong>' + fileWord + ' selected across ' + vehicleWord + ' (<span class="rfp-pending-count">' + totalFilesCount + '</span>)</strong>';
                }
            }
        } else {
            if (pendingBanner) {
                pendingBanner.style.display = 'none';
            }
        }
        window.GLSFloatingSaveAll?.syncStack?.();
    }

    async function restoreFilesFromIndexedDB() {
        const storedEntries = await getAllRfpFilesFromIndexedDB();
        if (!storedEntries || storedEntries.length === 0) {
            updatePendingBannerAndButtons();
            return;
        }

        for (const entry of storedEntries) {
            const input = document.getElementById('registration-' + entry.item_id + '-' + entry.doc_type);
            if (!input) continue;

            // Preserve possible recovery copies while keeping saved-document controls locked.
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
                const physicalPlate = physicalPlateControl(input);
                if (physicalPlate) {
                    const independentlySaved = physicalPlate.closest('[data-physical-plate-question]')?.dataset.updateUrl;
                    physicalPlate.value = !independentlySaved && ['0', '1'].includes(String(entry.has_physical_plate))
                        ? String(entry.has_physical_plate)
                        : (physicalPlate.dataset.savedValue || '0');
                }
                updatePhysicalPlateQuestion(input, fileObj);
                updateStagedBadge(input, fileObj, true);
            } catch (err) {
                console.warn('GLS: Failed restoring file to input', err);
            }
        }

        updatePendingBannerAndButtons();
        const formsToCheck = Array.from(registrationScope().querySelectorAll('form.rfp-registration-upload'));
        await runWithConcurrency(formsToCheck, MAX_CONCURRENT_DOC_CHECKS, function(form) {
            return checkRegistrationDocuments(form);
        });
    }

    const MAX_REGISTRATION_FILE_BYTES = 10 * 1024 * 1024;
    const ALLOWED_REGISTRATION_FILE = /\.(pdf|jpe?g|png)$/i;
    const MAX_CONCURRENT_RFP_UPLOADS = 4;
    const MAX_CONCURRENT_DOC_CHECKS = 4;
    const autoSavesInFlight = new Set();
    let reloadAfterAutoSave = null;
    let uploadInProgress = false;
    let mismatchModalPauses = 0;
    const uploadFiles = new Map();
    const uploadAttempts = new WeakMap();

    async function runWithConcurrency(items, limit, worker) {
        if (!items.length) return;
        let nextIndex = 0;
        const workerCount = Math.min(Math.max(1, limit), items.length);
        await Promise.all(Array.from({ length: workerCount }, async function() {
            while (nextIndex < items.length) {
                const index = nextIndex++;
                await worker(items[index], index);
            }
        }));
    }

    const uploadProgressModal = document.getElementById('rfp-upload-progress-modal');
    const uploadProgressFiles = document.getElementById('rfp-upload-progress-files');
    const uploadProgressMinimizeButton = document.getElementById('rfp-upload-minimize-btn');
    function setUploadProgressMinimized(minimized) {
        uploadProgressModal.classList.toggle('is-minimized', minimized);
        uploadProgressMinimizeButton.setAttribute('aria-expanded', String(!minimized));
        uploadProgressMinimizeButton.setAttribute('aria-label', minimized ? 'Restore upload progress' : 'Minimize upload progress');
        uploadProgressMinimizeButton.setAttribute('title', minimized ? 'Restore upload progress' : 'Minimize upload progress');
        uploadProgressMinimizeButton.textContent = minimized ? '+' : '−';
    }
    uploadProgressMinimizeButton.addEventListener('click', function() {
        setUploadProgressMinimized(!uploadProgressModal.classList.contains('is-minimized'));
    });
    // Escape is treated the same as Stop Upload: keep the wait modal visible
    // until the active request has been aborted and its cleanup has finished.
    uploadProgressModal.addEventListener('cancel', function(event) {
        event.preventDefault();
        if (currentUploadAbortController) {
            currentUploadAbortController.abort();
            setUploadProgressMessage('Stopping Save Request...');
        }
    });

    function setUploadProgressMessage(message) {
        const status = document.getElementById('rfp-upload-progress-status');
        if (status) {
            status.textContent = message;
            status.hidden = false;
        }
        document.getElementById('rfp-upload-progress-message').textContent = message;
    }

    const regSection = document.getElementById('registration-documents');
    const rfpActivityUrl = regSection?.dataset.activityUrl || ('/rfp/' + currentRfpId + '/activity');
    const rfpAcquireUrl = regSection?.dataset.activityAcquireUrl || ('/rfp/' + currentRfpId + '/activity/acquire');
    const rfpReleaseUrl = regSection?.dataset.activityReleaseUrl || ('/rfp/' + currentRfpId + '/activity/release');
    let rfpIsLockedByOther = false;
    let rfpLockConflictInfo = null;

    async function checkRfpConcurrency() {
        try {
            const res = await fetch(rfpActivityUrl, {
                headers: { 'Accept': 'application/json' }
            });
            if (!res.ok) return;
            const data = await res.json();
            const alertEl = document.getElementById('rfp-concurrency-alert');
            const msgEl = document.getElementById('rfp-concurrency-message');

            const wasLocked = rfpIsLockedByOther;
            if (data.in_conflict && data.conflict) {
                rfpIsLockedByOther = true;
                rfpLockConflictInfo = data.conflict;
                const text = 'Another user (' + (data.conflict.user_name || 'Someone') + ') is currently ' + (data.conflict.action || 'updating') + ' this request. Please wait until they finish to avoid conflicts.';
                if (msgEl) msgEl.textContent = text;
                if (alertEl) {
                    alertEl.style.display = 'block';
                    if (!wasLocked) window.GLSViewSnap?.snap?.(alertEl, { block: 'center' });
                }
            } else {
                rfpIsLockedByOther = false;
                rfpLockConflictInfo = null;
                if (alertEl) alertEl.style.display = 'none';
            }
            updatePendingBannerAndButtons();
        } catch (ignore) {}
    }

    function uploadIsBlocked() {
        return uploadInProgress || rfpIsLockedByOther;
    }

    function prepareUploadFiles(forms, targetDocType = null) {
        uploadFiles.clear();
        uploadProgressFiles.replaceChildren();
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
                meta.textContent = (form.dataset.vehicleCs || 'Vehicle') + ' · ' + type;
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
                uploadProgressFiles.appendChild(row);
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
            // Advance smoothly by real elapsed time while the system buffers and validates,
            // so progress continues even when the user switches to another browser tab.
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
                    // Enter server buffering & validation phase below 100%, creeping forward slowly.
                    value = Math.max(file.currentValue || 0, Math.min(88, Math.max(85, rawPercent * 0.88)));
                } else {
                    // While transferring, reflect actual network progress.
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

    function openUploadProgress(message, forms, targetDocType = null) {
        if (uploadIsBlocked()) return false;
        prepareUploadFiles(forms, targetDocType);
        setUploadProgressMessage(message);
        setUploadProgressMinimized(false);
        uploadProgressModal.showModal();
        uploadInProgress = true;
        if (!releaseUploadKeepAlive && typeof bgLoading()?.keepAlive === 'function') {
            releaseUploadKeepAlive = bgLoading().keepAlive();
        }
        return true;
    }

    function closeUploadProgress() {
        if (uploadInProgress) return;
        currentUploadAbortController = null;
        uploadFiles.forEach(function(file) {
            clearFileTimer(file);
        });
        if (releaseUploadKeepAlive) {
            const release = releaseUploadKeepAlive;
            releaseUploadKeepAlive = null;
            release();
        }
        if (uploadProgressModal.open) uploadProgressModal.close();
        window.GLSUploadFeedback?.hideWaitToast?.();
        setUploadProgressMinimized(false);
        const status = document.getElementById('rfp-upload-progress-status');
        if (status) status.hidden = true;
        const button = document.getElementById('rfp-banner-upload-all-btn');
        if (button) {
            button.setAttribute('aria-busy', 'false');
        }
        updatePendingBannerAndButtons();
    }

    // IndexedDB can stall (e.g. blocked by another tab); never let it hold up the upload.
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

    function reloadAtVehicle(itemId) {
        if (window.GLSLoading?.leaving) return;
        try {
            history.replaceState(null, '', window.location.pathname + window.location.search + '#vehicle-registration-' + itemId);
        } catch (ignore) {}
        window.GLSViewSnap?.remember?.('#vehicle-registration-' + itemId, { block: 'start' });
        window.location.reload();
    }

    function validRegistrationFile(file) {
        return Boolean(file) && ALLOWED_REGISTRATION_FILE.test(file.name) && file.size <= MAX_REGISTRATION_FILE_BYTES;
    }

    function setVehicleUploadBusy(form, busy) {
        form.dataset.registrationSaving = busy ? 'true' : 'false';
        const crInput = documentInput(form, 'certificate_of_registration');
        if (crInput) updatePhysicalPlateQuestion(crInput, getSelectedFile(crInput));
        const button = form.querySelector('[data-vehicle-upload-submit]');
        if (!button) return;
        if (busy) {
            if (!button.dataset.uploadLabel) button.dataset.uploadLabel = button.textContent;
            button.disabled = true;
            button.textContent = 'Saving request...';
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

    function applyUploadedVehicleValues(form, values) {
        if (!values || typeof values !== 'object') return;
        const container = form.closest('.rfp-registration-vehicle') || document;
        ['mv_file_no', 'plate_assignment', 'address'].forEach(function(field) {
            const next = typeof values[field] === 'string' ? values[field].trim() : '';
            if (!next) return;
            container.querySelectorAll('[data-registration-field="' + field + '"]').forEach(function(el) {
                setRegistrationFieldValue(el, next);
                el.hidden = false;
            });
        });
    }

    function markDocumentsSaved(inputs) {
        Array.from(inputs).forEach(function(input) {
            const file = getSelectedFile(input);
            if (!file) return;
            const form = input.closest('form');
            window.GLSRegistrationValidation?.reportDocumentState?.(input.dataset.docType, 'saved', {
                itemId: form.dataset.itemId,
                vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                filename: file.name,
            });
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
            const plate = physicalPlateControl(input);
            if (plate) plate.dataset.savedValue = plate.value;
            clearSelectedFile(input, true);
            updateStagedBadge(input, null, false);
            input.disabled = true;
            showZoneStatus(input, 'Saved: ' + file.name + '. Refresh the page to view the uploaded document.');
            // Cancelled upload history is preserved for audit purposes throughout multiple uploads.
        });
        const form = Array.from(inputs)[0]?.closest('form');
        if (form && Array.from(form.querySelectorAll('input.rfp-registration-file-input')).every(function(input) {
            return input.dataset.serverLocked === 'true';
        })) window.GLSRfpRegistrationEdit?.lock(form);
    }

    function vehicleHasBothDocuments(form) {
        const types = ['official_receipt', 'certificate_of_registration'];
        return types.every(function(type) {
            const input = documentInput(form, type);
            if (!input) return false;
            return input.dataset.serverLocked === 'true' || Boolean(getSelectedFile(input));
        });
    }

    function registrationCheckPassed(form) {
        if (!vehicleHasBothDocuments(form)) return false;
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
            const physicalPlate = physicalPlateControl(input);
            if (file && physicalPlate) {
                if (physicalPlate.closest('[data-physical-plate-question]')?.dataset.updateUrl) return;
                payload.set('has_physical_plate', physicalPlate.value);
                const confirmation = physicalPlate.closest('[data-physical-plate-question]')?.querySelector('[data-physical-plate-confirmed]');
                payload.set('physical_plate_confirmed', confirmation?.value || '0');
            }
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

    /**
     * Wait for all sibling mismatch checks on the same form to finish their
     * mismatch decisions. This ensures the user decides on both OR and CR
     * before any upload starts, so cancelled documents are excluded from the
     * upload batch. A sibling is only "pending" if its status is still
     * 'checking' (i.e., the mismatch decision has not been made yet).
     */
    function waitForSiblingMismatchChecks(form, selfCheck) {
        return new Promise(function(resolve) {
            function poll() {
                const siblingsPending = Array.from(pendingDocumentChecks).some(function(check) {
                    return check !== selfCheck && !check.cancelled
                        && ['checking', 'review'].includes(check.status)
                        && check.docTypes && check.docTypes.some(function(type) {
                            return getDocumentCheck(form, type) === check;
                        });
                });
                if (!siblingsPending) {
                    resolve();
                    return;
                }
                // Re-check after a short delay until siblings resolve.
                bgTimeout(poll, 80);
            }
            poll();
        });
    }

    function checkRegistrationDocuments(form, retry = false, targetDocType = null) {
        const inputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
        if (!targetDocType) {
            // Validate each selected document immediately, including when its counterpart is absent.
            const stagedTypes = inputs
                .filter(function(input) { return input.dataset.serverLocked !== 'true' && Boolean(getSelectedFile(input)); })
                .map(function(input) { return input.dataset.docType; });
            if (!stagedTypes.length) {
                updatePendingBannerAndButtons();
                return Promise.resolve();
            }
            // Restored drafts and retries need the same independent OR/CR
            // requests as fresh selections, so each result can update the modal.
            return Promise.all(stagedTypes.map(function(type) {
                return checkRegistrationDocuments(form, retry, type);
            }));
        }
        const input = documentInput(form, targetDocType);
        const file = input ? getSelectedFile(input) : null;
        if (!input || input.dataset.serverLocked === 'true' || !file) {
            updatePendingBannerAndButtons();
            return Promise.resolve();
        }
        if (rfpIsLockedByOther) {
            inputs.forEach(function(input) { showZoneStatus(input, 'Request is currently being updated by another user.'); });
            return Promise.resolve();
        }
        const previous = getDocumentCheck(form, targetDocType);
        if (previous && !previous.cancelled && previous.files.get(targetDocType) === file
            && (!retry || ['checking', 'review'].includes(previous.status))) {
            return previous.promise || Promise.resolve();
        }
        const docTypes = [targetDocType];

        const check = {
            files: new Map([[targetDocType, file]]),
            docTypes,
            status: 'checking',
            mismatchAcknowledged: false,
            cancelled: false,
        };
        docTypes.forEach(function(type) { setDocumentCheck(form, type, check); });
        pendingDocumentChecks.add(check);
        updatePendingBannerAndButtons();

        const checkPromise = (async function() {
            if (!isCurrentDocumentCheck(form, check)) return;
            let finishReviewChecks = null;
            try {
                clearValidationFailure(form, targetDocType);
                const payload = registrationPayload(form, targetDocType);
                payload.append('validation_only', '1');
                const upload = await sendRegistrationUpload(form, payload, check);
                finishReviewChecks = upload.finishChecks;
                const { response, result, mismatchAcknowledged, acceptedResult } = upload;
                if (result?.cancelled !== true && !isCurrentDocumentCheck(form, check)) return;
                if (!response.ok || !result?.success || result.validated !== true) {
                    const failure = new Error(result?.message || 'The documents could not be checked. Check your connection and retry.');
                    failure.registrationResult = result;
                    throw failure;
                }
                check.mismatchAcknowledged = mismatchAcknowledged;
                check.status = 'passed';
                check.docTypes.forEach(function(type) {
                    window.GLSRegistrationValidation?.reportDocumentState?.(type, 'checked', {
                        itemId: form.dataset.itemId,
                        vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                        filename: check.files.get(type)?.name || '',
                    });
                });
                finishReviewChecks?.();
                finishReviewChecks = null;
                inputs.forEach(function(input) { showZoneStatus(input, ''); });
                // Validation never saves by itself. Once both documents have
                // passed (including a confirmed mismatch), Save Request opens
                // the closed-import upload progress card.
            } catch (exception) {
                finishReviewChecks = exception.finishRegistrationChecks || finishReviewChecks;
                if (exception.registrationResult?.cancelled !== true && !isCurrentDocumentCheck(form, check)) return;
                check.status = exception.registrationResult?.cancelled ? 'cancelled' : 'failed';
                if (exception.registrationResult?.cancelled) {
                    const cancelledDocType = exception.registrationResult.cancelledDocType;
                    inputs.forEach(function(input) {
                        if (!cancelledDocType || input.dataset.docType === cancelledDocType) {
                            showZoneStatus(input, exception.message);
                        }
                    });
                    const resMismatches = exception.registrationResult.mismatches || [];
                    const resErrors = exception.registrationResult.errors
                        ? Object.values(exception.registrationResult.errors).flat()
                        : [];

                    // Record the cancellation using the file snapshot captured
                    // at check start (check.files). The cancel-event handler
                    // may have already cleared the live input by this point.
                    var docTypesToRecord = cancelledDocType
                        ? [cancelledDocType]
                        : check.docTypes.filter(function(t) { return check.files.has(t); });
                    docTypesToRecord.forEach(function(dt) {
                        var origFile = check.files.get(dt);
                        var docMismatches = resMismatches.filter(function(m) {
                            return !m.document_type || m.document_type === dt;
                        });
                        if (window.GLSRegistrationValidation?.recordCancelledUpload) {
                            window.GLSRegistrationValidation.recordCancelledUpload({
                                itemId: form.dataset.itemId,
                                vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                                docType: dt,
                                filename: origFile ? origFile.name : '',
                                mismatches: docMismatches.length ? docMismatches : resMismatches,
                                errors: resErrors,
                            });
                        }
                    });

                    // Undo any staged files that haven't been cleared yet
                    for (const inp of inputs) {
                        if (inp.dataset.serverLocked !== 'true' && getSelectedFile(inp)) {
                            if (!cancelledDocType || inp.dataset.docType === cancelledDocType) {
                                await undoStagedFile(inp);
                            }
                        }
                    }
                    updatePendingBannerAndButtons();
                } else if (exception.registrationResult?.errors?.registration) {
                    const conflictMsg = exception.registrationResult.errors.registration[0];
                    inputs.forEach(function(input) { showZoneStatus(input, conflictMsg); });
                    checkRfpConcurrency();
                } else {
                    window.GLSRegistrationValidation.open(recordValidationFailure(form, exception.registrationResult, exception.message), { queueIfOpen: true });
                }
            } finally {
                finishReviewChecks?.();
                pendingDocumentChecks.delete(check);
                updatePendingBannerAndButtons();
            }
        })();
        check.promise = checkPromise;
        return checkPromise;
    }

    async function sendRegistrationUpload(form, payload, check = null) {
        let acknowledged = Boolean(!check && payloadDocumentTypes(form, payload).some(function(type) {
            return getDocumentCheck(form, type)?.mismatchAcknowledged;
        }));
        if (acknowledged) payload.set('mismatch_acknowledged', '1');
        let acceptedResult = null;
        for (let attempt = 0; attempt < 2; attempt++) {
            const headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrfToken(form) };
            let response;
            const mismatchChecks = beginPayloadMismatchChecks(form, payload);
            let mismatchChecksFinished = false;
            const finishMismatchChecks = function() {
                if (mismatchChecksFinished) return;
                mismatchChecksFinished = true;
                endPayloadMismatchChecks(mismatchChecks);
            };
            try {
                if (!check && currentUploadAbortController?.signal?.aborted) {
                    throw new Error('The upload was stopped.');
                }
                const signal = !check ? currentUploadAbortController?.signal : null;
                if (check) {
                    response = await fetch(form.action, { method: 'POST', body: payload, credentials: 'same-origin', headers });
                } else {
                    const transport = window.GLSRegistrationUpload;
                    const measurable = typeof transport?.send === 'function' && (typeof transport.supported !== 'function' || transport.supported());
                    beginUploadFiles(form, measurable);
                    const currentAttempt = {};
                    uploadAttempts.set(form, currentAttempt);
                    if (measurable) {
                        response = await transport.send(form.action, payload, { headers, signal, onProgress(update) {
                            if (uploadAttempts.get(form) === currentAttempt) updateUploadFiles(form, update);
                        } });
                    } else {
                        response = await fetch(form.action, { method: 'POST', body: payload, credentials: 'same-origin', headers, signal });
                    }
                    uploadAttempts.delete(form);
                }
            } catch (error) {
                uploadAttempts.delete(form);
                if (check) error.finishRegistrationChecks = finishMismatchChecks;
                else finishMismatchChecks();
                throw error;
            }
            let result = null;
            try {
                result = await response.json();
            } catch (ignore) {}
            if (check && !isCurrentDocumentCheck(form, check)) {
                finishMismatchChecks();
                return { response, result, mismatchAcknowledged: false, acceptedResult: null };
            }
            const currentMismatches = payloadMismatches(form, payload, result?.mismatches);
            if (response.ok || acknowledged || result?.mismatch_required !== true || !currentMismatches.length || attempt === 1) {
                // Publish this document's outcome before ending its pending
                // state, so the existing review and counts stay visible.
                if (check) {
                    return { response, result, mismatchAcknowledged: acknowledged, acceptedResult, finishChecks: finishMismatchChecks };
                }
                finishMismatchChecks();
                return { response, result, mismatchAcknowledged: acknowledged, acceptedResult };
            }
            if (check) {
                // This document's server check is complete. Keep its decision
                // pending while the user reviews the issue, without leaving
                // the loading animation active.
                check.status = 'review';
                updatePendingBannerAndButtons();
            }
            let pausedProgressModal = false;
            if (!check) {
                pausedProgressModal = true;
                mismatchModalPauses++;
                if (uploadProgressModal.open) {
                    uploadProgressModal.close();
                    setUploadProgressMinimized(false);
                }
            }
            let accepted;
            try {
                // This appends to an open OR/CR review and waits specifically
                // for this document's decision before the request continues.
                const context = {
                    itemId: form.dataset.itemId,
                    vehicleCs: form.dataset.vehicleCs,
                    vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                    filenames: {
                        official_receipt: getSelectedFile(documentInput(form, 'official_receipt'))?.name || '',
                        certificate_of_registration: getSelectedFile(documentInput(form, 'certificate_of_registration'))?.name || ''
                    }
                };
                const decision = window.GLSRegistrationValidation.requestMismatchConfirmation(currentMismatches, context);
                finishMismatchChecks();
                accepted = await decision;
            } finally {
                finishMismatchChecks();
                if (pausedProgressModal) {
                    mismatchModalPauses = Math.max(0, mismatchModalPauses - 1);
                    if (mismatchModalPauses === 0 && uploadInProgress && !uploadProgressModal.open) {
                        setUploadProgressMinimized(false);
                        uploadProgressModal.showModal();
                    }
                }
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
            if (check && !isCurrentDocumentCheck(form, check)) return { response, result, mismatchAcknowledged: false, acceptedResult: null };
            acknowledged = true;
            acceptedResult = typeof accepted === 'object' ? accepted : { accepted: true, docType: 'official_receipt' };
            payload.set('mismatch_acknowledged', '1');
            if (acceptedResult.docType && typeof payload.delete === 'function') {
                form.querySelectorAll('input.rfp-registration-file-input').forEach(function(inp) {
                    if (inp.dataset.docType !== acceptedResult.docType) {
                        payload.delete(inp.name);
                    }
                });
            }
        }
        return { response: null, result: null, mismatchAcknowledged: acknowledged, acceptedResult };
    }

    /**
     * Save the vehicle's checked OR/CR after an explicit upload action.
     * Returns true when an upload was started.
     */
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

    function autoSaveVehicle(form, acceptedDocType = null, bypassCheck = false, initialAcceptedResult = null) {
        if (form.dataset.autoSaving === 'true') {
            // A second switch can be accepted while its sibling is saving.
            // Preserve that exact document choice so both OR and CR upload,
            // one after the other, rather than dropping the earlier choice.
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
                'Your browser cannot save this request. Use Save Request after choosing the documents.'));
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

        currentUploadAbortController = new AbortController();
        if (!openUploadProgress('Saving request for ' + (form.dataset.vehicleCs || 'this vehicle') + '...', [form], acceptedDocType)) return false;

        form.dataset.autoSaving = 'true';
        autoSavesInFlight.add(form);
        setVehicleUploadBusy(form, true);
        selected.forEach(function(input) {
            const file = getSelectedFile(input);
            input.disabled = true;
            updatePhysicalPlateQuestion(input, file);
            const parts = zoneParts(input);
            if (parts.zone) parts.zone.setAttribute('aria-busy', 'true');
            showZoneError(input, '');
            showZoneStatus(input, 'Saving ' + (file ? file.name : 'document') + '…');
        });

        (async function() {
            let saved = false;
            let failureEntry = null;
            let acceptedResult = initialAcceptedResult;
            // Snapshot filenames before the cancel-event handler can clear them.
            var selectedFileNames = new Map(selected.map(function(inp) {
                var f = getSelectedFile(inp);
                return [inp.dataset.docType, f ? f.name : ''];
            }));
            try {
                const uploadData = await sendRegistrationUpload(form, payload);
                const response = uploadData.response;
                const result = uploadData.result;
                const mismatchAcknowledged = uploadData.mismatchAcknowledged;
                if (uploadData.acceptedResult) acceptedResult = uploadData.acceptedResult;
                if (!response.ok || !result || !result.success) {
                    const failure = new Error((result && result.message) || 'The documents could not be saved. Check your connection and try again.');
                    failure.registrationResult = result;
                    throw failure;
                }
                const savedInputs = (acceptedResult && acceptedResult.accepted && acceptedResult.docType)
                    ? selected.filter(input => input.dataset.docType === acceptedResult.docType)
                    : selected;

                await withTimeout(Promise.all(savedInputs.map(function(input) {
                    return removeFileFromIndexedDB(itemId, input.dataset.docType);
                })), 3000);
                markDocumentsSaved(savedInputs);
                applyUploadedVehicleValues(form, result.values);
                saved = true;
                finishUploadFiles(form, 'saved');

            } catch (exception) {
                uploadAttempts.delete(form);
                const wasStopped = exception.message === 'The upload was stopped.'
                    || exception.name === 'AbortError'
                    || currentUploadAbortController?.signal?.aborted;
                finishUploadFiles(form, wasStopped ? 'cancelled' : (exception.registrationResult?.cancelled ? 'cancelled' : 'error'));
                if (wasStopped) {
                    selected.forEach(function(input) { showZoneStatus(input, 'Upload was stopped.'); });
                } else if (exception.registrationResult?.cancelled) {
                    const cancelledDocType = exception.registrationResult.cancelledDocType;
                    selected.forEach(function(input) {
                        if (!cancelledDocType || input.dataset.docType === cancelledDocType) {
                            showZoneStatus(input, exception.message);
                        }
                    });
                    const resMismatches = exception.registrationResult.mismatches || [];
                    const resErrors = exception.registrationResult.errors
                        ? Object.values(exception.registrationResult.errors).flat()
                        : [];

                    // Record the cancellation using the filename snapshot captured
                    // before the cancel-event handler could clear the input.
                    var docTypesToRecord = cancelledDocType
                        ? [cancelledDocType]
                        : [...selectedFileNames.keys()];
                    docTypesToRecord.forEach(function(dt) {
                        var origName = selectedFileNames.get(dt) || '';
                        var docMismatches = resMismatches.filter(function(m) {
                            return !m.document_type || m.document_type === dt;
                        });
                        if (window.GLSRegistrationValidation?.recordCancelledUpload) {
                            window.GLSRegistrationValidation.recordCancelledUpload({
                                itemId: form.dataset.itemId,
                                vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                                docType: dt,
                                filename: origName,
                                mismatches: docMismatches.length ? docMismatches : resMismatches,
                                errors: resErrors,
                            });
                        }
                    });

                    // Undo any staged files that haven't been cleared yet
                    for (const input of selected) {
                        if (!cancelledDocType || input.dataset.docType === cancelledDocType) {
                            if (getSelectedFile(input)) await undoStagedFile(input);
                        }
                    }
                    updatePendingBannerAndButtons();
                } else {
                    failureEntry = recordValidationFailure(form, exception.registrationResult, exception.message);
                }
            } finally {
                form.dataset.autoSaving = 'false';
                autoSavesInFlight.delete(form);
                setVehicleUploadBusy(form, false);
                selected.forEach(function(input) {
                    if (!saved || ((acceptedResult && acceptedResult.accepted && acceptedResult.docType) && input.dataset.docType !== acceptedResult.docType)) {
                        input.disabled = Boolean(getSelectedFile(input)) || input.dataset.serverLocked === 'true';
                    }
                    const parts = zoneParts(input);
                    if (parts.zone) parts.zone.setAttribute('aria-busy', 'false');
                    updatePhysicalPlateQuestion(input, getSelectedFile(input));
                });
                updatePendingBannerAndButtons();
                uploadInProgress = false;
                closeUploadProgress();
                if (failureEntry) window.GLSRegistrationValidation.open(failureEntry, { queueIfOpen: true });
                if (saved) reloadAfterAutoSave = itemId;

                let restarted = false;
                if (form.dataset.autoSaveQueued === 'true') {
                    const queued = takeQueuedAcceptedAutoSave(form);
                    if (queued.remaining.length) {
                        form.dataset.autoSaveQueuedDocTypes = queued.remaining.join(',');
                        form.dataset.autoSaveQueued = 'true';
                    }
                    if (saved) restarted = autoSaveVehicle(form, queued.docType, Boolean(queued.docType));
                }
                // Keep other vehicles' selections in memory, even if their browser drafts are still saving.
                if (!restarted && reloadAfterAutoSave && autoSavesInFlight.size === 0 && validationFailures.size === 0 && !hasPendingRegistrationFiles()) {
                    reloadAtVehicle(reloadAfterAutoSave);
                }
            }
        })();

        return true;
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
                updatePendingBannerAndButtons();
                showDocumentValidationFailure(input, message, files[0]);
                await withTimeout(removeFileFromIndexedDB(itemId, docType), 3000);
                return;
            }
            const file = files[0];
            input._droppedFile = file;
            updateStagedBadge(input, file, false);
            updatePendingBannerAndButtons();
            // Keep a draft copy so the file survives a failed save or a reload.
            await Promise.all([
                withTimeout(saveFileToIndexedDB(itemId, docType, file), 3000),
                checkRegistrationDocuments(input.closest('form'))
            ]);
            return;
        }

        clearSelectedFile(input);
        updateStagedBadge(input, null, false);
        updatePendingBannerAndButtons();
        await withTimeout(removeFileFromIndexedDB(itemId, docType), 3000);
    }

    function setupFileInputListeners() {
        const scope = registrationScope();
        const fileInputs = scope.querySelectorAll('.rfp-registration-file-input');
        fileInputs.forEach(function(input) {
            if (input.dataset.dropBound === 'true') return;
            input.dataset.dropBound = 'true';

            input.addEventListener('change', function() {
                handleFileSelection(this, this.files);
            });
            const physicalPlate = physicalPlateControl(input);
            if (physicalPlate) {
                const question = physicalPlate.closest('[data-physical-plate-question]');
                const confirm = question?.querySelector('[data-confirm-physical-plate]');
                const undo = question?.querySelector('[data-undo-physical-plate]');
                async function plateChanged() {
                    showZoneError(input, '');
                    const file = getSelectedFile(input);
                    if (file) await withTimeout(saveFileToIndexedDB(input.dataset.itemId, input.dataset.docType, file), 3000);
                }
                physicalPlate.addEventListener('change', plateChanged);
                confirm?.addEventListener('click', async function() {
                    if (confirm.disabled) return;
                    if (question?.dataset.updateUrl) {
                        await savePhysicalPlateAvailability(input.closest('form'), input, true);
                        return;
                    }
                    const file = getSelectedFile(input);
                    if (input.dataset.serverLocked !== 'true') {
                        if (physicalPlate.disabled || physicalPlate.value === '1' || question.dataset.plateConfirming === 'true') return;
                        question.dataset.plateConfirming = 'true';
                        updatePhysicalPlateQuestion(input, file);
                        try {
                            const approved = await window.GLSDialog.confirm('Physical Plate Available?', {
                                title: 'Physical Plate Available?',
                                confirmText: 'Confirm',
                                cancelText: 'Keep previous value',
                            });
                            if (!approved || file !== getSelectedFile(input) || physicalPlate.disabled) return;
                            physicalPlate.value = '1';
                            const confirmation = question?.querySelector('[data-physical-plate-confirmed]');
                            if (confirmation) confirmation.value = '1';
                            updatePhysicalPlateQuestion(input, file);
                            await plateChanged();
                        } finally {
                            delete question.dataset.plateConfirming;
                            updatePhysicalPlateQuestion(input, getSelectedFile(input));
                        }
                    } else if (question?.dataset.updateUrl) {
                        await savePhysicalPlateAvailability(input.closest('form'), input, true);
                    }
                });
                undo?.addEventListener('click', async function() {
                    if (undo.hidden || undo.disabled) return;
                    if (question?.dataset.updateUrl) {
                        await savePhysicalPlateAvailability(input.closest('form'), input, false);
                        return;
                    }
                    const file = getSelectedFile(input);
                    if (input.dataset.serverLocked !== 'true') {
                        if (physicalPlate.disabled || physicalPlate.value !== '1' || question.dataset.plateConfirming === 'true') return;
                        physicalPlate.value = '0';
                        const confirmation = question?.querySelector('[data-physical-plate-confirmed]');
                        if (confirmation) confirmation.value = '0';
                        updatePhysicalPlateQuestion(input, getSelectedFile(input));
                        await plateChanged();
                    } else if (question?.dataset.updateUrl) {
                        await savePhysicalPlateAvailability(input.closest('form'), input, false);
                    }
                });
                updatePhysicalPlateQuestion(input, getSelectedFile(input));
            }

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

        // If a user drops on the grid gap/padding inside .rfp-registration-files or .rfp-registration-upload, guide them to the OR/CR box.
        scope.querySelectorAll('form.rfp-registration-upload, .rfp-registration-files').forEach(function(container) {
            if (container.dataset.containerDropBound === 'true') return;
            container.dataset.containerDropBound = 'true';
            container.addEventListener('dragover', function(event) {
                event.preventDefault();
            });
            container.addEventListener('drop', function(event) {
                if (event.target && event.target.closest && event.target.closest('[data-registration-drop-zone]')) return;
                event.preventDefault();
                event.stopPropagation();
                const targetInput = container.querySelector('input.rfp-registration-file-input:not(:disabled)')
                    || container.querySelector('input.rfp-registration-file-input');
                if (targetInput) {
                    showZoneError(targetInput, 'Drop the file directly into the Official receipt (OR) or Certificate of registration (CR) box.');
                }
            });
        });

        // Prevent a dropped file outside a document box from opening in the browser.
        if (!document.documentElement.dataset.rfpGlobalDropBound) {
            document.documentElement.dataset.rfpGlobalDropBound = 'true';
            ['dragover', 'drop'].forEach(function(type) {
                document.addEventListener(type, function(event) { event.preventDefault(); });
            });
        }

        if (!document.documentElement.dataset.rfpCancelFileBound) {
            document.documentElement.dataset.rfpCancelFileBound = 'true';
            const handledCancelEvents = new WeakSet();
            const handleCancelFile = async function(event) {
                if (event && handledCancelEvents.has(event)) return;
                if (event) handledCancelEvents.add(event);
                const { docType, vehicleIndex, itemId } = event?.detail || {};
                const forms = Array.from(registrationScope().querySelectorAll('form.rfp-registration-upload'));
                let targetForm = null;
                if (itemId && String(itemId) !== 'global') {
                    targetForm = forms.find(function(form) {
                        return String(form.dataset.itemId) === String(itemId);
                    }) || null;
                    // When cancelling a specific vehicle, never fall back to cancelling other vehicles.
                    if (!targetForm) return;
                } else if (typeof vehicleIndex === 'number' && forms[vehicleIndex]) {
                    targetForm = forms[vehicleIndex];
                } else if (forms.length === 1) {
                    targetForm = forms[0];
                }
                if (!targetForm) return;
                const inputs = Array.from(targetForm.querySelectorAll('input.rfp-registration-file-input'));
                for (const inp of inputs) {
                    if ((!docType || inp.dataset.docType === docType) && inp.dataset.serverLocked !== 'true' && getSelectedFile(inp)) {
                        await undoStagedFile(inp);
                    }
                }
                updatePendingBannerAndButtons();
            };
            if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
                document.addEventListener('registration:cancel-file', handleCancelFile);
            }
            if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
                window.addEventListener('registration:cancel-file', handleCancelFile);
            }
        }

        // Upload one vehicle at a time, keeping other vehicles' staged attachments available.
        const uploadForms = scope.querySelectorAll('form.rfp-registration-upload');
        uploadForms.forEach(function(form) {
            if (form.dataset.submitBound === 'true') return;
            form.dataset.submitBound = 'true';
            form.querySelector('[data-registration-check-retry]')?.addEventListener('click', function() {
                if (!uploadIsBlocked() && pendingDocumentChecks.size === 0) checkRegistrationDocuments(form, true);
            });
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                if (!uploadIsBlocked() && pendingDocumentChecks.size === 0 && canSaveUnchangedRequest(form)) {
                    if (form.dataset.registrationSaveUrl) window.GLSRfpRegistrationEdit?.save(form);
                    else window.GLSRfpRegistrationEdit?.lock(form);
                    updatePendingBannerAndButtons();
                    return;
                }
                if (registrationRequestLocked(form)) return;
                if (uploadIsBlocked() || pendingDocumentChecks.size > 0 || !registrationCheckPassed(form)) return;
                autoSaveVehicle(form);
            });
        });

        scope.querySelectorAll('[data-registration-cancelled-history]').forEach(function(btn) {
            if (btn.dataset.historyBound === 'true') return;
            btn.dataset.historyBound = 'true';
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const itemId = btn.dataset.itemId || btn.closest('form.rfp-registration-upload, article.rfp-registration-vehicle')?.dataset.itemId;
                window.GLSRegistrationValidation?.showCancelledHistory?.(itemId);
            });
        });

        const globalHistoryBtn = document.getElementById('rfp-global-cancelled-history-btn');
        if (globalHistoryBtn && globalHistoryBtn.dataset.historyBound !== 'true') {
            globalHistoryBtn.dataset.historyBound = 'true';
            globalHistoryBtn.addEventListener('click', function(e) {
                e.preventDefault();
                window.GLSRegistrationValidation?.showCancelledHistory?.();
            });
        }

        if (!document.documentElement.dataset.rfpHistoryEventBound) {
            document.documentElement.dataset.rfpHistoryEventBound = 'true';
            window.addEventListener('registration:cancelled-history-updated', function() {
                updatePendingBannerAndButtons();
            });
        }

        // Clear all staged drafts button
        const clearAllBtn = document.getElementById('rfp-clear-all-drafts-btn');
        if (clearAllBtn && clearAllBtn.dataset.clearBound !== 'true') {
            clearAllBtn.dataset.clearBound = 'true';
            clearAllBtn.addEventListener('click', async function() {
                if (!await window.GLSDialog.confirm('Are you sure you want to clear all staged attachments for this request?', {title: 'Clear staged attachments', confirmText: 'Clear attachments', tone: 'danger'})) {
                    return;
                }
                await clearAllRfpFilesFromIndexedDB();
                fileInputs.forEach(function(input) {
                    clearValidationFailure(input.closest('form'));
                    clearSelectedFile(input);
                    updateStagedBadge(input, null, false);
                });
                updatePendingBannerAndButtons();
            });
        }

        // Upload all staged documents from the pending uploads banner.
        const bannerUploadBtn = document.getElementById('rfp-banner-upload-all-btn');

        if (bannerUploadBtn && bannerUploadBtn.dataset.uploadAllBound !== 'true') {
            bannerUploadBtn.dataset.uploadAllBound = 'true';
            bannerUploadBtn.addEventListener('click', handleUploadAll);
        }

        const cancelBtn = document.getElementById('rfp-upload-cancel-btn');
        function onStopUploadClicked(e) {
            e.preventDefault();
            if (currentUploadAbortController) {
                currentUploadAbortController.abort();
                setUploadProgressMessage('Stopping upload...');
            }
        }
        if (cancelBtn && cancelBtn.dataset.cancelBound !== 'true') {
            cancelBtn.dataset.cancelBound = 'true';
            cancelBtn.addEventListener('click', onStopUploadClicked);
        }
    }

    async function handleUploadAll() {
        if (uploadIsBlocked() || pendingDocumentChecks.size > 0) return;
        const formsToUpload = Array.from(registrationScope().querySelectorAll('form.rfp-registration-upload')).filter(function(form) {
            return Array.from(form.querySelectorAll('input.rfp-registration-file-input')).some(function(input) {
                return Boolean(getSelectedFile(input));
            });
        });
        if (formsToUpload.length === 0) {
            await window.GLSDialog.alert('Choose an Official Receipt (OR) or Certificate of Registration (CR) for at least one vehicle.', {title: 'Choose documents', tone: 'warning'});
            return;
        }
        if (formsToUpload.some(function(form) { return !registrationCheckPassed(form); })) return;
        const totalForms = formsToUpload.length;
        if (!await window.GLSDialog.confirm('Save request for ' + totalForms + ' vehicle' + (totalForms > 1 ? 's' : '') + ' with chosen files?', {title: 'Save selected requests', confirmText: 'Save Request'})) return;
        if (pendingDocumentChecks.size > 0 || formsToUpload.some(function(form) { return !registrationCheckPassed(form); })) return;
        currentUploadAbortController = new AbortController();
        if (!openUploadProgress('Preparing vehicle documents...', formsToUpload)) return;
        const batchButton = document.getElementById('rfp-banner-upload-all-btn');
        if (batchButton) {
            batchButton.disabled = true;
            batchButton.setAttribute('aria-busy', 'true');
        }
        const statusText = document.getElementById('rfp-upload-progress-status');
        let successCount = 0;
        const failedEntries = [];
        try {
            const acquireRes = await fetch(rfpAcquireUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken(formsToUpload[0] || document) },
                body: JSON.stringify({ action: 'uploading registration documents' })
            });
            const acquireData = await acquireRes.json().catch(() => null);
            if (!acquireRes.ok || acquireData?.in_conflict) {
                closeUploadProgress();
                const conflictUser = acquireData?.conflict?.user_name || 'Another user';
                const conflictAction = acquireData?.conflict?.action || 'updating';
                const conflictMsg = 'Another user (' + conflictUser + ') is currently ' + conflictAction + ' this request. Please wait until they finish to prevent conflicts.';
                if (window.GLSDialog?.alert) {
                    await window.GLSDialog.alert(conflictMsg, { title: 'Request Busy', tone: 'warning' });
                } else {
                    alert(conflictMsg);
                }
                checkRfpConcurrency();
                return;
            }

            let completedCount = 0;
            let inFlightCount = 0;
            const updateBatchProgressMessage = function() {
                if (currentUploadAbortController?.signal?.aborted) {
                    setUploadProgressMessage('Stopping upload...');
                    return;
                }
                if (totalForms === 1) {
                    setUploadProgressMessage('Saving 1 of 1: ' + (formsToUpload[0].dataset.vehicleCs || 'Vehicle') + '...');
                    return;
                }
                if (inFlightCount > 0) {
                    setUploadProgressMessage('Saving ' + inFlightCount + ' vehicle' + (inFlightCount === 1 ? '' : 's') + ' at once (' + completedCount + ' of ' + totalForms + ' done)...');
                } else {
                    setUploadProgressMessage('Saved ' + completedCount + ' of ' + totalForms + ' vehicles...');
                }
            };

            await runWithConcurrency(formsToUpload, MAX_CONCURRENT_RFP_UPLOADS, async function(form) {
                if (currentUploadAbortController?.signal?.aborted) {
                    finishUploadFiles(form, 'cancelled');
                    form.querySelectorAll('input.rfp-registration-file-input').forEach(function(input) { showZoneStatus(input, 'Upload was stopped.'); });
                    return;
                }
                const itemId = form.dataset.itemId;
                inFlightCount++;
                setVehicleUploadBusy(form, true);
                updateBatchProgressMessage();
                const fileInputs = Array.from(form.querySelectorAll('input.rfp-registration-file-input'));
                const selected = fileInputs.filter(function(input) {
                    return input.dataset.serverLocked !== 'true' && Boolean(getSelectedFile(input));
                });
                const selectedFileNames = new Map(selected.map(function(inp) {
                    const f = getSelectedFile(inp);
                    return [inp.dataset.docType, f ? f.name : ''];
                }));
                try {
                    clearValidationFailure(form);
                    const formData = registrationPayload(form);
                    formData.set('keep_activity_lock', '1');
                    const { response, result, acceptedResult } = await sendRegistrationUpload(form, formData);
                    if (!response.ok || !result || !result.success) {
                        const failure = new Error((result && result.message) || 'Upload failed. Please try again.');
                        failure.registrationResult = result;
                        throw failure;
                    }
                    const savedInputs = (acceptedResult && acceptedResult.accepted && acceptedResult.docType)
                        ? selected.filter(function(input) { return input.dataset.docType === acceptedResult.docType; })
                        : selected;
                    await withTimeout(Promise.all(savedInputs.map(function(input) {
                        return removeFileFromIndexedDB(itemId, input.dataset.docType);
                    })), 3000);
                    markDocumentsSaved(savedInputs);
                    applyUploadedVehicleValues(form, result.values);
                    finishUploadFiles(form, 'saved');
                    successCount++;
                } catch (exception) {
                    uploadAttempts.delete(form);
                    const wasStopped = exception.message === 'The upload was stopped.'
                        || exception.name === 'AbortError'
                        || currentUploadAbortController?.signal?.aborted;
                    finishUploadFiles(form, wasStopped ? 'cancelled' : (exception.registrationResult?.cancelled ? 'cancelled' : 'error'));
                    if (wasStopped) {
                        selected.forEach(function(input) { showZoneStatus(input, 'Upload was stopped.'); });
                    } else if (exception.registrationResult?.cancelled) {
                        const cancelledDocType = exception.registrationResult.cancelledDocType;
                        selected.forEach(function(input) {
                            if (!cancelledDocType || input.dataset.docType === cancelledDocType) {
                                showZoneStatus(input, exception.message);
                            }
                        });
                        const resMismatches = exception.registrationResult.mismatches || [];
                        const resErrors = exception.registrationResult.errors
                            ? Object.values(exception.registrationResult.errors).flat()
                            : [];
                        const docTypesToRecord = cancelledDocType
                            ? [cancelledDocType]
                            : [...selectedFileNames.keys()];
                        docTypesToRecord.forEach(function(dt) {
                            const origName = selectedFileNames.get(dt) || '';
                            const docMismatches = resMismatches.filter(function(m) {
                                return !m.document_type || m.document_type === dt;
                            });
                            if (window.GLSRegistrationValidation?.recordCancelledUpload) {
                                window.GLSRegistrationValidation.recordCancelledUpload({
                                    itemId: form.dataset.itemId,
                                    vehicleLabel: 'Vehicle: ' + (form.dataset.vehicleCs || form.dataset.itemId),
                                    docType: dt,
                                    filename: origName,
                                    mismatches: docMismatches.length ? docMismatches : resMismatches,
                                    errors: resErrors,
                                });
                            }
                        });
                        for (const input of selected) {
                            if (!cancelledDocType || input.dataset.docType === cancelledDocType) {
                                if (getSelectedFile(input)) await undoStagedFile(input);
                            }
                        }
                        updatePendingBannerAndButtons();
                    } else {
                        failedEntries.push(recordValidationFailure(form, exception.registrationResult, exception.message));
                    }
                } finally {
                    inFlightCount = Math.max(0, inFlightCount - 1);
                    completedCount++;
                    setVehicleUploadBusy(form, false);
                    updateBatchProgressMessage();
                }
            });
        } finally {
            try {
                await fetch(rfpReleaseUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken(document.forms[0] || document) }
                });
            } catch (ignore) {}
            uploadInProgress = false;
            closeUploadProgress();
            updatePendingBannerAndButtons();
        }
        if (failedEntries.length === 0) {
            if (!window.GLSLoading?.leaving && !hasPendingRegistrationFiles() && autoSavesInFlight.size === 0 && validationFailures.size === 0) {
                const snapItemId = formsToUpload[0]?.dataset?.itemId;
                if (snapItemId) {
                    reloadAtVehicle(snapItemId);
                } else {
                    window.location.reload();
                }
            }
        } else {
            if (statusText) {
                statusText.textContent = 'Upload completed: ' + successCount + ' succeeded, ' + failedEntries.length + ' failed.';
                statusText.hidden = false;
            }
            failedEntries.forEach(function(entry) {
                window.GLSRegistrationValidation.open(entry, { queueIfOpen: true });
            });
        }
    }

    let draftsRestored = false;
    let initialErrorsShown = false;
    let rfpConcurrencyCheckStarted = false;
    function initRegistrationDraftStorage() {
        setupFileInputListeners();
        updatePendingBannerAndButtons();
        if (!rfpConcurrencyCheckStarted) {
            rfpConcurrencyCheckStarted = true;
            checkRfpConcurrency();
            const rfpConcurrencyTimer = setInterval(function() {
                if (!document.hidden) checkRfpConcurrency();
            }, 12000);
            const onFocusConcurrency = function() {
                if (!document.hidden) checkRfpConcurrency();
            };
            window.addEventListener('focus', onFocusConcurrency);
            window.addEventListener('pagehide', function() {
                clearInterval(rfpConcurrencyTimer);
                window.removeEventListener('focus', onFocusConcurrency);
            }, { once: true });
        }
        const initialErrors = document.getElementById('rfp-registration-initial-errors');
        if (initialErrors && !initialErrorsShown) {
            initialErrorsShown = true;
            const initial = JSON.parse(initialErrors.textContent);
            const form = Array.from(registrationScope().querySelectorAll('form.rfp-registration-upload')).find(function(form) {
                return form.dataset.itemId === String(initial.itemId);
            });
            if (form) window.GLSRegistrationValidation.open(recordValidationFailure(form, initial, 'The documents could not be saved.'));
        }
        if (!draftsRestored) {
            draftsRestored = true;
            restoreFilesFromIndexedDB();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initRegistrationDraftStorage, { once: true });
    } else {
        initRegistrationDraftStorage();
    }
})();
</script>
@elseif($registrationSectionIndex === 0 && in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true) && $rfp->registrationDocumentFilesReadable())
<script id="rfp-registration-draft-cleanup">
(async function() {
    let db = null;
    try {
        db = await window.GLSRegistrationDrafts.openDatabase();
        const tx = db.transaction('staged_documents', 'readwrite');
        const store = tx.objectStore('staged_documents');
        const index = store.index('rfp_id');
        const cursorReq = index.openCursor(IDBKeyRange.only(String(@json((string) $rfp->id))));
        cursorReq.onsuccess = function(ev) {
            const cursor = ev.target.result;
            if (cursor) {
                cursor.delete();
                cursor.continue();
            }
        };
        await new Promise(function(resolve) {
            tx.oncomplete = tx.onerror = tx.onabort = resolve;
        });
    } catch (ignore) {} finally {
        if (db) db.close();
    }
})();
</script>
@endif

@once
<script id="rfp-registration-vehicle-navigation-script">
(function() {
    function initSectionVehicleNavigation(regRoot) {
        const toggleAllBtn = regRoot.querySelector('[data-rfp-toggle-all-identities], #rfp-toggle-all-identities-btn');
        const vehicleArticles = Array.from(regRoot.querySelectorAll('.rfp-registration-vehicle'));
        if (vehicleArticles.length === 0) return;

        function updateToggleAllButtonState(isAllMinimized) {
            if (!toggleAllBtn) return;
            toggleAllBtn.setAttribute('aria-expanded', isAllMinimized ? 'false' : 'true');
            toggleAllBtn.title = isAllMinimized ? 'Expand all vehicle information' : 'Minimize all vehicle information';
            toggleAllBtn.setAttribute('aria-label', toggleAllBtn.title);
            const iconMin = toggleAllBtn.querySelector('.rfp-icon-minimize');
            const iconExp = toggleAllBtn.querySelector('.rfp-icon-expand');
            if (iconMin && iconExp) {
                iconMin.style.display = isAllMinimized ? 'none' : 'block';
                iconExp.style.display = isAllMinimized ? 'block' : 'none';
            }
        }

        function updateVehicleButtonState(article, isMinimized) {
            const btn = article.querySelector('.rfp-vehicle-toggle-btn');
            if (!btn) return;
            btn.setAttribute('aria-expanded', isMinimized ? 'false' : 'true');
            btn.title = isMinimized ? 'Expand vehicle details' : 'Collapse vehicle details';
            btn.setAttribute('aria-label', btn.title);
            const iconCol = btn.querySelector('.rfp-icon-collapse-single');
            const iconExp = btn.querySelector('.rfp-icon-expand-single');
            if (iconCol && iconExp) {
                iconCol.style.display = isMinimized ? 'none' : 'block';
                iconExp.style.display = isMinimized ? 'block' : 'none';
            }
        }

        function checkAllState() {
            const allMinimized = vehicleArticles.every(function(a) { return a.classList.contains('is-minimized'); });
            updateToggleAllButtonState(allMinimized);
        }

        if (toggleAllBtn) {
            toggleAllBtn.addEventListener('click', function() {
                const shouldMinimize = !vehicleArticles.every(function(a) { return a.classList.contains('is-minimized'); });
                vehicleArticles.forEach(function(article) {
                    if (shouldMinimize) {
                        article.classList.add('is-minimized');
                    } else {
                        article.classList.remove('is-minimized');
                    }
                    updateVehicleButtonState(article, shouldMinimize);
                });
                updateToggleAllButtonState(shouldMinimize);
            });
        }

        vehicleArticles.forEach(function(article) {
            const btn = article.querySelector('.rfp-vehicle-toggle-btn');
            if (!btn) return;
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                const isNowMinimized = article.classList.toggle('is-minimized');
                updateVehicleButtonState(article, isNowMinimized);
                checkAllState();
                if (!isNowMinimized) {
                    window.GLSViewSnap?.snap?.(article, { block: 'nearest' });
                }
            });
        });
    }

    function initVehicleNavigation() {
        const sections = Array.from(document.querySelectorAll('section.rfp-registration'));
        if (sections.length === 0) {
            const fallback = document.getElementById('registration-documents');
            if (fallback) initSectionVehicleNavigation(fallback);
        } else {
            sections.forEach(initSectionVehicleNavigation);
        }

        if (window.location.hash && window.location.hash.startsWith('#vehicle-registration-')) {
            const hashId = window.location.hash.substring(1);
            const initialTarget = document.getElementById(hashId);
            if (initialTarget) {
                const runTargetSnap = function() {
                    if (window.GLSViewSnap?.snap) {
                        window.GLSViewSnap.snap(initialTarget, { block: 'start' });
                    } else {
                        initialTarget.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        initialTarget.classList.add('is-highlighted');
                        setTimeout(function() {
                            initialTarget.classList.remove('is-highlighted');
                        }, 2200);
                    }
                };
                if (typeof window.requestAnimationFrame === 'function') {
                    window.requestAnimationFrame(runTargetSnap);
                } else {
                    setTimeout(runTargetSnap, 0);
                }
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initVehicleNavigation);
    } else {
        initVehicleNavigation();
    }
})();
</script>
@endonce

@endif
