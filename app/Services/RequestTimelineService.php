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
use Illuminate\Support\Collection;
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
        return $user->region ? RfpRates::canonicalArea($user->region) : null;
    }

    public function isAreaLocked(User $user): bool
    {
        return $user->hasRegionalNotificationScope() && $user->assignedArea() !== null;
    }

    public function getTimelineRequests(
        User $user,
        ?string $areaFilter = null,
        ?string $statusFilter = null,
        ?string $search = null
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
            if ($user->isCNC() && ! in_array($canonicalArea, $user->cncAreas(), true)) {
                $query->whereRaw('1 = 0');
            } else {
                $aliases = $this->workflow->areaAliases($canonicalArea);
                $query->whereIn(DB::raw('UPPER(TRIM(from_region))'), $aliases);
            }
        }

        // Status restrictions: default to Processing / Processed requests
        $statusFilter = strtolower(trim((string) $statusFilter));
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

        // Imported registrations are completed directly on the vehicle record, so they
        // do not have a PaymentRequest to be returned by the query above. Surface the
        // completed records alongside RFPs on the processing timeline.
        $importedRegistrations = collect();
        if (! in_array($statusFilter, ['processing', 'on_going'], true)) {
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
                if ($user->isCNC() && ! in_array($canonicalArea, $user->cncAreas(), true)) {
                    $importedQuery->whereRaw('1 = 0');
                } else {
                    $importedQuery->whereIn(
                        DB::raw('UPPER(TRIM(lto_records.region))'),
                        $this->workflow->areaAliases($canonicalArea)
                    );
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
        }

        $allTimelineRecords = $requests
            ->flatMap(fn (PaymentRequest $rfp) => $rfp->items->pluck('record'))
            ->concat($importedRegistrations)
            ->filter()
            ->unique('id')
            ->values();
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

        return $requests->concat($importedRegistrations)
            ->sortByDesc(fn (PaymentRequest|LtoRecord $entry) => $entry instanceof LtoRecord
                ? $entry->imported_closed_at?->getTimestamp() ?? $entry->created_at?->getTimestamp() ?? 0
                : $entry->created_at?->getTimestamp() ?? 0)
            ->values();
    }

    public function getTimelineSteps(PaymentRequest $rfp, ?User $user = null): array
    {
        $steps = [];
        $tz = self::TIMEZONE;

        // Step 1: RFP Submission / Created
        $createdTime = $rfp->created_at ? $rfp->created_at->timezone($tz) : null;
        $createdStep = [
            'title' => 'Request Created (RFP Submitted)',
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
            $rfp->loadMissing([
                'requestedBy',
                'approvedBy',
                'closedBy',
                'finishedBy',
                'items.registrationDocuments.uploadedBy',
                'items.registrationVerifiedBy',
                'items.record',
                'shortPaymentRfps' => fn ($q) => $q->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))->with(['requestedBy', 'approvedBy']),
            ]);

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

            $correctionItem = $rfp->items->firstWhere('registration_correction_requested_at', '!==', null);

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

            if ($correctionItem) {
                $docDetails .= ' [Correction Requested: '.$correctionItem->registration_review_notes.']';
            }

            $docRequirements = $isCncViewer
                ? [
                    'Official Receipt (OR)' => $rfp->items->filter(fn ($item) => $item->registrationDocuments->contains('document_type', 'official_receipt'))->count()." / {$totalVehicles}",
                    'Certificate of Registration (CR)' => $rfp->items->filter(fn ($item) => $item->registrationDocuments->contains('document_type', 'certificate_of_registration'))->count()." / {$totalVehicles}",
                    'Original CR Copy' => $rfp->items->filter(fn ($item) => $item->hasOriginalCrAvailable())->count()." / {$totalVehicles}",
                ]
                : [
                    'Physical Plate Available' => $rfp->items->filter(fn ($item) => $item->hasPhysicalPlateAvailable())->count()." / {$totalVehicles}",
                    'Official Receipt (OR)' => $rfp->items->filter(fn ($item) => $item->registrationDocuments->contains('document_type', 'official_receipt'))->count()." / {$totalVehicles}",
                    'Certificate of Registration (CR)' => $rfp->items->filter(fn ($item) => $item->registrationDocuments->contains('document_type', 'certificate_of_registration'))->count()." / {$totalVehicles}",
                    'Original CR Copy' => $rfp->items->filter(fn ($item) => $item->hasOriginalCrAvailable())->count()." / {$totalVehicles}",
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
                'correction' => $correctionItem ? [
                    'requested_at' => $correctionItem->registration_correction_requested_at?->timezone($tz)->format('M d, Y · g:i A'),
                    'notes' => $correctionItem->registration_review_notes,
                ] : null,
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
                        : ($isClosed
                        ? 'Registration recorded. Awaiting all short payments to be marked as Accomplished before final sign-off (REGISTERED).'
                        : ($hasUnpaidShortPayment
                            ? 'Awaiting OR & CR submission and short payments to be marked as Accomplished before completion (REGISTERED).'
                            : 'Request will automatically be marked as Registered once OR and CR are uploaded for every vehicle (REGISTERED).'))),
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
                $sub2 = "{$parentStepNum}.".($existingSubsteps + 2);

                $baseSteps[$anchor]['short_payments'][] = [
                    'series' => $sp->request_series_code,
                    'rfp_number' => $sp->rfp_number,
                    'amount' => '₱'.number_format((float) $sp->total_amount, 2),
                    'status' => $sp->status,
                    'is_paid' => $isSpPaid,
                    'steps' => [
                        [
                            'step_number' => $sub1,
                            'title' => 'Short Payment Request',
                            'status' => 'completed',
                            'date_time' => $sp->created_at?->timezone($tz)->format('M d, Y · g:i A'),
                            'actor' => $sp->requestedBy?->name ?: ($sp->prepared_by ?: 'LTO Staff'),
                            'role_label' => 'Initiated by Staff',
                            'details' => 'Short payment of ₱'.number_format((float) $sp->total_amount, 2)." requested for {$sp->items->count()} vehicle(s).",
                            'meta' => array_filter([
                                'Series' => $sp->request_series_code,
                                'RFP No' => $sp->rfp_number,
                                'Amount' => '₱'.number_format((float) $sp->total_amount, 2),
                                'Payee' => $sp->check_pay_to,
                            ]),
                        ],
                        [
                            'step_number' => $sub2,
                            'title' => 'Short Payment Accomplished',
                            'status' => $isSpPaid ? 'completed' : 'current',
                            'date_time' => $spPaidDate,
                            'actor' => $isSpPaid ? ($sp->requestedBy?->name ?: ($sp->prepared_by ?: 'LTO Staff')) : 'LTO Staff',
                            'role_label' => $isSpPaid ? 'Accomplished by Staff' : 'Awaiting Staff Confirmation',
                            'details' => $isSpPaid
                                ? 'Short payment of ₱'.number_format((float) $sp->total_amount, 2).' marked as Accomplished by LTO Staff.'
                                : 'Awaiting LTO Staff to mark the short payment as Accomplished.',
                            'meta' => array_filter([
                                'Amount' => '₱'.number_format((float) $sp->total_amount, 2),
                                'Payee' => $sp->check_pay_to,
                                'Status' => $sp->displayStatus(),
                            ]),
                        ],
                    ],
                ];
            }

            $steps = array_values($baseSteps);
        } else {
            // Short Payment RFP Flow: 1. Created -> 2. Supervisor Approval -> 3. Short Payment Accomplished by Staff
            // No supervisor closure/settlement step required.
            $steps = array_values($this->appendTransferSteps(['created' => $createdStep], $transferSteps, $rfp->created_at));
            foreach ($steps as $index => &$step) {
                $step['step_number'] = $index + 1;
            }
            unset($step);

            $isApproved = $rfp->approved_by !== null
                || $rfp->approved_date !== null
                || in_array($rfp->status, ['Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true);
            $isPaid = in_array($rfp->status, ['Paid', 'Closed', 'Completed', 'Registered', 'Finished'], true);

            $approvalDateTime = null;
            if ($isApproved) {
                if ($rfp->approved_date) {
                    $approvalDateTime = Carbon::parse($rfp->approved_date)->format('M d, Y');
                } elseif ($rfp->updated_at) {
                    $approvalDateTime = $rfp->updated_at->timezone($tz)->format('M d, Y · g:i A');
                }
            }

            $steps[] = [
                'step_number' => count($steps) + 1,
                'title' => 'LTO Supervisor Approval',
                'status' => $isApproved ? 'completed' : ($rfp->status === PaymentRequest::STATUS_FOR_APPROVAL ? 'current' : 'pending'),
                'date_time' => $approvalDateTime,
                'actor' => $rfp->approvedBy?->name ?: ($isApproved ? 'LTO Supervisor' : 'Awaiting Supervisor Review'),
                'role_label' => $isApproved ? 'Approved by Supervisor' : 'Awaiting Approval',
                'details' => $isApproved
                    ? "Approved by supervisor for {$rfp->payment_mode} payment to {$rfp->check_pay_to}."
                    : 'Awaiting LTO Supervisor review and payment authorization.',
                'meta' => array_filter([
                    'Payment Mode' => $rfp->payment_mode,
                    'Payee' => $rfp->check_pay_to,
                    'Pre-approval' => $rfp->requesting_approver,
                    'Finance Approver' => $rfp->finance_approver,
                ]),
            ];

            $paidDateTime = $isPaid ? $rfp->updated_at?->timezone($tz)->format('M d, Y · g:i A') : null;

            $steps[] = [
                'step_number' => count($steps) + 1,
                'title' => 'Short Payment Accomplished',
                'status' => $isPaid ? 'completed' : ($isApproved ? 'current' : 'pending'),
                'date_time' => $paidDateTime,
                'actor' => $isPaid ? ($rfp->requestedBy?->name ?: ($rfp->prepared_by ?: 'LTO Staff')) : 'LTO Staff',
                'role_label' => $isPaid ? 'Accomplished by Staff' : ($isApproved ? 'Awaiting Staff Confirmation' : 'Requires Prior Approval'),
                'details' => $isPaid
                    ? 'Payment of ₱'.number_format((float) $rfp->total_amount, 2).' marked as Accomplished by LTO Staff. Short payment is fully accomplished.'
                    : ($isApproved
                        ? 'Approved by supervisor. Awaiting LTO Staff to mark the short payment as Accomplished.'
                        : 'Awaiting supervisor approval before the short payment can be marked as Accomplished.'),
                'meta' => array_filter([
                    'Amount' => '₱'.number_format((float) $rfp->total_amount, 2),
                    'Payment Mode' => $rfp->payment_mode,
                    'Payee' => $rfp->check_pay_to,
                    'Status' => $rfp->displayStatus(),
                ]),
            ];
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

        return $this->applyLifecycleProgress($steps, in_array($rfp->status, ['Cancelled', 'Rejected'], true), $user);
    }

    public function getVehicleTimelineSteps(LtoRecord $record, ?User $user = null): array
    {
        $steps = [];
        $tz = self::TIMEZONE;
        $isCncViewer = (bool) $user?->isCNC();

        $record->loadMissing([
            'creator',
            'updater',
            'latestTransferRequest.requestedBy',
            'latestTransferRequest.respondedBy',
            'activeTransferRequest.requestedBy',
            'activeTransferRequest.respondedBy',
            'transferRequests.requestedBy',
            'transferRequests.respondedBy',
            'transferRequests.documents',
            'paymentRequests' => fn ($q) => $q
                ->whereIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id'))
                ->with(['requestedBy', 'approvedBy', 'closedBy', 'finishedBy',
                    'items.registrationDocuments.uploadedBy', 'items.registrationVerifiedBy', 'shortPaymentDecidedBy',
                    'activeTransferRequest.requestedBy', 'activeTransferRequest.respondedBy',
                    'latestTransferRequest.requestedBy', 'latestTransferRequest.respondedBy']),
        ]);

        [$transferSteps, $transferStep, $transferTime] = $this->getTransferHistory($record);

        if ($record->wasImportedClosed()) {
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
                            'Official Receipt (OR)' => $record->hasOfficialReceipt() ? 'Uploaded' : 'Missing',
                            'Certificate of Registration (CR)' => $record->hasCertificateOfRegistration() ? 'Uploaded' : 'Missing',
                            'Original CR Copy' => $record->has_original_cr ? 'Confirmed' : 'Pending',
                        ]
                        : [
                            'Physical Plate Available' => $record->has_physical_plate ? 'Yes' : 'No',
                            'Official Receipt (OR)' => $record->hasOfficialReceipt() ? 'Uploaded' : 'Missing',
                            'Certificate of Registration (CR)' => $record->hasCertificateOfRegistration() ? 'Uploaded' : 'Missing',
                            'Original CR Copy' => $record->has_original_cr ? 'Confirmed' : 'Pending',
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

        // Step 1: Vehicle Encoded / Imported
        $createdTime = $record->created_at ? $record->created_at->timezone($tz) : null;
        $encodedStep = [
            'title' => 'Vehicle Encoded / Imported',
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

        // Primary Registration RFP for this vehicle
        $registrationRfp = $record->paymentRequests->sortByDesc('id')->first(fn (PaymentRequest $request) => $request->request_type === LtoRequestWorkflow::REGISTRATION
            && ! in_array($request->status, ['Cancelled', 'Rejected'], true));

        // Vehicle's specific item within that RFP
        $rfpItem = $registrationRfp
            ? $registrationRfp->items->firstWhere('lto_record_id', $record->id)
            : null;

        // Step: RFP Request Submission
        if ($registrationRfp) {
            $rfpCreatedTime = $registrationRfp->created_at ? $registrationRfp->created_at->timezone($tz) : null;
            $submissionStep = [
                'title' => 'Request Created (RFP Submitted)',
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
        } else {
            $submissionStep = [
                'title' => 'Request Created (RFP Submitted)',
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

        // Step: Payment Approval & Disbursement
        $approvalDateTimeRaw = null;
        if ($registrationRfp) {
            $isApproved = $registrationRfp->approved_by !== null
                || $registrationRfp->approved_date !== null
                || in_array($registrationRfp->status, ['Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true);
            $isPaid = in_array($registrationRfp->status, ['Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true);

            $approvalDateTime = null;
            if ($isApproved) {
                if ($registrationRfp->approved_date) {
                    $approvalDateTimeRaw = Carbon::parse($registrationRfp->approved_date);
                    $approvalDateTime = $approvalDateTimeRaw->format('M d, Y');
                } elseif ($registrationRfp->updated_at) {
                    $approvalDateTimeRaw = $registrationRfp->updated_at;
                    $approvalDateTime = $registrationRfp->updated_at->timezone($tz)->format('M d, Y · g:i A');
                }
            }

            $paymentStep = [
                'title' => $isPaid ? 'Payment Approved & Paid' : 'Payment Approval',
                'status' => $isPaid ? 'completed' : ($isApproved ? 'completed' : ($registrationRfp->status === PaymentRequest::STATUS_FOR_APPROVAL ? 'current' : 'pending')),
                'date_time' => $approvalDateTime,
                'actor' => $registrationRfp->approvedBy?->name ?: ($isApproved ? 'LTO Supervisor / Finance' : 'Awaiting Supervisor Review'),
                'role_label' => $isPaid ? 'Payment Settled' : ($isApproved ? 'Approved by Supervisor' : 'Awaiting Approval'),
                'details' => $isPaid
                    ? "Payment settled and marked as Paid for {$registrationRfp->payment_mode} payment to {$registrationRfp->check_pay_to}."
                    : ($isApproved
                        ? "Approved for {$registrationRfp->payment_mode} payment to {$registrationRfp->check_pay_to}."
                        : 'Awaiting LTO Supervisor review and payment authorization.'),
                'meta' => array_filter([
                    'Payment Mode' => $registrationRfp->payment_mode,
                    'Payee' => $registrationRfp->check_pay_to,
                ]),
            ];
        } else {
            $paymentStep = [
                'title' => 'Payment Approval & Settlement',
                'status' => 'pending',
                'date_time' => null,
                'actor' => 'LTO Supervisor / Finance',
                'role_label' => 'Upcoming Stage',
                'details' => 'Payment authorization and release will follow after Payment Request (RFP) submission.',
            ];
        }

        // Step: Submission of LTO OR & CR
        $docsList = [];
        $latestDocTime = null;
        if ($rfpItem) {
            foreach ($rfpItem->registrationDocuments as $doc) {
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
                ];
            }
        }

        $isDocStepCompleted = $isCncViewer
            ? $record->registrationDocumentsComplete() && $record->has_original_cr
            : $record->registrationRequirementsComplete();
        $isDocStepCurrent = ! $isDocStepCompleted && ($docsList || ($registrationRfp && in_array($registrationRfp->status, ['Approved', 'Processing', 'Paid', 'For Approval'], true)));

        $docStepStatus = 'pending';
        if ($isDocStepCompleted) {
            $docStepStatus = 'completed';
        } elseif ($isDocStepCurrent) {
            $docStepStatus = 'current';
        }

        $docStep = [
            'title' => $isCncViewer ? 'OR & CR Availability' : 'Physical Plate, OR & CR Availability',
            'section' => 'request',
            'status' => $docStepStatus,
            'date_time' => $latestDocTime ? $latestDocTime->format('M d, Y · g:i A') : null,
            'actor' => $docsList ? ($docsList[count($docsList) - 1]['uploader'] ?? 'LTO Staff') : 'LTO Staff',
            'role_label' => count($docsList) > 0 ? count($docsList).' Document(s) Uploaded' : 'Staff Document Upload',
            'details' => count($docsList) > 0
                ? count($docsList)." official registration document(s) uploaded for CS #{$record->cs_no}."
                : 'Awaiting Official Receipt (OR) and Certificate of Registration (CR) upload by LTO Staff.',
            'sub_items' => $docsList,
            'correction' => $rfpItem?->registration_correction_requested_at ? [
                'requested_at' => $rfpItem->registration_correction_requested_at->timezone($tz)->format('M d, Y · g:i A'),
                'notes' => $rfpItem->registration_review_notes,
            ] : null,
            'requirements' => $isCncViewer
                ? [
                    'Official Receipt (OR)' => $rfpItem?->registrationDocuments->contains('document_type', 'official_receipt') ? 'Uploaded' : 'Missing',
                    'Certificate of Registration (CR)' => $rfpItem?->registrationDocuments->contains('document_type', 'certificate_of_registration') ? 'Uploaded' : 'Missing',
                    'Original CR Copy' => $record->has_original_cr ? 'Confirmed' : 'Pending',
                ]
                : [
                    'Physical Plate Available' => $record->has_physical_plate ? 'Yes' : 'No',
                    'Official Receipt (OR)' => $rfpItem?->registrationDocuments->contains('document_type', 'official_receipt') ? 'Uploaded' : 'Missing',
                    'Certificate of Registration (CR)' => $rfpItem?->registrationDocuments->contains('document_type', 'certificate_of_registration') ? 'Uploaded' : 'Missing',
                    'Original CR Copy' => $record->has_original_cr ? 'Confirmed' : 'Pending',
                ],
        ];

        // Step: Request Registered / final REGISTERED state
        $isClosed = $isDocStepCompleted && ! ($registrationRfp?->hasUnpaidShortPayments() ?? false) && ($isCncViewer
            || in_array(strtoupper(trim((string) $record->status)), ['CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'LTO PROCESSED'], true)
            || in_array(strtoupper(trim((string) $record->yana_status)), ['CLOSED', 'COMPLETED', 'REGISTERED'], true)
            || ($registrationRfp && in_array($registrationRfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)));

        $closeDateTime = ($registrationRfp?->finished_at ?? $registrationRfp?->closed_at ?? ($isClosed ? $record->updated_at : null))?->timezone($tz)->format('M d, Y · g:i A');

        $closedStep = [
            'title' => 'Registered',
            'section' => 'request',
            'status' => $isClosed ? 'completed' : 'pending',
            'date_time' => $closeDateTime,
            'actor' => ($registrationRfp?->finishedBy?->name ?: $registrationRfp?->closedBy?->name) ?: ($isClosed && $record->updater ? $record->updater->name : 'LTO Staff'),
            'role_label' => 'Request Registered',
            'details' => $isClosed
                ? 'LTO vehicle registration finalized and officially registered.'
                : (! $isCncViewer && $record->isPartiallyRegistered()
                    ? 'OR & CR are uploaded. Confirm any remaining items to complete registration.'
                    : 'On Going until OR & CR are uploaded. Any short payments must also be accomplished before completion.'),
        ];

        // Base vehicle steps map
        $baseSteps = [
            'encoded' => $encodedStep,
        ];
        if ($user?->isDealerPortalViewer()) {
            $baseSteps['submission'] = $this->withDealerTransfer($submissionStep, $transferStep);
            $baseSteps['submission']['transfer_history'] = $transferSteps;
        } elseif (! $isCncViewer) {
            $baseSteps = $this->appendTransferSteps($baseSteps, $transferSteps);
        }
        $baseSteps['docs'] = $docStep;
        if (! $user?->isDealerPortalViewer()) {
            $baseSteps['submission'] = $submissionStep;
        }
        $baseSteps['closed'] = $closedStep;
        $baseSteps['transmittal'] = [...$this->customerTransmittalStep(collect([$record]), $user, $record->cs_no), 'section' => 'transmittal'];
        if ($user?->isDealerPortalViewer()) {
            $baseSteps['received'] = [...$this->dealerReceiptStep(collect([$record]), $user), 'section' => 'transmittal', 'section_anchor' => '#dealer-receipt-documents'];
        }

        $num = 1;
        foreach ($baseSteps as $key => &$bStep) {
            $bStep['step_number'] = $num++;
            $bStep['short_payments'] = [];
        }
        unset($bStep);

        // Milestone reference timestamps for dynamic insertion
        $closeDateTimeRaw = $registrationRfp?->finished_at ?? $registrationRfp?->closed_at ?? ($isClosed ? $record->updated_at : null);

        // Check for short payment for this vehicle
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

        if ($hasShortPayment || $shortPaymentRfp) {
            $spCreatedAt = $shortPaymentRfp?->created_at ?? $record->updated_at;

            $vAnchor = 'docs';
            if ($closeDateTimeRaw && $spCreatedAt && $spCreatedAt->gte($closeDateTimeRaw)) {
                $vAnchor = 'closed';
            } elseif ($registrationRfp && in_array($registrationRfp->status, ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $vAnchor = 'docs';
            } elseif (isset($transferTime) && $transferTime && $spCreatedAt && $spCreatedAt->gte($transferTime)) {
                $vAnchor = $user?->isDealerPortalViewer() ? 'submission' : 'transfer';
            } else {
                $vAnchor = 'submission';
            }

            $spStatusRaw = strtoupper(trim((string) ($shortPaymentRfp?->status ?: $record->short_payment_status)));
            $isSpPaid = in_array($spStatusRaw, ['PAID', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'], true);
            $isSpApproved = in_array($spStatusRaw, ['APPROVED', 'PAID', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'], true);
            $isSpAwaitingApproval = in_array($spStatusRaw, ['FOR APPROVAL', 'FOR SHORT PAYMENT'], true);
            $isSpFailed = in_array($spStatusRaw, ['CANCELLED', 'REJECTED'], true);

            $spAmount = (float) ($record->short_payment_amount > 0 ? $record->short_payment_amount : ($shortPaymentRfp?->total_amount ?? 0));
            $parentStepNum = $baseSteps[$vAnchor]['step_number'];

            $spApprovedDate = $isSpApproved ? ($shortPaymentRfp?->approved_date ? Carbon::parse($shortPaymentRfp->approved_date)->format('M d, Y') : $shortPaymentRfp?->updated_at?->timezone($tz)->format('M d, Y · g:i A')) : null;
            $spPaidDate = $isSpPaid ? ($shortPaymentRfp?->updated_at ?? $record->updated_at)?->timezone($tz)->format('M d, Y · g:i A') : null;

            $baseSteps[$vAnchor]['short_payments'][] = [
                'series' => $shortPaymentRfp?->request_series_code ?? 'Short Payment',
                'rfp_number' => $shortPaymentRfp?->rfp_number,
                'amount' => '₱'.number_format($spAmount, 2),
                'status' => $shortPaymentRfp?->status ?: $record->short_payment_status,
                'is_paid' => $isSpPaid,
                'steps' => [
                    [
                        'step_number' => "{$parentStepNum}.1",
                        'title' => 'Short Payment Request',
                        'status' => 'completed',
                        'date_time' => ($shortPaymentRfp?->created_at ?? $record->updated_at)?->timezone($tz)->format('M d, Y · g:i A'),
                        'actor' => $shortPaymentRfp?->requestedBy?->name ?: 'LTO Staff',
                        'role_label' => 'Initiated by Staff',
                        'details' => 'Short payment of ₱'.number_format($spAmount, 2).' requested.',
                        'meta' => array_filter([
                            'Series' => $shortPaymentRfp?->request_series_code,
                            'Short Payment Amount' => '₱'.number_format($spAmount, 2),
                            'Status' => $shortPaymentRfp?->displayStatus() ?: ($spStatusRaw === 'PAID' ? 'Accomplished' : $record->short_payment_status),
                        ]),
                    ],
                    [
                        'step_number' => "{$parentStepNum}.2",
                        'title' => 'Short Payment Accomplished',
                        'status' => $isSpPaid ? 'completed' : 'current',
                        'date_time' => $spPaidDate,
                        'actor' => $isSpPaid ? ($shortPaymentRfp?->requestedBy?->name ?: 'LTO Staff') : 'LTO Staff',
                        'role_label' => $isSpPaid ? 'Accomplished by Staff' : 'Awaiting Staff Confirmation',
                        'details' => $isSpPaid
                            ? 'Short payment of ₱'.number_format($spAmount, 2).' marked as Accomplished by LTO Staff.'
                            : 'Awaiting LTO Staff to mark as Accomplished.',
                    ],
                ],
            ];
        }

        $steps = array_values($baseSteps);

        return $this->applyLifecycleProgress($steps, false, $user);
    }

    private function customerTransmittalStep(Collection $records, ?User $user = null, ?string $search = null, ?int $expectedCount = null): array
    {
        $records = $records->filter()->unique('id')->values();
        $transmittalLabel = $user?->transmittalLabel() ?? 'Transmittal';
        $expectedCount ??= $records->count();
        $formIds = $records->pluck('customer_transmittal_id')
            ->merge($records->pluck('or_cr_transmittal_id'))
            ->merge($records->pluck('physical_plate_transmittal_id'))
            ->merge($records->pluck('original_cr_transmittal_id'))
            ->filter()
            ->unique();
        if ($formIds->isNotEmpty()) {
            $records->each(fn (LtoRecord $record) => $record->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'bankTransmittalCompletedBy', 'dealerReceiptDocuments']));
        } elseif ($user?->isCNC()) {
            $records->each(fn (LtoRecord $record) => $record->loadMissing(['bankTransmittalCompletedBy']));
        }
        $transmittals = app(CustomerTransmittalWorkflow::class);
        $canManage = $transmittals->canManage($user);
        $canView = $user?->can('view-customer-transmittals');
        $forms = $canView && $formIds->isNotEmpty()
            ? ($this->preloadedTransmittalForms !== null
                ? $formIds->map(fn ($id) => $this->preloadedTransmittalForms->get($id))->filter()->sortBy('id')->values()
                : $transmittals->visibleTransmittals($user)->whereKey($formIds)->with([
                    'records.customerTransmittal', 'records.orCrTransmittal', 'records.physicalPlateTransmittal', 'records.originalCrTransmittal',
                    'orCrRecords.customerTransmittal', 'orCrRecords.orCrTransmittal', 'orCrRecords.physicalPlateTransmittal', 'orCrRecords.originalCrTransmittal',
                    'plateRecords.customerTransmittal', 'plateRecords.orCrTransmittal', 'plateRecords.physicalPlateTransmittal', 'plateRecords.originalCrTransmittal',
                    'originalCrRecords.customerTransmittal', 'originalCrRecords.orCrTransmittal', 'originalCrRecords.physicalPlateTransmittal', 'originalCrRecords.originalCrTransmittal',
                ])->orderBy('id')->get())
            : collect();

        if ($user?->isCNC()) {
            $originalCrReady = $records->filter(fn (LtoRecord $record) => (bool) $record->has_original_cr);
            $completed = $records->filter(fn (LtoRecord $record) => $record->hasBankTransmittalCompleted() || $record->hasCompletedTransmittal());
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
                    'Completed Bank Transmittals' => $completed->count().' / '.$expectedCount,
                ],
                'customer_transmittal' => [
                    'total' => $expectedCount,
                    'transmitted' => $completed->count(),
                    'awaiting_preparation' => max(0, $expectedCount - $originalCrReady->count()),
                    'awaiting_scan' => max(0, $originalCrReady->count() - $completed->count()),
                    'prepare_url' => null,
                    'forms' => $forms->map(fn ($form) => [
                        'id' => $form->id,
                        'reference' => $form->reference(), 'header' => $form->header(),
                        'phase' => $form->isOriginalCr() ? 'original_cr' : 'or_cr',
                        'transmitted' => $form->isTransmitted(),
                        'display_status' => $form->displayStatus($user),
                        'partial' => false,
                        'url' => route('customer-transmittals.show', $form),
                        'scan_url' => $form->isTransmitted() ? route('customer-transmittals.preview', $form) : null,
                        'print_url' => null,
                        'upload_url' => null,
                    ])->all(),
                ],
            ];
        }

        $transmitted = $records->filter(fn (LtoRecord $record) => $record->hasPhysicalPlateTransmitted()
            && (! $record->usesDocumentScopedTransmittal()
                || (($record->hasDealerPlateOnlyReceipt() || $record->hasOrCrTransmittedToDealer())
                    && ($record->hasOriginalCrTransmittedToDealer() || $record->hasOriginalCrTransmittedToCnc()))));
        $destinationCompleted = $records->filter(fn (LtoRecord $record) => $record->hasCompletedTransmittal());
        $step1Transmitted = $records->filter(fn (LtoRecord $record) => $record->customerTransmittal?->isTransmitted());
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
        $awaitingPlateStep2 = $records->contains(fn (LtoRecord $record) => $record->hasPartialStep1Transmittal() && ! ($record->physicalPlateTransmittal?->isTransmitted() ?? false));
        $details = $complete
            ? ''
            : ($awaitingPlateStep2
                ? ''
                : '');

        $pendingStatuses = $records
            ->reject(fn (LtoRecord $record) => $record->hasCompletedTransmittal())
            ->map(fn (LtoRecord $record) => $record->customerTransmittalStatus($user));
        $pendingRoleLabel = match (true) {
            $pendingStatuses->contains(LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER) => LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER,
            $pendingStatuses->contains(LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC) => LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC,
            default => LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO,
        };

        return [
            'title' => $transmittalLabel,
            'transmittal_records' => $records,
            'status' => $complete ? 'completed' : 'pending',
            'date_time' => $complete ? $last?->transmitted_at?->timezone(self::TIMEZONE)->format('M d, Y · g:i A') : null,
            'actor' => 'LTO Staff',
            'role_label' => $destinationComplete ? 'Completed Transmittal' : $pendingRoleLabel,
            'details' => $details,
            'meta' => [
                'Completed transmittals' => $destinationCompleted->count().' / '.$expectedCount,
                'Signed transmittal' => $complete ? 'Uploaded' : ($step1Transmitted->isNotEmpty() ? 'Partial Uploaded' : 'Pending'),
            ],
            'customer_transmittal' => [
                'total' => $expectedCount,
                'transmitted' => $destinationCompleted->count(),
                'awaiting_preparation' => max(0, $expectedCount - $preparedCount),
                'awaiting_scan' => max(0, $preparedCount - $transmitted->count()),
                'prepare_url' => $eligibleCount > 0 ? route('customer-transmittals.index', array_filter([
                    'transmittal_status' => 'for_transmittal', 'search' => $search,
                ])) : null,
                'forms' => $forms->map(fn ($form) => [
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
                    'url' => route('customer-transmittals.show', $form),
                    'scan_url' => $form->isTransmitted() ? route('customer-transmittals.preview', $form) : null,
                    'print_url' => $canManage ? route('customer-transmittals.print', $form) : null,
                    'upload_url' => $canManage && ! $form->isTransmitted() ? route('customer-transmittals.show', $form).'#signedTransmittal' : null,
                ])->all(),
            ],
        ];
    }

    public function getCustomerTransmittalTimelineSteps(CustomerTransmittal $transmittal, ?User $user = null): array
    {
        $user ??= auth()->user();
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
                'title' => 'Transmittal Form Prepared',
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
        $visible = $this->workflow->visibleRecords($user)->whereKey($records->pluck('id'))
            ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests
                ->whereNotIn('payment_requests.id', $this->workflow->visibleRequests($user)->select('payment_requests.id')))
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
            $steps[$index]['requirements'] = [
                'Physical Plate Available' => $records->filter(fn (LtoRecord $record) => $record->has_physical_plate)->count().' / '.$total,
            ];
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
