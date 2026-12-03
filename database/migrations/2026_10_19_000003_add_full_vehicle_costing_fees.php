<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['model_fee_references', 'lto_records'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->decimal('convenience_fee', 10, 2)->default(0);
                $table->decimal('service_fee', 10, 2)->default(0);
            });
        }
        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->boolean('use_model_fees')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('model_fee_references', function (Blueprint $table) {
            $table->dropColumn('use_model_fees');
        });
        foreach (['model_fee_references', 'lto_records'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['convenience_fee', 'service_fee']);
            });
        }
    }
};
