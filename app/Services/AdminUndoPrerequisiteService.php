<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates per-request/per-subject action numbering (e.g. 3/5) and all LIFO + cross-entity
 * prerequisites so IT Admin undo controls never trigger unexpected runtime or validation errors.
 */
class AdminUndoPrerequisiteService
{
    private const TRANSMITTAL_COLUMNS = [
        'customer_transmittal_id',
        'or_cr_transmittal_id',
        'physical_plate_transmittal_id',
        'original_cr_transmittal_id',
        'transferred_transmittal_id',
    ];

    /**
     * Resolve the canonical sequence group key for a logged action.
     * Admin undo audit entries are excluded from user-action step numbering.
     */
    public function groupKeyForLog(UserActivityLog $log): ?string
    {
        if ($log->is_admin_undo || UserActivityLogger::isAdminUndoAction((string) $log->action)) {
            return null;
        }

        $rfpId = $this->resolveLogPaymentRequestId($log);
        if ($rfpId !== null) {
            return "rfp:{$rfpId}";
        }

        if (filled($log->subject_type) && $log->subject_id) {
            return "{$log->subject_type}:{$log->subject_id}";
        }

        $payload = is_array($log->undo_payload) ? $log->undo_payload : [];

        return match ($log->undo_handler) {
            'undo_rfp_deleted' => ! empty($payload['rfp']['id']) ? 'rfp:'.(int) $payload['rfp']['id'] : null,
            'undo_transfer_deleted' => ! empty($payload['transfer']['id']) ? AreaTransferRequest::class.':'.(int) $payload['transfer']['id'] : null,
            'undo_transmittal_deleted' => ! empty($payload['transmittal']['id']) ? CustomerTransmittal::class.':'.(int) $payload['transmittal']['id'] : null,
            'undo_vehicle_deleted' => ! empty($payload['row']['id']) ? LtoRecord::class.':'.(int) $payload['row']['id'] : null,
            'restore_short_payment_draft' => ! empty($payload['row']['id']) ? ShortPaymentDraft::class.':'.(int) $payload['row']['id'] : null,
            'undo_user_deleted' => ! empty($payload['row']['id']) ? User::class.':'.(int) $payload['row']['id'] : null,
            default => null,
        };
    }

    public function resolveLogPaymentRequestId(UserActivityLog $log): ?int
    {
        if (! empty($log->payment_request_id)) {
            return (int) $log->payment_request_id;
        }
        if ($log->subject_type === PaymentRequest::class && $log->subject_id) {
            return (int) $log->subject_id;
        }
        $payload = is_array($log->undo_payload) ? $log->undo_payload : [];
        foreach (['rfp_id', 'source_rfp_id'] as $key) {
            if (! empty($payload[$key]) && is_numeric($payload[$key])) {
                return (int) $payload[$key];
            }
        }
        if (! empty($payload['rfp']['id']) && is_numeric($payload['rfp']['id'])) {
            return (int) $payload['rfp']['id'];
        }

        return null;
    }

    /**
     * Batch-compute step indicators (e.g. 3/5) and prerequisite status for a page of activity logs.
     *
     * @param  iterable<int, UserActivityLog>  $logs
     * @return array<int, array<string, mixed>>
     */
    public function annotateLogs(iterable $logs, ?User $admin = null): array
    {
        $collection = collect($logs);
        if ($collection->isEmpty()) {
            return [];
        }

        $rfpIds = [];
        $subjectPairs = [];
        $groupKeysByLogId = [];

        foreach ($collection as $log) {
            $key = $this->groupKeyForLog($log);
            $groupKeysByLogId[$log->id] = $key;
            if ($key === null) {
                continue;
            }
            if (str_starts_with($key, 'rfp:')) {
                $rfpIds[] = (int) substr($key, 4);
            } elseif (str_contains($key, ':')) {
                [$type, $id] = explode(':', $key, 2);
                $subjectPairs[$type][] = (int) $id;
            }
        }

        $rfpIds = array_values(array_unique($rfpIds));
        $groupIndex = $this->buildGroupIndex($rfpIds, $subjectPairs);

        $annotations = [];
        foreach ($collection as $log) {
            $key = $groupKeysByLogId[$log->id] ?? null;
            $groupMeta = $key !== null ? ($groupIndex[$key] ?? null) : null;
            $annotations[$log->id] = $this->evaluateLogUndo($log, $admin, $groupMeta);
        }

        return $annotations;
    }

    /**
     * Authoritative prerequisite evaluation for undoing a single UserActivityLog entry.
     * Used both for UI rendering and inside AdminActivityUndoService::undo() transactions.
     *
     * @return array<string, mixed>
     */
    public function evaluateLogUndo(UserActivityLog $log, ?User $admin = null, ?array $groupMeta = null): array
    {
        $isAdminUndo = (bool) ($log->is_admin_undo || UserActivityLogger::isAdminUndoAction((string) $log->action));
        $groupKey = $this->groupKeyForLog($log);

        if (! $isAdminUndo && $groupMeta === null && $groupKey !== null) {
            $rfpIds = str_starts_with($groupKey, 'rfp:') ? [(int) substr($groupKey, 4)] : [];
            $subjectPairs = [];
            if (! str_starts_with($groupKey, 'rfp:') && str_contains($groupKey, ':')) {
                [$type, $id] = explode(':', $groupKey, 2);
                $subjectPairs[$type] = [(int) $id];
            }
            $groupIndex = $this->buildGroupIndex($rfpIds, $subjectPairs);
            $groupMeta = $groupIndex[$groupKey] ?? null;
        }

        $step = $groupMeta['positions'][$log->id] ?? null;
        $total = $groupMeta['total'] ?? null;
        $stepLabel = ($step !== null && $total !== null && $total > 0) ? "{$step}/{$total}" : null;
        $isGrouped = (bool) ($groupMeta['grouped'] ?? false);
        $groupCount = (int) ($groupMeta['group_count'] ?? ($isGrouped ? $total : 0));
        $groupEntries = $groupMeta['entries'] ?? [];

        if ($log->undone_at !== null) {
            return [
                'group_key' => $groupKey,
                'step' => $step,
                'total' => $total,
                'step_label' => $stepLabel,
                'grouped' => $isGrouped,
                'group_count' => $groupCount,
                'group_entries' => $groupEntries,
                'allowed' => false,
                'status' => 'undone',
                'blockers' => [],
                'blocker_summary' => null,
                'prerequisite_log_id' => null,
            ];
        }

        if ($isAdminUndo && ! $log->canBeUndone()) {
            return [
                'group_key' => null,
                'step' => null,
                'total' => null,
                'step_label' => null,
                'grouped' => false,
                'group_count' => 0,
                'group_entries' => [],
                'allowed' => false,
                'status' => 'admin_undo',
                'blockers' => [],
                'blocker_summary' => null,
                'prerequisite_log_id' => null,
            ];
        }

        if (! $log->canBeUndone()) {
            return [
                'group_key' => $groupKey,
                'step' => $step,
                'total' => $total,
                'step_label' => $stepLabel,
                'grouped' => $isGrouped,
                'group_count' => $groupCount,
                'group_entries' => $groupEntries,
                'allowed' => false,
                'status' => 'readonly',
                'blockers' => [],
                'blocker_summary' => null,
                'prerequisite_log_id' => null,
            ];
        }

        $blockers = [];
        $prerequisiteLogId = null;

        // 1. Strict LIFO prerequisite: any later non-undone undoable action in the same request/subject must be undone first.
        if ($groupMeta !== null && ! empty($groupMeta['latest_active_undoable'])) {
            $latest = $groupMeta['latest_active_undoable'];
            if ((int) $latest['id'] !== (int) $log->id && (int) $latest['id'] > (int) $log->id) {
                $laterLabel = "{$latest['step']}/{$total}";
                $prerequisiteLogId = (int) $latest['id'];
                $blockers[] = [
                    'message' => "Undo later step {$laterLabel} ({$latest['short_description']}) first.",
                    'url' => null,
                    'link_label' => null,
                ];
            }
        }

        // 2. Handler-specific entity and cross-entity prerequisites.
        $payload = is_array($log->undo_payload) ? $log->undo_payload : [];
        foreach ($this->evaluateHandlerPrerequisites((string) $log->undo_handler, $payload, $admin) as $blocker) {
            $blockers[] = $blocker;
        }

        $allowed = $blockers === [];

        return [
            'group_key' => $groupKey,
            'step' => $step,
            'total' => $total,
            'step_label' => $stepLabel,
            'grouped' => $isGrouped,
            'group_count' => $groupCount,
            'group_entries' => $groupEntries,
            'allowed' => $allowed,
            'status' => $allowed ? 'ready' : 'blocked',
            'blockers' => $blockers,
            'blocker_summary' => $blockers !== [] ? $blockers[0]['message'] : null,
            'prerequisite_log_id' => $prerequisiteLogId,
        ];
    }

    /**
     * Build the IT Admin undo plan for a specific PaymentRequest, including X/Y action indicator
     * and full prerequisite evaluation for both Undo Last Step and Remove Request.
     *
     * @return array<string, mixed>
     */
    public function forRequest(PaymentRequest $rfp, ?User $admin = null): array
    {
        $freshRfp = PaymentRequest::query()
            ->with(['items.record', 'items.registrationDocuments', 'shortPaymentRfps'])
            ->find($rfp->id) ?? $rfp;

        $logs = $this->requestUserActionLogs($freshRfp->id);
        $totalLogs = $logs->count();
        $logsUrl = route('admin.activity-logs.index', ['request_id' => $freshRfp->id]);

        $removeBlockers = $this->evaluateRequestRemovalPrerequisites($freshRfp);
        $removeAllowed = $removeBlockers === [];

        if ($totalLogs > 0) {
            $positions = [];
            $latestActiveLog = null;
            $latestActiveStep = null;

            foreach ($logs->values() as $idx => $entry) {
                $pos = $idx + 1;
                $positions[$entry->id] = $pos;
                if ($entry->canBeUndone()) {
                    $latestActiveLog = $entry;
                    $latestActiveStep = $pos;
                }
            }

            if ($latestActiveLog !== null) {
                $groupMeta = [
                    'total' => $totalLogs,
                    'positions' => $positions,
                    'latest_active_undoable' => [
                        'id' => $latestActiveLog->id,
                        'step' => $latestActiveStep,
                        'short_description' => $this->shorten($latestActiveLog->description),
                    ],
                ];
                $eval = $this->evaluateLogUndo($latestActiveLog, $admin, $groupMeta);

                return [
                    'mode' => 'activity_log',
                    'has_logs' => true,
                    'can_undo' => true,
                    'allowed' => $eval['allowed'],
                    'log' => $latestActiveLog,
                    'log_id' => $latestActiveLog->id,
                    'step' => $latestActiveStep,
                    'total' => $totalLogs,
                    'step_label' => "{$latestActiveStep}/{$totalLogs}",
                    'action_description' => $latestActiveLog->description,
                    'target_label' => $this->describeActivityUndoTarget($latestActiveLog, $freshRfp),
                    'will_delete_request' => $latestActiveLog->undo_handler === 'undo_rfp_created',
                    'blockers' => $eval['blockers'],
                    'blocker_summary' => $eval['blocker_summary'],
                    'remove_allowed' => $removeAllowed,
                    'remove_blockers' => $removeBlockers,
                    'remove_blocker_summary' => $removeBlockers[0]['message'] ?? null,
                    'logs_url' => $logsUrl,
                ];
            }
        }

        // Fallback for requests without logged user actions (legacy data or seeded fixtures).
        $maintenance = app(AdminRecordMaintenance::class);
        $target = $maintenance->undoTarget($freshRfp);
        $workflowStep = $this->workflowStepNumbers($freshRfp);

        if ($target === null) {
            return [
                'mode' => 'none',
                'has_logs' => $totalLogs > 0,
                'can_undo' => false,
                'allowed' => false,
                'log' => null,
                'log_id' => null,
                'step' => $totalLogs > 0 ? 0 : $workflowStep['step'],
                'total' => $totalLogs > 0 ? $totalLogs : $workflowStep['total'],
                'step_label' => $totalLogs > 0 ? "0/{$totalLogs}" : "{$workflowStep['step']}/{$workflowStep['total']}",
                'action_description' => null,
                'target_label' => null,
                'will_delete_request' => false,
                'blockers' => [],
                'blocker_summary' => null,
                'remove_allowed' => $removeAllowed,
                'remove_blockers' => $removeBlockers,
                'remove_blocker_summary' => $removeBlockers[0]['message'] ?? null,
                'logs_url' => $logsUrl,
            ];
        }

        $blockers = $this->evaluateWorkflowUndoPrerequisites($freshRfp, $target);

        return [
            'mode' => 'workflow',
            'has_logs' => $totalLogs > 0,
            'can_undo' => true,
            'allowed' => $blockers === [],
            'log' => null,
            'log_id' => null,
            'step' => $workflowStep['step'],
            'total' => $workflowStep['total'],
            'step_label' => "{$workflowStep['step']}/{$workflowStep['total']}",
            'action_description' => "Move status from {$freshRfp->status} back to {$target}",
            'target_label' => $target,
            'will_delete_request' => false,
            'blockers' => $blockers,
            'blocker_summary' => $blockers[0]['message'] ?? null,
            'remove_allowed' => $removeAllowed,
            'remove_blockers' => $removeBlockers,
            'remove_blocker_summary' => $removeBlockers[0]['message'] ?? null,
            'logs_url' => $logsUrl,
        ];
    }

    /**
     * Evaluate prerequisites for individual IT Admin registration undo buttons on a vehicle item.
     *
     * @return array<string, array{allowed: bool, blockers: array, blocker_summary: ?string}>
     */
    public function forRegistrationItem(PaymentRequest $rfp, PaymentRequestItem $item): array
    {
        $freshRfp = PaymentRequest::query()
            ->with(['items.record', 'shortPaymentRfps'])
            ->find($rfp->id) ?? $rfp;
        $record = $item->record?->fresh() ?? ($item->lto_record_id ? LtoRecord::find($item->lto_record_id) : null);

        $sharedBlockers = [];
        if ($freshRfp->request_type !== LtoRequestWorkflow::REGISTRATION || ! $record) {
            $sharedBlockers[] = ['message' => 'Registration undo is only available for linked Registration vehicles.', 'url' => null, 'link_label' => null];
        } else {
            $allowedStatuses = ['For Approval', 'Approved', 'Paid', 'Accomplished', 'Released', 'Processing', 'To be verified', 'Closed', 'Completed', 'Registered', 'Finished'];
            if (! in_array($freshRfp->status, $allowedStatuses, true)) {
                $sharedBlockers[] = ['message' => "Cannot undo registration steps while request status is {$freshRfp->status}.", 'url' => null, 'link_label' => null];
            }

            if ($transferBlocker = $this->findPendingTransferBlocker($freshRfp)) {
                $sharedBlockers[] = $transferBlocker;
            }

            if ($spBlocker = $this->findActiveShortPaymentBlocker($freshRfp)) {
                $sharedBlockers[] = $spBlocker;
            }

            $otherRfp = $record->paymentRequests()
                ->where('payment_requests.id', '<>', $freshRfp->id)
                ->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])
                ->first();
            if ($otherRfp) {
                $otherRef = $otherRfp->request_series_code ?: $otherRfp->rfp_number;
                $sharedBlockers[] = [
                    'message' => "Undo or remove linked request {$otherRef} first.",
                    'url' => route('rfp.show', $otherRfp),
                    'link_label' => $otherRef,
                ];
            }
        }

        // Verification can be undone if shared prerequisites pass.
        $verificationBlockers = $sharedBlockers;
        if (! $item->registration_verified_at) {
            $verificationBlockers[] = ['message' => 'This vehicle has no verification to undo.', 'url' => null, 'link_label' => null];
        }

        // Physical Plate requires verification undone first + no physical-plate transmittal.
        $plateBlockers = $sharedBlockers;
        if ($item->registration_verified_at) {
            $plateBlockers[] = ['message' => 'Undo Verification for this vehicle first.', 'url' => null, 'link_label' => null];
        }
        if ($record) {
            $plateTransmittal = $this->findPlateTransmittal($record);
            if ($plateTransmittal) {
                $ref = $plateTransmittal->reference();
                $plateBlockers[] = [
                    'message' => "Undo or delete linked Transmittal {$ref} first.",
                    'url' => route('customer-transmittals.show', $plateTransmittal),
                    'link_label' => $ref,
                ];
            }
        }

        // Original CR requires no Original CR transmittal linked.
        $originalCrBlockers = $sharedBlockers;
        if ($record && $record->original_cr_transmittal_id) {
            $crTr = CustomerTransmittal::find($record->original_cr_transmittal_id);
            $ref = $crTr ? $crTr->reference() : "Transmittal #{$record->original_cr_transmittal_id}";
            $originalCrBlockers[] = [
                'message' => "Undo or delete linked Original CR Transmittal {$ref} first.",
                'url' => $crTr ? route('customer-transmittals.show', $crTr) : null,
                'link_label' => $crTr ? $ref : null,
            ];
        }

        // Document (OR/CR) requires verification + physical plate undone first + no active customer transmittal.
        $documentBlockers = $sharedBlockers;
        if ($item->registration_verified_at) {
            $documentBlockers[] = ['message' => 'Undo Verification for this vehicle first.', 'url' => null, 'link_label' => null];
        }
        if ($record && $record->has_physical_plate) {
            $documentBlockers[] = ['message' => 'Undo Physical Plate for this vehicle first.', 'url' => null, 'link_label' => null];
        }
        if ($record) {
            $transmittal = $this->findAnyTransmittalForRecords(collect([$record]));
            if ($transmittal) {
                $ref = $transmittal->reference();
                $documentBlockers[] = [
                    'message' => "Undo or delete linked Customer Transmittal {$ref} first.",
                    'url' => route('customer-transmittals.show', $transmittal),
                    'link_label' => $ref,
                ];
            }
        }

        return [
            'verification' => [
                'allowed' => $verificationBlockers === [],
                'blockers' => $verificationBlockers,
                'blocker_summary' => $verificationBlockers[0]['message'] ?? null,
            ],
            'plate' => [
                'allowed' => $plateBlockers === [],
                'blockers' => $plateBlockers,
                'blocker_summary' => $plateBlockers[0]['message'] ?? null,
            ],
            'original_cr' => [
                'allowed' => $originalCrBlockers === [],
                'blockers' => $originalCrBlockers,
                'blocker_summary' => $originalCrBlockers[0]['message'] ?? null,
            ],
            'document' => [
                'allowed' => $documentBlockers === [],
                'blockers' => $documentBlockers,
                'blocker_summary' => $documentBlockers[0]['message'] ?? null,
            ],
        ];
    }

    /**
     * Evaluate prerequisites for IT Admin Dealer Receipt & Bank Transmittal undo controls on a vehicle.
     *
     * @return array<string, mixed>
     */
    public function forDealerReceipt(LtoRecord $record): array
    {
        $fresh = LtoRecord::query()->with('dealerReceiptDocuments')->find($record->id) ?? $record;
        $hasConfirmation = $fresh->dealer_receipt_saved_at !== null
            || $fresh->dealer_receipt_completed_at !== null
            || $fresh->dealer_received_or_at !== null
            || $fresh->dealer_received_cr_at !== null
            || $fresh->dealer_received_plate_at !== null;
        $documents = $fresh->dealerReceiptDocuments->sortBy('id')->values();
        $hasBankTransmittal = $fresh->bank_transmittal_completed_at !== null;

        $docBlockers = [];
        if ($hasConfirmation) {
            $docBlockers[] = [
                'message' => 'Undo Dealer Receipt confirmation first before removing uploaded receipt documents.',
                'url' => null,
                'link_label' => null,
            ];
        }

        return [
            'has_any' => $hasConfirmation || $documents->isNotEmpty() || $hasBankTransmittal,
            'has_confirmation' => $hasConfirmation,
            'documents' => $documents,
            'has_bank_transmittal' => $hasBankTransmittal,
            'undo_confirmation' => [
                'allowed' => $hasConfirmation,
                'blockers' => [],
                'blocker_summary' => null,
            ],
            'undo_document' => [
                'allowed' => $docBlockers === [],
                'blockers' => $docBlockers,
                'blocker_summary' => $docBlockers[0]['message'] ?? null,
            ],
            'undo_bank_transmittal' => [
                'allowed' => $hasBankTransmittal,
                'blockers' => [],
                'blocker_summary' => null,
            ],
        ];
    }

    /**
     * Evaluate prerequisites and step numbering for an AreaTransferRequest admin undo.
     *
     * @return array<string, mixed>
     */
    public function forTransfer(AreaTransferRequest $transfer): array
    {
        $current = AreaTransferRequest::query()->with('vehicle')->find($transfer->id) ?? $transfer;
        $vehicle = $current->vehicle;
        $blockers = [];

        if (! $vehicle || $current->payment_request_id !== null) {
            $blockers[] = ['message' => 'Transfer cannot be undone because its vehicle or original state is unavailable.', 'url' => null, 'link_label' => null];
        } else {
            $laterTransfer = AreaTransferRequest::query()
                ->where('lto_record_id', $vehicle->id)
                ->where('id', '>', $current->id)
                ->orderByDesc('id')
                ->first();
            if ($laterTransfer) {
                $ref = $laterTransfer->request_series_code ?: "Transfer #{$laterTransfer->id}";
                $blockers[] = [
                    'message' => "Undo later transfer {$ref} first.",
                    'url' => route('transfers.show', $laterTransfer),
                    'link_label' => $ref,
                ];
            }

            $history = $current->undo_history ?? [];
            $cancelIndex = collect($history)->keys()->reverse()->first(fn ($index) => ($history[$index]['action'] ?? null) === 'cancel_rejected'
                && empty($history[$index]['undone_at']));

            if ($current->isCancelled() && $cancelIndex !== null) {
                if (! $vehicle->isUnprocessedForTransfer()
                    || RfpRates::canonicalArea((string) $vehicle->region) !== RfpRates::canonicalArea($current->from_area)
                    || AreaTransferRequest::where('lto_record_id', $vehicle->id)->whereKeyNot($current->id)->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->exists()) {
                    $blockers[] = ['message' => 'Undo the vehicle\'s later processing or pending transfer before reopening this transfer.', 'url' => null, 'link_label' => null];
                }
            } elseif ($current->isAccepted() && $current->assigned_to !== null && ! empty($current->assignment_history)) {
                // Assignment step undo is safe when no later transfer exists.
            } elseif ($current->isAccepted()) {
                $snapshot = $current->undo_snapshot;
                if (empty($snapshot['before']) || empty($snapshot['after'])) {
                    $blockers[] = ['message' => 'Original vehicle details were not saved for this older transfer.', 'url' => null, 'link_label' => null];
                } else {
                    $activeRfp = $vehicle->paymentRequests()->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->first();
                    if ($activeRfp) {
                        $ref = $activeRfp->request_series_code ?: $activeRfp->rfp_number;
                        $blockers[] = [
                            'message' => "Undo or remove linked request {$ref} before undoing transfer acceptance.",
                            'url' => route('rfp.show', $activeRfp),
                            'link_label' => $ref,
                        ];
                    } else {
                        $actual = json_decode(json_encode($vehicle->only(AdminTransferUndo::SNAPSHOT_FIELDS), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                        if ($actual !== $snapshot['after'] || $current->request_series_code !== ($snapshot['transfer_series_after'] ?? null)) {
                            $blockers[] = ['message' => 'Vehicle fields changed after transfer acceptance. Undo those vehicle edits first.', 'url' => route('admin.activity-logs.index', ['search' => $vehicle->cs_no]), 'link_label' => 'Activity Logs'];
                        }
                    }
                }
            } elseif ($current->isRejected() || $current->isCancelled()) {
                if (! $vehicle->isUnprocessedForTransfer()
                    || RfpRates::canonicalArea((string) $vehicle->region) !== RfpRates::canonicalArea($current->from_area)
                    || AreaTransferRequest::where('lto_record_id', $vehicle->id)->whereKeyNot($current->id)->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->exists()) {
                    $blockers[] = ['message' => 'Undo the vehicle\'s current processing or pending transfer before reopening this transfer.', 'url' => null, 'link_label' => null];
                }
            } elseif (! $current->isAwaitingApproval()) {
                $blockers[] = ['message' => 'This transfer has no step that can be undone.', 'url' => null, 'link_label' => null];
            }
        }

        // Compute step X/Y from transfer activity logs (or workflow fallback).
        $stepMeta = $this->subjectStepSummary(AreaTransferRequest::class, $current->id);
        if ($stepMeta === null) {
            $step = match (true) {
                $current->isAccepted() && $current->assigned_to !== null => 3,
                $current->isAccepted() || $current->isRejected() || $current->isCancelled() => 2,
                default => 1,
            };
            $stepMeta = ['step' => $step, 'total' => $step, 'step_label' => "{$step}/{$step}"];
        }

        return [
            'allowed' => $blockers === [],
            'blockers' => $blockers,
            'blocker_summary' => $blockers[0]['message'] ?? null,
            'step' => $stepMeta['step'],
            'total' => $stepMeta['total'],
            'step_label' => $stepMeta['step_label'],
        ];
    }

    /**
     * Evaluate prerequisites for CustomerTransmittal admin controls (Undo Signed Scan, Undo Bank Receipt, Delete).
     *
     * @return array<string, mixed>
     */
    public function forTransmittal(CustomerTransmittal $transmittal): array
    {
        $fresh = CustomerTransmittal::query()->find($transmittal->id) ?? $transmittal;
        $linkedVehicles = $this->linkedVehiclesForTransmittal($fresh->id);

        $dealerReceiptBlocker = $this->findDealerReceiptBlocker($linkedVehicles);

        $undoScanBlockers = [];
        if (! filled($fresh->path)) {
            $undoScanBlockers[] = ['message' => 'No signed scan is currently uploaded.', 'url' => null, 'link_label' => null];
        }
        if (filled($fresh->bank_receipt_path)) {
            $undoScanBlockers[] = ['message' => "Undo Bank Transmittal Receipt on {$fresh->reference()} first.", 'url' => null, 'link_label' => null];
        }
        if ($dealerReceiptBlocker !== null) {
            $undoScanBlockers[] = $dealerReceiptBlocker;
        }

        $undoBankBlockers = [];
        if (! filled($fresh->bank_receipt_path)) {
            $undoBankBlockers[] = ['message' => 'No bank transmittal receipt is currently uploaded.', 'url' => null, 'link_label' => null];
        }

        $deleteBlockers = [];
        if ($dealerReceiptBlocker !== null) {
            $deleteBlockers[] = $dealerReceiptBlocker;
        }

        $stepMeta = $this->subjectStepSummary(CustomerTransmittal::class, $fresh->id);
        if ($stepMeta === null) {
            $steps = 1 + (filled($fresh->path) ? 1 : 0) + (filled($fresh->bank_receipt_path) ? 1 : 0);
            $stepMeta = ['step' => $steps, 'total' => $steps, 'step_label' => "{$steps}/{$steps}"];
        }

        return [
            'step' => $stepMeta['step'],
            'total' => $stepMeta['total'],
            'step_label' => $stepMeta['step_label'],
            'undo_scan' => [
                'allowed' => $undoScanBlockers === [],
                'blockers' => $undoScanBlockers,
                'blocker_summary' => $undoScanBlockers[0]['message'] ?? null,
            ],
            'undo_bank_receipt' => [
                'allowed' => $undoBankBlockers === [],
                'blockers' => $undoBankBlockers,
                'blocker_summary' => $undoBankBlockers[0]['message'] ?? null,
            ],
            'delete' => [
                'allowed' => $deleteBlockers === [],
                'blockers' => $deleteBlockers,
                'blocker_summary' => $deleteBlockers[0]['message'] ?? null,
            ],
        ];
    }

    /**
     * Evaluate handler-specific database/workflow prerequisites so AdminActivityUndoService::undo()
     * never fails with an unexpected validation or SQL constraint error.
     *
     * @return array<int, array{message: string, url: ?string, link_label: ?string}>
     */
    public function evaluateHandlerPrerequisites(string $handler, array $payload, ?User $admin = null): array
    {
        $blockers = [];

        switch ($handler) {
            case 'delete_short_payment_draft':
                $draft = ShortPaymentDraft::query()->find($payload['draft_id'] ?? 0);
                if ($draft && $draft->status === ShortPaymentDraft::STATUS_GENERATED) {
                    $genRfp = $draft->generated_rfp_id ? PaymentRequest::find($draft->generated_rfp_id) : null;
                    $ref = $genRfp ? ($genRfp->request_series_code ?: $genRfp->rfp_number) : ('RFP #'.$draft->generated_rfp_id);
                    $blockers[] = [
                        'message' => "Undo or remove generated Short Payment request {$ref} first.",
                        'url' => $genRfp ? route('rfp.show', $genRfp) : null,
                        'link_label' => $genRfp ? $ref : null,
                    ];
                }
                break;

            case 'restore_short_payment_draft':
                $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
                if (! $row || empty($row['id'])) {
                    $blockers[] = ['message' => 'Draft snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (ShortPaymentDraft::query()->whereKey($row['id'])->exists()) {
                    $blockers[] = ['message' => "Short Payment draft #{$row['id']} already exists.", 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_vehicle_created':
                $record = LtoRecord::query()->find($payload['record_id'] ?? 0);
                if ($record) {
                    $linkedRfp = $record->paymentRequests()->first();
                    if ($linkedRfp) {
                        $ref = $linkedRfp->request_series_code ?: $linkedRfp->rfp_number;
                        $blockers[] = [
                            'message' => "Undo or remove linked request {$ref} before undoing vehicle creation.",
                            'url' => route('rfp.show', $linkedRfp),
                            'link_label' => $ref,
                        ];
                    }
                    $linkedTransfer = $record->transferRequests()->first();
                    if ($linkedTransfer) {
                        $tRef = $linkedTransfer->request_series_code ?: "Transfer #{$linkedTransfer->id}";
                        $blockers[] = [
                            'message' => "Undo or delete linked {$tRef} first.",
                            'url' => route('transfers.show', $linkedTransfer),
                            'link_label' => $tRef,
                        ];
                    }
                    $linkedTransmittal = $this->findAnyTransmittalForRecords(collect([$record]));
                    if ($linkedTransmittal) {
                        $trRef = $linkedTransmittal->reference();
                        $blockers[] = [
                            'message' => "Undo or delete linked Transmittal {$trRef} first.",
                            'url' => route('customer-transmittals.show', $linkedTransmittal),
                            'link_label' => $trRef,
                        ];
                    }
                }
                break;

            case 'undo_vehicle_updated':
                $record = LtoRecord::query()->find($payload['record_id'] ?? 0);
                if (! $record) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists. Restore the deleted vehicle first.', 'url' => null, 'link_label' => null];
                } elseif (empty($payload['before']) || ! is_array($payload['before'])) {
                    $blockers[] = ['message' => 'No prior field values are available to restore.', 'url' => null, 'link_label' => null];
                } elseif (array_key_exists('has_physical_plate', $payload['before']) && ! $payload['before']['has_physical_plate'] && $record->has_physical_plate) {
                    $plateTransmittal = $this->findPlateTransmittal($record);
                    if ($plateTransmittal) {
                        $ref = $plateTransmittal->reference();
                        $blockers[] = [
                            'message' => "Undo or delete linked Physical Plate Transmittal {$ref} first.",
                            'url' => route('customer-transmittals.show', $plateTransmittal),
                            'link_label' => $ref,
                        ];
                    }
                }
                break;

            case 'undo_vehicle_deleted':
                $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
                if (! $row || empty($row['id'])) {
                    $blockers[] = ['message' => 'Vehicle snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (! empty($row['cs_no']) && LtoRecord::query()->where('cs_no', $row['cs_no'])->where('id', '<>', $row['id'])->exists()) {
                    $blockers[] = ['message' => "Another vehicle with CS #{$row['cs_no']} already exists. Remove it before restoring.", 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_vehicle_imported':
                $createdIds = array_values(array_map('intval', (array) ($payload['created_ids'] ?? [])));
                if ($createdIds !== []) {
                    if (PaymentRequestItem::query()->whereIn('lto_record_id', $createdIds)->exists()) {
                        $blockers[] = ['message' => 'One or more imported vehicles are linked to an RFP. Undo or remove those RFPs first.', 'url' => null, 'link_label' => null];
                    }
                    if (AreaTransferRequest::query()->whereIn('lto_record_id', $createdIds)->exists()) {
                        $blockers[] = ['message' => 'One or more imported vehicles have Area Transfer records. Undo or delete those transfers first.', 'url' => null, 'link_label' => null];
                    }
                }
                break;

            case 'undo_original_cr':
                $record = LtoRecord::query()->find($payload['record_id'] ?? 0);
                if (! $record) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists. Restore the deleted vehicle first.', 'url' => null, 'link_label' => null];
                } elseif (empty($payload['before']['has_original_cr']) && $record->original_cr_transmittal_id) {
                    $tr = CustomerTransmittal::find($record->original_cr_transmittal_id);
                    $ref = $tr ? $tr->reference() : "Transmittal #{$record->original_cr_transmittal_id}";
                    $blockers[] = [
                        'message' => "Undo or delete linked Original CR Transmittal {$ref} first.",
                        'url' => $tr ? route('customer-transmittals.show', $tr) : null,
                        'link_label' => $tr ? $ref : null,
                    ];
                }
                break;

            case 'undo_rfp_created':
                $rfp = PaymentRequest::query()->with(['items.record', 'items.registrationDocuments', 'shortPaymentRfps'])->find($payload['rfp_id'] ?? 0);
                if ($rfp) {
                    foreach ($this->evaluateRequestRemovalPrerequisites($rfp, includeDocumentCheck: true) as $b) {
                        $blockers[] = $b;
                    }
                }
                break;

            case 'undo_rfp_deleted':
                $row = is_array($payload['rfp'] ?? null) ? $payload['rfp'] : null;
                if (! $row || empty($row['id'])) {
                    $blockers[] = ['message' => 'RFP snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } else {
                    if (! empty($row['rfp_number']) && PaymentRequest::query()->where('rfp_number', $row['rfp_number'])->where('id', '<>', $row['id'])->exists()) {
                        $blockers[] = ['message' => "Another request already uses RFP number {$row['rfp_number']}. Remove it first.", 'url' => null, 'link_label' => null];
                    }
                    if (! empty($row['request_series_code_canonical']) && PaymentRequest::query()->where('request_series_code_canonical', $row['request_series_code_canonical'])->where('id', '<>', $row['id'])->exists()) {
                        $blockers[] = ['message' => "Another request already uses series code {$row['request_series_code']}. Remove it first.", 'url' => null, 'link_label' => null];
                    }
                    if (! empty($row['source_rfp_id']) && ! PaymentRequest::query()->whereKey((int) $row['source_rfp_id'])->exists()) {
                        $blockers[] = ['message' => "Restore the deleted parent Registration RFP #{$row['source_rfp_id']} first.", 'url' => null, 'link_label' => null];
                    }
                }
                break;

            case 'undo_rfp_state':
                $rfpMap = is_array($payload['rfps'] ?? null) ? $payload['rfps'] : [];
                if ($rfpMap === [] && ! empty($payload['rfp_id']) && is_array($payload['before'] ?? null)) {
                    $rfpMap[(int) $payload['rfp_id']] = $payload['before'];
                }
                if ($rfpMap === []) {
                    $blockers[] = ['message' => 'RFP state snapshot is unavailable.', 'url' => null, 'link_label' => null];
                    break;
                }
                foreach ($rfpMap as $rfpId => $before) {
                    $rfp = PaymentRequest::query()->with(['items.record', 'shortPaymentRfps'])->find((int) $rfpId);
                    if (! $rfp) {
                        $blockers[] = ['message' => "Request #{$rfpId} no longer exists. Restore the deleted request first.", 'url' => null, 'link_label' => null];
                        continue;
                    }
                    $targetStatus = is_array($before) && isset($before['status']) ? (string) $before['status'] : (string) $rfp->status;
                    foreach ($this->evaluateWorkflowUndoPrerequisites($rfp, $targetStatus) as $b) {
                        $blockers[] = $b;
                    }
                }
                break;

            case 'undo_registration_document_uploaded':
                $rfp = ! empty($payload['rfp_id']) ? PaymentRequest::query()->with(['items.record', 'shortPaymentRfps'])->find((int) $payload['rfp_id']) : null;
                $record = ! empty($payload['record_id']) ? LtoRecord::find((int) $payload['record_id']) : null;
                if ($rfp) {
                    if ($tb = $this->findPendingTransferBlocker($rfp)) {
                        $blockers[] = $tb;
                    }
                    if ($sb = $this->findActiveShortPaymentBlocker($rfp)) {
                        $blockers[] = $sb;
                    }
                }
                if ($record) {
                    $tr = $this->findAnyTransmittalForRecords(collect([$record]));
                    if ($tr) {
                        $ref = $tr->reference();
                        $blockers[] = [
                            'message' => "Undo or delete linked Customer Transmittal {$ref} first.",
                            'url' => route('customer-transmittals.show', $tr),
                            'link_label' => $ref,
                        ];
                    }
                }
                break;

            case 'undo_registration_document_undone':
                if (empty($payload['document_row']) || ! is_array($payload['document_row'])) {
                    $blockers[] = ['message' => 'Document snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (! empty($payload['item_id']) && ! PaymentRequestItem::query()->whereKey((int) $payload['item_id'])->exists()) {
                    $blockers[] = ['message' => 'Parent request item no longer exists. Restore the deleted request first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_registration_item_state':
                if (! empty($payload['item_id']) && ! PaymentRequestItem::query()->whereKey((int) $payload['item_id'])->exists()) {
                    $blockers[] = ['message' => 'Parent request item no longer exists. Restore the deleted request first.', 'url' => null, 'link_label' => null];
                    break;
                }
                $rfp = ! empty($payload['rfp_id']) ? PaymentRequest::query()->with(['items.record', 'shortPaymentRfps'])->find((int) $payload['rfp_id']) : null;
                $record = ! empty($payload['record_id']) ? LtoRecord::find((int) $payload['record_id']) : null;
                $recordBefore = is_array($payload['record_before'] ?? null) ? $payload['record_before'] : [];
                if ($rfp && (array_key_exists('has_physical_plate', $recordBefore) || ! empty($payload['rfp_before']))) {
                    if ($tb = $this->findPendingTransferBlocker($rfp)) {
                        $blockers[] = $tb;
                    }
                    if ($sb = $this->findActiveShortPaymentBlocker($rfp)) {
                        $blockers[] = $sb;
                    }
                }
                if ($record && array_key_exists('has_physical_plate', $recordBefore) && ! $recordBefore['has_physical_plate'] && $record->has_physical_plate) {
                    $plateTr = $this->findPlateTransmittal($record);
                    if ($plateTr) {
                        $ref = $plateTr->reference();
                        $blockers[] = [
                            'message' => "Undo or delete linked Physical Plate Transmittal {$ref} first.",
                            'url' => route('customer-transmittals.show', $plateTr),
                            'link_label' => $ref,
                        ];
                    }
                }
                if ($record && array_key_exists('has_original_cr', $recordBefore) && ! $recordBefore['has_original_cr'] && $record->original_cr_transmittal_id) {
                    $crTr = CustomerTransmittal::find($record->original_cr_transmittal_id);
                    $ref = $crTr ? $crTr->reference() : "Transmittal #{$record->original_cr_transmittal_id}";
                    $blockers[] = [
                        'message' => "Undo or delete linked Original CR Transmittal {$ref} first.",
                        'url' => $crTr ? route('customer-transmittals.show', $crTr) : null,
                        'link_label' => $crTr ? $ref : null,
                    ];
                }
                break;

            case 'undo_imported_document_uploaded':
                $record = ! empty($payload['record_id']) ? LtoRecord::find((int) $payload['record_id']) : null;
                if (! $record) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists.', 'url' => null, 'link_label' => null];
                } else {
                    if ($record->isAwaitingTransfer()) {
                        $blockers[] = ['message' => 'Resolve the pending area transfer first.', 'url' => null, 'link_label' => null];
                    }
                    $tr = $this->findAnyTransmittalForRecords(collect([$record]));
                    if ($tr) {
                        $ref = $tr->reference();
                        $blockers[] = [
                            'message' => "Undo or delete linked Customer Transmittal {$ref} first.",
                            'url' => route('customer-transmittals.show', $tr),
                            'link_label' => $ref,
                        ];
                    }
                }
                break;

            case 'undo_imported_document_undone':
                if (empty($payload['document_row']) || ! is_array($payload['document_row'])) {
                    $blockers[] = ['message' => 'Document snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (! empty($payload['record_id']) && ! LtoRecord::query()->whereKey((int) $payload['record_id'])->exists()) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists. Restore the deleted vehicle first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_transfer_created':
                $ids = array_values(array_map('intval', (array) ($payload['transfer_ids'] ?? [])));
                if ($ids !== []) {
                    $transfers = AreaTransferRequest::query()->whereKey($ids)->get();
                    foreach ($transfers as $tr) {
                        if (! $tr->isAwaitingApproval()) {
                            $ref = $tr->request_series_code ?: "Transfer #{$tr->id}";
                            $blockers[] = [
                                'message' => "Undo the decision on {$ref} (currently {$tr->status}) first.",
                                'url' => route('transfers.show', $tr),
                                'link_label' => $ref,
                            ];
                        }
                        if ($tr->lto_record_id && AreaTransferRequest::where('lto_record_id', $tr->lto_record_id)->where('id', '>', $tr->id)->exists()) {
                            $blockers[] = ['message' => 'Undo later transfer requests on this vehicle first.', 'url' => null, 'link_label' => null];
                        }
                    }
                }
                break;

            case 'undo_transfer_state':
                $transfer = ! empty($payload['transfer_id']) ? AreaTransferRequest::query()->with('vehicle')->find((int) $payload['transfer_id']) : null;
                if (! $transfer) {
                    $blockers[] = ['message' => 'Transfer request no longer exists. Restore the deleted transfer first.', 'url' => null, 'link_label' => null];
                } else {
                    if ($transfer->lto_record_id) {
                        $laterQuery = AreaTransferRequest::where('lto_record_id', $transfer->lto_record_id)->where('id', '>', $transfer->id);
                        if (! empty($payload['created_retry_id'])) {
                            $laterQuery->where('id', '<>', (int) $payload['created_retry_id']);
                        }
                        if ($laterQuery->exists()) {
                            $blockers[] = ['message' => 'Undo later transfer requests on this vehicle first.', 'url' => null, 'link_label' => null];
                        }
                    }
                    $beforeStatus = $payload['transfer_before']['status'] ?? null;
                    if ($transfer->isAccepted() && $beforeStatus !== AreaTransferRequest::STATUS_ACCEPTED && $transfer->vehicle) {
                        $activeRfp = $transfer->vehicle->paymentRequests()->whereNotIn('payment_requests.status', ['Cancelled', 'Rejected'])->first();
                        if ($activeRfp) {
                            $ref = $activeRfp->request_series_code ?: $activeRfp->rfp_number;
                            $blockers[] = [
                                'message' => "Undo or remove linked request {$ref} before undoing transfer acceptance.",
                                'url' => route('rfp.show', $activeRfp),
                                'link_label' => $ref,
                            ];
                        }
                    }
                }
                break;

            case 'undo_transfer_deleted':
                $row = is_array($payload['transfer'] ?? null) ? $payload['transfer'] : null;
                if (! $row || empty($row['id'])) {
                    $blockers[] = ['message' => 'Transfer snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (! empty($row['lto_record_id']) && ! LtoRecord::query()->whereKey((int) $row['lto_record_id'])->exists()) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists. Restore the deleted vehicle first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_transfer_document_undone':
                if (empty($payload['document_row']) || ! is_array($payload['document_row'])) {
                    $blockers[] = ['message' => 'Document snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (! empty($payload['transfer_id']) && ! AreaTransferRequest::query()->whereKey((int) $payload['transfer_id'])->exists()) {
                    $blockers[] = ['message' => 'Parent area transfer no longer exists. Restore the deleted transfer first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_transmittal_created':
                $transmittal = CustomerTransmittal::query()->find($payload['transmittal_id'] ?? 0);
                if ($transmittal) {
                    if (filled($transmittal->bank_receipt_path)) {
                        $blockers[] = [
                            'message' => "Undo Bank Transmittal Receipt on {$transmittal->reference()} first.",
                            'url' => route('customer-transmittals.show', $transmittal),
                            'link_label' => $transmittal->reference(),
                        ];
                    }
                    if (filled($transmittal->path)) {
                        $blockers[] = [
                            'message' => "Undo Signed Transmittal Scan on {$transmittal->reference()} first.",
                            'url' => route('customer-transmittals.show', $transmittal),
                            'link_label' => $transmittal->reference(),
                        ];
                    }
                    $linkedVehicles = $this->linkedVehiclesForTransmittal($transmittal->id);
                    if ($drb = $this->findDealerReceiptBlocker($linkedVehicles)) {
                        $blockers[] = $drb;
                    }
                }
                break;

            case 'undo_transmittal_state':
                $transmittal = ! empty($payload['transmittal_id']) ? CustomerTransmittal::query()->find((int) $payload['transmittal_id']) : null;
                if (! $transmittal) {
                    $blockers[] = ['message' => 'Transmittal no longer exists. Restore the deleted transmittal first.', 'url' => null, 'link_label' => null];
                } else {
                    $before = is_array($payload['transmittal_before'] ?? null) ? $payload['transmittal_before'] : [];
                    $removingSignedScan = filled($transmittal->path) && array_key_exists('path', $before) && ! filled($before['path']);
                    if ($removingSignedScan) {
                        if (filled($transmittal->bank_receipt_path) && (! array_key_exists('bank_receipt_path', $before) || filled($before['bank_receipt_path']))) {
                            $blockers[] = [
                                'message' => "Undo Bank Transmittal Receipt on {$transmittal->reference()} first.",
                                'url' => route('customer-transmittals.show', $transmittal),
                                'link_label' => $transmittal->reference(),
                            ];
                        }
                        $linkedVehicles = $this->linkedVehiclesForTransmittal($transmittal->id);
                        if ($drb = $this->findDealerReceiptBlocker($linkedVehicles)) {
                            $blockers[] = $drb;
                        }
                    }
                }
                break;

            case 'undo_transmittal_deleted':
                $row = is_array($payload['transmittal'] ?? null) ? $payload['transmittal'] : null;
                if (! $row || empty($row['id'])) {
                    $blockers[] = ['message' => 'Transmittal snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } else {
                    foreach ((array) ($payload['vehicles'] ?? []) as $recId => $before) {
                        if (! is_array($before)) {
                            continue;
                        }
                        $rec = LtoRecord::find((int) $recId);
                        if (! $rec) {
                            continue;
                        }
                        foreach (self::TRANSMITTAL_COLUMNS as $col) {
                            if (! empty($before[$col]) && ! empty($rec->{$col}) && (int) $rec->{$col} !== (int) $before[$col]) {
                                $blockers[] = ['message' => "Vehicle CS #{$rec->cs_no} is already linked to another transmittal. Remove that transmittal first.", 'url' => null, 'link_label' => null];
                                break 2;
                            }
                        }
                    }
                }
                break;

            case 'undo_dealer_receipt_state':
            case 'undo_dealer_receipt_document_uploaded':
                if (! empty($payload['record_id']) && ! LtoRecord::query()->whereKey((int) $payload['record_id'])->exists()) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists. Restore the deleted vehicle first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_dealer_receipt_document_undone':
                if (empty($payload['document_row']) || ! is_array($payload['document_row'])) {
                    $blockers[] = ['message' => 'Document snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } elseif (! empty($payload['record_id']) && ! LtoRecord::query()->whereKey((int) $payload['record_id'])->exists()) {
                    $blockers[] = ['message' => 'Vehicle record no longer exists. Restore the deleted vehicle first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_fee_row_updated':
                if (! ModelFeeReference::query()->whereKey($payload['fee_id'] ?? 0)->exists() || ! is_array($payload['before'] ?? null)) {
                    $blockers[] = ['message' => 'Fee reference row or snapshot is unavailable.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_user_created':
                if ($admin && (int) ($payload['user_id'] ?? 0) === (int) $admin->id) {
                    $blockers[] = ['message' => 'You cannot undo creation of your own active account.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_user_updated':
            case 'undo_profile_updated':
                if (! User::query()->whereKey((int) ($payload['user_id'] ?? 0))->exists()) {
                    $blockers[] = ['message' => 'User account no longer exists. Restore the deleted user first.', 'url' => null, 'link_label' => null];
                }
                break;

            case 'undo_user_deleted':
                $row = is_array($payload['row'] ?? null) ? $payload['row'] : null;
                if (! $row || empty($row['id'])) {
                    $blockers[] = ['message' => 'User snapshot is unavailable.', 'url' => null, 'link_label' => null];
                } else {
                    if (! empty($row['email']) && User::query()->where('email', $row['email'])->where('id', '<>', $row['id'])->exists()) {
                        $blockers[] = ['message' => "Another user already uses email {$row['email']}.", 'url' => null, 'link_label' => null];
                    }
                    if (! empty($row['username']) && User::query()->where('username', $row['username'])->where('id', '<>', $row['id'])->exists()) {
                        $blockers[] = ['message' => "Another user already uses username {$row['username']}.", 'url' => null, 'link_label' => null];
                    }
                }
                break;
        }

        return $blockers;
    }

    /**
     * Evaluate prerequisites for moving a PaymentRequest backward in workflow state.
     *
     * @return array<int, array{message: string, url: ?string, link_label: ?string}>
     */
    public function evaluateWorkflowUndoPrerequisites(PaymentRequest $rfp, string $targetStatus): array
    {
        $blockers = [];

        if ($tb = $this->findPendingTransferBlocker($rfp)) {
            $blockers[] = $tb;
        }

        $isPreRegisteredTarget = ! in_array($targetStatus, ['Closed', 'Completed', 'Registered', 'Finished'], true);

        if ($rfp->request_type === LtoRequestWorkflow::REGISTRATION && $isPreRegisteredTarget) {
            if ($sb = $this->findActiveShortPaymentBlocker($rfp)) {
                $blockers[] = $sb;
            }
            $wasRegistered = in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true);
            if ($wasRegistered) {
                $records = $this->recordsForRfp($rfp);
                $transmittal = $this->findAnyTransmittalForRecords($records);
                if ($transmittal) {
                    $ref = $transmittal->reference();
                    $blockers[] = [
                        'message' => "Undo or delete linked Customer Transmittal {$ref} before reopening this registered request.",
                        'url' => route('customer-transmittals.show', $transmittal),
                        'link_label' => $ref,
                    ];
                }
            }
        }

        if (in_array($rfp->status, ['Rejected', 'Cancelled'], true) && ! in_array($targetStatus, ['Rejected', 'Cancelled'], true)) {
            foreach ($this->recordsForRfp($rfp) as $record) {
                $conflict = $record->paymentRequests()
                    ->where('payment_requests.id', '<>', $rfp->id)
                    ->where('payment_requests.request_type', $rfp->request_type)
                    ->whereNotIn('payment_requests.status', ['Rejected', 'Cancelled'])
                    ->first();
                if ($conflict) {
                    $ref = $conflict->request_series_code ?: $conflict->rfp_number;
                    $blockers[] = [
                        'message' => "Another active request ({$ref}) already covers vehicle CS #{$record->cs_no}. Remove {$ref} first.",
                        'url' => route('rfp.show', $conflict),
                        'link_label' => $ref,
                    ];
                    break;
                }
            }
        }

        return $blockers;
    }

    /**
     * Evaluate prerequisites for permanently removing a PaymentRequest (or undoing rfp.created).
     *
     * @return array<int, array{message: string, url: ?string, link_label: ?string}>
     */
    public function evaluateRequestRemovalPrerequisites(PaymentRequest $rfp, bool $includeDocumentCheck = false): array
    {
        $blockers = [];

        $linkedSp = $rfp->shortPaymentRfps()->orderByDesc('id')->first();
        if ($linkedSp) {
            $ref = $linkedSp->request_series_code ?: $linkedSp->rfp_number;
            $blockers[] = [
                'message' => "Remove linked Short Payment request {$ref} first.",
                'url' => route('rfp.show', $linkedSp),
                'link_label' => $ref,
            ];
        }

        if ($rfp->request_type === LtoRequestWorkflow::REGISTRATION && SchemaCache::hasTable('short_payment_drafts')) {
            $openDraft = ShortPaymentDraft::query()
                ->where('source_rfp_id', $rfp->id)
                ->whereIn('status', [ShortPaymentDraft::STATUS_DRAFT, ShortPaymentDraft::STATUS_PREVIEWED])
                ->latest('id')
                ->first();
            if ($openDraft) {
                $blockers[] = [
                    'message' => "Delete pending Short Payment draft #{$openDraft->id} first.",
                    'url' => null,
                    'link_label' => null,
                ];
            }
        }

        if ($tb = $this->findPendingTransferBlocker($rfp)) {
            $blockers[] = $tb;
        }

        if ($rfp->request_type === LtoRequestWorkflow::REGISTRATION) {
            $records = $this->recordsForRfp($rfp);
            $transmittal = $this->findAnyTransmittalForRecords($records);
            if ($transmittal) {
                $ref = $transmittal->reference();
                $blockers[] = [
                    'message' => "Delete linked Customer Transmittal {$ref} first.",
                    'url' => route('customer-transmittals.show', $transmittal),
                    'link_label' => $ref,
                ];
            }

            if ($includeDocumentCheck) {
                $hasDocs = $rfp->items()->whereHas('registrationDocuments')->exists();
                if ($hasDocs) {
                    $blockers[] = [
                        'message' => 'Undo uploaded OR/CR registration documents on this request first.',
                        'url' => null,
                        'link_label' => null,
                    ];
                }
            }
        }

        return $blockers;
    }

    /** @return Collection<int, UserActivityLog> */
    private function requestUserActionLogs(int $rfpId): Collection
    {
        if (! SchemaCache::hasTable('user_activity_logs')) {
            return collect();
        }

        $hasPaymentRequestCol = SchemaCache::hasColumn('user_activity_logs', 'payment_request_id');
        $hasAdminUndoCol = SchemaCache::hasColumn('user_activity_logs', 'is_admin_undo');

        $query = UserActivityLog::query()->orderBy('id');
        if ($hasAdminUndoCol) {
            $query->where('is_admin_undo', false);
        }

        $query->where(function (Builder $q) use ($rfpId, $hasPaymentRequestCol) {
            if ($hasPaymentRequestCol) {
                $q->where('payment_request_id', $rfpId)
                    ->orWhere(fn (Builder $sub) => $sub
                        ->where('subject_type', PaymentRequest::class)
                        ->where('subject_id', $rfpId));
            } else {
                $q->where('subject_type', PaymentRequest::class)->where('subject_id', $rfpId);
            }
        });

        $logs = $query->get()->reject(fn (UserActivityLog $log) => UserActivityLogger::isAdminUndoAction((string) $log->action))->values();

        return $this->filterLogsToCurrentRfpLifetime($rfpId, $logs);
    }

    /**
     * Exclude stale logs left over from earlier DB resets that reused the same auto-increment RFP ID.
     *
     * @param  Collection<int, UserActivityLog>  $logs
     * @return Collection<int, UserActivityLog>
     */
    private function filterLogsToCurrentRfpLifetime(int $rfpId, Collection $logs): Collection
    {
        if ($logs->isEmpty()) {
            return $logs;
        }

        $latestCreateLog = $logs->last(fn (UserActivityLog $log) => $log->action === 'rfp.created');
        if ($latestCreateLog !== null) {
            return $logs->filter(fn (UserActivityLog $log) => (int) $log->id >= (int) $latestCreateLog->id)->values();
        }

        $rfpCreatedAt = PaymentRequest::query()->whereKey($rfpId)->value('created_at');
        if ($rfpCreatedAt) {
            $cutoff = \Illuminate\Support\Carbon::parse($rfpCreatedAt)->subSeconds(5);

            return $logs->filter(fn (UserActivityLog $log) => $log->created_at === null || $log->created_at->greaterThanOrEqualTo($cutoff))->values();
        }

        return $logs;
    }

    /**
     * Build a batch map of groupKey -> ['total' => int, 'positions' => [logId => step], 'latest_active_undoable' => ?array].
     *
     * @param  array<int, int>  $rfpIds
     * @param  array<string, array<int, int>>  $subjectPairs
     * @return array<string, array<string, mixed>>
     */
    private function buildGroupIndex(array $rfpIds, array $subjectPairs): array
    {
        if (($rfpIds === [] && $subjectPairs === []) || ! SchemaCache::hasTable('user_activity_logs')) {
            return [];
        }

        $hasPaymentRequestCol = SchemaCache::hasColumn('user_activity_logs', 'payment_request_id');
        $hasAdminUndoCol = SchemaCache::hasColumn('user_activity_logs', 'is_admin_undo');

        $query = UserActivityLog::query()
            ->select(['id', 'action', 'description', 'subject_type', 'subject_id', 'is_undoable', 'undo_handler', 'undone_at', 'undo_payload', ...($hasPaymentRequestCol ? ['payment_request_id'] : []), ...($hasAdminUndoCol ? ['is_admin_undo'] : [])])
            ->orderBy('id');

        if ($hasAdminUndoCol) {
            $query->where('is_admin_undo', false);
        }

        $query->where(function (Builder $q) use ($rfpIds, $subjectPairs, $hasPaymentRequestCol) {
            if ($rfpIds !== []) {
                if ($hasPaymentRequestCol) {
                    $q->orWhereIn('payment_request_id', $rfpIds);
                }
                $q->orWhere(fn (Builder $sub) => $sub
                    ->where('subject_type', PaymentRequest::class)
                    ->whereIn('subject_id', $rfpIds));
            }
            foreach ($subjectPairs as $type => $ids) {
                $uniqueIds = array_values(array_unique($ids));
                if ($uniqueIds !== []) {
                    $q->orWhere(fn (Builder $sub) => $sub
                        ->where('subject_type', $type)
                        ->whereIn('subject_id', $uniqueIds));
                }
            }
        });

        $rows = $query->get();
        $grouped = [];
        foreach ($rows as $row) {
            $key = $this->groupKeyForLog($row);
            if ($key === null) {
                continue;
            }
            $grouped[$key][] = $row;
        }

        $index = [];
        foreach ($grouped as $key => $entries) {
            if (str_starts_with($key, 'rfp:')) {
                $rfpId = (int) substr($key, 4);
                $entries = $this->filterLogsToCurrentRfpLifetime($rfpId, collect($entries))->all();
            }
            $total = count($entries);
            $positions = [];
            $latestActive = null;
            $entrySummaries = [];
            foreach ($entries as $idx => $entry) {
                $step = $idx + 1;
                $positions[$entry->id] = $step;
                $entrySummaries[] = [
                    'id' => (int) $entry->id,
                    'action' => (string) $entry->action,
                    'description' => (string) $entry->description,
                    'undone' => $entry->undone_at !== null,
                    'step_label' => "{$step}/{$total}",
                ];
                if ($entry->canBeUndone()) {
                    $latestActive = [
                        'id' => $entry->id,
                        'step' => $step,
                        'short_description' => $this->shorten($entry->description),
                    ];
                }
            }
            $index[$key] = [
                'total' => $total,
                'positions' => $positions,
                'latest_active_undoable' => $latestActive,
                'grouped' => str_starts_with($key, 'rfp:') && $total > 1,
                'group_count' => str_starts_with($key, 'rfp:') ? $total : 0,
                'entries' => $entrySummaries,
            ];
        }

        return $index;
    }

    /** @return ?array{step: int, total: int, step_label: string} */
    private function subjectStepSummary(string $subjectType, int $subjectId): ?array
    {
        if (! SchemaCache::hasTable('user_activity_logs')) {
            return null;
        }

        $groupIndex = $this->buildGroupIndex([], [$subjectType => [$subjectId]]);
        $key = "{$subjectType}:{$subjectId}";
        $meta = $groupIndex[$key] ?? null;
        if (! $meta || empty($meta['total'])) {
            return null;
        }

        $step = $meta['latest_active_undoable']['step'] ?? 0;
        $total = (int) $meta['total'];

        return [
            'step' => $step,
            'total' => $total,
            'step_label' => "{$step}/{$total}",
        ];
    }

    /** @return array{step: int, total: int} */
    private function workflowStepNumbers(PaymentRequest $rfp): array
    {
        $hasApproval = (bool) ($rfp->approved_by || $rfp->approved_date);

        $step = match ($rfp->status) {
            'Finished' => $rfp->closed_at ? 5 : 4,
            'Closed', 'Completed', 'Registered' => $hasApproval ? 4 : 3,
            'Released' => $hasApproval ? 4 : 3,
            'To be verified', 'Processing', 'Paid', 'Accomplished' => $hasApproval ? 3 : 2,
            'Approved', 'Rejected', 'Cancelled' => 2,
            default => 1,
        };

        return ['step' => $step, 'total' => $step];
    }

    private function describeActivityUndoTarget(UserActivityLog $log, PaymentRequest $rfp): string
    {
        return match ($log->undo_handler) {
            'undo_rfp_created' => 'remove created request and restore vehicle(s) to For Request',
            'undo_rfp_state' => isset($log->before_state['status']) ? "return to {$log->before_state['status']}" : 'previous request state',
            'undo_registration_document_uploaded' => 'remove uploaded OR/CR document(s)',
            'undo_registration_document_undone' => 'restore removed OR/CR document',
            'undo_registration_item_state' => 'previous registration item state',
            'delete_short_payment_draft' => 'remove pending Short Payment draft',
            'undo_dealer_receipt_state' => 'previous dealer receipt state',
            'undo_dealer_receipt_document_uploaded' => 'remove uploaded dealer receipt document',
            default => 'previous state',
        };
    }

    /** @return ?array{message: string, url: ?string, link_label: ?string} */
    private function findPendingTransferBlocker(PaymentRequest $rfp): ?array
    {
        $transfer = $rfp->activeTransferRequest()->first();
        if (! $transfer) {
            $recordIds = $this->recordsForRfp($rfp)->pluck('id')->all();
            if ($recordIds !== []) {
                $transfer = AreaTransferRequest::query()
                    ->whereIn('lto_record_id', $recordIds)
                    ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                    ->latest('id')
                    ->first();
            }
        }
        if ($transfer) {
            $ref = $transfer->request_series_code ?: "Transfer #{$transfer->id}";

            return [
                'message' => "Resolve or undo pending Area Transfer {$ref} first.",
                'url' => route('transfers.show', $transfer),
                'link_label' => $ref,
            ];
        }
        if ($rfp->transfer_status === AreaTransferRequest::STATUS_AWAITING_APPROVAL
            || $this->recordsForRfp($rfp)->contains(fn (LtoRecord $rec) => $rec->transfer_status === AreaTransferRequest::STATUS_AWAITING_APPROVAL)) {
            return [
                'message' => 'Resolve the pending Area Transfer first.',
                'url' => route('transfers.index'),
                'link_label' => 'Transfers',
            ];
        }

        return null;
    }

    /** @return ?array{message: string, url: ?string, link_label: ?string} */
    private function findActiveShortPaymentBlocker(PaymentRequest $rfp): ?array
    {
        $sp = $rfp->shortPaymentRfps()
            ->whereNotIn('status', ['Cancelled', 'Rejected'])
            ->orderByDesc('id')
            ->first();
        if (! $sp) {
            return null;
        }
        $ref = $sp->request_series_code ?: $sp->rfp_number;

        return [
            'message' => "Undo or remove linked Short Payment request {$ref} first.",
            'url' => route('rfp.show', $sp),
            'link_label' => $ref,
        ];
    }

    /** @return Collection<int, LtoRecord> */
    private function recordsForRfp(PaymentRequest $rfp): Collection
    {
        $ids = $rfp->items->pluck('lto_record_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return collect();
        }

        if ($rfp->relationLoaded('items')) {
            $loaded = $rfp->items
                ->filter(fn (PaymentRequestItem $item) => $item->lto_record_id !== null && $item->relationLoaded('record') && $item->record !== null)
                ->map(fn (PaymentRequestItem $item) => $item->record)
                ->unique('id')
                ->values();
            if ($loaded->count() === count($ids)) {
                return $loaded;
            }
        }

        return LtoRecord::query()->whereKey($ids)->get();
    }

    private function findAnyTransmittalForRecords(Collection $records): ?CustomerTransmittal
    {
        $transmittalIds = [];
        foreach ($records as $record) {
            foreach (self::TRANSMITTAL_COLUMNS as $col) {
                if (! empty($record->{$col})) {
                    $transmittalIds[] = (int) $record->{$col};
                }
            }
        }
        $transmittalIds = array_values(array_unique($transmittalIds));
        if ($transmittalIds === []) {
            return null;
        }

        return CustomerTransmittal::query()->whereKey($transmittalIds)->orderByDesc('id')->first();
    }

    private function findPlateTransmittal(LtoRecord $record): ?CustomerTransmittal
    {
        if (! empty($record->physical_plate_transmittal_id)) {
            return CustomerTransmittal::find($record->physical_plate_transmittal_id);
        }
        if (! empty($record->customer_transmittal_id) && $record->customer_transmittal_includes_plate) {
            return CustomerTransmittal::find($record->customer_transmittal_id);
        }

        return null;
    }

    /** @return Collection<int, LtoRecord> */
    private function linkedVehiclesForTransmittal(int $transmittalId): Collection
    {
        return LtoRecord::query()
            ->where(function (Builder $q) use ($transmittalId) {
                foreach (self::TRANSMITTAL_COLUMNS as $col) {
                    $q->orWhere($col, $transmittalId);
                }
            })
            ->get();
    }

    /** @return ?array{message: string, url: ?string, link_label: ?string} */
    private function findDealerReceiptBlocker(Collection $vehicles): ?array
    {
        foreach ($vehicles as $vehicle) {
            $hasReceiptConfirmed = $vehicle->dealer_receipt_saved_at !== null
                || $vehicle->dealer_receipt_completed_at !== null
                || $vehicle->dealer_received_or_at !== null
                || $vehicle->dealer_received_cr_at !== null
                || $vehicle->dealer_received_plate_at !== null;
            if ($hasReceiptConfirmed) {
                return [
                    'message' => "Undo Dealer Receipt confirmation on vehicle CS #{$vehicle->cs_no} first.",
                    'url' => route('lto.show', $vehicle),
                    'link_label' => "CS #{$vehicle->cs_no}",
                ];
            }
        }

        $vehicleIds = $vehicles->pluck('id')->all();
        if ($vehicleIds !== [] && SchemaCache::hasTable('dealer_receipt_documents')) {
            $doc = DealerReceiptDocument::query()->whereIn('lto_record_id', $vehicleIds)->first();
            if ($doc) {
                $veh = $vehicles->firstWhere('id', $doc->lto_record_id);
                $cs = $veh?->cs_no ?: "#{$doc->lto_record_id}";

                return [
                    'message' => "Undo uploaded Dealer Receipt document on vehicle CS #{$cs} first.",
                    'url' => $veh ? route('lto.show', $veh) : null,
                    'link_label' => $veh ? "CS #{$cs}" : null,
                ];
            }
        }

        return null;
    }

    private function shorten(string $text, int $max = 68): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($clean) > $max ? mb_substr($clean, 0, $max - 1).'…' : $clean;
    }
}
