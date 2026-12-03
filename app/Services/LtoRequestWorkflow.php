<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Support\VehicleBrands;
use App\Support\VehicleBranches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LtoRequestWorkflow
{
    public const REGISTRATION = 'LTO Registration Fees';

    public const SHORT_PAYMENT = 'LTO Fees - Short Payment';

    public const FOR_SHORT_PAYMENT = 'For Short Payment';

    public const PENDING_TRANSMITTAL = 'Pending Transmittal';

    public const PENDING_TRANSMITTAL_LTO = 'Pending Transmittal (LTO)';

    public const PENDING_TRANSMITTAL_DEALER = 'Pending Transmittal (Dealer)';

    public const PENDING_TRANSMITTAL_CNC = 'Pending Transmittal (CNC)';

    public const TRANSMITTAL_STATUS_LABELS = [
        'pending_transit' => self::PENDING_TRANSMITTAL,
        'transmitted' => 'Completed Transmittal',
    ];

    public const LTO_TRANSMITTAL_STATUS_LABELS = [
        'lto_pending' => 'Pending Transmittal from LTO',
        'lto_transmitted' => 'Completed Transmittal from LTO',
    ];

    public const TRANSMITTAL_STATUS_ALIASES = [
        'pending_transmittal' => 'pending_transit',
        'incomplete_transmittal' => 'pending_transit',
        'partial_completed' => 'pending_transit',
        'lto_completed' => 'lto_transmitted',
    ];

    public static function isPendingTransmittalStatus(?string $status): bool
    {
        return in_array(strtoupper(trim((string) $status)), [
            'PENDING TRANSIT',
            'PENDING TRANSMITTAL',
            'PENDING TRANSMITTAL (LTO)',
            'PENDING TRANSMITTAL (DEALER)',
            'PENDING TRANSMITTAL (CNC)',
            'INCOMPLETE TRANSMITTAL',
            'PARTIAL COMPLETED',
            'PARTIALLY COMPLETED',
        ], true);
    }

    public function requestGroupKey(LtoRecord $record): array
    {
        $normalize = fn ($value) => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $value)));

        return [
            $normalize($record->brand),
            $normalize(VehicleBranches::find($record->branch)['branch'] ?? $record->branch),
            RfpRates::canonicalArea((string) $record->region),
        ];
    }

    public function ensureSameRequestGroup(Collection $records): void
    {
        if ($records->map(fn ($record) => $this->requestGroupKey($record))->unique()->count() > 1) {
            throw ValidationException::withMessages(['record_ids' => 'Select vehicles from the same brand, branch and area for one request.']);
        }
    }

    /** @return Builder<LtoRecord> */
    public function visibleRecords(?User $user = null): Builder
    {
        $query = LtoRecord::query();
        if (! $user) {
            return $query;
        }

        if ($user->isCNC()) {
            return $query->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $this->cncAreaAliases($user));
        }

        if ($user->isDealers() || $user->isGM()) {
            $branch = VehicleBranches::find($user->branch);
            if (! $branch || $branch['region'] !== $user->assignedArea()) {
                return $query->whereRaw('1 = 0');
            }
            if (filled($user->brand) && filled($branch['brand'] ?? null)
                && mb_strtoupper(VehicleBrands::normalize($user->brand)) !== mb_strtoupper(VehicleBrands::normalize($branch['brand']))) {
                return $query->whereRaw('1 = 0');
            }

            // SQLite uppercases ASCII only; normalize ñ explicitly for Las Piñas.
            // Compare entire names, never substrings, so branches remain isolated.
            return $this->assignedAreaQuery($query, $user, 'region')
                ->whereIn(DB::raw("UPPER(REPLACE(TRIM(lto_records.branch), 'ñ', 'Ñ'))"), VehicleBranches::namesFor($branch['branch']));
        } elseif ($user->isBrandScopedViewer() || $user->isDealerGM()) {
            $brand = mb_strtoupper(VehicleBrands::normalize($user->brand));
            if ($brand === '') {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereRaw('UPPER(TRIM(lto_records.brand)) = ?', [$brand]);
        } elseif ($user->isLTOSupervisor()) {
            $area = $user->assignedArea();
            if (! $area) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areaAliases($area);
            $query->where(function (Builder $q) use ($aliases) {
                $q->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
                    ->orWhere(function (Builder $sub) use ($aliases) {
                        $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                            ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                    })->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn(DB::raw('UPPER(TRIM(to_area))'), $aliases));
            });
        } elseif ($user->isLTOStaff()) {
            $area = $user->assignedArea();
            if (! $area) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areaAliases($area);
            $query->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases);
            $this->scopeRecordToProcessor($query, $user);
        }

        return $query;
    }

    public function scopeRecordToProcessor(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $staffQuery) use ($user) {
            $staffQuery->where(function (Builder $transferred) use ($user) {
                $transferred->whereHas('latestAcceptedTransferRequest', fn (Builder $tr) => $tr->where('assigned_to', $user->id));
            })->orWhere(function (Builder $untransferred) use ($user) {
                $untransferred->whereDoesntHave('latestAcceptedTransferRequest')
                    ->where(function (Builder $own) use ($user) {
                        $own->where('lto_records.created_by', $user->id)
                            ->orWhereHas('paymentRequests', fn (Builder $pr) => $pr->where('requested_by', $user->id))
                            ->orWhere('lto_records.imported_closed_by', $user->id)
                            ->orWhereHas('paymentRequestItems', fn (Builder $pri) => $pri->where('registration_verified_by', $user->id))
                            ->orWhereHas('paymentRequests', fn (Builder $pr) => $pr->where('closed_by', $user->id)->orWhere('finished_by', $user->id));
                    });
            });
        });
    }

    public function scopeRecordUnassignedProcessor(Builder $query): Builder
    {
        return $query->whereDoesntHave('latestAcceptedTransferRequest')
            ->whereNull('lto_records.created_by')
            ->whereNull('lto_records.imported_closed_by')
            ->whereDoesntHave('paymentRequests', fn (Builder $pr) => $pr->whereNotNull('requested_by'));
    }

    public function scopeRequestToProcessor(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $staffQuery) use ($user) {
            $staffQuery->where(function (Builder $transferred) use ($user) {
                $transferred->whereHas('items.record.latestAcceptedTransferRequest', fn (Builder $tr) => $tr->where('assigned_to', $user->id));
            })->orWhere(function (Builder $untransferred) use ($user) {
                $untransferred->whereDoesntHave('items.record.latestAcceptedTransferRequest')
                    ->where(function (Builder $own) use ($user) {
                        $own->where('payment_requests.requested_by', $user->id)
                            ->orWhere('payment_requests.closed_by', $user->id)
                            ->orWhere('payment_requests.finished_by', $user->id)
                            ->orWhereHas('items', fn (Builder $pri) => $pri->where('registration_verified_by', $user->id))
                            ->orWhereHas('items.record', fn (Builder $rec) => $rec->where('created_by', $user->id)->orWhere('imported_closed_by', $user->id));
                    });
            });
        });
    }

    public function scopeRequestUnassignedProcessor(Builder $query): Builder
    {
        return $query->whereDoesntHave('items.record.latestAcceptedTransferRequest')
            ->whereNull('payment_requests.requested_by')
            ->whereDoesntHave('items.record', fn (Builder $rec) => $rec->whereNotNull('created_by')->orWhereNotNull('imported_closed_by'));
    }

    /** Region-wide incoming requests are shared with Staff and Supervisors. */
    public function incomingTransfers(User $user): Builder
    {
        $query = AreaTransferRequest::query()->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL);
        if (! $user->isITAdmin() && ! $user->isLTOAdmin()) {
            $area = $user->assignedArea();
            $query->whereIn('to_area', $area ? $this->areaAliases($area) : []);
        }

        return $query;
    }

    public function visibleTransfers(User $user, string $tab = 'all'): Builder
    {
        if ($tab === 'incoming') {
            return $this->incomingTransfers($user);
        }

        $query = AreaTransferRequest::query();
        if ($user->isITAdmin() || $user->isLTOAdmin()) {
            return $query;
        }

        $area = $user->assignedArea();
        $aliases = $area ? $this->areaAliases($area) : [];

        return $query->where(function (Builder $query) use ($aliases, $tab, $user) {
            $query->where(function (Builder $origin) use ($aliases, $user) {
                $origin->whereIn('from_area', $aliases);
                if ($user->isLTOStaff()) {
                    $origin->where(fn (Builder $staff) => $staff->where('requested_by', $user->id)
                        ->orWhereHas('vehicle', fn (Builder $vehicle) => $vehicle->where('created_by', $user->id))
                        ->orWhere('status', AreaTransferRequest::STATUS_REJECTED));
                }
            })->orWhere(function (Builder $destination) use ($aliases, $tab, $user) {
                $destination->whereIn('to_area', $aliases)
                    ->where('status', '!=', AreaTransferRequest::STATUS_CANCELLED);
                if ($tab === 'history') {
                    $destination->where('status', '!=', AreaTransferRequest::STATUS_AWAITING_APPROVAL);
                }
                if ($user->isLTOStaff()) {
                    $destination->where(fn (Builder $staff) => $staff->where('assigned_to', $user->id)
                        ->orWhere('status', '!=', AreaTransferRequest::STATUS_ACCEPTED));
                }
            });
        });
    }

    /** Rejected transfer history uses the same regional visibility as the transfer table. */
    public function rejectedTransfers(User $user): Builder
    {
        $query = AreaTransferRequest::query()->where('status', AreaTransferRequest::STATUS_REJECTED);
        if (! $user->can('view-area-transfers')) {
            return $query->whereRaw('1 = 0');
        }
        if (! $user->isITAdmin() && ! $user->isLTOAdmin()) {
            $aliases = $user->assignedArea() ? $this->areaAliases($user->assignedArea()) : [];
            $query->where(fn (Builder $transfer) => $transfer
                ->whereIn('from_area', $aliases)->orWhereIn('to_area', $aliases));
        }

        return $query;
    }

    /** Link transfer badges to their review or rejection details, including legacy RFP transfers. */
    public function transferStatusUrl(LtoRecord $record, ?User $user): ?string
    {
        if (! $user?->can('view-area-transfers')) {
            return null;
        }

        $transfer = $record->unresolvedTransferRequest();
        if (! $transfer) {
            return null;
        }
        if (! $user->isITAdmin() && ! $user->isLTOAdmin()
            && ! in_array($user->assignedArea(), [RfpRates::canonicalArea($transfer->from_area), RfpRates::canonicalArea($transfer->to_area)], true)) {
            return null;
        }

        return route('transfers.show', $transfer).($transfer->status === AreaTransferRequest::STATUS_REJECTED ? '#transfer-reason' : '');
    }

    /** Keep outgoing cards and table filters separate from the receiving area's inbox. */
    public function outgoingTransferUnits(Builder $query, User $user): Builder
    {
        $query->where(fn (Builder $pending) => $pending
            ->where('lto_records.transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
            ->orWhereHas('activeTransferRequest')
            ->orWhereHas('paymentRequests', fn (Builder $requests) => $requests
                ->where('payment_requests.transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                ->orWhereHas('activeTransferRequest')));
        if ($user->isITAdmin() || $user->isLTOAdmin()) {
            return $query;
        }

        $area = $user->assignedArea();
        $aliases = $area ? $this->areaAliases($area) : [];

        return $query->where(fn (Builder $origin) => $origin
            ->whereIn('lto_records.transfer_from_area', $aliases)
            ->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn('from_area', $aliases))
            ->orWhereHas('paymentRequests.activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn('from_area', $aliases))
            ->orWhereHas('paymentRequests', fn (Builder $pr) => $pr->whereIn('payment_requests.transfer_from_area', $aliases))
            ->orWhere(fn (Builder $legacy) => $legacy
                ->where(fn (Builder $missingOrigin) => $missingOrigin
                    ->whereNull('lto_records.transfer_from_area')
                    ->orWhereRaw("TRIM(lto_records.transfer_from_area) = ''"))
                ->whereDoesntHave('activeTransferRequest')
                ->whereDoesntHave('paymentRequests.activeTransferRequest')
                ->whereIn('lto_records.region', $aliases)));
    }

    /** @return Builder<PaymentRequest> */
    public function visibleRequests(?User $user = null): Builder
    {
        $query = PaymentRequest::query();
        if (! $user) {
            return $query;
        }

        if ($user->isCNC()) {
            $visibleRecords = $this->visibleRecords($user)->select('lto_records.id');

            return $query->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $this->cncAreaAliases($user))
                ->whereHas('items')
                ->whereDoesntHave('items', fn (Builder $items) => $items
                    ->whereDoesntHave('record', fn (Builder $records) => $records->whereIn('lto_records.id', $visibleRecords)));
        }

        if ($user->isBrandScopedViewer() || $user->isDealerGM()) {
            $brand = mb_strtoupper(VehicleBrands::normalize($user->brand));
            if ($brand === '') {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereRaw('UPPER(TRIM(payment_requests.brand)) = ?', [$brand])
                ->whereDoesntHave('items.record', fn (Builder $records) => $records
                    ->where(fn (Builder $record) => $record
                        ->whereNull('lto_records.brand')
                        ->orWhereRaw('UPPER(TRIM(lto_records.brand)) <> ?', [$brand])));
        } elseif ($user->isLTOSupervisor()) {
            $area = $user->assignedArea();
            if (! $area) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areaAliases($area);
            $visibleRecords = $this->visibleRecords($user)->select('lto_records.id');
            $query->where(function (Builder $q) use ($aliases, $visibleRecords) {
                $q->where(function (Builder $regional) use ($aliases, $visibleRecords) {
                    $regional->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases)
                        ->whereDoesntHave('items.record', fn (Builder $records) => $records->whereNotIn('lto_records.id', $visibleRecords));
                })->orWhere(function (Builder $sub) use ($aliases) {
                    $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                        ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                });
            });
        } elseif ($user->isLTOStaff()) {
            $area = $user->assignedArea();
            if (! $area) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areaAliases($area);
            $visibleRecords = $this->visibleRecords($user)->select('lto_records.id');
            $query->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases)
                ->whereDoesntHave('items.record', fn (Builder $records) => $records->whereNotIn('lto_records.id', $visibleRecords));
            $this->scopeRequestToProcessor($query, $user);
        } elseif ($user->isDealers() || $user->isGM()) {
            // Without linked vehicles, a request cannot be attributed to a branch.
            // Mixed-branch requests must not expose another dealer's vehicles.
            $visibleRecords = $this->visibleRecords($user)->select('lto_records.id');

            return $this->assignedAreaQuery($query, $user, 'from_region')
                ->whereHas('items.record', fn (Builder $records) => $records->whereIn('lto_records.id', clone $visibleRecords))
                ->whereDoesntHave('items', fn (Builder $items) => $items->whereDoesntHave('record'))
                ->whereDoesntHave('items.record', fn (Builder $records) => $records->whereNotIn('lto_records.id', clone $visibleRecords));
        }

        return $query;
    }

    /**
     * @param  Builder<PaymentRequest>  $query
     * @return Builder<PaymentRequest>
     */
    public function ongoingRegistrationRequests(Builder $query): Builder
    {
        return $query->where('request_type', self::REGISTRATION)
            ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])
            ->where(fn (Builder $ongoing) => $ongoing
                ->whereNotIn('payment_requests.status', ['Closed', 'Completed', 'Registered', 'Finished'])
                ->orWhereNotIn('payment_requests.id', PaymentRequest::query()->withRegistrationRequirements()->select('payment_requests.id')));
    }

    /**
     * @param  Builder<PaymentRequest>  $query
     * @return Builder<PaymentRequest>
     */
    public function closedRegistrationRequests(Builder $query): Builder
    {
        return $query->where('request_type', self::REGISTRATION)
            ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'])
            ->withRegistrationRequirements();
    }

    /**
     * @param  Builder<PaymentRequest>  $query
     * @return Builder<PaymentRequest>
     */
    public function registeredRequests(Builder $query): Builder
    {
        return $this->closedRegistrationRequests($query)->whereNotIn('payment_requests.id',
            app(DealerReceiptWorkflow::class)->doneRequests(PaymentRequest::query())->select('payment_requests.id'));
    }

    /**
     * @param  Builder<PaymentRequest>  $query
     * @return Builder<PaymentRequest>
     */
    public function ongoingShortPaymentRequests(Builder $query): Builder
    {
        return $query->where('request_type', self::SHORT_PAYMENT)
            ->whereIn(
                DB::raw('UPPER(TRIM(payment_requests.status))'),
                array_map('strtoupper', array_diff(PaymentRequest::STATUSES, ['Cancelled', 'Rejected', 'Paid', 'Accomplished', 'Closed', 'Completed', 'Registered', 'Finished']))
            );
    }

    public function processingShortPaymentUnits(Builder $query): Builder
    {
        $ongoingStatuses = array_map(
            'strtoupper',
            array_diff(PaymentRequest::STATUSES, ['Cancelled', 'Rejected', 'Paid', 'Accomplished', 'Closed', 'Completed', 'Registered', 'Finished'])
        );

        return $query->where(function (Builder $q) use ($ongoingStatuses) {
            $q->where(function (Builder $sub) {
                $sub->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'])
                    ->where(function (Builder $spStatus) {
                        $spStatus->whereNull('lto_records.short_payment_status')
                            ->orWhereNotIn(DB::raw('UPPER(TRIM(lto_records.short_payment_status))'), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED']);
                    })
                    ->whereDoesntHave('paymentRequests', fn (Builder $pr) => $pr
                        ->where('request_type', self::SHORT_PAYMENT)
                        ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'CANCELLED', 'REJECTED']));
            })->orWhereHas('paymentRequests', fn (Builder $pr) => $pr
                ->where('request_type', self::SHORT_PAYMENT)
                ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), $ongoingStatuses));
        });
    }

    /** Count open registration work and unpaid short payments, excluding closed units. */
    public function activeRfpUnits(Builder $query): Builder
    {
        return $this->excludeClosedRecords($query)
            ->whereHas('paymentRequests', function (Builder $request) {
                $request->where(fn (Builder $registration) => $this->ongoingRegistrationRequests($registration))
                    ->orWhere(fn (Builder $shortPayment) => $this->activeRequests($shortPayment, self::SHORT_PAYMENT));
            });
    }

    /** Exclude units whose LTO status has already reached its closed state. */
    public function excludeClosedRecords(Builder $query): Builder
    {
        return $query->whereNotIn('lto_records.id', $this->completedRegistrationUnits(LtoRecord::query())->select('lto_records.id'));
    }

    /**
     * Registered units include documented registrations imported without an RFP.
     *
     * @param  Builder<LtoRecord>  $query
     * @return Builder<LtoRecord>
     */
    public function completedRegistrationUnits(Builder $query, ?User $user = null): Builder
    {
        if ($user?->isCNC()) {
            return $query->financingMethod()->withRegistrationRequirements();
        }

        return $query->withRegistrationRequirements();
    }

    public function originalCrAvailableUnits(Builder $query): Builder
    {
        return $query->where('lto_records.has_original_cr', true)
            ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0');
    }

    /** Vehicles with a confirmed Original CR copy, regardless of outstanding balance. */
    public function originalCrConfirmedUnits(Builder $query): Builder
    {
        return $query->where('lto_records.has_original_cr', true);
    }

    /** LTO Registration Status: Completed (OR/CR, Physical Plate, and Original CR all complete). */
    public function registrationCompletedUnits(Builder $query, ?User $user = null): Builder
    {
        if ($user?->isCNC()) {
            return $query->financingMethod()->withRegistrationRequirements();
        }

        return $this->completedRegistrationUnits($query, $user);
    }

    /** Vehicles in registration processing with documents or confirmations still outstanding. */
    public function registrationPendingUnits(Builder $query, ?User $user = null): Builder
    {
        if (! $user?->isLtoUser()) {
            return $this->registrationProcessingUnits($query, $user);
        }

        $preparedUnits = $this->transmittalReadyUnits(LtoRecord::query())
            ->where(fn (Builder $prepared) => $prepared
                ->whereNotNull('lto_records.customer_transmittal_id')
                ->orWhereNotNull('lto_records.original_cr_transmittal_id'))
            ->select('lto_records.id');
        $waitingForDocuments = $this->unitsWaitingForRegistrationAfterReceipt($user);

        return $query->where(fn (Builder $pending) => $pending
            ->where(fn (Builder $processing) => $this->registrationProcessingUnits($processing, $user)
                ->whereNotIn('lto_records.id', $preparedUnits))
            ->orWhereIntegerInRaw('lto_records.id', $waitingForDocuments));
    }

    private function registrationProcessingUnits(Builder $query, ?User $user): Builder
    {
        $latestRegistration = PaymentRequest::query()
            ->select('payment_requests.id')
            ->where('request_type', self::REGISTRATION)
            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED'])
            ->whereHas('items', fn (Builder $items) => $items
                ->whereColumn('payment_request_items.lto_record_id', 'lto_records.id'))
            ->latest('payment_requests.id')->limit(1);

        $query->withoutPendingTransfer()->where(fn (Builder $processing) => $processing
            ->whereNotNull('lto_records.imported_closed_at')
            ->orWhereHas('paymentRequests', fn (Builder $requests) => $this->ongoingRegistrationRequests($requests)
                ->where('payment_requests.id', $latestRegistration)
                ->whereNull('payment_requests.closed_at')));

        if ($user?->isCNC()) {
            $query->financingMethod();
        }

        $complete = $user?->isCNC() || $user?->isDealerPortalViewer()
            ? $this->registrationCompletedUnits(LtoRecord::query(), $user)
            : LtoRecord::query()->withRegistrationRequirements();

        return $query->whereNotIn('lto_records.id', $complete->select('lto_records.id'));
    }

    /** Find vehicles whose saved receipt leaves another step waiting for registration documents. */
    private function unitsWaitingForRegistrationAfterReceipt(User $user): array
    {
        $formColumns = 'id,type,status,transmitted_at,path,document_plan';

        return $this->signedTransmittalUnits($this->visibleRecords($user))
            ->where(fn (Builder $missing) => $missing->where('lto_records.has_physical_plate', false)
                ->orWhere('lto_records.has_original_cr', false))
            ->where(fn (Builder $receipt) => $receipt->whereNotNull('lto_records.dealer_receipt_saved_at')
                ->orWhereNotNull('lto_records.dealer_receiving_stages')
                ->orWhereNotNull('lto_records.bank_transmittal_completed_at'))
            ->with([
                'customerTransmittal:'.$formColumns.',vehicles',
                'orCrTransmittal:'.$formColumns,
                'physicalPlateTransmittal:'.$formColumns,
                'originalCrTransmittal:'.$formColumns,
                'dealerReceiptDocuments:id,lto_record_id,document_type',
            ])
            ->lazyById()
            ->filter(function (LtoRecord $record) {
                if ($record->usesDocumentScopedTransmittal()) {
                    return $record->pendingDocumentFollowUps() !== []
                        && $record->documentScopedForms()->every(
                            fn (CustomerTransmittal $form) => $record->transmittalReceiptConfirmed($form)
                        );
                }

                return ! $record->has_physical_plate && ! $record->step1TransmittalIncludedPlate()
                    && $record->physical_plate_transmittal_id === null && $record->step1TransmittalConfirmed();
            })
            ->pluck('id')->all();
    }

    /** Dealer: LTO signed the current step, or has transmitted every Dealer-destined item. */
    public function dealerLtoTransmittalCompletedUnits(Builder $query, ?User $user = null): Builder
    {
        return $query->where(fn (Builder $sent) => $this->dealerFinalTransmittalUnits($sent)
            ->orWhere(fn (Builder $awaiting) => $this->dealerCustomerTransmittalPendingUnits($awaiting, $user)));
    }

    private function dealerFinalTransmittalUnits(Builder $query): Builder
    {
        $signed = fn (Builder $form) => $form
            ->where('customer_transmittals.status', 'Transmitted')
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');

        $signedDealer = fn (Builder $form) => $signed($form)
            ->where(fn (Builder $dest) => $dest
                ->whereNull('customer_transmittals.document_plan')
                ->where('customer_transmittals.type', '!=', CustomerTransmittal::TYPE_FINANCING)
                ->orWhere(fn (Builder $scoped) => $scoped
                    ->whereNotNull('customer_transmittals.document_plan')
                    ->where('customer_transmittals.document_plan->destination', 'dealer')));

        return $this->transmittalReadyUnits($query)
            ->where('lto_records.has_physical_plate', true)
            ->where(function (Builder $transmitted) use ($signed, $signedDealer) {
                $transmitted->where(function (Builder $planned) use ($signedDealer) {
                    $planned->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                        ->where(fn (Builder $orCr) => $orCr
                            ->whereHas('customerTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                            ->orWhereHas('orCrTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or')))
                        ->where(fn (Builder $plate) => $plate
                            ->whereHas('customerTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'))
                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate')))
                        ->where(fn (Builder $origCr) => $origCr
                            ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                            ->orWhere(fn (Builder $zeroBal) => $zeroBal
                                ->where('lto_records.has_original_cr', true)
                                ->withPlannedDealerOriginalCr(signed: true)));
                })->orWhere(function (Builder $legacy) use ($signed) {
                    $legacy->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                        ->whereNull('customer_transmittals.document_plan')
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH))
                        ->where(fn (Builder $plate) => $plate
                            ->whereRaw('COALESCE(lto_records.customer_transmittal_includes_plate, lto_records.has_physical_plate) = 1')
                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signed($form)))
                        ->where(fn (Builder $origCr) => $origCr
                            ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                            ->orWhere('lto_records.has_original_cr', true)
                            ->orWhereNotNull('lto_records.imported_closed_at'));
                });
            });
    }

    /** Dealer: transmittal-ready vehicles awaiting their next signed form from LTO. */
    public function dealerLtoTransmittalPendingUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->transmittalReadyUnits($query)
            ->whereNotIn('lto_records.id', $this->dealerLtoTransmittalCompletedUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    /** Dealer: all Dealer-destined documents received and submitted to customer. */
    public function dealerCustomerTransmittalCompletedUnits(Builder $query, ?User $user = null): Builder
    {
        return app(DealerReceiptWorkflow::class)->completedUnits($query, $user)
            ->where(fn (Builder $received) => $received
                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                ->orWhereDoesntHave('customerTransmittal', fn (Builder $form) => $form
                    ->where('customer_transmittals.document_plan->destination', 'dealer'))
                ->orWhere(fn (Builder $originalCr) => $originalCr->withPlannedDealerOriginalCr(signed: true)));
    }

    /** Dealer: customer receipt is due for a signed transmittal. */
    public function dealerCustomerTransmittalPendingUnits(Builder $query, ?User $user = null): Builder
    {
        return app(DealerReceiptWorkflow::class)->awaitingTransmittedReceiptUnits($query, $user);
    }

    public function transmittalStatusUnits(Builder $query, User $user, string $status): Builder
    {
        return match ($status) {
            'lto_pending' => $user->isCNC()
                ? $query->withCncOriginalCrForm()->whereNot(fn (Builder $signed) => $signed->withSignedCncOriginalCr())
                : $this->dealerLtoTransmittalPendingUnits($query, $user),
            'lto_transmitted' => $user->isCNC()
                ? $query->withSignedCncOriginalCr()
                : $this->dealerLtoTransmittalCompletedUnits($query, $user),
            'pending_transit' => match (true) {
                $user->isCNC() => $this->bankPendingTransmittalUnits($query),
                $user->isDealerPortalViewer() => $this->dealerCustomerTransmittalPendingUnits($query, $user),
                $user->isLtoUser() => $this->ltoPendingTransmittalUnits($query,
                    $this->registrationPendingUnits($this->visibleRecords($user), $user), $user),
                default => $this->pendingTransitUnits($query),
            },
            'transmitted' => match (true) {
                $user->isCNC() => $this->bankCompletedTransmittalUnits($query),
                $user->isDealerPortalViewer() => $this->dealerCustomerTransmittalCompletedUnits($query, $user),
                $user->isLtoUser() => $this->ltoCompletedTransmittalUnits($query),
                default => $this->completedTransitUnits($query),
            },
            '', 'all' => $this->scopeTransmittalAudience(
                $user->isCNC()
                    ? $query->where(fn (Builder $cnc) => $cnc
                        ->whereNotNull('lto_records.bank_transmittal_completed_at')
                        ->orWhere(fn (Builder $signed) => $signed->withSignedCncOriginalCr())
                        ->orWhere(fn (Builder $ready) => $ready->financingMethod()
                            ->where('lto_records.has_original_cr', true)
                            ->whereNot(fn (Builder $record) => $record->withPlannedDealerOriginalCr())))
                    : $this->transmittalReadyUnits($query),
                $user
            ),
        };
    }

    /** CNC users only see CNC transmittals; Dealer portal users only see Dealer transmittals. */
    public function scopeTransmittalAudience(Builder $query, User $user): Builder
    {
        if ($user->isCNC()) {
            return $query->where(function (Builder $cncOnly) {
                $cncOnly->whereHas('customerTransmittal', fn (Builder $form) => $form
                    ->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING))
                    ->orWhereHas('originalCrTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_ORIGINAL_CR)
                        ->where(fn (Builder $dest) => $dest
                            ->whereNull('customer_transmittals.document_plan')
                            ->orWhereNull('customer_transmittals.document_plan->destination')
                            ->orWhere('customer_transmittals.document_plan->destination', '!=', 'dealer')))
                    ->orWhere(function (Builder $unlinkedCnc) {
                        $unlinkedCnc->whereNull('lto_records.original_cr_transmittal_id')
                            ->financingMethod()
                            ->whereNot(fn (Builder $dealerCr) => $dealerCr->withPlannedDealerOriginalCr());
                    });
            });
        }

        if ($user->isDealerPortalViewer()) {
            return $query->where(function (Builder $dealerOnly) {
                $dealerOnly->whereHas('customerTransmittal', fn (Builder $form) => $form
                    ->whereIn('customer_transmittals.type', [CustomerTransmittal::TYPE_CASH, CustomerTransmittal::TYPE_OR_CR]))
                    ->orWhereHas('orCrTransmittal')
                    ->orWhereHas('originalCrTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.document_plan->destination', 'dealer'))
                    ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $form
                        ->where(fn (Builder $dest) => $dest
                            ->whereNotNull('customer_transmittals.document_plan')
                            ->orWhereHas('plateRecords', fn (Builder $records) => $records
                                ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                    ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH)))))
                    ->orWhere(function (Builder $unlinkedDealer) {
                        $unlinkedDealer->whereNull('lto_records.customer_transmittal_id')
                            ->whereNull('lto_records.or_cr_transmittal_id')
                            ->whereNull('lto_records.physical_plate_transmittal_id');
                    });
            });
        }

        return $query;
    }

    /** CNC Bank Transmittal pending count: financing vehicles with confirmed Original CR copy not yet confirmed transmitted to bank. */
    public function bankPendingTransmittalUnits(Builder $query): Builder
    {
        return $query->where('lto_records.has_original_cr', true)
            ->where(fn (Builder $cnc) => $cnc->financingMethod()->orWhere(fn (Builder $signed) => $signed->withSignedCncOriginalCr()))
            ->whereNot(fn (Builder $record) => $record->withPlannedDealerOriginalCr())
            ->whereNull('lto_records.bank_transmittal_completed_at');
    }

    /** CNC Bank Transmittal completed count: vehicles confirmed completed by CNC. */
    public function bankCompletedTransmittalUnits(Builder $query): Builder
    {
        return $query->where('lto_records.has_original_cr', true)
            ->whereNotNull('lto_records.bank_transmittal_completed_at');
    }

    /** CNC: Financing units whose Official Receipt (OR) is not yet uploaded. */
    public function pendingOrFinancingUnits(Builder $query): Builder
    {
        return $query->financingMethod()
            ->whereDoesntHave('importedRegistrationDocuments', fn (Builder $docs) => $docs
                ->where('document_type', ImportedRegistrationDocument::OFFICIAL_RECEIPT))
            ->whereDoesntHave('paymentRequestItems', fn (Builder $items) => $items
                ->whereNull('registration_correction_requested_at')
                ->whereHas('paymentRequest', fn (Builder $rfp) => $rfp
                    ->where('request_type', self::REGISTRATION)
                    ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']))
                ->whereHas('registrationDocuments', fn (Builder $docs) => $docs
                    ->where('document_type', VehicleRegistrationDocument::OFFICIAL_RECEIPT)));
    }

    /** CNC: Financing units whose Original CR copy is not yet confirmed secured and transmitted. */
    public function pendingCrFinancingUnits(Builder $query): Builder
    {
        return $query->financingMethod()
            ->whereNot(function (Builder $securedAndTransmitted) {
                $securedAndTransmitted->where('lto_records.has_original_cr', true)
                    ->where(function (Builder $transmitted) {
                        $transmitted->whereNotNull('lto_records.bank_transmittal_completed_at')
                            ->orWhere(fn (Builder $cnc) => $cnc->withSignedCncOriginalCr());
                    });
            });
    }

    public function registeredUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->completedRegistrationUnits($query)->whereNotIn('lto_records.id',
            app(DealerReceiptWorkflow::class)->completedUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    /** Shared readiness rules for table statuses, selection, and signed transmittal uploads. */
    public function transmittalReadyUnits(Builder $query): Builder
    {
        $settled = ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'];

        return $query->withRegistrationDocuments()->withoutPendingTransfer()
            ->whereNotIn('lto_records.id', $this->processingShortPaymentUnits(LtoRecord::query())->select('lto_records.id'))
            ->whereNotIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.short_payment_status, '')))"), [
                'FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED', 'FOR SHORT PAYMENT',
            ])
            ->where(fn (Builder $balance) => $balance->whereNull('short_payment_amount')->orWhere('short_payment_amount', '<=', 0)
                ->orWhereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.short_payment_status, '')))"), $settled));
    }

    /** OR and CR are ready, but confirmation or a signed transmittal is still pending. */
    public function pendingTransitUnits(Builder $query): Builder
    {
        return $this->transmittalReadyUnits($query)
            ->whereNotIn('lto_records.id',
                $this->completedTransitUnits(LtoRecord::query())->select('lto_records.id'));
    }

    /**
     * LTO view: transmittal-ready vehicles where LTO has uploaded signed transmittals for ALL required
     * documents (OR, CR Copy, Physical Plate, and Original CR), regardless of whether Dealer or CNC has
     * confirmed receipt on their end.
     */
    public function ltoCompletedTransmittalUnits(Builder $query): Builder
    {
        $signed = fn (Builder $form) => $form
            ->where('customer_transmittals.status', 'Transmitted')
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');

        return $this->transmittalReadyUnits($query)
            ->where('lto_records.has_physical_plate', true)
            ->where('lto_records.has_original_cr', true)
            ->where(function (Builder $allSent) use ($signed) {
                $allSent->where(function (Builder $planned) use ($signed) {
                    $planned->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                        ->where(function (Builder $orCr) use ($signed) {
                            $orCr->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                                ->orWhereHas('orCrTransmittal', fn (Builder $form) => $signed($form)
                                    ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                                ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signed($form)
                                    ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'));
                        })
                        ->where(function (Builder $plate) use ($signed) {
                            $plate->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'))
                                ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signed($form)
                                    ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'));
                        })
                        ->where(function (Builder $origCr) {
                            $origCr->where(fn (Builder $zeroBal) => $zeroBal
                                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                                ->withPlannedDealerOriginalCr(signed: true))
                                ->orWhere(fn (Builder $financing) => $financing
                                    ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                                    ->withSignedCncOriginalCr());
                        });
                })->orWhere(function (Builder $legacy) use ($signed) {
                    $legacy->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                        ->whereNull('customer_transmittals.document_plan'))
                        ->where(function (Builder $plate) use ($signed) {
                            $plate->whereRaw('COALESCE(lto_records.customer_transmittal_includes_plate, lto_records.has_physical_plate) = 1')
                                ->orWhereHas('physicalPlateTransmittal', $signed);
                        });
                });
            });
    }

    /**
     * LTO view: transmittal-ready vehicles where LTO has not yet transmitted all documents AND it is
     * currently LTO's turn (disregarding vehicles currently waiting solely on Dealer or CNC action).
     */
    public function ltoPendingTransmittalUnits(Builder $query, Builder $registrationPending, ?User $user = null): Builder
    {
        $unsigned = fn (Builder $form) => $form->where(function (Builder $pending) {
            $pending->where('customer_transmittals.status', '!=', 'Transmitted')
                ->orWhereNull('customer_transmittals.transmitted_at')
                ->orWhereNull('customer_transmittals.path')
                ->orWhere('customer_transmittals.path', '=', '');
        });

        $transmittals = app(CustomerTransmittalWorkflow::class);
        $readyFollowUpIds = LtoRecord::query()->where(function (Builder $ready) use ($transmittals, $user) {
            $ready->whereIn('lto_records.id', $transmittals->eligiblePhysicalPlateUnits(LtoRecord::query(), $user)->select('lto_records.id'))
                ->orWhereIn('lto_records.id', $transmittals->eligibleOriginalCrUnits(LtoRecord::query(), $user)->select('lto_records.id'))
                ->orWhereIn('lto_records.id', $transmittals->eligibleOrCrUnits(LtoRecord::query(), $user)->select('lto_records.id'));
        })->select('lto_records.id');

        return $this->transmittalReadyUnits($query)
            ->whereNotIn('lto_records.id', $this->ltoCompletedTransmittalUnits(LtoRecord::query())->select('lto_records.id'))
            ->whereNotIn('lto_records.id', $registrationPending->select('lto_records.id'))
            ->where(function (Builder $ltoTurn) use ($unsigned, $readyFollowUpIds) {
                $ltoTurn->whereNull('lto_records.customer_transmittal_id')
                    ->orWhereHas('customerTransmittal', $unsigned)
                    ->orWhereHas('orCrTransmittal', $unsigned)
                    ->orWhereHas('physicalPlateTransmittal', $unsigned)
                    ->orWhereHas('originalCrTransmittal', $unsigned)
                    ->orWhereIn('lto_records.id', $readyFollowUpIds);
            });
    }

    public function completedTransitUnits(Builder $query): Builder
    {
        return $this->physicalPlateTransmittedUnits($query)
            ->where(fn (Builder $originalCr) => $originalCr
                ->where('lto_records.has_original_cr', true)
                ->orWhereNotNull('lto_records.imported_closed_at'))
            ->where(function (Builder $destinationDone) {
                $destinationDone->where(function (Builder $cncDone) {
                    $cncDone->whereHas('customerTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING)
                        ->whereNull('customer_transmittals.document_plan'))
                        ->where('lto_records.has_original_cr', true)
                        ->whereNotNull('lto_records.bank_transmittal_completed_at');
                })->orWhere(function (Builder $dealerDone) {
                    $dealerDone->whereHas('customerTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.type', '!=', CustomerTransmittal::TYPE_FINANCING)
                        ->whereNull('customer_transmittals.document_plan'))
                        ->withDealerReceiptComplete();
                })->orWhere(function (Builder $planned) {
                    $signed = fn (Builder $form) => $form
                        ->where('customer_transmittals.status', 'Transmitted')
                        ->whereNotNull('customer_transmittals.transmitted_at')
                        ->whereNotNull('customer_transmittals.path')
                        ->where('customer_transmittals.path', '!=', '');

                    $planned->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                        ->where('lto_records.has_original_cr', true)
                        ->where(function (Builder $orCr) use ($signed) {
                            $orCr->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                                ->orWhereHas('orCrTransmittal', fn (Builder $form) => $signed($form)
                                    ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                                ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signed($form)
                                    ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'));
                        })
                        ->where(function (Builder $originalCr) {
                            $originalCr->withPlannedDealerOriginalCr(signed: true)
                                ->orWhere(fn (Builder $cnc) => $cnc->withSignedCncOriginalCr()
                                    ->whereNotNull('lto_records.bank_transmittal_completed_at'));
                        })
                        ->withDealerReceiptComplete();
                });
            });
    }

    public function signedTransmittalUnits(Builder $query): Builder
    {
        return $this->transmittalReadyUnits($query)
            ->whereHas('customerTransmittal', fn (Builder $transmittals) => $transmittals
                ->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''));
    }

    /** Both OR/CR and the confirmed physical plate are covered by signed transmittals. */
    public function physicalPlateTransmittedUnits(Builder $query): Builder
    {
        return $this->signedTransmittalUnits($query)
            ->where('lto_records.has_physical_plate', true)
            ->where(function (Builder $plateTransmitted) {
                $plateTransmitted
                    ->whereRaw('COALESCE(lto_records.customer_transmittal_includes_plate, lto_records.has_physical_plate) = 1')
                    ->orWhereHas('physicalPlateTransmittal', fn (Builder $transmittals) => $transmittals
                        ->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''));
            });
    }

    /** Include imported registrations still missing a physical plate, OR, or CR. */
    public function incompleteImportedRegistrationUnits(Builder $query): Builder
    {
        return $query->whereNotNull('lto_records.imported_closed_at')
            ->where(function (Builder $incomplete) {
                $incomplete->where('lto_records.has_physical_plate', false)
                    ->orWhereNull('lto_records.has_physical_plate')
                    ->orWhereDoesntHave('importedRegistrationDocuments', fn (Builder $documents) => $documents
                        ->where('document_type', ImportedRegistrationDocument::OFFICIAL_RECEIPT))
                    ->orWhereDoesntHave('importedRegistrationDocuments', fn (Builder $documents) => $documents
                        ->where('document_type', ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION));
            });
    }

    /** Include active registrations and imported registrations missing the requested document. */
    public function unitsNeedingRegistrationDocument(Builder $query, string $documentType, ?User $user = null): Builder
    {
        if (! array_key_exists($documentType, VehicleRegistrationDocument::TYPES)) {
            throw new \InvalidArgumentException('Unsupported registration document type.');
        }

        $latestRegistration = $this->visibleRequests($user)
            ->where('request_type', self::REGISTRATION)
            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED'])
            ->whereHas('items', fn (Builder $items) => $items
                ->whereColumn('payment_request_items.lto_record_id', 'lto_records.id'))
            ->select('payment_requests.id')
            ->orderByDesc('payment_requests.id')
            ->limit(1);

        return $query->withoutPendingTransfer()->where(function (Builder $records) use ($latestRegistration, $documentType) {
            $records->where(function (Builder $open) use ($latestRegistration, $documentType) {
                $this->excludeClosedRecords($open)
                    ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $this->closedRegistrationRequests($requests))
                    ->whereHas('paymentRequestItems', fn (Builder $items) => $items
                        ->where('payment_request_items.payment_request_id', $latestRegistration)
                        ->whereHas('paymentRequest', fn (Builder $requests) => $this->ongoingRegistrationRequests($requests)
                            ->whereNull('payment_requests.closed_at'))
                        ->where(fn (Builder $missing) => $missing
                            ->whereNotNull('payment_request_items.registration_correction_requested_at')
                            ->orWhereDoesntHave('registrationDocuments', fn (Builder $documents) => $documents
                                ->where('document_type', $documentType))));
            })->orWhere(fn (Builder $imported) => $imported
                ->whereNotNull('lto_records.imported_closed_at')
                ->whereDoesntHave('importedRegistrationDocuments', fn (Builder $documents) => $documents
                    ->where('document_type', $documentType)));
        });
    }

    /** Include Funds Requested records in the Registered filter and its dashboard count. */
    public function completedRegistrationFilterUnits(Builder $query, ?User $user = null): Builder
    {
        return $query->where(function (Builder $records) {
            $this->completedRegistrationUnits($records)
                ->orWhereRaw("UPPER(TRIM(COALESCE(lto_records.status, ''))) = 'FUNDS REQUESTED'");
        })->whereNotIn('lto_records.id',
            app(DealerReceiptWorkflow::class)->completedUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    /** Include registered or in-progress units whose optional physical plate is not confirmed. */
    public function pendingPhysicalPlateUnits(Builder $query, ?User $user = null): Builder
    {
        $visibleRegistrationRequests = $this->visibleRequests($user)
            ->where('request_type', self::REGISTRATION)
            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED'])
            ->select('payment_requests.id');
        $visibleActiveShortPaymentRequests = $this->visibleRequests($user)
            ->where('request_type', self::SHORT_PAYMENT)
            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'CANCELLED', 'REJECTED'])
            ->select('payment_requests.id');

        return $query
            ->where(fn (Builder $plateQuery) => $plateQuery
                ->where('lto_records.has_physical_plate', false)
                ->orWhereNull('lto_records.has_physical_plate'))
            ->withoutPendingTransfer()
            ->where(function (Builder $notShortPayment) use ($visibleActiveShortPaymentRequests) {
                $notShortPayment
                    ->where(fn (Builder $legacy) => $legacy
                        ->whereNotIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'])
                        ->orWhereIn(DB::raw('UPPER(TRIM(lto_records.short_payment_status))'), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED']))
                    ->where(fn (Builder $shortPaymentStatus) => $shortPaymentStatus
                        ->whereNull('lto_records.short_payment_status')
                        ->orWhereNotIn(DB::raw('UPPER(TRIM(lto_records.short_payment_status))'), ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED']))
                    ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests
                        ->whereIn('payment_requests.id', $visibleActiveShortPaymentRequests));
            })
            ->where(function (Builder $onGoing) use ($visibleRegistrationRequests) {
                $onGoing->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['ON GOING', 'ONGOING'])
                    ->orWhereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.status, '')))"), ['CLOSED', 'COMPLETED', 'REGISTERED'])
                    ->orWhereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.yana_status, '')))"), ['CLOSED', 'COMPLETED', 'REGISTERED'])
                    ->orWhereNotNull('lto_records.imported_closed_at')
                    ->orWhereHas('paymentRequests', fn (Builder $requests) => $requests
                        ->whereIn('payment_requests.id', $visibleRegistrationRequests));
            });
    }

    private function assignedAreaQuery(Builder $query, User $user, string $column): Builder
    {
        $area = $user->assignedArea();
        if (! $area) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(DB::raw('UPPER(TRIM('.$query->getModel()->qualifyColumn($column).'))'), $this->areaAliases($area));
    }

    public function eligibleRecords(string $requestType, ?User $user = null): Builder
    {
        $query = $this->visibleRecords($user)
            ->withoutPendingTransfer()
            ->whereRaw("TRIM(brand) <> ''")
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $this->supportedAreaAliases())
            ->whereDoesntHave('paymentRequests', fn (Builder $query) => $this->activeRequests($query, $requestType));

        if ($requestType === self::SHORT_PAYMENT) {
            return $query
                ->where(function (Builder $query) {
                    $query->whereNull('short_payment_status')
                        ->orWhereNotIn(DB::raw('UPPER(TRIM(short_payment_status))'), ['FOR APPROVAL', 'APPROVED']);
                })
                ->where(function (Builder $documents) {
                    $documents->where(function (Builder $imported) {
                        $imported->whereNotNull('lto_records.imported_closed_at')
                            ->whereHas('importedRegistrationDocuments', fn (Builder $docs) => $docs->where('document_type', 'official_receipt'))
                            ->whereHas('importedRegistrationDocuments', fn (Builder $docs) => $docs->where('document_type', 'certificate_of_registration'));
                    })->orWhereHas('paymentRequestItems', function (Builder $itemQuery) {
                        $itemQuery->whereHas('paymentRequest', function (Builder $rfpQuery) {
                            $rfpQuery->where('request_type', self::REGISTRATION)
                                ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']);
                        })
                            ->whereNull('registration_correction_requested_at')
                            ->whereHas('registrationDocuments', fn (Builder $docQ) => $docQ->where('document_type', 'official_receipt'))
                            ->whereHas('registrationDocuments', fn (Builder $docQ) => $docQ->where('document_type', 'certificate_of_registration'))
                            ->where(function (Builder $vQuery) {
                                $vQuery->whereNotNull('registration_verified_at')
                                    ->orWhereHas('paymentRequest', fn (Builder $rfpQ) => $rfpQ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED']));
                            });
                    });
                });
        }

        return $query
            ->whereNull('lto_records.imported_closed_at')
            ->whereNotIn(DB::raw("UPPER(TRIM(lto_records.status))"), ['CLOSED', 'COMPLETED', 'REGISTERED'])
            ->where(function (Builder $query) {
                $query->whereNull('yana_status')->orWhereNotIn(DB::raw("UPPER(TRIM(yana_status))"), ['CLOSED', 'COMPLETED', 'REGISTERED']);
            })
            ->whereNotIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'])
            ->where(function (Builder $query) {
                $query->whereRaw("UPPER(TRIM(yana_status)) = 'FOR REQUEST'")
                    ->orWhere(function (Builder $query) {
                        $query->where(function (Builder $query) {
                            $query->whereNull('yana_status')->orWhereRaw("TRIM(yana_status) = ''");
                        })->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['FOR REQUEST', 'ENCODED', 'RELEASED']);
                    });
            });
    }

    /** Include selected batch companions even when only other units have charge items. */
    public function shortPaymentRecords(PaymentRequest $rfp, User $user): Builder
    {
        $selectedIds = $rfp->rate_snapshot['short_payment_record_ids'] ?? null;
        $recordIds = collect($selectedIds ?? [])->merge($rfp->items()->pluck('lto_record_id'))
            ->filter()->unique()->values()->all();

        return $this->visibleRecords($user)->where(function (Builder $query) use ($rfp, $selectedIds, $recordIds) {
            $query->whereKey($recordIds);
            // Older requests saved their full selection only on each vehicle's series code.
            if ($selectedIds === null && filled($rfp->request_series_code)) {
                $query->orWhere('lto_records.request_series_code', $rfp->request_series_code);
            }
        });
    }

    /** Add the same request availability to every LTO and RFP table. */
    public function annotate(Collection $records, string $requestType = self::REGISTRATION, ?User $user = null): Collection
    {
        if ($records->isEmpty()) {
            return $records;
        }

        $recordIds = $records->pluck('id')->all();
        $eligibleIds = $this->eligibleRecords($requestType, $user)->whereKey($recordIds)->pluck('id')->flip();
        $withoutPendingTransferIds = LtoRecord::query()->withoutPendingTransfer()->whereKey($recordIds)->pluck('id')->flip();
        $finishedIds = $this->visibleRecords($user)->whereKey($recordIds)
            ->whereHas('paymentRequests', fn (Builder $query) => $query
                ->where('request_type', self::REGISTRATION)
                ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED']))
            ->pluck('id')->flip();
        $activeIds = $this->visibleRecords($user)->whereKey($recordIds)
            ->whereHas('paymentRequests', fn (Builder $query) => $this->activeRequests($query, $requestType))
            ->pluck('id')->flip();
        $shortPaymentIds = $requestType === self::SHORT_PAYMENT ? $activeIds : $this->visibleRecords($user)->whereKey($recordIds)
            ->whereHas('paymentRequests', fn (Builder $query) => $this->activeRequests($query, self::SHORT_PAYMENT))
            ->pluck('id')->flip();
        $transmittalIds = $user && ($user->isLTOStaff() || $user->isLTOSupervisor())
            ? app(CustomerTransmittalWorkflow::class)->eligibleUnits(LtoRecord::query(), $user)
                ->whereKey($recordIds)->pluck('id')->flip()
            : collect();

        foreach ($records as $record) {
            $isSelectable = $transmittalIds->has($record->id);
            if ($isSelectable && $record->customer_transmittal_id !== null && $record->usesDocumentScopedTransmittal()) {
                $isSelectable = $record->readyDocumentFollowUpPlans() !== [];
            }
            $record->transmittal_selectable = $isSelectable;
            $record->rfp_transfer_pending = ! $withoutPendingTransferIds->has($record->id);
            $closed = in_array(strtoupper(trim((string) $record->status)), ['CLOSED', 'COMPLETED', 'REGISTERED'], true)
                || in_array(strtoupper(trim((string) $record->yana_status)), ['CLOSED', 'COMPLETED', 'REGISTERED'], true)
                || $record->wasImportedClosed();
            $missingBrand = trim((string) $record->brand) === '';
            $unsupportedArea = ! isset(RfpRates::all()[RfpRates::canonicalArea((string) $record->region)]);
            $onGoing = ($closed || $activeIds->has($record->id) || $finishedIds->has($record->id))
                && ! $record->registrationRequirementsComplete();
            $partiallyRegistered = $onGoing && $record->registrationDocumentsComplete();

            $hasActiveShortPayment = $shortPaymentIds->has($record->id)
                || (
                    in_array(strtoupper(trim((string) $record->status)), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)
                    && ! in_array(strtoupper(trim((string) $record->short_payment_status)), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'], true)
                )
                || in_array(strtoupper(trim((string) $record->short_payment_status)), ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED'], true);

            if ($requestType === self::SHORT_PAYMENT) {
                $record->rfp_selectable = $eligibleIds->has($record->id);
                $record->rfp_status = match (true) {
                    $partiallyRegistered => 'Partially Registered',
                    $onGoing => 'On Going',
                    $hasActiveShortPayment => self::FOR_SHORT_PAYMENT,
                    $record->rfp_selectable => $closed ? 'Registered (OR/CR Confirmed)' : 'OR/CR Confirmed',
                    $closed => 'Registered',
                    $missingBrand => 'Missing brand',
                    $unsupportedArea => 'Unsupported area',
                    default => 'Awaiting OR/CR',
                };
                if (! $record->rfp_selectable) {
                    $record->rfp_unavailable_reason = match (true) {
                        $hasActiveShortPayment => 'Vehicle already has an active short payment request in progress.',
                        $missingBrand => 'Missing brand.',
                        $unsupportedArea => 'Unsupported area.',
                        default => 'OR & CR attachments must be confirmed before requesting a short payment.',
                    };
                }
            } else {
                $record->rfp_selectable = ! $closed && $eligibleIds->has($record->id);
                $record->rfp_status = match (true) {
                    $hasActiveShortPayment => self::FOR_SHORT_PAYMENT,
                    $partiallyRegistered => 'Partially Registered',
                    $onGoing => 'On Going',
                    $finishedIds->has($record->id) || $record->registrationRequirementsComplete() => 'REGISTERED',
                    $closed => 'Registered',
                    $missingBrand => 'Missing brand',
                    $unsupportedArea => 'Unsupported area',
                    $record->rfp_selectable => 'FOR REQUEST',
                    $activeIds->has($record->id) => 'Funds Requested',
                    default => $record->status ?: 'Unavailable',
                };
            }
            $record->rfp_area = RfpRates::canonicalArea((string) $record->region);
        }

        // Batch-resolve dealer completion and transfer eligibility so row views avoid per-row EXISTS queries.
        $dealerCandidateIds = $records
            ->filter(fn (LtoRecord $record): bool => in_array(strtoupper((string) $record->rfp_status), ['CLOSED', 'COMPLETED', 'REGISTERED'], true)
                && $record->dealerReceiptComplete())
            ->pluck('id')->all();
        $dealerCompletedIds = $dealerCandidateIds !== []
            ? app(DealerReceiptWorkflow::class)->completedUnits(LtoRecord::query(), $user)->whereKey($dealerCandidateIds)->pluck('id')->flip()
            : collect();

        $unprocessedCandidateIds = $requestType === self::SHORT_PAYMENT
            ? []
            : $records
                ->filter(fn (LtoRecord $record): bool => strtoupper(trim((string) $record->rfp_status)) === 'FOR REQUEST' && ! $record->rfp_transfer_pending)
                ->pluck('id')->all();
        $unprocessedIds = $unprocessedCandidateIds !== []
            ? LtoRecord::query()->unprocessedForTransfer()->whereKey($unprocessedCandidateIds)->pluck('id')->flip()
            : collect();
        $unprocessedLookup = array_flip($unprocessedCandidateIds);

        foreach ($records as $record) {
            $record->rfp_dealer_completed = $dealerCompletedIds->has($record->id);
            if ($record->rfp_transfer_pending) {
                $record->rfp_unprocessed_for_transfer = false;
            } elseif (isset($unprocessedLookup[$record->id])) {
                $record->rfp_unprocessed_for_transfer = $unprocessedIds->has($record->id);
            }
        }

        return $records;
    }

    /** Resolve the badge shown on vehicle rows and vehicle details. */
    public function vehicleDisplayStatus(LtoRecord $record, ?User $user = null): string
    {
        if ($record->rfp_status === null) {
            // An annotation is display data and must not dirty a record used by a caller.
            $record = clone $record;
            $record->loadMissing(['paymentRequests' => fn ($query) => $query
                ->whereIn('payment_requests.id', $this->visibleRequests($user)->select('payment_requests.id'))
                ->with('items.registrationDocuments')]);
            $this->annotate(collect([$record]), user: $user);
        }

        if ($record->customer_transmittal_id !== null && ! $record->relationLoaded('customerTransmittal')) {
            $record->load('customerTransmittal');
        }
        if ($record->physical_plate_transmittal_id !== null && ! $record->relationLoaded('physicalPlateTransmittal')) {
            $record->load('physicalPlateTransmittal');
        }
        if ($record->or_cr_transmittal_id !== null && ! $record->relationLoaded('orCrTransmittal')) {
            $record->load('orCrTransmittal');
        }
        if ($record->original_cr_transmittal_id !== null && ! $record->relationLoaded('originalCrTransmittal')) {
            $record->load('originalCrTransmittal');
        }

        $settled = ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'];
        $hasActiveShortPayment = (
            in_array(strtoupper(trim((string) $record->status)), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)
            && ! in_array(strtoupper(trim((string) $record->short_payment_status)), $settled, true)
        )
            || ((float) $record->short_payment_amount > 0
                && ! in_array(strtoupper(trim((string) $record->short_payment_status)), $settled, true))
            || in_array(strtoupper(trim((string) $record->short_payment_status)), ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED'], true)
            || $record->paymentRequests->contains(fn ($request) => $request->request_type === self::SHORT_PAYMENT
                && ! in_array(strtoupper(trim((string) $request->status)), [...$settled, 'CANCELLED', 'REJECTED'], true));

        $transferRejected = $record->latestTransferRequest?->isRejected()
            || strtoupper(trim((string) $record->transfer_status)) === 'REJECTED';

        if ($user?->isCNC()) {
            return match (true) {
                $transferRejected => 'Transfer Rejected',
                (bool) $record->rfp_transfer_pending => 'For Transfer',
                $hasActiveShortPayment => self::FOR_SHORT_PAYMENT,
                $record->hasBankTransmittalCompleted() || $record->hasCompletedTransmittal() => 'Transmitted',
                $record->hasOriginalCrTransmittedToCnc() => self::PENDING_TRANSMITTAL_CNC,
                (bool) $record->has_original_cr => self::PENDING_TRANSMITTAL_LTO,
                ($handoffStatus = $record->customerTransmittalStatus($user)) !== null => $handoffStatus,
                default => (string) $record->rfp_status,
            };
        }

        return match (true) {
            $transferRejected => 'Transfer Rejected',
            (bool) $record->rfp_transfer_pending => 'For Transfer',
            $hasActiveShortPayment => self::FOR_SHORT_PAYMENT,
            ($handoffStatus = $record->customerTransmittalStatus($user)) !== null => $handoffStatus,
            default => (string) $record->rfp_status,
        };
    }

    /** Batch-resolve closed dealer completion checks before rendering collections of payment requests. */
    public function preloadRequestDisplayStatuses(iterable $requests, ?User $user = null): void
    {
        $candidates = [];
        foreach ($requests as $rfp) {
            if (! $rfp instanceof PaymentRequest || ! $rfp->exists || $rfp->rfp_is_completed !== null) {
                continue;
            }
            if (($rfp->request_type === self::REGISTRATION && $rfp->isFinished())
                || in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $candidates[$rfp->id] = $rfp;
            }
        }

        if ($candidates === []) {
            return;
        }

        $doneIds = app(DealerReceiptWorkflow::class)->doneRequests(PaymentRequest::query(), $user)
            ->whereKey(array_keys($candidates))->pluck('id')->flip();
        foreach ($candidates as $id => $rfp) {
            $rfp->rfp_is_completed = $doneIds->has($id);
        }
    }

    public function requestDisplayStatus(PaymentRequest $request, ?User $user = null): string
    {
        if ($user?->isCNC() && $request->request_type === self::REGISTRATION) {
            if (in_array($request->status, ['Cancelled', 'Rejected'], true)) {
                return $request->status;
            }
            $request->loadMissing([
                'items.record.customerTransmittal',
                'items.record.orCrTransmittal',
                'items.record.physicalPlateTransmittal',
                'items.record.originalCrTransmittal',
                'items.record.dealerReceiptDocuments',
                'items.registrationDocuments',
            ]);
            $records = $request->items->pluck('record')->filter()->values();
            if ($records->isNotEmpty() && $records->every(fn (LtoRecord $record) => $record->hasBankTransmittalCompleted() || $record->hasCompletedTransmittal())) {
                return 'Transmitted';
            }
            if ($records->contains(fn (LtoRecord $record) => $record->hasOriginalCrTransmittedToCnc() && ! $record->hasBankTransmittalCompleted())) {
                return self::PENDING_TRANSMITTAL_CNC;
            }
            if ($records->contains(fn (LtoRecord $record) => (bool) $record->has_original_cr) || $request->registrationDocumentsComplete()) {
                return self::PENDING_TRANSMITTAL_LTO;
            }

            return 'On Going';
        }

        $viewerBucket = match (true) {
            $user?->isLtoUser() => 'lto',
            $user?->isDealerPortalViewer() => 'dealer',
            default => 'default',
        };
        if ($request->exists && $request->computed_display_status !== null && $request->computed_display_status_viewer === $viewerBucket) {
            return $request->computed_display_status;
        }

        $status = $request->displayStatus();
        if ($request->request_type !== self::REGISTRATION || ! in_array($status, ['REGISTERED', 'Partially Registered', 'COMPLETED'], true)) {
            return $this->cacheRequestDisplayStatus($request, $viewerBucket, $status);
        }
        $recordIds = $request->items->pluck('lto_record_id')->filter()->unique();
        if ($recordIds->isEmpty()) {
            return $this->cacheRequestDisplayStatus($request, $viewerBucket, $status);
        }

        $records = $request->items->pluck('record');
        if ($records->contains(null) || $records->isEmpty()) {
            $records = LtoRecord::query()
                ->whereIn('id', $recordIds)
                ->with(['customerTransmittal', 'physicalPlateTransmittal', 'dealerReceiptDocuments'])
                ->get();
        } else {
            $request->loadMissing(['items.record.customerTransmittal', 'items.record.physicalPlateTransmittal', 'items.record.dealerReceiptDocuments']);
            $records = $request->items->pluck('record');
        }

        if ($records->count() !== $recordIds->count()) {
            return $this->cacheRequestDisplayStatus($request, $viewerBucket, $status);
        }
        $handoffStatuses = $records->map(fn (LtoRecord $record) => $record->customerTransmittalStatus($user));
        if ($handoffStatuses->every(fn (?string $itemStatus) => $itemStatus === null)) {
            $fallback = $status === 'COMPLETED' ? 'REGISTERED' : $status;

            return $this->cacheRequestDisplayStatus($request, $viewerBucket, $fallback);
        }

        if ($handoffStatuses->every(fn (?string $itemStatus) => $itemStatus === 'Transmitted')) {
            return $this->cacheRequestDisplayStatus($request, $viewerBucket, 'Transmitted');
        }

        $resolved = match (true) {
            $handoffStatuses->contains(fn (?string $itemStatus) => $itemStatus === null || $itemStatus === self::PENDING_TRANSMITTAL_LTO) => self::PENDING_TRANSMITTAL_LTO,
            $handoffStatuses->contains(self::PENDING_TRANSMITTAL_DEALER) => self::PENDING_TRANSMITTAL_DEALER,
            $handoffStatuses->contains(self::PENDING_TRANSMITTAL_CNC) => self::PENDING_TRANSMITTAL_CNC,
            default => self::PENDING_TRANSMITTAL_LTO,
        };

        return $this->cacheRequestDisplayStatus($request, $viewerBucket, $resolved);
    }

    private function cacheRequestDisplayStatus(PaymentRequest $request, string $viewerBucket, string $status): string
    {
        if ($request->exists) {
            $request->computed_display_status = $status;
            $request->computed_display_status_viewer = $viewerBucket;
        }

        return $status;
    }

    public function areaAliases(string $area): array
    {
        $area = RfpRates::canonicalArea($area);

        return match ($area) {
            'ISABELA' => ['ISABELA', 'SABELA', 'ISA', 'SAB'],
            'CAMARINES SUR' => ['CAMARINES SUR', 'CAM SUR', 'CAMSUR', 'CAM'],
            default => isset(RfpRates::all()[$area]) ? array_unique([$area, RfpRates::areaCode($area)]) : [$area],
        };
    }

    private function cncAreaAliases(User $user): array
    {
        return array_merge(...array_map($this->areaAliases(...), $user->cncAreas()));
    }

    private function activeRequests(Builder $query, string $requestType): Builder
    {
        $statuses = $requestType === self::SHORT_PAYMENT
            ? array_diff(PaymentRequest::STATUSES, ['Cancelled', 'Rejected', 'Paid', 'Accomplished', 'Closed', 'Completed', 'Registered', 'Finished'])
            : array_diff(PaymentRequest::STATUSES, ['Cancelled', 'Rejected']);

        return $query->where('request_type', $requestType)
            ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), array_map('strtoupper', $statuses));
    }

    private function supportedAreaAliases(): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn ($area) => $this->areaAliases($area), array_keys(RfpRates::all()),
        ))));
    }
}
