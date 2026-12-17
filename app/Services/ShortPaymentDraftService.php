<?php

namespace App\Services;

use App\Models\PaymentRequest;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Manages database-backed Short Payment drafts that drive Pending Short Payment dashboard counts. */
class ShortPaymentDraftService
{
    public function __construct(
        private readonly LtoRequestDraft $requestDraft,
    ) {}

    /**
     * Create (or resume) a pending Short Payment draft when the user clicks "Create RFP Short Payment".
     * Until the user clicks "Preview Request", the draft remains in `draft` status and counts as Pending.
     */
    public function startOrResume(User $user, array $recordIds, ?int $sourceRfpId = null, array $payload = []): ShortPaymentDraft
    {
        $context = $this->requestDraft->context($user, $recordIds, LtoRequestWorkflow::SHORT_PAYMENT);
        $ids = $context['records']->modelKeys();
        sort($ids);

        $resolvedSourceId = $sourceRfpId ?: $context['source_rfp']?->id;
        $created = false;

        $draft = DB::transaction(function () use ($user, $ids, $context, $resolvedSourceId, $payload, &$created) {
            $existing = $this->findMatchingOpenDraft($ids);
            if ($existing) {
                $mergedPayload = $payload !== []
                    ? array_merge(is_array($existing->payload) ? $existing->payload : [], $this->sanitizePayload($payload))
                    : $existing->payload;
                $existing->update([
                    'status' => ShortPaymentDraft::STATUS_DRAFT,
                    'previewed_at' => null,
                    'source_rfp_id' => $existing->source_rfp_id ?: $resolvedSourceId,
                    'payload' => $mergedPayload,
                ]);
                $existing->records()->sync($ids);

                return $existing->fresh('records');
            }

            $created = true;
            $draft = ShortPaymentDraft::create([
                'token' => (string) Str::uuid(),
                'user_id' => $user->id,
                'source_rfp_id' => $resolvedSourceId,
                'brand' => $context['brand'],
                'branch' => Str::limit((string) $context['branch'], 160, ''),
                'region' => $context['region'],
                'status' => ShortPaymentDraft::STATUS_DRAFT,
                'payload' => $payload !== [] ? $this->sanitizePayload($payload) : null,
            ]);
            $draft->records()->sync($ids);

            return $draft->fresh('records');
        }, 5);

        if ($created) {
            $csList = $context['records']->pluck('cs_no')->filter()->implode(', ');
            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.short_payment_draft.created',
                description: "Drafted RFP Short Payment for vehicle(s): {$csList}.",
                subject: $draft,
                subjectLabel: $csList ?: ('Draft #'.$draft->id),
                beforeState: null,
                afterState: [
                    'draft_id' => $draft->id,
                    'token' => $draft->token,
                    'status' => $draft->status,
                    'record_ids' => $ids,
                    'brand' => $draft->brand,
                    'region' => $draft->region,
                ],
                undoHandler: 'delete_short_payment_draft',
                undoPayload: ['draft_id' => $draft->id],
                actor: $user,
            );
        }

        return $draft;
    }

    /** Save partial composer input onto an active draft without clearing pending status. */
    public function savePayload(ShortPaymentDraft $draft, array $payload): ShortPaymentDraft
    {
        if ($draft->status === ShortPaymentDraft::STATUS_GENERATED) {
            return $draft;
        }

        $sanitized = $this->sanitizePayload($payload);
        $mergedPayload = array_merge(is_array($draft->payload) ? $draft->payload : [], $sanitized);
        $draft->update([
            'payload' => $mergedPayload,
        ]);

        // If the composer submitted short payment rows and at least one vehicle has a value,
        // hide/detach any group vehicles that have no short payment value from this pending draft
        // so they do not appear in the Pending Short Payment filter or group.
        if (array_key_exists('short_payments', $sanitized) && is_array($sanitized['short_payments'])) {
            $valuedRecordIds = collect($sanitized['short_payments'])
                ->filter(function (array $row): bool {
                    $hasType = trim((string) ($row['item_name'] ?? '')) !== '';
                    $rawAmount = trim((string) ($row['amount'] ?? ''));
                    $hasPositiveAmount = $rawAmount !== '' && is_numeric($rawAmount) && (float) $rawAmount > 0;

                    return $hasType || $hasPositiveAmount;
                })
                ->pluck('lto_record_id')
                ->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($valuedRecordIds !== []) {
                $existingIds = $draft->records()->pluck('lto_records.id')->map(fn ($id) => (int) $id)->all();
                $keptIds = array_values(array_intersect($existingIds, $valuedRecordIds));
                if ($keptIds !== [] && count($keptIds) !== count($existingIds)) {
                    $draft->records()->sync($keptIds);
                }
            }
        }

        return $draft->fresh('records');
    }

    /** Find an active `draft` matching the exact set of selected vehicle IDs (or overlapping if single). */
    public function findActiveForRecords(array $recordIds, ?string $token = null): ?ShortPaymentDraft
    {
        if (filled($token)) {
            $byToken = ShortPaymentDraft::query()
                ->with('records:id')
                ->where('token', $token)
                ->whereIn('status', [ShortPaymentDraft::STATUS_DRAFT, ShortPaymentDraft::STATUS_PREVIEWED])
                ->first();
            if ($byToken) {
                return $byToken;
            }
        }

        $ids = array_values(array_unique(array_map('intval', $recordIds)));
        sort($ids);
        if ($ids === []) {
            return null;
        }

        return $this->findMatchingOpenDraft($ids, ShortPaymentDraft::STATUS_DRAFT);
    }

    /** Transition matching draft(s) out of `draft` status once the user clicks "Preview Request". */
    public function markPreviewed(array $recordIds, ?string $token = null, array $payload = []): ?ShortPaymentDraft
    {
        $ids = array_values(array_unique(array_map('intval', $recordIds)));
        sort($ids);
        $now = now();
        $sanitized = $this->sanitizePayload($payload);

        $matched = null;
        if (filled($token)) {
            $matched = ShortPaymentDraft::query()
                ->where('token', $token)
                ->where('status', '!=', ShortPaymentDraft::STATUS_GENERATED)
                ->lockForUpdate()
                ->first();
            if ($matched) {
                $matched->update([
                    'status' => ShortPaymentDraft::STATUS_PREVIEWED,
                    'previewed_at' => $now,
                    'payload' => $sanitized !== [] ? array_merge(is_array($matched->payload) ? $matched->payload : [], $sanitized) : $matched->payload,
                ]);
            }
        }

        if ($ids !== []) {
            $overlapping = ShortPaymentDraft::query()
                ->where('status', ShortPaymentDraft::STATUS_DRAFT)
                ->whereHas('records', fn ($q) => $q->whereIn('lto_records.id', $ids))
                ->with('records:id')
                ->lockForUpdate()
                ->get();

            foreach ($overlapping as $draft) {
                $draftRecordIds = $draft->records->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                // Only transition drafts whose vehicles are fully covered by this previewed request.
                if (array_diff($draftRecordIds, $ids) === []) {
                    $draft->update([
                        'status' => ShortPaymentDraft::STATUS_PREVIEWED,
                        'previewed_at' => $now,
                        'payload' => $sanitized !== [] ? array_merge(is_array($draft->payload) ? $draft->payload : [], $sanitized) : $draft->payload,
                    ]);
                    $matched ??= $draft;
                }
            }
        }

        return $matched;
    }

    /** Mark matching draft(s) as generated once the user clicks "Generate Request" (`POST /rfp`). */
    public function markGenerated(array $recordIds, PaymentRequest $rfp, ?string $token = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $recordIds)));
        $now = now();
        $affectedIds = [];

        $query = ShortPaymentDraft::query()
            ->whereIn('status', [ShortPaymentDraft::STATUS_DRAFT, ShortPaymentDraft::STATUS_PREVIEWED])
            ->where(function ($q) use ($ids, $token) {
                if (filled($token)) {
                    $q->where('token', $token);
                }
                if ($ids !== []) {
                    $q->orWhereHas('records', fn ($r) => $r->whereIn('lto_records.id', $ids));
                }
            })
            ->with('records:id')
            ->lockForUpdate()
            ->get();

        foreach ($query as $draft) {
            if (filled($token) && $draft->token === $token) {
                $affectedIds[] = ['id' => $draft->id, 'previous_status' => $draft->status, 'previous_previewed_at' => $draft->previewed_at?->toDateTimeString()];
                $draft->update([
                    'status' => ShortPaymentDraft::STATUS_GENERATED,
                    'generated_rfp_id' => $rfp->id,
                    'generated_at' => $now,
                ]);

                continue;
            }
            $draftRecordIds = $draft->records->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($draftRecordIds !== [] && array_diff($draftRecordIds, $ids) === []) {
                $affectedIds[] = ['id' => $draft->id, 'previous_status' => $draft->status, 'previous_previewed_at' => $draft->previewed_at?->toDateTimeString()];
                $draft->update([
                    'status' => ShortPaymentDraft::STATUS_GENERATED,
                    'generated_rfp_id' => $rfp->id,
                    'generated_at' => $now,
                ]);
            }
        }

        return $affectedIds;
    }

    private function findMatchingOpenDraft(array $sortedIds, ?string $onlyStatus = null): ?ShortPaymentDraft
    {
        $statuses = $onlyStatus !== null
            ? [$onlyStatus]
            : [ShortPaymentDraft::STATUS_DRAFT, ShortPaymentDraft::STATUS_PREVIEWED];

        $candidates = ShortPaymentDraft::query()
            ->whereIn('status', $statuses)
            ->whereHas('records', fn ($q) => $q->whereIn('lto_records.id', $sortedIds))
            ->with('records:id')
            ->latest('id')
            ->get();

        foreach ($candidates as $candidate) {
            $candidateIds = $candidate->records->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($candidateIds === $sortedIds) {
                return $candidate;
            }
        }

        return null;
    }

    private function sanitizePayload(array $payload): array
    {
        $allowed = [
            'requested_date',
            'request_series_code',
            'request_series_code_manual',
            'to_department',
            'from_department',
            'check_pay_to',
            'liaison_officer_other',
            'convenience_fee',
            'short_payments',
        ];
        $result = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }
            if ($key === 'short_payments' && is_array($payload[$key])) {
                $rows = [];
                foreach (array_slice($payload[$key], 0, 100) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rows[] = [
                        'lto_record_id' => isset($row['lto_record_id']) ? (string) $row['lto_record_id'] : '',
                        'item_name' => isset($row['item_name']) ? Str::limit((string) $row['item_name'], 80, '') : '',
                        'plate_number' => isset($row['plate_number']) ? Str::limit((string) $row['plate_number'], 255, '') : '',
                        'item_description' => isset($row['item_description']) ? Str::limit((string) $row['item_description'], 255, '') : '',
                        'amount' => isset($row['amount']) ? Str::limit((string) $row['amount'], 30, '') : '',
                    ];
                }
                $result[$key] = $rows;
            } elseif ($key === 'request_series_code_manual') {
                $result[$key] = filter_var($payload[$key], FILTER_VALIDATE_BOOLEAN);
            } elseif (is_scalar($payload[$key]) || $payload[$key] === null) {
                $result[$key] = $payload[$key] !== null ? Str::limit((string) $payload[$key], 255, '') : '';
            }
        }

        return $result;
    }
}
