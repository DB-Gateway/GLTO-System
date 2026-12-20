@if(auth()->user()?->isDealerPortalViewer())
    @php
        $receiptVehicle = $confirmation['record'];
        $receiptSaved = $dealerReceiptSaved ?? $receiptVehicle->dealerReceiptSaved();
        $hasRequiredDocs = $hasRequiredDocs ?? $receiptVehicle->hasRequiredReceiptDocuments();
        $canReceivePlate = $receiptVehicle->usesDocumentScopedTransmittal()
            ? (bool) ($receivingStages->stageItems($receiptVehicle, $receiptStage)['received_plate'] ?? false)
            : ((bool) ($confirmation['can_receive_plate'] ?? $receiptVehicle->canDealerReceivePhysicalPlate())
                && !in_array($transmittalStage ?? '', ['or_cr', 'original_cr'], true));
        $plateFollowUpUnlocked = $plateFollowUpUnlocked ?? ($receiptVehicle->canConfirmFollowUpPhysicalPlateReceipt() && $confirmation['can_confirm'] && $hasRequiredDocs);
        $receiptDisabled = ($dealerReceiptLocked ?? false) || ($dealerStep1Locked ?? false) || !$confirmation['can_confirm'] || ($receiptSaved && !$plateFollowUpUnlocked);
        $isFinancingReceipt = $isFinancingReceipt
            ?? (strtolower(trim((string) ($receiptVehicle->transmittal_type ?? ''))) === 'financing'
                || strtolower(trim((string) ($receiptVehicle->customerTransmittal?->type ?? ''))) === 'financing');
        $transmittedItems = $receiptVehicle->usesDocumentScopedTransmittal()
            ? $receivingStages->stageItems($receiptVehicle, $receiptStage)
            : null;
        $plannedSteps = $transmittedItems !== null
            ? (($dealerTransmittalSteps ?? collect())->isNotEmpty()
                ? $dealerTransmittalSteps
                : $receivingStages->plannedSteps($receiptVehicle))
            : collect();
        $stepByDocument = [];
        foreach ($plannedSteps as $plannedStep) {
            foreach ($plannedStep['documents'] ?? [] as $docKey) {
                $stepByDocument[$docKey] = $plannedStep;
            }
        }
        $fieldDocuments = [
            'received_or' => 'or',
            'received_cr_photocopy' => 'cr_copy',
            'received_cr' => 'original_cr',
            'received_plate' => 'physical_plate',
        ];
        $currentStepNumber = (int) ($selectedDealerStep['number'] ?? ($receiptForm?->stepNumber() ?? 1));
        $currentStepDestination = $selectedDealerStep['destination'] ?? ($receiptForm?->isCncDestination() ? 'CNC' : 'Dealer');
        $isCncStage = $transmittedItems !== null && $currentStepDestination === 'CNC';
        $receivingFormId = $receivingFormId ?? ('dealer-receiving-form-'.$receiptVehicle->id);
        $checkboxIdSuffix = $checkboxIdSuffix ?? '';
    @endphp
    <div class="dealer-receipt-checklist" id="dealer-receipt-confirmation">
        @if((float) ($receiptVehicle->outstanding_balance ?? 0) > 0 && ! $receiptVehicle->dealerReceiptRequiresCr())
            <p class="dealer-receipt-balance-note" role="status">
                @if($receiptVehicle->dealerReceiptComplete())
                    CR may remain pending while an outstanding balance remains.
                @else
                    An outstanding balance remains. OR and Physical Plate are required for completion; CR may remain pending until the balance is settled.
                @endif
            </p>
        @endif

        @if($errors->dealerReceiptConfirmation->any())
            <div class="dealer-receipt-document-errors" role="alert">
                @foreach($errors->dealerReceiptConfirmation->all() as $message)<p>{{ $message }}</p>@endforeach
            </div>
        @endif

        {{-- Gating Alert Banner for Step 1 --}}
        <div class="dealer-checklist-lock-alert {{ !$confirmation['can_confirm'] ? 'is-locked' : 'is-unlocked' }}" data-checklist-lock-banner @if($confirmation['can_confirm'] && (!$receiptSaved || $plateFollowUpUnlocked)) style="display:none;" @endif>
            @if(auth()->user()->isCentralAdmin())
                <div class="dealer-lock-message">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    <div>
                        <strong>View-only dealer receipt status</strong>
                        <p data-checklist-lock-text>Only the assigned dealer can upload receipt documents or update received items.</p>
                    </div>
                </div>
            @elseif(!$confirmation['can_confirm'])
                <div class="dealer-lock-message">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    <div>
                        <strong>Physical Checklist Locked (Registration Incomplete)</strong>
                        <p data-checklist-lock-text>Complete the LTO registration before confirming receipt.</p>
                    </div>
                </div>
            @endif
        </div>

        @if(auth()->user()->isCentralAdmin())
            <div class="dealer-receipt-checklist-items" aria-label="Dealer receipt status">
                @foreach(['OR' => 'dealer_received_or_at', 'CR' => 'dealer_received_cr_at', 'Physical Plate' => 'dealer_received_plate_at'] as $label => $column)
                    @php
                        $adminItemChecked = $receiptVehicle->{$column} !== null;
                        $adminPlateLocked = $column === 'dealer_received_plate_at' && !$adminItemChecked && !$canReceivePlate;
                    @endphp
                    <div class="dealer-receipt-check {{ $adminItemChecked ? 'is-checked' : '' }} {{ $adminPlateLocked ? 'is-plate-locked' : '' }}">
                        <span class="dealer-receipt-check-label">{{ $label }}</span>
                        <span class="dealer-receipt-check-state">{{ $adminItemChecked ? 'Received' : ($adminPlateLocked && $receiptVehicle->has_physical_plate ? 'Awaiting Plate Transmittal' : 'Pending') }}</span>
                    </div>
                @endforeach
            </div>
            @if($receiptVehicle->dealer_receipt_saved_at)
                <p class="dealer-receipt-document-saved">{{ $receiptVehicle->dealer_receipt_saved_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
            @else
                <p class="dealer-receipt-document-empty">Not yet saved.</p>
            @endif
        @else
            @php
                $receiptStageChecks = $transmittedItems !== null
                    ? ($receiptDisabled && !$receiptSaved
                        ? array_fill_keys(['received_or', 'received_cr_photocopy', 'received_cr', 'received_plate'], false)
                        : $receivingStages->checklist($receiptVehicle, $receiptStage, $receiptStageState))
                    : ($receiptDisabled && !$receiptSaved
                        ? $receiptStageState
                        : $receivingStages->checklist($receiptVehicle, $receiptStage, $receiptStageState));
            @endphp
            <form id="{{ $receivingFormId }}" method="POST" action="{{ route('lto.receipt-confirmation.update', $receiptVehicle) }}" class="dealer-receipt-confirmation" data-dealer-receipt-form data-cs-no="{{ $receiptVehicle->cs_no }}" data-stage="{{ $receiptStage }}"
                @if(auth()->user()->isDealers()) data-confirm="{{ $stageChecklistReadOnly ? 'Confirm receipt of the items on this signed transmittal?' : ($plateFollowUpUnlocked ? 'Save Physical Plate as received? Previously saved OR/CR receiving timestamps will be preserved.' : 'Save only the checked items as received? Unchecked items will remain pending. Use Undo to edit this confirmation after saving.') }}" data-confirm-title="{{ $plateFollowUpUnlocked ? 'Save physical plate receipt?' : 'Save received items?' }}" data-confirm-accept="{{ $plateFollowUpUnlocked ? 'Save physical plate receipt' : 'Save received items' }}" data-confirm-cancel="Keep editing" data-confirm-tone="warning" @endif>
                @csrf
                @method('PATCH')
                <input type="hidden" name="dealer_received_by" value="{{ $receivedBy ?? $receiptVehicle->dealerReceivedBy() }}" data-form-received-by>
                @if($stageChecklistReadOnly || in_array($transmittalStage ?? '', ['or_cr', 'plate', 'original_cr'], true))
                    <input type="hidden" name="transmittal_stage" value="{{ $receiptStage }}">
                @endif
                @if(!empty($navFrom))
                    <input type="hidden" name="from" value="{{ $navFrom }}">
                @endif
                @if(request()->boolean('modal'))
                    <input type="hidden" name="modal" value="1">
                @endif
                <fieldset class="dealer-receipt-checklist-fieldset" @disabled($receiptDisabled) data-checklist-fieldset>
                    <legend class="dealer-receipt-sr-only">Step 1: Confirm received items for CS #{{ $receiptVehicle->cs_no }}</legend>
                    <div class="dealer-receipt-checklist-items">
                        @foreach(['received_or' => 'Official Receipt', 'received_cr_photocopy' => 'CR Photocopy', 'received_cr' => 'CR Original Copy', 'received_plate' => 'Physical Plate'] as $field => $label)
                            @php
                                $isStageItem = $transmittedItems !== null && (bool) ($transmittedItems[$field] ?? false);
                                $isCurrentChecked = (bool) ($receiptStageChecks[$field] ?? false);
                                $ownerStep = $transmittedItems !== null ? ($stepByDocument[$fieldDocuments[$field]] ?? null) : null;
                                $ownerConfirmed = (bool) ($ownerStep['confirmed'] ?? false);
                                $ownerTransmitted = (bool) (($ownerStep['form'] ?? null)?->isTransmitted() ?? false);
                                $isPriorDealerReceived = !$isCncStage
                                    && $transmittedItems !== null
                                    && !$isCurrentChecked
                                    && $ownerStep !== null
                                    && ($ownerStep['destination'] ?? null) !== 'CNC'
                                    && (int) ($ownerStep['number'] ?? 0) < $currentStepNumber
                                    && $ownerConfirmed;
                                $isDisplayChecked = $isCncStage
                                    ? ($field === 'received_cr')
                                    : ($isCurrentChecked || $isPriorDealerReceived);
                                $isPlateField = $field === 'received_plate';
                                $isPlateLocked = $isPlateField && !$canReceivePlate && !($transmittedItems !== null && ($ownerConfirmed || $ownerTransmitted));
                                $isPreserved = (!$stageChecklistReadOnly && $plateFollowUpUnlocked && !$isPlateField && $isCurrentChecked) || $isPriorDealerReceived;
                                $inputDisabled = $stageChecklistReadOnly || $isPlateLocked || $isPreserved;
                                $isCncPending = ($ownerStep['destination'] ?? null) === 'CNC' || ($ownerStep === null && $isFinancingReceipt);
                                $pendingStateLabel = $isCncPending ? 'Pending' : 'For receive by customer';
                                if ($isCncStage) {
                                    $stateLabel = $isDisplayChecked
                                        ? ($ownerConfirmed ? 'Confirmed (CNC)' : 'Pending')
                                        : 'Not included (CNC)';
                                    $labelTitle = $stateLabel;
                                } elseif ($isCurrentChecked) {
                                    $stateLabel = $stageChecklistReadOnly && !$receiptSaved ? 'Transmitted' : 'Received';
                                    $labelTitle = $stateLabel;
                                } elseif ($isPriorDealerReceived) {
                                    $stateLabel = 'Received (Step '.$ownerStep['number'].')';
                                    $labelTitle = 'Already received in Step '.$ownerStep['number'];
                                } elseif ($transmittedItems !== null && $ownerStep !== null) {
                                    if ($ownerConfirmed) {
                                        $stateLabel = $ownerStep['destination'] === 'CNC'
                                            ? 'Confirmed (Step '.$ownerStep['number'].' · CNC)'
                                            : 'Received (Step '.$ownerStep['number'].')';
                                        $labelTitle = $ownerStep['destination'] === 'CNC'
                                            ? 'Confirmed by CNC in Step '.$ownerStep['number']
                                            : 'Already received in Step '.$ownerStep['number'];
                                    } elseif ($ownerStep['destination'] === 'CNC') {
                                        $stateLabel = $pendingStateLabel;
                                        $labelTitle = $pendingStateLabel.' (Step '.$ownerStep['number'].')';
                                    } elseif ($ownerTransmitted) {
                                        $stateLabel = 'Transmitted (Step '.$ownerStep['number'].')';
                                        $labelTitle = 'Transmitted in Step '.$ownerStep['number'];
                                    } elseif ($isPlateLocked && $receiptVehicle->has_physical_plate) {
                                        $stateLabel = 'Awaiting Plate Transmittal';
                                        $labelTitle = 'Physical Plate is confirmed, but TRANSMITTAL - Physical Plate must have its signed scan uploaded before marking it as received.';
                                    } else {
                                        $stateLabel = $pendingStateLabel;
                                        $labelTitle = $isPlateLocked
                                            ? 'Physical Plate cannot be received while this vehicle is Partially Registered. Confirm Physical Plate and complete TRANSMITTAL - Physical Plate first.'
                                            : $pendingStateLabel;
                                    }
                                } else {
                                    $stateLabel = $isPlateLocked && $receiptVehicle->has_physical_plate
                                        ? 'Awaiting Plate Transmittal'
                                        : $pendingStateLabel;
                                    $labelTitle = $isPlateLocked
                                        ? ($receiptVehicle->has_physical_plate
                                            ? 'Physical Plate is confirmed, but TRANSMITTAL - Physical Plate must have its signed scan uploaded before marking it as received.'
                                            : 'Physical Plate cannot be received while this vehicle is Partially Registered. Confirm Physical Plate and complete TRANSMITTAL - Physical Plate first.')
                                        : $pendingStateLabel;
                                }
                            @endphp
                            <input type="hidden" name="{{ $field }}" value="{{ ($stageChecklistReadOnly || $isPreserved) && $isCurrentChecked ? '1' : '0' }}">
                            <label class="dealer-receipt-check {{ $isDisplayChecked ? 'is-checked' : '' }} {{ $isPlateLocked ? 'is-plate-locked' : '' }} {{ $isPreserved ? 'is-preserved' : '' }}" title="{{ $labelTitle }}" data-checklist-label @if($isPlateLocked) data-plate-locked="true" @endif @if($isPreserved) data-preserved-item="true" @endif>
                                <input type="checkbox" name="{{ $field }}" value="1" @checked($isDisplayChecked) @disabled($inputDisabled) aria-label="{{ $label }} received for CS {{ $receiptVehicle->cs_no }}" data-checklist-input @if($isStageItem) data-stage-item="true" @endif @if($isPriorDealerReceived) data-prior-received="true" @endif @if($isPlateLocked) data-plate-locked="true" @endif @if($isPreserved) data-preserved-input="true" @endif>
                                <span class="dealer-receipt-check-label">{{ $label }}</span>
                                <span class="dealer-receipt-check-state" data-state-badge>{{ $stateLabel }}</span>
                            </label>
                        @endforeach
                    </div>
                    @unless($stageChecklistReadOnly)
                        <label class="dealer-receipt-remarks" for="dealer-receipt-remarks-{{ $receiptVehicle->id }}{{ $checkboxIdSuffix }}">
                            <span>Remarks</span>
                            <textarea class="form-control" id="dealer-receipt-remarks-{{ $receiptVehicle->id }}{{ $checkboxIdSuffix }}" name="receipt_remarks"
                                rows="1">{{ !$receiptDisabled ? old('receipt_remarks', $receiptStageState['remarks'] ?? '') : ($receiptStageState['remarks'] ?? '') }}</textarea>
                        </label>
                    @endunless
                </fieldset>
            </form>
        @endif
    </div>
@endif
