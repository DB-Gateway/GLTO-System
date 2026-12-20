<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AdminTransferUndo
{
    public const SNAPSHOT_FIELDS = [
        'region', 'branch', 'status', 'request_series_code', 'lto_fee', 'pnp_fee',
        'misc_fee', 'total_fee', 'check_pay_to', 'transfer_status', 'transfer_from_area',
        'transfer_to_area', 'transferred_at',
    ];

    public function stateToken(AreaTransferRequest $transfer): string
    {
        $transfer = AreaTransferRequest::query()->findOrFail($transfer->id);

        return hash('sha256', json_encode([$transfer->getAttributes(), $transfer->vehicle?->getAttributes()], JSON_THROW_ON_ERROR));
    }

    public function undo(AreaTransferRequest $transfer, User $actor, string $token): string
    {
        Gate::forUser($actor)->authorize('administer-processing-records');

        return DB::transaction(function () use ($transfer, $actor, $token) {
            $vehicle = LtoRecord::whereKey($transfer->lto_record_id)->lockForUpdate()->first();
            $current = AreaTransferRequest::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->stateToken($current), $token)) {
                $this->fail('This transfer changed. Refresh the page before undoing it.');
            }
            if (! $vehicle || $current->payment_request_id !== null) {
                $this->fail('This transfer cannot be safely undone because its vehicle or original state is unavailable.');
            }
            if (AreaTransferRequest::where('lto_record_id', $vehicle->id)->where('id', '>', $current->id)->exists()) {
                $this->fail('Undo later transfers first.');
            }
            $history = $current->undo_history ?? [];
            $history[] = ['status' => $current->status, 'responded_by' => $current->responded_by,
                'responded_at' => $current->responded_at?->toIso8601String(), 'response_notes' => $current->response_notes,
                'assigned_to' => $current->assigned_to, 'actor' => $actor->id, 'at' => now()->toIso8601String()];

            $cancelIndex = collect($history)->keys()->reverse()->first(fn ($index) => ($history[$index]['action'] ?? null) === 'cancel_rejected'
                && empty($history[$index]['undone_at']));
            if ($current->isCancelled() && $cancelIndex !== null) {
                if (! $this->isEligibleForRejectedUndo($vehicle, (int) $current->id)
                    || RfpRates::canonicalArea((string) $vehicle->region) !== RfpRates::canonicalArea($current->from_area)
                    || AreaTransferRequest::where('lto_record_id', $vehicle->id)->whereKeyNot($current->id)->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->exists()) {
                    $this->fail('The vehicle has changed or entered processing. Resolve that work before reopening this transfer.');
                }
                $history[$cancelIndex]['undone_at'] = now()->toIso8601String();
                $history[$cancelIndex]['undone_by'] = $actor->id;
                $history[$cancelIndex]['undone_by_name'] = $actor->name;
                $current->update(['status' => AreaTransferRequest::STATUS_REJECTED, 'undo_history' => $history]);
                $vehicle->update(['transfer_status' => AreaTransferRequest::STATUS_REJECTED,
                    'transfer_from_area' => $current->from_area, 'transfer_to_area' => $current->to_area]);

                return 'rejected transfer requiring resolution';
            }

            if ($current->isAccepted() && $current->assigned_to !== null && ! empty($current->assignment_history)) {
                $assignmentHistory = $current->assignment_history;
                $previous = array_pop($assignmentHistory);
                $current->update(['assigned_to' => $previous['assigned_to'] ?? null, 'assigned_by' => $actor->id,
                    'assigned_at' => now(), 'assignment_history' => $assignmentHistory,
                    'assignment_version' => $current->assignment_version + 1, 'undo_history' => $history]);

                return 'previous assignment';
            }

            if ($current->isAccepted()) {
                $snapshot = $current->undo_snapshot;
                if (empty($snapshot['before']) || empty($snapshot['after'])) {
                    $this->fail('The original vehicle details were not saved for this older transfer, so its acceptance cannot be safely undone.');
                }
                // Do not erase later processing, a later transfer, or edits to restored fields.
                $actual = json_decode(json_encode($vehicle->only(self::SNAPSHOT_FIELDS), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                if ($actual !== $snapshot['after'] || $current->request_series_code !== ($snapshot['transfer_series_after'] ?? null)
                    || $vehicle->paymentRequests()->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->exists()) {
                    $this->fail('The vehicle has changed or entered processing since acceptance. Undo that later work before undoing the transfer.');
                }
                $vehicle->update($snapshot['before']);
                $current->request_series_code = $snapshot['transfer_series_before'] ?? null;
            } elseif ($current->isRejected() || $current->isCancelled()) {
                if (! $this->isEligibleForRejectedUndo($vehicle, (int) $current->id)
                    || RfpRates::canonicalArea((string) $vehicle->region) !== RfpRates::canonicalArea($current->from_area)
                    || AreaTransferRequest::where('lto_record_id', $vehicle->id)->whereKeyNot($current->id)->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->exists()) {
                    $this->fail('The vehicle has changed or entered processing. Resolve that work before reopening this transfer.');
                }
                $vehicle->update(['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                    'transfer_from_area' => $current->from_area, 'transfer_to_area' => $current->to_area]);
            } elseif ($current->isAwaitingApproval()) {
                $current->update(['status' => AreaTransferRequest::STATUS_CANCELLED, 'responded_by' => $actor->id,
                    'responded_at' => now(), 'response_notes' => 'Initiation undone by IT Admin.', 'undo_history' => $history]);
                $vehicle->update(['transfer_status' => AreaTransferRequest::STATUS_CANCELLED]);

                return 'before transfer initiation';
            } else {
                $this->fail('This transfer has no step that can be undone.');
            }

            $current->update(['status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                'responded_by' => null, 'responded_at' => null, 'response_notes' => null,
                'assigned_to' => null, 'assigned_by' => null, 'assigned_at' => null,
                'assignment_history' => [], 'assignment_version' => $current->assignment_version + 1,
                'undo_history' => $history]);

            return 'awaiting area review';
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['maintenance' => $message]);
    }

    private function isEligibleForRejectedUndo(LtoRecord $vehicle, int $currentTransferId): bool
    {
        $status = strtoupper(trim((string) $vehicle->status));
        $yanaStatus = strtoupper(trim((string) $vehicle->yana_status));
        $shortPaymentStatus = strtoupper(trim((string) $vehicle->short_payment_status));

        if (! in_array($status, ['ENCODED', 'FOR REQUEST', 'RELEASED'], true)
            || ! in_array($yanaStatus, ['', 'FOR REQUEST'], true)
            || ! in_array($shortPaymentStatus, ['', 'NONE'], true)
            || $vehicle->imported_closed_at !== null) {
            return false;
        }

        if ($vehicle->paymentRequests()->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->exists()) {
            return false;
        }

        return ! AreaTransferRequest::where('lto_record_id', $vehicle->id)
            ->whereKeyNot($currentTransferId)
            ->whereIn('status', [AreaTransferRequest::STATUS_AWAITING_APPROVAL, AreaTransferRequest::STATUS_REJECTED])
            ->exists();
    }
}
