<?php

namespace App\Models;

use App\Services\RfpRates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class AreaTransferRequest extends Model
{
    use HasFactory;

    public const STATUS_AWAITING_APPROVAL = 'Awaiting Approval';

    public const STATUS_ACCEPTED = 'Accepted';

    public const STATUS_REJECTED = 'Rejected';

    public const STATUS_CANCELLED = 'Cancelled';

    protected $fillable = [
        'lto_record_id',
        'payment_request_id',
        'return_transmittal_id',
        'from_area',
        'to_area',
        'request_series_code',
        'status',
        'requested_by',
        'responded_by',
        'transfer_notes',
        'response_notes',
        'responded_at',
        'return_accepted_at',
        'return_accepted_by',
        'return_accepted_destination',
        'assigned_to',
        'assigned_by',
        'assigned_at',
        'assignment_history',
        'assignment_version',
        'undo_snapshot',
        'undo_history',
    ];

    protected function casts(): array
    {
        return [
            'responded_at' => 'datetime',
            'return_accepted_at' => 'datetime',
            'assigned_at' => 'datetime',
            'assignment_history' => 'array',
            'assignment_version' => 'integer',
            'assigned_to' => 'integer',
            'return_transmittal_id' => 'integer',
            'return_accepted_by' => 'integer',
            'undo_snapshot' => 'array',
            'undo_history' => 'array',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(LtoRecord::class, 'lto_record_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(AreaTransferDocument::class)->orderBy('id');
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(LtoRecord::class, 'lto_record_id');
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class, 'payment_request_id');
    }

    public function returnTransmittal(): BelongsTo
    {
        return $this->belongsTo(CustomerTransmittal::class, 'return_transmittal_id');
    }

    public function returnTransmittals(): BelongsToMany
    {
        return $this->belongsToMany(
            CustomerTransmittal::class,
            'transferred_transmittal_records',
            'area_transfer_request_id',
            'customer_transmittal_id'
        )->withPivot('lto_record_id')
            ->orderBy('customer_transmittals.id');
    }

    /**
     * All Other LTO Dept. return transmittals belonging to this transfer, ordered oldest to newest.
     *
     * @return \Illuminate\Support\Collection<int, CustomerTransmittal>
     */
    public function resolvedReturnTransmittals(): \Illuminate\Support\Collection
    {
        $forms = collect();

        $pivotForms = $this->relationLoaded('returnTransmittals')
            ? $this->returnTransmittals
            : $this->returnTransmittals()->get();
        $forms = $forms->merge($pivotForms);

        if ($this->return_transmittal_id !== null && $this->returnTransmittal) {
            $forms->push($this->returnTransmittal);
        }

        if ($forms->isEmpty() && $this->vehicle) {
            $vehicleForms = $this->vehicle->activeTransferReturnForms(null, $this);
            $forms = $forms->merge($vehicleForms);

            if ($forms->isEmpty() && $this->vehicle->customerTransmittal?->isTransferred()) {
                $forms->push($this->vehicle->customerTransmittal);
            }
        }

        return $forms
            ->filter(fn ($form) => $form instanceof CustomerTransmittal && $form->isTransferred())
            ->unique('id')
            ->sortBy('id')
            ->values();
    }

    public function returnAcceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'return_accepted_by');
    }

    public function isReturnAccepted(): bool
    {
        return $this->return_accepted_at !== null;
    }

    public function resolvedReturnTransmittal(): ?CustomerTransmittal
    {
        $forms = $this->resolvedReturnTransmittals();
        $latestSigned = $forms->last(fn (CustomerTransmittal $form) => $form->isTransmitted());

        return $latestSigned ?? $forms->last();
    }

    public function hasSignedReturnTransmittal(): bool
    {
        return $this->resolvedReturnTransmittals()
            ->contains(fn (CustomerTransmittal $form) => $form->isTransferred() && $form->isTransmitted());
    }

    public function isAwaitingReturnAcceptance(): bool
    {
        return $this->isAccepted() && ! $this->isReturnAccepted() && $this->hasSignedReturnTransmittal();
    }

    public function canAcceptReturnBy(?User $user): bool
    {
        if (! $user || strtolower(trim((string) $user->status)) !== 'active') {
            return false;
        }
        if (! ($user->isLTOStaff() || $user->isLTOSupervisor())) {
            return false;
        }
        if (! $this->isAwaitingReturnAcceptance() || $this->vehicle === null) {
            return false;
        }
        $fromArea = RfpRates::canonicalArea((string) $this->from_area);

        return $fromArea !== ''
            && $user->canAccessArea($fromArea)
            && (int) $this->vehicle->latestAcceptedTransferRequest?->id === (int) $this->id;
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function respondedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function canBeAssignedBy(?User $user): bool
    {
        $toArea = RfpRates::canonicalArea($this->to_area);

        return $user !== null
            && $user->can('transfer-area-requests')
            && $this->isAccepted()
            && ! $this->isReturnAccepted()
            && $this->payment_request_id === null
            && $toArea !== ''
            && $user->canAccessArea($toArea)
            && $this->vehicle !== null
            && RfpRates::canonicalArea((string) $this->vehicle->region) === $toArea
            && (int) $this->vehicle->latestAcceptedTransferRequest?->id === (int) $this->id
            && $this->vehicle->newQuery()->whereKey($this->lto_record_id)->withoutPendingTransfer()->exists();
    }

    public function isAwaitingApproval(): bool
    {
        return $this->status === self::STATUS_AWAITING_APPROVAL;
    }

    public function searchIndex(string $tab): string
    {
        $values = [
            $this->vehicle?->cs_no ?? '',
            $this->vehicle?->brand ?? '',
            $this->vehicle?->model ?? '',
            $this->vehicle?->customer ?? '',
            $this->paymentRequest?->rfp_number ?? '',
        ];
        if ($tab === 'incoming') {
            $values[] = $this->paymentRequest?->request_series_code ?? '';
        }
        $values[] = $this->from_area;
        $values[] = $this->to_area;
        if ($tab === 'history') {
            $values[] = $this->status;
        }
        $values[] = $this->requestedBy?->name ?? '';
        $values[] = $tab === 'incoming' ? ($this->transfer_notes ?? '') : ($this->respondedBy?->name ?? '');

        return strtolower(implode(' ', $values));
    }

    public function canBeAccepted(): bool
    {
        if (! $this->isAwaitingApproval() || $this->payment_request_id !== null || ! $this->vehicle) {
            return false;
        }

        $v = $this->vehicle;

        return in_array(strtoupper(trim((string) $v->status)), ['ENCODED', 'FOR REQUEST', 'RELEASED'], true)
            && in_array(strtoupper(trim((string) $v->yana_status)), ['', 'FOR REQUEST'], true)
            && in_array(strtoupper(trim((string) $v->short_payment_status)), ['', 'NONE'], true)
            && $v->imported_closed_at === null
            && ! $v->paymentRequests()->whereNotIn(DB::raw("UPPER(TRIM(COALESCE(payment_requests.status, '')))"), ['CANCELLED', 'REJECTED'])->exists();
    }

    public function canBeDecidedBy(?User $user): bool
    {
        $toArea = RfpRates::canonicalArea((string) $this->to_area);

        return $user !== null
            && $this->isAwaitingApproval()
            && $user->can('transfer-area-requests')
            && $toArea !== ''
            && $user->canAccessArea($toArea)
            && (int) $user->id !== (int) $this->requested_by;
    }

    public function isAccepted(): bool
    {
        return $this->status === self::STATUS_ACCEPTED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public function canBeResubmittedBy(?User $user): bool
    {
        if (! $this->canResolveRejectionBy($user) || ! $user->can('request-area-transfers')
            || $this->payment_request_id !== null || ! $this->vehicle) {
            return false;
        }

        $fromArea = RfpRates::canonicalArea((string) $this->from_area);

        return $fromArea !== ''
            && $user->canAccessArea($fromArea)
            && ($user->isLTOSupervisor() || (int) $user->id === (int) $this->requested_by)
            && RfpRates::canonicalArea((string) $this->vehicle->region) === $fromArea
            && $this->vehicle->transfer_status === self::STATUS_REJECTED
            && $this->vehicle->isUnprocessedForTransfer(allowRejected: true)
            && ! $this->vehicle->activeTransferRequest()->exists()
            && (int) $this->vehicle->transferRequests()->max('id') === (int) $this->id;
    }

    /** True when the origin area may restart Registration for a rejected vehicle transfer. */
    public function canStartRegistrationBy(?User $user): bool
    {
        if (! $user || ! $user->can('create-payment-requests') || ! $this->isRejected()
            || $this->payment_request_id !== null || ! $this->vehicle) {
            return false;
        }

        $fromArea = RfpRates::canonicalArea((string) $this->from_area);

        return $fromArea !== ''
            && $user->canAccessArea($fromArea)
            && RfpRates::canonicalArea((string) $this->vehicle->region) === $fromArea
            && $this->vehicle->transfer_status === self::STATUS_REJECTED
            && $this->vehicle->isUnprocessedForTransfer(allowRejected: true)
            && ! $this->vehicle->activeTransferRequest()->exists()
            && (int) $this->vehicle->transferRequests()->max('id') === (int) $this->id;
    }

    /** True when the origin area may send a rejected vehicle transfer to a different area. */
    public function canRequestAnotherTransferBy(?User $user): bool
    {
        if (! $user || ! $user->can('request-area-transfers') || ! $this->isRejected()
            || $this->payment_request_id !== null || ! $this->vehicle) {
            return false;
        }

        $fromArea = RfpRates::canonicalArea((string) $this->from_area);

        return $fromArea !== ''
            && $user->canAccessArea($fromArea)
            && RfpRates::canonicalArea((string) $this->vehicle->region) === $fromArea
            && $this->vehicle->transfer_status === self::STATUS_REJECTED
            && $this->vehicle->isUnprocessedForTransfer(allowRejected: true)
            && ! $this->vehicle->activeTransferRequest()->exists()
            && (int) $this->vehicle->transferRequests()->max('id') === (int) $this->id;
    }

    public function canResolveRejectionBy(?User $user): bool
    {
        if (! $user || ! $this->isRejected() || ! $user->can('cancel-area-transfers')) {
            return false;
        }
        $fromArea = RfpRates::canonicalArea((string) $this->from_area);
        if (! $user->isITAdmin() && (! $user->canAccessArea($fromArea)
            || (! $user->isLTOSupervisor() && (int) $user->id !== (int) $this->requested_by))) {
            return false;
        }
        $target = $this->vehicle ?? $this->paymentRequest;
        if (! $target || (int) $target->transferRequests()->max('id') !== (int) $this->id) {
            return false;
        }
        $area = $target instanceof LtoRecord ? $target->region : $target->from_region;

        return RfpRates::canonicalArea((string) $area) === $fromArea
            && ! $target->activeTransferRequest()->exists();
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function canBeUndoneAsCancelBy(?User $user): bool
    {
        if (! $user || ! $this->isAccepted() || ! $user->can('cancel-area-transfers')) {
            return false;
        }

        if ($this->payment_request_id !== null || ! $this->vehicle) {
            return false;
        }

        $authorized = $user->isITAdmin() || (int) $user->id === (int) $this->requested_by;
        if (! $authorized && $user->isLTOSupervisor()) {
            $authorized = $user->canAccessArea($this->from_area)
                || $user->canAccessArea($this->to_area);
        }
        if (! $authorized) {
            return false;
        }

        $snapshot = $this->undo_snapshot;
        if (empty($snapshot['before']) || empty($snapshot['after'])) {
            return false;
        }

        $vehicle = $this->vehicle;
        if (self::where('lto_record_id', $vehicle->id)->where('id', '>', $this->id)->exists()) {
            return false;
        }
        if ($vehicle->paymentRequests()->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->exists()) {
            return false;
        }

        $actual = json_decode(json_encode($vehicle->only(\App\Services\AdminTransferUndo::SNAPSHOT_FIELDS), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return $actual === $snapshot['after']
            && $this->request_series_code === ($snapshot['transfer_series_after'] ?? null);
    }

    public function canBeCancelledBy(?User $user): bool
    {
        if ($this->isRejected()) {
            return $this->canResolveRejectionBy($user);
        }
        if ($this->isAccepted()) {
            return $this->canBeUndoneAsCancelBy($user);
        }
        if (! $user || ! $this->isAwaitingApproval()) {
            return false;
        }

        if ($user->isITAdmin() || (int) $user->id === (int) $this->requested_by) {
            return true;
        }

        $fromArea = RfpRates::canonicalArea((string) $this->from_area);

        return $user->isLTOSupervisor() && $fromArea !== '' && $user->canAccessArea($fromArea);
    }
}
