<?php

namespace App\Services;

use App\Models\ExcludedFeeModel;
use App\Models\ModelFeeReference;
use App\Support\VehicleBrands;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VehicleLtoCosting
{
    public const SOURCE = 'Frebies Costing (All Brands) 2026 (lto).xlsx';

    /** Only the current costing tables are included; Honda's separate 2024 table is excluded. */
    public static function rows(): array
    {
        static $rows;
        if ($rows !== null) {
            return $rows;
        }

        $path = __DIR__.'/../../database/data/vehicle_lto_costing_2026.csv';
        $cacheKey = 'glps:vehicle_lto_costing_rows:'.(@filemtime($path) ?: 0);
        try {
            if (\Illuminate\Container\Container::getInstance()->bound('cache')) {
                $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $rows = $cached;
                }
            }
        } catch (\Throwable) {
        }

        $handle = fopen($path, 'r');
        $headings = fgetcsv($handle, escape: '');
        $rows = [];
        try {
            while (($values = fgetcsv($handle, escape: '')) !== false) {
                $row = array_combine($headings, $values);
                foreach ([...RfpRates::FEE_FIELDS, 'total_fee'] as $field) {
                    if (array_key_exists($field, $row)) {
                        $row[$field] = $row[$field] !== '' ? (float) $row[$field] : null;
                    } elseif (in_array($field, ['pnp_sop', 'lto_sop'], true)) {
                        $row[$field] = null;
                    } else {
                        $row[$field] = ($row['lto_fee'] ?? '') !== '' ? 0.0 : null;
                    }
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        try {
            if (\Illuminate\Container\Container::getInstance()->bound('cache')) {
                \Illuminate\Support\Facades\Cache::put($cacheKey, $rows, 3600);
            }
        } catch (\Throwable) {
        }

        return $rows;
    }

    public static function missingPrices(): array
    {
        return array_values(array_filter(self::rows(), fn ($row) => $row['lto_fee'] === null));
    }

    /** Match within the brand and keep explicit hybrid, PHEV and EV distinctions. */
    public static function match(?string $brand, ?string $model): ?array
    {
        $brand = VehicleBrands::normalize($brand);
        $plainModel = self::normalizeModel($brand, (string) $model, compact: false);
        $model = self::normalizeModel($brand, (string) $model);
        if ($brand === '' || $model === '') {
            return null;
        }

        $matches = [];
        foreach (self::rows() as $row) {
            if ($row['brand'] !== $brand) {
                continue;
            }
            $sourceModel = self::normalizeModel($brand, $row['model']);
            if ($model === $sourceModel || $model === self::normalizeModel($brand, $row['source_model'])) {
                return $row;
            }
            [$family, $powertrain, $required] = self::family($row, $sourceModel);
            $prefix = implode('[^A-Z0-9]*', str_split($family));
            if (! preg_match('/^'.$prefix.'(?!\d)/', $plainModel)) {
                continue;
            }
            if ($powertrain !== null && self::powertrain($model) !== $powertrain) {
                continue;
            }
            if ($required !== null && ! str_contains($model, $required)) {
                continue;
            }
            $matches[] = ['score' => strlen($family) + ($powertrain !== null ? 20 : 0) + ($required !== null ? 20 : 0), 'row' => $row];
        }
        usort($matches, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $matches[0]['row'] ?? null;
    }

    public static function fee(?string $brand, ?string $model): ?float
    {
        return self::match($brand, $model)['lto_fee'] ?? null;
    }

    public static function hasNorthLuzonSchedule(array $row): bool
    {
        return in_array($row['brand'], ['MG', 'GEELY'], true) && $row['lto_fee'] !== null;
    }

    /** The North Luzon notes are Geely!D18 and MG!C23: LTO + 1499 + 60. */
    public static function values(array $row, string $region = 'NCR'): array
    {
        $fields = ['lto_fee', 'pnp_fee', 'misc_fee', 'convenience_fee', 'service_fee'];
        if (array_key_exists('pnp_sop', $row) && $row['pnp_sop'] !== null) {
            $fields[] = 'pnp_sop';
        }
        if (array_key_exists('lto_sop', $row) && $row['lto_sop'] !== null) {
            $fields[] = 'lto_sop';
        }
        $fees = array_intersect_key($row, array_flip($fields));
        if (self::hasNorthLuzonSchedule($row) && RfpRates::canonicalArea($region) === 'NORTH LUZON') {
            $fees = [...$fees, 'pnp_fee' => 0.0, 'misc_fee' => 0.0, 'convenience_fee' => 60.0, 'service_fee' => 1499.0];
        }

        $conv = (float) ($fees['convenience_fee'] ?? 60.0);

        return [...$fees, 'lto_convenience_fee' => $conv, 'use_model_fees' => true];
    }

    public static function sourceRange(array $row, string $region = 'NCR'): string
    {
        $range = $row['sheet'].'!B'.$row['row'].':'.($row['sheet'] === 'Honda' ? 'E' : 'F').$row['row'];
        if (self::hasNorthLuzonSchedule($row) && RfpRates::canonicalArea($region) === 'NORTH LUZON') {
            $range .= ' + '.($row['sheet'] === 'MG' ? 'MG!C23' : 'Geely!D18');
        }

        return $range;
    }

    private static function normalizeModel(string $brand, string $model, bool $compact = true): string
    {
        $model = strtoupper(trim($model));
        if ($brand !== 'OMODA & JAECOO') {
            $model = preg_replace('/^'.preg_quote($brand, '/').'\s*/', '', $model);
        }
        $model = preg_replace('/\bSTA\.?\s*FE\b/', 'SANTA FE', $model);
        $model = str_replace(['CALIGRAPHY', 'IONIC'], ['CALLIGRAPHY', 'IONIQ'], $model);

        return $compact ? preg_replace('/[^A-Z0-9]/', '', $model) : trim($model);
    }

    private static function powertrain(string $model): string
    {
        if (str_contains($model, 'PHEV')) {
            return 'phev';
        }
        if (str_contains($model, 'HYBRID') || str_contains($model, 'HEV')) {
            return 'hybrid';
        }
        if (str_contains($model, 'EV') && ! str_contains($model, 'REEV')) {
            return 'ev';
        }

        return 'gas';
    }

    private static function family(array $row, string $default): array
    {
        return match ($row['sheet'].'!'.$row['row']) {
            'Honda!7' => ['BRV15S', 'gas', null],
            'Honda!8' => ['HRV', 'gas', null],
            'Honda!9' => ['HRV', 'hybrid', null],
            'Honda!10' => ['CIVIC', 'gas', 'RS'],
            'Honda!11' => ['CIVIC', 'hybrid', 'RS'],
            'Honda!12' => ['CRV', 'gas', null],
            'Honda!13' => ['CRV', 'hybrid', null],
            'Honda!14' => ['PRELUDE', 'hybrid', null],
            'MG!7' => ['ZS', 'gas', null],
            'MG!8' => ['ZS', 'hybrid', null],
            'MG!11' => ['G50', 'gas', null],
            'MG!12' => ['HS', 'phev', null],
            'MG!13' => ['HS', 'hybrid', null],
            'MG!14' => ['S5', 'ev', null],
            'MG!15' => ['G50', 'phev', null],
            'MG!16' => ['RX9', 'phev', null],
            'MG!17' => ['4URBAN', 'ev', null],
            'Kia!6' => ['SPORTAGE', 'hybrid', null],
            'Kia!7' => ['SORENTO', 'hybrid', null],
            'Kia!8' => ['CARNIVAL', 'hybrid', null],
            'Hyundai!7' => ['SANTAFE', 'gas', null],
            'Hyundai!9' => ['SANTAFE16T', 'hybrid', 'CALLIGRAPHY'],
            'Hyundai!17' => ['IONIQ', null, null],
            'Hyundai!18' => ['IONIQ6', 'ev', null],
            'Hyundai!19' => ['IONIQ5', 'ev', 'AWD'],
            'Hyundai!20' => ['IONIQ6', 'ev', 'GLS'],
            'Suzuki!11' => ['ERTIGA', 'hybrid', null],
            'Changan!9' => ['UNI', null, null],
            'BAIC!7' => ['B60', 'hybrid', null],
            default => [$default, null, null],
        };
    }

    /** Plan first so a preview and the actual transaction use identical matching. */
    public static function plan(bool $overwrite = false): array
    {
        $changes = [];
        $existing = ModelFeeReference::query()->get();
        $keys = [];
        if (! $overwrite && Schema::hasTable('excluded_fee_models')) {
            foreach (ExcludedFeeModel::query()->get(['brand', 'model', 'region']) as $excluded) {
                $normalizedBrand = VehicleBrands::normalize($excluded->brand);
                $excludedKey = $normalizedBrand.'|'.self::normalizeModel($normalizedBrand, $excluded->model).'|'.RfpRates::canonicalArea($excluded->region);
                $keys[$excludedKey] = true;
            }
        }
        foreach ($existing as $fee) {
            $key = VehicleBrands::normalize($fee->brand).'|'.self::normalizeModel(VehicleBrands::normalize($fee->brand), $fee->model).'|'.RfpRates::canonicalArea($fee->region);
            $keys[$key] = true;
            $source = self::match($fee->brand, $fee->model);
            if ($overwrite && $source !== null && $source['lto_fee'] !== null) {
                $values = self::values($source, $fee->region);
                $changed = ! $fee->use_model_fees;
                foreach (RfpRates::FEE_FIELDS as $field) {
                    if (array_key_exists($field, $values)) {
                        $changed = $changed || round((float) $fee->{$field}, 2) !== $values[$field];
                    }
                }
                if ($changed) {
                    $changes[] = ['id' => $fee->id, 'brand' => $fee->brand, 'model' => $fee->model, 'region' => $fee->region, ...$values, 'source' => self::sourceRange($source, $fee->region)];
                }
            }
        }

        foreach (self::rows() as $row) {
            if ($row['lto_fee'] === null) {
                continue;
            }
            $regions = self::hasNorthLuzonSchedule($row) ? ['NCR', 'NORTH LUZON'] : ['NCR'];
            foreach ($regions as $region) {
                $key = $row['brand'].'|'.self::normalizeModel($row['brand'], $row['model']).'|'.$region;
                if (! isset($keys[$key])) {
                    $changes[] = ['id' => null, 'brand' => $row['brand'], 'model' => $row['model'], 'region' => $region, ...self::values($row, $region), 'source' => self::sourceRange($row, $region)];
                    $keys[$key] = true;
                }
            }
        }

        return $changes;
    }

    /** Import the complete model breakdown; vehicle records and saved requests stay intact. */
    public static function apply(array $changes): void
    {
        DB::transaction(function () use ($changes) {
            foreach ($changes as $change) {
                $values = array_intersect_key($change, array_flip([...RfpRates::FEE_FIELDS, 'lto_convenience_fee', 'use_model_fees']));
                if ($change['id'] !== null) {
                    ModelFeeReference::findOrFail($change['id'])->update($values);
                } else {
                    ModelFeeReference::firstOrCreate([
                        'brand' => $change['brand'], 'model' => $change['model'], 'region' => $change['region'],
                    ], $values);
                }
            }
        });
    }
}
