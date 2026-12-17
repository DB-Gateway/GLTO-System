@php
    $registrationRequest = $relatedRequests->first(fn ($linked) =>
        $linked->request_type === \App\Services\LtoRequestWorkflow::REGISTRATION
        && !in_array(strtoupper(trim((string) $linked->status)), ['CANCELLED', 'REJECTED'], true));
    $registrationItem = $registrationRequest?->items->first(fn ($item) => (int) $item->lto_record_id === (int) $rec->id);
    if (!$registrationItem && $rec->relationLoaded('paymentRequestItems')) {
        $fallbackItem = $rec->paymentRequestItems
            ->sortByDesc('id')
            ->first(fn ($item) => $item->paymentRequest
                && $item->paymentRequest->request_type === \App\Services\LtoRequestWorkflow::REGISTRATION
                && !in_array(strtoupper(trim((string) $item->paymentRequest->status)), ['CANCELLED', 'REJECTED'], true));
        if ($fallbackItem) {
            $registrationItem = $fallbackItem;
            $registrationRequest = $fallbackItem->paymentRequest;
        }
    }
    $importedRegistration = $rec->wasImportedClosed();
    $importedDocuments = $rec->importedRegistrationDocuments;
    $rfpDocuments = $registrationItem?->registrationDocuments ?? collect();
    $needsCorrection = !$importedRegistration && $registrationItem?->registration_correction_requested_at !== null;
    $showLtoRegistrationProgress = $showLtoTransmittals && ($registrationItem || $importedRegistration);
    $canManageDocuments = auth()->user()->can('manage-vehicle-records');
    $vehicleLabel = 'vehicle '.$rec->cs_no;
    $originalCrStatus = $rec->has_original_cr
        ? 'The original CR is confirmed for '.$vehicleLabel.'.'
        : 'The original CR has not been confirmed for '.$vehicleLabel.'.';
    $physicalPlateStatus = $rec->has_physical_plate
        ? 'The physical plate is confirmed for '.$vehicleLabel.'.'
        : 'The physical plate has not been confirmed for '.$vehicleLabel.'.';
    if ($showDealerReceivingProgress) {
        $originalCrStatus .= $rec->dealer_received_cr_at
            ? ' The dealer has received the original CR.'
            : ' Dealer receipt is pending.';
        $physicalPlateStatus .= $rec->dealer_received_plate_at
            ? ' The dealer has received the physical plate.'
            : ' Dealer receipt is pending.';
    }
    $canConfirmStatusDocument = $canManageDocuments && !$isForTransferRow && $rec->shouldShowPhysicalPlate($rowBadgeStatus);
    $statusDocuments = [
        'CR Original' => ['original-cr', (bool) $rec->has_original_cr, $canConfirmStatusDocument, $originalCrStatus],
        'Physical Plate' => ['physical-plate', (bool) $rec->has_physical_plate, $canConfirmStatusDocument, $physicalPlateStatus],
    ];
    $transmittedDocumentsMode = $transmittedDocumentsMode ?? false;
    $transmittalAudienceFilter = $transmittalAudienceFilter ?? '';
    $transmittedDocumentsOnly = $transmittedDocumentsOnly ?? false;
    $cncTransmittedDocumentsOnly = $cncTransmittedDocumentsOnly ?? false;
    $cncOnlyDocuments = $cncOnlyDocuments ?? false;
    $transmittalMode = $transmittalMode ?? 'units';
    $activeTransmittal = $transmittal ?? null;
    $allFileDocuments = ['official_receipt' => 'OR', 'certificate_of_registration' => 'CR Copy'];

    $transmittedFileStates = [];
    $transmittedStatusDocs = [];

    if ($transmittedDocumentsMode) {
        $isZeroBalance = (float) ($rec->outstanding_balance ?? 0) <= 0;
        $targetAudience = match (true) {
            $cncTransmittedDocumentsOnly || auth()->user()->isCNC() => 'cnc',
            auth()->user()->isDealerPortalViewer() => 'dealer',
            $transmittalMode === 'forms' && $activeTransmittal !== null => $activeTransmittal->isCncDestination() ? 'cnc' : 'dealer',
            in_array($transmittalAudienceFilter, [\App\Models\CustomerTransmittal::TYPE_FINANCING, \App\Models\CustomerTransmittal::TYPE_ORIGINAL_CR], true) => 'cnc',
            in_array($transmittalAudienceFilter, [\App\Models\CustomerTransmittal::TYPE_CASH, \App\Models\CustomerTransmittal::TYPE_OR_CR, \App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE], true) => 'dealer',
            default => 'all',
        };

        $visibleFileDocuments = [];
        $visibleStatusDocuments = [];

        if ($transmittalMode === 'forms' && $activeTransmittal?->isDocumentScoped()) {
            $formSigned = $activeTransmittal->isTransmitted();
            if ($targetAudience === 'cnc') {
                $crTransmitted = $formSigned && $activeTransmittal->includesDocument('original_cr');
                $transmittedStatusDocs['CR Original'] = [
                    'original-cr',
                    $crTransmitted,
                    $crTransmitted
                        ? 'CR Original has been transmitted to CNC with a signed transmittal form.'
                        : 'CR Original has not yet been transmitted to CNC with a signed transmittal form.',
                ];
            } else {
                if ($activeTransmittal->includesDocument('or')) {
                    $visibleFileDocuments['official_receipt'] = 'OR';
                    $transmittedFileStates['official_receipt'] = $formSigned;
                }
                if ($activeTransmittal->includesDocument('cr_copy')) {
                    $visibleFileDocuments['certificate_of_registration'] = 'CR Copy';
                    $transmittedFileStates['certificate_of_registration'] = $formSigned;
                }
                $formDestinationName = $activeTransmittal->isTransferred() ? $activeTransmittal->destinationLabel() : 'Dealer';
                $includesFormOrigCr = $activeTransmittal->includesDocumentFor('original_cr', $rec)
                    || ($activeTransmittal->isTransferred() && ! empty($activeTransmittal->vehicleSnapshot((int) $rec->id)['original_cr_for_cnc']));
                $includesFormPlate = $activeTransmittal->includesDocumentFor('physical_plate', $rec);
                if ($includesFormOrigCr) {
                    $transmittedStatusDocs['CR Original'] = [
                        'original-cr',
                        $formSigned,
                        $formSigned
                            ? 'CR Original has been transmitted to '.$formDestinationName.' with a signed transmittal form.'
                            : 'CR Original has not yet been transmitted to '.$formDestinationName.' with a signed transmittal form.',
                    ];
                }
                if ($includesFormPlate) {
                    $transmittedStatusDocs['Physical Plate'] = [
                        'physical-plate',
                        $formSigned,
                        $formSigned
                            ? 'Physical Plate has been transmitted to '.$formDestinationName.' with a signed transmittal form.'
                            : 'Physical Plate has not yet been transmitted to '.$formDestinationName.' with a signed transmittal form.',
                    ];
                }
            }
        } elseif ($targetAudience === 'cnc') {
            $crTransmitted = $rec->hasOriginalCrTransmittedToCnc();
            $transmittedStatusDocs['CR Original'] = [
                'original-cr',
                $crTransmitted,
                $crTransmitted
                    ? 'CR Original has been transmitted to CNC with a signed transmittal form.'
                    : 'CR Original has not yet been transmitted to CNC with a signed transmittal form.',
            ];
        } elseif ($targetAudience === 'dealer') {
            $orTransmitted = $rec->hasOrTransmittedToDealer();
            $crCopyTransmitted = $rec->hasCrCopyTransmittedToDealer();
            $plateTransmitted = $rec->hasPhysicalPlateTransmittedToDealer();
            $origCrToDealer = $rec->hasOriginalCrTransmittedToDealer();

            $visibleFileDocuments = $allFileDocuments;
            $transmittedFileStates['official_receipt'] = $orTransmitted;
            $transmittedFileStates['certificate_of_registration'] = $crCopyTransmitted;

            if ($isZeroBalance || $origCrToDealer) {
                $transmittedStatusDocs['CR Original'] = [
                    'original-cr',
                    $origCrToDealer,
                    $origCrToDealer
                        ? 'CR Original has been transmitted to Dealer with a signed transmittal form.'
                        : 'CR Original has not yet been transmitted to Dealer with a signed transmittal form.',
                ];
            }
            $transmittedStatusDocs['Physical Plate'] = [
                'physical-plate',
                $plateTransmitted,
                $plateTransmitted
                    ? 'Physical Plate has been transmitted to Dealer with a signed transmittal form.'
                    : 'Physical Plate has not yet been transmitted to Dealer with a signed transmittal form.',
            ];
        } else {
            // LTO "All" view: show all 4 documents colored green if transmitted via signed form, red if not yet transmitted.
            $orTransmitted = $rec->hasOrTransmittedToDealer();
            $crCopyTransmitted = $rec->hasCrCopyTransmittedToDealer();
            $origCrTransmitted = $rec->hasOriginalCrTransmittedToCnc() || $rec->hasOriginalCrTransmittedToDealer();
            $plateTransmitted = $rec->hasPhysicalPlateTransmitted();

            $visibleFileDocuments = $allFileDocuments;
            $transmittedFileStates['official_receipt'] = $orTransmitted;
            $transmittedFileStates['certificate_of_registration'] = $crCopyTransmitted;

            $transmittedStatusDocs['CR Original'] = [
                'original-cr',
                $origCrTransmitted,
                $origCrTransmitted
                    ? 'CR Original has been transmitted with a signed transmittal form.'
                    : 'CR Original has not yet been transmitted with a signed transmittal form.',
            ];
            $transmittedStatusDocs['Physical Plate'] = [
                'physical-plate',
                $plateTransmitted,
                $plateTransmitted
                    ? 'Physical Plate has been transmitted with a signed transmittal form.'
                    : 'Physical Plate has not yet been transmitted with a signed transmittal form.',
            ];
        }
    } elseif ($cncOnlyDocuments) {
        $visibleFileDocuments = [];
        $visibleStatusDocuments = ['CR Original' => $statusDocuments['CR Original']];
    } else {
        $visibleFileDocuments = $allFileDocuments;
        $visibleStatusDocuments = auth()->user()->isCNC()
            ? ['CR Original' => $statusDocuments['CR Original']]
            : $statusDocuments;
    }
@endphp
<td data-vehicle-documents data-export-ignore>
    <div class="unified-cell-content">
        <div class="unified-document-links">
            @foreach($visibleFileDocuments as $type => $label)
                @php
                    $document = $importedRegistration
                        ? ($importedDocuments->firstWhere('document_type', $type) ?? $rfpDocuments->firstWhere('document_type', $type))
                        : ($registrationItem ? $rfpDocuments->firstWhere('document_type', $type) : $importedDocuments->firstWhere('document_type', $type));
                    $isImportedDocument = $document instanceof \App\Models\ImportedRegistrationDocument;
                    $canPreviewDocument = $document !== null && ($isImportedDocument ? $importedRegistration : $registrationItem !== null);
                    $documentsConfirmed = $showLtoRegistrationProgress && ($isImportedDocument
                        ? $rec->importedRegistrationDocumentsComplete()
                        : (bool) $registrationItem?->registrationDocumentsComplete());
                    if ($transmittedDocumentsMode) {
                        $available = (bool) ($transmittedFileStates[$type] ?? false);
                        $status = $available ? 'Transmitted' : 'Not yet transmitted';
                        $canPreviewDocument = $canPreviewDocument && ($available || $showLtoTransmittals);
                    } else {
                        $available = $document !== null && !$needsCorrection;
                        $status = match (true) {
                            !$document => 'Pending',
                            $needsCorrection => 'Correction requested',
                            $documentsConfirmed => 'Confirmed',
                            default => 'Uploaded',
                        };
                    }
                    $accessibleLabel = $label.' for '.$vehicleLabel.' ('.($transmittedDocumentsMode ? ($available ? 'transmitted' : 'not yet transmitted') : ($available ? 'available' : 'unavailable')).')';
                    $receivingStatus = $showDealerReceivingProgress
                        ? ($type === 'official_receipt'
                            ? ($rec->dealer_received_or_at ? 'The dealer has received the OR.' : 'Dealer receipt is pending.')
                            : ($rec->dealer_received_cr_at ? 'The dealer has received the CR.' : 'Dealer receipt is pending.'))
                        : '';
                @endphp
                @if($canPreviewDocument)
                    @php
                        $routePrefix = $isImportedDocument ? 'lto.imported-registration' : 'rfp.registration';
                        $routeParameters = $isImportedDocument ? [$rec, $document] : [$registrationRequest, $registrationItem, $document];
                    @endphp
                    <a class="unified-document-link lto-doc-preview-trigger" data-loading-skip aria-haspopup="dialog"
                        href="{{ route($routePrefix.'.preview', $routeParameters) }}"
                        data-download-url="{{ route($routePrefix.'.download', $routeParameters) }}"
                        data-doc-title="{{ $label }}" data-doc-vehicle="CS {{ $rec->cs_no }}"
                        data-filename="{{ $document->original_name }}"
                        data-audit="{{ trim((($showLtoRegistrationProgress || $needsCorrection || $transmittedDocumentsMode) ? $status.'. ' : '').$receivingStatus) }}"
                        data-document-available="{{ $available ? 'true' : 'false' }}" aria-label="{{ $accessibleLabel }}">{{ $label }}</a>
                @else
                    <button type="button" class="unified-document-link" disabled aria-disabled="true" aria-label="{{ $accessibleLabel }}"
                        data-document-available="{{ $available ? 'true' : 'false' }}">{{ $label }}</button>
                @endif
            @endforeach
            @if($transmittedDocumentsMode)
                @foreach($transmittedStatusDocs as $label => [$key, $transmitted, $message])
                    <div>
                        <button type="button" class="unified-document-link"
                            aria-label="{{ $label }} for {{ $vehicleLabel }} ({{ $transmitted ? 'transmitted' : 'not yet transmitted' }})"
                            data-document-available="{{ $transmitted ? 'true' : 'false' }}"
                            title="{{ $message }}"
                            @if($transmitted)
                                aria-haspopup="dialog" data-document-notice="{{ $message }}"
                            @else
                                disabled aria-disabled="true"
                            @endif><span>{{ $label }}</span></button>
                    </div>
                @endforeach
            @else
                @foreach($visibleStatusDocuments as $label => [$key, $available, $editable, $message])
                    <div>
                        <button type="button" class="unified-document-link unified-document-link--checkable"
                            aria-label="{{ $label }} for {{ $vehicleLabel }} ({{ $available ? 'available' : 'unavailable' }})"
                            data-document-available="{{ $available ? 'true' : 'false' }}"
                            @if($editable)
                                role="switch" aria-checked="{{ $available ? 'true' : 'false' }}" aria-haspopup="dialog"
                                data-{{ $key }}-edit data-vehicle-cs="{{ $rec->cs_no }}" data-update-url="{{ route('lto.'.$key.'.update', $rec) }}"
                            @elseif($available)
                                aria-haspopup="dialog" data-document-notice="{{ $message }}"
                            @else
                                disabled aria-disabled="true"
                            @endif><span>{{ $label }}</span></button>
                        @if($editable)
                            <div class="unified-physical-plate-status" data-{{ $key }}-status role="status" hidden></div>
                        @endif
                    </div>
                @endforeach
            @endif
        </div>
    </div>
</td>
