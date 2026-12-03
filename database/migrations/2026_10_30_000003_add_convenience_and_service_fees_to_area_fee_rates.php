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
            $table->decimal('convenience_fee', 10, 2)->default(60.00)->after('misc_fee');
            $table->decimal('service_fee', 10, 2)->default(1399.00)->after('convenience_fee');
        });

        DB::table('area_fee_rates')->update([
            'convenience_fee' => 60.00,
            'service_fee' => 1399.00,
        ]);
    }

    public function down(): void
    {
        Schema::table('area_fee_rates', function (Blueprint $table) {
            $table->dropColumn(['convenience_fee', 'service_fee']);
        });
    }
};
