<?php

namespace App\Models;

use App\Services\ImportedRegistrationWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Support\VehicleFields;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LtoRecord extends Model
{
    use HasFactory;

    public const RECEIVED_BY_CUSTOMER = 'customer';

    public const RECEIVED_BY_REPRESENTATIVE = 'representative';

    public const RECEIVED_BY_OPTIONS = [
        self::RECEIVED_BY_CUSTOMER => 'Customer',
        self::RECEIVED_BY_REPRESENTATIVE => 'Representative',
    ];

    /** @var array<int, array{disk: string, path: string}> */
    protected array $importedRegistrationFilesToDelete = [];

    public ?bool $rfp_dealer_completed = null;

    public ?bool $rfp_unprocessed_for_transfer = null;

    public ?PaymentRequest $rfp_series_payment_request = null;

    public bool $rfp_series_payment_resolved = false;

    protected $fillable = [
        'brand',
        'branch',
        'region',
        'release_date',
        'docs_received_date',
        'aging_days',
        'model',
        'color',
        'customer',
        'address',
        'cs_no',
        'engine_no',
        'chassis_no',
        'lto_fee',
        'pnp_fee',
        'misc_fee',
        'pnp_sop',
        'lto_sop',
        'convenience_fee',
        'service_fee',
        'total_fee',
        'request_series_code',
        'batch_no',
        'lto_code',
        'lto_code_date',
        'lto_or_date',
        'lto_cr_date',
        'mv_file_no',
        'plate_ending_request',
        'plate_assignment',
        'has_physical_plate',
        'has_original_cr',
        'original_cr_confirmed_at',
        'original_cr_confirmed_by',
        'plate_available_date',
        'excess',
        'lto_coordinator_feedback',
        'status',
        'yana_status',
        'processor_type',
        'processor_name',
        'plate_ending_fee',
        'short_payment_amount',
        'short_payment_status',
        'payment_method',
        'check_pay_to',
        'created_by',
        'updated_by',
        'remarks',
        'transfer_status',
        'transfer_from_area',
        'transfer_to_area',
        'transferred_at',
        'imported_closed_at',
        'imported_closed_by',
        'dealer_received_or_at',
        'dealer_received_cr_at',
        'dealer_received_plate_at',
        'dealer_receipt_completed_at',
        'dealer_receipt_saved_at',
        'dealer_receiving_stages',
        'dealer_receipt_updated_by',
        'dealer_received_by',
        'bu',
        'site',
        'financing_company',
        'business_unit',
        'outstanding_balance',
        'transmittal_type',
        'customer_transmittal_id',
        'or_cr_transmittal_id',
        'customer_transmittal_includes_plate',
        'physical_plate_transmittal_id',
        'original_cr_transmittal_id',
        'transferred_transmittal_id',
        'bank_transmittal_completed_at',
        'bank_transmittal_completed_by',
    ];

    protected function casts(): array
    {
        return [
            'release_date' => 'date',
            'docs_received_date' => 'date',
            'lto_fee' => 'decimal:2',
            'pnp_fee' => 'decimal:2',
            'misc_fee' => 'decimal:2',
            'pnp_sop' => 'decimal:2',
            'lto_sop' => 'decimal:2',
            'convenience_fee' => 'decimal:2',
            'service_fee' => 'decimal:2',
            'total_fee' => 'decimal:2',
            'excess' => 'decimal:2',
            'plate_ending_fee' => 'decimal:2',
            'short_payment_amount' => 'decimal:2',
            'transferred_at' => 'datetime',
            'imported_closed_at' => 'datetime',
            'dealer_received_or_at' => 'datetime',
            'dealer_received_cr_at' => 'datetime',
            'dealer_received_plate_at' => 'datetime',
            'dealer_receipt_completed_at' => 'datetime',
            'dealer_receipt_saved_at' => 'datetime',
            'dealer_receiving_stages' => 'array',
            'dealer_cr_acknowledged_at' => 'datetime',
            'dealer_cr_acknowledged_photocopy' => 'boolean',
            'has_physical_plate' => 'boolean',
            'has_original_cr' => 'boolean',
            'original_cr_confirmed_at' => 'datetime',
            'bank_transmittal_completed_at' => 'datetime',
            'customer_transmittal_includes_plate' => 'boolean',
            'outstanding_balance' => 'decimal:2',
        ];
    }

    public static function boot()
    {
        parent::boot();

        static::creating(function (LtoRecord $record) {
            if (empty($record->region)) {
                $normalizedBranch = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $record->branch) ?? ''));
                if (in_array($normalizedBranch, VehicleFields::AREA_BRANCHES, true)) {
                    $record->region = RfpRates::canonicalArea($normalizedBranch);
                } elseif (($authUser = Auth::user()) instanceof User) {
                    $fallbackArea = $authUser->assignedArea() ?: ($authUser->accessibleAreas()[0] ?? null);
                    if ($fallbackArea !== null) {
                        $record->region = $fallbackArea;
                    }
                }
            }
        });

        static::saving(function (LtoRecord $record) {
            if (is_string($record->cs_no) && trim($record->cs_no) !== '') {
                $record->cs_no = VehicleFields::normalizeCsNo($record->cs_no);
            }

            // Vehicle-only edits must preserve the independent payment tracking values.
            if (! $record->exists || $record->isDirty(RfpRates::FEE_FIELDS)) {
                $record->total_fee = RfpRates::feeTotal($record->only(RfpRates::FEE_FIELDS));
            }

            // Auto calculate aging days if dates are present
            if ((! $record->exists || $record->isDirty('docs_received_date')) && $record->release_date && $record->docs_received_date) {
                $release = Carbon::parse($record->release_date);
                $docs = Carbon::parse($record->docs_received_date);
                $record->aging_days = abs($release->diffInDays($docs));
            }

        });

        static::saved(function (LtoRecord $record) {
            if (in_array(round((float) $record->lto_fee, 2), [0.0, 300.0, 400.0, 450.0, 500.0, 550.0, 600.0, 650.0, 700.0, 1300.0], true)) {
                RfpRates::invalidateModelFeeSyncCache();
            }
        });

        static::deleting(function (LtoRecord $record) {
            // Capture private paths before the foreign-key cascade removes their metadata.
            $record->importedRegistrationFilesToDelete = $record->importedRegistrationDocuments()
                ->get(['disk', 'path'])->map(fn ($document) => $document->only(['disk', 'path']))->all();
            if (Schema::hasTable('manual_vehicle_documents')) {
                $record->importedRegistrationFilesToDelete = array_merge($record->importedRegistrationFilesToDelete,
                    $record->manualSourceDocuments()->get(['disk', 'path'])->map(fn ($document) => $document->only(['disk', 'path']))->all());
            }
            $record->importedRegistrationFilesToDelete = array_merge($record->importedRegistrationFilesToDelete,
                $record->dealerReceiptDocuments()->get(['disk', 'path'])->map(fn ($document) => $document->only(['disk', 'path']))->all(),
                AreaTransferDocument::query()->whereIn('area_transfer_request_id', $record->transferRequests()->select('id'))
                    ->get(['disk', 'path'])->map(fn ($document) => $document->only(['disk', 'path']))->all());
            // Include documents archived by an IT Admin undo before the audit rows cascade.
            if (Schema::hasTable('imported_timeline_undo_audits')) {
                foreach (DB::table('imported_timeline_undo_audits')->where('lto_record_id', $record->id)->pluck('previous_state') as $state) {
                    $document = json_decode($state, true)['document'] ?? null;
                    if (is_array($document) && isset($document['disk'], $document['path'])) {
                        $record->importedRegistrationFilesToDelete[] = ['disk' => $document['disk'], 'path' => $document['path']];
                    }
                }
            }
        });

        static::deleted(function (LtoRecord $record) {
            $files = $record->importedRegistrationFilesToDelete;
            if ($files !== []) {
                DB::afterCommit(fn () => app(ImportedRegistrationWorkflow::class)->cleanup($files));
            }
        });
    }

    public static function extractPlateEndingDigit(?string $plateOrRequest): ?int
    {
        if (empty($plateOrRequest)) {
            return null;
        }

        // Check if there's any digit at the end or inside
        if (preg_match('/(\d)(?!.*\d)/', $plateOrRequest, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    public static function calculatePlateEndingFee(int $digit, float $registrationFee = 0): float
    {
        // Rule: plate ending 5k pesos for 1 to 6, 9 and 0
        // plate ending 8k pesos for 7 and 8
        if (in_array($digit, [7, 8], true)) {
            return 8000.00;
        }

        return 5000.00;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function importedClosedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_closed_by');
    }

    public function importedRegistrationDocuments(): HasMany
    {
        return $this->hasMany(ImportedRegistrationDocument::class);
    }

    public function manualSourceDocuments(): HasMany
    {
        return $this->hasMany(ManualVehicleDocument::class);
    }

    public function dealerReceiptDocuments(): HasMany
    {
        return $this->hasMany(DealerReceiptDocument::class);
    }

    public function shortPaymentDrafts(): BelongsToMany
    {
        return $this->belongsToMany(ShortPaymentDraft::class, 'short_payment_draft_records', 'lto_record_id', 'short_payment_draft_id');
    }

    public function activeShortPaymentDrafts(): BelongsToMany
    {
        return $this->shortPaymentDrafts()->where('short_payment_drafts.status', ShortPaymentDraft::STATUS_DRAFT);
    }

    public function editHistories(): HasMany
    {
        return $this->hasMany(LtoRecordEditHistory::class, 'lto_record_id')
            ->orderByDesc('edited_at')
            ->orderByDesc('id');
    }

    public function customerTransmittal(): BelongsTo
    {
        return $this->belongsTo(CustomerTransmittal::class);
    }

    public function orCrTransmittal(): BelongsTo
    {
        return $this->belongsTo(CustomerTransmittal::class, 'or_cr_transmittal_id');
    }

    public function physicalPlateTransmittal(): BelongsTo
    {
        return $this->belongsTo(CustomerTransmittal::class, 'physical_plate_transmittal_id');
    }

    public function originalCrTransmittal(): BelongsTo
    {
        return $this->belongsTo(CustomerTransmittal::class, 'original_cr_transmittal_id');
    }

    public function transferredTransmittal(): BelongsTo
    {
        return $this->belongsTo(CustomerTransmittal::class, 'transferred_transmittal_id');
    }

    public function transferredTransmittals(): BelongsToMany
    {
        return $this->belongsToMany(
            CustomerTransmittal::class,
            'transferred_transmittal_records',
            'lto_record_id',
            'customer_transmittal_id'
        )->withPivot('area_transfer_request_id')
            ->orderBy('customer_transmittals.id');
    }

    /**
     * All Other LTO Dept. return transmittals linked to this vehicle's active (or specified) accepted transfer.
     *
     * @return \Illuminate\Support\Collection<int, CustomerTransmittal>
     */
    public function activeTransferReturnForms(?int $excludeFormId = null, ?AreaTransferRequest $transfer = null): \Illuminate\Support\Collection
    {
        $transfer ??= $this->latestAcceptedTransferRequest;
        $transferId = $transfer?->id;

        $forms = $this->relationLoaded('transferredTransmittals')
            ? $this->transferredTransmittals
            : $this->transferredTransmittals()->get();

        if ($transferId !== null) {
            $filtered = $forms->filter(fn (CustomerTransmittal $form) => $form->pivot?->area_transfer_request_id === null
                || (int) $form->pivot->area_transfer_request_id === (int) $transferId);
            $forms = $filtered;
        }

        if ($forms->isEmpty() && $this->transferred_transmittal_id !== null && $this->transferredTransmittal?->isTransferred()) {
            $forms = collect([$this->transferredTransmittal]);
        }

        return $forms
            ->filter(fn ($form) => $form instanceof CustomerTransmittal
                && $form->isTransferred()
                && ($excludeFormId === null || (int) $form->id !== $excludeFormId))
            ->unique('id')
            ->sortBy('id')
            ->values();
    }

    /** True when all 4 registration documents are confirmed and covered by signed Other LTO Dept. transmittal(s). */
    public function hasAllTransferredDocumentsTransmitted(): bool
    {
        if (! $this->registrationRequirementsComplete()) {
            return false;
        }

        $signedForms = $this->activeTransferReturnForms()
            ->filter(fn (CustomerTransmittal $form) => $form->isTransmitted());

        if ($signedForms->isEmpty()) {
            return false;
        }

        return $signedForms->contains(fn (CustomerTransmittal $form) => $form->coversTransferredDocument('or', $this))
            && $signedForms->contains(fn (CustomerTransmittal $form) => $form->coversTransferredDocument('cr_copy', $this))
            && $signedForms->contains(fn (CustomerTransmittal $form) => $form->coversTransferredDocument('physical_plate', $this))
            && $signedForms->contains(fn (CustomerTransmittal $form) => $form->coversTransferredDocument('original_cr', $this));
    }

    public function hasActiveDestinationTransfer(): bool
    {
        $transfer = $this->latestAcceptedTransferRequest;

        return $transfer !== null && ! $transfer->isReturnAccepted();
    }

    public function hasReturnedTransfer(): bool
    {
        $transfer = $this->latestAcceptedTransferRequest;

        return $transfer !== null && $transfer->isReturnAccepted();
    }

    /** True when the origin accepted a partial return but destination still has missing/untransmitted documents. */
    public function hasIncompleteDestinationReturnTransfer(): bool
    {
        return $this->hasReturnedTransfer() && ! $this->hasAllTransferredDocumentsTransmitted();
    }

    /** True when the viewer is in the destination area (not origin) for a transfer already returned to origin. */
    public function isDestinationReturnedTransferViewer(?User $user): bool
    {
        if (! $user || ! $this->hasReturnedTransfer()) {
            return false;
        }
        if (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
            return false;
        }

        $transfer = $this->latestAcceptedTransferRequest;
        $toArea = $transfer ? \App\Services\RfpRates::canonicalArea((string) $transfer->to_area) : '';
        $fromArea = $transfer ? \App\Services\RfpRates::canonicalArea((string) $transfer->from_area) : '';

        return $toArea !== ''
            && $toArea !== $fromArea
            && $user->canAccessArea($toArea)
            && ! $user->canAccessArea($fromArea);
    }

    /** True when the viewer is a destination-area user whose returned transfer has all 4 documents transmitted (strict view-only). */
    public function isReadOnlyReturnedTransferFor(?User $user): bool
    {
        return $this->isDestinationReturnedTransferViewer($user)
            && ! $this->hasIncompleteDestinationReturnTransfer();
    }

    /** True when the viewer is in the destination area (not origin) for a returned transfer that still has missing documents. */
    public function isDestinationFollowUpReturnFor(?User $user): bool
    {
        return $this->isDestinationReturnedTransferViewer($user)
            && $this->hasIncompleteDestinationReturnTransfer();
    }

    /** Returned transfers where the given areas acted as the destination processing area (including view-only completed returns). */
    public function scopeWithReturnedTransferForAreas(Builder $query, array $aliases, ?int $staffUserId = null): Builder
    {
        return $query->whereHas('latestAcceptedTransferRequest', function (Builder $transfer) use ($aliases, $staffUserId) {
            $transfer->whereNotNull('area_transfer_requests.return_accepted_at')
                ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(TRIM(area_transfer_requests.to_area))'), $aliases)
                ->whereRaw('UPPER(TRIM(area_transfer_requests.from_area)) != UPPER(TRIM(area_transfer_requests.to_area))');

            if ($staffUserId !== null) {
                $transfer->where('area_transfer_requests.assigned_to', $staffUserId);
            }
        });
    }

    /** Returned transfers whose destination area still has missing or untransmitted Physical Plate / Original CR. */
    public function scopeWithIncompleteReturnedTransferForAreas(Builder $query, array $aliases, ?int $staffUserId = null): Builder
    {
        $signedTransferred = fn (Builder $form) => $form
            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_TRANSFERRED)
            ->where('customer_transmittals.status', CustomerTransmittal::STATUS_TRANSMITTED)
            ->whereNotNull('customer_transmittals.transmitted_at')
            ->whereNotNull('customer_transmittals.path')
            ->where('customer_transmittals.path', '!=', '');

        return $query
            ->withReturnedTransferForAreas($aliases, $staffUserId)
            ->where(function (Builder $incomplete) use ($signedTransferred) {
                $incomplete->where('lto_records.has_physical_plate', false)
                    ->orWhereNull('lto_records.has_physical_plate')
                    ->orWhere('lto_records.has_original_cr', false)
                    ->orWhereNull('lto_records.has_original_cr')
                    ->orWhereDoesntHave('transferredTransmittals', fn (Builder $form) => $signedTransferred($form)
                        ->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate'))
                    ->orWhereDoesntHave('transferredTransmittals', fn (Builder $form) => $signedTransferred($form)
                        ->whereJsonContains('customer_transmittals.document_plan->documents', 'original_cr'));
            });
    }

    /** Vehicles that have a non-cancelled short payment RFP created in the destination area of an accepted transfer. */
    public function scopeWithDestinationTransferShortPayment(Builder $query): Builder
    {
        return $query->whereExists(function ($sub) {
            $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                ->from('payment_request_items as dtsp_pri')
                ->join('payment_requests as dtsp_pr', 'dtsp_pr.id', '=', 'dtsp_pri.payment_request_id')
                ->join('area_transfer_requests as dtsp_atr', 'dtsp_atr.lto_record_id', '=', 'dtsp_pri.lto_record_id')
                ->whereColumn('dtsp_pri.lto_record_id', 'lto_records.id')
                ->where('dtsp_pr.request_type', LtoRequestWorkflow::SHORT_PAYMENT)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw("UPPER(TRIM(COALESCE(dtsp_pr.status, '')))"), ['CANCELLED', 'REJECTED'])
                ->where('dtsp_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                ->whereRaw('UPPER(TRIM(dtsp_atr.from_area)) != UPPER(TRIM(dtsp_atr.to_area))')
                ->whereRaw('UPPER(TRIM(dtsp_atr.to_area)) = UPPER(TRIM(dtsp_pr.from_region))');
        });
    }

    public function hasDestinationTransferShortPayment(): bool
    {
        $transfer = $this->latestAcceptedTransferRequest;
        if (! $transfer) {
            return false;
        }

        $toArea = \App\Services\RfpRates::canonicalArea((string) $transfer->to_area);
        $fromArea = \App\Services\RfpRates::canonicalArea((string) $transfer->from_area);
        if ($toArea === '' || $toArea === $fromArea) {
            return false;
        }

        $aliases = app(LtoRequestWorkflow::class)->areaAliases($toArea);

        if ($this->relationLoaded('paymentRequests')) {
            $found = $this->paymentRequests->contains(function (PaymentRequest $request) use ($aliases): bool {
                return $request->request_type === LtoRequestWorkflow::SHORT_PAYMENT
                    && ! in_array(strtoupper(trim((string) $request->status)), ['CANCELLED', 'REJECTED'], true)
                    && in_array(strtoupper(trim((string) $request->from_region)), $aliases, true);
            });
            if ($found) {
                return true;
            }
        }

        if (! $this->exists) {
            return false;
        }

        return $this->paymentRequests()
            ->where('payment_requests.request_type', LtoRequestWorkflow::SHORT_PAYMENT)
            ->whereNotIn(\Illuminate\Support\Facades\DB::raw("UPPER(TRIM(COALESCE(payment_requests.status, '')))"), ['CANCELLED', 'REJECTED'])
            ->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(TRIM(payment_requests.from_region))'), $aliases)
            ->exists();
    }

    /** True when the vehicle has an unsettled short payment that blocks transmittals (excluding destination-area transfer short payments). */
    public function hasBlockingShortPayment(): bool
    {
        $settled = ['PAID', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED'];
        $terminalOrSettled = [...$settled, 'CANCELLED', 'REJECTED'];

        $transfer = $this->latestAcceptedTransferRequest;
        $destAreaAliases = [];
        if ($transfer) {
            $toArea = \App\Services\RfpRates::canonicalArea((string) $transfer->to_area);
            $fromArea = \App\Services\RfpRates::canonicalArea((string) $transfer->from_area);
            if ($toArea !== '' && $toArea !== $fromArea) {
                $destAreaAliases = app(LtoRequestWorkflow::class)->areaAliases($toArea);
            }
        }

        $isBlockingRfp = function (PaymentRequest $request) use ($terminalOrSettled, $destAreaAliases): bool {
            if ($request->request_type !== LtoRequestWorkflow::SHORT_PAYMENT) {
                return false;
            }
            if (in_array(strtoupper(trim((string) $request->status)), $terminalOrSettled, true)) {
                return false;
            }
            if ($destAreaAliases !== [] && in_array(strtoupper(trim((string) $request->from_region)), $destAreaAliases, true)) {
                return false;
            }

            return true;
        };

        if ($this->relationLoaded('paymentRequests')) {
            if ($this->paymentRequests->contains($isBlockingRfp)) {
                return true;
            }
        } elseif ($this->exists) {
            $blockingQuery = $this->paymentRequests()
                ->where('payment_requests.request_type', LtoRequestWorkflow::SHORT_PAYMENT)
                ->whereNotIn(\Illuminate\Support\Facades\DB::raw("UPPER(TRIM(COALESCE(payment_requests.status, '')))"), $terminalOrSettled);
            if ($destAreaAliases !== []) {
                $blockingQuery->whereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(TRIM(payment_requests.from_region))'), $destAreaAliases);
            }
            if ($blockingQuery->exists()) {
                return true;
            }
        }

        $shortPaymentStatus = strtoupper(trim((string) $this->short_payment_status));
        $hasRecordFlag = (
            in_array(strtoupper(trim((string) $this->status)), ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)
            && ! in_array($shortPaymentStatus, $terminalOrSettled, true)
        )
            || ((float) $this->short_payment_amount > 0 && ! in_array($shortPaymentStatus, $terminalOrSettled, true))
            || in_array($shortPaymentStatus, ['FOR APPROVAL', 'APPROVED', 'PROCESSING', 'TO BE VERIFIED', 'RELEASED', 'FOR SHORT PAYMENT'], true);

        if (! $hasRecordFlag) {
            return false;
        }

        return ! $this->hasDestinationTransferShortPayment();
    }

    public function scopeWithoutActiveDestinationTransfer(Builder $query): Builder
    {
        return $query->whereNotExists(function ($sub) {
            $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                ->from('area_transfer_requests as active_atr')
                ->whereColumn('active_atr.lto_record_id', 'lto_records.id')
                ->where('active_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                ->whereNull('active_atr.return_accepted_at')
                ->whereNotExists(function ($newer) {
                    $newer->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from('area_transfer_requests as newer_atr')
                        ->whereColumn('newer_atr.lto_record_id', 'active_atr.lto_record_id')
                        ->where('newer_atr.status', AreaTransferRequest::STATUS_ACCEPTED)
                        ->whereColumn('newer_atr.id', '>', 'active_atr.id');
                });
        });
    }

    public function documentScopedForms(): \Illuminate\Support\Collection
    {
        return collect([
            $this->customerTransmittal,
            $this->orCrTransmittal,
            $this->physicalPlateTransmittal,
            $this->originalCrTransmittal,
        ])->filter(fn ($form) => $form instanceof CustomerTransmittal && $form->isDocumentScoped())
            ->unique('id')
            ->sortBy(fn (CustomerTransmittal $form) => $form->stepNumber())
            ->values();
    }

    public function usesDocumentScopedTransmittal(): bool
    {
        return ($this->customerTransmittal?->isDocumentScoped() ?? false)
            || ($this->originalCrTransmittal?->isDocumentScoped() ?? false);
    }

    public function hasDealerPlateOnlyReceipt(): bool
    {
        return $this->usesDocumentScopedTransmittal()
            && ($this->customerTransmittal?->isCncDestination() ?? false)
            && ($this->customerTransmittal?->includesDocument('or') ?? false);
    }

    public function originalCrConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_cr_confirmed_by');
    }

    public function bankTransmittalCompletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bank_transmittal_completed_by');
    }

    public function hasOriginalCrConfirmed(): bool
    {
        if ((bool) $this->has_original_cr) {
            return true;
        }

        if ($this->relationLoaded('paymentRequestItems')) {
            return $this->paymentRequestItems->contains(fn (PaymentRequestItem $item) => (bool) $item->has_original_cr);
        }

        return false;
    }

    public function hasBankTransmittalCompleted(): bool
    {
        return (bool) $this->has_original_cr && $this->bank_transmittal_completed_at !== null;
    }

    /** Return the signed CNC transmittal form (document-scoped or legacy financing), if any. */
    public function cncSignedTransmittal(): ?CustomerTransmittal
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->first(
                fn (CustomerTransmittal $form) => $form->isCncDestination()
                    && $form->includesDocument('original_cr')
                    && $form->isTransmitted()
            );
        }

        if ($this->customerTransmittal !== null
            && $this->customerTransmittal->isFinancing()
            && $this->customerTransmittal->isTransmitted()) {
            return $this->customerTransmittal;
        }

        if ($this->originalCrTransmittal !== null
            && $this->originalCrTransmittal->isCncDestination()
            && $this->originalCrTransmittal->isTransmitted()) {
            return $this->originalCrTransmittal;
        }

        return null;
    }

    /** True when Original CR is confirmed and transmitted to CNC via a signed financing transmittal. */
    public function hasOriginalCrTransmittedToCnc(): bool
    {
        return (bool) $this->has_original_cr && $this->cncSignedTransmittal() !== null;
    }

    /** True when the initial Dealer (Cash) transmittal has a signed scan uploaded. */
    public function hasTransmittedDealerForm(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination() && $form->isTransmitted()
            );
        }

        return $this->customerTransmittal !== null
            && $this->customerTransmittal->isCash()
            && $this->customerTransmittal->isTransmitted();
    }

    public function hasOrTransmittedToDealer(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination()
                    && $form->includesDocument('or')
                    && $form->isTransmitted()
            );
        }

        if (! $this->hasTransmittedDealerForm()) {
            return false;
        }

        $snapshot = $this->customerTransmittal?->vehicleSnapshot((int) $this->id) ?? [];

        return array_key_exists('official_receipt', $snapshot)
            ? filter_var($snapshot['official_receipt'], FILTER_VALIDATE_BOOLEAN)
            : $this->hasOfficialReceipt();
    }

    public function hasCrCopyTransmittedToDealer(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination()
                    && $form->includesDocument('cr_copy')
                    && $form->isTransmitted()
            );
        }

        if (! $this->hasTransmittedDealerForm()) {
            return false;
        }

        $snapshot = $this->customerTransmittal?->vehicleSnapshot((int) $this->id) ?? [];

        return array_key_exists('certificate_of_registration', $snapshot)
            ? filter_var($snapshot['certificate_of_registration'], FILTER_VALIDATE_BOOLEAN)
            : $this->hasCertificateOfRegistration();
    }

    public function hasPhysicalPlateTransmittedToDealer(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination()
                    && $form->includesDocumentFor('physical_plate', $this)
                    && $form->isTransmitted()
            );
        }

        if ($this->physicalPlateTransmittal !== null
            && ! $this->physicalPlateTransmittal->isCncDestination()
            && $this->physicalPlateTransmittal->isTransmitted()) {
            return true;
        }

        if (! (bool) $this->has_physical_plate) {
            return false;
        }

        return $this->hasTransmittedDealerForm() && $this->step1TransmittalIncludedPlate();
    }

    public function hasOrCrTransmittedToDealer(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination()
                    && $form->includesDocument('or')
                    && $form->isTransmitted()
            );
        }

        return $this->hasTransmittedDealerForm();
    }

    /** True when Original CR is confirmed and transmitted to Dealer (Cash, no outstanding balance). */
    public function hasOriginalCrTransmittedToDealer(): bool
    {
        if ((float) ($this->outstanding_balance ?? 0) > 0) {
            return false;
        }
        if ($this->usesDocumentScopedTransmittal()) {
            return (bool) $this->has_original_cr && $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination()
                    && $form->includesDocumentFor('original_cr', $this)
                    && $form->isTransmitted()
            );
        }

        return $this->hasTransmittedDealerForm()
            && (bool) $this->has_original_cr
            && $this->dealerReceiptRequiresCr();
    }

    private function hasSignedDealerOriginalCrFollowUp(): bool
    {
        if ((float) ($this->outstanding_balance ?? 0) > 0) {
            return false;
        }
        if ($this->physicalPlateTransmittal?->includesDocumentFor('original_cr', $this) && $this->physicalPlateTransmittal->isTransmitted()) {
            return true;
        }

        return $this->originalCrTransmittal !== null
            && ! $this->originalCrTransmittal->isCncDestination()
            && $this->originalCrTransmittal->includesDocumentFor('original_cr', $this)
            && $this->originalCrTransmittal->isTransmitted();
    }

    public function scopeWithPlannedDealerOriginalCr(Builder $query, bool $signed = false): Builder
    {
        return $query->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
            ->where(fn (Builder $form) => $form
                ->whereHas('customerTransmittal', fn (Builder $primary) => $primary->withPlannedOriginalCr($signed)
                    ->where('customer_transmittals.type', CustomerTransmittal::TYPE_CASH))
                ->orWhereHas('physicalPlateTransmittal', fn (Builder $plate) => $plate->withPlannedOriginalCr($signed)
                    ->where(fn (Builder $notMixed) => $notMixed
                        ->whereNull('customer_transmittals.document_plan->mixed_follow_up')
                        ->orWhere('customer_transmittals.document_plan->mixed_follow_up', false)))
                ->orWhereHas('originalCrTransmittal', fn (Builder $orig) => $orig->withPlannedOriginalCr($signed)
                    ->where('customer_transmittals.document_plan->destination', 'dealer')));
    }

    public function scopeWithSignedCncOriginalCr(Builder $query): Builder
    {
        return $query->where('lto_records.has_original_cr', true)
            ->withCncOriginalCrForm(signed: true);
    }

    public function scopeWithCncOriginalCrForm(Builder $query, bool $signed = false): Builder
    {
        $matches = function (Builder $form, string $type) use ($signed) {
            $form->where('customer_transmittals.type', $type)
                ->where(fn (Builder $plan) => $plan
                    ->whereNull('customer_transmittals.document_plan')
                    ->orWhere(fn (Builder $documents) => $documents->withPlannedOriginalCr()
                        ->where(fn (Builder $destination) => $destination
                            ->where('customer_transmittals.document_plan->destination', 'cnc')
                            ->orWhereNull('customer_transmittals.document_plan->destination'))));

            if ($signed) {
                $form->where('customer_transmittals.status', 'Transmitted')
                    ->whereNotNull('customer_transmittals.transmitted_at')
                    ->whereNotNull('customer_transmittals.path')
                    ->where('customer_transmittals.path', '!=', '');
            }
        };

        return $query->where(fn (Builder $route) => $route
            ->whereHas('customerTransmittal', fn (Builder $form) => $matches($form, CustomerTransmittal::TYPE_FINANCING))
            ->orWhereHas('originalCrTransmittal', fn (Builder $form) => $matches($form, CustomerTransmittal::TYPE_ORIGINAL_CR)));
    }

    public function scopeFinancingMethod(Builder $query): Builder
    {
        return $query->where(function (Builder $financing) {
            $financing->whereRaw("LOWER(TRIM(COALESCE(lto_records.transmittal_type, ''))) = 'financing'")
                ->orWhereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
                ->orWhere(function (Builder $company) {
                    $company->whereNotNull('lto_records.financing_company')
                        ->whereRaw("TRIM(lto_records.financing_company) <> ''")
                        ->whereRaw("UPPER(TRIM(lto_records.financing_company)) NOT IN ('N/A', 'NA', 'NONE', '-', 'CASH')");
                });
        });
    }

    /** OR and CR are uploaded, with a registration confirmation still pending. */
    public function isPartiallyRegistered(): bool
    {
        return ! $this->wasImportedClosed()
            && $this->registrationDocumentsComplete()
            && (! $this->has_original_cr || ! $this->has_physical_plate);
    }

    /** Whether the initial (Cash/Financing) customer transmittal included the physical plate. */
    public function step1TransmittalIncludedPlate(): bool
    {
        if (! $this->customer_transmittal_id) {
            return false;
        }

        $snapshotPlate = $this->customerTransmittal?->vehicleHasPhysicalPlate((int) $this->id);
        if ($snapshotPlate !== null) {
            return $snapshotPlate;
        }

        if ($this->customer_transmittal_includes_plate !== null) {
            return (bool) $this->customer_transmittal_includes_plate;
        }

        return (bool) $this->has_physical_plate;
    }

    public function requiresTwoTransmittals(): bool
    {
        return $this->customer_transmittal_id
            ? ! $this->step1TransmittalIncludedPlate()
            : ! (bool) $this->has_physical_plate;
    }

    /** True when the initial OR/CR transmittal has been transmitted without a physical plate. */
    public function hasPartialStep1Transmittal(): bool
    {
        return (bool) ($this->customerTransmittal?->isTransmitted() && ! $this->step1TransmittalIncludedPlate());
    }

    /** True when OR/CR was transmitted partially and the follow-up physical plate transmittal is not yet transmitted. */
    public function needsPhysicalPlateTransmittal(): bool
    {
        return $this->hasPartialStep1Transmittal()
            && ! ($this->physicalPlateTransmittal?->isTransmitted() ?? false);
    }

    /** True when the recipient of Step 1 has confirmed receipt (CNC Bank Transmittal or Dealer Step 1 receipt). */
    public function step1TransmittalConfirmed(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->customerTransmittal !== null && $this->transmittalReceiptConfirmed($this->customerTransmittal);
        }
        if ($this->customerTransmittal?->isFinancing()) {
            return $this->hasBankTransmittalCompleted();
        }

        return $this->dealerReceiptSaved();
    }

    /** True when ready to be placed on a TRANSMITTAL - Physical Plate form (Step 2 or 3). */
    public function isReadyForPhysicalPlateTransmittal(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return (bool) $this->has_physical_plate && $this->canPrepareDocumentFollowUp(CustomerTransmittal::TYPE_PHYSICAL_PLATE);
        }

        return $this->hasPartialStep1Transmittal()
            && $this->step1TransmittalConfirmed()
            && (bool) $this->has_physical_plate
            && $this->physical_plate_transmittal_id === null;
    }

    public function isReadyForOrCrTransmittal(): bool
    {
        if (! $this->usesDocumentScopedTransmittal()) {
            return false;
        }

        return $this->canPrepareDocumentFollowUp(CustomerTransmittal::TYPE_OR_CR);
    }

    public function pendingDocumentFollowUps(): array
    {
        $hasOutstanding = (float) ($this->outstanding_balance ?? 0) > 0;

        if (! $this->usesDocumentScopedTransmittal()) {
            if ($hasOutstanding && $this->original_cr_transmittal_id === null && ! ($this->customerTransmittal?->isFinancing() ?? false)) {
                return [
                    CustomerTransmittal::TYPE_ORIGINAL_CR => [
                        'step' => 1,
                        'destination' => 'cnc',
                        'documents' => ['original_cr'],
                        'independent' => true,
                    ],
                ];
            }

            return [];
        }

        $existingForms = $this->documentScopedForms();
        $dealerForms = $existingForms->reject(fn (CustomerTransmittal $form) => $form->isIndependentCnc());
        $coveredDocs = $existingForms
            ->flatMap(fn (CustomerTransmittal $form) => $form->documentsForRecord($this))
            ->unique()
            ->values()
            ->all();
        $nextDealerStep = ($dealerForms->max(fn (CustomerTransmittal $form) => $form->stepNumber()) ?? 0) + 1;

        $orCrPending = ! in_array('or', $coveredDocs, true) && ! in_array('cr_copy', $coveredDocs, true);
        $platePending = ! in_array('physical_plate', $coveredDocs, true) && $this->physical_plate_transmittal_id === null;
        $crPending = ! in_array('original_cr', $coveredDocs, true) && $this->original_cr_transmittal_id === null;

        $plans = [];
        if ($hasOutstanding && $crPending) {
            // CNC (Original CR) is independent and no longer part of a step-by-step Dealer sequence.
            $plans[CustomerTransmittal::TYPE_ORIGINAL_CR] = [
                'step' => 1,
                'destination' => 'cnc',
                'documents' => ['original_cr'],
                'independent' => true,
            ];
        }

        // If Dealer Step 1 has not been created yet (only independent CNC exists), Dealer starts via normal Step 1 flow.
        if ($this->customer_transmittal_id === null) {
            return $plans;
        }

        // Legacy: CNC was prioritized in customer_transmittal_id, so Dealer still needs OR/CR (+ Plate).
        if ($orCrPending) {
            if ($platePending && $this->has_physical_plate) {
                $plans[CustomerTransmittal::TYPE_PHYSICAL_PLATE] = [
                    'step' => $nextDealerStep,
                    'destination' => 'dealer',
                    'documents' => ['or', 'cr_copy', 'physical_plate'],
                ];

                return $plans;
            }

            $plans[CustomerTransmittal::TYPE_OR_CR] = [
                'step' => $nextDealerStep,
                'destination' => 'dealer',
                'documents' => ['or', 'cr_copy'],
            ];
            if ($platePending) {
                $plans[CustomerTransmittal::TYPE_PHYSICAL_PLATE] = [
                    'step' => $nextDealerStep + 1,
                    'destination' => 'dealer',
                    'documents' => ['physical_plate'],
                ];
            }

            return $plans;
        }

        // Financing vehicles only have Physical Plate left on the Dealer track (CNC Original CR is independent above).
        if ($hasOutstanding) {
            if ($platePending) {
                $plans[CustomerTransmittal::TYPE_PHYSICAL_PLATE] = [
                    'step' => $nextDealerStep,
                    'destination' => 'dealer',
                    'documents' => ['physical_plate'],
                ];
            }

            return $plans;
        }

        // Cash / zero balance (Dealer only):
        if ($platePending && $crPending) {
            if ($this->has_original_cr && $this->has_physical_plate) {
                $plans[CustomerTransmittal::TYPE_PHYSICAL_PLATE] = [
                    'step' => $nextDealerStep,
                    'destination' => 'dealer',
                    'documents' => ['original_cr', 'physical_plate'],
                ];

                return $plans;
            }

            $originalFirst = $this->has_original_cr && ! $this->has_physical_plate;

            $plans[CustomerTransmittal::TYPE_PHYSICAL_PLATE] = [
                'step' => $originalFirst ? $nextDealerStep + 1 : $nextDealerStep,
                'destination' => 'dealer',
                'documents' => ['physical_plate'],
                'can_be_step_two' => $nextDealerStep === 2,
            ];
            $plans[CustomerTransmittal::TYPE_ORIGINAL_CR] = [
                'step' => $originalFirst ? $nextDealerStep : $nextDealerStep + 1,
                'destination' => 'dealer',
                'documents' => ['original_cr'],
                'can_be_step_two' => $nextDealerStep === 2,
            ];

            return $plans;
        }

        if ($platePending) {
            $plans[CustomerTransmittal::TYPE_PHYSICAL_PLATE] = [
                'step' => $nextDealerStep,
                'destination' => 'dealer',
                'documents' => ['physical_plate'],
            ];

            return $plans;
        }

        if ($crPending) {
            $plans[CustomerTransmittal::TYPE_ORIGINAL_CR] = [
                'step' => $nextDealerStep,
                'destination' => 'dealer',
                'documents' => ['original_cr'],
            ];
        }

        return $plans;
    }

    /** Resolve the actual plan (including flexible Step 2 priority) when preparing a follow-up type. */
    public function resolvePendingFollowUpPlan(string $type): ?array
    {
        $plans = $this->pendingDocumentFollowUps();
        $plan = $plans[$type] ?? null;
        if ($plan === null) {
            return null;
        }

        $effectiveStep = ! empty($plan['can_be_step_two']) ? 2 : $plan['step'];
        $resolved = [
            'step' => $effectiveStep,
            'destination' => $plan['destination'],
            'documents' => $plan['documents'],
        ];
        if (! empty($plan['independent'])) {
            $resolved['independent'] = true;
        }

        return $resolved;
    }

    /**
     * Return every follow-up plan currently ready to prepare for a vehicle,
     * keyed by transmittal type (`or_cr`, `physical_plate`, `original_cr`).
     *
     * @return array<string, array{step: int, destination: string, documents: array<int, string>, independent?: bool}>
     */
    public function readyDocumentFollowUpPlans(): array
    {
        $ready = [];
        foreach (array_keys($this->pendingDocumentFollowUps()) as $type) {
            $isReady = match ($type) {
                CustomerTransmittal::TYPE_OR_CR => $this->isReadyForOrCrTransmittal(),
                CustomerTransmittal::TYPE_ORIGINAL_CR => $this->isReadyForOriginalCrTransmittal(),
                CustomerTransmittal::TYPE_PHYSICAL_PLATE => $this->usesDocumentScopedTransmittal() && $this->isReadyForPhysicalPlateTransmittal(),
                default => false,
            };
            if (! $isReady) {
                continue;
            }
            $resolved = $this->resolvePendingFollowUpPlan($type);
            if ($resolved !== null) {
                $ready[$type] = $resolved;
            }
        }

        return $ready;
    }

    public function transmittalReceiptConfirmed(CustomerTransmittal $form): bool
    {
        if (! $form->isTransmitted()) {
            return false;
        }
        if ($form->isCncDestination()) {
            return $this->hasBankTransmittalCompleted();
        }
        if ($form->isDocumentScoped()) {
            return app(\App\Services\DealerReceivingStage::class)->formConfirmed($this, $form);
        }
        if ($form->isPhysicalPlate() || $form->includesDocument('physical_plate')) {
            return $this->dealerReceiptComplete();
        }

        return $this->dealerOrCrReceiptComplete();
    }

    public function documentFollowUpBlocker(string $document, int $step): ?string
    {
        // Document-scoped transmittals are independent and no longer locked behind a step-by-step sequence.
        return null;
    }

    public function hasLaterPreparedTransmittal(int $step, ?CustomerTransmittal $form = null): bool
    {
        if ($form?->isDocumentScoped()) {
            return false;
        }

        return collect([
            $this->orCrTransmittal,
            $this->physicalPlateTransmittal,
            $this->originalCrTransmittal,
        ])->contains(fn ($candidate) => $candidate instanceof CustomerTransmittal
            && ! $candidate->isDocumentScoped()
            && $candidate->stepNumber() > $step);
    }

    public function canConfirmCncTransmittalReceipt(): bool
    {
        return $this->hasOriginalCrTransmittedToCnc();
    }

    private function canPrepareDocumentFollowUp(string $document): bool
    {
        $plan = $this->resolvePendingFollowUpPlan($document);

        return $plan !== null && $this->documentFollowUpBlocker($document, $plan['step']) === null;
    }

    public function isReadyForOriginalCrTransmittal(): bool
    {
        if (! (bool) $this->has_original_cr) {
            return false;
        }
        if ((float) ($this->outstanding_balance ?? 0) > 0) {
            return $this->original_cr_transmittal_id === null
                && ! ($this->customerTransmittal?->isFinancing() ?? false);
        }

        return $this->canPrepareDocumentFollowUp(CustomerTransmittal::TYPE_ORIGINAL_CR);
    }

    /** True when the physical plate is confirmed AND covered by a signed/transmitted transmittal. */
    public function hasPhysicalPlateTransmitted(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => $form->includesDocumentFor('physical_plate', $this) && $form->isTransmitted()
            );
        }

        if ((bool) ($this->physicalPlateTransmittal?->isTransmitted() ?? false)) {
            return true;
        }

        if (! (bool) $this->has_physical_plate) {
            return false;
        }

        if (! $this->customerTransmittal?->isTransmitted()) {
            return false;
        }

        return $this->step1TransmittalIncludedPlate();
    }

    /** Dealers may mark Physical Plate as received only after it is confirmed and transmitted. */
    public function canDealerReceivePhysicalPlate(): bool
    {
        return $this->hasPhysicalPlateTransmitted();
    }

    /** True when Step 1 OR/CR receipt was already saved and Step 2 physical plate transmittal is now transmitted. */
    public function canConfirmFollowUpPhysicalPlateReceipt(): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return $this->physicalPlateTransmittal !== null
                && $this->documentFollowUpBlocker(CustomerTransmittal::TYPE_PHYSICAL_PLATE, $this->physicalPlateTransmittal->stepNumber()) === null
                && $this->dealer_received_plate_at === null
                && $this->canDealerReceivePhysicalPlate();
        }

        return ($this->hasDealerPlateOnlyReceipt() || $this->dealerReceiptSaved())
            && $this->dealer_received_plate_at === null
            && $this->hasPartialStep1Transmittal()
            && $this->canDealerReceivePhysicalPlate();
    }

    /** True when OR and CR are uploaded with no unsettled short payment blocking transmittal. */
    public function isReadyForTransmittal(): bool
    {
        if (! $this->registrationDocumentsComplete()) {
            return false;
        }

        return ! $this->hasBlockingShortPayment();
    }

    /** True when OR, CR Copy, Physical Plate, and Original CR are all confirmed and transmitted by LTO. */
    public function hasAllLtoDocumentsTransmitted(): bool
    {
        if ($this->hasActiveDestinationTransfer()) {
            return $this->hasAllTransferredDocumentsTransmitted();
        }

        if (! $this->registrationRequirementsComplete()) {
            return false;
        }

        if ($this->usesDocumentScopedTransmittal()) {
            $hasOriginalCrSent = (float) ($this->outstanding_balance ?? 0) > 0
                ? $this->hasOriginalCrTransmittedToCnc()
                : $this->hasOriginalCrTransmittedToDealer();

            return ($this->hasDealerPlateOnlyReceipt() || $this->hasOrCrTransmittedToDealer())
                && $this->hasPhysicalPlateTransmitted()
                && $hasOriginalCrSent;
        }

        if (! $this->hasPhysicalPlateTransmitted()) {
            return false;
        }

        if ((float) ($this->outstanding_balance ?? 0) > 0) {
            // An outstanding balance changes the dealer checklist: OR and
            // physical plate are required, while CR may remain pending. The
            // CNC original-CR gate applies only to financing transmittals.
            $isFinancing = $this->customerTransmittal?->isFinancing()
                || strtolower(trim((string) $this->transmittal_type)) === 'financing';

            return $isFinancing
                ? $this->hasOriginalCrTransmittedToCnc()
                : ($this->customerTransmittal?->isTransmitted() ?? false);
        }

        return $this->customerTransmittal?->isTransmitted() ?? false;
    }

    /** Resolve transmittal completion for the viewer (CNC tracks signed Original CR to CNC + Bank confirmation; others require all registration documents confirmed and transmitted). */
    public function hasCompletedTransmittal(?User $user = null): bool
    {
        if ($user?->isCNC()) {
            return $this->hasOriginalCrTransmittedToCnc() && $this->hasBankTransmittalCompleted();
        }

        if ($this->isDestinationReturnedTransferViewer($user)) {
            return $this->hasAllTransferredDocumentsTransmitted();
        }

        // Imported closed vehicles already carry their registration documents
        // outside the payment-request workflow. Once the dealer has completed
        // the receipt checklist, that handoff is complete even when the newer
        // Original CR confirmation flag was not populated on the imported row.
        if ($user?->isDealerPortalViewer()
            && $this->wasImportedClosed()
            && $this->dealerReceiptComplete()
            && $this->hasTransmittedDealerForm()
            && $this->hasPhysicalPlateTransmitted()) {
            return true;
        }

        if (! $this->hasAllLtoDocumentsTransmitted()) {
            return false;
        }

        if ($this->hasActiveDestinationTransfer()) {
            return ! $user?->isDealerPortalViewer();
        }

        if ($user?->isDealerPortalViewer() && (float) $this->outstanding_balance > 0) {
            return $this->dealerReceiptComplete();
        }

        if ($this->usesDocumentScopedTransmittal()) {
            return $this->dealerReceiptComplete()
                && ((float) ($this->outstanding_balance ?? 0) <= 0 || $this->hasBankTransmittalCompleted());
        }

        if ($this->customerTransmittal?->isFinancing()) {
            return $this->hasBankTransmittalCompleted();
        }

        return $this->dealerReceiptComplete()
            && ((float) ($this->outstanding_balance ?? 0) <= 0 || $this->hasBankTransmittalCompleted());
    }

    /**
     * Resolve the vehicle's transmittal status for the given viewer.
     * - Returns null for LTO users when registration requirements are complete and no transmittal form has been prepared yet
     *   (so LTO sees Completed Registration until a transmittal is prepared).
     * - Returns Pending Transmittal (LTO) when registration is partial, when a non-LTO viewer sees an unprepared registration,
     *   when a transmittal form is prepared without a signed scan, or when the next step is back with LTO.
     * - Returns Pending Transmittal (Dealer) / Pending Transmittal (CNC) once LTO uploads the signed scan for that destination.
     * - Returns Transmitted (Completed Transmittal) once both LTO transmittal and the chosen destination side are complete.
     */
    public function customerTransmittalStatus(?User $user = null): ?string
    {
        if (! $this->isReadyForTransmittal()) {
            return null;
        }

        if ($this->hasActiveDestinationTransfer()) {
            if ($user?->isDealerPortalViewer()) {
                $hasSignedReturn = $this->activeTransferReturnForms()
                    ->contains(fn (CustomerTransmittal $form) => $form->isTransmitted());

                return $hasSignedReturn ? LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO : null;
            }
            if ($this->hasAllTransferredDocumentsTransmitted()) {
                return 'Transmitted';
            }
            if ($this->activeTransferReturnForms()->isNotEmpty()) {
                return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
            }
            if ($user?->isLtoUser() && $this->registrationRequirementsComplete()) {
                return null;
            }

            return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($this->isDestinationReturnedTransferViewer($user)) {
            return $this->hasAllTransferredDocumentsTransmitted()
                ? 'Transmitted'
                : LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if (! $this->customer_transmittal_id) {
            if ($this->original_cr_transmittal_id !== null) {
                if ($user?->isCNC()) {
                    if ($this->hasOriginalCrTransmittedToCnc()) {
                        return $this->hasBankTransmittalCompleted()
                            ? 'Transmitted'
                            : LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC;
                    }

                    return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
                }

                return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
            }

            if ($user?->isLtoUser() && $this->registrationRequirementsComplete()) {
                return null;
            }

            return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($user?->isCNC() && $this->original_cr_transmittal_id !== null && $this->originalCrTransmittal?->isIndependentCnc()) {
            if ($this->hasOriginalCrTransmittedToCnc()) {
                return $this->hasBankTransmittalCompleted()
                    ? 'Transmitted'
                    : LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC;
            }

            return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        $transmittal = $this->customerTransmittal;
        if (! $transmittal || ! $transmittal->isTransmitted()) {
            return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($this->hasCompletedTransmittal($user)) {
            return 'Transmitted';
        }

        if ($this->usesDocumentScopedTransmittal()) {
            $dealerPending = $this->documentScopedForms()->contains(
                fn (CustomerTransmittal $form) => ! $form->isCncDestination()
                    && $form->isTransmitted()
                    && ! $this->transmittalReceiptConfirmed($form)
            );
            $cncPending = ! $user?->isDealerPortalViewer()
                && $this->hasOriginalCrTransmittedToCnc() && ! $this->hasBankTransmittalCompleted();

            if ($cncPending && ($user?->isCNC() || ! $dealerPending)) {
                return LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC;
            }

            return $dealerPending ? LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER : LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($transmittal->isFinancing()) {
            return $this->hasBankTransmittalCompleted()
                ? LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO
                : LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC;
        }

        if ($this->needsPhysicalPlateTransmittal() && $this->dealerReceiptSaved()) {
            return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($this->hasPhysicalPlateTransmitted() && $this->dealerReceiptComplete()) {
            return LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        return LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER;
    }

    public function dealerReceiptUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dealer_receipt_updated_by');
    }

    public function dealerReceivedBy(): string
    {
        return strtolower(trim((string) ($this->dealer_received_by ?? self::RECEIVED_BY_CUSTOMER))) ?: self::RECEIVED_BY_CUSTOMER;
    }

    public function isReceivedByRepresentative(): bool
    {
        return $this->dealerReceivedBy() === self::RECEIVED_BY_REPRESENTATIVE;
    }

    /**
     * @return array<int, string>
     */
    public function requiredReceiptDocumentTypes(): array
    {
        if ($this->isReceivedByRepresentative()) {
            return [
                DealerReceiptDocument::SIGNED_RECEIPT,
                DealerReceiptDocument::AUTHORIZATION_LETTER,
            ];
        }

        return [
            DealerReceiptDocument::SIGNED_RECEIPT,
        ];
    }

    public function hasRequiredReceiptDocuments(): bool
    {
        $docs = $this->relationLoaded('dealerReceiptDocuments')
            ? $this->dealerReceiptDocuments
            : $this->dealerReceiptDocuments()->get(['document_type']);
        $uploaded = $docs->pluck('document_type')->all();

        foreach ($this->requiredReceiptDocumentTypes() as $type) {
            if (! in_array($type, $uploaded, true)) {
                return false;
            }
        }

        return true;
    }

    public function dealerReceiptRequiresCr(bool $includeFollowUp = true): bool
    {
        if ($this->usesDocumentScopedTransmittal()) {
            return ($this->customerTransmittal?->isCash() && ($this->customerTransmittal?->includesDocumentFor('original_cr', $this) ?? false))
                || ($includeFollowUp && $this->hasSignedDealerOriginalCrFollowUp());
        }

        return (float) $this->outstanding_balance <= 0;
    }

    public function dealerCrReminderMessage(?bool $photocopy = null): string
    {
        return ($photocopy ?? ! $this->dealerReceiptRequiresCr())
            ? 'Reminder: Please ensure to only issue a photocopy of the Certificate of Registration.'
            : 'Reminder: Please ensure to provide a copy of the Certificate of Registration';
    }

    public function dealerCrAcknowledgment(): ?array
    {
        if ($this->dealer_cr_acknowledged_at === null) {
            return null;
        }

        return [
            'user_id' => $this->dealer_cr_acknowledged_by,
            'user_name' => $this->dealer_cr_acknowledged_name,
            'acknowledged_at' => $this->dealer_cr_acknowledged_at->copy()->timezone('Asia/Manila')->format('M d, Y g:i A'),
            'photocopy' => $this->dealer_cr_acknowledged_photocopy,
            'message' => $this->dealerCrReminderMessage($this->dealer_cr_acknowledged_photocopy),
        ];
    }

    public function dealerReceiptRequiredItemCount(): int
    {
        if ($this->hasDealerPlateOnlyReceipt()) {
            return 1;
        }

        return $this->dealerReceiptRequiresCr() ? 3 : 2;
    }

    public function dealerReceiptItemsComplete(): bool
    {
        return ($this->hasDealerPlateOnlyReceipt() || $this->dealer_received_or_at !== null)
            && $this->dealer_received_plate_at !== null
            && (! $this->dealerReceiptRequiresCr() || $this->dealer_received_cr_at !== null);
    }

    public function dealerReceiptComplete(): bool
    {
        $hasTimestamps = $this->dealerReceiptItemsComplete()
            && ($this->dealer_receipt_saved_at !== null || $this->dealer_receipt_completed_at !== null);

        if (! $hasTimestamps) {
            return false;
        }

        if ($this->isReceivedByRepresentative()) {
            $docs = $this->relationLoaded('dealerReceiptDocuments')
                ? $this->dealerReceiptDocuments
                : $this->dealerReceiptDocuments()->get(['document_type']);

            return $docs->contains('document_type', $this->hasDealerPlateOnlyReceipt()
                ? DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER : DealerReceiptDocument::AUTHORIZATION_LETTER);
        }

        return true;
    }

    public function dealerReceiptSaved(): bool
    {
        return $this->dealer_receipt_saved_at !== null;
    }

    public function dealerOrCrReceiptComplete(): bool
    {
        return $this->hasPartialStep1Transmittal()
            && $this->dealerReceiptSaved()
            && $this->dealer_received_or_at !== null
            && (! $this->dealerReceiptRequiresCr(includeFollowUp: false) || $this->dealer_received_cr_at !== null)
            && (! $this->isReceivedByRepresentative()
                || $this->dealerReceiptDocuments->contains('document_type', DealerReceiptDocument::AUTHORIZATION_LETTER));
    }

    public function dealerReceiptPartiallyComplete(): bool
    {
        return $this->dealerOrCrReceiptComplete()
            && ! (bool) $this->has_physical_plate
            && ! $this->dealerReceiptComplete();
    }

    public function scopeWithDealerReceiptComplete(Builder $query): Builder
    {
        return $query->where(fn (Builder $or) => $or->whereNotNull('lto_records.dealer_received_or_at')
            ->orWhereHas('customerTransmittal', fn (Builder $form) => $form
                ->whereNotNull('document_plan')->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING)
                ->whereJsonContains('customer_transmittals.document_plan->documents', 'or')))
            ->whereNotNull('lto_records.dealer_received_plate_at')
            ->where(function (Builder $saved) {
                $saved->whereNotNull('lto_records.dealer_receipt_saved_at')
                    ->orWhereNotNull('lto_records.dealer_receipt_completed_at');
            })
            ->where(fn (Builder $receipt) => $this->applyDealerOriginalCrReceipt($receipt))
            ->where(function (Builder $builder) {
                $builder->where(function (Builder $customerQuery) {
                    $customerQuery->whereNull('lto_records.dealer_received_by')
                        ->orWhereRaw("LOWER(TRIM(lto_records.dealer_received_by)) != 'representative'");
                })->orWhere(function (Builder $repQuery) {
                    $repQuery->whereRaw("LOWER(TRIM(lto_records.dealer_received_by)) = 'representative'")
                        ->where(fn (Builder $proof) => $proof
                            ->where(fn (Builder $plate) => $plate->whereHas('customerTransmittal', fn (Builder $form) => $form
                                ->whereNotNull('document_plan')->where('type', CustomerTransmittal::TYPE_FINANCING))
                                ->whereHas('dealerReceiptDocuments', fn (Builder $docs) => $docs->whereIn('document_type', [
                                    DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER,
                                    DealerReceiptDocument::AUTHORIZATION_LETTER,
                                ])))
                            ->orWhere(fn (Builder $primary) => $primary->whereDoesntHave('customerTransmittal', fn (Builder $form) => $form
                                ->whereNotNull('document_plan')->where('type', CustomerTransmittal::TYPE_FINANCING))
                                ->whereHas('dealerReceiptDocuments', fn (Builder $docs) => $docs->where('document_type', DealerReceiptDocument::AUTHORIZATION_LETTER))));
                });
            });
    }

    public function scopeWithDealerOrCrReceiptComplete(Builder $query): Builder
    {
        return $query->whereNotNull('lto_records.dealer_received_or_at')
            ->whereNotNull('lto_records.dealer_receipt_saved_at')
            ->where(fn (Builder $receipt) => $this->applyDealerOriginalCrReceipt($receipt, includeFollowUp: false))
            ->where(function (Builder $recipient) {
                $recipient->whereNull('lto_records.dealer_received_by')
                    ->orWhereRaw("LOWER(TRIM(lto_records.dealer_received_by)) != 'representative'")
                    ->orWhereHas('dealerReceiptDocuments', fn (Builder $documents) => $documents
                        ->where('document_type', DealerReceiptDocument::AUTHORIZATION_LETTER));
            });
    }

    private function applyDealerOriginalCrReceipt(Builder $query, bool $includeFollowUp = true): void
    {
        // A mixed Dealer form lists Original CR for its zero-balance vehicles.
        $query->whereNotNull('lto_records.dealer_received_cr_at')
            ->orWhereRaw('COALESCE(lto_records.outstanding_balance, 0) > 0')
            ->orWhere(fn (Builder $scoped) => $scoped->whereHas('customerTransmittal', fn (Builder $form) => $form->whereNotNull('document_plan')
                ->where(fn (Builder $documents) => $documents->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING)
                    ->orWhereJsonDoesntContain('document_plan->documents', 'original_cr')))
                ->when($includeFollowUp, fn (Builder $form) => $form
                    ->whereDoesntHave('physicalPlateTransmittal', fn (Builder $plate) => $plate->withPlannedOriginalCr(signed: true)
                        ->where(fn (Builder $notMixed) => $notMixed
                            ->whereNull('customer_transmittals.document_plan->mixed_follow_up')
                            ->orWhere('customer_transmittals.document_plan->mixed_follow_up', false)))
                    ->whereDoesntHave('originalCrTransmittal', fn (Builder $orig) => $orig->withPlannedOriginalCr(signed: true)
                        ->where('customer_transmittals.document_plan->destination', 'dealer'))));
    }

    public function wasImportedClosed(): bool
    {
        return $this->imported_closed_at !== null;
    }

    public function importedRegistrationDocumentsComplete(): bool
    {
        if (! $this->wasImportedClosed()) {
            return false;
        }

        $documents = $this->relationLoaded('importedRegistrationDocuments')
            ? $this->importedRegistrationDocuments
            : $this->importedRegistrationDocuments()->get();

        return collect(array_keys(ImportedRegistrationDocument::TYPES))
            ->every(fn (string $type) => $documents->contains('document_type', $type));
    }

    public function paymentRequests(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRequest::class, 'payment_request_items')
            ->withPivot(['amount', 'item_description'])
            ->withTimestamps();
    }

    public function registrationRequirementsComplete(): bool
    {
        return $this->registrationDocumentsComplete()
            && (bool) $this->has_physical_plate
            && ((bool) $this->has_original_cr
                || ($this->wasImportedClosed() && $this->importedRegistrationDocumentsComplete()));
    }

    public function registrationDocumentsComplete(): bool
    {
        if ($this->wasImportedClosed()) {
            return $this->importedRegistrationDocumentsComplete();
        }

        if ($this->relationLoaded('paymentRequestItems')) {
            $loadedItems = $this->paymentRequestItems;
            $allItemsHydrated = $loadedItems->every(
                fn (PaymentRequestItem $item): bool => $item->relationLoaded('paymentRequest') && $item->relationLoaded('registrationDocuments')
            );
            if ($allItemsHydrated) {
                $latestRegistrationItem = $loadedItems
                    ->filter(function (PaymentRequestItem $item): bool {
                        $rfp = $item->paymentRequest;

                        return $rfp !== null
                            && $rfp->request_type === LtoRequestWorkflow::REGISTRATION
                            && ! in_array($rfp->status, ['Cancelled', 'Rejected'], true);
                    })
                    ->sortByDesc(fn (PaymentRequestItem $item): int => (int) ($item->paymentRequest?->id ?? 0))
                    ->first();

                return (bool) $latestRegistrationItem?->registrationDocumentsComplete();
            }
        }

        $this->loadMissing('paymentRequests.items.registrationDocuments');
        $registration = $this->paymentRequests->sortByDesc('id')->first(fn (PaymentRequest $request) => $request->request_type === LtoRequestWorkflow::REGISTRATION
            && ! in_array($request->status, ['Cancelled', 'Rejected'], true));

        if (! $registration) {
            if ($this->relationLoaded('paymentRequestItems')) {
                $hasAnyRegistrationItem = $this->paymentRequestItems->contains(function (PaymentRequestItem $item): bool {
                    $rfp = $item->relationLoaded('paymentRequest') ? $item->paymentRequest : null;

                    return $rfp && $rfp->request_type === LtoRequestWorkflow::REGISTRATION
                        && ! in_array($rfp->status, ['Cancelled', 'Rejected'], true);
                });
                if (! $hasAnyRegistrationItem) {
                    return false;
                }
            }

            $registration = PaymentRequest::query()
                ->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->whereHas('items', fn ($items) => $items->where('lto_record_id', $this->id))
                ->with(['items' => fn ($q) => $q->where('lto_record_id', $this->id)->with('registrationDocuments')])
                ->latest('id')
                ->first();
        }

        return (bool) $registration?->items->first(fn (PaymentRequestItem $item) => (int) $item->lto_record_id === (int) $this->id)?->registrationDocumentsComplete();
    }

    public function scopeWithRegistrationDocuments(Builder $query): Builder
    {
        $latestRegistration = PaymentRequest::query()->select('payment_requests.id')
            ->where('request_type', LtoRequestWorkflow::REGISTRATION)->whereNotIn('status', ['Cancelled', 'Rejected'])
            ->whereHas('items', fn (Builder $items) => $items->whereColumn('lto_record_id', 'lto_records.id'))
            ->orderByDesc('payment_requests.id')->limit(1);

        return $query->where(fn (Builder $documents) => $documents
            ->where(fn (Builder $imported) => $imported->whereNotNull('imported_closed_at')
                ->whereHas('importedRegistrationDocuments', fn (Builder $docs) => $docs->where('document_type', 'official_receipt'))
                ->whereHas('importedRegistrationDocuments', fn (Builder $docs) => $docs->where('document_type', 'certificate_of_registration')))
            ->orWhere(fn (Builder $requested) => $requested->whereNull('imported_closed_at')
                ->whereHas('paymentRequestItems', fn (Builder $item) => $item
                    ->where('payment_request_id', $latestRegistration)
                    ->whereNull('registration_correction_requested_at')
                    ->whereHas('paymentRequest', fn (Builder $request) => $request
                        ->where('request_type', LtoRequestWorkflow::REGISTRATION)->whereNotIn('status', ['Cancelled', 'Rejected']))
                    ->whereHas('registrationDocuments', fn (Builder $docs) => $docs->where('document_type', 'official_receipt'))
                    ->whereHas('registrationDocuments', fn (Builder $docs) => $docs->where('document_type', 'certificate_of_registration')))));
    }

    public function scopeWithRegistrationRequirements(Builder $query): Builder
    {
        return $query->withRegistrationDocuments()
            ->where('lto_records.has_physical_plate', true)
            ->where(fn (Builder $originalCr) => $originalCr
                ->where('lto_records.has_original_cr', true)
                ->orWhereNotNull('lto_records.imported_closed_at'));
    }

    public function latestPaymentRequest(): ?PaymentRequest
    {
        $rfp = $this->relationLoaded('paymentRequests')
            ? $this->paymentRequests->sortByDesc('id')->first()
            : $this->paymentRequests()->latest('payment_requests.id')->first();

        if (! $rfp && $this->rfp_series_payment_resolved) {
            return $this->rfp_series_payment_request;
        }

        if (! $rfp && $this->request_series_code) {
            $authUser = Auth::user();
            $rfp = app(LtoRequestWorkflow::class)->visibleRequests($authUser instanceof User ? $authUser : null)
                ->where('request_series_code', $this->request_series_code)->latest('id')->first();
        }

        return $rfp;
    }

    public function latestSubmittedRegistrationRfp(): ?PaymentRequest
    {
        if ($this->relationLoaded('paymentRequests')) {
            $registration = $this->paymentRequests->sortByDesc('id')->first(function (PaymentRequest $request) {
                return $request->request_type === LtoRequestWorkflow::REGISTRATION
                    && ! in_array($request->status, ['Cancelled', 'Rejected'], true);
            });
        } else {
            $registration = $this->paymentRequests()
                ->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->latest('payment_requests.id')
                ->first();
        }

        if (! $registration && filled($this->request_series_code)) {
            $registration = PaymentRequest::query()
                ->where('request_series_code', $this->request_series_code)
                ->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->whereNotIn('status', ['Cancelled', 'Rejected'])
                ->first();
        }

        return $registration;
    }

    /** True when the vehicle already has an active or completed Registration RFP (or was imported closed/registered). */
    public function hasSubmittedRegistrationRfp(): bool
    {
        if (strtolower((string) $this->yana_status) === 'registered'
            || in_array(strtolower((string) $this->status), ['closed', 'completed', 'registered'], true)
            || $this->wasImportedClosed()) {
            return true;
        }

        return $this->latestSubmittedRegistrationRfp() !== null;
    }

    public function hasOngoingRegistrationRfp(): bool
    {
        if (strtolower((string) $this->yana_status) === 'registered' || in_array(strtolower((string) $this->status), ['closed', 'completed', 'registered'], true)) {
            return false;
        }

        $registration = $this->latestSubmittedRegistrationRfp();
        if (! $registration) {
            return false;
        }

        return ! in_array($registration->status, ['Closed', 'Completed', 'Registered', 'Finished'], true);
    }

    public function transferRequests(): HasMany
    {
        return $this->hasMany(AreaTransferRequest::class, 'lto_record_id');
    }

    /** Only units whose registration has not started and that have no unresolved transfer may change processing areas. */
    public function scopeUnprocessedForTransfer(Builder $query, bool $allowRejected = false): Builder
    {
        $query = $allowRejected
            ? $query
                ->where(function (Builder $status) {
                    $status->whereNull('lto_records.transfer_status')
                        ->orWhereNotIn('lto_records.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL]);
                })
                ->whereDoesntHave('activeTransferRequest')
                ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests
                    ->where(fn (Builder $pending) => $pending
                        ->whereIn('payment_requests.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED])
                        ->orWhereHas('activeTransferRequest')
                        ->orWhereHas('latestTransferRequest', fn (Builder $attempt) => $attempt->where('status', AreaTransferRequest::STATUS_REJECTED))))
            : $query->withoutPendingTransfer();

        return $query
            ->whereIn(DB::raw('UPPER(TRIM(lto_records.status))'), ['ENCODED', 'FOR REQUEST', 'RELEASED'])
            ->whereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.yana_status, '')))"), ['', 'FOR REQUEST'])
            ->whereIn(DB::raw("UPPER(TRIM(COALESCE(lto_records.short_payment_status, '')))"), ['', 'NONE'])
            ->whereNull('lto_records.imported_closed_at')
            ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests
                ->whereNotIn(DB::raw("UPPER(TRIM(COALESCE(payment_requests.status, '')))"), ['CANCELLED', 'REJECTED']));
    }

    public function isUnprocessedForTransfer(bool $allowRejected = false): bool
    {
        if (! $allowRejected && $this->rfp_unprocessed_for_transfer !== null) {
            return $this->rfp_unprocessed_for_transfer;
        }

        return $this->newQuery()->unprocessedForTransfer($allowRejected)->whereKey($this->getKey())->exists();
    }

    public function isAwaitingTransfer(): bool
    {
        if (in_array($this->transfer_status, [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED], true)) {
            return true;
        }

        if ($this->relationLoaded('activeTransferRequest')) {
            if ($this->activeTransferRequest !== null) {
                return true;
            }
        } elseif ($this->activeTransferRequest()->exists()) {
            return true;
        }

        if ($this->latestTransferRequest?->isRejected()) {
            return true;
        }

        if ($this->relationLoaded('paymentRequests')) {
            return $this->paymentRequests->contains(function (PaymentRequest $rfp) {
                return in_array($rfp->transfer_status, [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED], true)
                    || ($rfp->relationLoaded('activeTransferRequest')
                        ? $rfp->activeTransferRequest !== null
                        : $rfp->activeTransferRequest()->exists())
                    || $rfp->latestTransferRequest?->isRejected();
            });
        }

        return $this->paymentRequests()->where(fn (Builder $requests) => $requests
            ->whereIn('payment_requests.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED])
            ->orWhereHas('activeTransferRequest')
            ->orWhereHas('latestTransferRequest', fn (Builder $transfer) => $transfer->where('status', AreaTransferRequest::STATUS_REJECTED))
        )->exists();
    }

    /** The current review or rejected attempt that must be resolved before creating an RFP. */
    public function unresolvedTransferRequest(): ?AreaTransferRequest
    {
        $own = collect([$this->activeTransferRequest, $this->latestTransferRequest])
            ->filter(fn ($transfer) => $transfer && ($transfer->isAwaitingApproval() || $transfer->isRejected()));
        $linked = $this->paymentRequests->map(fn (PaymentRequest $rfp) => $rfp->ownUnresolvedTransferRequest());

        return $own->merge($linked)->filter()->sortByDesc('id')->first();
    }

    /** Pending vehicles shown by both the dashboard card and the transfer table filter. */
    public function scopeAwaitingTransfer(Builder $query): Builder
    {
        return $query->where(fn (Builder $pending) => $pending
            ->whereIn('lto_records.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED])
            ->orWhereHas('activeTransferRequest')
            ->orWhereHas('latestTransferRequest', fn (Builder $transfer) => $transfer->where('status', AreaTransferRequest::STATUS_REJECTED))
            ->orWhereHas('paymentRequests', fn (Builder $requests) => $requests
                ->where(fn (Builder $transfer) => $transfer
                    ->whereIn('payment_requests.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED])
                    ->orWhereHas('activeTransferRequest')
                    ->orWhereHas('latestTransferRequest', fn (Builder $attempt) => $attempt->where('status', AreaTransferRequest::STATUS_REJECTED)))));
    }

    /** Pause new payment requests until the unit or its linked RFP transfer is resolved. */
    public function scopeWithoutPendingTransfer(Builder $query): Builder
    {
        return $query
            ->where(function (Builder $status) {
                $status->whereNull('lto_records.transfer_status')
                    ->orWhereNotIn('lto_records.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED]);
            })
            ->whereDoesntHave('activeTransferRequest')
            ->whereDoesntHave('latestTransferRequest', fn (Builder $transfer) => $transfer->where('status', AreaTransferRequest::STATUS_REJECTED))
            ->whereDoesntHave('paymentRequests', fn (Builder $requests) => $requests
                ->where(fn (Builder $pending) => $pending
                    ->whereIn('payment_requests.transfer_status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED])
                    ->orWhereHas('activeTransferRequest')
                    ->orWhereHas('latestTransferRequest', fn (Builder $attempt) => $attempt->where('status', AreaTransferRequest::STATUS_REJECTED))));
    }

    public function activeTransferRequest(): HasOne
    {
        return $this->hasOne(AreaTransferRequest::class, 'lto_record_id')->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->latestOfMany();
    }

    public function latestTransferRequest(): HasOne
    {
        return $this->hasOne(AreaTransferRequest::class, 'lto_record_id')->latestOfMany();
    }

    public function latestAcceptedTransferRequest(): HasOne
    {
        return $this->hasOne(AreaTransferRequest::class, 'lto_record_id')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('status', AreaTransferRequest::STATUS_ACCEPTED));
    }

    public function paymentRequestItems(): HasMany
    {
        return $this->hasMany(PaymentRequestItem::class, 'lto_record_id');
    }

    public function confirmedRegistrationItem(): ?PaymentRequestItem
    {
        $items = $this->relationLoaded('paymentRequestItems')
            ? $this->paymentRequestItems
            : PaymentRequestItem::query()
                ->where('lto_record_id', $this->id)
                ->with(['registrationDocuments', 'paymentRequest'])
                ->get();

        return $items->first(function (PaymentRequestItem $item) {
            $rfp = $item->paymentRequest;
            if (! $rfp || $rfp->request_type !== 'LTO Registration Fees' || in_array($rfp->status, ['Cancelled', 'Rejected'], true)) {
                return false;
            }

            if (! $item->registrationDocumentsComplete()) {
                return false;
            }

            return $item->registrationDocumentsVerified() || in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true);
        });
    }

    public function registrationItem(): ?PaymentRequestItem
    {
        if ($confirmed = $this->confirmedRegistrationItem()) {
            return $confirmed;
        }

        $items = $this->relationLoaded('paymentRequestItems')
            ? $this->paymentRequestItems
            : PaymentRequestItem::query()
                ->where('lto_record_id', $this->id)
                ->with(['registrationDocuments', 'paymentRequest'])
                ->get();

        return $items
            ->sortByDesc('payment_request_id')
            ->first(function (PaymentRequestItem $item) {
                $rfp = $item->paymentRequest;

                return $rfp
                    && $rfp->request_type === 'LTO Registration Fees'
                    && ! in_array($rfp->status, ['Cancelled', 'Rejected'], true);
            });
    }

    public function hasConfirmedRegistrationDocuments(): bool
    {
        return $this->importedRegistrationDocumentsComplete() || $this->confirmedRegistrationItem() !== null;
    }

    public function hasOfficialReceipt(): bool
    {
        $type = ImportedRegistrationDocument::OFFICIAL_RECEIPT;

        if ($this->relationLoaded('importedRegistrationDocuments')) {
            if ($this->importedRegistrationDocuments->contains('document_type', $type)) {
                return true;
            }
        } elseif ($this->importedRegistrationDocuments()->where('document_type', $type)->exists()) {
            return true;
        }

        if ($this->relationLoaded('paymentRequests')) {
            $hasInRequests = $this->paymentRequests->contains(function (PaymentRequest $request) use ($type) {
                if (in_array(strtoupper(trim((string) $request->status)), ['CANCELLED', 'REJECTED'], true)) {
                    return false;
                }
                $items = $request->relationLoaded('items') ? $request->items : $request->items()->get();

                return $items->contains(fn (PaymentRequestItem $item) => (int) $item->lto_record_id === (int) $this->id
                    && ($item->relationLoaded('registrationDocuments')
                        ? $item->registrationDocuments->contains('document_type', $type)
                        : $item->registrationDocuments()->where('document_type', $type)->exists()));
            });
            if ($hasInRequests) {
                return true;
            }
        }

        if ($this->relationLoaded('paymentRequestItems')) {
            return $this->paymentRequestItems->contains(function (PaymentRequestItem $item) use ($type) {
                $rfp = $item->relationLoaded('paymentRequest') ? $item->paymentRequest : $item->paymentRequest()->first();
                if ($rfp && in_array(strtoupper(trim((string) $rfp->status)), ['CANCELLED', 'REJECTED'], true)) {
                    return false;
                }

                return $item->relationLoaded('registrationDocuments')
                    ? $item->registrationDocuments->contains('document_type', $type)
                    : $item->registrationDocuments()->where('document_type', $type)->exists();
            });
        }

        return $this->paymentRequestItems()
            ->whereHas('registrationDocuments', fn (Builder $docs) => $docs->where('document_type', $type))
            ->whereHas('paymentRequest', fn (Builder $rfp) => $rfp->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']))
            ->exists();
    }

    public function hasCertificateOfRegistration(): bool
    {
        $type = ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION;

        if ($this->relationLoaded('importedRegistrationDocuments')) {
            if ($this->importedRegistrationDocuments->contains('document_type', $type)) {
                return true;
            }
        } elseif ($this->importedRegistrationDocuments()->where('document_type', $type)->exists()) {
            return true;
        }

        if ($this->relationLoaded('paymentRequests')) {
            $hasInRequests = $this->paymentRequests->contains(function (PaymentRequest $request) use ($type) {
                if (in_array(strtoupper(trim((string) $request->status)), ['CANCELLED', 'REJECTED'], true)) {
                    return false;
                }
                $items = $request->relationLoaded('items') ? $request->items : $request->items()->get();

                return $items->contains(fn (PaymentRequestItem $item) => (int) $item->lto_record_id === (int) $this->id
                    && ($item->relationLoaded('registrationDocuments')
                        ? $item->registrationDocuments->contains('document_type', $type)
                        : $item->registrationDocuments()->where('document_type', $type)->exists()));
            });
            if ($hasInRequests) {
                return true;
            }
        }

        if ($this->relationLoaded('paymentRequestItems')) {
            return $this->paymentRequestItems->contains(function (PaymentRequestItem $item) use ($type) {
                $rfp = $item->relationLoaded('paymentRequest') ? $item->paymentRequest : $item->paymentRequest()->first();
                if ($rfp && in_array(strtoupper(trim((string) $rfp->status)), ['CANCELLED', 'REJECTED'], true)) {
                    return false;
                }

                return $item->relationLoaded('registrationDocuments')
                    ? $item->registrationDocuments->contains('document_type', $type)
                    : $item->registrationDocuments()->where('document_type', $type)->exists();
            });
        }

        return $this->paymentRequestItems()
            ->whereHas('registrationDocuments', fn (Builder $docs) => $docs->where('document_type', $type))
            ->whereHas('paymentRequest', fn (Builder $rfp) => $rfp->whereNotIn(DB::raw('UPPER(TRIM(payment_requests.status))'), ['CANCELLED', 'REJECTED']))
            ->exists();
    }

    public function hasPhysicalPlateConfirmed(): bool
    {
        if ((bool) $this->has_physical_plate) {
            return true;
        }

        if ($this->relationLoaded('paymentRequestItems')) {
            return $this->paymentRequestItems->contains(fn (PaymentRequestItem $item) => (bool) $item->has_physical_plate);
        }

        return false;
    }

    public function shouldShowPhysicalPlate(?string $displayStatus = null): bool
    {
        $statuses = [$displayStatus, $this->status, $this->yana_status];
        foreach ($statuses as $status) {
            if (LtoRequestWorkflow::isPendingTransmittalStatus($status)
                || in_array(strtoupper(trim((string) $status)), ['CLOSED', 'COMPLETED', 'REGISTERED', 'PARTIALLY REGISTERED', 'TRANSMITTED', 'FOR SHORT PAYMENT', 'ON GOING', 'ONGOING'], true)) {
                return true;
            }
        }

        $types = array_keys(VehicleRegistrationDocument::TYPES);
        $hasImportedDocument = $this->relationLoaded('importedRegistrationDocuments')
            ? $this->importedRegistrationDocuments->contains(fn ($document) => in_array($document->document_type, $types, true))
            : $this->importedRegistrationDocuments()->whereIn('document_type', $types)->exists();
        if ($hasImportedDocument) {
            return true;
        }

        if ($this->relationLoaded('paymentRequests')) {
            return $this->paymentRequests->contains(function ($request) use ($types) {
                return $request->items->contains(fn ($item) => (int) $item->lto_record_id === (int) $this->id
                    && $item->registrationDocuments->contains(fn ($document) => in_array($document->document_type, $types, true)));
            });
        }

        return $this->paymentRequestItems()->whereHas('registrationDocuments', fn (Builder $documents) => $documents
            ->whereIn('document_type', $types))->exists();
    }
}
