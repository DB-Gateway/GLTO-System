<?php

namespace App\Http\Controllers;

use App\Models\CancelledRegistrationUploadRecord;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CancelledRegistrationUploadController extends Controller
{
    public function index(Request $request, LtoRequestWorkflow $workflow): JsonResponse
    {
        $user = $request->user();
        $this->authorizeAccess($user);

        $itemId = $request->query('item_id');

        $query = CancelledRegistrationUploadRecord::query()->latest('occurred_at')->latest('id');
        $this->scopeQuery($query, $user, $workflow);

        if ($itemId && $itemId !== 'global') {
            $query->where('item_id', (string) $itemId);
        }

        $records = $query->limit(200)->get()->map(function (CancelledRegistrationUploadRecord $record) {
            return [
                'id' => (string) $record->id,
                'itemId' => (string) $record->item_id,
                'vehicleLabel' => $record->vehicle_label ?: 'Vehicle',
                'docType' => $record->doc_type,
                'filename' => $record->filename ?: '',
                'mismatches' => $record->mismatches ?: [],
                'errors' => $record->errors ?: [],
                'timestamp' => $record->occurred_at ? $record->occurred_at->toISOString() : $record->created_at?->toISOString(),
            ];
        });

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
            'vehicle_label' => ['nullable', 'string', 'max:255'],
            'doc_type' => ['required', 'string', 'in:official_receipt,certificate_of_registration'],
            'filename' => ['nullable', 'string', 'max:255'],
            'mismatches' => ['nullable', 'array'],
            'errors' => ['nullable', 'array'],
            'timestamp' => ['nullable', 'date'],
        ]);

        if (ctype_digit($validated['item_id'])) {
            $item = PaymentRequestItem::query()->find((int) $validated['item_id']);
            if ($item && ! $workflow->visibleRequests($user)->whereKey($item->payment_request_id)->exists()) {
                abort(403, 'You are not authorized to record cancelled uploads for this request item.');
            }
        }

        $occurredAt = ! empty($validated['timestamp'])
            ? rescue(fn () => \Carbon\Carbon::parse($validated['timestamp']), now())
            : now();

        // Prevent rapid duplicate writes (within 3 seconds) for the same vehicle, docType and filename
        $existing = CancelledRegistrationUploadRecord::query()
            ->where('user_id', $user->id)
            ->where('item_id', $validated['item_id'])
            ->where('doc_type', $validated['doc_type'])
            ->where('filename', $validated['filename'] ?? '')
            ->where('occurred_at', '>=', $occurredAt->clone()->subSeconds(3))
            ->first();

        if ($existing) {
            return response()->json([
                'success' => true,
                'record' => [
                    'id' => (string) $existing->id,
                    'itemId' => (string) $existing->item_id,
                    'vehicleLabel' => $existing->vehicle_label,
                    'docType' => $existing->doc_type,
                    'filename' => $existing->filename,
                    'mismatches' => $existing->mismatches ?: [],
                    'errors' => $existing->errors ?: [],
                    'timestamp' => $existing->occurred_at?->toISOString(),
                ],
            ]);
        }

        $record = CancelledRegistrationUploadRecord::create([
            'item_id' => $validated['item_id'],
            'vehicle_label' => $validated['vehicle_label'] ?? 'Vehicle',
            'doc_type' => $validated['doc_type'],
            'filename' => $validated['filename'] ?? '',
            'mismatches' => $validated['mismatches'] ?? [],
            'errors' => $validated['errors'] ?? [],
            'user_id' => $user->id,
            'occurred_at' => $occurredAt,
        ]);

        return response()->json([
            'success' => true,
            'record' => [
                'id' => (string) $record->id,
                'itemId' => (string) $record->item_id,
                'vehicleLabel' => $record->vehicle_label,
                'docType' => $record->doc_type,
                'filename' => $record->filename,
                'mismatches' => $record->mismatches ?: [],
                'errors' => $record->errors ?: [],
                'timestamp' => $record->occurred_at?->toISOString(),
            ],
        ], 201);
    }

    private function authorizeAccess(?User $user): void
    {
        $allowed = $user
            && strtolower(trim((string) $user->status)) === 'active'
            && ($user->isITAdmin() || $user->isLTOAdmin() || $user->isLTOSupervisor() || $user->isLTOStaff());

        abort_unless($allowed, 403, 'You are not authorized to access cancelled registration upload history.');
    }

    private function scopeQuery(Builder $query, User $user, LtoRequestWorkflow $workflow): void
    {
        if ($user->isITAdmin() || $user->isLTOAdmin()) {
            return;
        }

        $area = $user->assignedArea();
        if ($area === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->isLTOStaff()) {
            $query->where('user_id', $user->id);
        } elseif ($user->isLTOSupervisor()) {
            $aliases = $workflow->areaAliases($area);
            $query->where(function (Builder $scoped) use ($user, $aliases) {
                $scoped->where('user_id', $user->id)
                    ->orWhereHas('user', fn (Builder $u) => $u->whereIn(DB::raw('UPPER(TRIM(region))'), $aliases));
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
