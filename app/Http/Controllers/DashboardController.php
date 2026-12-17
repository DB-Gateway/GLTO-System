<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\VehicleRegistrationDocument;
use App\Services\DealerReceiptWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\PendingVehicleImport;
use App\Support\WorkflowCache;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function index(Request $request, PendingVehicleImport $pending)
    {
        $user = Auth::user();
        [$importDraft, $importDrafts] = $user->can('manage-vehicle-records')
            ? $pending->activeAndAllSummaries($request)
            : [null, []];
        $workflow = app(LtoRequestWorkflow::class);

        $isCnc = $user->isCNC();
        $isDealer = $user->isDealerPortalViewer();
        $isLtoDashboard = ! $isCnc && ! $isDealer;

        $baseQuery = $workflow->visibleRecords($user);
        $requestQuery = $workflow->visibleRequests($user);
        $canViewTransfers = $user->can('view-area-transfers');

        $metrics = WorkflowCache::remember('dashboard-metrics', $user, [], function () use (
            $workflow, $user, $baseQuery, $requestQuery, $isCnc, $isDealer, $isLtoDashboard, $canViewTransfers
        ): array {
            $totalUnits = (clone $baseQuery)->count();
            $fundsRequestedCount = 0;
            $closedCount = 0;
            $registeredVehicleCount = 0;
            $completedVehicleCount = 0;
            $completedRegistrationCount = 0;
            $originalCrAvailableCount = 0;
            $originalCrConfirmedCount = 0;
            $pendingOrFinancingCount = 0;
            $pendingCrFinancingCount = 0;
            $forRequestCount = 0;
            $activeRfpUnitCount = 0;
            $forShortPaymentCount = 0;
            $closedUnitCount = 0;
            $pendingTransitCount = 0;
            $transmittedCount = 0;
            $pendingPhysicalPlateCount = 0;
            $needOrCount = 0;
            $needCrCount = 0;
            $customerReceivedCounts = ['or' => 0, 'cr' => 0, 'plate' => 0];
            $availableDocumentCounts = ['or' => 0, 'cr' => 0, 'plate' => 0];
            $pendingReceiptUploadsCount = 0;
            $dealerPendingReceivingCount = 0;
            $forUnitTransferCount = 0;
            $registrationPendingCount = 0;
            $registrationCompletedCount = 0;
            $ltoTransmittalPendingCount = 0;
            $ltoTransmittalCompletedCount = 0;

            if ($totalUnits > 0) {
                $registrationCompletedCount = $workflow->registrationCompletedUnits(clone $baseQuery, $user)->count();
                $registrationPending = $workflow->registrationPendingUnits(clone $baseQuery, $user);
                $registrationPendingCount = (clone $registrationPending)->count();
                $pendingTransitCount = ($user->isLtoUser()
                    ? $workflow->ltoPendingTransmittalUnits(clone $baseQuery, $registrationPending, $user)
                    : $workflow->transmittalStatusUnits(clone $baseQuery, $user, 'pending_transit'))->count();
                $transmittedCount = $workflow->transmittalStatusUnits(clone $baseQuery, $user, 'transmitted')->count();

                if ($isCnc) {
                    $completedRegistrationCount = $workflow->completedRegistrationUnits(clone $baseQuery, $user)->count();
                    $ltoTransmittalPendingCount = $workflow->transmittalStatusUnits(clone $baseQuery, $user, 'lto_pending')->count();
                    $ltoTransmittalCompletedCount = $workflow->transmittalStatusUnits(clone $baseQuery, $user, 'lto_transmitted')->count();
                    $originalCrAvailableCount = $workflow->originalCrAvailableUnits(clone $baseQuery)->count();
                    $pendingOrFinancingCount = $workflow->pendingOrFinancingUnits(clone $baseQuery)->count();
                    $pendingCrFinancingCount = $workflow->pendingCrFinancingUnits(clone $baseQuery)->count();
                } elseif ($isDealer) {
                    $closedCount = $workflow->registeredUnits(clone $baseQuery, $user)->count();
                    $registeredVehicleCount = $closedCount;
                    $closedUnitCount = $closedCount;
                    $ltoTransmittalPendingCount = $workflow->transmittalStatusUnits(clone $baseQuery, $user, 'lto_pending')->count();
                    $ltoTransmittalCompletedCount = $workflow->transmittalStatusUnits(clone $baseQuery, $user, 'lto_transmitted')->count();
                    if ($user->isDealers()) {
                        $originalCrConfirmedCount = $workflow->originalCrConfirmedUnits(clone $baseQuery)->count();
                    }

                    $receipts = app(DealerReceiptWorkflow::class);
                    $completedVehicleCount = $receipts->completedUnits(clone $baseQuery, $user)->count();
                    $availableDocumentCounts = $receipts->availableDocumentCounts(clone $baseQuery, $user);

                    $receivedAgg = $receipts->eligibleUnits(clone $baseQuery, $user)
                        ->withDealerReceiptComplete()
                        ->selectRaw('SUM(CASE WHEN lto_records.dealer_received_or_at IS NOT NULL THEN 1 ELSE 0 END) as or_count')
                        ->selectRaw('SUM(CASE WHEN lto_records.dealer_received_cr_at IS NOT NULL THEN 1 ELSE 0 END) as cr_count')
                        ->selectRaw('SUM(CASE WHEN lto_records.dealer_received_plate_at IS NOT NULL THEN 1 ELSE 0 END) as plate_count')
                        ->first();
                    $customerReceivedCounts = [
                        'or' => (int) ($receivedAgg?->or_count ?? 0),
                        'cr' => (int) ($receivedAgg?->cr_count ?? 0),
                        'plate' => (int) ($receivedAgg?->plate_count ?? 0),
                    ];

                    $pendingReceiptUploadsCount = $receipts->pendingDocuments(clone $baseQuery, $user)->count();
                    $dealerPendingReceivingCount = $receipts->pendingReceiptConfirmationUnits(clone $baseQuery, $user)->count();
                } else {
                    $fundsRequestedCount = $workflow->activeRfpUnits(clone $baseQuery)->count();
                    $activeRfpUnitCount = $fundsRequestedCount;
                    $closedCount = $workflow->registeredUnits(clone $baseQuery, $user)->count();
                    $registeredVehicleCount = $closedCount;
                    $closedUnitCount = $closedCount;
                    $completedVehicleCount = app(DealerReceiptWorkflow::class)->completedUnits(clone $baseQuery, $user)->count();
                    $completedRegistrationCount = $workflow->completedRegistrationUnits(clone $baseQuery, $user)->count();
                    $originalCrAvailableCount = $workflow->originalCrAvailableUnits(clone $baseQuery)->count();
                    if ($user->isLtoUser()) {
                        $originalCrConfirmedCount = $workflow->originalCrConfirmedUnits(clone $baseQuery)->count();
                    }
                    $eligibleUnits = $workflow->eligibleRecords(LtoRequestWorkflow::REGISTRATION, $user)->select('lto_records.id');
                    $forRequestCount = (clone $baseQuery)->whereIn('lto_records.id', $eligibleUnits)->count();
                    $forShortPaymentCount = $workflow->processingShortPaymentUnits(clone $baseQuery)->count();
                    $pendingPhysicalPlateCount = $workflow->pendingPhysicalPlateUnits(clone $baseQuery, $user)->count();
                    $needOrCount = $workflow->unitsNeedingRegistrationDocument(
                        clone $baseQuery, VehicleRegistrationDocument::OFFICIAL_RECEIPT, $user
                    )->count();
                    $needCrCount = $workflow->unitsNeedingRegistrationDocument(
                        clone $baseQuery, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION, $user
                    )->count();
                    $forUnitTransferCount = $canViewTransfers
                        ? $workflow->outgoingTransferUnits(clone $baseQuery, $user)->count() : 0;
                }
            }

            $closedRfpCount = $isLtoDashboard
                ? $workflow->closedRegistrationRequests(clone $requestQuery)->count()
                : 0;

            $incomingTransferCount = $canViewTransfers
                ? $workflow->incomingTransfers($user)->count() : 0;
            $incomingReturnTransferCount = $canViewTransfers
                ? $workflow->incomingReturnTransfers($user)->count() : 0;
            $rejectedTransferCount = $canViewTransfers
                ? $workflow->rejectedTransfers($user)->count() : 0;

            $transferOutCount = 0;
            $transferInCount = 0;
            if ($canViewTransfers) {
                $outgoingTransfers = $workflow->visibleTransfers($user)
                    ->where('area_transfer_requests.status', AreaTransferRequest::STATUS_AWAITING_APPROVAL);
                if ((! $user->isITAdmin() && ! $user->isLTOAdmin()) || ! $user->hasAllAreaAccess()) {
                    $userAreas = $user->accessibleAreas();
                    $outgoingTransfers->whereIn('area_transfer_requests.from_area', $userAreas !== [] ? $workflow->areasAliases($userAreas) : []);
                }

                $transferOutCount = $outgoingTransfers->count();
                $transferInCount = $incomingTransferCount + $incomingReturnTransferCount;
            }

            return compact(
                'totalUnits',
                'registeredVehicleCount',
                'completedVehicleCount',
                'completedRegistrationCount',
                'originalCrAvailableCount',
                'originalCrConfirmedCount',
                'pendingOrFinancingCount',
                'pendingCrFinancingCount',
                'fundsRequestedCount',
                'closedCount',
                'forRequestCount',
                'activeRfpUnitCount',
                'forShortPaymentCount',
                'closedRfpCount',
                'closedUnitCount',
                'pendingTransitCount',
                'transmittedCount',
                'pendingPhysicalPlateCount',
                'needOrCount',
                'needCrCount',
                'customerReceivedCounts',
                'availableDocumentCounts',
                'pendingReceiptUploadsCount',
                'dealerPendingReceivingCount',
                'forUnitTransferCount',
                'incomingTransferCount',
                'incomingReturnTransferCount',
                'rejectedTransferCount',
                'transferOutCount',
                'transferInCount',
                'registrationPendingCount',
                'registrationCompletedCount',
                'ltoTransmittalPendingCount',
                'ltoTransmittalCompletedCount',
            );
        });

        $totalUnits = $metrics['totalUnits'];
        $canViewTransfers = $user->can('view-area-transfers');

        // Recent records
        $visibleRequestIds = fn () => $workflow->visibleRequests($user)->select('payment_requests.id');
        $recentRelations = [
            'customerTransmittal',
            'orCrTransmittal',
            'physicalPlateTransmittal',
            'originalCrTransmittal',
            'dealerReceiptDocuments',
            'originalCrConfirmedBy',
            'bankTransmittalCompletedBy',
            'creator',
            'importedClosedBy',
            'importedRegistrationDocuments',
            'paymentRequestItems.paymentRequest:id,request_type,status',
            'paymentRequestItems.registrationDocuments:id,payment_request_item_id,document_type',
            'paymentRequests' => fn ($q) => $q
                ->whereIn('payment_requests.id', $visibleRequestIds())
                ->with([
                    'items.registrationDocuments',
                    'items.record.customerTransmittal',
                    'items.record.physicalPlateTransmittal',
                    'items.record.dealerReceiptDocuments',
                    'requestedBy',
                    ...($canViewTransfers ? ['activeTransferRequest', 'latestTransferRequest'] : []),
                ]),
        ];
        if ($canViewTransfers) {
            $recentRelations[] = 'activeTransferRequest';
            $recentRelations[] = 'latestTransferRequest';
            $recentRelations[] = 'latestAcceptedTransferRequest.assignedTo';
        } elseif ($isDealer) {
            $recentRelations[] = 'latestAcceptedTransferRequest';
            $recentRelations[] = 'transferredTransmittals';
        }

        $perPage = (int) $request->input('per_page', 12);
        if ($perPage < 1 || $perPage > 100) {
            $perPage = 12;
        }

        $currentPage = max(1, (int) $request->input('page', 1));
        $recentItems = $totalUnits === 0
            ? collect()
            : (clone $baseQuery)->with($recentRelations)
                ->withMax(['paymentRequests as latest_visible_request_activity_at' => fn ($q) => $q
                    ->whereIn('payment_requests.id', $visibleRequestIds())], 'updated_at')
                ->orderByRaw('CASE WHEN latest_visible_request_activity_at > COALESCE(lto_records.updated_at, lto_records.created_at) THEN latest_visible_request_activity_at ELSE COALESCE(lto_records.updated_at, lto_records.created_at) END DESC')
                ->orderByDesc('lto_records.id')
                ->forPage($currentPage, $perPage)
                ->get();
        $recentRecords = (new LengthAwarePaginator($recentItems, $totalUnits, $perPage, $currentPage, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();
        $recentCollection = $recentRecords->getCollection();
        $workflow->annotate($recentCollection, user: $user);
        $workflow->preloadRequestDisplayStatuses($recentCollection->flatMap->paymentRequests, $user);

        $seriesCodes = $recentCollection
            ->filter(fn (LtoRecord $record): bool => $record->paymentRequests->isEmpty() && filled($record->request_series_code))
            ->pluck('request_series_code')
            ->unique()
            ->values()
            ->all();
        $seriesRequests = $seriesCodes !== []
            ? $workflow->visibleRequests($user)
                ->with('requestedBy')
                ->whereIn('request_series_code', $seriesCodes)
                ->orderByDesc('id')
                ->get()
                ->unique('request_series_code')
                ->keyBy('request_series_code')
            : collect();
        foreach ($recentCollection as $record) {
            if ($record->paymentRequests->isEmpty()) {
                $record->rfp_series_payment_request = filled($record->request_series_code)
                    ? $seriesRequests->get($record->request_series_code)
                    : null;
                $record->rfp_series_payment_resolved = true;
            }
        }

        // Recent RFPs (only queried for dealer portal compatibility where needed)
        $recentRfps = $isDealer
            ? $workflow->visibleRequests($user)->with('requestedBy')->latest('id')->limit(5)->get()
            : collect();

        return view('dashboard', array_merge($metrics, compact(
            'importDraft',
            'importDrafts',
            'recentRecords',
            'recentRfps'
        )));
    }
}
