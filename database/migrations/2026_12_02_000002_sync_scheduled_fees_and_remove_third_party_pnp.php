<?php

use App\Models\FeePayee;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use Database\Seeders\ScheduledFeesSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            (new ScheduledFeesSeeder)->run();

            return;
        }

        $dataset = require database_path('data/scheduled_fees_2026.php');
        $areas = $dataset['areas'];
        $now = now();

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

        if (Schema::hasTable('model_fee_references')) {
            DB::table('model_fee_references')->update([
                'third_party_pnp_fee' => 0.00,
                'updated_at' => $now,
            ]);
        }

        if (Schema::hasTable('fee_payees')) {
            DB::table('fee_payees')->delete();
            $rows = [];
            $order = 1;
            foreach ($areas as $area => $preset) {
                $rows[] = [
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
                    $rows[] = [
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
            DB::table('fee_payees')->insert($rows);
        }

        RfpRates::flushCache();
        RfpRates::invalidateModelFeeSyncCache();
        VehicleFeeCatalog::flushCache();
    }

    public function down(): void
    {
        // Preserves current scheduled fee data.
    }
};
