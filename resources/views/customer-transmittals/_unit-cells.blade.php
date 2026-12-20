@php
    $isCncViewer = auth()->user()->isCNC();
    $isLtoViewer = auth()->user()->isLTOStaff() || auth()->user()->isLTOSupervisor() || auth()->user()->isLTOAdmin();
    $isDealerViewer = auth()->user()->isDealerPortalViewer();
    $isStatusList = $mode === 'units';
    $transmittalStatus = $transmittalStatus ?? '';
    $linkedTransmittals = ($linkedTransmittals ?? collect([$transmittal]))->filter()->unique('id')->values();
    $plateReady = $plateReady ?? false;
    $readyFollowUps = $readyFollowUps ?? [];
    $hasReadyFollowUps = !$isCncViewer && $readyFollowUps !== [];
    $isPlateTransmittalMode = !$isCncViewer && ($plateReady || $transmittal?->isPhysicalPlate());
    $isOriginalCrTransmittal = $transmittal?->isOriginalCr() && !$plateReady;
    $paymentType = $transmittal && !$transmittal->isPhysicalPlate()
        ? $transmittal->type
        : strtolower(trim((string) ($rec->transmittal_type ?? 'cash')));
    $isPartialUnit = !$isCncViewer && !$isPlateTransmittalMode && ($transmittal?->isTransmitted()
        ? !$transmittal->vehicleHasPhysicalPlate((int) $rec->id)
        : $rec->isPartiallyRegistered());
    $receiptRowStatus = (auth()->user()->isDealerPortalViewer() || $isLtoViewer) && $rec->customerTransmittal?->isTransmitted()
        ? app(\App\Services\LtoRequestWorkflow::class)->vehicleDisplayStatus($rec, auth()->user())
        : null;
    $showDealerReceivingProgress = !$isCncViewer
        && (\App\Services\LtoRequestWorkflow::isPendingTransmittalStatus($receiptRowStatus)
            || in_array(strtoupper(trim((string) $receiptRowStatus)), ['TRANSMITTED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'DONE'], true));
    $relatedRequests = $rec->relationLoaded('paymentRequests') ? $rec->paymentRequests->unique('id')->sortByDesc('id') : collect();
    $rowBadgeStatus = $receiptRowStatus ?? app(\App\Services\LtoRequestWorkflow::class)->vehicleDisplayStatus($rec, auth()->user());
    $isForTransferRow = (bool) ($rec->rfp_transfer_pending ?? false) || $rec->isAwaitingTransfer() || strtoupper(trim((string) $rowBadgeStatus)) === 'FOR TRANSFER';
    $displayCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
    $cellPaymentRequests = $isCncViewer
        ? $rec->paymentRequests->filter(fn ($linked) => $linked->request_type === \App\Services\LtoRequestWorkflow::REGISTRATION)->unique('id')->take(2)
        : ($isLtoViewer ? $rec->paymentRequests->unique('id') : $rec->paymentRequests->take(2));
@endphp
@foreach($vehicleFields as $field => $definition)
    @php
        $value = $rec->{$field} ?? null;
        if ($field === 'release_date' && $value instanceof \DateTimeInterface) {
            $value = $value->format('M d, Y');
        } elseif ($field === 'region') {
            $value = \App\Services\RfpRates::canonicalArea((string) $value) ?: $value;
        }
    @endphp
    <td data-vehicle-field="{{ $field }}">
        <div class="unified-cell-content">
            @if($field === 'customer')
                <strong>{{ filled($value) ? $value : '-' }}</strong>
            @elseif($field === 'model')
                {{ filled($value) ? $value : '-' }}
            @elseif($field === 'cs_no')
                <span class="unified-cs-no">{{ $displayCsNo }}</span>

                @if($showDealerReceivingProgress)
                    <div class="unified-cell-note" data-dealer-receiving-progress data-export-content-ignore>
                        <div></div>
                    </div>
                @endif
            @elseif($field === 'branch')
                <span>{{ filled($value) ? $value : '-' }}</span>
                @if(filled($rec->brand))
                    <div class="unified-cell-note">{{ strtoupper((string) $rec->brand) }}</div>
                @endif
            @elseif($field === 'yana_status')
                @if($isStatusList)
                    @if($isCncViewer)
                        @if($rec->hasBankTransmittalCompleted())
                            <div class="unified-cell-note">Confirmed {{ $rec->bank_transmittal_completed_at?->timezone('Asia/Manila')->format('M d, Y') }}</div>
                        @elseif($rec->original_cr_confirmed_at)
                            <div class="unified-cell-note">Original CR {{ $rec->original_cr_confirmed_at->timezone('Asia/Manila')->format('M d, Y') }}</div>
                        @else
                            <div class="unified-cell-note">Awaiting Transmittal confirmation</div>
                        @endif
                    @elseif(($rec->hasActiveDestinationTransfer() || $rec->isDestinationReturnedTransferViewer(auth()->user())) && $rec->transferredTransmittal?->isTransmitted())
                        <div class="unified-cell-note">Returned to {{ $rec->transferredTransmittal->document_plan['to_area'] ?? 'Origin' }} LTO</div>
                    @elseif(($rec->hasActiveDestinationTransfer() || $rec->isDestinationReturnedTransferViewer(auth()->user())) && $rec->transferred_transmittal_id !== null)
                        <div class="unified-cell-note">Awaiting signed return scan</div>
                    @elseif($transmittalStatus === 'transmitted' || ($transmittalStatus === '' && $rec->hasCompletedTransmittal(auth()->user())))
                        @if($transmittal?->transmitted_at)
                            <div class="unified-cell-note">{{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y') }}</div>
                        @else
                            <div class="unified-cell-note">Completed</div>
                        @endif
                    @elseif(!$rec->customer_transmittal_id)
                        <div class="unified-cell-note">Awaiting initial transmittal</div>
                    @elseif($rec->usesDocumentScopedTransmittal())
                        @if($rec->isReadyForOriginalCrTransmittal())
                            <div class="unified-cell-note">Ready for Original CR transmittal to {{ (float) ($rec->outstanding_balance ?? 0) > 0 ? 'CNC' : 'Dealer' }}</div>
                        @endif
                        @if($rec->isReadyForOrCrTransmittal())
                            <div class="unified-cell-note">Ready for OR/CR transmittal to Dealer</div>
                        @endif
                        @if($plateReady)
                            <div class="unified-cell-note">Ready for Physical Plate transmittal to Dealer</div>
                        @endif
                        @if($transmittal && !$transmittal->isTransmitted())
                            <div class="unified-cell-note">Step {{ $transmittal->stepNumber() }} awaiting signed scan</div>
                        @endif
                    @elseif($plateReady)
                        <div class="unified-cell-note">{{ \App\Models\CustomerTransmittal::headerFor(\App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE, false, $rec->customerTransmittal?->type) }}</div>
                    @elseif($rec->physicalPlateTransmittal && !$rec->physicalPlateTransmittal->isTransmitted())
                        <div class="unified-cell-note">Physical Plate · Awaiting signed scan</div>
                    @elseif($rec->customerTransmittal && !$rec->customerTransmittal->isTransmitted())
                        <div class="unified-cell-note">Awaiting signed scan</div>
                    @elseif($rec->needsPhysicalPlateTransmittal())
                        @if(!$rec->has_physical_plate)
                            <div class="unified-cell-note">Awaiting Physical Plate confirmation</div>
                        @elseif(!$rec->step1TransmittalConfirmed())
                            <div class="unified-cell-note">{{ $rec->customerTransmittal?->isFinancing() ? 'Awaiting CNC Transmittal confirmation' : 'Awaiting Dealer Step 1 receipt' }}</div>
                        @else
                            <div class="unified-cell-note">Awaiting Physical Plate transmittal</div>
                        @endif
                    @elseif(!$rec->has_physical_plate)
                        <div class="unified-cell-note">Awaiting Physical Plate confirmation</div>
                    @elseif(!$rec->has_original_cr && !$rec->wasImportedClosed())
                        <div class="unified-cell-note">Awaiting Original CR confirmation</div>
                    @elseif($rec->customerTransmittal?->isFinancing() && !$rec->hasBankTransmittalCompleted())
                        <div class="unified-cell-note">Awaiting CNC Transmittal confirmation</div>
                    @elseif($rec->customerTransmittal?->isCash() && !$rec->dealerReceiptComplete())
                        <div class="unified-cell-note">Awaiting Dealer customer receiving</div>
                    @endif
                @elseif($isCncViewer)
                    @if($transmittal && $transmittal->transmitted_at)
                        <div class="unified-cell-note">{{ $transmittal->transmitted_at->timezone('Asia/Manila')->format('M d, Y') }}</div>
                    @else
                        <div class="unified-cell-note">{{ $rec->hasBankTransmittalCompleted() ? 'Completed' : 'Awaiting Transmittal' }}</div>
                    @endif
                @elseif($transmittal && $transmittal->isTransmitted())
                    <div class="unified-cell-note">{{ $transmittal->transmitted_at?->timezone('Asia/Manila')->format('M d, Y') }}{{ $isPlateTransmittalMode ? ' · Physical Plate' : '' }}</div>
                @else
                    <div class="unified-cell-note">{{ $isPlateTransmittalMode ? 'Physical Plate · Awaiting signed scan' : 'Awaiting signed scan' }}</div>
                @endif
            @else
                {{ filled($value) ? $value : '-' }}
            @endif
        </div>
    </td>
    @if($field === 'cs_no')
        @include('lto._unified-unit-documents', [
            'relatedRequests' => $relatedRequests,
            'showLtoTransmittals' => $isLtoViewer,
            'showDealerReceivingProgress' => $isDealerViewer && $showDealerReceivingProgress,
            'isForTransferRow' => $isForTransferRow,
            'rowBadgeStatus' => $rowBadgeStatus,
            'transmittedDocumentsMode' => true,
            'transmittalAudienceFilter' => $typeFilter ?? '',
            'transmittedDocumentsOnly' => $isCncViewer || $isDealerViewer,
            'cncTransmittedDocumentsOnly' => $isCncViewer,
            'cncOnlyDocuments' => !$isCncViewer && $mode === 'forms' && !$transmittal?->isDocumentScoped() && $transmittal?->isFinancing(),
            'transmittal' => $transmittal,
            'transmittalMode' => $mode,
        ])
    @endif
@endforeach
