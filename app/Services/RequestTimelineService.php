<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class RequestTimelineService
{
    private const TIMEZONE = 'Asia/Manila';

    /** @var ?Collection<int, CustomerTransmittal> */
    private ?Collection $preloadedTransmittalForms = null;

    /** @var ?Collection<int, int> */
    private ?Collection $preloadedEligibleTransmittalUnitIds = null;

    public function __construct(private readonly LtoRequestWorkflow $workflow) {}

    public function getUserArea(User $user): ?string
    {
        return $user->assignedArea();
    }

    public function isAreaLocked(User $user): bool
    {
        return $user->hasRegionalNotificationScope() && $user->assignedArea() !== null;
    }

    /** @return Collection<int, PaymentRequest|LtoRecord> */
    public function getTimelineRequests(
        User $user,
        ?string $areaFilter = null,
        ?string $statusFilter = null,
        ?string $search = null
    ): Collection {
        $normalizedStatus = strtolower(trim((string) $statusFilter));
        $requests = $this->fetchTimelinePaymentRequests($user, $areaFilter, $normalizedStatus, $search);
        $importedRegistrations = in_array($normalizedStatus, ['processing', 'on_going'], true)
            ? collect()
            : $this->fetchTimelineImportedRegistrations($user, $areaFilter, $search);

        /** @var Collection<int, LtoRecord> $allTimelineRecords */
        $allTimelineRecords = $requests
            ->flatMap(fn (PaymentRequest $rfp) => $rfp->items->pluck('record'))
            ->concat($importedRegistrations)
            ->filter(fn (mixed $record): bool => $record instanceof LtoRecord)
            ->unique('id')
            ->values();

        $this->preloadTimelineTransmittals($allTimelineRecords, $user);

        try {
            foreach ($requests as $rfp) {
                $rfp->timeline_steps = $this->getTimelineSteps($rfp, $user);
            }
            foreach ($importedRegistrations as $record) {
                $record->timeline_steps = $this->getVehicleTimelineSteps($record, $user);
            }
        } finally {
            $this->preloadedTransmittalForms = null;
            $this->preloadedEligibleTransmittalUnitIds = null;
        }

        return $this->sortTimelineEntries($requests, $importedRegistrations);
    }

    /** @return Collection<int, PaymentRequest> */
    private function fetchTimelinePaymentRequests(
        User $user,
        ?string $areaFilter,
        string $statusFilter,
        ?string $search
    ): Collection {
        $query = $this->workflow->visibleRequests($user);

        // Area restrictions
        if ($this->isAreaLocked($user)) {
            $userArea = $user->assignedArea();
            $aliases = $this->workflow->areaAliases($userArea);
            $query->where(function (Builder $q) use ($aliases, $user) {
                $q->whereIn(DB::raw('UPPER(TRIM(from_region))'), $aliases);
                if ($user->isLTOSupervisor()) {
                    $q->orWhere(function (Builder $sub) use ($aliases) {
                        $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                            ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                    });
                }
            });
        } elseif (! empty($areaFilter) && strtoupper($areaFilter) !== 'ALL') {
            $canonicalArea = RfpRates::canonicalArea($areaFilter);
            if (! $user->canAccessArea($canonicalArea)) {
                $query->whereRaw('1 = 0');
            } else {
                $aliases = $this->workflow->areaAliases($canonicalArea);
                $query->where(function (Builder $q) use ($aliases, $user) {
                    $q->whereIn(DB::raw('UPPER(TRIM(from_region))'), $aliases);
                    if ($user->isLTOSupervisor() || $user->isLTOAdmin() || $user->isITAdmin()) {
                        $q->orWhere(function (Builder $sub) use ($aliases) {
                            $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                        });
                    }
                });
            }
        }

        // Status restrictions: default to Processing / Processed requests
        if ($statusFilter === 'processing') {
            $query->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->where(fn (Builder $ongoing) => $ongoing->whereNotIn('status', ['Closed', 'Completed', 'Registered', 'Finished'])
                    ->orWhere(fn (Builder $registration) => $this->workflow->ongoingRegistrationRequests($registration)));
        } elseif ($statusFilter === 'processed') {
            $query->whereIn('status', ['Closed', 'Completed', 'Registered', 'Finished'])
                ->where(fn (Builder $processed) => $processed->where('request_type', '!=', LtoRequestWorkflow::REGISTRATION)
                    ->orWhere(fn (Builder $registration) => $registration->withRegistrationRequirements()));
        } elseif ($statusFilter === 'on_going') {
            $query->where('request_type', LtoRequestWorkflow::REGISTRATION)->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->whereNotIn('payment_requests.id', PaymentRequest::query()->withRegistrationRequirements()->select('payment_requests.id'));
        } elseif ($statusFilter === 'all') {
            // Keep all visible statuses, including requests awaiting approval.
        } else {
            // Default: show both Processing and Processed requests
            $query->whereIn('status', ['For Approval', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished', 'Approved', 'Paid', 'Released']);
        }

        // Search filter
        if (! empty($search)) {
            $term = '%'.trim($search).'%';
            $query->where(function (Builder $q) use ($term) {
                $q->where('rfp_number', 'like', $term)
                    ->orWhere('request_series_code', 'like', $term)
                    ->orWhere('brand', 'like', $term)
                    ->orWhere('check_pay_to', 'like', $term)
                    ->orWhere('purpose', 'like', $term)
                    ->orWhereHas('items', function (Builder $iq) use ($term) {
                        $iq->where('item_description', 'like', $term)
                            ->orWhere('unit_snapshot->cs_no', 'like', $term)
                            ->orWhere('unit_snapshot->customer', 'like', $term)
                            ->orWhere('unit_snapshot->model', 'like', $term)
                            ->orWhereHas('record', function (Builder $rq) use ($term) {
                                $rq->where('cs_no', 'like', $term)
                                    ->orWhere('customer', 'like', $term)
                                    ->orWhere('model', 'like', $term);
                            });
                    });
            });
        }

        /** @var Collection<int, PaymentRequest> $requests */
        $requests = $query->with([
            'requestedBy',
            'approvedBy',
            'closedBy',
            'finishedBy',
            'items.registrationDocuments.uploadedBy',
            'items.registrationVerifiedBy',
            'items.record' => fn ($q) => $q->with([
                'customerTransmittal',
                'orCrTransmittal',
                'physicalPlateTransmittal',
                'originalCrTransmittal',
                'dealerReceiptDocuments',
                'originalCrConfirmedBy',
                'bankTransmittalCompletedBy',
            ])->whereIn('lto_records.id', $this->workflow->visibleRecords($user)->select('lto_records.id')),
            'latestTransferRequest.requestedBy',
            'latestTransferRequest.respondedBy',
            'activeTransferRequest.requestedBy',
            'activeTransferRequest.respondedBy',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
            'transferRequests.documents',
            'items.record.transferRequests.requestedBy',
            'items.record.transferRequests.respondedBy',
            'items.record.transferRequests.documents',
            'shortPaymentDecidedBy',
            'shortPaymentRfps' => fn ($q) => $q->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))->with(['requestedBy', 'approvedBy', 'items.record']),
            'sourceRfp' => fn ($q) => $q->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id')),
        ])
            ->withCount('items')
            ->latest('id')
            ->get();

        $this->workflow->preloadRequestDisplayStatuses($requests, $user);

        $seriesCodes = $requests
            ->filter(fn (PaymentRequest $rfp): bool => $rfp->shortPaymentRfps->isEmpty() && filled($rfp->request_series_code))
            ->pluck('request_series_code')
            ->unique()
            ->values()
            ->all();
        $legacyShortPayments = $seriesCodes !== []
            ? $this->workflow->visibleRequests($user)
                ->where('request_type', 'LTO Fees - Short Payment')
                ->whereIn('source_reference', $seriesCodes)
                ->with(['requestedBy', 'approvedBy', 'items.record'])
                ->orderBy('id')
                ->get()
                ->groupBy('source_reference')
            : collect();

        foreach ($requests as $rfp) {
            if ($rfp->shortPaymentRfps->isEmpty() && filled($rfp->request_series_code)) {
                $rfp->setRelation('shortPaymentRfps', ($legacyShortPayments->get($rfp->request_series_code) ?? collect())->sortBy('id')->values());
            }
            $rfp->rfp_short_payments_resolved = true;
        }

        return $requests;
    }

    /**
     * Imported registrations are completed directly on the vehicle record, so they
     * do not have a PaymentRequest to be returned by the RFP query.
     *
     * @return Collection<int, LtoRecord>
     */
    private function fetchTimelineImportedRegistrations(
        User $user,
        ?string $areaFilter,
        ?string $search
    ): Collection {
        $importedQuery = $this->workflow->visibleRecords($user)
            ->whereNotNull('lto_records.imported_closed_at')
            ->withRegistrationRequirements();

        if ($this->isAreaLocked($user)) {
            $userArea = $user->assignedArea();
            $aliases = $this->workflow->areaAliases($userArea);
            $importedQuery->where(function (Builder $records) use ($aliases, $user) {
                $records->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases);
                if ($user->isLTOSupervisor()) {
                    $records->orWhere(function (Builder $sub) use ($aliases) {
                        $sub->where('lto_records.transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                            ->whereIn(DB::raw('UPPER(TRIM(lto_records.transfer_to_area))'), $aliases);
                    })->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn(DB::raw('UPPER(TRIM(to_area))'), $aliases));
                }
            });
        } elseif (! empty($areaFilter) && strtoupper($areaFilter) !== 'ALL') {
            $canonicalArea = RfpRates::canonicalArea($areaFilter);
            if (! $user->canAccessArea($canonicalArea)) {
                $importedQuery->whereRaw('1 = 0');
            } else {
                $aliases = $this->workflow->areaAliases($canonicalArea);
                $importedQuery->where(function (Builder $records) use ($aliases, $user) {
                    $records->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases);
                    if ($user->isLTOSupervisor() || $user->isLTOAdmin() || $user->isITAdmin()) {
                        $records->orWhere(function (Builder $sub) use ($aliases) {
                            $sub->where('lto_records.transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                ->whereIn(DB::raw('UPPER(TRIM(lto_records.transfer_to_area))'), $aliases);
                        })->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn(DB::raw('UPPER(TRIM(to_area))'), $aliases));
                    }
                });
            }
        }

        if (! empty($search)) {
            $term = '%'.trim($search).'%';
            $importedQuery->where(function (Builder $records) use ($term) {
                $records->where('lto_records.cs_no', 'like', $term)
                    ->orWhere('lto_records.customer', 'like', $term)
                    ->orWhere('lto_records.model', 'like', $term)
                    ->orWhere('lto_records.brand', 'like', $term)
                    ->orWhere('lto_records.branch', 'like', $term)
                    ->orWhere('lto_records.engine_no', 'like', $term)
                    ->orWhere('lto_records.chassis_no', 'like', $term);
            });
        }

        /** @var Collection<int, LtoRecord> $importedRegistrations */
        $importedRegistrations = $importedQuery->with([
            'creator',
            'updater',
            'importedClosedBy',
            'importedRegistrationDocuments.uploadedBy',
            'customerTransmittal',
            'orCrTransmittal',
            'physicalPlateTransmittal',
            'originalCrTransmittal',
            'dealerReceiptDocuments',
            'originalCrConfirmedBy',
            'bankTransmittalCompletedBy',
            'latestTransferRequest.requestedBy',
            'latestTransferRequest.respondedBy',
            'activeTransferRequest.requestedBy',
            'activeTransferRequest.respondedBy',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
            'transferRequests.documents',
        ])->latest('lto_records.imported_closed_at')->get();

        return $importedRegistrations;
    }

    /** @param Collection<int, LtoRecord> $allTimelineRecords */
    private function preloadTimelineTransmittals(Collection $allTimelineRecords, User $user): void
    {
        if ($allTimelineRecords->isNotEmpty()) {
            // Batch-load registration document relations once so per-record status helpers do not N+1 query.
            (new EloquentCollection($allTimelineRecords->all()))
                ->loadMissing(['paymentRequests.items.registrationDocuments']);
        }

        $transmittals = app(CustomerTransmittalWorkflow::class);
        $allFormIds = $allTimelineRecords->pluck('customer_transmittal_id')
            ->merge($allTimelineRecords->pluck('or_cr_transmittal_id'))
            ->merge($allTimelineRecords->pluck('physical_plate_transmittal_id'))
            ->merge($allTimelineRecords->pluck('original_cr_transmittal_id'))
            ->filter()
            ->unique()
            ->values();

        $this->preloadedTransmittalForms = $user->can('view-customer-transmittals') && $allFormIds->isNotEmpty()
            ? $transmittals->visibleTransmittals($user)->whereKey($allFormIds)->with([
                'records.customerTransmittal', 'records.orCrTransmittal', 'records.physicalPlateTransmittal', 'records.originalCrTransmittal', 'records.dealerReceiptDocuments',
                'orCrRecords.customerTransmittal', 'orCrRecords.orCrTransmittal', 'orCrRecords.physicalPlateTransmittal', 'orCrRecords.originalCrTransmittal', 'orCrRecords.dealerReceiptDocuments',
                'plateRecords.customerTransmittal', 'plateRecords.orCrTransmittal', 'plateRecords.physicalPlateTransmittal', 'plateRecords.originalCrTransmittal', 'plateRecords.dealerReceiptDocuments',
                'originalCrRecords.customerTransmittal', 'originalCrRecords.orCrTransmittal', 'originalCrRecords.physicalPlateTransmittal', 'originalCrRecords.originalCrTransmittal', 'originalCrRecords.dealerReceiptDocuments',
            ])->orderBy('id')->get()->keyBy('id')
            : collect();
        $this->preloadedEligibleTransmittalUnitIds = $transmittals->canManage($user) && $allTimelineRecords->isNotEmpty()
            ? $transmittals->eligibleUnits(LtoRecord::query(), $user)
                ->whereKey($allTimelineRecords->pluck('id'))
                ->pluck('id')
                ->flip()
            : collect();
    }

    /**
     * @param  Collection<int, PaymentRequest>  $requests
     * @param  Collection<int, LtoRecord>  $importedRegistrations
     * @return Collection<int, PaymentRequest|LtoRecord>
     */
    private function sortTimelineEntries(Collection $requests, Collection $importedRegistrations): Collection
    {
        /** @var Collection<int, PaymentRequest|LtoRecord> $entries */
        $entries = collect($requests->all())->concat($importedRegistrations->all());

        return $entries
            ->sortByDesc(static function (mixed $entry): int {
                if ($entry instanceof LtoRecord) {
                    return $entry->imported_closed_at?->getTimestamp() ?? $entry->created_at?->getTimestamp() ?? 0;
                }
                if ($entry instanceof PaymentRequest) {
                    return $entry->created_at?->getTimestamp() ?? 0;
                }

                return 0;
            })
            ->values();
    }

    public function getTimelineSteps(PaymentRequest $rfp, ?User $user = null): array
    {
        $steps = [];
        $tz = self::TIMEZONE;

        // Step 1: RFP Submission / Created
        $createdTime = $rfp->created_at ? $rfp->created_at->timezone($tz) : null;
        $createdStep = [
            'title' => 'Request for Payment',
            'status' => 'completed',
            'date_time' => $createdTime ? $createdTime->format('M d, Y · g:i A') : null,
            'actor' => $rfp->requestedBy?->name ?: ($rfp->prepared_by ?: 'LTO Staff'),
            'role_label' => 'Initiated by Staff',
            'details' => "Series: {$rfp->request_series_code} · {$rfp->brand} · Area: {$rfp->from_region} · Amount: ₱".number_format((float) $rfp->total_amount, 2),
            'meta' => [
                'Series' => $rfp->request_series_code,
                'RFP No' => $rfp->rfp_number,
                'Area' => $rfp->from_region,
                'Payee' => $rfp->check_pay_to,
                'Mode' => $rfp->payment_mode,
                'Total Amount' => '₱'.number_format((float) $rfp->total_amount, 2),
            ],
        ];

        [$transferSteps, $transferStep, $transferTime] = $this->getTransferHistory($rfp);

        if ($rfp->request_type === 'LTO Registration Fees') {
            $missingRelations = [
                'requestedBy',
                'approvedBy',
                'closedBy',
                'finishedBy',
                'items.registrationDocuments.uploadedBy',
                'items.registrationVerifiedBy',
                'items.record',
            ];
            if (! $rfp->relationLoaded('shortPaymentRfps')) {
                $missingRelations['shortPaymentRfps'] = fn ($q) => $q->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))->with(['requestedBy', 'approvedBy']);
            }
            $rfp->loadMissing($missingRelations);

            // Base Step: Payment Approval
            $isApproved = $rfp->approved_by !== null
                || $rfp->approved_date !== null
                || in_array($rfp->status, ['Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true);

            $approvalDateTime = null;
            $approvalDateTimeRaw = null;
            if ($isApproved) {
                if ($rfp->approved_date) {
                    $approvalDateTimeRaw = Carbon::parse($rfp->approved_date);
                    $approvalDateTime = $approvalDateTimeRaw->format('M d, Y');
                } elseif ($rfp->updated_at) {
                    $approvalDateTimeRaw = $rfp->updated_at;
                    $approvalDateTime = $rfp->updated_at->timezone($tz)->format('M d, Y · g:i A');
                }
            }

            $stepTitle = $rfp->status === 'Paid' ? 'Payment Approved & Paid' : 'Payment Approval';
            $stepRoleLabel = $rfp->status === 'Paid' ? 'Payment Settled' : ($isApproved ? 'Approved by Supervisor' : 'Awaiting Approval');
            $stepDetails = $rfp->status === 'Paid'
                ? "Payment settled and marked as Paid for {$rfp->payment_mode} payment to {$rfp->check_pay_to}."
                : ($isApproved
                    ? "Approved for {$rfp->payment_mode} payment to {$rfp->check_pay_to}."
                    : 'Awaiting LTO Supervisor review and payment authorization.');

            $paymentStep = [
                'title' => $stepTitle,
                'status' => $isApproved ? 'completed' : ($rfp->status === PaymentRequest::STATUS_FOR_APPROVAL ? 'current' : 'pending'),
                'date_time' => $approvalDateTime,
                'actor' => $rfp->approvedBy?->name ?: ($isApproved ? 'LTO Supervisor / ITAdmin' : 'Awaiting Supervisor Review'),
                'role_label' => $stepRoleLabel,
                'details' => $stepDetails,
                'meta' => array_filter([
                    'Payment Mode' => $rfp->payment_mode,
                    'Payee' => $rfp->check_pay_to,
                    'Pre-approval' => $rfp->requesting_approver,
                    'Finance Approver' => $rfp->finance_approver,
                ]),
            ];

            // Base Step: Submission of LTO OR & CR
            $totalVehicles = $rfp->items->count();
            $uploadedDocsCount = 0;
            $latestDocTime = null;
            $docsList = [];

            foreach ($rfp->items as $item) {
                foreach ($item->registrationDocuments as $doc) {
                    $uploadedDocsCount++;
                    $docTime = $doc->created_at?->timezone($tz);
                    if (! $latestDocTime || ($docTime && $docTime->gt($latestDocTime))) {
                        $latestDocTime = $docTime;
                    }
                    $docsList[] = [
                        'type' => VehicleRegistrationDocument::TYPES[$doc->document_type] ?? $doc->document_type,
                        'name' => $doc->original_name,
                        'size' => number_format($doc->size / 1024, 1).' KB',
                        'date_time' => $docTime ? $docTime->format('M d, Y · g:i A') : null,
                        'uploader' => $doc->uploadedBy?->name ?: 'LTO Staff',
                        'cs_no' => $item->unit_snapshot['cs_no'] ?? $item->record?->cs_no ?? '—',
                    ];
                }
            }

            $isCncViewer = (bool) $user?->isCNC();
            $allRequirementsComplete = $isCncViewer
                ? $rfp->registrationDocumentsComplete() && $rfp->items->every(fn ($item) => $item->hasOriginalCrAvailable())
                : $rfp->registrationRequirementsComplete();
            $docStepStatus = $allRequirementsComplete ? 'completed' : 'current';

            $docDetails = $uploadedDocsCount > 0
                ? "{$uploadedDocsCount} documents uploaded for {$totalVehicles} vehicle(s)."
                : 'Awaiting Official Receipt (OR) and Certificate of Registration (CR) upload by LTO Staff.';
            $docDetails .= $isCncViewer
                ? ' Confirm the Original CR Copy before completing registration.'
                : ' Confirm the Physical Plate and Original CR Copy before completing registration.';

            $docRequirements = $isCncViewer
                ? [
                    'Official Receipt (Copy)' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->registrationDocuments->contains('document_type', 'official_receipt')) ? 'Yes' : 'No',
                    'Certificate of Registration (Copy)' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->registrationDocuments->contains('document_type', 'certificate_of_registration')) ? 'Yes' : 'No',
                    'Certificate of Registration (Original)' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->hasOriginalCrAvailable()) ? 'Yes' : 'No',
                ]
                : [
                    'Official Receipt (Copy)' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->registrationDocuments->contains('document_type', 'official_receipt')) ? 'Yes' : 'No',
                    'Certificate of Registration (Copy)' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->registrationDocuments->contains('document_type', 'certificate_of_registration')) ? 'Yes' : 'No',
                    'Certificate of Registration (Original)' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->hasOriginalCrAvailable()) ? 'Yes' : 'No',
                    'Physical Plate Available' => $rfp->items->isNotEmpty() && $rfp->items->every(fn ($item) => $item->hasPhysicalPlateAvailable()) ? 'Yes' : 'No',
                ];

            $docStep = [
                'title' => $isCncViewer ? 'OR & CR Availability' : 'Physical Plate, OR & CR Availability',
                'status' => $docStepStatus,
                'date_time' => $latestDocTime ? $latestDocTime->format('M d, Y · g:i A') : ($docStepStatus === 'current' ? $rfp->updated_at?->timezone($tz)->format('M d, Y · g:i A') : null),
                'actor' => $docsList ? ($docsList[count($docsList) - 1]['uploader'] ?? 'LTO Staff') : 'LTO Staff',
                'role_label' => 'Staff Document Processing',
                'details' => $docDetails,
                'sub_items' => $docsList,
                'requirements' => $docRequirements,
            ];

            $hasUnpaidShortPayment = $rfp->hasUnpaidShortPayments();

            // Prepare the final closure milestone for the combined closure and sign-off step.
            $isClosed = $rfp->closed_at !== null || in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true);
            $closeDateTime = $rfp->closed_at?->timezone($tz)->format('M d, Y · g:i A')
                ?: ($isClosed && $rfp->finished_at ? $rfp->finished_at->timezone($tz)->format('M d, Y · g:i A') : null);

            // Final closure and sign-off are presented together as one lifecycle step.
            $isFinished = ($rfp->finished_at !== null || $rfp->status === 'Finished') && ! $hasUnpaidShortPayment;
            $finishDateTime = $isFinished ? $rfp->finished_at?->timezone($tz)->format('M d, Y · g:i A') : null;
            $isCompletedClosure = ($isClosed || $isFinished) && ! $hasUnpaidShortPayment && $allRequirementsComplete;

            // Fetch short payments associated with this registration RFP
            /** @var Collection<int, PaymentRequest> $shortPayments */
            $shortPayments = ($rfp->relationLoaded('shortPaymentRfps') && ($rfp->shortPaymentRfps->isNotEmpty() || $rfp->rfp_short_payments_resolved))
                ? $rfp->shortPaymentRfps->sortBy('id')->values()
                : $this->workflow->visibleRequests($user)
                    ->where(function (Builder $q) use ($rfp) {
                        $q->where('source_rfp_id', $rfp->id)
                            ->orWhere(function (Builder $sq) use ($rfp) {
                                $sq->where('request_type', 'LTO Fees - Short Payment')
                                    ->where('source_reference', $rfp->request_series_code);
                            });
                    })
                    ->with(['requestedBy', 'approvedBy', 'items.record'])
                    ->orderBy('id')
                    ->get();
            $shortPaymentCount = $shortPayments->count();

            $closureStep = [
                'title' => 'Request Registered & Final Sign-off',
                'status' => $isCompletedClosure ? 'completed' : ($isClosed ? 'current' : 'pending'),
                'date_time' => $finishDateTime ?: $closeDateTime,
                'actor' => ($isFinished ? $rfp->finishedBy?->name : null) ?: ($rfp->closedBy?->name ?: ($docsList ? ($docsList[count($docsList) - 1]['uploader'] ?? 'LTO Staff') : 'LTO Staff')),
                'role_label' => ($isClosed || $isFinished) ? 'Request Registered' : 'Automatic Completion',
                'details' => $isCompletedClosure
                    ? ($isCncViewer
                        ? 'LTO registration request officially registered with OR and CR uploaded for every vehicle.'
                        : 'LTO registration request officially registered with OR and CR uploaded and Physical Plate and Original CR Copy confirmed for every vehicle.')
                    : (! $allRequirementsComplete
                        ? 'On Going: awaiting OR and CR for every vehicle.'
                        : 'Request will automatically be marked as Registered once OR and CR are uploaded for every vehicle (REGISTERED).'),
                'meta' => array_filter([
                    'Short Payments' => $shortPaymentCount > 0
                        ? $shortPayments->map(fn ($sp) => "{$sp->request_series_code} ({$sp->status})")->implode(', ')
                        : null,
                ]),
            ];

            $baseSteps = [
                'created' => $createdStep,
            ];
            if ($user?->isDealerPortalViewer()) {
                $baseSteps['payment'] = $this->withDealerTransfer($paymentStep, $transferStep);
                $baseSteps['payment']['transfer_history'] = $transferSteps;
            } elseif (! $isCncViewer) {
                $baseSteps = $this->appendTransferSteps($baseSteps, $transferSteps, $rfp->created_at);
            }
            $baseSteps['docs'] = $docStep;
            $baseSteps['closed'] = $closureStep;
            $baseSteps['transmittal'] = $this->customerTransmittalStep($rfp->items->pluck('record')->filter()->unique('id'), $user,
                $rfp->request_series_code ?: $rfp->rfp_number, $rfp->items->count());
            if ($user?->isDealerPortalViewer()) {
                $baseSteps['received'] = $this->dealerReceiptStep($rfp->items->pluck('record')->filter()->unique('id'), $user);
            }

            // Assign base step numbers 1 to N without inflating lifecycle progress
            $stepNum = 1;
            foreach ($baseSteps as $key => &$bStep) {
                $bStep['step_number'] = $stepNum++;
                $bStep['short_payments'] = [];
            }
            unset($bStep);

            // Milestone reference timestamps for dynamic insertion into the parent step
            $finishedTimeRaw = $rfp->finished_at ?? ($rfp->status === 'Finished' ? $rfp->updated_at : null);
            $closedTimeRaw = $rfp->closed_at ?? (in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true) ? ($rfp->finished_at ?? $rfp->updated_at) : null);
            $transferTimeRaw = $transferTime;

            /** @var PaymentRequest $sp */
            foreach ($shortPayments as $sp) {
                $spCreated = $sp->created_at;

                $anchor = 'docs';
                if (($finishedTimeRaw && $spCreated && $spCreated->gte($finishedTimeRaw))
                    || ($closedTimeRaw && $spCreated && $spCreated->gte($closedTimeRaw))) {
                    $anchor = 'closed';
                } elseif ($uploadedDocsCount > 0 || $isApproved || in_array($rfp->status, ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true)) {
                    $anchor = 'docs';
                } elseif (isset($transferTimeRaw) && $transferTimeRaw && $spCreated && $spCreated->gte($transferTimeRaw)) {
                    $anchor = $user?->isDealerPortalViewer() ? 'payment' : 'transfer';
                } else {
                    $anchor = 'created';
                }

                $isSpPaid = in_array($sp->status, ['Paid', 'Closed', 'Completed', 'Registered', 'Finished'], true);
                $isSpApproved = in_array($sp->status, ['Approved', 'Paid', 'Closed', 'Completed', 'Registered', 'Finished'], true);
                $isSpAwaitingApproval = $sp->status === PaymentRequest::STATUS_FOR_APPROVAL;
                $isSpFailed = in_array($sp->status, ['Cancelled', 'Rejected'], true);

                $spApprovedDate = $isSpApproved ? ($sp->approved_date ? Carbon::parse($sp->approved_date)->format('M d, Y') : $sp->updated_at?->timezone($tz)->format('M d, Y · g:i A')) : null;
                $spPaidDate = $isSpPaid ? $sp->updated_at?->timezone($tz)->format('M d, Y · g:i A') : null;

                $parentStepNum = $baseSteps[$anchor]['step_number'];
                $existingSubsteps = 0;
                foreach ($baseSteps[$anchor]['short_payments'] as $prevGroup) {
                    $existingSubsteps += count($prevGroup['steps']);
                }

                $sub1 = "{$parentStepNum}.".($existingSubsteps + 1);
                $spSteps = [
                    [
                        'step_number' => $sub1,
                        'title' => 'RFP Short Payment',
                        'status' => 'completed',
                        'date_time' => $sp->created_at?->timezone($tz)->format('M d, Y · g:i A'),
                        'actor' => $sp->requestedBy?->name ?: ($sp->prepared_by ?: 'LTO Staff'),
                        'role_label' => 'Initiated by Staff',
                        'details' => 'This request has an RFP Short Payment of ₱'.number_format((float) $sp->total_amount, 2)." for {$sp->items->count()} vehicle(s).",
                        'meta' => array_filter([
                            'Series' => $sp->request_series_code,
                            'RFP No' => $sp->rfp_number,
                            'Amount' => '₱'.number_format((float) $sp->total_amount, 2),
                            'Payee' => $sp->check_pay_to,
                        ]),
                    ],
                ];
                if ($isSpFailed) {
                    $spSteps[] = [
                        'step_number' => "{$parentStepNum}.".($existingSubsteps + 2),
                        'title' => $sp->status === 'Cancelled' ? 'Short Payment Cancelled' : 'Short Payment Rejected',
                        'status' => 'failed',
                        'date_time' => $sp->updated_at?->timezone($tz)->format('M d, Y · g:i A'),
                        'actor' => $sp->requestedBy?->name ?: ($sp->prepared_by ?: 'LTO Staff'),
                        'role_label' => $sp->status,
                        'details' => 'Short payment of ₱'.number_format((float) $sp->total_amount, 2).' was '.strtolower($sp->status).'.',
                    ];
                }

                $baseSteps[$anchor]['short_payments'][] = [
                    'series' => $sp->request_series_code,
                    'rfp_number' => $sp->rfp_number,
                    'amount' => '₱'.number_format((float) $sp->total_amount, 2),
                    'status' => $sp->displayStatus(),
                    'is_paid' => ! $isSpFailed,
                    'steps' => $spSteps,
                ];
            }

            $steps = array_values($baseSteps);
        } else {
            // Short Payment RFP Flow: recorded upon request (no separate accomplishment step).
            $steps = array_values($this->appendTransferSteps(['created' => $createdStep], $transferSteps, $rfp->created_at));
            foreach ($steps as $index => &$step) {
                $step['step_number'] = $index + 1;
            }
            unset($step);
        }

        // Handle Cancelled and Rejected requests
        if (in_array($rfp->status, ['Cancelled', 'Rejected'], true)) {
            $isRejected = $rfp->status === 'Rejected';
            $steps[] = [
                'step_number' => count($steps) + 1,
                'title' => $isRejected ? 'Request Rejected' : 'Request Cancelled',
                'status' => 'failed',
                'date_time' => $rfp->updated_at?->timezone($tz)->format('M d, Y · g:i A'),
                'actor' => 'LTO Supervisor / ITAdmin',
                'role_label' => $isRejected ? 'Rejected' : 'Cancelled',
                'details' => $rfp->notes ?: ($isRejected ? 'This request was rejected.' : 'This request was cancelled.'),
            ];
        }

        return $this->applyLifecycleProgress($steps, in_array($rfp->status, ['Cancelled', 'Rejected', 'Finished'], true), $user);
    }

    /**
     * Batch-preload vehicle relations, transmittals, and eligibility IDs once before
     * computing timeline steps for a group of vehicles (e.g., on lto.show).
     *
     * @template T
     *
     * @param  Collection<int, LtoRecord>  $records
     * @param  callable(): T  $callback
     * @return T
     */
    public function withPreloadedVehicleTimelines(Collection $records, User $user, callable $callback): mixed
    {
        if ($records->isNotEmpty()) {
            $eloquent = new EloquentCollection($records->all());
            $eloquent->loadMissing([
                'creator',
                'updater',
                'importedClosedBy',
                'importedRegistrationDocuments.uploadedBy',
                'dealerReceiptDocuments',
                'originalCrConfirmedBy',
                'bankTransmittalCompletedBy',
                'latestAcceptedTransferRequest',
                'latestTransferRequest.requestedBy',
                'latestTransferRequest.respondedBy',
                'activeTransferRequest.requestedBy',
                'activeTransferRequest.respondedBy',
                'transferRequests.requestedBy',
                'transferRequests.respondedBy',
                'transferRequests.documents',
            ]);
            $withoutPayments = $eloquent->filter(fn (LtoRecord $r) => ! $r->relationLoaded('paymentRequests'));
            if ($withoutPayments->isNotEmpty()) {
                (new EloquentCollection($withoutPayments->all()))->load([
                    'paymentRequests' => fn ($q) => $q
                        ->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))
                        ->with([
                            'requestedBy', 'approvedBy', 'closedBy', 'finishedBy',
                            'items.registrationDocuments.uploadedBy', 'items.registrationVerifiedBy', 'shortPaymentDecidedBy',
                            'activeTransferRequest.requestedBy', 'activeTransferRequest.respondedBy',
                            'latestTransferRequest.requestedBy', 'latestTransferRequest.respondedBy',
                        ]),
                ]);
            }
        }

        $prevForms = $this->preloadedTransmittalForms;
        $prevEligible = $this->preloadedEligibleTransmittalUnitIds;
        $this->preloadTimelineTransmittals($records, $user);

        try {
            return $callback();
        } finally {
            $this->preloadedTransmittalForms = $prevForms;
            $this->preloadedEligibleTransmittalUnitIds = $prevEligible;
        }
    }

    public function getVehicleTimelineSteps(LtoRecord $record, ?User $user = null): array
    {
        $tz = self::TIMEZONE;
        $isCncViewer = (bool) $user?->isCNC();

        $missingRelations = [
            'creator',
            'updater',
            'latestAcceptedTransferRequest',
            'latestTransferRequest.requestedBy',
            'latestTransferRequest.respondedBy',
            'activeTransferRequest.requestedBy',
            'activeTransferRequest.respondedBy',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
            'transferRequests.documents',
        ];
        if (! $record->relationLoaded('paymentRequests')) {
            $missingRelations['paymentRequests'] = fn ($q) => $q
                ->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))
                ->with(['requestedBy', 'approvedBy', 'closedBy', 'finishedBy',
                    'items.registrationDocuments.uploadedBy', 'items.registrationVerifiedBy', 'shortPaymentDecidedBy',
                    'activeTransferRequest.requestedBy', 'activeTransferRequest.respondedBy',
                    'latestTransferRequest.requestedBy', 'latestTransferRequest.respondedBy']);
        }
        $record->loadMissing($missingRelations);

        [$transferSteps, $transferStep] = $this->getTransferHistory($record);

        if ($record->wasImportedClosed()) {
            return $this->buildImportedVehicleTimelineSteps($record, $user, $transferSteps, $transferStep, $isCncViewer);
        }

        // Step 1: Vehicle Encoded / Imported
        $createdTime = $record->created_at ? $record->created_at->timezone($tz) : null;
        $encodedStep = [
            'title' => 'Vehicle Uploaded',
            'section' => 'vehicle',
            'status' => 'completed',
            'date_time' => $createdTime ? $createdTime->format('M d, Y · g:i A') : null,
            'actor' => $record->creator?->name ?: 'LTO Staff / Encoder',
            'role_label' => 'Initial Data Entry',
            'details' => "Vehicle CS #{$record->cs_no} ({$record->brand} {$record->model}) encoded into {$record->region}".($record->branch && $record->branch !== $record->region ? " (Branch: {$record->branch})" : '')." with initial status '{$record->status}'.",
            'meta' => array_filter([
                'CS No.' => $record->cs_no,
                'Brand & Model' => trim(($record->brand ? $record->brand.' ' : '').$record->model),
                'Area' => $record->region,
                'Branch' => $record->branch,
                'Customer' => $record->customer,
                'Initial Status' => $record->status,
            ]),
        ];

        [
            $registrationRfp,
            $acceptedTransfer,
            $processingArea,
            $registrationProgress,
            $isRegistrationSummary,
            $rfpItem,
            $progressItem,
        ] = $this->resolveVehicleRegistrationProgress($record, $user, $isCncViewer);

        $submissionStep = $this->buildVehicleSubmissionStep(
            $record,
            $registrationRfp,
            $registrationProgress,
            $rfpItem,
            $processingArea,
            $isRegistrationSummary
        );

        [$docStep, $awaitingShortPaymentGeneration] = $this->buildVehicleDocStep(
            $record,
            $registrationRfp,
            $registrationProgress,
            $rfpItem,
            $progressItem,
            $acceptedTransfer,
            $processingArea,
            $isRegistrationSummary,
            $isCncViewer
        );

        $submissionStep = $this->appendVehicleShortPaymentChecklist(
            $submissionStep,
            $record,
            $registrationRfp,
            $isRegistrationSummary,
            $awaitingShortPaymentGeneration,
            $user
        );

        $baseSteps = $this->assembleVehicleBaseSteps(
            $record,
            $encodedStep,
            $submissionStep,
            $docStep,
            $transferSteps,
            $transferStep,
            $acceptedTransfer,
            $user,
            $isCncViewer
        );

        $num = 1;
        foreach ($baseSteps as &$bStep) {
            $bStep['step_number'] = $num++;
            $bStep['short_payments'] = [];
        }
        unset($bStep);

        return $this->applyLifecycleProgress(array_values($baseSteps), false, $user);
    }

    private function buildImportedVehicleTimelineSteps(
        LtoRecord $record,
        ?User $user,
        array $transferSteps,
        ?array $transferStep,
        bool $isCncViewer
    ): array {
        $tz = self::TIMEZONE;
        $record->loadMissing(['importedClosedBy', 'importedRegistrationDocuments.uploadedBy']);
        $importTime = $record->imported_closed_at?->timezone($tz)->format('M d, Y · g:i A');
        $documents = $record->importedRegistrationDocuments->map(fn ($doc) => [
            'type' => ImportedRegistrationDocument::TYPES[$doc->document_type] ?? $doc->document_type,
            'cs_no' => $record->cs_no,
            'name' => $doc->original_name,
            'size' => number_format($doc->size / 1024, 1).' KB',
            'date_time' => $doc->created_at?->timezone($tz)->format('M d, Y · g:i A'),
            'uploader' => $doc->uploadedBy?->name ?: 'LTO Staff',
        ])->all();

        $isImportedDocsComplete = $isCncViewer
            ? ($record->registrationDocumentsComplete() && $record->has_original_cr)
            : $record->registrationRequirementsComplete();
        $steps = [
            ['step_number' => 1, 'title' => 'Imported as Registered', 'section' => 'vehicle', 'status' => 'completed',
                'date_time' => $importTime, 'actor' => $record->importedClosedBy?->name ?: 'LTO Staff',
                'role_label' => 'Source status: Registered',
                'details' => 'An existing registration was imported with Registered status. This import does not create an RFP or require supervisor payment approval.',
                'meta' => ['CS No.' => $record->cs_no, 'Branch' => $record->branch, 'Area' => $record->region], 'short_payments' => []],
            ['step_number' => 2, 'title' => $isCncViewer ? 'OR & CR Availability' : 'Physical Plate, OR & CR Availability',
                'section' => 'vehicle', 'section_anchor' => '#imported-registration-documents',
                'status' => $isImportedDocsComplete ? 'completed' : 'current',
                'date_time' => $importTime, 'actor' => $record->importedClosedBy?->name ?: 'LTO Staff',
                'role_label' => 'Imported Registration Documents',
                'details' => 'Both the Official Receipt and Certificate of Registration must be uploaded.',
                'requirements' => $isCncViewer
                    ? [
                        'Official Receipt (Copy)' => $record->hasOfficialReceipt() ? 'Yes' : 'No',
                        'Certificate of Registration (Copy)' => $record->hasCertificateOfRegistration() ? 'Yes' : 'No',
                        'Certificate of Registration (Original)' => $record->has_original_cr ? 'Yes' : 'No',
                    ]
                    : [
                        'Official Receipt (Copy)' => $record->hasOfficialReceipt() ? 'Yes' : 'No',
                        'Certificate of Registration (Copy)' => $record->hasCertificateOfRegistration() ? 'Yes' : 'No',
                        'Certificate of Registration (Original)' => $record->has_original_cr ? 'Yes' : 'No',
                        'Physical Plate Available' => $record->has_physical_plate ? 'Yes' : 'No',
                    ],
                'requirement_dates' => [
                    'Official Receipt (Copy)' => ($record->importedRegistrationDocuments->firstWhere('document_type', 'official_receipt')?->updated_at ?? $record->importedRegistrationDocuments->firstWhere('document_type', 'official_receipt')?->created_at)?->timezone($tz)->format('M d, Y · g:i A'),
                    'Certificate of Registration (Copy)' => ($record->importedRegistrationDocuments->firstWhere('document_type', 'certificate_of_registration')?->updated_at ?? $record->importedRegistrationDocuments->firstWhere('document_type', 'certificate_of_registration')?->created_at)?->timezone($tz)->format('M d, Y · g:i A'),
                    'Certificate of Registration (Original)' => $record->has_original_cr ? ($record->original_cr_confirmed_at ?? $record->updated_at)?->timezone($tz)->format('M d, Y · g:i A') : null,
                    'Physical Plate Available' => $record->has_physical_plate ? ($record->plate_available_date ? Carbon::parse($record->plate_available_date, $tz)->format('M d, Y') : $record->updated_at?->timezone($tz)->format('M d, Y · g:i A')) : null,
                ],
                'sub_items' => $documents, 'short_payments' => []],
        ];
        if ($transferSteps && ! $isCncViewer) {
            $taggedTransferSteps = array_map(fn (array $step) => [...$step, 'section' => 'transfer'], $transferSteps);
            array_splice($steps, 1, 0, $taggedTransferSteps);
        }
        foreach ($steps as $index => &$step) {
            $step['step_number'] = $index + 1;
        }
        unset($step);

        if ($user?->isDealerPortalViewer()) {
            $sourceStep = $this->withDealerTransfer([
                'title' => 'Registration Request Recorded', 'section' => 'vehicle', 'status' => 'completed',
                'date_time' => $importTime, 'actor' => $record->importedClosedBy?->name ?: 'LTO Staff',
                'role_label' => 'Imported Registration',
                'details' => 'This existing registration was imported and does not require a new RFP.',
            ], $transferStep);
            $sourceStep['transfer_history'] = $transferSteps;
            $closed = $this->workflow->completedRegistrationUnits(LtoRecord::query())->whereKey($record->id)->exists();
            $transmittalStep = [...$this->customerTransmittalStep(collect([$record]), $user, $record->cs_no), 'section' => 'transmittal'];
            $receiptStep = [...$this->dealerReceiptStep(collect([$record]), $user), 'section' => 'transmittal', 'section_anchor' => '#dealer-receipt-documents'];
            $steps = [$steps[0], $sourceStep, $steps[count($steps) - 1], [
                'title' => 'Registered', 'section' => 'vehicle', 'status' => $closed ? 'completed' : 'pending',
                'date_time' => $closed ? $importTime : null,
                'actor' => $record->importedClosedBy?->name ?: 'LTO Staff',
                'role_label' => 'LTO Registration',
                'details' => $closed ? 'LTO registration is complete.' : 'Awaiting all registration requirements.',
            ], $transmittalStep, $receiptStep];
            foreach ($steps as $index => &$step) {
                $step['step_number'] = $index + 1;
                $step['short_payments'] = [];
            }
            unset($step);
        } else {
            $transmittalStep = $this->customerTransmittalStep(collect([$record]), $user, $record->cs_no);
            $transmittalStep['section'] = 'transmittal';
            $transmittalStep['step_number'] = count($steps) + 1;
            $transmittalStep['short_payments'] = [];
            $steps[] = $transmittalStep;
        }

        return $this->applyLifecycleProgress($steps, false, $user);
    }

    private function resolveVehicleRegistrationProgress(LtoRecord $record, ?User $user, bool $isCncViewer): array
    {
        $registrationRfp = $record->paymentRequests->sortByDesc('id')->first(fn (PaymentRequest $request) => $request->request_type === LtoRequestWorkflow::REGISTRATION
            && ! in_array($request->status, ['Cancelled', 'Rejected'], true));

        $acceptedTransfer = $record->latestAcceptedTransferRequest;
        $processingArea = $acceptedTransfer ? RfpRates::canonicalArea($acceptedTransfer->to_area) : null;
        $registrationProgress = $registrationRfp;
        if (! $registrationProgress && $acceptedTransfer && $user) {
            $canSeeReturnProgress = $acceptedTransfer->isReturnAccepted()
                || ($acceptedTransfer->hasSignedReturnTransmittal()
                    && $user->can('view-area-transfers')
                    && ((($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess())
                        || $user->canAccessArea((string) $acceptedTransfer->from_area)))
                || ($isCncViewer && $this->workflow->visibleRecords($user)->whereKey($record->id)->exists());
            if ($canSeeReturnProgress) {
                $registrationProgress = $record->paymentRequests()
                    ->where('payment_requests.request_type', LtoRequestWorkflow::REGISTRATION)
                    ->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $this->workflow->areaAliases($processingArea))
                    ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])
                    ->with(['items' => fn ($items) => $items->where('lto_record_id', $record->id)
                        ->with('registrationDocuments:id,payment_request_item_id,document_type,created_at')])
                    ->latest('payment_requests.id')
                    ->first();
            }
        }
        $isRegistrationSummary = $registrationProgress !== null && $registrationRfp === null;

        $rfpItem = $registrationRfp
            ? $registrationRfp->items->firstWhere('lto_record_id', $record->id)
            : null;
        $progressItem = $rfpItem ?? $registrationProgress?->items->firstWhere('lto_record_id', $record->id);

        return [$registrationRfp, $acceptedTransfer, $processingArea, $registrationProgress, $isRegistrationSummary, $rfpItem, $progressItem];
    }

    private function buildVehicleSubmissionStep(
        LtoRecord $record,
        ?PaymentRequest $registrationRfp,
        ?PaymentRequest $registrationProgress,
        mixed $rfpItem,
        ?string $processingArea,
        bool $isRegistrationSummary
    ): array {
        $tz = self::TIMEZONE;

        if ($registrationRfp) {
            $rfpCreatedTime = $registrationRfp->created_at ? $registrationRfp->created_at->timezone($tz) : null;

            return [
                'title' => 'Request for Payment',
                'section' => 'request',
                'status' => 'completed',
                'date_time' => $rfpCreatedTime ? $rfpCreatedTime->format('M d, Y · g:i A') : null,
                'actor' => $registrationRfp->requestedBy?->name ?: ($registrationRfp->prepared_by ?: 'LTO Staff'),
                'role_label' => 'RFP Submitted',
                'details' => "Included in Series {$registrationRfp->request_series_code} (RFP No: {$registrationRfp->rfp_number}) for {$registrationRfp->brand} · Area: {$registrationRfp->from_region}.",
                'meta' => array_filter([
                    'Series' => $registrationRfp->request_series_code,
                    'RFP No' => $registrationRfp->rfp_number,
                    'Area' => $registrationRfp->from_region,
                    'Payee' => $registrationRfp->check_pay_to,
                    'Vehicle Fee' => $rfpItem ? '₱'.number_format((float) $rfpItem->amount, 2) : null,
                    'Total RFP Amount' => '₱'.number_format((float) $registrationRfp->total_amount, 2),
                ]),
            ];
        }

        if ($isRegistrationSummary) {
            return [
                'title' => 'Registration Request Submitted in '.$processingArea,
                'section' => 'request',
                'status' => 'completed',
                'date_time' => $registrationProgress->created_at?->timezone($tz)->format('M d, Y · g:i A'),
                'actor' => $processingArea.' LTO',
                'role_label' => 'Destination Registration Request',
                'details' => 'The processing area submitted the registration request after accepting the transfer.',
            ];
        }

        return [
            'title' => 'Request for Payment',
            'section' => 'request',
            'status' => ($record->yana_status === 'For Request' || empty($record->yana_status)) ? 'current' : 'pending',
            'date_time' => null,
            'actor' => 'LTO Staff',
            'role_label' => 'Awaiting RFP Request',
            'details' => "Vehicle status: '{$record->yana_status}'. Awaiting inclusion in an LTO Registration Payment Request (RFP).",
            'meta' => array_filter([
                'Status' => $record->yana_status,
                'Est. Total Fee' => '₱'.number_format((float) $record->total_fee, 2),
            ]),
        ];
    }

    private function buildVehicleDocStep(
        LtoRecord $record,
        ?PaymentRequest $registrationRfp,
        ?PaymentRequest $registrationProgress,
        mixed $rfpItem,
        mixed $progressItem,
        ?AreaTransferRequest $acceptedTransfer,
        ?string $processingArea,
        bool $isRegistrationSummary,
        bool $isCncViewer
    ): array {
        $tz = self::TIMEZONE;
        $docsList = [];
        $docs = $progressItem?->registrationDocuments ?? collect();
        $latestDocTime = $docs->max('created_at')?->timezone($tz);
        if ($rfpItem) {
            foreach ($rfpItem->registrationDocuments as $doc) {
                $docTime = $doc->created_at?->timezone($tz);
                $docsList[] = [
                    'type' => VehicleRegistrationDocument::TYPES[$doc->document_type] ?? $doc->document_type,
                    'name' => $doc->original_name,
                    'size' => number_format($doc->size / 1024, 1).' KB',
                    'date_time' => $docTime ? $docTime->format('M d, Y · g:i A') : null,
                    'uploader' => $doc->uploadedBy?->name ?: 'LTO Staff',
                ];
            }
        }

        $documentsComplete = $progressItem?->registrationDocumentsComplete() ?? $record->registrationDocumentsComplete();
        $awaitingShortPaymentGeneration = ($registrationProgress?->isExpectingShortPayment() ?? false)
            || (strtoupper(trim((string) $record->status)) === 'FOR SHORT PAYMENT'
                && ! ($registrationProgress?->hasActiveOrSettledShortPayment() ?? false)
                && ! $record->hasDestinationTransferShortPayment());
        $isDocStepCompleted = $documentsComplete && $record->has_original_cr && ($isCncViewer || $record->has_physical_plate) && ! $awaitingShortPaymentGeneration;
        $isDocStepCurrent = ! $isDocStepCompleted && ($docs->isNotEmpty()
            || $awaitingShortPaymentGeneration
            || ($registrationProgress && in_array($registrationProgress->status, ['Approved', 'Processing', 'Paid', 'For Approval'], true)));

        $docStepStatus = $isDocStepCompleted ? 'completed' : ($isDocStepCurrent ? 'current' : 'pending');

        $docStep = [
            'title' => 'LTO Documents Processing',
            'section' => 'request',
            'status' => $docStepStatus,
            'date_time' => $latestDocTime ? $latestDocTime->format('M d, Y · g:i A') : null,
            'actor' => $docsList ? ($docsList[count($docsList) - 1]['uploader'] ?? 'LTO Staff') : ($isRegistrationSummary ? $processingArea.' LTO' : 'LTO Staff'),
            'role_label' => $docs->isNotEmpty() ? $docs->count().' Document(s) Uploaded' : 'Staff Document Upload',
            'details' => $docs->isNotEmpty()
                ? $docs->count()." official registration document(s) uploaded for CS #{$record->cs_no}."
                : 'Awaiting Official Receipt (OR) and Certificate of Registration (CR) upload by LTO Staff.',
            'sub_items' => $docsList,
            'requirements' => $isCncViewer
                ? [
                    'Official Receipt (Copy)' => $docs->contains('document_type', 'official_receipt') ? 'Yes' : 'No',
                    'Certificate of Registration (Copy)' => $docs->contains('document_type', 'certificate_of_registration') ? 'Yes' : 'No',
                    'Certificate of Registration (Original)' => $record->has_original_cr ? 'Yes' : 'No',
                ]
                : [
                    'Official Receipt (Copy)' => $docs->contains('document_type', 'official_receipt') ? 'Yes' : 'No',
                    'Certificate of Registration (Copy)' => $docs->contains('document_type', 'certificate_of_registration') ? 'Yes' : 'No',
                    'Certificate of Registration (Original)' => $record->has_original_cr ? 'Yes' : 'No',
                    'Physical Plate' => $record->has_physical_plate ? 'Yes' : 'No',
                ],
            'requirement_dates' => [
                'Official Receipt (Copy)' => ($docs->firstWhere('document_type', 'official_receipt')?->updated_at ?? $docs->firstWhere('document_type', 'official_receipt')?->created_at)?->timezone($tz)->format('M d, Y · g:i A'),
                'Certificate of Registration (Copy)' => ($docs->firstWhere('document_type', 'certificate_of_registration')?->updated_at ?? $docs->firstWhere('document_type', 'certificate_of_registration')?->created_at)?->timezone($tz)->format('M d, Y · g:i A'),
                'Certificate of Registration (Original)' => $record->has_original_cr ? ($record->original_cr_confirmed_at ?? $record->updated_at)?->timezone($tz)->format('M d, Y · g:i A') : null,
                'Physical Plate' => $record->has_physical_plate ? ($record->plate_available_date ? Carbon::parse($record->plate_available_date, $tz)->format('M d, Y') : ($rfpItem?->updated_at ?? $record->updated_at)?->timezone($tz)->format('M d, Y · g:i A')) : null,
            ],
            'transferred_registration' => $acceptedTransfer !== null,
        ];

        $isClosed = $isDocStepCompleted && ! ($registrationProgress?->hasUnpaidShortPayments() ?? false) && ($isCncViewer
            || in_array(strtoupper(trim((string) $record->status)), ['CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'LTO PROCESSED'], true)
            || strtoupper(trim((string) $record->yana_status)) === 'REGISTERED'
            || ($registrationRfp && in_array($registrationRfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)));
        if ($acceptedTransfer && $registrationProgress) {
            $isClosed = $isDocStepCompleted
                && $this->workflow->transmittalReadyUnits(LtoRecord::query())->whereKey($record->id)->exists();
        }

        return [$docStep, $awaitingShortPaymentGeneration];
    }

    private function appendVehicleShortPaymentChecklist(
        array $submissionStep,
        LtoRecord $record,
        ?PaymentRequest $registrationRfp,
        bool $isRegistrationSummary,
        bool $awaitingShortPaymentGeneration,
        ?User $user
    ): array {
        $tz = self::TIMEZONE;
        $hasShortPayment = (float) $record->short_payment_amount > 0
            || (! empty($record->short_payment_status) && strtoupper(trim((string) $record->short_payment_status)) !== 'NONE');

        $shortPaymentRfp = $record->paymentRequests->firstWhere('request_type', 'LTO Fees - Short Payment');
        if (! $shortPaymentRfp && $hasShortPayment) {
            $shortPaymentRfp = $this->workflow->visibleRequests($user)
                ->where('request_type', 'LTO Fees - Short Payment')
                ->whereHas('items', fn ($q) => $q->where('lto_record_id', $record->id))
                ->latest('id')
                ->first();
        }

        $spStatusRaw = strtoupper(trim((string) ($shortPaymentRfp?->status ?: $record->short_payment_status)));
        $isSpFailed = in_array($spStatusRaw, ['CANCELLED', 'REJECTED'], true);
        $isShortPaymentGenerated = ($shortPaymentRfp !== null && ! $isSpFailed)
            || ($hasShortPayment && ! $isSpFailed && $spStatusRaw !== 'FOR SHORT PAYMENT' && ! $awaitingShortPaymentGeneration);
        $showShortPaymentStep = $hasShortPayment || $shortPaymentRfp !== null || $awaitingShortPaymentGeneration;

        $rfpChecklistItems = [
            [
                'label' => 'RFP Registration',
                'completed' => $registrationRfp !== null || $isRegistrationSummary,
                'completed_at' => $submissionStep['date_time'] ?? null,
            ],
        ];
        if ($showShortPaymentStep) {
            $rfpChecklistItems[] = [
                'label' => 'RFP Short Payment',
                'completed' => $isShortPaymentGenerated,
                'completed_at' => $isShortPaymentGenerated
                    ? ($shortPaymentRfp?->created_at ?? $record->updated_at)?->timezone($tz)->format('M d, Y · g:i A')
                    : null,
            ];
        }
        $submissionStep['checklist_items'] = $rfpChecklistItems;

        return $submissionStep;
    }

    private function assembleVehicleBaseSteps(
        LtoRecord $record,
        array $encodedStep,
        array $submissionStep,
        array $docStep,
        array $transferSteps,
        ?array $transferStep,
        ?AreaTransferRequest $acceptedTransfer,
        ?User $user,
        bool $isCncViewer
    ): array {
        $tz = self::TIMEZONE;
        $baseSteps = [
            'encoded' => $encodedStep,
        ];
        if ($user?->isDealerPortalViewer()) {
            $baseSteps['submission'] = $this->withDealerTransfer($submissionStep, $transferStep);
            $baseSteps['submission']['transfer_history'] = $transferSteps;
        } elseif (! $isCncViewer) {
            $baseSteps = $this->appendTransferSteps($baseSteps, $transferSteps);
        }
        if (! $user?->isDealerPortalViewer()) {
            $baseSteps['submission'] = $submissionStep;
        }
        $baseSteps['docs'] = $docStep;
        if ($user?->isDealerPortalViewer()) {
            $dealerTransmitted = $record->dealerReceiptComplete();
            $dealerTransmittedAt = $dealerTransmitted
                ? ($record->dealer_receipt_completed_at ?? $record->dealer_receipt_saved_at)?->timezone($tz)->format('M d, Y · g:i A')
                : null;
            $baseSteps['transmittal'] = [
                'title' => 'Transmittal to Customer',
                'section' => 'transmittal',
                'section_anchor' => '#dealer-receipt-documents',
                'status' => $dealerTransmitted ? 'completed' : 'pending',
                'date_time' => $dealerTransmittedAt,
                'actor' => 'Dealer',
                'role_label' => $dealerTransmitted ? 'Completed' : 'Pending',
                'details' => '',
                'checklist_items' => [
                    [
                        'label' => 'Transmittal to Customer',
                        'completed' => $dealerTransmitted,
                        'completed_at' => $dealerTransmittedAt,
                    ],
                ],
            ];
        } elseif ($acceptedTransfer && ($user?->isLtoUser() || $user?->isITAdmin())) {
            $baseSteps += $this->transferredTransmittalSteps($record, $acceptedTransfer, $user);
        } else {
            $baseSteps['transmittal'] = [...$this->customerTransmittalStep(collect([$record]), $user, $record->cs_no), 'section' => 'transmittal'];
        }

        return $baseSteps;
    }

    private function transferredTransmittalSteps(LtoRecord $record, AreaTransferRequest $transfer, ?User $user = null): array
    {
        $origin = RfpRates::canonicalArea($transfer->from_area);
        $destination = RfpRates::canonicalArea($transfer->to_area);
        $return = $transfer->resolvedReturnTransmittal();
        $returned = $return?->isTransmitted() ?? false;
        $accepted = $returned && $transfer->isReturnAccepted();

        $steps = [
            'transfer_return' => [
                'title' => CustomerTransmittal::TYPES[CustomerTransmittal::TYPE_TRANSFERRED].' Back to '.$origin,
                'section' => 'transfer',
                'transmittal_form_id' => $return?->id,
                'status' => $returned ? 'completed' : 'pending',
                'date_time' => $return?->transmitted_at?->timezone(self::TIMEZONE)->format('M d, Y · g:i A'),
                'actor' => $destination.' LTO',
                'role_label' => $returned ? 'Signed Return Uploaded' : 'Return Documents to Origin',
                'details' => 'The processing area returns the registration documents to the origin area.',
            ],
            'return_accepted' => [
                'title' => 'Return Accepted in '.$origin,
                'section' => 'transfer',
                'status' => $accepted ? 'completed' : 'pending',
                'date_time' => $accepted ? $transfer->return_accepted_at?->timezone(self::TIMEZONE)->format('M d, Y · g:i A') : null,
                'actor' => $transfer->returnAcceptedBy?->name ?: ($origin.' LTO'),
                'role_label' => $accepted ? 'Accepted in Area Transfers' : 'Awaiting Transmit in Area Transfers',
                'details' => 'The origin area accepts the returned registration in Area Transfers and transmits to Dealer or CNC.',
            ],
        ];

        if ($accepted && ! $record->isDestinationReturnedTransferViewer($user)) {
            $steps['transmittal'] = [...$this->customerTransmittalStep(collect([$record]), $user, $record->cs_no), 'section' => 'transmittal'];
        }

        return $steps;
    }

    /** @param Collection<int, LtoRecord> $records */
    private function customerTransmittalStep(Collection $records, ?User $user = null, ?string $search = null, ?int $expectedCount = null): array
    {
        /** @var Collection<int, LtoRecord> $records */
        $records = $records->filter()->unique('id')->values();
        $transmittalLabel = $user?->transmittalLabel() ?? 'Transmittal';
        $expectedCount ??= $records->count();
        $transmittals = app(CustomerTransmittalWorkflow::class);
        $forms = $this->loadTransmittalStepForms($records, $user, $transmittals);

        if ($user?->isCNC()) {
            return $this->buildCncTransmittalStep($records, $forms, $user, $transmittalLabel, $expectedCount);
        }

        return $this->buildStandardTransmittalStep($records, $forms, $user, $transmittals, $transmittalLabel, $search, $expectedCount);
    }

    /**
     * @param  Collection<int, LtoRecord>  $records
     * @return Collection<int, CustomerTransmittal>
     */
    private function loadTransmittalStepForms(Collection $records, ?User $user, CustomerTransmittalWorkflow $transmittals): Collection
    {
        $formIds = $records->pluck('customer_transmittal_id')
            ->merge($records->pluck('or_cr_transmittal_id'))
            ->merge($records->pluck('physical_plate_transmittal_id'))
            ->merge($records->pluck('original_cr_transmittal_id'))
            ->filter()
            ->unique();

        if ($records->isNotEmpty()) {
            $eloquentRecords = new EloquentCollection($records->all());
            if ($formIds->isNotEmpty()) {
                $eloquentRecords->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'bankTransmittalCompletedBy', 'dealerReceiptDocuments']);
            } elseif ($user?->isCNC()) {
                $eloquentRecords->loadMissing(['bankTransmittalCompletedBy']);
            }
        }

        $canView = $user?->can('view-customer-transmittals');
        if (! $canView || $formIds->isEmpty()) {
            return collect();
        }

        if ($this->preloadedTransmittalForms !== null) {
            /** @var Collection<int, CustomerTransmittal> $preloaded */
            $preloaded = $formIds
                ->map(fn ($id) => $this->preloadedTransmittalForms->get($id))
                ->filter()
                ->sortBy('id')
                ->values();

            return $preloaded;
        }

        /** @var Collection<int, CustomerTransmittal> $forms */
        $forms = $transmittals->visibleTransmittals($user)->whereKey($formIds)->with([
            'records.customerTransmittal', 'records.orCrTransmittal', 'records.physicalPlateTransmittal', 'records.originalCrTransmittal',
            'orCrRecords.customerTransmittal', 'orCrRecords.orCrTransmittal', 'orCrRecords.physicalPlateTransmittal', 'orCrRecords.originalCrTransmittal',
            'plateRecords.customerTransmittal', 'plateRecords.orCrTransmittal', 'plateRecords.physicalPlateTransmittal', 'plateRecords.originalCrTransmittal',
            'originalCrRecords.customerTransmittal', 'originalCrRecords.orCrTransmittal', 'originalCrRecords.physicalPlateTransmittal', 'originalCrRecords.originalCrTransmittal',
        ])->orderBy('id')->get();

        return $forms;
    }

    /**
     * @param  Collection<int, LtoRecord>  $records
     * @param  Collection<int, CustomerTransmittal>  $forms
     */
    private function buildCncTransmittalStep(
        Collection $records,
        Collection $forms,
        User $user,
        string $transmittalLabel,
        int $expectedCount
    ): array {
        $originalCrReady = $records->filter(fn (LtoRecord $record) => (bool) $record->has_original_cr);
        $completed = $records->filter(fn (LtoRecord $record) => $record->hasCompletedTransmittal($user));
        $complete = $expectedCount > 0 && $completed->count() === $expectedCount;
        $lastCompleted = $completed
            ->sortByDesc(fn (LtoRecord $record) => ($record->bank_transmittal_completed_at ?? $record->dealer_receipt_completed_at)?->getTimestamp() ?? 0)
            ->first();
        $lastCompletedAt = $lastCompleted?->bank_transmittal_completed_at ?? $lastCompleted?->dealer_receipt_completed_at;
        $lastCompletedActor = $lastCompleted?->bank_transmittal_completed_at
            ? ($lastCompleted->bankTransmittalCompletedBy?->name ?: 'CNC')
            : ($lastCompleted?->dealerReceiptUpdatedBy?->name ?: 'Dealer');

        return [
            'title' => $transmittalLabel,
            'transmittal_records' => $records,
            'status' => $complete ? 'completed' : ($originalCrReady->isNotEmpty() ? 'current' : 'pending'),
            'date_time' => $complete ? $lastCompletedAt?->timezone(self::TIMEZONE)->format('M d, Y · g:i A') : null,
            'actor' => $complete ? $lastCompletedActor : 'CNC',
            'role_label' => $complete
                ? 'Completed Transmittal'
                : ($records->contains(fn (LtoRecord $record) => $record->hasOriginalCrTransmittedToCnc() && ! $record->hasBankTransmittalCompleted())
                    ? LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC
                    : ($originalCrReady->isNotEmpty() ? LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO : 'Awaiting Original CR Copy')),
            'details' => '',
            'meta' => [
                'Original CR Copy' => $originalCrReady->count().' / '.$expectedCount,
                'Completed Bank/Company Transmittals' => $completed->count().' / '.$expectedCount,
            ],
            'customer_transmittal' => [
                'total' => $expectedCount,
                'transmitted' => $completed->count(),
                'awaiting_preparation' => max(0, $expectedCount - $originalCrReady->count()),
                'awaiting_scan' => max(0, $originalCrReady->count() - $completed->count()),
                'prepare_url' => null,
                'items' => [
                    [
                        'label' => 'Transmittal to C&C',
                        'completed' => $complete,
                        'completed_at' => $complete
                            ? $lastCompletedAt?->timezone(self::TIMEZONE)->format('M d, Y · g:i A')
                            : null,
                    ],
                ],
                'forms' => $forms->map(fn (CustomerTransmittal $form) => [
                    'id' => $form->id,
                    'reference' => $form->reference(), 'header' => $form->header(),
                    'phase' => $form->isOriginalCr() ? 'original_cr' : 'or_cr',
                    'transmitted' => $form->isTransmitted(),
                    'display_status' => $form->displayStatus($user),
                    'partial' => false,
                    'url' => \App\Support\UnifiedShowUrl::forTransmittal($form, $records->first(), $user),
                    'scan_url' => $form->isTransmitted() ? route('customer-transmittals.preview', $form) : null,
                    'print_url' => null,
                    'upload_url' => null,
                ])->all(),
            ],
        ];
    }

    /**
     * @param  Collection<int, LtoRecord>  $records
     * @param  Collection<int, CustomerTransmittal>  $forms
     */
    private function buildStandardTransmittalStep(
        Collection $records,
        Collection $forms,
        ?User $user,
        CustomerTransmittalWorkflow $transmittals,
        string $transmittalLabel,
        ?string $search,
        int $expectedCount
    ): array {
        $canManage = $transmittals->canManage($user);
        $transmitted = $records->filter(fn (LtoRecord $record) => $record->hasAllLtoDocumentsTransmitted());
        $destinationCompleted = $records->filter(fn (LtoRecord $record) => $record->hasCompletedTransmittal());
        $complete = $expectedCount > 0 && $transmitted->count() === $expectedCount;
        $destinationComplete = $expectedCount > 0 && $destinationCompleted->count() === $expectedCount;
        $last = $records
            ->flatMap(fn (LtoRecord $record) => [$record->customerTransmittal, $record->orCrTransmittal, $record->physicalPlateTransmittal, $record->originalCrTransmittal])
            ->filter(fn ($form) => $form?->isTransmitted())
            ->sortByDesc('transmitted_at')
            ->first();
        $eligibleCount = $canManage && $records->isNotEmpty()
            ? ($this->preloadedEligibleTransmittalUnitIds !== null
                ? $records->filter(fn (LtoRecord $record) => $this->preloadedEligibleTransmittalUnitIds->has($record->id))->count()
                : $transmittals->eligibleUnits(LtoRecord::query(), $user)->whereKey($records->pluck('id'))->count())
            : 0;
        $preparedCount = $records->filter(function (LtoRecord $record): bool {
            if ($record->usesDocumentScopedTransmittal()) {
                return $record->customer_transmittal_id !== null && $record->pendingDocumentFollowUps() === [];
            }
            if ($record->hasPartialStep1Transmittal()) {
                return $record->physicalPlateTransmittal !== null;
            }

            return $record->customerTransmittal !== null;
        })->count();

        $pendingStatuses = $records
            ->reject(fn (LtoRecord $record) => $record->hasCompletedTransmittal())
            ->map(fn (LtoRecord $record) => $record->customerTransmittalStatus($user));
        $pendingRoleLabel = match (true) {
            $pendingStatuses->contains(LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER) => LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER,
            $pendingStatuses->contains(LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC) => LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC,
            default => LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO,
        };

        $allLinkedForms = $records
            ->flatMap(fn (LtoRecord $record) => [$record->customerTransmittal, $record->orCrTransmittal, $record->physicalPlateTransmittal, $record->originalCrTransmittal])
            ->filter()
            ->unique('id');
        $dealerTransmittedAt = $allLinkedForms
            ->filter(fn (CustomerTransmittal $form) => ! $form->isCncDestination() && ! $form->isTransferred() && $form->isTransmitted())
            ->sortByDesc('transmitted_at')
            ->first()?->transmitted_at?->timezone(self::TIMEZONE)->format('M d, Y · g:i A');
        $cncTransmittedAt = $allLinkedForms
            ->filter(fn (CustomerTransmittal $form) => $form->isCncDestination() && $form->isTransmitted())
            ->sortByDesc('transmitted_at')
            ->first()?->transmitted_at?->timezone(self::TIMEZONE)->format('M d, Y · g:i A');

        $dealerComplete = $records->isNotEmpty() && $records->every(function (LtoRecord $record): bool {
            if ($record->usesDocumentScopedTransmittal()) {
                $needsDealerOriginalCr = (float) ($record->outstanding_balance ?? 0) <= 0;

                return ($record->hasDealerPlateOnlyReceipt() || $record->hasOrCrTransmittedToDealer())
                    && $record->hasPhysicalPlateTransmitted()
                    && (! $needsDealerOriginalCr || $record->hasOriginalCrTransmittedToDealer());
            }

            if ($record->customerTransmittal?->isFinancing()) {
                return false;
            }

            return ($record->customerTransmittal?->isTransmitted() ?? false) && $record->hasPhysicalPlateTransmitted();
        });
        $cncRecords = $records->filter(fn (LtoRecord $record) => (float) ($record->outstanding_balance ?? 0) > 0 || $record->cncSignedTransmittal() !== null || ($record->originalCrTransmittal?->isCncDestination() ?? false));
        $cncComplete = $cncRecords->isNotEmpty() && $cncRecords->every(fn (LtoRecord $record) => $record->hasOriginalCrTransmittedToCnc());

        $transmittalItems = [
            [
                'label' => 'Transmittal to Dealer',
                'completed' => $dealerComplete,
                'completed_at' => $dealerComplete ? $dealerTransmittedAt : null,
            ],
        ];
        if ($cncRecords->isNotEmpty()) {
            $transmittalItems[] = [
                'label' => 'Transmittal to C&C',
                'completed' => $cncComplete,
                'completed_at' => $cncComplete ? $cncTransmittedAt : null,
            ];
        }

        return [
            'title' => $transmittalLabel,
            'transmittal_records' => $records,
            'status' => $complete ? 'completed' : 'pending',
            'date_time' => $complete ? $last?->transmitted_at?->timezone(self::TIMEZONE)->format('M d, Y · g:i A') : null,
            'actor' => 'LTO Staff',
            'role_label' => $destinationComplete ? 'Completed Transmittal' : $pendingRoleLabel,
            'details' => '',
            'meta' => [
                'Completed transmittals' => $destinationCompleted->count().' / '.$expectedCount,
                'Signed transmittal' => $complete ? 'Yes' : 'No',
            ],
            'customer_transmittal' => [
                'total' => $expectedCount,
                'transmitted' => $destinationCompleted->count(),
                'awaiting_preparation' => max(0, $expectedCount - $preparedCount),
                'awaiting_scan' => max(0, $preparedCount - $transmitted->count()),
                'prepare_url' => $eligibleCount > 0 ? route('customer-transmittals.index', array_filter([
                    'transmittal_status' => 'for_transmittal', 'search' => $search,
                ])) : null,
                'items' => $transmittalItems,
                'forms' => $forms->map(fn (CustomerTransmittal $form) => [
                    'id' => $form->id,
                    'reference' => $form->reference(), 'header' => $form->header(),
                    'phase' => match (true) {
                        $form->isPhysicalPlate() => 'plate',
                        $form->isOriginalCr() => 'original_cr',
                        default => 'or_cr',
                    },
                    'transmitted' => $form->isTransmitted(),
                    'display_status' => $form->displayStatus($user),
                    'partial' => $form->isPartial(),
                    'url' => \App\Support\UnifiedShowUrl::forTransmittal($form, $records->first(), $user),
                    'scan_url' => $form->isTransmitted() ? route('customer-transmittals.preview', $form) : null,
                    'print_url' => $canManage ? route('customer-transmittals.print', $form) : null,
                    'upload_url' => $canManage && ! $form->isTransmitted() ? \App\Support\UnifiedShowUrl::forTransmittal($form, $records->first(), $user, hash: '#signedTransmittal') : null,
                ])->all(),
            ],
        ];
    }

    public function getCustomerTransmittalTimelineSteps(CustomerTransmittal $transmittal, ?User $user = null): array
    {
        if ($user === null) {
            $authUser = Auth::user();
            $user = $authUser instanceof User ? $authUser : null;
        }
        $transmittalLabel = $user?->transmittalLabel() ?? 'Transmittal';
        $transmittal->loadMissing([
            'preparedBy',
            'uploadedBy',
            'records.importedRegistrationDocuments',
            'records.paymentRequests.items.registrationDocuments',
            'records.customerTransmittal.preparedBy',
            'records.customerTransmittal.uploadedBy',
            'records.physicalPlateTransmittal.preparedBy',
            'records.physicalPlateTransmittal.uploadedBy',
            'records.dealerReceiptDocuments',
            'plateRecords.importedRegistrationDocuments',
            'plateRecords.paymentRequests.items.registrationDocuments',
            'plateRecords.customerTransmittal.preparedBy',
            'plateRecords.customerTransmittal.uploadedBy',
            'plateRecords.physicalPlateTransmittal.preparedBy',
            'plateRecords.physicalPlateTransmittal.uploadedBy',
            'plateRecords.dealerReceiptDocuments',
            'originalCrRecords.customerTransmittal',
            'originalCrRecords.physicalPlateTransmittal',
            'originalCrRecords.dealerReceiptDocuments',
        ]);
        $records = $transmittal->linkedRecords();
        $vehicleCount = max($records->count(), count($transmittal->vehicles ?? []));
        $tz = self::TIMEZONE;

        $transmittalStep = $records->isNotEmpty() && $user
            ? $this->customerTransmittalStep($records, $user)
            : [
                'title' => $transmittalLabel,
                'status' => $transmittal->isTransmitted() ? 'completed' : 'current',
                'date_time' => $transmittal->transmitted_at?->timezone($tz)->format('M d, Y · g:i A'),
                'actor' => $transmittal->uploadedBy?->name ?: ($transmittal->prepared_by_name ?: 'LTO Staff'),
                'details' => $transmittal->isTransmitted()
                    ? 'Signed '.$transmittalLabel.' scan uploaded.'
                    : 'Print the transmittal checklist, collect signatures, and upload the signed scan.',
            ];

        $receiptStep = $records->isNotEmpty() && $user
            ? $this->dealerReceiptStep($records, $user)
            : [
                'title' => 'Customer Receiving (Dealer)',
                'status' => 'pending',
                'date_time' => null,
                'actor' => 'Dealer',
                'details' => 'Dealer customer receiving starts once the signed transmittal scan is uploaded.',
            ];

        $isCncViewer = (bool) $user?->isCNC();
        $readyTitle = $transmittal->isOriginalCr() ? 'Original CR Copy Confirmed' : ($isCncViewer
            ? 'OR & CR Ready'
            : ($transmittal->isPhysicalPlate()
                ? 'Physical Plate Confirmed'
                : ($transmittal->isPartial() ? 'OR & CR Ready (Partial)' : 'OR, CR & Physical Plate Ready')));
        $readyDetails = $transmittal->isOriginalCr() ? 'Original CR Copy was confirmed for each vehicle.' : ($isCncViewer
            ? $vehicleCount.' '.($vehicleCount === 1 ? 'vehicle met' : 'vehicles met').' OR and CR registration document requirements.'
            : ($transmittal->isPhysicalPlate()
                ? $vehicleCount.' '.($vehicleCount === 1 ? 'vehicle had its' : 'vehicles had their').' physical plate confirmed after partial OR/CR transmittal.'
                : ($transmittal->isPartial()
                    ? $vehicleCount.' '.($vehicleCount === 1 ? 'vehicle met' : 'vehicles met').' OR and CR requirements (physical plate pending).'
                    : $vehicleCount.' '.($vehicleCount === 1 ? 'vehicle met' : 'vehicles met').' registration document and physical plate requirements.')));

        $steps = [
            [
                'title' => $readyTitle,
                'status' => 'completed',
                'date_time' => $transmittal->created_at?->timezone($tz)->format('M d, Y · g:i A'),
                'actor' => $transmittal->prepared_by_name ?: 'LTO Staff',
                'details' => $readyDetails,
            ],
            [
                'title' => 'Transmittal Form Created',
                'status' => 'completed',
                'date_time' => $transmittal->created_at?->timezone($tz)->format('M d, Y · g:i A'),
                'actor' => $transmittal->prepared_by_name ?: 'LTO Staff',
                'details' => $transmittal->reference().' ('.$transmittal->header().') created for signatures and handoff.',
                'meta' => array_filter([
                    'Reference' => $transmittal->reference(),
                    'Header' => $transmittal->header(),
                    'Vehicles' => (string) $vehicleCount,
                    'Recipient' => $transmittal->received_by ?: null,
                ]),
            ],
            $transmittalStep,
        ];
        if (! $isCncViewer) {
            $steps[] = $receiptStep;
        }

        foreach ($steps as $index => &$step) {
            $step['step_number'] = $index + 1;
        }
        unset($step);

        return $this->applyLifecycleProgress($steps, false, $user);
    }

    private function dealerReceiptStep(Collection $records, User $user): array
    {
        $receipts = app(DealerReceiptWorkflow::class);
        /** @var Collection<int, LtoRecord> $visible */
        $visibleQuery = $this->workflow->visibleRecords($user)->whereKey($records->pluck('id'));
        $this->workflow->withoutInaccessiblePaymentRequests($visibleQuery, $user);
        $visible = $visibleQuery
            ->with(['dealerReceiptUpdatedBy', 'customerTransmittal', 'physicalPlateTransmittal'])->get();
        $eligibleIds = $receipts->eligibleUnits(LtoRecord::query(), $user)
            ->whereKey($visible->pluck('id'))->pluck('lto_records.id');
        $complete = $records->isNotEmpty() && $visible->count() === $records->count()
            && $visible->every(fn (LtoRecord $record) => $eligibleIds->contains($record->id) && $record->dealerReceiptComplete());
        $last = $visible->sortByDesc(fn (LtoRecord $record) => $record->dealer_receipt_completed_at?->getTimestamp()
            ?? $record->dealer_receipt_saved_at?->getTimestamp()
            ?? 0)->first();

        return [
            'title' => 'Dealer Receipt Confirmation',
            'status' => $complete ? 'completed' : 'pending',
            'date_time' => $complete ? ($last?->dealer_receipt_completed_at ?? $last?->dealer_receipt_saved_at)?->timezone(self::TIMEZONE)->format('M d, Y · g:i A') : null,
            'actor' => $complete ? ($last?->dealerReceiptUpdatedBy?->name ?: 'Dealer') : 'Dealer',
            'role_label' => $complete ? ($visible->every(fn (LtoRecord $record) => $record->dealer_received_cr_at !== null) ? 'All Received · COMPLETED' : 'Receiving Complete · COMPLETED')
                : ($visible->contains(fn (LtoRecord $record) => $record->dealerReceiptPartiallyComplete()) ? 'OR/CR Received' : 'Manual Receiving'),
            'details' => '',
            'dealer_receipts' => $visible->map(fn (LtoRecord $record) => [
                'record' => $record,
                'can_confirm' => $eligibleIds->contains($record->id)
                    && strtolower(trim((string) $user->status)) === 'active',
                'can_receive_plate' => $record->canDealerReceivePhysicalPlate(),
            ])->all(),
        ];
    }

    /** Keep transfer information in the earlier dealer milestone. */
    private function withDealerTransfer(array $step, ?array $transfer): array
    {
        if ($transfer) {
            $step['dealer_transfer'] = $transfer;
            if ($transfer['status'] === 'current') {
                $step['status'] = 'current';
                $step['is_transfer'] = true;
            }
        }

        return $step;
    }

    /** Use the active transfer, including an RFP transfer inherited by its vehicles. */
    private function getTransferStep(LtoRecord|PaymentRequest $target): array
    {
        $owners = collect([$target]);
        if ($target instanceof LtoRecord && $target->relationLoaded('paymentRequests')) {
            $owners = $owners->concat($target->paymentRequests->sortByDesc('id'));
        }
        foreach ($owners as $owner) {
            $owner->loadMissing(['activeTransferRequest.requestedBy', 'activeTransferRequest.respondedBy',
                'latestTransferRequest.requestedBy', 'latestTransferRequest.respondedBy']);
        }

        $owner = $owners->first(fn ($candidate) => $candidate->activeTransferRequest !== null
            || ($candidate->latestTransferRequest === null && $candidate->transfer_status === AreaTransferRequest::STATUS_AWAITING_APPROVAL))
            ?? $owners->first(fn ($candidate) => $candidate->latestTransferRequest !== null || filled($candidate->transfer_status));
        if ($owner === null) {
            return [null, null];
        }

        $transfer = $owner->activeTransferRequest ?? $owner->latestTransferRequest;
        $status = $transfer?->status ?? $owner->transfer_status;
        $fromArea = $transfer?->from_area ?: $owner->transfer_from_area;
        $toArea = $transfer?->to_area ?: $owner->transfer_to_area;
        $time = ($transfer?->responded_at ?? $owner->transferred_at ?? $transfer?->updated_at ?? $transfer?->created_at)?->timezone(self::TIMEZONE);
        $pending = in_array($status, [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED], true);

        return [[
            'title' => "Area Transfer: {$fromArea} → {$toArea}",
            'section' => 'transfer',
            'is_transfer' => true,
            'status' => match ($status) {
                AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED => 'current',
                default => 'completed',
            },
            'date_time' => $time?->format('M d, Y · g:i A'),
            'actor' => $transfer?->respondedBy?->name ?: ($transfer?->requestedBy?->name ?: 'LTO Supervisor'),
            'role_label' => $pending ? 'Awaiting Receiving Region Acceptance' : 'Transfer Handled',
            'details' => $pending
                ? "Awaiting acceptance by {$toArea} before OR, CR and physical plate processing can continue."
                : "Transfer Status: {$status}".($transfer?->transfer_notes ? " · Notes: {$transfer->transfer_notes}" : ''),
            'meta' => ['From Area' => $fromArea, 'To Area' => $toArea, 'Status' => $status],
        ], $time];
    }

    private function getTransferHistory(LtoRecord|PaymentRequest $target): array
    {
        $history = app(TransferTimeline::class)->forTarget($target);
        if ($history === []) {
            [$latest, $time] = $this->getTransferStep($target);

            return [$latest ? [$latest] : [], $latest, $time];
        }

        $latest = $history[array_key_last($history)];
        $active = collect($history)->last(fn ($step) => $step['status'] === 'current') ?? $latest;
        $time = filled($latest['event_at'] ?? null) ? Carbon::parse($latest['event_at']) : null;

        return [$history, $active, $time];
    }

    /** Preserve every attempt and place pre-RFP transfer history before submission. */
    private function appendTransferSteps(array $base, array $history, ?\DateTimeInterface $createdAt = null): array
    {
        $before = [];
        $after = [];
        foreach ($history as $index => $step) {
            $key = $index === array_key_last($history) ? 'transfer' : 'transfer_'.$index;
            if ($createdAt && filled($step['event_at'] ?? null) && Carbon::parse($step['event_at'])->lte($createdAt)) {
                $before[$key] = $step;
            } else {
                $after[$key] = $step;
            }
        }

        return $before + $base + $after;
    }

    /** Keep partial registration context without splitting the transmittal milestone. */
    private function withTransmittalAvailability(array $steps, ?User $user = null): array
    {
        if ($user?->isCNC()) {
            return $steps;
        }

        foreach ($steps as $index => $step) {
            $records = $step['transmittal_records'] ?? collect();
            if ($records->isEmpty() || ! $records->contains(fn (LtoRecord $record) => $record->requiresTwoTransmittals())) {
                continue;
            }

            $total = $step['customer_transmittal']['total'];
            $platesAvailable = $records->every(fn (LtoRecord $record) => (bool) $record->has_physical_plate);
            $originalCopiesAvailable = $records->every(fn (LtoRecord $record) => (bool) $record->has_original_cr);
            $documentsReady = $records->count() === $total
                && $records->every(fn (LtoRecord $record) => $record->isReadyForTransmittal());
            foreach ($steps as $previousIndex => &$previous) {
                if ($previousIndex >= $index) {
                    break;
                }
                if ($previous['title'] === 'Physical Plate, OR & CR Availability') {
                    $previous['title'] = 'OR & CR Availability';
                    if ($documentsReady) {
                        $previous['status'] = 'completed';
                    }
                    unset($previous['requirements']['Physical Plate Available']);
                }
                if (in_array($previous['title'], ['Registered', 'Request Registered & Final Sign-off'], true)) {
                    $registrationComplete = $platesAvailable && $originalCopiesAvailable;
                    $previous['title'] = $registrationComplete ? 'Registered' : 'Partially Registered';
                    $previous['role_label'] = $registrationComplete ? 'Registration Requirements Confirmed' : 'Registration Confirmations Pending';
                    $previous['details'] = $registrationComplete
                        ? 'OR, CR, Physical Plate, and Original CR Copy are available.'
                        : 'OR and CR are available. Confirm the remaining items to complete registration.';
                    if ($documentsReady) {
                        $previous['status'] = 'completed';
                    }
                }
            }
            unset($previous);
        }

        return $steps;
    }

    /** Only the first unfinished milestone is active; a pending transfer pauses all other work. */
    private function applyLifecycleProgress(array $steps, bool $terminal = false, ?User $user = null): array
    {
        $steps = $this->withTransmittalAvailability($steps, $user);
        $activeIndex = null;
        if (! $terminal) {
            foreach ($steps as $index => $step) {
                if (($step['is_transfer'] ?? false) && $step['status'] === 'current') {
                    $activeIndex = $index;
                    break;
                }
            }
            if ($activeIndex === null) {
                foreach ($steps as $index => $step) {
                    if (in_array($step['status'], ['current', 'pending'], true)) {
                        $activeIndex = $index;
                        break;
                    }
                }
            }
        }

        $transferPending = $activeIndex !== null && ($steps[$activeIndex]['is_transfer'] ?? false);
        foreach ($steps as $index => &$step) {
            if (in_array($step['status'], ['current', 'pending'], true)) {
                $step['status'] = $index === $activeIndex ? 'current' : 'pending';
            }
            if ($terminal || $transferPending || $step['status'] === 'pending') {
                foreach ($step['short_payments'] ?? [] as $groupIndex => $group) {
                    foreach ($group['steps'] as $subIndex => $subStep) {
                        if ($subStep['status'] === 'current') {
                            $step['short_payments'][$groupIndex]['steps'][$subIndex]['status'] = 'pending';
                        }
                    }
                }
            }
        }
        unset($step);

        return $steps;
    }
}
