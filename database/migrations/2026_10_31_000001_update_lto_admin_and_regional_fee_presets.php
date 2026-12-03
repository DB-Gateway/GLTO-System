<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $timestamp = now();
            $admin = DB::table('users')->where('role', 'LTO Admin')
                ->where(fn ($query) => $query->where('username', 'ltoadmin')->orWhere('email', 'ltoadmin@glps.gateway.com'))
                ->first();

            if ($admin) {
                DB::table('users')->where('id', $admin->id)->update(['name' => 'Ms. Cora', 'updated_at' => $timestamp]);
            }

            // MISC handled by REHISTRO PH stays zero; its existing payee preset is separate.
            // Keep this dated data update independent of future application defaults.
            $presets = [
                'NCR' => [800, 450, ['NCR']],
                'SOUTH LUZON' => [950, 0, ['SOUTH LUZON', 'SL']],
                'NORTH LUZON' => [900, 0, ['NORTH LUZON', 'NL']],
                'PALAWAN' => [2000, 200, ['PALAWAN', 'PAL']],
                'NEGROS' => [1000, 0, ['NEGROS', 'NEG']],
                'ISABELA' => [1050, 0, ['ISABELA', 'SABELA', 'ISA', 'SAB']],
                'CAGAYAN DE ORO' => [1150, 0, ['CAGAYAN DE ORO', 'CDO']],
                'DAVAO' => [1050, 150, ['DAVAO', 'DVO']],
                'CEBU' => [720, 280, ['CEBU', 'CEB']],
                'CAMARINES SUR' => [1000, 0, ['CAMARINES SUR', 'CAM SUR', 'CAM']],
            ];

            foreach ($presets as $area => [$pnp, $misc, $aliases]) {
                DB::table('area_fee_rates')->where('area', $area)->update([
                    'pnp_fee' => $pnp, 'misc_fee' => $misc,
                    'updated_by' => $admin?->id, 'updated_at' => $timestamp,
                ]);

                // An area-wide save replaces its brand and branch overrides, as in the fee editor.
                DB::table('scoped_fee_rates')->where('area', $area)->delete();

                foreach (['model_fee_references', 'lto_records'] as $table) {
                    DB::table($table)->whereIn(DB::raw('UPPER(TRIM(region))'), $aliases)->update([
                        'pnp_fee' => $pnp, 'misc_fee' => $misc,
                        'total_fee' => DB::raw('ROUND(COALESCE(lto_fee, 0) + '.$pnp.' + '.$misc.' + COALESCE(convenience_fee, 0) + COALESCE(service_fee, 0), 2)'),
                        'updated_at' => $timestamp,
                    ]);
                }
            }
            // Saved payment requests and item snapshots retain their original amounts.
        });
    }

    public function down(): void
    {
        // Previous names, custom rates and later fee edits cannot be reconstructed safely.
    }
};
