<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class UnifiedShowData
{
    public function __construct(
        private readonly LtoRequestWorkflow $workflow,
        private readonly RequestTimelineService $timelineService,
        private readonly TransferAssignment $assignments,
        private readonly CustomerTransmittalWorkflow $transmittalWorkflow,
    ) {}

    public function rfpSectionData(PaymentRequest $rfp, User $user, bool $includeLifecycle = true): array
    {
        $rfp->loadMissing([
            'requestedBy',
            'approvedBy',
            'closedBy',
            'finishedBy',
            'items.record' => fn ($q) => $q->whereIn('lto_records.id', $this->workflow->visibleRecords($user)->select('lto_records.id')),
            'items.record.customerTransmittal',
            'items.record.orCrTransmittal',
            'items.record.physicalPlateTransmittal',
            'items.record.originalCrTransmittal',
            'items.record.dealerReceiptDocuments',
            'items.record.importedRegistrationDocuments.uploadedBy',
            'items.registrationDocuments.uploadedBy',
            'items.registrationVerifiedBy',
            'latestTransferRequest.requestedBy',
            'latestTransferRequest.respondedBy',
            'shortPaymentDecidedBy',
            'shortPaymentRfps' => fn ($q) => $q->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))->with(['requestedBy', 'items']),
            'sourceRfp' => fn ($q) => $q->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id')),
        ]);
        $rfp = $rfp->withoutCarriedRegistrationFees();
        $acceptance = app(RegistrationDocumentAcceptance::class);
        $contextService = app(RegistrationDocumentContext::class);
        $acceptedMismatchDetailsByItem = $rfp->items->mapWithKeys(function ($item) use ($acceptance, $contextService) {
            $vehicle = $contextService->forItem($item, $item->record);

            return [$item->id => $acceptance->acceptedMismatchDetails($item->registrationDocuments->all(), $vehicle)];
        })->all();
        $acceptedMismatchFieldsByItem = collect($acceptedMismatchDetailsByItem)
            ->map(fn ($details) => array_keys($details))->all();
        if ($includeLifecycle) {
            $rfp->timeline_steps = $this->timelineService->getTimelineSteps($rfp, $user);
        }
        $totalVehicleCount = $rfp->items->count();
        $registrationCompleteCount = $rfp->items->filter(fn ($item) => $item->registrationRequirementsComplete())->count();
        $registrationProgressCount = $rfp->items->filter(fn ($item) => $item->registrationProgressComplete())->count();
        $cncSignedForms = collect();
        if ($user->isCNC()) {
            $candidateForms = $rfp->items->mapWithKeys(fn ($item) => [$item->id => $item->record?->cncSignedTransmittal()])->filter();
            if ($candidateForms->isNotEmpty()) {
                $visibleFormIds = $this->transmittalWorkflow->visibleTransmittals($user)
                    ->whereKey($candidateForms->pluck('id')->unique()->all())->pluck('customer_transmittals.id')->flip();
                $cncSignedForms = $candidateForms->filter(fn (CustomerTransmittal $form) => $visibleFormIds->has($form->id));
            }
        }
        $rfpRecordIds = $rfp->items->pluck('lto_record_id')->filter()->all();
        $shortPaymentAvailableRecordIds = $rfpRecordIds === []
            ? []
            : $this->workflow->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, $user)
                ->whereKey($rfpRecordIds)
                ->pluck('lto_records.id')->map(fn ($id) => (int) $id)->all();
        $archivedRegistrationDocuments = $user->can('administer-processing-records')
            ? DB::table('admin_timeline_undo_audits')->leftJoin('users', 'users.id', '=', 'admin_timeline_undo_audits.user_id')
                ->where('payment_request_id', $rfp->id)->where('action', 'document')
                ->select('admin_timeline_undo_audits.*', 'users.name as actor_name')->orderByDesc('admin_timeline_undo_audits.id')->get()
                ->map(function ($audit) {
                    $audit->previous_state = json_decode($audit->previous_state, true) ?: [];

                    return $audit;
                })
            : collect();

        return compact(
            'rfp',
            'totalVehicleCount',
            'registrationCompleteCount',
            'registrationProgressCount',
            'cncSignedForms',
            'shortPaymentAvailableRecordIds',
            'archivedRegistrationDocuments',
            'acceptedMismatchFieldsByItem',
            'acceptedMismatchDetailsByItem',
        );
    }

    public function transferSectionData(AreaTransferRequest $transfer, User $user): array
    {
        $transfer->loadMissing([
            'documents', 'requestedBy', 'respondedBy', 'assignedTo', 'assignedBy',
            'returnTransmittal.uploadedBy', 'returnTransmittals.uploadedBy', 'returnAcceptedBy',
            'vehicle.activeTransferRequest', 'vehicle.latestAcceptedTransferRequest',
            'vehicle.transferredTransmittal.uploadedBy', 'vehicle.transferredTransmittals.uploadedBy', 'vehicle.customerTransmittal',
            'vehicle.transferRequests.requestedBy', 'vehicle.transferRequests.respondedBy',
            'vehicle.paymentRequests', 'paymentRequest.records',
        ]);

        $record = $transfer->vehicle ?? $transfer->paymentRequest?->records->first();
        $record?->loadMissing(
            'latestAcceptedTransferRequest',
            'transferredTransmittal.uploadedBy',
            'transferredTransmittals.uploadedBy',
            'customerTransmittal',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
            'paymentRequests.transferRequests.requestedBy',
            'paymentRequests.transferRequests.respondedBy'
        );
        $isGlobalTransferUser = ($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess();
        $vehicleTransfers = collect($record?->transferRequests ?? [])
            ->concat($record?->paymentRequests?->flatMap(fn (PaymentRequest $request) => $request->transferRequests) ?? collect())
            ->push($transfer)
            ->unique('id')
            ->reject(fn (AreaTransferRequest $entry) => ! $isGlobalTransferUser
                && $entry->isCancelled()
                && ! $user->canAccessArea((string) $entry->from_area))
            ->sortBy('id')
            ->values();
        $isDestination = $user->canAccessArea((string) $transfer->to_area);
        $canAssign = $transfer->canBeAssignedBy($user);
        $assignees = $canAssign || $transfer->canBeDecidedBy($user) ? $this->assignments->assignees($user, $transfer->to_area) : collect();
        $canEditVehicle = $record !== null && ! $transfer->isReturnAccepted() && ($isDestination || $user->isLTOAdmin()) && $user->can('edit-vehicle-records')
            && $this->workflow->visibleRecords($user)->whereKey($record->id)->withoutPendingTransfer()->exists();
        $vehicleDisplayStatus = $record ? $this->workflow->vehicleDisplayStatus($record, $user) : null;
        $canSubmitRegistrationRfp = $record !== null && $isDestination && $transfer->isAccepted() && ! $transfer->isReturnAccepted()
            && $transfer->assigned_to !== null
            && (int) $transfer->assigned_to === (int) $user->id
            && (int) $record->latestAcceptedTransferRequest?->id === (int) $transfer->id
            && ! $record->isAwaitingTransfer()
            && strtoupper(trim((string) $vehicleDisplayStatus)) === 'FOR REQUEST'
            && $user->can('create-payment-requests')
            && $this->workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)->whereKey($record->id)->exists();
        $canPrepareTransferredTransmittal = $record !== null && $transfer->isAccepted()
            && (int) $record->latestAcceptedTransferRequest?->id === (int) $transfer->id
            && $this->transmittalWorkflow->canPrepareTransferred($user, $record);
        $canAcceptReturn = $transfer->canAcceptReturnBy($user);
        $allTransferredForms = $transfer->isAccepted() ? $transfer->resolvedReturnTransmittals() : collect();
        $visibleTransferredIds = $allTransferredForms->isNotEmpty()
            ? $this->transmittalWorkflow->visibleTransmittals($user)
                ->whereKey($allTransferredForms->pluck('id')->all())
                ->pluck('customer_transmittals.id')
                ->flip()
            : collect();
        $transferredForms = $allTransferredForms
            ->filter(fn (CustomerTransmittal $form) => $visibleTransferredIds->has($form->id))
            ->values();
        $undoableTransferredFormIds = $transferredForms
            ->filter(fn (CustomerTransmittal $form) => $this->canUndoTransmittalForm($form, $user))
            ->pluck('id')
            ->flip();
        $transferredForm = $transferredForms->last(fn (CustomerTransmittal $form) => $form->isTransmitted())
            ?? $transferredForms->last();
        $canViewTransferredForm = $transferredForm !== null;
        $canUndoTransferredForm = $canViewTransferredForm && $undoableTransferredFormIds->has($transferredForm->id);
        $canRestartRegistration = $transfer->canStartRegistrationBy($user);

        $batchAcceptableTransfers = collect();
        if ($transfer->canBeDecidedBy($user) && $transfer->canBeAccepted()) {
            $destArea = RfpRates::canonicalArea((string) $transfer->to_area);
            $rawSelected = request()->query('selected_transfer_ids', '');
            $selectedIds = is_array($rawSelected)
                ? $rawSelected
                : explode(',', (string) $rawSelected);
            $selectedIds = array_values(array_unique(array_filter(
                array_map('intval', $selectedIds),
                fn (int $id) => $id > 0
            )));

            $candidateQuery = $this->workflow->visibleTransfers($user, 'all')
                ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                ->with('vehicle');

            if (count($selectedIds) > 1) {
                $candidateIds = array_values(array_unique(array_merge([(int) $transfer->id], $selectedIds)));
                $candidates = $candidateQuery->whereIn('id', $candidateIds)->orderBy('id')->get();
            } elseif (filled($transfer->request_series_code)) {
                $candidates = $candidateQuery
                    ->where('request_series_code', $transfer->request_series_code)
                    ->orderBy('id')
                    ->get();
            } else {
                $candidates = collect([$transfer]);
            }

            $batchAcceptableTransfers = $candidates
                ->push($transfer)
                ->unique('id')
                ->filter(fn (AreaTransferRequest $candidate) => RfpRates::canonicalArea((string) $candidate->to_area) === $destArea
                    && $candidate->canBeDecidedBy($user)
                    && $candidate->canBeAccepted())
                ->sortBy('id')
                ->values();
        }
        $defaultAcceptMode = $batchAcceptableTransfers->count() > 1
            && strtolower(trim((string) request()->query('accept_mode', ''))) === 'batch'
            ? 'batch'
            : 'individual';

        return compact(
            'transfer', 'record', 'vehicleTransfers', 'user', 'assignees', 'isDestination',
            'canAssign', 'canEditVehicle', 'canSubmitRegistrationRfp', 'canRestartRegistration', 'vehicleDisplayStatus',
            'canPrepareTransferredTransmittal', 'canAcceptReturn', 'transferredForm', 'transferredForms', 'undoableTransferredFormIds',
            'canViewTransferredForm', 'canUndoTransferredForm',
            'batchAcceptableTransfers', 'defaultAcceptMode'
        );
    }

    public function transmittalSectionData(
        CustomerTransmittal $transmittal,
        User $user,
        bool $printMode = false,
        bool $includeLifecycle = true,
        ?Collection $linkedTransmittals = null,
    ): array {
        $transmittalRelations = [
            'preparedBy',
            'uploadedBy',
            'bankReceiptUploadedBy',
            'records.customerTransmittal',
            'records.orCrTransmittal',
            'records.physicalPlateTransmittal',
            'records.originalCrTransmittal',
            'records.dealerReceiptDocuments',
            'records.paymentRequests',
            'records.originalCrConfirmedBy',
            'records.bankTransmittalCompletedBy',
            'orCrRecords.customerTransmittal',
            'orCrRecords.orCrTransmittal',
            'orCrRecords.physicalPlateTransmittal',
            'orCrRecords.originalCrTransmittal',
            'orCrRecords.dealerReceiptDocuments',
            'plateRecords.customerTransmittal',
            'plateRecords.orCrTransmittal',
            'plateRecords.physicalPlateTransmittal',
            'plateRecords.originalCrTransmittal',
            'plateRecords.dealerReceiptDocuments',
            'originalCrRecords.customerTransmittal',
            'originalCrRecords.orCrTransmittal',
            'originalCrRecords.physicalPlateTransmittal',
            'originalCrRecords.originalCrTransmittal',
            'originalCrRecords.dealerReceiptDocuments',
            'transferredRecords.transferredTransmittal',
            'transferredRecords.latestAcceptedTransferRequest',
        ];
        $transmittal->loadMissing($transmittalRelations);

        $canManage = $this->transmittalWorkflow->canMutateForm($user, $transmittal);
        $records = $transmittal->linkedRecords();
        $documentSteps = $transmittal->isDocumentScoped()
            ? $this->documentSteps($transmittal, $user, $canManage, $linkedTransmittals)
            : [];

        $combinedTransmittals = collect([$transmittal]);
        if ($linkedTransmittals !== null) {
            $combinedTransmittals = $combinedTransmittals->merge($linkedTransmittals);
        }
        foreach ($documentSteps as $step) {
            if (($step['form'] ?? null) instanceof CustomerTransmittal) {
                $combinedTransmittals->push($step['form']);
            }
        }
        if ($linkedTransmittals === null && ! $transmittal->isDocumentScoped()) {
            $siblingIds = collect();
            if ($transmittal->isPhysicalPlate()) {
                $siblingIds = $records->pluck('customer_transmittal_id')->filter();
            } elseif ($transmittal->isPartial()) {
                $siblingIds = $records->pluck('physical_plate_transmittal_id')->filter();
            }
            $siblingIds = $siblingIds->reject(fn ($id) => (int) $id === (int) $transmittal->id)->unique()->values();
            if ($siblingIds->isNotEmpty()) {
                $combinedTransmittals = $combinedTransmittals->merge(
                    $this->transmittalWorkflow->visibleTransmittals($user)->whereKey($siblingIds->all())->get()
                );
            }
        }

        $allTransmittals = $combinedTransmittals
            ->filter(fn ($form) => $form instanceof CustomerTransmittal)
            ->unique('id')
            ->sortBy(fn (CustomerTransmittal $form) => $this->transmittalSortKey($form))
            ->values();
        if ($allTransmittals->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($allTransmittals->all()))
                ->loadMissing($transmittalRelations);
        }

        $printableForms = $allTransmittals
            ->filter(fn (CustomerTransmittal $form) => $this->transmittalWorkflow->canMutateForm($user, $form) || ($form->isTransmitted() && filled($form->path)))
            ->values();
        $baseLabels = $printableForms->mapWithKeys(fn (CustomerTransmittal $form) => [
            $form->id => $this->transmittalButtonLabel($form),
        ]);
        $labelCounts = array_count_values($baseLabels->all());

        $printableTransmittals = $printableForms->values()->map(function (CustomerTransmittal $form, int $index) use (
            $baseLabels,
            $labelCounts,
            $printMode,
            $transmittal,
            $user,
        ): array {
            $modalId = $index === 0 ? 'transmittal-document-modal' : 'transmittal-document-modal-'.$form->id;
            $baseLabel = $baseLabels[$form->id];
            $buttonLabel = ($labelCounts[$baseLabel] ?? 0) > 1
                ? "{$baseLabel} ({$form->reference()})"
                : $baseLabel;

            return [
                'form' => $form,
                'modalId' => $modalId,
                'modalTitleId' => $modalId.'-title',
                'buttonLabel' => $buttonLabel,
                'isPrintOpen' => $printMode && $form->is($transmittal),
                'canUndo' => $this->canUndoTransmittalForm($form, $user),
            ];
        })->all();

        $representedFormIds = $transmittal->isDocumentScoped()
            ? collect($documentSteps)->pluck('form')->filter()->pluck('id')->map(fn ($id) => (int) $id)->all()
            : collect([
                (int) $transmittal->id,
                $transmittal->isPhysicalPlate() ? (int) ($records->first()?->customerTransmittal?->id ?? 0) : 0,
                ...($transmittal->isPartial() ? $records->pluck('physical_plate_transmittal_id')->filter()->map(fn ($id) => (int) $id)->all() : []),
            ])->filter()->unique()->values()->all();

        $extraTransmittalCards = $allTransmittals
            ->reject(fn (CustomerTransmittal $form) => in_array((int) $form->id, $representedFormIds, true))
            ->map(fn (CustomerTransmittal $form) => $this->buildTransmittalStepCard($form, $user))
            ->values()
            ->all();

        $primaryIds = $records->pluck('customer_transmittal_id')->filter()->unique();
        $primaryForm = $canManage && $transmittal->isDocumentScoped() && ! $transmittal->isIndependentCnc() && $transmittal->stepNumber() > 1 && $primaryIds->count() === 1
            ? $this->transmittalWorkflow->visibleTransmittals($user)->whereKey($primaryIds->first())->first()
            : null;
        if ($primaryForm && $allTransmittals->contains('id', $primaryForm->id)) {
            $primaryForm = null;
        }

        return [
            'transmittal' => $transmittal,
            'allTransmittals' => $allTransmittals,
            'printableTransmittals' => $printableTransmittals,
            'extraTransmittalCards' => $extraTransmittalCards,
            'readyPlateRecordIds' => $canManage && ! $transmittal->isDocumentScoped() && $transmittal->isPartial()
                ? $this->transmittalWorkflow->eligiblePhysicalPlateUnits(LtoRecord::query(), $user)
                    ->where('lto_records.customer_transmittal_id', $transmittal->id)->pluck('lto_records.id')->all()
                : [],
            'canUpload' => $canManage && ! $transmittal->isTransmitted() && $transmittal->uploadBlocker() === null,
            'canUndo' => $canManage && $transmittal->isTransmitted() && ! $transmittal->hasBankReceipt(),
            'canViewBankReceipt' => $this->transmittalWorkflow->canAccessBankTransmittal($user, $transmittal),
            'canUploadBankReceipt' => $this->transmittalWorkflow->canUploadBankReceipt($user, $transmittal),
            'canUndoBankReceipt' => $this->transmittalWorkflow->canUndoBankReceipt($user, $transmittal),
            'canPrint' => $canManage || $printableTransmittals !== [],
            'documentSteps' => $documentSteps,
            'primaryFormUrl' => $primaryForm ? \App\Support\UnifiedShowUrl::forTransmittal($primaryForm, $records->first(), $user) : null,
            'printMode' => $printMode,
            'timelineSteps' => $includeLifecycle ? $this->timelineService->getCustomerTransmittalTimelineSteps($transmittal, $user) : [],
        ];
    }

    public function forVehicle(LtoRecord $record, User $user, Request $request): array
    {
        $requestedSection = strtolower(trim((string) $request->query('section', 'vehicle')));
        if (! in_array($requestedSection, ['vehicle', 'request', 'transfer', 'transmittal'], true)) {
            $requestedSection = 'vehicle';
        }

        // 1. Linked Transmittals visible to this user (resolve first so group transmittals can expand all linked RFPs)
        $linkedTransmittals = collect();
        $activeTransmittal = null;
        $transmittalSection = null;
        $isGroupTransmittalView = false;
        $transmittalGroupRecordIds = [];
        $transmittalGroupRecords = collect();
        if ($user->can('view-customer-transmittals')) {
            $candidateTransmittalIds = array_values(array_unique(array_filter([
                $record->customer_transmittal_id,
                $record->or_cr_transmittal_id,
                $record->original_cr_transmittal_id,
                $record->physical_plate_transmittal_id,
                $user->can('view-area-transfers') ? $record->transferred_transmittal_id : null,
                ...($user->can('view-area-transfers') ? $record->transferredTransmittals->pluck('id')->all() : []),
            ])));
            if ($candidateTransmittalIds !== []) {
                $linkedTransmittals = $this->transmittalWorkflow->visibleTransmittals($user)
                    ->whereKey($candidateTransmittalIds)
                    ->get()
                    ->sortBy(fn (CustomerTransmittal $form) => $this->transmittalSortKey($form))
                    ->values();
            }
            $requestedTransmittalId = (int) $request->query('transmittal_id', 0);
            $activeTransmittal = $requestedTransmittalId > 0
                ? $linkedTransmittals->firstWhere('id', $requestedTransmittalId)
                : null;
            $activeTransmittal ??= $linkedTransmittals->first(fn (CustomerTransmittal $form) => ! $form->isTransferred())
                ?? $linkedTransmittals->first();
            if ($activeTransmittal) {
                $transmittalSection = $this->transmittalSectionData(
                    $activeTransmittal,
                    $user,
                    includeLifecycle: false,
                    linkedTransmittals: $linkedTransmittals,
                );
                if ($requestedTransmittalId > 0 && ! $user->isDealerPortalViewer() && ! $user->isCNC()) {
                    $linkedGroupRecords = $activeTransmittal->linkedRecords();
                    if ($linkedGroupRecords->count() >= 2) {
                        $isGroupTransmittalView = true;
                        $transmittalGroupRecords = $linkedGroupRecords->values();
                        $transmittalGroupRecordIds = $transmittalGroupRecords
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->unique()
                            ->values()
                            ->all();
                    }
                }
            }
        }

        // 2. Linked Payment Requests visible to this user (Registration first, then Short Payment(s))
        $visibleRfpIds = $this->workflow->visibleRequests($user)->select('payment_requests.id');
        if ($isGroupTransmittalView && $transmittalGroupRecordIds !== []) {
            $linkedRfps = PaymentRequest::query()
                ->whereIn('payment_requests.id', $visibleRfpIds)
                ->whereHas('items', fn ($q) => $q->whereIn('lto_record_id', $transmittalGroupRecordIds))
                ->orderByDesc('payment_requests.id')
                ->get()
                ->unique('id')
                ->sortBy(function (PaymentRequest $rfp): array {
                    $isRegistration = $rfp->request_type === LtoRequestWorkflow::REGISTRATION;
                    $isInactive = in_array($rfp->status, ['Cancelled', 'Rejected'], true);

                    return [$isRegistration ? 0 : 1, $isInactive ? 1 : 0, -$rfp->id];
                })
                ->values();
        } else {
            $linkedRfps = $record->paymentRequests()
                ->whereIn('payment_requests.id', $visibleRfpIds)
                ->orderByDesc('payment_requests.id')
                ->get()
                ->unique('id')
                ->sortBy(function (PaymentRequest $rfp): array {
                    $isRegistration = $rfp->request_type === LtoRequestWorkflow::REGISTRATION;
                    $isInactive = in_array($rfp->status, ['Cancelled', 'Rejected'], true);

                    return [$isRegistration ? 0 : 1, $isInactive ? 1 : 0, -$rfp->id];
                })
                ->values();
        }

        $rfpSections = $linkedRfps
            ->map(fn (PaymentRequest $rfp) => $this->rfpSectionData($rfp, $user, includeLifecycle: false))
            ->values()
            ->all();
        $requestedRfpId = (int) $request->query('rfp_id', 0);
        $rfpSection = ($requestedRfpId > 0
            ? collect($rfpSections)->first(fn (array $section) => (int) $section['rfp']->id === $requestedRfpId)
            : null) ?? ($rfpSections[0] ?? null);

        // View-only destination RFPs (Registration & Short Payment) for origin-area LTO users on returned transfers.
        $viewOnlyReturnedRfps = collect();
        if ($user->canViewRfpFees() && $record->hasReturnedTransfer() && ! $record->isDestinationReturnedTransferViewer($user)) {
            $returnedTransfer = $record->latestAcceptedTransferRequest;
            $fromArea = $returnedTransfer ? RfpRates::canonicalArea((string) $returnedTransfer->from_area) : '';
            $toArea = $returnedTransfer ? RfpRates::canonicalArea((string) $returnedTransfer->to_area) : '';
            $isOriginViewer = $fromArea !== '' && $toArea !== '' && $fromArea !== $toArea
                && ((($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) || $user->canAccessArea($fromArea));

            if ($isOriginViewer) {
                $targetRecordIds = ($isGroupTransmittalView && $transmittalGroupRecordIds !== [])
                    ? $transmittalGroupRecordIds
                    : [$record->id];
                $alreadyLinkedIds = $linkedRfps->pluck('id')->all();

                $viewOnlyReturnedRfps = PaymentRequest::query()
                    ->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $this->workflow->areaAliases($toArea))
                    ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])
                    ->when($alreadyLinkedIds !== [], fn ($q) => $q->whereNotIn('payment_requests.id', $alreadyLinkedIds))
                    ->whereHas('items', fn ($q) => $q->whereIn('lto_record_id', $targetRecordIds))
                    ->with([
                        'requestedBy',
                        'approvedBy',
                        'items.record',
                        'shortPaymentRfps.items',
                        'sourceRfp',
                    ])
                    ->orderByDesc('payment_requests.id')
                    ->get()
                    ->unique('id')
                    ->sortBy(function (PaymentRequest $rfp): array {
                        $isRegistration = $rfp->request_type === LtoRequestWorkflow::REGISTRATION;

                        return [$isRegistration ? 0 : 1, -$rfp->id];
                    })
                    ->map(fn (PaymentRequest $rfp) => $rfp->withoutCarriedRegistrationFees())
                    ->values();
            }
        }

        // 3. Linked Area Transfers visible to this user (both vehicle-level and linked-RFP-level)
        $linkedTransfers = collect();
        $activeTransfer = null;
        $transferSection = null;
        if ($user->can('view-area-transfers')) {
            $linkedRfpIds = $linkedRfps->pluck('id')->all();
            $linkedTransfers = $this->workflow->visibleTransfers($user, 'all')
                ->where(function ($query) use ($record, $linkedRfpIds) {
                    $query->where('area_transfer_requests.lto_record_id', $record->id);
                    if ($linkedRfpIds !== []) {
                        $query->orWhereIn('area_transfer_requests.payment_request_id', $linkedRfpIds);
                    }
                })
                ->latest('area_transfer_requests.id')
                ->get()
                ->unique('id')
                ->values();
            $requestedTransferId = (int) $request->query('transfer_id', 0);
            $activeTransfer = $requestedTransferId > 0
                ? $linkedTransfers->firstWhere('id', $requestedTransferId)
                : null;
            $activeTransfer ??= $linkedTransfers->first(fn (AreaTransferRequest $t) => $t->isAwaitingApproval() || $t->isRejected())
                ?? $linkedTransfers->first();
            if ($activeTransfer) {
                $transferSection = $this->transferSectionData($activeTransfer, $user);
            }
        }

        // Resolve effective active section for navigation highlighting & auto-scroll
        $activeSection = match ($requestedSection) {
            'request' => $rfpSection !== null ? 'request' : 'vehicle',
            'transfer' => ($transferSection !== null || $user->can('view-area-transfers')) ? 'transfer' : 'vehicle',
            'transmittal' => ($transmittalSection !== null || $user->can('view-customer-transmittals')) ? 'transmittal' : 'vehicle',
            default => 'vehicle',
        };

        return [
            'activeSection' => $activeSection,
            'requestedSection' => $requestedSection,
            'linkedRfps' => $linkedRfps,
            'rfpSection' => $rfpSection,
            'rfpSections' => $rfpSections,
            'viewOnlyReturnedRfps' => $viewOnlyReturnedRfps,
            'linkedTransfers' => $linkedTransfers,
            'transferSection' => $transferSection,
            'linkedTransmittals' => $linkedTransmittals,
            'transmittalSection' => $transmittalSection,
            'isGroupTransmittalView' => $isGroupTransmittalView,
            'transmittalGroupRecordIds' => $transmittalGroupRecordIds,
            'transmittalGroupRecords' => $transmittalGroupRecords,
        ];
    }

    public function documentSteps(CustomerTransmittal $form, User $user, bool $canManage, ?Collection $linkedTransmittals = null): array
    {
        $steps = [$this->buildTransmittalStepCard($form, $user)];

        $records = $form->linkedRecords();
        $records->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'transferredTransmittals', 'latestAcceptedTransferRequest']);

        // Include all other prepared visible transmittals linked to these vehicles so Dealer, CNC & follow-up forms
        // are shown together in one unified view.
        $linkedIds = $records->pluck('customer_transmittal_id')
            ->merge($records->pluck('or_cr_transmittal_id'))
            ->merge($records->pluck('original_cr_transmittal_id'))
            ->merge($records->pluck('physical_plate_transmittal_id'))
            ->merge($form->isTransferred() ? $records->flatMap(fn (LtoRecord $r) => $r->activeTransferReturnForms()->pluck('id')) : collect())
            ->merge($linkedTransmittals ? $linkedTransmittals->pluck('id') : collect())
            ->filter(fn ($id) => $id !== null && (int) $id !== (int) $form->id)
            ->unique()
            ->values();
        if ($linkedIds->isNotEmpty()) {
            foreach ($this->transmittalWorkflow->visibleTransmittals($user)->whereKey($linkedIds->all())->with(['uploadedBy', 'bankReceiptUploadedBy'])->get() as $linked) {
                if ($linked->isDocumentScoped()) {
                    $steps[] = $this->buildTransmittalStepCard($linked, $user);
                }
            }
        }

        return collect($steps)
            ->sortBy(fn (array $step) => $step['sortKey'] ?? [2, PHP_INT_MAX, (int) ($step['form']?->id ?? PHP_INT_MAX)])
            ->values()
            ->all();
    }

    private function buildTransmittalStepCard(CustomerTransmittal $stage, User $user): array
    {
        $stages = app(DealerReceivingStage::class);
        $signed = $stage->isTransmitted();
        $destination = $stage->destinationLabel();
        $canMutateStage = $this->transmittalWorkflow->canMutateForm($user, $stage);
        $documents = $stage->isDocumentScoped() ? ($stage->document_plan['documents'] ?? []) : [];
        $stageRecords = $stage->linkedRecords();
        $stageRecords->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'dealerReceiptDocuments']);
        $canUndoStage = $canMutateStage && $signed && ! $stage->hasBankReceipt() && ! $stageRecords->contains(function (LtoRecord $record) use ($stage, $stages) {
            if ($stage->isCncDestination()) {
                return $record->hasBankTransmittalCompleted();
            }
            $stageKey = $stages->stageForForm($record, $stage);

            return $stageKey !== null && ($stages->saved($record, $stageKey) || $stages->documents($record, $stageKey)->isNotEmpty());
        });
        $status = null;
        if ($signed) {
            $status = match (true) {
                $stage->isTransferred() => 'Returned to '.($stage->document_plan['to_area'] ?? 'Origin').' LTO',
                $stageRecords->every(fn (LtoRecord $record) => $record->transmittalReceiptConfirmed($stage)) => 'Receipt Confirmed',
                default => 'Awaiting '.$destination.' Confirmation',
            };
        }

        $title = $stage->isDocumentScoped()
            ? implode(' + ', array_intersect_key(CustomerTransmittal::DOCUMENT_LABELS, array_flip($documents)))
            : $stage->header();

        return [
            'cardKey' => strtolower($destination).'-form-'.$stage->id,
            'sortKey' => $this->transmittalSortKey($stage),
            'sortOrder' => $this->transmittalSortKey($stage)[0],
            'number' => $stage->stepNumber(),
            'independent' => $stage->isIndependentCnc(),
            'title' => $title !== '' ? $title : $stage->header(),
            'destination' => $destination,
            'destinationLabel' => $stage->isTransferred() ? ($stage->document_plan['to_area'] ?? $destination).' LTO' : $destination,
            'form' => $stage,
            'canUpload' => $canMutateStage && ! $signed && $stage->uploadBlocker() === null,
            'canUndo' => $canUndoStage,
            'canViewBankReceipt' => $this->transmittalWorkflow->canAccessBankTransmittal($user, $stage),
            'canUploadBankReceipt' => $this->transmittalWorkflow->canUploadBankReceipt($user, $stage),
            'canUndoBankReceipt' => $this->transmittalWorkflow->canUndoBankReceipt($user, $stage),
            'locked' => false,
            'lockReason' => ! $signed ? $stage->uploadBlocker() : null,
            'status' => $status,
        ];
    }

    private function canUndoTransmittalForm(CustomerTransmittal $form, User $user): bool
    {
        if (! $this->transmittalWorkflow->canMutateForm($user, $form) || ! $form->isTransmitted() || $form->hasBankReceipt()) {
            return false;
        }
        if ($form->isTransferred()) {
            $returnAccepted = AreaTransferRequest::query()
                ->whereNotNull('return_accepted_at')
                ->where('return_accepted_at', '>=', $form->transmitted_at)
                ->where(fn ($tr) => $tr
                    ->where('return_transmittal_id', $form->id)
                    ->orWhereHas('returnTransmittals', fn ($rt) => $rt->whereKey($form->id)))
                ->exists();
            if ($returnAccepted) {
                return false;
            }
            $records = $form->linkedRecords();
            $records->loadMissing(['transferredTransmittals', 'latestAcceptedTransferRequest']);

            return ! $records->contains(fn (LtoRecord $record) => $record->activeTransferReturnForms()
                ->contains(fn (CustomerTransmittal $other) => (int) $other->id !== (int) $form->id && $other->stepNumber() > $form->stepNumber()));
        }
        $stages = app(DealerReceivingStage::class);
        $records = $form->linkedRecords();
        $records->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'dealerReceiptDocuments']);

        if ($form->isDocumentScoped()) {
            return ! $records->contains(function (LtoRecord $record) use ($form, $stages) {
                if ($form->isCncDestination()) {
                    return $record->hasBankTransmittalCompleted();
                }
                $stageKey = $stages->stageForForm($record, $form);

                return $stageKey !== null && ($stages->saved($record, $stageKey) || $stages->documents($record, $stageKey)->isNotEmpty());
            });
        }

        if ($form->isPartial() && $records->contains(fn (LtoRecord $record) => $record->physical_plate_transmittal_id !== null)) {
            return false;
        }

        return true;
    }

    private function transmittalSortKey(CustomerTransmittal $form): array
    {
        $isTransmitted = $form->isTransmitted();
        $timestamp = $isTransmitted
            ? ($form->transmitted_at?->getTimestamp() ?? $form->created_at?->getTimestamp() ?? PHP_INT_MAX)
            : ($form->created_at?->getTimestamp() ?? PHP_INT_MAX);

        return [
            $isTransmitted ? 0 : 1,
            $timestamp,
            (int) $form->id,
        ];
    }

    private function transmittalButtonLabel(CustomerTransmittal $form): string
    {
        if ($form->isTransferred()) {
            $toArea = trim((string) ($form->document_plan['to_area'] ?? ''));

            return $toArea !== '' ? "Transmittal to {$toArea} LTO" : 'Transmittal to Origin LTO';
        }

        return $form->header();
    }
}
