<?php

namespace App\Services;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AdminRecordMaintenance
{
    /** These are workflow stages, not a history of arbitrary edits or area transfers. */
    public function undoTarget(PaymentRequest $rfp): ?string
    {
        return match ($rfp->status) {
            'Finished' => $rfp->closed_at ? 'Registered' : 'Processing',
            'Closed', 'Completed', 'Registered' => 'Processing',
            'To be verified', 'Processing', 'Paid', 'Accomplished' => $rfp->approved_by || $rfp->approved_date
                ? 'Approved' : PaymentRequest::STATUS_FOR_APPROVAL,
            'Released' => 'Paid',
            'Approved', 'Rejected', 'Cancelled' => PaymentRequest::STATUS_FOR_APPROVAL,
            default => null,
        };
    }

    /** Include line/document changes: their writers do not always touch the request timestamp. */
    public function stateToken(PaymentRequest $rfp): string
    {
        // Detail pages may use a print-only clone with calculated attributes and fees.
        $rfp = PaymentRequest::query()->findOrFail($rfp->id);
        $items = $rfp->items()->orderBy('id')->get();
        $state = [
            $rfp->getAttributes(),
            $items->map(fn ($item) => [
                $item->getAttributes(),
                $item->record?->getAttributes(),
                $item->registrationDocuments()->orderBy('id')->get()->map->getAttributes()->all(),
            ])->all(),
            $rfp->shortPaymentRfps()->orderBy('id')->get()->map->getAttributes()->all(),
            $rfp->sourceRfp()->first()?->getAttributes(),
            $rfp->transferRequests()->orderBy('id')->get()->map->getAttributes()->all(),
        ];

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    /**
     * Batch-compute state tokens for a collection of payment requests with identical output to stateToken().
     *
     * @param  iterable<int, PaymentRequest>  $rfps
     * @return array<int, string>
     */
    public function stateTokensFor(iterable $rfps): array
    {
        $ids = collect($rfps)
            ->filter(fn ($rfp) => $rfp instanceof PaymentRequest && $rfp->exists)
            ->pluck('id')
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $freshRfps = PaymentRequest::query()->whereKey($ids)->get()->keyBy('id');
        $itemsByRfp = PaymentRequestItem::query()
            ->whereIn('payment_request_id', $ids)
            ->with('record')
            ->orderBy('id')
            ->get()
            ->groupBy('payment_request_id');
        $itemIds = $itemsByRfp->flatten(1)->pluck('id')->all();
        $docsByItem = $itemIds !== []
            ? VehicleRegistrationDocument::query()
                ->whereIn('payment_request_item_id', $itemIds)
                ->orderBy('id')
                ->get()
                ->groupBy('payment_request_item_id')
            : collect();
        $shortPaymentsByRfp = PaymentRequest::query()
            ->whereIn('source_rfp_id', $ids)
            ->orderBy('id')
            ->get()
            ->groupBy('source_rfp_id');
        $sourceIds = $freshRfps->pluck('source_rfp_id')->filter()->unique()->values()->all();
        $sourcesById = $sourceIds !== []
            ? PaymentRequest::query()->whereKey($sourceIds)->get()->keyBy('id')
            : collect();
        $transfersByRfp = AreaTransferRequest::query()
            ->whereIn('payment_request_id', $ids)
            ->orderBy('id')
            ->get()
            ->groupBy('payment_request_id');

        $tokens = [];
        foreach ($ids as $id) {
            $fresh = $freshRfps->get($id);
            if (! $fresh) {
                continue;
            }
            $items = $itemsByRfp->get($id, collect());
            $state = [
                $fresh->getAttributes(),
                $items->map(fn (PaymentRequestItem $item) => [
                    $item->getAttributes(),
                    $item->record?->getAttributes(),
                    $docsByItem->get($item->id, collect())->map->getAttributes()->all(),
                ])->all(),
                $shortPaymentsByRfp->get($id, collect())->map->getAttributes()->all(),
                $fresh->source_rfp_id ? $sourcesById->get($fresh->source_rfp_id)?->getAttributes() : null,
                $transfersByRfp->get($id, collect())->map->getAttributes()->all(),
            ];
            $tokens[$id] = hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
        }

        return $tokens;
    }

    public function undo(PaymentRequest $rfp, User $actor, string $stateToken): string
    {
        Gate::forUser($actor)->authorize('administer-processing-records');

        return DB::transaction(function () use ($rfp, $actor, $stateToken) {
            $current = $this->lockRequest($rfp);
            $this->assertCurrent($current, $stateToken);
            $target = $this->undoTarget($current);
            if ($target === null) {
                $this->fail('This request is already at its first workflow stage. Use Remove Request to remove an incorrect submission.');
            }
            $this->assertNoPendingTransfer($current);

            if ($current->request_type === LtoRequestWorkflow::REGISTRATION && ! in_array($target, ['Closed', 'Completed', 'Registered'], true)
                && $current->shortPaymentRfps()->whereNotIn('status', ['Cancelled', 'Rejected'])->exists()) {
                $this->fail('Remove the linked short payment requests before undoing this registration step.');
            }

            $records = $this->records($current, $actor)->orderBy('lto_records.id')->lockForUpdate()->get();
            $this->assertRecordsNoPendingTransfer($records);
            if ($current->request_type === LtoRequestWorkflow::REGISTRATION
                && in_array($current->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)
                && ! in_array($target, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                $workflowBlockers = app(AdminUndoPrerequisiteService::class)->evaluateWorkflowUndoPrerequisites($current, $target);
                if ($workflowBlockers !== []) {
                    $this->fail($workflowBlockers[0]['message']);
                }
            }
            if (in_array($current->status, ['Rejected', 'Cancelled'], true)) {
                foreach ($records as $record) {
                    if ($this->requestsForRecord($record)->whereKeyNot($current->id)
                        ->where('request_type', $current->request_type)
                        ->whereNotIn('status', ['Rejected', 'Cancelled'])->exists()) {
                        $this->fail('Another request already covers a vehicle in this batch. Remove that request before restoring this one.');
                    }
                }
            }

            $from = $current->status;
            $updates = ['status' => $target, 'finished_by' => null, 'finished_at' => null];
            if (! in_array($target, ['Closed', 'Completed', 'Registered'], true)) {
                $updates += ['closed_by' => null, 'closed_at' => null];
                $this->clearVerification($current);
            }
            if ($target === PaymentRequest::STATUS_FOR_APPROVAL) {
                $updates += [
                    'approved_by' => null, 'approved_date' => null,
                    'short_payment_decision' => null, 'short_payment_decided_by' => null,
                    'short_payment_decided_at' => null, 'short_payment_decision_notes' => null,
                ];
            }
            $updates['notes'] = trim(($current->notes ? $current->notes."\n" : '')
                ."Workflow step undone by {$actor->name}: {$from} -> {$target} on ".now('Asia/Manila')->format('M d, Y g:i A'));
            $current->update($updates);

            // An accomplished short payment can be undone after its parent has closed.
            // Reopen that parent too, so an unpaid batch is never left marked complete.
            if ($current->request_type === LtoRequestWorkflow::SHORT_PAYMENT
                && ! $this->isPaid($target) && $current->source_rfp_id) {
                $source = PaymentRequest::query()->findOrFail($current->source_rfp_id);
                if (in_array($source->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)) {
                    $this->assertNoPendingTransfer($source);
                    $source->update([
                        'status' => 'Processing', 'closed_by' => null, 'closed_at' => null,
                        'finished_by' => null, 'finished_at' => null,
                        'notes' => trim(($source->notes ? $source->notes."\n" : '')
                            ."Reopened by {$actor->name} after undoing short payment {$current->rfp_number}."),
                    ]);
                    $this->clearVerification($source);
                    $records = $records->merge($this->records($source, $actor)
                        ->orderBy('lto_records.id')->lockForUpdate()->get())->unique('id');
                }
            }

            $this->syncRecords($records, $actor);

            return $target;
        });
    }

    public function remove(PaymentRequest $rfp, User $actor, string $stateToken): void
    {
        Gate::forUser($actor)->authorize('administer-processing-records');

        DB::transaction(function () use ($rfp, $actor, $stateToken) {
            $current = $this->lockRequest($rfp);
            $this->assertCurrent($current, $stateToken);
            if ($current->shortPaymentRfps()->exists()) {
                $this->fail('Remove the linked short payment requests before removing this registration request.');
            }
            $this->assertNoPendingTransfer($current);
            $records = $this->records($current, $actor)->orderBy('lto_records.id')->lockForUpdate()->get();
            $this->assertRecordsNoPendingTransfer($records);
            $removeBlockers = app(AdminUndoPrerequisiteService::class)->evaluateRequestRemovalPrerequisites($current);
            if ($removeBlockers !== []) {
                $this->fail($removeBlockers[0]['message']);
            }
            $files = $current->items->flatMap(fn ($item) => $item->registrationDocuments
                ->map(fn ($document) => $document->only(['disk', 'path'])))->all();
            $transferIds = $current->transferRequests()->whereNull('lto_record_id')->pluck('id');
            $files = array_merge($files, AreaTransferDocument::query()->whereIn('area_transfer_request_id', $transferIds)
                ->get(['disk', 'path'])->map(fn ($document) => $document->only(['disk', 'path']))->all());
            foreach (DB::table('admin_timeline_undo_audits')->where('payment_request_id', $current->id)->pluck('previous_state') as $state) {
                $document = json_decode($state, true)['document'] ?? null;
                if (is_array($document) && ! empty($document['disk']) && ! empty($document['path'])) {
                    $files[] = ['disk' => $document['disk'], 'path' => $document['path']];
                }
            }

            $rfpRow = $current->getAttributes();
            $itemRows = $current->items->map(fn ($item) => $item->getAttributes())->all();
            $docSnapshots = [];
            foreach ($current->items as $item) {
                foreach ($item->registrationDocuments as $document) {
                    $docSnapshots[] = [
                        'row' => $document->getAttributes(),
                        'archive' => UserActivityLogger::archiveFile($document->disk, $document->path),
                    ];
                }
            }
            $vehicleSnapshots = [];
            foreach ($records as $rec) {
                $vehicleSnapshots[$rec->id] = $rec->only(['status', 'request_series_code', 'short_payment_amount', 'short_payment_status', 'updated_by']);
            }
            $refLabel = $current->request_series_code ?: $current->rfp_number;

            // Clean up any cancelled registration upload history linked to this request or its vehicle items.
            if (\Illuminate\Support\Facades\Schema::hasTable('cancelled_registration_upload_records')) {
                $deletedItemIds = $current->items->pluck('id')->map(fn ($id) => (string) $id)->all();
                DB::table('cancelled_registration_upload_records')
                    ->where(function ($q) use ($current, $deletedItemIds) {
                        if (\Illuminate\Support\Facades\Schema::hasColumn('cancelled_registration_upload_records', 'payment_request_id')) {
                            $q->where('payment_request_id', $current->id);
                        }
                        if ($deletedItemIds !== []) {
                            $q->orWhere(function ($sub) use ($deletedItemIds) {
                                $sub->whereIn('item_id', $deletedItemIds);
                                if (\Illuminate\Support\Facades\Schema::hasColumn('cancelled_registration_upload_records', 'subject_type')) {
                                    $sub->where(fn ($st) => $st->where('subject_type', 'payment_request_item')->orWhereNull('subject_type'));
                                }
                            });
                        }
                    })
                    ->delete();
            }

            // Shared transfer rows survive with their vehicle; their request FK becomes null.
            $current->transferRequests()->whereNull('lto_record_id')->delete();
            $current->delete();
            $this->syncRecords($records, $actor);

            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.deleted',
                description: "Deleted request {$refLabel} ({$rfpRow['request_type']}).",
                subject: null,
                subjectLabel: $refLabel,
                beforeState: ['id' => $rfpRow['id'], 'rfp_number' => $rfpRow['rfp_number'], 'request_series_code' => $rfpRow['request_series_code'], 'status' => $rfpRow['status'], 'total_amount' => $rfpRow['total_amount']],
                afterState: null,
                undoHandler: 'undo_rfp_deleted',
                undoPayload: [
                    'rfp' => $rfpRow,
                    'items' => $itemRows,
                    'documents' => $docSnapshots,
                    'vehicles' => $vehicleSnapshots,
                ],
                actor: $actor,
            );

            DB::afterCommit(fn () => app(AdminArchivedDocumentCleanup::class)->cleanup($files));
        });
    }

    private function lockRequest(PaymentRequest $rfp): PaymentRequest
    {
        // The source is older than its short payments. Lock the whole family in ID order.
        $fresh = PaymentRequest::query()->findOrFail($rfp->id);
        $rootId = $fresh->source_rfp_id ?: $fresh->id;
        $family = PaymentRequest::query()->where(fn (Builder $query) => $query
            ->whereKey($rootId)->orWhere('source_rfp_id', $rootId)->orWhere('id', $fresh->id))
            ->orderBy('id')->lockForUpdate()->get();
        $current = $family->firstWhere('id', $fresh->id);
        abort_unless($current, 404);
        $current->setRelation('items', $current->items()->orderBy('id')->lockForUpdate()->get());
        $current->items->load('registrationDocuments');

        return $current;
    }

    private function records(PaymentRequest $rfp, User $actor): Builder
    {
        return $rfp->request_type === LtoRequestWorkflow::SHORT_PAYMENT
            ? app(LtoRequestWorkflow::class)->shortPaymentRecords($rfp, $actor)
            : LtoRecord::query()->whereIn('id', $rfp->items->pluck('lto_record_id')->filter());
    }

    private function requestsForRecord(LtoRecord $record): Builder
    {
        return PaymentRequest::query()->where(function (Builder $query) use ($record) {
            $query->whereHas('items', fn (Builder $items) => $items->where('lto_record_id', $record->id))
                ->orWhere(fn (Builder $short) => $short->where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)
                    ->whereJsonContains('rate_snapshot->short_payment_record_ids', $record->id));
            if (filled($record->request_series_code)) {
                $query->orWhere(fn (Builder $legacy) => $legacy->where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)
                    ->whereNull('rate_snapshot->short_payment_record_ids')
                    ->where('request_series_code', $record->request_series_code));
            }
        });
    }

    private function syncRecords(Collection $records, User $actor): void
    {
        foreach ($records as $record) {
            $requests = $this->requestsForRecord($record)->whereNotIn('status', ['Rejected', 'Cancelled'])
                ->orderByDesc('id')->get();
            $registration = $requests->firstWhere('request_type', LtoRequestWorkflow::REGISTRATION);
            $short = $requests->firstWhere('request_type', LtoRequestWorkflow::SHORT_PAYMENT);
            $unpaidShort = $requests->first(fn ($request) => $request->request_type === LtoRequestWorkflow::SHORT_PAYMENT
                && ! $this->isPaid($request->status));
            $trackingShort = $unpaidShort ?? $short;
            $latest = $unpaidShort ?? $short ?? $registration;
            $closed = ($record->wasImportedClosed() || ($registration && in_array($registration->status, ['Closed', 'Completed', 'Registered', 'Finished'], true)))
                && $record->registrationRequirementsComplete();
            $updates = [
                'updated_by' => $actor->id,
                'short_payment_status' => $trackingShort?->status ?? 'None',
                'short_payment_amount' => $trackingShort ? $trackingShort->items()->where('lto_record_id', $record->id)->sum('amount') : 0,
            ];
            if ($latest || ! $record->wasImportedClosed()) {
                $updates += ['request_series_code' => $latest?->request_series_code];
            }
            $updates['status'] = match (true) {
                $unpaidShort !== null => LtoRequestWorkflow::FOR_SHORT_PAYMENT,
                $closed => 'Registered',
                $registration !== null => in_array($registration->status, [PaymentRequest::STATUS_FOR_APPROVAL, 'Approved'], true)
                    ? 'Funds Requested' : 'Under Registration',
                default => 'Encoded',
            };
            if (! $record->wasImportedClosed()) {
                $updates['yana_status'] = $closed ? 'Registered' : 'For Request';
            }
            $record->update($updates);
        }
    }

    private function clearVerification(PaymentRequest $rfp): void
    {
        $rfp->items()->update(['registration_verified_by' => null, 'registration_verified_at' => null]);
    }

    private function assertCurrent(PaymentRequest $rfp, string $token): void
    {
        if (! hash_equals($this->stateToken($rfp), $token)) {
            $this->fail('This request changed after you opened the page. Refresh it and review the latest details before trying again.');
        }
    }

    private function assertNoPendingTransfer(PaymentRequest $rfp): void
    {
        if ($rfp->transfer_status === AreaTransferRequest::STATUS_AWAITING_APPROVAL
            || $rfp->activeTransferRequest()->exists()
            || $rfp->items()->whereHas('record.activeTransferRequest')->exists()) {
            $this->fail('Resolve the pending area transfer before changing this request.');
        }
    }

    private function isPaid(string $status): bool
    {
        return in_array($status, ['Paid', 'Accomplished', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'], true);
    }

    private function assertRecordsNoPendingTransfer(Collection $records): void
    {
        if (LtoRecord::query()->whereKey($records->modelKeys())
            ->where(fn (Builder $query) => $query
                ->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                ->orWhereHas('activeTransferRequest'))->exists()) {
            $this->fail('Resolve the pending vehicle area transfer before changing this request.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['maintenance' => $message]);
    }
}
