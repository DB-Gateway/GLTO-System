<?php

namespace App\Support;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use Illuminate\Support\Collection;

/** Shared classification and aggregation of per-vehicle other request types (amounts + details). */
class VehicleOtherRequestDetails
{
    public const BUCKET_PLATE_ENDING = 'plate_ending_details';

    public const BUCKET_SPECIAL_PLATE = 'special_plate_details';

    public const BUCKET_BALANCE_PLATE = 'balance_plate_details';

    public const BUCKET_PENALTY = 'penalty_details';

    public const BUCKET_OTHER = 'other_details';

    public const TABLE_COLUMNS = [
        self::BUCKET_PLATE_ENDING => ['label' => 'PLATE ENDING', 'type' => 'other_request', 'sortable' => false],
        self::BUCKET_SPECIAL_PLATE => ['label' => 'SPECIAL PLATE', 'type' => 'other_request', 'sortable' => false],
        self::BUCKET_BALANCE_PLATE => ['label' => 'BALANCE PLATE', 'type' => 'other_request', 'sortable' => false],
        self::BUCKET_PENALTY => ['label' => 'PENALTY', 'type' => 'other_request', 'sortable' => false],
    ];

    public static function isOtherRequestColumn(string $field): bool
    {
        return isset(self::TABLE_COLUMNS[$field]);
    }

    public static function classifyType(?string $rawType): string
    {
        $type = trim((string) $rawType);

        return match ($type) {
            'Regular Plate Request', 'Plate Ending' => self::BUCKET_PLATE_ENDING,
            'Special Plate Request' => self::BUCKET_SPECIAL_PLATE,
            'Balance Plate' => self::BUCKET_BALANCE_PLATE,
            'Penalty', 'Penalty Fees', 'Fees & Penalties' => self::BUCKET_PENALTY,
            default => self::BUCKET_OTHER,
        };
    }

    public static function displayTypeLabel(?string $rawType): string
    {
        $type = trim((string) $rawType);

        return match ($type) {
            'Regular Plate Request', 'Plate Ending' => 'Plate Ending',
            'Special Plate Request' => 'Special Plate',
            'Balance Plate' => 'Balance Plate',
            'Penalty', 'Penalty Fees' => 'Penalty',
            'Fees & Penalties' => 'Fees & Penalties',
            default => $type !== '' ? $type : 'Other Request',
        };
    }

    /**
     * Collect all active (non-Cancelled, non-Rejected) other-request entries per column bucket for a vehicle.
     *
     * @return array<string, array{entries: array<int, array{amount: float, detail: string, label: string, source: string, series: string}>, total: float}>
     */
    public static function forRecord(LtoRecord $record): array
    {
        $buckets = [];
        foreach (array_keys(self::TABLE_COLUMNS) as $key) {
            $buckets[$key] = ['entries' => [], 'total' => 0.0];
        }

        $items = $record->relationLoaded('paymentRequestItems')
            ? $record->paymentRequestItems
            : $record->paymentRequestItems()->with('paymentRequest:id,request_type,status,request_series_code')->get();

        $sortedItems = $items->sortBy('id')->values();
        $excludedStatuses = ['CANCELLED', 'REJECTED'];

        foreach ($sortedItems as $item) {
            $rfp = $item->paymentRequest;
            if (! $rfp) {
                continue;
            }
            $status = strtoupper(trim((string) $rfp->status));
            if (in_array($status, $excludedStatuses, true)) {
                continue;
            }
            $series = trim((string) ($rfp->request_series_code ?? ''));

            if ($rfp->request_type === 'LTO Registration Fees') {
                $snapshot = is_array($item->unit_snapshot) ? $item->unit_snapshot : [];
                $additionalFees = is_array($snapshot['additional_fees'] ?? null) ? $snapshot['additional_fees'] : [];
                foreach ($additionalFees as $fee) {
                    if (! is_array($fee)) {
                        continue;
                    }
                    $rawType = trim((string) ($fee['item_name'] ?? $fee['short_type'] ?? ''));
                    if ($rawType === '') {
                        continue;
                    }
                    $bucket = self::classifyType($rawType);
                    if (! isset($buckets[$bucket])) {
                        $bucket = self::BUCKET_PENALTY;
                    }
                    $amount = round((float) ($fee['amount'] ?? 0), 2);
                    $detail = self::extractDetail($rawType, $fee['plate_number'] ?? null, $fee['item_description'] ?? null);
                    if ($amount <= 0 && $detail === '') {
                        continue;
                    }
                    $buckets[$bucket]['entries'][] = [
                        'amount' => $amount,
                        'detail' => $detail,
                        'label' => self::displayTypeLabel($rawType),
                        'source' => 'registration',
                        'series' => $series,
                    ];
                    $buckets[$bucket]['total'] = round($buckets[$bucket]['total'] + $amount, 2);
                }
            } elseif ($rfp->request_type === 'LTO Fees - Short Payment') {
                $desc = trim((string) ($item->item_description ?? ''));
                if (preg_match('/^\s*Unpaid Registration Fee\s*:/i', $desc)) {
                    continue;
                }
                $rawType = trim((string) ($item->short_type ?? ''));
                $bucket = self::classifyType($rawType);
                if (! isset($buckets[$bucket])) {
                    $bucket = self::BUCKET_PENALTY;
                }
                $amount = round((float) ($item->amount ?? 0), 2);
                $detail = self::extractDetail($rawType, $item->plate_number, $item->item_description);
                if ($amount <= 0 && $detail === '') {
                    continue;
                }
                $buckets[$bucket]['entries'][] = [
                    'amount' => $amount,
                    'detail' => $detail,
                    'label' => self::displayTypeLabel($rawType),
                    'source' => 'short_payment',
                    'series' => $series,
                ];
                $buckets[$bucket]['total'] = round($buckets[$bucket]['total'] + $amount, 2);
            }
        }

        // Fallback to legacy summary columns if no RFP line item recorded Plate Ending.
        if ($buckets[self::BUCKET_PLATE_ENDING]['entries'] === []) {
            $ending = trim((string) ($record->plate_ending_request ?? ''));
            $endingFee = round((float) ($record->plate_ending_fee ?? 0), 2);
            if ($ending !== '' || ($endingFee > 0 && $buckets[self::BUCKET_SPECIAL_PLATE]['entries'] === [])) {
                $buckets[self::BUCKET_PLATE_ENDING]['entries'][] = [
                    'amount' => $endingFee,
                    'detail' => $ending !== '' ? $ending : '',
                    'label' => 'Plate Ending',
                    'source' => 'record',
                    'series' => '',
                ];
                $buckets[self::BUCKET_PLATE_ENDING]['total'] = $endingFee;
            }
        }

        return $buckets;
    }

    public static function extractDetail(string $rawType, mixed $plateNumber, mixed $itemDescription): string
    {
        $plate = trim((string) ($plateNumber ?? ''));
        $desc = trim((string) ($itemDescription ?? ''));

        if (in_array($rawType, ['Regular Plate Request', 'Special Plate Request', 'Plate Ending'], true)) {
            if ($plate !== '') {
                return $plate;
            }
        }

        if ($desc !== '' && strcasecmp($desc, $rawType) !== 0 && strcasecmp($desc, self::displayTypeLabel($rawType)) !== 0) {
            return $desc;
        }

        return $plate;
    }

    /**
     * Group Short Payment RFP items into 1-row-per-vehicle schedule entries matching Registration columns 1-to-1.
     *
     * @return Collection<int, array{
     *     unit: object,
     *     lto_record_id: ?int,
     *     plate_request: float,
     *     balance_plate: float,
     *     penalty: float,
     *     other: float,
     *     total: float
     * }>
     */
    public static function shortPaymentScheduleRows(PaymentRequest $rfp): Collection
    {
        $grouped = [];

        foreach ($rfp->items->values() as $index => $item) {
            $key = $item->lto_record_id !== null ? 'rec:'.$item->lto_record_id : 'item:'.$index;
            $snapshot = is_array($item->unit_snapshot) ? $item->unit_snapshot : [];
            $record = $item->record;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'unit' => (object) [
                        'branch' => $snapshot['branch'] ?? $record?->branch ?? '',
                        'customer' => $snapshot['customer'] ?? $record?->customer ?? '',
                        'cs_no' => $snapshot['cs_no'] ?? $record?->cs_no ?? '',
                        'engine_no' => $snapshot['engine_no'] ?? $record?->engine_no ?? '',
                        'chassis_no' => $snapshot['chassis_no'] ?? $record?->chassis_no ?? '',
                        'model' => $snapshot['model'] ?? $record?->model ?? '',
                    ],
                    'lto_record_id' => $item->lto_record_id,
                    'plate_request' => 0.0,
                    'balance_plate' => 0.0,
                    'penalty' => 0.0,
                    'other' => 0.0,
                    'total' => 0.0,
                ];
            } else {
                // Fill any blank identity fields from live record/subsequent item snapshot
                foreach (['branch', 'customer', 'cs_no', 'engine_no', 'chassis_no', 'model'] as $field) {
                    if (trim((string) ($grouped[$key]['unit']->{$field} ?? '')) === '') {
                        $grouped[$key]['unit']->{$field} = $snapshot[$field] ?? $record?->{$field} ?? '';
                    }
                }
            }

            $amount = round((float) ($item->amount ?? 0), 2);
            $type = trim((string) ($item->short_type ?? ''));

            if (in_array($type, ['Regular Plate Request', 'Special Plate Request', 'Plate Ending'], true)) {
                $grouped[$key]['plate_request'] = round($grouped[$key]['plate_request'] + $amount, 2);
            } elseif ($type === 'Balance Plate') {
                $grouped[$key]['balance_plate'] = round($grouped[$key]['balance_plate'] + $amount, 2);
            } elseif (in_array($type, ['Penalty', 'Penalty Fees', 'Fees & Penalties'], true)) {
                $grouped[$key]['penalty'] = round($grouped[$key]['penalty'] + $amount, 2);
            } else {
                $grouped[$key]['other'] = round($grouped[$key]['other'] + $amount, 2);
            }

            $grouped[$key]['total'] = round($grouped[$key]['total'] + $amount, 2);
        }

        return collect(array_values($grouped))
            ->filter(fn (array $row): bool => (float) ($row['total'] ?? 0) > 0)
            ->values();
    }
}
