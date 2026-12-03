<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $presets = [
            'NCR' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 150.00,
                'pnp_sop' => 150.00,
                'lto_sop' => 450.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'AUGUSTO CEACAR CRUZ',
            ],
            'SOUTH LUZON' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 150.00,
                'lto_sop' => 600.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'YSMAEL GUERRERO',
            ],
            'NORTH LUZON' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 200.00,
                'lto_sop' => 500.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'RICHARD AYSON',
            ],
            'PALAWAN' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 200.00,
                'pnp_sop' => 500.00,
                'lto_sop' => 1300.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'IVY GRACE BALERITE',
            ],
            'NEGROS' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 400.00,
                'lto_sop' => 400.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'EDMUND JABINIGAY',
            ],
            'ISABELA' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 150.00,
                'lto_sop' => 700.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'ROLANDO MAUR',
            ],
            'CAGAYAN DE ORO' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 400.00,
                'lto_sop' => 550.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'NOEL SADAGNOT',
            ],
            'DAVAO' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 150.00,
                'pnp_sop' => 200.00,
                'lto_sop' => 650.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'BRIAN REMONDE',
            ],
            'CEBU' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 280.00,
                'pnp_sop' => 220.00,
                'lto_sop' => 300.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'JUN RAMOS',
            ],
            'CAMARINES SUR' => [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 500.00,
                'lto_sop' => 300.00,
                'lto_convenience_fee' => 60.00,
                'convenience_fee' => 60.00,
                'service_fee' => 1399.00,
                'lto_payee' => 'MARIA ANGELA LUZ',
            ],
        ];

        $aliases = [
            'NCR' => ['NCR'],
            'SOUTH LUZON' => ['SOUTH LUZON', 'SL'],
            'NORTH LUZON' => ['NORTH LUZON', 'NL'],
            'PALAWAN' => ['PALAWAN', 'PAL'],
            'NEGROS' => ['NEGROS', 'NEG'],
            'ISABELA' => ['ISABELA', 'ISA', 'SAB', 'SABELA'],
            'CAGAYAN DE ORO' => ['CAGAYAN DE ORO', 'CDO'],
            'DAVAO' => ['DAVAO', 'DVO'],
            'CEBU' => ['CEBU', 'CEB'],
            'CAMARINES SUR' => ['CAMARINES SUR', 'CAM SUR', 'CAMSUR', 'CAM'],
        ];

        $now = now();

        if (Schema::hasTable('area_fee_rates')) {
            foreach ($presets as $area => $preset) {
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
                        'convenience_fee' => $preset['convenience_fee'],
                        'service_fee' => $preset['service_fee'],
                        'updated_at' => $now,
                        'created_at' => $now,
                    ]
                );
            }
        }

        if (Schema::hasTable('fee_payees')) {
            DB::table('fee_payees')->delete();
            $rows = [];
            $order = 1;
            foreach ($presets as $area => $preset) {
                $rows[] = [
                    'area' => $area,
                    'channel' => 'LTO',
                    'payee_name' => $preset['lto_payee'],
                    'sort_order' => $order++,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $rows[] = [
                    'area' => $area,
                    'channel' => '3rdParty',
                    'payee_name' => 'REHISTRO PH',
                    'sort_order' => $order++,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('fee_payees')->insert($rows);
        }

        if (Schema::hasTable('model_fee_references')) {
            foreach ($presets as $area => $preset) {
                $areaAliases = $aliases[$area] ?? [$area];
                $rows = DB::table('model_fee_references')
                    ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
                    ->where('has_row_pnp_misc_override', false)
                    ->where('use_sop_model_fees', false)
                    ->get(['id', 'lto_fee', 'convenience_fee', 'service_fee']);

                foreach ($rows as $row) {
                    $lto = (float) $row->lto_fee;
                    $conv = (float) ($row->convenience_fee ?: 60.00);
                    $svc = (float) $row->service_fee;
                    DB::table('model_fee_references')->where('id', $row->id)->update([
                        'pnp_fee' => $preset['pnp_fee'],
                        'misc_fee' => $preset['misc_fee'],
                        'pnp_sop' => $preset['pnp_sop'],
                        'lto_sop' => $preset['lto_sop'],
                        'lto_convenience_fee' => $preset['lto_convenience_fee'],
                        'convenience_fee' => $conv,
                        'total_fee' => round($lto + $preset['pnp_fee'] + $preset['misc_fee'] + $preset['pnp_sop'] + $preset['lto_sop'] + $conv + $svc, 2),
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Preserves current fee state.
    }
};
