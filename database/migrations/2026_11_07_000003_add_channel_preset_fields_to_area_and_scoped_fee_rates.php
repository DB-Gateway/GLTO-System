<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('area_fee_rates', function (Blueprint $table) {
            $table->decimal('lto_convenience_fee', 10, 2)->default(0);
            $table->decimal('third_party_pnp_fee', 10, 2)->default(0);
        });

        Schema::table('scoped_fee_rates', function (Blueprint $table) {
            $table->decimal('lto_convenience_fee', 10, 2)->default(0);
            $table->decimal('third_party_pnp_fee', 10, 2)->default(0);
            $table->decimal('service_fee', 10, 2)->default(1399.00);
            $table->decimal('convenience_fee', 10, 2)->default(60.00);
            $table->string('lto_payee', 120)->nullable();
            $table->string('third_party_payee', 120)->nullable();
        });

        DB::table('scoped_fee_rates')->where('branch', '<>', '')->delete();
    }

    public function down(): void
    {
        Schema::table('scoped_fee_rates', function (Blueprint $table) {
            $table->dropColumn([
                'lto_convenience_fee',
                'third_party_pnp_fee',
                'service_fee',
                'convenience_fee',
                'lto_payee',
                'third_party_payee',
            ]);
        });

        Schema::table('area_fee_rates', function (Blueprint $table) {
            $table->dropColumn([
                'lto_convenience_fee',
                'third_party_pnp_fee',
            ]);
        });
    }
};
