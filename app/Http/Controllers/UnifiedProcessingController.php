<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferRequest;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\DealerReceiptWorkflow;
use App\Services\ExcelTheme;
use App\Services\LtoRequestDraft;
use App\Services\LtoRequestWorkflow;
use App\Services\PendingVehicleImport;
use App\Services\RfpRates;
use App\Support\ExportFilename;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleFields;
use App\Support\WorkflowCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** The shared LTO vehicle and payment request index. */
class UnifiedProcessingController extends Controller
{
    public function __construct(private readonly LtoRequestWorkflow $workflow) {}

    public function index(Request $request)
    {
        $request->validate([
            'scope' => ['nullable', Rule::in(['unrequested', 'all', 'units', 'requests'])],
            'unit_search' => 'nullable|string|max:255',
            'request_search' => 'nullable|string|max:255',
            'search' => 'nullable|string|max:255',
            'brand' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:255',
            'unit_branch' => 'nullable|string|max:255',
            'area' => 'nullable|string|max:80',
            'from_region' => 'nullable|string|max:80',
            'bank' => 'nullable|string|max:255',
            'processor' => 'nullable|string|max:255',
            'unit_status' => 'nullable|string|max:50',
            'transmittal_status' => ['nullable', 'string', Rule::in(array_keys(LtoRequestWorkflow::TRANSMITTAL_STATUS_LABELS + LtoRequestWorkflow::LTO_TRANSMITTAL_STATUS_LABELS + LtoRequestWorkflow::TRANSMITTAL_STATUS_ALIASES))],
            'rfp_status' => 'nullable|string|max:50',
            'status' => 'nullable|string|max:50',
            'release_month' => 'nullable|date_format:Y-m',
            'request_type' => ['nullable', Rule::in(['for_rfp', LtoRequestWorkflow::REGISTRATION, LtoRequestWorkflow::SHORT_PAYMENT])],
            'rfp_type' => ['nullable', Rule::in(['registration', 'short_payment'])],
            'rfp_selected_record' => 'nullable|integer|min:1',
            'sort_by' => ['nullable', Rule::in(['id', ...array_keys(VehicleFields::definitions())])],
            'sort_order' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => 'nullable|integer|min:1|max:100',
            'units_per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'units_page' => 'nullable|integer|min:1',
        ]);

        $user = $request->user();
        $liveSearch = $request->routeIs('lto.search');
        [$importDraft, $importDrafts] = ! $liveSearch && $user->can('manage-vehicle-records')
            ? app(PendingVehicleImport::class)->activeAndAllSummaries($request)
            : [null, []];
        $search = trim((string) ($request->filled('search') ? $request->input('search')
            : ($request->filled('unit_search') ? $request->input('unit_search') : $request->input('request_search', ''))));
        $unitSearch = $request->filled('unit_search') ? (string) $request->input('unit_search') : $search;
        $requestSearch = $request->filled('request_search') ? (string) $request->input('request_search') : $search;
        if ($liveSearch && $search === '') {
            return response()->json(['vehicles' => [], 'requests' => [], 'files' => []])->header('Cache-Control', 'private, no-store');
        }
        [$completionStatus, $transmittalStatus, $unitStatus] = $this->vehicleStatusFilters($request);
        $hasVehicleStatusFilter = $completionStatus !== '' || $transmittalStatus !== '';
        $rfpStatus = (string) $request->input('rfp_status', '');
        $branch = (string) ($request->input('branch') ?: $request->input('unit_branch', ''));
        $area = (string) ($request->input('area') ?: $request->input('from_region', ''));
        $brand = (string) $request->input('brand', '');
        $bank = (string) $request->input('bank', '');
        $releaseMonth = (string) $request->input('release_month', '');
        $processor = '';
        $processors = collect();
        $selectedProcessorUser = null;
        $isUnassignedProcessor = false;

        if ($user->isLTOSupervisor() || $user->isITAdmin() || $user->isLTOAdmin()) {
            $processor = (string) $request->input('processor', '');
            $isUnassignedProcessor = strtolower(trim($processor)) === 'unassigned';
            $processorsQuery = User::query()
                ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])
                ->where('role', User::ROLE_LTO_STAFF);

            $processors = $processorsQuery->orderBy('name')
                ->get(['id', 'name', 'username', 'staff_code', 'role', 'status', 'region', 'accessible_areas', 'branch'])
                ->filter(function (User $staff) use ($user, $area): bool {
                    if ($user->isLTOSupervisor() || ! $user->hasAllAreaAccess()) {
                        $allowedAreas = $user->accessibleAreas();
                        if ($allowedAreas === [] || array_intersect($allowedAreas, $staff->accessibleAreas()) === []) {
                            return false;
                        }
                    }
                    if ($area !== '') {
                        return $staff->canAccessArea($area);
                    }

                    return true;
                })
                ->values();

            if ($processor !== '' && ! $isUnassignedProcessor) {
                $selectedProcessorUser = is_numeric($processor)
                    ? $processors->firstWhere('id', (int) $processor)
                    : $processors->first(fn ($u) => strcasecmp($u->username, $processor) === 0 || strcasecmp($u->name, $processor) === 0);

                if (! $selectedProcessorUser && ($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
                    $selectedProcessorUser = is_numeric($processor)
                        ? User::find((int) $processor)
                        : User::where('username', $processor)->orWhere('name', $processor)->first();
                }
            }
        }
        $forRfp = $request->input('request_type') === 'for_rfp';
        $requestType = $forRfp ? '' : (string) $request->input('request_type', '');
        $rfpType = (string) $request->input('rfp_type', '');
        $rfpSelectedRecordId = ! $liveSearch && $rfpType !== '' && $request->filled('rfp_selected_record') && $user->can('create-payment-requests')
            ? $request->integer('rfp_selected_record')
            : null;
        $request->query->remove('rfp_selected_record');
        $scope = $forRfp ? 'units' : ($request->input('scope') ?: match (true) {
            $hasVehicleStatusFilter && $rfpStatus !== '' => 'all',
            $rfpStatus !== '' || $requestType !== '' => 'requests',
            $hasVehicleStatusFilter || $request->filled('unit_branch') => 'units',
            $search !== '' => 'all',
            default => 'all',
        });

        // Card totals retain the active search and shared filters, but precede status filters.
        $baseUnits = $this->unitQuery($user, $unitSearch, $brand, $branch, $area, $selectedProcessorUser, $isUnassignedProcessor, $bank);
        $baseRequests = $this->requestQuery($user, $requestSearch, $brand, $branch, $area, $requestType, $selectedProcessorUser, $isUnassignedProcessor, $bank);
        if ($releaseMonth !== '') {
            $releasePeriod = CarbonImmutable::createFromFormat('!Y-m', $releaseMonth, 'Asia/Manila');
            $releaseStart = $releasePeriod->startOfMonth()->toDateString();
            $releaseEnd = $releasePeriod->addMonth()->startOfMonth()->toDateString();
            $baseUnits->where('lto_records.release_date', '>=', $releaseStart)
                ->where('lto_records.release_date', '<', $releaseEnd);
            $baseRequests->whereHas('items.record', fn (Builder $records) => $records
                ->where('lto_records.release_date', '>=', $releaseStart)
                ->where('lto_records.release_date', '<', $releaseEnd));
        }
        $eligible = $this->workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)->select('lto_records.id');
        $units = clone $baseUnits;
        if ($forRfp || $rfpType === 'registration') {
            $units->whereIn('lto_records.id', $eligible);
        } elseif ($rfpType === 'short_payment') {
            $units->whereIn('lto_records.id', $this->workflow->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, $user)->select('lto_records.id'));
        }
        $this->filterUnitStatus($units, $completionStatus, $user);
        $this->filterUnitStatus($units, $transmittalStatus, $user);
        $requests = clone $baseRequests;
        $this->filterRfpStatus($requests, $rfpStatus);
        if ($scope === 'requests' || $rfpStatus !== '' || $requestType !== '') {
            $matchingRequestIds = (clone $requests)->select('payment_requests.id');
            $units->whereHas('paymentRequests', fn (Builder $query) => $query
                ->whereIn('payment_requests.id', $matchingRequestIds));
        }
        $displayUnits = clone $units;
        if ($scope === 'unrequested') {
            $displayUnits->whereDoesntHave('paymentRequests', fn (Builder $q) => $q
                ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']));
        }
        if ($liveSearch) {
            return $this->searchResults($request, $displayUnits, $requests, $scope, $hasVehicleStatusFilter || $forRfp || $rfpType !== '');
        }

        $cardCacheContext = [
            'unit_search' => $unitSearch,
            'request_search' => $requestSearch,
            'brand' => $brand,
            'branch' => $branch,
            'area' => $area,
            'bank' => $bank,
            'release_month' => $releaseMonth,
            'request_type' => $requestType,
            'processor_id' => $selectedProcessorUser?->id,
            'unassigned' => $isUnassignedProcessor,
        ];
        $cardCounts = WorkflowCache::remember('lto-index-counts', $user, $cardCacheContext, function () use (
            $baseUnits, $baseRequests, $eligible, $user
        ): array {
            $totalUnits = (clone $baseUnits)->count();
            if ($totalUnits === 0) {
                $forRequestCount = 0;
                $fundsRequestedCount = 0;
                $closedUnitCount = 0;
                $transmittedCount = 0;
                $forShortPaymentCount = 0;
                $pendingPhysicalPlateCount = 0;
                $pendingReceiptUploadsCount = 0;
                $forUnitTransferCount = 0;
            } else {
                $forRequestCount = (clone $baseUnits)->whereIn('lto_records.id', $eligible)->count();
                $fundsRequestedCount = $this->workflow->activeRfpUnits(clone $baseUnits)->count();
                $closedUnitCount = $this->workflow->registeredUnits(clone $baseUnits, $user)->count();
                $transmittedCount = $this->workflow->transmittalStatusUnits(clone $baseUnits, $user, 'transmitted')->count();
                $forShortPaymentCount = $this->workflow->processingShortPaymentUnits(clone $baseUnits)->count();
                $pendingPhysicalPlateCount = $this->workflow->pendingPhysicalPlateUnits(clone $baseUnits, $user)->count();
                $pendingReceiptUploadsCount = $user->isDealerPortalViewer()
                    ? app(DealerReceiptWorkflow::class)->pendingDocuments(clone $baseUnits, $user)->count() : 0;
                $forUnitTransferCount = $user->can('view-area-transfers')
                    ? $this->workflow->outgoingTransferUnits(clone $baseUnits, $user)->count() : 0;
            }

            $closedCount = $this->workflow->closedRegistrationRequests(clone $baseRequests)->count();

            return compact(
                'totalUnits',
                'forRequestCount',
                'fundsRequestedCount',
                'closedUnitCount',
                'transmittedCount',
                'forShortPaymentCount',
                'pendingPhysicalPlateCount',
                'pendingReceiptUploadsCount',
                'forUnitTransferCount',
                'closedCount',
            );
        });
        $totalUnits = $cardCounts['totalUnits'];

        // Every filter uses the same table, with one row per visible vehicle.
        $includeUnits = true;
        $includeRequests = false;
        $vehicleTable = true;
        $requestComposer = app(LtoRequestDraft::class)->composer($request);
        $loadedById = [];
        $displayMatchesBaseCount = ! $forRfp
            && $rfpType === ''
            && $completionStatus === ''
            && $transmittalStatus === ''
            && $scope !== 'requests'
            && $rfpStatus === ''
            && $requestType === ''
            && $scope !== 'unrequested';
        $knownDisplayTotal = $displayMatchesBaseCount ? $totalUnits : null;
        $rows = $this->paginateRows($request, $displayUnits, $requestComposer['record']->id ?? $rfpSelectedRecordId, $loadedById, $knownDisplayTotal);
        $totalFilteredRows = $rows->total();
        $totalFilteredUnits = $scope === 'unrequested' ? (clone $units)->count() : $rows->total();

        // Compatibility data for existing links and consumers of the old index views.
        // Reuse already-loaded rows in memory when all filtered units fit on the current page.
        $recordsPerPage = (int) $request->input('per_page', 4);
        $recordsPage = max(1, (int) $request->input('page', 1));
        $canSliceRowsInMemory = $scope !== 'unrequested'
            && $totalFilteredUnits > 0
            && $totalFilteredUnits <= $rows->perPage()
            && $rows->currentPage() === 1;
        if ($totalFilteredUnits === 0) {
            $recordsItems = collect();
        } elseif ($canSliceRowsInMemory) {
            $sortField = $request->input('sort_by') ?: 'id';
            $isDesc = $this->sortDirection($request) === 'desc';
            $allLoadedRecords = $rows->getCollection()->pluck('record');
            $recordsItems = ($isDesc
                ? $allLoadedRecords->sortByDesc($sortField)
                : $allLoadedRecords->sortBy($sortField))
                ->forPage($recordsPage, $recordsPerPage)
                ->values();
        } else {
            $recordsItems = (clone $units)->orderBy($request->input('sort_by') ?: 'id', $this->sortDirection($request))
                ->forPage($recordsPage, $recordsPerPage)->get();
        }
        $records = (new LengthAwarePaginator($recordsItems, $totalFilteredUnits, $recordsPerPage, $recordsPage, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();
        $this->loadUnitRequests($records->getCollection(), $user, $loadedById);

        $processingPerPage = (int) $request->input('units_per_page', 4);
        $processingPage = max(1, (int) $request->input('units_page', 1));
        $reuseRecordsForProcessing = ! $request->filled('sort_by')
            && $this->sortDirection($request) === 'desc'
            && $processingPerPage === $recordsPerPage
            && $processingPage === $recordsPage;
        if ($totalFilteredUnits === 0) {
            $processingItems = collect();
        } elseif ($reuseRecordsForProcessing) {
            $processingItems = $records->getCollection()->values();
        } elseif ($canSliceRowsInMemory) {
            $processingItems = $rows->getCollection()->pluck('record')
                ->sortByDesc('id')
                ->forPage($processingPage, $processingPerPage)
                ->values();
        } else {
            $processingItems = (clone $units)->latest('id')->forPage($processingPage, $processingPerPage)->get();
        }
        $processingRecords = (new LengthAwarePaginator($processingItems, $totalFilteredUnits, $processingPerPage, $processingPage, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => 'units_page',
        ]))->withQueryString();
        if (! $reuseRecordsForProcessing && ! $canSliceRowsInMemory) {
            $this->loadUnitRequests($processingRecords->getCollection(), $user, $loadedById);
        }

        $rfpPerPage = (int) $request->input('per_page', 4);
        $rfps = ($totalUnits === 0 && $scope !== 'requests' && $rfpStatus === '' && $requestType === '')
            ? (new LengthAwarePaginator(collect(), 0, $rfpPerPage, max(1, (int) $request->input('page', 1)), [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]))->withQueryString()
            : (clone $requests)->withCount('items')
                ->latest('id')->paginate($rfpPerPage)->withQueryString();

        $cachedFilters = WorkflowCache::remember('lto-index-filters-v2', $user, [], function () use ($user): array {
            $observedRecordFilters = $this->workflow->visibleRecords($user)
                ->select('brand', 'branch', 'region')
                ->distinct()
                ->get();
            $observedBrands = $observedRecordFilters->pluck('brand')
                ->filter(fn ($value) => filled($value))
                ->merge($this->workflow->visibleRequests($user)
                    ->whereNotNull('brand')->where('brand', '<>', '')->distinct()->pluck('brand'))
                ->unique()
                ->values();
            $observedBranches = $observedRecordFilters->pluck('branch')
                ->filter(fn ($value) => filled($value))
                ->unique()
                ->sort()
                ->values();
            $filterOptions = VehicleBranches::filterOptionsFor($user, $observedBrands, $observedBranches, $observedRecordFilters);
            $banks = $user->isCNC()
                ? $this->workflow->visibleRecords($user)
                    ->whereNotNull('financing_company')
                    ->whereRaw("TRIM(financing_company) <> ''")
                    ->whereRaw("UPPER(TRIM(financing_company)) NOT IN ('N/A', 'NA', 'NONE', '-', 'CASH')")
                    ->distinct()
                    ->orderBy('financing_company')
                    ->pluck('financing_company')
                    ->map(fn ($value) => trim((string) $value))
                    ->filter()
                    ->unique(fn ($value) => mb_strtoupper($value))
                    ->sort()
                    ->values()
                    ->all()
                : [];

            return [
                'brands' => $filterOptions['brands'],
                'branches' => $filterOptions['branches'],
                'regions' => $filterOptions['regions'],
                'branch_catalog' => $filterOptions['branch_catalog'],
                'brand_regions' => $filterOptions['brand_regions'],
                'banks' => $banks,
            ];
        });
        $allBrands = collect($cachedFilters['brands']);
        $branchFilterCatalog = $cachedFilters['branch_catalog'] ?? [];
        $brandFilterRegions = $cachedFilters['brand_regions'] ?? [];
        $banks = collect($cachedFilters['banks']);
        $regions = $cachedFilters['regions'];

        $selectedArea = $area !== '' ? RfpRates::canonicalArea($area) : '';
        $selectedBrand = $brand !== '' ? mb_strtoupper(VehicleBrands::normalize($brand)) : '';
        if ($selectedBrand === '' && $branch !== '') {
            $matchedBranchEntry = collect($branchFilterCatalog)->first(
                fn (array $entry): bool => VehicleBranches::same($entry['branch'], $branch)
            );
            if ($matchedBranchEntry && count($matchedBranchEntry['brands'] ?? []) === 1) {
                $selectedBrand = $matchedBranchEntry['brands'][0];
            }
        }

        $brands = $selectedArea !== ''
            ? $allBrands->filter(function (string $brandOption) use ($brandFilterRegions, $selectedArea): bool {
                $entryRegions = $brandFilterRegions[$brandOption] ?? [];

                return $entryRegions === [] || in_array($selectedArea, $entryRegions, true);
            })->values()
            : $allBrands;

        $branches = ($selectedBrand !== '' || $selectedArea !== '')
            ? collect($branchFilterCatalog)
                ->filter(function (array $entry) use ($selectedBrand, $selectedArea): bool {
                    $matchesArea = $selectedArea === '' || $entry['regions'] === [] || in_array($selectedArea, $entry['regions'], true);
                    $matchesBrand = $selectedBrand === '' || in_array($selectedBrand, $entry['brands'], true);

                    return $matchesArea && $matchesBrand;
                })
                ->pluck('branch')
                ->values()
            : collect($cachedFilters['branches']);

        return view('lto.index', array_merge($cardCounts, compact(
            'scope', 'search', 'unitStatus', 'completionStatus', 'transmittalStatus', 'rfpStatus', 'rfpType', 'branch', 'area', 'bank', 'releaseMonth',
            'includeUnits', 'includeRequests', 'vehicleTable',
            'rows', 'records', 'processingRecords', 'rfps', 'brands', 'branches', 'banks',
            'allBrands', 'branchFilterCatalog', 'brandFilterRegions', 'selectedBrand',
            'regions', 'totalFilteredRows', 'totalFilteredUnits',
            'requestComposer', 'importDraft', 'importDrafts',
            'processors', 'processor', 'selectedProcessorUser'
        )));
    }

    /** Bounded suggestions reuse the table's filters without rendering or counting the entire index. */
    private function searchResults(Request $request, Builder $units, Builder $requests, string $scope, bool $filterRequestsByVehicle)
    {
        // Materialize the bounded vehicle scope once. Reusing the complete workflow
        // subquery for every document lookup can exceed SQLite's parser stack and
        // produces unnecessarily large SQL for live-search suggestions.
        $recordIds = (clone $units)
            ->select('lto_records.id')
            ->limit(500)
            ->pluck('lto_records.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        if ($scope === 'unrequested') {
            $requests->whereRaw('1 = 0');
        } elseif ($filterRequestsByVehicle) {
            if ($recordIds === []) {
                $requests->whereRaw('1 = 0');
            } else {
                $requests->whereHas('items', fn (Builder $items) => $items->whereIn('lto_record_id', $recordIds));
            }
        }
        $requestIds = (clone $requests)
            ->select('payment_requests.id')
            ->limit(500)
            ->pluck('payment_requests.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $user = $request->user();
        $isCnc = $user->isCNC();
        $vehicles = (clone $units)
            ->whereIn('lto_records.id', $recordIds)
            ->latest('lto_records.id')->limit(6)->get()
            ->map(fn ($record) => [
                'title' => $record->cs_no ?: 'Vehicle #'.$record->id,
                'detail' => collect([$record->customer, $record->model, $record->branch])->filter()->implode(' · '),
                'url' => route('lto.show', $record),
            ]);
        if ($isCnc) {
            return response()->json(['vehicles' => $vehicles, 'requests' => [], 'files' => []])
                ->header('Cache-Control', 'private, no-store');
        }

        $requestResults = (clone $requests)->latest('payment_requests.id')->limit(6)->get()
            ->map(fn ($rfp) => [
                'title' => $rfp->rfp_number,
                'detail' => collect([$rfp->request_series_code, $rfp->check_pay_to, $rfp->displayStatus()])->filter()->implode(' · '),
                'url' => \App\Support\UnifiedShowUrl::forRfp($rfp, user: $user),
            ]);
        $importedFiles = ImportedRegistrationDocument::query()->whereIn('lto_record_id', $recordIds)
            ->whereHas('ltoRecord', fn (Builder $records) => $records->whereNotNull('imported_closed_at'))
            ->with('ltoRecord:id,cs_no')->latest('id')->limit(6)->get()
            ->map(fn ($document) => [
                'title' => $document->original_name,
                'detail' => ImportedRegistrationDocument::TYPES[$document->document_type].' · '.$document->ltoRecord->cs_no,
                'url' => route('lto.imported-registration.download', [$document->lto_record_id, $document]),
            ]);
        $requestFiles = VehicleRegistrationDocument::query()
            ->join('payment_request_items as search_items', 'search_items.id', '=', 'vehicle_registration_documents.payment_request_item_id')
            ->whereIn('search_items.payment_request_id', $requestIds)
            ->select('vehicle_registration_documents.*')
            ->with('paymentRequestItem.paymentRequest:id,rfp_number')->latest('vehicle_registration_documents.id')->limit(6)->get()
            ->map(fn ($document) => [
                'title' => $document->original_name,
                'detail' => VehicleRegistrationDocument::TYPES[$document->document_type].' · '.$document->paymentRequestItem->paymentRequest->rfp_number,
                'url' => route('rfp.registration.download', [$document->paymentRequestItem->payment_request_id, $document->payment_request_item_id, $document]),
            ]);

        return response()->json([
            'vehicles' => $vehicles,
            'requests' => $requestResults,
            'files' => $importedFiles->concat($requestFiles)->values(),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Export the same visible vehicles selected by the LTO table's filters. */
    public function exportRecordsQuery(Request $request): Builder
    {
        $request->validate([
            'scope' => ['nullable', Rule::in(['unrequested', 'all', 'units', 'requests'])],
            'search' => 'nullable|string|max:255',
            'unit_search' => 'nullable|string|max:255',
            'request_search' => 'nullable|string|max:255',
            'brand' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:255',
            'unit_branch' => 'nullable|string|max:255',
            'area' => 'nullable|string|max:80',
            'from_region' => 'nullable|string|max:80',
            'bank' => 'nullable|string|max:255',
            'processor' => 'nullable|string|max:255',
            'unit_status' => 'nullable|string|max:50',
            'transmittal_status' => ['nullable', 'string', Rule::in(array_keys(LtoRequestWorkflow::TRANSMITTAL_STATUS_LABELS + LtoRequestWorkflow::LTO_TRANSMITTAL_STATUS_LABELS + LtoRequestWorkflow::TRANSMITTAL_STATUS_ALIASES))],
            'status' => 'nullable|string|max:50',
            'rfp_status' => 'nullable|string|max:50',
            'release_month' => 'nullable|date_format:Y-m',
            'request_type' => ['nullable', Rule::in(['for_rfp', LtoRequestWorkflow::REGISTRATION, LtoRequestWorkflow::SHORT_PAYMENT])],
            'rfp_type' => ['nullable', Rule::in(['registration', 'short_payment'])],
            'sort_by' => ['nullable', Rule::in(['id', ...array_keys(VehicleFields::definitions())])],
            'sort_order' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $user = $request->user();
        $search = trim((string) ($request->filled('search') ? $request->input('search')
            : ($request->filled('unit_search') ? $request->input('unit_search') : $request->input('request_search', ''))));
        $unitSearch = $request->filled('unit_search') ? (string) $request->input('unit_search') : $search;
        $requestSearch = $request->filled('request_search') ? (string) $request->input('request_search') : $search;
        $branch = (string) ($request->input('branch') ?: $request->input('unit_branch', ''));
        $area = (string) ($request->input('area') ?: $request->input('from_region', ''));
        $bank = (string) $request->input('bank', '');
        $processor = (string) $request->input('processor', '');
        $processorUser = null;
        $unassigned = false;
        if ($user->isLTOSupervisor() || $user->isITAdmin() || $user->isLTOAdmin()) {
            $unassigned = strtolower(trim($processor)) === 'unassigned';
            if ($processor !== '' && ! $unassigned) {
                $processorQuery = User::query();
                if ($user->isLTOSupervisor() || ! $user->hasAllAreaAccess()) {
                    $allowedAreas = $user->accessibleAreas();
                    $processorQuery->where('role', User::ROLE_LTO_STAFF)->whereRaw('LOWER(TRIM(status)) = ?', ['active']);
                    $candidate = is_numeric($processor)
                        ? $processorQuery->find((int) $processor)
                        : $processorQuery->where(fn (Builder $names) => $names->where('name', $processor)->orWhere('username', $processor))->first();
                    $processorUser = ($candidate
                        && $allowedAreas !== []
                        && array_intersect($allowedAreas, $candidate->accessibleAreas()) !== []
                        && ($area === '' || $candidate->canAccessArea($area)))
                        ? $candidate
                        : null;
                } else {
                    $processorUser = is_numeric($processor)
                        ? $processorQuery->find((int) $processor)
                        : $processorQuery->where(fn (Builder $names) => $names->where('name', $processor)->orWhere('username', $processor))->first();
                }
            }
        }
        $units = $this->unitQuery($user, $unitSearch, (string) $request->input('brand', ''), $branch, $area, $processorUser, $unassigned, $bank);
        if ($request->filled('release_month')) {
            $period = CarbonImmutable::createFromFormat('!Y-m', $request->input('release_month'), 'Asia/Manila');
            $units->where('lto_records.release_date', '>=', $period->startOfMonth()->toDateString())
                ->where('lto_records.release_date', '<', $period->addMonth()->startOfMonth()->toDateString());
        }
        [$completionStatus, $transmittalStatus] = $this->vehicleStatusFilters($request);
        $this->filterUnitStatus($units, $completionStatus, $user);
        $this->filterUnitStatus($units, $transmittalStatus, $user);
        $forRfp = $request->input('request_type') === 'for_rfp';
        $rfpType = (string) $request->input('rfp_type', '');
        if ($forRfp || $rfpType === 'registration') {
            $units->whereIn('lto_records.id', $this->workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)->select('lto_records.id'));
        } elseif ($rfpType === 'short_payment') {
            $units->whereIn('lto_records.id', $this->workflow->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, $user)->select('lto_records.id'));
        }
        $requestType = $forRfp ? '' : (string) $request->input('request_type', '');
        if ($request->input('scope') === 'requests' || $request->filled('rfp_status') || $requestType !== '') {
            $requests = $this->requestQuery($user, $requestSearch, (string) $request->input('brand', ''), $branch, $area, $requestType, $processorUser, $unassigned, $bank);
            $this->filterRfpStatus($requests, (string) $request->input('rfp_status', ''));
            $units->whereHas('paymentRequests', fn (Builder $matching) => $matching->whereIn('payment_requests.id', $requests->select('payment_requests.id')));
        }
        if ($request->input('scope') === 'unrequested') {
            $units->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']));
        }

        return $units;
    }

    public function exportTable(Request $request)
    {
        $validated = $request->validate([
            'rows' => 'required|array|min:1|max:101',
            'rows.*' => 'required|array|min:1|max:50',
            'rows.*.*' => 'present|nullable|string|max:10000',
        ]);
        $rows = array_map(fn ($row) => array_map(fn ($value) => (string) $value, $row), array_values($validated['rows']));
        $columnCount = count($rows[0]);
        abort_if($columnCount === 0, 422, 'The table has no columns to export.');
        foreach ($rows as $row) {
            abort_unless(count($row) === $columnCount, 422, 'The table rows do not have matching columns.');
        }

        $book = new Spreadsheet;
        $book->getProperties()->setTitle('GLS LTO Table Export');
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Visible Table');
        $widths = [];
        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);
        $lastRow = count($rows);
        foreach ($rows as $rowIndex => $values) {
            foreach (array_values($values) as $columnIndex => $value) {
                $sheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 1], $value, DataType::TYPE_STRING);
                if ($rowIndex === 0) {
                    $column = Coordinate::stringFromColumnIndex($columnIndex + 1);
                    $widths[$column] = min(40, max(12, mb_strlen($value) + 2));
                }
            }
        }

        (new ExcelTheme)->apply($sheet, $lastRow, $widths, 'Visible LTO Table');
        if ($lastRow > 1) {
            $sheet->getStyle("A2:{$lastColumn}{$lastRow}")->getAlignment()->setWrapText(true);
            foreach (array_slice($rows, 1, null, true) as $rowIndex => $values) {
                $lineCount = max(array_map(fn ($value) => substr_count($value, "\n") + 1, $values));
                $sheet->getRowDimension($rowIndex + 1)->setRowHeight(min(120, max(25, $lineCount * 16)));
            }
        }
        $writer = new Xlsx($book);

        return response()->streamDownload(function () use ($writer, $book) {
            try {
                $writer->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, ExportFilename::make('LTO_Table_Export', $request->user()), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function unitQuery($user, string $search, string $brand, string $branch, string $area, ?User $processorUser = null, bool $unassigned = false, string $bank = ''): Builder
    {
        $query = $user->can('create-payment-requests')
            ? $this->workflow->visibleRecordsForRegistration($user)
            : $this->workflow->visibleRecords($user);
        if ($brand !== '') {
            $normalizedBrand = mb_strtoupper(VehicleBrands::normalize($brand));
            $query->whereRaw("UPPER(TRIM(COALESCE(lto_records.brand, ''))) = ?", [$normalizedBrand]);
        }
        if ($branch !== '') {
            $branchNames = VehicleBranches::normalizedNamesFor($branch);
            if ($branchNames !== []) {
                $query->whereIn(DB::raw("UPPER(REPLACE(TRIM(COALESCE(lto_records.branch, '')), 'ñ', 'Ñ'))"), $branchNames);
            } else {
                $query->where('branch', $branch);
            }
        }
        if ($bank !== '') {
            $query->whereRaw('UPPER(TRIM(lto_records.financing_company)) = ?', [mb_strtoupper(trim($bank))]);
        }
        if ($area !== '' && $user->isCNC()) {
            $query->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $this->workflow->areaAliases($area));
        } elseif ($area !== '') {
            $aliases = $this->workflow->areaAliases($area);
            $query->where(fn (Builder $regions) => $regions
                ->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
                ->orWhere(fn (Builder $pending) => $pending
                    ->where('lto_records.transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                    ->whereIn(DB::raw('UPPER(TRIM(lto_records.transfer_to_area))'), $aliases))
                ->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn(DB::raw('UPPER(TRIM(to_area))'), $aliases)));
        }
        if ($processorUser) {
            $this->workflow->scopeRecordToProcessor($query, $processorUser);
        } elseif ($unassigned) {
            $this->workflow->scopeRecordUnassignedProcessor($query);
        }
        if (trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $fields = $this->vehicleSearchFields();
            $visibleRequestIds = $this->workflow->visibleRequests($user)->select('payment_requests.id');
            $query->where(function (Builder $q) use ($fields, $term, $visibleRequestIds) {
                foreach ($fields as $field) {
                    $q->orWhere($field, 'like', $term);
                }
                $q->orWhereHas('paymentRequests', fn (Builder $rfp) => $rfp
                    ->whereIn('payment_requests.id', $visibleRequestIds)
                    ->where(function (Builder $match) use ($term) {
                        foreach (['rfp_number', 'request_series_code', 'check_pay_to', 'purpose'] as $field) {
                            $match->orWhere('payment_requests.'.$field, 'like', $term);
                        }
                    }));
                $q->orWhereHas('importedRegistrationDocuments', fn (Builder $documents) => $this->matchDocument($documents, $term));
                $q->orWhereHas('paymentRequestItems', fn (Builder $items) => $items
                    ->whereIn('payment_request_id', $visibleRequestIds)
                    ->where(function (Builder $itemMatch) use ($term) {
                        $itemMatch->whereHas('registrationDocuments', fn (Builder $documents) => $this->matchDocument($documents, $term))
                            ->orWhere('short_type', 'like', $term)
                            ->orWhere('plate_number', 'like', $term)
                            ->orWhere('item_description', 'like', $term);
                    }));
            });
        }

        return $query;
    }

    private function requestQuery($user, string $search, string $brand, string $branch, string $area, string $type, ?User $processorUser = null, bool $unassigned = false, string $bank = ''): Builder
    {
        $query = $this->workflow->visibleRequests($user);
        if ($brand !== '') {
            $normalizedBrand = mb_strtoupper(VehicleBrands::normalize($brand));
            $query->whereRaw("UPPER(TRIM(COALESCE(payment_requests.brand, ''))) = ?", [$normalizedBrand]);
        }
        if ($branch !== '') {
            $branchNames = VehicleBranches::normalizedNamesFor($branch);
            $query->whereHas('items.record', fn (Builder $q) => $branchNames !== []
                ? $q->whereIn(DB::raw("UPPER(REPLACE(TRIM(COALESCE(lto_records.branch, '')), 'ñ', 'Ñ'))"), $branchNames)
                : $q->where('branch', $branch));
        }
        if ($bank !== '') {
            $query->whereHas('items.record', fn (Builder $q) => $q->whereRaw('UPPER(TRIM(lto_records.financing_company)) = ?', [mb_strtoupper(trim($bank))]));
        }
        if ($area !== '') {
            $query->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $this->workflow->areaAliases($area));
        }
        if ($type !== '') {
            $query->where('request_type', $type);
        }
        if ($processorUser) {
            $this->workflow->scopeRequestToProcessor($query, $processorUser);
        } elseif ($unassigned) {
            $this->workflow->scopeRequestUnassignedProcessor($query);
        }
        if (trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $visibleRecordIds = $this->workflow->visibleRecords($user)->select('lto_records.id');
            $visibleChildRfps = $this->workflow->visibleRequests($user)->whereNotNull('payment_requests.source_rfp_id');
            $query->where(function (Builder $q) use ($term, $visibleRecordIds, $visibleChildRfps) {
                foreach (['rfp_number', 'request_series_code', 'check_pay_to', 'purpose', 'brand', 'from_region'] as $field) {
                    $q->orWhere($field, 'like', $term);
                }
                $q->orWhereIn('payment_requests.id', (clone $visibleChildRfps)
                    ->where(fn (Builder $match) => $match
                        ->where('payment_requests.rfp_number', 'like', $term)
                        ->orWhere('payment_requests.request_series_code', 'like', $term))
                    ->select('payment_requests.source_rfp_id'));
                $q->orWhereHas('items.record', function (Builder $record) use ($term, $visibleRecordIds) {
                    $record->whereIn('lto_records.id', $visibleRecordIds)->where(function (Builder $match) use ($term) {
                        foreach ($this->vehicleSearchFields() as $field) {
                            $match->orWhere('lto_records.'.$field, 'like', $term);
                        }
                        $match->orWhereHas('importedRegistrationDocuments', fn (Builder $documents) => $this->matchDocument($documents, $term));
                    });
                });
                $q->orWhereHas('items', fn (Builder $item) => $item
                    ->whereNull('lto_record_id')->where('unit_snapshot', 'like', $term));
                $q->orWhereHas('items.registrationDocuments', fn (Builder $documents) => $this->matchDocument($documents, $term));
            });
        }

        return $query;
    }

    private function matchDocument(Builder $query, string $term): void
    {
        $query->where(function (Builder $match) use ($term) {
            $match->where('original_name', 'like', $term)->orWhere('document_type', 'like', $term);
            $text = mb_strtolower(trim($term, '%'));
            foreach (VehicleRegistrationDocument::TYPES as $type => $label) {
                if ($text !== '' && str_contains(mb_strtolower($label), $text)) {
                    $match->orWhere('document_type', $type);
                }
            }
        });
    }

    private function vehicleSearchFields(): array
    {
        return array_unique(['brand', 'region', 'status', 'plate_assignment', 'plate_ending_request', ...array_keys(VehicleFields::definitions())]);
    }

    private function vehicleStatusFilters(Request $request): array
    {
        $unitStatus = (string) ($request->input('unit_status') ?: $request->input('status', ''));
        $transmittalStatus = (string) $request->input('transmittal_status', '');
        $aliases = LtoRequestWorkflow::TRANSMITTAL_STATUS_ALIASES;
        $transmittalStatus = $aliases[$transmittalStatus] ?? $transmittalStatus;
        $legacyStatus = strtolower(trim($unitStatus));

        // Older dashboard links pass transmittal statuses as unit_status.
        $legacyTransmittalStatus = str_replace(' ', '_', $legacyStatus);
        $legacyTransmittalStatus = $aliases[$legacyTransmittalStatus] ?? $legacyTransmittalStatus;
        if (isset(LtoRequestWorkflow::TRANSMITTAL_STATUS_LABELS[$legacyTransmittalStatus])) {
            return ['', $transmittalStatus ?: $legacyTransmittalStatus, $unitStatus];
        }

        if (! $request->user()->isDealerPortalViewer() && in_array($legacyStatus, [
            'done', 'pending_receipt_uploads', 'pending_dealer_receipts',
            'customer_received_or', 'customer_received_cr', 'customer_received_plate',
            'available_or', 'available_cr', 'available_plate',
        ], true)) {
            $unitStatus = '';
        }
        if (in_array($legacyStatus, ['on_going', 'ongoing', 'partially_registered', 'partially_completed', 'partial'], true)) {
            $unitStatus = '';
        }

        return [$unitStatus, $transmittalStatus, $unitStatus];
    }

    private function filterUnitStatus(Builder $query, string $status, $user): void
    {
        $status = strtoupper(str_replace('_', ' ', trim($status)));
        if ($status === '') {
            return;
        }
        if (in_array($status, ['REGISTERED', 'VEHICLES REGISTERED'], true)) {
            $this->workflow->registeredUnits($query, $user);
        } elseif ($status === 'VEHICLES COMPLETED') {
            app(DealerReceiptWorkflow::class)->completedUnits($query, $user);
        } elseif (in_array($status, ['AVAILABLE OR', 'AVAILABLE CR', 'AVAILABLE PLATE'], true)) {
            if ($user->isDealerPortalViewer()) {
                app(DealerReceiptWorkflow::class)->availableDocumentUnits($query, strtolower(substr($status, strlen('AVAILABLE '))), $user);
            }
        } elseif (in_array($status, ['CUSTOMER RECEIVED OR', 'CUSTOMER RECEIVED CR', 'CUSTOMER RECEIVED PLATE'], true)) {
            if ($user->isDealerPortalViewer()) {
                $document = strtolower(substr($status, strlen('CUSTOMER RECEIVED ')));
                app(DealerReceiptWorkflow::class)->completedReceivedUnits($query, $document, $user);
            }
        } elseif (in_array($status, ['DONE', 'PENDING RECEIPT UPLOADS', 'PENDING DEALER RECEIPTS'], true)) {
            if ($user->isDealerPortalViewer()) {
                $receipts = app(DealerReceiptWorkflow::class);
                if ($status === 'DONE') {
                    $receipts->completedUnits($query, $user);
                } elseif ($status === 'PENDING RECEIPT UPLOADS') {
                    $receipts->pendingDocuments($query, $user);
                } else {
                    $receipts->pendingReceiptConfirmationUnits($query, $user);
                }
            }
        } elseif ($status === 'FOR REQUEST') {
            $query->whereIn('lto_records.id', $this->workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)
                ->select('lto_records.id'));
        } elseif ($status === 'READY FOR OR CR UPLOAD') {
            $this->filterUnitsAwaitingOrCrUpload($query, $user);
        } elseif (in_array($status, ['REGISTRATION TRANSFER', 'FOR UNIT TRANSFER', 'OUTGOING TRANSFER'], true)) {
            if (! $user->can('view-area-transfers')) {
                $query->whereRaw('1 = 0');
                return;
            }
            $this->workflow->outgoingTransferUnits($query, $user);
        } elseif (in_array($status, ['INCOMING TRANSFER', 'REJECTED TRANSFER'], true)) {
            if (! $user->can('view-area-transfers')) {
                $query->whereRaw('1 = 0');
                return;
            }

            $transfers = $status === 'INCOMING TRANSFER'
                ? $this->workflow->incomingTransfers($user)
                : $this->workflow->rejectedTransfers($user);
            $query->where(function (Builder $records) use ($transfers) {
                $records->whereIn('lto_records.id', (clone $transfers)->select('lto_record_id'))
                    ->orWhereHas('paymentRequests', fn (Builder $requests) => $requests
                        ->whereIn('payment_requests.id', $transfers->select('payment_request_id')));
            });
        } elseif (in_array($status, ['REQUESTED', 'FUNDS REQUESTED', 'PROCESSING'], true)) {
            $this->workflow->activeRfpUnits($query);
        } elseif (in_array($status, ['FOR SHORT PAYMENT', 'SHORT PAYMENT'], true)) {
            $this->workflow->processingShortPaymentUnits($query);
        } elseif ($status === 'PENDING TRANSIT') {
            $this->workflow->transmittalStatusUnits($query, $user, 'pending_transit');
        } elseif ($status === 'TRANSMITTED') {
            $this->workflow->transmittalStatusUnits($query, $user, 'transmitted');
        } elseif ($status === 'LTO PENDING') {
            $this->workflow->transmittalStatusUnits($query, $user, 'lto_pending');
        } elseif (in_array($status, ['LTO TRANSMITTED', 'LTO COMPLETED'], true)) {
            $this->workflow->transmittalStatusUnits($query, $user, 'lto_transmitted');
        } elseif ($status === 'REGISTRATION PENDING') {
            $this->workflow->registrationPendingUnits($query, $user);
        } elseif ($status === 'REGISTRATION COMPLETED') {
            $this->workflow->registrationCompletedUnits($query, $user);
        } elseif (in_array($status, ['ORIGINAL CR AVAILABLE', 'ORIGINAL CR'], true)) {
            $this->workflow->originalCrAvailableUnits($query);
        } elseif (in_array($status, ['ORIGINAL CR CONFIRMED', 'ORIGINAL CERTIFICATE OF REGISTRATION'], true)) {
            $this->workflow->originalCrConfirmedUnits($query);
        } elseif ($status === 'PENDING OR FINANCING') {
            $this->workflow->pendingOrFinancingUnits($query);
        } elseif ($status === 'PENDING CR FINANCING') {
            $this->workflow->pendingCrFinancingUnits($query);
        } elseif (in_array($status, ['COMPLETED REGISTRATION', 'CLOSED', 'LTO PROCESSED', 'FINISHED', 'COMPLETED'], true)) {
            $this->workflow->completedRegistrationUnits($query, $user);
        } elseif (in_array($status, ['NO PHYSICAL PLATE', 'NO PHYISICAL PLATE', 'PENDING PHYSICAL PLATE', 'PENDING PHYISICAL PLATE'], true)) {
            $this->workflow->pendingPhysicalPlateUnits($query, $user);
        } elseif ($status === 'NEED OF OR') {
            $this->workflow->unitsNeedingRegistrationDocument($query, VehicleRegistrationDocument::OFFICIAL_RECEIPT, $user);
        } elseif ($status === 'NEED OF CR') {
            $this->workflow->unitsNeedingRegistrationDocument($query, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION, $user);
        } elseif (in_array($status, ['RELEASED MONTH', 'RELEASED THIS MONTH'], true)) {
            $month = CarbonImmutable::now('Asia/Manila');
            $query->whereBetween('release_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()]);
        } elseif ($status === 'RELEASED') {
            $query->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['RELEASED', 'ENCODED']);
        } elseif ($status === 'UNDER REGISTRATION') {
            $query->where(function (Builder $q) {
                $q->whereRaw("UPPER(TRIM(lto_records.status)) = 'UNDER REGISTRATION'")
                    ->orWhereHas('paymentRequests', fn (Builder $pr) => $pr
                        ->where('request_type', LtoRequestWorkflow::REGISTRATION)
                        ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['PAID', 'RELEASED', 'PROCESSING', 'TO BE VERIFIED']));
            });
        } else {
            $query->whereRaw('UPPER(TRIM(lto_records.status)) = ?', [$status]);
        }
    }

    /** Include incomplete uploads for open requests and registrations imported without both documents. */
    private function filterUnitsAwaitingOrCrUpload(Builder $query, $user): void
    {
        $latestRegistration = $this->workflow->visibleRequests($user)
            ->select('payment_requests.id')
            ->where('request_type', LtoRequestWorkflow::REGISTRATION)
            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED'])
            ->whereHas('items', fn (Builder $items) => $items
                ->whereColumn('payment_request_items.lto_record_id', 'lto_records.id'))
            ->orderByDesc('payment_requests.id')->limit(1);

        $query->withoutPendingTransfer()->where(function (Builder $records) use ($latestRegistration) {
            $records->where(function (Builder $open) use ($latestRegistration) {
                $this->workflow->excludeClosedRecords($open)
                    ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $this->workflow->closedRegistrationRequests($requests))
                    ->whereHas('paymentRequestItems', function (Builder $items) use ($latestRegistration) {
                        $items->where('payment_request_items.payment_request_id', $latestRegistration)
                            ->whereHas('paymentRequest', fn (Builder $requests) => $this->workflow
                                ->ongoingRegistrationRequests($requests)->whereNull('payment_requests.closed_at'))
                            ->where(function (Builder $missingDocuments) {
                                $missingDocuments->whereDoesntHave('registrationDocuments', fn (Builder $documents) => $documents
                                    ->where('document_type', 'official_receipt'))
                                    ->orWhereDoesntHave('registrationDocuments', fn (Builder $documents) => $documents
                                        ->where('document_type', 'certificate_of_registration'));
                            });
                    });
            })->orWhere(function (Builder $imported) {
                $imported->whereNotNull('lto_records.imported_closed_at')
                    ->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['CLOSED', 'COMPLETED', 'REGISTERED', 'ON GOING', 'ONGOING'])
                    ->whereRaw("UPPER(TRIM(lto_records.yana_status)) = 'REGISTERED'")
                    ->where(function (Builder $missingDocuments) {
                        $missingDocuments->whereDoesntHave('importedRegistrationDocuments', fn (Builder $documents) => $documents
                            ->where('document_type', 'official_receipt'))
                            ->orWhereDoesntHave('importedRegistrationDocuments', fn (Builder $documents) => $documents
                                ->where('document_type', 'certificate_of_registration'));
                    });
            });
        });
    }

    private function filterRfpStatus(Builder $query, string $status): void
    {
        $status = trim($status);
        if ($status === '') {
            return;
        }
        if (strcasecmp($status, 'ongoing') === 0) {
            $this->workflow->ongoingRegistrationRequests($query);
        } elseif (strcasecmp($status, 'On Going') === 0) {
            $query->where('request_type', LtoRequestWorkflow::REGISTRATION)->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->whereNotIn('payment_requests.id', PaymentRequest::query()->withRegistrationRequirements()->select('payment_requests.id'));
        } elseif (strcasecmp($status, 'Completed') === 0) {
            app(DealerReceiptWorkflow::class)->doneRequests($query);
        } elseif (in_array(strtolower($status), ['pending transmittal', 'pending transit', 'incomplete transmittal', 'partial completed'], true)) {
            $query->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])
                ->whereDoesntHave('shortPaymentRfps', fn (Builder $shortPayments) => $shortPayments
                    ->whereNotIn('status', ['Cancelled', 'Rejected', 'Paid', 'Released', 'Accomplished', 'Closed', 'Completed', 'Registered', 'Finished']))
                ->whereHas('items', fn (Builder $items) => $items
                    ->whereNull('registration_correction_requested_at')
                    ->whereHas('registrationDocuments', fn (Builder $documents) => $documents->where('document_type', 'official_receipt'))
                    ->whereHas('registrationDocuments', fn (Builder $documents) => $documents->where('document_type', 'certificate_of_registration'))
                    ->whereHas('record', fn (Builder $records) => $records
                        ->where(function (Builder $pending) {
                            $pending->whereNull('customer_transmittal_id')
                                ->orWhere('has_physical_plate', false)
                                ->orWhereNull('has_physical_plate')
                                ->orWhere('has_original_cr', false)
                                ->orWhereNull('has_original_cr')
                                ->orWhereHas('customerTransmittal', fn (Builder $form) => $form->where('status', '!=', 'Transmitted'));
                        })));
        } elseif (strcasecmp($status, 'Transmitted') === 0) {
            $this->workflow->closedRegistrationRequests($query)
                ->whereDoesntHave('items', fn (Builder $items) => $items
                    ->whereDoesntHave('record', fn (Builder $records) => $this->workflow->completedTransitUnits($records)));
        } elseif (in_array(strtoupper($status), ['CLOSED', 'REGISTERED'], true)) {
            $this->workflow->registeredRequests($query);
        } elseif (strcasecmp($status, 'FINISHED') === 0) {
            $query->where('request_type', LtoRequestWorkflow::REGISTRATION)->where('status', 'Finished');
        } else {
            $query->whereRaw('UPPER(TRIM(payment_requests.status)) = ?', [strtoupper($status)]);
        }
    }

    private function paginateRows(Request $request, Builder $units, ?int $anchorRecordId = null, array &$loadedById = [], ?int $knownTotal = null): LengthAwarePaginator
    {
        $sortedUnits = clone $units;
        if ($request->filled('sort_by')) {
            $sortBy = $request->input('sort_by');
            $sortedUnits->orderBy('lto_records.'.$sortBy, $this->sortDirection($request));
            if ($sortBy !== 'id') {
                $sortedUnits->orderByDesc('lto_records.id');
            }
        } else {
            $sortedUnits->orderByDesc('lto_records.updated_at')->orderByDesc('lto_records.id');
        }
        $perPage = (int) $request->input('per_page', 12);
        $page = max(1, (int) $request->input('page', 1));
        $total = $knownTotal ?? (clone $sortedUnits)->count();
        $items = $total > 0 ? (clone $sortedUnits)->forPage($page, $perPage)->get() : collect();
        $entries = (new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();
        if ($anchorRecordId && ! $request->has('page') && ! $entries->getCollection()->contains('id', $anchorRecordId)) {
            $position = (clone $sortedUnits)->pluck('lto_records.id')->search($anchorRecordId);
            if ($position !== false) {
                $targetPage = intdiv($position, $perPage) + 1;
                $entries = (new LengthAwarePaginator(
                    (clone $sortedUnits)->forPage($targetPage, $perPage)->get(),
                    $total,
                    $perPage,
                    $targetPage,
                    ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page']
                ))->withQueryString();
            }
        }
        $this->loadUnitRequests($entries->getCollection(), $request->user(), $loadedById);
        $entries->setCollection($entries->getCollection()->map(fn ($record) => [
            'kind' => 'unit',
            'record' => $record,
            'rfp' => null,
        ]));

        return $entries;
    }

    private function sortDirection(Request $request): string
    {
        return $request->input('sort_order') ?: ($request->filled('sort_by') ? 'asc' : 'desc');
    }

    private function loadUnitRequests($records, $user, array &$loadedById = []): void
    {
        if ($records->isEmpty()) {
            return;
        }

        $unseenItems = $records->reject(fn (LtoRecord $record): bool => isset($loadedById[$record->id]));
        if ($unseenItems->isNotEmpty()) {
            $unseen = new EloquentCollection($unseenItems->all());
            $visibleRequestIds = $this->workflow->visibleRequests($user)->select('payment_requests.id');
            $relations = [
                'customerTransmittal',
                'orCrTransmittal',
                'physicalPlateTransmittal.plateRecords.customerTransmittal',
                'originalCrTransmittal',
                'dealerReceiptDocuments',
                'activeShortPaymentDrafts.records:id',
                'originalCrConfirmedBy',
                'bankTransmittalCompletedBy',
                'activeTransferRequest',
                'latestTransferRequest',
                'latestAcceptedTransferRequest.assignedTo',
                'creator',
                'importedClosedBy',
                'importedRegistrationDocuments',
                'paymentRequestItems.paymentRequest:id,request_type,status,request_series_code',
                'paymentRequestItems.registrationDocuments:id,payment_request_item_id,document_type,original_name',
                'paymentRequests' => fn ($q) => $q
                    ->whereIn('payment_requests.id', $visibleRequestIds)
                    ->with([
                        'items.registrationDocuments',
                        'items.record.customerTransmittal',
                        'items.record.orCrTransmittal',
                        'items.record.physicalPlateTransmittal',
                        'items.record.originalCrTransmittal',
                        'items.record.dealerReceiptDocuments',
                        'requestedBy',
                        'activeTransferRequest',
                        'latestTransferRequest',
                    ])
                    ->withCount('items')
                    ->orderByDesc('payment_requests.id'),
            ];
            $unseen->load($relations);
            $this->workflow->annotate($unseen, user: $user);
            $this->workflow->preloadRequestDisplayStatuses(
                $unseen->flatMap->paymentRequests,
                $user,
            );

            $seriesCodes = $unseen
                ->filter(fn (LtoRecord $record): bool => $record->paymentRequests->isEmpty() && filled($record->request_series_code))
                ->pluck('request_series_code')
                ->unique()
                ->values()
                ->all();
            $seriesRequests = $seriesCodes !== []
                ? $this->workflow->visibleRequests($user)
                    ->with('requestedBy')
                    ->whereIn('request_series_code', $seriesCodes)
                    ->orderByDesc('id')
                    ->get()
                    ->unique('request_series_code')
                    ->keyBy('request_series_code')
                : collect();

            $shortPaymentIds = $user->can('create-payment-requests')
                ? $this->workflow->eligibleRecords(LtoRequestWorkflow::SHORT_PAYMENT, $user)
                    ->whereKey($unseen->modelKeys())->pluck('id')->flip()
                : collect();

            foreach ($unseen as $record) {
                if ($record->paymentRequests->isEmpty()) {
                    $record->rfp_series_payment_request = filled($record->request_series_code)
                        ? $seriesRequests->get($record->request_series_code)
                        : null;
                    $record->rfp_series_payment_resolved = true;
                }
                if ($user->can('create-payment-requests')) {
                    $record->rfp_short_payment_selectable = $shortPaymentIds->has($record->id);
                    $record->rfp_short_payment_reason = 'Available for vehicles with a registration request (or closed import) and no active short-payment request.';
                }
                $loadedById[$record->id] = $record;
            }
        }

        if ($records->count() !== $unseenItems->count()) {
            $records->transform(fn (LtoRecord $record): LtoRecord => $loadedById[$record->id] ?? $record);
        }
    }
}
