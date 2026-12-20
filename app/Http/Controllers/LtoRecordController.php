<?php

namespace App\Http\Controllers;

use App\Exceptions\DuplicateVehicleImport;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\EmergencyUploadBackup;
use App\Services\ExcelTheme;
use App\Services\ImportedRegistrationWorkflow;
use App\Services\LtoRequestDraft;
use App\Services\LtoRequestWorkflow;
use App\Services\PendingVehicleImport;
use App\Services\RequestActivityLock;
use App\Services\RequestTimelineService;
use App\Services\RfpRates;
use App\Services\DealerReceiptWorkflow;
use App\Services\VehicleRecordDefaults;
use App\Services\VehicleRegistrationWorkflow;
use App\Services\VehicleSpreadsheet;
use App\Support\ExportFilename;
use App\Support\NavigationContext;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleFields;
use App\Support\WorkflowStatusLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class LtoRecordController extends Controller
{
    public function index(Request $request)
    {
        return app(UnifiedProcessingController::class)->index($request);
    }

    public function create()
    {
        // Model dropdown mirrors the LTO / PNP / MISC Rates (fees) model list.
        RfpRates::ensureModelFeeReferences();
        $branchCatalog = VehicleBranches::dealerEntries();
        $branches = collect($branchCatalog)->pluck('branch');
        $brands = collect(VehicleBranches::dealerBrands());
        $locationRegions = VehicleFields::areaBranches();
        $modelsByBrand = VehicleBrands::modelsByBrand($brands);

        return view('lto.create', compact('branches', 'brands', 'modelsByBrand', 'branchCatalog', 'locationRegions'));
    }

    public function store(Request $request)
    {
        $entries = app(\App\Services\ManualVehicleEntry::class);
        [$source, $manualValues] = $entries->prepare($request);
        $request->merge([...$manualValues, 'yana_status' => 'For Request']);
        $values = $this->validateVehicle($request);
        $values['transmittal_type'] = $manualValues['transmittal_type'];
        $this->validateBranch($values['branch']);

        $savedSource = null;
        try {
            $record = DB::transaction(function () use ($entries, $source, $values, $request, &$savedSource) {
                $existing = LtoRecord::whereRaw('UPPER(TRIM(cs_no)) = ?', [strtoupper(trim($values['cs_no']))])
                    ->lockForUpdate()
                    ->first();
                if ($existing) {
                    if (($request->user()->isLTOStaff() || $request->user()->isLTOSupervisor())
                        && ! $this->visibleRecords()->whereKey($existing->id)->exists()) {
                        throw ValidationException::withMessages(['cs_no' => 'This CS No. is already in use and is not available to your account.']);
                    }
                    $existingArea = $existing->region ?: ($existing->branch ?: 'another');
                    throw ValidationException::withMessages([
                        'cs_no' => "Vehicle with CS No. {$values['cs_no']} already exists in {$existingArea} area.",
                    ]);
                }
                $record = LtoRecord::create([
                    ...VehicleRecordDefaults::forNew($values, $request->user()),
                    ...$values,
                ]);
                $savedSource = $entries->attach($record, $source);

                return $record;
            }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);
        } catch (\Throwable $exception) {
            if ($savedSource !== null) {
                foreach ($savedSource as $copy) {
                    $disk = $copy['disk'];
                    Storage::disk($disk)->delete($copy['path']);
                }
            }
            throw $exception;
        }
        $entries->forget($request, $source);

        \App\Services\UserActivityLogger::record(
            module: 'Vehicle',
            action: 'vehicle.created',
            description: "Created vehicle record CS #{$record->cs_no} ({$record->brand} {$record->model}).",
            subject: $record,
            subjectLabel: (string) $record->cs_no,
            beforeState: null,
            afterState: $record->only(['id', 'cs_no', 'brand', 'model', 'branch', 'region', 'customer', 'status']),
            undoHandler: 'undo_vehicle_created',
            undoPayload: ['record_id' => $record->id],
            actor: $request->user(),
            request: $request,
        );

        return redirect()->route('lto.index')->with('success', "Vehicle record for CS #{$record->cs_no} successfully encoded.");
    }

    public function show(Request $request, LtoRecord $record, ?RequestTimelineService $timelineService = null)
    {
        /** @var User $user */
        $user = Auth::user();
        $transmittals = app(CustomerTransmittalWorkflow::class);
        $workflow = app(LtoRequestWorkflow::class);
        $isRecordVisible = $this->visibleRecords()->whereKey($record->id)->exists();
        $isRegistrationRetryVisible = $user->can('create-payment-requests')
            && $workflow->rejectedRegistrationRetryRecords($user)->whereKey($record->id)->exists();
        if (! $isRecordVisible && ! $isRegistrationRetryVisible) {
            $hasLinkedAccess = false;

            if ($user->can('view-area-transfers') && ! $user->isLTOStaff()) {
                $transferId = (int) $request->query('transfer_id', 0);
                $transferQuery = $workflow->visibleTransfers($user, 'all')
                    ->where(function ($query) use ($record) {
                        $query->where('area_transfer_requests.lto_record_id', $record->id)
                            ->orWhereHas('paymentRequest.items', fn ($q) => $q->where('lto_record_id', $record->id));
                    });
                $hasLinkedAccess = $transferId > 0
                    ? $transferQuery->whereKey($transferId)->exists()
                    : $transferQuery->exists();
            }

            if (! $hasLinkedAccess) {
                $rfpId = (int) $request->query('rfp_id', 0);
                if ($rfpId > 0) {
                    $hasLinkedAccess = $workflow->visibleRequests($user)
                        ->whereKey($rfpId)
                        ->whereHas('items', fn ($q) => $q->where('lto_record_id', $record->id))
                        ->exists();
                }
            }

            if (! $hasLinkedAccess && $user->can('view-customer-transmittals')) {
                $transmittalId = (int) $request->query('transmittal_id', 0);
                $linkedTransmittalIds = array_values(array_unique(array_filter([
                    $record->customer_transmittal_id,
                    $record->or_cr_transmittal_id,
                    $record->original_cr_transmittal_id,
                    $record->physical_plate_transmittal_id,
                    $user->can('view-area-transfers') ? $record->transferred_transmittal_id : null,
                    ...($user->can('view-area-transfers') ? $record->transferredTransmittals()->pluck('customer_transmittals.id')->all() : []),
                ])));
                if ($transmittalId > 0 && in_array($transmittalId, $linkedTransmittalIds, true)) {
                    $hasLinkedAccess = $transmittals->visibleTransmittals($user)->whereKey($transmittalId)->exists();
                }
            }

            if (! $hasLinkedAccess) {
                abort(404);
            }
        }

        $record->loadMissing([
            'customerTransmittal.bankReceiptUploadedBy',
            'orCrTransmittal',
            'physicalPlateTransmittal.bankReceiptUploadedBy',
            'originalCrTransmittal.bankReceiptUploadedBy',
            'transferredTransmittal.uploadedBy',
            'transferredTransmittals.uploadedBy',
            'latestAcceptedTransferRequest.assignedTo',
            'creator',
            'dealerReceiptDocuments',
            'originalCrConfirmedBy',
            'bankTransmittalCompletedBy',
        ]);

        $timelineService ??= app(RequestTimelineService::class);
        $timelineSteps = $timelineService->getVehicleTimelineSteps($record, $user);
        $completedStepsCount = collect($timelineSteps)->filter(fn ($s) => $s['status'] === 'completed')->count();
        $totalStepsCount = count($timelineSteps);
        $vehicleDisplayStatus = app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record, $user);
        $isProcessedRequest = in_array(strtoupper($vehicleDisplayStatus), ['CLOSED', 'COMPLETED', 'REGISTERED', 'TRANSMITTED'], true);
        $transmittalSelectable = $isRecordVisible
            && ($user->isLTOStaff() || $user->isLTOSupervisor())
            && $transmittals->eligible($record, $user);
        $canPrepareTransferredTransmittal = $isRecordVisible && $user->isLTOSupervisor() && $transmittals->canPrepareTransferred($user, $record);

        $unifiedShow = app(\App\Services\UnifiedShowData::class)->forVehicle($record, $user, $request);
        $visibleRfps = $unifiedShow['linkedRfps'];

        $primaryRfp = $visibleRfps->sortByDesc('id')->firstWhere('request_type', 'LTO Registration Fees')
            ?? $visibleRfps->sortByDesc('id')->first();
        if ($primaryRfp) {
            $primaryRfp->loadMissing('items.registrationDocuments');
        } elseif ($isRecordVisible && ($record->hasReturnedTransfer() || ($user->isDealers() && $record->hasActiveDestinationTransfer()))) {
            // For a returned or actively transferred vehicle visible to the origin dealer, load only this vehicle's own registration item and OR/CR documents.
            $primaryRfp = $record->paymentRequests()
                ->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])
                ->with(['items' => fn ($q) => $q->where('lto_record_id', $record->id)->with(['registrationDocuments.uploadedBy', 'registrationVerifiedBy'])])
                ->latest('payment_requests.id')
                ->first();
        }
        $primaryRfpResolved = true;
        $primaryRfpItem = $primaryRfp?->items->first(fn ($item) => (int) $item->lto_record_id === (int) $record->id);
        $hintDocuments = $record->importedRegistrationDocuments
            ->concat($primaryRfpItem?->registrationDocuments ?? collect());
        $acceptedMismatchDetails = app(\App\Services\RegistrationDocumentAcceptance::class)->acceptedMismatchDetails(
            $hintDocuments->all(), app(\App\Services\RegistrationDocumentContext::class)->forRecord($record));
        $acceptedMismatchFields = array_keys($acceptedMismatchDetails);
        $fieldEditHistories = \App\Services\LtoRecordEditHistoryService::groupedForRecord($record);
        $activeSpDraft = $record->activeShortPaymentDrafts()->with('records:id')->latest('id')->first();
        $canSubmitRegistrationRfp = ($isRecordVisible || $isRegistrationRetryVisible)
            && $user->can('create-payment-requests')
            && (! $record->isAwaitingTransfer() || ($record->latestTransferRequest?->canStartRegistrationBy($user) ?? false))
            && strtoupper(trim((string) $vehicleDisplayStatus)) === 'FOR REQUEST'
            && $workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)
                ->whereKey($record->id)->exists();
        $canViewDealerReceiptDocuments = ($user->can('upload-dealer-receipt-documents')
            || $user->isCNC()
            || $user->isDealerGM()
            || $user->isCentralAdmin()
            || $user->isITAdmin()
            || $user->isLTOAdmin())
            && ! $workflow->hasInaccessiblePaymentRequests($record, $user);
        $canUploadDealerReceiptDocuments = $canViewDealerReceiptDocuments
            && $user->can('upload-dealer-receipt-documents')
            && app(DealerReceiptWorkflow::class)->eligible($record, $user);
        if ($canViewDealerReceiptDocuments) {
            $record->loadMissing('dealerReceiptDocuments');
        }

        $isGroupTransmittalView = (bool) ($unifiedShow['isGroupTransmittalView'] ?? false);
        $isGroupView = $request->boolean('group_view') || $isGroupTransmittalView;
        $activeSectionRfp = $unifiedShow['rfpSection']['rfp'] ?? $primaryRfp;
        $groupRfp = $activeSectionRfp ?? $primaryRfp;
        $groupRecordIds = [];
        $groupVehicleTimelines = [];
        if ($isGroupTransmittalView && ! empty($unifiedShow['transmittalGroupRecordIds'])) {
            $groupRecordIds = $unifiedShow['transmittalGroupRecordIds'];
            $transmittalGroupRecords = $unifiedShow['transmittalGroupRecords'] ?? collect();
            $activeTransmittalForm = $unifiedShow['transmittalSection']['transmittal'] ?? null;
            $regItemByRecordId = collect($unifiedShow['rfpSections'] ?? [])
                ->filter(fn (array $sec) => ($sec['rfp']?->request_type ?? null) === LtoRequestWorkflow::REGISTRATION)
                ->flatMap(fn (array $sec) => $sec['rfp']->items)
                ->keyBy('lto_record_id');
            $groupSteps = $activeTransmittalForm
                ? $timelineService->getCustomerTransmittalTimelineSteps($activeTransmittalForm, $user)
                : $timelineSteps;
            $groupVehicleTimelines[] = [
                'key' => 'group',
                'label' => 'All Vehicles ('.$transmittalGroupRecords->count().' units)',
                'item_id' => null,
                'record_id' => null,
                'steps' => $groupSteps,
                'completed' => collect($groupSteps)->filter(fn ($s) => $s['status'] === 'completed')->count(),
                'total' => count($groupSteps),
            ];
            $timelineService->withPreloadedVehicleTimelines($transmittalGroupRecords, $user, function () use (
                $transmittalGroupRecords, $regItemByRecordId, $record, $timelineSteps, $timelineService, $user, &$groupVehicleTimelines
            ): void {
                foreach ($transmittalGroupRecords as $idx => $itemRecord) {
                    $regItemId = $regItemByRecordId->get($itemRecord->id)?->id;
                    $itemSteps = (int) $itemRecord->id === (int) $record->id
                        ? $timelineSteps
                        : $timelineService->getVehicleTimelineSteps($itemRecord, $user);
                    $csLabel = filled($itemRecord->cs_no) ? mb_strtoupper((string) $itemRecord->cs_no, 'UTF-8') : 'Not provided';
                    $groupVehicleTimelines[] = [
                        'key' => 'vehicle-'.($regItemId ?? $itemRecord->id),
                        'label' => '#'.($idx + 1).' · CS '.$csLabel,
                        'item_id' => $regItemId,
                        'record_id' => $itemRecord->id,
                        'steps' => $itemSteps,
                        'completed' => collect($itemSteps)->filter(fn ($s) => $s['status'] === 'completed')->count(),
                        'total' => count($itemSteps),
                    ];
                }
            });
        } elseif ($isGroupView && $groupRfp) {
            $groupUniqueItems = $groupRfp->items
                ->filter(fn ($rfpItem) => $rfpItem->record !== null)
                ->unique('lto_record_id')
                ->values();
            if ($groupUniqueItems->count() > 1) {
                $groupRecordIds = $groupUniqueItems->pluck('lto_record_id')->map(fn ($id) => (int) $id)->all();
                $regItemByRecordId = $primaryRfp
                    ? $primaryRfp->items->keyBy('lto_record_id')
                    : collect();
                $groupSteps = $timelineService->getTimelineSteps($groupRfp, $user);
                $groupVehicleTimelines[] = [
                    'key' => 'group',
                    'label' => 'All Vehicles ('.$groupUniqueItems->count().' units)',
                    'item_id' => null,
                    'record_id' => null,
                    'steps' => $groupSteps,
                    'completed' => collect($groupSteps)->filter(fn ($s) => $s['status'] === 'completed')->count(),
                    'total' => count($groupSteps),
                ];
                $groupRecordsForTimeline = $groupUniqueItems->pluck('record')->filter()->values();
                $timelineService->withPreloadedVehicleTimelines($groupRecordsForTimeline, $user, function () use (
                    $groupUniqueItems, $regItemByRecordId, $record, $timelineSteps, $timelineService, $user, &$groupVehicleTimelines
                ): void {
                    foreach ($groupUniqueItems as $idx => $rfpItem) {
                        $itemRecord = $rfpItem->record;
                        $regItemId = $regItemByRecordId->get($itemRecord->id)?->id ?? $rfpItem->id;
                        $itemSteps = (int) $itemRecord->id === (int) $record->id
                            ? $timelineSteps
                            : $timelineService->getVehicleTimelineSteps($itemRecord, $user);
                        $csLabel = filled($itemRecord->cs_no) ? mb_strtoupper((string) $itemRecord->cs_no, 'UTF-8') : 'Not provided';
                        $groupVehicleTimelines[] = [
                            'key' => 'vehicle-'.$regItemId,
                            'label' => '#'.($idx + 1).' · CS '.$csLabel,
                            'item_id' => $regItemId,
                            'record_id' => $itemRecord->id,
                            'steps' => $itemSteps,
                            'completed' => collect($itemSteps)->filter(fn ($s) => $s['status'] === 'completed')->count(),
                            'total' => count($itemSteps),
                        ];
                    }
                });
            }
        }

        $isDestinationReturnedViewOnly = $record->isDestinationReturnedTransferViewer($user);
        $isStrictReturnedReadOnly = $record->isReadOnlyReturnedTransferFor($user);

        return view('lto.show', [
            ...compact(
                'record',
                'timelineSteps',
                'completedStepsCount',
                'totalStepsCount',
                'isGroupView',
                'groupRecordIds',
                'groupVehicleTimelines',
                'isProcessedRequest',
                'vehicleDisplayStatus',
                'primaryRfp',
                'primaryRfpResolved',
                'acceptedMismatchFields',
                'acceptedMismatchDetails',
                'fieldEditHistories',
                'activeSpDraft',
                'canSubmitRegistrationRfp',
                'canViewDealerReceiptDocuments',
                'canUploadDealerReceiptDocuments',
                'canPrepareTransferredTransmittal',
                'transmittalSelectable',
                'isRecordVisible',
                'isDestinationReturnedViewOnly',
                'isStrictReturnedReadOnly'
            ),
            'dealerReceiptCompleted' => $request->boolean('modal') && $request->session()->has('success')
                && $canUploadDealerReceiptDocuments
                && $workflow->dealerCustomerTransmittalCompletedUnits(
                    LtoRecord::query()->whereKey($record->id), $user
                )->exists(),
            'dealerReceiptAllStagesSaved' => $request->boolean('modal') && $request->session()->has('success')
                && $canUploadDealerReceiptDocuments
                && app(\App\Services\DealerReceivingStage::class)->allTransmittedStagesSaved($record),
            ...$unifiedShow,
        ]);
    }

    public function edit(Request $request, LtoRecord $record)
    {
        $this->ensureVisible($record);
        $this->abortIfReturnedTransferReadOnly($record, $request->user());
        if ($record->isAwaitingTransfer()) {
            return redirect()->route('lto.show', $record)->with('error', 'Vehicle cannot be edited while a transfer request is awaiting approval.');
        }
        RfpRates::ensureModelFeeReferences();
        $composerReturnParams = $this->composerEditContext($request, $record)['params'] ?? [];
        $branchCatalog = VehicleBranches::dealerEntries();
        $branches = collect($branchCatalog)->pluck('branch');
        $brands = collect(VehicleBranches::dealerBrands());
        $currentBrand = VehicleBrands::normalize($record->brand);
        if ($currentBrand && ! $brands->contains($currentBrand)) {
            $brands->push($currentBrand);
        }
        $locationRegions = VehicleFields::areaBranches();
        $modelsByBrand = VehicleBrands::modelsByBrand($brands, $record->brand, $record->model, $record->color);
        $fieldEditHistories = \App\Services\LtoRecordEditHistoryService::groupedForRecord($record);

        return view('lto.edit', compact('record', 'branches', 'brands', 'modelsByBrand', 'branchCatalog', 'locationRegions', 'composerReturnParams', 'fieldEditHistories'));
    }

    public function update(Request $request, LtoRecord $record)
    {
        $this->throwIfPeerRecordActivityConflict($request, $record);
        $this->ensureVisible($record);
        $this->abortIfReturnedTransferReadOnly($record, $request->user());
        if ($record->isAwaitingTransfer()) {
            return redirect()->route('lto.show', $record)->with('error', 'Vehicle cannot be edited while a transfer request is awaiting approval.');
        }
        $composerContext = $this->composerEditContext($request, $record);
        $editLogMeta = ['before' => [], 'after' => [], 'changes' => [], 'before_status' => null, 'before_updated_by' => null];
        $record = app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'updating vehicle record', function () use ($request, $record, &$editLogMeta) {
            return DB::transaction(function () use ($request, $record, &$editLogMeta) {
                $lockedRecord = $this->lockVisibleRecord($record->id);
                $values = $this->validateVehicle($request, $lockedRecord);
                $this->validateBranch($values['branch']);
                if (LtoRecord::whereKeyNot($lockedRecord->id)
                    ->whereRaw('UPPER(TRIM(cs_no)) = ?', [strtoupper(trim($values['cs_no']))])->exists()) {
                    throw ValidationException::withMessages(['cs_no' => 'This CS No. is already in use.']);
                }
                if (array_key_exists('has_physical_plate', $values)
                    && ! (bool) $values['has_physical_plate']
                    && (bool) $lockedRecord->has_physical_plate
                    && ($lockedRecord->physical_plate_transmittal_id !== null || $lockedRecord->dealer_received_plate_at !== null
                        || ($lockedRecord->usesDocumentScopedTransmittal() && $lockedRecord->step1TransmittalIncludedPlate()))) {
                    throw ValidationException::withMessages([
                        'has_physical_plate' => '',
                    ]);
                }
                $trackedKeys = array_values(array_intersect(
                    \App\Services\LtoRecordEditHistoryService::trackedFields(),
                    array_keys($values),
                ));
                $beforeSnapshot = $lockedRecord->only($trackedKeys);
                $editLogMeta['before_status'] = $lockedRecord->status;
                $editLogMeta['before_updated_by'] = $lockedRecord->updated_by;
                $lockedRecord->update([...$values, 'updated_by' => $request->user()->id]);
                $afterSnapshot = $lockedRecord->only($trackedKeys);
                $changes = \App\Services\LtoRecordEditHistoryService::recordChanges(
                    $lockedRecord,
                    $beforeSnapshot,
                    $afterSnapshot,
                    $request->user(),
                    'manual_edit',
                    $trackedKeys,
                );
                $editLogMeta['changes'] = $changes;
                foreach ($changes as $change) {
                    $f = $change['field'];
                    $editLogMeta['before'][$f] = $beforeSnapshot[$f] instanceof \DateTimeInterface
                        ? $beforeSnapshot[$f]->format('Y-m-d')
                        : $beforeSnapshot[$f];
                    $editLogMeta['after'][$f] = $afterSnapshot[$f] instanceof \DateTimeInterface
                        ? $afterSnapshot[$f]->format('Y-m-d')
                        : $afterSnapshot[$f];
                }
                if ($lockedRecord->wasChanged('has_physical_plate')) {
                    app(VehicleRegistrationWorkflow::class)->syncRegistrationCompletion($lockedRecord, $request->user());
                }
                if ($lockedRecord->wasImportedClosed()) {
                    $isComplete = $lockedRecord->importedRegistrationDocumentsComplete();
                    $lockedRecord->update(['status' => $isComplete ? 'Registered' : 'On Going']);
                }

                return $lockedRecord;
            }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);
        });

        if ($editLogMeta['changes'] !== []) {
            $changedLabels = implode(', ', array_column($editLogMeta['changes'], 'label'));
            \App\Services\UserActivityLogger::record(
                module: 'Vehicle',
                action: 'vehicle.updated',
                description: "Edited vehicle CS #{$record->cs_no} ({$changedLabels}).",
                subject: $record,
                subjectLabel: (string) $record->cs_no,
                beforeState: $editLogMeta['before'],
                afterState: $editLogMeta['after'],
                undoHandler: 'undo_vehicle_updated',
                undoPayload: [
                    'record_id' => $record->id,
                    'before' => $editLogMeta['before'],
                    'before_status' => $editLogMeta['before_status'],
                    'before_updated_by' => $editLogMeta['before_updated_by'],
                ],
                actor: $request->user(),
                request: $request,
            );
        }

        if ($composerContext) {
            $params = $composerContext['params'];
            $workflow = app(LtoRequestWorkflow::class);
            $params['record_ids'] = $workflow->eligibleRecords($composerContext['type'], $request->user())
                ->whereKey($params['record_ids'])->orderBy('lto_records.id')->get()
                ->filter(fn ($unit) => $workflow->requestGroupKey($unit) === $composerContext['group'])
                ->values()
                ->modelKeys();
            $target = $params['record_ids'] ? $params : [];
            $response = redirect()->route('lto.index', $target)->with('success', "Record for CS #{$record->cs_no} updated successfully.");
            if (count($params['record_ids']) !== count($composerContext['params']['record_ids'])) {
                $response->with('success', "Record for CS #{$record->cs_no} updated successfully. Vehicles that no longer match this request or are no longer available were removed from the selection.");
            }

            return $response;
        }

        return redirect()->route('lto.show', ['record' => $record, ...NavigationContext::queryParams($request, $request->user())])->with('success', "Record for CS #{$record->cs_no} updated successfully.");
    }

    public function importActivityStatus(Request $request)
    {
        abort_unless($request->user()?->can('manage-vehicle-records'), 403);

        $lockService = app(RequestActivityLock::class);
        $conflict = $lockService->checkAreaImport($request->user());
        $area = $lockService->userArea($request->user());

        return response()->json([
            'in_conflict' => $conflict !== null,
            'conflict' => $conflict,
            'area' => $area,
        ]);
    }

    public function updatePhysicalPlate(Request $request, LtoRecord $record)
    {
        if ($conflict = $this->peerRecordActivityConflict($request, $record)) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';

            return response()->json([
                'message' => "Another user ({$otherUser}) is currently {$otherAction} on this request/vehicle. Please wait until they finish.",
            ], 422);
        }

        $this->ensureVisible($record);
        $this->abortIfReturnedTransferReadOnly($record, $request->user(), allowIncompleteReturn: true);
        if ($record->isAwaitingTransfer()) {
            return response()->json(['message' => 'Vehicle cannot be updated while a transfer request is awaiting approval.'], 422);
        }

        // Concurrency check: Ensure no other user is currently uploading or updating this vehicle or its linked requests
        $conflict = app(RequestActivityLock::class)->checkRecord($record, $request->user());
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            return response()->json([
                'message' => "Another user ({$otherUser}) is currently {$otherAction} on this request/vehicle. Please wait until they finish.",
            ], 422);
        }

        $request->validate([
            'has_physical_plate' => 'required|boolean',
            'physical_plate_confirmed' => 'accepted',
        ], [
            'physical_plate_confirmed.accepted' => 'Confirm whether this vehicle has a physical plate before saving the change.',
        ]);

        return app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'confirming physical plate', function () use ($request, $record) {
            $record = DB::transaction(function () use ($request, $record) {
                $lockedRecord = $this->lockVisibleRecord($record->id);
                if (! $request->boolean('has_physical_plate')
                    && (bool) $lockedRecord->has_physical_plate
                    && ($lockedRecord->physical_plate_transmittal_id !== null || $lockedRecord->dealer_received_plate_at !== null
                        || ($lockedRecord->usesDocumentScopedTransmittal() && $lockedRecord->step1TransmittalIncludedPlate())
                        || $lockedRecord->activeTransferReturnForms()->contains(fn ($form) => $form->isTransmitted() && $form->coversTransferredDocument('physical_plate', $lockedRecord)))) {
                    throw ValidationException::withMessages([
                        'has_physical_plate' => '',
                    ]);
                }
                $prevPlate = (bool) $lockedRecord->has_physical_plate;
                $prevStatus = $lockedRecord->status;
                $newPlate = $request->boolean('has_physical_plate');
                $lockedRecord->update([
                    'has_physical_plate' => $newPlate,
                    'updated_by' => $request->user()->id,
                ]);
                $lockedRecord->paymentRequestItems()->update(['has_physical_plate' => $newPlate]);
                \App\Services\LtoRecordEditHistoryService::recordChanges(
                    $lockedRecord,
                    ['has_physical_plate' => $prevPlate],
                    ['has_physical_plate' => $newPlate],
                    $request->user(),
                    'inline_update',
                    ['has_physical_plate'],
                );
                if ($prevPlate !== $newPlate) {
                    \App\Services\UserActivityLogger::record(
                        module: 'Vehicle',
                        action: 'vehicle.physical_plate.updated',
                        description: ($newPlate ? 'Confirmed' : 'Unchecked')." physical plate for vehicle CS #{$lockedRecord->cs_no}.",
                        subject: $lockedRecord,
                        subjectLabel: (string) $lockedRecord->cs_no,
                        beforeState: ['has_physical_plate' => $prevPlate, 'status' => $prevStatus],
                        afterState: ['has_physical_plate' => $newPlate],
                        undoHandler: 'undo_vehicle_updated',
                        undoPayload: [
                            'record_id' => $lockedRecord->id,
                            'before' => ['has_physical_plate' => $prevPlate],
                            'before_status' => $prevStatus,
                            'sync_registration' => true,
                        ],
                        actor: $request->user(),
                        request: $request,
                    );
                }
                app(VehicleRegistrationWorkflow::class)->syncRegistrationCompletion($lockedRecord, $request->user());
                if ($lockedRecord->wasImportedClosed()) {
                    $isComplete = $lockedRecord->importedRegistrationDocumentsComplete();
                    $lockedRecord->update(['status' => $isComplete ? 'Registered' : 'On Going']);
                }

                return $lockedRecord;
            });

            $workflow = app(LtoRequestWorkflow::class);
            $record->load([
                'customerTransmittal',
                'physicalPlateTransmittal',
                'dealerReceiptDocuments',
                'paymentRequests' => fn ($requests) => $requests
                    ->whereIn('payment_requests.id', $workflow->visibleRequests($request->user())->select('payment_requests.id'))
                    ->with(['items.registrationDocuments', 'items.record.customerTransmittal', 'items.record.physicalPlateTransmittal', 'items.record.dealerReceiptDocuments']),
            ]);
            $workflow->annotate(collect([$record]), user: $request->user());
            $displayStatus = $workflow->vehicleDisplayStatus($record, $request->user());
            $requestStatuses = $record->paymentRequests->mapWithKeys(fn ($rfp) => [$rfp->id => $workflow->requestDisplayStatus($rfp, $request->user())]);

            return response()->json([
                'has_physical_plate' => $record->has_physical_plate,
                'display_status' => $displayStatus,
                'display_status_label' => WorkflowStatusLabel::for($displayStatus),
                'is_partially_registered' => $record->isPartiallyRegistered(),
                'ready_for_plate_transmittal' => $record->isReadyForPhysicalPlateTransmittal(),
                'transmittal_selectable' => (bool) $record->transmittal_selectable,
                'request_statuses' => $requestStatuses,
                'request_status_labels' => $requestStatuses->map(WorkflowStatusLabel::for(...)),
            ]);
        });
    }

    public function updateOriginalCr(Request $request, LtoRecord $record)
    {
        $this->ensureVisible($record);
        $this->abortIfReturnedTransferReadOnly($record, $request->user(), allowIncompleteReturn: true);
        if ($record->isAwaitingTransfer()) {
            $message = 'Vehicle cannot be updated while a transfer request is awaiting approval.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        $conflict = app(RequestActivityLock::class)->checkRecord($record, $request->user());
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            $message = "Another user ({$otherUser}) is currently {$otherAction} on this request/vehicle. Please wait until they finish.";

            return $request->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }

        $request->validate([
            'has_original_cr' => 'required|boolean',
            'original_cr_confirmed' => 'accepted',
        ], [
            'original_cr_confirmed.accepted' => 'Confirm whether this vehicle has an Original CR copy before saving the change.',
        ]);

        return app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'confirming original CR copy', function () use ($request, $record) {
            $record = DB::transaction(function () use ($request, $record) {
                $lockedRecord = $this->lockVisibleRecord($record->id);
                $prevCr = [
                    'has_original_cr' => (bool) $lockedRecord->has_original_cr,
                    'original_cr_confirmed_at' => $lockedRecord->original_cr_confirmed_at?->toDateTimeString(),
                    'original_cr_confirmed_by' => $lockedRecord->original_cr_confirmed_by,
                ];
                $newCr = $request->boolean('has_original_cr');
                app(VehicleRegistrationWorkflow::class)->setOriginalCrAvailability($lockedRecord, $request->user(), $newCr);
                \App\Services\LtoRecordEditHistoryService::recordChanges(
                    $lockedRecord,
                    ['has_original_cr' => $prevCr['has_original_cr']],
                    ['has_original_cr' => $newCr],
                    $request->user(),
                    'inline_update',
                    ['has_original_cr'],
                );
                if ($prevCr['has_original_cr'] !== $newCr) {
                    \App\Services\UserActivityLogger::record(
                        module: 'Vehicle',
                        action: 'vehicle.original_cr.updated',
                        description: ($newCr ? 'Confirmed' : 'Undid')." Original CR copy for vehicle CS #{$lockedRecord->cs_no}.",
                        subject: $lockedRecord,
                        subjectLabel: (string) $lockedRecord->cs_no,
                        beforeState: $prevCr,
                        afterState: ['has_original_cr' => $newCr],
                        undoHandler: 'undo_original_cr',
                        undoPayload: ['record_id' => $lockedRecord->id, 'before' => $prevCr],
                        actor: $request->user(),
                        request: $request,
                    );
                }

                return $lockedRecord;
            }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);

            $workflow = app(LtoRequestWorkflow::class);
            $record->load([
                'originalCrConfirmedBy',
                'customerTransmittal',
                'physicalPlateTransmittal',
                'dealerReceiptDocuments',
                'paymentRequests' => fn ($requests) => $requests
                    ->whereIn('payment_requests.id', $workflow->visibleRequests($request->user())->select('payment_requests.id'))
                    ->with(['items.registrationDocuments', 'items.record.customerTransmittal', 'items.record.physicalPlateTransmittal', 'items.record.dealerReceiptDocuments']),
            ]);
            $workflow->annotate(collect([$record]), user: $request->user());
            $displayStatus = $workflow->vehicleDisplayStatus($record, $request->user());
            $requestStatuses = $record->paymentRequests->mapWithKeys(fn ($rfp) => [$rfp->id => $workflow->requestDisplayStatus($rfp, $request->user())]);
            $message = $record->has_original_cr
                ? 'Original CR copy confirmed.'
                : 'Original CR copy confirmation undone.';

            if (! $request->expectsJson()) {
                return back()->with('success', $message);
            }

            return response()->json([
                'has_original_cr' => (bool) $record->has_original_cr,
                'original_cr_confirmed_at' => $record->original_cr_confirmed_at?->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A'),
                'original_cr_confirmed_by' => $record->originalCrConfirmedBy?->name,
                'display_status' => $displayStatus,
                'display_status_label' => WorkflowStatusLabel::for($displayStatus),
                'request_statuses' => $requestStatuses,
                'request_status_labels' => $requestStatuses->map(WorkflowStatusLabel::for(...)),
                'message' => $message,
            ]);
        });
    }

    public function updateBankTransmittal(Request $request, LtoRecord $record)
    {
        Gate::authorize('confirm-bank-transmittal');
        $this->ensureVisible($record);

        $request->validate([
            'completed' => 'required|boolean',
            'confirmed' => 'accepted',
        ], [
            'confirmed.accepted' => 'Confirm the Bank/Company Transmittal change before saving.',
        ]);

        return app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'updating bank/company transmittal', function () use ($request, $record) {
            $record = DB::transaction(function () use ($request, $record) {
                $lockedRecord = $this->lockVisibleRecord($record->id);
                $lockedRecord->loadMissing(['customerTransmittal', 'orCrTransmittal', 'originalCrTransmittal', 'physicalPlateTransmittal']);
                $completed = $request->boolean('completed');

                if ($completed && ! (bool) $lockedRecord->has_original_cr) {
                    throw ValidationException::withMessages([
                        'completed' => 'Original CR copy must be confirmed by LTO before completing Bank/Company Transmittal.',
                    ]);
                }
                if ($completed && ! $lockedRecord->canConfirmCncTransmittalReceipt()) {
                    throw ValidationException::withMessages([
                        'completed' => $this->bankTransmittalBlocker($lockedRecord),
                    ]);
                }

                if (! $completed && $this->bankTransmittalUndoIsLocked($lockedRecord)) {
                    throw ValidationException::withMessages([
                        'completed' => 'Bank/Company Transmittal cannot be undone after a later transmittal has been created.',
                    ]);
                }

                $this->saveBankTransmittal($lockedRecord, $completed, $request->user()->id);

                return $lockedRecord;
            });

            $record->load(['bankTransmittalCompletedBy', 'customerTransmittal', 'orCrTransmittal', 'originalCrTransmittal', 'physicalPlateTransmittal', 'dealerReceiptDocuments']);
            $displayStatus = app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record, $request->user());
            $message = $record->hasBankTransmittalCompleted()
                ? 'Bank/Company Transmittal marked as Completed.'
                : 'Bank/Company Transmittal completion undone.';

            if (! $request->expectsJson()) {
                return back()->with('success', $message);
            }

            return response()->json([
                'completed' => $record->hasBankTransmittalCompleted(),
                'bank_transmittal_completed_at' => $record->bank_transmittal_completed_at?->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A'),
                'bank_transmittal_completed_by' => $record->bankTransmittalCompletedBy?->name,
                'display_status' => $displayStatus,
                'display_status_label' => WorkflowStatusLabel::for($displayStatus),
                'message' => $message,
            ]);
        });
    }

    public function batchUpdateBankTransmittal(Request $request)
    {
        Gate::authorize('confirm-bank-transmittal');

        $completed = $request->boolean('completed');
        $rules = [
            'record_ids' => 'required|array|max:100',
            'record_ids.*' => 'required|integer|distinct|min:1',
            'completed' => 'required|boolean',
            'confirmed' => 'accepted',
        ];

        $validated = $request->validate($rules, [
            'bank_receipt.required' => '',
            'confirmed.accepted' => '',
        ]);

        // Resolve record visibility before validating the upload. A batch that
        // contains a record outside the user's area must remain a 404, even if
        // the request also omitted the receipt required for a completion.
        $visibleRecordCount = $this->visibleRecords()->whereKey($validated['record_ids'])->count();
        abort_unless($visibleRecordCount === count($validated['record_ids']), 404);

        if ($completed) {
            $request->validate([
                'bank_receipt' => [
                    'required', 'file', 'mimes:pdf,jpg,jpeg,png',
                    'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240',
                ],
            ], [
                'bank_receipt.required' => '',
            ]);
        }

        $user = $request->user();
        $activityLock = app(RequestActivityLock::class);
        $transmittalWorkflow = app(CustomerTransmittalWorkflow::class);
        $uploadedFile = $completed ? $request->file('bank_receipt') : null;
        $newFiles = [];
        $filesToCleanupAfterCommit = [];
        $updatedFormsCount = 0;
        $receiptPayloadsByFormId = [];
        $recordFormIds = [];

        try {
            DB::transaction(function () use ($validated, $user, $completed, $activityLock, $transmittalWorkflow, $uploadedFile, &$newFiles, &$filesToCleanupAfterCommit, &$updatedFormsCount, &$receiptPayloadsByFormId, &$recordFormIds) {
                $records = $this->lockVisibleRecords($validated['record_ids']);
                abort_unless($records->count() === count($validated['record_ids']), 404);

                $records->load(['customerTransmittal', 'orCrTransmittal', 'originalCrTransmittal', 'physicalPlateTransmittal']);
                $affectedFormIds = [];

                foreach ($records as $record) {
                    /** @var LtoRecord $record */
                    if ($completed) {
                        if (! (bool) $record->has_original_cr) {
                            throw ValidationException::withMessages([
                                'record_ids' => "Vehicle {$record->cs_no}: Original CR copy must be confirmed by LTO before completing Bank/Company Transmittal.",
                            ]);
                        }
                        if (! $record->canConfirmCncTransmittalReceipt()) {
                            throw ValidationException::withMessages([
                                'record_ids' => "Vehicle {$record->cs_no}: ".$this->bankTransmittalBlocker($record),
                            ]);
                        }

                        $cncForm = $record->cncSignedTransmittal();
                        if (! $cncForm || ! $transmittalWorkflow->canAccessBankTransmittal($user, $cncForm)) {
                            throw ValidationException::withMessages([
                                'record_ids' => "Vehicle {$record->cs_no}: Bank/Company Transmittal Receipt is restricted to CNC users with access to this area.",
                            ]);
                        }
                        $affectedFormIds[$cncForm->id] = true;
                        $recordFormIds[(string) $record->id] = $cncForm->id;
                    } else {
                        if (! $record->hasBankTransmittalCompleted()) {
                            continue;
                        }
                        if ($this->bankTransmittalUndoIsLocked($record)) {
                            throw ValidationException::withMessages([
                                'record_ids' => "Bank/Company Transmittal cannot be undone for vehicle {$record->cs_no} after a later transmittal has been created.",
                            ]);
                        }
                        $cncForm = $record->cncSignedTransmittal();
                        if ($cncForm) {
                            $affectedFormIds[$cncForm->id] = true;
                        }
                    }
                }

                $now = now();

                if ($completed && $uploadedFile !== null && $affectedFormIds !== []) {
                    $lockedForms = CustomerTransmittal::query()
                        ->whereKey(array_keys($affectedFormIds))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($lockedForms as $lockedForm) {
                        abort_unless($transmittalWorkflow->canAccessBankTransmittal($user, $lockedForm), 403, 'Bank/Company Transmittal Receipt is restricted to CNC users with access to this area.');
                        $transmittalWorkflow->storeBankReceiptOnForm(
                            $lockedForm,
                            $user,
                            $uploadedFile,
                            $now,
                            $newFiles,
                            $filesToCleanupAfterCommit
                        );
                        $receiptPayloadsByFormId[$lockedForm->id] = [
                            'transmittal_id' => $lockedForm->id,
                            'transmittal_ref' => $lockedForm->reference(),
                            'preview_url' => route('customer-transmittals.bank-receipt.preview', $lockedForm),
                            'download_url' => route('customer-transmittals.bank-receipt.preview', [$lockedForm, 'download' => 1]),
                            'filename' => $lockedForm->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf',
                            'mime_type' => $lockedForm->bank_receipt_mime_type ?: '',
                            'audit' => 'Uploaded by '.($user->name ?: 'CNC team').' on '.$now->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT',
                        ];
                        $updatedFormsCount++;
                    }
                }

                foreach ($records as $record) {
                    /** @var LtoRecord $record */
                    if ($record->hasBankTransmittalCompleted() === $completed) {
                        continue;
                    }

                    $activityLock->runWithRecordLock($record, $user, 'updating bank/company transmittal', function () use ($record, $completed, $user) {
                        $this->saveBankTransmittal($record, $completed, $user->id);
                    });
                }

                if (! $completed && $affectedFormIds !== []) {
                    $lockedForms = CustomerTransmittal::query()
                        ->whereKey(array_keys($affectedFormIds))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($lockedForms as $lockedForm) {
                        $transmittalWorkflow->clearBankReceiptIfUnconfirmed($lockedForm, $filesToCleanupAfterCommit);
                    }
                }

                if ($filesToCleanupAfterCommit !== []) {
                    $cleanupList = $filesToCleanupAfterCommit;
                    DB::afterCommit(fn () => app(ImportedRegistrationWorkflow::class)->cleanup($cleanupList));
                }
            }, 3);
        } catch (\Throwable $exception) {
            app(ImportedRegistrationWorkflow::class)->cleanup($newFiles);
            throw $exception;
        }

        $message = $completed
            ? 'Bank/Company Transmittal Receipt uploaded and Bank/Company Transmittal marked as Completed.'
            : 'Bank/Company Transmittal completion undone.';

        if (! $request->expectsJson()) {
            return back()->with('success', $message);
        }

        $responsePayload = [
            'completed' => $completed,
            'uploaded_forms' => $updatedFormsCount,
            'message' => $message,
        ];

        if ($completed && $receiptPayloadsByFormId !== []) {
            $receiptsByRecord = [];
            foreach ($recordFormIds as $recordId => $formId) {
                if (isset($receiptPayloadsByFormId[$formId])) {
                    $receiptsByRecord[$recordId] = $receiptPayloadsByFormId[$formId];
                }
            }
            $responsePayload['receipt'] = reset($receiptPayloadsByFormId);
            $responsePayload['receipts_by_record'] = $receiptsByRecord;
        }

        return response()->json($responsePayload);
    }

    private function bankTransmittalBlocker(LtoRecord $record): string
    {
        $form = $record->usesDocumentScopedTransmittal()
            ? $record->documentScopedForms()->first(fn ($f) => $f->isCncDestination() && $f->includesDocument('original_cr'))
            : ($record->originalCrTransmittal?->isCncDestination()
                ? $record->originalCrTransmittal
                : ($record->customerTransmittal?->isFinancing() ? $record->customerTransmittal : null));

        if ($form && ! $form->isIndependentCnc() && $form->stepNumber() > 1 && ($blocker = $record->documentFollowUpBlocker('original_cr', $form->stepNumber()))) {
            return $blocker;
        }

        if ($form && ! $form->isTransmitted()) {
            return 'Bank/Company Transmittal confirmation is locked. LTO must upload the signed transmittal file first.';
        }

        return 'Original CR must be transmitted to CNC with a signed transmittal file uploaded by LTO before confirming Bank/Company Transmittal.';
    }

    private function bankTransmittalUndoIsLocked(LtoRecord $record): bool
    {
        if (! $record->usesDocumentScopedTransmittal()) {
            return $record->physical_plate_transmittal_id !== null;
        }

        $cncForm = $record->documentScopedForms()->first(fn ($f) => $f->isCncDestination() && $f->includesDocument('original_cr'));
        if ($cncForm?->isIndependentCnc()) {
            return false;
        }

        return $record->hasLaterPreparedTransmittal($cncForm?->stepNumber() ?? 1, $cncForm);
    }

    private function saveBankTransmittal(LtoRecord $record, bool $completed, int $userId): void
    {
        $before = [
            'bank_transmittal_completed_at' => $record->bank_transmittal_completed_at?->toDateTimeString(),
            'bank_transmittal_completed_by' => $record->bank_transmittal_completed_by,
        ];
        $record->update([
            'bank_transmittal_completed_at' => $completed ? now() : null,
            'bank_transmittal_completed_by' => $completed ? $userId : null,
            'updated_by' => $userId,
        ]);
        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'vehicle.bank_transmittal.updated',
            description: ($completed ? 'Confirmed' : 'Undid')." Bank/Company Transmittal for vehicle CS #{$record->cs_no}.",
            subject: $record,
            subjectLabel: (string) $record->cs_no,
            beforeState: $before,
            afterState: ['completed' => $completed],
            undoHandler: 'undo_bank_transmittal',
            undoPayload: ['records' => [$record->id => $before]],
        );
    }

    public function destroy(Request $request, LtoRecord $record)
    {
        Gate::authorize('delete-vehicle-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);
        $this->ensureVisible($record);
        $this->abortIfReturnedTransferReadOnly($record, $request->user());
        if ($record->isAwaitingTransfer()) {
            return redirect()->route('lto.show', $record)->with('error', 'Vehicle cannot be deleted while a transfer request is awaiting approval.');
        }
        $cs = $record->cs_no;
        $deletedRow = null;
        $linkedItemIds = [];
        app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'deleting vehicle record', function () use ($record, &$deletedRow, &$linkedItemIds) {
            DB::transaction(function () use ($record, &$deletedRow, &$linkedItemIds) {
                $locked = $this->lockVisibleRecord($record->id);
                $deletedRow = $locked->getAttributes();
                $linkedItemIds = $locked->paymentRequestItems()->pluck('id')->all();
                $locked->delete();
            }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);
        });

        if ($deletedRow !== null) {
            \App\Services\UserActivityLogger::record(
                module: 'Vehicle',
                action: 'vehicle.deleted',
                description: "Deleted vehicle record CS #{$cs}.",
                subject: null,
                subjectLabel: (string) $cs,
                beforeState: array_intersect_key($deletedRow, array_flip(['id', 'cs_no', 'brand', 'model', 'branch', 'region', 'customer', 'status'])),
                afterState: null,
                undoHandler: 'undo_vehicle_deleted',
                undoPayload: ['row' => $deletedRow, 'item_ids' => $linkedItemIds],
                actor: $request->user(),
                request: $request,
            );
        }

        return redirect()->route('lto.index')->with('success', "Record CS #{$cs} was removed.");
    }

    /** Legacy workflow handlers are retained for compatibility, but no role is authorized to route to them. */
    public function assignProcessor(Request $request)
    {
        $validated = $request->validate([
            'record_ids' => 'required|array',
            'record_ids.*' => 'exists:lto_records,id',
            'processor_name' => 'required|string',
            'processor_type' => 'required|string|in:in_house,outsource,lto_region_dept',
        ]);
        $count = $this->visibleRecords()->whereIn('id', $validated['record_ids'])->update([
            'processor_name' => $validated['processor_name'],
            'processor_type' => $validated['processor_type'],
            'check_pay_to' => $validated['processor_name'],
            'updated_by' => Auth::id(),
            'updated_at' => now(),
        ]);

        return back()->with('success', "{$count} record(s) transferred to processor: {$validated['processor_name']}.");
    }

    public function updateStatus(Request $request, LtoRecord $record)
    {
        abort_unless($request->user()->canProcessLTO() && $request->user()->status === 'active', 403);
        $this->ensureVisible($record);
        $this->abortIfReturnedTransferReadOnly($record, $request->user());
        $validated = $request->validate(['status' => ['required', 'string', Rule::in([
            'Released', 'Encoded', 'Funds Requested', 'Under Registration', 'Billing Received', 'Short Payment Requested', LtoRequestWorkflow::FOR_SHORT_PAYMENT,
        ])]]);
        $record->update(['status' => $validated['status'], 'updated_by' => Auth::id()]);

        return back()->with('success', "Status updated to {$validated['status']}.");
    }

    public function import(Request $request, VehicleSpreadsheet $importer, PendingVehicleImport $pending, EmergencyUploadBackup $backup)
    {
        try {
            $lockService = app(RequestActivityLock::class);
            $conflict = $lockService->checkAreaImport($request->user());
            if ($conflict) {
                $area = $conflict['area'] ?? $lockService->userArea($request->user());
                return $this->failedImportResponse(["Another user ({$conflict['user_name']}) in your area ({$area}) is currently {$conflict['action']} vehicle records. Please wait until they finish to avoid conflicts."]);
            }

            $request->validate([
                'file' => 'required|file|mimes:xlsx|extensions:xlsx|max:10240',
                'save_as_draft' => 'sometimes|boolean',
            ], [
                'file.mimes' => 'Upload a valid Excel (.xlsx) workbook.',
                'file.extensions' => 'Upload an Excel (.xlsx) file.',
            ]);
            $file = $request->file('file');
            if ($draft = $pending->findByFilename($request, $file->getClientOriginalName())) {
                return redirect()->route('lto.index')->with('existing_vehicle_import', $draft['token']);
            }
            $preview = $importer->preview($file, $request->user());
            if (! empty($preview['errors']) || ! empty($preview['rejected'])) {
                $messages = array_values($preview['errors'] ?? []);
                $csSpaceCount = (int) ($preview['cs_space_count'] ?? 0);
                $csInvalidCount = (int) ($preview['cs_invalid_count'] ?? 0);
                $totalUploaded = (int) ($preview['row_count'] ?? count($preview['rejected']));
                if ($csInvalidCount > 0) {
                    array_unshift($messages, "{$csInvalidCount} of {$totalUploaded} uploaded row(s) have a non-alphanumeric CS No. CS No. must contain letters and numbers only in ALL CAPS (no spaces or special characters).");
                }
                if ($csSpaceCount > 0) {
                    array_unshift($messages, "{$csSpaceCount} of {$totalUploaded} uploaded row(s) have a space in CS No. Importing with spaces in CS No. is not allowed. Remove all spaces in CS No. in your Excel file and upload again.");
                }
                if ($messages === []) {
                    $messages = ['The upload does not match the required import presets. Correct the listed rows and upload the workbook again.'];
                }

                return $this->failedImportResponse($messages, $preview['rejected']);
            }
            try {
                $backup->capture($file, 'vehicle-imports');
            } catch (\Throwable $exception) {
                report($exception);

                return $this->failedImportResponse(['The workbook backup could not be saved. Try uploading the workbook again.']);
            }
            $hasUnmatchedVariants = collect($preview['rows'] ?? [])->contains(fn ($row) => ! empty($row['variant_unmatched']) || ! empty($row['model_needs_selection']));
            if ($preview['warnings'] || $hasUnmatchedVariants || $request->boolean('save_as_draft')) {
                $token = $pending->stage($request, $preview);
                $importDrafts = $pending->summaries($request);

                return view('lto.import-review', compact('preview', 'token', 'importDrafts'));
            }
            $result = $lockService->runWithAreaImportLock($request->user(), 'importing vehicle records', function () use ($importer, $preview, $request) {
                return $importer->persist($preview, $request->user(), $this->visibleRecords());
            });
        } catch (DuplicateVehicleImport $exception) {
            return redirect()->route('lto.index')->with('existing_vehicle_import', $exception->draft['token']);
        } catch (ValidationException $exception) {
            return $this->failedImportResponse(collect($exception->errors())->flatten()->all());
        } catch (\Throwable $exception) {
            report($exception);

            return $this->failedImportResponse(['Upload the YANA Released Report as a valid Excel (.xlsx) workbook.']);
        }

        $response = redirect()->route('lto.index')->with('success', "Import completed: {$result['imported']} vehicle(s) imported/updated successfully. {$result['skipped']} skipped.");
        if (! empty($result['duplicatePrompts'])) {
            $response->with('warning', implode(' ', array_unique($result['duplicatePrompts'])));
        }

        return $response;
    }

    private function failedImportResponse(array $messages, array $rows = [])
    {
        return redirect()->route('lto.index')->with('vehicle_import_errors', [
            'messages' => array_values($messages),
            'rows' => array_values($rows),
        ]);
    }

    public function importReview(Request $request, PendingVehicleImport $pending)
    {
        $request->validate(['token' => 'sometimes|required|string|max:64']);
        $token = $request->input('token') ?? $pending->current($request)['token'] ?? '';
        try {
            $preview = $pending->get($request, $token);
        } catch (ValidationException $exception) {
            return $this->failedImportResponse(collect($exception->errors())->flatten()->all());
        }

        $removedRows = is_array($preview['_removed_rows'] ?? null) ? array_unique(array_map('intval', $preview['_removed_rows'])) : [];
        $remainingRows = count($preview['rows'] ?? []);
        if (! empty($preview['errors']) || ! empty($preview['rejected']) || $remainingRows === 0
            || $remainingRows + count($removedRows) < VehicleSpreadsheet::MINIMUM_ROWS) {
            $pending->forget($request, $token);

            return $this->failedImportResponse(['Minimum 5 importing requests. Every entry must match the current presets. Correct the workbook and upload it again.'], $preview['rejected'] ?? []);
        }

        $spreadsheet = app(VehicleSpreadsheet::class);
        $preview = $spreadsheet->refreshModelReviewData($preview);
        $preview = $spreadsheet->refreshDuplicateWarnings($preview, $request->user());
        $importDrafts = $pending->summaries($request);

        return view('lto.import-review', compact('preview', 'token', 'importDrafts'));
    }

    public function confirmImport(Request $request, VehicleSpreadsheet $importer, PendingVehicleImport $pending)
    {
        $preview = null;
        $token = '';
        try {
            $validated = $request->validate([
                'token' => 'required|string',
                'confirmed' => 'accepted',
                'skip_duplicates' => 'sometimes|boolean',
                'skip_unmatched' => 'sometimes|boolean',
            ]);
            $token = $validated['token'];
            $preview = $importer->applyModelSelections($pending->get($request, $token), []);
            $result = app(RequestActivityLock::class)->runWithAreaImportLock($request->user(), 'confirming vehicle import', function () use ($importer, $preview, $request) {
                return $importer->persist(
                    $preview,
                    $request->user(),
                    $this->visibleRecords(),
                    skipDuplicates: $request->boolean('skip_duplicates'),
                    skipUnmatched: $request->boolean('skip_unmatched', true)
                );
            });
        } catch (ValidationException $exception) {
            if ($preview) {
                if ($request->expectsJson()) {
                    $request->session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag($exception->errors())));

                    return response()->json([
                        'ok' => false,
                        'redirect' => route('lto.import.review', ['token' => $token]),
                        'message' => collect($exception->errors())->flatten()->first() ?: 'Validation failed.',
                    ], 422);
                }

                return redirect()->route('lto.import.review', ['token' => $token])->withErrors($exception->errors());
            }

            $errorMessages = array_values(collect($exception->errors())->flatten()->all());
            if ($request->expectsJson()) {
                $request->session()->flash('vehicle_import_errors', [
                    'messages' => $errorMessages,
                    'rows' => array_values($preview['rejected'] ?? []),
                ]);

                return response()->json([
                    'ok' => false,
                    'redirect' => route('lto.index'),
                    'message' => $errorMessages[0] ?? 'Import failed.',
                ], 422);
            }

            return $this->failedImportResponse($errorMessages, $preview['rejected'] ?? []);
        } catch (\Throwable $exception) {
            report($exception);

            $fallbackMessage = 'No changes were saved. Try confirming again or cancel this import.';
            if ($request->expectsJson()) {
                $request->session()->flash('vehicle_import_errors', [
                    'messages' => [$fallbackMessage],
                    'rows' => [],
                ]);

                return response()->json([
                    'ok' => false,
                    'redirect' => route('lto.index'),
                    'message' => $fallbackMessage,
                ], 500);
            }

            return $this->failedImportResponse([$fallbackMessage]);
        }
        $pending->forget($request, $token);

        $successMessage = "Import completed: {$result['imported']} vehicle(s) uploaded successfully. {$result['skipped']} skipped.";
        $warnings = [];
        if (! empty($result['unmatchedSkipped'])) {
            $csList = ! empty($result['unmatchedCsNos'])
                ? ' (CS No.: '.implode(', ', array_slice($result['unmatchedCsNos'], 0, 10)).(count($result['unmatchedCsNos']) > 10 ? ', …' : '').')'
                : '';
            $warnings[] = "{$result['unmatchedSkipped']} vehicle(s) were not uploaded because their variant does not exist in Fees (LTO FEES){$csList}. Please fix them and upload again.";
        }
        if (! empty($result['duplicatePrompts'])) {
            $warnings[] = implode(' ', array_unique($result['duplicatePrompts']));
        }
        $warningMessage = $warnings !== [] ? implode(' ', $warnings) : null;

        if ($request->expectsJson()) {
            $request->session()->flash('success', $successMessage);
            if ($warningMessage) {
                $request->session()->flash('warning', $warningMessage);
            }

            return response()->json([
                'ok' => true,
                'redirect' => route('lto.index'),
                'imported' => $result['imported'],
                'skipped' => $result['skipped'],
                'message' => $successMessage,
            ]);
        }

        $response = redirect()->route('lto.index')->with('success', $successMessage);
        if ($warningMessage) {
            $response->with('warning', $warningMessage);
        }

        return $response;
    }


    public function removeImportRecord(Request $request, PendingVehicleImport $pending)
    {
        try {
            $validated = $request->validate([
                'token' => 'required|string|max:64',
                'row' => 'required|integer|min:1',
            ]);
            $removed = $pending->removeRecord($request, $validated['token'], (int) $validated['row']);
        } catch (ValidationException $exception) {
            return redirect()->route('lto.import.review', $request->only('token'))->withErrors($exception->errors());
        }

        return redirect()->route('lto.import.review', ['token' => $validated['token']])->with('success', 'CS No. '.$removed['cs_no'].' removed from this pending import.');
    }

    public function minimizeImport(Request $request, PendingVehicleImport $pending)
    {
        $validated = $request->validate([
            'token' => 'required|string|max:64',
            'return_to' => 'sometimes|in:dashboard,lto',
        ]);
        $pending->minimize($request, $validated['token']);

        return redirect()->route(($validated['return_to'] ?? 'dashboard') === 'lto' ? 'lto.index' : 'dashboard');
    }

    public function cancelImport(Request $request, PendingVehicleImport $pending)
    {
        $validated = $request->validate(['token' => 'required|string', 'return_to' => 'sometimes|in:dashboard']);
        $pending->get($request, $validated['token']);
        $pending->forget($request, $validated['token']);

        return redirect()->route(($validated['return_to'] ?? null) === 'dashboard' ? 'dashboard' : 'lto.index')
            ->with('success', 'Import cancelled. No records were changed.');
    }

    public function export(Request $request)
    {
        $query = app(UnifiedProcessingController::class)->exportRecordsQuery($request);
        if ($request->filled('sort_by')) {
            $query->orderBy('lto_records.'.$request->input('sort_by'), $request->input('sort_order') ?: 'asc');
        } else {
            $query->orderByDesc('lto_records.updated_at')->orderByDesc('lto_records.id');
        }
        $records = $query->with([
            'customerTransmittal',
            'physicalPlateTransmittal',
            'importedRegistrationDocuments',
            'paymentRequestItems.paymentRequest',
            'paymentRequestItems.registrationDocuments',
        ])->get();
        $filename = ExportFilename::make('YANA_Released_Report', $request->user());
        $book = new Spreadsheet;
        $book->getProperties()->setTitle('YANA Released Report');
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Released Report LTO View');
        $exportDefinitions = VehicleFields::exportDefinitions($request->user());
        $sheet->fromArray(array_column($exportDefinitions, 'label'), null, 'A1');
        foreach ($records as $index => $record) {
            foreach (VehicleFields::exportRow($record, $request->user()) as $column => $value) {
                if ($value !== null) {
                    $field = array_keys($exportDefinitions)[$column];
                    $sheet->setCellValueExplicit([$column + 1, $index + 2], $field === 'outstanding_balance' ? (float) $value : $value,
                        $field === 'outstanding_balance' ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
            }
        }
        $widths = [];
        foreach (array_values($exportDefinitions) as $idx => $def) {
            $colLetter = Coordinate::stringFromColumnIndex($idx + 1);
            $widths[$colLetter] = min(45, max(20, mb_strlen($def['label']) + 3));
        }
        (new ExcelTheme)->apply($sheet, $records->count() + 1, $widths, 'YANA Released Report');
        if ($records->isNotEmpty()) {
            $balanceColumn = Coordinate::stringFromColumnIndex(array_search('outstanding_balance', array_keys($exportDefinitions), true) + 1);
            $sheet->getStyle($balanceColumn.'2:'.$balanceColumn.($records->count() + 1))->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $book->setActiveSheetIndex(0);
        $writer = new Xlsx($book);

        return response()->streamDownload(function () use ($writer, $book) {
            try {
                $writer->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** @return Builder<LtoRecord> */
    private function visibleRecords(): Builder
    {
        return app(LtoRequestWorkflow::class)->visibleRecords(Auth::user());
    }

    private function lockVisibleRecord(int $id): LtoRecord
    {
        /** @var LtoRecord $record */
        $record = $this->visibleRecords()->whereKey($id)->lockForUpdate()->firstOrFail();

        return $record;
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return EloquentCollection<int, LtoRecord>
     */
    private function lockVisibleRecords(array $ids): EloquentCollection
    {
        /** @var EloquentCollection<int, LtoRecord> $records */
        $records = $this->visibleRecords()->whereKey($ids)->orderBy('lto_records.id')->lockForUpdate()->get();

        return $records;
    }

    private function composerEditContext(Request $request, LtoRecord $record): ?array
    {
        if (! $request->filled('compose_type')) {
            return null;
        }
        $composer = app(LtoRequestDraft::class)->composer($request);
        abort_unless($composer['records']->contains('id', $record->id), 404);

        return [
            'type' => $composer['type'], 'brand' => $composer['brand'], 'region' => $composer['region'],
            'group' => app(LtoRequestWorkflow::class)->requestGroupKey($composer['record']),
            'params' => array_filter([
                'compose_type' => $composer['type'] === LtoRequestWorkflow::REGISTRATION ? 'registration' : 'short_payment',
                'record_ids' => $composer['records']->modelKeys(),
                'composer_resume' => $request->input('composer_resume'),
            ], fn ($value) => $value !== null),
        ];
    }

    private function ensureVisible(LtoRecord $record): void
    {
        abort_unless($this->visibleRecords()->whereKey($record->id)->exists(), 404);
    }

    private function abortIfReturnedTransferReadOnly(LtoRecord $record, ?User $user, bool $allowIncompleteReturn = false): void
    {
        $blocked = $allowIncompleteReturn
            ? $record->isReadOnlyReturnedTransferFor($user)
            : $record->isDestinationReturnedTransferViewer($user);

        abort_if($blocked, 403, 'Returned transfer records are view-only for the destination area.');
    }

    private function throwIfPeerRecordActivityConflict(Request $request, LtoRecord $record): void
    {
        $conflict = $this->peerRecordActivityConflict($request, $record);
        if (! $conflict) {
            return;
        }

        $otherUser = $conflict['user_name'] ?? 'Another user';
        $otherAction = $conflict['action'] ?? 'updating';
        throw ValidationException::withMessages([
            'record' => "Another user ({$otherUser}) is currently {$otherAction} on this vehicle or its request. Please wait until they finish.",
        ]);
    }

    /** @return array<string, mixed>|null */
    private function peerRecordActivityConflict(Request $request, LtoRecord $record): ?array
    {
        $user = $request->user();
        if (! $user || ! ($user->isLTOStaff() || $user->isLTOSupervisor()) || ! $user->canAccessArea((string) $record->region)) {
            return null;
        }

        return app(RequestActivityLock::class)->checkRecord($record, $user);
    }

    private function validateVehicle(Request $request, ?LtoRecord $record = null): array
    {
        if (is_string($request->input('cs_no'))) {
            $request->merge(['cs_no' => VehicleFields::normalizeCsNo($request->input('cs_no'))]);
        }
        if (is_string($request->input('brand'))) {
            $request->merge(['brand' => VehicleBrands::normalize($request->input('brand'))]);
        }
        foreach (['branch' => 'normalizeBranch', 'region' => 'normalizeRegion'] as $field => $method) {
            if (is_string($request->input($field))) {
                $request->merge([$field => VehicleFields::{$method}($request->input($field))]);
            }
        }
        if ($branchEntry = VehicleBranches::find($request->input('branch'))) {
            $request->merge(['branch' => $branchEntry['branch']]);
        }
        $allowedBrands = VehicleBranches::dealerBrands();
        $currentBrand = VehicleBrands::normalize($record?->brand);
        if ($currentBrand && ! in_array($currentBrand, $allowedBrands, true)) {
            $allowedBrands[] = $currentBrand;
        }
        $unchangedLocation = $record
            && $currentBrand === $request->input('brand')
            && (VehicleBranches::find($record->branch)['branch'] ?? VehicleFields::normalizeBranch($record->branch)) === $request->input('branch')
            && RfpRates::canonicalArea((string) $record->region) === $request->input('region');
        $unchangedCsNo = $record && strcasecmp((string) $record->cs_no, (string) $request->input('cs_no')) === 0;
        $vehicleRules = VehicleFields::rules($allowedBrands);
        if ($unchangedCsNo) {
            $vehicleRules['cs_no'] = ['bail', 'required', 'string', 'max:255'];
        }
        if ($record) {
            $vehicleRules['plate_assignment'] = 'sometimes|nullable|string|max:30';
            $vehicleRules['has_physical_plate'] = 'sometimes|required|boolean';
        }
        if ($unchangedLocation) {
            $vehicleRules['branch'] = 'required|string|max:255';
        }

        $values = $request->validate([
            ...$vehicleRules,
            'brand' => ['bail', 'required', 'string', 'max:255', Rule::in($allowedBrands)],
        ], [
            'cs_no.regex' => 'CS No. must be alphanumeric (letters and numbers only, no spaces or special characters).',
            'brand.required' => 'Choose a vehicle brand.',
            'brand.in' => 'Choose a brand from the dropdown.',
        ]);
        if (array_key_exists('cs_no', $values)) {
            $values['cs_no'] = VehicleFields::normalizeCsNo($values['cs_no']);
        }
        if (array_key_exists('yana_status', $values)) {
            $values['yana_status'] = VehicleFields::normalizeStatus($values['yana_status']);
        }
        if ($record && array_key_exists('has_physical_plate', $values)
            && (bool) $values['has_physical_plate'] !== (bool) $record->has_physical_plate) {
            $request->validate(['physical_plate_confirmed' => 'accepted'], [
                'physical_plate_confirmed.accepted' => 'Confirm whether this vehicle has a physical plate before saving the change.',
            ]);
        }
        if (array_key_exists('plate_assignment', $values)) {
            $plate = trim((string) $values['plate_assignment']);
            $values['plate_assignment'] = in_array($plate, ['', '--'], true) ? null : $plate;
        }

        if (! $unchangedLocation && ($locationErrors = VehicleBranches::locationErrors($values['branch'], $values['region'], $values['brand']))) {
            throw ValidationException::withMessages($locationErrors);
        }
        if ($record?->wasImportedClosed() && ($values['yana_status'] ?? null) !== 'Registered') {
            throw ValidationException::withMessages(['yana_status' => 'This vehicle was Imported as Registered and must retain its Registered status.']);
        }
        $user = $request->user();
        if ($user->isLTOStaff() || $user->isLTOSupervisor()) {
            $accessible = $user->accessibleAreas();
            if ($accessible === [] || ! in_array($values['region'], $accessible, true)) {
                throw ValidationException::withMessages(['region' => $accessible !== []
                    ? 'AREA REGION must match your assigned area: '.implode(', ', $accessible).'.'
                    : 'Your account must have a valid assigned area before you can save vehicle records.']);
            }
        } elseif (($user->isLTOAdmin() || $user->isITAdmin()) && ! $unchangedLocation && ! $user->hasAllAreaAccess()) {
            $accessible = $user->accessibleAreas();
            if ($accessible === [] || ! in_array($values['region'], $accessible, true)) {
                throw ValidationException::withMessages(['region' => $accessible !== []
                    ? 'AREA REGION must be within your accessible area(s): '.implode(', ', $accessible).'.'
                    : 'Your account must have a valid assigned area before you can save vehicle records.']);
            }
        }

        return $values;
    }

    public function ignoreAcceptedMismatch(Request $request, LtoRecord $record): \Illuminate\Http\JsonResponse
    {
        if (! $this->visibleRecords()->whereKey($record->id)->exists()) {
            abort(404);
        }
        $this->abortIfReturnedTransferReadOnly($record, $request->user());

        $validated = $request->validate([
            'field' => ['required', 'string', Rule::in(array_keys(\App\Services\RegistrationDocumentVerification::FIELDS))],
        ]);
        $field = $validated['field'];

        $savedValue = DB::transaction(function () use ($record, $field): ?string {
            /** @var LtoRecord $lockedRecord */
            $lockedRecord = LtoRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

            $importedDocuments = $lockedRecord->importedRegistrationDocuments()->lockForUpdate()->get();
            $registrationDocuments = \App\Models\VehicleRegistrationDocument::query()
                ->whereHas('paymentRequestItem', fn ($query) => $query->where('lto_record_id', $lockedRecord->id))
                ->lockForUpdate()
                ->get();

            foreach ($importedDocuments->concat($registrationDocuments) as $document) {
                $mismatches = $document->accepted_mismatches;
                if (! is_array($mismatches) || $mismatches === []) {
                    continue;
                }
                $remaining = array_values(array_filter(
                    $mismatches,
                    static fn ($mismatch): bool => is_array($mismatch) && ($mismatch['field'] ?? null) !== $field
                ));
                if (count($remaining) !== count($mismatches)) {
                    $document->update(['accepted_mismatches' => $remaining]);
                }
            }

            // Never modify the vehicle record or its saved system value when ignoring a mismatch.
            $value = $lockedRecord->{$field};

            return $value === null ? null : (string) $value;
        });

        return response()->json([
            'ignored' => true,
            'field' => $field,
            'saved_value' => $savedValue,
        ]);
    }

    private function validateBranch(string $branch): void
    {
        $user = Auth::user();
        if ($user instanceof User && $user->isDealers() && $user->branch && ! VehicleBranches::same($branch, $user->branch)) {
            throw ValidationException::withMessages(['branch' => 'Choose the branch assigned to your account.']);
        }
    }
}
