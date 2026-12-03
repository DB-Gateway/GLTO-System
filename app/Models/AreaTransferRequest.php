<?php

namespace App\Models;

use App\Services\RfpRates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        'from_area',
        'to_area',
        'request_series_code',
        'status',
        'requested_by',
        'responded_by',
        'transfer_notes',
        'response_notes',
        'responded_at',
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
            'assigned_at' => 'datetime',
            'assignment_history' => 'array',
            'assignment_version' => 'integer',
            'assigned_to' => 'integer',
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
        return $user !== null
            && $user->can('transfer-area-requests')
            && $this->isAccepted()
            && $this->payment_request_id === null
            && $user->assignedArea() !== null
            && $user->assignedArea() === RfpRates::canonicalArea($this->to_area)
            && $this->vehicle !== null
            && RfpRates::canonicalArea((string) $this->vehicle->region) === $user->assignedArea()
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
        return $user !== null
            && $this->isAwaitingApproval()
            && $user->can('transfer-area-requests')
            && $user->assignedArea() !== null
            && $user->assignedArea() === RfpRates::canonicalArea((string) $this->to_area)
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

        return $user->assignedArea() === $fromArea
            && ($user->isLTOSupervisor() || (int) $user->id === (int) $this->requested_by)
            && RfpRates::canonicalArea((string) $this->vehicle->region) === $fromArea
            && $this->vehicle->transfer_status === self::STATUS_REJECTED
            && $this->vehicle->isUnprocessedForTransfer()
            && ! $this->vehicle->activeTransferRequest()->exists()
            && (int) $this->vehicle->transferRequests()->max('id') === (int) $this->id;
    }

    public function canResolveRejectionBy(?User $user): bool
    {
        if (! $user || ! $this->isRejected() || ! $user->can('cancel-area-transfers')) {
            return false;
        }
        $fromArea = RfpRates::canonicalArea((string) $this->from_area);
        if ($user->assignedArea() !== $fromArea
            || (! $user->isLTOSupervisor() && (int) $user->id !== (int) $this->requested_by)) {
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
            $userArea = RfpRates::canonicalArea((string) $user->region);
            $authorized = $userArea === RfpRates::canonicalArea((string) $this->from_area)
                || $userArea === RfpRates::canonicalArea((string) $this->to_area);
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

        $userArea = RfpRates::canonicalArea((string) $user->region);
        $fromArea = RfpRates::canonicalArea((string) $this->from_area);

        return $user->isLTOSupervisor() && $userArea === $fromArea;
    }
}
