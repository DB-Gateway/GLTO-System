<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\AdminTransferUndo;
use App\Services\AreaTransferSubmission;
use App\Services\ExcelTheme;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Services\RfpSeries;
use App\Services\TransferAssignment;
use App\Support\ExportFilename;
use App\Support\NavigationContext;
use App\Support\UnifiedShowUrl;
use App\Support\VehicleFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AreaTransferController extends Controller
{
    public function __construct(
        private readonly LtoRequestWorkflow $workflow,
        private readonly AreaTransferSubmission $submission,
        private readonly TransferAssignment $assignments,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('view-area-transfers'), 403);

        $accessibleAreas = $user->accessibleAreas();
        $isGlobalUser = ($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess();

        $historyStatus = is_string($request->input('status')) ? strtolower(trim((string) $request->input('status'))) : '';
        $transferType = strtolower(trim((string) $request->input('transfer_type', '')));
        if ($transferType === '' && ($historyStatus === 'incoming'
            || ($request->input('tab') === 'incoming' && ($historyStatus === '' || $historyStatus === 'all')))) {
            $transferType = 'in';
        }
        if ($transferType === 'in' && in_array($historyStatus, ['canceled', 'cancelled'], true)) {
            $historyStatus = '';
        }
        if ($transferType !== '' && $historyStatus === 'available') {
            $historyStatus = '';
        }
        $transferArea = trim((string) $request->input('transfer_area', ''));
        $legacyFromArea = trim((string) $request->input('from_area', ''));
        $legacyToArea = trim((string) $request->input('to_area', ''));
        if ($transferType === '' && $transferArea === '' && $legacyFromArea === '' && $legacyToArea !== '') {
            $transferArea = $legacyToArea;
        }
        $activeStatusFilter = match ($historyStatus) {
            'available' => 'available',
            'accepted', 'transferred' => 'accepted',
            'rejected' => 'rejected',
            'canceled', 'cancelled' => 'canceled',
            'awaiting-approval', 'incoming' => 'awaiting-approval',
            default => 'all',
        };
        $selectedVehicleId = $activeStatusFilter === 'available' && $user->can('request-area-transfers')
            ? filter_var($request->query('transfer_selected_record'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        // The selected vehicle only anchors this page load.
        $request->query->remove('transfer_selected_record');
        $request->query->remove('transfer_select_all');

        $searchTerm = trim((string) $request->input('search', ''));

        $transferRelations = [
            'documents',
            'returnTransmittal.uploadedBy',
            'returnTransmittals.uploadedBy',
            'returnAcceptedBy',
            'vehicle.paymentRequests',
            'vehicle.activeTransferRequest',
            'vehicle.transferRequests.requestedBy',
            'vehicle.transferRequests.respondedBy',
            'vehicle.transferredTransmittal',
            'vehicle.transferredTransmittals.uploadedBy',
            'vehicle.customerTransmittal',
            'paymentRequest.records',
            'requestedBy',
            'respondedBy',
            'assignedTo',
            'assignedBy',
            'vehicle.latestAcceptedTransferRequest',
        ];
        $vehicleRelations = [
            'paymentRequests',
            'activeTransferRequest',
            'latestAcceptedTransferRequest',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
        ];

        $outgoingQuery = $this->latestVisibleTransfers($user, 'all');

        $this->applyTransferFilters(
            $outgoingQuery,
            $user,
            $transferType,
            $transferArea,
            $historyStatus,
            $legacyFromArea,
            $legacyToArea,
        );

        if ($searchTerm !== '') {
            $outgoingQuery->where(function (Builder $q) use ($searchTerm) {
                $q->where('from_area', 'like', "%{$searchTerm}%")
                    ->orWhere('to_area', 'like', "%{$searchTerm}%")
                    ->orWhere('status', 'like', "%{$searchTerm}%")
                    ->orWhere('request_series_code', 'like', "%{$searchTerm}%")
                    ->orWhere('transfer_notes', 'like', "%{$searchTerm}%")
                    ->orWhere('response_notes', 'like', "%{$searchTerm}%")
                    ->orWhereHas('vehicle', fn (Builder $vq) => $vq
                        ->where('cs_no', 'like', "%{$searchTerm}%")
                        ->orWhere('brand', 'like', "%{$searchTerm}%")
                        ->orWhere('model', 'like', "%{$searchTerm}%")
                        ->orWhere('customer', 'like', "%{$searchTerm}%")
                        ->orWhere('engine_no', 'like', "%{$searchTerm}%")
                        ->orWhere('chassis_no', 'like', "%{$searchTerm}%"))
                    ->orWhereHas('paymentRequest', fn (Builder $rq) => $rq
                        ->where('rfp_number', 'like', "%{$searchTerm}%")
                        ->orWhere('request_series_code', 'like', "%{$searchTerm}%"))
                    ->orWhereHas('requestedBy', fn (Builder $uq) => $uq->where('name', 'like', "%{$searchTerm}%"))
                    ->orWhereHas('respondedBy', fn (Builder $uq) => $uq->where('name', 'like', "%{$searchTerm}%"));
            });
        }

        $includeAvailableVehicles = $transferType === ''
            && in_array($activeStatusFilter, ['all', 'available'], true)
            && $legacyFromArea === ''
            && $legacyToArea === '';

        $availableVehiclesQuery = $this->workflow->visibleRecordsForTransferRetry($user)
            ->unprocessedForTransfer(allowRejected: true);

        if (! $isGlobalUser) {
            if ($accessibleAreas === []) {
                $availableVehiclesQuery->whereRaw('1 = 0');
            } else {
                $availableVehiclesQuery->whereIn(
                    DB::raw('UPPER(TRIM(lto_records.region))'),
                    $this->workflow->areasAliases($accessibleAreas)
                );
            }
        }
        if ($transferArea !== '') {
            $availableVehiclesQuery->whereIn(
                DB::raw('UPPER(TRIM(lto_records.region))'),
                $this->workflow->areaAliases(RfpRates::canonicalArea($transferArea))
            );
        }
        if ($searchTerm !== '') {
            $availableVehiclesQuery->where(function (Builder $vq) use ($searchTerm) {
                $vq->where('lto_records.cs_no', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.brand', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.model', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.customer', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.engine_no', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.chassis_no', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.region', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.branch', 'like', "%{$searchTerm}%")
                    ->orWhere('lto_records.request_series_code', 'like', "%{$searchTerm}%");
            });
        }

        $sortBy = $request->input('sort_by');
        $sortOrder = strtolower((string) $request->input('sort_order')) === 'asc' ? 'asc' : 'desc';
        $allowedSortFields = array_keys(VehicleFields::tableDefinitions());
        $validSortBy = is_string($sortBy) && in_array($sortBy, $allowedSortFields, true) ? $sortBy : null;
        $perPage = in_array((int) $request->input('per_page'), [12, 25, 50, 100], true) ? (int) $request->input('per_page') : 25;
        $historyPage = null;
        $selectedTransferId = $request->input('selected_history') ?: $request->input('selected_incoming');

        if ($activeStatusFilter === 'available') {
            $vehiclesPageQuery = (clone $availableVehiclesQuery)->with($vehicleRelations);
            if ($validSortBy !== null) {
                $vehiclesPageQuery->orderBy("lto_records.{$validSortBy}", $sortOrder)->orderByDesc('lto_records.id');
            } else {
                $vehiclesPageQuery->latest('lto_records.created_at')->orderByDesc('lto_records.id');
            }
            $paginatedEntries = (clone $vehiclesPageQuery)->paginate($perPage);
            if ($selectedVehicleId && ! $request->has('page') && ! $paginatedEntries->getCollection()->contains('id', $selectedVehicleId)) {
                $position = $vehiclesPageQuery->toBase()->pluck('lto_records.id')->search($selectedVehicleId);
                if ($position !== false) {
                    $paginatedEntries = $vehiclesPageQuery->paginate($perPage, ['*'], 'page', intdiv($position, $perPage) + 1);
                }
            }
            $paginatedEntries->setCollection(
                $paginatedEntries->getCollection()->map(fn (LtoRecord $vehicle) => [
                    'type' => 'vehicle',
                    'transfer' => null,
                    'vehicle' => $vehicle,
                ])
            );
        } elseif ($includeAvailableVehicles) {
            $untransferredAvailableQuery = (clone $availableVehiclesQuery)
                ->whereNotIn(
                    'lto_records.id',
                    (clone $outgoingQuery)
                        ->whereNotNull('area_transfer_requests.lto_record_id')
                        ->select('area_transfer_requests.lto_record_id')
                );

            $sortSelect = $validSortBy !== null ? ", lto_records.{$validSortBy} as sort_value" : '';

            $transferLeg = DB::table('area_transfer_requests')
                ->leftJoin('lto_records', 'lto_records.id', '=', 'area_transfer_requests.lto_record_id')
                ->whereIn('area_transfer_requests.id', (clone $outgoingQuery)->select('area_transfer_requests.id'))
                ->selectRaw("'transfer' as entry_type, area_transfer_requests.id as transfer_id, area_transfer_requests.lto_record_id as lto_record_id, area_transfer_requests.created_at as sort_created_at, area_transfer_requests.id as sort_id, 0 as entry_rank{$sortSelect}");

            $vehicleLeg = DB::table('lto_records')
                ->whereIn('lto_records.id', $untransferredAvailableQuery->select('lto_records.id'))
                ->selectRaw("'vehicle' as entry_type, NULL as transfer_id, lto_records.id as lto_record_id, lto_records.created_at as sort_created_at, lto_records.id as sort_id, 1 as entry_rank{$sortSelect}");

            $combinedBase = DB::query()->fromSub($transferLeg->unionAll($vehicleLeg), 'transfer_entries');

            if ($selectedTransferId && ! $request->has('page') && $validSortBy === null) {
                $selected = (clone $outgoingQuery)->find((int) $selectedTransferId);
                if ($selected) {
                    $selectedTimestamp = $selected->getRawOriginal('created_at') ?? $selected->created_at?->format('Y-m-d H:i:s');
                    $newerCount = (clone $combinedBase)->where(function ($rows) use ($selectedTimestamp, $selected) {
                        $rows->where('sort_created_at', '>', $selectedTimestamp)
                            ->orWhere(function ($ties) use ($selectedTimestamp, $selected) {
                                $ties->where('sort_created_at', $selectedTimestamp)
                                    ->where('entry_rank', 0)
                                    ->where('sort_id', '>', $selected->id);
                            });
                    })->count();
                    $historyPage = intdiv($newerCount, $perPage) + 1;
                }
            }

            if ($validSortBy !== null) {
                $combinedBase->orderBy('sort_value', $sortOrder)->orderBy('entry_rank')->orderByDesc('sort_id');
            } else {
                $combinedBase->orderByDesc('sort_created_at')->orderBy('entry_rank')->orderByDesc('sort_id');
            }

            $paginatedEntries = $combinedBase->paginate($perPage, ['*'], 'page', $historyPage);
            $pageItems = $paginatedEntries->getCollection();
            $pageTransferIds = $pageItems->where('entry_type', 'transfer')->pluck('transfer_id')->filter()->map(fn ($id) => (int) $id)->all();
            $pageVehicleIds = $pageItems->where('entry_type', 'vehicle')->pluck('lto_record_id')->filter()->map(fn ($id) => (int) $id)->all();

            $loadedTransfers = $pageTransferIds !== []
                ? AreaTransferRequest::whereKey($pageTransferIds)->with($transferRelations)->get()->keyBy('id')
                : collect();
            $loadedVehicles = $pageVehicleIds !== []
                ? LtoRecord::whereKey($pageVehicleIds)->with($vehicleRelations)->get()->keyBy('id')
                : collect();

            $paginatedEntries->setCollection(
                $pageItems->map(function ($row) use ($loadedTransfers, $loadedVehicles) {
                    if ($row->entry_type === 'transfer') {
                        $transfer = $loadedTransfers->get((int) $row->transfer_id);

                        return $transfer ? [
                            'type' => 'transfer',
                            'transfer' => $transfer,
                            'vehicle' => $transfer->vehicle,
                        ] : null;
                    }

                    $vehicle = $loadedVehicles->get((int) $row->lto_record_id);

                    return $vehicle ? [
                        'type' => 'vehicle',
                        'transfer' => null,
                        'vehicle' => $vehicle,
                    ] : null;
                })->filter()->values()
            );
        } else {
            if ($selectedTransferId && ! $request->has('page') && $validSortBy === null) {
                $selected = (clone $outgoingQuery)->find((int) $selectedTransferId);
                if ($selected) {
                    $newerCount = (clone $outgoingQuery)->where(fn (Builder $rows) => $rows
                        ->where('created_at', '>', $selected->created_at)
                        ->orWhere(fn (Builder $ties) => $ties->where('created_at', $selected->created_at)->where('id', '>', $selected->id)))
                        ->count();
                    $historyPage = intdiv($newerCount, $perPage) + 1;
                }
            }

            $transfersPageQuery = (clone $outgoingQuery)->with($transferRelations);
            if ($validSortBy !== null) {
                $transfersPageQuery->orderBy(
                    LtoRecord::select($validSortBy)
                        ->whereColumn('lto_records.id', 'area_transfer_requests.lto_record_id')
                        ->limit(1),
                    $sortOrder
                )->orderByDesc('area_transfer_requests.id');
            } else {
                $transfersPageQuery->latest()->orderByDesc('id');
            }

            $paginatedEntries = $transfersPageQuery->paginate($perPage, ['*'], 'page', $historyPage);
            $paginatedEntries->setCollection(
                $paginatedEntries->getCollection()->map(fn (AreaTransferRequest $transfer) => [
                    'type' => 'transfer',
                    'transfer' => $transfer,
                    'vehicle' => $transfer->vehicle,
                ])
            );
        }

        $transferEntries = $paginatedEntries;
        $historyTransferModels = $transferEntries->getCollection()
            ->pluck('transfer')
            ->filter()
            ->values();
        $historyTransfers = (new \Illuminate\Pagination\LengthAwarePaginator(
            $historyTransferModels,
            $transferEntries->total(),
            $transferEntries->perPage(),
            $transferEntries->currentPage(),
            ['path' => \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page']
        ))->withQueryString();
        $outgoingTransfers = $historyTransfers;

        $pageRecordIds = $transferEntries->getCollection()
            ->map(fn (array $entry) => $entry['vehicle']?->id)
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $editableVehicleIds = ($user->can('manage-vehicle-records') && $pageRecordIds !== [])
            ? $this->workflow->visibleRecords($user)
                ->whereKey($pageRecordIds)
                ->withoutPendingTransfer()
                ->pluck('lto_records.id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $transferableVehicleIds = [];
        $autoFilterTransferVehicleIds = [];
        if ($user->can('request-area-transfers') && $pageRecordIds !== []) {
            $pageTransferableQuery = $this->workflow->visibleRecordsForTransferRetry($user)
                ->whereKey($pageRecordIds)
                ->unprocessedForTransfer(allowRejected: true);
            if (! $isGlobalUser) {
                if ($accessibleAreas === []) {
                    $pageTransferableQuery->whereRaw('1 = 0');
                } else {
                    $pageTransferableQuery->whereIn(
                        DB::raw('UPPER(TRIM(lto_records.region))'),
                        $this->workflow->areasAliases($accessibleAreas)
                    );
                }
            }
            $transferableVehicleIds = $pageTransferableQuery
                ->pluck('lto_records.id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($activeStatusFilter === 'all' && $includeAvailableVehicles && $transferableVehicleIds !== []) {
                // A search can match the transfer history without matching the vehicle.
                $autoFilterTransferVehicleIds = (clone $availableVehiclesQuery)
                    ->whereKey($transferableVehicleIds)
                    ->pluck('lto_records.id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }
        }

        $regions = User::getRegions();
        $assignees = $user->can('transfer-area-requests') ? $this->assignments->assignees($user) : collect();
        $returnAcceptableTransferIds = $transferEntries->getCollection()
            ->pluck('transfer')
            ->filter(fn ($transfer) => $transfer instanceof AreaTransferRequest && $transfer->canAcceptReturnBy($user))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $hasAnyReturnAcceptableTransfers = $user->can('finish-lto-requests')
            && ($returnAcceptableTransferIds !== []
                || $this->workflow->incomingReturnTransfers($user)->exists());
        $incomingAcceptableTransferIds = $transferEntries->getCollection()
            ->pluck('transfer')
            ->filter(fn ($transfer) => $transfer instanceof AreaTransferRequest && $transfer->canBeDecidedBy($user))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $hasAnyIncomingAcceptableTransfers = $user->can('transfer-area-requests')
            && ($incomingAcceptableTransferIds !== []
                || $this->workflow->incomingTransfers($user)
                    ->where('requested_by', '!=', $user->id)
                    ->exists());
        $incomingBatchCandidates = $this->workflow->incomingTransfers($user)
            ->where('requested_by', '!=', $user->id)
            ->get(['id', 'request_series_code', 'to_area']);
        $incomingBatchGroups = [];
        foreach ($incomingBatchCandidates as $incomingCandidate) {
            $seriesCode = strtoupper(trim((string) $incomingCandidate->request_series_code));
            if ($seriesCode === '') {
                continue;
            }
            $groupKey = $seriesCode.'|'.RfpRates::canonicalArea((string) $incomingCandidate->to_area);
            $incomingBatchGroups[$groupKey] = ($incomingBatchGroups[$groupKey] ?? 0) + 1;
        }
        $hasAnyIncomingBatchTransfers = collect($incomingBatchGroups)->contains(fn (int $count) => $count > 1);

        return view('transfers.index', compact(
            'transferEntries', 'outgoingTransfers', 'historyTransfers', 'editableVehicleIds', 'transferableVehicleIds',
            'returnAcceptableTransferIds', 'hasAnyReturnAcceptableTransfers',
            'incomingAcceptableTransferIds', 'hasAnyIncomingAcceptableTransfers',
            'hasAnyIncomingBatchTransfers',
            'regions', 'assignees', 'transferType', 'transferArea', 'activeStatusFilter', 'autoFilterTransferVehicleIds'
        ));
    }

    private function latestVisibleTransfers(User $user, string $tab = 'all'): Builder
    {
        $base = $this->workflow->visibleTransfers($user, $tab);

        return (clone $base)->where(function (Builder $latest) use ($base) {
            $latest->whereIn(
                'area_transfer_requests.id',
                (clone $base)
                    ->whereNotNull('area_transfer_requests.lto_record_id')
                    ->selectRaw('MAX(area_transfer_requests.id)')
                    ->groupBy('area_transfer_requests.lto_record_id')
            )->orWhereIn(
                'area_transfer_requests.id',
                (clone $base)
                    ->whereNull('area_transfer_requests.lto_record_id')
                    ->whereNotNull('area_transfer_requests.payment_request_id')
                    ->selectRaw('MAX(area_transfer_requests.id)')
                    ->groupBy('area_transfer_requests.payment_request_id')
            )->orWhere(fn (Builder $orphan) => $orphan
                ->whereNull('area_transfer_requests.lto_record_id')
                ->whereNull('area_transfer_requests.payment_request_id'));
        });
    }

    private function applyTransferFilters(
        Builder $query,
        User $user,
        string $transferType,
        string $transferArea,
        string $statusFilter,
        string $legacyFromArea = '',
        string $legacyToArea = '',
    ): void {
        $accessibleAreas = $user->accessibleAreas();
        $isGlobalUser = ($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess();
        if (! $isGlobalUser && $accessibleAreas === []) {
            $query->whereRaw('1 = 0');

            return;
        }
        $userAliases = $accessibleAreas !== [] ? $this->workflow->areasAliases($accessibleAreas) : [];
        $areaAliases = $transferArea !== '' ? $this->workflow->areaAliases(RfpRates::canonicalArea($transferArea)) : [];

        $signedReturnForm = fn (Builder $form) => $form
            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
            ->where('customer_transmittals.status', CustomerTransmittal::STATUS_TRANSMITTED)
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');

        if (! $isGlobalUser) {
            if ($transferType === 'in') {
                $query->where(function (Builder $incoming) use ($userAliases, $areaAliases, $signedReturnForm) {
                    $incoming->where(function (Builder $normalIn) use ($userAliases, $areaAliases) {
                        $normalIn->whereIn('to_area', $userAliases);
                        if ($areaAliases !== []) {
                            $normalIn->whereIn('from_area', $areaAliases);
                        }
                    })->orWhere(function (Builder $returnedIn) use ($userAliases, $areaAliases, $signedReturnForm) {
                        $returnedIn->whereIn('from_area', $userAliases)
                            ->where('status', AreaTransferRequest::STATUS_ACCEPTED)
                            ->where(fn (Builder $hasSigned) => $hasSigned
                                ->whereHas('returnTransmittals', $signedReturnForm)
                                ->orWhereHas('returnTransmittal', $signedReturnForm));
                        if ($areaAliases !== []) {
                            $returnedIn->whereIn('to_area', $areaAliases);
                        }
                    });
                });
            } elseif ($transferType === 'out') {
                $query->whereIn('from_area', $userAliases);
                if ($areaAliases !== []) {
                    $query->whereIn('to_area', $areaAliases);
                }
            } elseif ($areaAliases !== []) {
                $query->where(fn (Builder $q) => $q->whereIn('from_area', $areaAliases)->orWhereIn('to_area', $areaAliases));
            }
        } else {
            if ($transferType === 'in' && $areaAliases !== []) {
                $query->where(function (Builder $incoming) use ($areaAliases, $signedReturnForm) {
                    $incoming->whereIn('to_area', $areaAliases)
                        ->orWhere(fn (Builder $returnedIn) => $returnedIn
                            ->whereIn('from_area', $areaAliases)
                            ->where('status', AreaTransferRequest::STATUS_ACCEPTED)
                            ->where(fn (Builder $hasSigned) => $hasSigned
                                ->whereHas('returnTransmittals', $signedReturnForm)
                                ->orWhereHas('returnTransmittal', $signedReturnForm)));
                });
            } elseif ($transferType === 'out' && $areaAliases !== []) {
                $query->whereIn('from_area', $areaAliases);
            } elseif ($areaAliases !== []) {
                $query->where(fn (Builder $q) => $q->whereIn('from_area', $areaAliases)->orWhereIn('to_area', $areaAliases));
            }
        }

        if ($transferType === '' && $transferArea === '') {
            if ($legacyFromArea !== '') {
                $query->whereIn('from_area', $this->workflow->areaAliases(RfpRates::canonicalArea($legacyFromArea)));
            }
            if ($legacyToArea !== '') {
                $query->whereIn('to_area', $this->workflow->areaAliases(RfpRates::canonicalArea($legacyToArea)));
            }
        }

        if ($transferType === 'in') {
            $query->where('status', '!=', AreaTransferRequest::STATUS_CANCELLED);
        }

        if ($statusFilter !== '' && $statusFilter !== 'all') {
            if (in_array($statusFilter, ['awaiting-approval', 'incoming'], true)) {
                $query->where(function (Builder $awaiting) use ($isGlobalUser, $userAliases, $transferType, $signedReturnForm) {
                    $awaiting->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL);
                    if ($transferType !== 'out') {
                        $awaiting->orWhere(function (Builder $awaitingReturn) use ($isGlobalUser, $userAliases, $signedReturnForm) {
                            $awaitingReturn->where('status', AreaTransferRequest::STATUS_ACCEPTED)
                                ->whereNull('return_accepted_at')
                                ->where(fn (Builder $hasSigned) => $hasSigned
                                    ->whereHas('returnTransmittals', $signedReturnForm)
                                    ->orWhereHas('returnTransmittal', $signedReturnForm));
                            if (! $isGlobalUser) {
                                $awaitingReturn->whereIn('from_area', $userAliases);
                            }
                        });
                    }
                });
            } else {
                $mappedStatus = match ($statusFilter) {
                    'accepted', 'transferred' => AreaTransferRequest::STATUS_ACCEPTED,
                    'rejected' => AreaTransferRequest::STATUS_REJECTED,
                    'canceled', 'cancelled' => AreaTransferRequest::STATUS_CANCELLED,
                    default => null,
                };
                if ($mappedStatus !== null) {
                    $query->where('status', $mappedStatus);
                }
            }
        }
    }

    public function show(Request $request, AreaTransferRequest $transfer)
    {
        $user = $request->user();
        abort_unless($user->can('view-area-transfers'), 403);
        $transfer = $this->workflow->visibleTransfers($user)->findOrFail($transfer->id);

        $record = UnifiedShowUrl::resolveRecordForTransfer($transfer);
        if ($record !== null) {
            $params = NavigationContext::queryParams($request, $user);
            if (! isset($params['from'])) {
                $params['from'] = NavigationContext::TRANSFERS;
            }
            if ($request->boolean('modal')) {
                $params['modal'] = 1;
            }
            if ($request->filled('accept_mode')) {
                $params['accept_mode'] = (string) $request->query('accept_mode');
            }
            if ($request->filled('selected_transfer_ids')) {
                $params['selected_transfer_ids'] = (string) $request->query('selected_transfer_ids');
            }

            return redirect(UnifiedShowUrl::forTransfer($transfer, $record, $user, $params));
        }

        $transferSection = app(\App\Services\UnifiedShowData::class)->transferSectionData($transfer, $user);

        return view('lto.show', [
            ...$transferSection,
            'record' => null,
            'activeSection' => 'transfer',
            'requestedSection' => 'transfer',
            'transferSection' => $transferSection,
        ]);
    }

    public function export(Request $request)
    {
        abort_unless($request->user()->can('view-area-transfers'), 403);
        $validated = $request->validate([
            'tab' => ['nullable', Rule::in(['incoming', 'history'])],
            'transfer_type' => ['nullable', Rule::in(['in', 'out'])],
            'transfer_area' => 'nullable|string|max:80',
            'status' => ['nullable', Rule::in(['all', 'available', 'incoming', 'accepted', 'transferred', 'rejected', 'canceled', 'cancelled', 'awaiting-approval'])],
            'search' => 'nullable|string|max:255',
        ]);
        $statusFilter = strtolower((string) ($validated['status'] ?? ''));
        $transferType = strtolower((string) ($validated['transfer_type'] ?? ''));
        if ($transferType === 'in' && in_array($statusFilter, ['canceled', 'cancelled'], true)) {
            $statusFilter = '';
        }
        $transferArea = trim((string) ($validated['transfer_area'] ?? ''));
        $usesCorrelatedFilters = $transferType !== '' || $transferArea !== '';

        if ($usesCorrelatedFilters) {
            $tab = 'history';
            $query = $this->workflow->visibleTransfers($request->user(), 'all')
                ->with(['vehicle', 'paymentRequest', 'requestedBy', 'respondedBy']);
            $this->applyTransferFilters($query, $request->user(), $transferType, $transferArea, $statusFilter);
        } else {
            $tab = $statusFilter === 'incoming' ? 'incoming' : ($validated['tab'] ?? 'history');
            $query = $this->workflow->visibleTransfers($request->user(), $tab)
                ->with(['vehicle', 'paymentRequest', 'requestedBy', 'respondedBy']);
            if ($tab === 'history' && $statusFilter !== '' && ! in_array($statusFilter, ['all', 'incoming'], true)) {
                $this->applyTransferFilters($query, $request->user(), '', '', $statusFilter);
            }
        }

        $search = strtolower(trim($validated['search'] ?? ''));
        $transfers = $query->latest()->get()
            ->filter(fn (AreaTransferRequest $transfer) => $search === '' || str_contains($transfer->searchIndex($tab), $search))
            ->values();

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle($tab === 'incoming' ? 'Incoming Requests' : 'Transfer History');
        $sheet->fromArray([
            'Transfer ID', 'Transfer Type', 'CS No.', 'Brand', 'Model', 'Customer', 'RFP Number',
            'Current Series Code', 'Destination Series Code', 'From Area', 'To Area', 'Status',
            'Requested At', 'Requested By', 'Responded At', 'Reviewed By', 'Transfer Notes', 'Response Notes',
        ], null, 'A1');

        foreach ($transfers as $row => $transfer) {
            $vehicle = $transfer->vehicle;
            $rfp = $transfer->paymentRequest;
            $values = [
                $transfer->id,
                $rfp ? 'RFP' : 'Vehicle',
                $vehicle?->cs_no,
                $vehicle?->brand ?? $rfp?->brand,
                $vehicle?->model,
                $vehicle?->customer,
                $rfp?->rfp_number,
                $vehicle?->request_series_code ?? $rfp?->request_series_code,
                $transfer->request_series_code,
                $transfer->from_area,
                $transfer->to_area,
                $transfer->isAccepted() ? 'Transferred' : $transfer->status,
                $transfer->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
                $transfer->requestedBy?->name,
                $transfer->responded_at?->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
                $transfer->respondedBy?->name,
                $transfer->transfer_notes,
                $transfer->response_notes,
            ];
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $row + 2], (string) ($value ?? ''), DataType::TYPE_STRING);
            }
        }

        (new ExcelTheme)->apply($sheet, $transfers->count() + 1, [
            'A' => 14, 'B' => 16, 'C' => 20, 'D' => 18, 'E' => 24, 'F' => 30,
            'G' => 24, 'H' => 26, 'I' => 26, 'J' => 22, 'K' => 22, 'L' => 22,
            'M' => 22, 'N' => 26, 'O' => 22, 'P' => 26, 'Q' => 45, 'R' => 45,
        ], 'Area Transfer Export');
        if ($transfers->isNotEmpty()) {
            $sheet->getStyle('Q2:R'.($transfers->count() + 1))->getAlignment()->setWrapText(true);
        }
        $writer = new Xlsx($book);
        $filename = ExportFilename::make($tab === 'incoming' ? 'Incoming_Transfers' : 'Transfer_History', $request->user());

        return response()->streamDownload(function () use ($writer, $book) {
            try {
                $writer->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function suggestSeries(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('prepare-area-transfer-series'), 403);

        $brand = (string) $request->input('brand', 'HONDA');
        $toArea = (string) $request->input('to_area');
        $vehicleId = $request->input('vehicle_id') ? (int) $request->input('vehicle_id') : null;
        $rfpId = $request->input('payment_request_id') ? (int) $request->input('payment_request_id') : null;
        $transferId = $request->input('transfer_id') ? (int) $request->input('transfer_id') : null;

        if (! $toArea) {
            return response()->json([
                'series_code' => '',
                'is_duplicate' => false,
                'suggested_code' => '',
            ]);
        }

        $canonicalArea = RfpRates::canonicalArea($toArea);
        $code = RfpSeries::code($brand, $canonicalArea, reserve: false);
        $duplicate = RfpSeries::findDuplicate($code, $vehicleId, $rfpId, $transferId);
        $suggestedCode = $duplicate ? RfpSeries::nextAvailable($brand, $canonicalArea, excludeVehicleId: $vehicleId, excludeRfpId: $rfpId, excludeTransferId: $transferId) : $code;

        return response()->json([
            'series_code' => $code,
            'is_duplicate' => $duplicate !== null,
            'duplicate_info' => $duplicate,
            'suggested_code' => $suggestedCode,
            'canonical_area' => $canonicalArea,
        ]);
    }

    public function checkSeries(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('prepare-area-transfer-series'), 403);

        $code = trim((string) $request->input('code'));
        $brand = (string) $request->input('brand', 'HONDA');
        $toArea = (string) $request->input('to_area', 'NCR');
        $vehicleId = $request->input('vehicle_id') ? (int) $request->input('vehicle_id') : null;
        $rfpId = $request->input('payment_request_id') ? (int) $request->input('payment_request_id') : null;
        $transferId = $request->input('transfer_id') ? (int) $request->input('transfer_id') : null;

        if ($code === '') {
            return response()->json([
                'is_duplicate' => false,
                'suggested_code' => '',
            ]);
        }

        $canonicalArea = RfpRates::canonicalArea($toArea);
        $duplicate = RfpSeries::findDuplicate($code, $vehicleId, $rfpId, $transferId);
        $nextAvailable = RfpSeries::nextAvailable($brand, $canonicalArea, excludeVehicleId: $vehicleId, excludeRfpId: $rfpId, excludeTransferId: $transferId);

        return response()->json([
            'is_duplicate' => $duplicate !== null,
            'duplicate_info' => $duplicate,
            'suggested_code' => $nextAvailable,
            'current_code' => $code,
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('request-area-transfers'), 403);

        $validated = $request->validate([
            'target_type' => ['required', Rule::in(['vehicle', 'payment_request'])],
            'target_id' => 'nullable|integer',
            'record_ids' => 'nullable|array',
            'record_ids.*' => 'required|integer',
            'to_area' => ['required', 'string', Rule::in(User::getRegions())],
            'request_series_code' => 'nullable|string|max:100',
            'transfer_notes' => 'nullable|string|max:1000',
            'auto_assign_duplicate' => 'nullable|boolean',
            'documents' => ['nullable', 'array', 'max:'.AreaTransferDocument::MAX_FILES],
            'documents.*' => ['required', 'file', 'mimes:'.implode(',', AreaTransferDocument::EXTENSIONS), 'max:'.AreaTransferDocument::MAX_SIZE_KB],
        ], [
            'documents.max' => 'You may upload up to 10 documents per transfer.',
            'documents.*.mimes' => 'Each transfer document must be a PDF, JPG, PNG, Word, or Excel file.',
            'documents.*.max' => 'Each transfer document must be 10 MB or smaller.',
        ]);

        $destArea = RfpRates::canonicalArea($validated['to_area']);

        if ($validated['target_type'] === 'vehicle') {
            $rawIds = $request->filled('record_ids')
                ? (array) $request->input('record_ids')
                : (array) ($validated['target_id'] ?? []);
            $targetIds = array_values(array_unique(array_filter(array_map('intval', $rawIds))));

            if (empty($targetIds)) {
                return back()->with('error', 'Select at least one vehicle to transfer.');
            }

            $vehicleQuery = $this->workflow->visibleRecordsForTransferRetry($user);
            $records = $vehicleQuery->whereIn('id', $targetIds)->get();
            if ($records->isEmpty() || $records->count() !== count($targetIds)) {
                abort(404);
            }

            $fallbackArea = $user->assignedArea() ?: ($user->accessibleAreas()[0] ?? 'NCR');
            foreach ($records as $record) {
                $fromArea = RfpRates::canonicalArea($record->region ?: $fallbackArea);
                if (! $user->hasAllAreaAccess() && ! $user->canAccessArea($fromArea)) {
                    abort(403);
                }
                if ($fromArea === $destArea) {
                    return back()->with('error', "Destination area must be different from current area ({$fromArea}).");
                }
                $latestTransfer = $record->latestTransferRequest;
                $canStartNewTransferAfterRejection = $latestTransfer?->canRequestAnotherTransferBy($user) ?? false;
                if ($record->isAwaitingTransfer() && ! $canStartNewTransferAfterRejection) {
                    $ongoing = $record->unresolvedTransferRequest();
                    $redirect = $ongoing
                        ? redirect(UnifiedShowUrl::forTransfer($ongoing, $record, $user, ['from' => NavigationContext::TRANSFERS], $ongoing->isRejected() ? '#transfer-reason' : '#section-transfer'))
                        : back();
                    return $redirect->with('error', "Vehicle {$record->cs_no} has a transfer that is still awaiting resolution. Refresh the transfer list before starting another request.");
                }
                if (! $record->isUnprocessedForTransfer($canStartNewTransferAfterRejection)
                    || (! $canStartNewTransferAfterRejection && strtoupper(trim((string) $this->workflow->vehicleDisplayStatus($record, $user))) !== 'FOR REQUEST')) {
                    return back()->with('error', "Vehicle {$record->cs_no} cannot be transferred. Only unprocessed vehicles can be transferred.");
                }
            }

            $firstRecord = $records->first();
            $brand = $firstRecord->brand ?: 'HONDA';
            $requestedSeriesCode = trim((string) ($validated['request_series_code'] ?? ''));
            $files = $validated['documents'] ?? [];
            $duplicateError = null;
            $seriesCode = '';
            $createdTransferIds = [];
            $beforeVehicles = [];

            DB::transaction(function () use ($records, $targetIds, $firstRecord, $brand, $destArea, $requestedSeriesCode, $request, $user, $validated, $files, &$duplicateError, &$seriesCode, &$createdTransferIds, &$beforeVehicles) {
                RfpSeries::lockScope($brand, $destArea);
                $records = LtoRecord::query()->whereKey($records->modelKeys())
                    ->with(['activeTransferRequest', 'latestTransferRequest'])
                    ->orderBy('id')->lockForUpdate()->get();
                if ($records->count() !== count($targetIds)) {
                    throw ValidationException::withMessages(['record_ids' => 'One or more vehicles are no longer available for transfer. Refresh the vehicle list.']);
                }
                foreach ($records as $record) {
                    $latestTransfer = $record->latestTransferRequest;
                    $canStartNewTransferAfterRejection = $latestTransfer?->canRequestAnotherTransferBy($user) ?? false;
                    $fromArea = RfpRates::canonicalArea((string) $record->region);
                    if ($fromArea === $destArea
                        || ($record->isAwaitingTransfer() && ! $canStartNewTransferAfterRejection)
                        || ! $record->isUnprocessedForTransfer($canStartNewTransferAfterRejection)
                        || (! $canStartNewTransferAfterRejection && strtoupper(trim((string) $this->workflow->vehicleDisplayStatus($record, $user))) !== 'FOR REQUEST')) {
                        throw ValidationException::withMessages(['record_ids' => "Vehicle {$record->cs_no} is no longer available for this transfer. Refresh the vehicle list."]);
                    }
                }
                $firstRecord = $records->first();
                $brand = $firstRecord->brand ?: 'HONDA';

                $seriesCode = $requestedSeriesCode;
                if ($seriesCode === '') {
                    $seriesCode = RfpSeries::code($brand, $destArea);
                    if (RfpSeries::findDuplicate($seriesCode, excludeVehicleId: $firstRecord->id)) {
                        $seriesCode = RfpSeries::nextAvailable($brand, $destArea, excludeVehicleId: $firstRecord->id);
                    }
                } else {
                    $duplicate = RfpSeries::findDuplicate($seriesCode, excludeVehicleId: $firstRecord->id);
                    if ($duplicate) {
                        if ($request->boolean('auto_assign_duplicate')) {
                            $seriesCode = RfpSeries::nextAvailable($brand, $destArea, excludeVehicleId: $firstRecord->id);
                        } else {
                            $suggested = RfpSeries::nextAvailable($brand, $destArea, excludeVehicleId: $firstRecord->id);
                            $duplicateError = [
                                'code' => $seriesCode,
                                'suggested' => $suggested,
                                'message' => "Request series code '{$seriesCode}' is already in use ({$duplicate['description']}).",
                            ];

                            return;
                        }
                    }
                }

                $sharedDocuments = [];
                $fallbackArea = $user->assignedArea() ?: ($user->accessibleAreas()[0] ?? 'NCR');
                foreach ($records as $index => $record) {
                    $beforeVehicles[$record->id] = $record->only(['transfer_status', 'transfer_from_area', 'transfer_to_area']);
                    $fromArea = RfpRates::canonicalArea($record->region ?: $fallbackArea);
                    $transfer = $this->submission->create([
                        'lto_record_id' => $record->id,
                        'from_area' => $fromArea,
                        'to_area' => $destArea,
                        'request_series_code' => $seriesCode,
                        'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                        'requested_by' => $user->id,
                        'transfer_notes' => $validated['transfer_notes'] ?? null,
                    ], $index === 0 ? $files : [], function () use ($record, $fromArea, $destArea) {
                        $record->update([
                            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                            'transfer_from_area' => $fromArea,
                            'transfer_to_area' => $destArea,
                        ]);
                    }, $sharedDocuments);
                    $createdTransferIds[] = $transfer->id;

                    if ($index === 0 && $files !== []) {
                        $sharedDocuments = $transfer->documents;
                    }
                }
            }, RfpSeries::TRANSACTION_ATTEMPTS);

            if ($duplicateError !== null) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'error' => 'duplicate_series',
                        'message' => $duplicateError['message'],
                        'suggested_code' => $duplicateError['suggested'],
                    ], 422);
                }

                return back()->withInput()->with('duplicate_series_error', $duplicateError);
            }

            $csList = $records->pluck('cs_no')->join(', ');
            \App\Services\UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.created',
                description: "Requested area transfer to {$destArea} ({$seriesCode}) for vehicle(s): {$csList}.",
                subject: $firstRecord,
                subjectLabel: $seriesCode ?: $csList,
                beforeState: ['vehicles' => $beforeVehicles],
                afterState: ['transfer_ids' => $createdTransferIds, 'to_area' => $destArea, 'series' => $seriesCode],
                undoHandler: 'undo_transfer_created',
                undoPayload: ['transfer_ids' => $createdTransferIds, 'vehicles' => $beforeVehicles],
                actor: $user,
                request: $request,
            );

            $successMsg = $records->count() === 1
                ? "Transfer of vehicle {$firstRecord->cs_no} to {$destArea} requested (Series: {$seriesCode}). Awaiting acceptance by {$destArea} supervisor."
                : "Transfer of {$records->count()} vehicles ({$csList}) to {$destArea} requested (Series: {$seriesCode}). Awaiting acceptance by {$destArea} supervisor.";

            return back()->with('success', $successMsg);
        }

        // Target is payment_request
        $rfpQuery = PaymentRequest::query();
        if ($user->isLTOStaff()) {
            $rfpQuery->where('requested_by', $user->id)->whereIn('from_region', $this->workflow->areasAliases($user->accessibleAreas()));
        } elseif ($user->isDealers()) {
            $rfpQuery = $this->workflow->visibleRequests($user);
        }
        $rfp = $rfpQuery->with('records')->findOrFail($validated['target_id']);
        $this->assertDealerRequestRecordsVisible($user, $rfp);

        return back()->with('error', 'Only unprocessed vehicles can be transferred. Vehicles already included in a payment request cannot be transferred.');
    }

    public function downloadDocument(Request $request, AreaTransferRequest $transfer, AreaTransferDocument $document)
    {
        return $this->documentResponse($request, $transfer, $document, false);
    }

    public function previewDocument(Request $request, AreaTransferRequest $transfer, AreaTransferDocument $document)
    {
        return $this->documentResponse($request, $transfer, $document, true);
    }

    private function documentResponse(Request $request, AreaTransferRequest $transfer, AreaTransferDocument $document, bool $preview)
    {
        $user = $request->user();
        abort_unless($user->can('view-area-transfers'), 403);
        abort_unless((int) $document->area_transfer_request_id === (int) $transfer->id, 404);
        $isGlobalUser = ($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess();
        $canAccessFrom = $user->canAccessArea((string) $transfer->from_area);
        $canAccessTo = $user->canAccessArea((string) $transfer->to_area);
        abort_unless($isGlobalUser || $user->isCNC() || $canAccessFrom || $canAccessTo, 403);
        if (! $isGlobalUser && ! $user->isCNC()
            && $transfer->isCancelled()
            && ! $canAccessFrom) {
            abort(403);
        }
        if ($user->isLTOStaff() && $transfer->isAccepted()
            && $canAccessTo && ! $canAccessFrom) {
            abort_unless($this->workflow->visibleRecords($user)->whereKey($transfer->lto_record_id)->exists(), 403);
        }

        $storage = Storage::disk($document->disk);
        abort_unless($storage->exists($document->path), 404, 'This transfer document is unavailable.');
        if ($preview) {
            abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415,
                'Download this file to view it in Word or Excel.');

            return $storage->response($document->path, $document->original_name, [
                'Content-Type' => $document->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ], 'inline');
        }

        return $storage->download($document->path, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function updateDocuments(Request $request, AreaTransferRequest $transfer)
    {
        abort_unless($transfer->canBeResubmittedBy($request->user()), 403);
        $validated = $this->validateRejectedDocuments($request, $transfer);
        $existingDocIds = $transfer->documents()->pluck('id')->all();
        $beforeTransfer = $transfer->getAttributes();
        $this->submission->reviseRejected($transfer, $request->user(), $validated['documents'] ?? [], $validated['remove_documents'] ?? []);
        $addedDocIds = $transfer->documents()->whereNotIn('id', $existingDocIds)->pluck('id')->all();
        \App\Services\UserActivityLogger::record(
            module: 'Transfer',
            action: 'transfer.documents_updated',
            description: 'Updated attachments on transfer '.($transfer->request_series_code ?: "#{$transfer->id}").'.',
            subject: $transfer,
            subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
            beforeState: ['documents_count' => count($existingDocIds)],
            afterState: ['added_documents' => count($addedDocIds)],
            undoHandler: 'undo_transfer_state',
            undoPayload: [
                'transfer_id' => $transfer->id,
                'transfer_before' => $beforeTransfer,
                'added_document_ids' => $addedDocIds,
            ],
            actor: $request->user(),
            request: $request,
        );

        return redirect(UnifiedShowUrl::forTransfer($transfer, user: $request->user(), params: ['from' => NavigationContext::TRANSFERS], hash: '#transfer-attachments'))
            ->with('success', 'Transfer attachments saved. You can re-transfer this vehicle when it is ready.');
    }

    public function resubmit(Request $request, AreaTransferRequest $transfer)
    {
        abort_unless($transfer->canBeResubmittedBy($request->user()), 403);
        $validated = $this->validateRejectedDocuments($request, $transfer, true);
        $beforeTransfer = $transfer->getAttributes();
        $beforeRecord = $transfer->vehicle?->only(['transfer_status', 'transfer_from_area', 'transfer_to_area']);
        $retry = $this->submission->reviseRejected($transfer, $request->user(), $validated['documents'] ?? [], $validated['remove_documents'] ?? [], [
            'to_area' => RfpRates::canonicalArea($validated['to_area']),
            'transfer_notes' => $validated['transfer_notes'] ?? null,
        ]);
        \App\Services\UserActivityLogger::record(
            module: 'Transfer',
            action: 'transfer.resubmitted',
            description: "Resubmitted transfer #{$transfer->id} as #{$retry->id} to {$retry->to_area}.",
            subject: $retry,
            subjectLabel: $retry->request_series_code ?: "Transfer #{$retry->id}",
            beforeState: ['previous_transfer_id' => $transfer->id],
            afterState: ['retry_transfer_id' => $retry->id, 'to_area' => $retry->to_area],
            undoHandler: 'undo_transfer_state',
            undoPayload: [
                'transfer_id' => $transfer->id,
                'transfer_before' => $beforeTransfer,
                'record_id' => $transfer->lto_record_id,
                'record_before' => $beforeRecord,
                'created_retry_id' => $retry->id,
            ],
            actor: $request->user(),
            request: $request,
        );

        return redirect(UnifiedShowUrl::forTransfer($retry, user: $request->user(), params: ['from' => NavigationContext::TRANSFERS]))
            ->with('success', "Vehicle re-transferred to {$retry->to_area}. Awaiting acceptance by the destination supervisor.");
    }

    private function validateRejectedDocuments(Request $request, AreaTransferRequest $transfer, bool $resubmit = false): array
    {
        $rules = [
            'documents' => ['nullable', 'array', 'max:'.AreaTransferDocument::MAX_FILES],
            'documents.*' => ['required', 'file', 'mimes:'.implode(',', AreaTransferDocument::EXTENSIONS), 'max:'.AreaTransferDocument::MAX_SIZE_KB],
            'remove_documents' => ['prohibited'],
        ];
        if ($resubmit) {
            $rules['to_area'] = ['required', 'string', Rule::in(User::getRegions())];
            $rules['transfer_notes'] = 'required|string|max:1000';
        }

        return $request->validate($rules, [
            'documents.max' => 'You may attach up to 10 documents per transfer.',
            'documents.*.mimes' => 'Each transfer document must be a PDF, JPG, PNG, Word, or Excel file.',
            'documents.*.max' => 'Each transfer document must be 10 MB or smaller.',
            'remove_documents.prohibited' => 'Previously sent attachments must remain attached. Add the corrected files instead.',
            'transfer_notes.required' => 'Add new remarks explaining how this transfer has been corrected.',
        ]);
    }

    public function accept(Request $request, AreaTransferRequest $transfer)
    {
        $user = $request->user();
        $this->authorizeTransferUser($user);

        if ((int) $user->id === (int) $transfer->requested_by) {
            return back()->with('error', 'Only another LTO Supervisor from the destination area can accept this transfer request.');
        }

        $destArea = RfpRates::canonicalArea((string) $transfer->to_area);
        if ($destArea === '' || ! $user->canAccessArea($destArea)) {
            return back()->with('error', "Only an LTO Supervisor assigned to {$transfer->to_area} can accept this transfer request.");
        }

        if (! $transfer->isAwaitingApproval()) {
            return back()->with('error', 'This transfer request is no longer awaiting approval.');
        }

        if (! $transfer->canBeAccepted()) {
            return back()->with('error', 'Only unprocessed vehicles can be transferred. This unit has already entered processing.');
        }

        $validated = $request->validate([
            'response_notes' => 'nullable|string|max:1000',
            'assigned_to' => 'required|integer',
            'return_to' => ['nullable', Rule::in(['transfer'])],
            'accept_mode' => ['nullable', Rule::in(['individual', 'batch'])],
            'batch_transfer_ids' => ['nullable', 'array', 'max:200'],
            'batch_transfer_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ], ['assigned_to.required' => 'Choose an LTO Staff assignee before accepting this transfer.']);
        $assigneeId = (int) $validated['assigned_to'];
        $this->assignments->validateAssignee($assigneeId, $user, $destArea);

        $acceptMode = ($validated['accept_mode'] ?? 'individual') === 'batch' ? 'batch' : 'individual';
        $targetTransferIds = [(int) $transfer->id];
        if ($acceptMode === 'batch') {
            $requestedBatchIds = array_values(array_unique(array_filter(
                array_map('intval', $validated['batch_transfer_ids'] ?? []),
                fn (int $id) => $id > 0
            )));
            if ($requestedBatchIds !== []) {
                $targetTransferIds = array_values(array_unique(array_merge([$transfer->id], $requestedBatchIds)));
            } elseif (filled($transfer->request_series_code)) {
                $siblingIds = $this->workflow->visibleTransfers($user, 'all')
                    ->where('request_series_code', $transfer->request_series_code)
                    ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                    ->with('vehicle')
                    ->get()
                    ->filter(fn (AreaTransferRequest $candidate) => RfpRates::canonicalArea((string) $candidate->to_area) === $destArea
                        && $candidate->canBeDecidedBy($user)
                        && $candidate->canBeAccepted())
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $targetTransferIds = array_values(array_unique(array_merge([$transfer->id], $siblingIds)));
            }
            sort($targetTransferIds);
        }

        $acceptedLogItems = [];
        DB::transaction(function () use ($targetTransferIds, $user, $destArea, $validated, $assigneeId, &$acceptedLogItems) {
            $lockedTransfers = AreaTransferRequest::query()
                ->whereKey($targetTransferIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lockedTransfers->count() !== count($targetTransferIds)) {
                throw ValidationException::withMessages(['transfer' => 'One or more transfers in this batch are no longer available. Refresh the page before trying again.']);
            }

            $vehicleIds = $lockedTransfers->pluck('lto_record_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $lockedVehicles = $vehicleIds !== []
                ? LtoRecord::query()->whereKey($vehicleIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $lockedTransfers->load(['paymentRequest.records']);

            foreach ($lockedTransfers as $item) {
                if ($item->lto_record_id) {
                    $vehicle = $lockedVehicles->get((int) $item->lto_record_id);
                    if (! $vehicle) {
                        throw ValidationException::withMessages(['transfer' => 'A vehicle in this batch could not be found. Refresh the page before trying again.']);
                    }
                    $item->setRelation('vehicle', $vehicle);
                }

                $itemDestArea = RfpRates::canonicalArea((string) $item->to_area);
                if ($itemDestArea !== $destArea || ! $item->canBeAccepted() || ! $item->canBeDecidedBy($user)) {
                    throw ValidationException::withMessages(['transfer' => 'This transfer has changed or its vehicle has entered processing. Refresh the page before trying again.']);
                }
            }

            $this->assignments->validateAssignee($assigneeId, $user, $destArea);
            $rates = RfpRates::forArea($destArea);
            $today = now('Asia/Manila')->toDateString();
            $now = now();
            $seriesByBrand = [];

            foreach ($lockedTransfers as $item) {
                $beforeAcceptTransfer = $item->getAttributes();
                $beforeAcceptRecord = $item->vehicle?->getAttributes();
                $brand = $item->vehicle?->brand ?: 'HONDA';
                $brandKey = strtoupper(trim($brand));
                $finalSeriesCode = $seriesByBrand[$brandKey] ??= RfpSeries::reserveCode(
                    null,
                    $brand,
                    $destArea,
                    $today,
                );
                $beforeAcceptance = $item->vehicle?->only(AdminTransferUndo::SNAPSHOT_FIELDS);
                $beforeTransferSeries = $item->request_series_code;
                $item->update([
                    'status' => AreaTransferRequest::STATUS_ACCEPTED,
                    'request_series_code' => $finalSeriesCode,
                    'responded_by' => $user->id,
                    'responded_at' => $now,
                    'response_notes' => $validated['response_notes'] ?? null,
                ]);

                if ($item->vehicle) {
                    $vehicle = $item->vehicle;
                    $vehicle->update([
                        'region' => $destArea,
                        'branch' => $destArea,
                        // The receiving region must submit its own registration RFP after acceptance.
                        'status' => 'For Request',
                        'request_series_code' => $finalSeriesCode,
                        'lto_fee' => $rates['lto_fee'] ?? $vehicle->lto_fee,
                        'pnp_fee' => $rates['pnp_fee'] ?? $vehicle->pnp_fee,
                        'misc_fee' => $rates['misc_fee'] ?? $vehicle->misc_fee,
                        'total_fee' => ($rates['lto_fee'] ?? $vehicle->lto_fee) + ($rates['pnp_fee'] ?? $vehicle->pnp_fee) + ($rates['misc_fee'] ?? $vehicle->misc_fee),
                        'check_pay_to' => $rates['payee'] ?? $vehicle->check_pay_to,
                        'transfer_status' => 'Transferred',
                        'transfer_from_area' => $item->from_area,
                        'transfer_to_area' => $item->to_area,
                        'transferred_at' => $now,
                    ]);
                    $item->update(['undo_snapshot' => [
                        'before' => $beforeAcceptance,
                        'after' => $vehicle->fresh()->only(AdminTransferUndo::SNAPSHOT_FIELDS),
                        'transfer_series_before' => $beforeTransferSeries,
                        'transfer_series_after' => $finalSeriesCode,
                    ]]);
                }

                if ($item->paymentRequest) {
                    $rfp = $item->paymentRequest;
                    $rfp->update([
                        'from_region' => $destArea,
                        'request_series_code' => $finalSeriesCode,
                        'check_pay_to' => $rates['payee'] ?? $rfp->check_pay_to,
                        'transfer_status' => 'Transferred',
                        'transfer_from_area' => $item->from_area,
                        'transfer_to_area' => $item->to_area,
                        'transferred_at' => $now,
                    ]);

                    foreach ($rfp->records as $rec) {
                        $rec->update([
                            'region' => $destArea,
                            'branch' => $destArea,
                            'request_series_code' => $finalSeriesCode,
                            'lto_fee' => $rates['lto_fee'] ?? $rec->lto_fee,
                            'pnp_fee' => $rates['pnp_fee'] ?? $rec->pnp_fee,
                            'misc_fee' => $rates['misc_fee'] ?? $rec->misc_fee,
                            'total_fee' => ($rates['lto_fee'] ?? $rec->lto_fee) + ($rates['pnp_fee'] ?? $rec->pnp_fee) + ($rates['misc_fee'] ?? $rec->misc_fee),
                            'check_pay_to' => $rates['payee'] ?? $rec->check_pay_to,
                            'transfer_status' => 'Transferred',
                            'transfer_from_area' => $item->from_area,
                            'transfer_to_area' => $item->to_area,
                            'transferred_at' => $now,
                        ]);
                    }
                }

                $this->assignments->change($item, $user, $assigneeId, 0);
                $acceptedLogItems[] = [
                    'transfer' => $item->fresh(),
                    'before_transfer' => $beforeAcceptTransfer,
                    'before_record' => $beforeAcceptRecord,
                ];
            }
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        $acceptedIds = [];
        foreach ($acceptedLogItems as $entry) {
            /** @var AreaTransferRequest $freshTransfer */
            $freshTransfer = $entry['transfer'];
            $acceptedIds[] = (int) $freshTransfer->id;
            \App\Services\UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.accepted',
                description: "Accepted area transfer #{$freshTransfer->id} into {$destArea} (Series: {$freshTransfer->request_series_code}).",
                subject: $freshTransfer,
                subjectLabel: $freshTransfer->request_series_code ?: "Transfer #{$freshTransfer->id}",
                beforeState: ['status' => $entry['before_transfer']['status'] ?? null],
                afterState: ['status' => AreaTransferRequest::STATUS_ACCEPTED, 'series' => $freshTransfer->request_series_code, 'assigned_to' => $assigneeId],
                undoHandler: 'undo_transfer_state',
                undoPayload: [
                    'transfer_id' => $freshTransfer->id,
                    'transfer_before' => $entry['before_transfer'],
                    'record_id' => $freshTransfer->lto_record_id,
                    'record_before' => $entry['before_record'],
                ],
                actor: $user,
                request: $request,
            );
        }

        $acceptedCount = count($acceptedIds);
        $assigneeName = User::whereKey($assigneeId)->value('name');
        $successMessage = $acceptedCount > 1
            ? "Accepted {$acceptedCount} transfer requests into {$transfer->to_area}.".($assigneeName ? " Assigned to {$assigneeName}." : ' Assignment saved.')
            : "Transfer request accepted into {$transfer->to_area}. Assignment saved.";

        $redirectParams = ['from' => NavigationContext::TRANSFERS, ...($request->boolean('modal') ? ['modal' => 1] : [])];
        $redirect = ($validated['return_to'] ?? null) === 'transfer'
            ? redirect(UnifiedShowUrl::forTransfer($transfer, user: $user, params: $redirectParams))
            : redirect()->route('transfers.index', ['tab' => 'history', 'selected_history' => $transfer->id]);

        return $redirect
            ->with('success', $successMessage)
            ->with('transfer_decision_completed', [
                'transfer_id' => $transfer->id,
                'transfer_ids' => $acceptedIds,
                'status' => AreaTransferRequest::STATUS_ACCEPTED,
                'mode' => $acceptedCount > 1 ? 'batch' : 'individual',
            ]);
    }

    /** Origin area accepts a returned transfer and navigates into Transmittals (defaulted to Dealer), keeping the destination Series Code. */
    public function acceptReturn(Request $request)
    {
        $user = $request->user();
        abort_unless($user && strtolower(trim((string) $user->status)) === 'active'
            && ($user->isLTOStaff() || $user->isLTOSupervisor()), 403);

        $validated = $request->validate([
            'transfer_ids' => ['nullable', 'array', 'min:1', 'max:200'],
            'transfer_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'transfer_id' => ['nullable', 'integer', 'min:1'],
            'destination' => ['nullable', Rule::in(['dealer', 'cnc'])],
        ]);

        $rawIds = ! empty($validated['transfer_ids'])
            ? $validated['transfer_ids']
            : (! empty($validated['transfer_id']) ? [$validated['transfer_id']] : []);
        $transferIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn (int $id) => $id > 0)));
        if ($transferIds === []) {
            throw ValidationException::withMessages(['transfer_ids' => 'Select at least one returned transfer to accept and transmit.']);
        }

        $destination = isset($validated['destination']) && $validated['destination'] !== ''
            ? $validated['destination']
            : 'dealer';
        $recordIds = [];
        $seriesList = [];
        $originAreas = [];
        $originAreaLabel = $user->assignedArea() ?: 'origin area';

        DB::transaction(function () use ($transferIds, $user, $destination, $request, &$recordIds, &$seriesList, &$originAreas, &$originAreaLabel) {
            $transfers = AreaTransferRequest::query()
                ->whereKey($transferIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($transfers->count() !== count($transferIds)) {
                abort(404);
            }

            $vehicleIds = $transfers->pluck('lto_record_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if (count($vehicleIds) !== $transfers->count()) {
                throw ValidationException::withMessages(['transfer_ids' => 'Each returned transfer must be linked to a valid vehicle record.']);
            }

            $vehicles = LtoRecord::query()
                ->whereKey($vehicleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $transfers->load(['returnTransmittal', 'vehicle.latestAcceptedTransferRequest', 'vehicle.transferredTransmittal', 'vehicle.customerTransmittal']);

            foreach ($transfers as $transfer) {
                $vehicle = $vehicles->get((int) $transfer->lto_record_id);
                if (! $vehicle) {
                    abort(404);
                }
                $transfer->setRelation('vehicle', $vehicle);
                if (! $transfer->canAcceptReturnBy($user)) {
                    throw ValidationException::withMessages([
                        'transfer_ids' => 'Only an LTO user from the origin area can accept a signed returned transfer that has not yet been accepted.',
                    ]);
                }
            }

            $now = now();
            foreach ($transfers as $transfer) {
                /** @var LtoRecord $vehicle */
                $vehicle = $vehicles->get((int) $transfer->lto_record_id);
                $returnForm = $transfer->resolvedReturnTransmittal();
                $originArea = RfpRates::canonicalArea((string) $transfer->from_area);
                if ($originArea !== '') {
                    $originAreas[] = $originArea;
                    $originAreaLabel = implode(', ', array_values(array_unique($originAreas)));
                }
                $originalBranch = trim((string) ($transfer->undo_snapshot['before']['branch'] ?? ''));
                if ($originalBranch === '') {
                    $originalBranch = $originArea;
                }
                // Preserve the Series Code assigned at the transferred destination area.
                $preservedSeries = trim((string) ($vehicle->request_series_code ?: $transfer->request_series_code));

                $beforeTransfer = $transfer->only(['return_transmittal_id', 'return_accepted_at', 'return_accepted_by', 'return_accepted_destination']);
                $beforeVehicle = $vehicle->only(['region', 'branch', 'status', 'request_series_code', 'transfer_status', 'transferred_transmittal_id', 'customer_transmittal_id']);

                $transfer->update([
                    'return_transmittal_id' => $returnForm?->id ?? $transfer->return_transmittal_id,
                    'return_accepted_at' => $now,
                    'return_accepted_by' => $user->id,
                    'return_accepted_destination' => $destination,
                ]);

                $vehicleUpdates = [
                    'region' => $originArea,
                    'branch' => $originalBranch,
                    'transfer_status' => 'Returned',
                    'updated_by' => $user->id,
                ];
                if (in_array(strtoupper(trim((string) $vehicle->status)), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)
                    && ! $vehicle->hasBlockingShortPayment()) {
                    $vehicleUpdates['status'] = $vehicle->registrationRequirementsComplete()
                        ? 'Registered'
                        : 'Under Registration';
                }
                if ($preservedSeries !== '') {
                    $vehicleUpdates['request_series_code'] = $preservedSeries;
                }
                if ($returnForm !== null && $vehicle->transferred_transmittal_id === null) {
                    $vehicleUpdates['transferred_transmittal_id'] = $returnForm->id;
                }
                if ($vehicle->customerTransmittal?->isTransferred()) {
                    $vehicleUpdates['customer_transmittal_id'] = null;
                    $vehicleUpdates['customer_transmittal_includes_plate'] = null;
                }
                $vehicle->update($vehicleUpdates);

                $recordIds[] = (int) $vehicle->id;
                if ($preservedSeries !== '') {
                    $seriesList[] = $preservedSeries;
                }

                \App\Services\UserActivityLogger::record(
                    module: 'Transfer',
                    action: 'transfer.return_accepted',
                    description: "Accepted returned transfer #{$transfer->id} back into {$originArea} for transmittal".($preservedSeries !== '' ? " (Series: {$preservedSeries})" : '').'.',
                    subject: $transfer,
                    subjectLabel: $preservedSeries ?: "Transfer #{$transfer->id}",
                    beforeState: ['transfer' => $beforeTransfer, 'vehicle' => $beforeVehicle],
                    afterState: [
                        'return_accepted_at' => $now->toIso8601String(),
                        'destination' => $destination,
                        'region' => $originArea,
                        'branch' => $originalBranch,
                        'request_series_code' => $preservedSeries,
                    ],
                    actor: $user,
                    request: $request,
                );
            }
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        $uniqueSeries = array_values(array_unique($seriesList));
        $seriesSuffix = $uniqueSeries !== [] ? ' (Series: '.implode(', ', $uniqueSeries).')' : '';

        return redirect()->route('customer-transmittals.index', [
            'transmittal_status' => 'pending_transit',
            'type' => CustomerTransmittal::TYPE_CASH,
        ])->with('success', "Returned transfer accepted into {$originAreaLabel}{$seriesSuffix}. Choose Dealer or CNC below to transmit.");
    }

    public function assign(Request $request, AreaTransferRequest $transfer)
    {
        return $this->changeAssignment($request, $transfer, false);
    }

    public function undoAssignment(Request $request, AreaTransferRequest $transfer)
    {
        return $this->changeAssignment($request, $transfer, true);
    }

    private function changeAssignment(Request $request, AreaTransferRequest $transfer, bool $undo)
    {
        $user = $request->user();
        $this->authorizeTransferUser($user);
        abort_unless($transfer->canBeAssignedBy($user), 403);
        $validated = $request->validate([
            'assigned_to' => $undo ? 'nullable|integer' : 'required|integer',
            'assignment_version' => 'required|integer|min:0',
            'return_to' => ['nullable', Rule::in(['transfer'])],
        ]);
        $beforeTransfer = $transfer->getAttributes();
        $this->assignments->change($transfer, $user,
            isset($validated['assigned_to']) ? (int) $validated['assigned_to'] : null,
            (int) $validated['assignment_version'], $undo);
        $freshTransfer = $transfer->fresh();
        \App\Services\UserActivityLogger::record(
            module: 'Transfer',
            action: $undo ? 'transfer.assignment_undone' : 'transfer.assigned',
            description: ($undo ? 'Undid assignment on' : 'Updated assignment on').' transfer '.($transfer->request_series_code ?: "#{$transfer->id}").'.',
            subject: $freshTransfer,
            subjectLabel: $freshTransfer->request_series_code ?: "Transfer #{$freshTransfer->id}",
            beforeState: ['assigned_to' => $beforeTransfer['assigned_to'] ?? null],
            afterState: ['assigned_to' => $freshTransfer->assigned_to],
            undoHandler: 'undo_transfer_state',
            undoPayload: [
                'transfer_id' => $freshTransfer->id,
                'transfer_before' => $beforeTransfer,
            ],
            actor: $user,
            request: $request,
        );

        $redirectParams = ['from' => NavigationContext::TRANSFERS, ...($request->boolean('modal') ? ['modal' => 1] : [])];
        $redirect = ($validated['return_to'] ?? null) === 'transfer'
            ? redirect(UnifiedShowUrl::forTransfer($transfer, user: $user, params: $redirectParams))
            : redirect()->route('transfers.index', ['tab' => 'history', 'selected_history' => $transfer->id]);

        return $redirect
            ->with('success', $undo ? 'Assignment change undone. The previous assignment has been restored.' : 'Transfer assignment saved. Access has been updated.');
    }

    public function reject(Request $request, AreaTransferRequest $transfer)
    {
        $user = $request->user();
        $this->authorizeTransferUser($user);

        if ((int) $user->id === (int) $transfer->requested_by) {
            return back()->with('error', 'Only another LTO Supervisor from the destination area can reject this transfer request.');
        }

        $destArea = RfpRates::canonicalArea((string) $transfer->to_area);
        if ($destArea === '' || ! $user->canAccessArea($destArea)) {
            return back()->with('error', "Only an LTO Supervisor assigned to {$transfer->to_area} can reject this transfer request.");
        }

        if (! $transfer->isAwaitingApproval()) {
            return back()->with('error', 'This transfer request is no longer awaiting approval.');
        }

        $validated = $request->validate([
            'response_notes' => 'nullable|string|max:1000',
            'return_to' => ['nullable', Rule::in(['transfer'])],
        ]);

        DB::transaction(function () use ($transfer, $user, $validated, $request) {
            $beforeRejectTransfer = $transfer->getAttributes();
            $beforeRejectRecord = $transfer->vehicle?->only(['transfer_status', 'transfer_from_area', 'transfer_to_area']);
            $transfer->update([
                'status' => AreaTransferRequest::STATUS_REJECTED,
                'responded_by' => $user->id,
                'responded_at' => now(),
                'response_notes' => $validated['response_notes'] ?? null,
            ]);

            if ($transfer->vehicle) {
                $transfer->vehicle->update([
                    'transfer_status' => 'Rejected',
                    'transfer_from_area' => $transfer->from_area,
                    'transfer_to_area' => $transfer->to_area,
                ]);
            }

            if ($transfer->paymentRequest) {
                $transfer->paymentRequest->update([
                    'transfer_status' => 'Rejected',
                    'transfer_from_area' => $transfer->from_area,
                    'transfer_to_area' => $transfer->to_area,
                ]);

                foreach ($transfer->paymentRequest->records as $rec) {
                    $rec->update([
                        'transfer_status' => 'Rejected',
                        'transfer_from_area' => $transfer->from_area,
                        'transfer_to_area' => $transfer->to_area,
                    ]);
                }
            }

            \App\Services\UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.rejected',
                description: "Rejected area transfer #{$transfer->id} ({$transfer->from_area} → {$transfer->to_area}).",
                subject: $transfer,
                subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
                beforeState: ['status' => $beforeRejectTransfer['status'] ?? null],
                afterState: ['status' => AreaTransferRequest::STATUS_REJECTED, 'notes' => $validated['response_notes'] ?? null],
                undoHandler: 'undo_transfer_state',
                undoPayload: [
                    'transfer_id' => $transfer->id,
                    'transfer_before' => $beforeRejectTransfer,
                    'record_id' => $transfer->lto_record_id,
                    'record_before' => $beforeRejectRecord,
                ],
                actor: $user,
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        $redirectParams = ['from' => NavigationContext::TRANSFERS, ...($request->boolean('modal') ? ['modal' => 1] : [])];
        $redirect = ($validated['return_to'] ?? null) === 'transfer'
            ? redirect(UnifiedShowUrl::forTransfer($transfer, user: $user, params: $redirectParams))
            : back();

        return $redirect
            ->with('success', 'Transfer request has been rejected.')
            ->with('transfer_decision_completed', ['transfer_id' => $transfer->id, 'status' => AreaTransferRequest::STATUS_REJECTED]);
    }

    public function cancel(Request $request, AreaTransferRequest $transfer)
    {
        $user = $request->user();
        abort_unless(strtolower(trim((string) $user->status)) === 'active', 403);

        $validated = $request->validate([
            'response_notes' => 'nullable|string|max:1000',
            'return_to' => ['nullable', Rule::in(['transfer'])],
        ]);

        abort_unless(! $transfer->isRejected() && $transfer->canBeCancelledBy($user), 403,
            'You are not authorized to cancel this transfer request.');

        $cancelNotes = trim((string) ($validated['response_notes'] ?? '')) ?: 'Cancelled by requester';
        $wasAccepted = false;

        DB::transaction(function () use ($transfer, $user, $cancelNotes, $request, &$wasAccepted) {
            if ($transfer->lto_record_id) {
                LtoRecord::whereKey($transfer->lto_record_id)->lockForUpdate()->firstOrFail();
            } elseif ($transfer->payment_request_id) {
                PaymentRequest::whereKey($transfer->payment_request_id)->lockForUpdate()->firstOrFail();
            }
            $transfer = AreaTransferRequest::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless(! $transfer->isRejected() && $transfer->canBeCancelledBy($user), 403,
                'This transfer has changed. Refresh its details before cancelling it.');
            $beforeCancelTransfer = $transfer->getAttributes();
            $beforeCancelRecord = $transfer->vehicle?->getAttributes();
            $beforeCancelRfp = $transfer->paymentRequest ? [$transfer->paymentRequest->id => $transfer->paymentRequest->only(['transfer_status', 'transfer_from_area', 'transfer_to_area'])] : [];
            $changes = ['status' => AreaTransferRequest::STATUS_CANCELLED];

            if ($transfer->isAccepted()) {
                $wasAccepted = true;
                $snapshot = $transfer->undo_snapshot;
                $history = $transfer->undo_history ?? [];
                $history[] = [
                    'action' => 'undo_cancel',
                    'cancelled_at' => now()->toIso8601String(),
                    'cancelled_by' => $user->id,
                    'cancelled_by_name' => $user->name,
                    'reason' => $cancelNotes,
                    'previous_status' => AreaTransferRequest::STATUS_ACCEPTED,
                    'previous_responded_by' => $transfer->responded_by,
                    'previous_responded_at' => $transfer->responded_at?->toIso8601String(),
                    'previous_assigned_to' => $transfer->assigned_to,
                ];
                $changes += [
                    'request_series_code' => $snapshot['transfer_series_before'] ?? null,
                    'responded_by' => $user->id,
                    'responded_at' => now(),
                    'response_notes' => $cancelNotes,
                    'assigned_to' => null,
                    'assigned_by' => null,
                    'assigned_at' => null,
                    'assignment_history' => [],
                    'assignment_version' => $transfer->assignment_version + 1,
                    'undo_history' => $history,
                ];
                $transfer->update($changes);

                if ($transfer->vehicle) {
                    $transfer->vehicle->update(array_merge($snapshot['before'], [
                        'transfer_status' => AreaTransferRequest::STATUS_CANCELLED,
                        'transfer_from_area' => $transfer->from_area,
                        'transfer_to_area' => $transfer->to_area,
                        'transferred_at' => null,
                    ]));
                }

                \App\Services\UserActivityLogger::record(
                    module: 'Transfer',
                    action: 'transfer.cancelled',
                    description: "Cancelled accepted transfer #{$transfer->id} ({$transfer->from_area} → {$transfer->to_area}).",
                    subject: $transfer,
                    subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
                    beforeState: ['status' => $beforeCancelTransfer['status'] ?? null],
                    afterState: ['status' => AreaTransferRequest::STATUS_CANCELLED, 'reason' => $cancelNotes],
                    undoHandler: 'undo_transfer_state',
                    undoPayload: [
                        'transfer_id' => $transfer->id,
                        'transfer_before' => $beforeCancelTransfer,
                        'record_id' => $transfer->lto_record_id,
                        'record_before' => $beforeCancelRecord,
                    ],
                    actor: $user,
                    request: $request,
                );

                return;
            }

            $changes += ['responded_by' => $user->id, 'responded_at' => now(), 'response_notes' => $cancelNotes];
            $transfer->update($changes);

            if ($transfer->vehicle) {
                $transfer->vehicle->update([
                    'transfer_status' => AreaTransferRequest::STATUS_CANCELLED,
                    'transfer_from_area' => $transfer->from_area,
                    'transfer_to_area' => $transfer->to_area,
                ]);
            }

            if ($transfer->paymentRequest) {
                $transfer->paymentRequest->update([
                    'transfer_status' => AreaTransferRequest::STATUS_CANCELLED,
                    'transfer_from_area' => $transfer->from_area,
                    'transfer_to_area' => $transfer->to_area,
                ]);

                foreach ($transfer->paymentRequest->records as $rec) {
                    $rec->update([
                        'transfer_status' => AreaTransferRequest::STATUS_CANCELLED,
                        'transfer_from_area' => $transfer->from_area,
                        'transfer_to_area' => $transfer->to_area,
                    ]);
                }
            }

            \App\Services\UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.cancelled',
                description: "Cancelled transfer #{$transfer->id} ({$transfer->from_area} → {$transfer->to_area}).",
                subject: $transfer,
                subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
                beforeState: ['status' => $beforeCancelTransfer['status'] ?? null],
                afterState: ['status' => AreaTransferRequest::STATUS_CANCELLED, 'reason' => $cancelNotes],
                undoHandler: 'undo_transfer_state',
                undoPayload: [
                    'transfer_id' => $transfer->id,
                    'transfer_before' => $beforeCancelTransfer,
                    'record_id' => $transfer->lto_record_id,
                    'record_before' => $beforeCancelRecord,
                    'rfps' => $beforeCancelRfp,
                ],
                actor: $user,
                request: $request,
            );
        });

        $stillVisible = $this->workflow->visibleTransfers($user)->whereKey($transfer->id)->exists();
        $redirect = ! $stillVisible
            ? redirect()->route('transfers.index')
            : (($validated['return_to'] ?? null) === 'transfer'
                ? redirect(UnifiedShowUrl::forTransfer($transfer, user: $user, params: ['from' => NavigationContext::TRANSFERS]))
                : back());

        return $redirect->with('success', $wasAccepted ? 'Transfer has been undone and marked as cancelled.' : 'Transfer request has been cancelled.');
    }

    private function authorizeTransferUser(User $user): void
    {
        abort_unless($user->can('transfer-area-requests'), 403);
    }

    private function assertDealerRequestRecordsVisible(User $user, PaymentRequest $rfp): void
    {
        if (! $user->isDealers()) {
            return;
        }

        $recordIds = $rfp->records->pluck('id');
        $visibleCount = $this->workflow->visibleRecords($user)->whereIn('lto_records.id', $recordIds)->count();
        abort_unless($visibleCount === $recordIds->count(), 404);
    }
}
