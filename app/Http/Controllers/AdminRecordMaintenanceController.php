<?php

namespace App\Http\Controllers;

use App\Models\AreaTransferDocument;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ShortPaymentDraft;
use App\Models\UserActivityLog;
use App\Models\VehicleRegistrationDocument;
use App\Services\AdminActivityUndoService;
use App\Services\AdminRecordMaintenance;
use App\Services\AdminRegistrationUndo;
use App\Services\AdminTransferUndo;
use App\Services\AdminUndoPrerequisiteService;
use App\Services\RfpSeries;
use App\Services\UserActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdminRecordMaintenanceController extends Controller
{
    public function downloadArchivedDocument(PaymentRequest $rfp, int $audit)
    {
        Gate::authorize('administer-processing-records');
        $entry = DB::table('admin_timeline_undo_audits')->where('id', $audit)->where('payment_request_id', $rfp->id)
            ->where('action', 'document')->first();
        abort_unless($entry, 404);
        $state = json_decode($entry->previous_state, true);
        $file = $state['document'] ?? [];
        abort_unless(is_string($file['disk'] ?? null) && is_string($file['path'] ?? null) && Storage::disk($file['disk'])->exists($file['path']), 404);

        return Storage::disk($file['disk'])->download($file['path'], $file['original_name'] ?? 'registration-document', [
            'Content-Type' => $file['mime_type'] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function undoRegistration(Request $request, PaymentRequest $rfp, PaymentRequestItem $item, string $action, AdminRegistrationUndo $maintenance, AdminActivityUndoService $activityUndo): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password'],
            'document_id' => ['nullable', 'integer'], 'resolve_prerequisites' => ['nullable', 'boolean']]);

        $token = $data['state_token'];
        if ($request->boolean('resolve_prerequisites')) {
            DB::transaction(function () use ($rfp, $item, $action, $request, $activityUndo) {
                $activityUndo->resolveRequestPrerequisites($rfp, $request->user(), removeAllShortPayments: false, clearTransmittals: $action === 'document');
                if ($item->lto_record_id && in_array($action, ['plate', 'original_cr', 'document'], true)) {
                    $activityUndo->clearBlockingTransmittalsForRecords([$item->lto_record_id], $request->user());
                }
                if ($action === 'plate' && $item->registration_verified_at) {
                    $item->update(['registration_verified_by' => null, 'registration_verified_at' => null]);
                }
                if ($action === 'document') {
                    if ($item->registration_verified_at) {
                        $item->update(['registration_verified_by' => null, 'registration_verified_at' => null]);
                    }
                    if ($item->record?->has_physical_plate) {
                        $item->record->update(['has_physical_plate' => false, 'updated_by' => $request->user()->id]);
                        $item->update(['has_physical_plate' => false]);
                    }
                }
            }, RfpSeries::TRANSACTION_ATTEMPTS);
            $token = app(AdminRecordMaintenance::class)->stateToken($rfp->fresh());
        }

        $document = $action === 'document' ? VehicleRegistrationDocument::findOrFail($data['document_id'] ?? 0) : null;
        $maintenance->undo($rfp->fresh(), $item->fresh(), $request->user(), $token, $action, $document);

        // Keep matching activity log synchronized so the request's X/Y undo counter stays accurate.
        $this->markMatchingRegistrationLogUndone($rfp, $item, $action, $document?->id, $request->user());

        UserActivityLogger::record(
            module: 'Registration',
            action: "admin.registration.undo.{$action}",
            description: "IT Admin undid registration step ({$action}) on request ".($rfp->request_series_code ?: $rfp->rfp_number).'.',
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            actor: $request->user(),
            request: $request,
            paymentRequestId: $rfp->id,
            isAdminUndo: true,
        );

        return back()->with('success', 'Registration step undone.');
    }

    public function undoTransfer(Request $request, AreaTransferRequest $transfer, AdminTransferUndo $maintenance): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate(['state_token' => ['required', 'string', 'size:64'], 'password' => ['required', 'current_password']]);
        $beforeTransfer = $transfer->getAttributes();
        $beforeRecord = $transfer->vehicle?->getAttributes();
        $target = $maintenance->undo($transfer, $request->user(), $data['state_token']);

        UserActivityLogger::record(
            module: 'Transfer',
            action: 'transfer.admin.undo',
            description: "IT Admin undid transfer #{$transfer->id} step back to {$target}.",
            subject: $transfer,
            subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
            beforeState: ['status' => $beforeTransfer['status'] ?? null],
            afterState: ['status' => $target],
            undoHandler: 'undo_transfer_state',
            undoPayload: [
                'transfer_id' => $transfer->id,
                'transfer_before' => $beforeTransfer,
                'record_id' => $transfer->lto_record_id,
                'record_before' => $beforeRecord,
            ],
            actor: $request->user(),
            request: $request,
            isAdminUndo: true,
        );

        return back()->with('success', "Transfer returned to {$target}.");
    }

    public function destroyTransfer(Request $request, AreaTransferRequest $transfer): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $label = $transfer->request_series_code ?: "Transfer #{$transfer->id}";

        DB::transaction(function () use ($transfer, $request, $label) {
            $locked = AreaTransferRequest::query()->with('documents')->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $record = $locked->lto_record_id ? LtoRecord::query()->whereKey($locked->lto_record_id)->lockForUpdate()->first() : null;
            $beforeRecord = $record?->only(['transfer_status', 'transfer_from_area', 'transfer_to_area', 'transferred_at']);
            $transferRow = $locked->getAttributes();
            $docSnapshots = [];
            foreach ($locked->documents as $doc) {
                $docSnapshots[] = [
                    'row' => $doc->getAttributes(),
                    'archive' => UserActivityLogger::archiveFile($doc->disk, $doc->path),
                ];
            }
            $locked->delete();

            if ($record) {
                $latest = $record->transferRequests()->latest('id')->first();
                if ($latest && $latest->status === AreaTransferRequest::STATUS_AWAITING_APPROVAL) {
                    $record->update([
                        'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
                        'transfer_from_area' => $latest->from_area,
                        'transfer_to_area' => $latest->to_area,
                    ]);
                } elseif ($latest && $latest->status === AreaTransferRequest::STATUS_REJECTED) {
                    $record->update([
                        'transfer_status' => AreaTransferRequest::STATUS_REJECTED,
                        'transfer_from_area' => $latest->from_area,
                        'transfer_to_area' => $latest->to_area,
                    ]);
                } elseif ($latest && $latest->status === AreaTransferRequest::STATUS_ACCEPTED) {
                    $record->update([
                        'transfer_status' => 'Transferred',
                        'transfer_from_area' => $latest->from_area,
                        'transfer_to_area' => $latest->to_area,
                    ]);
                } else {
                    $record->update([
                        'transfer_status' => null,
                        'transfer_from_area' => null,
                        'transfer_to_area' => null,
                    ]);
                }
            }

            UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.deleted',
                description: "Deleted area transfer request {$label}.",
                subject: null,
                subjectLabel: $label,
                beforeState: ['id' => $transferRow['id'], 'status' => $transferRow['status'], 'from_area' => $transferRow['from_area'], 'to_area' => $transferRow['to_area']],
                afterState: null,
                undoHandler: 'undo_transfer_deleted',
                undoPayload: [
                    'transfer' => $transferRow,
                    'documents' => $docSnapshots,
                    'record_id' => $record?->id,
                    'record_before' => $beforeRecord,
                ],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return redirect()->route('transfers.index')->with('success', "Transfer request {$label} was deleted.");
    }

    public function undoTransmittalScan(Request $request, CustomerTransmittal $transmittal, AdminActivityUndoService $activityUndo): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $ref = $transmittal->reference();
        DB::transaction(function () use ($transmittal, $request, $ref, $activityUndo) {
            $locked = CustomerTransmittal::query()->whereKey($transmittal->id)->lockForUpdate()->firstOrFail();
            $activityUndo->resolveTransmittalPrerequisites($locked, $request->user(), clearScan: false);
            $locked->refresh();
            $before = $locked->getAttributes();
            $archive = UserActivityLogger::archiveFile($locked->disk, $locked->path);
            $locked->update([
                'status' => CustomerTransmittal::STATUS_PENDING,
                'disk' => null,
                'path' => null,
                'original_name' => null,
                'mime_type' => null,
                'size' => null,
                'uploaded_by' => null,
                'transmitted_at' => null,
            ]);

            UserActivityLog::query()
                ->where('subject_type', CustomerTransmittal::class)
                ->where('subject_id', $locked->id)
                ->where('action', 'transmittal.signed_scan.uploaded')
                ->whereNull('undone_at')
                ->latest('id')
                ->limit(1)
                ->update([
                    'undone_at' => now(),
                    'undone_by' => $request->user()->id,
                    'undone_by_name' => $request->user()->name,
                    'undo_notes' => 'Undone via IT Admin transmittal controls.',
                ]);

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'transmittal.signed_scan.admin_undone',
                description: "IT Admin undid signed scan upload on transmittal {$ref}.",
                subject: $locked,
                subjectLabel: $ref,
                beforeState: ['status' => $before['status'], 'original_name' => $before['original_name'] ?? null],
                afterState: ['status' => CustomerTransmittal::STATUS_PENDING],
                undoHandler: 'undo_transmittal_state',
                undoPayload: [
                    'transmittal_id' => $locked->id,
                    'transmittal_before' => $before,
                    'archive' => $archive,
                ],
                actor: $request->user(),
                request: $request,
                isAdminUndo: true,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Signed scan removed for transmittal {$ref}. Returned to Pending.");
    }

    public function undoTransmittalBankReceipt(Request $request, CustomerTransmittal $transmittal, AdminUndoPrerequisiteService $prerequisites): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $check = $prerequisites->forTransmittal($transmittal)['undo_bank_receipt'];
        if (! $check['allowed']) {
            throw ValidationException::withMessages(['maintenance' => $check['blocker_summary'] ?: 'Prerequisites for undoing this bank receipt are not met.']);
        }

        $ref = $transmittal->reference();
        DB::transaction(function () use ($transmittal, $request, $ref) {
            $locked = CustomerTransmittal::query()->whereKey($transmittal->id)->lockForUpdate()->firstOrFail();
            $before = $locked->getAttributes();
            $archive = UserActivityLogger::archiveFile($locked->bank_receipt_disk, $locked->bank_receipt_path);
            $locked->update([
                'bank_receipt_disk' => null,
                'bank_receipt_path' => null,
                'bank_receipt_original_name' => null,
                'bank_receipt_mime_type' => null,
                'bank_receipt_size' => null,
                'bank_receipt_uploaded_by' => null,
                'bank_receipt_uploaded_at' => null,
            ]);

            $linkedVehicles = LtoRecord::query()
                ->where('customer_transmittal_id', $locked->id)
                ->orWhere('or_cr_transmittal_id', $locked->id)
                ->orWhere('physical_plate_transmittal_id', $locked->id)
                ->orWhere('original_cr_transmittal_id', $locked->id)
                ->orWhere('transferred_transmittal_id', $locked->id)
                ->lockForUpdate()
                ->get();
            $vehicleSnapshots = [];
            foreach ($linkedVehicles as $rec) {
                if ($rec->bank_transmittal_completed_at !== null) {
                    $vehicleSnapshots[$rec->id] = [
                        'bank_transmittal_completed_at' => $rec->bank_transmittal_completed_at?->toDateTimeString(),
                        'bank_transmittal_completed_by' => $rec->bank_transmittal_completed_by,
                    ];
                    $rec->update([
                        'bank_transmittal_completed_at' => null,
                        'bank_transmittal_completed_by' => null,
                    ]);
                }
            }

            UserActivityLog::query()
                ->where('subject_type', CustomerTransmittal::class)
                ->where('subject_id', $locked->id)
                ->where('action', 'transmittal.bank_receipt.uploaded')
                ->whereNull('undone_at')
                ->latest('id')
                ->limit(1)
                ->update([
                    'undone_at' => now(),
                    'undone_by' => $request->user()->id,
                    'undone_by_name' => $request->user()->name,
                    'undo_notes' => 'Undone via IT Admin transmittal controls.',
                ]);

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'transmittal.bank_receipt.admin_undone',
                description: "IT Admin undid bank transmittal receipt on {$ref}.",
                subject: $locked,
                subjectLabel: $ref,
                beforeState: ['bank_receipt_original_name' => $before['bank_receipt_original_name'] ?? null],
                afterState: ['bank_receipt_original_name' => null],
                undoHandler: 'undo_transmittal_state',
                undoPayload: [
                    'transmittal_id' => $locked->id,
                    'transmittal_before' => $before,
                    'archive' => $archive,
                    'vehicles' => $vehicleSnapshots,
                ],
                actor: $request->user(),
                request: $request,
                isAdminUndo: true,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Bank transmittal receipt removed for {$ref}.");
    }

    public function destroyTransmittal(Request $request, CustomerTransmittal $transmittal, AdminActivityUndoService $activityUndo): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $ref = $transmittal->reference();
        DB::transaction(function () use ($transmittal, $request, $ref, $activityUndo) {
            $locked = CustomerTransmittal::query()->whereKey($transmittal->id)->lockForUpdate()->firstOrFail();
            $activityUndo->resolveTransmittalPrerequisites($locked, $request->user(), clearScan: false);
            $locked->refresh();
            $row = $locked->getAttributes();
            $signedArchive = UserActivityLogger::archiveFile($locked->disk, $locked->path);
            $bankArchive = UserActivityLogger::archiveFile($locked->bank_receipt_disk, $locked->bank_receipt_path);

            $linkedVehicles = LtoRecord::query()
                ->where('customer_transmittal_id', $locked->id)
                ->orWhere('or_cr_transmittal_id', $locked->id)
                ->orWhere('physical_plate_transmittal_id', $locked->id)
                ->orWhere('original_cr_transmittal_id', $locked->id)
                ->orWhere('transferred_transmittal_id', $locked->id)
                ->lockForUpdate()
                ->get();

            $vehicleSnapshots = [];
            foreach ($linkedVehicles as $rec) {
                $vehicleSnapshots[$rec->id] = $rec->only([
                    'customer_transmittal_id',
                    'or_cr_transmittal_id',
                    'physical_plate_transmittal_id',
                    'original_cr_transmittal_id',
                    'transferred_transmittal_id',
                    'customer_transmittal_includes_plate',
                ]);
                $updates = [];
                if ((int) $rec->customer_transmittal_id === (int) $locked->id) {
                    $updates['customer_transmittal_id'] = null;
                    $updates['customer_transmittal_includes_plate'] = false;
                }
                if ((int) $rec->or_cr_transmittal_id === (int) $locked->id) {
                    $updates['or_cr_transmittal_id'] = null;
                }
                if ((int) $rec->physical_plate_transmittal_id === (int) $locked->id) {
                    $updates['physical_plate_transmittal_id'] = null;
                }
                if ((int) $rec->original_cr_transmittal_id === (int) $locked->id) {
                    $updates['original_cr_transmittal_id'] = null;
                }
                if ((int) $rec->transferred_transmittal_id === (int) $locked->id) {
                    $updates['transferred_transmittal_id'] = null;
                }
                if ($updates !== []) {
                    $rec->update($updates);
                }
            }
            \App\Models\AreaTransferRequest::query()
                ->where('return_transmittal_id', $locked->id)
                ->update(['return_transmittal_id' => null]);

            $locked->delete();

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'transmittal.deleted',
                description: "Deleted transmittal form {$ref} and unlinked ".$linkedVehicles->count().' vehicle(s).',
                subject: null,
                subjectLabel: $ref,
                beforeState: ['id' => $row['id'], 'type' => $row['type'] ?? null, 'status' => $row['status'] ?? null],
                afterState: null,
                undoHandler: 'undo_transmittal_deleted',
                undoPayload: [
                    'transmittal' => $row,
                    'signed_archive' => $signedArchive,
                    'bank_archive' => $bankArchive,
                    'vehicles' => $vehicleSnapshots,
                ],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return redirect()->route('customer-transmittals.index')->with('success', "Transmittal {$ref} was deleted.");
    }

    public function destroyShortPaymentDraft(Request $request, ShortPaymentDraft $draft): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        DB::transaction(function () use ($draft, $request) {
            $locked = ShortPaymentDraft::query()->with('records:id,cs_no')->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $row = $locked->getAttributes();
            $recordIds = $locked->records->pluck('id')->all();
            $csList = $locked->records->pluck('cs_no')->filter()->implode(', ');
            $locked->records()->detach();
            $locked->delete();

            UserActivityLog::query()
                ->where('subject_type', ShortPaymentDraft::class)
                ->where('subject_id', $row['id'])
                ->where('action', 'rfp.short_payment_draft.created')
                ->whereNull('undone_at')
                ->update([
                    'undone_at' => now(),
                    'undone_by' => $request->user()->id,
                    'undone_by_name' => $request->user()->name,
                    'undo_notes' => 'Draft deleted by IT Admin.',
                ]);

            UserActivityLogger::record(
                module: 'RFP',
                action: 'rfp.short_payment_draft.deleted',
                description: "Deleted Short Payment draft #{$row['id']} ({$csList}).",
                subject: null,
                subjectLabel: $csList ?: ("Draft #{$row['id']}"),
                beforeState: ['id' => $row['id'], 'status' => $row['status'], 'record_ids' => $recordIds],
                afterState: null,
                undoHandler: 'restore_short_payment_draft',
                undoPayload: ['row' => $row, 'record_ids' => $recordIds],
                actor: $request->user(),
                request: $request,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', 'Short Payment draft was deleted.');
    }

    public function undo(
        Request $request,
        PaymentRequest $rfp,
        AdminRecordMaintenance $maintenance,
        AdminActivityUndoService $activityUndo,
        AdminUndoPrerequisiteService $prerequisites,
    ): RedirectResponse {
        Gate::authorize('administer-processing-records');
        $data = $request->validate([
            'state_token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'current_password'],
            'activity_log_id' => ['nullable', 'integer', 'exists:user_activity_logs,id'],
            'resolve_prerequisites' => ['nullable', 'boolean'],
        ]);

        // When undoing a tracked per-request action (e.g. step 3/5), execute via AdminActivityUndoService
        // which seamlessly resolves any prerequisites in reverse order and redirects safely if step 1/N deletes the RFP.
        if (! empty($data['activity_log_id'])) {
            if (! hash_equals($maintenance->stateToken($rfp), $data['state_token'])) {
                throw ValidationException::withMessages([
                    'maintenance' => 'This request changed after you opened the page. Refresh it and review the latest step before trying again.',
                ]);
            }

            $log = UserActivityLog::query()->findOrFail((int) $data['activity_log_id']);
            if ($prerequisites->resolveLogPaymentRequestId($log) !== (int) $rfp->id) {
                throw ValidationException::withMessages([
                    'maintenance' => 'The selected undo step does not belong to this request.',
                ]);
            }

            $eval = $prerequisites->evaluateLogUndo($log, $request->user());
            $stepLabel = $eval['step_label'] ?? null;
            $sourceRfpId = $rfp->source_rfp_id;
            $summary = $activityUndo->undo($log, $request->user());
            $prefix = $stepLabel ? "Step {$stepLabel} undone: " : 'Action undone: ';

            if (! PaymentRequest::query()->whereKey($rfp->id)->exists()) {
                $targetUrl = $sourceRfpId && PaymentRequest::query()->whereKey($sourceRfpId)->exists()
                    ? \App\Support\UnifiedShowUrl::forRfp(PaymentRequest::find($sourceRfpId), user: $request->user())
                    : route('lto.index');

                return redirect($targetUrl)->with('success', $prefix.$summary);
            }

            return back()->with('success', $prefix.$summary);
        }

        $token = $data['state_token'];
        if ($request->boolean('resolve_prerequisites')) {
            DB::transaction(function () use ($rfp, $request, $activityUndo, $maintenance) {
                $targetStatus = $maintenance->undoTarget($rfp);
                $clearTransmittals = $rfp->request_type === \App\Services\LtoRequestWorkflow::REGISTRATION
                    && $targetStatus !== null
                    && ! in_array($targetStatus, ['Closed', 'Completed', 'Registered', 'Finished'], true);
                $activityUndo->resolveRequestPrerequisites($rfp, $request->user(), removeAllShortPayments: false, clearTransmittals: $clearTransmittals);
            }, RfpSeries::TRANSACTION_ATTEMPTS);
            $rfp->refresh();
            $token = $maintenance->stateToken($rfp);
        }

        $beforeRfp = $rfp->only(['status', 'approved_by', 'approved_date', 'closed_by', 'closed_at', 'finished_by', 'finished_at', 'short_payment_decision', 'short_payment_decided_by', 'short_payment_decided_at', 'short_payment_decision_notes', 'notes']);
        $beforeVehicles = [];
        foreach ($rfp->items()->with('record')->get() as $it) {
            if ($it->record) {
                $beforeVehicles[$it->record->id] = $it->record->only(['status', 'short_payment_status', 'short_payment_amount', 'request_series_code']);
            }
        }
        $target = $maintenance->undo($rfp, $request->user(), $token);

        UserActivityLogger::record(
            module: 'RFP',
            action: 'rfp.undo',
            description: 'IT Admin moved request '.($rfp->request_series_code ?: $rfp->rfp_number)." back from {$beforeRfp['status']} to {$target}.",
            subject: $rfp,
            subjectLabel: $rfp->request_series_code ?: $rfp->rfp_number,
            beforeState: ['status' => $beforeRfp['status']],
            afterState: ['status' => $target],
            undoHandler: 'undo_rfp_state',
            undoPayload: [
                'rfp_id' => $rfp->id,
                'before' => $beforeRfp,
                'vehicles' => $beforeVehicles,
            ],
            actor: $request->user(),
            request: $request,
            paymentRequestId: $rfp->id,
            isAdminUndo: true,
        );

        return back()->with('success', "Request {$rfp->rfp_number} moved back to {$target}. Linked vehicle statuses were updated.");
    }

    public function destroy(Request $request, PaymentRequest $rfp, AdminRecordMaintenance $maintenance, AdminActivityUndoService $activityUndo): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $data = $request->validate([
            'state_token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'current_password'],
            'resolve_prerequisites' => ['nullable', 'boolean'],
        ]);
        $sourceRfpId = $rfp->source_rfp_id;
        $token = $data['state_token'];
        if ($request->boolean('resolve_prerequisites')) {
            DB::transaction(function () use ($rfp, $request, $activityUndo) {
                $activityUndo->resolveRequestPrerequisites($rfp, $request->user(), removeAllShortPayments: true, clearTransmittals: $rfp->request_type === \App\Services\LtoRequestWorkflow::REGISTRATION);
            }, RfpSeries::TRANSACTION_ATTEMPTS);
            $rfp->refresh();
            $token = $maintenance->stateToken($rfp);
        }
        $maintenance->remove($rfp, $request->user(), $token);

        $targetUrl = $sourceRfpId && PaymentRequest::query()->whereKey($sourceRfpId)->exists()
            ? route('rfp.show', $sourceRfpId)
            : route('lto.index');

        return redirect($targetUrl)->with('success', "Request {$rfp->rfp_number} was removed. Its vehicle records were kept.");
    }

    public function undoDealerReceiptConfirmation(Request $request, LtoRecord $record): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        DB::transaction(function () use ($record, $request) {
            $locked = LtoRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $before = [
                'dealer_receiving_stages' => $locked->getRawOriginal('dealer_receiving_stages'),
                'dealer_received_or_at' => $locked->dealer_received_or_at?->toDateTimeString(),
                'dealer_received_cr_at' => $locked->dealer_received_cr_at?->toDateTimeString(),
                'dealer_received_plate_at' => $locked->dealer_received_plate_at?->toDateTimeString(),
                'dealer_receipt_completed_at' => $locked->dealer_receipt_completed_at?->toDateTimeString(),
                'dealer_receipt_saved_at' => $locked->dealer_receipt_saved_at?->toDateTimeString(),
                'dealer_receipt_updated_by' => $locked->dealer_receipt_updated_by,
            ];

            $locked->forceFill([
                'dealer_receiving_stages' => null,
                'dealer_received_or_at' => null,
                'dealer_received_cr_at' => null,
                'dealer_received_plate_at' => null,
                'dealer_receipt_completed_at' => null,
                'dealer_receipt_saved_at' => null,
                'dealer_receipt_updated_by' => $request->user()->id,
            ])->save();

            UserActivityLog::query()
                ->where('subject_type', LtoRecord::class)
                ->where('subject_id', $locked->id)
                ->where('action', 'dealer_receipt.confirmed')
                ->whereNull('undone_at')
                ->update([
                    'undone_at' => now(),
                    'undone_by' => $request->user()->id,
                    'undone_by_name' => $request->user()->name,
                    'undo_notes' => 'Undone via IT Admin vehicle controls.',
                ]);

            UserActivityLogger::record(
                module: 'Dealer Receipt',
                action: 'dealer_receipt.admin_undone',
                description: "IT Admin undid Dealer Receipt confirmation for vehicle CS #{$locked->cs_no}.",
                subject: $locked,
                subjectLabel: (string) $locked->cs_no,
                beforeState: ['saved_at' => $before['dealer_receipt_saved_at']],
                afterState: ['saved_at' => null],
                undoHandler: 'undo_dealer_receipt_state',
                undoPayload: ['record_id' => $locked->id, 'record_before' => $before],
                actor: $request->user(),
                request: $request,
                isAdminUndo: true,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Dealer Receipt confirmation undone for vehicle CS #{$record->cs_no}.");
    }

    public function undoDealerReceiptDocument(Request $request, LtoRecord $record, DealerReceiptDocument $document, AdminActivityUndoService $activityUndo): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);
        abort_unless((int) $document->lto_record_id === (int) $record->id, 404);

        $docName = $document->original_name ?: 'Dealer receipt document';
        DB::transaction(function () use ($record, $document, $request, $docName, $activityUndo) {
            if ($record->dealer_receipt_saved_at !== null || $record->dealer_receipt_completed_at !== null) {
                $lockedRec = LtoRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
                $lockedRec->forceFill([
                    'dealer_receiving_stages' => null,
                    'dealer_received_or_at' => null,
                    'dealer_received_cr_at' => null,
                    'dealer_received_plate_at' => null,
                    'dealer_receipt_completed_at' => null,
                    'dealer_receipt_saved_at' => null,
                    'dealer_receipt_updated_by' => $request->user()->id,
                ])->save();
            }
            $lockedDoc = DealerReceiptDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $docRow = $lockedDoc->getAttributes();
            $archive = UserActivityLogger::archiveFile($lockedDoc->disk, $lockedDoc->path);
            $lockedDoc->delete();

            UserActivityLog::query()
                ->where('subject_type', LtoRecord::class)
                ->where('subject_id', $record->id)
                ->where('action', 'dealer_receipt.document.uploaded')
                ->whereNull('undone_at')
                ->get()
                ->each(function (UserActivityLog $entry) use ($docRow, $request) {
                    $payload = is_array($entry->undo_payload) ? $entry->undo_payload : [];
                    if ((int) ($payload['document_id'] ?? 0) === (int) $docRow['id']) {
                        $entry->update([
                            'undone_at' => now(),
                            'undone_by' => $request->user()->id,
                            'undone_by_name' => $request->user()->name,
                            'undo_notes' => 'Undone via IT Admin vehicle controls.',
                        ]);
                    }
                });

            UserActivityLogger::record(
                module: 'Dealer Receipt',
                action: 'dealer_receipt.document.admin_undone',
                description: "IT Admin undid uploaded dealer receipt document ({$docName}) for vehicle CS #{$record->cs_no}.",
                subject: $record,
                subjectLabel: (string) $record->cs_no,
                beforeState: ['document_type' => $docRow['document_type'], 'original_name' => $docName],
                afterState: null,
                undoHandler: 'undo_dealer_receipt_document_undone',
                undoPayload: ['document_row' => $docRow, 'archive' => $archive, 'record_id' => $record->id],
                actor: $request->user(),
                request: $request,
                isAdminUndo: true,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Removed uploaded dealer receipt document ({$docName}) for CS #{$record->cs_no}.");
    }

    public function undoBankTransmittal(Request $request, LtoRecord $record): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        DB::transaction(function () use ($record, $request) {
            $locked = LtoRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $before = [
                'bank_transmittal_completed_at' => $locked->bank_transmittal_completed_at?->toDateTimeString(),
                'bank_transmittal_completed_by' => $locked->bank_transmittal_completed_by,
            ];
            $locked->update([
                'bank_transmittal_completed_at' => null,
                'bank_transmittal_completed_by' => null,
            ]);

            UserActivityLog::query()
                ->where('subject_type', LtoRecord::class)
                ->where('subject_id', $locked->id)
                ->where('action', 'vehicle.bank_transmittal.updated')
                ->whereNull('undone_at')
                ->latest('id')
                ->limit(1)
                ->update([
                    'undone_at' => now(),
                    'undone_by' => $request->user()->id,
                    'undone_by_name' => $request->user()->name,
                    'undo_notes' => 'Undone via IT Admin vehicle controls.',
                ]);

            UserActivityLogger::record(
                module: 'Transmittal',
                action: 'vehicle.bank_transmittal.admin_undone',
                description: "IT Admin undid Bank/Company Transmittal confirmation for vehicle CS #{$locked->cs_no}.",
                subject: $locked,
                subjectLabel: (string) $locked->cs_no,
                beforeState: $before,
                afterState: ['bank_transmittal_completed_at' => null],
                undoHandler: 'undo_bank_transmittal',
                undoPayload: ['records' => [$locked->id => $before]],
                actor: $request->user(),
                request: $request,
                isAdminUndo: true,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Bank/Company Transmittal undone for vehicle CS #{$record->cs_no}.");
    }

    public function undoTransferDocument(Request $request, AreaTransferRequest $transfer, AreaTransferDocument $document): RedirectResponse
    {
        Gate::authorize('administer-processing-records');
        $request->validate(['password' => ['required', 'string', 'current_password']]);
        abort_unless((int) $document->area_transfer_request_id === (int) $transfer->id, 404);

        $docName = $document->original_name ?: 'Transfer document';
        DB::transaction(function () use ($transfer, $document, $request, $docName) {
            $lockedDoc = AreaTransferDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $docRow = $lockedDoc->getAttributes();
            $archive = UserActivityLogger::archiveFile($lockedDoc->disk, $lockedDoc->path);
            $lockedDoc->delete();

            UserActivityLogger::record(
                module: 'Transfer',
                action: 'transfer.document.admin_undone',
                description: "IT Admin removed uploaded transfer document ({$docName}) on ".($transfer->request_series_code ?: "Transfer #{$transfer->id}").'.',
                subject: $transfer,
                subjectLabel: $transfer->request_series_code ?: "Transfer #{$transfer->id}",
                beforeState: ['original_name' => $docName],
                afterState: null,
                undoHandler: 'undo_transfer_document_undone',
                undoPayload: ['document_row' => $docRow, 'archive' => $archive, 'transfer_id' => $transfer->id],
                actor: $request->user(),
                request: $request,
                isAdminUndo: true,
            );
        }, RfpSeries::TRANSACTION_ATTEMPTS);

        return back()->with('success', "Removed uploaded transfer document ({$docName}).");
    }

    private function markMatchingRegistrationLogUndone(PaymentRequest $rfp, PaymentRequestItem $item, string $action, ?int $documentId, \App\Models\User $admin): void
    {
        $actionName = match ($action) {
            'document' => 'registration.document.uploaded',
            'plate' => 'registration.physical_plate.updated',
            'verification' => 'registration.verified',
            'original_cr' => 'registration.original_cr.updated',
            default => null,
        };
        if ($actionName === null) {
            return;
        }

        $candidates = UserActivityLog::query()
            ->where('action', $actionName)
            ->whereNull('undone_at')
            ->where(function ($q) use ($rfp) {
                $q->where('payment_request_id', $rfp->id)
                    ->orWhere(fn ($sub) => $sub->where('subject_type', PaymentRequest::class)->where('subject_id', $rfp->id));
            })
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $candidate) {
            $payload = is_array($candidate->undo_payload) ? $candidate->undo_payload : [];
            if ((int) ($payload['item_id'] ?? 0) !== (int) $item->id) {
                continue;
            }
            if ($action === 'document' && $documentId !== null) {
                $docIds = array_map('intval', (array) ($payload['document_ids'] ?? []));
                if (! empty($payload['document_id'])) {
                    $docIds[] = (int) $payload['document_id'];
                }
                if ($docIds !== [] && ! in_array($documentId, $docIds, true)) {
                    continue;
                }
                // Only mark the upload log undone if all documents uploaded in that log entry have now been removed.
                if (count($docIds) > 1 && VehicleRegistrationDocument::query()->whereKey($docIds)->exists()) {
                    continue;
                }
            }
            $candidate->update([
                'undone_at' => now(),
                'undone_by' => $admin->id,
                'undone_by_name' => $admin->name,
                'undo_notes' => "Undone via IT Admin registration control ({$action}).",
            ]);
            break;
        }
    }
}
