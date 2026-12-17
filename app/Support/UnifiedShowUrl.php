<?php

namespace App\Support;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;

class UnifiedShowUrl
{
    public static function forRfp(
        PaymentRequest $rfp,
        ?LtoRecord $preferredRecord = null,
        ?User $user = null,
        array $params = [],
        string $hash = '#section-request'
    ): string {
        $record = $preferredRecord ?? self::resolveRecordForRfp($rfp, $user);
        if ($record !== null) {
            return route('lto.show', [
                'record' => $record,
                'section' => 'request',
                'rfp_id' => $rfp->id,
                ...$params,
            ]).$hash;
        }

        return route('rfp.show', [$rfp, ...$params]).($hash === '#section-request' ? '' : $hash);
    }

    public static function forTransfer(
        AreaTransferRequest $transfer,
        ?LtoRecord $preferredRecord = null,
        ?User $user = null,
        array $params = [],
        string $hash = '#section-transfer'
    ): string {
        $record = $preferredRecord ?? self::resolveRecordForTransfer($transfer);
        if ($record !== null) {
            return route('lto.show', [
                'record' => $record,
                'section' => 'transfer',
                'transfer_id' => $transfer->id,
                ...$params,
            ]).$hash;
        }

        return route('transfers.show', [$transfer, ...$params]).($hash === '#section-transfer' ? '' : $hash);
    }

    public static function forTransmittal(
        CustomerTransmittal $transmittal,
        ?LtoRecord $preferredRecord = null,
        ?User $user = null,
        array $params = [],
        string $hash = '#section-transmittal'
    ): string {
        $record = $preferredRecord ?? self::resolveRecordForTransmittal($transmittal, $user);
        if ($record !== null) {
            return route('lto.show', [
                'record' => $record,
                'section' => 'transmittal',
                'transmittal_id' => $transmittal->id,
                ...$params,
            ]).$hash;
        }

        return route('customer-transmittals.show', [$transmittal, ...$params]).($hash === '#section-transmittal' ? '' : $hash);
    }

    public static function resolveRecordForRfp(PaymentRequest $rfp, ?User $user = null): ?LtoRecord
    {
        if ($rfp->relationLoaded('items')) {
            $loaded = $rfp->items->map->record->filter()->values();
            if ($loaded->isNotEmpty()) {
                return self::preferVisibleRecord($loaded->all(), $user);
            }
        }

        $recordIds = $rfp->items()
            ->whereNotNull('lto_record_id')
            ->orderBy('id')
            ->pluck('lto_record_id')
            ->unique()
            ->values()
            ->all();

        if ($recordIds === []) {
            return null;
        }

        if ($user !== null) {
            $visible = app(LtoRequestWorkflow::class)
                ->visibleRecords($user)
                ->whereIn('lto_records.id', $recordIds)
                ->first();
            if ($visible) {
                return $visible;
            }
        }

        return LtoRecord::query()->whereKey($recordIds[0])->first();
    }

    public static function resolveRecordForTransfer(AreaTransferRequest $transfer): ?LtoRecord
    {
        if ($transfer->relationLoaded('vehicle') && $transfer->vehicle !== null) {
            return $transfer->vehicle;
        }

        if ($transfer->lto_record_id !== null) {
            $vehicle = $transfer->vehicle()->first();
            if ($vehicle !== null) {
                return $vehicle;
            }
        }

        if ($transfer->payment_request_id !== null) {
            $rfp = $transfer->relationLoaded('paymentRequest')
                ? $transfer->paymentRequest
                : $transfer->paymentRequest()->with('records')->first();

            return $rfp?->records->first();
        }

        return null;
    }

    public static function resolveRecordForTransmittal(CustomerTransmittal $transmittal, ?User $user = null): ?LtoRecord
    {
        $records = $transmittal->linkedRecords();
        if ($records->isEmpty()) {
            return null;
        }

        return self::preferVisibleRecord($records->all(), $user);
    }

    /**
     * @param  array<int, LtoRecord>  $records
     */
    private static function preferVisibleRecord(array $records, ?User $user): ?LtoRecord
    {
        if ($records === []) {
            return null;
        }

        if ($user !== null && count($records) > 1) {
            $ids = array_map(static fn (LtoRecord $r) => $r->id, $records);
            $visibleId = app(LtoRequestWorkflow::class)
                ->visibleRecords($user)
                ->whereIn('lto_records.id', $ids)
                ->value('lto_records.id');
            if ($visibleId !== null) {
                foreach ($records as $record) {
                    if ((int) $record->id === (int) $visibleId) {
                        return $record;
                    }
                }
            }
        }

        return $records[0];
    }
}
