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
                    $current->forceFill([
                        'dealer_cr_acknowledged_at' => now(),
                        'dealer_cr_acknowledged_by' => $request->user()->id,
                        'dealer_cr_acknowledged_name' => $request->user()->name,
                        'dealer_cr_acknowledged_photocopy' => $photocopy,
                    ])->save();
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
        $stage = app(DealerReceivingStage::class)->resolve($record, $request->input('transmittal_stage'));
        app(DealerReceivingStage::class)->assertAvailable($record, $stage);
        abort_if(app(DealerReceivingStage::class)->saved($record, $stage), 409, 'Undo the saved receiving confirmation before making changes.');

        $validated = $request->validateWithBag('dealerReceiptRecipient', [
            'dealer_received_by' => ['required', 'string', 'in:'.LtoRecord::RECEIVED_BY_CUSTOMER.','.LtoRecord::RECEIVED_BY_REPRESENTATIVE],
        ]);

        app(RequestActivityLock::class)->runWithRecordLock($record, $request->user(), 'updating receipt recipient', function () use ($request, $record, $validated) {
            DB::transaction(function () use ($request, $record, $validated) {
                $current = LtoRecord::query()->lockForUpdate()->findOrFail($record->id);
                $this->authorizeRecord($request, $current);
                abort_unless(app(DealerReceiptWorkflow::class)->eligible($current, $request->user()), 422,
                    $this->unavailableMessage($current));
                $stages = app(DealerReceivingStage::class);
                $stage = $stages->resolve($current, $request->input('transmittal_stage'));
                $stages->assertAvailable($current, $stage);
                abort_if($stages->saved($current, $stage), 409, 'Undo the saved receiving confirmation before making changes.');
                $states = $current->dealer_receiving_stages ?? [];
                $states[$stage] = [...$stages->state($current, $stage), 'dealer_received_by' => $validated['dealer_received_by']];
                $current->dealer_receiving_stages = $states;
                if ($stage !== 'plate' || $current->hasDealerPlateOnlyReceipt()) {
                    $current->dealer_received_by = $validated['dealer_received_by'];
                }
                $current->save();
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
        $this->authorizeRecord($request, $record);
        $record->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);
        $stages = app(DealerReceivingStage::class);
        $stage = $stages->resolve($record, $request->input('transmittal_stage'));
        $isFollowUpPlate = $stage === 'plate' && $record->canConfirmFollowUpPhysicalPlateReceipt();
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
                $followUp = $stage === 'plate' && $current->canConfirmFollowUpPhysicalPlateReceipt();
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
            $form = $stages->formForStage($current, $stage);
            abort_if($form?->isDocumentScoped() && $current->hasLaterPreparedTransmittal($form->stepNumber()) && $current->transmittalReceiptConfirmed($form), 409,
                'This receipt is required for a later transmittal that has already been prepared.');
            if (! $current->usesDocumentScopedTransmittal()) {
                abort_if($stage === 'or_cr' && $stages->saved($current, 'plate'), 409, 'Undo Physical Plate receiving before undoing OR/CR receiving.');
            }
            $states = $current->dealer_receiving_stages ?? [];
            if ($current->usesDocumentScopedTransmittal()) {
                unset($states[$stage]);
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

                return;
            }
            $states[$stage] = [...$stages->state($current, $stage), 'saved_at' => null];
            $current->dealer_receiving_stages = $states;
            if ($stage === 'plate') {
                $primary = $stages->state($current, 'or_cr');
                $states['plate']['received_plate'] = false;
                foreach (['received_or', 'received_cr', 'received_cr_photocopy'] as $field) {
                    $states['plate'][$field] = (bool) ($primary[$field] ?? false);
                }
                $current->dealer_receiving_stages = $states;
                $current->forceFill([
                    'dealer_received_plate_at' => null,
                    'dealer_received_or_at' => ($primary['received_or'] ?? false) ? $current->dealer_received_or_at : null,
                    'dealer_received_cr_at' => ($primary['received_cr'] ?? false) ? $current->dealer_received_cr_at : null,
                    'dealer_receipt_completed_at' => null,
                    'dealer_receipt_saved_at' => $current->hasDealerPlateOnlyReceipt() ? null : $current->dealer_receipt_saved_at,
                    'dealer_receipt_updated_by' => $request->user()->id,
                ])->save();

                return;
            }
            unset($states[$stage]);
            if ($stage === 'or_cr') {
                unset($states['plate']);
            }
            $current->dealer_receiving_stages = $states;

            $current->forceFill([
                'dealer_received_or_at' => null,
                'dealer_received_cr_at' => null,
                'dealer_received_plate_at' => null,
                'dealer_receipt_completed_at' => null,
                'dealer_receipt_saved_at' => null,
                'dealer_receipt_updated_by' => $request->user()->id,
            ])->save();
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
        abort_if($record->paymentRequests()->whereNotIn('payment_requests.id',
            $workflow->visibleRequests($user)->select('payment_requests.id'))->exists(), 404);
    }
}
