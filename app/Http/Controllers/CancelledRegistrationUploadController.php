<?php

namespace App\Http\Controllers;

use App\Models\CancelledRegistrationUploadRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\UserActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class CancelledRegistrationUploadController extends Controller
{
    public static function canView(?User $user): bool
    {
        return $user !== null
            && strtolower(trim((string) $user->status)) === 'active'
            && ($user->isITAdmin() || $user->isLTOAdmin() || $user->isLTOSupervisor() || $user->isLTOStaff());
    }

    /**
     * Load database-persisted cancelled upload records for a given set of vehicle item IDs.
     *
     * @param  list<int|string>  $itemIds
     * @return Collection<int, array<string, mixed>>
     */
    public static function recordsForItems(?User $user, array $itemIds, string $subjectType, ?int $rfpId = null): Collection
    {
        if (! self::canView($user) || ($itemIds === [] && $rfpId === null)) {
            return collect();
        }

        try {
            if (! Schema::hasTable('cancelled_registration_upload_records')) {
                return collect();
            }
        } catch (\Throwable) {
            return collect();
        }

        $normalizedIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => trim((string) $id), $itemIds),
            static fn (string $id): bool => $id !== '',
        )));

        $workflow = app(LtoRequestWorkflow::class);
        $query = CancelledRegistrationUploadRecord::query()
            ->with('user:id,name')
            ->latest('occurred_at')
            ->latest('id');

        (new self)->scopeQuery($query, $user, $workflow);
        self::applySubjectTypeFilter($query, $subjectType);

        $query->where(function (Builder $target) use ($normalizedIds, $rfpId): void {
            if ($normalizedIds !== []) {
                $target->whereIn('item_id', $normalizedIds);
            }
            if ($rfpId !== null && self::hasContextColumns()) {
                $target->orWhere('payment_request_id', $rfpId);
            }
        });

        return $query->limit(300)->get()->map(
            static fn (CancelledRegistrationUploadRecord $record): array => $record->toFrontendArray()
        )->values();
    }

    public function index(Request $request, LtoRequestWorkflow $workflow): JsonResponse
    {
        $user = $request->user();
        $this->authorizeAccess($user);

        $itemId = $request->query('item_id');
        $itemIdsParam = $request->query('item_ids');
        $rfpId = filter_var($request->query('rfp_id'), FILTER_VALIDATE_INT) ?: null;
        $subjectType = is_string($request->query('subject_type')) ? trim($request->query('subject_type')) : null;

        $query = CancelledRegistrationUploadRecord::query()
            ->with('user:id,name')
            ->latest('occurred_at')
            ->latest('id');

        $this->scopeQuery($query, $user, $workflow);

        if ($subjectType !== null && $subjectType !== '') {
            self::applySubjectTypeFilter($query, $subjectType);
        }

        $itemIds = [];
        if (is_array($itemIdsParam)) {
            $itemIds = array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $itemIdsParam)));
        } elseif (is_string($itemIdsParam) && trim($itemIdsParam) !== '') {
            $itemIds = array_values(array_filter(array_map('trim', explode(',', $itemIdsParam))));
        }

        if ($rfpId !== null) {
            $rfpItemIds = PaymentRequestItem::query()
                ->where('payment_request_id', $rfpId)
                ->pluck('id')
                ->map(static fn ($id): string => (string) $id)
                ->all();

            $query->where(function (Builder $scoped) use ($rfpId, $rfpItemIds): void {
                if (self::hasContextColumns()) {
                    $scoped->where('payment_request_id', $rfpId);
                    if ($rfpItemIds !== []) {
                        $scoped->orWhereIn('item_id', $rfpItemIds);
                    }
                } elseif ($rfpItemIds !== []) {
                    $scoped->whereIn('item_id', $rfpItemIds);
                } else {
                    $scoped->whereRaw('1 = 0');
                }
            });
        }

        if ($itemId && $itemId !== 'global') {
            $query->where('item_id', (string) $itemId);
        } elseif ($itemIds !== []) {
            $query->whereIn('item_id', $itemIds);
        }

        $records = $query->limit(300)->get()->map(
            static fn (CancelledRegistrationUploadRecord $record): array => $record->toFrontendArray()
        )->values();

        return response()->json([
            'records' => $records,
        ]);
    }

    public function store(Request $request, LtoRequestWorkflow $workflow): JsonResponse
    {
        $user = $request->user();
        $this->authorizeAccess($user);

        $validated = $request->validate([
            'item_id' => ['required', 'string', 'max:255'],
            'subject_type' => ['nullable', 'string', 'in:payment_request_item,lto_record'],
            'payment_request_id' => ['nullable', 'integer'],
            'vehicle_label' => ['nullable', 'string', 'max:255'],
            'doc_type' => ['required', 'string', 'in:official_receipt,certificate_of_registration'],
            'filename' => ['nullable', 'string', 'max:255'],
            'mismatches' => ['nullable', 'array'],
            'errors' => ['nullable', 'array'],
            'timestamp' => ['nullable', 'date'],
        ]);

        $subjectType = $validated['subject_type'] ?? null;
        $paymentRequestId = isset($validated['payment_request_id']) ? (int) $validated['payment_request_id'] : null;

        if ($subjectType !== CancelledRegistrationUploadRecord::SUBJECT_LTO_RECORD && ctype_digit($validated['item_id'])) {
            $item = PaymentRequestItem::query()->find((int) $validated['item_id']);
            if ($item) {
                if (! $workflow->visibleRequests($user)->whereKey($item->payment_request_id)->exists()) {
                    abort(403, 'You are not authorized to record cancelled uploads for this request item.');
                }
                $paymentRequestId = (int) $item->payment_request_id;
                $subjectType ??= CancelledRegistrationUploadRecord::SUBJECT_RFP_ITEM;
            }
        }

        $occurredAt = ! empty($validated['timestamp'])
            ? rescue(fn () => \Carbon\Carbon::parse($validated['timestamp']), now())
            : now();

        // Prevent rapid duplicate writes (within 3 seconds) for the same vehicle, docType and filename
        $duplicateQuery = CancelledRegistrationUploadRecord::query()
            ->with('user:id,name')
            ->where('user_id', $user->id)
            ->where('item_id', $validated['item_id'])
            ->where('doc_type', $validated['doc_type'])
            ->where('filename', $validated['filename'] ?? '')
            ->where('occurred_at', '>=', $occurredAt->clone()->subSeconds(3));

        if ($subjectType !== null && self::hasContextColumns()) {
            self::applySubjectTypeFilter($duplicateQuery, $subjectType);
        }

        $existing = $duplicateQuery->first();

        if ($existing) {
            return response()->json([
                'success' => true,
                'record' => $existing->toFrontendArray(),
            ]);
        }

        $attributes = [
            'item_id' => $validated['item_id'],
            'vehicle_label' => $validated['vehicle_label'] ?? 'Vehicle',
            'doc_type' => $validated['doc_type'],
            'filename' => $validated['filename'] ?? '',
            'mismatches' => $validated['mismatches'] ?? [],
            'errors' => $validated['errors'] ?? [],
            'user_id' => $user->id,
            'occurred_at' => $occurredAt,
        ];

        if (self::hasContextColumns()) {
            $attributes['subject_type'] = $subjectType;
            $attributes['payment_request_id'] = $paymentRequestId;
        }

        $record = CancelledRegistrationUploadRecord::create($attributes);
        $record->setRelation('user', $user);

        return response()->json([
            'success' => true,
            'record' => $record->toFrontendArray(),
        ], 201);
    }

    public function destroy(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('administer-processing-records');

        $validated = $request->validate([
            'record_id' => ['nullable', 'integer'],
            'item_id' => ['nullable', 'string', 'max:255'],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['string', 'max:255'],
            'rfp_id' => ['nullable', 'integer'],
            'subject_type' => ['nullable', 'string', 'in:payment_request_item,lto_record'],
            'doc_type' => ['nullable', 'string', 'in:official_receipt,certificate_of_registration'],
            'clear_all' => ['nullable', 'boolean'],
        ]);

        $recordId = $validated['record_id'] ?? null;
        $itemId = isset($validated['item_id']) && $validated['item_id'] !== 'global' ? trim($validated['item_id']) : null;
        $itemIds = array_values(array_filter(array_map('trim', $validated['item_ids'] ?? [])));
        $rfpId = isset($validated['rfp_id']) ? (int) $validated['rfp_id'] : null;
        $subjectType = $validated['subject_type'] ?? null;
        $docType = $validated['doc_type'] ?? null;
        $clearAll = (bool) ($validated['clear_all'] ?? false);

        if ($recordId === null && ($itemId === null || $itemId === '') && $itemIds === [] && $rfpId === null && ! $clearAll) {
            $message = 'Specify a request, vehicle item, or clear_all target to clear cancelled upload history.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        $query = CancelledRegistrationUploadRecord::query();

        if (! $clearAll) {
            if ($subjectType !== null) {
                self::applySubjectTypeFilter($query, $subjectType);
            }

            if ($docType !== null) {
                $query->where('doc_type', $docType);
            }

            if ($recordId !== null) {
                $query->whereKey($recordId);
            } elseif ($itemId !== null && $itemId !== '') {
                $query->where('item_id', $itemId);
            } else {
                $rfpItemIds = $rfpId !== null
                    ? PaymentRequestItem::query()
                        ->where('payment_request_id', $rfpId)
                        ->pluck('id')
                        ->map(static fn ($id): string => (string) $id)
                        ->all()
                    : [];

                $targetIds = array_values(array_unique([...$itemIds, ...$rfpItemIds]));

                $query->where(function (Builder $scoped) use ($rfpId, $targetIds): void {
                    $matched = false;
                    if ($rfpId !== null && self::hasContextColumns()) {
                        $scoped->where('payment_request_id', $rfpId);
                        $matched = true;
                    }
                    if ($targetIds !== []) {
                        if ($matched) {
                            $scoped->orWhereIn('item_id', $targetIds);
                        } else {
                            $scoped->whereIn('item_id', $targetIds);
                        }
                        $matched = true;
                    }
                    if (! $matched) {
                        $scoped->whereRaw('1 = 0');
                    }
                });
            }
        }

        $recordsToDelete = $query->get(['id', 'item_id', 'payment_request_id', 'vehicle_label', 'doc_type', 'filename']);
        $clearedItemIds = $recordsToDelete->pluck('item_id')->map(static fn ($id): string => (string) $id)->unique()->values()->all();
        $deletedCount = $recordsToDelete->isNotEmpty()
            ? CancelledRegistrationUploadRecord::query()->whereKey($recordsToDelete->pluck('id')->all())->delete()
            : 0;

        $rfp = $rfpId !== null
            ? PaymentRequest::query()->find($rfpId)
            : (($itemId !== null && ctype_digit($itemId) && $subjectType !== CancelledRegistrationUploadRecord::SUBJECT_LTO_RECORD)
                ? PaymentRequestItem::query()->find((int) $itemId)?->paymentRequest
                : null);

        $subjectLabel = $rfp ? ($rfp->request_series_code ?: $rfp->rfp_number) : ($itemId ? "Item #{$itemId}" : 'Cancelled upload history');

        if ($deletedCount > 0) {
            UserActivityLogger::record(
                module: 'RFP',
                action: 'registration.cancelled_history.cleared',
                description: sprintf(
                    'IT Admin cleared %d cancelled upload history %s%s.',
                    $deletedCount,
                    $deletedCount === 1 ? 'entry' : 'entries',
                    $rfp ? ' for '.($rfp->request_series_code ?: $rfp->rfp_number) : ($itemId ? " for vehicle item #{$itemId}" : '')
                ),
                subject: $rfp,
                subjectLabel: $subjectLabel,
                beforeState: [
                    'deleted_count' => $deletedCount,
                    'item_ids' => $clearedItemIds,
                ],
                afterState: ['deleted_count' => 0],
                actor: $request->user(),
                request: $request,
            );
        }

        $message = $deletedCount > 0
            ? sprintf('Cleared %d cancelled upload history %s.', $deletedCount, $deletedCount === 1 ? 'record' : 'records')
            : 'No cancelled upload history records found to clear.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'deleted' => $deletedCount,
                'cleared_item_ids' => $clearedItemIds,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    private function authorizeAccess(?User $user): void
    {
        abort_unless(self::canView($user), 403, 'You are not authorized to access cancelled registration upload history.');
    }

    private static function hasContextColumns(): bool
    {
        try {
            return Schema::hasColumns('cancelled_registration_upload_records', ['subject_type', 'payment_request_id']);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function applySubjectTypeFilter(Builder $query, string $subjectType): void
    {
        if (! self::hasContextColumns()) {
            return;
        }

        $query->where(function (Builder $scoped) use ($subjectType): void {
            $scoped->where('subject_type', $subjectType)
                ->orWhereNull('subject_type');
        });
    }

    private function scopeQuery(Builder $query, User $user, LtoRequestWorkflow $workflow): void
    {
        if (($user->isITAdmin() || $user->isLTOAdmin()) && $user->hasAllAreaAccess()) {
            return;
        }

        $accessible = $user->accessibleAreas();
        if ($accessible === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->isLTOStaff()) {
            $query->where('user_id', $user->id);
        } elseif ($user->isLTOSupervisor() || $user->isLTOAdmin() || $user->isITAdmin()) {
            $aliases = $workflow->areasAliases($accessible);
            $query->where(function (Builder $scoped) use ($user, $aliases, $accessible) {
                $scoped->where('user_id', $user->id)
                    ->orWhereHas('user', function (Builder $u) use ($aliases, $accessible) {
                        $u->whereIn(DB::raw('UPPER(TRIM(region))'), $aliases)
                            ->orWhere('region', 'ALL');
                        foreach ($accessible as $area) {
                            $u->orWhere('accessible_areas', 'like', '%"'.addcslashes($area, '"\\').'"%');
                        }
                    });
            });
        } else {
            $query->whereRaw('1 = 0');

            return;
        }

        $visibleItemIds = PaymentRequestItem::query()
            ->whereIn('payment_request_id', $workflow->visibleRequests($user)->select('payment_requests.id'))
            ->select('payment_request_items.id');
        $allItemIds = PaymentRequestItem::query()->select('payment_request_items.id');

        $query->where(function (Builder $items) use ($visibleItemIds, $allItemIds) {
            $items->whereNotIn('item_id', $allItemIds)
                ->orWhereIn('item_id', $visibleItemIds);
        });
    }
}
