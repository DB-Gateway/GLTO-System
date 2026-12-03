<?php

namespace Database\Seeders;

use App\Models\FeePayee;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use App\Services\VehicleLtoCosting;
use App\Support\VehicleBrands;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ScheduledFeesSeeder extends Seeder
{
    public function run(): void
    {
        $dataset = require database_path('data/scheduled_fees_2026.php');
        $areas = $dataset['areas'];
        $ltoFees = $dataset['lto_fees'];
        $now = now();

        DB::transaction(function () use ($areas, $ltoFees, $now) {
            if (Schema::hasTable('area_fee_rates')) {
                foreach ($areas as $area => $preset) {
                    DB::table('area_fee_rates')->updateOrInsert(
                        ['area' => $area],
                        [
                            'lto_fee' => 0.00,
                            'pnp_fee' => $preset['pnp_fee'],
                            'misc_fee' => $preset['misc_fee'],
                            'pnp_sop' => $preset['pnp_sop'],
                            'lto_sop' => $preset['lto_sop'],
                            'lto_convenience_fee' => $preset['lto_convenience_fee'],
                            'third_party_pnp_fee' => 0.00,
                            'service_fee' => $preset['service_fee'],
                            'convenience_fee' => $preset['convenience_fee'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]
                    );
                }
            }

            if (Schema::hasTable('scoped_fee_rates')) {
                DB::table('scoped_fee_rates')->update([
                    'third_party_pnp_fee' => 0.00,
                    'updated_at' => $now,
                ]);
            }

            if (Schema::hasTable('fee_payees')) {
                DB::table('fee_payees')->delete();

                $payeeRows = [];
                $order = 1;
                foreach ($areas as $area => $preset) {
                    $payeeRows[] = [
                        'area' => $area,
                        'channel' => FeePayee::CHANNEL_LTO,
                        'payee_name' => $preset['liaison'],
                        'sort_order' => $order++,
                        'updated_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                foreach ($areas as $area => $preset) {
                    foreach ($preset['third_party'] as $tpName) {
                        $payeeRows[] = [
                            'area' => $area,
                            'channel' => FeePayee::CHANNEL_THIRD_PARTY,
                            'payee_name' => $tpName,
                            'sort_order' => $order++,
                            'updated_by' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
                DB::table('fee_payees')->insert($payeeRows);
            }

            if (Schema::hasTable('model_fee_references')) {
                $existingBus = [];
                $existingBusByCanonical = [];
                if (Schema::hasColumn('model_fee_references', 'bu')) {
                    foreach (DB::table('model_fee_references')->whereNotNull('bu')->where('bu', '<>', '')->get(['brand', 'model', 'region', 'bu']) as $row) {
                        $normBrand = VehicleBrands::normalize((string) $row->brand);
                        $normArea = RfpRates::canonicalArea((string) $row->region);
                        $buKey = $normBrand.'|'.mb_strtoupper(trim((string) $row->model)).'|'.$normArea;
                        $existingBus[$buKey] = $row->bu;
                        $canonBuKey = $normBrand.'|'.VehicleFeeCatalog::canonicalKey((string) $row->model).'|'.$normArea;
                        $existingBusByCanonical[$canonBuKey] = $row->bu;
                    }
                }

                DB::table('model_fee_references')->delete();

                $hasBu = Schema::hasColumn('model_fee_references', 'bu');
                $hasSchedules = Schema::hasColumn('model_fee_references', 'third_party_schedules');
                $areaList = array_keys($areas);
                $rowsToInsert = [];
                $seenBrandVariant = [];

                foreach ($ltoFees as [$rawBrand, $rawVariant, $rawLtoFee]) {
                    $brand = VehicleBrands::normalize((string) $rawBrand);
                    $variant = trim(preg_replace('/\s+/u', ' ', (string) $rawVariant) ?? '');
                    $dedupeKey = $brand.'|'.mb_strtoupper($variant);
                    if (isset($seenBrandVariant[$dedupeKey])) {
                        continue;
                    }
                    $seenBrandVariant[$dedupeKey] = true;
                    $ltoFee = round((float) $rawLtoFee, 2);

                    foreach ($areaList as $area) {
                        $preset = $areas[$area];
                        $rowData = [
                            'brand' => $brand,
                            'model' => $variant,
                            'region' => $area,
                            'lto_fee' => $ltoFee,
                            'pnp_fee' => $preset['pnp_fee'],
                            'misc_fee' => $preset['misc_fee'],
                            'pnp_sop' => $preset['pnp_sop'],
                            'lto_sop' => $preset['lto_sop'],
                            'lto_convenience_fee' => $preset['lto_convenience_fee'],
                            'third_party_lto_fee' => $ltoFee,
                            'third_party_pnp_fee' => 0.00,
                            'service_fee' => $preset['service_fee'],
                            'convenience_fee' => $preset['convenience_fee'],
                            'third_party_convenience_fee' => $preset['convenience_fee'],
                            'lto_payee' => null,
                            'third_party_payee' => null,
                            'use_model_fees' => true,
                            'has_row_pnp_misc_override' => false,
                            'use_sop_model_fees' => false,
                            'use_third_party_model_fees' => true,
                            'is_custom_imported' => true,
                            'total_fee' => RfpRates::feeTotal([
                                'lto_fee' => $ltoFee,
                                'pnp_fee' => $preset['pnp_fee'],
                                'misc_fee' => $preset['misc_fee'],
                                'pnp_sop' => $preset['pnp_sop'],
                                'lto_sop' => $preset['lto_sop'],
                                'convenience_fee' => $preset['convenience_fee'],
                                'service_fee' => $preset['service_fee'],
                            ]),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];

                        if ($hasBu) {
                            $buKey = $brand.'|'.mb_strtoupper($variant).'|'.$area;
                            $canonBuKey = $brand.'|'.VehicleFeeCatalog::canonicalKey($variant).'|'.$area;
                            $rowData['bu'] = $existingBus[$buKey] ?? $existingBusByCanonical[$canonBuKey] ?? null;
                        }
                        if ($hasSchedules) {
                            $rowData['third_party_schedules'] = null;
                        }

                        $rowsToInsert[] = $rowData;
                        if (count($rowsToInsert) >= 250) {
                            DB::table('model_fee_references')->insert($rowsToInsert);
                            $rowsToInsert = [];
                        }
                    }
                }

                if ($rowsToInsert !== []) {
                    DB::table('model_fee_references')->insert($rowsToInsert);
                }

                if (Schema::hasTable('fee_model_aliases')) {
                    $catalog = app(VehicleFeeCatalog::class);
                    $activeKeys = [];
                    foreach ($ltoFees as [$rawBrand, $rawVariant]) {
                        $b = VehicleBrands::normalize((string) $rawBrand);
                        $v = trim(preg_replace('/\s+/u', ' ', (string) $rawVariant) ?? '');
                        $activeKeys[$b.'|'.$catalog->modelKey($b, $v)] = true;
                    }
                    foreach (DB::table('fee_model_aliases')->get(['id', 'brand', 'model']) as $alias) {
                        $b = VehicleBrands::normalize((string) $alias->brand);
                        if (! isset($activeKeys[$b.'|'.$catalog->modelKey($b, (string) $alias->model)])) {
                            DB::table('fee_model_aliases')->where('id', $alias->id)->delete();
                        }
                    }
                }
            }

            if (Schema::hasTable('excluded_fee_models')) {
                DB::table('excluded_fee_models')->delete();

                $catalog = app(VehicleFeeCatalog::class);
                $activeModelKeys = [];
                foreach ($ltoFees as [$rawBrand, $rawVariant]) {
                    $brand = VehicleBrands::normalize((string) $rawBrand);
                    $variant = trim(preg_replace('/\s+/u', ' ', (string) $rawVariant) ?? '');
                    $activeModelKeys[$brand.'|'.$catalog->modelKey($brand, $variant)] = true;
                }

                $legacyDefaults = [];
                foreach (VehicleBrands::DEFAULT_MODELS as $brand => $models) {
                    $normBrand = VehicleBrands::normalize((string) $brand);
                    foreach ($models as $model) {
                        $legacyDefaults[$normBrand.'|'.mb_strtoupper(trim((string) $model))] = [$normBrand, trim((string) $model)];
                    }
                }
                foreach (VehicleLtoCosting::rows() as $row) {
                    $normBrand = VehicleBrands::normalize((string) ($row['brand'] ?? ''));
                    $model = trim((string) ($row['model'] ?? ''));
                    if ($normBrand !== '' && $model !== '') {
                        $legacyDefaults[$normBrand.'|'.mb_strtoupper($model)] = [$normBrand, $model];
                    }
                }

                $excludedRows = [];
                $areaList = array_keys($areas);
                foreach ($legacyDefaults as [$brand, $model]) {
                    if (isset($activeModelKeys[$brand.'|'.$catalog->modelKey($brand, $model)])) {
                        continue;
                    }
                    foreach ($areaList as $area) {
                        $excludedRows[] = [
                            'brand' => $brand,
                            'model' => $model,
                            'region' => $area,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        if (count($excludedRows) >= 250) {
                            DB::table('excluded_fee_models')->insert($excludedRows);
                            $excludedRows = [];
                        }
                    }
                }

                if ($excludedRows !== []) {
                    DB::table('excluded_fee_models')->insert($excludedRows);
                }
            }
        });

        RfpRates::flushCache();
        RfpRates::invalidateModelFeeSyncCache();
        VehicleFeeCatalog::flushCache();
    }
}
