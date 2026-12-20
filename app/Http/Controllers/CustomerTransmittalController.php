<?php

namespace App\Http\Controllers;

use App\Models\CustomerTransmittal;
use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Services\CustomerTransmittalPdf;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use App\Services\RfpRates;
use App\Support\ExportFilename;
use App\Support\NavigationContext;
use App\Support\UnifiedShowUrl;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleFields;
use App\Support\WorkflowCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CustomerTransmittalController extends Controller
{
    public function __construct(
        private readonly CustomerTransmittalWorkflow $workflow,
        private readonly LtoRequestWorkflow $requests,
        private readonly CustomerTransmittalPdf $pdf,
        private readonly RequestTimelineService $timelineService,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeViewer($request);
        $user = $request->user();
        $isCnc = $user->isCNC();
        $canManage = $this->workflow->canManage($user);
        $requestedStatus = strtolower(trim((string) $request->input('transmittal_status', '')));
        $legacyTab = strtolower(trim((string) $request->input('tab', '')));
        $legacyStatus = strtolower(trim((string) $request->input('status', '')));

        $status = in_array($requestedStatus, ['', 'forms'], true) && in_array($legacyStatus, ['pending', 'incomplete', 'transmitted'], true)
            ? $legacyStatus
            : $requestedStatus;
        $showForms = $request->input('view') === 'forms' || $status === 'forms' || ($status === '' && $legacyTab === 'forms');
        $preparingTransmittals = $user->isLtoUser() && $status === 'for_transmittal';
        $transmittalStatus = match (true) {
            $status === 'transmitted' => 'transmitted',
            $status === 'lto_pending' => 'lto_pending',
            in_array($status, ['lto_transmitted', 'lto_completed'], true) => 'lto_transmitted',
            in_array($status, ['pending_transit', 'pending', 'incomplete', 'for_transmittal', 'pending_transmittal', 'incomplete_transmittal', 'partial_completed'], true) => 'pending_transit',
            default => '',
        };

        $allowedSortFields = array_keys(VehicleFields::tableDefinitions());
        $sortBy = in_array($request->input('sort_by'), $allowedSortFields, true) ? (string) $request->input('sort_by') : '';
        $sortOrder = strtolower((string) $request->input('sort_order', ''));
        if (! in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = $sortBy !== '' ? 'asc' : 'desc';
        }

        $defaultPerPage = $showForms ? 12 : 25;
        $perPage = (int) $request->input('per_page', $defaultPerPage);
        if (! in_array($perPage, [12, 25, 50, 100], true)) {
            $perPage = $defaultPerPage;
        }

        $search = trim((string) $request->input('search', ''));
        $rawType = (string) $request->input('type', '');
        $typeFilter = array_key_exists($rawType, CustomerTransmittal::TYPES) ? $rawType : '';
        if ($isCnc && ! in_array($typeFilter, ['', CustomerTransmittal::TYPE_FINANCING, CustomerTransmittal::TYPE_ORIGINAL_CR], true)) {
            $typeFilter = '';
        } elseif ($user->isDealerPortalViewer() && $typeFilter === CustomerTransmittal::TYPE_FINANCING) {
            $typeFilter = '';
        }
        $brandFilter = strtoupper(trim((string) $request->input('brand', '')));
        $branchFilter = trim((string) $request->input('branch', ''));
        $bankFilter = trim((string) $request->input('bank', ''));
        $areaFilter = trim((string) $request->input('area', '')) !== '' ? RfpRates::canonicalArea((string) $request->input('area')) : '';

        $areaRestricted = $user->hasRegionalNotificationScope() && $user->assignedArea();
        $cachedTransmittalFilters = WorkflowCache::remember(
            'transmittals-index-filters',
            $user,
            [],
            function () use ($user, $isCnc): array {
                $filterRecordsSource = $this->requests->visibleRecords($user);
                $observedRows = (clone $filterRecordsSource)
                    ->select('brand', 'branch', 'region')
                    ->distinct()
                    ->get();
                $observedBrands = $observedRows->pluck('brand')->filter(fn ($v) => filled($v))->unique()->values();
                $observedBranches = $observedRows->pluck('branch')->filter(fn ($v) => filled($v))->unique()->values();
                $filterOptions = VehicleBranches::filterOptionsFor($user, $observedBrands, $observedBranches, $observedRows);
                $banks = $isCnc
                    ? $this->requests->visibleRecords($user)
                        ->whereNotNull('financing_company')
                        ->whereRaw("TRIM(financing_company) <> ''")
                        ->whereRaw("UPPER(TRIM(financing_company)) NOT IN ('N/A', 'NA', 'NONE', '-', 'CASH')")
                        ->distinct()
                        ->orderBy('financing_company')
                        ->pluck('financing_company')
                        ->map(fn ($b) => trim((string) $b))
                        ->filter()
                        ->unique(fn ($b) => mb_strtoupper($b))
                        ->sort()
                        ->values()
                        ->all()
                    : [];

                return [
                    'regions' => $filterOptions['regions'],
                    'brands' => $filterOptions['brands'],
                    'branches' => $filterOptions['branches'],
                    'banks' => $banks,
                ];
            }
        );
        $areas = $areaRestricted ? [] : $cachedTransmittalFilters['regions'];
        $brands = $cachedTransmittalFilters['brands'];
        $branches = $cachedTransmittalFilters['branches'];
        $banks = $cachedTransmittalFilters['banks'];

        $paginatorOptions = [
            'path' => $request->url(),
            'query' => $request->query(),
        ];
        $units = new LengthAwarePaginator([], 0, $perPage, $request->integer('page', 1), $paginatorOptions);
        $linkedFormIds = collect();
        $dealerReceiptEligibleIds = collect();
        $dealerReceiptAwaitingIds = collect();
        $dealerReceiptCompletedIds = collect();
        $transmittals = new LengthAwarePaginator([], 0, $perPage, $request->integer('page', 1), $paginatorOptions);
        $hasPhysicalPlateOption = ! $isCnc && $typeFilter === CustomerTransmittal::TYPE_PHYSICAL_PLATE;
        $formsQuery = $this->workflow->visibleTransmittals($user);
        $visibleRequestIds = $this->requests->visibleRequests($user)->select('payment_requests.id');
        $rejectedTransferRetries = $user->can('request-area-transfers')
            ? $this->requests->rejectedTransfers($user)
                ->whereNotNull('lto_record_id')
                ->whereNull('payment_request_id')
                ->with('vehicle')
                ->latest('id')
                ->get()
                ->filter(fn (AreaTransferRequest $transfer) => $transfer->canRequestAnotherTransferBy($user))
                ->values()
            : collect();

        $signedForms = fn (Builder $form) => $form
            ->where('customer_transmittals.status', 'Transmitted')
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');
        $applyDealerFormsScope = function (Builder $dealerForms) {
            $dealerForms->whereIn('customer_transmittals.type', [CustomerTransmittal::TYPE_CASH, CustomerTransmittal::TYPE_OR_CR])
                ->orWhere('customer_transmittals.document_plan->destination', 'dealer')
                ->orWhere(function (Builder $legacyPlate) {
                    $legacyPlate->where('customer_transmittals.type', CustomerTransmittal::TYPE_PHYSICAL_PLATE)
                        ->whereNull('customer_transmittals.document_plan')
                        ->whereHas('plateRecords', fn (Builder $records) => $records
                            ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                ->where($initial->qualifyColumn('type'), '!=', CustomerTransmittal::TYPE_FINANCING)));
                });
        };
        $applyCncFormsScope = function (Builder $cncForms) {
            $cncForms->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING)
                ->orWhere('customer_transmittals.document_plan->destination', 'cnc')
                ->orWhere(fn (Builder $orig) => $orig
                    ->where('customer_transmittals.type', CustomerTransmittal::TYPE_ORIGINAL_CR)
                    ->where(fn (Builder $dest) => $dest
                        ->whereNull('customer_transmittals.document_plan')
                        ->orWhereNull('customer_transmittals.document_plan->destination')
                        ->orWhere('customer_transmittals.document_plan->destination', '!=', 'dealer')))
                ->orWhere(function (Builder $legacyPlate) {
                    $legacyPlate->where('customer_transmittals.type', CustomerTransmittal::TYPE_PHYSICAL_PLATE)
                        ->whereNull('customer_transmittals.document_plan')
                        ->whereHas('plateRecords', fn (Builder $records) => $records
                            ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                ->where($initial->qualifyColumn('type'), CustomerTransmittal::TYPE_FINANCING)));
                });
        };
        $localAreaAliases = (($user->isLTOStaff() || $user->isLTOSupervisor() || $user->isLTOAdmin() || $user->isITAdmin())
            && ! $user->hasAllAreaAccess()
            && $user->accessibleAreas() !== [])
            ? $this->requests->areasAliases($user->accessibleAreas())
            : null;
        $awaitingCncOriginalCr = function (Builder $query) use ($localAreaAliases) {
            $query->whereNull('lto_records.original_cr_transmittal_id')
                ->withoutActiveDestinationTransfer()
                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                ->where(fn (Builder $notLegacyCnc) => $notLegacyCnc
                    ->whereNull('lto_records.customer_transmittal_id')
                    ->orWhereHas('customerTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.type', '!=', CustomerTransmittal::TYPE_FINANCING)));
            if ($localAreaAliases !== null) {
                $query->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $localAreaAliases);
            }
        };

        if (! $showForms) {
            $visibleUnits = $this->requests->visibleRecords($user);
            $unitsQuery = $preparingTransmittals
                ? $this->requests->pendingTransitUnits($visibleUnits)
                : $this->requests->transmittalStatusUnits($visibleUnits, $user, $transmittalStatus);
            $visibleFormIds = (clone $formsQuery)->select('customer_transmittals.id');

            if (! $isCnc) {
                $plateReadyIds = $this->workflow->eligiblePhysicalPlateUnits(LtoRecord::query(), $user)->select('lto_records.id');
                $plateUnits = function (Builder $query) use ($visibleFormIds, $plateReadyIds, $canManage) {
                    $query->whereIn('lto_records.physical_plate_transmittal_id', clone $visibleFormIds);
                    if ($canManage) {
                        $query->orWhereIn('lto_records.id', clone $plateReadyIds);
                    }
                };
                $needsPlateFilterOption = ! $hasPhysicalPlateOption && ! $user->isDealers() && ! $user->isLtoUser() && ! $user->isITAdmin();
                if ($needsPlateFilterOption) {
                    $hasPhysicalPlateOption = (clone $unitsQuery)->where($plateUnits)->exists();
                }

                if ($typeFilter === CustomerTransmittal::TYPE_PHYSICAL_PLATE) {
                    $unitsQuery->where($plateUnits);
                } elseif ($typeFilter === CustomerTransmittal::TYPE_OR_CR) {
                    $orCrReadyIds = $this->workflow->eligibleOrCrUnits(LtoRecord::query(), $user)->select('lto_records.id');
                    $unitsQuery->where(function (Builder $query) use ($visibleFormIds, $orCrReadyIds, $canManage) {
                        $query->whereIn('lto_records.or_cr_transmittal_id', clone $visibleFormIds);
                        if ($canManage) {
                            $query->orWhereIn('lto_records.id', $orCrReadyIds);
                        }
                    });
                } elseif ($typeFilter === CustomerTransmittal::TYPE_ORIGINAL_CR) {
                    $originalCrReadyIds = $this->workflow->eligibleOriginalCrUnits(LtoRecord::query(), $user)->select('lto_records.id');
                    $unitsQuery->where(function (Builder $query) use ($visibleFormIds, $originalCrReadyIds, $canManage) {
                        $query->whereIn('lto_records.original_cr_transmittal_id', clone $visibleFormIds);
                        if ($canManage) {
                            $query->orWhereIn('lto_records.id', $originalCrReadyIds);
                        }
                    });
                } elseif ($typeFilter === CustomerTransmittal::TYPE_TRANSFERRED) {
                    $transferredFormIds = (clone $formsQuery)->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)->select('customer_transmittals.id');
                    $readyIds = $this->workflow->eligibleTransferredUnits(LtoRecord::query(), $user)->select('lto_records.id');
                    $unitsQuery->where(fn (Builder $units) => $units
                        ->whereIn('lto_records.transferred_transmittal_id', $transferredFormIds)
                        ->orWhereIn('lto_records.id', $readyIds));
                } elseif ($typeFilter === CustomerTransmittal::TYPE_CASH) {
                    $dealerFormIds = (clone $formsQuery)->where($applyDealerFormsScope)->select('customer_transmittals.id');
                    $dealerReadyFollowUpIds = LtoRecord::query()->where(function (Builder $ready) use ($user) {
                        $ready->whereIn('lto_records.id', $this->workflow->eligibleOrCrUnits(LtoRecord::query(), $user)->select('lto_records.id'))
                            ->orWhereIn('lto_records.id', $this->workflow->eligiblePhysicalPlateUnits(LtoRecord::query(), $user)
                                ->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                                ->select('lto_records.id'))
                            ->orWhereIn('lto_records.id', $this->workflow->eligibleOriginalCrUnits(LtoRecord::query(), $user)
                                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                                ->select('lto_records.id'));
                    })->select('lto_records.id');

                    $unitsQuery->where(function (Builder $units) use ($dealerFormIds, $dealerReadyFollowUpIds, $localAreaAliases) {
                        $units->where(function (Builder $unprepared) use ($localAreaAliases) {
                            $unprepared->whereNull('lto_records.customer_transmittal_id')
                                ->withoutActiveDestinationTransfer();
                            if ($localAreaAliases !== null) {
                                $unprepared->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $localAreaAliases);
                            }
                        })
                            ->orWhereIn('lto_records.customer_transmittal_id', clone $dealerFormIds)
                            ->orWhereIn('lto_records.or_cr_transmittal_id', clone $dealerFormIds)
                            ->orWhereIn('lto_records.physical_plate_transmittal_id', clone $dealerFormIds)
                            ->orWhereIn('lto_records.original_cr_transmittal_id', clone $dealerFormIds)
                            ->orWhereIn('lto_records.id', clone $dealerReadyFollowUpIds);
                    });

                    // When showing pending / for_transmittal vehicles, exclude financing units whose Dealer side is already fully transmitted & confirmed (only CNC left).
                    if ($preparingTransmittals || $transmittalStatus === 'pending_transit') {
                        $dealerFullyDoneFinancingIds = LtoRecord::query()
                            ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                            ->whereNotNull('lto_records.customer_transmittal_id')
                            ->whereHas('customerTransmittal', fn (Builder $form) => $signedForms($form)
                                ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH))
                            ->where('lto_records.has_physical_plate', true)
                            ->where(fn (Builder $plate) => $plate
                                ->where('lto_records.customer_transmittal_includes_plate', true)
                                ->orWhereHas('physicalPlateTransmittal', $signedForms))
                            ->withDealerReceiptComplete()
                            ->select('lto_records.id');
                        $unitsQuery->whereNotIn('lto_records.id', $dealerFullyDoneFinancingIds);
                    }
                } elseif ($typeFilter === CustomerTransmittal::TYPE_FINANCING) {
                    $cncFormIds = (clone $formsQuery)->where($applyCncFormsScope)->select('customer_transmittals.id');

                    $unitsQuery->where(function (Builder $units) use ($cncFormIds, $awaitingCncOriginalCr) {
                        $units->whereIn('lto_records.customer_transmittal_id', clone $cncFormIds)
                            ->orWhereIn('lto_records.original_cr_transmittal_id', clone $cncFormIds)
                            ->orWhereIn('lto_records.physical_plate_transmittal_id', clone $cncFormIds)
                            ->orWhere($awaitingCncOriginalCr);
                    });

                    if ($preparingTransmittals || $transmittalStatus === 'pending_transit') {
                        $unitsQuery->whereNull('lto_records.bank_transmittal_completed_at');
                    }
                } elseif ($typeFilter !== '') {
                    $unitsQuery->where(function (Builder $units) use ($formsQuery, $visibleFormIds, $typeFilter) {
                        $units->whereIn('lto_records.customer_transmittal_id', (clone $formsQuery)
                            ->where('customer_transmittals.type', $typeFilter)->select('customer_transmittals.id'))
                            ->orWhere(fn (Builder $unlinked) => $unlinked
                                ->where(fn (Builder $form) => $form->whereNull('lto_records.customer_transmittal_id')
                                    ->orWhereNotIn('lto_records.customer_transmittal_id', clone $visibleFormIds))
                                ->whereRaw("LOWER(TRIM(COALESCE(lto_records.transmittal_type, ''))) = ?", [$typeFilter]));
                    });
                }
            }
            if ($brandFilter !== '') {
                $normalizedBrand = mb_strtoupper(VehicleBrands::normalize($brandFilter));
                $unitsQuery->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]);
            }
            if ($branchFilter !== '') {
                $branchNames = VehicleBranches::normalizedNamesFor($branchFilter);
                if ($branchNames !== []) {
                    $unitsQuery->whereIn(DB::raw("UPPER(REPLACE(TRIM(COALESCE(lto_records.branch, '')), 'ñ', 'Ñ'))"), $branchNames);
                } else {
                    $unitsQuery->whereRaw("UPPER(TRIM(COALESCE(lto_records.branch, ''))) = ?", [mb_strtoupper($branchFilter)]);
                }
            }
            if ($isCnc && $bankFilter !== '') {
                $unitsQuery->whereRaw("UPPER(TRIM(COALESCE(lto_records.financing_company, ''))) = ?", [mb_strtoupper($bankFilter)]);
            }
            if ($areaFilter !== '' && ! $areaRestricted) {
                $unitsQuery->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $this->requests->areaAliases($areaFilter));
            }
            if ($search !== '') {
                $term = '%'.$search.'%';
                $unitsQuery->where(function (Builder $q) use ($term, $search, $formsQuery, $isCnc, $user, $visibleRequestIds) {
                    foreach (['cs_no', 'customer', 'plate_assignment', 'engine_no', 'chassis_no', 'mv_file_no', 'branch', 'brand', 'model', 'region', 'financing_company', 'request_series_code'] as $field) {
                        $q->orWhere('lto_records.'.$field, 'like', $term);
                    }
                    $q->orWhereHas('paymentRequests', fn (Builder $rq) => $rq
                        ->when(! (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()), fn (Builder $requests) => $requests->whereIn('payment_requests.id', clone $visibleRequestIds))
                        ->where(fn (Builder $match) => $match->where('payment_requests.rfp_number', 'like', $term)
                            ->orWhere('payment_requests.request_series_code', 'like', $term)));

                    if (! $isCnc) {
                        $matchingForms = (clone $formsQuery)->select('customer_transmittals.id')
                            ->where(function (Builder $forms) use ($term, $search) {
                                $forms->where('customer_transmittals.prepared_by_name', 'like', $term)
                                    ->orWhere('customer_transmittals.received_by', 'like', $term);
                                CustomerTransmittal::applyReferenceSearch($forms, $search);
                            });
                        $q->orWhereIn('lto_records.customer_transmittal_id', clone $matchingForms)
                            ->orWhereIn('lto_records.or_cr_transmittal_id', clone $matchingForms)
                            ->orWhereIn('lto_records.original_cr_transmittal_id', clone $matchingForms)
                            ->orWhereIn('lto_records.physical_plate_transmittal_id', clone $matchingForms)
                            ->orWhereIn('lto_records.transferred_transmittal_id', clone $matchingForms)
                            ->orWhereHas('transferredTransmittals', fn (Builder $tt) => $tt->whereIn('customer_transmittals.id', $matchingForms));
                    }
                });
            }

            if ($sortBy !== '') {
                $unitsQuery->orderBy('lto_records.'.$sortBy, $sortOrder);
            }
            if ($isCnc) {
                $unitsQuery->orderByDesc('lto_records.original_cr_confirmed_at');
            }
            $unitsQuery->orderByDesc('lto_records.id');

            $units = $unitsQuery->paginate($perPage)->withQueryString();
            $records = $units->getCollection();
            $records->load([
                'creator',
                'customerTransmittal.uploadedBy',
                'customerTransmittal.bankReceiptUploadedBy',
                'orCrTransmittal.uploadedBy',
                'originalCrTransmittal.uploadedBy',
                'originalCrTransmittal.bankReceiptUploadedBy',
                'transferredTransmittal.uploadedBy',
                'transferredTransmittals.uploadedBy',
                'physicalPlateTransmittal.uploadedBy',
                'physicalPlateTransmittal.bankReceiptUploadedBy',
                'physicalPlateTransmittal.plateRecords.customerTransmittal',
                'dealerReceiptDocuments',
                'originalCrConfirmedBy',
                'bankTransmittalCompletedBy',
                'importedRegistrationDocuments',
                'activeTransferRequest',
                'latestTransferRequest',
                'latestAcceptedTransferRequest.assignedTo',
                'paymentRequests' => fn ($q) => $q
                    ->whereIn('payment_requests.id', $visibleRequestIds)
                    ->with(['items.registrationDocuments', 'activeTransferRequest', 'latestTransferRequest'])
                    ->orderByDesc('payment_requests.id'),
            ]);
            $this->requests->annotate($records, user: $user);
            if ($canManage && $transmittalStatus !== 'transmitted') {
                $records->loadMissing('physicalPlateTransmittal.plateRecords');
            }
            $formIds = $records->pluck('customer_transmittal_id')
                ->merge($records->pluck('or_cr_transmittal_id'))
                ->merge($records->pluck('physical_plate_transmittal_id'))
                ->merge($records->pluck('original_cr_transmittal_id'))
                ->merge($records->pluck('transferred_transmittal_id'))
                ->merge($records->flatMap(fn (LtoRecord $rec) => $rec->transferredTransmittals->pluck('id')))
                ->filter()->unique()->values()->all();
            $linkedFormIds = $formIds !== []
                ? (clone $formsQuery)->whereKey($formIds)->pluck('customer_transmittals.id')->flip()
                : collect();
            if ($user->isDealers() && $user->can('upload-dealer-receipt-documents') && $records->isNotEmpty()) {
                $pageRecords = LtoRecord::query()->whereKey($records->modelKeys());
                $dealerReceiptWorkflow = app(\App\Services\DealerReceiptWorkflow::class);
                $dealerReceiptEligibleIds = $dealerReceiptWorkflow
                    ->eligibleUnits(clone $pageRecords, $user)
                    ->pluck('lto_records.id')
                    ->flip();
                $dealerReceiptAwaitingIds = $dealerReceiptWorkflow
                    ->awaitingTransmittedReceiptUnits(clone $pageRecords, $user)
                    ->pluck('lto_records.id')
                    ->flip();
                $dealerReceiptCompletedIds = $this->requests->dealerCustomerTransmittalCompletedUnits($pageRecords, $user)
                    ->pluck('lto_records.id')
                    ->flip();
            }
        } else {
            $hasPhysicalPlateOption = ! $isCnc && ($hasPhysicalPlateOption
                || (clone $formsQuery)
                    ->where('customer_transmittals.type', CustomerTransmittal::TYPE_PHYSICAL_PLATE)
                    ->exists());
            if ($typeFilter !== '') {
                if ($typeFilter === CustomerTransmittal::TYPE_FINANCING) {
                    $formsQuery->where($applyCncFormsScope);
                } elseif ($typeFilter === CustomerTransmittal::TYPE_CASH) {
                    $formsQuery->where($applyDealerFormsScope);
                } else {
                    $formsQuery->where('customer_transmittals.type', $typeFilter);
                }
            }
            if ($brandFilter !== '') {
                $normalizedBrand = mb_strtoupper(VehicleBrands::normalize($brandFilter));
                $formsQuery->where(function (Builder $q) use ($normalizedBrand) {
                    $q->whereHas('records', fn (Builder $rq) => $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]))
                        ->orWhereHas('orCrRecords', fn (Builder $rq) => $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]))
                        ->orWhereHas('originalCrRecords', fn (Builder $rq) => $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]))
                        ->orWhereHas('plateRecords', fn (Builder $rq) => $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]))
                        ->orWhereHas('transferredRecords', fn (Builder $rq) => $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]));
                });
            }
            if ($branchFilter !== '') {
                $branchNames = VehicleBranches::normalizedNamesFor($branchFilter);
                $upperBranch = mb_strtoupper($branchFilter);
                $matchBranch = fn (Builder $rq) => $branchNames !== []
                    ? $rq->whereIn(DB::raw("UPPER(REPLACE(TRIM(COALESCE(lto_records.branch, '')), 'ñ', 'Ñ'))"), $branchNames)
                    : $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.branch, ''))) = ?", [$upperBranch]);
                $formsQuery->where(function (Builder $q) use ($matchBranch) {
                    $q->whereHas('records', $matchBranch)
                        ->orWhereHas('orCrRecords', $matchBranch)
                        ->orWhereHas('originalCrRecords', $matchBranch)
                        ->orWhereHas('plateRecords', $matchBranch)
                        ->orWhereHas('transferredRecords', $matchBranch);
                });
            }
            if ($bankFilter !== '' && $isCnc) {
                $upperBank = mb_strtoupper($bankFilter);
                $bankMatcher = fn (Builder $rq) => $rq->whereRaw("UPPER(TRIM(COALESCE(lto_records.financing_company, ''))) = ?", [$upperBank]);
                $formsQuery->where(fn (Builder $forms) => $forms->whereHas('records', $bankMatcher)->orWhereHas('originalCrRecords', $bankMatcher));
            }
            if ($areaFilter !== '' && ! $areaRestricted) {
                $aliases = $this->requests->areaAliases($areaFilter);
                $formsQuery->where(function (Builder $q) use ($aliases) {
                    $q->whereHas('records', fn (Builder $rq) => $rq->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases))
                        ->orWhereHas('orCrRecords', fn (Builder $rq) => $rq->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases))
                        ->orWhereHas('originalCrRecords', fn (Builder $rq) => $rq->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases))
                        ->orWhereHas('plateRecords', fn (Builder $rq) => $rq->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases))
                        ->orWhereHas('transferredRecords', fn (Builder $rq) => $rq->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases));
                });
            }
            if ($search !== '') {
                $term = '%'.$search.'%';
                $recordMatcher = function (Builder $rq) use ($term) {
                    $rq->where(function (Builder $match) use ($term) {
                        foreach (['cs_no', 'customer', 'plate_assignment', 'engine_no', 'chassis_no', 'mv_file_no', 'branch', 'brand', 'model', 'region', 'financing_company', 'request_series_code'] as $field) {
                            $match->orWhere('lto_records.'.$field, 'like', $term);
                        }
                    });
                };
                $formsQuery->where(function (Builder $q) use ($term, $search, $recordMatcher) {
                    CustomerTransmittal::applyReferenceSearch($q, $search);
                    $q->orWhere('customer_transmittals.prepared_by_name', 'like', $term)
                        ->orWhere('customer_transmittals.received_by', 'like', $term)
                        ->orWhere('customer_transmittals.type', 'like', $term)
                        ->orWhereHas('records', $recordMatcher)
                        ->orWhereHas('orCrRecords', $recordMatcher)
                        ->orWhereHas('originalCrRecords', $recordMatcher)
                        ->orWhereHas('plateRecords', $recordMatcher)
                        ->orWhereHas('transferredRecords', $recordMatcher);
                });
            }

            if ($sortBy !== '') {
                $formsQuery->orderBy(
                    LtoRecord::select($sortBy)
                        ->where(function (Builder $link) {
                            $link->whereColumn('lto_records.customer_transmittal_id', 'customer_transmittals.id')
                                ->orWhereColumn('lto_records.or_cr_transmittal_id', 'customer_transmittals.id')
                                ->orWhereColumn('lto_records.original_cr_transmittal_id', 'customer_transmittals.id')
                                ->orWhereColumn('lto_records.physical_plate_transmittal_id', 'customer_transmittals.id')
                                ->orWhereColumn('lto_records.transferred_transmittal_id', 'customer_transmittals.id');
                        })
                        ->orderBy('lto_records.id')
                        ->limit(1),
                    $sortOrder
                );
            }
            $formsQuery->orderByDesc('customer_transmittals.id');

            $recordLoader = fn ($q) => $q->orderBy('lto_records.id')->with([
                'creator',
                'customerTransmittal',
                'orCrTransmittal',
                'physicalPlateTransmittal',
                'originalCrTransmittal',
                'transferredTransmittal',
                'dealerReceiptDocuments',
                'originalCrConfirmedBy',
                'bankTransmittalCompletedBy',
                'importedRegistrationDocuments',
                'activeTransferRequest',
                'latestTransferRequest',
                'latestAcceptedTransferRequest.assignedTo',
                'paymentRequests' => fn ($rq) => $rq
                    ->whereIn('payment_requests.id', $visibleRequestIds)
                    ->with(['items.registrationDocuments', 'activeTransferRequest', 'latestTransferRequest'])
                    ->orderByDesc('payment_requests.id'),
            ]);
            $transmittals = $formsQuery
                ->with([
                    'preparedBy',
                    'uploadedBy',
                    'bankReceiptUploadedBy',
                    'records' => $recordLoader,
                    'orCrRecords' => $recordLoader,
                    'plateRecords' => $recordLoader,
                    'originalCrRecords' => $recordLoader,
                    'transferredRecords' => $recordLoader,
                ])
                ->paginate($perPage)
                ->withQueryString();
        }

        $tablePreferences = $user->lto_table_preferences ?? ['column_widths' => [], 'row_height' => null, 'row_heights' => []];
        $vehicleFields = VehicleFields::orderedTableDefinitions($tablePreferences['column_order'] ?? []);

        return response()->view('customer-transmittals.index', [
            'showForms' => $showForms,
            'transmittalStatus' => $transmittalStatus,
            'preparingTransmittals' => $preparingTransmittals,
            'canManage' => $canManage,
            'hasPhysicalPlateOption' => $hasPhysicalPlateOption,
            'transmittals' => $transmittals,
            'units' => $units,
            'linkedFormIds' => $linkedFormIds,
            'dealerReceiptEligibleIds' => $dealerReceiptEligibleIds,
            'dealerReceiptAwaitingIds' => $dealerReceiptAwaitingIds,
            'dealerReceiptCompletedIds' => $dealerReceiptCompletedIds,
            'rejectedTransferRetries' => $rejectedTransferRetries,
            'vehicleFields' => $vehicleFields,
            'tablePreferences' => $tablePreferences,
            'areas' => $areas,
            'brands' => $brands,
            'branches' => $branches,
            'banks' => $banks,
            'search' => $search,
            'typeFilter' => $typeFilter,
            'brandFilter' => $brandFilter,
            'branchFilter' => $branchFilter,
            'bankFilter' => $bankFilter,
            'areaFilter' => $areaFilter,
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $request->user();
        abort_unless($this->workflow->canManage($user), 403);
        $transmittalLabel = $user->transmittalLabel();

        $rawIds = old('record_ids', $request->input('record_ids', $request->input('records', $request->input('record_id', []))));
        if (! is_array($rawIds)) {
            $rawIds = array_filter(array_map('trim', explode(',', (string) $rawIds)));
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn (int $id) => $id > 0)));
        if ($ids === []) {
            return redirect()->route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal'])
                ->with('error', 'Select at least one Pending Transmittal vehicle to preview a '.$transmittalLabel.'.');
        }

        $requestedType = $request->input('type', $request->input('destination', $request->input('target')));

        try {
            $preview = $this->workflow->preview($user, $ids, filled($requestedType) ? (string) $requestedType : null, $request->boolean('configure'));
        } catch (ValidationException $exception) {
            return redirect()->route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal'])
                ->with('error', $exception->validator->errors()->first());
        }

        return response()->view('customer-transmittals.create', [
            'records' => $preview['records'],
            'previewVehicles' => $preview['vehicles'],
            'type' => $preview['type'],
            'header' => $preview['header'],
            'isPartial' => $preview['is_partial'] ?? false,
            'canChooseDealer' => $preview['can_choose_dealer'] ?? true,
            'canChooseCnc' => $preview['can_choose_cnc'] ?? false,
            'preparedByName' => (string) old('prepared_by_name', $request->input('prepared_by_name', $user->name)),
            'receivedBy' => (string) old('received_by', $request->input('received_by', '')),
            'transmittalDate' => now('Asia/Manila')->format('F d, Y'),
        ] + array_intersect_key($preview, array_flip([
            'documentScoped', 'isMixedFollowUp', 'stepNumber', 'stepDestination', 'includeOriginalCr', 'includePhysicalPlate',
            'canIncludeOriginalCr', 'canIncludePhysicalPlate', 'canIncludeAllDocuments',
            'canIncludeOriginalCrForDealer', 'canPrioritizeCnc', 'hasOutstandingBalance', 'allZeroBalance', 'allWithBalance',
            'transferFromArea', 'transferToArea',
        ])));
    }

    public function store(Request $request): Response
    {
        abort_unless($this->workflow->canManage($request->user()), 403);
        $transmittalLabel = $request->user()->transmittalLabel();
        $validated = $request->validate([
            'record_ids' => ['required', 'array', 'min:1', 'max:200'],
            'record_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'type' => ['nullable', Rule::in([
                CustomerTransmittal::TYPE_CASH,
                CustomerTransmittal::TYPE_FINANCING,
                CustomerTransmittal::TYPE_OR_CR,
                CustomerTransmittal::TYPE_PHYSICAL_PLATE,
                CustomerTransmittal::TYPE_ORIGINAL_CR,
                CustomerTransmittal::TYPE_TRANSFERRED,
                'dealer',
                'cnc',
            ])],
            'prepared_by_name' => ['nullable', 'string', 'max:255'],
            'received_by' => ['nullable', 'string', 'max:255'],
        ]);
        $type = $validated['type'] ?? null;
        if (in_array(strtolower((string) $type), ['dealer', 'cash'], true)) {
            $type = CustomerTransmittal::TYPE_CASH;
        } elseif (in_array(strtolower((string) $type), ['cnc', 'financing'], true)) {
            $type = CustomerTransmittal::TYPE_FINANCING;
        }

        $beforeVehicles = [];
        foreach (\App\Models\LtoRecord::query()->whereKey($validated['record_ids'])->get() as $rec) {
            $beforeVehicles[$rec->id] = $rec->only([
                'customer_transmittal_id', 'or_cr_transmittal_id', 'physical_plate_transmittal_id',
                'original_cr_transmittal_id', 'customer_transmittal_includes_plate',
            ]);
        }

        $transmittal = $this->workflow->create($request->user(), $validated['record_ids'], $type,
            $validated['received_by'] ?? null, $validated['prepared_by_name'] ?? null, $this->includedDocuments($request));
        if ($transmittal->isTransferred()) {
            $transmittalLabel = $transmittal->typeLabel();
        }

        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'transmittal.created',
            description: "Created {$transmittalLabel} form {$transmittal->reference()} for ".count($validated['record_ids']).' vehicle(s).',
            subject: $transmittal,
            subjectLabel: $transmittal->reference(),
            beforeState: ['vehicles' => $beforeVehicles],
            afterState: ['id' => $transmittal->id, 'reference' => $transmittal->reference(), 'type' => $transmittal->type],
            undoHandler: 'undo_transmittal_created',
            undoPayload: ['transmittal_id' => $transmittal->id, 'vehicles' => $beforeVehicles],
            actor: $request->user(),
            request: $request,
        );

        $redirectParams = ['from' => NavigationContext::TRANSMITTALS];
        if (count($validated['record_ids']) >= 2) {
            $redirectParams['group_view'] = 1;
        }

        return redirect(UnifiedShowUrl::forTransmittal($transmittal, user: $request->user(), params: $redirectParams))
            ->with('success', $transmittalLabel.' form created. Print it, have it signed, then upload the signed scan to complete transmittal for these vehicles.');
    }

    public function show(Request $request, CustomerTransmittal $transmittal): Response
    {
        $this->authorizeTransmittal($request, $transmittal);
        $user = $request->user();
        $record = UnifiedShowUrl::resolveRecordForTransmittal($transmittal, $user);
        if ($record !== null) {
            $params = NavigationContext::queryParams($request, $user);
            if (! isset($params['from'])) {
                $params['from'] = NavigationContext::TRANSMITTALS;
            }

            return redirect(UnifiedShowUrl::forTransmittal($transmittal, $record, $user, $params));
        }

        $transmittalSection = app(\App\Services\UnifiedShowData::class)->transmittalSectionData($transmittal, $user, false);

        return response()->view('lto.show', [
            ...$transmittalSection,
            'record' => null,
            'activeSection' => 'transmittal',
            'requestedSection' => 'transmittal',
            'transmittalSection' => $transmittalSection,
        ]);
    }

    public function print(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($this->workflow->canMutateForm($request->user(), $transmittal), 403);
        $this->authorizeTransmittal($request, $transmittal);

        return response()->view(
            'customer-transmittals.print',
            app(\App\Services\UnifiedShowData::class)->transmittalSectionData($transmittal, $request->user(), true)
        );
    }

    public function export(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($this->workflow->canMutateForm($request->user(), $transmittal), 403);
        $this->authorizeTransmittal($request, $transmittal);

        return response($this->pdf->render($transmittal), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.ExportFilename::make($transmittal->reference(), $request->user(), 'pdf').'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function upload(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($this->workflow->canMutateForm($request->user(), $transmittal), 403);
        $this->authorizeTransmittal($request, $transmittal);
        abort_if($transmittal->isTransmitted(), 409, 'The signed transmittal has already been uploaded.');
        $request->validate([
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png',
                'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $beforeTransmittal = $transmittal->getAttributes();
        $this->workflow->upload($transmittal, $request->user(), $request->file('document'));

        $freshTransmittal = $transmittal->fresh();
        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'transmittal.signed_scan.uploaded',
            description: "Uploaded signed scan ({$freshTransmittal->original_name}) for transmittal {$freshTransmittal->reference()}.",
            subject: $freshTransmittal,
            subjectLabel: $freshTransmittal->reference(),
            beforeState: ['status' => $beforeTransmittal['status'] ?? null],
            afterState: ['status' => $freshTransmittal->status, 'original_name' => $freshTransmittal->original_name],
            undoHandler: 'undo_transmittal_state',
            undoPayload: ['transmittal_id' => $freshTransmittal->id, 'transmittal_before' => $beforeTransmittal],
            actor: $request->user(),
            request: $request,
        );
        $successMessage = match (true) {
            $freshTransmittal->isTransferred() => 'Signed transmittal uploaded and returned to '.$freshTransmittal->document_plan['to_area'].' LTO.',
            $freshTransmittal->isDocumentScoped() => 'Signed transmittal uploaded for '.($freshTransmittal->isCncDestination() ? 'CNC' : 'Dealer').'.',
            $freshTransmittal->isPartial() && ! $freshTransmittal->isPhysicalPlate() => $freshTransmittal->isFinancing()
                ? 'Signed OR/CR transmittal uploaded. The transmittal stays Pending Transmittal (CNC) until CNC confirms Bank/Company Transmittal and each physical plate is confirmed and transmitted.'
                : 'Signed OR/CR transmittal uploaded. Dealer OR/CR receiving is now available. The transmittal stays Pending Transmittal (Dealer) until each physical plate is confirmed, transmitted, and received.',
            $freshTransmittal->isCncDestination() => 'Signed transmittal uploaded. Status is Pending Transmittal (CNC) until CNC confirms Bank/Company Transmittal.',
            default => 'Signed transmittal uploaded. Status is Pending Transmittal (Dealer) until Dealer completes customer receiving.',
        };

        $redirectUrl = $this->transmittalRedirectUrl($request, $transmittal);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $successMessage,
                'redirect_url' => $redirectUrl,
            ]);
        }

        return redirect($redirectUrl)
            ->with('success', $successMessage);
    }

    public function undo(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($this->workflow->canMutateForm($request->user(), $transmittal), 403);
        $this->authorizeTransmittal($request, $transmittal);
        $beforeTransmittal = $transmittal->getAttributes();
        $archive = \App\Services\UserActivityLogger::archiveFile($transmittal->disk, $transmittal->path);
        $this->workflow->undo($transmittal, $request->user());

        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'transmittal.signed_scan.undone',
            description: "Undid signed scan upload on transmittal {$transmittal->reference()}.",
            subject: $transmittal,
            subjectLabel: $transmittal->reference(),
            beforeState: ['status' => $beforeTransmittal['status'] ?? null, 'original_name' => $beforeTransmittal['original_name'] ?? null],
            afterState: ['status' => CustomerTransmittal::STATUS_PENDING],
            undoHandler: 'undo_transmittal_state',
            undoPayload: ['transmittal_id' => $transmittal->id, 'transmittal_before' => $beforeTransmittal, 'archive' => $archive],
            actor: $request->user(),
            request: $request,
        );

        return redirect($this->transmittalRedirectUrl($request, $transmittal, '#signedTransmittal'))
            ->with('success', 'Signed transmittal upload undone. The vehicles are Pending Transmittal (LTO) again. You can now upload a replacement signed scan.');
    }

    private function transmittalRedirectUrl(Request $request, CustomerTransmittal $transmittal, string $standaloneHash = ''): string
    {
        $returnRecordId = (int) $request->input('return_record_id', 0);
        if ($returnRecordId > 0) {
            $linkedRecord = $transmittal->linkedRecords()->firstWhere('id', $returnRecordId);
            if ($linkedRecord) {
                return route('lto.show', [
                    'record' => $linkedRecord,
                    'section' => 'transmittal',
                    'transmittal_id' => $transmittal->id,
                    ...NavigationContext::queryParams($request, $request->user()),
                ]).'#section-transmittal';
            }
        }

        return UnifiedShowUrl::forTransmittal(
            $transmittal,
            user: $request->user(),
            params: NavigationContext::queryParams($request, $request->user()) ?: ['from' => NavigationContext::TRANSMITTALS],
            hash: $standaloneHash !== '' ? $standaloneHash : '#section-transmittal'
        );
    }

    public function refresh(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($this->workflow->canMutateForm($request->user(), $transmittal), 403);
        $this->authorizeTransmittal($request, $transmittal);
        $beforeTransmittal = $transmittal->getAttributes();
        $this->workflow->refresh($transmittal, $request->user(), $this->includedDocuments($request));

        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'transmittal.refreshed',
            description: "Refreshed transmittal form {$transmittal->reference()}.",
            subject: $transmittal,
            subjectLabel: $transmittal->reference(),
            beforeState: ['records_count' => $beforeTransmittal['records_count'] ?? null],
            afterState: ['records_count' => $transmittal->fresh()->records_count],
            undoHandler: 'undo_transmittal_state',
            undoPayload: ['transmittal_id' => $transmittal->id, 'transmittal_before' => $beforeTransmittal],
            actor: $request->user(),
            request: $request,
        );

        return redirect($this->transmittalRedirectUrl($request, $transmittal))
            ->with('success', 'Transmittal form refreshed with the current vehicle information. Print and sign this refreshed form before uploading its scan; discard any previous printed copy.');
    }

    private function includedDocuments(Request $request): ?array
    {
        if (! $request->hasAny(['include_original_cr', 'include_physical_plate', 'step_destination'])) {
            return null;
        }

        $request->validate([
            'include_original_cr' => ['required', 'boolean'],
            'include_physical_plate' => ['required', 'boolean'],
            'step_destination' => ['nullable', Rule::in(['dealer', 'cnc'])],
        ]);

        return array_filter([
            'destination' => $request->input('step_destination'),
            'original_cr' => $request->boolean('include_original_cr'),
            'physical_plate' => $request->boolean('include_physical_plate'),
        ], fn ($value) => $value !== null);
    }

    public function preview(Request $request, CustomerTransmittal $transmittal): Response
    {
        $this->authorizeTransmittal($request, $transmittal);
        abort_unless($transmittal->isTransmitted(), 404);
        abort_unless(in_array($transmittal->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);
        try {
            $stream = Storage::disk($transmittal->disk)->readStream($transmittal->path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('The signed transmittal is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);
            abort(404, 'The signed transmittal could not be retrieved.');
        }

        $download = $request->boolean('download');
        $safeFilename = basename(str_replace(['\\', '"', "\r", "\n"], ['/', '', '', ''], $transmittal->original_name ?: 'signed-transmittal.pdf')) ?: 'signed-transmittal.pdf';
        $disposition = $download
            ? 'attachment; filename="'.$safeFilename.'"'
            : 'inline; filename="signed-transmittal"';

        return response()->stream(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $transmittal->mime_type,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function uploadBankReceipt(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($request->user()?->can('confirm-bank-transmittal'), 403);
        $this->authorizeTransmittal($request, $transmittal);
        abort_unless($this->workflow->canAccessBankTransmittal($request->user(), $transmittal), 403, 'Transmittal Receipt is restricted to CNC users with access to this area.');
        abort_if($transmittal->hasBankReceipt(), 409, 'The Transmittal Receipt has already been uploaded.');

        $request->validate([
            'bank_receipt' => [
                'required', 'file', 'mimes:pdf,jpg,jpeg,png',
                'mimetypes:application/pdf,image/jpeg,image/png', 'extensions:pdf,jpg,jpeg,png', 'max:10240',
            ],
        ]);

        $beforeTransmittal = $transmittal->getAttributes();
        $this->workflow->uploadBankReceipt($transmittal, $request->user(), $request->file('bank_receipt'));

        $fresh = $transmittal->fresh();
        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'transmittal.bank_receipt.uploaded',
            description: "Uploaded bank transmittal receipt ({$fresh->bank_receipt_original_name}) for {$fresh->reference()}.",
            subject: $fresh,
            subjectLabel: $fresh->reference(),
            beforeState: ['bank_receipt_original_name' => $beforeTransmittal['bank_receipt_original_name'] ?? null],
            afterState: ['bank_receipt_original_name' => $fresh->bank_receipt_original_name],
            undoHandler: 'undo_transmittal_state',
            undoPayload: ['transmittal_id' => $fresh->id, 'transmittal_before' => $beforeTransmittal],
            actor: $request->user(),
            request: $request,
        );

        $redirectUrl = $this->transmittalRedirectUrl($request, $transmittal, '#bankTransmittalReceipt');
        $successMessage = 'Transmittal Receipt uploaded. Transmittal is now marked as Completed.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $successMessage,
                'redirect_url' => $redirectUrl,
            ]);
        }

        return redirect($redirectUrl)
            ->with('success', $successMessage);
    }

    public function undoBankReceipt(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($request->user()?->can('confirm-bank-transmittal'), 403);
        $this->authorizeTransmittal($request, $transmittal);
        abort_unless($this->workflow->canAccessBankTransmittal($request->user(), $transmittal), 403, 'Transmittal Receipt is restricted to CNC users with access to this area.');

        $beforeTransmittal = $transmittal->getAttributes();
        $archive = \App\Services\UserActivityLogger::archiveFile($transmittal->bank_receipt_disk, $transmittal->bank_receipt_path);
        $this->workflow->undoBankReceipt($transmittal, $request->user());

        \App\Services\UserActivityLogger::record(
            module: 'Transmittal',
            action: 'transmittal.bank_receipt.undone',
            description: "Undid bank transmittal receipt upload on {$transmittal->reference()}.",
            subject: $transmittal,
            subjectLabel: $transmittal->reference(),
            beforeState: ['bank_receipt_original_name' => $beforeTransmittal['bank_receipt_original_name'] ?? null],
            afterState: ['bank_receipt_original_name' => null],
            undoHandler: 'undo_transmittal_state',
            undoPayload: ['transmittal_id' => $transmittal->id, 'transmittal_before' => $beforeTransmittal, 'archive' => $archive],
            actor: $request->user(),
            request: $request,
        );

        return redirect($this->transmittalRedirectUrl($request, $transmittal, '#bankTransmittalReceipt'))
            ->with('success', 'Transmittal Receipt upload undone. Transmittal completion has been reverted.');
    }

    public function previewBankReceipt(Request $request, CustomerTransmittal $transmittal): Response
    {
        abort_unless($request->user()?->can('confirm-bank-transmittal'), 403);
        $this->authorizeTransmittal($request, $transmittal);
        abort_unless($this->workflow->canAccessBankTransmittal($request->user(), $transmittal), 403, 'Transmittal Receipt is restricted to CNC users with access to this area.');
        abort_unless($transmittal->hasBankReceipt(), 404);
        abort_unless(in_array($transmittal->bank_receipt_mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        try {
            $stream = Storage::disk($transmittal->bank_receipt_disk)->readStream($transmittal->bank_receipt_path);
            if (! is_resource($stream)) {
                throw new \RuntimeException('The Transmittal Receipt is unavailable.');
            }
        } catch (Throwable $exception) {
            report($exception);
            abort(404, 'The Transmittal Receipt could not be retrieved.');
        }

        $download = $request->boolean('download');
        $safeFilename = basename(str_replace(['\\', '"', "\r", "\n"], ['/', '', '', ''], $transmittal->bank_receipt_original_name ?: 'bank-transmittal-receipt.pdf')) ?: 'bank-transmittal-receipt.pdf';
        $disposition = $download
            ? 'attachment; filename="'.$safeFilename.'"'
            : 'inline; filename="bank-transmittal-receipt"';

        return response()->stream(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $transmittal->bank_receipt_mime_type,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function authorizeTransmittal(Request $request, CustomerTransmittal $transmittal): void
    {
        $this->authorizeViewer($request);
        abort_unless($this->workflow->visibleTransmittals($request->user())->whereKey($transmittal->id)->exists(), 404);
    }

    private function authorizeViewer(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->can('view-customer-transmittals'), 403);
    }
}
