<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;

/** Each provider has its own three registration charges for a model and area. */
class ThirdPartyFeeSchedule
{
    public static function key(string $payee): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $payee)));
    }

    public static function forReference(ModelFeeReference $reference, ?string $payee = null, ?array $preset = null, ?string $primary = null): array
    {
        $area = RfpRates::canonicalArea($reference->region);
        $preset ??= RfpRates::presetFor($area, $reference->brand);
        $primary ??= trim((string) ($reference->third_party_payee ?: ($preset['third_party_payee'] ?? '')))
            ?: RfpRates::thirdPartyPayeeFor($area, $reference->brand);
        $payee = trim((string) ($payee ?: $primary));
        $stored = ($reference->third_party_schedules ?? [])[self::key($payee)] ?? null;
        $legacy = self::key($payee) === self::key($primary) && $reference->use_third_party_model_fees;

        return [
            'payee' => $payee,
            'lto_fee' => round((float) ($stored['lto_fee'] ?? ($legacy ? ($reference->third_party_lto_fee ?? $reference->lto_fee) : $reference->lto_fee)), 2),
            'service_fee' => round((float) ($stored['service_fee'] ?? ($legacy ? $reference->service_fee : ($preset['service_fee'] ?? 0))), 2),
            'convenience_fee' => round((float) ($stored['convenience_fee'] ?? ($legacy ? ($reference->third_party_convenience_fee ?? $reference->convenience_fee) : ($preset['convenience_fee'] ?? 60))), 2),
        ];
    }

    public static function forVehicle(LtoRecord $record, ?string $payee = null): array
    {
        $reference = app(VehicleFeeCatalog::class)->resolve($record->brand, $record->model, $record->region);
        $area = RfpRates::canonicalArea($record->region);
        if (! $reference || RfpRates::canonicalArea($reference->region) !== $area) {
            $reference = new ModelFeeReference([
                'brand' => $record->brand, 'model' => $reference?->model ?? $record->model, 'region' => $area,
                'lto_fee' => RfpRates::ltoFeeForVehicle($record->brand, $record->model, $area),
            ]);
        }

        return self::forReference($reference, $payee);
    }

    public static function save(ModelFeeReference $reference, string $payee, array $values): void
    {
        $schedule = self::forReference($reference, $payee);
        foreach (['lto_fee', 'service_fee', 'convenience_fee'] as $field) {
            if (array_key_exists($field, $values)) {
                $schedule[$field] = round((float) $values[$field], 2);
            }
        }
        $schedules = $reference->third_party_schedules ?? [];
        $schedules[self::key($payee)] = $schedule;
        $reference->third_party_schedules = $schedules;
        $primary = RfpRates::thirdPartyPayeeFor($reference->region, $reference->brand, $reference->model);
        if (self::key($payee) === self::key($primary)) {
            $reference->fill([
                'third_party_lto_fee' => $schedule['lto_fee'],
                'third_party_pnp_fee' => 0.0,
                'service_fee' => $schedule['service_fee'],
                'third_party_convenience_fee' => $schedule['convenience_fee'],
                'convenience_fee' => $schedule['convenience_fee'],
                'use_third_party_model_fees' => true,
            ]);
        }
        $reference->save();
    }
}
