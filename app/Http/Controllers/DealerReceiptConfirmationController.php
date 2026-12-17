<?php

namespace App\Http\Controllers;

use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Services\DealerReceiptWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestActivityLock;
use App\Support\NavigationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class DealerReceiptConfirmationController extends Controller
{
    public function acknowledgeCrReminder(Request $request, LtoRecord $record, DealerReceiptWorkflow $receipts): Response
    {
        $this->authorizeRecord($request, $record);
        $validated = $request->validate([
            'acknowledged' => ['required', 'accepted'],
            'photocopy' => ['required', 'boolean'],
        ]);

        $acknowledgment = app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'acknowledging the CR reminder', function () use ($request, $record, $receipts, $validated) {
            return DB::transaction(function () use ($request, $record, $receipts, $validated) {
                $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
                $this->authorizeRecord($request, $current);
                abort_unless($receipts->eligible($current, $request->user()), 422, $this->unavailableMessage($current));
                abort_if($current->hasDealerPlateOnlyReceipt(), 422, 'Only Physical Plate was transmitted to Dealer.');

                $photocopy = ! $current->dealerReceiptRequiresCr();
                abort_if((bool) $validated['photocopy'] !== $photocopy, 409, 'The outstanding balance has changed. Refresh this page to review the current CR reminder.');

                // Repeated clicks keep the first user and time for this reminder.
                if ($current->dealer_cr_acknowledged_at === null || $current->dealer_cr_acknowledged_photocopy !== $photocopy) {
                    $beforeAck = $current->only(['dealer_cr_acknowledged_at', 'dealer_cr_acknowledged_by', 'dealer_cr_acknowledged_name', 'dealer_cr_acknowledged_photocopy']);
                    $current->forceFill([
                        'dealer_cr_acknowledged_at' => now(),
                        'dealer_cr_acknowledged_by' => $request->user()->id,
                        'dealer_cr_acknowledged_name' => $request->user()->name,
                        'dealer_cr_acknowledged_photocopy' => $photocopy,
                    ])->save();
                    \App\Services\UserActivityLogger::record(
                        module: 'Dealer Receipt',
                        action: 'dealer_receipt.cr_reminder.acknowledged',
                        description: "Acknowledged CR reminder for vehicle CS #{$current->cs_no}.",
                        subject: $current,
                        subjectLabel: (string) $current->cs_no,
                        beforeState: $beforeAck,
                        afterState: ['photocopy' => $photocopy],
                        undoHandler: 'undo_dealer_receipt_state',
                        undoPayload: ['record_id' => $current->id, 'record_before' => $beforeAck],
                        actor: $request->user(),
                        request: $request,
                    );
                }

                return $current->dealerCrAcknowledgment();
            });
        });

        return response()->json(['success' => true, 'acknowledgment' => $acknowledgment]);
    }

    public function updateRecipient(Request $request, LtoRecord $record): Response
    {
        $this->authorizeRecord($request, $record);
        abort_unless(app(DealerReceiptWorkflow::class)->eligible($record, $request->user()), 422,
            $this->unavailableMessage($record));
        $stagesService = app(DealerReceivingStage::class);
        $rawSyncStages = $request->input('sync_stages');
        $targetStages = is_array($rawSyncStages) && $rawSyncStages !== []
            ? array_values(array_unique(array_map(fn ($st) => $stagesService->resolve($record, (string) $st), $rawSyncStages)))
            : [$stagesService->resolve($record, $request->input('transmittal_stage'))];
        $editableStages = [];
        foreach ($targetStages as $targetStage) {
            $stagesService->assertAvailable($record, $targetStage);
            if (! $stagesService->saved($record, $targetStage)) {
                $editableStages[] = $targetStage;
            }
        }
        abort_if($editableStages === [], 409, 'Undo the saved receiving confirmation before making changes.');

        $validated = $request->validateWithBag('dealerReceiptRecipient', [
            'dealer_received_by' => ['required', 'string', 'in:'.LtoRecord::RECEIVED_BY_CUSTOMER.','.LtoRecord::RECEIVED_BY_REPRESENTATIVE],
        ]);

        app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'updating receipt recipient', function () use ($request, $record, $validated, $rawSyncStages) {
            DB::transaction(function () use ($request, $record, $validated, $rawSyncStages) {
                $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
                $this->authorizeRecord($request, $current);
                abort_unless(app(DealerReceiptWorkflow::class)->eligible($current, $request->user()), 422,
                    $this->unavailableMessage($current));
                $stages = app(DealerReceivingStage::class);
                $lockedTargets = is_array($rawSyncStages) && $rawSyncStages !== []
                    ? array_values(array_unique(array_map(fn ($st) => $stages->resolve($current, (string) $st), $rawSyncStages)))
                    : [$stages->resolve($current, $request->input('transmittal_stage'))];
                $stagesToSave = [];
                foreach ($lockedTargets as $lockedStage) {
                    $stages->assertAvailable($current, $lockedStage);
                    if (! $stages->saved($current, $lockedStage)) {
                        $stagesToSave[] = $lockedStage;
                    }
                }
                abort_if($stagesToSave === [], 409, 'Undo the saved receiving confirmation before making changes.');
                $beforeRecip = [
                    'dealer_received_by' => $current->dealer_received_by,
                    'dealer_receiving_stages' => $current->getRawOriginal('dealer_receiving_stages'),
                ];
                $states = $current->dealer_receiving_stages ?? [];
                foreach ($stagesToSave as $saveStage) {
                    $states[$saveStage] = [...$stages->state($current, $saveStage), 'dealer_received_by' => $validated['dealer_received_by']];
                    if ($saveStage !== 'plate' || $current->hasDealerPlateOnlyReceipt()) {
                        $current->dealer_received_by = $validated['dealer_received_by'];
                    }
                }
                $current->dealer_receiving_stages = $states;
                $current->save();
                \App\Services\UserActivityLogger::record(
                    module: 'Dealer Receipt',
                    action: 'dealer_receipt.recipient.updated',
                    description: "Updated receipt recipient to {$validated['dealer_received_by']} for vehicle CS #{$current->cs_no}.",
                    subject: $current,
                    subjectLabel: (string) $current->cs_no,
                    beforeState: ['dealer_received_by' => $beforeRecip['dealer_received_by']],
                    afterState: ['dealer_received_by' => $validated['dealer_received_by'], 'stage' => implode(',', $stagesToSave)],
                    undoHandler: 'undo_dealer_receipt_state',
                    undoPayload: ['record_id' => $current->id, 'record_before' => $beforeRecip],
                    actor: $request->user(),
                    request: $request,
                );
            });
        });

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'dealer_received_by' => $validated['dealer_received_by'],
                'message' => 'Recipient updated to '.ucfirst($validated['dealer_received_by']).'.',
            ]);
        }

        return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
            ->with('success', 'Recipient updated to '.ucfirst($validated['dealer_received_by']).'.');
    }

    public function update(Request $request, LtoRecord $record, DealerReceiptWorkflow $receipts): Response
    {
        if ($request->boolean('save_all')) {
            return $this->updateAllStages($request, $record, $receipts);
        }

        $this->authorizeRecord($request, $record);
        $record->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
        $receiptSnapshotKeys = [
            'dealer_received_or_at', 'dealer_received_cr_at', 'dealer_received_plate_at',
            'dealer_receipt_completed_at', 'dealer_receipt_saved_at', 'dealer_receipt_updated_by',
            'dealer_received_by', 'dealer_receiving_stages', 'status',
        ];
        $beforeDealerReceipt = array_intersect_key($record->getAttributes(), array_flip($receiptSnapshotKeys));
        $stages = app(DealerReceivingStage::class);
        $stage = $stages->resolve($record, $request->input('transmittal_stage'));
        $isFollowUpPlate = $stage === 'plate' && ! $record->usesDocumentScopedTransmittal() && $record->hasPhysicalPlateTransmitted();
        abort_if($stages->saved($record, $stage), 409, 'Undo the saved receiving confirmation before making changes.');
        if ($request->has('transmittal_stage') || in_array($stage, ['plate', 'original_cr'], true)) {
            $stages->assertAvailable($record, $stage);
        }
        if (! $receipts->eligible($record, $request->user())) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'error' => $this->unavailableMessage($record),
                    'message' => $this->unavailableMessage($record),
                ], 422);
            }

            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
                ->with('dealer_receipt_modal_warning', $this->unavailableMessage($record));
        }

        $validated = $request->validateWithBag('dealerReceiptConfirmation', [
            'received_or' => ['required', 'boolean'],
            'received_cr' => ['required', 'boolean'],
            'received_cr_photocopy' => ['sometimes', 'boolean'],
            'received_plate' => ['required', 'boolean'],
            'receipt_remarks' => DealerReceivingStage::remarksRules(),
            'dealer_received_by' => ['nullable', 'string', 'in:'.LtoRecord::RECEIVED_BY_CUSTOMER.','.LtoRecord::RECEIVED_BY_REPRESENTATIVE],
        ]);

        $plateAllowedForStage = $record->usesDocumentScopedTransmittal()
            ? (bool) ($stages->stageItems($record, $stage)['received_plate'] ?? false)
            : ($stage !== 'or_cr' && $stage !== 'original_cr' && $record->canDealerReceivePhysicalPlate());
        if ($validated['received_plate'] && ! $plateAllowedForStage) {
            $plateMessage = $this->plateUnavailableMessage($record);
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'error' => $plateMessage,
                    'message' => $plateMessage,
                    'errors' => ['received_plate' => [$plateMessage]],
                ], 422);
            }

            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-confirmation')
                ->withErrors(['received_plate' => $plateMessage], 'dealerReceiptConfirmation');
        }

        if ($isFollowUpPlate && ! $validated['received_plate']) {
            $plateMessage = 'Select Physical Plate to save the follow-up physical plate receiving confirmation.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'error' => $plateMessage,
                    'message' => $plateMessage,
                    'errors' => ['received_plate' => [$plateMessage]],
                ], 422);
            }

            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-confirmation')
                ->withErrors(['received_plate' => $plateMessage], 'dealerReceiptConfirmation');
        }

        $result = app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'confirming dealer receipt', function () use ($request, $record, $receipts, $validated) {
            return DB::transaction(function () use ($request, $record, $receipts, $validated) {
                $current = LtoRecord::query()->with(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal'])->lockForUpdate()->findOrFail($record->id);
                $this->authorizeRecord($request, $current);
                $stages = app(DealerReceivingStage::class);
                $stage = $stages->resolve($current, $request->input('transmittal_stage'));
                $followUp = $stage === 'plate' && ! $current->usesDocumentScopedTransmittal() && $current->hasPhysicalPlateTransmitted();
                abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before making changes.');
                if ($request->has('transmittal_stage') || in_array($stage, ['plate', 'original_cr'], true)) {
                    $stages->assertAvailable($current, $stage);
                }
                if (! $receipts->eligible($current, $request->user())) {
                    return ['status' => 'ineligible', 'complete' => false, 'plate_blocked' => false];
                }
                $lockedPlateAllowed = $current->usesDocumentScopedTransmittal()
                    ? (bool) ($stages->stageItems($current, $stage)['received_plate'] ?? false)
                    : ($stage !== 'or_cr' && $stage !== 'original_cr' && $current->canDealerReceivePhysicalPlate());
                if ($validated['received_plate'] && ! $lockedPlateAllowed) {
                    return ['status' => 'plate_blocked', 'complete' => false, 'plate_blocked' => true, 'message' => $this->plateUnavailableMessage($current)];
                }
                $stages->assertItemsTransmitted($current, $stage, $validated);

                $plateOnly = $current->hasDealerPlateOnlyReceipt();
                $isFirstDealerStage = $current->usesDocumentScopedTransmittal()
                    ? ($current->dealer_receipt_saved_at === null || $stage === 'combined')
                    : (! $followUp || $plateOnly);
                if ($isFirstDealerStage && ! empty($validated['dealer_received_by'])) {
                    $current->dealer_received_by = $validated['dealer_received_by'];
                }

                $now = now();
                if ($current->usesDocumentScopedTransmittal()) {
                    $stageItems = $stages->stageItems($current, $stage);
                    foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at', 'received_plate' => 'dealer_received_plate_at'] as $field => $column) {
                        if ($stageItems[$field] ?? false) {
                            $current->{$column} = $validated[$field] ? ($current->{$column} ?? $now) : null;
                        } elseif ($validated[$field]) {
                            $current->{$column} ??= $now;
                        }
                    }
                } elseif ($followUp) {
                    // Preserve already-saved OR and CR timestamps while recording the newly transmitted Physical Plate.
                    $current->dealer_received_plate_at = $validated['received_plate'] ? ($current->dealer_received_plate_at ?? $now) : null;
                    foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at'] as $field => $column) {
                        if ($validated[$field]) {
                            $current->{$column} ??= $now;
                        }
                    }
                } elseif ($stage === 'or_cr') {
                    // Preserve already-saved Physical Plate timestamp while saving OR/CR receipt independently.
                    foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at'] as $field => $column) {
                        $current->{$column} = $validated[$field] ? ($current->{$column} ?? $now) : null;
                    }
                } else {
                    foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at', 'received_plate' => 'dealer_received_plate_at'] as $field => $column) {
                        $current->{$column} = $validated[$field] ? ($current->{$column} ?? $now) : null;
                    }
                }

                $allReceived = $current->dealerReceiptItemsComplete();

                $representativeMissingAuth = $current->isReceivedByRepresentative()
                    && ! $current->dealerReceiptDocuments()->where('document_type', $plateOnly
                        ? DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER
                        : DealerReceiptDocument::AUTHORIZATION_LETTER)->exists();
                if ($current->usesDocumentScopedTransmittal() && $current->isReceivedByRepresentative()) {
                    $authTypes = $current->documentScopedForms()
                        ->reject(fn ($f) => $f->isCncDestination())
                        ->map(fn ($f) => $stages->stageForForm($current, $f))
                        ->filter()
                        ->map(fn (string $st) => $stages->documentType(DealerReceiptDocument::AUTHORIZATION_LETTER, $st))
                        ->all();
                    $representativeMissingAuth = $authTypes !== [] && ! $current->dealerReceiptDocuments()->whereIn('document_type', $authTypes)->exists();
                }

                $complete = $allReceived && ! $representativeMissingAuth;
                $current->dealer_receipt_completed_at = $complete ? ($current->dealer_receipt_completed_at ?? $now) : null;
                $stageState = $stages->state($current, $stage);
                foreach (['received_or', 'received_cr', 'received_cr_photocopy', 'received_plate'] as $field) {
                    $stageState[$field] = ($current->usesDocumentScopedTransmittal()
                        ? (bool) ($validated[$field] ?? false)
                        : (($followUp && ($stageState[$field] ?? false)) || (bool) ($validated[$field] ?? false)));
                }
                if (array_key_exists('receipt_remarks', $validated)) {
                    $stageState['remarks'] = $validated['receipt_remarks'];
                }
                $stageState['dealer_received_by'] = $validated['dealer_received_by'] ?? $stageState['dealer_received_by'] ?? 'customer';
                $stageState['saved_at'] = $now->toISOString();
                $stageState['saved_by'] = $request->user()->id;
                $states = $current->dealer_receiving_stages ?? [];
                $states[$stage] = $stageState;
                $current->dealer_receiving_stages = $states;
                if ($current->usesDocumentScopedTransmittal()) {
                    $current->dealer_receipt_saved_at ??= $now;
                } elseif (! $followUp || $plateOnly) {
                    $current->dealer_receipt_saved_at = $now;
                }
                $current->dealer_receipt_updated_by = $request->user()->id;
                $current->save();

                return ['status' => 'saved', 'complete' => $complete, 'plate_blocked' => false];
            });
        });

        if (($result['status'] ?? null) === 'saved') {
            \App\Services\UserActivityLogger::record(
                module: 'Dealer Receipt',
                action: 'dealer_receipt.confirmed',
                description: "Saved dealer receipt confirmation ({$stage}) for vehicle CS #{$record->cs_no}.",
                subject: $record,
                subjectLabel: (string) $record->cs_no,
                beforeState: ['dealer_receipt_saved_at' => $beforeDealerReceipt['dealer_receipt_saved_at'] ?? null],
                afterState: ['stage' => $stage, 'complete' => (bool) ($result['complete'] ?? false)],
                undoHandler: 'undo_dealer_receipt_state',
                undoPayload: ['record_id' => $record->id, 'record_before' => $beforeDealerReceipt],
                actor: $request->user(),
                request: $request,
            );
        }

        if ($result['status'] === 'ineligible') {
            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
                ->with('dealer_receipt_modal_warning', $this->unavailableMessage($record->fresh()));
        }

        if ($result['status'] === 'plate_blocked') {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'error' => $result['message'],
                    'message' => $result['message'],
                    'errors' => ['received_plate' => [$result['message']]],
                ], 422);
            }

            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-confirmation')
                ->withErrors(['received_plate' => $result['message']], 'dealerReceiptConfirmation');
        }

        $fresh = $record->fresh(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
        $complete = $result['complete'];
        $returnParameters = ['record' => $record, ...$this->returnQueryParams($request)];
        if (in_array($request->input('transmittal_stage'), ['or_cr', 'plate', 'original_cr'], true)) {
            $returnParameters['transmittal_stage'] = $request->input('transmittal_stage');
        }

        return redirect(route('lto.show', $returnParameters).'#dealer-receipt-confirmation')
            ->with('dealer_receipt_saved', true)
            ->with('success', $complete
                ? ($fresh->usesDocumentScopedTransmittal()
                    ? 'All items transmitted to Dealer have been received.'
                    : ($fresh->dealer_received_cr_at !== null
                    ? 'OR, CR and physical plate received. This vehicle is COMPLETED.'
                    : 'OR and physical plate received. This vehicle is COMPLETED while its outstanding balance remains above zero; CR receipt is required once the balance is settled.'))
                : (! $fresh->canDealerReceivePhysicalPlate()
                    ? ($fresh->dealerReceiptPartiallyComplete()
                        ? 'Pending Transmittal. OR/CR receiving is saved. Complete the Physical Plate transmittal and receiving to mark this vehicle COMPLETED.'
                        : 'Selected received items saved. Physical Plate can be marked received once confirmed and its TRANSMITTAL - Physical Plate is completed.')
                    : 'Selected received items saved. Unchecked items remain pending.'));
    }

    protected function updateAllStages(Request $request, LtoRecord $record, DealerReceiptWorkflow $receipts): Response
    {
        $this->authorizeRecord($request, $record);
        $record->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
        $receiptSnapshotKeys = [
            'dealer_received_or_at', 'dealer_received_cr_at', 'dealer_received_plate_at',
            'dealer_receipt_completed_at', 'dealer_receipt_saved_at', 'dealer_receipt_updated_by',
            'dealer_received_by', 'dealer_receiving_stages', 'status',
        ];
        $beforeDealerReceipt = array_intersect_key($record->getAttributes(), array_flip($receiptSnapshotKeys));

        if (! $receipts->eligible($record, $request->user())) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'error' => $this->unavailableMessage($record),
                    'message' => $this->unavailableMessage($record),
                ], 422);
            }

            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
                ->with('dealer_receipt_modal_warning', $this->unavailableMessage($record));
        }

        $validated = $request->validateWithBag('dealerReceiptConfirmation', [
            'stages' => ['required', 'array', 'min:1'],
            'stages.*.transmittal_stage' => ['required', 'string', 'in:or_cr,plate,original_cr,combined'],
            'stages.*.received_or' => ['required', 'boolean'],
            'stages.*.received_cr' => ['required', 'boolean'],
            'stages.*.received_cr_photocopy' => ['sometimes', 'boolean'],
            'stages.*.received_plate' => ['required', 'boolean'],
            'stages.*.receipt_remarks' => DealerReceivingStage::remarksRules(),
            'stages.*.dealer_received_by' => ['nullable', 'string', 'in:'.LtoRecord::RECEIVED_BY_CUSTOMER.','.LtoRecord::RECEIVED_BY_REPRESENTATIVE],
        ]);

        $stagePayloads = array_values($validated['stages']);
        $stagesService = app(DealerReceivingStage::class);
        foreach ($stagePayloads as $stageInput) {
            $stage = $stagesService->resolve($record, $stageInput['transmittal_stage']);
            abort_if($stagesService->saved($record, $stage), 409, 'Undo the saved receiving confirmation before making changes.');
            $stagesService->assertAvailable($record, $stage);

            $plateAllowedForStage = $record->usesDocumentScopedTransmittal()
                ? (bool) ($stagesService->stageItems($record, $stage)['received_plate'] ?? false)
                : ($stage !== 'or_cr' && $stage !== 'original_cr' && $record->canDealerReceivePhysicalPlate());
            if ($stageInput['received_plate'] && ! $plateAllowedForStage) {
                $plateMessage = $this->plateUnavailableMessage($record);
                if ($request->wantsJson() || $request->ajax()) {
                    return response()->json([
                        'error' => $plateMessage,
                        'message' => $plateMessage,
                        'errors' => ['received_plate' => [$plateMessage]],
                    ], 422);
                }

                return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-confirmation')
                    ->withErrors(['received_plate' => $plateMessage], 'dealerReceiptConfirmation');
            }
        }

        $result = app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'confirming dealer receipt', function () use ($request, $record, $receipts, $stagePayloads) {
            return DB::transaction(function () use ($request, $record, $receipts, $stagePayloads) {
                $current = LtoRecord::query()->with(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal'])->lockForUpdate()->findOrFail($record->id);
                $this->authorizeRecord($request, $current);
                $stages = app(DealerReceivingStage::class);
                if (! $receipts->eligible($current, $request->user())) {
                    return ['status' => 'ineligible', 'complete' => false, 'plate_blocked' => false, 'stages' => []];
                }

                $now = now();
                $savedStageNames = [];
                $seenStages = [];
                $plateOnly = $current->hasDealerPlateOnlyReceipt();
                $states = $current->dealer_receiving_stages ?? [];

                foreach ($stagePayloads as $stageInput) {
                    $stage = $stages->resolve($current, $stageInput['transmittal_stage']);
                    if (in_array($stage, $seenStages, true)) {
                        continue;
                    }
                    $seenStages[] = $stage;
                    $followUp = $stage === 'plate' && ! $current->usesDocumentScopedTransmittal() && $current->hasPhysicalPlateTransmitted();
                    abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before making changes.');
                    $stages->assertAvailable($current, $stage);

                    $lockedPlateAllowed = $current->usesDocumentScopedTransmittal()
                        ? (bool) ($stages->stageItems($current, $stage)['received_plate'] ?? false)
                        : ($stage !== 'or_cr' && $stage !== 'original_cr' && $current->canDealerReceivePhysicalPlate());
                    if ($stageInput['received_plate'] && ! $lockedPlateAllowed) {
                        return ['status' => 'plate_blocked', 'complete' => false, 'plate_blocked' => true, 'message' => $this->plateUnavailableMessage($current), 'stages' => []];
                    }
                    $stages->assertItemsTransmitted($current, $stage, $stageInput);

                    $isFirstDealerStage = $current->usesDocumentScopedTransmittal()
                        ? ($current->dealer_receipt_saved_at === null || $stage === 'combined')
                        : (! $followUp || $plateOnly);
                    if ($isFirstDealerStage && ! empty($stageInput['dealer_received_by'])) {
                        $current->dealer_received_by = $stageInput['dealer_received_by'];
                    }

                    if ($current->usesDocumentScopedTransmittal()) {
                        $stageItems = $stages->stageItems($current, $stage);
                        foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at', 'received_plate' => 'dealer_received_plate_at'] as $field => $column) {
                            if ($stageItems[$field] ?? false) {
                                $current->{$column} = $stageInput[$field] ? ($current->{$column} ?? $now) : null;
                            } elseif ($stageInput[$field]) {
                                $current->{$column} ??= $now;
                            }
                        }
                    } elseif ($followUp) {
                        $current->dealer_received_plate_at = $stageInput['received_plate'] ? ($current->dealer_received_plate_at ?? $now) : null;
                        foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at'] as $field => $column) {
                            if ($stageInput[$field]) {
                                $current->{$column} ??= $now;
                            }
                        }
                    } elseif ($stage === 'or_cr') {
                        foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at'] as $field => $column) {
                            $current->{$column} = $stageInput[$field] ? ($current->{$column} ?? $now) : null;
                        }
                    } else {
                        foreach (['received_or' => 'dealer_received_or_at', 'received_cr' => 'dealer_received_cr_at', 'received_plate' => 'dealer_received_plate_at'] as $field => $column) {
                            $current->{$column} = $stageInput[$field] ? ($current->{$column} ?? $now) : null;
                        }
                    }

                    $stageState = $stages->state($current, $stage);
                    foreach (['received_or', 'received_cr', 'received_cr_photocopy', 'received_plate'] as $field) {
                        $stageState[$field] = ($current->usesDocumentScopedTransmittal()
                            ? (bool) ($stageInput[$field] ?? false)
                            : (($followUp && ($stageState[$field] ?? false)) || (bool) ($stageInput[$field] ?? false)));
                    }
                    if (array_key_exists('receipt_remarks', $stageInput)) {
                        $stageState['remarks'] = $stageInput['receipt_remarks'];
                    }
                    $stageState['dealer_received_by'] = $stageInput['dealer_received_by'] ?? $stageState['dealer_received_by'] ?? 'customer';
                    $stageState['saved_at'] = $now->toISOString();
                    $stageState['saved_by'] = $request->user()->id;
                    $states[$stage] = $stageState;
                    $current->dealer_receiving_stages = $states;

                    if ($current->usesDocumentScopedTransmittal()) {
                        $current->dealer_receipt_saved_at ??= $now;
                    } elseif (! $followUp || $plateOnly) {
                        $current->dealer_receipt_saved_at = $now;
                    }
                    $savedStageNames[] = $stage;
                }

                $allReceived = $current->dealerReceiptItemsComplete();
                $representativeMissingAuth = $current->isReceivedByRepresentative()
                    && ! $current->dealerReceiptDocuments()->where('document_type', $plateOnly
                        ? DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER
                        : DealerReceiptDocument::AUTHORIZATION_LETTER)->exists();
                if ($current->usesDocumentScopedTransmittal() && $current->isReceivedByRepresentative()) {
                    $authTypes = $current->documentScopedForms()
                        ->reject(fn ($f) => $f->isCncDestination())
                        ->map(fn ($f) => $stages->stageForForm($current, $f))
                        ->filter()
                        ->map(fn (string $st) => $stages->documentType(DealerReceiptDocument::AUTHORIZATION_LETTER, $st))
                        ->all();
                    $representativeMissingAuth = $authTypes !== [] && ! $current->dealerReceiptDocuments()->whereIn('document_type', $authTypes)->exists();
                }

                $complete = $allReceived && ! $representativeMissingAuth;
                $current->dealer_receipt_completed_at = $complete ? ($current->dealer_receipt_completed_at ?? $now) : null;
                $current->dealer_receipt_updated_by = $request->user()->id;
                $current->save();

                return ['status' => 'saved', 'complete' => $complete, 'plate_blocked' => false, 'stages' => $savedStageNames];
            });
        });

        if (($result['status'] ?? null) === 'saved') {
            $stagesLabel = implode(', ', $result['stages'] ?? []);
            \App\Services\UserActivityLogger::record(
                module: 'Dealer Receipt',
                action: 'dealer_receipt.confirmed',
                description: "Saved dealer receipt confirmation ({$stagesLabel}) for vehicle CS #{$record->cs_no}.",
                subject: $record,
                subjectLabel: (string) $record->cs_no,
                beforeState: ['dealer_receipt_saved_at' => $beforeDealerReceipt['dealer_receipt_saved_at'] ?? null],
                afterState: ['stage' => $stagesLabel, 'complete' => (bool) ($result['complete'] ?? false)],
                undoHandler: 'undo_dealer_receipt_state',
                undoPayload: ['record_id' => $record->id, 'record_before' => $beforeDealerReceipt],
                actor: $request->user(),
                request: $request,
            );
        }

        if ($result['status'] === 'ineligible') {
            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-documents')
                ->with('dealer_receipt_modal_warning', $this->unavailableMessage($record->fresh()));
        }

        if ($result['status'] === 'plate_blocked') {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'error' => $result['message'],
                    'message' => $result['message'],
                    'errors' => ['received_plate' => [$result['message']]],
                ], 422);
            }

            return redirect(route('lto.show', ['record' => $record, ...$this->returnQueryParams($request)]).'#dealer-receipt-confirmation')
                ->withErrors(['received_plate' => $result['message']], 'dealerReceiptConfirmation');
        }

        $fresh = $record->fresh(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
        $complete = $result['complete'];
        $returnParameters = ['record' => $record, ...$this->returnQueryParams($request)];

        return redirect(route('lto.show', $returnParameters).'#dealer-receipt-confirmation')
            ->with('dealer_receipt_saved', true)
            ->with('success', $complete
                ? ($fresh->usesDocumentScopedTransmittal()
                    ? 'All items transmitted to Dealer have been received.'
                    : ($fresh->dealer_received_cr_at !== null
                    ? 'OR, CR and physical plate received. This vehicle is COMPLETED.'
                    : 'OR and physical plate received. This vehicle is COMPLETED while its outstanding balance remains above zero; CR receipt is required once the balance is settled.'))
                : 'All transmitted items saved.');
    }

    public function undo(Request $request, LtoRecord $record): RedirectResponse
    {
        $this->authorizeRecord($request, $record);

        $request->validate(['password' => ['required', 'string', 'current_password']]);

        DB::transaction(function () use ($request, $record) {
            $current = LtoRecord::query()->with(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal'])->lockForUpdate()->findOrFail($record->id);
            $this->authorizeRecord($request, $current);
            $stages = app(DealerReceivingStage::class);
            $stage = $stages->resolve($current, $request->input('transmittal_stage'));
            abort_unless($stages->saved($current, $stage), 409, 'There is no saved receiving confirmation to undo.');
            $beforeUndo = [
                'dealer_receiving_stages' => $current->getRawOriginal('dealer_receiving_stages'),
                'dealer_received_or_at' => $current->dealer_received_or_at?->toDateTimeString(),
                'dealer_received_cr_at' => $current->dealer_received_cr_at?->toDateTimeString(),
                'dealer_received_plate_at' => $current->dealer_received_plate_at?->toDateTimeString(),
                'dealer_receipt_completed_at' => $current->dealer_receipt_completed_at?->toDateTimeString(),
                'dealer_receipt_saved_at' => $current->dealer_receipt_saved_at?->toDateTimeString(),
                'dealer_receipt_updated_by' => $current->dealer_receipt_updated_by,
            ];
            $logUndo = function () use ($current, $stage, $beforeUndo, $request) {
                \App\Services\UserActivityLogger::record(
                    module: 'Dealer Receipt',
                    action: 'dealer_receipt.undone',
                    description: "Undid dealer receipt confirmation ({$stage}) for vehicle CS #{$current->cs_no}.",
                    subject: $current,
                    subjectLabel: (string) $current->cs_no,
                    beforeState: ['stage' => $stage],
                    afterState: ['undone' => true],
                    undoHandler: 'undo_dealer_receipt_state',
                    undoPayload: ['record_id' => $current->id, 'record_before' => $beforeUndo],
                    actor: $request->user(),
                    request: $request,
                );
            };
            $states = $current->dealer_receiving_stages ?? [];
            if ($current->usesDocumentScopedTransmittal()) {
                $states[$stage] = [
                    ...$stages->state($current, $stage),
                    'received_or' => false,
                    'received_cr' => false,
                    'received_cr_photocopy' => false,
                    'received_plate' => false,
                    'saved_at' => null,
                    'saved_by' => null,
                ];
                $current->dealer_receiving_stages = $states;
                $remainingSaved = collect($states)->filter(fn ($st) => filled($st['saved_at'] ?? null));
                $current->forceFill([
                    'dealer_received_or_at' => $remainingSaved->contains(fn ($st) => ! empty($st['received_or'])) ? $current->dealer_received_or_at : null,
                    'dealer_received_cr_at' => $remainingSaved->contains(fn ($st) => ! empty($st['received_cr'])) ? $current->dealer_received_cr_at : null,
                    'dealer_received_plate_at' => $remainingSaved->contains(fn ($st) => ! empty($st['received_plate'])) ? $current->dealer_received_plate_at : null,
                    'dealer_receipt_completed_at' => null,
                    'dealer_receipt_saved_at' => $remainingSaved->isNotEmpty() ? $current->dealer_receipt_saved_at : null,
                    'dealer_receipt_updated_by' => $request->user()->id,
                ])->save();
                $logUndo();

                return;
            }
            if ($stage === 'plate') {
                $primary = $stages->state($current, 'or_cr');
                $orCrStillSaved = filled($primary['saved_at'] ?? null);
                $states['plate'] = [
                    ...$stages->state($current, 'plate'),
                    'received_plate' => false,
                    'received_or' => (bool) ($primary['received_or'] ?? false),
                    'received_cr' => (bool) ($primary['received_cr'] ?? false),
                    'received_cr_photocopy' => (bool) ($primary['received_cr_photocopy'] ?? false),
                    'saved_at' => null,
                    'saved_by' => null,
                ];
                $current->dealer_receiving_stages = $states;
                $current->forceFill([
                    'dealer_received_plate_at' => null,
                    'dealer_received_or_at' => ($orCrStillSaved && ! empty($primary['received_or'])) ? $current->dealer_received_or_at : null,
                    'dealer_received_cr_at' => ($orCrStillSaved && ! empty($primary['received_cr'])) ? $current->dealer_received_cr_at : null,
                    'dealer_receipt_completed_at' => null,
                    'dealer_receipt_saved_at' => ($orCrStillSaved && ! $current->hasDealerPlateOnlyReceipt()) ? $current->dealer_receipt_saved_at : null,
                    'dealer_receipt_updated_by' => $request->user()->id,
                ])->save();
                $logUndo();

                return;
            }
            if ($stage === 'or_cr') {
                $plateState = $stages->state($current, 'plate');
                $plateStillSaved = filled($plateState['saved_at'] ?? null);
                $states['or_cr'] = [
                    ...$stages->state($current, 'or_cr'),
                    'received_or' => false,
                    'received_cr' => false,
                    'received_cr_photocopy' => false,
                    'received_plate' => false,
                    'saved_at' => null,
                    'saved_by' => null,
                ];
                if ($plateStillSaved) {
                    $states['plate'] = [
                        ...$plateState,
                        'received_or' => false,
                        'received_cr' => false,
                        'received_cr_photocopy' => false,
                    ];
                } else {
                    unset($states['plate']);
                }
                $current->dealer_receiving_stages = $states;
                $current->forceFill([
                    'dealer_received_or_at' => null,
                    'dealer_received_cr_at' => null,
                    'dealer_received_plate_at' => $plateStillSaved ? $current->dealer_received_plate_at : null,
                    'dealer_receipt_completed_at' => null,
                    'dealer_receipt_saved_at' => $plateStillSaved ? $current->dealer_receipt_saved_at : null,
                    'dealer_receipt_updated_by' => $request->user()->id,
                ])->save();
                $logUndo();

                return;
            }
            unset($states[$stage]);
            $current->dealer_receiving_stages = $states;

            $current->forceFill([
                'dealer_received_or_at' => null,
                'dealer_received_cr_at' => null,
                'dealer_received_plate_at' => null,
                'dealer_receipt_completed_at' => null,
                'dealer_receipt_saved_at' => null,
                'dealer_receipt_updated_by' => $request->user()->id,
            ])->save();
            $logUndo();
        });

        return redirect(route('lto.show', ['record' => $record, 'transmittal_stage' => $request->input('transmittal_stage'), ...$this->returnQueryParams($request)]).'#dealer-receipt-confirmation')
            ->with('success', 'Saved receiving confirmation undone. You can now update and save the received items.');
    }

    private function returnQueryParams(Request $request): array
    {
        return [
            ...NavigationContext::queryParams($request, $request->user()),
            ...($request->boolean('modal') ? ['section' => 'vehicle', 'modal' => 1] : []),
        ];
    }

    private function unavailableMessage(LtoRecord $record): string
    {
        return $record->customerTransmittal?->isTransmitted()
            ? 'Complete the LTO registration before confirming receipt.'
            : 'Customer receiving is available after LTO uploads the signed transmittal and completes this vehicle\'s transmittal.';
    }

    private function plateUnavailableMessage(LtoRecord $record): string
    {
        return $record->has_physical_plate
            ? 'Physical Plate cannot be marked as received until TRANSMITTAL - Physical Plate is completed.'
            : 'Physical Plate cannot be marked as received while this vehicle is only Partially Registered.';
    }

    private function authorizeRecord(Request $request, LtoRecord $record): void
    {
        $user = $request->user();
        abort_unless($user && strtolower(trim((string) $user->status)) === 'active' && $user->isDealers(), 403);
        $workflow = app(LtoRequestWorkflow::class);
        abort_unless($workflow->visibleRecords($user)->whereKey($record->id)->exists(), 404);
        abort_if($workflow->hasInaccessiblePaymentRequests($record, $user), 404);
    }
}
