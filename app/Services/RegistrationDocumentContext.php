<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/** Add saved plate-request requirements to validation only, without changing vehicle data. */
class RegistrationDocumentContext
{
    private const PLATE_TYPES = ['Regular Plate Request', 'Special Plate Request', 'Plate Ending'];

    public function forValues(array $vehicle): array
    {
        if (array_key_exists('_plate_request', $vehicle)) {
            return $vehicle;
        }
        $fees = $vehicle['additional_fees'] ?? [];
        $hasPlateFee = collect($fees)->contains(fn ($fee) => is_array($fee) && in_array($fee['item_name'] ?? '', self::PLATE_TYPES, true));
        $hasPortableRequest = in_array($vehicle['plate_request_type'] ?? null, ['special', 'ending'], true);
        $vehicle['_plate_request'] = $this->requestFromFees($fees);
        if (! $hasPlateFee && $hasPortableRequest && filled($vehicle['plate_request_value'] ?? null)) {
            $vehicle['_plate_request'] = ['type' => $vehicle['plate_request_type'], 'value' => (string) $vehicle['plate_request_value']];
        } elseif (! $hasPlateFee && ! $hasPortableRequest && filled($vehicle['plate_ending_request'] ?? null)) {
            $vehicle['_plate_request'] = ['type' => 'ending', 'value' => (string) $vehicle['plate_ending_request']];
        }

        return $vehicle;
    }

    public function forItem(PaymentRequestItem $item, ?LtoRecord $record = null): array
    {
        $vehicle = $record ? $record->only(array_keys(RegistrationDocumentVerification::FIELDS)) : ($item->unit_snapshot ?? []);
        $request = $item->paymentRequest;
        $plate = null;
        if (! $request || ! in_array($request->status, ['Cancelled', 'Rejected'], true)) {
            $snapshot = $this->forValues($item->unit_snapshot ?? []);
            // Live requests carry the chosen type in their fees. Standalone PDF
            // snapshots can instead contain the older ending-only metadata.
            $plate = $item->lto_record_id === null ? $snapshot['_plate_request']
                : $this->requestFromFees($item->unit_snapshot['additional_fees'] ?? []);
            if ($request) {
                $children = $request->shortPaymentRfps()->whereNotIn('status', ['Cancelled', 'Rejected'])
                    ->with('items')->orderByDesc('id')->get();
                foreach ($children as $child) {
                    $latest = $child->items->sortByDesc('id')->first(function ($candidate) use ($item) {
                        if (! in_array($candidate->short_type, self::PLATE_TYPES, true) || ! filled($candidate->plate_number)) {
                            return false;
                        }
                        if ($item->lto_record_id !== null) {
                            return (int) $candidate->lto_record_id === (int) $item->lto_record_id;
                        }
                        $cs = strtoupper(trim((string) ($item->unit_snapshot['cs_no'] ?? '')));

                        return $cs !== '' && $cs === strtoupper(trim((string) ($candidate->unit_snapshot['cs_no'] ?? '')));
                    });
                    if ($latest) {
                        $plate = $this->requestFromFees([['item_name' => $latest->short_type, 'plate_number' => $latest->plate_number]]);
                        break;
                    }
                }
            }
        }
        $vehicle['_plate_request'] = $plate;

        return $vehicle;
    }

    public function forRecord(LtoRecord $record): array
    {
        $requests = $record->paymentRequests()->where('request_type', LtoRequestWorkflow::REGISTRATION)->orderByDesc('payment_requests.id')->get();
        $request = $requests->first(fn (PaymentRequest $request) => ! in_array($request->status, ['Cancelled', 'Rejected'], true));
        $item = $request?->items()->where('lto_record_id', $record->id)->first();
        if ($item) {
            $item->setRelation('paymentRequest', $request);

            return $this->forItem($item, $record);
        }
        $vehicle = $record->only([...array_keys(RegistrationDocumentVerification::FIELDS), 'plate_ending_request']);
        $directPlateHistory = $record->paymentRequestItems()->whereIn('short_type', self::PLATE_TYPES)
            ->whereHas('paymentRequest', fn ($query) => $query->where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)
                ->whereNull('source_rfp_id'));
        $directPlate = (clone $directPlateHistory)->whereNotNull('plate_number')->where('plate_number', '!=', '')
            ->whereHas('paymentRequest', fn ($query) => $query->whereNotIn('status', ['Cancelled', 'Rejected']))
            ->orderByDesc('payment_request_id')->orderByDesc('id')->first();
        if ($directPlate) {
            $vehicle['_plate_request'] = $this->requestFromFees([['item_name' => $directPlate->short_type, 'plate_number' => $directPlate->plate_number]]);

            return $vehicle;
        }
        if ($requests->isNotEmpty() || $directPlateHistory->exists()) {
            // Rejection does not clear the record's old ending; do not revive that request.
            $vehicle['_plate_request'] = null;
        }

        return $this->forValues($vehicle);
    }

    public function forImportValues(array $vehicle): array
    {
        $cs = strtoupper(trim((string) ($vehicle['cs_no'] ?? '')));
        if ($cs !== '') {
            $authUser = Auth::user();
            $records = $authUser instanceof User
                ? app(LtoRequestWorkflow::class)->visibleRecords($authUser) : LtoRecord::query();
            $record = $records->whereRaw('UPPER(TRIM(cs_no)) = ?', [$cs])->first();
            if ($record) {
                $vehicle['_plate_request'] = $this->forRecord($record)['_plate_request'];
            }
        }

        return $this->forValues($vehicle);
    }

    private function requestFromFees(array $fees): ?array
    {
        $fee = collect($fees)->last(fn ($fee) => is_array($fee) && in_array($fee['item_name'] ?? '', self::PLATE_TYPES, true));
        if (! $fee || ! filled($fee['plate_number'] ?? null)) {
            return null;
        }

        return ['type' => $fee['item_name'] === 'Special Plate Request' ? 'special' : 'ending', 'value' => (string) $fee['plate_number']];
    }
}
