<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RfpSeries
{
    public static function date(?string $date = null): CarbonImmutable
    {
        return $date ? CarbonImmutable::parse($date, 'Asia/Manila') : CarbonImmutable::now('Asia/Manila');
    }

    public static function code(string $brand, string $area, ?string $date = null, bool $reserve = false): string
    {
        $day = self::date($date);
        $brandCode = RfpRates::brandCode($brand);
        $areaCode = RfpRates::areaCode($area);
        $prefix = "$brandCode $areaCode {$day->format('m')} ";
        $suffix = ' '.$day->format('y');
        $scope = 'series:'.strtoupper($brandCode).":$areaCode:".$day->format('Y-m');
        $initial = 0;
        $matchPattern = '%'.$areaCode.$day->format('m').'%'.$day->format('y');
        $existingCodes = PaymentRequest::whereRaw(self::comparisonSql().' LIKE ?', [$matchPattern])->pluck('request_series_code')
            ->concat(LtoRecord::whereRaw(self::comparisonSql().' LIKE ?', [$matchPattern])->pluck('request_series_code'))
            ->concat(AreaTransferRequest::whereRaw(self::comparisonSql().' LIKE ?', [$matchPattern])->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)->pluck('request_series_code'));
        foreach ($existingCodes as $existing) {
            if (preg_match('/^(?:RSC-)?'.preg_quote($prefix, '/').'(\d+)'.preg_quote($suffix, '/').'$/i', self::normalizeCode($existing), $match)) {
                $initial = max($initial, (int) $match[1]);
            }
        }

        $next = self::next($scope, $initial, $reserve);

        return $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT).$suffix;
    }

    /** Validate an editable series without allocating or reserving a sequence. */
    public static function validateCode(string $code, string $brand, string $area, string $date): string
    {
        $day = self::date($date);
        $prefix = RfpRates::brandCode($brand).' '.RfpRates::areaCode($area).' '.$day->format('m').' ';
        $suffix = ' '.$day->format('y');
        $normalized = self::normalizeCode($code);

        if (! preg_match('/^'.preg_quote($prefix, '/').'(\d{3,})'.preg_quote($suffix, '/').'$/iD', $normalized, $matches)) {
            throw ValidationException::withMessages([
                'request_series_code' => 'Use the format '.$prefix.'001'.$suffix.'. The brand, area, month and year must match this request.',
            ]);
        }

        $sequence = ltrim($matches[1], '0');
        $limit = (string) (PHP_INT_MAX - 1);
        if ($sequence === '' || strlen($sequence) > strlen($limit)
            || (strlen($sequence) === strlen($limit) && strcmp($sequence, $limit) > 0)) {
            throw ValidationException::withMessages([
                'request_series_code' => 'The request series number must be a positive number within the supported range.',
            ]);
        }

        return $prefix.str_pad($sequence, 3, '0', STR_PAD_LEFT).$suffix;
    }

    /** Claim a custom or automatic code while serializing writes in its series scope. */
    public static function reserveCode(?string $requestedCode, string $brand, string $area, string $date): string
    {
        $code = trim((string) $requestedCode) !== '' ? self::validateCode($requestedCode, $brand, $area, $date) : null;
        $day = self::date($date);
        $scope = 'series:'.strtoupper(RfpRates::brandCode($brand)).':'.RfpRates::areaCode($area).':'.$day->format('Y-m');

        return DB::transaction(function () use ($code, $brand, $area, $date, $scope) {
            DB::table('payment_request_sequences')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
            $sequence = DB::table('payment_request_sequences')->where('scope', $scope)->lockForUpdate()->first();
            $candidate = $code ?? self::code($brand, $area, $date);

            while (self::exists($candidate)) {
                if ($code === null) {
                    $candidate = preg_replace_callback('/ (\d+)( \d{2})$/D', fn ($parts) => ' '.str_pad((string) ((int) $parts[1] + 1), 3, '0', STR_PAD_LEFT).$parts[2], $candidate);

                    continue;
                }

                throw ValidationException::withMessages([
                    'request_series_code' => 'This request series code is already in use. Choose another series number.',
                ]);
            }

            preg_match('/ (\d+) \d{2}$/D', $candidate, $parts);
            $claimedSequence = (int) $parts[1];
            DB::table('payment_request_sequences')->where('scope', $scope)->update([
                'value' => max((int) $sequence->value, $claimedSequence),
            ]);

            return $candidate;
        });
    }

    public static function exists(string $code, ?int $excludeVehicleId = null, ?int $excludeRfpId = null, ?int $excludeTransferId = null): bool
    {
        return self::findDuplicate($code, $excludeVehicleId, $excludeRfpId, $excludeTransferId) !== null;
    }

    public static function findDuplicate(string $code, ?int $excludeVehicleId = null, ?int $excludeRfpId = null, ?int $excludeTransferId = null): ?array
    {
        $normalizedCode = strtoupper(preg_replace('/\s+/', '', $code));
        if ($normalizedCode === '') {
            return null;
        }

        $canonicalCode = preg_replace('/^RSC-/', '', $normalizedCode);
        $comparisonKeys = [$canonicalCode, 'RSC-'.$canonicalCode];
        $vehicle = LtoRecord::whereIn(DB::raw(self::comparisonSql()), $comparisonKeys)
            ->when($excludeVehicleId, fn ($q) => $q->where('id', '!=', $excludeVehicleId))
            ->first(['id', 'cs_no', 'brand', 'model', 'region']);

        if ($vehicle) {
            $area = RfpRates::canonicalArea($vehicle->region ?? 'NCR');

            return [
                'type' => 'vehicle',
                'id' => $vehicle->id,
                'area' => $area,
                'reference' => $vehicle->cs_no,
                'description' => "Vehicle CS No. {$vehicle->cs_no} ({$vehicle->brand} {$vehicle->model}) in {$area}",
            ];
        }

        $rfp = PaymentRequest::whereIn(DB::raw(self::comparisonSql()), $comparisonKeys)
            ->when($excludeRfpId, fn ($q) => $q->where('id', '!=', $excludeRfpId))
            ->first(['id', 'rfp_number', 'from_region', 'brand']);

        if ($rfp) {
            $area = RfpRates::canonicalArea($rfp->from_region ?? 'NCR');

            return [
                'type' => 'payment_request',
                'id' => $rfp->id,
                'area' => $area,
                'reference' => $rfp->rfp_number,
                'description' => "Payment Request {$rfp->rfp_number} ({$rfp->brand}) in {$area}",
            ];
        }

        $awaitingTransfer = AreaTransferRequest::whereIn(DB::raw(self::comparisonSql()), $comparisonKeys)
            ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
            ->when($excludeTransferId, fn ($q) => $q->where('id', '!=', $excludeTransferId))
            ->first(['id', 'to_area', 'from_area']);

        if ($awaitingTransfer) {
            return [
                'type' => 'transfer_request',
                'id' => $awaitingTransfer->id,
                'area' => $awaitingTransfer->to_area,
                'reference' => "#{$awaitingTransfer->id}",
                'description' => "Transfer awaiting approval #{$awaitingTransfer->id} to {$awaitingTransfer->to_area}",
            ];
        }

        return null;
    }

    public static function nextAvailable(string $brand, string $area, ?string $date = null, ?int $excludeVehicleId = null, ?int $excludeRfpId = null, ?int $excludeTransferId = null): string
    {
        $day = self::date($date);
        $brandCode = RfpRates::brandCode($brand);
        $areaCode = RfpRates::areaCode($area);
        $prefix = "$brandCode $areaCode {$day->format('m')} ";
        $suffix = ' '.$day->format('y');

        $candidate = self::code($brand, $area, $date, reserve: false);
        if (! self::exists($candidate, $excludeVehicleId, $excludeRfpId, $excludeTransferId)) {
            return $candidate;
        }

        $maxSeq = 0;
        $existingCodes = PaymentRequest::where('request_series_code', 'like', "% $areaCode {$day->format('m')} %{$suffix}")
            ->when($excludeRfpId, fn ($q) => $q->where('id', '!=', $excludeRfpId))
            ->pluck('request_series_code')
            ->concat(
                LtoRecord::where('request_series_code', 'like', "% $areaCode {$day->format('m')} %{$suffix}")
                    ->when($excludeVehicleId, fn ($q) => $q->where('id', '!=', $excludeVehicleId))
                    ->pluck('request_series_code')
            )
            ->concat(
                AreaTransferRequest::where('request_series_code', 'like', "% $areaCode {$day->format('m')} %{$suffix}")
                    ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                    ->when($excludeTransferId, fn ($q) => $q->where('id', '!=', $excludeTransferId))
                    ->pluck('request_series_code')
            );

        foreach ($existingCodes as $existing) {
            if (preg_match('/^(?:RSC-)?'.preg_quote($prefix, '/').'(\d+)'.preg_quote($suffix, '/').'$/i', (string) $existing, $match)) {
                $maxSeq = max($maxSeq, (int) $match[1]);
            }
        }

        $seq = $maxSeq + 1;
        do {
            $candidate = $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT).$suffix;
            $seq++;
        } while (self::exists($candidate, $excludeVehicleId, $excludeRfpId, $excludeTransferId));

        return $candidate;
    }

    public static function number(?string $date = null, bool $reserve = true): string
    {
        $day = self::date($date);
        $prefix = 'RFP-'.$day->format('Y-m').'-';
        $initial = 0;
        foreach (PaymentRequest::where('rfp_number', 'like', $prefix.'%')->pluck('rfp_number') as $existing) {
            if (preg_match('/-(\d+)$/', $existing, $match)) {
                $initial = max($initial, (int) $match[1]);
            }
        }

        return $prefix.str_pad((string) self::next('number:'.$day->format('Y-m'), $initial, $reserve), 4, '0', STR_PAD_LEFT);
    }

    private static function normalizeCode(string $code): string
    {
        return trim(preg_replace('/\s+/', ' ', $code));
    }

    /** SQLite and MySQL both support these character and string functions. */
    private static function comparisonSql(): string
    {
        $expression = 'request_series_code';
        foreach (["' '", 'CHAR(9)', 'CHAR(10)', 'CHAR(11)', 'CHAR(12)', 'CHAR(13)'] as $whitespace) {
            $expression = "REPLACE($expression, $whitespace, '')";
        }

        return 'UPPER('.$expression.')';
    }

    private static function next(string $scope, int $initial, bool $reserve): int
    {
        if (! $reserve) {
            return max((int) DB::table('payment_request_sequences')->where('scope', $scope)->value('value'), $initial) + 1;
        }

        return DB::transaction(function () use ($scope, $initial) {
            DB::table('payment_request_sequences')->insertOrIgnore(['scope' => $scope, 'value' => $initial]);
            $sequence = DB::table('payment_request_sequences')->where('scope', $scope)->lockForUpdate()->first();
            $next = max((int) $sequence->value, $initial) + 1;
            DB::table('payment_request_sequences')->where('scope', $scope)->update(['value' => $next]);

            return $next;
        });
    }
}
