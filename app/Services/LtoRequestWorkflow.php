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

    public const PENDING_TRANSMITTAL_CUSTOMER = 'Pending Transmittal (Customer)';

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
            'PENDING TRANSMITTAL (CUSTOMER)',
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
            RfpRates::canonicalArea((string) $record->region),
        ];
    }

    public function ensureSameRequestGroup(Collection $records): void
    {
        if ($records->map(fn ($record) => $this->requestGroupKey($record))->unique()->count() > 1) {
            throw ValidationException::withMessages(['record_ids' => 'Select vehicles from the same brand and area for one request.']);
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
            $aliases = $this->cncAreaAliases($user);

            return $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                ->where(fn (Builder $cnc) => $cnc
                    ->whereHas('originalCrTransmittal', fn (Builder $form) => $form
                        ->whereIn('customer_transmittals.document_plan->origin_area', $aliases))
                    ->orWhere(fn (Builder $local) => $local->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
                        ->whereDoesntHave('originalCrTransmittal', fn (Builder $form) => $form
                            ->whereNotNull('customer_transmittals.document_plan->origin_area'))));
        }

        if ($user->isCentralAdmin() || $user->isLTOAdmin() || $user->isITAdmin()) {
            $allowedAreas = $user->accessibleAreas();
            if ($allowedAreas === []) {
                return $query->whereRaw('1 = 0');
            }
            if (count($allowedAreas) < count(User::REGIONS)) {
                $aliases = $this->areasAliases($allowedAreas);
                if ($user->isLTOAdmin() || $user->isITAdmin()) {
                    return $query->where(function (Builder $q) use ($aliases) {
                        $q->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
                            ->orWhere(function (Builder $sub) use ($aliases) {
                                $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                    ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                            })->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn(DB::raw('UPPER(TRIM(to_area))'), $aliases))
                            ->orWhere(fn (Builder $returned) => $returned->withReturnedTransferForAreas($aliases));
                    });
                }

                return $query->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases);
            }

            return $query;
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

            $areaAliases = $this->areaAliases($user->assignedArea());
            $branchNames = VehicleBranches::namesFor($branch['branch']);

            // SQLite uppercases ASCII only; normalize ñ explicitly for Las Piñas.
            // Compare entire names, never substrings, so branches remain isolated.
            return $query->where(function (Builder $dealerScope) use ($areaAliases, $branchNames, $user) {
                $dealerScope->where(function (Builder $local) use ($areaAliases, $branchNames) {
                    $local->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $areaAliases)
                        ->whereIn(DB::raw("UPPER(REPLACE(TRIM(lto_records.branch), 'ñ', 'Ñ'))"), $branchNames);
                });

                if ($user->isDealers()) {
                    $branchJsonExpr = $dealerScope->getGrammar()->wrap('area_transfer_requests.undo_snapshot->before->branch');
                    $dealerScope->orWhereHas('latestAcceptedTransferRequest', fn (Builder $transfer) => $transfer
                        ->whereNull('area_transfer_requests.return_accepted_at')
                        ->whereIn(DB::raw('UPPER(TRIM(area_transfer_requests.from_area))'), $areaAliases)
                        ->whereIn(DB::raw("UPPER(REPLACE(TRIM(COALESCE({$branchJsonExpr}, '')), 'ñ', 'Ñ'))"), $branchNames));
                }
            });
        } elseif ($user->isBrandScopedViewer() || $user->isDealerGM()) {
            $brand = mb_strtoupper(VehicleBrands::normalize($user->brand));
            if ($brand === '') {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereRaw('UPPER(TRIM(lto_records.brand)) = ?', [$brand]);
        } elseif ($user->isLTOSupervisor()) {
            $areas = $user->accessibleAreas();
            if ($areas === []) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areasAliases($areas);
            $query->where(function (Builder $q) use ($aliases) {
                $q->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
                    ->orWhere(function (Builder $sub) use ($aliases) {
                        $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                            ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                    })->orWhereHas('activeTransferRequest', fn (Builder $transfer) => $transfer->whereIn(DB::raw('UPPER(TRIM(to_area))'), $aliases))
                    ->orWhere(fn (Builder $returned) => $returned->withReturnedTransferForAreas($aliases));
            });
        } elseif ($user->isLTOStaff()) {
            $areas = $user->accessibleAreas();
            if ($areas === []) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areasAliases($areas);
            $query->where(function (Builder $staffScope) use ($aliases, $user) {
                $staffScope->where(function (Builder $local) use ($aliases, $user) {
                    $local->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases);
                    $this->scopeRecordToProcessor($local, $user);
                })->orWhere(fn (Builder $returned) => $returned
                    ->withReturnedTransferForAreas($aliases, $user->id));
            });
        }

        return $query;
    }

    /**
     * Include origin-area vehicles whose latest vehicle transfer was rejected,
     * while keeping the normal processor visibility rules for every other row.
     */
    public function visibleRecordsForRegistration(?User $user = null): Builder
    {
        $visible = $this->visibleRecords($user);
        if (! $user?->can('create-payment-requests')) {
            return $visible;
        }

        $retryRecords = $this->rejectedRegistrationRetryRecords($user);

        return LtoRecord::query()->where(function (Builder $scope) use ($visible, $retryRecords) {
            $scope->whereIn('lto_records.id', (clone $visible)->select('lto_records.id'))
                ->orWhereIn('lto_records.id', (clone $retryRecords)->select('lto_records.id'));
        });
    }

    /** Current origin-area vehicle transfer rejections that may return to Registration. */
    public function rejectedRegistrationRetryRecords(User $user): Builder
    {
        $areas = $user->can('create-payment-requests') ? $user->accessibleAreas() : [];
        return $this->rejectedOriginTransferRecords($areas);
    }

    /** Include origin-area vehicles whose rejected transfer may be retried by this user. */
    public function visibleRecordsForTransferRetry(?User $user = null): Builder
    {
        $visible = $this->visibleRecords($user);
        if (! $user?->can('request-area-transfers')) {
            return $visible;
        }

        $retryRecords = $this->rejectedTransferRetryRecords($user);

        return LtoRecord::query()->where(function (Builder $scope) use ($visible, $retryRecords) {
            $scope->whereIn('lto_records.id', (clone $visible)->select('lto_records.id'))
                ->orWhereIn('lto_records.id', (clone $retryRecords)->select('lto_records.id'));
        });
    }

    /** Current origin-area vehicle transfer rejections that may be sent to another area. */
    public function rejectedTransferRetryRecords(User $user): Builder
    {
        $areas = $user->can('request-area-transfers') ? $user->accessibleAreas() : [];

        return $this->rejectedOriginTransferRecords($areas);
    }

    /** @param list<string> $areas */
    private function rejectedOriginTransferRecords(array $areas): Builder
    {
        $query = LtoRecord::query()
            ->where('lto_records.transfer_status', AreaTransferRequest::STATUS_REJECTED)
            ->unprocessedForTransfer(allowRejected: true);
        if ($areas === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $origin) use ($areas) {
            foreach ($areas as $area) {
                $aliases = $this->areaAliases($area);
                $origin->orWhere(function (Builder $sameOrigin) use ($aliases) {
                    $sameOrigin->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $aliases)
                        ->whereHas('latestTransferRequest', fn (Builder $transfer) => $transfer
                            ->where('status', AreaTransferRequest::STATUS_REJECTED)
                            ->whereNull('payment_request_id')
                            ->whereIn(DB::raw('UPPER(TRIM(area_transfer_requests.from_area))'), $aliases));
                });
            }
        });
    }

    public function scopeRecordToProcessor(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $staffQuery) use ($user) {
            $staffQuery->where(function (Builder $transferred) use ($user) {
                $transferred->whereHas('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                    ->whereNull('area_transfer_requests.return_accepted_at')
                    ->where('assigned_to', $user->id));
            })->orWhere(function (Builder $untransferred) use ($user) {
                $untransferred->whereDoesntHave('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                    ->whereNull('area_transfer_requests.return_accepted_at'))
                    ->where(function (Builder $own) use ($user) {
                        $own->where('lto_records.created_by', $user->id)
                            ->orWhereHas('paymentRequests', fn (Builder $pr) => $pr->where('requested_by', $user->id))
                            ->orWhere('lto_records.imported_closed_by', $user->id)
                            ->orWhereHas('paymentRequestItems', fn (Builder $pri) => $pri->where('registration_verified_by', $user->id))
                            ->orWhereHas('paymentRequests', fn (Builder $pr) => $pr->where('closed_by', $user->id)->orWhere('finished_by', $user->id))
                            ->orWhereHas('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                                ->whereNotNull('area_transfer_requests.return_accepted_at')
                                ->where(fn (Builder $originActor) => $originActor
                                    ->where('area_transfer_requests.requested_by', $user->id)
                                    ->orWhere('area_transfer_requests.return_accepted_by', $user->id)));
                    });
            });
        });
    }

    public function scopeRecordUnassignedProcessor(Builder $query): Builder
    {
        return $query->whereDoesntHave('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
            ->whereNull('area_transfer_requests.return_accepted_at'))
            ->whereNull('lto_records.created_by')
            ->whereNull('lto_records.imported_closed_by')
            ->whereDoesntHave('paymentRequests', fn (Builder $pr) => $pr->whereNotNull('requested_by'));
    }

    public function scopeRequestToProcessor(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $staffQuery) use ($user) {
            $staffQuery->where(function (Builder $transferred) use ($user) {
                $transferred->whereHas('items.record.latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                    ->whereNull('area_transfer_requests.return_accepted_at')
                    ->where('assigned_to', $user->id));
            })->orWhere(function (Builder $untransferred) use ($user) {
                $untransferred->whereDoesntHave('items.record.latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                    ->whereNull('area_transfer_requests.return_accepted_at'))
                    ->where(function (Builder $own) use ($user) {
                        $own->where('payment_requests.requested_by', $user->id)
                            ->orWhere('payment_requests.closed_by', $user->id)
                            ->orWhere('payment_requests.finished_by', $user->id)
                            ->orWhereHas('items', fn (Builder $pri) => $pri->where('registration_verified_by', $user->id))
                            ->orWhereHas('items.record', fn (Builder $rec) => $rec->where('created_by', $user->id)->orWhere('imported_closed_by', $user->id))
                            ->orWhereHas('items.record.latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                                ->whereNotNull('area_transfer_requests.return_accepted_at')
                                ->where('area_transfer_requests.assigned_to', $user->id));
                    });
            });
        });
    }

    public function scopeRequestUnassignedProcessor(Builder $query): Builder
    {
        return $query->whereDoesntHave('items.record.latestAcceptedTransferRequest', fn (Builder $tr) => $tr
            ->whereNull('area_transfer_requests.return_accepted_at'))
            ->whereNull('payment_requests.requested_by')
            ->whereDoesntHave('items.record', fn (Builder $rec) => $rec->whereNotNull('created_by')->orWhereNotNull('imported_closed_by'));
    }

    /** Region-wide incoming requests are shared with Staff and Supervisors. */
    public function incomingTransfers(User $user): Builder
    {
        $query = AreaTransferRequest::query()->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL);
        if (! $user->isITAdmin() && ! $user->isLTOAdmin()) {
            $areas = $user->accessibleAreas();
            $query->whereIn('to_area', $areas !== [] ? $this->areasAliases($areas) : []);
        } elseif (! $user->hasAllAreaAccess()) {
            $areas = $user->accessibleAreas();
            $query->whereIn('to_area', $areas !== [] ? $this->areasAliases($areas) : []);
        }

        return $query;
    }

    /** Signed transfer returns waiting for the origin area to Accept and Transmit in Area Transfers. */
    public function incomingReturnTransfers(User $user): Builder
    {
        $signedReturnForm = fn (Builder $form) => $form
            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
            ->where('customer_transmittals.status', CustomerTransmittal::STATUS_TRANSMITTED)
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');

        $query = AreaTransferRequest::query()
            ->where('area_transfer_requests.status', AreaTransferRequest::STATUS_ACCEPTED)
            ->whereNull('area_transfer_requests.return_accepted_at')
            ->where(fn (Builder $hasSigned) => $hasSigned
                ->whereHas('returnTransmittals', $signedReturnForm)
                ->orWhereHas('returnTransmittal', $signedReturnForm));

        if ((! $user->isITAdmin() && ! $user->isLTOAdmin()) || ! $user->hasAllAreaAccess()) {
            $areas = $user->accessibleAreas();
            $aliases = $areas !== [] ? $this->areasAliases($areas) : [];
            if ($aliases === []) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereIn(DB::raw('UPPER(TRIM(area_transfer_requests.from_area))'), $aliases);
        }

        return $query;
    }

    public function visibleTransfers(User $user, string $tab = 'all'): Builder
    {
        if ($tab === 'incoming') {
            return $this->incomingTransfers($user);
        }

        $query = AreaTransferRequest::query();
        if (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
            return $query;
        }

        $areas = $user->accessibleAreas();
        $aliases = $areas !== [] ? $this->areasAliases($areas) : [];
        if ($aliases === []) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isITAdmin() || $user->isLTOAdmin()) {
            return $query->where(fn (Builder $q) => $q->whereIn('from_area', $aliases)->orWhereIn('to_area', $aliases));
        }

        return $query->where(function (Builder $query) use ($aliases, $tab, $user) {
            $query->where(function (Builder $origin) use ($aliases, $user) {
                $origin->whereIn('from_area', $aliases);
                if ($user->isLTOStaff()) {
                    $origin->where(function (Builder $staff) use ($user) {
                        $signedReturnForm = fn (Builder $form) => $form
                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                            ->where('customer_transmittals.status', CustomerTransmittal::STATUS_TRANSMITTED)
                            ->whereNotNull('customer_transmittals.transmitted_at')
                            ->whereNotNull('customer_transmittals.path')
                            ->where('customer_transmittals.path', '!=', '');

                        $staff->where('requested_by', $user->id)
                            ->orWhereHas('vehicle', fn (Builder $vehicle) => $vehicle->where('created_by', $user->id))
                            ->orWhere('status', AreaTransferRequest::STATUS_REJECTED)
                            ->orWhere('return_accepted_by', $user->id)
                            ->orWhereHas('returnTransmittals', $signedReturnForm)
                            ->orWhereHas('returnTransmittal', $signedReturnForm);
                    });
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
        if ((! $user->isITAdmin() && ! $user->isLTOAdmin()) || ! $user->hasAllAreaAccess()) {
            $areas = $user->accessibleAreas();
            $aliases = $areas !== [] ? $this->areasAliases($areas) : [];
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
        if ((! ($user->isITAdmin() || $user->isLTOAdmin()) || ! $user->hasAllAreaAccess())
            && ! $user->canAccessArea($transfer->from_area)
            && ! $user->canAccessArea($transfer->to_area)) {
            return null;
        }

        return \App\Support\UnifiedShowUrl::forTransfer(
            $transfer,
            $record,
            $user,
            hash: $transfer->status === AreaTransferRequest::STATUS_REJECTED ? '#transfer-reason' : '#section-transfer'
        );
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
        if (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
            return $query;
        }

        $areas = $user->accessibleAreas();
        $aliases = $areas !== [] ? $this->areasAliases($areas) : [];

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
            $areas = $user->accessibleAreas();
            if ($areas === []) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areasAliases($areas);
            $query->where(function (Builder $q) use ($aliases) {
                $q->where(function (Builder $regional) use ($aliases) {
                    $regional->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases)
                        ->whereNotExists(function ($sub) use ($aliases) {
                            $sub->select(DB::raw(1))
                                ->from('payment_request_items as pri_vis')
                                ->join('lto_records as rec_vis', 'rec_vis.id', '=', 'pri_vis.lto_record_id')
                                ->whereColumn('pri_vis.payment_request_id', 'payment_requests.id')
                                ->where(fn ($outside) => $outside
                                    ->whereNull('rec_vis.region')
                                    ->orWhereNotIn(DB::raw('UPPER(TRIM(rec_vis.region))'), $aliases))
                                ->where(fn ($notPendingFlag) => $notPendingFlag
                                    ->whereNull('rec_vis.transfer_status')
                                    ->orWhere('rec_vis.transfer_status', '!=', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                    ->orWhereNull('rec_vis.transfer_to_area')
                                    ->orWhereNotIn(DB::raw('UPPER(TRIM(rec_vis.transfer_to_area))'), $aliases))
                                ->whereNotExists(function ($ret) use ($aliases) {
                                    $ret->select(DB::raw(1))
                                        ->from('area_transfer_requests as vis_atr')
                                        ->whereColumn('vis_atr.lto_record_id', 'rec_vis.id')
                                        ->whereIn(DB::raw('UPPER(TRIM(vis_atr.to_area))'), $aliases)
                                        ->where(fn ($allowed) => $allowed
                                            ->where('vis_atr.status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                            ->orWhere(fn ($returned) => $returned
                                                ->where('vis_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                                                ->whereNotNull('vis_atr.return_accepted_at')));
                                });
                        });
                })->orWhere(function (Builder $sub) use ($aliases) {
                    $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                        ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                });
            });
        } elseif ($user->isLTOStaff()) {
            $areas = $user->accessibleAreas();
            if ($areas === []) {
                return $query->whereRaw('1 = 0');
            }
            $aliases = $this->areasAliases($areas);
            $query->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases)
                ->whereNotExists(function ($sub) use ($aliases) {
                    $sub->select(DB::raw(1))
                        ->from('payment_request_items as pri_vis')
                        ->join('lto_records as rec_vis', 'rec_vis.id', '=', 'pri_vis.lto_record_id')
                        ->whereColumn('pri_vis.payment_request_id', 'payment_requests.id')
                        ->where(fn ($outside) => $outside
                            ->whereNull('rec_vis.region')
                            ->orWhereNotIn(DB::raw('UPPER(TRIM(rec_vis.region))'), $aliases))
                        ->whereNotExists(function ($ret) use ($aliases) {
                            $ret->select(DB::raw(1))
                                ->from('area_transfer_requests as ret_atr')
                                ->whereColumn('ret_atr.lto_record_id', 'rec_vis.id')
                                ->where('ret_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                                ->whereNotNull('ret_atr.return_accepted_at')
                                ->whereIn(DB::raw('UPPER(TRIM(ret_atr.to_area))'), $aliases);
                        });
                });
            $this->scopeRequestToProcessor($query, $user);

            // A request is visible to a processor only when every linked
            // vehicle is in that processor's own work scope. Without this
            // guard, a grouped request containing one colleague's vehicle was
            // exposed because the processor matched one of its other items.
            $visibleRecordIds = $this->visibleRecords($user)->select('lto_records.id');
            $query->whereDoesntHave('items', function (Builder $items) use ($visibleRecordIds) {
                $items->whereNotNull('lto_record_id')
                    ->whereNotIn('lto_record_id', clone $visibleRecordIds);
            });
        } elseif ($user->isCentralAdmin() || $user->isLTOAdmin() || $user->isITAdmin()) {
            $allowedAreas = $user->accessibleAreas();
            if ($allowedAreas === []) {
                return $query->whereRaw('1 = 0');
            }
            if (count($allowedAreas) < count(User::REGIONS)) {
                $aliases = $this->areasAliases($allowedAreas);
                if ($user->isLTOAdmin() || $user->isITAdmin()) {
                    return $query->where(function (Builder $q) use ($aliases) {
                        $q->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases)
                            ->orWhere(function (Builder $sub) use ($aliases) {
                                $sub->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                                    ->whereIn(DB::raw('UPPER(TRIM(transfer_to_area))'), $aliases);
                            });
                    });
                }

                return $query->whereIn(DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases);
            }

            return $query;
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

    /** Exclude vehicles attached to any PaymentRequest outside this user's scope, except completed destination RFPs of returned transfers. */
    public function withoutInaccessiblePaymentRequests(Builder $query, User $user, ?array $visibleRequestIds = null): Builder
    {
        $visibleRequestIds ??= $this->visibleRequests($user)->select('payment_requests.id');

        return $query->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests
            ->whereNotIn('payment_requests.id', $visibleRequestIds)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('area_transfer_requests')
                    ->whereColumn('area_transfer_requests.lto_record_id', 'lto_records.id')
                    ->where('area_transfer_requests.status', AreaTransferRequest::STATUS_ACCEPTED)
                    ->whereNotNull('area_transfer_requests.return_accepted_at')
                    ->whereRaw('UPPER(TRIM(area_transfer_requests.to_area)) = UPPER(TRIM(payment_requests.from_region))');
            }));
    }

    public function hasInaccessiblePaymentRequests(LtoRecord $record, User $user): bool
    {
        $visibleRequestIds = $this->visibleRequests($user)->select('payment_requests.id');
        $nonVisible = $record->paymentRequests()
            ->whereNotIn('payment_requests.id', $visibleRequestIds)
            ->get(['payment_requests.id', 'payment_requests.from_region']);

        if ($nonVisible->isEmpty()) {
            return false;
        }

        $returnedAreas = $record->transferRequests()
            ->where('area_transfer_requests.status', AreaTransferRequest::STATUS_ACCEPTED)
            ->whereNotNull('area_transfer_requests.return_accepted_at')
            ->pluck('to_area')
            ->map(fn ($area) => RfpRates::canonicalArea((string) $area))
            ->filter()
            ->unique()
            ->all();

        if ($returnedAreas === []) {
            return true;
        }

        return $nonVisible->contains(fn (PaymentRequest $pr) => ! in_array(RfpRates::canonicalArea((string) $pr->from_region), $returnedAreas, true));
    }

    public function isReturnedTransferRegistrationRequest(PaymentRequest $rfp, LtoRecord $record): bool
    {
        $rfpArea = RfpRates::canonicalArea((string) $rfp->from_region);
        if ($rfpArea === '') {
            return false;
        }

        return $record->transferRequests()
            ->where('area_transfer_requests.status', AreaTransferRequest::STATUS_ACCEPTED)
            ->whereNotNull('area_transfer_requests.return_accepted_at')
            ->get(['to_area'])
            ->contains(fn (AreaTransferRequest $transfer) => RfpRates::canonicalArea((string) $transfer->to_area) === $rfpArea);
    }

    /** True when an origin-area LTO user may view/print/export a destination RFP linked to a returned transfer. */
    public function canViewReturnedTransferRfp(PaymentRequest $rfp, User $user): bool
    {
        if (! $user->canViewRfpFees() || in_array($rfp->status, ['Cancelled', 'Rejected'], true)) {
            return false;
        }

        $rfpArea = RfpRates::canonicalArea((string) $rfp->from_region);
        if ($rfpArea === '') {
            return false;
        }

        $recordIds = $rfp->items()->pluck('lto_record_id')->filter()->unique()->values()->all();
        if ($recordIds === []) {
            return false;
        }

        $visibleRecordIds = $this->visibleRecords($user)->whereKey($recordIds)->pluck('lto_records.id')->all();
        if ($visibleRecordIds === []) {
            return false;
        }

        $rfpAreaAliases = $this->areaAliases($rfpArea);
        $transfers = AreaTransferRequest::query()
            ->whereIn('lto_record_id', $visibleRecordIds)
            ->where('status', AreaTransferRequest::STATUS_ACCEPTED)
            ->whereNotNull('return_accepted_at')
            ->whereIn(DB::raw('UPPER(TRIM(to_area))'), $rfpAreaAliases)
            ->whereRaw('UPPER(TRIM(from_area)) != UPPER(TRIM(to_area))')
            ->get(['from_area']);

        if ($transfers->isEmpty()) {
            return false;
        }

        if (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
            return true;
        }

        return $transfers->contains(fn (AreaTransferRequest $transfer) => $user->canAccessArea((string) $transfer->from_area));
    }

    public function isActiveTransferRegistrationRequest(PaymentRequest $rfp, LtoRecord $record): bool
    {
        $rfpArea = RfpRates::canonicalArea((string) $rfp->from_region);
        if ($rfpArea === '') {
            return false;
        }

        return $record->latestAcceptedTransferRequest()
            ->whereNull('area_transfer_requests.return_accepted_at')
            ->get(['to_area'])
            ->contains(fn (AreaTransferRequest $transfer) => RfpRates::canonicalArea((string) $transfer->to_area) === $rfpArea);
    }
    /**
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

    /**
     * Ongoing short payment requests that block transmittals (excludes destination-area
     * short payments recorded while processing an accepted area transfer).
     *
     * @param  Builder<PaymentRequest>  $query
     * @return Builder<PaymentRequest>
     */
    public function blockingOngoingShortPaymentRequests(Builder $query): Builder
    {
        return $this->ongoingShortPaymentRequests($query)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('area_transfer_requests as sp_atr')
                    ->whereColumn('sp_atr.lto_record_id', 'lto_records.id')
                    ->where('sp_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                    ->whereRaw('UPPER(TRIM(sp_atr.from_area)) != UPPER(TRIM(sp_atr.to_area))')
                    ->whereRaw('UPPER(TRIM(sp_atr.to_area)) = UPPER(TRIM(payment_requests.from_region))');
            });
    }

    public function processingShortPaymentUnits(Builder $query): Builder
    {
        $activeShortPaymentStatuses = ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED'];
        $settledShortPaymentStatuses = ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'];

        return $query->where(function (Builder $pending) use ($activeShortPaymentStatuses, $settledShortPaymentStatuses) {
            $pending
                ->whereHas('shortPaymentDrafts', fn (Builder $drafts) => $drafts
                    ->where('short_payment_drafts.status', \App\Models\ShortPaymentDraft::STATUS_DRAFT))
                ->orWhere(function (Builder $record) use ($activeShortPaymentStatuses, $settledShortPaymentStatuses) {
                    $record->whereNot(fn (Builder $destSp) => $destSp->withDestinationTransferShortPayment())
                        ->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'])
                        ->whereNotIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.short_payment_status, '')))"), $settledShortPaymentStatuses)
                        ->where(function (Builder $status) use ($activeShortPaymentStatuses) {
                            $status->whereNull('lto_records.short_payment_status')
                                ->orWhereIn(DB::raw('UPPER(TRIM(lto_records.short_payment_status))'), $activeShortPaymentStatuses);
                        });
                })
                ->orWhereHas('paymentRequests', fn (Builder $requests) => $this->blockingOngoingShortPaymentRequests($requests))
                ->orWhereHas('paymentRequests', function (Builder $registration) {
                    $registration->where('payment_requests.request_type', self::REGISTRATION)
                        ->where('payment_requests.short_payment_decision', 'allowed')
                        ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED'])
                        ->whereNotExists(function ($sub) {
                            $sub->select(DB::raw(1))
                                ->from('area_transfer_requests as sp_ret_atr')
                                ->whereColumn('sp_ret_atr.lto_record_id', 'lto_records.id')
                                ->where('sp_ret_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                                ->whereNotNull('sp_ret_atr.return_accepted_at')
                                ->whereRaw('UPPER(TRIM(sp_ret_atr.to_area)) = UPPER(TRIM(payment_requests.from_region))');
                        })
                        ->whereDoesntHave('shortPaymentRfps', fn (Builder $short) => $short
                            // The child relation aliases payment_requests;
                            // qualifying this column here accidentally tested
                            // the parent registration status instead.
                            ->whereNotIn(DB::raw('UPPER(TRIM(status))'), ['CANCELLED', 'REJECTED']));
                });
        });
    }

    /** Count open registration work and unpaid short payments, excluding closed units. */
    public function activeRfpUnits(Builder $query): Builder
    {
        return $this->excludeClosedRecords($query)
            ->whereNotIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'])
            ->where(function (Builder $record) {
                $record->whereNull('lto_records.yana_status')
                    ->orWhereNotIn(DB::raw('UPPER(TRIM(lto_records.yana_status))'), ['REGISTERED']);
            })
            ->whereHas('paymentRequests', function (Builder $request) {
                $request->where(fn (Builder $registration) => $this->activeRfpRegistrationRequests($registration))
                    ->orWhere(fn (Builder $shortPayment) => $this->activeRfpShortPaymentRequests($shortPayment));
            });
    }

    /** Registration requests still waiting for their initial RFP processing. */
    private function activeRfpRegistrationRequests(Builder $query): Builder
    {
        return $this->ongoingRegistrationRequests($query)
            ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CLOSED', 'FINISHED']);
    }

    /** Short-payment requests that are still awaiting approval or approval release. */
    private function activeRfpShortPaymentRequests(Builder $query): Builder
    {
        return $query->where('request_type', self::SHORT_PAYMENT)
            ->whereIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['FOR APPROVAL', 'APPROVED']);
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
            return $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')->withRegistrationRequirements();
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
        return $this->completedRegistrationUnits($query, $user);
    }

    /** Vehicles in registration processing with any required document or confirmation still outstanding. */
    public function registrationPendingUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->registrationProcessingUnits($query, $user);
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
                ->where('payment_requests.id', $latestRegistration)));

        if ($user?->isCNC()) {
            $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0');
        }

        $complete = $user?->isCNC() || $user?->isDealerPortalViewer()
            ? $this->registrationCompletedUnits(LtoRecord::query(), $user)
            : LtoRecord::query()->withRegistrationRequirements();

        return $query->whereNotIn('lto_records.id', $complete->select('lto_records.id'));
    }

    /** Dealer: Transmittal from LTO is Completed strictly when all registration documents are confirmed and transmitted by LTO. */
    public function dealerLtoTransmittalCompletedUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->dealerFinalTransmittalUnits($query);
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
            ->withoutActiveDestinationTransfer()
            ->withRegistrationRequirements()
            ->where(function (Builder $transmitted) use ($signed, $signedDealer) {
                $transmitted->where(function (Builder $planned) use ($signedDealer) {
                    $planned->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                        ->where(fn (Builder $orCr) => $orCr
                            ->whereHas('customerTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                            ->orWhereHas('orCrTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or')
                                ->where(fn (Builder $notMixed) => $notMixed
                                    ->whereNull('customer_transmittals.document_plan->mixed_follow_up')
                                    ->orWhere('customer_transmittals.document_plan->mixed_follow_up', false))))
                        ->where(fn (Builder $plate) => $plate
                            ->whereHas('customerTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'))
                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signedDealer($form)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate')))
                        ->where(fn (Builder $origCr) => $origCr
                            ->where(fn (Builder $financing) => $financing
                                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                                ->withSignedCncOriginalCr())
                            ->orWhere(fn (Builder $zeroBal) => $zeroBal
                                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                                ->withPlannedDealerOriginalCr(signed: true)));
                })->orWhere(function (Builder $legacy) use ($signed) {
                    $legacy->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                        ->whereNull('customer_transmittals.document_plan')
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH))
                        ->where(fn (Builder $plate) => $plate
                            ->whereRaw('COALESCE(lto_records.customer_transmittal_includes_plate, lto_records.has_physical_plate) = 1')
                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signed($form)))
                        ->where(fn (Builder $origCr) => $origCr
                            ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                            ->orWhere(fn (Builder $financing) => $financing->withSignedCncOriginalCr()));
                });
            });
    }

    /** Dealer: transmittal-ready vehicles awaiting complete signed transmittals from LTO (including transferred units once transmitted back via Other LTO Dept.). */
    public function dealerLtoTransmittalPendingUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->transmittalReadyUnits($query)
            ->where(fn (Builder $transferState) => $this->whereLocalOrSignedReturnTransfer($transferState))
            ->whereNotIn('lto_records.id', $this->dealerLtoTransmittalCompletedUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    private function whereLocalOrSignedReturnTransfer(Builder $query): Builder
    {
        return $query->withoutActiveDestinationTransfer()
            ->orWhereHas('transferredTransmittals', fn (Builder $form) => $form
                ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                ->where('customer_transmittals.status', CustomerTransmittal::STATUS_TRANSMITTED)
                ->whereNotNull('customer_transmittals.transmitted_at')
                ->whereNotNull('customer_transmittals.path')
                ->where('customer_transmittals.path', '!=', ''));
    }

    /** Dealer: Customer Transmittals Completed strictly requires Transmittal from LTO Completed and saved customer receipt. */
    public function dealerCustomerTransmittalCompletedUnits(Builder $query, ?User $user = null): Builder
    {
        return app(DealerReceiptWorkflow::class)->completedUnits($query, $user)
            ->whereIn('lto_records.id', $this->dealerLtoTransmittalCompletedUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    /** Dealer: Customer Transmittals Pending includes any signed Dealer transmittal not yet fully completed. */
    public function dealerCustomerTransmittalPendingUnits(Builder $query, ?User $user = null): Builder
    {
        return app(DealerReceiptWorkflow::class)->eligibleUnits($query, $user)
            ->whereNotIn('lto_records.id', $this->dealerCustomerTransmittalCompletedUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    /** CNC: Transmittal from LTO is Completed once Original CR is confirmed and transmitted to CNC with a signed scan. */
    public function cncLtoTransmittalCompletedUnits(Builder $query): Builder
    {
        return $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
            ->withSignedCncOriginalCr();
    }

    /** CNC: Transmittal from LTO is Pending for outstanding vehicles awaiting a signed Original CR transmittal to CNC. */
    public function cncLtoTransmittalPendingUnits(Builder $query): Builder
    {
        return $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
            ->where(fn (Builder $cnc) => $cnc
                ->where(fn (Builder $ready) => $this->transmittalReadyUnits($ready))
                ->orWhere(fn (Builder $form) => $form->withCncOriginalCrForm()))
            ->whereNotIn('lto_records.id', $this->cncLtoTransmittalCompletedUnits(LtoRecord::query())->select('lto_records.id'));
    }

    public function transmittalStatusUnits(Builder $query, User $user, string $status): Builder
    {
        return match ($status) {
            'lto_pending' => $user->isCNC()
                ? $this->cncLtoTransmittalPendingUnits($query)
                : $this->dealerLtoTransmittalPendingUnits($query, $user),
            'lto_transmitted' => $user->isCNC()
                ? $this->cncLtoTransmittalCompletedUnits($query)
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
                $user->isLtoUser() => $this->ltoCompletedTransmittalUnits($query, $user),
                default => $this->completedTransitUnits($query),
            },
            '', 'all' => $this->scopeTransmittalAudience(
                $user->isCNC()
                    ? $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                        ->where(fn (Builder $cnc) => $cnc
                            ->whereNotNull('lto_records.bank_transmittal_completed_at')
                            ->orWhere(fn (Builder $signed) => $signed->withSignedCncOriginalCr())
                            ->orWhere(fn (Builder $form) => $form->withCncOriginalCrForm())
                            ->orWhere(fn (Builder $ready) => $this->transmittalReadyUnits($ready)))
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
            return $query
                ->where(fn (Builder $transferState) => $this->whereLocalOrSignedReturnTransfer($transferState))
                ->where(function (Builder $dealerOnly) {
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

    /** CNC Bank Transmittal pending: signed CNC Original CR received from LTO, not yet fully completed. */
    public function bankPendingTransmittalUnits(Builder $query): Builder
    {
        return $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
            ->withSignedCncOriginalCr()
            ->whereNotIn('lto_records.id', $this->bankCompletedTransmittalUnits(LtoRecord::query())->select('lto_records.id'));
    }

    /** CNC Bank Transmittal completed: strictly requires Transmittal from LTO Completed and CNC bank confirmation. */
    public function bankCompletedTransmittalUnits(Builder $query): Builder
    {
        return $this->cncLtoTransmittalCompletedUnits($query)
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
        $settled = ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'CANCELLED', 'REJECTED'];

        return $query->withRegistrationDocuments()->withoutPendingTransfer()
            ->whereDoesntHave('paymentRequests', fn (Builder $sp) => $this->blockingOngoingShortPaymentRequests($sp))
            ->where(function (Builder $recordShortPayment) use ($settled) {
                $recordShortPayment->withDestinationTransferShortPayment()
                    ->orWhere(function (Builder $local) use ($settled) {
                        $local->whereNotIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.short_payment_status, '')))"), [
                            'FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED', 'FOR SHORT PAYMENT',
                        ])
                            ->where(fn (Builder $balance) => $balance->whereNull('short_payment_amount')->orWhere('short_payment_amount', '<=', 0)
                                ->orWhereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.short_payment_status, '')))"), $settled));
                    });
            });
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
    public function ltoCompletedTransmittalUnits(Builder $query, ?User $user = null): Builder
    {
        $signed = fn (Builder $form) => $form
            ->where('customer_transmittals.status', 'Transmitted')
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');

        $restrictedAliases = ($user !== null && ! $user->hasAllAreaAccess() && $user->accessibleAreas() !== [])
            ? $this->areasAliases($user->accessibleAreas())
            : null;

        return $this->transmittalReadyUnits($query)
            ->where(function (Builder $allSent) use ($signed, $restrictedAliases) {
                $allSent->where(function (Builder $activeTransferReturn) use ($signed) {
                    $activeTransferReturn->where('lto_records.has_physical_plate', true)
                        ->where('lto_records.has_original_cr', true)
                        ->whereHas('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                            ->whereNull('area_transfer_requests.return_accepted_at'))
                        ->whereHas('transferredTransmittals', fn (Builder $form) => $signed($form)
                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                            ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                        ->whereHas('transferredTransmittals', fn (Builder $form) => $signed($form)
                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                            ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'))
                        ->whereHas('transferredTransmittals', fn (Builder $form) => $signed($form)
                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                            ->whereJsonContains('customer_transmittals.document_plan->documents', 'original_cr'));
                })->orWhere(function (Builder $localComplete) use ($signed, $restrictedAliases) {
                    if ($restrictedAliases !== null) {
                        $localComplete->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $restrictedAliases);
                    }
                    $localComplete->where('lto_records.has_physical_plate', true)
                        ->where('lto_records.has_original_cr', true)
                        ->where(function (Builder $localSent) use ($signed) {
                            $localSent->where(function (Builder $planned) use ($signed) {
                                $planned->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                                    ->where(function (Builder $orCr) use ($signed) {
                                        $orCr->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                                            ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                                            ->orWhereHas('orCrTransmittal', fn (Builder $form) => $signed($form)
                                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                                            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $signed($form)
                                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or')
                                                ->where(fn (Builder $notMixed) => $notMixed
                                                    ->whereNull('customer_transmittals.document_plan->mixed_follow_up')
                                                    ->orWhere('customer_transmittals.document_plan->mixed_follow_up', false)));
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
                                    })
                                    ->where(fn (Builder $origCr) => $origCr
                                        ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                                        ->orWhere(fn (Builder $financing) => $financing->withSignedCncOriginalCr()));
                            });
                        });
                });

                if ($restrictedAliases !== null) {
                    $allSent->orWhere(function (Builder $destinationReturnedComplete) use ($signed, $restrictedAliases) {
                        $destinationReturnedComplete->where('lto_records.has_physical_plate', true)
                            ->where('lto_records.has_original_cr', true)
                            ->whereNotIn(DB::raw('UPPER(TRIM(lto_records.region))'), $restrictedAliases)
                            ->whereHas('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                                ->whereNotNull('area_transfer_requests.return_accepted_at')
                                ->whereIn(DB::raw('UPPER(TRIM(area_transfer_requests.to_area))'), $restrictedAliases)
                                ->whereRaw('UPPER(TRIM(area_transfer_requests.from_area)) != UPPER(TRIM(area_transfer_requests.to_area))'))
                            ->whereHas('transferredTransmittals', fn (Builder $form) => $signed($form)
                                ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or'))
                            ->whereHas('transferredTransmittals', fn (Builder $form) => $signed($form)
                                ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'))
                            ->whereHas('transferredTransmittals', fn (Builder $form) => $signed($form)
                                ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                                ->whereJsonContains('customer_transmittals.document_plan->documents', 'original_cr'));
                    });
                }
            });
    }

    /**
     * LTO view: transmittal-ready vehicles where LTO has not yet confirmed and transmitted ALL required
     * documents (OR, CR Copy, Physical Plate, and Original CR). Even if OR and CR Copy were transmitted
     * first, the vehicle remains Pending until Original CR and Physical Plate are also confirmed and transmitted.
     */
    public function ltoPendingTransmittalUnits(Builder $query, Builder $registrationPending, ?User $user = null): Builder
    {
        return $this->transmittalReadyUnits($query)
            ->whereNotIn('lto_records.id', $this->ltoCompletedTransmittalUnits(LtoRecord::query(), $user)->select('lto_records.id'));
    }

    public function completedTransitUnits(Builder $query): Builder
    {
        return $this->ltoCompletedTransmittalUnits($query)
            ->where(function (Builder $destinationDone) {
                $destinationDone->where(function (Builder $activeTransferReturn) {
                    $activeTransferReturn->whereHas('latestAcceptedTransferRequest', fn (Builder $tr) => $tr
                        ->whereNull('area_transfer_requests.return_accepted_at'))
                        ->whereHas('transferredTransmittal', fn (Builder $form) => $form
                            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
                            ->where('customer_transmittals.status', 'Transmitted')
                            ->whereNotNull('customer_transmittals.transmitted_at')
                            ->whereNotNull('customer_transmittals.path')
                            ->where('customer_transmittals.path', '!=', ''));
                })->orWhere(function (Builder $cncDone) {
                    $cncDone->whereHas('customerTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING)
                        ->whereNull('customer_transmittals.document_plan'))
                        ->whereNotNull('lto_records.bank_transmittal_completed_at');
                })->orWhere(function (Builder $dealerDone) {
                    $dealerDone->whereHas('customerTransmittal', fn (Builder $form) => $form
                        ->where('customer_transmittals.type', '!=', CustomerTransmittal::TYPE_FINANCING)
                        ->whereNull('customer_transmittals.document_plan'))
                        ->where(fn (Builder $origCr) => $origCr
                            ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                            ->orWhereNotNull('lto_records.bank_transmittal_completed_at'))
                        ->withDealerReceiptComplete();
                })->orWhere(function (Builder $planned) {
                    $planned->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan'))
                        ->where(function (Builder $originalCr) {
                            $originalCr->where(fn (Builder $zeroBal) => $zeroBal
                                ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                                ->withPlannedDealerOriginalCr(signed: true))
                                ->orWhere(fn (Builder $cnc) => $cnc
                                    ->whereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                                    ->withSignedCncOriginalCr()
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
                    ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $this->blockingOngoingShortPaymentRequests($requests)
                        ->whereIn('payment_requests.id', $visibleActiveShortPaymentRequests))
                    ->where(function (Builder $recordFlag) {
                        $recordFlag->withDestinationTransferShortPayment()
                            ->orWhere(function (Builder $local) {
                                $local->where(fn (Builder $legacy) => $legacy
                                    ->whereNotIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'])
                                    ->orWhereIn(DB::raw('UPPER(TRIM(lto_records.short_payment_status))'), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'CANCELLED', 'REJECTED']))
                                    ->where(fn (Builder $shortPaymentStatus) => $shortPaymentStatus
                                        ->whereNull('lto_records.short_payment_status')
                                        ->orWhereNotIn(DB::raw('UPPER(TRIM(lto_records.short_payment_status))'), ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED']));
                            });
                    });
            })
            ->where(function (Builder $onGoing) use ($visibleRegistrationRequests) {
                $onGoing->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['ON GOING', 'ONGOING'])
                    ->orWhereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.status, '')))"), ['CLOSED', 'COMPLETED', 'REGISTERED'])
                    ->orWhereRaw("UPPER(TRIM(COALESCE(lto_records.yana_status, ''))) = 'REGISTERED'")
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
        $retryRecords = $requestType === self::REGISTRATION && $user?->can('create-payment-requests')
            ? $this->rejectedRegistrationRetryRecords($user)
            : null;
        $query = ($requestType === self::REGISTRATION
                ? $this->visibleRecordsForRegistration($user)
                : $this->visibleRecords($user))
            ->where(function (Builder $transferAvailability) use ($retryRecords) {
                $transferAvailability->whereIn(
                    'lto_records.id',
                    LtoRecord::query()->withoutPendingTransfer()->select('lto_records.id')
                );
                if ($retryRecords !== null) {
                    $transferAvailability->orWhereIn('lto_records.id', (clone $retryRecords)->select('lto_records.id'));
                }
            })
            ->whereRaw("TRIM(brand) <> ''")
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $this->supportedAreaAliases())
            ->whereDoesntHave('paymentRequests', fn (Builder $query) => $this->activeRequests($query, $requestType));

        if ($user && ! $user->hasAllAreaAccess()
            && ($user->isLTOStaff() || $user->isLTOSupervisor() || $user->isLTOAdmin() || $user->isITAdmin())) {
            $areas = $user->accessibleAreas();
            $query->whereIn(DB::raw('UPPER(TRIM(lto_records.region))'), $areas !== [] ? $this->areasAliases($areas) : []);
        }

        if ($requestType === self::SHORT_PAYMENT) {
            return $query
                ->where(function (Builder $query) {
                    $query->whereNull('short_payment_status')
                        ->orWhereNotIn(DB::raw('UPPER(TRIM(short_payment_status))'), ['FOR APPROVAL', 'APPROVED']);
                })
                ->where(function (Builder $registered) {
                    $registered->whereNotNull('lto_records.imported_closed_at')
                        ->orWhereHas('paymentRequestItems', function (Builder $itemQuery) {
                            $itemQuery->whereHas('paymentRequest', function (Builder $rfpQuery) {
                                $rfpQuery->where('request_type', self::REGISTRATION)
                                    ->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']);
                            });
                        });
                });
        }

        return $query
            ->whereNull('lto_records.imported_closed_at')
            ->whereNotIn(DB::raw("UPPER(TRIM(lto_records.status))"), ['CLOSED', 'COMPLETED', 'REGISTERED'])
            ->where(function (Builder $query) {
                    $query->whereNull('yana_status')->orWhereNotIn(DB::raw("UPPER(TRIM(yana_status))"), ['REGISTERED']);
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
        $blockingShortPaymentIds = LtoRecord::query()->whereKey($recordIds)
            ->whereHas('paymentRequests', fn (Builder $query) => $this->blockingOngoingShortPaymentRequests($query))
            ->pluck('id')->flip();
        $destTransferShortPaymentIds = LtoRecord::query()->whereKey($recordIds)
            ->withDestinationTransferShortPayment()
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
                || strtoupper(trim((string) $record->yana_status)) === 'REGISTERED'
                || $record->wasImportedClosed();
            $missingBrand = trim((string) $record->brand) === '';
            $unsupportedArea = ! isset(RfpRates::all()[RfpRates::canonicalArea((string) $record->region)]);
            $onGoing = ($closed || $activeIds->has($record->id) || $finishedIds->has($record->id))
                && ! $record->registrationRequirementsComplete();
            $partiallyRegistered = $onGoing && $record->registrationDocumentsComplete();

            $hasRecordShortPaymentFlag = (
                in_array(strtoupper(trim((string) $record->status)), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)
                && ! in_array(strtoupper(trim((string) $record->short_payment_status)), ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'CANCELLED', 'REJECTED'], true)
            )
                || in_array(strtoupper(trim((string) $record->short_payment_status)), ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED'], true);

            $hasBlockingShortPayment = $blockingShortPaymentIds->has($record->id)
                || ($hasRecordShortPaymentFlag && ! $destTransferShortPaymentIds->has($record->id));
            $hasAnyActiveShortPayment = $shortPaymentIds->has($record->id) || $hasRecordShortPaymentFlag;

            if ($requestType === self::SHORT_PAYMENT) {
                $record->rfp_selectable = $eligibleIds->has($record->id);
                $hasConfirmedDocs = $record->hasConfirmedRegistrationDocuments();
                $record->rfp_status = match (true) {
                    $partiallyRegistered => 'Partially Registered',
                    $onGoing => 'On Going',
                    $hasBlockingShortPayment => self::FOR_SHORT_PAYMENT,
                    $record->rfp_selectable => $closed
                        ? ($hasConfirmedDocs ? 'Registered (OR/CR Confirmed)' : 'Registered')
                        : ($hasConfirmedDocs ? 'OR/CR Confirmed' : 'Eligible for Short Payment'),
                    $closed => 'Registered',
                    $missingBrand => 'Missing brand',
                    $unsupportedArea => 'Unsupported area',
                    default => 'Awaiting RFP Registration',
                };
                if (! $record->rfp_selectable) {
                    $record->rfp_unavailable_reason = match (true) {
                        $record->isDestinationReturnedTransferViewer($user) => 'This transferred vehicle has already been returned to its origin area (view-only).',
                        $hasAnyActiveShortPayment => 'Vehicle already has an active short payment request in progress.',
                        $missingBrand => 'Missing brand.',
                        $unsupportedArea => 'Unsupported area.',
                        default => 'A registration request (or closed import) is required before requesting a short payment.',
                    };
                }
            } else {
                $record->rfp_selectable = ! $closed && $eligibleIds->has($record->id);
                $record->rfp_status = match (true) {
                    $hasBlockingShortPayment => self::FOR_SHORT_PAYMENT,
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
        if ($record->transferred_transmittal_id !== null && ! $record->relationLoaded('transferredTransmittal')) {
            $record->load('transferredTransmittal');
        }
        if (! $record->relationLoaded('transferredTransmittals')) {
            $record->load('transferredTransmittals');
        }
        if (! $record->relationLoaded('latestAcceptedTransferRequest')) {
            $record->load('latestAcceptedTransferRequest');
        }

        $hasActiveShortPayment = $record->hasBlockingShortPayment();

        $transferRejected = $record->latestTransferRequest?->isRejected()
            || strtoupper(trim((string) $record->transfer_status)) === 'REJECTED';

        if ($user?->isCNC()) {
            return match (true) {
                $transferRejected => 'Transfer Rejected',
                (bool) $record->rfp_transfer_pending => 'For Transfer',
                $hasActiveShortPayment => self::FOR_SHORT_PAYMENT,
                $record->hasCompletedTransmittal($user) => 'Transmitted',
                $record->hasOriginalCrTransmittedToCnc() && ! $record->hasBankTransmittalCompleted() => self::PENDING_TRANSMITTAL_CNC,
                $record->hasOriginalCrTransmittedToCnc() || (bool) $record->has_original_cr => self::PENDING_TRANSMITTAL_LTO,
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
        /** @var array<int, array<int, PaymentRequest>> $candidates */
        $candidates = [];
        foreach ($requests as $rfp) {
            if (! $rfp instanceof PaymentRequest || ! $rfp->exists || $rfp->rfp_is_completed !== null) {
                continue;
            }
            if (($rfp->request_type === self::REGISTRATION && $rfp->isFinished())
                || in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $candidates[$rfp->id][] = $rfp;
            }
        }

        if ($candidates === []) {
            return;
        }

        $doneIds = app(DealerReceiptWorkflow::class)->doneRequests(PaymentRequest::query(), $user)
            ->whereKey(array_keys($candidates))->pluck('id')->flip();
        foreach ($candidates as $id => $instances) {
            $isDone = $doneIds->has($id);
            foreach ($instances as $rfp) {
                $rfp->rfp_is_completed = $isDone;
            }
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
            if ($records->isNotEmpty() && $records->every(fn (LtoRecord $record) => $record->hasCompletedTransmittal($user))) {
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

    /** @param array<int, string> $areas @return list<string> */
    public function areasAliases(array $areas): array
    {
        if ($areas === []) {
            return [];
        }

        return array_values(array_unique(array_merge(...array_map($this->areaAliases(...), $areas))));
    }

    private function cncAreaAliases(User $user): array
    {
        return $this->areasAliases($user->cncAreas());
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
