<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['area_fee_rates', 'scoped_fee_rates', 'model_fee_references', 'lto_records'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->decimal('pnp_sop', 10, 2)->default(0);
                $table->decimal('lto_sop', 10, 2)->default(0);
            });
        }

        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->string('lto_payee', 120)->nullable();
            $table->string('third_party_payee', 120)->nullable();
            $table->decimal('third_party_lto_fee', 10, 2)->nullable();
            $table->decimal('third_party_pnp_fee', 10, 2)->default(0);
            $table->decimal('third_party_convenience_fee', 10, 2)->nullable();
            $table->boolean('has_row_pnp_misc_override')->default(false);
            $table->boolean('use_sop_model_fees')->default(false);
            $table->boolean('use_third_party_model_fees')->default(false);
            $table->boolean('is_custom_imported')->default(false);
        });

        Schema::create('fee_payees', function (Blueprint $table) {
            $table->id();
            $table->string('area', 80);
            $table->string('channel', 40);
            $table->string('payee_name', 120);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['area', 'channel', 'payee_name']);
        });

        Schema::create('excluded_fee_models', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 80);
            $table->string('model', 160);
            $table->string('region', 80);
            $table->timestamps();
            $table->unique(['brand', 'model', 'region']);
        });

        $defaultLtoPayees = [
            'NCR' => 'AUGUSTO CEASAR CRUZ',
            'SOUTH LUZON' => 'YSMAEL GUERRERO',
            'NORTH LUZON' => 'RICHARD AYSON',
            'PALAWAN' => 'AUGUSTO CEASAR CRUZ',
            'NEGROS' => 'EDMUND JABINIGAY',
            'ISABELA' => 'AUGUSTO CEASAR CRUZ',
            'CAGAYAN DE ORO' => 'MARIA CABASAG',
            'DAVAO' => 'JESS REOL & LONG CASIA',
            'CEBU' => 'MACKY',
            'CAMARINES SUR' => 'JENELL DURANTE',
        ];

        $now = now();
        $rows = [];
        $order = 1;
        foreach ($defaultLtoPayees as $area => $ltoPayee) {
            $rows[] = [
                'area' => $area,
                'channel' => 'LTO',
                'payee_name' => $ltoPayee,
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

    public function down(): void
    {
        Schema::dropIfExists('excluded_fee_models');
        Schema::dropIfExists('fee_payees');

        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->dropColumn([
                'lto_payee',
                'third_party_payee',
                'third_party_lto_fee',
                'third_party_pnp_fee',
                'third_party_convenience_fee',
                'has_row_pnp_misc_override',
                'use_sop_model_fees',
                'use_third_party_model_fees',
                'is_custom_imported',
            ]);
        });

        foreach (['area_fee_rates', 'scoped_fee_rates', 'model_fee_references', 'lto_records'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn(['pnp_sop', 'lto_sop']);
            });
        }
    }
};
