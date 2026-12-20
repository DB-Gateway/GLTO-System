<?php

namespace App\Models;

use App\Services\RfpRates;
use App\Services\RfpSeries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PaymentRequest extends Model
{
    use HasFactory;

    public const STATUS_FOR_APPROVAL = 'For Approval';

    public const STATUSES = [self::STATUS_FOR_APPROVAL, 'Approved', 'Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished', 'Cancelled', 'Rejected'];

    public ?string $computed_display_status = null;

    public ?string $computed_display_status_viewer = null;

    public ?bool $rfp_is_completed = null;

    public bool $rfp_short_payments_resolved = false;

    protected $fillable = [
        'rfp_number',
        'request_type',
        'from_region',
        'brand',
        'request_series_code',
        'request_series_code_canonical',
        'batch_no',
        'payment_mode',
        'check_pay_to',
        'total_amount',
        'convenience_fee',
        'amount_in_words',
        'purpose',
        'status',
        'requested_by',
        'approved_by',
        'requested_date',
        'approved_date',
        'notes',
        'liaison_officer',
        'payment_channel',
        'rate_snapshot',
        'prepared_by',
        'checked_by',
        'requesting_approver',
        'finance_approver',
        'source_reference',
        'source_rfp_id',
        'short_payment_decision',
        'short_payment_decided_by',
        'short_payment_decided_at',
        'short_payment_decision_notes',
        'closed_by',
        'closed_at',
        'finished_by',
        'finished_at',
        'transfer_status',
        'transfer_from_area',
        'transfer_to_area',
        'transferred_at',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'convenience_fee' => 'decimal:2',
            'requested_date' => 'date',
            'approved_date' => 'date',
            'rate_snapshot' => 'array',
            'closed_at' => 'datetime',
            'finished_at' => 'datetime',
            'transferred_at' => 'datetime',
            'short_payment_decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $request): void {
            $request->request_series_code_canonical = RfpSeries::canonicalCode($request->request_series_code);
        });

        static::saved(function (self $request): void {
            $request->computed_display_status = null;
            $request->computed_display_status_viewer = null;
            $request->rfp_is_completed = null;
        });
    }

    public static function generateRfpNumber(): string
    {
        return RfpSeries::number();
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function finishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finished_by');
    }

    public function canUploadRegistrationDocuments(): bool
    {
        return $this->request_type === 'LTO Registration Fees'
            && ! $this->isAwaitingTransfer()
            && in_array($this->status, ['For Approval', 'Approved', 'Paid', 'Released', 'Processing', 'To be verified'], true);
    }

    public function registrationDocumentsComplete(): bool
    {
        if ($this->request_type !== 'LTO Registration Fees') {
            return false;
        }

        $this->loadMissing('items.registrationDocuments');

        return $this->items->isNotEmpty()
            && $this->items->every(fn (PaymentRequestItem $item) => $item->registrationDocumentsComplete());
    }

    public function registrationDocumentsVerified(): bool
    {
        return $this->registrationDocumentsComplete()
            && $this->items->every(fn (PaymentRequestItem $item) => $item->registrationDocumentsVerified());
    }

    public function registrationRequirementsComplete(): bool
    {
        if ($this->request_type !== 'LTO Registration Fees') {
            return false;
        }

        $this->loadMissing('items.record', 'items.registrationDocuments');

        return $this->items->isNotEmpty()
            && $this->items->every(fn (PaymentRequestItem $item) => $item->registrationRequirementsComplete());
    }

    public function scopeWithRegistrationRequirements(Builder $query): Builder
    {
        return $query->where('request_type', 'LTO Registration Fees')->has('items')
            ->whereDoesntHave('items', fn (Builder $items) => $items
                ->whereNot(fn (Builder $complete) => $complete->withRegistrationRequirements()));
    }

    /** Browser drafts may be the only remaining copy when stored uploads are unavailable. */
    public function registrationDocumentFilesReadable(): bool
    {
        if (! $this->registrationDocumentsComplete()) {
            return false;
        }

        try {
            foreach ($this->items as $item) {
                foreach ($item->registrationDocuments as $document) {
                    $stream = Storage::disk($document->disk)->readStream($document->path);
                    if (! is_resource($stream)) {
                        return false;
                    }

                    try {
                        if (fgetc($stream) === false) {
                            return false;
                        }
                    } finally {
                        fclose($stream);
                    }
                }
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    public function items(): HasMany
    {
        return $this->hasMany(PaymentRequestItem::class);
    }

    /** Present initial registration extras with the same particulars as short payments. */
    public function registrationAdditionalFeeItems(?Collection $items = null): Collection
    {
        if ($this->request_type !== 'LTO Registration Fees') {
            return collect();
        }

        $this->loadMissing('items');

        return ($items ?? $this->items)->flatMap(fn (PaymentRequestItem $item) => collect($item->unit_snapshot['additional_fees'] ?? [])
            ->map(fn ($fee) => new PaymentRequestItem([
                'lto_record_id' => $item->lto_record_id,
                'short_type' => $fee['item_name'],
                'plate_number' => $fee['plate_number'] ?? null,
                'item_description' => $fee['item_description'] ?? $fee['item_name'],
                'amount' => $fee['amount'],
                'unit_snapshot' => $item->unit_snapshot,
            ])))->values();
    }

    public function registrationFeeTotals(): array
    {
        $this->loadMissing('items');
        $charges = $this->items->map(fn (PaymentRequestItem $item) => $item->registrationCharges());

        return collect(RfpRates::FEE_FIELDS)->mapWithKeys(fn ($field) => [
            $field => $charges->sum(fn ($fees) => (int) round((float) ($fees[$field] ?? 0) * 100)) / 100,
        ])->all();
    }

    public function records(): BelongsToMany
    {
        return $this->belongsToMany(LtoRecord::class, 'payment_request_items')
            ->withPivot(['amount', 'item_description'])
            ->withTimestamps();
    }

    public function transferRequests(): HasMany
    {
        return $this->hasMany(AreaTransferRequest::class, 'payment_request_id');
    }

    public function activeTransferRequest(): HasOne
    {
        return $this->hasOne(AreaTransferRequest::class, 'payment_request_id')->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->latestOfMany();
    }

    public function latestTransferRequest(): HasOne
    {
        return $this->hasOne(AreaTransferRequest::class, 'payment_request_id')->latestOfMany();
    }

    public function isApproved(): bool
    {
        return ! in_array($this->status, ['Cancelled', 'Rejected'], true);
    }

    public function isFinished(): bool
    {
        return $this->status === 'Finished' || $this->finished_at !== null;
    }

    /** Registration is Registered until every vehicle has completed dealer receiving. */
    public function displayStatus(): string
    {
        if ($this->request_type === 'LTO Registration Fees'
            && ! in_array($this->status, ['Cancelled', 'Rejected'], true)) {
            if (! $this->registrationDocumentsComplete()) {
                return 'On Going';
            }
            if (! $this->registrationRequirementsComplete()) {
                return 'Partially Registered';
            }
        }

        if ($this->request_type === 'LTO Fees - Short Payment') {
            if (in_array($this->status, ['Cancelled', 'Rejected'], true)) {
                return $this->status;
            }
            if ($this->status === 'Paid') {
                return 'Accomplished';
            }

            return 'RFP Short Payment';
        }

        if (($this->request_type === 'LTO Registration Fees' && $this->isFinished())
            || in_array($this->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
            if ($this->isCompleted()) {
                return 'COMPLETED';
            }

            return 'REGISTERED';
        }

        if (in_array($this->status, [self::STATUS_FOR_APPROVAL, 'Approved', 'To be verified', 'Processing'], true)) {
            return 'Processing';
        }

        return $this->status;
    }

    /** Present older short payment requests without registration fees copied into them. */
    public function withoutCarriedRegistrationFees(): static
    {
        if ($this->request_type !== 'LTO Fees - Short Payment') {
            return $this;
        }

        $this->loadMissing('items');
        $isRegistrationFee = fn ($description) => preg_match('/^\s*Unpaid Registration Fee\s*:/i', (string) $description) === 1;
        $items = $this->items->reject(fn ($item) => $isRegistrationFee($item->item_description))->values();
        if ($items->count() === $this->items->count()) {
            return $this;
        }

        // Adjust only the document copy; retain the saved request for its audit history.
        $document = clone $this;
        $document->setRelation('items', $items);
        $document->total_amount = round((float) $items->sum('amount') + (float) $this->convenience_fee, 2);
        $document->amount_in_words = RfpRates::amountInWords((float) $document->total_amount);
        $snapshot = $document->rate_snapshot ?? [];
        if (isset($snapshot['account_rows']) && is_array($snapshot['account_rows'])) {
            $snapshot['account_rows'] = array_values(array_filter($snapshot['account_rows'],
                fn ($row) => is_array($row) && ! $isRegistrationFee($row['description'] ?? '')));
            $document->rate_snapshot = $snapshot;
        }

        return $document;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['Closed', 'Completed', 'Registered'], true) || $this->closed_at !== null;
    }

    public function isCompleted(): bool
    {
        if ($this->rfp_is_completed !== null) {
            return $this->rfp_is_completed;
        }

        return $this->exists && app(\App\Services\DealerReceiptWorkflow::class)
            ->doneRequests(static::query())->whereKey($this->id)->exists();
    }

    public function canCreateShortPayment(): bool
    {
        return $this->request_type === 'LTO Registration Fees'
            && ! in_array($this->status, ['Cancelled', 'Rejected'], true)
            && ! $this->isAwaitingTransfer();
    }

    public function hasActiveOrSettledShortPayment(): bool
    {
        $this->loadMissing('shortPaymentRfps');

        return $this->shortPaymentRfps->contains(
            fn (self $sp) => ! in_array(strtoupper(trim((string) $sp->status)), ['CANCELLED', 'REJECTED'], true)
        );
    }

    public function isExpectingShortPayment(): bool
    {
        return $this->request_type === 'LTO Registration Fees'
            && $this->short_payment_decision === 'allowed'
            && ! in_array($this->status, ['Cancelled', 'Rejected'], true)
            && ! $this->hasActiveOrSettledShortPayment();
    }

    public function isAwaitingTransfer(): bool
    {
        if (in_array($this->transfer_status, [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED], true)) {
            return true;
        }

        $hasActive = $this->relationLoaded('activeTransferRequest')
            ? $this->activeTransferRequest !== null
            : $this->activeTransferRequest()->exists();
        if ($hasActive) {
            return true;
        }

        if ($this->latestTransferRequest?->isRejected()) {
            return true;
        }

        if ($this->relationLoaded('records')) {
            foreach ($this->records as $record) {
                if (in_array($record->transfer_status, [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED], true)) {
                    return true;
                }
                if ($record->relationLoaded('activeTransferRequest') && $record->activeTransferRequest !== null) {
                    return true;
                }
                if ($record->relationLoaded('latestTransferRequest') && $record->latestTransferRequest?->isRejected()) {
                    return true;
                }
            }
            // If every loaded record also has its transfer relations eager-loaded, no fallback query is needed.
            $allTransfersLoaded = $this->records->every(
                fn (LtoRecord $r): bool => $r->relationLoaded('activeTransferRequest') && $r->relationLoaded('latestTransferRequest')
            );
            if ($allTransfersLoaded) {
                return false;
            }
        }

        return $this->records()->where(fn (Builder $records) => $records->awaitingTransfer())->exists();
    }

    public function ownUnresolvedTransferRequest(): ?AreaTransferRequest
    {
        return collect([$this->activeTransferRequest, $this->latestTransferRequest])
            ->filter(fn ($transfer) => $transfer && ($transfer->isAwaitingApproval() || $transfer->isRejected()))
            ->sortByDesc('id')->first();
    }

    public function unresolvedTransferRequest(): ?AreaTransferRequest
    {
        $linked = $this->records->flatMap(fn (LtoRecord $record) => [$record->activeTransferRequest, $record->latestTransferRequest]);

        return $linked->push($this->ownUnresolvedTransferRequest())
            ->filter(fn ($transfer) => $transfer && ($transfer->isAwaitingApproval() || $transfer->isRejected()))
            ->sortByDesc('id')->first();
    }

    public function sourceRfp(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_rfp_id');
    }

    public function shortPaymentRfps(): HasMany
    {
        return $this->hasMany(self::class, 'source_rfp_id');
    }

    public function shortPaymentDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'short_payment_decided_by');
    }

    public function hasUnpaidShortPayments(): bool
    {
        return $this->shortPaymentRfps()
            ->whereNotIn(DB::raw("UPPER(TRIM(COALESCE(status, '')))"), [
                'PAID', 'RELEASED', 'ACCOMPLISHED', 'CLOSED', 'COMPLETED', 'REGISTERED', 'FINISHED', 'CANCELLED', 'REJECTED',
            ])
            ->exists();
    }

    public function allRfpsPaid(): bool
    {
        $paidStatuses = ['Paid', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'];

        if (! in_array($this->status, $paidStatuses, true)) {
            return false;
        }

        return ! $this->hasUnpaidShortPayments();
    }

    public function canBeMarkedPaidBy(User $user): bool
    {
        if (strtolower(trim((string) $user->status)) !== 'active') {
            return false;
        }

        if (in_array($this->status, ['Paid', 'Closed', 'Completed', 'Registered', 'Cancelled', 'Finished', 'Rejected'], true)) {
            return false;
        }

        if ($this->request_type === 'LTO Fees - Short Payment') {
            return false;
        }

        return ! in_array($this->status, ['Cancelled', 'Rejected'], true)
            && ($user->isLTOStaff() || $user->isLTOSupervisor() || $user->isITAdmin());
    }

    public function hasConfirmedRegistrationDocuments(): bool
    {
        $this->loadMissing('items.registrationDocuments');

        return $this->items->contains(function (PaymentRequestItem $item) {
            return $item->registrationDocumentsComplete()
                && ($item->registrationDocumentsVerified() || in_array($this->status, ['Closed', 'Finished'], true));
        });
    }

    /** True when all linked vehicles of this RFP belong to a transfer already returned to origin from the viewer's destination area. */
    public function isDestinationReturnedTransferFor(?User $user): bool
    {
        if (! $user || (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess())) {
            return false;
        }

        $records = $this->relationLoaded('records')
            ? $this->records
            : $this->records()->with('latestAcceptedTransferRequest')->get();

        if ($records->isEmpty()) {
            return false;
        }

        return $records->every(fn (LtoRecord $record) => $record->isDestinationReturnedTransferViewer($user));
    }

    /** True when this RFP is strictly read-only for the destination-area viewer (all returned vehicles have all 4 docs transmitted). */
    public function isReadOnlyReturnedTransferFor(?User $user): bool
    {
        if (! $this->isDestinationReturnedTransferFor($user)) {
            return false;
        }

        $records = $this->relationLoaded('records')
            ? $this->records
            : $this->records()->with(['latestAcceptedTransferRequest', 'transferredTransmittals'])->get();

        return $records->every(fn (LtoRecord $record) => $record->isReadOnlyReturnedTransferFor($user));
    }
}
