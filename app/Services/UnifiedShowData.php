<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Http\Request;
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
        $shortPaymentAvailableRecordIds = LtoRecord::query()->withoutPendingTransfer()
            ->whereKey($rfp->items->pluck('lto_record_id')->filter()->all())
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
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
            'vehicle.activeTransferRequest', 'vehicle.latestAcceptedTransferRequest',
            'vehicle.transferRequests.requestedBy', 'vehicle.transferRequests.respondedBy',
            'vehicle.paymentRequests', 'paymentRequest.records',
        ]);

        $record = $transfer->vehicle ?? $transfer->paymentRequest?->records->first();
        $record?->loadMissing(
            'latestAcceptedTransferRequest',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
            'paymentRequests.transferRequests.requestedBy',
            'paymentRequests.transferRequests.respondedBy'
        );
        $isGlobalTransferUser = $user->isITAdmin() || $user->isLTOAdmin();
        $userArea = $user->assignedArea();
        $vehicleTransfers = collect($record?->transferRequests ?? [])
            ->concat($record?->paymentRequests?->flatMap(fn (PaymentRequest $request) => $request->transferRequests) ?? collect())
            ->push($transfer)
            ->unique('id')
            ->reject(fn (AreaTransferRequest $entry) => ! $isGlobalTransferUser
                && $entry->isCancelled()
                && ($userArea === null || RfpRates::canonicalArea((string) $entry->from_area) !== $userArea))
            ->sortBy('id')
            ->values();
        $isDestination = $user->assignedArea() !== null
            && $user->assignedArea() === RfpRates::canonicalArea((string) $transfer->to_area);
        $canAssign = $transfer->canBeAssignedBy($user);
        $assignees = $canAssign || $transfer->canBeDecidedBy($user) ? $this->assignments->assignees($user) : collect();
        $canEditVehicle = $record !== null && $isDestination && $user->can('manage-vehicle-records')
            && $this->workflow->visibleRecords($user)->whereKey($record->id)->withoutPendingTransfer()->exists();
        $vehicleDisplayStatus = $record ? $this->workflow->vehicleDisplayStatus($record, $user) : null;
        $canSubmitRegistrationRfp = $record !== null && $isDestination && $transfer->isAccepted()
            && $transfer->assigned_to !== null
            && (int) $transfer->assigned_to === (int) $user->id
            && (int) $record->latestAcceptedTransferRequest?->id === (int) $transfer->id
            && ! $record->isAwaitingTransfer()
            && strtoupper(trim((string) $vehicleDisplayStatus)) === 'FOR REQUEST'
            && $user->can('create-payment-requests')
            && $this->workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)->whereKey($record->id)->exists();
        $canResubmit = $transfer->canBeResubmittedBy($user);
        $canCancelRejected = $transfer->isRejected() && $transfer->canBeCancelledBy($user);
        $canResolve = $canResubmit || $canCancelRejected;

        return compact(
            'transfer', 'record', 'vehicleTransfers', 'user', 'assignees', 'isDestination',
            'canAssign', 'canEditVehicle', 'canSubmitRegistrationRfp', 'vehicleDisplayStatus', 'canResubmit', 'canCancelRejected', 'canResolve'
        );
    }

    public function transmittalSectionData(CustomerTransmittal $transmittal, User $user, bool $printMode = false, bool $includeLifecycle = true): array
    {
        $transmittal->loadMissing([
            'preparedBy',
            'uploadedBy',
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
        ]);

        $canManage = $this->transmittalWorkflow->canManage($user);
        $records = $transmittal->linkedRecords();
        $primaryIds = $records->pluck('customer_transmittal_id')->filter()->unique();
        $primaryForm = $canManage && $transmittal->isDocumentScoped() && ! $transmittal->isIndependentCnc() && $transmittal->stepNumber() > 1 && $primaryIds->count() === 1
            ? $this->transmittalWorkflow->visibleTransmittals($user)->whereKey($primaryIds->first())->first()
            : null;

        return [
            'transmittal' => $transmittal,
            'readyPlateRecordIds' => $canManage && ! $transmittal->isDocumentScoped() && $transmittal->isPartial()
                ? $this->transmittalWorkflow->eligiblePhysicalPlateUnits(LtoRecord::query(), $user)
                    ->where('lto_records.customer_transmittal_id', $transmittal->id)->pluck('lto_records.id')->all()
                : [],
            'canUpload' => $canManage && ! $transmittal->isTransmitted() && $transmittal->uploadBlocker() === null,
            'canUndo' => $canManage && $transmittal->isTransmitted(),
            'canPrint' => $canManage,
            'documentSteps' => $transmittal->isDocumentScoped() ? $this->documentSteps($transmittal, $user, $canManage) : [],
            'primaryFormUrl' => $primaryForm ? route('customer-transmittals.show', $primaryForm) : null,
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

        // 1. Linked Payment Requests visible to this user
        $visibleRfpIds = $this->workflow->visibleRequests($user)->select('payment_requests.id');
        $linkedRfps = $record->paymentRequests()
            ->whereIn('payment_requests.id', $visibleRfpIds)
            ->orderByDesc('payment_requests.id')
            ->get()
            ->unique('id')
            ->values();

        $requestedRfpId = (int) $request->query('rfp_id', 0);
        $activeRfp = $requestedRfpId > 0
            ? $linkedRfps->firstWhere('id', $requestedRfpId)
            : null;
        $activeRfp ??= $linkedRfps->first(fn (PaymentRequest $rfp) => $rfp->request_type === LtoRequestWorkflow::REGISTRATION && ! in_array($rfp->status, ['Cancelled', 'Rejected'], true))
            ?? $linkedRfps->firstWhere('request_type', LtoRequestWorkflow::REGISTRATION)
            ?? $linkedRfps->first();
        $rfpSection = $activeRfp ? $this->rfpSectionData($activeRfp, $user, includeLifecycle: false) : null;

        // 2. Linked Area Transfers visible to this user (both vehicle-level and linked-RFP-level)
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

        // 3. Linked Transmittals visible to this user
        $linkedTransmittals = collect();
        $activeTransmittal = null;
        $transmittalSection = null;
        if ($user->can('view-customer-transmittals')) {
            $candidateTransmittalIds = array_values(array_unique(array_filter([
                $record->customer_transmittal_id,
                $record->or_cr_transmittal_id,
                $record->original_cr_transmittal_id,
                $record->physical_plate_transmittal_id,
            ])));
            if ($candidateTransmittalIds !== []) {
                $linkedTransmittals = $this->transmittalWorkflow->visibleTransmittals($user)
                    ->whereKey($candidateTransmittalIds)
                    ->orderByDesc('customer_transmittals.id')
                    ->get();
            }
            $requestedTransmittalId = (int) $request->query('transmittal_id', 0);
            $activeTransmittal = $requestedTransmittalId > 0
                ? $linkedTransmittals->firstWhere('id', $requestedTransmittalId)
                : null;
            $activeTransmittal ??= $linkedTransmittals->first();
            if ($activeTransmittal) {
                $transmittalSection = $this->transmittalSectionData($activeTransmittal, $user, includeLifecycle: false);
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
            'linkedTransfers' => $linkedTransfers,
            'transferSection' => $transferSection,
            'linkedTransmittals' => $linkedTransmittals,
            'transmittalSection' => $transmittalSection,
        ];
    }

    public function documentSteps(CustomerTransmittal $form, User $user, bool $canManage): array
    {
        $stages = app(DealerReceivingStage::class);
        $sortOrderFor = static function (string $destination, array $documents): int {
            if ($destination === 'CNC') {
                return 2;
            }
            if (in_array('or', $documents, true) || in_array('cr_copy', $documents, true)) {
                return 1;
            }
            if (in_array('physical_plate', $documents, true)) {
                return 3;
            }

            return 4;
        };

        $stepFor = function (CustomerTransmittal $stage) use ($canManage, $stages, $sortOrderFor) {
            $signed = $stage->isTransmitted();
            $destination = $stage->isCncDestination() ? 'CNC' : 'Dealer';
            $documents = $stage->document_plan['documents'] ?? [];
            $stageRecords = $stage->linkedRecords();
            $stageRecords->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'dealerReceiptDocuments']);
            $canUndoStage = $canManage && $signed && ! $stageRecords->contains(function (LtoRecord $record) use ($stage, $stages) {
                if ($stage->isCncDestination()) {
                    return $record->hasBankTransmittalCompleted();
                }
                $stageKey = $stages->stageForForm($record, $stage);

                return $stageKey !== null && ($stages->saved($record, $stageKey) || $stages->documents($record, $stageKey)->isNotEmpty());
            });

            return [
                'cardKey' => strtolower($destination).'-form-'.$stage->id,
                'sortOrder' => $sortOrderFor($destination, $documents),
                'number' => $stage->stepNumber(),
                'independent' => $stage->isIndependentCnc(),
                'title' => implode(' + ', array_intersect_key(CustomerTransmittal::DOCUMENT_LABELS, array_flip($documents))),
                'destination' => $destination,
                'form' => $stage,
                'canUpload' => $canManage && ! $signed,
                'canUndo' => $canUndoStage,
                'locked' => false,
                'lockReason' => null,
                'status' => $signed ? ($stageRecords->every(fn (LtoRecord $record) => $record->transmittalReceiptConfirmed($stage))
                    ? 'Receipt Confirmed' : 'Awaiting '.$destination.' Confirmation') : null,
            ];
        };

        $steps = [$stepFor($form)];
        if (! $canManage) {
            return $steps;
        }

        $records = $form->linkedRecords();
        $records->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);

        // Include all other prepared transmittals linked to these vehicles so Dealer & CNC can be uploaded side-by-side.
        $linkedIds = $records->pluck('customer_transmittal_id')
            ->merge($records->pluck('or_cr_transmittal_id'))
            ->merge($records->pluck('original_cr_transmittal_id'))
            ->merge($records->pluck('physical_plate_transmittal_id'))
            ->filter(fn ($id) => $id !== null && (int) $id !== (int) $form->id)
            ->unique()
            ->values();
        if ($linkedIds->isNotEmpty()) {
            foreach ($this->transmittalWorkflow->visibleTransmittals($user)->whereKey($linkedIds->all())->with('uploadedBy')->get() as $linked) {
                if ($linked->isDocumentScoped()) {
                    $steps[] = $stepFor($linked);
                }
            }
        }

        // If viewing a CNC transmittal prepared before Dealer's transmittal exists, offer Dealer preparation directly.
        $unpreparedDealerRecords = $records->filter(fn (LtoRecord $record) => $record->customer_transmittal_id === null && $record->isReadyForTransmittal());
        if ($unpreparedDealerRecords->isNotEmpty()) {
            $allHavePlate = $unpreparedDealerRecords->every(fn (LtoRecord $record) => (bool) $record->has_physical_plate);
            $dealerDocs = $allHavePlate ? ['or', 'cr_copy', 'physical_plate'] : ['or', 'cr_copy'];
            $dealerTitle = implode(' + ', array_intersect_key(CustomerTransmittal::DOCUMENT_LABELS, array_flip($dealerDocs)));
            $steps[] = [
                'cardKey' => 'dealer-pending-initial',
                'sortOrder' => 1,
                'number' => 1,
                'independent' => false,
                'title' => $dealerTitle,
                'destination' => 'Dealer',
                'form' => null,
                'prepareUrl' => route('customer-transmittals.create', [
                    'record_ids' => $unpreparedDealerRecords->pluck('id')->values()->all(),
                    'type' => CustomerTransmittal::TYPE_CASH,
                ]),
                'prepareLabel' => "Prepare {$dealerTitle} Form",
                'locked' => false,
                'lockReason' => null,
                'message' => null,
            ];
        }

        // Only display pending document transmittals that are actually confirmed & ready (never show missing documents as locked cards).
        $followUps = $records->flatMap(fn (LtoRecord $record) => collect($record->pendingDocumentFollowUps())
            ->map(fn (array $plan, string $type) => $plan + ['type' => $type, 'record' => $record])->values());
        foreach ($followUps->groupBy(fn (array $entry) => ($entry['destination'] ?? 'dealer').':'.$entry['type'].':'.implode(',', $entry['documents'])) as $batchKey => $batch) {
            $plan = $batch->first();
            $type = $plan['type'];
            $destination = ($plan['destination'] ?? null) === 'cnc' ? 'CNC' : 'Dealer';
            $isIndependent = ! empty($plan['independent']) || $destination === 'CNC';
            $readyIds = $batch->pluck('record')->filter(fn (LtoRecord $record) => match ($type) {
                CustomerTransmittal::TYPE_OR_CR => $record->isReadyForOrCrTransmittal(),
                CustomerTransmittal::TYPE_ORIGINAL_CR => $record->isReadyForOriginalCrTransmittal(),
                CustomerTransmittal::TYPE_PHYSICAL_PLATE => $record->isReadyForPhysicalPlateTransmittal(),
                default => false,
            })->pluck('id')->unique()->values()->all();

            if ($readyIds === []) {
                continue;
            }

            $title = implode(' + ', array_intersect_key(CustomerTransmittal::DOCUMENT_LABELS, array_flip($plan['documents'])));
            $steps[] = [
                'cardKey' => strtolower($destination).'-pending-'.str_replace([':', ','], '-', (string) $batchKey),
                'sortOrder' => $sortOrderFor($destination, $plan['documents']),
                'number' => $plan['step'],
                'independent' => $isIndependent,
                'title' => $title,
                'destination' => $destination,
                'form' => null,
                'prepareUrl' => route('customer-transmittals.create', ['record_ids' => $readyIds, 'type' => $type]),
                'prepareLabel' => "Prepare {$title} Form",
                'locked' => false,
                'lockReason' => null,
                'message' => null,
            ];
        }

        return collect($steps)
            ->sortBy(fn (array $step) => [$step['sortOrder'] ?? 99, ($step['form'] ?? null) !== null ? 0 : 1, (int) ($step['form']?->id ?? PHP_INT_MAX)])
            ->values()
            ->all();
    }
}
