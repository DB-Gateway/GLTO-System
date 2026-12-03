<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class RequestActivityLock
{
    /** Default lock time-to-live in seconds. */
    public const DEFAULT_TTL = 90;

    /**
     * Check if a payment request has active activity by another user.
     * Returns the lock payload if another user holds it, or null if free or held by the current user.
     */
    public function checkRequest(PaymentRequest $rfp, ?User $currentUser = null): ?array
    {
        $payload = Cache::get($this->requestKey($rfp->id));
        if (! is_array($payload)) {
            return null;
        }

        if ($currentUser && (int) ($payload['user_id'] ?? 0) === (int) $currentUser->id) {
            return null;
        }

        return $payload;
    }

    /**
     * Acquire or refresh an activity lease on a payment request for a user.
     * Returns conflict info array if another user already holds it, or null on success.
     */
    public function acquireRequest(PaymentRequest $rfp, User $user, string $action, int $ttl = self::DEFAULT_TTL): ?array
    {
        $conflict = $this->checkRequest($rfp, $user);
        if ($conflict) {
            return $conflict;
        }

        $payload = [
            'user_id' => $user->id,
            'user_name' => $user->name,
            'action' => $action,
            'area' => $rfp->from_region,
            'started_at' => now()->timestamp,
            'expires_at' => now()->addSeconds($ttl)->timestamp,
        ];

        Cache::put($this->requestKey($rfp->id), $payload, $ttl);

        return null;
    }

    /**
     * Release a payment request lease if held by the given user.
     */
    public function releaseRequest(PaymentRequest $rfp, ?User $user = null): void
    {
        $payload = Cache::get($this->requestKey($rfp->id));
        if (is_array($payload) && ($user === null || (int) ($payload['user_id'] ?? 0) === (int) $user->id)) {
            Cache::forget($this->requestKey($rfp->id));
        }
    }

    /**
     * Run a callback while holding an activity lock on the payment request.
     * Throws ValidationException if another user is currently active.
     */
    public function runWithRequestLock(PaymentRequest $rfp, User $user, string $action, Closure $callback, int $ttl = self::DEFAULT_TTL)
    {
        $conflict = $this->acquireRequest($rfp, $user, $action, $ttl);
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            throw ValidationException::withMessages([
                'registration' => "Another user ({$otherUser}) is currently {$otherAction} on this request. Please wait until they finish to prevent conflicts.",
            ]);
        }

        try {
            return $callback();
        } finally {
            $this->releaseRequest($rfp, $user);
        }
    }

    /**
     * Check if a vehicle/record (or any linked active payment request) has active activity by another user.
     */
    public function checkRecord(LtoRecord $record, ?User $currentUser = null): ?array
    {
        // 1. Direct record activity
        $recordPayload = Cache::get($this->recordKey($record->id));
        if (is_array($recordPayload)) {
            if (! $currentUser || (int) ($recordPayload['user_id'] ?? 0) !== (int) $currentUser->id) {
                return $recordPayload;
            }
        }

        // 2. Active payment requests linked to this vehicle
        $activeRequests = $record->paymentRequests()
            ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected', 'Finished'])
            ->get();

        foreach ($activeRequests as $rfp) {
            $rfpConflict = $this->checkRequest($rfp, $currentUser);
            if ($rfpConflict) {
                return $rfpConflict;
            }
        }

        return null;
    }

    /**
     * Run a callback while holding an activity lock on an LTO record (and any linked active requests).
     */
    public function runWithRecordLock(LtoRecord $record, User $user, string $action, Closure $callback, int $ttl = self::DEFAULT_TTL)
    {
        $conflict = $this->checkRecord($record, $user);
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'updating';
            throw ValidationException::withMessages([
                'record' => "Another user ({$otherUser}) is currently {$otherAction} on this vehicle or its request. Please wait until they finish.",
            ]);
        }

        $payload = [
            'user_id' => $user->id,
            'user_name' => $user->name,
            'action' => $action,
            'vehicle_cs' => $record->cs_no,
            'started_at' => now()->timestamp,
            'expires_at' => now()->addSeconds($ttl)->timestamp,
        ];
        Cache::put($this->recordKey($record->id), $payload, $ttl);

        try {
            return $callback();
        } finally {
            $stored = Cache::get($this->recordKey($record->id));
            if (is_array($stored) && (int) ($stored['user_id'] ?? 0) === (int) $user->id) {
                Cache::forget($this->recordKey($record->id));
            }
        }
    }

    /**
     * Check if another user in the same area is currently importing/uploading vehicle records.
     */
    public function checkAreaImport(User $user): ?array
    {
        $area = $this->userArea($user);
        $payload = Cache::get($this->areaImportKey($area));
        if (! is_array($payload)) {
            return null;
        }

        if ((int) ($payload['user_id'] ?? 0) === (int) $user->id) {
            return null;
        }

        return $payload;
    }

    /**
     * Run a callback while holding an area-level import lock.
     */
    public function runWithAreaImportLock(User $user, string $action, Closure $callback, int $ttl = 180)
    {
        $conflict = $this->checkAreaImport($user);
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'importing';
            $area = $this->userArea($user);
            throw ValidationException::withMessages([
                'file' => "Another user ({$otherUser}) in the {$area} area is currently {$otherAction} vehicle records. Please wait until they finish.",
                'token' => "Another user ({$otherUser}) in the {$area} area is currently {$otherAction} vehicle records. Please wait until they finish.",
            ]);
        }

        $area = $this->userArea($user);
        $payload = [
            'user_id' => $user->id,
            'user_name' => $user->name,
            'action' => $action,
            'area' => $area,
            'started_at' => now()->timestamp,
            'expires_at' => now()->addSeconds($ttl)->timestamp,
        ];
        Cache::put($this->areaImportKey($area), $payload, $ttl);

        try {
            return $callback();
        } finally {
            $stored = Cache::get($this->areaImportKey($area));
            if (is_array($stored) && (int) ($stored['user_id'] ?? 0) === (int) $user->id) {
                Cache::forget($this->areaImportKey($area));
            }
        }
    }

    public function userArea(User $user): string
    {
        return $user->assignedArea() ?? RfpRates::canonicalArea((string) $user->region) ?? 'ALL';
    }

    public function requestKey(int|string $rfpId): string
    {
        return 'request-activity:rfp:'.$rfpId;
    }

    public function recordKey(int|string $recordId): string
    {
        return 'request-activity:vehicle:'.$recordId;
    }

    public function areaImportKey(string $area): string
    {
        return 'request-activity:area-import:'.strtoupper(trim($area));
    }
}
