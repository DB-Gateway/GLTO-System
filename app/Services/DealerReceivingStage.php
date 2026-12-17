<?php

namespace App\Services;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DealerReceivingStage
{
    public function stageForForm(LtoRecord $record, CustomerTransmittal $form): ?string
    {
        if ($form->isTransferred() || $form->isCncDestination()) {
            return null;
        }
        if ($form->isMixedFollowUp()) {
            $docs = $form->documentsForRecord($record);
            if (in_array('physical_plate', $docs, true)) {
                return 'plate';
            }
            if (in_array('original_cr', $docs, true)) {
                return 'original_cr';
            }

            return 'or_cr';
        }
        if ($form->isOriginalCr()) {
            return 'original_cr';
        }
        if ($form->isPhysicalPlate()) {
            return 'plate';
        }
        if ($form->isOrCr()) {
            return 'or_cr';
        }
        if ($form->includesDocument('physical_plate')
            && ($form->includesDocumentFor('original_cr', $record) || (float) ($record->outstanding_balance ?? 0) > 0)) {
            return 'combined';
        }

        return 'or_cr';
    }

    public function stageForPendingPlan(string $type, array $plan): ?string
    {
        if (($plan['destination'] ?? null) === 'cnc') {
            return null;
        }

        return match ($type) {
            CustomerTransmittal::TYPE_ORIGINAL_CR => 'original_cr',
            CustomerTransmittal::TYPE_PHYSICAL_PLATE => 'plate',
            default => 'or_cr',
        };
    }

    public function formForStage(LtoRecord $record, string $stage): ?CustomerTransmittal
    {
        if ($record->usesDocumentScopedTransmittal()) {
            return $record->documentScopedForms()->first(
                fn (CustomerTransmittal $form) => $this->stageForForm($record, $form) === $stage
            );
        }

        return $stage === 'plate' ? $record->physicalPlateTransmittal : $record->customerTransmittal;
    }

    public function formConfirmed(LtoRecord $record, CustomerTransmittal $form): bool
    {
        if (! $form->isTransmitted()) {
            return false;
        }
        if ($form->isCncDestination()) {
            return $record->hasBankTransmittalCompleted();
        }
        $stage = $this->stageForForm($record, $form);
        if ($stage === null || ! $this->saved($record, $stage)) {
            return false;
        }

        $documents = $form->documentsForRecord($record);
        if (in_array('or', $documents, true) && $record->dealer_received_or_at === null) {
            return false;
        }
        if (in_array('original_cr', $documents, true) && $record->dealer_received_cr_at === null) {
            return false;
        }
        if (in_array('physical_plate', $documents, true) && $record->dealer_received_plate_at === null) {
            return false;
        }

        $recipient = $this->state($record, $stage)['dealer_received_by'] ?? 'customer';
        if ($recipient === LtoRecord::RECEIVED_BY_REPRESENTATIVE) {
            $docs = $record->relationLoaded('dealerReceiptDocuments')
                ? $record->dealerReceiptDocuments
                : $record->dealerReceiptDocuments()->get(['document_type']);

            return $docs->contains('document_type', $this->documentType(DealerReceiptDocument::AUTHORIZATION_LETTER, $stage));
        }

        return true;
    }

    public function plannedSteps(LtoRecord $record): Collection
    {
        $steps = collect();
        if (! $record->usesDocumentScopedTransmittal()) {
            return $steps;
        }

        foreach ($record->documentScopedForms() as $form) {
            $cnc = $form->isCncDestination();
            $independent = $form->isIndependentCnc();
            $stage = $this->stageForForm($record, $form);
            $steps->push($this->plannedStep($form->stepNumber(), $form->documentsForRecord($record), $cnc, $stage, null, $form,
                $record->transmittalReceiptConfirmed($form), $independent));
        }

        foreach ($record->pendingDocumentFollowUps() as $type => $plan) {
            $cnc = ($plan['destination'] ?? null) === 'cnc';
            $independent = ! empty($plan['independent']) || $cnc;
            $ready = match ($type) {
                CustomerTransmittal::TYPE_OR_CR => $record->isReadyForOrCrTransmittal(),
                CustomerTransmittal::TYPE_ORIGINAL_CR => $record->isReadyForOriginalCrTransmittal(),
                CustomerTransmittal::TYPE_PHYSICAL_PLATE => $record->isReadyForPhysicalPlateTransmittal(),
                default => false,
            };
            if (! $ready) {
                continue;
            }
            $stage = $this->stageForPendingPlan($type, $plan);
            $steps->push($this->plannedStep($plan['step'], $plan['documents'], $cnc, $stage, null, null, false, $independent));
        }

        return $steps->sortBy(function (array $step): array {
            /** @var ?CustomerTransmittal $form */
            $form = $step['form'] ?? null;
            $fallbackOrder = match (true) {
                in_array('or', $step['documents'], true) || in_array('cr_copy', $step['documents'], true) => 1,
                in_array('physical_plate', $step['documents'], true) => 2,
                $step['destination'] === 'CNC' => 3,
                default => 4,
            };

            if ($form instanceof CustomerTransmittal) {
                $isTransmitted = $form->isTransmitted();
                $timestamp = $isTransmitted
                    ? ($form->transmitted_at?->getTimestamp() ?? $form->created_at?->getTimestamp() ?? PHP_INT_MAX)
                    : ($form->created_at?->getTimestamp() ?? PHP_INT_MAX);

                return [
                    $isTransmitted ? 0 : 1,
                    $timestamp,
                    (int) $form->id,
                    $fallbackOrder,
                ];
            }

            return [
                2,
                (int) ($step['number'] ?? PHP_INT_MAX),
                PHP_INT_MAX,
                $fallbackOrder,
            ];
        })->values();
    }

    private function plannedStep(int $number, array $documents, bool $cnc, ?string $stage, ?string $blocker, ?CustomerTransmittal $form = null, bool $confirmed = false, bool $independent = false): array
    {
        $destination = $form?->destinationLabel() ?? ($cnc ? 'CNC' : 'Dealer');
        $status = match (true) {
            $blocker !== null => 'Locked',
            $confirmed => 'Receipt confirmed',
            $form?->isTransmitted() => 'Awaiting '.$destination.' confirmation',
            $form !== null => 'Awaiting signed scan',
            default => 'Awaiting LTO transmittal',
        };

        return [
            'number' => $number,
            'independent' => $independent,
            'title' => implode(' + ', array_intersect_key(CustomerTransmittal::DOCUMENT_LABELS, array_flip($documents))),
            'documents' => $documents,
            'destination' => $destination,
            'stage' => $stage,
            'blocker' => $blocker,
            'form' => $form,
            'confirmed' => $confirmed,
            'available' => $stage !== null && $blocker === null && ($form?->isTransmitted() ?? false),
            'status' => $status,
        ];
    }

    public function resolve(LtoRecord $record, ?string $stage = null): string
    {
        abort_if($stage !== null && ! in_array($stage, ['or_cr', 'plate', 'original_cr', 'combined'], true), 422, 'Invalid transmittal stage.');

        if ($record->usesDocumentScopedTransmittal()) {
            $dealerSteps = $this->plannedSteps($record)->filter(fn (array $step) => $step['stage'] !== null)->values();
            if ($dealerSteps->isNotEmpty()) {
                if ($stage !== null) {
                    if ($dealerSteps->contains('stage', $stage)) {
                        return $stage;
                    }
                    // Allow combined fallback if a single combined Dealer step exists.
                    if ($stage === 'or_cr' && $dealerSteps->count() === 1 && $dealerSteps->first()['stage'] === 'combined') {
                        return 'combined';
                    }
                    abort(422, 'Choose an available Dealer transmittal stage.');
                }

                $preferred = $dealerSteps->first(fn (array $step) => $step['available'] && ! $step['confirmed'])
                    ?? $dealerSteps->last(fn (array $step) => $step['available'])
                    ?? $dealerSteps->first();

                return $preferred['stage'];
            }
        }

        if ($record->hasDealerPlateOnlyReceipt()) {
            abort_if($stage !== null && $stage !== 'plate', 422, 'Only Physical Plate receiving is available for Dealer.');

            return 'plate';
        }
        if (! $record->requiresTwoTransmittals()) {
            return 'combined';
        }

        abort_if($stage === 'combined' || $stage === 'original_cr', 422, 'Choose the OR/CR or Physical Plate transmittal.');

        return $stage ?? (($record->canConfirmFollowUpPhysicalPlateReceipt() || $record->dealerReceiptComplete()) ? 'plate' : 'or_cr');
    }

    public function state(LtoRecord $record, string $stage): array
    {
        $states = $record->dealer_receiving_stages ?? [];
        if (isset($states[$stage])) {
            $state = $states[$stage];
        } else {
            $isInitialDealerStage = ! $record->usesDocumentScopedTransmittal()
                ? $stage !== 'plate'
                : ($stage === 'combined' || ($stage === 'or_cr' && $record->customerTransmittal?->isCash()));
            $state = [
                'received_or' => $isInitialDealerStage && $record->dealer_received_or_at !== null,
                'received_cr' => $isInitialDealerStage && $record->dealer_received_cr_at !== null,
                'received_cr_photocopy' => false,
                'received_plate' => $stage !== 'or_cr' && $stage !== 'original_cr' && $record->dealer_received_plate_at !== null,
                'dealer_received_by' => $record->dealerReceivedBy(),
                'saved_at' => match (true) {
                    $stage === 'original_cr' => null,
                    $stage === 'plate' => $record->usesDocumentScopedTransmittal()
                        ? null
                        : ($record->dealer_received_plate_at !== null ? $record->dealer_receipt_saved_at?->toISOString() : null),
                    $isInitialDealerStage => $record->dealer_receipt_saved_at?->toISOString(),
                    default => null,
                },
            ];
        }
        if ($stage === 'plate' && ! $record->usesDocumentScopedTransmittal()) {
            $primary = $states['or_cr'] ?? [];
            foreach (['received_or', 'received_cr', 'received_cr_photocopy'] as $field) {
                $state[$field] = (bool) ($state[$field] ?? false) || (bool) ($primary[$field] ?? false);
            }
        }

        return $state;
    }

    public function saved(LtoRecord $record, string $stage): bool
    {
        return filled($this->state($record, $stage)['saved_at'] ?? null);
    }

    public function checklist(LtoRecord $record, string $stage, array $state): array
    {
        $transmittal = $record->customerTransmittal;
        $canReceivePlate = $stage !== 'or_cr' && $record->canDealerReceivePhysicalPlate();
        $defaults = array_fill_keys(['received_or', 'received_cr_photocopy', 'received_cr', 'received_plate'], false);
        $checks = array_replace($defaults, array_intersect_key($state, $defaults));

        if ($record->usesDocumentScopedTransmittal()) {
            $available = $this->stageItems($record, $stage);
            foreach ($checks as $field => $checked) {
                $checks[$field] = $available[$field] && ($checked || blank($state['saved_at'] ?? null));
            }

            return $checks;
        }

        if (blank($state['saved_at'] ?? null) && $transmittal?->isTransmitted()) {
            if ($stage === 'plate') {
                // The OR/CR items have already been confirmed in the first stage.
                $checks['received_plate'] = $record->physicalPlateTransmittal?->vehicleHasPhysicalPlate((int) $record->id) ?? $canReceivePlate;
            } else {
                $snapshot = $transmittal->vehicleSnapshot((int) $record->id);
                $snapshot['official_receipt'] ??= $record->hasOfficialReceipt();
                $snapshot['certificate_of_registration'] ??= $record->hasCertificateOfRegistration();
                $isFinancing = strtolower(trim((string) ($record->transmittal_type ?? ''))) === 'financing'
                    || strtolower(trim((string) ($transmittal->type ?? ''))) === 'financing';
                $availability = $transmittal::receivingChecklist($snapshot + [
                    'transmittal_type' => $isFinancing ? 'financing' : $transmittal->type,
                    'has_physical_plate' => $canReceivePlate,
                ]);
                foreach ($availability as $field => $available) {
                    $checks[$field] = $checks[$field] || $available;
                }
            }
        }

        $checks['received_plate'] = $canReceivePlate && $checks['received_plate'];

        return $checks;
    }

    public static function remarksRules(): array
    {
        return ['nullable', 'string'];
    }

    public function documentType(string $type, string $stage): string
    {
        return match ($stage) {
            'plate' => match ($type) {
                DealerReceiptDocument::SIGNED_RECEIPT => DealerReceiptDocument::PLATE_SIGNED_RECEIPT,
                DealerReceiptDocument::AUTHORIZATION_LETTER => DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER,
                default => $type,
            },
            'original_cr' => match ($type) {
                DealerReceiptDocument::SIGNED_RECEIPT => DealerReceiptDocument::ORIGINAL_CR_SIGNED_RECEIPT,
                DealerReceiptDocument::AUTHORIZATION_LETTER => DealerReceiptDocument::ORIGINAL_CR_AUTHORIZATION_LETTER,
                default => $type,
            },
            default => $type,
        };
    }

    public function documents(LtoRecord $record, string $stage): Collection
    {
        return $record->dealerReceiptDocuments->filter(fn ($doc) => in_array($doc->document_type, [
            $this->documentType(DealerReceiptDocument::SIGNED_RECEIPT, $stage),
            $this->documentType(DealerReceiptDocument::AUTHORIZATION_LETTER, $stage),
        ], true));
    }

    public function hasRequiredDocuments(LtoRecord $record, string $stage, ?string $recipient = null): bool
    {
        $types = $this->documents($record, $stage)->pluck('document_type');
        $recipient ??= $this->state($record, $stage)['dealer_received_by'] ?? 'customer';

        return $types->contains($this->documentType(DealerReceiptDocument::SIGNED_RECEIPT, $stage))
            && ($recipient !== 'representative' || $types->contains($this->documentType(DealerReceiptDocument::AUTHORIZATION_LETTER, $stage)));
    }

    public function assertAvailable(LtoRecord $record, string $stage): void
    {
        if ($record->usesDocumentScopedTransmittal()) {
            $form = $this->formForStage($record, $stage);
            if ($form === null || ! $form->isTransmitted()) {
                abort(422, 'Complete the prior steps and upload the signed transmittal for this stage first.');
            }
            if ($form->stepNumber() > 1 && ($blocker = $record->documentFollowUpBlocker($form->type, $form->stepNumber()))) {
                abort(422, $blocker);
            }
            abort_unless(app(VehicleReceipt::class)->eligible($record), 404, 'Vehicle receipt is not available.');

            return;
        }

        abort_unless(app(VehicleReceipt::class)->eligible($record), 404, 'Vehicle receipt is not available.');
        abort_if($stage === 'plate' && ! $record->hasPhysicalPlateTransmitted(),
            422, 'Complete the signed Physical Plate transmittal first.');
    }

    public function transmittedItems(LtoRecord $record, string $stage): array
    {
        if ($record->usesDocumentScopedTransmittal()) {
            $form = $this->formForStage($record, $stage);
            $ready = $form !== null && $form->isTransmitted() && ! $form->isCncDestination();

            return [
                'received_or' => $ready && $form->includesDocumentFor('or', $record),
                'received_cr_photocopy' => $ready && $form->includesDocumentFor('cr_copy', $record),
                'received_cr' => $ready && $form->includesDocumentFor('original_cr', $record),
                'received_plate' => $ready && $form->includesDocumentFor('physical_plate', $record),
            ];
        }

        $stepOne = $record->customerTransmittal;
        $dealerStepOne = $record->hasTransmittedDealerForm();

        return [
            'received_or' => $dealerStepOne && $stepOne->includesDocument('or'),
            'received_cr_photocopy' => $dealerStepOne && $stepOne->includesDocument('cr_copy'),
            'received_cr' => $record->hasOriginalCrTransmittedToDealer() && ($stage !== 'or_cr' || $stepOne->includesDocumentFor('original_cr', $record)),
            'received_plate' => $stage !== 'or_cr' && $record->canDealerReceivePhysicalPlate(),
        ];
    }

    public function stageItems(LtoRecord $record, string $stage): array
    {
        $form = $this->formForStage($record, $stage);
        $planned = CustomerTransmittal::formChecklist([
            'transmitted_documents' => $form?->documentsForRecord($record) ?? [],
        ], $form?->type ?? '');

        foreach ($this->transmittedItems($record, $stage) as $field => $transmitted) {
            $planned[$field] = $planned[$field] && $transmitted;
        }

        return $planned;
    }

    public function assertItemsTransmitted(LtoRecord $record, string $stage, array $received): void
    {
        if (! $record->usesDocumentScopedTransmittal()) {
            return;
        }

        foreach ($this->transmittedItems($record, $stage) as $field => $transmitted) {
            if (! $transmitted && ($received[$field] ?? false)) {
                throw ValidationException::withMessages([$field => 'Only items listed on the signed transmittal can be confirmed as received.'])
                    ->errorBag('dealerReceiptConfirmation');
            }
        }
    }

    public function allTransmittedStagesSaved(LtoRecord $record): bool
    {
        $record->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal']);

        if ($record->usesDocumentScopedTransmittal()) {
            $transmittedStages = $this->plannedSteps($record)
                ->filter(fn (array $step) => ($step['stage'] ?? null) !== null && ($step['available'] ?? false))
                ->pluck('stage')
                ->unique()
                ->values();

            if ($transmittedStages->isNotEmpty()) {
                return $transmittedStages->every(fn (string $stage) => $this->saved($record, $stage));
            }
        }

        if (! $record->usesDocumentScopedTransmittal()
            && $record->requiresTwoTransmittals()
            && ! $record->hasDealerPlateOnlyReceipt()
            && ($record->customerTransmittal?->isTransmitted() ?? false)
            && $record->hasPhysicalPlateTransmitted()) {
            return $this->saved($record, 'or_cr') && $this->saved($record, 'plate');
        }

        return $this->saved($record, $this->resolve($record));
    }
}
