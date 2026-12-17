<?php

namespace App\Services;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\DealershipBranch;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Models\VehicleRegistrationDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Universal transactional undo dispatcher accessible strictly to active IT Admin accounts. */
class AdminActivityUndoService
{
    public function __construct(
        private readonly VehicleRegistrationWorkflow $registrationWorkflow,
        private readonly AdminUndoPrerequisiteService $prerequisites = new AdminUndoPrerequisiteService,
    ) {}

    public function undo(UserActivityLog $log, User $admin, ?string $notes = null): string
    {
        if (! $admin->isITAdmin() || strtolower(trim((string) $admin->status)) !== 'active') {
            abort(403, 'Only active IT Admin accounts can undo logged user actions.');
        }

        $stepLabel = null;
        $autoResolved = [];
        $summary = DB::transaction(function () use ($log, $admin, $notes, &$stepLabel, &$autoResolved): string {
            $locked = UserActivityLog::query()->whereKey($log->id)->lockForUpdate()->firstOrFail();
            if ($locked->undone_at !== null) {
                throw ValidationException::withMessages([
                    'undo' => 'This action has already been undone.',
                ]);
            }
            if (! $locked->canBeUndone()) {
                throw ValidationException::withMessages([
                    'undo' => 'This logged action does not support automatic undo.',
                ]);
            }

            $eval = $this->prerequisites->evaluateLogUndo($locked, $admin);
            $stepLabel = $eval['step_label'] ?? null;

            // Seamlessly auto-undo any later active undoable actions in the same request/subject group (strict LIFO order).
            $visited = [$locked->id => true];
            $laterLogs = $this->laterActiveGroupLogs($locked);
            foreach ($laterLogs as $laterLog) {
                if (isset($visited[$laterLog->id])) {
                    continue;
                }
                $visited[$laterLog->id] = true;
                $laterLocked = UserActivityLog::query()->whereKey($laterLog->id)->lockForUpdate()->first();
                if (! $laterLocked || ! $laterLocked->canBeUndone()) {
                    continue;
                }
                $laterPayload = is_array($laterLocked->undo_payload) ? $laterLocked->undo_payload : [];
                $laterPrereqs = $this->autoResolveHandlerPrerequisites((string) $laterLocked->undo_handler, $laterPayload, $admin);
                $autoResolved = array_merge($autoResolved, $laterPrereqs);
                $laterSummary = $this->dispatchUndoHandler((string) $laterLocked->undo_handler, $laterPayload, $admin);
                $laterLocked->update([
                    'undone_at' => now(),
                    'undone_by' => $admin->id,
                    'undone_by_name' => $admin->name,
                    'undo_notes' => "Auto-undone as prerequisite before undoing log #{$locked->id}.",
                ]);
                $autoResolved[] = "Undid later action #{$laterLocked->id}: {$laterSummary}";
            }

            $payload = is_array($locked->undo_payload) ? $locked->undo_payload : [];
            $prereqNotes = $this->autoResolveHandlerPrerequisites((string) $locked->undo_handler, $payload, $admin);
            $autoResolved = array_merge($autoResolved, $prereqNotes);

            $result = $this->dispatchUndoHandler((string) $locked->undo_handler, $payload, $admin);

            $locked->update([
                'undone_at' => now(),
                'undone_by' => $admin->id,
                'undone_by_name' => $admin->name,
                'undo_notes' => filled($notes)
                    ? trim((string) $notes)
                    : ($autoResolved !== [] ? 'Prerequisites resolved automatically.' : null),
            ]);

            if ($autoResolved !== []) {
                return $result.' (Prerequisites resolved: '.count($autoResolved).')';
            }

            return $result;
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        $stepSuffix = $stepLabel ? " [step {$stepLabel}]" : '';
        UserActivityLogger::record(
            module: 'Admin',
            action: 'admin.activity.undone',
            description: "Undid log #{$log->id}{$stepSuffix} ({$log->action}): {$summary}",
            subject: $log,
            subjectLabel: $log->subject_label ?: ("Log #{$log->id}"),
            beforeState: ['undone_log_id' => $log->id, 'original_action' => $log->action, 'step' => $stepLabel],
            afterState: ['summary' => $summary, 'notes' => $notes, 'auto_resolved' => $autoResolved],
            actor: $admin,
            paymentRequestId: $log->payment_request_id,
            isAdminUndo: true,
        );

        return $summary;
    }

    private function dispatchUndoHandler(string $handler, array $payload, User $admin): string
    {
        return match ($handler) {
            'delete_short_payment_draft' => $this->undoShortPaymentDraftCreated($payload),
            'restore_short_payment_draft' => $this->restoreShortPaymentDraft($payload),
            'undo_vehicle_created' => $this->undoVehicleCreated($payload),
            'undo_vehicle_updated' => $this->undoVehicleUpdated($payload, $admin),
            'undo_vehicle_deleted' => $this->undoVehicleDeleted($payload),
            'undo_vehicle_imported' => $this->undoVehicleImported($payload),
            'undo_original_cr' => $this->undoOriginalCr($payload, $admin),
            'undo_bank_transmittal' => $this->undoBankTransmittal($payload),
            'undo_rfp_created' => $this->undoRfpCreated($payload),
            'undo_rfp_deleted' => $this->undoRfpDeleted($payload),
            'undo_rfp_state' => $this->undoRfpState($payload),
            'undo_registration_document_uploaded' => $this->undoRegistrationDocUploaded($payload),
            'undo_registration_document_undone' => $this->undoRegistrationDocUndone($payload),
            'undo_registration_item_state' => $this->undoRegistrationItemState($payload, $admin),
            'undo_imported_document_uploaded' => $this->undoImportedDocUploaded($payload),
            'undo_imported_document_undone' => $this->undoImportedDocUndone($payload),
            'undo_transfer_created' => $this->undoTransferCreated($payload),
            'undo_transfer_state' => $this->undoTransferState($payload),
            'undo_transfer_deleted' => $this->undoTransferDeleted($payload),
            'undo_transfer_document_undone' => $this->undoTransferDocUndone($payload),
            'undo_transmittal_created' => $this->undoTransmittalCreated($payload),
            'undo_transmittal_state' => $this->undoTransmittalState($payload),
            'undo_transmittal_deleted' => $this->undoTransmittalDeleted($payload),
            'undo_dealer_receipt_state' => $this->undoDealerReceiptState($payload),
            'undo_dealer_receipt_document_uploaded' => $this->undoDealerReceiptDocUploaded($payload),
            'undo_dealer_receipt_document_undone' => $this->undoDealerReceiptDocUndone($payload),
            'undo_fee_row_updated' => $this->undoFeeRowUpdated($payload),
            'undo_area_fee_updated' => $this->undoAreaFeeUpdated($payload),
            'undo_branch_created' => $this->undoBranchCreated($payload),
            'undo_user_created' => $this->undoUserCreated($payload, $admin),
            'undo_user_updated' => $this->undoUserUpdated($payload),
            'undo_user_deleted' => $this->undoUserDeleted($payload),
            'undo_profile_updated' => $this->undoProfileUpdated($payload),
            default => throw ValidationException::withMessages([
                'undo' => "Unsupported undo handler '{$handler}'.",
            ]),
        };
    }

    /** @return \Illuminate\Support\Collection<int, UserActivityLog> */
    private function laterActiveGroupLogs(UserActivityLog $locked): \Illuminate\Support\Collection
    {
        $groupKey = $this->prerequisites->groupKeyForLog($locked);
        if ($groupKey === null) {
            return collect();
        }

        $query = UserActivityLog::query()
            ->where('id', '>', $locked->id)
            ->where('is_undoable', true)
            ->whereNull('undone_at')
            ->where('is_admin_undo', false)
            ->orderByDesc('id');

        if (str_starts_with($groupKey, 'rfp:')) {
            $rfpId = (int) substr($groupKey, 4);
            $query->where(function ($q) use ($rfpId) {
                $q->where('payment_request_id', $rfpId)
                    ->orWhere(fn ($sub) => $sub->where('subject_type', PaymentRequest::class)->where('subject_id', $rfpId));
            });
        } elseif (str_contains($groupKey, ':')) {
            [$type, $id] = explode(':', $groupKey, 2);
            $query->where('subject_type', $type)->where('subject_id', (int) $id);
        } else {
            return collect();
        }

        return $query->get();
    }

    /**
     * Automatically and transactionally resolve cross-entity prerequisites so IT Admin undo never errors.
     *
     * @return array<int, string>
     */
    private function autoResolveHandlerPrerequisites(string $handler, array $payload, User $admin): array
    {
        $notes = [];

        switch ($handler) {
            case 'delete_short_payment_draft':
                $draft = ShortPaymentDraft::query()->lockForUpdate()->find($payload['draft_id'] ?? 0);
                if ($draft && $draft->status === ShortPaymentDraft::STATUS_GENERATED) {
                    if ($draft->generated_rfp_id) {
                        $genRfp = PaymentRequest::query()->lockForUpdate()->find($draft->generated_rfp_id);
                        if ($genRfp) {
                            $ref = $genRfp->request_series_code ?: $genRfp->rfp_number;
                            $genRfp->delete();
                            $notes[] = "Removed generated Short Payment {$ref}";
                        }
                    }
                    $draft->update(['status' => ShortPaymentDraft::STATUS_DRAFT, 'generated_rfp_id' => null, 'generated_at' => null]);
                }
                break;

            case 'undo_rfp_created':
                $rfp = PaymentRequest::query()->with('items')->lockForUpdate()->find($payload['rfp_id'] ?? 0);
                if ($rfp) {
                    $notes = array_merge($notes, $this->resolveRequestPrerequisites($rfp, $admin, removeAllShortPayments: true, clearTransmittals: $rfp->request_type === LtoRequestWorkflow::REGISTRATION));
                }
                break;

            case 'undo_rfp_state':
                $rfpMap = is_array($payload['rfps'] ?? null) ? $payload['rfps'] : [];
                if ($rfpMap === [] && ! empty($payload['rfp_id']) && is_array($payload['before'] ?? null)) {
                    $rfpMap[(int) $payload['rfp_id']] = $payload['before'];
                }
                foreach ($rfpMap as $rfpId => $before) {
                    $rfp = PaymentRequest::query()->with('items')->lockForUpdate()->find((int) $rfpId);
                    if (! $rfp) {
                        continue;
                    }
                    $targetStatus = is_array($before) && isset($before['status']) ? (string) $before['status'] : (string) $rfp->status;
                    $clearTransmittals = $rfp->request_type === LtoRequestWorkflow::REGISTRATION
                        && ! in_array($targetStatus, ['Closed', 'Completed', 'Registered', 'Finished'], true);
                    $notes = array_merge($notes, $this->resolveRequestPrerequisites($rfp, $admin, removeAllShortPayments: false, clearTransmittals: $clearTransmittals));
                }
                break;

            case 'undo_registration_document_uploaded':
            case 'undo_registration_item_state':
                $rfp = ! empty($payload['rfp_id']) ? PaymentRequest::query()->with('items')->lockForUpdate()->find((int) $payload['rfp_id']) : null;
                if ($rfp) {
                    $notes = array_merge($notes, $this->resolveRequestPrerequisites($rfp, $admin, removeAllShortPayments: false, clearTransmittals: false));
                }
                if (! empty($payload['record_id'])) {
                    $notes = array_merge($notes, $this->clearBlockingTransmittalsForRecords([(int) $payload['record_id']], $admin));
                }
                break;

            case 'undo_original_cr':
            case 'undo_vehicle_updated':
            case 'undo_imported_document_uploaded':
                if (! empty($payload['record_id'])) {
                    $notes = array_merge($notes, $this->clearBlockingTransmittalsForRecords([(int) $payload['record_id']], $admin));
                }
                break;

            case 'undo_transmittal_created':
            case 'undo_transmittal_state':
                $trId = (int) ($payload['transmittal_id'] ?? 0);
                if ($trId > 0) {
                    $tr = CustomerTransmittal::query()->lockForUpdate()->find($trId);
                    if ($tr) {
                        $notes = array_merge($notes, $this->resolveTransmittalPrerequisites($tr, $admin, clearScan: $handler === 'undo_transmittal_created'));
                    }
                }
                break;

            case 'undo_vehicle_created':
                $recId = (int) ($payload['record_id'] ?? 0);
                if ($recId > 0) {
                    $notes = array_merge($notes, $this->clearBlockingTransmittalsForRecords([$recId], $admin));
                    $linkedRfpIds = PaymentRequestItem::query()->where('lto_record_id', $recId)->pluck('payment_request_id')->unique()->all();
                    foreach (PaymentRequest::query()->whereKey($linkedRfpIds)->orderByDesc('id')->lockForUpdate()->get() as $linkedRfp) {
                        $notes = array_merge($notes, $this->resolveRequestPrerequisites($linkedRfp, $admin, removeAllShortPayments: true, clearTransmittals: false));
                        $linkedRfp->delete();
                        $notes[] = 'Removed linked RFP '.($linkedRfp->request_series_code ?: $linkedRfp->rfp_number);
                    }
                    AreaTransferRequest::query()->where('lto_record_id', $recId)->delete();
                }
                break;
        }

        return $notes;
    }

    /**
     * Public helper: resolve blocking short payments, drafts, transfers, and transmittals for an RFP inside a transaction.
     *
     * @return array<int, string>
     */
    public function resolveRequestPrerequisites(PaymentRequest $rfp, User $admin, bool $removeAllShortPayments = false, bool $clearTransmittals = true): array
    {
        $notes = [];

        $spQuery = $rfp->shortPaymentRfps()->orderByDesc('id')->lockForUpdate();
        if (! $removeAllShortPayments) {
            $spQuery->whereNotIn('status', ['Cancelled', 'Rejected']);
        }
        foreach ($spQuery->get() as $sp) {
            $ref = $sp->request_series_code ?: $sp->rfp_number;
            $sp->delete();
            $notes[] = "Removed linked Short Payment {$ref}";
        }

        if ($rfp->request_type === LtoRequestWorkflow::REGISTRATION) {
            $drafts = ShortPaymentDraft::query()
                ->where('source_rfp_id', $rfp->id)
                ->whereIn('status', [ShortPaymentDraft::STATUS_DRAFT, ShortPaymentDraft::STATUS_PREVIEWED])
                ->lockForUpdate()
                ->get();
            foreach ($drafts as $draft) {
                $draft->records()->detach();
                $draft->delete();
                $notes[] = "Removed pending Short Payment draft #{$draft->id}";
            }
        }

        $recordIds = $rfp->items()->pluck('lto_record_id')->filter()->unique()->values()->all();

        $pendingTransfers = AreaTransferRequest::query()
            ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
            ->where(function ($q) use ($rfp, $recordIds) {
                $q->where('payment_request_id', $rfp->id);
                if ($recordIds !== []) {
                    $q->orWhereIn('lto_record_id', $recordIds);
                }
            })
            ->lockForUpdate()
            ->get();
        foreach ($pendingTransfers as $tr) {
            $tr->update(['status' => AreaTransferRequest::STATUS_CANCELLED, 'responded_by' => $admin->id, 'responded_at' => now(), 'response_notes' => 'Auto-cancelled as undo prerequisite by IT Admin.']);
            $notes[] = 'Cancelled pending transfer #'.$tr->id;
        }
        if ($rfp->transfer_status === AreaTransferRequest::STATUS_AWAITING_APPROVAL) {
            $rfp->update(['transfer_status' => null]);
        }
        if ($recordIds !== []) {
            LtoRecord::query()->whereKey($recordIds)->where('transfer_status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->update(['transfer_status' => null]);
        }

        if ($clearTransmittals && $recordIds !== []) {
            $notes = array_merge($notes, $this->clearBlockingTransmittalsForRecords($recordIds, $admin));
        }

        return $notes;
    }

    /**
     * Public helper: clear dealer receipts, bank receipts, signed scans, and unlink/delete blocking transmittals for records.
     *
     * @param  array<int, int>  $recordIds
     * @return array<int, string>
     */
    public function clearBlockingTransmittalsForRecords(array $recordIds, User $admin): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
        if ($ids === []) {
            return [];
        }

        $notes = $this->clearDealerReceiptsForRecords($ids, $admin);
        $records = LtoRecord::query()->whereKey($ids)->lockForUpdate()->get();
        $transmittalCols = [
            'customer_transmittal_id',
            'or_cr_transmittal_id',
            'physical_plate_transmittal_id',
            'original_cr_transmittal_id',
            'transferred_transmittal_id',
        ];
        $transmittalIds = [];
        foreach ($records as $rec) {
            $updates = [];
            foreach ($transmittalCols as $col) {
                if (! empty($rec->{$col})) {
                    $transmittalIds[] = (int) $rec->{$col};
                    $updates[$col] = null;
                }
            }
            if ($rec->customer_transmittal_includes_plate) {
                $updates['customer_transmittal_includes_plate'] = false;
            }
            if ($updates !== []) {
                $rec->update($updates);
            }
        }

        $transmittalIds = array_values(array_unique($transmittalIds));
        foreach (CustomerTransmittal::query()->whereKey($transmittalIds)->lockForUpdate()->get() as $tr) {
            $stillLinked = LtoRecord::query()
                ->where('customer_transmittal_id', $tr->id)
                ->orWhere('or_cr_transmittal_id', $tr->id)
                ->orWhere('physical_plate_transmittal_id', $tr->id)
                ->orWhere('original_cr_transmittal_id', $tr->id)
                ->orWhere('transferred_transmittal_id', $tr->id)
                ->exists();
            $ref = $tr->reference();
            if (! $stillLinked) {
                AreaTransferRequest::query()->where('return_transmittal_id', $tr->id)->update(['return_transmittal_id' => null]);
                $tr->delete();
                $notes[] = "Removed unlinked transmittal {$ref}";
            } else {
                $notes[] = "Unlinked vehicle(s) from transmittal {$ref}";
            }
        }

        return $notes;
    }

    /**
     * Public helper: clear dealer receipts, bank receipt, and optionally signed scan on a transmittal.
     *
     * @return array<int, string>
     */
    public function resolveTransmittalPrerequisites(CustomerTransmittal $transmittal, User $admin, bool $clearScan = false): array
    {
        $notes = [];
        $linkedIds = LtoRecord::query()
            ->where('customer_transmittal_id', $transmittal->id)
            ->orWhere('or_cr_transmittal_id', $transmittal->id)
            ->orWhere('physical_plate_transmittal_id', $transmittal->id)
            ->orWhere('original_cr_transmittal_id', $transmittal->id)
            ->orWhere('transferred_transmittal_id', $transmittal->id)
            ->pluck('id')
            ->all();

        $notes = array_merge($notes, $this->clearDealerReceiptsForRecords($linkedIds, $admin));

        if (filled($transmittal->bank_receipt_path)) {
            UserActivityLogger::archiveFile($transmittal->bank_receipt_disk, $transmittal->bank_receipt_path);
            $transmittal->update([
                'bank_receipt_disk' => null,
                'bank_receipt_path' => null,
                'bank_receipt_original_name' => null,
                'bank_receipt_mime_type' => null,
                'bank_receipt_size' => null,
                'bank_receipt_uploaded_by' => null,
                'bank_receipt_uploaded_at' => null,
            ]);
            if ($linkedIds !== []) {
                LtoRecord::query()->whereKey($linkedIds)->update([
                    'bank_transmittal_completed_at' => null,
                    'bank_transmittal_completed_by' => null,
                ]);
            }
            $notes[] = "Cleared Bank Receipt on {$transmittal->reference()}";
        }

        if ($clearScan && filled($transmittal->path)) {
            UserActivityLogger::archiveFile($transmittal->disk, $transmittal->path);
            $transmittal->update([
                'status' => CustomerTransmittal::STATUS_PENDING,
                'disk' => null,
                'path' => null,
                'original_name' => null,
                'mime_type' => null,
                'size' => null,
                'uploaded_by' => null,
                'transmitted_at' => null,
            ]);
            $notes[] = "Cleared Signed Scan on {$transmittal->reference()}";
        }

        return $notes;
    }

    /**
     * Public helper: clear dealer receipt confirmations and uploaded documents for given vehicle IDs.
     *
     * @param  array<int, int>  $recordIds
     * @return array<int, string>
     */
    public function clearDealerReceiptsForRecords(array $recordIds, User $admin): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
        if ($ids === []) {
            return [];
        }

        $notes = [];
        foreach (LtoRecord::query()->whereKey($ids)->lockForUpdate()->get() as $rec) {
            if ($rec->dealer_receipt_saved_at !== null || $rec->dealer_receipt_completed_at !== null || $rec->dealer_received_or_at !== null || $rec->dealer_received_cr_at !== null || $rec->dealer_received_plate_at !== null) {
                $rec->forceFill([
                    'dealer_receiving_stages' => null,
                    'dealer_received_or_at' => null,
                    'dealer_received_cr_at' => null,
                    'dealer_received_plate_at' => null,
                    'dealer_receipt_completed_at' => null,
                    'dealer_receipt_saved_at' => null,
                    'dealer_receipt_updated_by' => $admin->id,
                ])->save();
                $notes[] = "Cleared Dealer Receipt confirmation on CS #{$rec->cs_no}";
            }
        }

        $docs = DealerReceiptDocument::query()->whereIn('lto_record_id', $ids)->lockForUpdate()->get();
        foreach ($docs as $doc) {
            UserActivityLogger::archiveFile($doc->disk, $doc->path);
            $doc->delete();
            $notes[] = "Removed Dealer Receipt document ({$doc->original_name})";
        }

        return $notes;
    }

    private function undoShortPaymentDraftCreated(array $payload): string
    {
        $draft = ShortPaymentDraft::query()->lockForUpdate()->find($payload['draft_id'] ?? 0);
        if (! $draft) {
            return 'Short Payment draft was already removed.';
        }
        if ($draft->status === ShortPaymentDraft::STATUS_GENERATED) {
            throw ValidationException::withMessages(['undo' => 'Cannot remove a draft that already generated an RFP. Undo the RFP first.']);
        }
        $draft->records()->detach();
        $draft->delete();

        return "Removed pending Short Payment draft #{$draft->id}.";
    }

    private function restoreShortPaymentDraft(array $payload): string
    {
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Draft snapshot missing.']);
        }
        $recordIds = array_values(array_unique(array_map('intval', (array) ($payload['record_ids'] ?? []))));
        if (! ShortPaymentDraft::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('short_payment_drafts')->insert($this->normalizeDbRow($row));
        }
        $existingRecords = LtoRecord::query()->whereKey($recordIds)->pluck('id')->all();
        foreach ($existingRecords as $rid) {
            DB::table('short_payment_draft_records')->insertOrIgnore([
                'short_payment_draft_id' => $row['id'],
                'lto_record_id' => $rid,
            ]);
        }

        return "Restored Short Payment draft #{$row['id']}.";
    }

    private function undoVehicleCreated(array $payload): string
    {
        $record = LtoRecord::query()->lockForUpdate()->find($payload['record_id'] ?? 0);
        if (! $record) {
            return 'Vehicle record was already removed.';
        }
        if ($record->paymentRequestItems()->exists()) {
            throw ValidationException::withMessages(['undo' => 'Vehicle is linked to an RFP. Undo or delete the RFP first.']);
        }
        $cs = $record->cs_no;
        $record->delete();

        return "Removed created vehicle CS #{$cs}.";
    }

    private function undoVehicleUpdated(array $payload, User $admin): string
    {
        $record = LtoRecord::query()->lockForUpdate()->find($payload['record_id'] ?? 0);
        if (! $record) {
            return 'Vehicle record was already removed; marked log as undone.';
        }
        $before = is_array($payload['before'] ?? null) ? $payload['before'] : [];
        if ($before === []) {
            throw ValidationException::withMessages(['undo' => 'No prior field values available to restore.']);
        }
        $current = $record->only(array_keys($before));
        $updates = $before;
        if (array_key_exists('before_status', $payload) && $payload['before_status'] !== null) {
            $updates['status'] = $payload['before_status'];
        }
        $updates['updated_by'] = $admin->id;
        $record->update($updates);

        LtoRecordEditHistoryService::recordChanges(
            $record,
            $current,
            $record->only(array_keys($before)),
            $admin,
            'admin_undo',
            array_keys($before),
        );

        if (! empty($payload['sync_registration']) || array_key_exists('has_physical_plate', $before)) {
            $this->registrationWorkflow->syncRegistrationCompletion($record, $admin);
        }

        return "Restored previous field value(s) on vehicle CS #{$record->cs_no}.";
    }

    private function undoVehicleDeleted(array $payload): string
    {
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'Vehicle snapshot missing.']);
        }
        if (LtoRecord::query()->whereKey($row['id'])->exists()) {
            return "Vehicle #{$row['id']} already exists.";
        }
        DB::table('lto_records')->insert($this->normalizeDbRow($row));
        foreach ((array) ($payload['item_ids'] ?? []) as $itemId) {
            DB::table('payment_request_items')->where('id', $itemId)->whereNull('lto_record_id')->update(['lto_record_id' => $row['id']]);
        }

        return 'Restored deleted vehicle CS #'.($row['cs_no'] ?? $row['id']).'.';
    }

    private function undoVehicleImported(array $payload): string
    {
        $createdIds = array_values(array_map('intval', (array) ($payload['created_ids'] ?? [])));
        $updatedBefore = is_array($payload['updated_before'] ?? null) ? $payload['updated_before'] : [];
        $deletedCount = 0;
        if ($createdIds !== []) {
            $linked = PaymentRequestItem::query()->whereIn('lto_record_id', $createdIds)->exists();
            if ($linked) {
                throw ValidationException::withMessages(['undo' => 'One or more imported vehicles are already linked to an RFP. Remove those RFPs first.']);
            }
            foreach (LtoRecord::query()->whereKey($createdIds)->lockForUpdate()->get() as $rec) {
                $rec->delete();
                $deletedCount++;
            }
        }
        $restoredCount = 0;
        foreach ($updatedBefore as $recId => $attrs) {
            if (is_array($attrs)) {
                $rec = LtoRecord::query()->lockForUpdate()->find((int) $recId);
                if ($rec) {
                    DB::table('lto_records')->where('id', $rec->id)->update($this->normalizeDbRow($attrs));
                    $restoredCount++;
                }
            }
        }

        return "Undid vehicle import (removed {$deletedCount} created, restored {$restoredCount} updated).";
    }

    private function undoOriginalCr(array $payload, User $admin): string
    {
        $record = LtoRecord::query()->lockForUpdate()->find($payload['record_id'] ?? 0);
        if (! $record) {
            return 'Vehicle record was already removed; marked log as undone.';
        }
        $before = is_array($payload['before'] ?? null) ? $payload['before'] : [];
        $prevBool = (bool) ($before['has_original_cr'] ?? false);
        $currentBool = (bool) $record->has_original_cr;
        $record->update([
            'has_original_cr' => $prevBool,
            'original_cr_confirmed_at' => $before['original_cr_confirmed_at'] ?? null,
            'original_cr_confirmed_by' => $before['original_cr_confirmed_by'] ?? null,
            'updated_by' => $admin->id,
        ]);
        PaymentRequestItem::query()->where('lto_record_id', $record->id)->update(['has_original_cr' => $prevBool]);
        LtoRecordEditHistoryService::recordChanges(
            $record,
            ['has_original_cr' => $currentBool],
            ['has_original_cr' => $prevBool],
            $admin,
            'admin_undo',
            ['has_original_cr'],
        );

        return "Restored Original CR state for vehicle CS #{$record->cs_no}.";
    }

    private function undoBankTransmittal(array $payload): string
    {
        $records = is_array($payload['records'] ?? null) ? $payload['records'] : [];
        $count = 0;
        foreach ($records as $recordId => $before) {
            if (! is_array($before)) {
                continue;
            }
            $updated = DB::table('lto_records')->where('id', (int) $recordId)->update([
                'bank_transmittal_completed_at' => $before['bank_transmittal_completed_at'] ?? null,
                'bank_transmittal_completed_by' => $before['bank_transmittal_completed_by'] ?? null,
            ]);
            if ($updated >= 0) {
                $count++;
            }
        }
        if (! empty($payload['transmittal_id']) && array_key_exists('transmittal_before', $payload) && is_array($payload['transmittal_before'])) {
            DB::table('customer_transmittals')->where('id', (int) $payload['transmittal_id'])->update($this->normalizeDbRow($payload['transmittal_before']));
            if (! empty($payload['archived_bank_receipt'])) {
                UserActivityLogger::restoreArchivedFile($payload['archived_bank_receipt']);
            }
        }

        return "Restored Bank/Company Transmittal status for {$count} vehicle(s).";
    }

    private function undoRfpCreated(array $payload): string
    {
        $rfp = PaymentRequest::query()->lockForUpdate()->find($payload['rfp_id'] ?? 0);
        $label = $rfp?->request_series_code ?: ($rfp?->rfp_number ?: ('RFP #'.($payload['rfp_id'] ?? '')));
        if ($rfp) {
            if ($rfp->shortPaymentRfps()->exists()) {
                throw ValidationException::withMessages(['undo' => 'Delete or undo linked Short Payment RFP(s) first.']);
            }
            $rfp->delete();
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($this->normalizeDbRow($before));
            }
        }
        if (! empty($payload['source_rfp_id']) && array_key_exists('source_rfp_notes', $payload)) {
            DB::table('payment_requests')->where('id', (int) $payload['source_rfp_id'])->update([
                'notes' => $payload['source_rfp_notes'],
            ]);
        }
        foreach ((array) ($payload['short_payment_drafts'] ?? []) as $draftRef) {
            if (is_array($draftRef) && ! empty($draftRef['id'])) {
                DB::table('short_payment_drafts')->where('id', (int) $draftRef['id'])->update([
                    'status' => $draftRef['previous_status'] ?? ShortPaymentDraft::STATUS_DRAFT,
                    'previewed_at' => $draftRef['previous_previewed_at'] ?? null,
                    'generated_rfp_id' => null,
                    'generated_at' => null,
                ]);
            }
        }

        return "Removed generated request {$label} and restored linked vehicle state.";
    }

    private function undoRfpDeleted(array $payload): string
    {
        $row = is_array($payload['rfp'] ?? null) ? $payload['rfp'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'RFP snapshot missing.']);
        }
        if (! PaymentRequest::query()->whereKey($row['id'])->exists()) {
            DB::table('payment_requests')->insert($this->normalizeDbRow($row));
        }
        foreach ((array) ($payload['items'] ?? []) as $itemRow) {
            if (is_array($itemRow) && ! empty($itemRow['id']) && ! PaymentRequestItem::query()->whereKey($itemRow['id'])->exists()) {
                DB::table('payment_request_items')->insert($this->normalizeDbRow($itemRow));
            }
        }
        foreach ((array) ($payload['documents'] ?? []) as $docInfo) {
            if (is_array($docInfo) && is_array($docInfo['row'] ?? null)) {
                UserActivityLogger::restoreArchivedFile($docInfo['archive'] ?? null);
                if (! VehicleRegistrationDocument::query()->whereKey($docInfo['row']['id'] ?? 0)->exists()) {
                    DB::table('vehicle_registration_documents')->insert($this->normalizeDbRow($docInfo['row']));
                }
            }
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($this->normalizeDbRow($before));
            }
        }

        return 'Restored deleted RFP '.($row['request_series_code'] ?: $row['rfp_number']).'.';
    }

    private function undoRfpState(array $payload): string
    {
        $rfps = is_array($payload['rfps'] ?? null) ? $payload['rfps'] : [];
        if (empty($rfps) && ! empty($payload['rfp_id']) && is_array($payload['before'] ?? null)) {
            $rfps[$payload['rfp_id']] = $payload['before'];
        }
        $count = 0;
        foreach ($rfps as $rfpId => $before) {
            if (is_array($before) && PaymentRequest::query()->whereKey((int) $rfpId)->exists()) {
                DB::table('payment_requests')->where('id', (int) $rfpId)->update($this->normalizeDbRow($before));
                $count++;
            }
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($this->normalizeDbRow($before));
            }
        }
        foreach ((array) ($payload['items'] ?? []) as $itemId => $before) {
            if (is_array($before)) {
                DB::table('payment_request_items')->where('id', (int) $itemId)->update($this->normalizeDbRow($before));
            }
        }

        return "Restored previous state for {$count} RFP(s).";
    }

    private function undoRegistrationDocUploaded(array $payload): string
    {
        $docIds = array_values(array_filter(array_map('intval', (array) ($payload['document_ids'] ?? []))));
        if (! empty($payload['document_id'])) {
            $docIds[] = (int) $payload['document_id'];
        }
        $docIds = array_values(array_unique($docIds));
        if ($docIds !== []) {
            foreach (VehicleRegistrationDocument::query()->whereKey($docIds)->lockForUpdate()->get() as $doc) {
                $doc->delete();
            }
        }
        foreach ((array) ($payload['previous_documents'] ?? []) as $prevDoc) {
            if (is_array($prevDoc) && is_array($prevDoc['row'] ?? null)) {
                UserActivityLogger::restoreArchivedFile($prevDoc['archive'] ?? null);
                DB::table('vehicle_registration_documents')->insertOrIgnore($this->normalizeDbRow($prevDoc['row']));
            }
        }
        if (! empty($payload['previous_document_row']) && is_array($payload['previous_document_row'])) {
            UserActivityLogger::restoreArchivedFile($payload['previous_document_archive'] ?? null);
            DB::table('vehicle_registration_documents')->insertOrIgnore($this->normalizeDbRow($payload['previous_document_row']));
        }
        if (! empty($payload['item_id']) && is_array($payload['item_before'] ?? null)) {
            DB::table('payment_request_items')->where('id', (int) $payload['item_id'])->update($this->normalizeDbRow($payload['item_before']));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }
        if (! empty($payload['rfp_id']) && is_array($payload['rfp_before'] ?? null)) {
            DB::table('payment_requests')->where('id', (int) $payload['rfp_id'])->update($this->normalizeDbRow($payload['rfp_before']));
        }

        return 'Undid registration document upload and restored previous vehicle/RFP state.';
    }

    private function undoRegistrationDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        if (! VehicleRegistrationDocument::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('vehicle_registration_documents')->insert($this->normalizeDbRow($row));
        }
        if (! empty($payload['item_id']) && is_array($payload['item_before'] ?? null)) {
            DB::table('payment_request_items')->where('id', (int) $payload['item_id'])->update($this->normalizeDbRow($payload['item_before']));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }
        if (! empty($payload['rfp_id']) && is_array($payload['rfp_before'] ?? null)) {
            DB::table('payment_requests')->where('id', (int) $payload['rfp_id'])->update($this->normalizeDbRow($payload['rfp_before']));
        }

        return 'Restored undone registration document.';
    }

    private function undoRegistrationItemState(array $payload, User $admin): string
    {
        if (! empty($payload['item_id']) && is_array($payload['item_before'] ?? null)) {
            DB::table('payment_request_items')->where('id', (int) $payload['item_id'])->update($this->normalizeDbRow($payload['item_before']));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            $rec = LtoRecord::query()->lockForUpdate()->find((int) $payload['record_id']);
            if ($rec) {
                $before = $payload['record_before'];
                $tracked = array_values(array_intersect(array_keys($before), LtoRecordEditHistoryService::trackedFields()));
                $current = $rec->only($tracked);
                DB::table('lto_records')->where('id', $rec->id)->update($this->normalizeDbRow($before));
                if ($tracked !== []) {
                    $rec->refresh();
                    LtoRecordEditHistoryService::recordChanges($rec, $current, $rec->only($tracked), $admin, 'admin_undo', $tracked);
                }
            }
        }
        if (! empty($payload['rfp_id']) && is_array($payload['rfp_before'] ?? null)) {
            DB::table('payment_requests')->where('id', (int) $payload['rfp_id'])->update($this->normalizeDbRow($payload['rfp_before']));
        }

        return 'Restored previous registration item state.';
    }

    private function undoImportedDocUploaded(array $payload): string
    {
        $docIds = array_values(array_filter(array_map('intval', (array) ($payload['document_ids'] ?? []))));
        if (! empty($payload['document_id'])) {
            $docIds[] = (int) $payload['document_id'];
        }
        $docIds = array_values(array_unique($docIds));
        if ($docIds !== []) {
            foreach (ImportedRegistrationDocument::query()->whereKey($docIds)->lockForUpdate()->get() as $doc) {
                $doc->delete();
            }
        }
        foreach ((array) ($payload['previous_documents'] ?? []) as $prevDoc) {
            if (is_array($prevDoc) && is_array($prevDoc['row'] ?? null)) {
                UserActivityLogger::restoreArchivedFile($prevDoc['archive'] ?? null);
                DB::table('imported_registration_documents')->insertOrIgnore($this->normalizeDbRow($prevDoc['row']));
            }
        }
        if (! empty($payload['previous_document_row']) && is_array($payload['previous_document_row'])) {
            UserActivityLogger::restoreArchivedFile($payload['previous_document_archive'] ?? null);
            DB::table('imported_registration_documents')->insertOrIgnore($this->normalizeDbRow($payload['previous_document_row']));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }

        return 'Undid imported registration document upload.';
    }

    private function undoImportedDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        if (! ImportedRegistrationDocument::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('imported_registration_documents')->insert($this->normalizeDbRow($row));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }

        return 'Restored undone imported registration document.';
    }

    private function undoTransferCreated(array $payload): string
    {
        $ids = array_values(array_map('intval', (array) ($payload['transfer_ids'] ?? [])));
        if ($ids !== []) {
            AreaTransferRequest::query()->whereKey($ids)->delete();
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($before);
            }
        }

        return 'Removed created area transfer request(s) and restored vehicle transfer state.';
    }

    private function undoTransferState(array $payload): string
    {
        if (! empty($payload['created_retry_id'])) {
            AreaTransferRequest::query()->whereKey((int) $payload['created_retry_id'])->delete();
        }
        if (! empty($payload['added_document_ids'])) {
            AreaTransferDocument::query()->whereKey((array) $payload['added_document_ids'])->delete();
        }
        if (! empty($payload['transfer_id']) && is_array($payload['transfer_before'] ?? null)) {
            DB::table('area_transfer_requests')->where('id', (int) $payload['transfer_id'])->update($this->normalizeDbRow($payload['transfer_before']));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }
        foreach ((array) ($payload['rfps'] ?? []) as $rfpId => $before) {
            if (is_array($before)) {
                DB::table('payment_requests')->where('id', (int) $rfpId)->update($this->normalizeDbRow($before));
            }
        }

        return 'Restored previous area transfer state.';
    }

    private function undoTransferDeleted(array $payload): string
    {
        $row = is_array($payload['transfer'] ?? null) ? $payload['transfer'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'Transfer snapshot missing.']);
        }
        if (! AreaTransferRequest::query()->whereKey($row['id'])->exists()) {
            DB::table('area_transfer_requests')->insert($this->normalizeDbRow($row));
        }
        foreach ((array) ($payload['documents'] ?? []) as $docInfo) {
            if (is_array($docInfo) && is_array($docInfo['row'] ?? null)) {
                UserActivityLogger::restoreArchivedFile($docInfo['archive'] ?? null);
                DB::table('area_transfer_documents')->insertOrIgnore($this->normalizeDbRow($docInfo['row']));
            }
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }

        return "Restored deleted area transfer #{$row['id']}.";
    }

    private function undoTransferDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        if (! AreaTransferDocument::query()->whereKey($row['id'] ?? 0)->exists()) {
            DB::table('area_transfer_documents')->insert($this->normalizeDbRow($row));
        }

        return 'Restored undone transfer document.';
    }

    private function undoTransmittalCreated(array $payload): string
    {
        $transmittal = CustomerTransmittal::query()->lockForUpdate()->find($payload['transmittal_id'] ?? 0);
        $ref = $transmittal?->reference() ?: ('Transmittal #'.($payload['transmittal_id'] ?? ''));
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($this->normalizeDbRow($before));
            }
        }
        if ($transmittal) {
            $transmittal->delete();
        }

        return "Removed created transmittal {$ref} and unlinked vehicle(s).";
    }

    private function undoTransmittalState(array $payload): string
    {
        if (! empty($payload['transmittal_id']) && is_array($payload['transmittal_before'] ?? null)) {
            UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
            DB::table('customer_transmittals')->where('id', (int) $payload['transmittal_id'])->update($this->normalizeDbRow($payload['transmittal_before']));
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($this->normalizeDbRow($before));
            }
        }

        return 'Restored previous transmittal state.';
    }

    private function undoTransmittalDeleted(array $payload): string
    {
        $row = is_array($payload['transmittal'] ?? null) ? $payload['transmittal'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'Transmittal snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['signed_archive'] ?? null);
        UserActivityLogger::restoreArchivedFile($payload['bank_archive'] ?? null);
        if (! CustomerTransmittal::query()->whereKey($row['id'])->exists()) {
            DB::table('customer_transmittals')->insert($this->normalizeDbRow($row));
        }
        foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
            if (is_array($before)) {
                DB::table('lto_records')->where('id', (int) $recId)->update($this->normalizeDbRow($before));
            }
        }

        return "Restored deleted transmittal #{$row['id']}.";
    }

    private function undoDealerReceiptState(array $payload): string
    {
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }

        return 'Restored previous dealer receipt confirmation state.';
    }

    private function undoDealerReceiptDocUploaded(array $payload): string
    {
        $doc = DealerReceiptDocument::query()->lockForUpdate()->find($payload['document_id'] ?? 0);
        if ($doc) {
            $doc->delete();
        }
        if (! empty($payload['previous_document_row']) && is_array($payload['previous_document_row'])) {
            UserActivityLogger::restoreArchivedFile($payload['previous_document_archive'] ?? null);
            DB::table('dealer_receipt_documents')->insertOrIgnore($this->normalizeDbRow($payload['previous_document_row']));
        }
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }

        return 'Undid dealer receipt document upload.';
    }

    private function undoDealerReceiptDocUndone(array $payload): string
    {
        $row = is_array($payload['document_row'] ?? null) ? $payload['document_row'] : null;
        if (! $row) {
            throw ValidationException::withMessages(['undo' => 'Document snapshot missing.']);
        }
        UserActivityLogger::restoreArchivedFile($payload['archive'] ?? null);
        DB::table('dealer_receipt_documents')->insertOrIgnore($this->normalizeDbRow($row));
        if (! empty($payload['record_id']) && is_array($payload['record_before'] ?? null)) {
            DB::table('lto_records')->where('id', (int) $payload['record_id'])->update($this->normalizeDbRow($payload['record_before']));
        }

        return 'Restored undone dealer receipt document.';
    }

    private function undoFeeRowUpdated(array $payload): string
    {
        $fee = ModelFeeReference::query()->lockForUpdate()->find($payload['fee_id'] ?? 0);
        if (! $fee || ! is_array($payload['before'] ?? null)) {
            throw ValidationException::withMessages(['undo' => 'Fee reference row or snapshot missing.']);
        }
        DB::table('model_fee_references')->where('id', $fee->id)->update($payload['before']);
        RfpRates::invalidateModelFeeSyncCache();

        return "Restored previous fee values for {$fee->brand} {$fee->model} ({$fee->region}).";
    }

    private function undoAreaFeeUpdated(array $payload): string
    {
        if (! empty($payload['area_fee_id']) && is_array($payload['area_before'] ?? null)) {
            DB::table('area_fee_rates')->where('id', (int) $payload['area_fee_id'])->update($payload['area_before']);
        }
        foreach ((array) ($payload['scoped_before'] ?? []) as $row) {
            if (is_array($row)) {
                DB::table('scoped_fee_rates')->updateOrInsert(
                    ['area' => $row['area'], 'brand' => $row['brand'], 'branch' => $row['branch']],
                    $row,
                );
            }
        }
        RfpRates::invalidateModelFeeSyncCache();

        return 'Restored previous area fee preset values.';
    }

    private function undoBranchCreated(array $payload): string
    {
        $branch = DealershipBranch::query()->lockForUpdate()->find($payload['branch_id'] ?? 0);
        $name = $branch?->branch ?: ($payload['branch_name'] ?? '');
        if ($branch) {
            $branch->delete();
        }
        if (! empty($payload['created_gm_user_id'])) {
            User::query()->whereKey((int) $payload['created_gm_user_id'])->delete();
        }

        return "Removed created dealership branch {$name}.";
    }

    private function undoUserCreated(array $payload, User $admin): string
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId === $admin->id) {
            throw ValidationException::withMessages(['undo' => 'You cannot delete your own account.']);
        }
        $user = User::query()->lockForUpdate()->find($userId);
        if (! $user) {
            return 'User account was already removed.';
        }
        $name = $user->name;
        $user->delete();

        return "Removed created user account {$name}.";
    }

    private function undoUserUpdated(array $payload): string
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $user = User::query()->lockForUpdate()->find($userId);
        if (! $user) {
            throw ValidationException::withMessages(['undo' => 'User account no longer exists.']);
        }
        $updates = is_array($payload['attributes'] ?? null) ? $payload['attributes'] : [];
        if (! empty($payload['restore_password_hash'])) {
            $updates['password'] = $payload['restore_password_hash'];
        }
        if ($updates !== []) {
            foreach ($updates as $key => $val) {
                if (is_array($val)) {
                    $updates[$key] = json_encode($val);
                }
            }
            DB::table('users')->where('id', $user->id)->update($updates);
        }

        return "Restored previous settings for user {$user->name}.";
    }

    private function undoUserDeleted(array $payload): string
    {
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
        if (! $row || empty($row['id'])) {
            throw ValidationException::withMessages(['undo' => 'User snapshot missing.']);
        }
        if (! User::query()->whereKey($row['id'])->exists()) {
            DB::table('users')->insert($this->normalizeDbRow($row));
        }

        return 'Restored deleted user account '.($row['name'] ?? $row['id']).'.';
    }

    private function undoProfileUpdated(array $payload): string
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId > 0 && is_array($payload['before'] ?? null)) {
            DB::table('users')->where('id', $userId)->update($this->normalizeDbRow($payload['before']));
        }

        return 'Restored previous profile details.';
    }

    /** Ensure arrays and DateTime objects are safely serialized for raw DB query builder calls. */
    private function normalizeDbRow(array $data): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $normalized[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif ($value instanceof \DateTimeInterface) {
                $normalized[$key] = $value->format('Y-m-d H:i:s');
            } else {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
