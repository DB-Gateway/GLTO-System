<?php

namespace App\Http\Controllers;

use App\Models\LtoRecord;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use App\Services\VehicleReceipt;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VehicleReceiptController extends Controller
{
    public function __construct(
        private readonly VehicleReceipt $receipt,
        private readonly LtoRequestWorkflow $workflow,
    ) {}

    public function show(Request $request, LtoRecord $record): Response
    {
        $this->authorizeReceipt($request, $record);

        $data = $this->receipt->viewData($record, $request->input('transmittal_stage'), $this->draft($request));

        return response()->view('lto.receipt', $data, 200, $this->headers());
    }

    public function pdf(Request $request, LtoRecord $record): Response
    {
        $this->authorizeReceipt($request, $record);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($this->receipt->render($record, $request->input('transmittal_stage'), $this->draft($request)), 200, [
            ...$this->headers(),
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$this->receipt->filename($record, $request->input('transmittal_stage')).'"',
        ]);
    }

    private function draft(Request $request): array
    {
        if (! $request->isMethod('POST')) {
            return [];
        }

        abort_unless($request->user()->can('handle-customer-receipts'), 403);

        return $request->validate([
            'received_or' => ['required', 'boolean'],
            'received_cr_photocopy' => ['required', 'boolean'],
            'received_cr' => ['required', 'boolean'],
            'received_plate' => ['required', 'boolean'],
            'receipt_remarks' => DealerReceivingStage::remarksRules(),
        ]);
    }

    private function authorizeReceipt(Request $request, LtoRecord $record): void
    {
        $user = $request->user();
        abort_unless($user && strtolower(trim((string) $user->status)) === 'active'
            && $user->isDealerPortalViewer(), 403);
        abort_unless($this->workflow->visibleRecords($user)->whereKey($record->id)->exists(), 404);
        abort_unless($this->receipt->eligible($record), 404, 'Vehicle receipt is not available.');

        $item = $this->receipt->registrationItem($record);
        if ($item && $item->payment_request_id && $record->hasReturnedTransfer()) {
            // eligible() already verified the record and all linked requests.
            // Only returned-transfer registrations need this additional
            // exception because registrationItem() intentionally loads the
            // full returned history instead of the normal visible-request
            // subset.
            abort_unless($item->paymentRequest
                && $this->workflow->isReturnedTransferRegistrationRequest($item->paymentRequest, $record), 404);
        }
    }

    private function headers(): array
    {
        return [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];
    }
}
