<?php

namespace App\Services;

use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class DealerReceiptWorkflow
{
    public function __construct(private readonly LtoRequestWorkflow $workflow) {}

    public function eligible(LtoRecord $record, ?User $user = null): bool
    {
        return $this->eligibleUnits(LtoRecord::query(), $user)
            ->whereKey($record->id)->exists();
    }

    public function eligibleUnits(
        Builder $query,
        ?User $user = null,
        ?array $visibleRecordIds = null,
        ?array $visibleRequestIds = null,
    ): Builder
    {
        if ($user?->isDealerPortalViewer()) {
            $query->whereIn('lto_records.id', $visibleRecordIds ?? $this->workflow->visibleRecords($user)->select('lto_records.id'))
                ->withoutActiveDestinationTransfer();
            $this->workflow->withoutInaccessiblePaymentRequests($query, $user, $visibleRequestIds);
        }

        $signed = fn (Builder $form) => $form
            ->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', '');

        return $this->workflow->signedTransmittalUnits($query)
            ->where(function (Builder $dealer) use ($signed) {
                $dealer->whereDoesntHave('customerTransmittal', fn (Builder $form) => $form
                    ->whereNotNull('customer_transmittals.document_plan')
                    ->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING))
                    ->orWhereHas('orCrTransmittal', $signed)
                    ->orWhereHas('physicalPlateTransmittal', $signed);
            });
    }

    public function completedUnits(
        Builder $query,
        ?User $user = null,
        ?array $visibleRecordIds = null,
        ?array $visibleRequestIds = null,
    ): Builder
    {
        return $this->eligibleUnits($query, $user, $visibleRecordIds, $visibleRequestIds)
            ->where('lto_records.has_physical_plate', true)
            ->where(function (Builder $plateTransmitted) {
                $plateTransmitted
                    ->whereRaw('COALESCE(lto_records.customer_transmittal_includes_plate, lto_records.has_physical_plate) = 1')
                    ->orWhereHas('physicalPlateTransmittal', fn (Builder $transmittals) => $transmittals
                        ->where('status', 'Transmitted')->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''));
            })
            ->withDealerReceiptComplete();
    }

    /** A signed Dealer form has items whose receipt still needs to be saved. */
    public function awaitingTransmittedReceiptUnits(Builder $query, ?User $user = null): Builder
    {
        $signed = fn (Builder $form) => $form->where('status', 'Transmitted')
            ->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', '');

        $notMixed = fn (Builder $form) => $form
            ->whereNull('customer_transmittals.document_plan->mixed_follow_up')
            ->orWhere('customer_transmittals.document_plan->mixed_follow_up', false);

        $awaitingScopedReceipt = fn (Builder $form, array $allowedDocs) => $signed($form)
            ->where('customer_transmittals.document_plan->destination', 'dealer')
            ->where(function (Builder $receipt) use ($allowedDocs, $notMixed) {
                $receipt->where(fn (Builder $unsaved) => $unsaved->whereNull('lto_records.dealer_receipt_saved_at')
                    ->whereNull('lto_records.dealer_receipt_completed_at'));
                if (in_array('or', $allowedDocs, true)) {
                    $receipt->orWhere(fn (Builder $or) => $or->whereJsonContains('customer_transmittals.document_plan->documents', 'or')
                        ->whereNull('lto_records.dealer_received_or_at')
                        ->when(count($allowedDocs) > 1, fn (Builder $q) => $q->where($notMixed)));
                }
                if (in_array('original_cr', $allowedDocs, true)) {
                    $receipt->orWhere(fn (Builder $cr) => $cr->whereRaw('COALESCE(lto_records.outstanding_balance, 0) <= 0')
                        ->whereJsonContains('customer_transmittals.document_plan->documents', 'original_cr')
                        ->whereNull('lto_records.dealer_received_cr_at')
                        ->when(in_array('physical_plate', $allowedDocs, true), fn (Builder $q) => $q->where($notMixed)));
                }
                if (in_array('physical_plate', $allowedDocs, true)) {
                    $receipt->orWhere(fn (Builder $plate) => $plate->whereJsonContains('customer_transmittals.document_plan->documents', 'physical_plate')
                        ->whereNull('lto_records.dealer_received_plate_at'));
                }
            });

        $awaitingLegacyReceipt = fn (Builder $record) => $record
            ->whereHas('customerTransmittal', fn (Builder $form) => $signed($form)
                ->whereNull('document_plan')->where('type', CustomerTransmittal::TYPE_CASH))
            ->whereNot(fn (Builder $complete) => $complete->withDealerReceiptComplete())
            ->where(fn (Builder $receipt) => $receipt
                ->whereNot(fn (Builder $orCr) => $orCr->withDealerOrCrReceiptComplete())
                ->orWhere(fn (Builder $plate) => $plate->whereNull('lto_records.dealer_received_plate_at')
                    ->where(fn (Builder $sent) => $sent
                        ->whereRaw('COALESCE(lto_records.customer_transmittal_includes_plate, lto_records.has_physical_plate) = 1')
                        ->orWhereHas('physicalPlateTransmittal', $signed))));

        return $this->eligibleUnits($query, $user)->where(fn (Builder $records) => $records
            ->whereHas('customerTransmittal', fn (Builder $form) => $awaitingScopedReceipt($form, ['or', 'original_cr', 'physical_plate']))
            ->orWhereHas('orCrTransmittal', fn (Builder $form) => $awaitingScopedReceipt($form, ['or']))
            ->orWhereHas('physicalPlateTransmittal', fn (Builder $form) => $awaitingScopedReceipt($form, ['or', 'original_cr', 'physical_plate']))
            ->orWhereHas('originalCrTransmittal', fn (Builder $form) => $awaitingScopedReceipt($form, ['original_cr']))
            ->orWhere($awaitingLegacyReceipt));
    }

    public function receivedUnits(Builder $query, string $document, ?User $user = null): Builder
    {
        $column = match ($document) {
            'or' => 'dealer_received_or_at',
            'cr' => 'dealer_received_cr_at',
            'plate' => 'dealer_received_plate_at',
            default => throw new \InvalidArgumentException('Unknown received document.'),
        };

        return $this->eligibleUnits($query, $user)->whereNotNull('lto_records.'.$column);
    }

    public function completedReceivedUnits(Builder $query, string $document, ?User $user = null): Builder
    {
        return $this->receivedUnits($query, $document, $user)->withDealerReceiptComplete();
    }

    /** Documents listed on signed transmittals awaiting completed receiving. */
    public function availableDocumentCounts(Builder $query, ?User $user = null): array
    {
        return array_map('count', $this->availableDocumentIds($query, $user));
    }

    public function availableDocumentUnits(Builder $query, string $document, ?User $user = null): Builder
    {
        if (! in_array($document, ['or', 'cr', 'plate'], true)) {
            throw new \InvalidArgumentException('Unknown available document.');
        }

        return $query->whereIn('lto_records.id', $this->availableDocumentIds(clone $query, $user)[$document]);
    }

    private function availableDocumentIds(Builder $query, ?User $user): array
    {
        $ids = ['or' => [], 'cr' => [], 'plate' => []];
        $records = $this->pendingReceiptConfirmationUnits(clone $query, $user)->select('lto_records.*')->with([
            'customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'importedRegistrationDocuments',
            'paymentRequestItems.registrationDocuments', 'paymentRequestItems.paymentRequest',
        ])->get();

        foreach ($records as $record) {
            $transmittal = $record->customerTransmittal;
            $snapshot = collect($transmittal->vehicles ?? [])->first(
                fn ($vehicle) => (int) ($vehicle['id'] ?? 0) === (int) $record->id
            ) ?? [];
            $available = [
                'or' => $transmittal->isDocumentScoped()
                    ? $record->hasOrCrTransmittedToDealer()
                    : (array_key_exists('official_receipt', $snapshot)
                        ? filter_var($snapshot['official_receipt'], FILTER_VALIDATE_BOOLEAN)
                        : $record->hasOfficialReceipt()),
                // The transmitted paper marks original CR copies for cash
                // transmittals; financing transmittals retain the original CR.
                'cr' => $transmittal->isDocumentScoped()
                    ? $record->hasOriginalCrTransmittedToDealer()
                    : $transmittal->isCash(),
                'plate' => $record->hasPhysicalPlateTransmitted(),
            ];
            foreach ($available as $document => $present) {
                if ($present) $ids[$document][] = $record->id;
            }
        }

        return $ids;
    }

    public function pendingDocuments(Builder $query, ?User $user = null): Builder
    {
        $plateOnly = fn (Builder $form) => $form->whereNotNull('customer_transmittals.document_plan')
            ->where('customer_transmittals.type', CustomerTransmittal::TYPE_FINANCING);

        return $this->eligibleUnits($query, $user)
            ->where(function (Builder $missing) use ($plateOnly) {
                $missing->where(function (Builder $initial) use ($plateOnly) {
                    $initial->whereDoesntHave('customerTransmittal', $plateOnly)
                        ->where(function (Builder $documents) {
                            $documents->whereDoesntHave('dealerReceiptDocuments', fn (Builder $receipt) => $receipt
                                ->where('document_type', DealerReceiptDocument::SIGNED_RECEIPT))
                                ->orWhere(function (Builder $representative) {
                                    $representative->whereRaw("LOWER(TRIM(COALESCE(lto_records.dealer_received_by, 'customer'))) = 'representative'")
                                        ->whereDoesntHave('dealerReceiptDocuments', fn (Builder $auth) => $auth
                                            ->where('document_type', DealerReceiptDocument::AUTHORIZATION_LETTER));
                                });
                        });
                })->orWhere(function (Builder $plate) {
                    $plate->whereHas('physicalPlateTransmittal', fn (Builder $form) => $form
                        ->whereNotNull('document_plan')->where('status', 'Transmitted')
                        ->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''))
                        ->where(function (Builder $documents) {
                            $documents->whereDoesntHave('dealerReceiptDocuments', fn (Builder $receipt) => $receipt
                                ->where('document_type', DealerReceiptDocument::PLATE_SIGNED_RECEIPT))
                                ->orWhere(function (Builder $representative) {
                                    $representative->where('lto_records.dealer_receiving_stages->plate->dealer_received_by', 'representative')
                                        ->whereDoesntHave('dealerReceiptDocuments', fn (Builder $auth) => $auth
                                            ->where('document_type', DealerReceiptDocument::PLATE_AUTHORIZATION_LETTER));
                                });
                        });
                })->orWhere(function (Builder $orCr) {
                    $orCr->whereHas('orCrTransmittal', fn (Builder $form) => $form
                        ->whereNotNull('document_plan')->where('status', 'Transmitted')
                        ->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''))
                        ->where(function (Builder $documents) {
                            $documents->whereDoesntHave('dealerReceiptDocuments', fn (Builder $receipt) => $receipt
                                ->where('document_type', DealerReceiptDocument::SIGNED_RECEIPT))
                                ->orWhere(function (Builder $representative) {
                                    $representative->where('lto_records.dealer_receiving_stages->or_cr->dealer_received_by', 'representative')
                                        ->whereDoesntHave('dealerReceiptDocuments', fn (Builder $auth) => $auth
                                            ->where('document_type', DealerReceiptDocument::AUTHORIZATION_LETTER));
                                });
                        });
                })->orWhere(function (Builder $originalCr) {
                    $originalCr->whereHas('originalCrTransmittal', fn (Builder $form) => $form
                        ->whereNotNull('document_plan')
                        ->where('customer_transmittals.document_plan->destination', 'dealer')
                        ->where('status', 'Transmitted')
                        ->whereNotNull('transmitted_at')->whereNotNull('path')->where('path', '!=', ''))
                        ->where(function (Builder $documents) {
                            $documents->whereDoesntHave('dealerReceiptDocuments', fn (Builder $receipt) => $receipt
                                ->where('document_type', DealerReceiptDocument::ORIGINAL_CR_SIGNED_RECEIPT))
                                ->orWhere(function (Builder $representative) {
                                    $representative->where('lto_records.dealer_receiving_stages->original_cr->dealer_received_by', 'representative')
                                        ->whereDoesntHave('dealerReceiptDocuments', fn (Builder $auth) => $auth
                                            ->where('document_type', DealerReceiptDocument::ORIGINAL_CR_AUTHORIZATION_LETTER));
                                });
                        });
                });
            });
    }

    public function pendingReceiptConfirmationUnits(Builder $query, ?User $user = null): Builder
    {
        return $this->eligibleUnits($query, $user)
            ->whereNot(fn (Builder $complete) => $complete->withDealerReceiptComplete());
    }

    public function doneRequests(Builder $query, ?User $user = null): Builder
    {
        $visibleRequestIds = null;
        $visibleRecordIds = null;
        if ($user?->isDealerPortalViewer()) {
            // Materialize both visibility boundaries once. Reusing the full
            // visibleRequests() and visibleRecords() subqueries inside the
            // per-item completedUnits() check can exceed SQLite's parser
            // stack limit on the vehicle index.
            $visibleRequestIds = $this->workflow->visibleRequests($user)->pluck('payment_requests.id')->all();
            $visibleRecordIds = $this->workflow->visibleRecords($user)->pluck('lto_records.id')->all();
            $query->whereIn('payment_requests.id', $visibleRequestIds);
        }

        return $this->workflow->closedRegistrationRequests($query)
            ->whereDoesntHave('items', fn (Builder $items) => $items
                ->whereDoesntHave('record', fn (Builder $records) => $this->completedUnits(
                    $records,
                    $user,
                    $visibleRecordIds,
                    $visibleRequestIds,
                )));
    }
}
