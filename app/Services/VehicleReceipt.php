<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\PaymentRequestItem;
use App\Models\User;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FrameDecorator\Block;
use Dompdf\Options;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class VehicleReceipt
{
    /** Customer receipts become available after the signed LTO transmittal is uploaded. */
    public function eligible(LtoRecord $record): bool
    {
        if (! $record->exists || ! $record->customerTransmittal?->isTransmitted()) {
            return false;
        }
        if ($record->usesDocumentScopedTransmittal() && $record->customerTransmittal->isCncDestination()) {
            $hasSignedDealerForm = $record->documentScopedForms()->contains(
                fn ($form) => ! $form->isCncDestination() && $form->isTransmitted()
            );
            if (! $hasSignedDealerForm) {
                return false;
            }
        } elseif ($record->hasDealerPlateOnlyReceipt() && ! $record->hasPhysicalPlateTransmitted()) {
            return false;
        }

        $authUser = Auth::user();
        $user = $authUser instanceof User ? $authUser : null;
        if ($user) {
            $workflow = app(LtoRequestWorkflow::class);

            // Record must be visible to user
            if (! $workflow->visibleRecords($user)->whereKey($record->id)->exists()) {
                return false;
            }

            // If vehicle is attached to any unauthorized payment request not visible to this user, deny
            if ($workflow->hasInaccessiblePaymentRequests($record, $user)) {
                return false;
            }
        }

        $item = $this->registrationItem($record);
        $hasRegistrationRequest = $record->paymentRequests->contains(fn ($request) => $request->request_type === LtoRequestWorkflow::REGISTRATION
            && ! in_array($request->status, ['Cancelled', 'Rejected'], true));
        if (! $item && ($hasRegistrationRequest || ! $record->importedRegistrationDocumentsComplete())) {
            return false;
        }
        if (! $record->registrationDocumentsComplete() || $record->isAwaitingTransfer()) {
            return false;
        }

        return ! $record->hasBlockingShortPayment();
    }

    public function registrationItem(LtoRecord $record): ?PaymentRequestItem
    {
        $authUser = Auth::user();
        $user = $authUser instanceof User ? $authUser : null;
        if ($record->hasReturnedTransfer()) {
            $record->load(['paymentRequests' => fn ($query) => $query
                ->where('request_type', LtoRequestWorkflow::REGISTRATION)
                ->with(['items' => fn ($items) => $items->where('lto_record_id', $record->id)->with('registrationDocuments')])]);
        } elseif (! $record->relationLoaded('paymentRequests')) {
            // Materialize the visibility boundary before eager loading the
            // record's requests. Embedding visibleRequests() as a nested
            // subquery here duplicates the full area/transfer scope inside
            // VehicleReceipt::eligible(), which can exceed SQLite's parser
            // stack limit on the receipt endpoint.
            $visibleRequestIds = app(LtoRequestWorkflow::class)
                ->visibleRequests($user)
                ->pluck('payment_requests.id')
                ->all();
            $record->load(['paymentRequests' => fn ($query) => $query
                ->whereIn('payment_requests.id', $visibleRequestIds)
                ->with('items.registrationDocuments')]);
        }
        $record->loadMissing(['paymentRequests.items.registrationDocuments', 'paymentRequests.items.record']);

        // Never fall back to an older request while the latest registration is ongoing.
        $rfp = $record->paymentRequests->sortByDesc('id')->first(fn ($request) => $request->request_type === LtoRequestWorkflow::REGISTRATION
            && ! in_array($request->status, ['Cancelled', 'Rejected'], true));
        if (! $rfp) {
            return null;
        }

        // A receipt may only be issued from a registration request whose
        // complete document set belongs to every vehicle in that request.
        // This prevents one vehicle's OR/CR pair from making a mixed request
        // look complete while another vehicle is still missing documents.
        if (! $rfp->items->every(fn (PaymentRequestItem $requestItem) => $requestItem->registrationDocumentsComplete())) {
            return null;
        }

        foreach ($rfp->items as $item) {
            if ((int) $item->lto_record_id !== (int) $record->id || ! $item->registrationDocumentsComplete()) {
                continue;
            }

            $item->setRelation('paymentRequest', $rfp);
            $item->setRelation('record', $record);

            return $item;
        }

        return null;
    }

    public function viewData(LtoRecord $record, ?string $stage = null, array $draft = []): array
    {
        abort_unless($this->eligible($record), 404, 'Vehicle receipt is not available.');
        $stages = app(DealerReceivingStage::class);
        $stage = $stages->resolve($record, $stage);
        $stages->assertAvailable($record, $stage);
        $stageTransmittal = $stages->formForStage($record, $stage);
        $state = $stages->state($record, $stage);
        $checks = $stages->checklist($record, $stage, $state);
        $transmittedItems = $record->usesDocumentScopedTransmittal() ? $stages->stageItems($record, $stage) : null;
        $canReceivePlate = $transmittedItems !== null
            ? (bool) ($transmittedItems['received_plate'] ?? false)
            : ($stage !== 'or_cr' && $stage !== 'original_cr' && $record->canDealerReceivePhysicalPlate());
        $remarks = $state['remarks'] ?? '';
        if ($draft && blank($state['saved_at'] ?? null)) {
            if ($transmittedItems === null) {
                foreach ($checks as $field => $checked) {
                    $preserved = $stage === 'plate' && $field !== 'received_plate' && $checked;
                    $checks[$field] = $preserved || (bool) $draft[$field];
                }
                $checks['received_plate'] = $canReceivePlate && $checks['received_plate'];
            }
            $remarks = $draft['receipt_remarks'] ?? '';
        }

        $allItemLabels = [
            'received_or' => 'LTO Official Receipt',
            'received_cr_photocopy' => 'LTO Certificate of Registration (CR Photocopy)',
            'received_cr' => 'LTO Certificate of Registration (CR Original Copy)',
            'received_plate' => 'Vehicle Physical Plate',
        ];
        if ($transmittedItems !== null) {
            $visibleKeys = array_keys(array_filter($transmittedItems));
            $receiptItems = array_intersect_key($allItemLabels, array_flip($visibleKeys));
            foreach (array_keys($receiptItems) as $visibleKey) {
                $checks[$visibleKey] = true;
            }
        } elseif ($stage === 'plate') {
            $receiptItems = ['received_plate' => 'Physical Plate'];
            $checks['received_plate'] = $canReceivePlate;
        } elseif ($stage === 'original_cr') {
            $receiptItems = ['received_cr' => 'Certificate of Registration (Original)'];
            $checks['received_cr'] = (bool) $record->has_original_cr;
        } elseif ($stage === 'or_cr') {
            // Keep the Original CR row visible for financing/positive-balance
            // receipts as a pending item; it is still part of the checklist
            // even when the dealer cannot receive it at this stage.
            $visibleKeys = ['received_or', 'received_cr_photocopy', 'received_cr', 'received_plate'];
            $receiptItems = array_intersect_key($allItemLabels, array_flip($visibleKeys));
        } else {
            $visibleKeys = array_keys(array_filter($checks));
            $receiptItems = $visibleKeys !== []
                ? array_intersect_key($allItemLabels, array_flip($visibleKeys))
                : $allItemLabels;
        }

        $item = $this->registrationItem($record);
        $rfp = $item?->paymentRequest;

        $snapshot = $item?->unit_snapshot ?? [];
        $vehicle = [];
        foreach (['brand', 'model', 'color', 'cs_no', 'engine_no', 'chassis_no', 'branch', 'region', 'mv_file_no', 'plate_assignment', 'release_date'] as $field) {
            $vehicle[$field] = $snapshot[$field] ?? $record->{$field};
        }
        // The final registration identifiers may be recorded after the request snapshot.
        $vehicle['mv_file_no'] = $record->mv_file_no ?: ($vehicle['mv_file_no'] ?? null);
        $vehicle['plate_assignment'] = $record->plate_assignment ?: ($item?->displayPlate() ?? ($vehicle['plate_assignment'] ?? null));

        $totalAmount = round((float) ($item?->amount ?? $record->total_fee), 2);
        $feeLines = $this->feeLines($record, $item, $totalAmount);

        $receiptDate = $rfp?->closed_at
            ?? $rfp?->finished_at
            ?? $record->imported_closed_at
            ?? $rfp?->created_at
            ?? $record->updated_at
            ?? $record->created_at;

        return [
            'record' => $record,
            'receiptStage' => $stage,
            'receiptStageLabel' => match ($stage) {
                'or_cr' => 'OR/CR Transmittal',
                'plate' => 'With Physical Plate',
                'original_cr' => 'Original CR Transmittal',
                default => 'OR/CR & Plate',
            },
            'receiptTransmittalReference' => $stageTransmittal?->reference(),
            'receiptTransmittalHeader' => $stageTransmittal?->header(),
            'receiptReceivedBy' => $state['dealer_received_by'] ?? 'customer',
            'receiptChecklist' => $checks,
            'receiptItems' => $receiptItems,
            'receiptCanReceivePlate' => $canReceivePlate,
            'receiptRemarks' => $remarks,
            'rfp' => $rfp,
            'registrationItem' => $item,
            'logo' => $this->logo(),
            'brandLogo' => $this->brandNameLogo(),
            'watermark' => $this->watermark(),
            'receiptNumber' => 'GWR-'.str_pad((string) $record->id, 8, '0', STR_PAD_LEFT).match ($stage) {
                'or_cr' => '-ORCR',
                'plate' => '-PLATE',
                'original_cr' => '-ORIGCR',
                default => '',
            },
            'receiptDate' => $receiptDate,
            'customer' => [
                'name' => $snapshot['customer'] ?? $record->customer,
                'address' => $snapshot['address'] ?? $record->address,
            ],
            'vehicle' => $vehicle,
            'feeLines' => $feeLines,
            'totalAmount' => $totalAmount,
            'amountWords' => RfpRates::amountInWords(max(0, $totalAmount)),
            'requestReference' => $rfp?->request_series_code ?: ($record->request_series_code ?: ($rfp?->rfp_number ?: 'Imported registration')),
            'footerNotice' => 'This receipt acknowledges the vehicle registration recorded in the Gateway New Vehicle Registration System.',
            'isPdf' => false,
        ];
    }

    public function render(LtoRecord $record, ?string $stage = null, array $draft = []): string
    {
        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot(public_path());

        $data = $this->viewData($record, $stage, $draft);
        $data['isPdf'] = true;
        $data['watermark'] = $this->watermark(inline: true);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'portrait');
        $pdf->setCallbacks([[
            'event' => 'end_frame',
            'f' => static function ($frame, Canvas $canvas): void {
                if (! $frame instanceof Block || ! $frame->get_node()->hasAttribute('data-receipt-remarks')) {
                    return;
                }

                // Draw across the printable width for each line laid out on this sheet.
                [$left, , $width] = $frame->get_content_box();
                foreach ($frame->get_line_boxes() as $line) {
                    if ($line->h > 0) {
                        $bottom = $line->y + $line->h - 0.25;
                        $canvas->line($left, $bottom, $left + $width, $bottom, [83 / 255, 100 / 255, 119 / 255], 0.5);
                    }
                }
            },
        ]]);
        $pdf->loadHtml(view('lto.receipt', $data)->render(), 'UTF-8');
        $pdf->render();
        $pdf->getCanvas()->add_info('Title', 'Gateway Registration Receipt - '.$data['receiptNumber']);
        $pdf->getCanvas()->add_info('Author', 'Gateway Group');

        return $pdf->output();
    }

    public function filename(LtoRecord $record, ?string $stage = null): string
    {
        $reference = Str::slug((string) $record->cs_no) ?: (string) $record->id;

        $stage = app(DealerReceivingStage::class)->resolve($record, $stage);
        $suffix = match ($stage) { 'or_cr' => '-or-cr', 'plate' => '-plate', 'original_cr' => '-original-cr', default => '' };

        return 'gateway-registration-receipt-'.$reference.$suffix.'.pdf';
    }

    private function feeLines(LtoRecord $record, ?PaymentRequestItem $item, float $total): array
    {
        $labels = [
            'lto_fee' => 'LTO registration fee',
            'pnp_fee' => 'PNP clearance fee',
            'misc_fee' => 'Miscellaneous fee',
            'convenience_fee' => 'Convenience fee',
            'service_fee' => 'Service fee',
        ];
        $charges = $item?->registrationCharges() ?? $record->only(array_keys($labels));
        $lines = [];
        foreach ($labels as $field => $label) {
            $amount = round((float) ($charges[$field] ?? 0), 2);
            if ($amount !== 0.0) {
                $lines[] = ['label' => $label, 'amount' => $amount];
            }
        }
        foreach ($item?->unit_snapshot['additional_fees'] ?? [] as $fee) {
            if (! is_array($fee) || ! is_numeric($fee['amount'] ?? null)) {
                continue;
            }
            $lines[] = [
                'label' => (string) ($fee['item_name'] ?? $fee['item_description'] ?? 'Additional registration fee'),
                'amount' => round((float) $fee['amount'], 2),
            ];
        }

        // Older requests may have no saved breakdown and the live fees may have
        // changed. Never present those current rates as the original paid amounts.
        $lineCents = array_sum(array_map(fn ($line) => (int) round($line['amount'] * 100), $lines));
        if ($lines === [] || $lineCents !== (int) round($total * 100)) {
            return [['label' => 'Registration fees', 'amount' => $total]];
        }

        return $lines;
    }

    private function logo(): string
    {
        $path = public_path(config('registration-documents.logo', 'images/gateway-logo.png'));

        return is_file($path) ? 'data:image/png;base64,'.base64_encode(file_get_contents($path)) : '';
    }

    private function brandNameLogo(): string
    {
        $path = public_path('images/no-bg-gateway-logo-black.png');

        return is_file($path) ? 'data:image/png;base64,'.base64_encode(file_get_contents($path)) : '';
    }

    private function watermark(bool $inline = false): string
    {
        $asset = config('registration-documents.watermark', 'images/no-bg-gateway-logo-black.png');
        $path = public_path($asset);
        if (! is_file($path)) {
            return '';
        }

        // Reuse the cached asset in the preview; embed it for the offline PDF renderer.
        return $inline ? 'data:image/png;base64,'.base64_encode(file_get_contents($path)) : asset($asset);
    }
}
