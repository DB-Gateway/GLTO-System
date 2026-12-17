<?php

namespace App\Services;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RfpSeries
{
    public const TRANSACTION_ATTEMPTS = 5;

    public static function date(?string $date = null): CarbonImmutable
    {
        return $date ? CarbonImmutable::parse($date, 'Asia/Manila') : CarbonImmutable::now('Asia/Manila');
    }

    /** Canonical comparison key used for both lookups and DB UNIQUE indexing. */
    public static function canonicalCode(?string $code): ?string
    {
        $stripped = strtoupper(preg_replace('/\s+/', '', trim((string) ($code ?? ''))) ?? '');
        $canonical = preg_replace('/^RSC-/i', '', $stripped) ?? $stripped;

        return $canonical === '' ? null : substr($canonical, 0, 120);
    }

    public static function scopeKey(string $brand, string $area, ?string $date = null): string
    {
        $day = self::date($date);

        return 'series:'.strtoupper(RfpRates::brandCode($brand)).':'.RfpRates::areaCode($area).':'.$day->format('Y-m');
    }

    /** Acquire a row-level lock on the series scope without incrementing its counter. */
    public static function lockScope(string $brand, string $area, ?string $date = null): void
    {
        $scope = self::scopeKey($brand, $area, $date);
        DB::table('payment_request_sequences')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
        DB::table('payment_request_sequences')->where('scope', $scope)->lockForUpdate()->first();
    }

    /** Return whether a QueryException represents a duplicate/unique constraint collision. */
    public static function isDuplicateKeyException(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ($sqlState === '23000' && in_array($driverCode, [1062, 19, 1555, 2067], true)) {
            return true;
        }
        $msg = strtolower($exception->getMessage());

        return str_contains($msg, 'duplicate entry') || str_contains($msg, 'unique constraint failed');
    }

    public static function code(string $brand, string $area, ?string $date = null, bool $reserve = false): string
    {
        $day = self::date($date);
        $brandCode = RfpRates::brandCode($brand);
        $areaCode = RfpRates::areaCode($area);
        $prefix = "$brandCode $areaCode {$day->format('m')} ";
        $suffix = ' '.$day->format('y');
        $scope = self::scopeKey($brand, $area, $date);
        $initial = self::highestExistingSequence($prefix, $suffix, $areaCode, $day);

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

    /** Claim a custom or automatic code while serializing concurrent writers on its scope row. */
    public static function reserveCode(?string $requestedCode, string $brand, string $area, string $date): string
    {
        $code = trim((string) $requestedCode) !== '' ? self::validateCode($requestedCode, $brand, $area, $date) : null;
        $scope = self::scopeKey($brand, $area, $date);

        return DB::transaction(function () use ($code, $brand, $area, $date, $scope) {
            DB::table('payment_request_sequences')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
            $sequence = DB::table('payment_request_sequences')->where('scope', $scope)->lockForUpdate()->first();
            $candidate = $code ?? self::code($brand, $area, $date, reserve: false);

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
        }, self::TRANSACTION_ATTEMPTS);
    }

    public static function exists(string $code, ?int $excludeVehicleId = null, ?int $excludeRfpId = null, ?int $excludeTransferId = null): bool
    {
        return self::findDuplicate($code, $excludeVehicleId, $excludeRfpId, $excludeTransferId) !== null;
    }

    public static function findDuplicate(string $code, ?int $excludeVehicleId = null, ?int $excludeRfpId = null, ?int $excludeTransferId = null): ?array
    {
        $canonicalCode = self::canonicalCode($code);
        if ($canonicalCode === null) {
            return null;
        }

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

        $rfp = PaymentRequest::query()
            ->where(function ($q) use ($canonicalCode, $comparisonKeys) {
                $q->where('request_series_code_canonical', $canonicalCode)
                    ->orWhereIn(DB::raw(self::comparisonSql()), $comparisonKeys);
            })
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

        $maxSeq = self::highestExistingSequence($prefix, $suffix, $areaCode, $day, $excludeVehicleId, $excludeRfpId, $excludeTransferId);
        $seq = $maxSeq + 1;
        do {
            $candidate = $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT).$suffix;
            $seq++;
        } while (self::exists($candidate, $excludeVehicleId, $excludeRfpId, $excludeTransferId));

        return $candidate;
    }

    /** Generate (and optionally reserve under lock) a unique monthly RFP number. */
    public static function number(?string $date = null, bool $reserve = true): string
    {
        $day = self::date($date);
        $prefix = 'RFP-'.$day->format('Y-m').'-';
        $scope = 'number:'.$day->format('Y-m');

        if (! $reserve) {
            $initial = self::highestExistingRfpNumber($prefix);
            $seq = max((int) DB::table('payment_request_sequences')->where('scope', $scope)->value('value'), $initial) + 1;

            return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        return DB::transaction(function () use ($prefix, $scope) {
            DB::table('payment_request_sequences')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
            $sequence = DB::table('payment_request_sequences')->where('scope', $scope)->lockForUpdate()->first();
            $initial = self::highestExistingRfpNumber($prefix);
            $next = max((int) $sequence->value, $initial) + 1;
            $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);

            while (PaymentRequest::where('rfp_number', $candidate)->exists()) {
                $next++;
                $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            }

            DB::table('payment_request_sequences')->where('scope', $scope)->update(['value' => $next]);

            return $candidate;
        }, self::TRANSACTION_ATTEMPTS);
    }

    private static function highestExistingRfpNumber(string $prefix): int
    {
        $initial = 0;
        foreach (PaymentRequest::where('rfp_number', 'like', $prefix.'%')->pluck('rfp_number') as $existing) {
            if (preg_match('/-(\d+)$/', (string) $existing, $match)) {
                $initial = max($initial, (int) $match[1]);
            }
        }

        return $initial;
    }

    private static function highestExistingSequence(
        string $prefix,
        string $suffix,
        string $areaCode,
        CarbonImmutable $day,
        ?int $excludeVehicleId = null,
        ?int $excludeRfpId = null,
        ?int $excludeTransferId = null,
    ): int {
        $initial = 0;
        $matchPattern = '%'.$areaCode.$day->format('m').'%'.$day->format('y');
        $existingCodes = PaymentRequest::whereRaw(self::comparisonSql().' LIKE ?', [$matchPattern])
            ->when($excludeRfpId, fn ($q) => $q->where('id', '!=', $excludeRfpId))
            ->pluck('request_series_code')
            ->concat(
                LtoRecord::whereRaw(self::comparisonSql().' LIKE ?', [$matchPattern])
                    ->when($excludeVehicleId, fn ($q) => $q->where('id', '!=', $excludeVehicleId))
                    ->pluck('request_series_code')
            )
            ->concat(
                AreaTransferRequest::whereRaw(self::comparisonSql().' LIKE ?', [$matchPattern])
                    ->where('status', AreaTransferRequest::STATUS_AWAITING_APPROVAL)
                    ->when($excludeTransferId, fn ($q) => $q->where('id', '!=', $excludeTransferId))
                    ->pluck('request_series_code')
            );
        foreach ($existingCodes as $existing) {
            if (preg_match('/^(?:RSC-)?'.preg_quote($prefix, '/').'(\d+)'.preg_quote($suffix, '/').'$/i', self::normalizeCode((string) $existing), $match)) {
                $initial = max($initial, (int) $match[1]);
            }
        }

        return $initial;
    }

    private static function normalizeCode(string $code): string
    {
        return trim(preg_replace('/\s+/', ' ', $code) ?? '');
    }

    /** SQLite and MySQL/MariaDB safe UTF-8 whitespace-stripping uppercase expression. */
    private static function comparisonSql(): string
    {
        $driver = DB::getDriverName();
        $isMySql = in_array($driver, ['mysql', 'mariadb'], true);
        $expression = 'request_series_code';
        $chars = $isMySql
            ? ["' '", 'CHAR(9 USING utf8mb4)', 'CHAR(10 USING utf8mb4)', 'CHAR(11 USING utf8mb4)', 'CHAR(12 USING utf8mb4)', 'CHAR(13 USING utf8mb4)']
            : ["' '", 'CHAR(9)', 'CHAR(10)', 'CHAR(11)', 'CHAR(12)', 'CHAR(13)'];
        foreach ($chars as $whitespace) {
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
        }, self::TRANSACTION_ATTEMPTS);
    }
}
