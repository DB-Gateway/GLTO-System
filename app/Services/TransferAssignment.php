<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferAssignment
{
    public function assignees(User $supervisor, ?string $targetArea = null): Collection
    {
        return User::query()->whereRaw('LOWER(TRIM(status)) = ?', ['active'])
            ->where(fn ($query) => $query->where('role', User::ROLE_LTO_STAFF)->orWhere('id', $supervisor->id))
            ->orderBy('name')->get()
            ->filter(fn (User $user) => $this->isEligible($user, $supervisor, $targetArea))->values();
    }

    public function validateAssignee(?int $id, User $supervisor, ?string $targetArea = null): void
    {
        if ($id === null) {
            return;
        }

        $assignee = User::find($id);
        if (! $assignee || ! $this->isEligible($assignee, $supervisor, $targetArea)) {
            throw ValidationException::withMessages([
                'assigned_to' => 'Choose an active LTO Staff member in your area or assign the transfer to yourself.',
            ]);
        }
    }

    public function change(AreaTransferRequest $transfer, User $supervisor, ?int $assigneeId, int $version, bool $undo = false): void
    {
        DB::transaction(function () use ($transfer, $supervisor, $assigneeId, $version, $undo) {
            // Use the vehicle as the common lock for assignment and acceptance.
            LtoRecord::whereKey($transfer->lto_record_id)->lockForUpdate()->firstOrFail();
            $current = AreaTransferRequest::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->canBeAssignedBy($supervisor), 403, 'Only the destination supervisor can assign the current accepted transfer. Pending transfers must be resolved first.');

            if ($current->assignment_version !== $version) {
                throw ValidationException::withMessages(['assignment_version' => 'This assignment has changed. Refresh the page before trying again.']);
            }

            $history = $current->assignment_history ?? [];
            if ($undo) {
                if ($history === []) {
                    throw ValidationException::withMessages(['assigned_to' => 'There is no assignment change to undo.']);
                }
                $previous = array_pop($history);
                $assigneeId = $previous['assigned_to'];
            } else {
                if ($current->assigned_to === $assigneeId) {
                    throw ValidationException::withMessages(['assigned_to' => 'This transfer already has that assignment.']);
                }
                $history[] = ['assigned_to' => $current->assigned_to];
            }
            $this->validateAssignee($assigneeId, $supervisor, $current->to_area);

            $current->update([
                'assigned_to' => $assigneeId,
                'assigned_by' => $supervisor->id,
                'assigned_at' => now(),
                'assignment_history' => $history,
                'assignment_version' => $version + 1,
            ]);
        });
    }

    private function isEligible(User $user, User $supervisor, ?string $targetArea = null): bool
    {
        $supervisorAreas = $supervisor->accessibleAreas();
        $userAreas = $user->accessibleAreas();

        if (strtolower(trim((string) $user->status)) !== 'active'
            || (! $user->isLTOStaff() && $user->id !== $supervisor->id)
            || $supervisorAreas === []) {
            return false;
        }

        if ($targetArea !== null && trim($targetArea) !== '') {
            return $supervisor->canAccessArea($targetArea) && $user->canAccessArea($targetArea);
        }

        return array_intersect($supervisorAreas, $userAreas) !== [];
    }
}
